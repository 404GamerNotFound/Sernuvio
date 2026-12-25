<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\BlockingRepository;
use Throwable;

/**
 * IP- und Bot-Sperre je Webseite.
 *
 * Drei gepflegte Listen von User-Agents zum Zuschalten — Angriffswerkzeuge
 * und Scanner, SEO-Crawler, KI-Crawler — und eigene Adressen oder Netze, die
 * gar nichts mehr bekommen. Gesperrt wird im Webserver selbst (403), vor PHP
 * und vor einer Node.js-Anwendung: eine gesperrte Anfrage kostet keinen
 * Prozess.
 *
 * **Die Listen stehen hier im Code**, nicht in einer Datei aus dem Netz. Eine
 * Liste, die sich von selbst ändert, ändert auch die Webserver-Konfiguration
 * von selbst — und sernuvio-apply prüft jede Zeile. Ein Update von Sernuvio
 * bringt neue Einträge mit; beim nächsten Schreiben der Konfiguration greifen sie.
 *
 * **Warum nicht mehr:** ein User-Agent ist eine Angabe des Absenders. Wer sich
 * tarnt, kommt durch; gegen den helfen die eigene Adressliste, Fail2ban und
 * ModSecurity. Die Listen halten den Lärm fern, der sich selbst ankündigt.
 */
final class BotBlocker
{
    /** Angriffs- und Prüfwerkzeuge, die sich am User-Agent zu erkennen geben. */
    public const TOOLS = ['sqlmap', 'nikto', 'nmap', 'masscan', 'zgrab', 'nuclei', 'wpscan', 'acunetix', 'netsparker',
        'dirbuster', 'gobuster', 'feroxbuster', 'ffuf', 'wfuzz', 'hydra', 'whatweb', 'commix', 'havij', 'appscan',
        'nessus', 'openvas', 'w3af', 'arachni', 'skipfish', 'morfeus', 'zmeu', 'jorgee', 'fimap', 'dirb', 'jaeles'];

    /** SEO- und Marketing-Crawler, die viel abrufen und dem Betreiber nichts bringen. */
    public const SEO = ['AhrefsBot', 'SemrushBot', 'MJ12bot', 'DotBot', 'BLEXBot', 'PetalBot', 'DataForSeoBot',
        'serpstatbot', 'SeekportBot', 'MegaIndex', 'Barkrowler', 'SEOkicks', 'linkdexbot', 'rogerbot', 'SiteAuditBot'];

    /** Crawler, die Inhalte für KI-Modelle sammeln. */
    public const AI = ['GPTBot', 'CCBot', 'ClaudeBot', 'anthropic-ai', 'Claude-Web', 'Bytespider', 'Amazonbot',
        'PerplexityBot', 'Diffbot', 'ImagesiftBot', 'meta-externalagent', 'FacebookBot', 'omgili', 'cohere-ai',
        'Timpibot', 'YouBot', 'AI2Bot'];

    public const MAX_IPS = 200;

    /**
     * Die Einstellungen einer Webseite.
     *
     * @param array<string, mixed> $website
     * @return array{tools: bool, seo: bool, ai: bool, ips: list<string>}
     */
    public static function settings(array $website): array
    {
        $leer = ['tools' => false, 'seo' => false, 'ai' => false, 'ips' => []];
        try {
            $zeile = (new BlockingRepository())->forWebsite((int) ($website['id'] ?? 0));
        } catch (Throwable) {
            return $leer;
        }
        if ($zeile === null) {
            return $leer;
        }
        $ips = [];
        foreach (explode("\n", (string) $zeile['ips']) as $eintrag) {
            $netz = self::network(trim($eintrag));
            if ($netz !== null) {
                $ips[] = $netz;
            }
        }

        return ['tools' => (bool) $zeile['block_tools'], 'seo' => (bool) $zeile['block_seo'], 'ai' => (bool) $zeile['block_ai'],
            'ips' => array_values(array_unique($ips))];
    }

    /**
     * Für die Vorlagen. Wirft nie: lieber eine Webseite ohne Sperre als eine,
     * deren Konfiguration sich nicht mehr erzeugen lässt.
     *
     * @param array<string, mixed> $website
     * @return array{agents: string, ips: list<string>}
     */
    public static function forVhost(array $website): array
    {
        $s = self::settings($website);
        $liste = array_merge($s['tools'] ? self::TOOLS : [], $s['seo'] ? self::SEO : [], $s['ai'] ? self::AI : []);

        return ['agents' => self::pattern($liste), 'ips' => $s['ips']];
    }

    /**
     * Ein Muster für nginx (`~*`) und Apache (`[NC]`): `(?:a|b|c)`. Die Namen
     * bestehen nur aus Buchstaben, Ziffern und Strich; ein Punkt würde maskiert.
     *
     * @param list<string> $namen
     */
    public static function pattern(array $namen): string
    {
        $teile = [];
        foreach ($namen as $name) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,40}$/D', $name) === 1) {
                $teile[] = str_replace('.', '\\.', $name);
            }
        }

        return $teile === [] ? '' : '(?:' . implode('|', array_values(array_unique($teile))) . ')';
    }

    /**
     * Eine Adresse oder ein Netz in der Schreibweise der Webserver: ohne /32
     * bzw. /128 für Einzeladressen. Zu weite Netze (/0 bis /7, IPv6 bis /15)
     * werden abgewiesen — damit sperrt man versehentlich halbe Kontinente aus.
     */
    public static function network(string $eingabe): ?string
    {
        if ($eingabe === '') {
            return null;
        }
        $netz = AdminNetworks::normalize($eingabe);
        if ($netz === null) {
            return null;
        }
        [$adresse, $praefix] = explode('/', $netz);
        $v6 = str_contains($adresse, ':');
        if ((int) $praefix < ($v6 ? 16 : 8)) {
            return null;
        }

        return ($v6 && $praefix === '128') || (!$v6 && $praefix === '32') ? $adresse : $netz;
    }

    /**
     * Die Adressliste aus dem Textfeld.
     *
     * @return array{ips: list<string>, invalid: list<string>}
     */
    public static function parseIps(string $text): array
    {
        $ips = [];
        $falsch = [];
        // Alles hinter # ist ein Kommentar, auch mitten in der Zeile
        $ohne = implode("\n", array_map(static fn (string $z): string => explode('#', $z, 2)[0], preg_split('/\R/', $text) ?: []));
        foreach (preg_split('/[\s,;]+/', trim($ohne)) ?: [] as $eintrag) {
            if ($eintrag === '') {
                continue;
            }
            $netz = self::network($eintrag);
            if ($netz === null) {
                $falsch[] = mb_substr($eintrag, 0, 60);
            } elseif (!in_array($netz, $ips, true)) {
                $ips[] = $netz;
            }
        }

        return ['ips' => $ips, 'invalid' => $falsch];
    }
}
