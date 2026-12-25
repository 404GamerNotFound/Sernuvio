<?php

declare(strict_types=1);

namespace Sernuvio\Core;

/** App-Bildschirme für Besucherstatistik und SQLite-Dateien. */
trait AppDataScreens
{
    public static function analytics(array $d, string $path): array
    {
        $domain = (string) $d['website']['domain'];
        $bericht = $d['report'] ?? null;
        $titel = t('analytics.title');
        if (!is_array($bericht)) {
            return self::screen($titel, [self::section('', [self::text((string) ($d['error'] ?? '') ?: t('analytics.empty'), 'info')])], subtitle: $domain);
        }
        $bereich = (int) $d['range'];
        $reiter = [];
        foreach (Analytics::RANGES as $tage) {
            $reiter[] = ['label' => t('analytics.days', ['days' => $tage]), 'path' => $path . '?range=' . $tage, 'selected' => $tage === $bereich];
        }
        $zahl = static fn (mixed $n): string => number_format((float) $n, 0, ',', '.');
        $summe = is_array($bericht['summary'] ?? null) ? $bericht['summary'] : [];
        $besuche = (int) ($summe['nb_visits'] ?? 0);
        $dauer = (int) ($summe['avg_time_on_site'] ?? 0);
        $tage = is_array($bericht['days'] ?? null) ? $bericht['days'] : [];
        $verlauf = static fn (string $feld): array => array_map(static fn (mixed $tag): float
            => is_array($tag) ? (float) ($tag[$feld] ?? 0) : 0.0, array_values($tage));
        $listen = [];
        foreach (['pages' => ['analytics.top_pages', 'nb_hits'], 'referrers' => ['analytics.top_referrers', 'nb_visits'],
            'channels' => ['analytics.channels', 'nb_visits'], 'browsers' => ['analytics.browsers', 'nb_visits'],
            'devices' => ['analytics.devices', 'nb_visits'], 'downloads' => ['analytics.downloads', 'nb_hits']] as $teil => [$text, $feld]) {
            $zeilen = is_array($bericht[$teil] ?? null) ? $bericht[$teil] : [];
            $listen[] = self::section(t($text), self::ranking(array_map(static fn (array $z): array
                => [(string) ($z['label'] ?? ''), (float) ($z[$feld] ?? 0)], array_values(array_filter($zeilen, is_array(...))))));
        }

        return self::screen($titel, [
            $besuche > 0 ? null : self::section('', [
                self::text(self::analyticsHint($d, $bericht), 'info'),
                self::text((string) ($d['import']['error'] ?? '') === '' ? '' : t('analytics.import_error', ['error' => (string) $d['import']['error']]), 'bad'),
            ], t('analytics.no_code')),
            self::section('', [
                self::fact(t('analytics.visits'), $zahl($besuche)),
                self::fact(t('analytics.pageviews'), $zahl($summe['nb_actions'] ?? 0)),
                self::fact(t('analytics.visitors'), number_format((float) ($summe['nb_actions_per_visit'] ?? 0), 1, ',', '.')),
                self::fact(t('analytics.bounce'), (string) ($summe['bounce_rate'] ?? '')),
                self::fact(t('analytics.duration'), $dauer >= 60 ? intdiv($dauer, 60) . ' min ' . ($dauer % 60) . ' s' : $dauer . ' s'),
            ]),
            $besuche === 0 ? null : self::section(t('analytics.chart'), [self::chart(
                array_map(static fn (string|int $tag): string => date('d.m.', (int) strtotime((string) $tag)), array_keys($tage)),
                [t('analytics.visits') => $verlauf('nb_visits'), t('analytics.pageviews') => $verlauf('nb_actions')],
                t('analytics.visits') . ': ' . $zahl($besuche),
            )]),
            ...$listen,
            self::section('', [], t('analytics.footnote')),
        ], subtitle: $domain) + ['tabs' => $reiter];
    }

    private static function analyticsHint(array $d, array $bericht): string
    {
        $roh = (int) ($bericht['raw_visits'] ?? 0);
        $import = $d['import'] ?? null;

        return match (true) {
            $roh > 0 => t('analytics.raw_pending', ['count' => number_format($roh, 0, ',', '.')]),
            $import === null => t('analytics.waiting_node'),
            $import['last'] === null => t('analytics.waiting_first'),
            default => t('analytics.waiting_traffic', ['time' => date('d.m.Y H:i', (int) $import['last'])]),
        };
    }

