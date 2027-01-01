<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/** Bildschirme der App für das Panel selbst: Aktualisierung, Themes, Plugins, Lizenz. */
trait AppPanelScreens
{
    public static function update(array $d, string $path): array
    {
        $p = $d['panel'];
        $auto = $d['auto'];
        $verbund = (bool) $d['clusterAvailable'];
        $frei = !$d['busy'] && $d['readiness']['ok'];
        $knoten = [];
        foreach ($d['clusterNodes'] as $id => $k) {
            $alt = in_array($id, $d['nodesBehind'], true);
            [$stand, $ton] = match (true) {
                !$k['reachable'] => ['update.node_unreachable', 'bad'],
                !$k['ready'] => ['update.node_not_ready', 'warn'],
                (bool) $k['busy'] => ['update.running_short', 'info'],
                default => ['update.node_ready', $alt ? 'warn' : 'ok'],
            };
            $knoten[] = self::item((string) $k['name'], ($k['manual'] ?? false) ? t('update.node_manual') . "\n" . ClusterUpdates::COMMAND
                : (!$k['reachable'] ? '' : match (true) {
                    $k['version'] === '' => t('servers.version_unknown', ['current' => $p['current']]),
                    $alt => t('servers.version_behind', ['version' => $k['version'], 'current' => $p['current']]),
                    default => 'Sernuvio ' . $k['version'],
                }), t($stand), $ton);
        }
        if ($d['nodesBehind'] !== []) {
            $knoten[] = self::button(self::act(t('update.nodes_upgrade', ['version' => $p['current']]), '/settings/update/nodes', icon: 'download'));
        }
        // Dieselben zwei Knöpfe für diesen Server und, im Verbund, für alle
        $pakete = static fn (string $scope): array => !$frei ? [] : [
            self::button(self::act(t('update.check'), '/settings/update/check', ['scope' => $scope], icon: 'refresh')),
            self::button(self::act(t('update.upgrade'), '/settings/update/upgrade', ['scope' => $scope], confirm: t('update.upgrade_confirm'), icon: 'download')),
        ];
        $jobs = [];
        foreach ($d['jobs'] as $j) {
            $jobs[] = self::item(t('update.action_' . $j['action']), $j['created_at'] === '' ? '' : date('d.m.Y H:i', (int) strtotime($j['created_at'])),
                t('app.job_' . $j['status']), match ($j['status']) { 'done' => 'ok', 'failed' => 'bad', default => 'info' });
            $jobs[] = in_array($j['status'], ['failed', 'running'], true) ? self::log((string) $j['log']) : null;
        }

        return self::screen(t('update.title'), [
            self::section('', [
                $d['readiness']['ok'] ? null : self::text(trim($d['readiness']['reason'] . ' ' . $d['readiness']['hint']), 'warn'),
                $d['busy'] ? self::text(t(array_filter($d['jobs'], static fn (array $j): bool => $j['cancelling'] ?? false) !== [] ? 'update.cancelling' : 'update.running'), 'info') : null,
                $d['busy'] ? self::button(self::act(t('update.cancel'), '/settings/update/cancel', confirm: t('update.cancel_confirm'), icon: 'close')) : null,
                $d['status']['reboot_required'] ? self::text(t('update.reboot_required'), 'warn') : null,
            ]),
            self::section(t('panel_update.title'), [
                self::text($p['available'] ? t('panel_update.available', ['version' => $p['latest']]) : t('panel_update.current', ['version' => $p['current']]), $p['available'] ? 'info' : ''),
                self::text((string) $p['error'], 'warn'),
                $p['available'] ? self::text((string) preg_replace('/\*\*|^#+ +|`/m', '', (string) $p['notes'])) : null,
                self::button(self::act(t('panel_update.check'), '/settings/update/panel/check', icon: 'refresh')),
                $p['available'] && $frei ? self::button(self::act(t('panel_update.install'), '/settings/update/panel',
                    confirm: t('panel_update.confirm', ['version' => $p['latest']]), icon: 'download')) : null,
                self::link(t('nav.settings'), '/settings/options?group=updates', 'settings'),
            ], match (true) {
                $auto['failed'] => t('panel_update.auto_failed'),
                $auto['at'] > 0 => t('panel_update.auto_at', ['time' => date('d.m.Y H:i', $auto['at'])]),
                default => t($auto['enabled'] ? 'panel_update.auto_on' : 'panel_update.auto_off'),
            }),
            self::section(t('update.nodes'), $knoten),
            self::section(t('update.pending_title') . ': ' . count($d['status']['pending']), $pakete('local'),
                implode(', ', array_column(array_slice($d['status']['pending'], 0, 40), 'name'))),
            $verbund ? self::section(t('update.scope_cluster', ['count' => count($d['clusterNodes']) + 1]), $pakete('cluster')) : null,
            self::section(t('settings.jobs'), $jobs),
        ], (bool) $d['busy']);
    }

