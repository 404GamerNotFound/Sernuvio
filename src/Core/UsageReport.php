<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\{GameServerRepository, SteamRepository, VmRepository, WebsiteRepository};

/**
 * Meldung an sernuvio.de, dass dieses Panel läuft: einmal in der Stunde, abschaltbar mit `usage_report.enabled`.
 *
 * Übertragen wird genau das, was payload() liefert, und dasselbe zeigt Einstellungen → Lizenz. Es dient
 * dazu, benutzte Versionen und Systeme mit Sicherheitsupdates zu versorgen. Dazu gehört, wie viele Server
 * zusammenarbeiten: Ihre Fassungen müssen zueinander passen. Seit 0.30 kommt dazu, wie viele Webseiten,
 * Spieleserver und virtuelle Maschinen das Panel verwaltet, nur als Anzahl. Keine Domains, Namen,
 * Adressen oder Angaben über Kunden: Mehr Felder brauchen eine ausdrückliche Entscheidung
 * des Betreibers von sernuvio.de (AGENTS.md, „Lizenz“).
 *
 * Nach dem Abschalten schickt das Panel einmal `off` mit seiner Kennung, damit der Eintrag dort
 * verschwindet, und vergisst sie. Hosting-Knoten melden sich nicht, sie gehören zu ihrem Hauptserver.
 */
final class UsageReport
{
    /** Erst nach einer Stunde, damit nach Einrichtung oder Update Zeit zum Abschalten bleibt. */
    private const DELAY = 3600;
    private const EVERY = 3600;
    private const RETRY = 900;
    /** Namen aus payload(); ein Test vergleicht. */
    public const FIELDS = ['version', 'php', 'os', 'webserver', 'servers', 'websites', 'game_servers', 'vms'];

    public static function enabled(): bool
    {
        return App::config('usage_report.enabled', true) === true && !ClusterHosting::isWorker();
    }

    /** @return array{version: string, php: string, os: string, webserver: string, servers: int, websites: ?int, game_servers: ?int, vms: ?int} */
    public static function payload(): array
    {
        return ['version' => Version::NUMBER, 'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'os' => self::os((string) @file_get_contents('/etc/os-release')), 'webserver' => Hosting::webserver(),
            'servers' => self::servers(), 'websites' => self::total(static fn (): int => (new WebsiteRepository())->total()),
            'game_servers' => self::total(static fn (): int => (new GameServerRepository())->total() + (new SteamRepository())->total()),
            'vms' => self::total(static fn (): int => (new VmRepository())->total())];
    }

    /** null, wenn sich nicht zählen lässt: Eine 0 wäre eine falsche Angabe. */
    private static function total(callable $count): ?int
    {
        try {
            return min(999999, $count());
        } catch (\Throwable $fehler) {
            error_log('Meldung: ' . $fehler->getMessage());

            return null;
        }
    }

    /** Server, die zusammenarbeiten, dieser eingeschlossen. Einzeln ist es 1. */
    private static function servers(): int
    {
        try {
            return max(1, min(999, count(ClusterOverview::servers())));
        } catch (\Throwable $fehler) {
            error_log('Meldung: ' . $fehler->getMessage());

            return 1;
        }
    }

    /** „ubuntu 26.04“ aus /etc/os-release, sonst „unknown“. */
    public static function os(string $release): string
    {
        $feld = static fn (string $name): string => preg_match('/^' . $name . '="?([a-zA-Z0-9._-]+)"?$/m', $release, $m) === 1 ? strtolower($m[1]) : '';
        $os = trim($feld('ID') . ' ' . $feld('VERSION_ID'));

        return preg_match('/^[a-z][a-z0-9._-]{0,19}( [0-9][0-9.]{0,9})?$/D', $os) === 1 ? $os : 'unknown';
    }

    /**
     * Für den Planer, jede Minute.
     *
     * @param (callable(array<string, mixed>): bool)|null $send nur für Tests
     */
    public static function runIfDue(int $now, ?callable $send = null): void
    {
        $send ??= self::send(...);
        $s = self::read();
        if (!self::enabled()) {
            if (isset($s['id']) && $now - (int) ($s['off_at'] ?? 0) >= self::RETRY) {
                $send(['id' => $s['id'], 'off' => true]) ? self::write(['since' => $s['since'] ?? $now]) : self::write(['off_at' => $now] + $s);
            }

            return;
        }
        $felder = implode(',', self::FIELDS);
        // Kommt ein Feld dazu, beginnt die Zeit zum Abschalten von vorn. Was schon
        // gemeldet wurde, läuft solange weiter, sonst sähe jedes Update wie ein Ausfall aller Panels aus
        if (!isset($s['since']) || ($s['fields'] ?? '') !== $felder) {
            $s = ['since' => $now, 'fields' => $felder, 'known' => isset($s['sent_at']) ? (string) ($s['fields'] ?? 'version,php,os,webserver') : ''] + $s;
            self::write($s);
        }
        $warten = $now - (int) $s['since'] < self::DELAY;
        $bekannt = $warten ? array_flip(explode(',', (string) ($s['known'] ?? ''))) : array_flip(self::FIELDS);
        if (($warten && ($s['known'] ?? '') === '') || $now - (int) ($s['sent_at'] ?? 0) < self::EVERY || $now - (int) ($s['tried_at'] ?? 0) < self::RETRY) {
            return;
        }
        $s['id'] ??= bin2hex(random_bytes(16));
        // Die Kennung steht vor dem Senden fest, sonst zählte ein Abbruch als zweites Panel
        self::write(['tried_at' => $now] + $s);
        if ($send(['id' => $s['id']] + array_intersect_key(self::payload(), $bekannt))) {
            self::write(['sent_at' => $now, 'tried_at' => $now] + $s);
        }
    }

    /** @param array<string, mixed> $daten */
    private static function send(array $daten): bool
    {
        $server = rtrim((string) App::config('license.server', License::SHOP), '/');
        if (!str_starts_with($server, 'https://') && preg_match('#^http://(?:localhost|127\.0\.0\.1)(?::\d+)?$#D', $server) !== 1) {
            return false;
        }
        $c = curl_init($server . '/api/v1/report');
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10,
            CURLOPT_USERAGENT => 'Sernuvio', CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($daten, JSON_THROW_ON_ERROR)]);

        return curl_exec($c) !== false && curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200;
    }

    private static function file(): string
    {
        return App::root() . '/storage/usage-report.json';
    }

    /** @return array<string, mixed> */
    private static function read(): array
    {
        $s = json_decode((string) @file_get_contents(self::file()), true);

        return is_array($s) ? $s : [];
    }

    /** @param array<string, mixed> $s */
    private static function write(array $s): void
    {
        @file_put_contents(self::file(), json_encode($s), LOCK_EX);
    }
}
