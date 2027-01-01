<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Controllers\ApiError;
use Sernuvio\Repositories\ApiTokenRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Brücke zwischen der App und den Aktionen der Oberfläche (`/api/v1/panel/…`).
 *
 * Statt jede Aktion für die App ein zweites Mal zu bauen, läuft hier derselbe
 * Weg wie im Browser: Router, Controller, dessen Prüfungen und Meldungen. Nur
 * das Ende ist anders. Eine Weiterleitung wird zur Meldung, eine Seite zur
 * Bildschirmbeschreibung (AppScreens), eine Datei bleibt eine Datei. Damit gelten
 * für die App immer genau die Rechte und Grenzen der Oberfläche.
 *
 * DREI GRENZEN:
 * - Erreichbar ist nur, was in SCREENS, ACTIONS und FILES steht. Absichtlich
 *   nicht dabei: Anmeldung, Zwei-Faktor-Einrichtung, API-Schlüssel, Terminal,
 *   SSH, Cluster, Umzug, Zugangsdaten fremder Dienste, Webhooks.
 * - Nur für App-Schlüssel (`kind = app`). Die entstehen durch eine Anmeldung mit
 *   Passwort und zweitem Faktor und enden mit dem Passwortwechsel. Ein von Hand
 *   angelegter Schlüssel (Skripte, MCP) soll keine Konten anlegen und keine
 *   Passwörter anzeigen können.
 * - Eine Seite geht nie als Ganzes hinaus. AppScreens nennt jedes Feld einzeln.
 */
final class AppBridge
{
    /** Seite der Oberfläche → Methode in AppScreens. */
    public const SCREENS = [
        '/account' => 'account',
        '/billing' => 'billing',
        '/websites' => 'websites',
        '/websites/discover' => 'discover',
        '/websites/{id}' => 'website',
        '/websites/{id}/copy' => 'copy',
        '/websites/{id}/backups/{backup}/browse' => 'backupBrowse',
        '/websites/{id}/cron/{task}/runs' => 'cronRuns',
        '/websites/{id}/hosting/cron/{task}/runs' => 'cronRuns',
        '/websites/{id}/logs/stats' => 'logStats',
        '/websites/{id}/hosting/logs/stats' => 'logStats',
        '/websites/{id}/statistik' => 'analytics',
        '/websites/{id}/sqlite/{db}' => 'sqlite',
        '/websites/{id}/composer' => 'composer',
        '/websites/{id}/python' => 'python',
        '/websites/{id}/nodejs' => 'nodejs',
        '/websites/{id}/phpapp' => 'phpapp',
        '/websites/{id}/docker' => 'docker',
        '/websites/{id}/wordpress' => 'wordpress',
        '/websites/{id}/malware' => 'malware',
        '/cron' => 'cronOverview',
        '/credentials' => 'credentials',
        '/dns' => 'dns',
        '/mail' => 'mail',
        '/mail/queue' => 'mailQueue',
        '/mail/log' => 'mailLog',
        '/users' => 'users',
        '/users/{id}' => 'user',
        '/plans' => 'plans',
        '/plans/{id}' => 'plan',
        '/games' => 'games',
        '/games/new' => 'gameNew',
        '/games/eggs' => 'gameEggs',
        '/games/eggs/{nest}/{egg}' => 'gameEgg',
        '/games/{id}' => 'game',
        '/steam' => 'steam',
        '/steam/new' => 'steamNew',
        '/steam/{id}' => 'steamServer',
        '/vms' => 'vms',
        '/vms/{id}' => 'vm',
        '/servers' => 'servers',
        '/settings' => 'settings',
        '/settings/options' => 'options',
        '/settings/protection' => 'protection',
        '/settings/server-backup' => 'serverBackup',
        '/settings/php' => 'php',
        '/settings/system' => 'system',
        '/settings/system/ports' => 'ports',
        '/settings/system/docker' => 'containers',
        '/containers' => 'containers',
        '/containers/new' => 'containerNew',
        '/containers/other' => 'containerOther',
        '/containers/{id}' => 'container',
        '/settings/update' => 'update',
        '/settings/themes' => 'themes',
        '/settings/license' => 'license',
        '/settings/licenses' => 'licenses',
        '/settings/system/plugins' => 'plugins',
        '/settings/system/plugins/{plugin}' => 'plugin',
        '/settings/system/firewall' => 'firewall',
        '/settings/system/security' => 'security',
        '/settings/system/notifications' => 'notifications',
    ];