    public static function themes(array $d, string $path): array
    {
        $eintraege = [];
        foreach (['' => ['link' => '', 'fetched_at' => '', 'theme' => ['name' => 'Sernuvio', 'description' => t('themes.default_text'), 'author' => '', 'version' => ''] + Themes::COLORS]]
            + $d['themes'] as $key => $e) {
            $th = $e['theme'];
            $an = $key === $d['active'];
            $f = $th['light'] ?? $th['dark'];
            $eintraege[] = self::item($th['name'], implode("\n", array_filter([$th['description'], implode(' · ', array_filter([$th['version'], $th['author'],
                $e['fetched_at'] === '' ? '' : t('themes.fetched', ['time' => $e['fetched_at']])]))])), $an ? t('themes.in_use') : '', $an ? 'ok' : '', [
                    $an ? null : self::act(t('themes.use'), '/settings/themes/activate', ['theme' => (string) $key], icon: 'ok'),
                    $key === '' ? null : self::act(t('themes.refresh'), '/settings/themes/' . $key . '/refresh', icon: 'refresh'),
                    $key === '' || $key === Themes::DEFAULT_KEY ? null : self::act(t('themes.remove'), '/settings/themes/' . $key . '/delete',
                        confirm: t('themes.remove_confirm', ['name' => $th['name']]), destructive: true, icon: 'delete'),
                ]) + ['colors' => [$f['sidebar'], $f['background'], $f['surface'], $f['primary'], $f['text']]];
        }
        $eigenes = $d['custom'];
        $basis = $d['themes'][$d['active']]['theme'] ?? Themes::COLORS;
        $felder = [
            self::field('own_accent', t('themes.own_accent'), 'toggle', isset($eigenes['accent'])),
            self::field('accent', t('themes.o.accent'), 'color', $eigenes['accent'] ?? ($basis['light'] ?? $basis['dark'])['primary']),
        ];
        foreach (['font' => array_keys(Themes::FONTS)] + Themes::STYLE + Themes::CHOICES as $name => $werte) {
            $wahl = ['' => t('themes.as_theme')];
            foreach ($werte as $wert) {
                $wahl[(string) $wert] = is_int($wert) ? $wert . ' px' : t('themes.v.' . (str_ends_with($name, 'font') ? 'font' : $name) . '_' . $wert);
            }
            $felder[] = self::field($name, t('themes.o.' . $name), 'select', (string) ($eigenes[$name] ?? ''), options: $wahl);
        }

        return self::screen(t('themes.title'), [
            self::section('', $eintraege, t('themes.intro')),
            self::section(t('themes.add'), [], t('themes.link_hint'), self::act(t('themes.add_button'), '/settings/themes', [],
                [self::field('link', t('themes.link'), 'url', required: true)])),
            self::section(t('themes.custom'), [], t('themes.custom_text'), self::act(t('common.save'), '/settings/themes/custom', [], $felder)),
            $eigenes === [] ? null : self::section('', [self::button(self::act(t('themes.reset'), '/settings/themes/custom', ['reset' => '1'], destructive: true, icon: 'refresh'))]),
        ]);
    }

