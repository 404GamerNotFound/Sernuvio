<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/** Bildschirme der App für den Server: Einstellungen, Schutz, PHP, DNS, Mail, Spieleserver. */
trait AppServerScreens
{
    public static function settings(array $d, string $path): array
    {
        $geaendert = (int) ($d['changed'] ?? 0);

        return self::screen(t('nav.settings'), [
            self::section(t('settings.hub_panel'), [
                self::link(t('options.title'), '/settings/options', 'settings', badge: $geaendert > 0 ? t('options.changed_count', ['count' => $geaendert]) : ''),
                self::link(t('security.title'), '/settings/system/security', 'shield'),
                self::link(t('notifications.title'), '/settings/system/notifications', 'bell'),
                self::link(t('themes.title'), '/settings/themes', 'palette'),
                self::link(t('plugins.title'), '/settings/system/plugins', 'box'),
                self::link(t('license.title'), '/settings/license', 'info'),
            ]),
            self::section(t('settings.hub_protection'), [
                self::link(t('protect.title'), '/settings/protection', 'shield'),
                self::link(t('firewall.title'), '/settings/system/firewall', 'lock'),
                self::link(t('ports.title'), '/settings/system/ports', 'server'),
            ]),
            self::section(t('settings.hub_server'), [
                self::link(t('nav.servers'), '/servers', 'server'),
                self::link(t('update.title'), '/settings/update', 'download'),
                self::link(t('nav.vms'), '/vms', 'server'),
                self::link(t('steam.title'), '/steam', 'game'),
                self::link(t('docker.title'), '/settings/system/docker', 'box'),
                self::link(t('settings.system_title'), '/settings/system', 'ok'),
                self::link(t('settings.php_title'), '/settings/php', 'code'),
            ]),
        ]);
    }

    public static function dockerServer(array $d, string $path): array
    {
        return self::screen(t('docker.title'), [
            $d['ready'] ? null : self::section(t('docker.setup_title'), [self::text(t('docker.setup_text')), self::text('sudo sernuvio-docker --setup')], t('docker.setup_hint')),
            $d['error'] === '' ? null : self::section('', [self::text((string) $d['error'], 'warn')]),
            ...array_map(static fn (array $c): array => self::section($c['website'] > 0 ? (string) $c['domain']
                : (DockerApps::isGameServer((string) $c['name']) ? t('docker.game_server') : (string) $c['name']), [
                self::fact(t('docker.image'), (string) $c['image']),
                self::fact(t('docker.state'), t('docker.is_' . match ($c['state']) { 'running', 'restarting' => $c['state'], default => 'stopped' }), $c['state'] === 'running' ? 'ok' : 'warn'),
                self::fact(t('monitor.cpu'), (string) $c['cpu'] ?: null),
                self::fact(t('monitor.memory'), (string) $c['memory'] ?: null),
            ]), $d['overview']['containers'] ?? []),
        ]);
    }

    public static function servers(array $d, string $path): array
    {
        return self::screen(t('nav.servers'), array_map(static function (array $s): array {
            $stand = ClusterOverview::state($s);
            $w = $s['status']['values'] ?? [];
            $belegung = static fn (string $k): ?string => isset($w[$k . '_used'], $w[$k . '_total'])
                ? bytes_text((int) $w[$k . '_used']) . ' ' . t('monitor.of_total', ['total' => bytes_text((int) $w[$k . '_total'])]) : null;

            return self::section($s['name'], [
                self::fact(t('website_sync.role_' . $s['role']), ClusterOverview::stateText($s), $stand === 'stale' ? 'warn' : ''),
                self::fact(t('servers.version'), ($s['status']['version'] ?? '') ?: null),
                self::fact(t('monitor.cpu'), isset($w['cpu_percent']) ? round((float) $w['cpu_percent'], 1) . ' %' : null),
                self::fact(t('monitor.memory'), $belegung('mem')),
                self::fact(t('monitor.disk'), $belegung('disk')),
                ...(($s['presented'] ?? null) === null ? [] : [
                    self::text(t('servers.certificate_new') . "\n" . $s['presented']['fingerprint'], 'warn'),
                    self::button(self::act(t('servers.certificate_confirm'), '/servers/' . (int) $s['id'] . '/certificate', ['pin' => (string) $s['presented']['pin']],
                        [self::field('current_password', t('account.current_password'), 'secure', '', t('servers.certificate_hint') . ' sudo sernuvio-panel-cert --fingerprint', required: true)], icon: 'lock')),
                ]),
            ], implode("\n", ClusterOverview::notes($s)));
        }, $d['servers']));
    }

    public static function options(array $d, string $path): array
    {
        if (Input::query('group') === '') {
            return self::screen(t('options.title'), [self::section('', array_map(static fn (string $g): array
                => self::link(t('options.group.' . $g), $path . '?group=' . $g, 'settings'), array_map(strval(...), array_keys(PanelOptions::GROUPS))),
                t('options.intro'))]);
        }
        $gruppe = (string) $d['group'];
        $felder = $fest = [];
        foreach ($d['fields'] as $key => $f) {
            $form = $f['form'];
            $name = t('options.' . $key);
            $einheit = isset($form['unit']) ? t('options.unit.' . $form['unit']) : '';
            $zeige = static fn (string $wert): string => match (true) {
                $form['type'] === 'bool' => t($wert === '1' ? 'options.on' : 'options.off'),
                $form['type'] === 'choice' => t('options.choice.' . $key . '.' . ($wert === '' ? 'none' : $wert)),
                $wert === '' => t('options.empty'),
                default => trim($wert . ' ' . $einheit),
            };
            if ($f['fixed'] !== '') {
                $fest[] = self::fact($name, $zeige((string) $f['value']));
                continue;
            }
            $hinweis = trim((($form['hint'] ?? false) ? t('options.' . $key . '_hint') . ' ' : '')
                . ($f['changed'] ? t('options.default', ['value' => $zeige((string) $f['base'])]) : ''));
            $wahl = [];
            foreach ($form['type'] === 'choice' ? $form['values'] : [] as $wert) {
                $wahl[$wert] = $zeige((string) $wert);
            }
            $typ = match ($form['type']) { 'bool' => 'toggle', 'choice' => 'select', 'int' => isset($form['scale']) ? 'text' : 'number',
                'origin', 'host', 'hostname' => 'url', default => 'text' };
            $felder[] = self::field('o[' . $key . ']', $name . ($einheit === '' ? '' : ' (' . $einheit . ')'), $typ,
                $form['type'] === 'bool' ? $f['value'] === '1' : $f['value'], $hinweis, $wahl);
        }

        return self::screen(t('options.group.' . $gruppe), [
            self::section('', [], '', $felder === [] ? null : self::act(t('common.save'), '/settings/options', ['group' => $gruppe], $felder)),
            self::section(t('app.options_fixed'), $fest),
        ]);
    }

