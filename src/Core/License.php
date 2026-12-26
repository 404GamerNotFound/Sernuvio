<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Sernuvio ist Open Source (AGPL-3.0, Datei LICENSE). Jede Installation hat von selbst eine
 * unbegrenzte Lizenz: ohne Schlüssel, ohne Frist und ohne Lizenzabfrage.
 *
 * Alles Weitere gilt nur mit `license.required` in config/app.php, was heute niemand setzt:
 * 14 Tage Testzeit, danach ein Schlüssel von sernuvio.de.
 *
 * sernuvio.de antwortet mit einer unterschriebenen Bescheinigung (Ed25519), die nur für
 * diese Installation auf diesem Server gilt und nach spätestens 14 Tagen ausläuft. Der
 * Planer erneuert sie zweimal am Tag. Fällt sernuvio.de aus, merkt das bis dahin niemand.
 *
 * Ohne gültige Lizenz wird die Oberfläche schreibgeschützt. **Nie** angehalten werden
 * Webseiten, Mail, Datenbanken, Zertifikate, geplante Aufgaben und Sicherungen: Die
 * gehören den Kunden des Betreibers. Offen bleibt auch, was der Sicherheit dient oder
 * Daten herausgibt (ALLOWED).
 *
 * Gefragt wird im Router, in der REST-API und in den Repositories beim Anlegen (guard).
 */
final class License
{
    /** Gegenstück liegt nur auf sernuvio.de (storage/signing.key). */
    public const PUBLIC_KEY = 'wzWSvnV8DJbChJMe/oJDIOrDbjCY93CJS1PhJ/o37lE=';
    public const CONTEXT = "sernuvio-license-v1\n";
    public const SHOP = 'https://sernuvio.de';
    /** Muss in jeder Fassung sichtbar bleiben (Datei NOTICE, AGPL-3.0 Abschnitt 7 b). */
    public const COPYRIGHT = '© 2026 Tony Brüser-Moore';

    /** Wer eine veränderte Fassung anbietet, trägt unter `source_url` seine eigene Adresse ein (AGPL-3.0, Abschnitt 13). */
    public const SOURCE = 'https://sernuvio.de/quellcode';
    /** Vorgabe in config/app.php von 0.16.0; die Datei fasst ein Update nie an. */
    private const OLD_SOURCE = 'https://github.com/404GamerNotFound/Sernuvio';

    /** Ohne je eine Antwort von sernuvio.de: so lange läuft alles, damit ein Update niemanden aussperrt. */
    public const PENDING_DAYS = 7;
    /** Nach einer Übernahme im HA-Verbund passt der Server nicht zur Bescheinigung, bis neu gefragt wurde. */
    private const TAKEOVER_SECONDS = 3600;

    /** Schreibende Adressen, die auch ohne Lizenz gehen. */
    private const ALLOWED = '#^/(?:logout|account(?:/.*)?|settings/license(?:/.*)?|settings/update(?:/.*)?|settings/protection(?:/.*)?'
        . '|settings/system/(?:ssh|firewall|security|check)(?:/.*)?|users/\d+/password|websites/\d+/(?:hosting/)?backups'
        . '|databases/users/\d+/(?:reveal|connection))$#D';

    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    /**
     * @return array{type: string, usable: bool, until: int, key_hint: string, install_id: string, checked_at: int, error: string}
     *         type: opensource, node, trial, licensed, pending, trial_expired, expired, unreachable, moved, revoked, unknown_key, too_many_moves, clock
     */
    public static function state(): array
    {
        if (!self::required()) {
            return ['type' => 'opensource', 'usable' => true, 'until' => 0, 'key_hint' => '', 'install_id' => '', 'checked_at' => 0, 'error' => ''];
        }
        if (self::$cache !== null) {
            return self::$cache;
        }
        if (ClusterHosting::isWorker()) {
            // Hosting-Knoten gehören zur Lizenz ihres Hauptservers
            return self::$cache = ['type' => 'node', 'usable' => true, 'until' => 0, 'key_hint' => '', 'install_id' => '', 'checked_at' => 0, 'error' => ''];
        }
        $s = self::read();
        if (!isset($s['since'])) {
            $s = self::write(static fn (array $s): array => $s + ['since' => time(), 'install_id' => bin2hex(random_bytes(16))]);
        }
        $b = self::verify((string) ($s['payload'] ?? ''), (string) ($s['signature'] ?? ''));
        $aus = self::evaluate($b, (string) ($s['install_id'] ?? ''), self::fingerprint(), (int) ($s['since'] ?? 0), (int) ($s['foreign_since'] ?? 0), time());
        if ($aus['foreign'] && !isset($s['foreign_since'])) {
            self::write(static fn (array $s): array => ['foreign_since' => time()] + $s);
        }

        return self::$cache = ['type' => $aus['type'], 'usable' => $aus['usable'], 'until' => $aus['until'], 'key_hint' => (string) ($b['key_hint'] ?? ''),
            'install_id' => (string) ($s['install_id'] ?? ''), 'checked_at' => (int) ($s['checked_at'] ?? 0), 'error' => (string) ($s['error'] ?? '')];
    }

