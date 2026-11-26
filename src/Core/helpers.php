<?php
declare(strict_types=1);

use Sernuvio\Core\App;
use Sernuvio\Core\Csrf;
use Sernuvio\Core\Icons;
use Sernuvio\Core\Translator;

/** HTML-Escaping für alle Ausgaben in Templates. */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Übersetzt einen Schlüssel in die aktuelle Sprache.
 * @param array<string, scalar> $params
 */
function t(string $key, array $params = []): string
{
    return Translator::translate($key, $params);
}

/**
 * Pfad zu einer mitgelieferten Datei, mit dem Änderungszeitpunkt als Marke.
 *
 * Ohne diese Marke müsste der Webserver CSS und JS bei jedem Seitenaufruf neu
 * ausliefern — sonst behielte der Browser nach einem Update tagelang die alte
 * Fassung. Mit ihr ändert sich die Adresse bei jeder Änderung, und die Datei
 * darf lange im Zwischenspeicher bleiben.
 */
function asset(string $pfad): string
{
    $datei = App::root() . '/public' . $pfad;
    $stand = is_file($datei) ? filemtime($datei) : false;

    return $stand === false ? $pfad : $pfad . '?v=' . $stand;
}

/** Verstecktes CSRF-Feld für Formulare. */
function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . e(Csrf::token()) . '">';
}

/** Symbol als Inline-SVG, z. B. icon('websites', 'me-2'). */
function icon(string $name, string $classes = ''): string
{
    return Icons::render($name, $classes);
}

/** Bytes lesbar machen, z. B. 2,4 MB. */
function bytes_text(?int $bytes, int $nachkomma = 1): string
{
    if ($bytes === null) {
        return '—';
    }

    $einheiten = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $wert = (float) $bytes;
    $i = 0;

    while (abs($wert) >= 1024 && $i < count($einheiten) - 1) {
        $wert /= 1024;
        $i++;
    }

    return ($i === 0 ? (string) (int) $wert : number_format($wert, $nachkomma, ',', '.'))
        . ' ' . $einheiten[$i];
}

/**
 * Eine Paketgrenze als Text. 0 heißt „keine Grenze" und soll nicht als
 * Null dastehen — das läse sich wie „nichts erlaubt".
 */
function plan_limit_text(int $wert, bool $megabyte = false): string
{
    if ($wert <= 0) {
        return t('plan.unlimited');
    }

    return $megabyte ? bytes_text($wert * 1024 * 1024, 0) : (string) $wert;
}

/** Eine Dauer in Sekunden als Text: "3 Tage, 4 Std." */
function duration_text(?int $sekunden): string
{
    if ($sekunden === null || $sekunden < 0) {
        return '—';
    }

    $tage = intdiv($sekunden, 86400);
    $stunden = intdiv($sekunden % 86400, 3600);
    $minuten = intdiv($sekunden % 3600, 60);

    if ($tage > 0) {
        return t('time.days_hours', ['days' => $tage, 'hours' => $stunden]);
    }

    return $stunden > 0
        ? t('time.hours_minutes', ['hours' => $stunden, 'minutes' => $minuten])
        : t('time.minutes', ['minutes' => $minuten]);
}

/** Prozentwert für Balken: immer zwischen 0 und 100, nie Division durch null. */
function percent_of(?int $teil, ?int $ganzes): ?float
{
    if ($teil === null || $ganzes === null || $ganzes <= 0) {
        return null;
    }

    return max(0.0, min(100.0, round($teil / $ganzes * 100, 1)));
}