    public static function protection(array $d, string $path): array
    {
        $s = $d['state'] ?? null;
        if (!is_array($s) || $s === []) {
            return self::screen(t('protect.title'), [self::section('', [self::text((string) ($d['error'] ?? '') ?: t('app.unavailable'), 'warn')])]);
        }
        $gesperrt = [];
        foreach ($s['jails'] as $j) {
            $gesperrt[] = self::section((string) $j['name'], [
                self::text(t('protect.jail_counts', ['banned' => (int) $j['banned'], 'total' => (int) $j['total'], 'failed' => (int) $j['failed']])),
                ...array_map(static fn (string $ip): array => self::item($ip, actions: [
                    self::act(t('protect.unban'), '/settings/protection/unban', ['ip' => $ip], icon: 'ok')], icon: 'lock'), $j['ips']),
            ]);
        }
        $zeiten = self::choices(ServerProtect::TIMES, 'protect.time.');
        $auto = $s['updates'];

        return self::screen(t('protect.title'), [
            self::section('', [
                self::text((string) ($d['error'] ?? ''), 'bad'),
                $s['reboot'] ? self::text(t('update.reboot_required'), 'warn') : null,
            ]),
            ...$gesperrt,
            $s['installed'] ? self::section(t('protect.rules_title'), [], t('protect.ignore_hint', ['ip' => (string) ($d['clientIp'] ?? ''), 'fixed' => implode(', ', $s['ignore_base'])]), self::act(t('common.save'), '/settings/protection/fail2ban', [], [
                self::field('maxretry', t('protect.maxretry'), 'number', $s['maxretry'], ServerProtect::MIN_RETRY . '–' . ServerProtect::MAX_RETRY),
                self::field('findtime', t('protect.findtime'), 'select', $s['findtime'], options: $zeiten),
                self::field('bantime', t('protect.bantime'), 'select', $s['bantime'], options: $zeiten),
                self::field('ignore', t('protect.ignore'), 'multiline', implode("\n", $s['ignore'])),
            ])) : null,
            self::section(t('protect.updates_title'), $auto === null ? [self::text(t('protect.error.no_updates'), 'warn')] : [
                self::fact(t('website.status'), t($auto ? 'options.on' : 'options.off'), $auto ? 'ok' : 'warn'),
                self::button(self::act(t($auto ? 'app.turn_off' : 'app.turn_on'), '/settings/protection/updates', ['enabled' => $auto ? '0' : '1'],
                    $auto ? [self::field('current_password', t('ssh.password'), 'secure', required: true)] : [], destructive: $auto)),
            ], t('protect.updates_intro')),
        ]);
    }

    public static function php(array $d, string $path): array
    {
        $laeuft = false;
        $jobs = [];
        foreach (array_slice($d['jobs'] ?? [], 0, 5) as $j) {
            $laeuft = $laeuft || in_array($j['status'], [PhpManager::JOB_PENDING, PhpManager::JOB_RUNNING], true);
            $jobs[] = self::item(($j['source'] ?? false) === true ? t('phpsource.job') : 'PHP ' . (string) ($j['version'] ?? '?'), implode(', ', (array) ($j['extensions'] ?? [])) . (empty($j['fpm']) ? '' : ' + fpm')
                . ' · ' . (string) ($j['created_at'] ?? ''), t('app.job_' . $j['status']), match ($j['status']) { 'done' => 'ok', 'failed' => 'bad', default => 'info' });
            $jobs[] = $j['status'] === 'failed' ? self::log((string) ($j['log'] ?? '')) : null;
        }
        $abschnitte = [];
        foreach ($d['overview'] ?? [] as $v) {
            $phase = $d['support'][(string) $v['version']] ?? null;
            $abschnitte[] = self::item('PHP ' . (string) $v['version'], $v['installed'] ? implode(', ', array_map(strval(...), $v['extensions'])) : '',
                $v['installed'] ? t('settings.installed') : '', is_array($phase) && ($phase['phase'] ?? '') === 'ended' ? 'bad' : ($v['installed'] ? 'ok' : ''));
        }
        $versionen = array_map(strval(...), $d['offeredVersions'] ?? []);
        $erweiterungen = array_map(strval(...), array_values($d['offeredExtensions'] ?? []));

        return self::screen(t('settings.php_title'), [
            self::section(t('settings.versions'), [self::text((string) ($d['error'] ?? ''), 'bad'), ...$abschnitte]),
            empty($d['sourceMissing']) ? null : self::section(t('phpsource.title'), [self::text(t('phpsource.text')),
                self::button(self::act(t('phpsource.button'), '/settings/php/source', confirm: t('phpsource.confirm'), icon: 'download'))], t('phpsource.hint')),
            $versionen === [] ? self::section('', [self::text(t('settings.nothing_offered'))]) : self::section(t('settings.install'), [], t('settings.install_note'),
                self::act(t('settings.install_start'), '/settings/php/install', [], [
                    self::field('version', t('settings.version'), 'select', (string) ($d['selectedVersion'] ?? $versionen[0]),
                        options: array_combine($versionen, array_map(static fn (string $v): string => 'PHP ' . $v, $versionen))),
                    self::field('with_fpm', t('settings.with_fpm'), 'toggle', false),
                    self::field('extensions', t('settings.extensions'), 'multi', [], options: array_combine($erweiterungen, $erweiterungen)),
                ])),
            self::section(t('settings.jobs'), $jobs),
        ], $laeuft);
    }

    public static function system(array $d, string $path): array
    {
        $offen = $gut = [];
        foreach ($d['checks'] as $c) {
            $aktion = $c['action'] ?? null;
            $zeile = self::item((string) $c['label'], trim((string) $c['detail'] . "\n" . ($c['state'] === 'ok' ? '' : (string) $c['hint'])),
                t('settings.state_' . $c['state']), match ($c['state']) { 'ok' => 'ok', 'warn' => 'warn', default => 'bad' },
                is_array($aktion) && AppBridge::allows('POST', (string) $aktion['url'])
                    ? [self::act((string) $aktion['label'], (string) $aktion['url'])] : []);
            if ($c['state'] === 'ok') {
                $gut[] = $zeile;
            } else {
                $offen[] = $zeile;
            }
        }

        return self::screen(t('settings.system_title'), [
            self::section(t('app.open_points'), $offen),
            self::section(t('settings.state_ok'), $gut),
        ]);
    }

