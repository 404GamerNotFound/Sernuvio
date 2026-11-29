<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use SQLite3;
use SQLite3Result;
use Throwable;

/**
 * Tabellen einer SQLite-Datei ansehen und bearbeiten, ähnlich wie phpMyAdmin für MySQL.
 *
 * Nur für Dateien, die WebsiteSqlite kennt (locate). Verbindung über die Erweiterung sqlite3,
 * weil nur sie einen Authorizer hat: ATTACH/DETACH, load_extension und Verzeichnis-Pragmas
 * sind gesperrt, sonst käme man über eine Abfrage an jede Datei, die das Panel lesen oder
 * schreiben darf — etwa die Datenbank des Panels selbst. VACUUM INTO ist aus demselben
 * Grund gesperrt. Ohne Schreibrecht öffnet die Datei nur lesend.
 */
final class SqliteBrowser
{
    public const PAGE = 50;
    public const MAX_RESULT_ROWS = 500;
    public const MAX_CELL = 300;
    /** Schlüssel für die bestehende Datenbank der Webseite (website-sqlite.json); kein gültiger Dateiname. */
    public const REGISTERED = '_site';

    private SQLite3 $db;

    public function __construct(private string $path, private bool $writable)
    {
        if (!self::available()) {
            throw new RuntimeException(t('sqlbrowser.unavailable'));
        }
        if (!is_file($path) || realpath($path) !== $path) {
            throw new RuntimeException(t('sqlite.missing'));
        }
        $this->db = new SQLite3($path, $writable ? SQLITE3_OPEN_READWRITE : SQLITE3_OPEN_READONLY);
        $this->db->enableExceptions(true);
        $this->db->busyTimeout(5000);
        $this->db->setAuthorizer(static function (int $aktion, ?string $a = null, ?string $b = null): int {
            if ($aktion === SQLite3::ATTACH || $aktion === SQLite3::DETACH) {
                return SQLite3::DENY;
            }
            if ($aktion === SQLite3::FUNCTION && strtolower((string) $b) === 'load_extension') {
                return SQLite3::DENY;
            }
            if ($aktion === SQLite3::PRAGMA && in_array(strtolower((string) $a), ['temp_store_directory', 'data_store_directory'], true)) {
                return SQLite3::DENY;
            }

            return SQLite3::OK;
        });
    }

    public static function available(): bool
    {
        return class_exists(SQLite3::class) && method_exists(SQLite3::class, 'setAuthorizer');
    }

    /**
     * Datei einer Webseite nach ihrem Schlüssel: Name einer verwalteten Datei oder REGISTERED.
     * Die bestehende Datenbank der Webseite öffnet nur lesend: ihre Anwendung verlässt sich auf sie,
     * und auf Spiegeln wird sie überschrieben.
     *
     * @return array{key: string, name: string, path: string, size: int, updated: int, writable: bool, managed: bool}|null
     */
    public static function locate(array $website, string $key): ?array
    {
        if ($key === self::REGISTERED) {
            $info = WebsiteSqlite::info((string) $website['domain']);
            if ($info === null || $info['size'] === false) {
                return null;
            }

            return ['key' => $key, 'name' => t($info['mirror'] ? 'sqlite.mirror' : 'sqlite.primary'), 'path' => (string) $info['path'],
                'size' => (int) $info['size'], 'updated' => (int) $info['updated'], 'writable' => false, 'managed' => false];
        }
        if (!WebsiteSqlite::validName($key)) {
            return null;
        }
        foreach (WebsiteSqlite::managed($website) as $datei) {
            if ($datei['name'] === $key) {
                return ['key' => $key, 'name' => $key, 'path' => $datei['path'], 'size' => $datei['size'],
                    'updated' => $datei['updated'], 'writable' => true, 'managed' => true];
            }
        }

        return null;
    }

    /** Fehlermeldung ohne den technischen Vorspann der Erweiterung. */
    public static function message(Throwable $fehler): string
    {
        return (string) preg_replace('/^Unable to (prepare|execute) statement: /', '', $fehler->getMessage());
    }

    public static function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /** @return array{version: string, journal: string, page_size: int} */
    public function meta(): array
    {
        return [
            'version' => SQLite3::version()['versionString'],
            'journal' => (string) $this->db->querySingle('PRAGMA journal_mode'),
            'page_size' => (int) $this->db->querySingle('PRAGMA page_size'),
        ];
    }

