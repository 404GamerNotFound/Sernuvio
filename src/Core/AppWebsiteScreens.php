<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\WebsiteRepository;

/**
 * Bildschirme der App rund um eine Webseite. Ein Abschnitt der Detailseite ist
 * ein eigener Bildschirm (`?tab=…`), wie die Reiter im Browser. Liegt die
 * Webseite auf einem Hosting-Knoten, kommen dieselben Werte unter `hosted`, und
 * die Aktionen laufen über `/websites/{id}/hosting/…`.
 */
trait AppWebsiteScreens
{
    public static function websites(array $d, string $path): array
    {
        $admin = Auth::isAdmin();
        $zeilen = [];
        foreach ($d['websites'] ?? [] as $w) {
            $zeilen[] = self::link((string) $w['domain'], '/websites/' . (int) $w['id'], 'globe', (string) $w['name'],
                ($w['status'] ?? '') === 'active' ? '' : t('website.status_suspended'), 'warn');
        }
        $anlegen = null;
        if ($d['canCreate'] ?? false) {
            $starter = ['empty' => t('cms.empty')];
            foreach ((array) ($d['cmsAvailable'] ?? []) as $cms) {
                $starter[$cms] = (string) (CmsCatalog::entries()[$cms]['name'] ?? $cms);
            }
            $besitzer = ['0' => t('website.owner_none')];
            foreach ($d['accounts'] ?? [] as $konto) {
                $besitzer[(string) (int) $konto['id']] = (string) $konto['name'] . ' · ' . (string) $konto['email'];
            }
            $anlegen = self::act(t('websites.add'), '/websites', [], [
                self::field('domain', t('websites.domain'), 'url', required: true),
                self::field('name', t('websites.name'), required: true),
                count($starter) > 1 ? self::field('starter', t('cms.starter'), 'select', 'empty', options: $starter) : null,
                $admin ? self::field('owner_id', t('website.owner'), 'select', '0', options: $besitzer) : null,
                ...(count($starter) > 1 ? [
                    self::field('cms_username', t('app.cms_username'), hint: t('app.cms_hint')),
                    self::field('cms_email', t('app.cms_email'), 'email'),
                    self::field('cms_password', t('app.cms_password'), 'secure'),
                ] : []),
                ($d['allowCustomDocroot'] ?? false)
                    ? self::field('document_root', t('websites.document_root_custom'), 'code', hint: t('websites.document_root_custom_hint')) : null,
            ], icon: 'add');
            if (count($starter) === 1 && $anlegen !== []) {
                $anlegen['values'] = (object) ['starter' => 'empty'];
            }
        }

        return self::screen(t('websites.title'), [
            self::section('', [
                $anlegen === null ? null : self::button($anlegen),
                $admin && ($d['discoveryEnabled'] ?? false) ? self::link(t('discovery.button'), '/websites/discover', 'search') : null,
            ]),
            self::section(t('websites.title'), $zeilen === [] ? [self::text(t('websites.empty'))] : $zeilen),
        ]);
    }

    public static function discover(array $d, string $path): array
    {
        $auswahl = $zeilen = [];
        foreach ($d['sites'] ?? [] as $site) {
            $domain = (string) $site['domain'];
            $auswahl[] = self::field('import[' . $domain . ']', $domain, 'toggle', false, (string) $site['document_root']
                . (($site['root_exists'] ?? true) ? '' : ' · ' . t('discovery.root_missing')));
            $auswahl[] = self::field('manage[' . $domain . ']', t('app.manage_site', ['domain' => $domain]), 'toggle', false);
        }
        if (!($d['ok'] ?? false)) {
            $zeilen[] = self::text(($d['helper'] ?? false) ? t('discovery.failed') . ' ' . (string) $d['error']
                : t('discovery.helper_missing') . ' ' . t('discovery.helper_missing_hint'), 'bad');
        } elseif ($auswahl === []) {
            $zeilen[] = self::text(t('discovery.none_found'));
        }
        foreach ((array) ($d['skipped'] ?? []) as $s) {
            $zeilen[] = self::item($s['name'] !== '' ? $s['name'] : t('discovery.skipped_default'), trim($s['root'] . ' · ' . t('discovery.skip_' . $s['reason']), ' ·'));
        }

        return self::screen(t('discovery.title'), [
            self::section('', [self::text(t('discovery.intro')), ...$zeilen]),
            $auswahl === [] ? null : self::section(t('discovery.new_title'), [], t('discovery.manage_hint'),
                self::act(t('discovery.import'), '/websites/discover', [], $auswahl)),
        ]);
    }

    public static function copy(array $d, string $path): array
    {
        $id = (int) $d['source']['id'];

        return self::screen(t('website_copy.title'), [self::section((string) $d['source']['domain'],
            [self::text(t('website_copy.description'))], t('website_copy.rebind'),
            self::act(t('website_copy.title'), '/websites/' . $id . '/copy', [], [
                self::field('name', t('websites.name'), value: t('website_copy.suggested_name', ['name' => (string) $d['source']['name']])),
                self::field('domain', t('websites.domain'), 'url', required: true),
                ($d['hasDatabases'] ?? false) ? self::field('databases', t('website_copy.databases'), 'toggle', true) : null,
            ]))]);
    }

    public static function website(array $d, string $path): array
    {
        $d['hosted'] ??= [];
        $d['hostedOnly'] ??= false;
        $tab = Input::query('tab');

        return match ($tab) {
            'settings' => self::siteSettings($d),
            'php' => self::sitePhp($d),
            'databases' => $d['hostedOnly'] || $d['hosted'] !== [] ? self::hostedDatabases($d) : self::siteDatabases($d),
            'credentials' => self::siteCredentials($d),
            'cron' => self::siteCron($d),
            'backups' => self::siteBackups($d),
            'git' => self::siteGit($d),
            'protected' => self::siteProtected($d),
            'routing' => self::siteRouting($d),
            'security' => self::siteSecurity($d),
            'usage' => self::siteUsage($d),
            'subdomains' => self::siteSubdomains($d),
            'webserver' => self::siteWebserver($d),
            default => self::siteHub($d),
        };
    }

    /** Werte eines Reiters: auf dem Knoten unter `hosted`, sonst direkt. @return array<string, mixed>|null */
    private static function part(array $d, string $name): ?array
    {
        $wert = $d['hostedOnly'] ? ($d['hosted'][$name] ?? null) : ($d[$name] ?? null);

        return is_array($wert) ? $wert : null;
    }

    private static function siteBase(array $d): string
    {
        return '/websites/' . (int) $d['website']['id'] . ($d['hostedOnly'] ? '/hosting' : '');
    }

    /** Bildschirm für einen Reiter, dessen Werte fehlen. */
    private static function missing(array $d, string $title, string $name): array
    {
        $fehler = (string) ($d['hosted'][$name . 'Error'] ?? '');

        return self::screen($title, [self::section('', [self::text($fehler !== '' ? $fehler : t('app.unavailable'), 'warn')])],
            subtitle: (string) $d['website']['domain']);
    }

    private static function mayOperate(array $d, string $feature): bool
    {
        return FeatureAccess::canOperate($d['website'], $feature);
    }