    public static function ports(array $d, string $path): array
    {
        $p = $d['ports'] ?? null;
        if (!is_array($p)) {
            return self::screen(t('ports.title'), [self::section('', [self::text(t('ports.unavailable'), 'warn')])]);
        }
        $offen = array_map(static fn (array $e): array => self::item((int) $e['port'] . '/' . (string) $e['proto'],
            (string) $e['program'] ?: t('ports.unknown_program'), t('ports.level_' . $e['level']),
            match ($e['level']) { 'high' => 'bad', 'medium' => 'warn', default => '' }, $e['closable'] ? [
                self::act(t('ports.close'), '/settings/system/ports', ['port' => (string) (int) $e['port'], 'proto' => (string) $e['proto']],
                    confirm: t('ports.close_confirm', ['port' => (int) $e['port'] . '/' . (string) $e['proto']]), destructive: true, icon: 'lock')] : []), $p['open'] ?? []);
        $zu = array_map(static fn (array $r): array => self::item((string) $r['ports'] . '/' . (string) $r['proto'], (string) ($r['note'] ?? ''), actions: [
            self::act(t('ports.reopen'), '/settings/system/firewall/' . (int) $r['id'] . '/delete', confirm: t('ports.reopen_confirm'))]), $d['closedRules'] ?? []);

        return self::screen(t('ports.title'), [
            ($p['backend'] ?? null) === null ? self::section('', [self::text(t('ports.no_firewall'), 'bad')]) : null,
            self::section(t('ports.open_heading'), $offen === [] ? [self::text(t('ports.none'), 'ok')] : $offen, t('ports.footer')),
            self::section(t('ports.closed_heading'), $zu),
        ]);
    }

    public static function firewall(array $d, string $path): array
    {
        if (!($d['available'] ?? false)) {
            return self::screen(t('firewall.title'), [self::section('', [self::text(t('firewall.not_installed'), 'warn')])]);
        }
        $aktiv = ($d['status']['backend'] ?? null) !== null;
        $regeln = array_map(static fn (array $r): array => self::item(
            t('firewall.service_' . $r['service']) . ((string) $r['ports'] === '' ? '' : ' (' . (string) $r['ports'] . ')'),
            match ((string) $r['source']) { 'any' => t('firewall.anyone'), 'public' => t('ports.public'), default => (string) $r['source'] }
                . ((string) ($r['note'] ?? '') === '' ? '' : ' · ' . (string) $r['note']),
            t('firewall.action_' . $r['action']), $r['action'] === 'deny' ? 'bad' : 'ok', [
                self::act(t('common.delete'), '/settings/system/firewall/' . (int) $r['id'] . '/delete', confirm: t('firewall.delete_confirm'), destructive: true, icon: 'delete')]),
            $d['rules'] ?? []);
        $dienste = [];
        foreach ($d['services'] as $name => [$ports]) {
            $dienste[$name] = t('firewall.service_' . $name) . ($ports === '' ? '' : ' (' . $ports . ')');
        }

        return self::screen(t('firewall.title'), [
            $aktiv ? null : self::section('', [self::text(t('firewall.no_backend') . ' ' . (string) ($d['status']['error'] ?? ''), 'warn')]),
            self::section(t('firewall.rules'), $regeln === [] ? [self::text(t('firewall.empty'))] : $regeln, t('firewall.footer')),
            $aktiv ? self::section(t('firewall.add'), [], t('firewall.source_hint', ['ip' => (string) $d['clientIp']]),
                self::act(t('firewall.add_button'), '/settings/system/firewall', [], [
                    self::field('action', t('firewall.col_action'), 'select', 'allow', options: ['allow' => t('firewall.action_allow_long'), 'deny' => t('firewall.action_deny_long')]),
                    self::field('source', t('firewall.col_source'), 'code'),
                    self::field('service', t('firewall.col_service'), 'select', (string) array_key_first($dienste), options: $dienste),
                    self::field('ports', t('firewall.ports'), 'code', hint: t('firewall.ports_hint')),
                    self::field('proto', t('firewall.proto'), 'select', 'tcp', options: ['tcp' => 'TCP', 'udp' => 'UDP', 'both' => 'TCP+UDP']),
                    self::field('note', t('firewall.col_note')),
                ])) : null,
            self::section(t('firewall.current'), [self::log(implode("\n", $d['status']['lines'] ?? []))]),
        ]);
    }

    public static function security(array $d, string $path): array
    {
        $ohne = array_map(strval(...), array_map(static fn (mixed $n): string => is_array($n) ? (string) ($n['name'] ?? $n['email'] ?? '') : (string) $n, $d['adminsWithout2fa'] ?? []));

        return self::screen(t('security.title'), [
            self::section('', [
                self::fact(t('security.your_ip'), (string) $d['clientIp'], mono: true),
                $ohne === [] ? self::text(t('security.all_admins_2fa'), 'ok') : self::text(t('security.admins_without_2fa') . ' ' . implode(', ', $ohne), 'warn'),
            ]),
            self::section('', [], t('security.networks_hint'), self::act(t('security.save'), $path, [], [
                self::field('admin_networks', t('security.networks'), 'multiline', $d['networks']),
                self::field('require_admin_2fa', t('security.twofa_heading') . ': ' . t('security.require_2fa'), 'toggle', $d['require2fa'], t('security.require_2fa_hint')),
                self::field('security_alerts', t('security.alerts'), 'toggle', $d['alerts'], t('security.alerts_hint')),
                self::field('login_alert_threshold', t('security.threshold'), 'number', $d['threshold']),
            ])),
        ]);
    }

    public static function notifications(array $d, string $path): array
    {
        $s = $d['settings'];

        return self::screen(t('notifications.title'), [
            self::section(t('notifications.smtp_heading'), [], t('notifications.webhook_hint'), self::act(t('notifications.save'), $path, [], [
                self::field('enabled', t('notifications.enabled'), 'toggle', $s['enabled']),
                self::field('smtp_host', t('notifications.smtp_host'), 'url', $s['smtp_host']),
                self::field('smtp_port', t('notifications.smtp_port'), 'number', $s['smtp_port']),
                self::field('smtp_encryption', t('notifications.smtp_encryption'), 'select', $s['smtp_encryption'],
                    options: ['starttls' => 'STARTTLS', 'ssl' => 'SSL/TLS', 'none' => t('app.none')]),
                self::field('smtp_user', t('notifications.smtp_user'), 'email', $s['smtp_user']),
                self::field('smtp_password', t('notifications.smtp_password'), 'secure', hint: $s['password_set'] ? t('notifications.password_keep') : ''),
                self::field('from_address', t('notifications.from_address'), 'email', $s['from_address']),
                self::field('to_address', t('notifications.to_address'), 'email', $s['to_address']),
                self::field('cpu_percent', t('notifications.cpu') . ' (%)', 'number', $s['cpu_percent']),
                self::field('memory_percent', t('notifications.memory') . ' (%)', 'number', $s['memory_percent']),
                self::field('disk_percent', t('notifications.disk') . ' (%)', 'number', $s['disk_percent'], t('notifications.thresholds_hint')),
                self::field('notify_failed_tasks', t('notifications.failed_tasks'), 'toggle', $s['notify_failed_tasks']),
                self::field('webhook_url', t('notifications.webhook_url'), 'url', $s['webhook_url']),
            ])),
            self::section('', [self::button(self::act(t('notifications.test'), $path . '/test', icon: 'mail'))], t('notifications.test_hint')),
        ]);
    }

