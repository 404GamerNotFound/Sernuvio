<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\PageCacheRepository;

/**
 * Seiten-Cache von nginx je Webseite (FastCGI-Cache).
 *
 * **Eine gemeinsame Zone, getrennt über den Schlüssel.** Die Zone
 * (`fastcgi_cache_path … keys_zone=sernuvio`) legt install.sh einmal in
 * /etc/nginx/conf.d/sernuvio-cache.conf an; der Schlüssel enthält den Host.
 *
 * **Leeren ohne root:** der Schlüssel trägt eine Generation. „Cache leeren“
 * erhöht sie und schreibt den vHost neu — danach trifft kein alter Eintrag
 * mehr, die alten laufen über `inactive` aus. Kein Helfer, der in
 * /var/cache/nginx löscht.
 *
 * Nicht gecacht wird, was nicht für alle gleich ist: andere Methoden als
 * GET/HEAD, Anfragen mit Parametern, Besucher mit Anmelde- oder
 * Warenkorb-Cookies, Verwaltungs- und Kassenpfade. Antworten mit Set-Cookie
 * oder `Cache-Control: private` speichert nginx von sich aus nicht.
 *
 * Nur nginx. Für Apache gäbe es mod_cache, mit anderem Verhalten beim
 * Ausschließen; das bleibt offen.
 */
final class PageCache
{
    public const ZONE_FILE = '/etc/nginx/conf.d/sernuvio-cache.conf';
    public const MAX_MINUTES = 1440;

    /** Zone eingerichtet und nginx als Webserver? */
    public static function available(): bool
    {
        return Hosting::webserver() === 'nginx' && is_file(self::ZONE_FILE);
    }

    /** @param array<string, mixed> $website */
    public static function applies(array $website): bool
    {
        return self::available() && (bool) ($website['vhost_managed'] ?? false)
            && !HostedSite::validKey($website['hosting_key'] ?? null);
    }

    /** @param array<string, mixed> $website */
    public static function allowedOnWebsite(array $website): bool
    {
        return self::applies($website) && FeatureAccess::canOperate($website, 'cache');
    }

    /**
     * @param array<string, mixed> $website
     * @return array{website_id: int, enabled: int, minutes: int, gen: int}
     */
    public static function settings(array $website): array
    {
        try {
            return (new PageCacheRepository())->forWebsite((int) $website['id']);
        } catch (\Throwable) {
            return ['website_id' => (int) $website['id'], 'enabled' => 0, 'minutes' => 10, 'gen' => 0];
        }
    }

    /**
     * @param array<string, mixed> $website
     * @return array{enabled: bool, minutes: int, gen: int}
     */
    public static function forVhost(array $website): array
    {
        if ((int) ($website['id'] ?? 0) <= 0 || !self::applies($website)) {
            return ['enabled' => false, 'minutes' => 0, 'gen' => 0];
        }
        $werte = self::settings($website);

        return ['enabled' => $werte['enabled'] === 1, 'minutes' => max(1, min(self::MAX_MINUTES, $werte['minutes'])),
            'gen' => $werte['gen'] % 10000];
    }

    /** @param array<string, mixed> $website */
    public static function save(array $website, bool $an, int $minuten): void
    {
        if ($minuten < 1 || $minuten > self::MAX_MINUTES) {
            throw new RuntimeException(t('cache.invalid_minutes', ['max' => self::MAX_MINUTES]));
        }
        (new PageCacheRepository())->save((int) $website['id'], ['enabled' => (int) $an, 'minutes' => $minuten]);
    }

    /** Generation erhöhen; der Aufrufer schreibt den vHost neu. */
    public static function purge(array $website): void
    {
        $werte = self::settings($website);
        (new PageCacheRepository())->save((int) $website['id'], ['gen' => ($werte['gen'] + 1) % 10000]);
    }
}
