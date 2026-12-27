<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/** Bildschirme der App für Spieleserver mit SteamCMD. */
trait AppSteamScreens
{
    /** @param ?array<string, mixed> $m @return array{0: string, 1: string} Text und Ton */
    private static function steamStatus(?array $m): array
    {
        return match (true) {
            $m === null => [t('steam.status_unknown'), ''],
            $m['busy'] => [t('steam.status_job_' . $m['job']['action']) . ($m['job']['percent'] > 0 ? ' ' . $m['job']['percent'] . ' %' : ''), 'info'],
            !$m['installed'] => [t('steam.status_create_failed'), 'bad'],
            default => [t('steam.status_' . $m['status']), ['running' => 'ok', 'failed' => 'bad', 'starting' => 'info', 'stopping' => 'info'][$m['status']] ?? ''],
        };
    }

    public static function steam(array $d, string $path): array
    {
        $laeuft = !$d['ready'] && $d['job'] !== null && in_array($d['job']['status'], [UpdateManager::JOB_PENDING, UpdateManager::JOB_RUNNING], true);

        return self::screen(t('steam.title'), [
            $d['error'] === null ? null : self::section('', [self::text((string) $d['error'], 'bad')]),
            $d['ready'] ? null : self::section(t('steam.setup_heading'), $d['unsupported'] !== '' ? [self::text(t('steam.unsupported_' . $d['unsupported']), 'warn')] : [
                self::text(t($laeuft ? 'steam.setup_running_hint' : 'steam.setup_intro')), self::text((string) $d['setupProblem'], 'warn'),
                $laeuft || $d['setupProblem'] !== '' ? null : self::button(self::act(t('steam.setup_button'), '/steam/setup', confirm: t('steam.license'), icon: 'download'))]),
            $d['servers'] === [] ? null : self::section(t('steam.list'), array_map(static function (array $s) use ($d): array {
                [$text, $ton] = self::steamStatus($d['state']['servers'][(int) $s['id']] ?? null);

                return self::link((string) $s['name'], '/steam/' . (int) $s['id'], 'game', SteamCatalog::name((string) $s['game']), $text, $ton);
            }, $d['servers'])),
            $d['ready'] ? self::section(t('steam.choose'), array_map(static fn (string $k): array => self::link(SteamCatalog::name($k), '/steam/new?game=' . $k, 'add',
                $k === SteamCatalog::CUSTOM ? t('steam.custom_hint') : t('steam.needs', ['disk' => SteamCatalog::GAMES[$k]['disk'], 'memory' => intdiv(SteamCatalog::GAMES[$k]['memory'], 1024)])), array_map(strval(...), array_keys(SteamCatalog::GAMES)))) : null,
        ], $laeuft);
    }

    /** @param array<string, mixed> $v Werte @return list<array<string, mixed>> */
    private static function steamFields(string $game, array $v, bool $neu): array
    {
        $aus = [self::field('name', t('steam.field_name'), 'text', (string) $v['name'], required: true)];
        if ($game === SteamCatalog::CUSTOM) {
            if ($neu) {
                $aus[] = self::field('app', t('steam.field_app'), 'number', '', t('steam.field_app_hint'), required: true);
            }
            array_push($aus, self::field('file', t('steam.field_file'), 'code', (string) ($v['file'] ?? ''), t('steam.field_file_hint'), required: true),
                self::field('ports', t('steam.field_ports'), 'code', (string) ($v['ports'] ?? ''), t('steam.field_ports_hint'), required: true),
                self::field('arguments', t('steam.field_arguments'), 'code', (string) ($v['arguments'] ?? ''), t('steam.field_arguments_hint')));
        }
        foreach (SteamCatalog::GAMES[$game]['fields'] as $feld => $regel) {
            $aus[] = self::field($feld, t('steam.field_' . $feld), $feld === 'players' ? 'number' : 'code', (string) ($v[$feld] ?? $regel[0]),
                match (true) { $feld === 'token' => t('steam.field_token_hint'), $feld === 'world' && $game === 'rust' => t('steam.field_world_rust'), $feld !== 'players' && $regel[1] > 1 => t('steam.min_length', ['count' => $regel[1]]), default => '' }, required: $regel[1] > 0);
        }

        return [...$aus, self::field('auto_update', t('steam.auto_update'), 'toggle', ($v['auto_update'] ?? $neu) ? '1' : '0', t('steam.auto_update_hint')), self::field('memory_mb', t('steam.field_memory'), 'number', (int) $v['memory_mb'], required: true),
            self::field('cpu', t('steam.field_cpu'), 'number', (int) $v['cpu'], t('steam.field_cpu_hint')),
            self::field('port', t('steam.field_port'), 'number', (string) ($v['port'] ?: ''), t($neu ? 'steam.field_port_new' : 'steam.field_port_hint')),
            self::field('beta', t('steam.field_beta'), 'code', (string) ($v['beta'] ?? ''), t('steam.field_beta_hint')),
            ...($game === SteamCatalog::CUSTOM ? [] : [self::field('extra', t('steam.field_extra'), 'code', (string) ($v['extra'] ?? ''), t('steam.field_extra_hint'))])];
    }