    public static function sqlite(array $d, string $path): array
    {
        $datei = $d['datei'];
        $unten = (string) $d['website']['domain'];
        if (($d['error'] ?? null) !== null) {
            return self::screen((string) $datei['name'], [self::section('', [self::text((string) $d['error'], 'bad')])], subtitle: $unten);
        }
        if (is_array($d['current'] ?? null)) {
            return self::sqliteTable($d, $path);
        }
        $tabellen = [];
        foreach ($d['tables'] ?? [] as $tabelle) {
            $tabellen[] = self::link((string) $tabelle['name'], self::sqliteUrl($path, ['table' => $tabelle['name']]), 'database',
                $tabelle['type'] === 'view' ? t('sqlbrowser.view') : '',
                $tabelle['rows'] === null ? '' : number_format((int) $tabelle['rows'], 0, ',', '.'));
        }

        return self::screen((string) $datei['name'], [
            self::section('', [
                self::fact(t('files.size'), bytes_text((int) $datei['size'])),
                self::fact('SQLite', (string) ($d['meta']['version'] ?? '')),
                $datei['writable'] ? null : self::text(t('sqlbrowser.sql_hint_readonly'), 'info'),
                self::button(self::download(t('sqlbrowser.download'), $path . '/download')),
            ]),
            self::section(t('sqlbrowser.tables'), $tabellen === [] ? [self::text(t('sqlbrowser.no_tables'))] : $tabellen),
            self::sqliteConsole($path, '', (bool) $datei['writable']),
        ], subtitle: $unten);
    }

    private static function sqliteConsole(string $path, string $table, bool $writable): array
    {
        return self::section(t('sqlbrowser.sql'), [], t($writable ? 'sqlbrowser.sql_hint' : 'sqlbrowser.sql_hint_readonly'),
            self::act(t('sqlbrowser.run'), $path . '/query', ['table' => $table], [
                self::field('sql', 'SQL', 'code_multiline', $table === '' ? '' : 'SELECT * FROM ' . SqliteBrowser::quote($table) . ' LIMIT 50', required: true),
                $writable ? self::field('write', t('sqlbrowser.allow_write'), 'toggle', false) : null,
            ], icon: 'play'));
    }

    private static function sqliteTable(array $d, string $path): array
    {
        $name = (string) $d['current']['name'];
        $stand = $d['state'];
        $spalten = $d['columns'] ?? [];
        $aenderbar = $d['datei']['writable'] && ($d['rowid'] ?? null) !== null;
        $unten = (string) $d['datei']['name'] . ' · ' . $d['website']['domain'];

        if ($stand['view'] === 'edit') {
            return self::screen($name, [self::sqliteForm($d, $path, $name, $spalten, $aenderbar)], subtitle: $unten);
        }
        $reiter = [];
        foreach (['data', 'structure'] as $ansicht) {
            $reiter[] = ['label' => t('sqlbrowser.' . $ansicht), 'path' => self::sqliteUrl($path, ['table' => $name, 'view' => $ansicht]),
                'selected' => ($stand['view'] === 'structure') === ($ansicht === 'structure')];
        }
        if ($stand['view'] === 'structure') {
            return self::screen($name, [
                self::section(t('sqlbrowser.column'), array_map(static fn (array $s): array => self::item((string) $s['name'],
                    implode(' · ', array_filter([(string) $s['type'], $s['notnull'] ? 'NOT NULL' : '',
                        $s['default'] === null ? '' : t('sqlbrowser.default') . ' ' . $s['default'],
                        $s['hidden'] !== 0 ? t('sqlbrowser.generated') : ''])),
                    $s['pk'] > 0 ? t('sqlbrowser.primary_key') : '', 'info'), $spalten)),
                self::section(t('sqlbrowser.indexes'), array_map(static fn (array $i): array
                    => self::item((string) $i['name'], (string) $i['columns'], $i['unique'] ? 'UNIQUE' : ''), $d['indexes'] ?? [])),
                self::section('', [self::log((string) $d['current']['sql'])]),
            ], subtitle: $unten) + ['tabs' => $reiter];
        }

        $daten = $d['rows'] ?? ['total' => 0, 'columns' => [], 'rows' => []];
        $zeilen = [];
        foreach ($daten['rows'] as $zeile) {
            $text = [];
            foreach ($zeile['cells'] as $nr => $zelle) {
                $text[] = ($daten['columns'][$nr] ?? '') . ': ' . mb_strimwidth((string) $zelle['text'], 0, 80, '…');
            }
            $zeilen[] = self::item((string) array_shift($text), implode("\n", $text), actions: $aenderbar && $zeile['id'] !== null ? [
                self::act(t('common.delete'), $path . '/row/delete', ['table' => $name, 'row' => (string) $zeile['id']],
                    confirm: t('sqlbrowser.row_delete_confirm'), destructive: true, icon: 'delete'),
            ] : [], path: $aenderbar && $zeile['id'] !== null
                ? self::sqliteUrl($path, ['table' => $name, 'view' => 'edit', 'row' => (string) $zeile['id']]) : '');
        }
        $seiten = max(1, (int) ceil($daten['total'] / SqliteBrowser::PAGE));
        $seite = min($seiten, (int) $stand['page']);
        $weiter = static fn (int $nr): array => self::link(t('sqlbrowser.page', ['current' => $nr, 'total' => $seiten]),
            self::sqliteUrl($path, ['table' => $name, 'page' => (string) $nr, 'sort' => (string) $stand['sort'], 'desc' => $stand['desc'] ? '1' : '']), 'open');

        return self::screen($name, [
            self::section('', [
                self::fact(t('sqlbrowser.rows_total', ['count' => number_format((int) $daten['total'], 0, ',', '.')]),
                    t('sqlbrowser.page', ['current' => $seite, 'total' => $seiten])),
                $aenderbar ? self::link(t('sqlbrowser.add_row'), self::sqliteUrl($path, ['table' => $name, 'view' => 'edit']), 'add')
                    : ($d['datei']['writable'] ? self::text(t('sqlbrowser.no_rowid')) : self::text(t('sqlbrowser.sql_hint_readonly'), 'info')),
            ]),
            self::section(t('sqlbrowser.data'), $zeilen === [] ? [self::text(t('sqlbrowser.empty'))] : $zeilen),
            self::section('', [$seite < $seiten ? $weiter($seite + 1) : null]),
            self::sqliteConsole($path, $name, (bool) $d['datei']['writable']),
        ], subtitle: $unten) + ['tabs' => $reiter];
    }