    /** Schreibende Adressen der Oberfläche, die die App aufrufen darf. */
    public const ACTIONS = [
        '/account/profile', '/account/password',
        '/account/sessions/revoke-others', '/account/sessions/{session}/revoke',
        '/websites', '/websites/discover', '/websites/{id}/copy', '/websites/{id}/delete', '/websites/{id}/rename',
        '/websites/{id}/hosting/retry', '/websites/{id}/hosting/delete', '/websites/{id}/cms/retry',
        '/websites/{id}/settings', '/websites/{id}/php-runtime', '/websites/{id}/owner',
        '/websites/{id}/vhost/write', '/websites/{id}/vhost/apply', '/websites/{id}/vhost/manage',
        '/websites/{id}/subdomains', '/websites/{id}/screenshot/refresh', '/websites/{id}/ssl/wildcard', '/websites/{id}/ssl/auto',
        '/websites/{id}/ssl/upload', '/websites/{id}/ssl/remove-own',
        '/websites/{id}/databases', '/websites/{id}/sqlite-databases', '/websites/{id}/sqlite/{db}/delete',
        '/websites/{id}/sqlite/{db}/query', '/websites/{id}/sqlite/{db}/row', '/websites/{id}/sqlite/{db}/row/delete',
        '/websites/{id}/hosting/databases',
        '/websites/{id}/postgres', '/postgres/{id}/connection', '/postgres/{id}/password', '/postgres/{id}/delete',
        '/databases/{id}/import', '/databases/{id}/delete', '/databases/{id}/users',
        '/databases/users/{userId}/reveal', '/databases/users/{userId}/password', '/databases/users/{userId}/delete',
        '/websites/{id}/files/upload', '/websites/{id}/hosting/files',
        '/websites/{id}/logs/clear', '/websites/{id}/hosting/logs/clear',
        '/websites/{id}/cron', '/websites/{id}/cron/{task}', '/websites/{id}/cron/{task}/toggle',
        '/websites/{id}/cron/{task}/run', '/websites/{id}/cron/{task}/delete',
        '/websites/{id}/hosting/cron', '/websites/{id}/hosting/cron/{task}', '/websites/{id}/hosting/cron/{task}/toggle',
        '/websites/{id}/hosting/cron/{task}/run', '/websites/{id}/hosting/cron/{task}/delete',
        '/websites/{id}/git', '/websites/{id}/git/key', '/websites/{id}/git/probe', '/websites/{id}/git/pull',
        '/websites/{id}/git/fetch', '/websites/{id}/git/deploy', '/websites/{id}/git/delete',
        '/websites/{id}/git/webhook', '/websites/{id}/git/composer',
        '/websites/{id}/hosting/git', '/websites/{id}/hosting/git/key', '/websites/{id}/hosting/git/probe',
        '/websites/{id}/hosting/git/pull', '/websites/{id}/hosting/git/fetch', '/websites/{id}/hosting/git/deploy',
        '/websites/{id}/hosting/git/delete', '/websites/{id}/hosting/git/webhook', '/websites/{id}/hosting/git/composer',
        '/websites/{id}/php', '/websites/{id}/php/reset',
        '/websites/{id}/protected', '/websites/{id}/protected/{dir}', '/websites/{id}/protected/{dir}/delete',
        '/websites/{id}/protected/{dir}/users', '/websites/{id}/protected/{dir}/users/{user}/password',
        '/websites/{id}/protected/{dir}/users/{user}/delete',
        '/websites/{id}/hosting/protected', '/websites/{id}/hosting/protected/{dir}',
        '/websites/{id}/hosting/protected/{dir}/delete', '/websites/{id}/hosting/protected/{dir}/users',
        '/websites/{id}/hosting/protected/{dir}/users/{user}/password',
        '/websites/{id}/hosting/protected/{dir}/users/{user}/delete',
        '/websites/{id}/routing/redirects', '/websites/{id}/routing/redirects/{redirect}/delete',
        '/websites/{id}/routing/hotlink', '/websites/{id}/routing/error-pages/{code}',
        '/websites/{id}/routing/error-pages/{code}/delete',
        '/websites/{id}/hosting/routing/redirects', '/websites/{id}/hosting/routing/redirects/{redirect}/delete',
        '/websites/{id}/hosting/routing/hotlink', '/websites/{id}/hosting/routing/error-pages/{code}',
        '/websites/{id}/hosting/routing/error-pages/{code}/delete',
        '/websites/{id}/blocking', '/websites/{id}/headers',
        '/websites/{id}/quotas', '/websites/{id}/quotas/measure',
        '/websites/{id}/backups', '/websites/{id}/backups/schedule',
        '/websites/{id}/backups/{backup}/restore', '/websites/{id}/backups/{backup}/restore-selected',
        '/websites/{id}/backups/{backup}/delete',
        '/websites/{id}/hosting/backups', '/websites/{id}/hosting/backups/schedule',
        '/websites/{id}/hosting/backups/{backup}/restore', '/websites/{id}/hosting/backups/{backup}/delete',
        '/websites/{id}/composer/run', '/websites/{id}/composer/forget',
        '/websites/{id}/python/run', '/websites/{id}/python/forget',
        '/websites/{id}/nodejs/run', '/websites/{id}/nodejs/forget', '/websites/{id}/nodejs/config',
        '/websites/{id}/nodejs/service',
        '/websites/{id}/phpapp/run', '/websites/{id}/phpapp/forget', '/websites/{id}/phpapp/settings',
        '/websites/{id}/phpapp/restart', '/websites/{id}/phpapp/webroot',
        '/websites/{id}/docker/app', '/websites/{id}/docker/config', '/websites/{id}/docker/service',
        '/websites/{id}/wordpress/run', '/websites/{id}/wordpress/settings', '/websites/{id}/wordpress/cron',
        '/websites/{id}/wordpress/login', '/websites/{id}/wordpress/fix',
        '/websites/{id}/malware/run', '/websites/{id}/malware/quarantine', '/websites/{id}/malware/restore',
        '/websites/{id}/malware/schedule', '/websites/{id}/malware/purge', '/websites/{id}/malware/ignore',
        '/websites/{id}/ftp', '/websites/{id}/ftp/{account}/password', '/websites/{id}/ftp/{account}/delete', '/credentials/ftp-setup',
        '/credentials', '/credentials/{id}/reveal', '/credentials/{id}/update', '/credentials/{id}/delete',
        '/dns/zones', '/dns/zones/delete', '/dns/vorlagen', '/dns/dnssec', '/dns/secondary',
        '/mail/lists', '/mail/lists/delete', '/mail/accounts/fetch',
        '/mail/domains', '/mail/domains/delete', '/mail/domains/settings', '/mail/accounts/settings',
        '/mail/queue/flush', '/mail/queue/delete', '/settings/server-backup/run',
        '/customers/{id}/suspend', '/users', '/users/{id}/password', '/users/{id}/delete', '/users/{id}/plan', '/users/{id}/features',
        '/users/{id}/game-limits', '/users/{id}/vm-limits', '/users/{id}/mail-limits', '/users/{id}/hosting-server',
        '/users/{id}/access', '/users/{id}/access/{credentialId}/revoke',
        '/users/{id}/subscription', '/users/{id}/subscription/cancel', '/users/{id}/subscription/resume',
        '/users/{id}/invoices', '/invoices/{id}/settle', '/invoices/{id}/void',
        '/plans', '/plans/{id}', '/plans/{id}/delete',
        '/vms', '/vms/setup', '/vms/{id}/power', '/vms/{id}/size', '/vms/{id}/rebuild', '/vms/{id}/password', '/vms/{id}/snapshots', '/vms/{id}/snapshots/auto',
        '/vms/{id}/ports', '/vms/{id}/ports/delete', '/vms/{id}/delete',
        '/containers', '/containers/setup', '/containers/prune', '/containers/other', '/containers/{id}', '/containers/{id}/power', '/containers/{id}/delete',
        '/steam', '/steam/setup', '/steam/{id}', '/steam/{id}/power', '/steam/{id}/send', '/steam/{id}/file', '/steam/{id}/delete',
        '/games/create', '/games/retry', '/games/{id}/power', '/games/{id}/command', '/games/{id}/files',
        '/games/{id}/backup', '/games/{id}/variable', '/games/{id}/network', '/games/{id}/schedule',
        '/games/{id}/settings', '/games/{id}/delete', '/games/{id}/download',
        '/settings/options', '/settings/protection/fail2ban', '/settings/protection/unban', '/settings/protection/updates',
        '/settings/update/panel', '/settings/update/panel/check', '/settings/update/nodes', '/settings/update/cancel', '/settings/update/check', '/settings/update/upgrade',
        '/settings/themes', '/settings/themes/activate', '/settings/themes/custom', '/settings/themes/{theme}/refresh', '/settings/themes/{theme}/delete',
        '/settings/system/plugins/{plugin}', '/settings/system/plugins/{plugin}/toggle', '/servers/{id}/certificate',
        '/settings/php/install', '/settings/php/source', '/settings/system/composer', '/settings/system/ports',
        '/settings/system/firewall', '/settings/system/firewall/{rule}/delete',
        '/settings/system/security', '/settings/system/notifications', '/settings/system/notifications/test',
    ];

