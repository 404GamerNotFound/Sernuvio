<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/** Bildschirme der App für die Werkzeuge einer Webseite: Pakete, Anwendungen, WordPress, Schadcode-Suche. */
trait AppToolScreens
{
    /**
     * Gemeinsamer Rahmen der Seiten auf PackageJobs: Stand, Inhalt, Protokoll.
     *
     * @param list<array<string, mixed>|null> $sections
     */
    private static function tool(array $d, string $name, array $sections): array
    {
        $w = $d['website'];
        $zustand = (string) ($d['job']['state'] ?? '');
        $aktion = (string) ($d['job']['action'] ?? '');
        $laeuft = in_array($zustand, ['queued', 'pending', 'running'], true);
        if (!($d['ready'] ?? false)) {
            return self::screen(t($name . '.title'), [self::section('', [self::text((string) ($d['reason'] ?? '') ?: t('app.unavailable'), 'warn')])],
                subtitle: (string) $w['domain']);
        }
        $protokoll = (string) ($d['log'] ?? '');

        return self::screen(t($name . '.title'), [
            self::section('', [
                self::text((string) ($d['error'] ?? ''), 'bad'),
                $laeuft ? self::text(t('app.running') . ($aktion === '' ? '' : ' (' . $aktion . ')'), 'info') : null,
                $zustand === 'done' ? self::text(t($name . '.done'), 'ok') : null,
                $zustand === 'failed' ? self::text(t($name . '.failed'), 'bad') : null,
            ]),
            ...$sections,
            self::section(t($name === 'malware' ? 'wordpress.log' : $name . '.log'), [
                self::log($protokoll),
                $protokoll === '' || $laeuft ? null : (AppBridge::allows('POST', '/websites/' . (int) $w['id'] . '/' . $name . '/forget')
                    ? self::button(self::act(t('wordpress.clear'), '/websites/' . (int) $w['id'] . '/' . $name . '/forget')) : null),
            ]),
        ], $laeuft, (string) $w['domain']);
    }

    /** Läuft gerade ein Auftrag, gibt es keine Knöpfe: der nächste würde nur abgewiesen. */
    private static function idle(array $d): bool
    {
        return !in_array((string) ($d['job']['state'] ?? ''), ['queued', 'pending', 'running'], true);
    }

    public static function composer(array $d, string $path): array
    {
        $run = $path . '/run';
        $info = $d['info'];
        $pakete = array_map(static fn (array $p): array => self::item((string) $p['name'], (string) ($p['description'] ?? ''),
            (string) $p['version'], ($p['direct'] ?? false) ? 'ok' : ''), array_slice($info['packages'] ?? [], 0, 300));

        return self::tool($d, 'composer', [
            ($info['has_json'] ?? false) ? null : self::section('', [self::text(t('composer.no_json'), 'warn')]),
            self::idle($d) ? self::section(t('common.actions'), [
                ...array_map(static fn (string $a): ?array => self::button(self::act(t('composer.action_' . $a), $run, ['action' => $a])),
                    ['install', 'update', 'dump-autoload']),
                self::button(self::act(t('composer.action_require'), $run, ['action' => 'require'], [
                    self::field('packages', t('composer.packages'), 'code', hint: t('composer.packages_hint'), required: true),
                    self::field('dev', t('composer.dev'), 'toggle', false),
                ], icon: 'add')),
                self::button(self::act(t('composer.action_remove'), $run, ['action' => 'remove'], [
                    self::field('packages', t('composer.packages'), 'code', required: true)], destructive: true, icon: 'delete')),
            ]) : null,
            self::section(t('composer.installed'), $pakete),
        ]);
    }

    public static function python(array $d, string $path): array
    {
        $run = $path . '/run';
        $info = $d['info'];
        $pakete = array_map(static fn (array $p): array => self::item((string) $p['name'], '', (string) $p['version']),
            array_slice($info['packages'] ?? [], 0, 300));

        return self::tool($d, 'python', [
            ($info['has_requirements'] ?? false) ? null : self::section('', [self::text(t('python.no_requirements'), 'warn')]),
            self::idle($d) ? self::section(t('common.actions'), [
                ...array_map(static fn (string $a): ?array => self::button(self::act(t('python.action_' . $a), $run, ['action' => $a])),
                    ['install', 'update', 'check', 'freeze', 'recreate']),
                self::button(self::act(t('python.action_add'), $run, ['action' => 'add'],
                    [self::field('packages', t('python.packages'), 'code', hint: t('python.packages_hint'), required: true)], icon: 'add')),
                self::button(self::act(t('python.action_remove'), $run, ['action' => 'remove'],
                    [self::field('packages', t('python.packages'), 'code', required: true)], destructive: true, icon: 'delete')),
            ]) : null,
            self::section(t('python.installed'), $pakete),
        ]);
    }

