<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\GameEggs;
use Sernuvio\Core\GameServerManager;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\View;

/** Eggs (Spielvorlagen) von Pterodactyl. Nur für Administratoren, siehe config/routes.php. */
final class GameEggController
{
    public const PATH = '/games/eggs';

    public function index(array $params = []): void
    {
        $settings = (new GameServerManager())->settings();
        $verbunden = $settings['enabled'] && $settings['key_set'];
        $nests = [];
        $error = '';
        if ($verbunden) {
            try {
                $nests = GameEggs::nests(Input::query('fresh') === '1');
            } catch (RuntimeException $fehler) {
                $error = t('games.panel_unreachable', ['error' => $fehler->getMessage()]);
            }
        }
        $job = GameEggs::job();

        View::render('games/eggs', [
            'title' => t('nav.eggs'),
            'breadcrumb' => [['label' => t('games.title'), 'url' => GameServerController::PATH], ['label' => t('nav.eggs')]],
            'connected' => $verbunden,
            'nests' => $nests,
            'error' => $error,
            'problem' => $verbunden ? GameEggs::problem() : '',
            'url' => $settings['base_url'],
            'job' => $job,
            'running' => $job !== null && in_array($job['status'], [UpdateManager::JOB_PENDING, UpdateManager::JOB_RUNNING], true),
            'result' => $job === null ? null : GameEggs::result($job['log']),
            'preview' => GameEggs::preview((int) Auth::id()),
        ]);
    }

    public function show(array $params = []): void
    {
        try {
            $egg = GameEggs::egg((int) ($params['nest'] ?? 0), (int) ($params['egg'] ?? 0));
        } catch (RuntimeException $fehler) {
            Flash::set('danger', $fehler->getMessage());
            Response::redirect(self::PATH);
        }
        View::render('games/egg', [
            'title' => $egg['name'],
            'breadcrumb' => [['label' => t('games.title'), 'url' => GameServerController::PATH], ['label' => t('nav.eggs'), 'url' => self::PATH], ['label' => $egg['name']]],
            'egg' => $egg,
        ]);
    }

    /** Dateien oder einen GitHub-Link einlesen. Importiert wird erst nach der Auswahl. */
    public function preview(array $params = []): void
    {
        set_time_limit(150);
        $user = (int) Auth::id();
        try {
            if (!isset($_POST['link'])) {
                // Über post_max_size kommt gar nichts an
                throw new RuntimeException(t('eggs.error_large'));
            }
            $link = Input::text('link');
            $dateien = $link !== '' ? GameEggs::fetch($link) : GameEggs::uploaded($_FILES['files'] ?? []);
            $plan = GameEggs::plan($dateien, GameEggs::nests(true));
            if ($plan['items'] === []) {
                throw new RuntimeException(t($dateien === [] && $link === '' ? 'eggs.error_choose' : 'eggs.error_empty'));
            }
            GameEggs::remember($user, $plan);
        } catch (RuntimeException $fehler) {
            Flash::set('danger', $fehler->getMessage());
            Response::redirect(self::PATH . '#egg-import');
        }
        Response::redirect(self::PATH . '#egg-preview');
    }

    public function discard(array $params = []): void
    {
        GameEggs::forget((int) Auth::id());
        Response::redirect(self::PATH);
    }

    public function import(array $params = []): void
    {
        $user = (int) Auth::id();
        $preview = GameEggs::preview($user);
        try {
            // In einem anderen Reiter kann inzwischen etwas anderes eingelesen worden sein
            if ($preview === null || !hash_equals($preview['id'], Input::text('preview'))) {
                throw new RuntimeException(t('eggs.error_expired'));
            }
            $anzahl = GameEggs::import($preview, self::numbers('pick'), Input::int('nest'), Input::text('nest_name'));
            GameEggs::forget($user);
            AuditLog::record('eggs_imported', (string) $anzahl);
            Flash::set('success', t('eggs.import_started', ['count' => (string) $anzahl]));
        } catch (RuntimeException $fehler) {
            Flash::set('danger', $fehler->getMessage());
        }
        Response::redirect(self::PATH);
    }

    public function destroy(array $params = []): void
    {
        try {
            $ids = self::numbers('egg');
            GameEggs::delete($ids);
            AuditLog::record('eggs_deleted', implode(', ', array_slice($ids, 0, 20)) . (count($ids) > 20 ? ' …' : ''));
            Flash::set('success', t('eggs.delete_started'));
        } catch (RuntimeException $fehler) {
            Flash::set('danger', $fehler->getMessage());
        }
        Response::redirect(self::PATH);
    }

    /** @return list<int> */
    private static function numbers(string $feld): array
    {
        $werte = is_array($_POST[$feld] ?? null) ? $_POST[$feld] : [];

        return array_values(array_map(intval(...), array_filter($werte, static fn (mixed $w): bool => is_string($w) && ctype_digit($w))));
    }
}
