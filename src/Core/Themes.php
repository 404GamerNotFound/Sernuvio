<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Themes: Farben, Rundung und Schrift der Oberfläche, geholt über einen GitHub-Link.
 *
 * Ein Theme ist eine einzige Datei theme.json mit geprüften Werten. Das CSS daraus baut Sernuvio selbst. Fremdes CSS
 * käme an jede Seite des Panels heran: Es könnte Warnungen ausblenden oder Knöpfe vertauschen.
 *
 * Geholt wird nur auf Knopfdruck. Der geprüfte Stand liegt in panel_settings, eine spätere Änderung im Repository
 * wirkt erst nach „Aktualisieren“. Format: README des Beispiels (DEFAULT_LINK).
 */
final class Themes
{
    public const FILE = 'theme.json';
    /** Steht von Anfang an in der Liste, mit mitgelieferter Fassung: So geht es auch ohne Verbindung zu GitHub. */
    public const DEFAULT_LINK = 'https://github.com/404GamerNotFound/Sernuvio-Theme-Example';
    public const DEFAULT_KEY = 'example';
    public const MAX = 30;
    private const MAX_BYTES = 65536;

    /** Farben je Modus mit der Vorgabe von Sernuvio. Was ein Theme weglässt, bleibt so. */
    public const COLORS = [
        'light' => ['primary' => '#3b5bdb', 'primary_hover' => '#2f49af', 'link' => '#3b5bdb', 'background' => '#f4f5f9', 'surface' => '#ffffff',
            'text' => '#212529', 'muted' => '#595c5f', 'border' => '#dee2e6',
            'sidebar' => '#161d2d', 'sidebar_text' => '#aeb7c7', 'sidebar_strong' => '#ffffff', 'sidebar_active' => '#22304a', 'sidebar_accent' => '#8aa2ff'],
        'dark' => ['primary' => '#3b5bdb', 'primary_hover' => '#2f49af', 'link' => '#8aa2ff', 'background' => '#0d1118', 'surface' => '#161d29',
            'text' => '#dee2e6', 'muted' => '#a5a9ad', 'border' => '#495057',
            'sidebar' => '#090d14', 'sidebar_text' => '#aeb7c7', 'sidebar_strong' => '#ffffff', 'sidebar_active' => '#1c2740', 'sidebar_accent' => '#8aa2ff'],
    ];

    /** Nur Schriften, die schon auf dem Gerät sind: Nachladen hieße, jeden Aufruf einem Fremden zu melden. */
    public const FONTS = [
        'system' => 'system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
        'rounded' => 'ui-rounded, "SF Pro Rounded", "Hiragino Maru Gothic ProN", Quicksand, Nunito, system-ui, sans-serif',
        'humanist' => 'Seravek, "Gill Sans Nova", Ubuntu, Calibri, "DejaVu Sans", system-ui, sans-serif',
        'serif' => 'Charter, "Bitstream Charter", "Sitka Text", Cambria, Georgia, serif',
        'mono' => 'ui-monospace, "Cascadia Code", "Source Code Pro", Menlo, Consolas, monospace',
    ];

    /** Vordergrund, Hintergrund und Mindestkontrast nach WCAG: Mit einem Theme muss man noch alles lesen können. */
    private const CONTRAST = [['text', 'surface', 4.5], ['text', 'background', 4.5], ['muted', 'surface', 3.0], ['link', 'surface', 3.0],
        ['sidebar_text', 'sidebar', 4.5], ['sidebar_strong', 'sidebar', 4.5], ['sidebar_strong', 'sidebar_active', 4.5]];

    /** @return array<string, array{link: string, theme: array<string, mixed>, fetched_at: string}> Kennung → Eintrag, das Beispiel zuerst */
    public static function all(): array
    {
        $liste = [self::DEFAULT_KEY => ['link' => self::DEFAULT_LINK, 'fetched_at' => '',
            'theme' => self::parse((string) file_get_contents(App::root() . '/resources/themes/example.json'))]];
        foreach ((array) json_decode(SecuritySettings::get('themes', '[]'), true) as $key => $eintrag) {
            try {
                // Auch Gespeichertes wird geprüft: Es landet in jeder Seite
                $liste[(string) $key] = ['link' => (string) $eintrag['link'], 'fetched_at' => (string) $eintrag['fetched_at'],
                    'theme' => self::parse((string) json_encode($eintrag['theme']))];
            } catch (\Throwable) {
                continue;
            }
        }

        return $liste;
    }

