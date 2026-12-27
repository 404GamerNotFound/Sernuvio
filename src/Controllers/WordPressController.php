<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\VhostManager;
use Sernuvio\Core\View;
use Sernuvio\Core\VulnDb;
use Sernuvio\Core\WordPress;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * WordPress an einer Webseite und über alle Webseiten hinweg.
 *
 * Je Webseite die Seite /websites/{id}/wordpress (Mechanik aus
 * PackageController), dazu die Übersicht /wordpress mit Sammelaktionen.
 * Die Übersicht zeigt nur Webseiten, die das Konto bedienen darf; die
 * Sammelaktion prüft jede Webseite einzeln noch einmal.
 */
final class WordPressController extends PackageController
{
    protected static function manager(): string
    {
        return WordPress::class;
    }

    protected static function name(): string
    {
        return 'wordpress';
    }

    /** @return array<string, mixed> */
    protected static function extra(): array
    {
        $teile = array_values(array_intersect(self::list('parts'), ['core', 'plugins', 'themes']));

        return [
            'parts' => $teile,
            'smart' => Input::bool('smart'),
            'minor' => Input::bool('minor'),
            'salts' => Input::bool('salts'),
            'from' => strtolower(Input::text('from')),
            'to' => strtolower(Input::text('to')),
            'snapshot' => Input::text('snapshot'),
            'activate' => Input::bool('activate'),
        ];
    }

    /** @return list<string> */
    private static function list(string $schluessel): array
    {
        $werte = $_POST[$schluessel] ?? [];

        return is_array($werte) ? array_values(array_filter($werte, 'is_string')) : [];
    }

    protected static function viewData(array $website, array $stand): array
    {
        $info = is_array($stand['info'] ?? null) ? $stand['info'] : [];

        return [
            'summary' => WordPress::summary($info),
            'checks' => WordPress::checks($info),
            'fixable' => WordPress::fixable($info),
            'cronActive' => WordPress::cronActive($website),
            'snapshots' => WordPress::snapshots((int) $website['id']),
            'vulnerabilities' => VulnDb::findings($info),
            'vulndbReady' => VulnDb::configured(),
        ];
    }

    /**
     * Einen Vorgang anstoßen. Wie im Elternteil, nur dass Plugins und Themes
     * als Häkchen kommen und nicht als Textfeld.
     */
    public function run(array $params = []): void
    {
        $website = $this->website($params);
        // Häkchen aus den Tabellen, dazu ein Textfeld (Installieren: Slugs durch Leerzeichen)
        $pakete = array_values(array_unique(array_merge(self::list('slugs'), array_values(array_filter(
            preg_split('/[\s,]+/', strtolower(Input::text('packages'))) ?: [], static fn (string $w): bool => $w !== ''
        )))));

        try {
            WordPress::queue($website, Input::text('action'), $pakete, static::extra());
            AuditLog::record('wordpress_job', (string) $website['domain'],
                trim(Input::text('action') . ' ' . implode(',', array_slice($pakete, 0, 20))));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }

        Response::redirect($this->back($website));
    }

    /** Gemeldete Punkte beheben: einen (check) oder alle auf einmal. */
    public function fix(array $params = []): void
    {
        $website = $this->website($params);
        $punkt = Input::text('check');

        try {
            $ergebnis = WordPress::fix($website, $punkt === '' ? [] : [$punkt]);
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
            Response::redirect($this->back($website));
        }

        AuditLog::record('wordpress_job', (string) $website['domain'], 'wp-fix ' . ($punkt === '' ? 'all' : $punkt));
        Flash::set('success', t($ergebnis['queued'] ? 'wordpress.fix_started' : 'wordpress.saved'));
        if ($ergebnis['webserver']) {
            VhostManager::refreshWithFlash($website, 'wordpress.not_managed');
        }

        Response::redirect($this->back($website));
    }