    /** @param array<string, mixed>|null $status @return array{0: string, 1: string} Beschriftung und Ton */
    private static function serviceState(string $name, ?array $status, bool $eingerichtet): array
    {
        $aktiv = (string) ($status['active'] ?? '');
        $stand = !$eingerichtet ? 'new' : match ($aktiv) {
            'active' => 'running', 'activating', 'reloading' => 'starting', 'failed' => 'failed', default => 'stopped' };

        return [t($name . '.state_' . $stand), match ($stand) { 'running' => 'ok', 'failed' => 'bad', 'starting' => 'info', default => '' }];
    }

    public static function nodejs(array $d, string $path): array
    {
        $info = $d['info'];
        $c = $info['config'] ?? [];
        $an = (bool) ($c['configured'] ?? false);
        [$text, $ton] = self::serviceState('nodejs', $d['status'] ?? null, $an);

        return self::tool($d, 'nodejs', [
            self::section(t('nodejs.service'), [
                self::fact(t('nodejs.service'), $text, $ton),
                ($c['port'] ?? null) === null ? null : self::fact(t('nodejs.port'), (int) $c['port']),
                is_int($d['status']['memory'] ?? null) ? self::fact(t('nodejs.memory_used'), bytes_text($d['status']['memory'])) : null,
                self::text((string) ($d['statusError'] ?? ''), 'warn'),
                ...($an ? [
                    ...array_map(static fn (string $a): ?array => self::button(self::act(t('nodejs.action_' . $a), $path . '/service', ['action' => $a])),
                        ['start', 'restart', 'stop']),
                    self::button(self::act(t('nodejs.action_disable'), $path . '/service', ['action' => 'disable'], confirm: t('nodejs.disable_confirm'),
                        destructive: true, icon: 'delete')),
                ] : []),
            ], $an ? '' : t('nodejs.intro')),
            self::section(t('nodejs.settings'), [], ($c['enabled'] ?? false) ? t('nodejs.save_restarts') : '', self::act(t('common.save'), $path . '/config', [], [
                self::field('app_dir', t('nodejs.app_dir'), 'code', $c['app_dir'] ?? '', t('nodejs.app_dir_hint')),
                self::field('mode', t('nodejs.start_mode'), 'select', $c['mode'] ?? 'file', options: ['file' => t('nodejs.mode_file'), 'npm' => t('nodejs.mode_npm')]),
                self::field('entry', t('nodejs.entry'), 'code', $c['entry'] ?? 'server.js', t('nodejs.entry_hint')),
                self::field('script', t('nodejs.script'), 'code', $c['script'] ?? '', t('nodejs.script_hint')),
                self::field('memory', t('nodejs.memory'), 'number', $c['memory'] ?? 256, t('nodejs.memory_hint', ['max' => (string) ($info['memory_max'] ?? 1024)])),
                self::field('env', t('nodejs.env'), 'code_multiline', self::env((array) ($c['env'] ?? [])), t('nodejs.env_hint')),
            ])),
            self::section(t('nodejs.project'), [
                self::fact(t('nodejs.package_name'), trim((string) ($info['name'] ?? '') . ' ' . (string) ($info['version'] ?? ''))),
                self::fact(t('nodejs.installed'), t(($info['node_modules'] ?? false) ? 'nodejs.modules_yes' : 'nodejs.modules_no')),
                ...(self::idle($d) ? [
                    self::button(self::act(t('nodejs.action_install'), $path . '/run', ['action' => 'install'])),
                    isset($info['scripts']['build']) ? self::button(self::act(t('nodejs.action_build'), $path . '/run', ['action' => 'build'])) : null,
                ] : []),
            ], t('nodejs.npm_hint')),
        ]);
    }