    public static function dns(array $d, string $path): array
    {
        // Mit ?zone=… nur DNSSEC dieser Zone; ihre Einträge zeigt die App mit ihrer eigenen Ansicht
        if (($d['dnssec'] ?? null) !== null) {
            return self::dnssec($d['dnssec'], (string) $d['aktiv']);
        }
        $zonen = array_map(static fn (string $z): string => rtrim($z, '.'), $d['zonen'] ?? []);
        $zeilen = array_map(static fn (string $z): array => self::item($z, actions: [
            self::act(t('dns.apply_templates'), '/dns/vorlagen', ['zone' => $z], icon: 'add'),
            self::act(t('dns.delete_zone'), '/dns/zones/delete', ['zone' => $z], confirm: t('app.dns_zone_delete_confirm', ['zone' => $z]), destructive: true, icon: 'delete'),
            // Die Einträge einer Zone zeigt die App mit ihrer eigenen Ansicht
        ], path: '/dns/zones/' . $z, icon: 'globe'), $zonen);
        $bereit = (bool) ($d['konfiguriert'] ?? false);

        return self::screen(t('dns.title'), [
            self::section('', [$bereit ? null : self::text(t('dns.not_configured'), 'warn'), self::text((string) ($d['fehler'] ?? ''), 'bad')]),
            self::section(t('dns.zones'), $zeilen === [] ? [self::text(t('dns.zones_empty'))] : $zeilen, t('dns.apply_templates_hint')),
            $bereit ? self::section(t('dns.create_zone'), [], '', self::act(t('dns.create_zone'), '/dns/zones', [],
                [self::field('zone', t('dns.zone_name'), 'url', required: true)])) : null,
            $bereit && Auth::isAdmin() ? self::section(t('dns2.title'), array_map(static fn (array $w): array => self::item($w['name'], $w['ip'], actions: [
                self::act(t('common.delete'), '/dns/secondary', ['remove' => $w['name']], confirm: t('dns2.remove_confirm', ['name' => $w['name']]), destructive: true, icon: 'delete')], icon: 'server'), $d['weitere'] ?? []),
                t('dns2.hint'), self::act(t('dns2.add'), '/dns/secondary', [], [self::field('name', t('dns2.name'), 'url', required: true), self::field('ip', t('dns2.ip'), required: true)])) : null,
        ]);
    }

    public static function mailLog(array $d, string $path): array
    {
        $liste = array_map(static fn (array $m): array => self::item(($m['from'] === '' ? t('mail_queue.bounce') : $m['from']) . ' → ' . $m['to'], $m['reason'], $m['time'] . ' · ' . t('mail_log.state_' . $m['state']),
            match ($m['state']) { 'sent' => 'ok', 'deferred' => 'warn', default => 'bad' }, icon: 'mail'), array_slice($d['entries'] ?? [], 0, 100));

        return self::screen(t('mail_log.title'), [self::section('', $liste !== [] ? $liste : [self::text($d['entries'] === null ? (string) $d['error'] : t('mail_log.empty'))], t('mail_log.intro'))]);
    }

    public static function mailQueue(array $d, string $path): array
    {
        $q = $d['queue'];
        if ($q === null || $q['total'] === 0) {
            return self::screen(t('mail_queue.title'), [self::section('', [$q === null ? self::text((string) $d['error'], 'warn') : self::text(t('mail_queue.empty'))])]);
        }
        $absender = [];
        foreach ($q['senders'] as $wer => $zahl) {
            $absender[] = self::item($wer === '' ? t('mail_queue.bounce') : (string) $wer, '', (string) $zahl, actions: [
                self::act(t('mail_queue.delete_all'), $path . '/delete', ['sender' => (string) $wer], confirm: t('mail_queue.delete_all_confirm', ['count' => (string) $zahl]), destructive: true, icon: 'delete')], icon: 'user');
        }

        return self::screen(t('mail_queue.title'), [
            self::section('', [self::button(self::act(t('mail_queue.flush'), $path . '/flush', icon: 'refresh'))], t('mail_queue.intro')),
            self::section(t('mail_queue.senders'), $absender),
            self::section(t('mail_queue.messages', ['shown' => (string) min(50, count($q['messages'])), 'total' => (string) $q['total']]), array_map(static fn (array $m): array => self::item(
                (string) ($m['recipients'][0]['address'] ?? $m['id']), trim(($m['sender'] === '' ? t('mail_queue.bounce') : $m['sender']) . "\n" . ($m['recipients'][0]['reason'] ?? '')),
                date('d.m. H:i', $m['time']), actions: [self::act(t('common.delete'), $path . '/delete', ['id' => $m['id']], destructive: true, icon: 'delete')], icon: 'mail'), array_slice($q['messages'], 0, 50))),
        ]);
    }

    /** Ziel und Wiederherstellungsdatei nur im Browser: Zugangsdaten gehören nicht hinter einen App-Schlüssel. */
    public static function serverBackup(array $d, string $path): array
    {
        $s = $d['state'];
        if ($s === null || !$s['configured']) {
            return self::screen(t('server_backup.title'), [self::section('', [self::text($s === null ? (string) $d['error'] : t('app.server_backup_setup'))])]);
        }
        $lauf = $s['run'];

        return self::screen(t('server_backup.title'), [
            self::section('', [
                $lauf['state'] === '' ? self::text(t('server_backup.never')) : self::fact(t('server_backup.last'), t('server_backup.state_' . $lauf['state'])),
                $lauf['ok_at'] > 0 ? self::fact(t('server_backup.state_ok'), date('d.m.Y H:i', $lauf['ok_at'])) : null,
                $lauf['state'] === 'failed' ? self::text($lauf['error'], 'bad') : null,
                ($d['recoverySaved'] ?? false) ? null : self::text(t('server_backup.recovery_missing'), 'warn'),
                $lauf['state'] === 'running' ? null : self::button(self::act(t('server_backup.run'), $path . '/run', icon: 'play')),
            ]),
            self::section(t('server_backup.snapshots'), array_map(static fn (array $e): array => self::fact(date('d.m.Y H:i', $e['time']), $e['id'], mono: true), array_slice($lauf['snapshots'], 0, 30))),
        ]);
    }

    /** @param array{enabled: bool, ds: list<string>, dnskey: list<string>, state: string} $s */
    private static function dnssec(array $s, string $zone): array
    {
        $werte = [];
        foreach (['DS' => $s['ds'], 'DNSKEY' => $s['dnskey']] as $art => $liste) {
            foreach ($liste as $wert) {
                $werte[] = self::fact($art, $wert, mono: true);
            }
        }
        $wert = ['zone' => rtrim($zone, '.'), 'enable' => $s['enabled'] ? '0' : '1'];

        return self::screen('DNSSEC', [
            self::section('', [self::text(t('dnssec.state_' . $s['state']), ['pending' => 'warn', 'ok' => 'ok', 'broken' => 'bad'][$s['state']] ?? '')],
                t('dnssec.text_' . $s['state'])),
            self::section('', $werte),
            self::section('', [self::button(self::act(t($s['enabled'] ? 'dnssec.disable' : 'dnssec.enable'), '/dns/dnssec', $wert,
                confirm: $s['enabled'] ? t('dnssec.disable_confirm') : '', destructive: $s['enabled'], icon: 'shield'))]),
        ], subtitle: rtrim($zone, '.'));
    }