    private static function siteHub(array $d): array
    {
        $w = $d['website'];
        $id = (int) $w['id'];
        $admin = Auth::isAdmin();
        $entfernt = (bool) $d['hostedOnly'];
        $reiter = $d['hosted']['remoteTabs'] ?? [];
        $eigen = '/websites/' . $id;
        $tab = static fn (string $name, string $text, string $icon, string $detail = '', string $badge = '', string $ton = ''): array
            => self::link($text, $eigen . '?tab=' . $name, $icon, $detail, $badge, $ton);
        // Lokal entscheidet, ob der Controller die Werte geladen hat; auf dem Knoten seine Liste der Reiter
        $da = static fn (string $name): bool => $entfernt ? ($reiter[$name] ?? false) : is_array($d[$name] ?? null);

        $wichtig = count(array_filter($d['security'] ?? [], static fn (array $p): bool => in_array($p['level'], ['high', 'medium'], true)));
        $job = $d['hosted']['cmsJob'] ?? $d['cmsJob'] ?? null;
        $cms = null;
        if (is_array($job) && ($job['state'] ?? '') !== 'installed') {
            $offen = in_array($job['state'] ?? '', ['queued', 'installing'], true);
            $cms = self::section(t('app.cms_install'), [
                self::text($offen ? t('cms.working') : t('app.cms_failed'), $offen ? 'info' : 'bad'),
                $offen ? null : self::button(self::act(t('cms.retry'), $eigen . '/cms/retry', [], [
                    self::field('cms_username', t('app.cms_username'), required: true),
                    self::field('cms_email', t('app.cms_email'), 'email', required: true),
                    self::field('cms_password', t('app.cms_password'), 'secure', required: true),
                ])),
            ]);
        }
        $wartet = (bool) ($d['hosted']['pending'] ?? false);
        $vorschau = (string) ($d['previewUrl'] ?? '');
        $loeschen = $entfernt || $d['hosted'] !== [] ? $eigen . '/hosting/delete' : ($admin ? $eigen . '/delete' : '');
        $werkzeug = static fn (string $pfad, string $name, bool $bereit, string $icon): ?array
            => $bereit ? self::link($name, $eigen . '/' . $pfad, $icon) : null;

        return self::screen((string) $w['name'], [
            self::section('', [
                self::fact(t('websites.domain'), (string) $w['domain']),
                self::fact(t('website.status'), t('website.status_' . $w['status']), $w['status'] === 'active' ? 'ok' : 'warn'),
                self::fact(t('website.php_version'), (string) ($w['php_version'] ?? '') ?: (string) ($d['effectivePhp'] ?? '')),
                ($d['hosted']['node']['name'] ?? '') === '' ? null : self::fact(t('website.fact_server'), (string) $d['hosted']['node']['name']),
                ($d['hosted']['address'] ?? null) === null ? null : self::fact(t('app.dns_target'), (string) $d['hosted']['address'], mono: true),
                $vorschau === '' ? null : ['type' => 'link', 'label' => t('preview.link'), 'path' => '', 'url' => $vorschau,
                    'icon' => 'eye', 'detail' => '', 'badge' => '', 'tone' => ''],
                $loeschen === '' || $wartet ? null : self::button(self::act(t('rename.title'), $eigen . '/rename', [], [
                    self::field('domain', t('rename.new'), hint: t('rename.stays'), required: true),
                    self::field('alias', t('rename.alias', ['domain' => (string) $w['domain']]), 'toggle', true),
                ], icon: 'link')),
                $wartet ? self::button(self::act(t('hosting.retry'), $eigen . '/hosting/retry')) : null,
            ]),
            $cms,
            self::section(t('website.group_files'), [
                $entfernt || $d['hosted'] !== [] || $admin ? $tab('databases', t('website.tab_databases'), 'database') : null,
                $da('backups') ? $tab('backups', t('website.tab_backups'), 'archive') : null,
                !$entfernt && ($admin || ($d['credentials'] ?? []) !== [])
                    ? $tab('credentials', t('nav.credentials'), 'key', badge: (string) count($d['credentials'] ?? [])) : null,
                $da('usage') ? $tab('usage', t('website.tab_usage'), 'chart') : null,
            ]),
            self::section(t('website.group_dev'), [
                !$entfernt && ($admin || $da('phpSettings')) ? $tab('php', t('website.tab_php'), 'code') : null,
                $da('cron') ? $tab('cron', t('website.tab_cron'), 'clock') : null,
                $da('git') ? $tab('git', t('website.tab_git'), 'branch') : null,
                $werkzeug('composer', t('tile.composer'), (bool) ($d['composerReady'] ?? false), 'package'),
                $werkzeug('python', t('tile.python'), (bool) ($d['pythonReady'] ?? false), 'package'),
                $werkzeug('nodejs', t('tile.nodejs'), (bool) ($d['nodeReady'] ?? false), 'app'),
                $werkzeug('phpapp', t('tile.phpapp'), (bool) ($d['phpAppReady'] ?? false), 'app'),
                $werkzeug('docker', t('tile.docker'), (bool) ($d['dockerReady'] ?? false), 'box'),
                $werkzeug('wordpress', t('tile.wordpress'), (bool) ($d['wpReady'] ?? false), 'wordpress'),
            ]),
            self::section(t('website.group_security'), [
                $entfernt || !isset($d['security']) ? null
                    : $tab('security', t('website.tab_security'), 'shield', badge: $wichtig > 0 ? (string) $wichtig : '', ton: 'warn'),
                $da('protected') ? $tab('protected', t('website.tab_protected'), 'lock') : null,
                $da('routing') ? $tab('routing', t('routing.title'), 'redirect') : null,
                $werkzeug('malware', t('tile.malware'), (bool) ($d['malwareReady'] ?? false), 'bug'),
            ]),
            self::section(t('app.group_manage'), [
                $admin && !$entfernt ? $tab('settings', t('website.tab_settings'), 'settings') : null,
                $admin && !$entfernt ? $tab('webserver', t('website.tab_webserver'), 'server') : null,
                ($d['canAddSubdomain'] ?? false) || ($d['subdomains'] ?? []) !== []
                    ? $tab('subdomains', t('subdomain.title'), 'globe', badge: (string) count($d['subdomains'] ?? [])) : null,
                Analytics::available() && (int) ($w['analytics_site_id'] ?? 0) > 0
                    ? self::link(t('website.tab_analytics'), $eigen . '/statistik', 'chart') : null,
                self::logStatsLink($d, $reiter),
                $admin && !$entfernt ? self::link(t('website_copy.title'), $eigen . '/copy', 'copy') : null,
                $loeschen === '' ? null : self::button(self::act(t('app.website_delete'), $loeschen, [], [
                    self::field('confirm', t('db.delete_typed', ['name' => (string) $w['domain']]), hint: t('websites.delete_confirm') . ' ' . t('websites.delete_stays'), required: true),
                ], destructive: true, icon: 'delete')),
            ]),
        ], $cms !== null && in_array($job['state'] ?? '', ['queued', 'installing'], true), (string) $w['domain']);
    }

    private static function logStatsLink(array $d, array $reiter): ?array
    {
        if ($d['hostedOnly'] ? !($reiter['logs'] ?? false) : !($d['logsEnabled'] ?? false)) {
            return null;
        }

        return self::link(t('logs.stats_title'), self::siteBase($d) . '/logs/stats', 'chart');
    }

    private static function siteSettings(array $d): array
    {
        $w = $d['website'];
        $id = (int) $w['id'];
        if (!Auth::isAdmin() || $d['hostedOnly']) {
            return self::missing($d, t('website.tab_settings'), 'settings');
        }
        $besitzer = ['0' => t('website.owner_none')];
        foreach ($d['accounts'] ?? [] as $konto) {
            $besitzer[(string) (int) $konto['id']] = (string) $konto['name'] . ' · ' . (string) $konto['email'];
        }

        return self::screen(t('website.tab_settings'), [
            self::section('', [], '', self::act(t('common.save'), '/websites/' . $id . '/settings', [], [
                self::field('name', t('websites.name'), value: $w['name'], required: true),
                self::field('aliases', t('website.aliases'), 'multiline', $w['aliases'], t('website.aliases_hint')),
                self::field('status', t('website.status'), 'select', $w['status'],
                    options: self::choices(array_values(array_map(strval(...), (array) ($d['statuses'] ?? []))), 'website.status_')),
                self::field('ssl_enabled', t('website.ssl'), 'toggle', $w['ssl_enabled']),
                self::field('vhost_managed', t('website.vhost_managed', ['server' => (string) ($d['webserver'] ?? '')]), 'toggle', $w['vhost_managed'], t('website.vhost_managed_hint')),
                self::field('waf_mode', t('website.waf'), 'select', Waf::normalize($w['waf_mode'] ?? 'off'), t('website.waf_hint'),
                    self::choices(['off', 'detect', 'block'], 'website.waf_')),
                self::field('document_root', t('websites.document_root'), 'code', $w['document_root'], t('website.document_root_hint_reset') . ' ' . (string) ($d['defaultDocumentRoot'] ?? '')),
            ])),
            self::section(t('website.owner'), [], t('website.owner_hint'), self::act(t('common.save'), '/websites/' . $id . '/owner', [], [
                self::field('owner_id', t('website.owner'), 'select', (string) (int) ($w['owner_id'] ?? 0), options: $besitzer),
            ])),
        ], subtitle: (string) $w['domain']);
    }

