<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\Analytics;
use Sernuvio\Core\App;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\ClusterLogin;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\Translator;
use Sernuvio\Core\View;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Statistik einer Webseite (für Besitzer und Administratoren) und die Einrichtung (nur Administratoren).
 * Die Berichte holt der Hauptserver mit seinem eigenen Schlüssel; der Kunde braucht kein Matomo-Konto.
 */
final class AnalyticsController
{
    public function website(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $repo = new WebsiteRepository();
        $website = Auth::isAdmin() ? $repo->find($id) : $repo->findForUser($id, (int) Auth::id());
        if ($website === null) {
            http_response_code(404);
            View::render('error', ['title' => t('error.title', ['code' => 404]), 'code' => 404,
                'message' => t('flash.website_not_found')]);

            return;
        }

        $tage = (int) Input::query('range');
        $tage = in_array($tage, Analytics::RANGES, true) ? $tage : 30;
        $bericht = null;
        $fehler = null;
        $idSite = (int) ($website['analytics_site_id'] ?? 0);
        if (!Analytics::available()) {
            $fehler = t('analytics.not_configured');
        } elseif ($idSite <= 0) {
            $fehler = t('analytics.pending');
        } else {
            try {
                $bericht = (new Analytics())->report($idSite, $tage);
            } catch (Throwable $e) {
                $fehler = $e->getMessage();
            }
        }

        $config = Analytics::config();
        $import = null;
        if (($website['hosting_server_id'] ?? null) === null) {
            $stateFile = App::root() . '/storage/analytics-state.json';
            $state = is_readable($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
            $import = [
                'last' => isset($state['last_import']) ? (int) $state['last_import'] : null,
                // Fehlertexte nennen Pfade und Adressen, die gehen nur an Administratoren
                'error' => Auth::isAdmin() ? ($state['import_error'] ?? (($state['import']['errors'] ?? []) !== []
                    ? implode('; ', array_slice((array) $state['import']['errors'], 0, 3)) : null)) : null,
            ];
        }
        View::render('analytics/website', [
            'title' => t('analytics.title') . ' — ' . $website['name'],
            'breadcrumb' => [
                ['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => (string) $website['name'], 'url' => '/websites/' . $id],
                ['label' => t('analytics.title')],
            ],
            'website' => $website,
            'report' => $bericht,
            'error' => $fehler,
            'range' => $tage,
            'import' => $import,
            // Mit Anmeldung über Sernuvio für alle, die die Webseite sehen; sonst nur der direkte Link für Admins
            'matomoLink' => $idSite > 0 && Analytics::ssoAvailable()
                ? '/analytics-login?site=' . $idSite
                : (Auth::isAdmin() && $config !== null && $idSite > 0
                    ? $config['public_path'] . 'index.php?module=CoreHome&action=index&period=day&date=yesterday&idSite=' . $idSite
                    : null),
        ]);
    }

    /**
     * GET /analytics-login — Anmeldung in Matomo mit dem Sernuvio-Konto. Das Plugin SernuvioLogin legt
     * den Benutzer an und gleicht seine Rechte ab: Administratoren werden Superuser, alle anderen sehen
     * die Seiten ihrer Webseiten. Matomo schickt sein Anmeldeformular hierher (mit ?ziel=…).
     */
    public function login(array $params = []): void
    {
        $config = Analytics::config();
        if ($config === null || !Analytics::ssoAvailable()) {
            Flash::set('error', t('analytics.sso_unavailable'));
            Response::redirect('/websites');
        }
        $user = Auth::user() ?? [];
        $admin = Auth::isAdmin();
        $seiten = [];
        if (!$admin) {
            foreach ((new WebsiteRepository())->allForUser((int) Auth::id()) as $website) {
                if ((int) ($website['analytics_site_id'] ?? 0) > 0) {
                    $seiten[] = (int) $website['analytics_site_id'];
                }
            }
            if ($seiten === []) {
                Flash::set('error', t('analytics.sso_no_sites'));
                Response::redirect('/websites');
            }
        }

        // Ziel nur innerhalb von Matomo; ?site= öffnet eine Seite, die der Benutzer sehen darf
        $ziel = (string) Input::query('ziel');
        if (preg_match('#^index\.php\?[^\s\\\\]*$#', $ziel) !== 1 || str_contains($ziel, 'module=Login')
            || str_contains($ziel, 'module=SernuvioLogin')) {
            $ziel = '';
        }
        $site = (int) Input::query('site');
        if ($ziel === '' && $site > 0 && ($admin || in_array($site, $seiten, true))) {
            $ziel = 'index.php?module=CoreHome&action=index&period=day&date=yesterday&idSite=' . $site;
        }

        $ticket = Analytics::ssoTicket((int) Auth::id(), (string) ($user['email'] ?? ''), $admin, $seiten,
            preg_replace('/[^a-z]/', '', Translator::locale()) ?: 'de', $ziel);
        AuditLog::record('analytics_login', '', $admin ? 'superuser' : count($seiten) . ' Seiten');
        Response::redirect($config['public_path'] . 'index.php?module=SernuvioLogin&action=sso&ticket=' . rawurlencode($ticket));
    }

    public function settings(array $params = []): void
    {
        $config = Analytics::config();
        $stateFile = App::root() . '/storage/analytics-state.json';
        $state = is_readable($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
        $issuer = ClusterLogin::settings();
        $version = null;
        if (Analytics::available()) {
            try {
                $version = (string) (new Analytics())->api('API.getMatomoVersion', [], 5)['value'];
            } catch (Throwable) {
                $version = null;
            }
        }

        View::render('analytics/settings', [
            'title' => t('analytics.title'),
            'breadcrumb' => [
                ['label' => t('nav.settings'), 'url' => '/settings/system'],
                ['label' => t('analytics.title')],
            ],
            'config' => $config,
            'state' => $state,
            'version' => $version,
            'update' => $config !== null && $config['role'] === 'primary' ? Analytics::updateStatus() : null,
            'sso' => Analytics::ssoAvailable(),
            // Für Server ohne Hosting-Kanal: die Zeile zum Verbinden, mit der Adresse des Anmeldepanels
            'connectCommand' => $config !== null && $config['role'] === 'primary' && ($issuer['mode'] ?? '') === 'issuer'
                ? 'php bin/analytics.php connect ' . rtrim((string) $issuer['origin'], '/') . $config['public_path'] . ' ' . $config['import_token']
                : null,
        ]);
    }

    public function sync(array $params = []): void
    {
        if (!Analytics::available()) {
            Flash::set('error', t('analytics.not_configured'));
            Response::redirect('/settings/system/analytics');
        }
        try {
            $analytics = new Analytics();
            $ergebnis = $analytics->syncSites();
            $knoten = $analytics->pushToNodes();
            AuditLog::record('analytics_synced', '', $ergebnis['sites'] . ' Seiten');
            Flash::set($ergebnis['errors'] === [] ? 'success' : 'error', t('analytics.synced', [
                'sites' => $ergebnis['sites'], 'created' => $ergebnis['created'],
                'nodes' => count($knoten), 'errors' => count($ergebnis['errors']),
            ]) . ($ergebnis['errors'] === [] ? '' : ' ' . implode(' · ', array_slice($ergebnis['errors'], 0, 3))));
        } catch (Throwable $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
        Response::redirect('/settings/system/analytics');
    }
}
