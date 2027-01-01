<?php
declare(strict_types=1);

/**
 * Das Webmail (Roundcube, Skin „Elastic“) wie das Panel aussehen lassen. Aufruf: php roundcube-skin.php <Ordner der Roundcube-Version>
 *
 * Die Farben stehen im fertigen CSS von Elastic fest drin. Sie werden hier durch Variablen ersetzt, dazu kommen am Ende die Regeln aus
 * roundcube-skin.css. Die Werte eines Themes liefert das Panel unter /webmail-theme.css. Gearbeitet wird immer vom Original (*.orig),
 * also beliebig oft; eine Farbe, die es in einer neueren Version nicht mehr gibt, bleibt einfach aus.
 */
const WEBMAIL_COLORS = [
    // Blau von Elastic
    '#37beff' => 'var(--sv-brand)', '#00acff' => 'var(--sv-link)', '#1eb6ff' => 'var(--sv-brand-dark)', '#13b2ff' => 'var(--sv-brand-dark)',
    '#04adff' => 'var(--sv-brand-dark)', '#00a8f9' => 'var(--sv-brand-dark)', '#008acc' => 'var(--sv-link)', '#007bb7' => 'var(--sv-brand-dark)',
    '#006a9d' => 'var(--sv-brand-dark)', '#005984' => 'var(--sv-brand-dark)', '#ebf9ff' => 'var(--sv-selected)', '#d0f0ff' => 'var(--sv-selected)',
    '#6acfff' => 'var(--sv-brand-light)', '#84d7ff' => 'var(--sv-brand-light)',
];

/** Grautöne. Elastic nimmt denselben Ton mal als Schrift (hell), mal als Fläche (dunkel); deshalb getrennt nach Eigenschaft. */
const WEBMAIL_TEXT = ['#37beff' => 'var(--sv-link)', '#2c363a' => 'var(--sv-text)', '#161b1d' => 'var(--sv-text)', '#c5d1d3' => 'var(--sv-text)'];
const WEBMAIL_AREAS = [
    '#2f3a3f' => 'var(--sv-sidebar-bg)', '#f4f4f4' => 'var(--sv-bg)', '#f1f3f4' => 'var(--sv-hover)', '#d4dbde' => 'var(--sv-border)', '#ced4da' => 'var(--sv-border)',
    '#21292c' => 'var(--sv-surface)', '#2c363a' => 'var(--sv-raised)', '#2c373a' => 'var(--sv-raised)', '#2c373b' => 'var(--sv-raised)',
    '#374549' => 'var(--sv-hover)', '#4d6066' => 'var(--sv-border)',
];

/** Weißes Zeichen auf hellem Grund wäre unsichtbar, deshalb hier ohne Zeichen. */
const WEBMAIL_WATERMARK = '@import url("/webmail-theme.css");html{--sv-surface:#fff}html.dark-mode{--sv-surface:#161d29}html body{background:var(--sv-surface)!important}html body:before{display:none}';

function webmailCss(string $css, string $zusatz): string
{
    // Eigenschaft und Wert, also nie eine Kennung wie „#abcdef“ in einem Selektor
    $css = (string) preg_replace_callback('/([{;]\s*)([a-z-]+)(\s*:\s*)([^;{}]*)/i', static function (array $m): string {
        $farben = (in_array(strtolower($m[2]), ['color', 'fill'], true) ? WEBMAIL_TEXT : WEBMAIL_AREAS) + WEBMAIL_COLORS;

        return $m[1] . $m[2] . $m[3] . preg_replace_callback('/#[0-9a-f]{6}\b/i', static fn (array $f): string => $farben[strtolower($f[0])] ?? $f[0], $m[4]);
    }, $css);
    $css = (string) preg_replace('/rgba\(\s*55\s*,\s*190\s*,\s*255\s*,\s*([0-9.]+)\s*\)/', 'rgba(var(--sv-brand-rgb),$1)', $css);

    // @import gilt nur ganz am Anfang
    return '@import url("/webmail-theme.css");' . preg_replace('/^@charset[^;]*;/i', '', $css) . "\n" . $zusatz;
}

if (defined('SERNUVIO_SKIN_TEST')) {
    return;
}

$elastic = realpath((string) ($argv[1] ?? '')) . '/skins/elastic';
if (!is_dir($elastic . '/styles')) {
    fwrite(STDERR, "Der Skin Elastic fehlt: $elastic\n");
    exit(1);
}
$zusatz = (string) file_get_contents(__DIR__ . '/roundcube-skin.css');
$fertig = 0;
foreach (['styles/styles.min.css', 'styles/styles.css', 'images/logo.svg', 'watermark.html'] as $name) {
    $datei = $elastic . '/' . $name;
    if (!is_file($datei) || (!is_file($datei . '.orig') && !copy($datei, $datei . '.orig'))) {
        continue;
    }
    $original = (string) file_get_contents($datei . '.orig');
    $neu = match ($name) {
        'images/logo.svg' => (string) file_get_contents(__DIR__ . '/roundcube-logo.svg'),
        // Die leere Fläche neben der Nachrichtenliste ist eine eigene Seite mit eigenen Farben
        'watermark.html' => str_replace('</head>', '<style>' . WEBMAIL_WATERMARK . '</style></head>', $original),
        default => webmailCss($original, $zusatz),
    };
    if ($neu !== '' && file_get_contents($datei) !== $neu && (file_put_contents($datei . '.neu', $neu) !== strlen($neu) || !rename($datei . '.neu', $datei))) {
        fwrite(STDERR, "Nicht beschreibbar: $datei\n");
        exit(1);
    }
    $fertig += str_ends_with($name, '.css') ? 1 : 0;
}
exit($fertig > 0 ? 0 : 1);