    private static function siteWebserver(array $d): array
    {
        $w = $d['website'];
        $vhost = $d['vhost'] ?? null;
        if (!is_array($vhost)) {
            return self::missing($d, t('website.tab_webserver'), 'vhost');
        }
        $base = '/websites/' . (int) $w['id'] . '/vhost/';
        $verwaltet = (bool) $w['vhost_managed'];
        $ton = match ($vhost['status']) {
            VhostManager::STATUS_CURRENT => 'ok',
            default => 'warn',
        };

        return self::screen(t('website.tab_webserver'), [
            self::section('', [
                self::fact(t('app.webserver'), (string) ($d['webserver'] ?? '')),
                self::fact(t('website.vhost_managed', ['server' => (string) ($d['webserver'] ?? '')]), self::yesNo($verwaltet), $verwaltet ? 'ok' : 'warn'),
                self::fact(t('website.status'), t('vhost.state_' . $vhost['status']), $ton),
                self::text((string) ($vhost['error'] ?? ''), 'bad'),
                ($vhost['certificate']['state'] ?? '') === 'missing'
                    ? self::text(t('vhost.certificate_missing') . ' ' . (string) $vhost['certificate']['path'], 'warn') : null,
                ($vhost['socket']['state'] ?? '') === 'missing'
                    ? self::text(t('vhost.socket_missing') . ' ' . (string) $vhost['socket']['path'], 'warn') : null,
            ], $verwaltet ? t('vhost.explain') : t('vhost.unmanaged_hint')),
            self::section('', $verwaltet ? [
                self::button(self::act(t('vhost.write'), $base . 'write')),
                self::button(self::act(t('vhost.apply'), $base . 'apply', confirm: t('vhost.apply_confirm'))),
            ] : [self::button(self::act(t('app.vhost_manage'), $base . 'manage', confirm: t('app.vhost_manage_confirm')))]),
            self::section(t('vhost.config_for', ['server' => (string) ($d['webserver'] ?? '')]), [self::log((string) $vhost['config'])]),
        ], subtitle: (string) $w['domain']);
    }

    private static function sitePhp(array $d): array
    {
        $w = $d['website'];
        $base = '/websites/' . (int) $w['id'];
        $laufzeit = $einstellungen = null;
        if (Auth::isAdmin() && !$d['hostedOnly']) {
            $isoliert = SiteIsolation::enabled($w);
            $versionen = ['' => t('common.not_set')];
            foreach ($d['phpVersions'] ?? [] as $version => $da) {
                $versionen[(string) $version] = 'PHP ' . $version . ($da ? '' : ' · ' . t('app.not_installed'));
            }
            $laufzeit = self::section(t('website.php_runtime'), [
                self::fact(t('website.php_version'), (string) ($w['php_version'] ?? '') ?: t('tile.php_effective', ['version' => (string) ($d['effectivePhp'] ?? '')])),
            ], $isoliert ? t('isolation.fixed_settings') : t('fpm.hint'), $isoliert ? null
                : self::act(t('common.save'), $base . '/php-runtime', [], [
                    self::field('php_version', t('website.php_version'), 'select', $w['php_version'] ?? '', options: $versionen),
                    self::field('fpm_pool', t('fpm.label'), 'toggle', $w['fpm_pool'] ?? false),
                ]));
        }
        $php = $d['phpSettings'] ?? null;
        if (is_array($php)) {
            $felder = [];
            foreach ($php['allowed'] as $name => $regel) {
                $feld = str_replace('.', '_', $name);
                $wert = (string) ($php['values'][$name] ?? '');
                $vorgabe = t('php_settings.server_default', ['value' => (string) $regel['default']]);
                $felder[] = $regel['type'] === 'bool'
                    ? self::field($feld, $name, 'select', $wert, t('php_settings.' . $feld), ['' => $vorgabe, 'On' => 'On', 'Off' => 'Off'])
                    : self::field($feld, $name, 'text', $wert, t('php_settings.' . $feld) . ' · ' . $vorgabe);
            }
            $darf = self::mayOperate($d, 'php');
            $einstellungen = self::section(t('php_settings.title'), $darf ? [
                self::button(self::act(t('php_settings.reset'), $base . '/php/reset', confirm: t('php_settings.reset_confirm'), destructive: true)),
            ] : [], t('php_settings.empty_hint'), $darf ? self::act(t('common.save'), $base . '/php', [], $felder) : null);
        }

        return $laufzeit === null && $einstellungen === null ? self::missing($d, t('website.tab_php'), 'php')
            : self::screen(t('website.tab_php'), [$laufzeit, $einstellungen], subtitle: (string) $w['domain']);
    }

    private static function siteDatabases(array $d): array
    {
        $w = $d['website'];
        if (!Auth::isAdmin()) {
            return self::missing($d, t('website.tab_databases'), 'databases');
        }
        $base = '/websites/' . (int) $w['id'];
        $abschnitte = [];
        foreach ($d['databases'] ?? [] as $db) {
            $dbId = (int) $db['id'];
            $name = (string) $db['name'];
            $nutzer = [];
            foreach ($db['users'] ?? [] as $u) {
                $pfad = '/databases/users/' . (int) $u['id'];
                $nutzer[] = self::item((string) $u['username'], (string) ($u['host'] ?? ''), actions: [
                    self::act(t('db.connection_info'), $pfad . '/reveal', icon: 'eye'),
                    self::act(t('db.new_password'), $pfad . '/password', confirm: t('db.password_confirm'), icon: 'key'),
                    self::act(t('common.delete'), $pfad . '/delete', confirm: t('db.user_delete_confirm'), destructive: true, icon: 'delete'),
                ], icon: 'user');
            }
            $abschnitte[] = self::section($name, [
                ($db['exists'] ?? true) ? self::fact(t('db.kind_mysql'), (string) ($db['size_text'] ?? '') . ' · '
                    . t('db.tables', ['count' => (int) ($db['tables'] ?? 0)])) : self::text(t('db.missing_on_server'), 'bad'),
                ...$nutzer,
                self::button(self::act(t('db.add_user'), '/databases/' . $dbId . '/users', [],
                    [self::field('username', t('db.user'), required: true)], icon: 'add')),
                self::button(self::download(t('db.export'), '/databases/' . $dbId . '/export')),
                self::button(self::act(t('db.import_title'), '/databases/' . $dbId . '/import', [],
                    [self::field('dump', t('db.import_title'), 'file', hint: t('db.import_hint'), required: true)], t('db.import_confirm'), icon: 'upload')),
                self::button(self::act(t('db.delete_title'), '/databases/' . $dbId . '/delete', [], [self::field('confirm', t('db.name'),
                    hint: t('db.delete_typed', ['name' => $name]), required: true)], destructive: true, icon: 'delete')),
            ]);
        }
        $sqlite = [];
        $offen = SqliteBrowser::available();
        $eigene = $d['sqliteDatabase'] ?? null;
        if (is_array($eigene)) {
            $da = $eigene['size'] !== false;
            $sqlite[] = self::item(t($eigene['mirror'] ? 'sqlite.mirror' : 'sqlite.primary'),
                $da ? bytes_text((int) $eigene['size']) . ' · ' . (string) $eigene['path'] : t('sqlite.missing'),
                $da ? t('sqlbrowser.readonly') : '', path: $offen && $da ? $base . '/sqlite/' . SqliteBrowser::REGISTERED : '', icon: 'database');
        }
        foreach ($d['managedSqlite'] ?? [] as $datei) {
            $name = (string) $datei['name'];
            $sqlite[] = self::item($name, bytes_text((int) $datei['size']) . ' · ' . (string) $datei['path'], actions: [
                self::download(t('db.export'), $base . '/sqlite/' . $name . '/download'),
                self::act(t('common.delete'), $base . '/sqlite/' . $name . '/delete', [], [self::field('confirm', t('db.name'),
                    hint: t('db.delete_typed', ['name' => $name]), required: true)], destructive: true, icon: 'delete'),
            ], path: $offen ? $base . '/sqlite/' . $name : '', icon: 'database');
        }

        return self::screen(t('website.tab_databases'), [
            self::section('', [
                self::text(($d['mysqlError'] ?? null) === null ? '' : t('db.unavailable'), 'warn'),
                ($d['mysqlEnabled'] ?? false) && ($d['mysqlError'] ?? null) === null ? self::button(self::act(t('app.db_add_mysql'), $base . '/databases', [], [
                    self::field('name', t('db.name'), hint: t('db.name_hint'), required: true),
                    self::field('username', t('db.user'), hint: t('db.user_hint')),
                ], icon: 'add')) : null,
                ($d['sqliteAvailable'] ?? false) ? self::button(self::act(t('app.db_add_sqlite'), $base . '/sqlite-databases', [], [
                    self::field('name', t('db.name'), hint: t('sqlite.name_invalid'), required: true),
                ], icon: 'add')) : null,
                $abschnitte === [] && $sqlite === [] ? self::text(t('db.empty_all')) : null,
            ]),
            ...$abschnitte,
            self::section('SQLite', $sqlite),
            self::postgres($w),
        ], subtitle: (string) $w['domain']);
    }