    public static function phpapp(array $d, string $path): array
    {
        $info = $d['info'];
        $werte = (array) ($info['settings'] ?? []);
        $dienst = static function (string $name) use ($d): array {
            $stand = $d['status'][$name] ?? null;
            $aktiv = is_array($stand) ? (string) ($stand['active'] ?? '') : '';

            return match ($aktiv) {
                'active' => [t('phpapp.state_running'), 'ok'], 'failed' => [t('phpapp.state_failed'), 'bad'], default => [t('phpapp.state_off'), ''] };
        };
        [$worker, $workerTon] = $dienst('worker');
        [$planer, $planerTon] = $dienst('scheduler');
        $public = ($info['web_dir'] ?? '') === 'public';

        return self::tool($d, 'phpapp', [
            ($info['detected'] ?? false) ? null : self::section('', [self::text(t('phpapp.not_detected'), 'warn')]),
            self::idle($d) ? self::section(t('phpapp.deploy_title'), [
                self::button(self::act(t('phpapp.deploy'), $path . '/run', ['action' => 'deploy'], icon: 'upload')),
                self::button(self::act('artisan', $path . '/run', ['action' => 'artisan'], [self::field('command', 'php artisan', 'select', 'about',
                    options: array_combine(PhpApp::ARTISAN, PhpApp::ARTISAN))], icon: 'code')),
            ], t('phpapp.deploy_intro')) : null,
            self::section(t('phpapp.services_title'), [
                self::fact(t('phpapp.worker'), $worker, $workerTon),
                self::fact(t('phpapp.scheduler'), $planer, $planerTon),
                ($werte['worker'] ?? false) ? self::button(self::act(t('phpapp.restart'), $path . '/restart')) : null,
            ], t('phpapp.services_hint'), self::act(t('phpapp.save'), $path . '/settings', [], [
                self::field('worker', t('phpapp.worker'), 'toggle', $werte['worker'] ?? false),
                self::field('queues', t('phpapp.queues'), 'code', $werte['queues'] ?? ''),
                self::field('memory', t('phpapp.memory'), 'number', $werte['memory'] ?? 256),
                self::field('scheduler', t('phpapp.scheduler'), 'toggle', $werte['scheduler'] ?? false),
                self::field('migrate_on_deploy', t('phpapp.migrate_on_deploy'), 'toggle', $werte['migrate_on_deploy'] ?? true),
                self::field('deploy_after_git', t('phpapp.deploy_after_git'), 'toggle', $werte['deploy_after_git'] ?? true),
            ])),
            self::section(t('phpapp.webroot_title'), [
                self::fact(t('phpapp.webroot_title'), $public ? '/public' : '/'),
                $public || ($info['has_public'] ?? false)
                    ? self::button(self::act(t($public ? 'app.webroot_root' : 'app.webroot_public'), $path . '/webroot', ['web_dir' => $public ? '' : 'public'])) : null,
            ]),
        ]);
    }

    public static function docker(array $d, string $path): array
    {
        $c = $d['config'];
        $w = $d['website'];
        if (!($d['ready'] ?? false)) {
            return self::screen(t('docker.title'), [self::section('', [self::text((string) $d['reason'] ?: t('app.unavailable'), 'warn')])],
                subtitle: (string) $w['domain']);
        }
        $stand = DockerApps::state((bool) $c['configured'], $d['status'] ?? null);
        $text = t('docker.state_' . $stand);
        $ton = ['running' => 'ok', 'failed' => 'bad', 'new' => '', 'stopped' => ''][$stand] ?? 'warn';
        $app = $c['configured'] ? DockerCatalog::keyOf((string) $c['image']) : null;
        $https = (bool) ($w['ssl_enabled'] ?? false);

        return self::screen(t('docker.title'), [
            self::section(t('docker.apps'), $c['configured'] ? [] : array_map(static fn (string $k, array $a): ?array => $a['https'] && !$https
                ? self::text(t('docker.needs_https', ['name' => $a['name']]))
                : self::button(self::act($a['name'], $path . '/app', ['app' => $k], confirm: t('docker.app_' . $k))),
                array_keys($d['apps'] ?? []), $d['apps'] ?? [])),
            self::section($app !== null ? DockerCatalog::apps()[$app]['name'] : t('docker.container'), [
                self::fact(t('docker.state'), $text, $ton),
                $app !== null && $stand === 'running' ? self::text(t('docker.app_' . $app . '_after')) : null,
                $c['port'] === null ? null : self::fact('Port', '127.0.0.1:' . (int) $c['port'], mono: true),
                self::text((string) ($d['statusError'] ?? ''), 'warn'),
                ...($c['configured'] ? [
                    ...array_map(static fn (string $a): ?array => self::button(self::act(t('docker.action_' . $a), $path . '/service', ['action' => $a])),
                        ['start', 'restart', 'stop', 'pull']),
                    self::button(self::act(t('docker.action_disable'), $path . '/service', ['action' => 'disable'], confirm: t('docker.disable_confirm'),
                        destructive: true, icon: 'delete')),
                ] : [self::text(t('docker.configure_first'))]),
            ], t($app !== null ? 'docker.app_data_hint' : 'docker.data_hint')),
            $d['images'] === [] ? null : self::section(t('docker.settings'), [], t('docker.port_hint'), self::act(t('docker.save'), $path . '/config', [], [
                self::field('image', t('docker.image'), 'select', $c['image'], t('docker.image_hint'), array_combine($d['images'], $d['images'])),
                self::field('internal_port', t('docker.internal_port'), 'number', $c['internal_port'], required: true),
                self::field('memory', t('docker.memory'), 'number', $c['memory'], '64–' . (int) $d['memoryMax']),
                self::field('cpus', t('docker.cpus'), 'text', $c['cpus'], '0.1–' . $d['cpuMax']),
                self::field('env', t('docker.env'), 'code_multiline', self::env((array) $c['env']), t('docker.env_hint')),
            ])),
            self::section(t('docker.journal'), $c['configured'] ? [
                self::link(t('app.show_journal'), $path . '?journal=1', 'code'),
                self::log((string) ($d['journal'] ?? '')),
            ] : []),
        ], in_array($stand, ['loading', 'updating', 'starting'], true), (string) $w['domain']);
    }