    /** Übernahme alter Mails: Stand der letzten und das Formular für eine neue. @param array<string, mixed>|null $u */
    private static function mailFetch(int $id, string $adresse, ?array $u): array
    {
        $stand = (string) ($u['state'] ?? '');
        $werte = $u === null ? [] : ['copied' => (int) ($u['copied'] ?? 0), 'found' => (int) ($u['found'] ?? 0),
            'folder' => (string) ($u['folder'] ?? ''), 'source' => (string) ($u['source'] ?? '')];
        $text = match ($stand) {
            '' => '',
            'running' => t('mail_fetch.running', $werte),
            'done' => t('mail_fetch.done', $werte),
            default => t('mail_fetch.failed', $werte) . "\n" . t('mail_fetch.error_' . MailManager::fetchReason((string) ($u['error'] ?? ''))),
        };
        if ($stand !== 'running' && (int) ($u['skipped'] ?? 0) > 0) {
            $text .= "\n" . t('mail_fetch.skipped', ['count' => (int) $u['skipped']]);
        }

        return self::item($adresse, $text, tone: match ($stand) { '' => '', 'running' => 'info', 'done' => 'ok', default => 'warn' }, actions: $stand === 'running' ? [] : [
            self::act(t('mail_fetch.title'), '/mail/accounts/fetch', ['id' => (string) $id], [
                self::field('server', t('mail_fetch.server'), 'url', $u['host'] ?? '', 'imap.example.com', required: true),
                self::field('user', t('mail_fetch.user'), value: $u['source'] ?? $adresse, required: true),
                self::field('password', t('mail_fetch.password'), 'secure', required: true),
            ], icon: 'download')], icon: 'mail');
    }

    /** @param array<string, mixed>|null $l null legt eine an. @param array<int|string, string> $domains */
    private static function mailList(?array $l, array $domains): array
    {
        return self::act(t($l === null ? 'mail_list.create' : 'mail_list.edit'), '/mail/lists', ['id' => (string) (int) ($l['id'] ?? 0)], [
            $l === null ? self::field('local_part', t('mail.address'), 'url', hint: t('app.mail_list_local'), required: true) : null,
            $l === null ? self::field('domain_id', t('mail.domain_name'), 'select', (string) array_key_first($domains), options: $domains) : null,
            self::field('title', t('mail_list.name'), value: $l['title'] ?? ''),
            self::field('contact', t('mail_list.contact'), 'email', $l['contact'] ?? '', t('mail_list.contact_hint'), required: true),
            self::field('members', t('mail_list.members'), 'multiline', $l['members'] ?? '', t('mail_list.members_hint', ['max' => MailLists::MAX_MEMBERS])),
            self::field('post', t('mail_list.post'), 'select', $l['post'] ?? MailLists::POST[0], options: self::choices(MailLists::POST, 'mail_list.post_')),
            self::field('reply', t('mail_list.reply'), 'select', $l['reply'] ?? MailLists::REPLY[0], options: self::choices(MailLists::REPLY, 'mail_list.reply_')),
            self::field('posters', t('mail_list.posters'), 'multiline', $l['posters'] ?? ''),
        ], icon: $l === null ? 'add' : 'edit');
    }

    public static function mail(array $d, string $path): array
    {
        $domains = $konten = $grenzen = $holen = [];
        foreach ($d['domains'] ?? [] as $m) {
            $id = ['id' => (string) (int) $m['id']];
            $domains[] = self::item((string) $m['domain'], (string) ($m['forward_to'] ?? '') === '' ? '' : t('mail.badge_forward', ['domain' => (string) $m['forward_to']]),
                t((int) $m['spam_filter'] === 1 ? 'mail.badge_spam_on' : 'mail.badge_spam_off'), actions: [
                    self::act(t('mail.domain_settings'), '/mail/domains/settings', $id, [
                        self::field('spam_filter', t('mail.spam_filter'), 'toggle', $m['spam_filter'], t('mail.spam_filter_hint')),
                        self::field('catch_all', t('mail.catch_all'), 'email', $m['catch_all'], t('mail.catch_all_hint')),
                        self::field('forward_to', t('mail.forward_to'), 'url', $m['forward_to'], t('mail.forward_to_hint')),
                    ], icon: 'settings'),
                    self::act(t('mail.delete_domain'), '/mail/domains/delete', $id, confirm: t('app.mail_domain_delete_confirm', ['domain' => (string) $m['domain']]),
                        destructive: true, icon: 'delete'),
                ], icon: 'mail');
        }
        foreach ($d['konten'] ?? [] as $k) {
            $adresse = (string) $k['local_part'] . '@' . (string) $k['domain'];
            $mb = (int) ($k['quota_mb'] ?? 0);
            $holen[] = self::mailFetch((int) $k['id'], $adresse, $d['uebernahmen'][$adresse] ?? null);
            $konten[] = self::item($adresse, (string) ($k['forward_to'] ?? '') === '' ? '' : t('mail.badge_mailbox_forward', ['address' => (string) $k['forward_to']]),
                $mb === 0 ? t('plan.unlimited') : $mb . ' MB', actions: [
                    self::act(t('mail.mailbox_settings'), '/mail/accounts/settings', ['id' => (string) (int) $k['id']], [
                        self::field('password', t('mail.password_new'), 'secure', hint: t('mail.password_keep')),
                        ($d['darfKontingent'] ?? false) ? self::field('quota_mb', t('mail.quota') . ' (MB)', 'number', $mb, t('mail.quota_hint')) : null,
                        self::field('forward_to', t('mail.mailbox_forward'), 'email', $k['forward_to'] ?? ''),
                        self::field('forward_keep', t('mail.forward_keep'), 'toggle', $k['forward_keep'] ?? true),
                        self::field('send_any', t('mail.send_any', ['domain' => (string) $k['domain']]), 'toggle', (int) ($k['send_any'] ?? 0) === 1, t('mail.send_any_hint')),
                        // Die Route gibt den Wert ohnehin nur Administratoren frei
                        Auth::isAdmin() ? self::field('send_limit', t('mail.send_limit'), 'number', $k['send_limit'] ?? '', t('mail.send_limit_hint', ['default' => (string) ($d['sendeVorgabe'] ?? 0)])) : null,
                    ], icon: 'settings')], icon: 'user');
        }
        foreach ($d['kontingent'] ?? [] as $dim => $zeile) {
            $grenzen[] = self::quota(t('mail.quota_' . $dim), $zeile, str_ends_with((string) $dim, '_mb') ? 'MB' : '');
        }
        $bereit = (bool) ($d['helperVorhanden'] ?? false);
        $auswahl = array_column($d['domains'] ?? [], 'domain', 'id');
        $listen = array_map(static fn (array $l): array => self::item($l['local_part'] . '@' . $l['domain'],
            t('mail_list.count', ['count' => $l['members'] === '' ? 0 : substr_count((string) $l['members'], "\n") + 1]) . ' · ' . t('mail_list.post_' . $l['post']), actions: [
                self::mailList($l, $auswahl),
                self::act(t('common.delete'), '/mail/lists/delete', ['id' => (string) (int) $l['id']], confirm: t('mail_list.delete_confirm'), destructive: true, icon: 'delete'),
            ], icon: 'mail'), $d['listen'] ?? []);
        $vorschlaege = array_map(static fn (string $v): ?array => self::button(self::act($v, '/mail/domains', ['domain' => $v], icon: 'add')), $d['vorschlaege'] ?? []);

        return self::screen(t('mail.title'), [
            Auth::isAdmin() && ($d['helperVorhanden'] ?? false) ? self::section('', [self::link(t('mail_queue.title'), '/mail/queue', 'clock')]) : null,
            ($d['helperVorhanden'] ?? false) && ($d['domains'] ?? []) !== [] ? self::section('', [self::link(t('mail_log.title'), '/mail/log', 'logs')]) : null,
            ($d['helperVorhanden'] ?? false) ? null : self::section('', [self::text(t('mail.not_installed'), 'warn')]),
            self::section(t('mail.quota_heading'), $grenzen),
            self::section(t('mail.domains'), $domains === [] ? [self::text(t('mail.domains_empty'))] : $domains),
            self::section(t('mail.suggestions_title'), $vorschlaege, $vorschlaege === [] ? '' : t('mail.suggestions_hint')),
            self::section(t('mail.add_other_domain'), [], '', self::act(t('mail.add_domain'), '/mail/domains', [],
                [self::field('domain', t('mail.domain_name'), 'url', required: true)])),
            self::section(t('mail.accounts'), $konten),
            $bereit && $holen !== [] ? self::section(t('mail_fetch.title'), $holen, t('mail_fetch.hint')) : null,
            $bereit && $auswahl !== [] ? self::section(t('mail_list.title'), [...$listen, self::button(self::mailList(null, $auswahl))], t('mail_list.hint')) : null,
        ], poll: in_array('running', array_column($d['uebernahmen'] ?? [], 'state'), true));
    }