    /**
     * Was eine Bescheinigung jetzt wert ist. Ohne Seiteneffekte.
     *
     * @param array<string, mixed>|null $b geprüfte Bescheinigung oder null
     * @return array{type: string, usable: bool, until: int, foreign: bool}
     */
    public static function evaluate(?array $b, string $installId, string $fingerprint, int $since, int $foreignSince, int $now): array
    {
        $nein = static fn (string $typ, int $bis = 0): array => ['type' => $typ, 'usable' => false, 'until' => $bis, 'foreign' => false];
        if ($b === null || ($b['install_id'] ?? '') !== $installId) {
            $bis = $since + self::PENDING_DAYS * 86400;

            return $now < $bis && $since <= $now + 7200 ? ['type' => 'pending', 'usable' => true, 'until' => $bis, 'foreign' => false] : $nein('unreachable');
        }
        $bis = (int) $b['valid_until'];
        if ($now < (int) $b['issued_at'] - 7200) {
            return $nein('clock');
        }
        if (!in_array($b['type'], ['trial', 'licensed'], true)) {
            return $nein((string) $b['type'], $bis);
        }
        if ($now >= (int) $b['lease_until']) {
            return $bis > 0 && $now >= $bis ? $nein($b['type'] === 'trial' ? 'trial_expired' : 'expired', $bis) : $nein('unreachable', $bis);
        }
        $fremd = !hash_equals((string) $b['fingerprint'], $fingerprint);
        if ($fremd && $foreignSince > 0 && $now - $foreignSince > self::TAKEOVER_SECONDS) {
            return ['foreign' => true] + $nein('unreachable', $bis);
        }

        return ['type' => (string) $b['type'], 'usable' => true, 'until' => $bis, 'foreign' => $fremd];
    }

    private static function required(): bool
    {
        return App::config('license.required', false) === true;
    }

    /** Adresse des Quellcodes, die jeder Benutzer der Oberfläche angeboten bekommt. */
    public static function source(): string
    {
        $adresse = (string) App::config('source_url', self::SOURCE);

        return str_starts_with($adresse, 'https://') && $adresse !== self::OLD_SOURCE ? $adresse : self::SOURCE;
    }

    public static function usable(): bool
    {
        return self::state()['usable'];
    }

    /** Darf diese schreibende Anfrage der Oberfläche durch? */
    public static function permits(string $path): bool
    {
        return preg_match(self::ALLOWED, $path) === 1 || self::usable();
    }

    /** Vor dem Anlegen von Webseiten, Datenbanken und Mail-Domains, unabhängig vom Router. */
    public static function guard(): void
    {
        if (!self::usable()) {
            throw new RuntimeException(t('license.locked'));
        }
    }

    /** @return array<string, mixed>|null Inhalt, wenn die Unterschrift stimmt */
    public static function verify(string $payload, string $signature, string $publicKey = self::PUBLIC_KEY): ?array
    {
        $text = base64_decode($payload, true);
        $unterschrift = base64_decode($signature, true);
        $schluessel = (string) base64_decode($publicKey, true);
        if (!is_string($text) || $text === '' || !is_string($unterschrift) || strlen($unterschrift) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($unterschrift, self::CONTEXT . $text, $schluessel)) {
            return null;
        }
        $b = json_decode($text, true);
        foreach (['type', 'install_id', 'fingerprint', 'nonce'] as $feld) {
            if (!is_string($b[$feld] ?? null)) {
                return null;
            }
        }
        foreach (['issued_at', 'valid_until', 'lease_until'] as $feld) {
            if (!is_int($b[$feld] ?? null)) {
                return null;
            }
        }

        return $b;
    }

    /** Schlüssel eintragen. @return string leer bei Erfolg, sonst der Grund als Text */
    public static function activate(string $key): string
    {
        if (!self::required()) {
            return '';
        }
        $key = trim($key);
        if ($key === '' || strlen($key) > 60) {
            return t('license.error.unknown_key');
        }
        self::state();
        try {
            $antwort = self::ask($key, true);
        } catch (RuntimeException $fehler) {
            return $fehler->getMessage();
        }
        if ($antwort['data']['type'] !== 'licensed') {
            // Die laufende Testzeit nicht durch einen Tippfehler verlieren
            return t('license.error.' . $antwort['data']['type']);
        }
        self::store($antwort, $key);

        return '';
    }