    public static function wordpress(array $d, string $path): array
    {
        $info = $d['info'];
        $run = $path . '/run';
        $scan = (array) ($info['scan'] ?? []);
        $frei = self::idle($d);
        $e = (array) ($info['settings'] ?? []);
        if (($info['installed'] ?? false) === false) {
            return self::tool($d, 'wordpress', [self::section('', [self::text(t('wordpress.not_found'), 'warn')])]);
        }
        $liste = static function (string $art, array $eintraege) use ($run, $frei): array {
            $einzahl = $art === 'plugins' ? 'plugin' : 'theme';
            $zeilen = [];
            foreach ($eintraege as $p) {
                $slug = ['slugs' => [(string) $p['name']]];
                $aktiv = in_array($p['status'] ?? '', ['active', 'active-network'], true);
                $neu = ($p['update'] ?? false) === true;
                $stand = (string) ($p['status'] ?? '');
                $zeilen[] = self::item((string) (($p['title'] ?? '') ?: $p['name']), (string) ($p['version'] ?? '')
                    . ($neu ? ' → ' . (string) ($p['update_version'] ?? '') : ''), $stand === '' ? '' : t('wordpress.state_' . $stand),
                    $neu ? 'warn' : ($aktiv ? 'ok' : ''), $frei ? [
                        $neu ? self::act(t('wordpress.update_now'), $run, ['action' => 'wp-update', 'parts' => [$art], 'smart' => true] + $slug, icon: 'download') : [],
                        !$aktiv ? self::act(t('wordpress.activate'), $run, ['action' => 'wp-' . $einzahl . '-activate'] + $slug, icon: 'play') : [],
                        $aktiv && $art === 'plugins' ? self::act(t('wordpress.deactivate'), $run, ['action' => 'wp-plugin-deactivate'] + $slug, icon: 'pause') : [],
                        !$aktiv ? self::act(t('wordpress.delete'), $run, ['action' => 'wp-' . $einzahl . '-delete'] + $slug,
                            confirm: t('wordpress.delete_confirm'), destructive: true, icon: 'delete') : [],
                    ] : [], icon: 'package');
            }

            return $zeilen;
        };
        $behebbar = $frei ? ($d['fixable'] ?? []) : [];
        $punkte = array_map(static fn (array $p): array => self::item(t('wordpress.check_' . $p['key'] . '_title'), t('wordpress.check_' . $p['key']),
            t('websec.level_' . $p['level']), match ($p['level']) { 'high' => 'bad', 'medium' => 'warn', default => '' }, isset($behebbar[$p['key']]) ? [
                self::act(t('wordpress.fix'), $path . '/fix', ['check' => $p['key']], confirm: WordPress::fixWarning([$behebbar[$p['key']]]), icon: 'check')] : []), $d['checks'] ?? []);
        $lecks = array_map(static fn (array $f): array => self::item((string) $f['name'] . ' ' . (string) $f['version'], (string) $f['title'] . "\n"
            . (($f['patched'] ?? '') !== '' ? t('vulndb.patched_in', ['version' => (string) $f['patched']]) : t('vulndb.no_patch')),
            ($f['score'] ?? null) === null ? '?' : number_format((float) $f['score'], 1), ($f['score'] ?? 0) >= 7 ? 'bad' : 'warn'),
            array_slice($d['vulnerabilities'] ?? [], 0, 30));
        $wartung = (bool) ($scan['maintenance'] ?? false);
        $sichtbar = ($scan['blog_public'] ?? true) === true;
        $knopf = static fn (string $aktion): ?array => self::button(self::act(t('wordpress.action_' . $aktion), $run, ['action' => $aktion]));
        $offen = (int) ($d['summary']['updates'] ?? 0);

        return self::tool($d, 'wordpress', [
            self::section('', [
                self::fact(t('wordpress.version'), (string) $info['version']),
                self::fact(t('app.updates'), $offen > 0 ? t('wordpress.updates_count', ['count' => $offen]) : t('wordpress.up_to_date'), $offen > 0 ? 'warn' : 'ok'),
                $wartung ? self::text(t('wordpress.maintenance_on'), 'warn') : null,
                $frei ? self::button(self::act(t('app.wp_login'), $path . '/login', icon: 'open', kind: 'post')) : null,
                $frei ? $knopf('wp-scan') : null,
            ]),
            $frei ? self::section(t('wordpress.update_title'), [], t('wordpress.smart_hint'), self::act(t('wordpress.update_now'), $run, ['action' => 'wp-update'], [
                self::field('parts', t('app.wp_parts'), 'multi', ['core', 'plugins', 'themes'], options: self::choices(['core', 'plugins', 'themes'], 'wordpress.part_')),
                self::field('smart', t('wordpress.smart'), 'toggle', true),
                self::field('minor', t('wordpress.minor'), 'toggle', false),
            ])) : null,
            self::section(t('wordpress.part_plugins'), $liste('plugins', $scan['plugins'] ?? [])),
            self::section(t('wordpress.part_themes'), $liste('themes', $scan['themes'] ?? [])),
            $frei ? self::section(t('wordpress.install_title'), [
                ...array_map(static fn (string $art): ?array => self::button(self::act(t('wordpress.install_' . $art), $run, ['action' => 'wp-' . $art . '-install'], [
                    self::field('packages', t('wordpress.install_slugs'), 'code', hint: t('wordpress.install_hint'), required: true),
                    self::field('activate', t('wordpress.install_activate'), 'toggle', true),
                ], icon: 'add')), ['plugin', 'theme']),
            ]) : null,
            self::section(t('wordpress.security_title'), $punkte === [] ? [self::text(t('wordpress.checks_ok'), 'ok')] : [...$punkte,
                count($behebbar) > 1 ? self::button(self::act(t('wordpress.fix_all'), $path . '/fix', confirm: WordPress::fixWarning($behebbar), icon: 'check')) : null]),
            self::section(t('app.vulnerabilities'), $lecks),
            self::section(t('app.wp_rules'), [], '', self::act(t('common.save'), $path . '/settings', [], [
                self::field('harden', t('wordpress.harden_web'), 'toggle', $e['harden'] ?? false, t('wordpress.harden_web_hint')),
                self::field('xmlrpc', t('wordpress.block_xmlrpc'), 'toggle', $e['xmlrpc'] ?? false, t('wordpress.block_xmlrpc_hint')),
                self::field('auto_update', t('wordpress.auto_update'), 'select', $e['auto_update'] ?? 'off', t('wordpress.auto_hint'),
                    self::choices(['off', 'minor', 'all'], 'wordpress.auto_')),
                self::field('smart', t('wordpress.smart'), 'toggle', $e['smart'] ?? true),
            ])),
            $frei ? self::section(t('common.actions'), [
                $knopf($wartung ? 'wp-maintenance-off' : 'wp-maintenance-on'),
                $knopf('wp-verify'),
                self::button(self::act(t('wordpress.action_wp-harden'), $run, ['action' => 'wp-harden'],
                    [self::field('salts', t('wordpress.salts'), 'toggle', false)])),
                $knopf('wp-debug-off'),
                $knopf($sichtbar ? 'wp-index-off' : 'wp-index-on'),
                self::button(self::act(t(($d['cronActive'] ?? false) ? 'app.wp_cron_off' : 'app.wp_cron_on'), $path . '/cron',
                    ['enable' => ($d['cronActive'] ?? false) ? '0' : '1'])),
                self::button(self::act(t('wordpress.action_wp-search-replace'), $run, ['action' => 'wp-search-replace'], [
                    self::field('from', t('wordpress.replace_from'), 'url', required: true),
                    self::field('to', t('wordpress.replace_to'), 'url', (string) $d['website']['domain'], required: true),
                ], t('wordpress.replace_confirm'))),
            ]) : null,
            $frei ? self::section(t('app.wp_snapshots'), array_map(static fn (string $stand): array => self::item($stand, actions: [
                self::act(t('wordpress.action_wp-rollback'), $run, ['action' => 'wp-rollback', 'snapshot' => $stand],
                    confirm: t('wordpress.rollback_confirm', ['snapshot' => $stand]), destructive: true, icon: 'restore')], icon: 'archive'), $d['snapshots'] ?? [])) : null,
        ]);
    }