    public static function games(array $d, string $path): array
    {
        $admin = (bool) ($d['admin'] ?? false);
        $bestand = $d['inventory'] ?? null;
        $lokal = array_column($d['servers'] ?? [], null, 'ptero_server_id');
        $zeilen = array_map(static function (array $s) use ($bestand, $lokal, $admin): array {
            $l = $bestand === null ? $s : ($lokal[$s['internal_id'] ?? 0] ?? []);
            $text = implode(' · ', array_filter([(string) ($l['egg_name'] ?? ''), (string) ($admin ? ($s['node'] ?? '') : ($s['address'] ?? ''))]));

            return $bestand === null ? self::item((string) $s['name'], $text, icon: 'game')
                : self::link((string) $s['name'], '/games/' . (string) $s['identifier'], 'game', $text);
        }, $bestand ?? $d['servers'] ?? []);
        $grenzen = [];
        foreach ($d['quota'] ?? [] as $dim => $zeile) {
            $grenzen[] = self::quota(t('games.quota_' . $dim), $zeile);
        }
        $spiele = $d['eggs'] ?? [];

        return self::screen(t('games.title'), [
            self::section('', [self::text((string) ($d['error'] ?? ''), 'bad'), self::text((string) ($d['opsError'] ?? ''), 'warn')]),
            self::section(t('games.quota_heading'), $grenzen),
            self::section(t('games.servers_heading'), $zeilen === [] ? [self::text(t('games.no_servers'))] : $zeilen),
            ($d['pending'] ?? false) ? self::section('', [self::text(t('games.provision_pending'), 'warn'),
                self::button(self::act(t('games.provision_retry'), '/games/retry'))]) : null,
            ($d['canCreate'] ?? false) && !($d['pending'] ?? false) && $spiele !== [] ? self::section('', [self::link(t('games.create_heading'), '/games/new', 'add')]) : null,
            $admin && $spiele !== [] ? self::section('', [self::link(t('nav.eggs'), '/games/eggs', 'package', t('eggs.count', ['count' => (string) count($spiele)]))]) : null,
        ]);
    }

    /** Erst das Spiel wählen, dann das Formular mit den Variablen genau dieses Spiels. */
    public static function gameNew(array $d, string $path): array
    {
        $egg = $d['egg'];
        if ($egg === null) {
            $nests = [];
            foreach ($d['eggs'] as $e) {
                $nests[$e['nest']][] = self::link((string) $e['name'], '/games/new?egg=' . (int) $e['id'], 'game');
            }

            return self::screen(t('games.egg'), array_map(static fn (string|int $n, array $z): array => self::section((string) $n, $z), array_keys($nests), $nests));
        }
        $f = $d['form'];
        if (!$f['fits']) {
            return self::screen((string) $egg['name'], [self::section('', [self::text(t('games.capacity_exhausted'), 'warn')])]);
        }
        $hosts = ['0' => t('games.node_auto')];
        foreach ($d['nodes'] as $n) {
            $hosts[(string) (int) $n['id']] = (string) $n['name'] . ($n['maintenance'] ? ' · ' . t('games.node_maintenance') : '');
        }

        return self::screen((string) $egg['name'], [self::section('', [], '', self::act(t('games.install'), '/games/create', ['egg' => (string) (int) $egg['id']], [
            self::field('name', t('games.server_name'), required: true),
            count($hosts) > 1 ? self::field('node', t('games.node'), 'select', '0', options: $hosts) : null,
            self::field('memory', t('games.memory'), 'number', $f['memory'], required: true),
            self::field('disk', t('games.disk'), 'number', $f['disk'], required: true),
            self::field('cpu', t('games.cpu'), 'number', $f['cpu'], required: true),
            ...array_map(static fn (array $v): array => self::field('env[' . $v['env'] . ']', (string) $v['name'], $v['options'] !== [] ? 'select' : 'code',
                $v['options'] !== [] && !in_array($v['default'], $v['options'], true) ? $v['options'][0] : $v['default'], (string) $v['description'], required: $v['required'],
                options: array_combine($v['options'], array_map(static fn (string $o): string => $o === '' ? '–' : $o, $v['options']))), $egg['variables']),
        ]))]);
    }

    /** Eggs ansehen. Hochladen und importieren geht im Browser. */
    public static function gameEggs(array $d, string $path): array
    {
        $teile = array_map(static fn (array $n): array => self::section((string) $n['name'], $n['eggs'] === [] ? [self::text(t('eggs.nest_empty'))]
            : array_map(static fn (array $e): array => self::link((string) $e['name'], '/games/eggs/' . (int) $n['id'] . '/' . (int) $e['id'], 'game',
                $e['servers'] > 0 ? t('eggs.servers', ['count' => (string) $e['servers']]) : ''), $n['eggs'])), $d['nests'] ?? []);

        return self::screen(t('nav.eggs'), [self::section('', [self::text((string) ($d['error'] ?? ''), 'bad')], t('eggs.app_hint')), ...$teile]);
    }

