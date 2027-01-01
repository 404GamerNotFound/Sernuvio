<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/** Bildschirme der App: Docker auf diesem Server. */
trait AppContainerScreens
{
    private static function containerTone(string $state): string
    {
        return ['running' => 'ok', 'loading' => 'info', 'updating' => 'info', 'restarting' => 'warn', 'failed' => 'bad'][$state] ?? '';
    }

    public static function containers(array $d, string $path): array
    {
        $laeuft = $d['job'] !== null && in_array($d['job']['status'], [UpdateManager::JOB_PENDING, UpdateManager::JOB_RUNNING], true);
        $warten = $laeuft;
        $eigene = [];
        foreach ($d['rows'] as $r) {
            $z = Containers::state($r, $d['state']);
            $warten = $warten || $z['busy'];
            $eigene[] = self::link((string) $r['name'], '/containers/' . (int) $r['id'], 'box', (string) $r['image'], t('ct.state_' . $z['state']), self::containerTone($z['state']));
        }
        $andere = [];
        foreach ($d['state']['containers'] ?? [] as $c) {
            if (($c['own'] ?? 0) > 0) {
                continue;
            }
            $zustand = in_array($c['state'], ['running', 'restarting', 'paused'], true) ? (string) $c['state'] : 'stopped';
            $name = $c['website'] > 0 ? (string) $c['domain'] : (DockerApps::isGameServer((string) $c['name']) ? t('docker.game_server') : (string) $c['name']);
            $ziel = $c['website'] > 0 ? '/websites/' . (int) $c['website'] . '/docker' : (($c['manage'] ?? false) ? '/containers/other?name=' . rawurlencode((string) $c['name']) : '');
            $andere[] = $ziel === '' ? self::fact($name, t('ct.state_' . $zustand), self::containerTone($zustand)) : self::link($name, $ziel, 'box', (string) $c['image'], t('ct.state_' . $zustand), self::containerTone($zustand));
        }

        return self::screen(t('docker.title'), [
            $d['error'] === '' ? null : self::section('', [self::text((string) $d['error'], 'bad')]),
            $d['ready'] ? null : self::section(t('docker.setup_title'), [self::text(t($laeuft ? 'secaudit.tool_running' : 'docker.setup_hint')), self::text((string) $d['setupProblem'], 'warn'),
                $laeuft || $d['setupProblem'] !== '' ? null : self::button(self::act(t('docker.setup_title'), '/containers/setup', icon: 'download'))]),
            $d['ready'] ? self::section(t('ct.own'), $eigene === [] ? [self::text(t('ct.none'))] : $eigene) : null,
            $d['ready'] ? self::section(t('ct.new'), [self::link(t('ct.preset_none'), '/containers/new', 'add'),
                ...array_map(static fn (string $k): array => self::link(Containers::PRESETS[$k]['name'], '/containers/new?preset=' . $k, 'add', Containers::PRESETS[$k]['image']), array_map(strval(...), array_keys(Containers::PRESETS)))]) : null,
            $andere === [] ? null : self::section(t('ct.others'), $andere),
            $d['ready'] ? self::section('', [self::button(self::act(t('ct.prune'), '/containers/prune', confirm: t('ct.prune_confirm'), icon: 'trash'))], t('ct.prune_hint')) : null,
        ], $warten);
    }

    /** @param array<string, mixed> $v @return list<array<string, mixed>> */
    private static function containerFields(array $v): array
    {
        $aus = [];
        foreach (['name' => 'code', 'image' => 'code', 'ports' => 'code_multiline', 'volumes' => 'code_multiline', 'env' => 'code_multiline', 'memory' => 'number', 'cpus' => 'code', 'group' => 'code', 'command' => 'code'] as $feld => $art) {
            $aus[] = self::field($feld, t('ct.field_' . $feld), $art, $feld === 'memory' ? (int) $v[$feld] : (string) $v[$feld], t('ct.field_' . $feld . '_hint'), required: in_array($feld, ['name', 'image', 'memory', 'cpus'], true));
        }

        return [...$aus, self::field('autostart', t('ct.field_autostart'), 'toggle', $v['autostart'] ? '1' : '0')];
    }

    public static function containerNew(array $d, string $path): array
    {
        return self::screen(t('ct.new'), [self::section('', [self::text(t('ct.trust'), 'warn')], t('ct.new_intro'), self::act(t('ct.create'), '/containers', [], self::containerFields($d['values'])))]);
    }

    public static function container(array $d, string $path): array
    {
        $c = $d['container'];
        $z = $d['z'];
        $an = in_array($z['state'], ['running', 'restarting'], true);
        $frei = !$z['busy'] && $z['state'] !== 'unknown';
        $macht = static fn (string $a, string $icon): array => self::button(self::act(t($a === 'update' ? 'ct.update' : 'docker.action_' . $a), $path . '/power', ['action' => $a], icon: $icon));

        return self::screen((string) $c['name'], [
            self::section('', [
                self::text((string) $d['error'], 'bad'),
                self::fact(t('docker.image'), (string) $c['image'], mono: true),
                self::fact(t('docker.state'), t('ct.state_' . $z['state']), self::containerTone($z['state'])),
                $an ? self::fact(t('monitor.cpu'), (string) $z['live']['cpu']) : null,
                $an ? self::fact(t('monitor.memory'), explode(' / ', (string) $z['live']['memory'])[0]) : null,
                $z['error'] === '' ? null : self::text(t($z['kept'] ? 'ct.failed_kept' : 'ct.failed') . "\n" . $z['error'], 'bad'),
                ...($frei && $an ? [$macht('restart', 'refresh'), $macht('stop', 'pause')] : ($frei && $z['live'] !== null ? [$macht('start', 'play')] : [])),
                $frei ? $macht('update', 'download') : null,
            ]),
            self::section(t('docker.journal'), [trim((string) $d['log']) === '' ? self::text(t('ct.log_empty')) : self::log(implode("\n", array_slice(explode("\n", rtrim((string) $d['log'])), -60)))]),
            $frei ? self::section(t('docker.settings'), [], t('ct.save_hint'), self::act(t('common.save'), $path, [], self::containerFields($d['values']))) : null,
            $frei ? self::section(t('ct.delete'), [], t('ct.delete_intro'), self::act(t('ct.delete'), $path . '/delete', [], [self::field('confirm', t('steam.confirm_name', ['name' => $c['name']]), 'text', '', required: true)], destructive: true)) : null,
        ], $z['busy']);
    }

    public static function containerOther(array $d, string $path): array
    {
        $c = $d['c'];
        $an = in_array($c['state'], ['running', 'restarting'], true);

        return self::screen((string) $c['name'], [
            self::section('', [
                self::text((string) $d['error'], 'bad'), self::fact(t('docker.image'), (string) $c['image'], mono: true), self::fact(t('docker.state'), t('ct.state_' . ($an ? $c['state'] : 'stopped')), $an ? 'ok' : ''),
                ...array_map(static fn (string $a): array => self::button(self::act(t('docker.action_' . $a), '/containers/other', ['name' => (string) $c['name'], 'action' => $a], icon: $a === 'stop' ? 'pause' : ($a === 'start' ? 'play' : 'refresh'))), $an ? ['restart', 'stop'] : ['start']),
            ], t('ct.other_hint')),
            self::section(t('docker.journal'), [trim((string) $d['log']) === '' ? self::text(t('ct.log_empty')) : self::log(implode("\n", array_slice(explode("\n", rtrim((string) $d['log'])), -60)))]),
        ]);
    }
}