    private static function postgres(array $w): ?array
    {
        $pg = \Sernuvio\Controllers\PostgresController::panel($w);

        return $pg === null ? null : self::section('PostgreSQL', array_map(static fn (array $z): array => self::item((string) $z['name'], $z['size'] === null ? '' : bytes_text((int) $z['size']), actions: [
            self::act(t('db.connection_info'), '/postgres/' . (int) $z['id'] . '/connection', icon: 'eye'),
            self::act(t('db.new_password'), '/postgres/' . (int) $z['id'] . '/password', confirm: t('db.password_confirm'), icon: 'key'),
            self::download(t('db.export'), '/postgres/' . (int) $z['id'] . '/export'),
            self::act(t('common.delete'), '/postgres/' . (int) $z['id'] . '/delete', [], [self::field('confirm', t('db.name'), hint: t('db.delete_typed', ['name' => (string) $z['name']]), required: true)],
                destructive: true, icon: 'delete'),
        ], icon: 'database'), $pg['rows']), t('pg.create_hint'), self::act(t('db.create_button'), '/websites/' . (int) $w['id'] . '/postgres', [], [self::field('name', t('db.name'), required: true)]));
    }

    private static function hostedDatabases(array $d): array
    {
        $w = $d['website'];
        $h = $d['hosted'];
        $pfad = '/websites/' . (int) $w['id'] . '/hosting/databases';
        $zeilen = [];
        foreach ($h['database']['entries'] ?? [] as $e) {
            $name = (string) $e['name'];
            $art = (string) $e['kind'];
            $wartet = (bool) ($e['pending'] ?? false);
            $zeilen[] = self::item($name, $art === 'mysql' ? (string) $e['resource'] : (string) ($e['path'] ?? ''),
                $wartet ? t('hosting.database_pending') : t($art === 'mysql' ? 'db.kind_mysql' : 'db.kind_sqlite'), $wartet ? 'warn' : '', [
                    $wartet ? self::act(t('hosting.retry'), $pfad, ['operation' => 'create', 'kind' => $art, 'name' => $name]) : [],
                    !$wartet && $art === 'mysql' ? self::act(t('db.connection_info'), $pfad,
                        ['operation' => 'connection', 'kind' => $art, 'name' => (string) $e['resource']], icon: 'eye') : [],
                    self::act(t('common.delete'), $pfad, ['operation' => 'remove', 'kind' => $art, 'name' => $name, 'resource' => (string) $e['resource']],
                        [self::field('confirm', t('db.name'), hint: t('db.delete_typed', ['name' => $name]), required: true)], destructive: true, icon: 'delete'),
                ], icon: 'database');
        }
        $arten = array_filter(['mysql' => ($h['database']['mysql'] ?? false) ? t('db.kind_mysql') : '',
            'sqlite' => ($h['database']['sqlite'] ?? false) ? t('db.kind_sqlite') : '']);

        return self::screen(t('website.tab_databases'), [
            self::section('', [
                self::text((string) ($h['databaseError'] ?? ''), 'bad'),
                ...$zeilen,
                $zeilen === [] && ($h['databaseError'] ?? null) === null ? self::text(t('db.empty_all')) : null,
            ]),
            $arten === [] ? null : self::section(t('db.add'), [], t('hosting.database_name_invalid'),
                self::act(t('db.create_button'), $pfad, ['operation' => 'create'], [
                    self::field('kind', t('db.kind'), 'select', (string) array_key_first($arten), options: $arten),
                    self::field('name', t('db.name'), required: true),
                ])),
        ], subtitle: (string) $w['domain']);
    }

    private static function siteCredentials(array $d): array
    {
        $w = $d['website'];
        $zeilen = array_map(static fn (array $c): array => self::credentialItem($c, false), $d['credentials'] ?? []);

        return self::screen(t('credentials.title'), [
            self::section('', $zeilen === [] ? [self::text(t('credentials.empty'))] : $zeilen),
            !$d['hostedOnly'] && FtpAccounts::ready() && FeatureAccess::canOperate($w, 'credentials') ? self::section(t('ftp.title'), [],
                t('ftp.path_hint'), self::act(t('ftp.create'), '/websites/' . (int) $w['id'] . '/ftp', [], [
                    self::field('name', t('ftp.name'), required: true, hint: '@' . $w['domain']),
                    self::field('password', t('credentials.password'), 'secure', required: true, hint: t('ftp.password_hint', ['min' => (string) MailManager::MIN_PASSWORD])),
                    self::field('path', t('ftp.path')),
                ])) : null,
            Auth::isAdmin() && !$d['hostedOnly'] ? self::section(t('credentials.add_existing'), [],
                t('credentials.encryption_note'), self::act(t('credentials.save'), '/credentials', ['website_id' => (string) (int) $w['id']],
                    self::credentialFields())) : null,
        ], subtitle: (string) $w['domain']);
    }

    /** @return list<array<string, mixed>> */
    private static function credentialFields(): array
    {
        return [
            self::field('type', t('credentials.type'), 'select', 'ssh', options: ['ssh' => 'SSH', 'ftp' => 'FTP']),
            self::field('username', t('credentials.username'), required: true),
            self::field('password', t('credentials.password'), 'secure', required: true),
        ];
    }

    /** @param array<string, mixed> $c */
    private static function credentialItem(array $c, bool $mitSeite): array
    {
        $pfad = '/credentials/' . (int) $c['id'];
        $admin = Auth::isAdmin();
        if ((int) ($c['managed'] ?? 0) === 1) {
            $ftp = '/websites/' . (int) $c['website_id'] . '/ftp/' . (int) $c['id'];
            // In der Übersicht aller Zugänge fehlt der Besitzer der Webseite; dort nur für Administratoren
            $darf = $admin || (!$mitSeite && FeatureAccess::canOperate((new WebsiteRepository())->find((int) $c['website_id']) ?? [], 'credentials'));

            return self::item((string) $c['username'], $c['path'] === '' ? t('ftp.path_all') : t('ftp.path_only', ['path' => (string) $c['path']]), 'SFTP / FTP', actions: [
                self::act(t('credentials.connection_info'), $pfad . '/reveal', icon: 'eye'),
                $darf ? self::act(t('ftp.new_password'), $ftp . '/password', [], [self::field('password', t('credentials.password'), 'secure', required: true)], icon: 'edit') : [],
                $darf ? self::act(t('common.delete'), $ftp . '/delete', confirm: t('ftp.delete_confirm', ['name' => (string) $c['username']]), destructive: true, icon: 'delete') : [],
            ], icon: 'key');
        }

        return self::item((string) $c['username'], ($mitSeite ? (string) ($c['website_name'] ?? '') . ' · ' : '')
            . (string) ($c['host'] ?? '') . ':' . (int) ($c['port'] ?? 0), strtoupper((string) $c['type']), actions: [
                self::act(t('credentials.connection_info'), $pfad . '/reveal', icon: 'eye'),
                $admin ? self::act(t('credentials.edit'), $pfad . '/update', [], [
                    self::field('username', t('credentials.username'), value: $c['username'], required: true),
                    self::field('port', t('credentials.port'), 'number', $c['port'] ?? '', required: true),
                    self::field('password', t('credentials.password'), 'secure', hint: t('credentials.password_keep')),
                ], icon: 'edit') : [],
                $admin ? self::act(t('common.delete'), $pfad . '/delete', confirm: t('credentials.delete_confirm'), destructive: true, icon: 'delete') : [],
            ], icon: 'key');
    }