    public static function gameEgg(array $d, string $path): array
    {
        $e = $d['egg'];

        return self::screen((string) $e['name'], [
            self::section('', [self::text((string) $e['description']), self::fact(t('eggs.author'), (string) $e['author'])]),
            self::section(t('eggs.images'), array_map(static fn (string $b): array => self::fact('', $b, mono: true), array_values($e['images']))),
            self::section(t('eggs.startup'), [self::log((string) $e['startup'])]),
            self::section(t('eggs.variables'), array_map(static fn (array $v): array => self::item((string) $v['name'], $v['env'] . ($v['default'] === '' ? '' : ' = ' . $v['default'])), $e['variables'])),
        ]);
    }

    public static function game(array $d, string $path): array
    {
        $s = $d['server'] ?? null;
        if (!is_array($s)) {
            return self::screen(t('games.title'), [self::section('', [self::text((string) ($d['error'] ?? '') ?: t('app.unavailable'), 'bad')])]);
        }
        $name = (string) $s['name'];
        $daten = $d['data'] ?? [];
        $fehler = self::section('', [self::text((string) ($d['error'] ?? ''), 'bad')]);
        if (Input::query('tab') === '') {
            return self::screen($name, [...self::gameHub((string) $d['id'], $s, $d['tabs'] ?? [], $path)]);
        }

        return self::screen(t(match ($d['tab']) { 'settings' => 'games.server_settings', default => 'games.' . $d['tab'] }), [$fehler, ...match ($d['tab']) {
            'files' => self::gameFiles($daten, $path),
            'backups' => self::gameBackups($daten, $path),
            'startup' => self::gameStartup($daten, $path),
            'network' => self::gameNetwork($daten, $path),
            'schedules' => self::gameSchedules($daten, $path),
            'settings' => self::gameSettings($s, $path),
            default => [],
        }], subtitle: $name);
    }

