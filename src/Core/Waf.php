<?php

declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * ModSecurity je Webseite: aus, nur protokollieren oder blockieren.
 *
 * Die Regeln richtet deploy/hardening.sh ein, je Modus eine Datei, auf die die
 * Vorlagen verweisen. Blockieren ist bewusst eine eigene Stufe: zuerst einige
 * Zeit protokollieren und Fehlalarme ansehen, dann scharf schalten.
 */
final class Waf
{
    public const RULES_FILE = '/etc/sernuvio/modsec/sernuvio-detect.conf';
    public const BLOCK_RULES_FILE = '/etc/sernuvio/modsec/sernuvio-block.conf';

    public const OFF = 'off';
    public const DETECT = 'detect';
    public const BLOCK = 'block';

    public static function normalize(mixed $modus): string
    {
        return in_array($modus, [self::DETECT, self::BLOCK], true) ? $modus : self::OFF;
    }

    /** Regeldatei zum Modus; für "aus" die des Protokollmodus, sie wird dann nicht eingebunden. */
    public static function rulesFile(string $modus): string
    {
        return self::normalize($modus) === self::BLOCK ? self::BLOCK_RULES_FILE : self::RULES_FILE;
    }

    /**
     * Ohne Regeldatei ist ModSecurity nicht eingerichtet und wird nicht angeschaltet.
     * Ohne Angabe zählt die Datei des Protokollmodus; die legt der Serverschutz immer an.
     */
    public static function installed(?string $modus = null): bool
    {
        return is_file($modus === null ? self::RULES_FILE : self::rulesFile($modus));
    }
}
