<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Vorschau einer Webseite ohne DNS: `<name>-<kennung>.<vorschau-domain>`.
 *
 * **Warum ein eigener Server-Block mit Weitergabe** und nicht einfach ein
 * weiterer Name im vHost: die Webseite antwortet nur unter ihrer eigenen
 * Domain richtig. WordPress leitet auf `siteurl` um, Links sind absolut, und
 * das Zertifikat passt nur auf die echte Domain. Der Vorschau-Block reicht
 * deshalb an die Webseite selbst weiter (127.0.0.1, mit dem echten Namen im
 * Host-Kopf) und schreibt in der Antwort die echte Adresse auf die Vorschau
 * um. Alles, was am echten vHost gilt (Sperre,
 * Passwortschutz, WAF, robots.txt), gilt so auch hier.
 *
 * Voraussetzungen, die der Administrator schafft (Einstellungen → System →
 * Hosting-Erweiterungen): ein DNS-Eintrag `*.<vorschau-domain>` auf diesen
 * Server und — für https — ein Wildcard-Zertifikat dafür. Ohne Zertifikat
 * gibt es die Vorschau nur über http.
 *
 * Die Kennung ist ein HMAC über Kennung und Domain mit dem Schlüssel des
 * Panels: aus dem Namen einer Webseite lässt sich ihre Vorschau-Adresse nicht
 * erraten. Geheim ist sie trotzdem nicht — wer sie kennt, sieht die Seite,
 * genau wie unter der echten Domain. Suchmaschinen bekommen noindex.
 *
 * Nur für verwaltete Webseiten auf diesem Server; Webseiten auf Knoten haben
 * ihren vHost dort.
 */
final class SitePreview
{
    public const SETTING_DOMAIN = 'preview_domain';
    public const SETTING_CERT = 'preview_cert';
    public const SETTING_KEY = 'preview_key';

    /** Die Vorschau-Domain, oder '' wenn keine eingerichtet ist. */
    public static function domain(): string
    {
        $domain = strtolower(trim(SecuritySettings::get(self::SETTING_DOMAIN)));

        return Hosting::isValidHostname($domain) ? $domain : '';
    }

    /** Zertifikat und Schlüssel, wenn beide eingetragen sind. */
    public static function certificate(): ?array
    {
        $zertifikat = trim(SecuritySettings::get(self::SETTING_CERT));
        $schluessel = trim(SecuritySettings::get(self::SETTING_KEY));

        return self::validPath($zertifikat) && self::validPath($schluessel)
            ? ['cert' => $zertifikat, 'key' => $schluessel] : null;
    }

    /**
     * Ein Pfad für Zertifikat oder Schlüssel. Ob die Datei da ist, kann das
     * Panel oft nicht sehen (/etc/letsencrypt/live gehört root); die
     * Konfigurationsprüfung des Webservers merkt es.
     */
    public static function validPath(string $pfad): bool
    {
        return $pfad !== '' && strlen($pfad) <= 255 && str_starts_with($pfad, '/etc/')
            && !str_contains($pfad, '..') && preg_match('#^[A-Za-z0-9/._-]+$#D', $pfad) === 1;
    }

    /** @param array<string, mixed> $website */
    public static function applies(array $website): bool
    {
        return self::domain() !== '' && (int) ($website['id'] ?? 0) > 0 && (bool) ($website['vhost_managed'] ?? false)
            && !HostedSite::validKey($website['hosting_key'] ?? null);
    }

    /**
     * Der Vorschau-Name. Ein einziges Label vor der Vorschau-Domain, damit ein
     * Wildcard-Zertifikat ihn abdeckt.
     *
     * @param array<string, mixed> $website
     */
    public static function host(array $website): ?string
    {
        if (!self::applies($website)) {
            return null;
        }

        return self::hostFor((int) $website['id'], (string) $website['domain'], self::domain(), (string) App::config('secret', ''));
    }

    /** Rein rechnerisch, für Tests. */
    public static function hostFor(int $id, string $domain, string $vorschau, string $schluessel): string
    {
        $name = trim(substr((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($domain)), 0, 40), '-');
        $kennung = substr(hash_hmac('sha256', $id . ':' . $domain, $schluessel !== '' ? $schluessel : 'sernuvio-preview'), 0, 8);

        return ($name === '' ? 'site' : $name) . '-' . $kennung . '.' . $vorschau;
    }

    /** @param array<string, mixed> $website */
    public static function url(array $website): ?string
    {
        $host = self::host($website);

        return $host === null ? null : (self::certificate() !== null ? 'https://' : 'http://') . $host . '/';
    }

    /**
     * Daten für die Vorlagen.
     *
     * @param array<string, mixed> $website
     * @return array{host: string, domain: string, https: bool, cert: string, key: string, target: string}|null
     */
    public static function forVhost(array $website, bool $ssl): ?array
    {
        $host = self::host($website);
        if ($host === null || ($website['status'] ?? 'active') !== 'active') {
            return null;
        }

        $zertifikat = self::certificate();

        return [
            'host' => $host,
            'domain' => (string) $website['domain'],
            'https' => $zertifikat !== null,
            'cert' => $zertifikat['cert'] ?? '',
            'key' => $zertifikat['key'] ?? '',
            // Hat die Webseite https, leitet ihr Block auf Port 80 dorthin um;
            // die Weitergabe muss also gleich über https gehen.
            'target' => $ssl ? 'https' : 'http',
        ];
    }
}