    public static function steamNew(array $d, string $path): array
    {
        $game = (string) $d['game'];
        $spiel = SteamCatalog::GAMES[$game];

        return self::screen(t('steam.new', ['game' => SteamCatalog::name($game)]), [
            self::section('', [self::text(isset($spiel['hint']) ? t($spiel['hint']) : ($game === SteamCatalog::CUSTOM ? t('steam.hint_custom') : ''))], t('steam.new_intro', ['size' => $spiel['disk'], 'free' => $d['state']['free'] ?? 0]),
                self::act(t('steam.install'), '/steam', ['game' => $game], self::steamFields($game, ['name' => $spiel['name'], 'memory_mb' => $spiel['memory'], 'cpu' => 0, 'port' => 0], true))),
        ]);
    }

    public static function steamServer(array $d, string $path): array
    {
        $s = $d['server'];
        $m = $d['m'];
        $name = (string) $s['name'];
        if ($d['tab'] === 'files') {
            return self::steamFiles($d, $path);
        }
        [$text, $ton] = self::steamStatus($m);
        $frei = $m !== null && !$m['busy'];
        $da = $m !== null && $m['installed'];
        $an = $da && in_array($m['status'], ['running', 'starting'], true);
        $macht = static fn (string $a, string $icon, string $frage = ''): array => self::button(self::act(t($a === 'update' && !$da ? 'steam.install' : 'steam.action_' . $a), $path . '/power', ['action' => $a], confirm: $frage, icon: $icon));

        return self::screen($name, [
            self::section('', [
                self::text((string) ($d['error'] ?? ($m === null ? t('steam.gone') : '')), 'bad'),
                self::fact(t('steam.game'), SteamCatalog::name((string) $s['game'], (int) ($s['values']['app'] ?? 0))),
                self::fact('Status', $text, $ton),
                $m === null ? null : self::fact(t('steam.address'), $d['state']['address'] . ':' . $m['port'], mono: true),
                $an && $m['memory_used'] > 0 ? self::fact(t('steam.memory'), bytes_text($m['memory_used'])) : null,
                ($m['job']['state'] ?? '') === 'failed' ? self::text(SteamManager::jobError($m['job']['error']), 'bad') : null,
                ...($frei && $an ? [$macht('restart', 'refresh'), $macht('stop', 'pause')] : ($frei && $da ? [$macht('start', 'play')] : [])),
                $frei ? $macht('update', 'download', $an ? t('steam.update_confirm') : '') : null,
            ]),
            $da ? self::section(t('steam.log'), [trim((string) $d['log']) === '' ? self::text(t('steam.log_empty')) : self::log(implode("\n", array_slice(explode("\n", rtrim((string) $d['log'])), -60))),
                $m['status'] === 'running' ? self::button(self::act(t('steam.command'), $path . '/send', [], [self::field('line', t('steam.command'), 'code', '', t('steam.command_hint'), required: true)], icon: 'code')) : null]) : null,
            self::section(t('app.more'), [
                $da ? self::link(t('steam.tab_files'), $path . '?tab=files', 'folder') : null,
                $frei ? self::button(self::act(t('steam.tab_settings'), $path, [], self::steamFields((string) $s['game'], $s['values'] + ['name' => $name, 'memory_mb' => $s['memory_mb'], 'cpu' => $s['cpu'], 'port' => $m['port']], false), icon: 'settings')) : null,
                $frei || $m === null ? self::button(self::act(t('steam.delete'), $path . '/delete', [], [self::field('confirm', t('steam.confirm_name', ['name' => $name]), required: true)], destructive: true, icon: 'delete')) : null,
            ], t('steam.save_hint')),
        ], $m !== null && $m['busy']);
    }

    private static function steamFiles(array $d, string $path): array
    {
        $ort = (string) $d['path'];
        $titel = $ort === '' ? t('steam.tab_files') : basename($ort);
        $ziel = static fn (string $p): string => $path . '?tab=files&path=' . rawurlencode($p);
        $fehler = self::section('', [self::text((string) ($d['error'] ?? ''), 'bad')]);
        if (isset($d['file']['content'])) {
            return self::screen($titel, [$fehler, self::section('', [], t('steam.file_hint'), self::act(t('common.save'), $path . '/file', ['path' => $ort],
                [self::field('content', $titel, 'code_multiline', (string) $d['file']['content'])]))], subtitle: (string) $d['server']['name']);
        }
        $zeilen = array_map(static fn (array $e): array => self::link($e['name'], $ziel(ltrim($ort . '/' . $e['name'], '/')), $e['dir'] ? 'folder' : 'document', $e['dir'] ? '' : bytes_text($e['size'])), $d['file']['entries'] ?? []);

        return self::screen($titel, [$fehler, self::section('', $zeilen === [] ? [self::text(t('steam.files_empty'))] : $zeilen)], subtitle: (string) $d['server']['name']);
    }
}
