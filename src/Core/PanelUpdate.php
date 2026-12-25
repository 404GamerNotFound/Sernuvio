<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Neue Versionen des Panels, angeboten von sernuvio.de.
 *
 * Diese Klasse sieht nur nach und zeigt an. Eingespielt wird vom root-Helfer sernuvio-update
 * (Aktion „panel“). Der lädt selbst, prüft selbst und bekommt von hier weder Adresse noch
 * Version: Ein übernommenes Panel kann nur auslösen, was wir unterschrieben haben.
 */
final class PanelUpdate
{
    /** Gegenstück zum Schlüssel, mit dem GitHub Actions die Pakete unterschreibt. Auch im Helfer. */
    public const PUBLIC_KEY = 'u1kDBo0bS52iQiKnRnoVuqk9MJrSXvtlwSLv8sVgcC8=';
    public const CONTEXT = "sernuvio-release-v1\n";

    private const EVERY_SECONDS = 21600;

    /** @return array{current: string, latest: string, date: string, notes: string, available: bool, checked_at: int, error: string} */
    public static function status(): array
    {
        $s = self::read();
        $r = self::verify((string) ($s['release'] ?? ''));

        return ['current' => Version::NUMBER, 'latest' => (string) ($r['version'] ?? ''), 'date' => (string) ($r['date'] ?? ''),
            'notes' => is_string($r['notes'] ?? null) ? $r['notes'] : '',
            'available' => $r !== null && version_compare($r['version'], Version::NUMBER, '>'),
            'checked_at' => (int) ($s['checked_at'] ?? 0), 'error' => (string) ($s['error'] ?? '')];
    }

    /** @return array<string, mixed>|null nur mit gültiger Unterschrift */
    public static function verify(string $json, string $publicKey = self::PUBLIC_KEY): ?array
    {
        $huelle = json_decode($json, true);
        $text = base64_decode((string) ($huelle['manifest'] ?? ''), true);
        $unterschrift = base64_decode((string) ($huelle['signature'] ?? ''), true);
        if (!is_string($text) || !is_string($unterschrift) || strlen($unterschrift) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($unterschrift, self::CONTEXT . $text, (string) base64_decode($publicKey, true))) {
            return null;
        }
        $r = json_decode($text, true);

        return is_array($r) && preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/D', (string) ($r['version'] ?? '')) === 1 ? $r : null;
    }

    /** @return string leer bei Erfolg, sonst der Grund als Text */
    public static function check(): string
    {
        $s = ['tried_at' => time()] + self::read();
        try {
            $c = curl_init(rtrim((string) App::config('license.server', License::SHOP), '/') . '/releases/latest.json');
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_USERAGENT => 'Sernuvio']);
            $antwort = curl_exec($c);
            $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            if (!is_string($antwort) || $status !== 200) {
                throw new RuntimeException(t($status === 404 ? 'panel_update.none' : 'panel_update.unreachable'));
            }
            if (self::verify($antwort) === null) {
                throw new RuntimeException(t('panel_update.bad_signature'));
            }
            $s = ['release' => $antwort, 'checked_at' => time(), 'error' => ''] + $s;
        } catch (RuntimeException $fehler) {
            $s = ['error' => $fehler->getMessage()] + $s;
        }
        @file_put_contents(self::file(), json_encode($s), LOCK_EX);

        return (string) $s['error'];
    }

    /** Für den Planer: viermal am Tag, nach einem Fehler stündlich. */
    public static function checkIfDue(int $now): void
    {
        $s = self::read();
        if ($now - (int) ($s['tried_at'] ?? 0) >= (($s['error'] ?? '') === '' ? self::EVERY_SECONDS : 3600)) {
            self::check();
        }
    }

    private static function file(): string
    {
        return App::root() . '/storage/panel-update.json';
    }

    /** @return array<string, mixed> */
    private static function read(): array
    {
        $s = json_decode((string) @file_get_contents(self::file()), true);

        return is_array($s) ? $s : [];
    }
}