    public static function plugins(array $d, string $path): array
    {
        $zeilen = array_map(static function (array $p): array {
            $gestoppt = $p['enabled'] && ($p['problem'] !== '' || $p['crashed'] !== null || !$p['running']);
            $fehler = $p['problem'] !== '' ? $p['problem'] : (string) (($p['crashed'] ?? $p['failure'])['text'] ?? '');
            $schalten = '/settings/system/plugins/' . $p['key'] . '/toggle';

            return self::item($p['name'] ?: $p['key'], implode("\n", array_filter([$p['description'], trim($p['version'] . ' · ' . $p['author'], ' ·'), $fehler])),
                t('plugins.state_' . (!$p['enabled'] ? 'off' : ($gestoppt ? 'stopped' : 'on'))), !$p['enabled'] ? '' : ($gestoppt ? 'bad' : 'ok'), [
                    (!$p['enabled'] || $gestoppt) && $p['problem'] === '' ? self::act(t('plugins.enable'), $schalten, ['enabled' => '1'],
                        confirm: t('plugins.enable_confirm', ['name' => $p['name']]), icon: 'play') : null,
                    $p['enabled'] ? self::act(t('plugins.disable'), $schalten, ['enabled' => '0'], icon: 'pause') : null,
                ], $p['settings'] && $p['running'] ? '/settings/system/plugins/' . $p['key'] : '', 'box');
        }, $d['plugins']);

        return self::screen(t('plugins.title'), [
            self::section('', $zeilen === [] ? [self::text(t('plugins.none'))] : $zeilen, t('plugins.intro')),
            self::section(t('plugins.install'), [self::text(t('plugins.install_text')), self::text($d['command'] . ' install mein-plugin.zip')]),
        ]);
    }

    public static function plugin(array $d, string $path): array
    {
        $p = $d['plugin'];
        $felder = [];
        foreach ($p->fields() as $name => $f) {
            $art = $f['type'] ?? 'text';
            // Gespeicherte Passwörter bleiben auf dem Server; ein leeres Feld behält sie
            $felder[] = self::field('s[' . $name . ']', $p->label((string) ($f['label'] ?? $name)),
                match ($art) { 'bool' => 'toggle', 'select' => 'select', 'textarea' => 'multiline', 'password' => 'secure', 'number' => 'number', default => 'text' },
                $art === 'password' ? '' : ($art === 'bool' ? (bool) $p->setting($name) : $p->setting($name)),
                trim($p->label((string) ($f['hint'] ?? '')) . ($art === 'password' && $p->setting($name) !== '' ? ' ' . t('plugins.password_kept') : '')),
                array_map(static fn (mixed $text): string => $p->label((string) $text), $f['options'] ?? []));
        }

        return self::screen($p->name(), [self::section('', [], '', self::act(t('common.save'), '/settings/system/plugins/' . $p->key(), [], $felder))]);
    }

    public static function licenses(array $d, string $path): array
    {
        $aus = [];
        foreach ($d['groups'] as $gruppe => $eintraege) {
            $aus[] = $eintraege === [] ? null : self::section(t('licenses.' . $gruppe),
                array_map(static fn (array $l): array => self::fact($l['name'], $l['license'] ?: t('licenses.unknown')), $eintraege), t('licenses.' . $gruppe . '_text'));
        }

        return self::screen(t('licenses.title'), $aus);
    }

    public static function license(array $d, string $path): array
    {
        $r = $d['report'] ?? null;

        return self::screen(t('license.title'), [
            ($d['state']['type'] ?? '') !== 'opensource' ? null : self::section(t('license.type.opensource'), [self::text(t('license.text.opensource')), self::text(t('license.os_warranty'))]),
            self::section(t('usage_report.title'), $r === null ? [] : [
                self::fact('Sernuvio', (string) $r['version']),
                self::fact(t('usage_report.os'), (string) $r['os']),
                self::fact('PHP', (string) $r['php']),
                self::fact(t('usage_report.webserver'), (string) $r['webserver']),
                self::fact(t('usage_report.servers'), (string) $r['servers']),
                self::fact(t('usage_report.websites'), (string) ($r['websites'] ?? '–')),
                self::fact(t('usage_report.game_servers'), (string) ($r['game_servers'] ?? '–')),
                self::fact(t('usage_report.vms'), (string) ($r['vms'] ?? '–')),
            ], t($r === null ? 'usage_report.off' : 'usage_report.on')),
            self::section('', [self::link(t('licenses.title'), '/settings/licenses', 'info'), self::link(t('usage_report.change'), '/settings/options?group=general', 'settings')]),
        ]);
    }
}
