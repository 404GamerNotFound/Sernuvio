<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\App;
use Sernuvio\Core\Auth;
use Sernuvio\Core\CronExpression;
use Sernuvio\Core\CronManager;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PlanManager;

use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\CronRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Geplante Aufgaben einer Webseite.
 *
 * Erreichbar für alle, die die Webseite sehen dürfen — wie beim Dateimanager:
 * wer eine PHP-Datei hochladen und im Browser aufrufen kann, kann dasselbe auch
 * nach Zeitplan tun. Eine freie Befehlszeile gibt es nicht.
 */
final class CronController
{
    /**
     * Beschreibung eines Zeitplans in Worten, für das Formular während des Tippens.
     * Nur Lesen; ein ungültiger Ausdruck ergibt null.
     */
    public function describe(array $params = []): void
    {
        $ausdruck = trim((string) preg_replace('/\s+/', ' ', (string) Input::query('schedule')));
        $text = ($ausdruck === '' || strlen($ausdruck) > 100) ? null : CronExpression::describe($ausdruck);

        Response::json(['text' => $text]);
        exit;
    }

    /** Alle geplanten Aufgaben, die der Benutzer sieht, an einer Stelle. Nur Ansicht. */
    public function overview(array $params = []): void
    {
        $aktiv = CronManager::isEnabled();
        if ($aktiv) {
            CronManager::applyTimezone();
        }

        $tasks = (new CronRepository())->overview(Auth::isAdmin() ? null : (int) Auth::id());

        View::render('cron/overview', [
            'title' => t('cron.overview_title'),
            'breadcrumb' => [['label' => t('cron.overview_title')]],
            'tasks' => $tasks,
            'enabled' => $aktiv,
        ]);
    }

    /** Neue Aufgabe anlegen. */
    public function store(array $params = []): void
    {
        [$website] = $this->open($params);
        if ($website === null) {
            return;
        }

        $websiteId = (int) $website['id'];
        $back = '/websites/' . $websiteId . '#sv-cron';
        $tasks = new CronRepository();

        $limit = max(1, (int) App::config('cron.max_tasks_per_website', 50));
        if ($tasks->countForWebsite($websiteId) >= $limit) {
            Flash::set('error', t('flash.cron_limit', ['count' => $limit]));
            Response::redirect($back);
        }

        $quote = PlanManager::withQuota($website, 'tasks');
        if ($quote !== '') {
            Flash::set('error', $quote);
            Response::redirect($back);
        }

        $daten = $this->collect();
        $problem = $this->check($daten, $website);

        if ($problem !== '') {
            Flash::set('error', $problem);
            Response::redirect($back);
        }

        $tasks->create(
            $websiteId,
            $daten['name'],
            $daten['type'],
            $daten['target'],
            $daten['arguments'],
            $daten['schedule'],
            $daten['enabled']
        );

        AuditLog::record('cron_created', (string) $website['domain'], (string) $daten['name']);
        Flash::set('success', t('flash.cron_created'));
        Response::redirect($back);
    }

    /** Eine Aufgabe ändern. */
    public function update(array $params = []): void
    {
        [$website, $task] = $this->openTask($params);
        if ($website === null) {
            return;
        }

        $back = '/websites/' . (int) $website['id'] . '#sv-cron';
        $daten = $this->collect();
        $problem = $this->check($daten, $website);

        if ($problem !== '') {
            Flash::set('error', $problem);
            Response::redirect($back);
        }

        (new CronRepository())->update(
            (int) $task['id'],
            $daten['name'],
            $daten['type'],
            $daten['target'],
            $daten['arguments'],
            $daten['schedule'],
            $daten['enabled']
        );

        Flash::set('success', t('flash.cron_saved'));
        Response::redirect($back);
    }

    /** Ein- und ausschalten, ohne die Aufgabe zu verlieren. */
    public function toggle(array $params = []): void
    {
        [$website, $task] = $this->openTask($params);
        if ($website === null) {
            return;
        }

        $an = (int) $task['enabled'] !== 1;
        // Was beim Speichern galt, muss heute nicht mehr gelten, etwa nach dem Isolieren der Webseite
        $problem = $an ? (new CronManager())->problem($task, $website) : '';
        if ($problem !== '') {
            Flash::set('error', $problem);
            Response::redirect('/websites/' . (int) $website['id'] . '#sv-cron');
        }
        (new CronRepository())->setEnabled((int) $task['id'], $an);

        Flash::set('success', $an ? t('flash.cron_enabled') : t('flash.cron_disabled'));
        Response::redirect('/websites/' . (int) $website['id'] . '#sv-cron');
    }