    public static function malware(array $d, string $path): array
    {
        $info = $d['info'];
        $frei = self::idle($d);
        $funde = [];
        foreach ($info['findings'] ?? [] as $f) {
            $datei = (string) ($f['path'] ?? '');
            $regel = (string) ($f['rule'] ?? '');
            $name = str_starts_with($regel, 'clamav:') ? t('malware.rule_clamav', ['signature' => substr($regel, 7)]) : t('malware.rule_' . $regel);
            $funde[] = self::item($datei . ((int) ($f['line'] ?? 0) > 0 ? ':' . (int) $f['line'] : ''), $name,
                t('websec.level_' . (($f['severity'] ?? '') === 'high' ? 'high' : 'medium')), ($f['severity'] ?? '') === 'high' ? 'bad' : 'warn', $frei ? [
                    self::act(t('malware.quarantine'), $path . '/quarantine', ['files' => [$datei]], confirm: t('malware.quarantine_confirm'), destructive: true, icon: 'archive'),
                    self::act(t('malware.ignore'), $path . '/ignore', ['path' => $datei], confirm: t('malware.ignore_confirm'), icon: 'eye'),
                ] : [], icon: 'bug');
        }
        $lager = array_map(static fn (array $q): array => self::item((string) $q['path'], (string) ($q['moved'] ?? '') . ' · ' . bytes_text((int) ($q['size'] ?? 0)),
            actions: $frei ? [
                self::act(t('malware.restore'), $path . '/restore', ['entry' => (string) $q['entry']], confirm: t('malware.restore_confirm'), icon: 'restore'),
                self::act(t('malware.purge'), $path . '/purge', ['entry' => (string) $q['entry']], confirm: t('malware.purge_confirm'), destructive: true, icon: 'delete'),
            ] : []), $info['quarantine'] ?? []);
        $stumm = array_map(static fn (array $s): array => self::item((string) $s['path'], (string) ($s['rule'] ?? ''), actions: [
            self::act(t('malware.unignore'), $path . '/ignore', ['unignore' => (string) (int) $s['id']])]), $info['ignored'] ?? []);

        return self::tool($d, 'malware', [
            self::section('', [
                (int) ($info['scanned'] ?? 0) > 0 ? self::text(t('malware.last', ['date' => date('d.m.Y H:i', (int) $info['scanned']),
                    'files' => number_format((int) $info['files'], 0, ',', '.'), 'seconds' => (string) (int) $info['seconds']])) : null,
                $frei ? self::button(self::act(t('malware.start'), $path . '/run', ['action' => 'malware-scan'], icon: 'search')) : null,
            ], t('malware.intro')),
            self::section(t('malware.findings'), $funde === [] ? [(int) ($info['scanned'] ?? 0) > 0 ? self::text(t('malware.clean'), 'ok') : null] : $funde,
                $funde === [] ? '' : t('malware.findings_hint')),
            self::section(t('malware.schedule'), [], t('malware.schedule_hint'), self::act(t('common.save'), $path . '/schedule', [], [
                self::field('schedule', t('malware.schedule'), 'select', $info['schedule'] ?? 'off', options: self::choices(['off', 'daily', 'weekly'], 'malware.schedule_')),
            ])),
            self::section(t('malware.quarantine_title'), $lager === [] ? [] : [...$lager,
                $frei ? self::button(self::act(t('malware.purge_all'), $path . '/purge', ['entry' => 'all'], confirm: t('malware.purge_all_confirm'),
                    destructive: true, icon: 'delete')) : null]),
            self::section(t('malware.ignored_title'), $stumm),
        ]);
    }
}