    /** @return list<array<string, mixed>> */
    private static function gameHub(string $id, array $s, array $tabs, string $path): array
    {
        $stand = 'unknown';
        $last = [];
        try {
            $r = (new GameOperations())->resources($id);
            $stand = $r['state'];
            $last = [
                self::fact(t('games.memory'), bytes_text($r['memory'])),
                self::fact(t('games.cpu'), number_format($r['cpu'], 1, ',', '.') . ' %'),
                self::fact(t('games.disk'), bytes_text($r['disk'])),
            ];
        } catch (\RuntimeException $fehler) {
            $last = [self::text($fehler->getMessage(), 'warn')];
        }
        $laeuft = $stand === 'running';

        return [
            self::section('', [
                self::fact(t('games.status'), t('games.state_' . (in_array($stand, ['running', 'offline', 'starting', 'stopping'], true) ? $stand : 'unknown')),
                    $laeuft ? 'ok' : ''),
                ...$last,
                $laeuft ? null : self::button(self::act(t('games.start'), $path . '/power', ['signal' => 'start'], icon: 'play')),
                $laeuft ? self::button(self::act(t('games.restart'), $path . '/power', ['signal' => 'restart'], icon: 'refresh')) : null,
                $laeuft ? self::button(self::act(t('games.stop'), $path . '/power', ['signal' => 'stop'], icon: 'pause')) : null,
                $stand === 'offline' ? null : self::button(self::act(t('games.kill'), $path . '/power', ['signal' => 'kill'], confirm: t('app.games_kill_confirm'), destructive: true)),
                $laeuft ? self::button(self::act(t('games.command'), $path . '/command', [], [self::field('command', t('games.command'), 'code', required: true)], icon: 'code')) : null,
            ]),
            self::section('', array_values(array_filter(array_map(static fn (string $tab): ?array => $tab === 'console' ? null
                : self::link(t($tab === 'settings' ? 'games.server_settings' : 'games.' . $tab), $path . '?tab=' . $tab, match ($tab) {
                    'files' => 'folder', 'backups' => 'archive', 'startup' => 'play', 'network' => 'globe', 'schedules' => 'clock', default => 'settings' }), $tabs)))),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function gameFiles(array $d, string $path): array
    {
        $dir = (string) ($d['directory'] ?? '/');
        $aktion = $path . '/files';
        if (isset($d['text'])) {
            return [self::section((string) $d['file'], [], '', self::act(t('games.save'), $aktion, ['action' => 'write', 'dir' => $dir, 'file' => (string) $d['file']],
                [self::field('contents', (string) $d['file'], 'code_multiline', $d['text'])]))];
        }
        $zeilen = [];
        foreach ($d['files'] ?? [] as $f) {
            $name = (string) $f['name'];
            $datei = !empty($f['is_file']);
            $voll = rtrim($dir, '/') . '/' . $name;
            $ziel = $datei ? ((int) $f['size'] <= GameOperations::TEXT_LIMIT ? $path . '?tab=files&dir=' . rawurlencode($dir) . '&file=' . rawurlencode($name) : '')
                : $path . '?tab=files&dir=' . rawurlencode($voll);
            $wert = ['dir' => $dir, 'file' => $name];
            $zeilen[] = self::item($name, $datei ? bytes_text((int) $f['size']) : '', actions: [
                $datei ? self::act(t('games.download'), $path . '/download', ['file' => $voll], icon: 'download') : [],
                self::act(t('games.rename'), $aktion, ['action' => 'rename'] + $wert, [self::field('new_name', t('games.new_file_name'), value: $name, required: true)], icon: 'edit'),
                $datei && preg_match('/\.(zip|tar|gz|tgz|7z|rar)$/i', $name) === 1
                    ? self::act(t('games.unpack'), $aktion, ['action' => 'unpack'] + $wert, confirm: t('games.confirm_unpack'), icon: 'package') : [],
                self::act(t('games.delete'), $aktion, ['action' => 'remove'] + $wert, confirm: t('games.confirm_file_delete', ['name' => $name]), destructive: true, icon: 'delete'),
            ], path: $ziel, icon: $datei ? 'file' : 'folder');
        }

        return [
            self::section($dir, $zeilen === [] ? [self::text(t('games.files_empty'))] : $zeilen),
            self::section('', [
                self::button(self::act(t('games.upload'), $aktion, ['action' => 'upload', 'dir' => $dir], [self::field('upload', t('games.upload'), 'file', hint: t('games.upload_hint'), required: true)], icon: 'upload')),
                self::button(self::act(t('games.new_folder'), $aktion, ['action' => 'mkdir', 'dir' => $dir], [self::field('file', t('games.server_name'), required: true)], icon: 'folder')),
            ]),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function gameBackups(array $d, string $path): array
    {
        $aktion = $path . '/backup';
        $zeilen = [];
        foreach ($d['backups'] ?? [] as $b) {
            $b = $b['attributes'] ?? $b;
            $wert = ['backup' => (string) $b['uuid']];
            $fertig = ($b['completed_at'] ?? null) !== null;
            $gut = $fertig && !empty($b['is_successful']);
            $fest = !empty($b['is_locked']);
            $zeilen[] = self::item((string) $b['name'], (string) $b['created_at'] . ' · ' . bytes_text((int) ($b['bytes'] ?? 0)),
                t($gut ? 'games.backup_ready' : ($fertig ? 'games.backup_failed' : 'games.backup_progress')), $gut ? 'ok' : ($fertig ? 'bad' : 'info'), [
                    $gut ? self::act(t('games.download'), $path . '/download', $wert, icon: 'download') : [],
                    $gut ? self::act(t('games.restore'), $aktion, ['action' => 'restore'] + $wert, confirm: t('games.confirm_restore'), icon: 'restore') : [],
                    $gut ? self::act(t($fest ? 'games.unlock_backup' : 'games.lock_backup'), $aktion, ['action' => 'lock'] + $wert, icon: 'lock') : [],
                    $fest || !$fertig ? [] : self::act(t('games.delete'), $aktion, ['action' => 'delete'] + $wert, confirm: t('games.confirm_backup_delete'), destructive: true, icon: 'delete'),
                ], icon: 'archive');
        }

        return [
            self::section('', $zeilen === [] ? [self::text(t('games.backups_empty'))] : $zeilen),
            self::section('', [self::button(self::act(t('games.backup_create'), $aktion, ['action' => 'create'],
                [self::field('name', t('games.backup_name'), value: date('Y-m-d H:i'), required: true)], icon: 'add'))]),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function gameStartup(array $d, string $path): array
    {
        $zeilen = [];
        foreach ($d['startup']['data'] ?? [] as $v) {
            $v = $v['attributes'] ?? $v;
            $wert = (string) ($v['server_value'] ?? $v['default_value'] ?? '');
            $zeilen[] = self::item((string) $v['name'], trim((string) ($v['description'] ?? '')), $wert === '' ? '–' : mb_strimwidth($wert, 0, 30, '…'), actions: empty($v['is_editable']) ? [] : [
                self::act(t('common.edit'), $path . '/variable', ['key' => (string) $v['env_variable']], [self::field('value', (string) $v['name'], 'code', $wert)], icon: 'edit')]);
        }

        return [self::section('', $zeilen === [] ? [self::text(t('games.startup_empty'))] : $zeilen)];
    }

    /** @return list<array<string, mixed>> */
    private static function gameNetwork(array $d, string $path): array
    {
        $aktion = $path . '/network';
        $zeilen = [];
        foreach ($d['allocations'] ?? [] as $p) {
            $p = $p['attributes'] ?? $p;
            $wert = ['allocation' => (string) (int) $p['id']];
            $haupt = !empty($p['is_default']);
            $zeilen[] = self::item((string) (($p['ip_alias'] ?? '') ?: $p['ip']) . ':' . (int) $p['port'], (string) ($p['notes'] ?? ''),
                $haupt ? t('games.primary_address') : '', 'ok', [
                    self::act(t('games.notes'), $aktion, ['action' => 'notes'] + $wert, [self::field('notes', t('games.notes'), value: $p['notes'] ?? '')], icon: 'edit'),
                    $haupt ? [] : self::act(t('games.make_primary'), $aktion, ['action' => 'primary'] + $wert),
                    $haupt ? [] : self::act(t('games.delete'), $aktion, ['action' => 'remove'] + $wert, confirm: t('games.confirm_port_remove'), destructive: true, icon: 'delete'),
                ], icon: 'globe');
        }

        return [self::section('', [...$zeilen, self::button(self::act(t('games.add_port'), $aktion, ['action' => 'add'], icon: 'add'))])];
    }

    /** @return list<array<string, mixed>> */
    private static function gameSchedules(array $d, string $path): array
    {
        $aktion = $path . '/schedule';
        $zeilen = [];
        foreach ($d['schedules'] ?? [] as $z) {
            $z = $z['attributes'] ?? $z;
            $wert = ['schedule' => (string) (int) $z['id']];
            $an = !empty($z['is_active']);
            $c = $z['cron'] ?? [];
            $zeilen[] = self::item((string) $z['name'], implode(' ', array_map(static fn (string $teil): string => (string) ($c[$teil] ?? '*'),
                ['minute', 'hour', 'day_of_month', 'month', 'day_of_week'])), t($an ? 'games.schedule_active' : 'games.schedule_paused'), $an ? 'ok' : '', [
                    self::act(t('games.run_now'), $aktion, ['action' => 'execute'] + $wert, icon: 'play'),
                    self::act(t($an ? 'games.pause' : 'games.resume'), $aktion, ['action' => $an ? 'pause' : 'resume'] + $wert, icon: $an ? 'pause' : 'play'),
                    self::act(t('games.delete'), $aktion, ['action' => 'delete'] + $wert, confirm: t('games.confirm_schedule_delete'), destructive: true, icon: 'delete'),
                ], icon: 'clock');
        }

        return [
            self::section('', $zeilen === [] ? [self::text(t('games.schedules_empty'))] : $zeilen),
            self::section(t('games.schedule_create'), [], t('games.schedule_cron_hint'), self::act(t('games.schedule_create'), $aktion, ['action' => 'create'], [
                self::field('name', t('games.server_name'), required: true),
                self::field('cron', t('games.schedule_cron'), 'code', '0 5 * * *', required: true),
                self::field('task', t('app.game_task'), 'select', 'restart',
                    options: ['restart' => t('games.restart'), 'backup' => t('games.backup_create'), 'command' => t('games.command')]),
                self::field('command', t('games.schedule_command'), 'code'),
                self::field('only_online', t('games.schedule_online'), 'toggle', true),
            ])),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function gameSettings(array $s, string $path): array
    {
        $aktion = $path . '/settings';
        $name = (string) $s['name'];

        return [
            self::section(t('games.rename'), [], '', self::act(t('games.save'), $aktion, ['action' => 'rename'], [self::field('name', t('games.server_name'), value: $name, required: true)])),
            self::section(t('games.limits'), [], '', self::act(t('games.save'), $aktion, ['action' => 'limits'], [
                self::field('memory', t('games.memory'), 'number', $s['limits']['memory'] ?? 0),
                self::field('disk', t('games.disk'), 'number', $s['limits']['disk'] ?? 0),
                self::field('cpu', t('games.cpu'), 'number', $s['limits']['cpu'] ?? 0),
                self::field('backups', t('games.backup_limit'), 'number', $s['feature_limits']['backups'] ?? 0),
                self::field('allocations', t('games.network_limit'), 'number', $s['feature_limits']['allocations'] ?? 0),
            ])),
            self::section('', [
                Auth::isAdmin() ? self::button(self::act(t('games.reinstall'), $aktion, ['action' => 'reinstall'], confirm: t('games.confirm_reinstall'), destructive: true)) : null,
                self::button(self::act(t('games.delete_server'), $path . '/delete', [], [self::field('name', t('games.delete_name', ['name' => $name]), required: true)],
                    t('games.confirm_server_delete'), true, 'delete')),
            ]),
        ];
    }
}