    /** @param list<array<string, mixed>> $spalten */
    private static function sqliteForm(array $d, string $path, string $name, array $spalten, bool $aenderbar): array
    {
        $werte = $d['editRow'] ?? null;
        if (!$aenderbar || $werte === null) {
            return self::section('', [self::text(t($werte === null ? 'sqlbrowser.row_missing' : 'sqlbrowser.no_rowid'), 'warn')]);
        }
        $id = (string) $d['state']['row'];
        $felder = $fest = [];
        foreach ($spalten as $spalte) {
            $feld = (string) $spalte['name'];
            // Eckige Klammern im Namen lassen sich in Formularfeldern nicht ausdrücken; das geht über SQL
            if ($spalte['hidden'] !== 0 || strpbrk($feld, '[]') !== false) {
                continue;
            }
            // Auch Text, der kein UTF-8 ist: Die App könnte ihn nur verändert zurückschicken
            if (($werte[$feld]['blob'] ?? false) || !mb_check_encoding((string) ($werte[$feld]['value'] ?? ''), 'UTF-8')) {
                $fest[] = self::fact($feld, t('sqlbrowser.blob_kept'));
                continue;
            }
            $wert = $werte[$feld]['value'] ?? null;
            $lang = $wert !== null && (str_contains($wert, "\n") || mb_strlen($wert) > 60);
            $felder[] = self::field('values[' . $feld . ']', $feld, $lang ? 'code_multiline' : 'code', (string) $wert,
                trim($spalte['type'] . ($spalte['notnull'] ? ' · NOT NULL' : '')));
            if ($id !== '' && !$spalte['notnull'] && $spalte['pk'] === 0) {
                $felder[] = self::field('null[' . $feld . ']', $feld . ' = NULL', 'toggle', $wert === null);
            }
        }

        return self::section($id === '' ? t('sqlbrowser.add_row') : '', $fest, $id === '' ? t('sqlbrowser.new_hint') : '',
            self::act($id === '' ? t('sqlbrowser.add_row') : t('common.save'), $path . '/row', ['table' => $name, 'row' => $id], $felder));
    }

    public static function sqliteResult(array $d): array
    {
        $e = $d['state']['result'];
        $zeilen = [];
        foreach ($e['rows'] as $zeile) {
            $text = [];
            foreach ($zeile as $nr => $zelle) {
                $text[] = ($e['columns'][$nr] ?? '') . ': ' . $zelle['text'];
            }
            $zeilen[] = self::item((string) array_shift($text), implode("\n", $text));
        }

        return self::screen(t('sqlbrowser.sql'), [
            self::section('', [self::text(t('sqlbrowser.result', ['statements' => $e['statements'], 'changes' => $e['changes'], 'ms' => $e['ms']]), 'ok')],
                $e['truncated'] ? t('sqlbrowser.truncated', ['max' => SqliteBrowser::MAX_RESULT_ROWS]) : ''),
            self::section(t('sqlbrowser.data'), $zeilen),
        ], subtitle: (string) $d['datei']['name']);
    }

    /** @param array<string, string> $abfrage */
    private static function sqliteUrl(string $path, array $abfrage): string
    {
        return $path . '?' . http_build_query(array_filter($abfrage, static fn (string $w): bool => $w !== ''), encoding_type: PHP_QUERY_RFC3986);
    }
}
