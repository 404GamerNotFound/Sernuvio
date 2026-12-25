<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Throwable;
use Sernuvio\Repositories\MaintenanceRepository;

/**
 * Wartungsmodus je Webseite: eine eigene 503-Seite für alle Besucher, mit
 * Ausnahme einer eigenen Adressliste — anders als bei einer gesperrten
 * Webseite (`$suspended` in VhostManager, administrativ) kann der Besitzer
 * das selbst ein- und ausschalten, etwa für eine geplante Umstellung, und
 * die eigene Adresse sieht die echte Webseite währenddessen weiter.
 *
 * Die Wartungsseite ist die vorhandene eigene Fehlerseite für den Code 503
 * (RoutingController, ErrorPageManager): wer schon eine eigene hat, behält
 * sie; wer noch keine hat, bekommt beim ersten Einschalten eine einfache
 * Standardseite angelegt.
 */
final class MaintenanceMode
{
    /** Mehr braucht niemand für die eigenen Adressen während der Wartung. */
    public const MAX_IPS = 20;

    /**
     * @param array<string, mixed> $website
     * @return array{enabled: bool, ips: list<string>}
     */
    public static function settings(array $website): array
    {
        $leer = ['enabled' => false, 'ips' => []];
        try {
            $zeile = (new MaintenanceRepository())->forWebsite((int) ($website['id'] ?? 0));
        } catch (Throwable) {
            return $leer;
        }
        if ($zeile === null) {
            return $leer;
        }
        $ips = [];
        foreach (explode("\n", (string) $zeile['ips']) as $eintrag) {
            $netz = BotBlocker::network(trim($eintrag));
            if ($netz !== null) {
                $ips[] = $netz;
            }
        }

        return ['enabled' => (bool) $zeile['enabled'], 'ips' => array_values(array_unique($ips))];
    }

    /**
     * Speichern. Beim ersten Einschalten ohne eigene 503-Seite entsteht eine
     * einfache Standardseite; eine vorhandene bleibt unberührt.
     *
     * @param array<string, mixed> $website
     * @param list<string> $ips
     */
    public static function save(array $website, bool $enabled, array $ips): void
    {
        if (count($ips) > self::MAX_IPS) {
            throw new \RuntimeException(t('maintenance.too_many', ['max' => self::MAX_IPS]));
        }
        $domain = (string) $website['domain'];
        if ($enabled && Hosting::isValidHostname($domain) && !ErrorPageManager::exists($domain, 503)) {
            ErrorPageManager::write($domain, 503, self::defaultPage($domain));
        }
        (new MaintenanceRepository())->save((int) $website['id'], $enabled, $ips);
    }

    /**
     * Für die Vorlagen. Wirft nie: lieber eine Webseite ohne Wartungsseite
     * als eine, deren Konfiguration sich nicht mehr erzeugen lässt.
     *
     * @param array<string, mixed> $website
     * @return array{enabled: bool, ips: list<string>}
     */
    public static function forVhost(array $website): array
    {
        return self::settings($website);
    }

    /** Einfache, neutrale Standardseite — ohne Logo oder Namen einer fremden Marke. */
    private static function defaultPage(string $domain): string
    {
        $titel = e(t('maintenance.page_title'));
        $text = e(t('maintenance.page_text'));

        return <<<HTML
        <!DOCTYPE html>
        <html lang="de">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>{$titel}</title>
        <style>
            body { font: 1rem/1.5 -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #1b1f24;
                background: #f4f5f7; display: flex; min-height: 100vh; align-items: center; justify-content: center; margin: 0; padding: 1.5rem; }
            .sv-box { max-width: 28rem; text-align: center; }
            h1 { font-size: 1.4rem; margin: 0 0 .75rem; }
            p { color: #4b5563; margin: 0; }
        </style>
        </head>
        <body>
            <div class="sv-box">
                <h1>{$titel}</h1>
                <p>{$text}</p>
            </div>
        </body>
        </html>
        HTML;
    }
}