    /** Dateien zum Herunterladen. */
    public const FILES = [
        '/websites/{id}/files/download', '/websites/{id}/files/zip', '/websites/{id}/hosting/download',
        '/websites/{id}/backups/{backup}/download', '/websites/{id}/hosting/backups/{backup}/download',
        '/websites/{id}/logs/rotated', '/websites/{id}/hosting/logs/rotated',
        '/websites/{id}/sqlite/{db}/download', '/databases/{id}/export', '/postgres/{id}/export',
    ];

    private static bool $active = false;
    private static string $method = 'GET';
    private static string $path = '';
    private static int $tokenId = 0;

    public static function active(): bool
    {
        return self::$active;
    }

    /** Darf die App diese Adresse aufrufen? */
    public static function allows(string $method, string $path): bool
    {
        $muster = $method === 'POST' ? self::ACTIONS : [...array_keys(self::SCREENS), ...self::FILES];
        foreach ($muster as $eines) {
            if (self::matches($eines, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Eine Adresse der Oberfläche für die App ausführen. Endet immer mit einer
     * Antwort; das Konto hat ApiController vorher gesetzt (Auth::actAs).
     *
     * @param array<string, mixed> $body  JSON-Rumpf; bei einem Datei-Upload leer, dann gilt $_POST
     * @param array<string, mixed> $token
     */
    public static function run(string $method, string $path, array $body, array $token): never
    {
        if (($token['kind'] ?? '') !== 'app') {
            throw new ApiError(403, 'app_only', t('app.app_only'));
        }
        if (!self::allows($method, $path)) {
            throw new ApiError(404, 'not_found', 'Unknown endpoint.');
        }
        $path = self::hostedFiles($method, $path);

        if ($method === 'POST' && !str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data')) {
            $_POST = self::fields($body);
        }
        // Ohne PHP-Sitzung: was ein Controller hineinlegt, gilt nur für diese Anfrage
        $_SESSION = [];
        // Einige Aktionen antworten je nach Accept-Kopf mit JSON statt mit einer Weiterleitung
        $_SERVER['HTTP_ACCEPT'] = 'text/html';

        self::$active = true;
        self::$method = $method;
        self::$path = $path;
        self::$tokenId = (int) ($token['id'] ?? 0);

        App::router()->dispatch($method, $path, false);

        // Eine Weiterleitung zum Spielhost setzt der Controller selbst (kurzlebiger Download)
        foreach (headers_list() as $kopf) {
            if (stripos($kopf, 'Location: https://') === 0) {
                header_remove('Location');
                self::finish('', substr($kopf, 10));
            }
        }
        self::finish('');
    }

    /** Ende einer Aktion: aus den Meldungen der Oberfläche wird die Antwort. */
    public static function finish(string $location, string $url = ''): never
    {
        $gut = $schlecht = [];
        foreach (Flash::pull() as $meldung) {
            if (in_array($meldung['type'], ['error', 'danger'], true)) {
                $schlecht[] = $meldung['message'];
            } elseif ($meldung['type'] === 'output') {
                // Gehört zur Meldung davor
                if ($schlecht !== []) {
                    $schlecht[] = $meldung['message'];
                }
            } else {
                $gut[] = $meldung['message'];
            }
        }
        if ($schlecht !== []) {
            self::emit(409, ['error' => ['code' => 'rejected', 'message' => implode("\n", [...$gut, ...$schlecht])]]);
        }
        // Ein Bildschirm oder eine Datei endet nie mit einer Weiterleitung ohne Grund
        if (self::$method === 'GET') {
            self::emit(404, ['error' => ['code' => 'not_found', 'message' => $gut === [] ? t('error.404') : implode("\n", $gut)]]);
        }
        // Das Passwort wurde in dieser App geändert: sie bleibt angemeldet, wie im Browser die eigene Sitzung
        if (self::$path === '/account/password') {
            (new ApiTokenRepository())->refreshSessionVersion(self::$tokenId);
        }

        $daten = ['message' => implode("\n", $gut)];
        if ($url !== '') {
            $daten['url'] = $url;
        }
        if (self::$path === '/websites' && preg_match('#^/websites/(\d+)#', $location, $treffer) === 1) {
            $daten['website_id'] = (int) $treffer[1];
        }
        self::emit(200, ['data' => $daten]);
    }

    /** @param array<string, mixed> $data Werte, die die Vorlage bekommen hätte */
    public static function view(string $template, array $data): never
    {
        if ($template === 'error') {
            $status = (int) ($data['code'] ?? 404);
            self::emit($status >= 400 && $status < 600 ? $status : 404,
                ['error' => ['code' => $status === 403 ? 'forbidden' : 'not_found', 'message' => (string) ($data['message'] ?? '')]]);
        }
        if (self::$method === 'POST') {
            // Zugangsdaten erscheinen nach der Aktion als eigener Bildschirm
            if (in_array($template, ['databases/reveal', 'credentials/reveal'], true)) {
                self::emit(200, ['data' => ['message' => '', 'screen' => AppScreens::reveal($template, $data)]]);
            }
            // SQL antwortet auf derselben Seite: das Ergebnis wird ein eigener Bildschirm
            if ($template === 'databases/sqlite') {
                $fehler = (string) ($data['state']['queryError'] ?? $data['error'] ?? '');
                $fehler === '' ? self::emit(200, ['data' => ['message' => '', 'screen' => AppScreens::sqliteResult($data)]])
                    : self::emit(409, ['error' => ['code' => 'rejected', 'message' => $fehler]]);
            }
            if ($template === 'settings/options') {
                self::emit(409, ['error' => ['code' => 'rejected', 'message' => t('options.invalid') . "\n"
                    . implode("\n", array_map(static fn (string $key): string => t('options.' . $key), $data['invalid'] ?? []))]]);
            }
            self::finish('');
        }
        foreach (self::SCREENS as $muster => $methode) {
            if (self::matches($muster, self::$path)) {
                self::emit(200, ['data' => AppScreens::$methode($data, self::$path)]);
            }
        }
        self::emit(404, ['error' => ['code' => 'not_found', 'message' => t('error.404')]]);
    }

    /** @param array<string, mixed>|list<mixed> $daten */
    public static function json(array $daten, int $status): never
    {
        self::emit($status, $status >= 400
            ? ['error' => ['code' => 'rejected', 'message' => (string) ($daten['error'] ?? '')]] : ['data' => $daten]);
    }

    /**
     * Felder des Rumpfs in die Form eines abgesendeten Formulars: Zahlen als Text,
     * ein ausgeschalteter Schalter fehlt, `o[schlüssel]` wird zum Feld im Feld.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function fields(array $body): array
    {
        $aus = [];
        foreach ($body as $name => $wert) {
            $name = (string) $name;
            $verschachtelt = preg_match('/^([a-z_]+)\[([^\[\]]+)\]$/D', $name, $teile) === 1;
            if (is_bool($wert)) {
                if (!$wert) {
                    continue;
                }
                $wert = '1';
            } elseif (is_int($wert) || is_float($wert)) {
                $wert = (string) $wert;
            } elseif (is_array($wert)) {
                $wert = array_values(array_map(strval(...), array_filter($wert, is_scalar(...))));
            } elseif (!is_string($wert)) {
                continue;
            }
            if ($verschachtelt) {
                if (!is_array($aus[$teile[1]] ?? [])) {
                    continue;
                }
                $aus[$teile[1]][$teile[2]] = $wert;
            } else {
                $aus[$name] = $wert;
            }
        }

        return $aus;
    }

    /**
     * Die App kennt für Dateien nur den lokalen Weg. Liegt die Webseite auf einem
     * Knoten oder ist sie nur vorbereitet, heißt dieselbe Aktion anders.
     */
    private static function hostedFiles(string $method, string $path): string
    {
        if (preg_match('#^/websites/(\d+)/files/(upload|download|zip)$#D', $path, $teile) !== 1) {
            return $path;
        }
        $website = (new WebsiteRepository())->find((int) $teile[1]);
        if ($website === null || !HostedSite::needsRemoteView($website)) {
            return $path;
        }
        if ($method === 'GET') {
            if ($teile[2] === 'zip') {
                $_GET['zip'] = '1';
            }

            return '/websites/' . $teile[1] . '/hosting/download';
        }
        $_POST['operation'] = 'upload';
        $_POST['folder'] = $_POST['path'] ?? '';
        $datei = $_FILES['files'] ?? [];
        $_FILES['upload'] = array_map(static fn (mixed $wert): mixed => is_array($wert) ? ($wert[0] ?? null) : $wert, $datei);

        return '/websites/' . $teile[1] . '/hosting/files';
    }

    private static function matches(string $muster, string $path): bool
    {
        return preg_match('#^' . preg_replace('#\{\w+\}#', '[^/]+', $muster) . '$#D', $path) === 1;
    }

    /** @param array<string, mixed> $payload */
    private static function emit(int $status, array $payload): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
