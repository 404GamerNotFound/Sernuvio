<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Themes: Farben, Schrift und Formen der Oberfläche, geholt über einen GitHub-Link und im Panel anpassbar.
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

    /** Freiwillige Farben: Fehlen sie, gilt die genannte andere Farbe des Themes. */
    private const DERIVED = ['heading' => 'text', 'topbar' => 'background', 'topbar_text' => 'text', 'primary_2' => ''];

    /**
     * Formen und Verhalten, der erste Wert ist die Vorgabe. Farben für Fehler und Warnungen fehlen mit Absicht:
     * Rot muss Rot bleiben, sonst übersieht man sie.
     */
    public const STYLE = [
        'heading_font' => ['same', 'system', 'rounded', 'humanist', 'serif', 'mono'],
        'density' => ['normal', 'compact', 'spacious'],
        'shadow' => ['soft', 'none', 'strong'],
        'borders' => ['normal', 'none', 'strong'],
        'buttons' => ['normal', 'pill', 'square'],
        'nav' => ['fill', 'bar', 'pill', 'solid'],
        'pattern' => ['plain', 'gradient', 'dots', 'grid'],
    ];

    /** Zahlen: Vorgabe, kleinster und größter Wert */
    public const NUMBERS = ['radius' => [10, 0, 24], 'font_size' => [16, 14, 18], 'sidebar_width' => [256, 220, 320]];

    /** Was „Anpassen“ für Zahlen anbietet */
    public const CHOICES = ['radius' => [0, 4, 8, 12, 16, 24], 'font_size' => [14, 15, 16, 17, 18], 'sidebar_width' => [220, 256, 290, 320]];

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
        ['heading', 'surface', 4.5], ['heading', 'background', 4.5], ['topbar_text', 'topbar', 4.5],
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

    /** @return array<string, int|string> eigene Anpassungen: accent und Angaben aus STYLE, NUMBERS und font */
    public static function custom(): array
    {
        return self::cleanCustom((array) json_decode(SecuritySettings::get('theme_custom', '{}'), true));
    }

    /** @param array<string, mixed> $werte leer entfernt alle Anpassungen */
    public static function saveCustom(array $werte): void
    {
        $werte = self::cleanCustom($werte);
        self::customize(self::base(self::active()), $werte);
        SecuritySettings::save(['theme_custom' => (string) json_encode((object) $werte)]);
    }

    /** Unbekanntes und Falsches fällt weg. @param array<string, mixed> $werte @return array<string, int|string> */
    public static function cleanCustom(array $werte): array
    {
        $aus = [];
        if (is_string($werte['accent'] ?? null) && preg_match('/^#[0-9a-f]{6}$/Di', $werte['accent']) === 1) {
            $aus['accent'] = strtolower($werte['accent']);
        }
        foreach (['font' => array_keys(self::FONTS)] + self::STYLE as $name => $erlaubt) {
            if (is_string($werte[$name] ?? null) && in_array($werte[$name], $erlaubt, true)) {
                $aus[$name] = $werte[$name];
            }
        }
        foreach (self::CHOICES as $name => $erlaubt) {
            if (is_numeric($werte[$name] ?? null) && in_array((int) $werte[$name], $erlaubt, true)) {
                $aus[$name] = (int) $werte[$name];
            }
        }

        return $aus;
    }

    /**
     * Legt Anpassungen über ein Theme. Aus der einen Farbe werden Links und Symbole so abgeleitet, dass sie lesbar bleiben.
     *
     * @param array<string, mixed> $theme aus parse()
     * @param array<string, int|string> $werte aus cleanCustom()
     * @return array<string, mixed>
     */
    public static function customize(array $theme, array $werte): array
    {
        $akzent = $werte['accent'] ?? null;
        unset($werte['accent']);
        if ($akzent !== null) {
            foreach (self::COLORS as $modus => $vorgabe) {
                $f = ($theme[$modus] ?? []) + $vorgabe;
                unset($f['primary_2']);
                $theme[$modus] = ['primary' => $akzent, 'primary_hover' => self::mix($akzent, '#000000', 18), 'link' => self::readable($akzent, $f['surface'], 4.5),
                    'sidebar_accent' => self::readable($akzent, $f['sidebar_active'], 3.0)] + $f;
            }
        }

        return self::parse((string) json_encode($werte + $theme));
    }

    /** @return array<string, mixed> das Theme zur Kennung, ohne Kennung das Aussehen von Sernuvio */
    private static function base(string $key): array
    {
        return $key === '' ? self::parse((string) json_encode(['name' => 'Sernuvio'] + self::COLORS)) : self::all()[$key]['theme'];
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
     * @return array{name: string, description: string, author: string, version: string, font: string, light?: array<string, string>, dark?: array<string, string>}
     */
    public static function parse(string $json): array
    {
        $d = json_decode($json, true, 8);
        if (!is_array($d) || trim(self::text($d, 'name', 60)) === '') {
            throw new RuntimeException(t('themes.broken'));
        }
        $theme = ['name' => self::text($d, 'name', 60), 'description' => self::text($d, 'description', 200), 'author' => self::text($d, 'author', 60),
            'version' => self::text($d, 'version', 20), 'license' => self::text($d, 'license', 60)];
        foreach (self::NUMBERS as $name => [$vorgabe, $min, $max]) {
            $theme[$name] = $d[$name] ?? $vorgabe;
            if (!is_int($theme[$name]) || $theme[$name] < $min || $theme[$name] > $max) {
                throw new RuntimeException(t('themes.value_invalid', ['name' => $name]));
            }
        }
        foreach (['font' => array_keys(self::FONTS)] + self::STYLE as $name => $erlaubt) {
            $theme[$name] = $d[$name] ?? $erlaubt[0];
            if (!in_array($theme[$name], $erlaubt, true)) {
                throw new RuntimeException(t('themes.value_invalid', ['name' => $name]));
            }
        }
        foreach (self::COLORS as $modus => $vorgabe) {
            if (!isset($d[$modus])) {
                continue;
            }
            $farben = is_array($d[$modus]) ? array_intersect_key($d[$modus], $vorgabe + self::DERIVED) : throw new RuntimeException(t('themes.value_invalid', ['name' => $modus]));
            foreach ($farben as $name => $wert) {
                if (!is_string($wert) || preg_match('/^#[0-9a-f]{6}$/Di', $wert) !== 1) {
                    throw new RuntimeException(t('themes.value_invalid', ['name' => $modus . '.' . $name]));
                }
            }
            $farben = array_map(strtolower(...), $farben + $vorgabe);
            foreach (self::DERIVED as $name => $von) {
                $farben[$name] ??= $von === '' ? self::mix($farben['primary'], '#ffffff', 30) : $farben[$von];
            }
            $theme[$modus] = $farben;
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

    /** @return ?array<string, mixed> das benutzte Theme mit den Anpassungen, null für das Aussehen von Sernuvio */
    public static function current(): ?array
    {
        $key = self::active();
        $eigenes = self::custom();
        if ($key === '' && $eigenes === []) {
            return null;
        }
        $theme = self::base($key);
        try {
            return self::customize($theme, $eigenes);
        } catch (RuntimeException $e) {
            // Passt die Anpassung nicht zu diesem Theme, gilt das Theme allein
            error_log('Theme: ' . $e->getMessage());

            return $theme;
        }
    }

    /** @return ?array{light: string, dark: string} Farbe für die App, auf Weiß und auf Schwarz lesbar */
    public static function accent(): ?array
    {
        $theme = self::current();
        if ($theme === null) {
            return null;
        }
        $hell = ($theme['light'] ?? $theme['dark'])['primary'];
        $dunkel = ($theme['dark'] ?? $theme['light'])['primary'];

        return ['light' => self::readable($hell, '#ffffff', 4.5), 'dark' => self::readable($dunkel, '#1c1c1e', 4.5)];
    }

    /** Das <style> für den Seitenkopf, leer ohne Theme. Läuft auf jeder Seite, auch vor der Anmeldung, und wirft nie. */
    public static function head(): string
    {
        try {
            // Ohne Datenbank (Web-Einrichtung) keine anlegen
            $theme = Database::exists() ? self::current() : null;

            return $theme === null ? '' : '<style>' . self::css($theme) . '</style>';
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
                '--sv-brand' => $f['primary'], '--sv-brand-dark' => $f['primary_hover'], '--sv-brand-light' => $f['primary_2'],
                '--sv-topbar-bg' => $f['topbar'], '--sv-topbar-fg' => $f['topbar_text'], '--bs-heading-color' => $f['heading'],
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

        return $css . self::styleCss($theme);
    }

    /**
     * Die Farben für das Webmail (deploy/roundcube-skin.css), leer ohne Theme. Öffentlich und ohne Sitzung: Es sind dieselben Farben,
     * die auch die Anmeldeseite zeigt.
     */
    public static function webmail(?array $theme): string
    {
        $css = '';
        foreach (['light' => ':root', 'dark' => ':root.dark-mode'] as $modus => $fuer) {
            if (!isset($theme[$modus])) {
                continue;
            }
            $f = $theme[$modus];
            $werte = ['brand' => $f['primary'], 'brand-rgb' => self::rgb($f['primary']), 'brand-dark' => $f['primary_hover'], 'brand-light' => $f['primary_2'],
                'on-brand' => self::contrast('#ffffff', $f['primary']) >= 4.5 ? '#ffffff' : '#000000', 'link' => $f['link'],
                'bg' => $f['background'], 'surface' => $f['surface'], 'raised' => $f['surface'], 'hover' => self::mix($f['surface'], $f['text'], 7),
                'selected' => self::mix($f['surface'], $f['primary'], 14), 'border' => $f['border'], 'text' => $f['text'],
                'sidebar-bg' => $f['sidebar'], 'sidebar-fg' => $f['sidebar_text'], 'sidebar-active' => $f['sidebar_active'],
                'sidebar-strong' => $f['sidebar_strong'], 'sidebar-accent' => $f['sidebar_accent'],
                'radius' => $theme['radius'] . 'px', 'font' => self::FONTS[$theme['font']]];
            $css .= $fuer . '{';
            foreach ($werte as $name => $wert) {
                $css .= '--sv-' . $name . ':' . $wert . ';';
            }
            $css .= '}';
        }

        return $css;
    }

    /** Regeln für alles, was von der Vorgabe abweicht. @param array<string, mixed> $theme */
    private static function styleCss(array $theme): string
    {
        $css = '';
        if ($theme['font_size'] !== self::NUMBERS['font_size'][0]) {
            // In Prozent, damit eine im Browser vergrößerte Schrift größer bleibt
            $css .= 'html{font-size:' . ($theme['font_size'] * 6.25) . '%}';
        }
        if ($theme['sidebar_width'] !== self::NUMBERS['sidebar_width'][0]) {
            $css .= ':root{--sv-sidebar-width:' . $theme['sidebar_width'] . 'px}';
        }
        if ($theme['heading_font'] !== 'same') {
            $css .= 'h1,h2,h3,h4,h5,h6,.h1,.h2,.h3,.h4,.h5,.h6,.sv-brand,.sv-stat-value{font-family:' . self::FONTS[$theme['heading_font']] . '}';
        }

        return $css . match ($theme['density']) {
            'compact' => '.sv-content{padding:clamp(.75rem,1.5vw,1rem)}.card{--bs-card-spacer-y:.75rem;--bs-card-spacer-x:.75rem}.sv-nav-link{padding-top:.375rem;padding-bottom:.375rem}'
                . '.list-group{--bs-list-group-item-padding-y:.375rem}.table:not(.table-sm) td,.table:not(.table-sm) th{padding-top:.3rem;padding-bottom:.3rem}',
            'spacious' => '.sv-content{padding:clamp(1rem,2.5vw,2.5rem)}.card{--bs-card-spacer-y:1.375rem;--bs-card-spacer-x:1.375rem}.sv-nav-link{padding-top:.75rem;padding-bottom:.75rem}'
                . '.list-group{--bs-list-group-item-padding-y:.75rem}.table:not(.table-sm) td,.table:not(.table-sm) th{padding-top:.8rem;padding-bottom:.8rem}',
            default => '',
        } . match ($theme['shadow']) {
            'none' => '.card{box-shadow:none}',
            'strong' => '.card{box-shadow:0 .375rem 1.25rem rgba(0,0,0,.14)}',
            default => '',
        } . match ($theme['borders']) {
            'none' => '.card,.sv-card,.sv-tile{border-color:transparent}',
            'strong' => '.card,.sv-card,.sv-tile{border-width:2px}',
            default => '',
        } . match ($theme['buttons']) {
            'pill' => '.btn{--bs-btn-border-radius:999px}',
            'square' => '.btn{--bs-btn-border-radius:0}',
            default => '',
        } . match ($theme['nav']) {
            'bar' => '.sv-nav-link.active,.sv-nav-link.sv-subnav-link.active{background:none;border-radius:0;box-shadow:inset 3px 0 0 var(--sv-sidebar-accent)}',
            'pill' => '.sv-nav-link,.sv-nav-link.sv-subnav-link{border-radius:999px}',
            'solid' => '.sv-nav-link.active,.sv-nav-link.sv-subnav-link.active,.sv-nav-link.active .bi,.sv-nav-link.sv-subnav-link.active .bi{background:var(--sv-brand);color:var(--sv-on-brand)}',
            default => '',
        } . match ($theme['pattern']) {
            'gradient' => '.sv-main{background:radial-gradient(60rem 30rem at 100% 0,color-mix(in srgb,var(--sv-brand) 10%,transparent),transparent) no-repeat}',
            'dots' => '.sv-main{background:radial-gradient(color-mix(in srgb,var(--bs-border-color) 60%,transparent) 1px,transparent 1px) 0 0/20px 20px}',
            'grid' => '.sv-main{background:linear-gradient(color-mix(in srgb,var(--bs-border-color) 35%,transparent) 1px,transparent 1px) 0 0/28px 28px,'
                . 'linear-gradient(90deg,color-mix(in srgb,var(--bs-border-color) 35%,transparent) 1px,transparent 1px) 0 0/28px 28px}',
            default => '',
        };
    }

    /** @param array{link: string, raw: string} $quelle @return array<string, mixed> */
    private static function store(string $key, array $quelle): array
    {
        $theme = self::parse(self::fetch($quelle['raw']));
        $theme['license'] = $theme['license'] ?: self::license($quelle['raw']);
        $liste = (array) json_decode(SecuritySettings::get('themes', '[]'), true);
        $liste[$key] = ['link' => $quelle['link'], 'fetched_at' => date('Y-m-d H:i'), 'theme' => $theme];
        SecuritySettings::save(['themes' => json_encode($liste, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);

        return $theme;
    }

    /** Nennt theme.json keine Lizenz: Datei LICENSE neben ihr oder ganz oben im Repository. Fehlt auch die, bleibt es leer. */
    private static function license(string $raw): string
    {
        $ordner = dirname($raw);
        // https://raw.githubusercontent.com/konto/repository/zweig
        $oben = implode('/', array_slice(explode('/', $ordner), 0, 6));
        foreach (array_unique([$ordner, $oben]) as $wo) {
            foreach (['LICENSE', 'LICENSE.md', 'LICENSE.txt'] as $name) {
                try {
                    return Licenses::detect(self::fetch($wo . '/' . $name));
                } catch (RuntimeException) {
                    continue;
                }
            }
        }

        return '';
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

    /** Rückt eine Farbe so weit zu Weiß oder Schwarz, bis sie sich von $hinten abhebt. */
    private static function readable(string $farbe, string $hinten, float $min): string
    {
        $ziel = self::contrast('#ffffff', $hinten) > self::contrast('#000000', $hinten) ? '#ffffff' : '#000000';
        for ($anteil = 0; $anteil < 100; $anteil += 5) {
            $neu = self::mix($farbe, $ziel, $anteil);
            if (self::contrast($neu, $hinten) >= $min) {
                return $neu;
            }
        }

        return $ziel;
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