    /** Beim Lizenzserver nachfragen. @return string leer bei Erfolg, sonst der Grund als Text */
    public static function refresh(): string
    {
        if (!self::required()) {
            return '';
        }
        self::state();
        $s = self::read();
        try {
            $key = isset($s['key']) ? Crypto::decrypt((string) $s['key']) : '';
            self::store(self::ask($key, false), null);

            return '';
        } catch (RuntimeException $fehler) {
            self::write(static fn (array $s): array => ['tried_at' => time(), 'error' => $fehler->getMessage()] + $s);

            return $fehler->getMessage();
        }
    }

    /** Für den Planer: zweimal am Tag, ohne gültigen Stand alle fünf Minuten, nach einer Ablehnung stündlich. */
    public static function refreshIfDue(int $now): bool
    {
        $stand = self::state();
        if (in_array($stand['type'], ['opensource', 'node'], true)) {
            return false;
        }
        $s = self::read();
        $abstand = match (true) {
            isset($s['foreign_since']), in_array($stand['type'], ['pending', 'unreachable', 'clock'], true) => 300,
            !$stand['usable'] => 3600,
            // Verteilt über die Kennung, damit nicht alle Installationen gleichzeitig fragen
            default => 43200 - hexdec(substr((string) $s['install_id'], 0, 4)) % 7200,
        };
        if ($now - max((int) ($s['checked_at'] ?? 0), (int) ($s['tried_at'] ?? 0)) < $abstand) {
            return false;
        }
        self::refresh();

        return true;
    }

    /** Kennung des Servers. Die machine-id selbst verlässt ihn nicht. */
    public static function fingerprint(): string
    {
        $id = trim((string) @file_get_contents('/etc/machine-id'));

        return hash('sha256', "sernuvio-install\n" . ($id !== '' ? $id : (string) gethostname()));
    }

    /** @return array{payload: string, signature: string, data: array<string, mixed>} */
    private static function ask(string $key, bool $activate): array
    {
        $s = self::read();
        $nonce = bin2hex(random_bytes(16));
        $server = rtrim((string) App::config('license.server', self::SHOP), '/');
        if (!str_starts_with($server, 'https://') && preg_match('#^http://(?:localhost|127\.0\.0\.1)(?::\d+)?$#D', $server) !== 1) {
            throw new RuntimeException(t('license.error.connection'));
        }
        $c = curl_init($server . '/api/v1/license');
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => 'Sernuvio', CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['install_id' => $s['install_id'], 'fingerprint' => self::fingerprint(), 'nonce' => $nonce,
                'version' => (string) App::config('version', '0')] + ($key === '' ? [] : ['key' => $key, 'activate' => $activate]), JSON_THROW_ON_ERROR)]);
        $antwort = curl_exec($c);
        $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        if ($status === 429) {
            throw new RuntimeException(t('license.error.too_many_requests'));
        }
        $d = is_string($antwort) && $status === 200 ? json_decode($antwort, true) : null;
        $b = is_array($d) ? self::verify((string) ($d['payload'] ?? ''), (string) ($d['signature'] ?? '')) : null;
        // Nonce und Kennung: Eine mitgeschnittene Antwort von früher oder von einem anderen Server zählt nicht
        if ($b === null || !hash_equals($nonce, $b['nonce']) || $b['install_id'] !== $s['install_id'] || $b['fingerprint'] !== self::fingerprint()) {
            throw new RuntimeException(t('license.error.connection'));
        }

        return ['payload' => (string) $d['payload'], 'signature' => (string) $d['signature'], 'data' => $b];
    }

    /** @param array{payload: string, signature: string, data: array<string, mixed>} $antwort */
    private static function store(array $antwort, ?string $key): void
    {
        self::write(static function (array $s) use ($antwort, $key): array {
            unset($s['foreign_since'], $s['error'], $s['tried_at']);

            return ['payload' => $antwort['payload'], 'signature' => $antwort['signature'], 'checked_at' => time()]
                + ($key === null ? [] : ['key' => Crypto::encrypt($key)]) + $s;
        });
    }

    private static function file(): string
    {
        return App::root() . '/storage/license/state.json';
    }

    /** @return array<string, mixed> */
    private static function read(): array
    {
        $s = json_decode((string) @file_get_contents(self::file()), true);

        return is_array($s) ? $s : [];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $aendern @return array<string, mixed> */
    private static function write(callable $aendern): array
    {
        $ordner = dirname(self::file());
        if (!is_dir($ordner)) {
            @mkdir($ordner, 0700, true);
        }
        $sperre = @fopen($ordner . '/lock', 'c');
        if ($sperre === false) {
            return $aendern(self::read());
        }
        flock($sperre, LOCK_EX);
        $s = $aendern(self::read());
        $tmp = self::file() . '.tmp';
        if (@file_put_contents($tmp, json_encode($s)) !== false) {
            chmod($tmp, 0600);
            rename($tmp, self::file());
        }
        fclose($sperre);
        self::$cache = null;

        return $s;
    }
}
