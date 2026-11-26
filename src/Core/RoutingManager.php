<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\ProtectionRepository;
use Sernuvio\Repositories\RoutingRepository;

/**
 * Weiterleitungen und Hotlink-Schutz einer Webseite.
 *
 * Die Prüfungen hier sind streng, weil die Werte unverändert in die
 * Webserver-Konfiguration wandern. Zeichen wie `;`, `{`, `$` oder Leerzeichen
 * würden die Konfiguration zerlegen oder nginx eine Variable einsetzen lassen,
 * deshalb ist nur ein kleiner Zeichensatz erlaubt.
 */
final class RoutingManager
{
    public const MAX_REDIRECTS = 50;
    public const STATUS_CODES = [301, 302, 307, 308];
    public const MAX_HOTLINK_HOSTS = 20;

    /**
     * Dateiendungen, die der Hotlink-Schutz sperrt. Nur Medien und PDFs:
     * HTML und PHP bleiben unberührt, damit Anmeldungen und Links funktionieren.
     */
    public const HOTLINK_EXTENSIONS = 'jpe?g|png|gif|webp|avif|svg|ico|bmp|mp4|webm|mp3|ogg|wav|pdf';

    // --- Prüfungen ---------------------------------------------------------

    /** Ein Pfad für eine Weiterleitung. '/' ist verboten: das würde die ganze Webseite umleiten. */
    public static function isValidSourcePath(string $path): bool
    {
        $path = ProtectionManager::normalize($path);

        if ($path === '/' || !ProtectionManager::isValidPath($path)) {
            return false;
        }

        // Die ACME-Prüfung für Zertifikate darf nie umgeleitet werden
        return !str_starts_with($path, '/.well-known');
    }

    /** Eine vollständige Adresse mit http:// oder https://, nur mit unbedenklichen Zeichen. */
    public static function isValidTarget(string $url): bool
    {
        if (strlen($url) > 500 || preg_match('#^https?://[A-Za-z0-9.\-_~:/?\#&=%+,@]+$#', $url) !== 1) {
            return false;
        }

        $teile = parse_url($url);
        if (!is_array($teile) || !isset($teile['host']) || isset($teile['user']) || isset($teile['pass'])) {
            return false;
        }

        return Hosting::isValidHostname((string) $teile['host']);
    }

    public static function isValidStatus(int $code): bool
    {
        return in_array($code, self::STATUS_CODES, true);
    }

    /**
     * Die Hostliste des Hotlink-Schutzes. "*.beispiel.de" erlaubt alle
     * Unterdomains. Liefert null, wenn ein Eintrag nicht gültig ist.
     *
     * @return list<string>|null
     */
    public static function parseHosts(string $input): ?array
    {
        $teile = preg_split('/[\s,]+/', strtolower(trim($input))) ?: [];
        $hosts = [];

        foreach ($teile as $teil) {
            if ($teil === '') {
                continue;
            }

            $basis = str_starts_with($teil, '*.') ? substr($teil, 2) : $teil;
            if (!Hosting::isValidHostname($basis)) {
                return null;
            }

            $hosts[$teil] = true;
        }

        if (count($hosts) > self::MAX_HOTLINK_HOSTS) {
            return null;
        }

        return array_keys($hosts);
    }

    // --- Daten für die Oberfläche -----------------------------------------

    /**
     * @param array<string, mixed> $website
     * @return array{managed: bool, redirects: list<array<string, mixed>>, hotlink: array{enabled: bool, hosts: string}, limit: int}
     */
    public function panel(array $website): array
    {
        $repository = new RoutingRepository();
        $id = (int) $website['id'];
        $hotlink = $repository->hotlink($id);

        $fehlerseiten = $repository->errorPages($id);

        return [
            'managed' => (bool) $website['vhost_managed'],
            'redirects' => $repository->redirects($id),
            'hotlink' => [
                'enabled' => (bool) ($hotlink['enabled'] ?? false),
                'hosts' => (string) ($hotlink['allowed_hosts'] ?? ''),
            ],
            'errorPages' => [
                404 => $fehlerseiten[404] ?? null,
                503 => $fehlerseiten[503] ?? null,
            ],
            'limit' => self::MAX_REDIRECTS,
        ];
    }

    /**
     * Was die Vorlagen brauchen. Weiterleitungen, die einen geschützten
     * Pfad berühren, fallen weg: nginx und Apache würden dort verschieden
     * entscheiden, ob der Schutz gilt. Lieber keine Weiterleitung als eine
     * Lücke im Passwortschutz.
     *
     * @param array<string, mixed> $website
     * @return array{redirects: list<array{path: string, target: string, code: int}>, hotlink: ?array{hosts: list<string>}, errorPages: list<int>, errorDir: string}
     */
    public function forVhost(array $website): array
    {
        $id = (int) ($website['id'] ?? 0);
        $domain = (string) ($website['domain'] ?? '');

        // Eigene Fehlerseiten: nur die, deren Datei wirklich da ist. Ein Verweis
        // auf eine fehlende Datei brächte die Auslieferung durcheinander.
        $errorPages = [];
        if ($id > 0 && $domain !== '') {
            foreach (array_keys((new RoutingRepository())->errorPages($id)) as $code) {
                if (ErrorPageManager::isValidCode((int) $code) && ErrorPageManager::exists($domain, (int) $code)) {
                    $errorPages[] = (int) $code;
                }
            }
            sort($errorPages);
        }
        $errorDir = $domain !== '' ? ErrorPageManager::dir($domain) : '';

        if ($id <= 0) {
            return ['redirects' => [], 'hotlink' => null, 'errorPages' => $errorPages, 'errorDir' => $errorDir];
        }

        $geschuetzt = array_map(
            static fn (array $dir): string => (string) $dir['path'],
            (new ProtectionRepository())->forWebsite($id)
        );

        $repository = new RoutingRepository();
        $redirects = [];

        foreach ($repository->redirects($id) as $zeile) {
            $pfad = (string) $zeile['source_path'];

            if (self::overlapsProtection($pfad, $geschuetzt)) {
                continue;
            }

            $redirects[] = [
                'path' => $pfad,
                'target' => (string) $zeile['target_url'],
                'code' => (int) $zeile['status_code'],
            ];
        }

        $hotlink = $repository->hotlink($id);
        $hosts = null;

        if ((bool) ($hotlink['enabled'] ?? false)) {
            $hosts = self::parseHosts((string) ($hotlink['allowed_hosts'] ?? '')) ?? [];
            $hosts = ['hosts' => $hosts];
        }

        return [
            'redirects' => $redirects,
            'hotlink' => $hosts,
            'errorPages' => $errorPages,
            'errorDir' => $errorDir,
        ];
    }

    /**
     * Berührt ein Weiterleitungspfad einen geschützten Pfad? Dann ist die
     * Weiterleitung unzulässig.
     *
     * @param list<string> $geschuetzt
     */
    public static function overlapsProtection(string $pfad, array $geschuetzt): bool
    {
        foreach ($geschuetzt as $schutz) {
            if ($schutz === '/' || $schutz === $pfad
                || str_starts_with($pfad, $schutz . '/') || str_starts_with($schutz, $pfad . '/')) {
                return true;
            }
        }

        return false;
    }
}