    /** Webserver-Härtung, automatische Aktualisierungen. */
    public function settings(array $params = []): void
    {
        $website = $this->website($params);

        try {
            $webserver = WordPress::saveSettings($website, Input::bool('harden'), Input::bool('xmlrpc'),
                Input::text('auto_update'), Input::bool('smart'));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
            Response::redirect($this->back($website));
        }

        AuditLog::record('wordpress_settings', (string) $website['domain'],
            Input::text('auto_update') . (Input::bool('harden') ? ' harden' : '') . (Input::bool('xmlrpc') ? ' xmlrpc' : ''));
        Flash::set('success', t('wordpress.saved'));

        if ($webserver) {
            VhostManager::refreshWithFlash($website, 'wordpress.not_managed');
        }

        Response::redirect($this->back($website));
    }

    /**
     * Ins WordPress-Backend, mit einem Klick: Einmal-Link holen und dorthin.
     *
     * Zeigt die gespeicherte Adresse von WordPress auf einen Namen, der nicht
     * zu dieser Webseite gehört, geht es über die Domain selbst — das Panel
     * leitet nur zu eigenen Namen weiter.
     */
    public function login(array $params = []): void
    {
        $website = $this->website($params);

        try {
            $link = WordPress::loginLink($website);
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
            Response::redirect($this->back($website));
        }

        $erlaubt = WordPress::loginHosts($website);
        $host = strtolower((string) parse_url($link['url'], PHP_URL_HOST));
        $url = $link['url'];
        if (!in_array($host, $erlaubt, true)) {
            $pfad = (string) parse_url($url, PHP_URL_PATH) . '?' . (string) parse_url($url, PHP_URL_QUERY);
            $url = ((bool) $website['ssl_enabled'] ? 'https://' : 'http://') . $website['domain'] . $pfad;
        }

        AuditLog::record('wordpress_login', (string) $website['domain'], $link['user']);
        Response::toWebsite($url, $erlaubt);
    }

    /** wp-cron übernehmen oder zurückgeben. */
    public function cron(array $params = []): void
    {
        $website = $this->website($params);
        $an = Input::bool('enable');

        try {
            WordPress::cronTakeover($website, $an);
            AuditLog::record('wordpress_cron', (string) $website['domain'], $an ? 'on' : 'off');
            Flash::set('success', t($an ? 'wordpress.cron_taken' : 'wordpress.cron_returned'));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }

        Response::redirect($this->back($website));
    }

    // --- Übersicht über alle Webseiten -------------------------------------

    /** @return list<array<string, mixed>> */
    private function visibleWebsites(): array
    {
        $repo = new WebsiteRepository();

        return Auth::isAdmin() ? $repo->all() : $repo->ownedBy((int) Auth::id());
    }

    public function overview(): void
    {
        $liste = WordPress::overview($this->visibleWebsites());

        View::render('wordpress/overview', [
            'title' => t('wordpress.overview_title'),
            'breadcrumb' => [['label' => t('wordpress.overview_title')]],
            'sites' => $liste,
            'ready' => WordPress::available(),
        ]);
    }

    /** Sammelaktion: prüfen oder aktualisieren, für die ausgewählten Webseiten. */
    public function bulk(): void
    {
        $gewaehlt = array_map('intval', self::list('ids'));
        $webseiten = array_values(array_filter($this->visibleWebsites(),
            static fn (array $w): bool => in_array((int) $w['id'], $gewaehlt, true) && WordPress::allowedOnWebsite($w)));

        $aktion = Input::text('bulk');
        [$vorgang, $extra] = match ($aktion) {
            'scan' => ['wp-scan', []],
            'verify' => ['wp-verify', []],
            'update' => ['wp-update', ['parts' => ['core', 'plugins', 'themes'], 'smart' => true]],
            'update-plugins' => ['wp-update', ['parts' => ['plugins'], 'smart' => true]],
            'harden' => ['wp-harden', []],
            default => [null, []],
        };

        if ($vorgang === null || $webseiten === []) {
            Flash::set('error', t('wordpress.bulk_none'));
            Response::redirect('/wordpress');
        }

        $ergebnis = WordPress::bulk($webseiten, $vorgang, $extra);
        AuditLog::record('wordpress_bulk', '', $aktion . ' ' . $ergebnis['queued']);
        Flash::set('success', t('wordpress.bulk_done', $ergebnis));
        Response::redirect('/wordpress');
    }
}