    /** Jetzt ausführen, unabhängig vom Zeitplan. */
    public function run(array $params = []): void
    {
        [$website, $task] = $this->openTask($params);
        if ($website === null) {
            return;
        }

        $back = '/websites/' . (int) $website['id'] . '#sv-cron';

        if ((string) ($task['running_since'] ?? '') !== '') {
            Flash::set('error', t('flash.cron_busy'));
            Response::redirect($back);
        }

        $cron = new CronManager();
        $problem = $cron->problem($task, $website);

        if ($problem !== '') {
            Flash::set('error', $problem);
            Response::redirect($back);
        }

        try {
            $cron->startTask((int) $task['id']);
            Flash::set('success', t('flash.cron_started'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect($back);
    }

    public function destroy(array $params = []): void
    {
        [$website, $task] = $this->openTask($params);
        if ($website === null) {
            return;
        }

        (new CronRepository())->delete((int) $task['id']);

        AuditLog::record('cron_deleted', (string) $website['domain'], (string) $task['name']);
        Flash::set('success', t('flash.cron_deleted'));
        Response::redirect('/websites/' . (int) $website['id'] . '#sv-cron');
    }

    /** Die Ausgabe eines einzelnen Laufs. */
    public function runs(array $params = []): void
    {
        [$website, $task] = $this->openTask($params);
        if ($website === null) {
            return;
        }

        $tasks = new CronRepository();

        View::render('cron/runs', [
            'title' => t('cron.history'),
            'breadcrumb' => [
                ['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => (string) $website['name'], 'url' => '/websites/' . (int) $website['id']],
                ['label' => t('cron.history')],
            ],
            'website' => $website,
            'task' => $task,
            'runs' => $tasks->runs((int) $task['id'], (int) App::config('cron.keep_runs', 20)),
        ]);
    }

    /** @return array{name: string, type: string, target: string, arguments: string, schedule: string, enabled: bool} */
    private function collect(): array
    {
        $schedule = trim((string) preg_replace('/\s+/', ' ', Input::text('schedule')));

        return [
            'name' => trim(Input::text('name')),
            'type' => Input::text('type'),
            'target' => trim(Input::text('target')),
            'arguments' => trim(Input::text('arguments')),
            'schedule' => $schedule,
            'enabled' => Input::bool('enabled'),
        ];
    }

    /** @param array{name: string, type: string, target: string, arguments: string, schedule: string, enabled: bool} $daten */
    private function check(array $daten, array $website): string
    {
        if (!CronManager::isValidName($daten['name'])) {
            return t('flash.cron_name_invalid');
        }

        if (!CronManager::isValidType($daten['type'])) {
            return t('flash.cron_type_invalid');
        }

        if (!CronExpression::isValid($daten['schedule'])) {
            $problem = CronExpression::problem($daten['schedule']);

            return t('flash.cron_schedule_invalid') . ($problem === '' ? '' : ' ' . $problem);
        }

        // Pfad, Argumente und Adresse prüft der Manager, der sie auch benutzt
        return (new CronManager())->problem($daten, $website);
    }

    /** @return array{0: ?array<string, mixed>, 1: array<string, mixed>} */
    private function openTask(array $params): array
    {
        [$website] = $this->open($params);
        if ($website === null) {
            return [null, []];
        }

        $task = (new CronRepository())->find((int) ($params['task'] ?? 0));

        if ($task === null || (int) $task['website_id'] !== (int) $website['id']) {
            $this->fail(404, t('flash.cron_not_found'));

            return [null, []];
        }

        return [$website, $task];
    }

    /** @return array{0: ?array<string, mixed>} */
    private function open(array $params): array
    {
        if (!CronManager::isEnabled()) {
            $this->fail(404, t('flash.cron_off'));

            return [null];
        }

        CronManager::applyTimezone();

        $repository = new WebsiteRepository();
        $id = (int) ($params['id'] ?? 0);

        $website = Auth::isAdmin()
            ? $repository->find($id)
            : $repository->findForUser($id, (int) Auth::id());

        if ($website === null) {
            $this->fail(404, t('flash.website_not_found'));

            return [null];
        }

        return [$website];
    }

    private function fail(int $code, string $message): void
    {
        http_response_code($code);
        View::render('error', [
            'title' => t('error.title', ['code' => $code]),
            'code' => $code,
            'message' => $message,
        ]);
    }
}