    /** Kennung des benutzten Themes, leer für das Aussehen von Sernuvio. */
    public static function active(): string
    {
        $key = SecuritySettings::get('theme');

        return $key !== '' && isset(self::all()[$key]) ? $key : '';
    }

    public static function activate(string $key): void
    {
        if ($key !== '' && !isset(self::all()[$key])) {
            throw new RuntimeException(t('themes.unknown'));
        }
        SecuritySettings::save(['theme' => $key]);
    }

    /** @return array<string, mixed> das Theme hinter dem Link */
    public static function add(string $link): array
    {
        $quelle = self::source($link);
        foreach (self::all() as $eintrag) {
            if (strcasecmp($eintrag['link'], $quelle['link']) === 0) {
                throw new RuntimeException(t('themes.exists'));
            }
        }
        if (count(self::all()) >= self::MAX) {
            throw new RuntimeException(t('themes.too_many', ['count' => self::MAX]));
        }

        return self::store('t' . substr(hash('sha256', strtolower($quelle['link'])), 0, 12), $quelle);
    }

    /** @return array<string, mixed> */
    public static function refresh(string $key): array
    {
        $eintrag = self::all()[$key] ?? throw new RuntimeException(t('themes.unknown'));

        return self::store($key, self::source($eintrag['link']));
    }

    public static function remove(string $key): void
    {
        if ($key === self::DEFAULT_KEY || !isset(self::all()[$key])) {
            throw new RuntimeException(t('themes.unknown'));
        }
        $liste = (array) json_decode(SecuritySettings::get('themes', '[]'), true);
        unset($liste[$key]);
        SecuritySettings::save(['themes' => (string) json_encode($liste)] + (self::active() === $key ? ['theme' => ''] : []));
    }

    /**
     * Zerlegt https://github.com/konto/repository, wahlweise mit /tree/zweig/ordner.
     *
     * @return array{link: string, raw: string}
     */
    public static function source(string $link): array
    {
        $name = '[A-Za-z0-9_.-]{1,100}';
        if (preg_match('#^(?:https://)?(?:www\.)?github\.com/(' . $name . ')/(' . $name . '?)(?:\.git)?(?:/tree/(' . $name . ')((?:/' . $name . '){0,5}))?/?$#D', trim($link), $t) !== 1
            || array_intersect(['.', '..'], explode('/', $t[1] . '/' . $t[2] . '/' . ($t[3] ?? '') . ($t[4] ?? ''))) !== []) {
            throw new RuntimeException(t('themes.link_invalid'));
        }
        $zweig = $t[3] ?? '';
        $ordner = $t[4] ?? '';

        return ['link' => 'https://github.com/' . $t[1] . '/' . $t[2] . ($zweig === '' ? '' : '/tree/' . $zweig . $ordner),
            'raw' => 'https://raw.githubusercontent.com/' . $t[1] . '/' . $t[2] . '/' . ($zweig === '' ? 'HEAD' : $zweig) . $ordner . '/' . self::FILE];
    }

