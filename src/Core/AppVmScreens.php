<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/** Bildschirme der App für virtuelle Maschinen. Die Konsole gibt es nur im Browser. */
trait AppVmScreens
{
    /** @param ?array<string, mixed> $m @return array{0: string, 1: string} Text und Ton */
    private static function vmStatus(?array $m): array
    {
        return match (true) {
            $m === null => [t('vms.status_unknown'), ''],
            $m['busy'] => [t('vms.status_job_' . str_replace('-', '_', $m['job']['action'])), 'info'],
            !$m['created'] => [t('vms.status_create_failed'), 'bad'],
            $m['status'] === 'running' => [t('vms.status_running'), 'ok'],
            default => [t('vms.status_' . $m['status']), $m['status'] === 'stopped' ? '' : 'bad'],
        };
    }

    /** @return list<array<string, mixed>> */
    private static function vmAccess(): array
    {
        return [self::field('password', t('vms.root_password'), 'secure', '', t('vms.root_password_hint', ['count' => VmManager::MIN_PASSWORD]), required: true),
            self::field('ssh_keys', t('vms.ssh_keys'), 'code_multiline', '', t('vms.ssh_keys_hint'))];
    }

    public static function vms(array $d, string $path): array
    {
        $hinweis = $d['support'];
        $voll = $hinweis['level'] === VmSupport::FULL;
        $besitzer = ['0' => t('vms.no_owner')];
        foreach ($d['users'] as $u) {
            $besitzer[(string) (int) $u['id']] = (string) $u['email'];
        }
        $grenzen = [];
        foreach ($d['quota'] as $feld => $zeile) {
            $grenzen[] = self::quota(t('vms.quota_' . $feld), $zeile);
        }

        return self::screen(t('vms.title'), [
            $voll || !$d['admin'] ? null : self::section('', [
                self::text(t($hinweis['level'] === VmSupport::NONE ? 'vms.support_none' : 'vms.support_container') . ' ' . t('vms.support_' . $hinweis['reason']), $hinweis['level'] === VmSupport::NONE ? 'bad' : 'warn'),
            ]),
            $d['error'] === null ? null : self::section('', [self::text($d['admin'] ? (string) $d['error'] : t('vms.unavailable'), 'bad')]),
            $d['ready'] ? null : self::section(t('vms.setup_heading'), [self::text(t('vms.not_set_up')),
                $d['admin'] && $d['setupProblem'] === '' && ($d['job'] === null || $d['job']['status'] === UpdateManager::JOB_FAILED) && $d['freeGb'] >= 15 ? self::button(self::act(t('vms.setup_button'), '/vms/setup', [],
                    [self::field('size', t('vms.setup_size') . ' (GB)', 'number', max(10, (int) floor($d['freeGb'] * .6)), t('vms.setup_size_hint', ['free' => $d['freeGb']]), required: true)], icon: 'download')) : null]),
            self::section(t('vms.list'), $d['vms'] === [] ? [self::text(t('vms.empty'))] : array_map(static function (array $vm) use ($d): array {
                [$text, $ton] = self::vmStatus($d['state']['machines'][(int) $vm['id']] ?? null);

                return self::link((string) $vm['name'], '/vms/' . (int) $vm['id'], 'server', VmCatalog::name((string) $vm['image']), $text, $ton);
            }, $d['vms'])),
            $d['mayCreate'] ? self::section(t('vms.create'), [], '', self::act(t('vms.create'), '/vms', $voll ? [] : ['type' => 'container'], [
                self::field('name', t('vms.name'), hint: t('vms.name_hint'), required: true),
                self::field('image', t('vms.image'), 'select', 'debian-13', options: VmCatalog::IMAGES),
                $voll ? self::field('type', t('vms.type'), 'select', 'vm', options: self::choices(['vm', 'container'], 'vms.type_')) : null,
                self::field('cpu', t('vms.cpu'), 'number', 1, required: true),
                self::field('memory_mb', t('vms.memory'), 'number', 1024, required: true),
                self::field('disk_gb', t('vms.disk'), 'number', 10, required: true),
                ...self::vmAccess(),
                $d['admin'] ? self::field('owner_id', t('vms.owner'), 'select', '0', options: $besitzer) : null,
            ])) : null,
            $grenzen === [] || !$d['ready'] ? null : self::section(t('vms.quota_heading'), $grenzen),
        ]);
    }

