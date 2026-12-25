<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\SecurityHeaderRepository;
use Throwable;

/**
 * Sicherheits-Header je Webseite, als feste Vorlagen statt freier Eingabe:
 * so kann die Positivliste von sernuvio-apply jede Zeile wörtlich kennen.
 *
 *   standard  verträgt sich mit WordPress, Shops und eingebetteten Inhalten
 *   strict    keine Einbettung in fremde Seiten, kein Referrer, gesperrte APIs
 *
 * HSTS ist ein eigener Schalter und gilt nur mit HTTPS: einmal gesetzt, öffnen
 * Browser die Seite ein Jahr lang nur noch verschlüsselt — fällt das Zertifikat
 * aus, ist sie für diese Besucher nicht mehr erreichbar.
 *
 * Die Liste muss mit HEADERS in deploy/sernuvio-apply übereinstimmen (Test).
 */
final class SecurityHeaders
{
    public const PRESETS = ['off', 'standard', 'strict'];

    /** @var array<string, list<array{0: string, 1: string}>> */
    private const LINES = [
        'standard' => [
            ['X-Content-Type-Options', 'nosniff'],
            ['X-Frame-Options', 'SAMEORIGIN'],
            ['Referrer-Policy', 'strict-origin-when-cross-origin'],
            ['Permissions-Policy', 'camera=(), microphone=(), geolocation=(), interest-cohort=()'],
        ],
        'strict' => [
            ['X-Content-Type-Options', 'nosniff'],
            ['X-Frame-Options', 'DENY'],
            ['Referrer-Policy', 'no-referrer'],
            ['Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()'],
            ['Cross-Origin-Opener-Policy', 'same-origin'],
            ['Content-Security-Policy', "upgrade-insecure-requests; frame-ancestors 'none'; object-src 'none'; base-uri 'self'"],
        ],
    ];
    public const HSTS = ['Strict-Transport-Security', 'max-age=31536000'];
    public const HSTS_STRICT = ['Strict-Transport-Security', 'max-age=31536000; includeSubDomains'];

    /**
     * Die Header für eine Einstellung.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function lines(string $preset, bool $hsts, bool $https): array
    {
        $zeilen = self::LINES[$preset] ?? [];
        if ($hsts && $https && $preset !== 'off') {
            $zeilen[] = $preset === 'strict' ? self::HSTS_STRICT : self::HSTS;
        }

        return $zeilen;
    }

    /** Alle Zeilen, die vorkommen können — für den Abgleich mit der Positivliste. @return list<array{0: string, 1: string}> */
    public static function allLines(): array
    {
        $alle = [];
        foreach (self::LINES as $zeilen) {
            foreach ($zeilen as $zeile) {
                $alle[$zeile[0] . ': ' . $zeile[1]] = $zeile;
            }
        }
        $alle[self::HSTS[0] . ': ' . self::HSTS[1]] = self::HSTS;
        $alle[self::HSTS_STRICT[0] . ': ' . self::HSTS_STRICT[1]] = self::HSTS_STRICT;

        return array_values($alle);
    }

    public static function nginx(array $zeile): string
    {
        return 'add_header ' . $zeile[0] . ' "' . $zeile[1] . '" always;';
    }

    public static function apache(array $zeile): string
    {
        return 'Header always set ' . $zeile[0] . ' "' . $zeile[1] . '"';
    }

    /**
     * @param array<string, mixed> $website
     * @return array{preset: string, hsts: bool}
     */
    public static function settings(array $website): array
    {
        try {
            $zeile = (new SecurityHeaderRepository())->forWebsite((int) ($website['id'] ?? 0));
        } catch (Throwable) {
            $zeile = null;
        }
        $preset = (string) ($zeile['preset'] ?? 'off');

        return ['preset' => in_array($preset, self::PRESETS, true) ? $preset : 'off', 'hsts' => (int) ($zeile['hsts'] ?? 0) === 1];
    }

    /** Für VhostManager. @param array<string, mixed> $website @return list<array{0: string, 1: string}> */
    public static function forVhost(array $website): array
    {
        $werte = self::settings($website);

        return self::lines($werte['preset'], $werte['hsts'], (bool) ($website['ssl_enabled'] ?? false));
    }
}
