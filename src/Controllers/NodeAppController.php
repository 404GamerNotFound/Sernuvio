<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\NodeApps;
use Sernuvio\Core\Response;

/**
 * Node.js-Anwendungen an einer Webseite.
 *
 * Seite, Aufträge (npm ci/install, build), Zustand und Protokoll kommen aus
 * PackageController. Hier stehen die drei Dinge, die nur Node.js hat: die
 * Einstellungen der Anwendung, der Dienst (starten, stoppen, neu starten,
 * entfernen) und das Journal des Dienstes.
 */
final class NodeAppController extends PackageController
{
    protected static function manager(): string
    {
        return NodeApps::class;
    }

    protected static function name(): string
    {
        return 'nodejs';
    }

    protected static function viewData(array $website, array $stand): array
    {
        $info = is_array($stand['info'] ?? null) ? $stand['info'] : [];
        $status = null;
        $statusError = '';
        $configured = (bool) (($info['config'] ?? [])['configured'] ?? false);
        if ($configured && !isset($stand['error'])) {
            try {
                $status = NodeApps::status($website);
            } catch (RuntimeException $fehler) {
                $statusError = $fehler->getMessage();
            }
        }

        return [
            'status' => $status,
            'statusError' => $statusError,
            'scripts' => ['/assets/package-jobs.js', '/assets/nodejs.js'],
        ];
    }

    /** Einstellungen der Anwendung speichern. */
    public function config(array $params = []): void
    {
        $website = $this->website($params);

        $env = Input::raw('env');
        if (strlen($env) > 65536) {
            Flash::set('error', t('nodejs.too_many_env', ['max' => NodeApps::MAX_ENV]));
            Response::redirect($this->back($website));
        }

        try {
            $hinweis = NodeApps::saveConfig($website, [
                'app_dir' => Input::text('app_dir'),
                'mode' => Input::text('mode'),
                'entry' => Input::text('entry'),
                'script' => Input::text('script'),
                'memory' => Input::int('memory'),
                'env' => $env,
            ]);
            if ($hinweis !== '') {
                Flash::set('error', t('nodejs.saved_restart_failed'));
                Flash::set('output', $hinweis);
            } else {
                Flash::set('success', t('nodejs.saved'));
            }
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }

        Response::redirect($this->back($website));
    }

    /** Dienst starten, neu starten, stoppen oder entfernen. */
    public function service(array $params = []): void
    {
        $website = $this->website($params);
        $aktion = Input::text('action');

        try {
            $ergebnis = NodeApps::service($website, $aktion);
            if ($ergebnis['ok'] && $ergebnis['message'] === '') {
                Flash::set('success', t('nodejs.service_' . $aktion . '_done'));
            } else {
                Flash::set('error', t($ergebnis['ok'] ? 'nodejs.service_warning' : 'nodejs.service_failed'));
                if ($ergebnis['message'] !== '') {
                    Flash::set('output', $ergebnis['message']);
                }
            }
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }

        Response::redirect($this->back($website));
    }

    /** Das Journal des Dienstes, als JSON für den Knopf „Protokoll laden". */
    public function journal(array $params = []): void
    {
        $website = $this->website($params, false);
        if ($website === null) {
            $this->json(['error' => 'website'], 404);

            return;
        }
        $zeilen = Input::query('lines');
        $zeilen = preg_match('/^\d{1,4}$/D', $zeilen) === 1 ? (int) $zeilen : 200;

        try {
            $this->json(['log' => base64_encode(NodeApps::logs($website, $zeilen))]);
        } catch (RuntimeException $fehler) {
            $this->json(['error' => $fehler->getMessage()], 502);
        }
    }
}