    /** @param array<string, mixed>|null $task @return list<array<string, mixed>|null> */
    private static function cronFields(array $w, ?array $task, bool $nurAdresse): array
    {
        return [
            self::field('name', t('cron.name'), value: $task['name'] ?? '', required: true),
            $nurAdresse ? null : self::field('type', t('cron.type'), 'select', $task['type'] ?? 'script',
                options: ['script' => t('cron.type_script'), 'url' => t('cron.type_url')]),
            self::field('target', $nurAdresse ? t('cron.url') : t('app.cron_target'), 'code', $task['target'] ?? '',
                $nurAdresse ? t('cron.url_hint', ['domain' => (string) $w['domain']]) : t('app.cron_target_hint'), required: true),
            $nurAdresse ? null : self::field('arguments', t('cron.arguments'), 'code', $task['arguments'] ?? '', t('cron.arguments_hint')),
            self::field('schedule', t('cron.schedule'), 'code', $task['schedule'] ?? '*/15 * * * *', t('cron.schedule_hint'), required: true),
            self::field('enabled', t('cron.enabled'), 'toggle', $task === null ? true : $task['enabled']),
        ];
    }

    private static function siteCron(array $d): array
    {
        $w = $d['website'];
        $cron = self::part($d, 'cron');
        if ($cron === null) {
            return self::missing($d, t('cron.title'), 'cron');
        }
        $base = self::siteBase($d) . '/cron';
        $nurAdresse = $d['hostedOnly'] || SiteIsolation::enabled($w);
        $fest = $nurAdresse ? ['type' => 'url'] : [];
        $zeilen = [];
        foreach ($cron['tasks'] ?? [] as $task) {
            $pfad = $base . '/' . (int) $task['id'];
            $an = (bool) $task['enabled'];
            $problem = (string) ($task['problem'] ?? '');
            $zeilen[] = self::item((string) $task['name'], (string) $task['schedule'] . ' · ' . (string) $task['target']
                . ($problem === '' ? '' : "\n" . $problem),
                $problem !== '' ? t('cron.broken') : (!$an ? t('cron.paused')
                    : (($task['last_status'] ?? '') !== '' && $task['last_status'] !== null ? t('cron.status_' . $task['last_status']) : '')),
                $problem !== '' || in_array($task['last_status'] ?? '', ['failed', 'timeout'], true) ? 'bad' : ($an ? 'ok' : ''), [
                    self::act(t('cron.run_now'), $pfad . '/run', icon: 'play'),
                    self::act(t($an ? 'cron.pause' : 'cron.resume'), $pfad . '/toggle', icon: $an ? 'pause' : 'play'),
                    self::act(t('common.edit'), $pfad, $fest, self::cronFields($w, $task, $nurAdresse), icon: 'edit'),
                    self::act(t('common.delete'), $pfad . '/delete', confirm: t('cron.delete_confirm'), destructive: true, icon: 'delete'),
                ], $pfad . '/runs', 'clock');
        }

        return self::screen(t('cron.title'), [
            self::section('', [
                ($cron['alive'] ?? true) ? null : self::text(t('cron.scheduler_missing') . ' ' . t('cron.scheduler_missing_hint'), 'warn'),
                ($cron['alive'] ?? true) ? null : self::log((string) ($cron['crontab_line'] ?? '')),
                ...$zeilen,
                $zeilen === [] ? self::text(t('cron.empty')) : null,
            ], t('cron.timezone', ['zone' => (string) ($cron['timezone'] ?? '')])),
            self::section('', [self::button(self::act(t('cron.add'), $base, $fest, self::cronFields($w, null, $nurAdresse), icon: 'add'))]),
        ], (bool) ($cron['busy'] ?? false), (string) $w['domain']);
    }

    public static function cronRuns(array $d, string $path): array
    {
        $abschnitte = [];
        foreach (array_slice($d['runs'] ?? [], 0, 30) as $lauf) {
            $ton = match ((string) $lauf['status']) { 'ok' => 'ok', 'running' => 'info', default => 'bad' };
            $abschnitte[] = self::section((string) $lauf['started_at'], [
                self::fact(t('website.status'), t('cron.status_' . $lauf['status']), $ton),
                ($lauf['duration_ms'] ?? null) === null ? null : self::fact(t('app.duration'), number_format((int) $lauf['duration_ms'] / 1000, 1, ',', '.') . ' s'),
                ($lauf['exit_code'] ?? null) === null ? null : self::text(t('cron.exit_code', ['code' => (int) $lauf['exit_code']])),
                self::log((string) ($lauf['output'] ?? '')),
            ]);
        }

        return self::screen((string) $d['task']['name'], $abschnitte === []
            ? [self::section('', [self::text(t('cron.no_runs'))])] : $abschnitte, ($d['task']['running_since'] ?? null) !== null,
            (string) $d['website']['domain']);
    }

    private static function siteBackups(array $d): array
    {
        $w = $d['website'];
        $b = self::part($d, 'backups');
        if ($b === null) {
            return self::missing($d, t('backup.title'), 'backups');
        }
        $base = self::siteBase($d) . '/backups';
        $darf = $d['hostedOnly'] ? !($d['hosted']['backupsReadonly'] ?? true) : self::mayOperate($d, 'backups');
        $mail = !$d['hostedOnly'];
        $laeuft = (bool) ($b['busy'] ?? false);
        $umfang = static fn (bool $vorher): array => [
            self::field('files', t('backup.scope_files'), 'toggle', true),
            self::field('databases', t('backup.scope_databases'), 'toggle', true),
            $mail ? self::field('mail', t('backup.scope_mail'), 'toggle', !$vorher) : null,
            $vorher ? self::field('clean', t('backup.restore_clean'), 'toggle', false) : null,
        ];
        $zeilen = [];
        foreach ($b['list'] ?? [] as $s) {
            $pfad = $base . '/' . (int) $s['id'];
            $da = (bool) ($s['exists'] ?? false);
            $inhalt = implode(', ', array_map(static fn (string $teil): string => t('backup.scope_' . $teil), (array) ($s['contents_list'] ?? [])));
            $zeilen[] = self::item((string) $s['created_at'], $inhalt . ' · ' . (string) ($s['size_text'] ?? ''),
                $da ? (($s['source'] ?? '') === 'schedule' ? t('backup.by_schedule') : '') : t('backup.file_gone'), $da ? '' : 'bad', $darf ? [
                    $da ? self::download(t('backup.download'), $pfad . '/download') : [],
                    $da && !$laeuft ? self::act(t('backup.restore'), $pfad . '/restore', [], $umfang(true), t('backup.restore_confirm'), icon: 'restore') : [],
                    self::act(t('common.delete'), $pfad . '/delete', confirm: t('backup.delete_confirm'), destructive: true, icon: 'delete'),
                ] : [], $da && $darf && !$d['hostedOnly'] ? $pfad . '/browse' : '', 'archive');
        }
        $jobs = array_map(static fn (array $j): array => self::item(t('backup.action_' . $j['action']),
            (string) ($j['started_at'] ?? '') . (($j['message'] ?? '') === '' ? '' : "\n" . (string) $j['message']),
            t('cron.status_' . $j['status']), match ((string) $j['status']) { 'ok' => 'ok', 'running' => 'info', default => 'bad' }),
            $b['jobs'] ?? []);

        return self::screen(t('backup.title'), [
            self::section('', [
                self::text((string) ($b['problem'] ?? ''), 'warn'),
                self::fact(t('app.used'), (string) ($b['used_text'] ?? '')),
                $laeuft ? self::text(t('app.busy'), 'info') : null,
                $darf && !$laeuft ? self::button(self::act(t('backup.create'), $base, [], $umfang(false), icon: 'add')) : null,
            ]),
            self::section(t('app.stored'), $zeilen === [] ? [self::text(t('backup.empty'))] : $zeilen,
                $d['hostedOnly'] || $zeilen === [] ? '' : t('app.backup_browse_hint')),
            $darf ? self::section(t('backup.schedule_title'), [], t('backup.schedule_hint', ['hour' => sprintf('%02d:00', (int) ($b['hour'] ?? 0))]),
                self::act(t('common.save'), $base . '/schedule', [], [
                    self::field('schedule', t('backup.schedule'), 'select', $b['schedule'] ?? '',
                        options: ['' => t('backup.schedule_off'), 'daily' => t('backup.schedule_daily'), 'weekly' => t('backup.schedule_weekly')]),
                    self::field('keep', t('backup.keep'), 'number', $b['keep'] ?? 7),
                ])) : null,
            self::section(t('backup.history'), $jobs),
        ], $laeuft, (string) $w['domain']);
    }

