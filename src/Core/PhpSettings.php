<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * PHP-Einstellungen je Webseite.
 *
 * Geschrieben wird eine `.user.ini` im Dokumentenverzeichnis. Das ist der
 * einzige Weg, der ohne root, ohne Neustart und bei nginx wie bei Apache
 * gleich funktioniert, solange sich alle Webseiten einen FPM-Pool teilen.
 * Zwei Dinge gehören dazugesagt:
 *
 *   - PHP liest die Datei nur alle `user_ini.cache_ttl` Sekunden neu
 *     (Vorgabe 300), eine Änderung wirkt also nicht in derselben Sekunde.
 *   - Es gehen nur Einstellungen der Stufen PHP_INI_ALL und PHP_INI_PERDIR.
 *     Alles, was der Pool bestimmt (disable_functions, open_basedir), bleibt
 *     außen vor — das kommt mit einem eigenen Pool je Webseite.
 *
 * Erlaubt ist nur, was in der Positivliste steht, und auch das nur in den
 * dort angegebenen Grenzen. Eine .user.ini wird nicht aus Benutzereingaben
 * zusammengesetzt, sondern aus geprüften Werten erzeugt.
 */
final class PhpSettings
{
    public const FILE = '.user.ini';

    /**
     * Die Positivliste. 'type' bestimmt Prüfung und Darstellung:
     *   bytes    Größenangabe wie 256M
     *   int      ganze Zahl in [min, max]
     *   bool     On oder Off
     *   timezone eine Zeitzone, die PHP kennt
     *
     * @return array<string, array{type: string, min?: int, max?: int, default: string}>
     */
    public static function allowed(): array
    {
        return [
            'memory_limit' => ['type' => 'bytes', 'min' => 16 * 1024 * 1024, 'max' => 4096 * 1024 * 1024, 'default' => '128M'],
            'upload_max_filesize' => ['type' => 'bytes', 'min' => 1024 * 1024, 'max' => 2048 * 1024 * 1024, 'default' => '2M'],
            'post_max_size' => ['type' => 'bytes', 'min' => 1024 * 1024, 'max' => 2048 * 1024 * 1024, 'default' => '8M'],
            'max_execution_time' => ['type' => 'int', 'min' => 5, 'max' => 3600, 'default' => '30'],
            'max_input_time' => ['type' => 'int', 'min' => -1, 'max' => 3600, 'default' => '60'],
            'max_input_vars' => ['type' => 'int', 'min' => 100, 'max' => 100000, 'default' => '1000'],
            'display_errors' => ['type' => 'bool', 'default' => 'Off'],
            'date.timezone' => ['type' => 'timezone', 'default' => 'UTC'],
        ];
    }

    public static function isEnabled(): bool
    {
        return (bool) App::config('php_settings.enabled', false);
    }

    public static function isAllowed(string $name): bool
    {
        return array_key_exists($name, self::allowed());
    }

    /**
     * Einen Wert prüfen und in die Schreibweise bringen, die in die Datei
     * kommt. Leer heißt „nicht gesetzt" und ist immer erlaubt.
     *
     * @return array{ok: bool, value: string, error: string}
     */
    public static function clean(string $name, string $value): array
    {
        $regel = self::allowed()[$name] ?? null;

        if ($regel === null) {
            return ['ok' => false, 'value' => '', 'error' => t('php_settings.unknown', ['name' => $name])];
        }

        $value = trim($value);

        if ($value === '') {
            return ['ok' => true, 'value' => '', 'error' => ''];
        }

        return match ($regel['type']) {
            'bytes' => self::cleanBytes($name, $value, $regel),
            'int' => self::cleanInt($name, $value, $regel),
            'bool' => self::cleanBool($value),
            'timezone' => in_array($value, timezone_identifiers_list(), true)
                ? ['ok' => true, 'value' => $value, 'error' => '']
                : ['ok' => false, 'value' => '', 'error' => t('php_settings.bad_timezone')],
            default => ['ok' => false, 'value' => '', 'error' => t('php_settings.unknown', ['name' => $name])],
        };
    }

    /** @param array{min?: int, max?: int} $regel */
    private static function cleanBytes(string $name, string $value, array $regel): array
    {
        if (preg_match('/^(\d+)\s*([KMG])?$/i', $value, $treffer) !== 1) {
            return ['ok' => false, 'value' => '', 'error' => t('php_settings.bad_size', ['name' => $name])];
        }

        $zahl = (int) $treffer[1];
        $einheit = strtoupper($treffer[2] ?? '');
        $bytes = match ($einheit) {
            'K' => $zahl * 1024,
            'M' => $zahl * 1024 * 1024,
            'G' => $zahl * 1024 * 1024 * 1024,
            default => $zahl,
        };

        $min = (int) ($regel['min'] ?? 0);
        $max = (int) ($regel['max'] ?? PHP_INT_MAX);

        if ($bytes < $min || $bytes > $max) {
            return ['ok' => false, 'value' => '', 'error' => t('php_settings.out_of_range', [
                'name' => $name,
                'min' => bytes_text($min, 0),
                'max' => bytes_text($max, 0),
            ])];
        }

        // Immer in derselben Schreibweise ablegen: 268435456 und 256M sind
        // dasselbe, in der Oberfläche soll aber nicht beides stehen.
        return ['ok' => true, 'value' => self::toShort($bytes), 'error' => ''];
    }

