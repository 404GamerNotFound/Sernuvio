<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\RobotsRepository;
use Throwable;

/**
 * robots.txt je Webseite: Vorlagen, Prüfung, URL-Tester und Auslieferung.
 *
 * **Zwei Arten.** `site`: die Webseite liefert ihre robots.txt selbst — eine
 * Datei im Dokumentenverzeichnis oder vom CMS erzeugt (WordPress, Yoast).
 * `managed`: der Webserver liefert den hier gespeicherten Inhalt aus einer
 * Datei neben dem Dokumentenverzeichnis aus (wie die eigenen Fehlerseiten).
 * Das überdeckt die Datei der Webseite, überlebt aber Git-Deployments und
 * CMS-Updates und wirkt auch vor einer Node.js-Anwendung.
 *
 * **robots.txt ist eine Bitte.** Höfliche Crawler halten sich daran, andere
 * nicht — dafür gibt es die IP- und Bot-Sperre (`BotBlocker`). Manche Namen
 * gibt es nur hier: `Google-Extended` und `Applebot-Extended` sind keine
 * User-Agents, sondern Schalter für die Verwendung zum KI-Training.
 *
 * **noindex** setzt `X-Robots-Tag: noindex, nofollow` auf jede Antwort — das,
 * was eine Staging-Kopie wirklich aus dem Index hält. Ein `Disallow: /` allein
 * tut das nicht: Google kennt die Adressen dann trotzdem, nur ohne Inhalt.
 */
final class RobotsTxt
{
    public const MODES = ['site', 'managed'];

    /** Größte gespeicherte Datei. Google liest höchstens 500 KiB; mehr braucht niemand. */
    public const MAX_BYTES = 65536;

    public const FILE = 'robots.txt';

    /** Namen, die es nur für robots.txt gibt (Schalter fürs KI-Training, kein User-Agent). */
    public const AI_ROBOTS_ONLY = ['Google-Extended', 'Applebot-Extended'];

    public const PRESETS = ['allow_all', 'block_all', 'wordpress', 'ai', 'seo', 'sitemap'];

    private const FIELDS = ['user-agent', 'allow', 'disallow', 'sitemap', 'crawl-delay', 'host', 'clean-param'];

    // --- Speicher -----------------------------------------------------------

    /**
     * @param array<string, mixed> $website
     * @return array{mode: string, content: string, noindex: bool, configured: bool}
     */
    public static function settings(array $website): array
    {
        try {
            $zeile = (new RobotsRepository())->forWebsite((int) ($website['id'] ?? 0));
        } catch (Throwable) {
            $zeile = null;
        }
        if ($zeile === null) {
            return ['mode' => 'site', 'content' => '', 'noindex' => false, 'configured' => false];
        }

        return ['mode' => in_array($zeile['mode'], self::MODES, true) ? (string) $zeile['mode'] : 'site',
            'content' => (string) $zeile['content'], 'noindex' => (bool) $zeile['noindex'], 'configured' => true];
    }

    /** Ort der ausgelieferten Datei: neben den Fehlerseiten, außerhalb des Dokumentenverzeichnisses. */
    public static function file(string $domain): string
    {
        return ErrorPageManager::dir($domain) . '/' . self::FILE;
    }

    /**
     * Was die Webseite selbst als robots.txt hat (Datei im Dokumentenverzeichnis), sonst null.
     *
     * @param array<string, mixed> $website
     */
    public static function siteFile(array $website): ?string
    {
        $wurzel = rtrim((string) ($website['document_root'] ?? ''), '/');
        $datei = $wurzel . '/' . self::FILE;
        if ($wurzel === '' || !is_file($datei) || !is_readable($datei) || (int) filesize($datei) > self::MAX_BYTES) {
            return null;
        }

        return (string) file_get_contents($datei);
    }