    public static function backupBrowse(array $d, string $path): array
    {
        $ordner = trim((string) $d['dir'], '/');
        $vor = $ordner === '' ? '' : $ordner . '/';
        $zeilen = $auswahl = [];
        foreach ($d['listing']['dirs'] as $name) {
            $zeilen[] = self::link((string) $name, $path . '?dir=' . rawurlencode($vor . $name), 'folder');
            $auswahl[$vor . $name . '/'] = $name . '/';
        }
        foreach ($d['listing']['files'] as $name) {
            $auswahl[$vor . $name] = (string) $name;
        }
        $dbs = $ordner === '' ? array_map(strval(...), $d['databases']) : [];

        return self::screen(t('backup.browse_title'), [
            self::section($ordner === '' ? t('backup.browse_root') : $ordner, $zeilen === [] && $auswahl === []
                ? [self::text(t('backup.browse_empty'))] : $zeilen),
            ($auswahl === [] && $dbs === []) || $d['busy'] ? self::section('', [$d['busy'] ? self::text(t('app.busy'), 'info') : null])
                : self::section(t('backup.restore_selected'), [], t('backup.restore_selected_hint'),
                    self::act(t('backup.restore_selected'), str_replace('/browse', '/restore-selected', $path), [], [
                        $auswahl === [] ? null : self::field('paths', t('app.files_and_folders'), 'multi', [], options: $auswahl),
                        $dbs === [] ? null : self::field('dbs', t('backup.scope_databases'), 'multi', [], t('backup.browse_db_hint'), array_combine($dbs, $dbs)),
                    ], t('backup.restore_selected_confirm'))),
        ], subtitle: (string) $d['backup']['created_at']);
    }

    private static function siteGit(array $d): array
    {
        $w = $d['website'];
        $g = self::part($d, 'git');
        if ($g === null) {
            return self::missing($d, t('git.title'), 'git');
        }
        $base = self::siteBase($d) . '/git';
        $darf = $d['hostedOnly'] ? !($d['hosted']['gitReadonly'] ?? true) : self::mayOperate($d, 'git');
        $r = $g['repository'] ?? null;
        $laeuft = (bool) ($g['busy'] ?? false);
        $geheim = $r !== null && ((bool) ($r['has_secret'] ?? false) || (string) ($r['secret_encrypted'] ?? '') !== '');
        $formular = $darf ? self::act($r === null ? t('git.connect') : t('common.save'), $base, [], [
            self::field('url', t('git.url'), 'url', $r['url'] ?? '', t('git.url_hint'), required: true),
            self::field('branch', t('git.branch'), value: $r['branch'] ?? 'main', required: true),
            self::field('auth_mode', t('git.auth'), 'select', $r['auth_mode'] ?? 'none', options: self::choices(['none', 'token', 'key'], 'git.auth_')),
            self::field('username', t('git.username'), value: $r['username'] ?? '', hint: t('git.username_hint')),
            self::field('key_source', t('git.key_source'), 'select', 'generate', t('git.key_source_hint'),
                ['generate' => t('git.key_generate'), 'own' => t('git.key_own')]),
            self::field('secret', t('app.git_secret'), 'secure', hint: $geheim ? t('git.secret_kept') : ''),
            self::field('target_path', t('git.target'), 'code', $r['target_path'] ?? '',
                t('git.target_hint', ['dir' => (string) ($g['website_dir'] ?? $g['target_base'] ?? '')])),
        ]) : null;
        if ($r === null) {
            return self::screen(t('git.title'), [
                ($g['version'] ?? null) === null || $g['version'] === '' ? self::section('', [self::text(t('git.missing_title'), 'warn')]) : null,
                self::section(t('git.connect'), [self::text(t('git.intro'))], '', $formular),
            ], subtitle: (string) $w['domain']);
        }
        $geklont = (bool) ($g['cloned'] ?? false);
        $hinter = $g['behind'] ?? null;
        $commits = array_map(static fn (array $c): array => self::item((string) $c['subject'],
            (string) $c['short'] . ' · ' . (string) $c['author'] . ' · ' . (string) $c['date'],
            (string) ($r['last_commit'] ?? '') !== '' && str_starts_with((string) $c['commit'], (string) $r['last_commit']) ? t('git.commit_live') : '', 'ok'),
            array_slice($g['commits'] ?? [], 0, 15));
        $jobs = [];
        foreach (array_slice($g['jobs'] ?? [], 0, 3) as $j) {
            $jobs[] = self::fact(t('git.action_' . $j['action']), (string) $j['created_at'] . ' · ' . t('cron.status_' . match ((string) $j['status']) {
                'done' => 'ok', 'failed' => 'failed', default => 'running' }));
            $jobs[] = self::log((string) ($j['log'] ?? ''));
        }
        $composer = (bool) ($r['composer_after_deploy'] ?? false);

        return self::screen(t('git.title'), [
            self::section('', [
                self::fact(t('git.url'), (string) $r['url'], mono: true),
                self::fact(t('git.branch'), (string) $r['branch']),
                self::fact(t('website.status'), !$geklont ? t('git.state_pending') : ($hinter === null ? t('git.state_cloned')
                    : ((int) $hinter === 0 ? t('git.state_current') : t('git.state_behind', ['count' => (int) $hinter]))),
                    $geklont && (int) $hinter === 0 && $hinter !== null ? 'ok' : 'warn'),
                self::fact(t('git.deployed'), (string) ($r['last_deployed_at'] ?? '')),
                $laeuft ? self::text(t('app.busy'), 'info') : null,
                ...($darf && !$laeuft ? [
                    self::button(self::act(t($geklont ? 'git.update' : 'git.clone'), $base . '/pull', icon: 'download')),
                    $geklont ? self::button(self::act(t('git.fetch_only'), $base . '/fetch')) : null,
                    $geklont ? self::button(self::act(t('git.deploy_only'), $base . '/deploy')) : null,
                    self::button(self::act(t('git.probe'), $base . '/probe')),
                ] : []),
            ]),
            (string) ($r['public_key'] ?? '') === '' ? null : self::section(t('git.deploy_key'), [
                self::log((string) $r['public_key']),
                $darf ? self::button(self::act(t('git.key_new'), $base . '/key', confirm: t('git.key_confirm'))) : null,
            ], t('git.deploy_key_hint')),
            self::section(t('git.settings'), [], '', $formular),
            $darf ? self::section(t('app.automation'), [
                self::button(self::act(t($composer ? 'app.git_composer_off' : 'app.git_composer_on'), $base . '/composer', $composer ? [] : ['enabled' => '1'])),
                self::button(self::act(t('app.git_webhook'), $base . '/webhook', confirm: t('app.git_webhook_confirm'))),
            ], t('git.webhook_hint')) : null,
            self::section(t('git.history'), $commits),
            self::section(t('settings.jobs'), $jobs),
            $darf ? self::section('', [self::button(self::act(t('git.disconnect'), $base . '/delete', [],
                [self::field('remove_clone', t('git.remove_clone'), 'toggle', false)], t('git.disconnect_confirm'), true, 'delete'))],
                t('git.disconnect_hint')) : null,
        ], $laeuft, (string) $w['domain']);
    }

