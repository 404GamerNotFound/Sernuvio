<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/** Liest Formularfelder in der erwarteten Form: text/raw/int/bool aus POST, query aus der Adresse. */
final class Input
{
    public static function text(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /** Passwörter werden nicht getrimmt, führende Leerzeichen können gewollt sein. */
    public static function raw(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /** Ein Wert aus der Abfragezeichenfolge, für Links und laufende Abrufe. */
    public static function query(string $key): string
    {
        $value = $_GET[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    public static function int(string $key): int
    {
        $value = $_POST[$key] ?? 0;

        return is_scalar($value) ? (int) $value : 0;
    }

    public static function bool(string $key): bool
    {
        return isset($_POST[$key]) && $_POST[$key] !== '' && $_POST[$key] !== '0';
    }
}