    /**
     * Speichern und die Datei schreiben oder entfernen.
     *
     * @param array<string, mixed> $website
     */
    public static function save(array $website, string $mode, string $content, bool $noindex): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new RuntimeException(t('robots.invalid_mode'));
        }
        $content = self::normalize($content);
        if (strlen($content) > self::MAX_BYTES) {
            throw new RuntimeException(t('robots.too_large', ['kb' => intdiv(self::MAX_BYTES, 1024)]));
        }
        if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $content) === 1 || !mb_check_encoding($content, 'UTF-8')) {
            throw new RuntimeException(t('robots.invalid_chars'));
        }
        $domain = (string) $website['domain'];
        if ($mode === 'managed') {
            if (trim($content) === '') {
                throw new RuntimeException(t('robots.empty'));
            }
            self::writeFile($domain, $content);
        } else {
            $datei = self::file($domain);
            if (is_file($datei)) {
                @unlink($datei);
            }
        }
        (new RobotsRepository())->save((int) $website['id'], $mode, $content, $noindex);
    }

    private static function writeFile(string $domain, string $content): void
    {
        $ordner = ErrorPageManager::dir($domain);
        if (!is_dir($ordner) && !@mkdir($ordner, 02750, true) && !is_dir($ordner)) {
            throw new RuntimeException(t('robots.write_failed', ['path' => $ordner]));
        }
        if (Hosting::webGroup() !== '') {
            @chgrp($ordner, Hosting::webGroup());
        }
        @chmod($ordner, 02750);
        $pfad = self::file($domain);
        $tmp = $pfad . '.tmp';
        if (file_put_contents($tmp, $content, LOCK_EX) === false || !rename($tmp, $pfad)) {
            @unlink($tmp);
            throw new RuntimeException(t('robots.write_failed', ['path' => $pfad]));
        }
        if (Hosting::webGroup() !== '') {
            @chgrp($pfad, Hosting::webGroup());
        }
        @chmod($pfad, 0640);
    }

    /**
     * Für die Vorlagen. Wirft nie.
     *
     * @param array<string, mixed> $website
     * @return array{serve: bool, noindex: bool}
     */
    public static function forVhost(array $website): array
    {
        $s = self::settings($website);
        $serve = false;
        if ($s['mode'] === 'managed' && Hosting::isValidHostname((string) ($website['domain'] ?? ''))) {
            // Nur ausliefern, was es gibt: ein Alias auf eine fehlende Datei gäbe 404 statt der Datei der Webseite
            $serve = is_file(self::file((string) $website['domain']));
        }

        return ['serve' => $serve, 'noindex' => $s['noindex']];
    }

    /** Zeilenenden vereinheitlichen, BOM weg, mit Zeilenumbruch enden. */
    public static function normalize(string $content): string
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        $content = rtrim($content);

        return $content === '' ? '' : $content . "\n";
    }

    // --- Vorlagen -----------------------------------------------------------

    /**
     * Eine Vorlage anwenden. `allow_all`, `block_all` und `wordpress` ersetzen
     * die Regeln für alle (`User-agent: *`); `ai` und `seo` hängen eine Gruppe
     * an, wenn es sie noch nicht gibt; `sitemap` ergänzt die Sitemap-Zeile.
     */
    public static function applyPreset(string $content, string $preset, string $domain, bool $https = true): string
    {
        $content = self::normalize($content);
        $sitemap = ($https ? 'https://' : 'http://') . $domain . '/sitemap.xml';

        $ersetzen = static function (string $content, string $gruppe): string {
            // Bestehende Gruppe für * entfernen, die neue an den Anfang
            $bloecke = self::blocks($content);
            $rest = array_filter($bloecke, static fn (array $b): bool => !in_array('*', array_map('strtolower', $b['agents']), true));

            return self::normalize($gruppe . "\n" . implode("\n", array_map(static fn (array $b): string => $b['text'], $rest)));
        };

        return match ($preset) {
            'allow_all' => $ersetzen($content, "User-agent: *\nAllow: /\n"),
            'block_all' => $ersetzen($content, "User-agent: *\nDisallow: /\n"),
            'wordpress' => $ersetzen($content, "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n"),
            'ai' => self::appendGroup($content, array_merge(BotBlocker::AI, self::AI_ROBOTS_ONLY), '# KI-Training'),
            'seo' => self::appendGroup($content, BotBlocker::SEO, '# SEO-Crawler'),
            'sitemap' => preg_match('/^\s*sitemap\s*:/mi', $content) === 1 ? $content
                : self::normalize($content . ($content === '' ? '' : "\n") . 'Sitemap: ' . $sitemap),
            default => throw new RuntimeException(t('robots.unknown_preset')),
        };
    }

    /** @param list<string> $namen */
    private static function appendGroup(string $content, array $namen, string $kommentar): string
    {
        $vorhanden = [];
        foreach (self::blocks($content) as $block) {
            foreach ($block['agents'] as $agent) {
                $vorhanden[strtolower($agent)] = true;
            }
        }
        $neu = array_values(array_filter($namen, static fn (string $n): bool => !isset($vorhanden[strtolower($n)])));
        if ($neu === []) {
            return $content;
        }
        $gruppe = $kommentar . "\n" . implode("\n", array_map(static fn (string $n): string => 'User-agent: ' . $n, $neu)) . "\nDisallow: /\n";

        // Vor eine etwaige Sitemap-Zeile am Ende, damit sie für sich steht
        if (preg_match('/\n?((?:^\s*sitemap\s*:.*\n?)+)\z/mi', $content, $m, PREG_OFFSET_CAPTURE) === 1) {
            return self::normalize(substr($content, 0, $m[0][1]) . "\n\n" . $gruppe . "\n" . $m[1][0]);
        }

        return self::normalize($content . ($content === '' ? '' : "\n") . $gruppe);
    }

    /**
     * Die Gruppen einer robots.txt, für Vorlagen und den Tester.
     *
     * @return list<array{agents: list<string>, rules: list<array{type: string, path: string, line: int}>, text: string}>
     */
    public static function blocks(string $content): array
    {
        $bloecke = [];
        $aktuell = null;
        $regelGesehen = false;
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $content)) as $nummer => $zeile) {
            $roh = $zeile;
            $zeile = trim(explode('#', $zeile, 2)[0]);
            if ($zeile === '' || !str_contains($zeile, ':')) {
                if ($aktuell !== null && trim($roh) !== '') {
                    $aktuell['text'] .= $roh . "\n";
                }
                continue;
            }
            [$feld, $wert] = array_map('trim', explode(':', $zeile, 2));
            $feld = strtolower($feld);
            if ($feld === 'user-agent') {
                if ($aktuell === null || $regelGesehen) {
                    if ($aktuell !== null) {
                        $bloecke[] = $aktuell;
                    }
                    $aktuell = ['agents' => [], 'rules' => [], 'text' => ''];
                    $regelGesehen = false;
                }
                $aktuell['agents'][] = $wert;
                $aktuell['text'] .= $roh . "\n";
            } elseif (in_array($feld, ['allow', 'disallow', 'crawl-delay'], true) && $aktuell !== null) {
                $regelGesehen = true;
                if ($feld !== 'crawl-delay') {
                    $aktuell['rules'][] = ['type' => $feld, 'path' => $wert, 'line' => $nummer + 1];
                }
                $aktuell['text'] .= $roh . "\n";
            } elseif ($feld === 'sitemap') {
                // Sitemap gehört zu keiner Gruppe
                continue;
            } elseif ($aktuell !== null) {
                $aktuell['text'] .= $roh . "\n";
            }
        }
        if ($aktuell !== null) {
            $bloecke[] = $aktuell;
        }

        return $bloecke;
    }

    // --- Prüfung ------------------------------------------------------------

    /**
     * Hinweise zu einer robots.txt.
     *
     * @return list<array{level: string, key: string, params: array<string, string|int>, line: int}>
     */
    public static function lint(string $content): array
    {
        $hinweise = [];
        $add = static function (string $level, string $key, int $line, array $params = []) use (&$hinweise): void {
            $hinweise[] = ['level' => $level, 'key' => $key, 'params' => $params, 'line' => $line];
        };
        if (strlen($content) > 500 * 1024) {
            $add('error', 'lint_too_large', 0);
        }
        $agentGesehen = false;
        $sternGruppe = false;
        $verraeterisch = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $content)) as $nummer => $zeile) {
            $n = $nummer + 1;
            $zeile = trim(explode('#', $zeile, 2)[0]);
            if ($zeile === '') {
                continue;
            }
            if (!str_contains($zeile, ':')) {
                $add('error', 'lint_syntax', $n, ['text' => mb_substr($zeile, 0, 60)]);
                continue;
            }
            [$feld, $wert] = array_map('trim', explode(':', $zeile, 2));
            $feld = strtolower($feld);
            if (!in_array($feld, self::FIELDS, true)) {
                $add('warn', 'lint_unknown_field', $n, ['field' => mb_substr($feld, 0, 40)]);
                continue;
            }
            switch ($feld) {
                case 'user-agent':
                    $agentGesehen = true;
                    if ($wert === '') {
                        $add('error', 'lint_empty_agent', $n);
                    }
                    $sternGruppe = $sternGruppe || $wert === '*';
                    break;
                case 'allow':
                case 'disallow':
                    if (!$agentGesehen) {
                        $add('error', 'lint_rule_without_agent', $n);
                    }
                    if ($wert !== '' && $wert[0] !== '/' && $wert[0] !== '*') {
                        $add('warn', 'lint_path_slash', $n, ['path' => mb_substr($wert, 0, 60)]);
                    }
                    // Allgemein bekannte Pfade (/wp-admin/) verraten nichts; eigene schon
                    if ($feld === 'disallow' && preg_match('#^/wp-admin/?$#i', $wert) !== 1
                        && preg_match('#(admin|backup|private|secret|geheim|intern|config|\.sql|\.env)#i', $wert) === 1) {
                        $verraeterisch[] = $wert;
                    }
                    break;
                case 'sitemap':
                    if (preg_match('#^https?://[^\s/]+/\S*$#i', $wert) !== 1) {
                        $add('error', 'lint_sitemap_url', $n);
                    }
                    break;
                case 'crawl-delay':
                    if (preg_match('/^\d+(\.\d+)?$/', $wert) !== 1) {
                        $add('error', 'lint_crawl_delay', $n);
                    } else {
                        $add('info', 'lint_crawl_delay_google', $n);
                    }
                    break;
                case 'host':
                    $add('info', 'lint_host', $n);
                    break;
            }
        }
        if (trim($content) !== '' && !$sternGruppe) {
            $add('info', 'lint_no_wildcard', 0);
        }
        if ($verraeterisch !== []) {
            $add('info', 'lint_reveals', 0, ['paths' => implode(', ', array_slice(array_unique($verraeterisch), 0, 5))]);
        }

        return $hinweise;
    }

    // --- Tester -------------------------------------------------------------

    /**
     * Darf dieser Crawler diese Adresse abrufen? Nach den Regeln, die Google
     * dokumentiert (RFC 9309): die Gruppe mit dem genauesten Namen, sonst `*`;
     * in der Gruppe gewinnt die längste passende Regel, bei Gleichstand Allow.
     *
     * @return array{allowed: bool, group: string, rule: ?string, line: int}
     */
    public static function test(string $content, string $agent, string $url): array
    {
        $agent = strtolower(trim($agent));
        $pfad = self::pathOf($url);
        // Regeln je passendem Namen sammeln; Gruppen mit demselben Namen werden zusammengelegt
        $kandidaten = [];
        foreach (self::blocks($content) as $block) {
            foreach (array_unique(array_map(static fn (string $n): string => strtolower(trim($n)), $block['agents'])) as $name) {
                if ($name === '*' || $agent === $name || str_starts_with($agent, $name . '-') || str_starts_with($agent, $name . '/')) {
                    $kandidaten[$name] = array_merge($kandidaten[$name] ?? [], $block['rules']);
                }
            }
        }
        $genau = array_filter(array_keys($kandidaten), static fn (string $n): bool => $n !== '*');
        usort($genau, static fn (string $x, string $y): int => strlen($y) <=> strlen($x));
        $gewaehlt = $genau[0] ?? (isset($kandidaten['*']) ? '*' : null);
        if ($gewaehlt === null) {
            return ['allowed' => true, 'group' => '', 'rule' => null, 'line' => 0];
        }
        $regeln = $kandidaten[$gewaehlt];
        $beste = null;
        foreach ($regeln as $regel) {
            if ($regel['path'] === '' || !self::matches($regel['path'], $pfad)) {
                continue;
            }
            $laenge = strlen($regel['path']);
            if ($beste === null || $laenge > strlen($beste['path'])
                || ($laenge === strlen($beste['path']) && $regel['type'] === 'allow')) {
                $beste = $regel;
            }
        }

        return [
            'allowed' => $beste === null || $beste['type'] === 'allow',
            'group' => $gewaehlt,
            'rule' => $beste === null ? null : ucfirst($beste['type']) . ': ' . $beste['path'],
            'line' => $beste['line'] ?? 0,
        ];
    }

    /** `/a/*.pdf$` gegen einen Pfad samt Query: `*` steht für beliebig viel, `$` für das Ende. */
    public static function matches(string $muster, string $pfad): bool
    {
        $ende = str_ends_with($muster, '$');
        if ($ende) {
            $muster = substr($muster, 0, -1);
        }
        $regex = '#^' . str_replace('\*', '.*', preg_quote($muster, '#')) . ($ende ? '$' : '') . '#';

        return preg_match($regex, $pfad) === 1;
    }

    /** Pfad samt Query aus einer Eingabe, die auch eine ganze Adresse sein darf. */
    public static function pathOf(string $url): string
    {
        $url = trim($url);
        if (preg_match('#^https?://#i', $url) === 1) {
            $teile = parse_url($url);
            $url = (string) ($teile['path'] ?? '/') . (isset($teile['query']) ? '?' . $teile['query'] : '');
        }
        if ($url === '' || $url[0] !== '/') {
            $url = '/' . $url;
        }

        return $url;
    }
}