    private static function siteProtected(array $d): array
    {
        $w = $d['website'];
        $p = self::part($d, 'protected');
        if ($p === null) {
            return self::missing($d, t('protection.title'), 'protected');
        }
        $base = self::siteBase($d) . '/protected';
        $darf = $d['hostedOnly'] ? !($d['hosted']['protectedReadonly'] ?? true) : self::mayOperate($d, 'protection');
        $konto = [self::field('username', t('protection.username'), required: true), self::field('password', t('protection.password'), 'secure', required: true)];
        $abschnitte = [];
        foreach ($p['dirs'] ?? [] as $dir) {
            $pfad = $base . '/' . (int) $dir['id'];
            $nutzer = array_map(static fn (array $u): array => self::item((string) $u['username'], actions: $darf ? [
                self::act(t('protection.new_password'), $pfad . '/users/' . (int) $u['id'] . '/password', [],
                    [self::field('password', t('protection.new_password'), 'secure', required: true)], icon: 'key'),
                self::act(t('common.delete'), $pfad . '/users/' . (int) $u['id'] . '/delete', confirm: t('protection.user_delete_confirm'),
                    destructive: true, icon: 'delete'),
            ] : [], icon: 'user'), $dir['users'] ?? []);
            $abschnitte[] = self::section((string) $dir['path'] === '/' ? t('protection.whole_site') : (string) $dir['path'], [
                self::fact(t('protection.realm'), (string) $dir['realm']),
                ($dir['exists'] ?? true) ? null : self::text(t('protection.dir_missing'), 'warn'),
                ...$nutzer,
                ...($darf ? [
                    self::button(self::act(t('protection.add_user'), $pfad . '/users', [], $konto, icon: 'add')),
                    self::button(self::act(t('protection.realm'), $pfad, [], [self::field('realm', t('protection.realm'), value: $dir['realm'], required: true)], icon: 'edit')),
                    self::button(self::act(t('protection.remove'), $pfad . '/delete', confirm: t('protection.delete_confirm'), destructive: true, icon: 'delete')),
                ] : []),
            ]);
        }

        return self::screen(t('protection.title'), [
            self::section('', [self::text($abschnitte === [] ? t('protection.empty') : t('protection.hint'))]),
            ...$abschnitte,
            $darf ? self::section(t('protection.new_title'), [], t('protection.path_hint'), self::act(t('protection.protect'), $base, [], [
                self::field('path', t('protection.path'), 'code', '/', required: true),
                self::field('realm', t('protection.realm'), value: t('protection.default_realm')),
                ...$konto,
            ])) : null,
        ], subtitle: (string) $w['domain']);
    }

    private static function siteRouting(array $d): array
    {
        $w = $d['website'];
        $r = self::part($d, 'routing');
        if ($r === null) {
            return self::missing($d, t('routing.title'), 'routing');
        }
        $base = self::siteBase($d) . '/routing';
        $zeilen = array_map(static fn (array $z): array => self::item((string) $z['source_path'], (string) $z['target_url'],
            (string) $z['status_code'], actions: [self::act(t('routing.remove'), $base . '/redirects/' . (int) $z['id'] . '/delete',
                confirm: t('routing.remove_confirm'), destructive: true, icon: 'delete')], icon: 'redirect'), $r['redirects'] ?? []);
        $fehler = [];
        foreach (['404', '503'] as $code) {
            $html = (string) ($r['errorPages'][(int) $code] ?? '');
            $fehler[] = self::item(t('routing.error_page_for', ['code' => $code]), $html === '' ? t('common.not_set') : bytes_text(strlen($html)), actions: [
                self::act(t('common.edit'), $base . '/error-pages/' . $code, [], [self::field('html', 'HTML', 'code_multiline', $html,
                    t('routing.error_page_hint'), required: true)], icon: 'edit'),
                $html === '' ? [] : self::act(t('routing.remove'), $base . '/error-pages/' . $code . '/delete',
                    confirm: t('routing.error_remove_confirm'), destructive: true, icon: 'delete'),
            ]);
        }

        return self::screen(t('routing.title'), [
            ($r['managed'] ?? true) ? null : self::section('', [self::text(t('routing.unmanaged_hint'), 'warn')]),
            self::section(t('routing.redirects_title'), $zeilen === [] ? [self::text(t('routing.empty'))] : $zeilen),
            self::section(t('routing.add'), [], t('routing.path_hint'), self::act(t('routing.add'), $base . '/redirects', [], [
                self::field('source_path', t('routing.path'), 'code', required: true),
                self::field('target_url', t('routing.target'), 'url', required: true),
                self::field('status_code', t('routing.code'), 'select', '301', options: ['301' => '301', '302' => '302', '307' => '307', '308' => '308']),
            ])),
            self::section(t('routing.hotlink_title'), [], t('routing.hotlink_hint'), self::act(t('common.save'), $base . '/hotlink', [], [
                self::field('enabled', t('routing.hotlink_enabled'), 'toggle', $r['hotlink']['enabled'] ?? false),
                self::field('allowed_hosts', t('routing.hotlink_hosts'), 'multiline', is_array($r['hotlink']['hosts'] ?? '')
                    ? implode("\n", $r['hotlink']['hosts']) : ($r['hotlink']['hosts'] ?? '')),
            ])),
            self::section(t('routing.error_pages_title'), $fehler, t('routing.error_pages_hint')),
        ], subtitle: (string) $w['domain']);
    }

    private static function siteSecurity(array $d): array
    {
        $w = $d['website'];
        $base = '/websites/' . (int) $w['id'];
        $punkte = array_map(static fn (array $p): array => self::item(t('websec.' . $p['key'] . '_title', $p['params']),
            t('websec.' . $p['key'], $p['params']), t('websec.level_' . $p['level']),
            match ($p['level']) { 'high' => 'bad', 'medium' => 'warn', default => '' }), $d['security'] ?? []);
        $sperre = $kopf = $auto = $eigen = null;
        if (!$d['hostedOnly'] && (bool) $w['vhost_managed'] && AutoCertificate::isEnabled() && FeatureAccess::canOperate($w, 'tls')) {
            $an = (int) ($w['auto_ssl'] ?? 0) === 1;
            $auto = self::section(t($an ? 'autossl.title_on' : 'autossl.title_off'),
                [self::button(self::act(t($an ? 'autossl.turn_off' : 'autossl.turn_on'), $base . '/ssl/auto', ['auto' => $an ? '' : '1']))],
                ($an ? AutoCertificate::describe((string) $w['auto_ssl_note']) : '') ?: t('autossl.hint'));
        }
        if (!$d['hostedOnly'] && is_array($d['cert'] ?? null) && FeatureAccess::canOperate($w, 'tls')) {
            $da = ($d['cert']['status']['source'] ?? '') === 'custom';
            $hoch = static fn (string $knopf, string $art, string $endung): ?array => self::button(self::act($knopf, $base . '/ssl/upload', [], array_map(
                static fn (string $f): array => self::field($f . $endung, t('cert_own.' . $f), $art, required: $f !== 'chain'), ['certificate', 'chain', 'private_key']), icon: 'lock'));
            $eigen = self::section(t($da ? 'cert_own.replace' : 'cert_own.title'), [
                $hoch(t('app.cert_files'), 'file', '_file'), $hoch(t('app.cert_text'), 'code_multiline', ''),
                $da ? self::button(self::act(t('cert_own.remove'), $base . '/ssl/remove-own', confirm: t('cert_own.remove_confirm'), destructive: true, icon: 'delete')) : null,
            ], t('cert_own.intro') . ' ' . t('cert_own.no_autorenew'));
        }
        if (!$d['hostedOnly'] && FeatureAccess::canOperate($w, 'robots')) {
            $b = BotBlocker::settings($w);
            $sperre = self::section(t('blocking.title'), [], t('blocking.intro'), self::act(t('common.save'), $base . '/blocking', [], [
                self::field('block_tools', t('blocking.list_tools'), 'toggle', $b['tools']),
                self::field('block_seo', t('blocking.list_seo'), 'toggle', $b['seo']),
                self::field('block_ai', t('blocking.list_ai'), 'toggle', $b['ai']),
                self::field('ips', t('blocking.ips'), 'multiline', is_array($b['ips']) ? implode("\n", $b['ips']) : $b['ips'], t('blocking.ips_hint', ['max' => BotBlocker::MAX_IPS])),
            ]));
        }
        if (is_array($d['securityHeaders'] ?? null)) {
            $kopf = self::section(t('headers.title'), [], t('headers.intro'), self::act(t('headers.save'), $base . '/headers', [], [
                self::field('preset', t('headers.title'), 'select', $d['securityHeaders']['preset'], options: self::choices(['off', 'standard', 'strict'], 'headers.preset_')),
                (bool) $w['ssl_enabled'] ? self::field('hsts', t('headers.hsts'), 'toggle', $d['securityHeaders']['hsts']) : null,
            ]));
        }

        return self::screen(t('website.tab_security'), [
            self::section(t('websec.title'), $punkte === [] ? [self::text(t('websec.all_good'), 'ok')] : $punkte),
            $auto, $eigen, $sperre, $kopf,
        ], subtitle: (string) $w['domain']);
    }

