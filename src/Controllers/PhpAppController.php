<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PhpApp;
use Sernuvio\Core\Response;
use Sernuvio\Core\VhostManager;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Laravel an einer isolierten Webseite (`/websites/{id}/phpapp`): Webstamm,
 * Veröffentlichen, artisan, Queue-Worker und Planer. Aufträge und Protokoll
 * kommen aus PackageController.
 */
final class PhpAppController extends PackageController
{
    protected static function manager(): string
    {
        return PhpApp::class;
    }

    protected static function name(): string
    {
        return 'phpapp';
    }

    protected static function extra(): array
    {
        return ['command' => Input::text('command')];
    }

    protected static function viewData(array $website, array $stand): array
    {
        $info = is_array($stand['info'] ?? null) ? $stand['info'] : [];
        $status = null;
        $statusError = '';
        $einstellungen = (array) ($info['settings'] ?? []);
        if (($einstellungen['worker'] ?? false) || ($einstellungen['scheduler'] ?? false)) {
            try {
                $status = PhpApp::service($website, 'status')['status'];
            } catch (RuntimeException $fehler) {
                $statusError = $fehler->getMessage();
            }
        }

        // Journal nur auf Wunsch: der Aufruf geht über sudo und dauert einen Moment
        $journal = null;
        if (Input::query('journal') === '1' && !isset($stand['error'])) {
            try {
                $journal = mb_substr(PhpApp::service($website, 'logs')['output'], -60000);
            } catch (RuntimeException $fehler) {
                $journal = $fehler->getMessage();
            }
        }

        return ['status' => $status, 'statusError' => $statusError, 'memoryMax' => PhpApp::memoryMax(), 'journal' => $journal];
    }

    /** Veröffentlichen oder einen artisan-Befehl einreihen. */
    public function run(array $params = []): void
    {
        $website = $this->website($params);
        try {
            if (Input::text('action') === 'artisan') {
                PhpApp::artisan($website, Input::text('command'));
            } else {
                PhpApp::queue($website, 'deploy');
            }
            AuditLog::record('phpapp_job', (string) $website['domain'], trim(Input::text('action') . ' ' . Input::text('command')));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
        Response::redirect($this->back($website));
    }

    /** Worker, Planer und Ablauf speichern; die Dienste werden gleich eingerichtet. */
    public function settings(array $params = []): void
    {
        $website = $this->website($params);
        try {
            $ergebnis = PhpApp::saveSettings($website, [
                'worker' => Input::bool('worker'),
                'scheduler' => Input::bool('scheduler'),
                'queues' => trim(Input::text('queues')),
                'memory' => Input::int('memory') ?: 256,
                'migrate_on_deploy' => Input::bool('migrate_on_deploy'),
                'deploy_after_git' => Input::bool('deploy_after_git'),
            ]);
            AuditLog::record('phpapp_settings', (string) $website['domain'],
                (Input::bool('worker') ? 'worker ' : '') . (Input::bool('scheduler') ? 'scheduler' : ''));
            if ($ergebnis['ok']) {
                Flash::set('success', t('phpapp.saved'));
            } else {
                Flash::set('error', t('phpapp.service_failed'));
                Flash::set('output', $ergebnis['output']);
            }
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
        Response::redirect($this->back($website));
    }

    /** Worker neu starten. */
    public function restart(array $params = []): void
    {
        $website = $this->website($params);
        try {
            $ergebnis = PhpApp::service($website, 'restart');
            Flash::set($ergebnis['ok'] ? 'success' : 'error', t($ergebnis['ok'] ? 'phpapp.restarted' : 'phpapp.service_failed'));
            if (!$ergebnis['ok']) {
                Flash::set('output', $ergebnis['output']);
            }
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
        Response::redirect($this->back($website));
    }

    /** Webstamm: Verzeichnis der Webseite oder public/. */
    public function webroot(array $params = []): void
    {
        $website = $this->website($params);
        try {
            PhpApp::setWebDir($website, Input::text('web_dir'));
            AuditLog::record('phpapp_webroot', (string) $website['domain'], Input::text('web_dir'));
            $frisch = (new WebsiteRepository())->find((int) $website['id']) ?? $website;
            if (VhostManager::refreshWithFlash($frisch, 'phpapp.not_managed')) {
                Flash::set('success', t('phpapp.webroot_saved'));
            }
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
        Response::redirect($this->back($website));
    }
}