    /** @return list<array{name: string, type: string, rows: int|null, sql: string}> Tabellen und Sichten */
    public function tables(): array
    {
        $ergebnis = $this->db->query("SELECT name, type, COALESCE(sql, '') AS sql FROM sqlite_master
            WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite_%' ORDER BY type, name");
        $liste = [];
        while (($zeile = $ergebnis->fetchArray(SQLITE3_ASSOC)) !== false) {
            $zahl = null;
            if ($zeile['type'] === 'table') {
                try {
                    $zahl = (int) $this->db->querySingle('SELECT COUNT(*) FROM ' . self::quote((string) $zeile['name']));
                } catch (Throwable) {
                    $zahl = null;
                }
            }
            $liste[] = ['name' => (string) $zeile['name'], 'type' => (string) $zeile['type'], 'rows' => $zahl, 'sql' => (string) $zeile['sql']];
        }

        return $liste;
    }

    /** @return array{name: string, type: string, rows: int|null, sql: string}|null */
    public function table(string $name): ?array
    {
        foreach ($this->tables() as $tabelle) {
            if ($tabelle['name'] === $name) {
                return $tabelle;
            }
        }

        return null;
    }

    /** @return list<array{name: string, type: string, notnull: bool, default: string|null, pk: int, hidden: int}> */
    public function columns(string $table): array
    {
        $ergebnis = $this->db->query('PRAGMA table_xinfo(' . self::quote($table) . ')');
        $liste = [];
        while (($zeile = $ergebnis->fetchArray(SQLITE3_ASSOC)) !== false) {
            $liste[] = ['name' => (string) $zeile['name'], 'type' => (string) $zeile['type'], 'notnull' => (bool) $zeile['notnull'],
                'default' => $zeile['dflt_value'] === null ? null : (string) $zeile['dflt_value'], 'pk' => (int) $zeile['pk'],
                'hidden' => (int) ($zeile['hidden'] ?? 0)];
        }

        return $liste;
    }

    /** @return list<array{name: string, unique: bool, columns: string, sql: string}> */
    public function indexes(string $table): array
    {
        $stmt = $this->db->prepare("SELECT name, COALESCE(sql, '') AS sql FROM sqlite_master WHERE type = 'index' AND tbl_name = :t ORDER BY name");
        $stmt->bindValue(':t', $table, SQLITE3_TEXT);
        $ergebnis = $stmt->execute();
        $liste = [];
        while (($zeile = $ergebnis->fetchArray(SQLITE3_ASSOC)) !== false) {
            $spalten = [];
            $info = $this->db->query('PRAGMA index_info(' . self::quote((string) $zeile['name']) . ')');
            while (($s = $info->fetchArray(SQLITE3_ASSOC)) !== false) {
                $spalten[] = (string) $s['name'];
            }
            $liste[] = ['name' => (string) $zeile['name'], 'unique' => stripos((string) $zeile['sql'], 'UNIQUE') !== false || $zeile['sql'] === '',
                'columns' => implode(', ', $spalten), 'sql' => (string) $zeile['sql']];
        }

        return $liste;
    }

    /**
     * Name, unter dem die Zeilen-ID ansprechbar ist, oder null (Sicht, WITHOUT ROWID).
     * "rowid" kann eine echte Spalte sein; dann _rowid_ oder oid.
     */
    public function rowidName(array $table): ?string
    {
        if ($table['type'] !== 'table' || preg_match('/\bWITHOUT\s+ROWID\b/i', $table['sql']) === 1) {
            return null;
        }
        $namen = array_map(static fn (array $s): string => strtolower($s['name']), $this->columns($table['name']));
        foreach (['rowid', '_rowid_', 'oid'] as $kandidat) {
            if (!in_array($kandidat, $namen, true)) {
                return $kandidat;
            }
        }

        return null;
    }

    /**
     * Eine Seite Zeilen. Werte als Zellen (cell()); mit Zeilen-ID, wenn es eine gibt.
     *
     * @return array{total: int, columns: list<string>, rows: list<array{id: int|null, cells: list<array{text: string, kind: string}>}>}
     */
    public function rows(array $table, int $page, string $sort, bool $desc): array
    {
        $spalten = array_map(static fn (array $s): string => $s['name'], array_values(array_filter($this->columns($table['name']), static fn (array $s): bool => $s['hidden'] === 0)));
        $rowid = $this->rowidName($table);
        $reihenfolge = in_array($sort, $spalten, true) ? self::quote($sort) : ($rowid ?? null);
        $sql = 'SELECT ' . ($rowid !== null ? $rowid . ' AS "__sv_rowid", ' : '') . ($spalten === [] ? '*' : implode(', ', array_map([self::class, 'quote'], $spalten)))
            . ' FROM ' . self::quote($table['name'])
            . ($reihenfolge !== null ? ' ORDER BY ' . $reihenfolge . ($desc ? ' DESC' : ' ASC') : '')
            . ' LIMIT ' . self::PAGE . ' OFFSET ' . (max(1, $page) - 1) * self::PAGE;
        $total = (int) $this->db->querySingle('SELECT COUNT(*) FROM ' . self::quote($table['name']));

        $ergebnis = $this->db->query($sql);
        $zeilen = [];
        while (($werte = $ergebnis->fetchArray(SQLITE3_NUM)) !== false) {
            $id = null;
            $zellen = [];
            foreach ($werte as $i => $wert) {
                if ($rowid !== null && $i === 0) {
                    $id = (int) $wert;
                    continue;
                }
                $zellen[] = self::cell($wert, $ergebnis->columnType($i));
            }
            $zeilen[] = ['id' => $id, 'cells' => $zellen];
        }

        return ['total' => $total, 'columns' => $spalten, 'rows' => $zeilen];
    }

    /** @return array<string, array{value: string|null, blob: bool}>|null Eine Zeile zum Bearbeiten */
    public function row(array $table, int $id): ?array
    {
        $rowid = $this->rowidName($table);
        if ($rowid === null) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT * FROM ' . self::quote($table['name']) . ' WHERE ' . $rowid . ' = :id');
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $ergebnis = $stmt->execute();
        $werte = $ergebnis->fetchArray(SQLITE3_NUM);
        if ($werte === false) {
            return null;
        }
        $zeile = [];
        foreach ($werte as $i => $wert) {
            $blob = $ergebnis->columnType($i) === SQLITE3_BLOB;
            $zeile[$ergebnis->columnName($i)] = ['value' => $wert === null ? null : ($blob ? '' : (string) $wert), 'blob' => $blob];
        }

        return $zeile;
    }

    /**
     * Zeile speichern: $id null legt an. $values: Spalte => Wert (null = NULL). Nicht genannte Spalten
     * bleiben unverändert (Blobs) bzw. bekommen ihren Vorgabewert. Werte gehen als Text hinein; die
     * Typaffinität der Spalte macht aus "5" in einer INTEGER-Spalte eine Zahl.
     *
     * @param array<string, string|null> $values
     */
    public function saveRow(array $table, ?int $id, array $values): int
    {
        $this->assertWritable();
        $erlaubt = array_map(static fn (array $s): string => $s['name'], array_values(array_filter($this->columns($table['name']), static fn (array $s): bool => $s['hidden'] === 0)));
        $values = array_intersect_key($values, array_flip($erlaubt));
        $rowid = $this->rowidName($table);
        if ($rowid === null) {
            throw new RuntimeException(t('sqlbrowser.no_rowid'));
        }
        $namen = array_keys($values);
        if ($id === null) {
            $sql = $namen === []
                ? 'INSERT INTO ' . self::quote($table['name']) . ' DEFAULT VALUES'
                : 'INSERT INTO ' . self::quote($table['name']) . ' (' . implode(', ', array_map([self::class, 'quote'], $namen)) . ') VALUES ('
                    . implode(', ', array_map(static fn (int $i): string => ':v' . $i, array_keys($namen))) . ')';
        } else {
            if ($namen === []) {
                return $id;
            }
            $sql = 'UPDATE ' . self::quote($table['name']) . ' SET '
                . implode(', ', array_map(static fn (int $i, string $n): string => self::quote($n) . ' = :v' . $i, array_keys($namen), $namen))
                . ' WHERE ' . $rowid . ' = :id';
        }
        $stmt = $this->db->prepare($sql);
        foreach (array_values($values) as $i => $wert) {
            $stmt->bindValue(':v' . $i, $wert, $wert === null ? SQLITE3_NULL : SQLITE3_TEXT);
        }
        if ($id !== null) {
            $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        }
        $stmt->execute();

        return $id ?? (int) $this->db->lastInsertRowID();
    }

    public function deleteRow(array $table, int $id): void
    {
        $this->assertWritable();
        $rowid = $this->rowidName($table);
        if ($rowid === null) {
            throw new RuntimeException(t('sqlbrowser.no_rowid'));
        }
        $stmt = $this->db->prepare('DELETE FROM ' . self::quote($table['name']) . ' WHERE ' . $rowid . ' = :id');
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->execute();
    }

    /**
     * SQL ausführen, auch mehrere Anweisungen. Mit Schreibrecht in einer Transaktion, außer die
     * Anweisungen steuern sie selbst (BEGIN, COMMIT, VACUUM …). Ergebnis der letzten Anweisung mit
     * Spalten; höchstens MAX_RESULT_ROWS Zeilen.
     *
     * @return array{statements: int, columns: list<string>, rows: list<list<array{text: string, kind: string}>>, truncated: bool, changes: int, ms: int}
     */
    public function query(string $sql): array
    {
        $anweisungen = self::split($sql);
        if ($anweisungen === []) {
            throw new RuntimeException(t('sqlbrowser.query_empty'));
        }
        foreach ($anweisungen as $anweisung) {
            if (preg_match('/^\s*(ATTACH|DETACH)\b/i', $anweisung) === 1 || preg_match('/^\s*VACUUM\b.*\bINTO\b/is', $anweisung) === 1) {
                throw new RuntimeException(t('sqlbrowser.query_forbidden'));
            }
        }
        $eigeneTransaktion = $this->writable && preg_grep('/^\s*(BEGIN|COMMIT|END|ROLLBACK|SAVEPOINT|RELEASE|VACUUM)\b/i', $anweisungen) === [];
        $start = hrtime(true);
        $ergebnis = ['statements' => 0, 'columns' => [], 'rows' => [], 'truncated' => false, 'changes' => 0, 'ms' => 0];
        $vorher = (int) $this->db->querySingle('SELECT total_changes()');
        if ($eigeneTransaktion) {
            $this->db->exec('BEGIN IMMEDIATE');
        }
        try {
            foreach ($anweisungen as $anweisung) {
                $stmt = $this->db->prepare($anweisung);
                if ($stmt === false) {
                    throw new RuntimeException($this->db->lastErrorMsg());
                }
                $res = $stmt->execute();
                $ergebnis['statements']++;
                if ($res instanceof SQLite3Result && $res->numColumns() > 0) {
                    [$ergebnis['columns'], $ergebnis['rows'], $ergebnis['truncated']] = self::collect($res);
                }
                $stmt->close();
            }
            if ($eigeneTransaktion) {
                $this->db->exec('COMMIT');
            }
        } catch (Throwable $fehler) {
            if ($eigeneTransaktion) {
                try {
                    $this->db->exec('ROLLBACK');
                } catch (Throwable) {
                }
            }
            $text = self::message($fehler);
            if (stripos($text, 'readonly') !== false || stripos($text, 'read-only') !== false) {
                $text = t('sqlbrowser.readonly_error');
            } elseif (stripos($text, 'not authorized') !== false) {
                $text = t('sqlbrowser.query_forbidden');
            }
            throw new RuntimeException($text . ($ergebnis['statements'] > 0 || count($anweisungen) > 1
                ? ' (' . t('sqlbrowser.statement_n', ['n' => $ergebnis['statements'] + 1]) . ($eigeneTransaktion ? ', ' . t('sqlbrowser.rolled_back') : '') . ')' : ''));
        }
        $ergebnis['changes'] = (int) $this->db->querySingle('SELECT total_changes()') - $vorher;
        $ergebnis['ms'] = (int) ((hrtime(true) - $start) / 1_000_000);

        return $ergebnis;
    }

    /** @return array{0: list<string>, 1: list<list<array{text: string, kind: string}>>, 2: bool} */
    private static function collect(SQLite3Result $res): array
    {
        $spalten = [];
        for ($i = 0; $i < $res->numColumns(); $i++) {
            $spalten[] = (string) $res->columnName($i);
        }
        $zeilen = [];
        $abgeschnitten = false;
        while (($werte = $res->fetchArray(SQLITE3_NUM)) !== false) {
            if (count($zeilen) >= self::MAX_RESULT_ROWS) {
                $abgeschnitten = true;
                break;
            }
            $zeile = [];
            foreach ($werte as $i => $wert) {
                $zeile[] = self::cell($wert, $res->columnType($i));
            }
            $zeilen[] = $zeile;
        }

        return [$spalten, $zeilen, $abgeschnitten];
    }

    /** @return array{text: string, kind: string} kind: null, blob, number, text */
    public static function cell(mixed $wert, int|false $typ): array
    {
        if ($wert === null || $typ === SQLITE3_NULL) {
            return ['text' => 'NULL', 'kind' => 'null'];
        }
        if ($typ === SQLITE3_BLOB) {
            return ['text' => 'BLOB · ' . self::size(strlen((string) $wert)), 'kind' => 'blob'];
        }
        if (is_int($wert) || is_float($wert)) {
            return ['text' => (string) $wert, 'kind' => 'number'];
        }
        $text = (string) $wert;
        if (!mb_check_encoding($text, 'UTF-8')) {
            return ['text' => 'BLOB · ' . self::size(strlen($text)), 'kind' => 'blob'];
        }

        return ['text' => mb_strlen($text) > self::MAX_CELL ? mb_substr($text, 0, self::MAX_CELL) . '…' : $text, 'kind' => 'text'];
    }

    private static function size(int $bytes): string
    {
        return function_exists('bytes_text') ? bytes_text($bytes) : $bytes . ' B';
    }

    /**
     * Teilt SQL an Semikolons, die nicht in Zeichenketten, Bezeichnern oder Kommentaren stehen.
     * In CREATE TRIGGER zählt erst das Semikolon nach END.
     *
     * @return list<string>
     */
    public static function split(string $sql): array
    {
        $anweisungen = [];
        $aktuell = '';
        $laenge = strlen($sql);
        for ($i = 0; $i < $laenge; $i++) {
            $z = $sql[$i];
            $n = $sql[$i + 1] ?? '';
            if ($z === '-' && $n === '-') {
                $ende = strpos($sql, "\n", $i);
                $ende = $ende === false ? $laenge : $ende;
                $aktuell .= substr($sql, $i, $ende - $i);
                $i = $ende - 1;
                continue;
            }
            if ($z === '/' && $n === '*') {
                $ende = strpos($sql, '*/', $i + 2);
                $ende = $ende === false ? $laenge : $ende + 2;
                $aktuell .= substr($sql, $i, $ende - $i);
                $i = $ende - 1;
                continue;
            }
            if ($z === "'" || $z === '"' || $z === '`' || $z === '[') {
                $zu = $z === '[' ? ']' : $z;
                $j = $i + 1;
                while ($j < $laenge) {
                    if ($sql[$j] === $zu) {
                        if ($zu !== ']' && ($sql[$j + 1] ?? '') === $zu) {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                $aktuell .= substr($sql, $i, $j - $i + 1);
                $i = $j;
                continue;
            }
            if ($z === ';') {
                $istTrigger = preg_match('/^\s*CREATE\s+(TEMP\s+|TEMPORARY\s+)?TRIGGER\b/i', self::stripComments($aktuell)) === 1;
                if ($istTrigger && preg_match('/\bEND\s*$/i', self::stripComments($aktuell)) !== 1) {
                    $aktuell .= $z;
                    continue;
                }
                if (trim(self::stripComments($aktuell)) !== '') {
                    $anweisungen[] = trim($aktuell);
                }
                $aktuell = '';
                continue;
            }
            $aktuell .= $z;
        }
        if (trim(self::stripComments($aktuell)) !== '') {
            $anweisungen[] = trim($aktuell);
        }

        return $anweisungen;
    }

    private static function stripComments(string $sql): string
    {
        return (string) preg_replace(['#/\*.*?(\*/|$)#s', '/--[^\n]*/'], '', $sql);
    }

    private function assertWritable(): void
    {
        if (!$this->writable) {
            throw new RuntimeException(t('sqlbrowser.readonly_error'));
        }
    }
}