    private static function siteUsage(array $d): array
    {
        $w = $d['website'];
        $u = $d['usage'] ?? null;
        if (!is_array($u)) {
            return self::missing($d, t('website.tab_usage'), 'usage');
        }
        $base = '/websites/' . (int) $w['id'] . '/quotas';
        $admin = Auth::isAdmin();
        $zeilen = [];
        foreach ($u['state'] ?? [] as $dim => $zeile) {
            $zeilen[] = self::quota(t('quota.' . $dim), $zeile, in_array($dim, ['disk', 'databases', 'traffic'], true) ? 'bytes' : '');
        }
        $grenzen = [];
        foreach (['quota_disk_mb' => 'disk', 'quota_db_mb' => 'databases', 'quota_traffic_mb' => 'traffic', 'quota_databases' => 'db_count',
            'quota_credentials' => 'credentials', 'quota_tasks' => 'tasks'] as $feld => $dim) {
            $grenzen[] = self::field($feld, t('quota.' . $dim) . ' ' . t(str_ends_with($feld, '_mb') ? 'quota.in_mb' : 'quota.in_count'), 'number', $w[$feld] ?? 0);
        }

        foreach (['quota_cpu_percent' => 'limits.cpu', 'quota_memory_mb' => 'limits.memory'] as $feld => $text) {
            $grenzen[] = self::field($feld, t($text), 'number', $w[$feld] ?? '', t('app.from_plan'));
        }

        return self::screen(t('website.tab_usage'), [
            self::section(t('quota.usage_title'), [
                ...$zeilen,
                $admin ? self::button(self::act(t('quota.measure_now'), $base . '/measure', icon: 'refresh')) : null,
            ], ($u['usage']['measured_at'] ?? '') === '' || $u['usage']['measured_at'] === null ? t('quota.never_measured')
                : t('quota.measured_at', ['time' => (string) $u['usage']['measured_at']])),
            $admin && ($d['quotasEnabled'] ?? false) ? self::section(t('quota.limits_title'), [], t('quota.traffic_action_hint'),
                self::act(t('common.save'), $base, [], [...$grenzen,
                    self::field('traffic_action', t('quota.traffic_action'), 'select', $w['traffic_action'] ?? 'none',
                        options: self::choices(['none', 'suspend'], 'quota.traffic_action_'))])) : null,
        ], subtitle: (string) $w['domain']);
    }

    private static function siteSubdomains(array $d): array
    {
        $w = $d['website'];
        $zeilen = array_map(static fn (array $k): array => self::link((string) $k['domain'], '/websites/' . (int) $k['id'], 'globe', '',
            $k['status'] === 'active' ? '' : t('website.status_suspended'), 'warn'), $d['subdomains'] ?? []);

        return self::screen(t('subdomain.title'), [
            self::section('', $zeilen === [] ? [self::text(t('subdomain.none'))] : $zeilen),
            ($d['canAddSubdomain'] ?? false) ? self::section(t('subdomain.label'), [], t('subdomain.hint'),
                self::act(t('subdomain.add'), '/websites/' . (int) $w['id'] . '/subdomains', [], [
                    self::field('label', '….' . (string) $w['domain'], 'code', required: true),
                ])) : null,
        ], subtitle: (string) $w['domain']);
    }

    public static function logStats(array $d, string $path): array
    {
        $s = $d['stats'] ?? null;
        $domain = (string) $d['website']['domain'];
        if (!is_array($s) || (int) $s['requests'] === 0) {
            return self::screen(t('logs.stats_title'), [self::section('', [self::text(t(($d['readable'] ?? false) ? 'logs.stats_empty' : 'logs.stats_unreadable'))])],
                subtitle: $domain);
        }
        $liste = static fn (array $werte): array => array_map(static fn (string|int $name, int $n): array
            => self::fact((string) $name, number_format($n, 0, ',', '.')), array_keys($werte), $werte);

        return self::screen(t('logs.stats_title'), [
            self::section('', [
                self::fact(t('logs.stats_requests'), number_format((int) $s['requests'], 0, ',', '.')),
                self::fact(t('logs.stats_transfer'), bytes_text((int) $s['bytes'])),
                self::fact(t('logs.stats_errors'), number_format((int) $s['classes']['4xx'] + (int) $s['classes']['5xx'], 0, ',', '.')),
            ], t('logs.stats_note', ['mb' => (int) ($d['mb'] ?? 5)])),
            self::section(t('logs.stats_days'), $liste($s['days'])),
            self::section(t('logs.stats_codes'), $liste($s['codes'])),
            self::section(t('logs.stats_paths'), $liste($s['paths'])),
            self::section(t('logs.stats_ips'), $liste($s['ips'])),
            self::section(t('logs.stats_error_paths'), array_map(static fn (array $f): array
                => self::item((string) $f['path'], '', (string) $f['code'] . ' × ' . (int) $f['count'], 'warn'), $s['errors'] ?? [])),
        ], subtitle: $domain);
    }

    /** Zugangsdaten im Klartext: nur als Antwort auf eine ausdrückliche Aktion, nie auf einem Bildschirm zum Blättern. */
    public static function reveal(string $template, array $d): array
    {
        if ($template === 'databases/reveal') {
            $u = $d['user'];

            return self::screen(t('db.connection_info'), [
                self::section('', [
                    ($d['isNew'] ?? false) ? self::text(t('db.password_changed'), 'warn') : null,
                    self::fact(t('db.server'), (string) $d['host'] . ((int) $d['port'] > 0 ? ':' . (int) $d['port'] : ''), mono: true),
                    self::fact(t('db.name'), (string) $u['database_name'], mono: true),
                    self::fact(t('db.user'), (string) $u['username'], mono: true),
                    self::fact(t('credentials.password'), (string) $d['password'], mono: true),
                ]),
                self::section(t('db.grants'), array_map(static fn (string $g): ?array => self::log($g), $d['grants'] ?? [])),
            ]);
        }
        $c = $d['credential'];
        // Für eine isolierte Webseite gilt in der Sitzung ein anderer Pfad als auf dem Wirt
        $website = (new WebsiteRepository())->find((int) $c['website_id']);

        $eigen = (int) ($c['managed'] ?? 0) === 1;

        return self::screen(t('credentials.connection_info'), [self::section((string) $c['website_name'], [
            self::fact(t('credentials.type'), $eigen ? 'SFTP / FTP' : strtoupper((string) $c['type'])),
            self::fact(t('credentials.host'), (string) $c['host'], mono: true),
            $eigen ? self::fact(t('ftp.port_sftp'), FtpAccounts::SFTP_PORT, mono: true) : null,
            self::fact(t($eigen ? 'ftp.port_ftp' : 'credentials.port'), (int) $c['port'], mono: true),
            self::fact(t('credentials.username'), (string) $c['username'], mono: true),
            self::fact(t('credentials.password'), (string) $d['password'], mono: true),
            $website === null || $eigen ? null : self::fact(t('credentials.website_directory'), SiteIsolation::displayRoot($website), mono: true),
        ], t('credentials.reveal_warning'))]);
    }
}