    /**
     * Prüft theme.json. Unbekannte Angaben fallen weg, falsche Werte lehnt es mit Grund ab.
     *
     * @return array{name: string, description: string, author: string, version: string, radius: int, font: string, light?: array<string, string>, dark?: array<string, string>}
     */
    public static function parse(string $json): array
    {
        $d = json_decode($json, true, 8);
        if (!is_array($d) || trim(self::text($d, 'name', 60)) === '') {
            throw new RuntimeException(t('themes.broken'));
        }
        $theme = ['name' => self::text($d, 'name', 60), 'description' => self::text($d, 'description', 200), 'author' => self::text($d, 'author', 60),
            'version' => self::text($d, 'version', 20), 'radius' => $d['radius'] ?? 10, 'font' => $d['font'] ?? 'system'];
        if (!is_int($theme['radius']) || $theme['radius'] < 0 || $theme['radius'] > 24) {
            throw new RuntimeException(t('themes.value_invalid', ['name' => 'radius']));
        }
        if (!is_string($theme['font']) || !isset(self::FONTS[$theme['font']])) {
            throw new RuntimeException(t('themes.value_invalid', ['name' => 'font']));
        }
        foreach (self::COLORS as $modus => $vorgabe) {
            if (!isset($d[$modus])) {
                continue;
            }
            $farben = is_array($d[$modus]) ? array_intersect_key($d[$modus], $vorgabe) : throw new RuntimeException(t('themes.value_invalid', ['name' => $modus]));
            foreach ($farben as $name => $wert) {
                if (!is_string($wert) || preg_match('/^#[0-9a-f]{6}$/Di', $wert) !== 1) {
                    throw new RuntimeException(t('themes.value_invalid', ['name' => $modus . '.' . $name]));
                }
            }
            $theme[$modus] = array_map(strtolower(...), $farben + $vorgabe);
            foreach (self::CONTRAST as [$vorn, $hinten, $min]) {
                if (self::contrast($theme[$modus][$vorn], $theme[$modus][$hinten]) < $min) {
                    throw new RuntimeException(t('themes.contrast', ['front' => $modus . '.' . $vorn, 'back' => $modus . '.' . $hinten]));
                }
            }
        }
        if (!isset($theme['light']) && !isset($theme['dark'])) {
            throw new RuntimeException(t('themes.broken'));
        }

        return $theme;
    }

    /** Das <style> für den Seitenkopf, leer ohne Theme. Läuft auf jeder Seite, auch vor der Anmeldung, und wirft nie. */
    public static function head(): string
    {
        try {
            // Ohne Datenbank (Web-Einrichtung) keine anlegen
            $key = Database::exists() ? self::active() : '';

            return $key === '' ? '' : '<style>' . self::css(self::all()[$key]['theme']) . '</style>';
        } catch (\Throwable $e) {
            error_log('Theme: ' . $e->getMessage());

            return '';
        }
    }

    /** @param array<string, mixed> $theme aus parse() */
    public static function css(array $theme): string
    {
        $r = $theme['radius'];
        $css = ':root{--bs-border-radius:' . $r . 'px;--bs-border-radius-sm:' . intdiv($r * 3, 5) . 'px;--bs-border-radius-lg:' . intdiv($r * 5, 4)
            . 'px;--sv-nav-radius:' . intdiv($r * 4, 5) . 'px;--bs-body-font-family:' . self::FONTS[$theme['font']] . '}';
        foreach (array_keys(self::COLORS) as $modus) {
            if (!isset($theme[$modus])) {
                continue;
            }
            $f = $theme[$modus];
            $werte = [
                '--sv-brand' => $f['primary'], '--sv-brand-dark' => $f['primary_hover'], '--sv-brand-light' => self::mix($f['primary'], '#ffffff', 30),
                '--sv-on-brand' => self::contrast('#ffffff', $f['primary']) >= 4.5 ? '#ffffff' : '#000000',
                '--sv-bg' => $f['background'], '--sv-surface' => $f['surface'],
                '--sv-sidebar-bg' => $f['sidebar'], '--sv-sidebar-fg' => $f['sidebar_text'], '--sv-sidebar-strong' => $f['sidebar_strong'],
                '--sv-sidebar-muted' => self::mix($f['sidebar_text'], $f['sidebar'], 25), '--sv-sidebar-active' => $f['sidebar_active'],
                '--sv-sidebar-accent' => $f['sidebar_accent'],
                '--bs-primary-rgb' => self::rgb($f['primary']), '--bs-link-color' => $f['link'], '--bs-link-color-rgb' => self::rgb($f['link']),
                '--bs-link-hover-color' => $f['link'], '--bs-link-hover-color-rgb' => self::rgb($f['link']),
                '--bs-primary-text-emphasis' => $f['link'], '--bs-primary-bg-subtle' => self::mix($f['surface'], $f['primary'], 14),
                '--bs-primary-border-subtle' => self::mix($f['surface'], $f['primary'], 38),
                '--bs-body-color' => $f['text'], '--bs-body-color-rgb' => self::rgb($f['text']), '--bs-emphasis-color' => $f['text'],
                '--bs-emphasis-color-rgb' => self::rgb($f['text']), '--bs-body-bg-rgb' => self::rgb($f['background']),
                '--bs-secondary-color' => $f['muted'], '--bs-secondary-color-rgb' => self::rgb($f['muted']), '--bs-secondary-rgb' => self::rgb($f['muted']),
                '--bs-tertiary-bg' => self::mix($f['surface'], $f['text'], 5), '--bs-tertiary-bg-rgb' => self::rgb(self::mix($f['surface'], $f['text'], 5)),
                '--bs-secondary-bg' => self::mix($f['surface'], $f['text'], 10), '--bs-secondary-bg-rgb' => self::rgb(self::mix($f['surface'], $f['text'], 10)),
                '--bs-border-color' => $f['border'], '--bs-border-color-translucent' => $f['border'],
            ];
            $css .= '[data-bs-theme="' . $modus . '"]{';
            foreach ($werte as $name => $wert) {
                $css .= $name . ':' . $wert . ';';
            }
            $css .= '}';
        }

        return $css;
    }