    /** @param array{min?: int, max?: int} $regel */
    private static function cleanInt(string $name, string $value, array $regel): array
    {
        if (preg_match('/^-?\d+$/', $value) !== 1) {
            return ['ok' => false, 'value' => '', 'error' => t('php_settings.bad_number', ['name' => $name])];
        }

        $zahl = (int) $value;
        $min = (int) ($regel['min'] ?? PHP_INT_MIN);
        $max = (int) ($regel['max'] ?? PHP_INT_MAX);

        if ($zahl < $min || $zahl > $max) {
            return ['ok' => false, 'value' => '', 'error' => t('php_settings.out_of_range', [
                'name' => $name,
                'min' => (string) $min,
                'max' => (string) $max,
            ])];
        }

        return ['ok' => true, 'value' => (string) $zahl, 'error' => ''];
    }

    private static function cleanBool(string $value): array
    {
        $an = in_array(strtolower($value), ['1', 'on', 'yes', 'true'], true);
        $aus = in_array(strtolower($value), ['0', 'off', 'no', 'false'], true);

        if (!$an && !$aus) {
            return ['ok' => false, 'value' => '', 'error' => t('php_settings.bad_bool')];
        }

        return ['ok' => true, 'value' => $an ? 'On' : 'Off', 'error' => ''];
    }

    /** 268435456 wird wieder zu 256M, solange es aufgeht. */
    public static function toShort(int $bytes): string
    {
        foreach (['G' => 1024 ** 3, 'M' => 1024 ** 2, 'K' => 1024] as $einheit => $faktor) {
            if ($bytes >= $faktor && $bytes % $faktor === 0) {
                return (int) ($bytes / $faktor) . $einheit;
            }
        }

        return (string) $bytes;
    }

    // --- Datei schreiben ----------------------------------------------------

    public static function path(array $website): string
    {
        return rtrim((string) $website['document_root'], '/') . '/' . self::FILE;
    }

    /**
     * Die .user.ini erzeugen. Alle Werte sind geprüft; zusätzlich wird alles
     * abgewiesen, was Zeilenumbrüche enthält — eine Zeile, eine Einstellung.
     *
     * @param array<string, string> $werte
     */
    public static function render(array $werte): string
    {
        $zeilen = [
            '; Von Sernuvio erzeugt. Änderungen werden beim nächsten Speichern überschrieben.',
            '; Wirkt nach spätestens user_ini.cache_ttl Sekunden (Vorgabe: 300).',
            '',
        ];

        foreach (self::allowed() as $name => $regel) {
            $wert = trim((string) ($werte[$name] ?? ''));

            if ($wert === '' || preg_match('/[\r\n]/', $wert) === 1) {
                continue;
            }

            $zeilen[] = $name . ' = ' . $wert;
        }

        return implode("\n", $zeilen) . "\n";
    }

    /**
     * Schreiben oder entfernen. Ohne gesetzte Werte wird die Datei gelöscht,
     * statt eine leere zurückzulassen.
     *
     * @param array<string, mixed> $website
     * @param array<string, string> $werte
     */
    public static function write(array $website, array $werte): bool
    {
        $pfad = self::path($website);
        $gesetzt = array_filter($werte, static fn (string $w): bool => trim($w) !== '');

        if ($gesetzt === []) {
            if (is_file($pfad)) {
                @unlink($pfad);
            }

            clearstatcache(true, $pfad);

            return true;
        }

        $ordner = dirname($pfad);

        if (!is_dir($ordner)) {
            throw new RuntimeException(t('msg.das_dokumentenverzeichnis_gibt_es_nicht', ['v1' => $ordner]));
        }

        if (file_put_contents($pfad, self::render($gesetzt), LOCK_EX) === false) {
            throw new RuntimeException(t('msg.die_datei_liess_sich_nicht_schreiben', ['v1' => $pfad]));
        }

        // Lesbar für den Webserver, nicht beschreibbar für die Welt
        if (Hosting::webGroup() !== '') {
            @chgrp($pfad, Hosting::webGroup());
        }

        @chmod($pfad, 0644);
        clearstatcache(true, $pfad);

        return true;
    }

    /**
     * Dieselben Werte für die Kommandozeile. Die .user.ini gilt nur im
     * Webserver; eine geplante Aufgabe liefe sonst mit anderen Grenzen als
     * dieselbe Datei im Browser.
     *
     * @param array<string, string> $werte
     * @return list<string>
     */
    public static function cliArguments(array $werte): array
    {
        $args = [];

        foreach (self::allowed() as $name => $regel) {
            $wert = trim((string) ($werte[$name] ?? ''));

            // Auf der Kommandozeile gibt es keine Zeitbegrenzung und keine
            // Hochlademenge; beides hier mitzugeben wäre irreführend.
            if ($wert === '' || in_array($name, ['max_input_time', 'upload_max_filesize', 'post_max_size'], true)) {
                continue;
            }

            if (preg_match('/^[A-Za-z0-9._+\/-]+$/', $wert) !== 1) {
                continue;
            }

            $args[] = '-d';
            $args[] = $name . '=' . $wert;
        }

        return $args;
    }
}