    public static function vm(array $d, string $path): array
    {
        $vm = $d['vm'];
        $m = $d['m'];
        $name = (string) $vm['name'];
        [$text, $ton] = self::vmStatus($m);
        $frei = $m !== null && $m['created'] && !$m['busy'];
        $laeuft = $frei && $m['status'] === 'running';
        $macht = static fn (string $a, string $icon, string $frage = ''): array => self::button(self::act(t('vms.action_' . $a), $path . '/power', ['action' => $a], confirm: $frage, destructive: $a === 'kill', icon: $icon));
        $ports = array_map(static fn (array $p): array => self::item($d['state']['address'] . ':' . $p['listen'], t('vms.port_inside') . ': ' . $p['target'] . ' ' . strtoupper($p['protocol']), actions: $frei ? [
            self::act(t('common.delete'), $path . '/ports/delete', ['protocol' => $p['protocol'], 'listen' => (string) $p['listen']], confirm: t('vms.port_delete_confirm'), destructive: true, icon: 'delete')] : []), $m['ports'] ?? []);
        $snaps = array_map(static fn (array $s): array => self::item($s['created'] > 0 ? date(t('vms.date_format'), $s['created']) : $s['name'], $s['name'], actions: $frei ? [
            self::act(t('vms.snapshot_restore'), $path . '/snapshots', ['action' => 'restore', 'snapshot' => $s['name']], confirm: t('vms.snapshot_restore_confirm'), destructive: true, icon: 'refresh'),
            self::act(t('common.delete'), $path . '/snapshots', ['action' => 'snapshot-delete', 'snapshot' => $s['name']], confirm: t('vms.snapshot_delete_confirm'), destructive: true, icon: 'delete')] : []), array_reverse($m['snapshots'] ?? []));
        $bestaetigen = self::field('confirm', t('vms.confirm_name', ['name' => $name]), required: true);

        return self::screen($name, [
            self::section('', [
                self::text((string) ($d['error'] ?? ($m === null ? t('vms.gone') : '')), 'bad'),
                self::fact(t('vms.image'), VmCatalog::name((string) $vm['image']) . ', ' . t('vms.type_' . $vm['type'])),
                self::fact('Status', $text, $ton),
                ($m['job']['state'] ?? '') === 'failed' ? self::text($m['job']['error'] === 'interrupted' ? t('vms.interrupted') : (string) $m['job']['error'], 'bad') : null,
                self::fact(t('vms.cpu'), (int) $vm['cpu']),
                self::fact(t('vms.memory_short'), bytes_text((int) $vm['memory_mb'] * 1048576)),
                self::fact(t('vms.disk_short'), (int) $vm['disk_gb'] . ' GB'),
                ...($laeuft ? [$macht('restart', 'refresh'), $macht('stop', 'pause'), $macht('kill', 'close', t('vms.kill_confirm'))] : ($frei ? [$macht('start', 'play')] : [])),
            ]),
            $m === null ? null : self::section(t('vms.ports'), $ports, t('vms.ports_intro', ['address' => $d['state']['address']]), $frei ? self::act(t('vms.port_add'), $path . '/ports', [], [
                self::field('target', t('vms.port_inside'), 'number', required: true),
                self::field('protocol', t('vms.port_protocol'), 'select', 'tcp', options: ['tcp' => 'TCP', 'udp' => 'UDP']),
                self::field('listen', t('vms.port_outside'), 'number', hint: t('vms.port_auto')),
            ]) : null),
            $m === null ? null : self::section(t('vms.tab_snapshots'), [...$snaps,
                $frei ? self::button(self::act(t('vms.snapshot_create'), $path . '/snapshots', ['action' => 'snapshot'], icon: 'add')) : null,
                $frei ? self::button(self::act(t($m['auto'] ? 'vms.auto_disable' : 'vms.auto_enable'), $path . '/snapshots/auto', ['enabled' => $m['auto'] ? '0' : '1'], icon: 'clock')) : null,
            ], t('vms.snapshots_intro') . ' ' . t($m['auto'] ? 'vms.auto_on' : 'vms.auto_off')),
            self::section(t('app.more'), [
                $frei ? self::button(self::act(t('vms.resize'), $path . '/size', [], [
                    self::field('cpu', t('vms.cpu'), 'number', (int) $vm['cpu'], required: true), self::field('memory_mb', t('vms.memory'), 'number', (int) $vm['memory_mb'], required: true),
                    self::field('disk_gb', t('vms.disk'), 'number', (int) $vm['disk_gb'], t('vms.resize_intro_' . $vm['type']), required: true)], icon: 'settings')) : null,
                $laeuft && !VmCatalog::isWindows((string) $vm['image']) ? self::button(self::act(t('vms.password_heading'), $path . '/password', [], [self::field('password', t('vms.root_password'), 'secure', required: true)], icon: 'key')) : null,
                $m === null || $m['busy'] || VmCatalog::isWindows((string) $vm['image']) ? null : self::button(self::act(t('vms.rebuild'), $path . '/rebuild', [], [self::field('image', t('vms.image'), 'select', (string) $vm['image'], t('vms.rebuild_intro'), VmCatalog::IMAGES), ...self::vmAccess(), $bestaetigen], destructive: true, icon: 'refresh')),
                self::button(self::act(t('vms.delete'), $path . '/delete', [], [$bestaetigen], destructive: true, icon: 'delete')),
            ], t('vms.responsibility')),
        ]);
    }
}