    /** @param array{link: string, raw: string} $quelle @return array<string, mixed> */
    private static function store(string $key, array $quelle): array
    {
        $theme = self::parse(self::fetch($quelle['raw']));
        $liste = (array) json_decode(SecuritySettings::get('themes', '[]'), true);
        $liste[$key] = ['link' => $quelle['link'], 'fetched_at' => date('Y-m-d H:i'), 'theme' => $theme];
        SecuritySettings::save(['themes' => json_encode($liste, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);

        return $theme;
    }

    /** Die Adresse kommt immer aus source(), also nie von einem anderen Rechner als GitHub. */
    private static function fetch(string $url): string
    {
        $inhalt = '';
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10,
            CURLOPT_USERAGENT => 'Sernuvio', CURLOPT_WRITEFUNCTION => static function ($c, string $teil) use (&$inhalt): int {
                $inhalt .= $teil;

                return strlen($inhalt) > self::MAX_BYTES ? 0 : strlen($teil);
            }]);
        $ok = curl_exec($c);
        $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        if ($status === 404) {
            throw new RuntimeException(t('themes.not_found'));
        }
        if ($ok !== true || $status !== 200) {
            throw new RuntimeException(t('themes.fetch_failed', ['reason' => curl_error($c) ?: 'HTTP ' . $status]));
        }

        return $inhalt;
    }

    /** @param array<string, mixed> $d */
    private static function text(array $d, string $name, int $max): string
    {
        return is_string($d[$name] ?? null) ? mb_substr(trim((string) preg_replace('/[\p{C}]+/u', ' ', $d[$name])), 0, $max) : '';
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function parts(string $hex): array
    {
        return array_map(hexdec(...), str_split(substr($hex, 1), 2));
    }

    private static function rgb(string $hex): string
    {
        return implode(', ', self::parts($hex));
    }

    /** $anteil Prozent der zweiten Farbe in der ersten. */
    private static function mix(string $a, string $b, int $anteil): string
    {
        return vsprintf('#%02x%02x%02x', array_map(static fn (int $x, int $y): int => (int) round($x + ($y - $x) * $anteil / 100), self::parts($a), self::parts($b)));
    }

    public static function contrast(string $a, string $b): float
    {
        $hell = static function (string $hex): float {
            [$r, $g, $b] = array_map(static fn (int $w): float => $w / 255 <= .04045 ? $w / 255 / 12.92 : (($w / 255 + .055) / 1.055) ** 2.4, self::parts($hex));

            return .2126 * $r + .7152 * $g + .0722 * $b;
        };
        [$x, $y] = [$hell($a), $hell($b)];

        return (max($x, $y) + .05) / (min($x, $y) + .05);
    }
}
