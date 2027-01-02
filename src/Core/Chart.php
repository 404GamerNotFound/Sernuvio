<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Kurven und Balken als Inline-SVG.
 *
 * Bewusst keine Diagramm-Bibliothek: ein paar hundert Messwerte als Linie zu
 * zeichnen ist Rechnen mit zwei Achsen, und dafür lohnt kein Megabyte
 * JavaScript, das auch noch im dunklen Modus eigene Farben mitbringt. Das
 * erzeugte SVG nimmt die Farben der Oberfläche über CSS-Variablen und
 * skaliert über viewBox, passt sich also Breite und Thema von allein an.
 *
 * Lücken sind erlaubt: ein null in den Werten unterbricht die Linie, statt
 * sie auf null zu ziehen. Eine Messung, die es nicht gab, ist nicht dasselbe
 * wie eine Messung mit dem Wert null.
 */
final class Chart
{
    private const BREITE = 1000;

    /**
     * Eine oder mehrere Linien über derselben Zeitachse.
     *
     * @param list<array{label: string, color: string, values: list<?float>, fill?: bool}> $reihen
     * @param list<string> $beschriftungen Zeitpunkte, gleich viele wie Werte
     * @param array<string, mixed> $optionen height, format (bytes|percent|number|rate), max, min
     */
    public static function lines(array $reihen, array $beschriftungen, array $optionen = []): string
    {
        $hoehe = (int) ($optionen['height'] ?? 220);
        $format = (string) ($optionen['format'] ?? 'number');
        $padLinks = 64;
        $padRechts = 12;
        $padOben = 12;
        $padUnten = 26;

        $anzahl = 0;
        foreach ($reihen as $reihe) {
            $anzahl = max($anzahl, count($reihe['values']));
        }

        if ($anzahl === 0) {
            return self::leer($hoehe);
        }

        [$min, $max] = self::spanne($reihen, $optionen);

        $zeichenBreite = self::BREITE - $padLinks - $padRechts;
        $zeichenHoehe = $hoehe - $padOben - $padUnten;

        $x = static function (int $i) use ($anzahl, $padLinks, $zeichenBreite): float {
            return $anzahl <= 1
                ? $padLinks + $zeichenBreite / 2
                : $padLinks + $i / ($anzahl - 1) * $zeichenBreite;
        };

        $y = static function (float $wert) use ($min, $max, $padOben, $zeichenHoehe): float {
            $spanne = $max - $min;
            $anteil = $spanne <= 0 ? 0.5 : ($wert - $min) / $spanne;

            return $padOben + (1 - $anteil) * $zeichenHoehe;
        };

        $svg = '<svg class="sv-chart" viewBox="0 0 ' . self::BREITE . ' ' . $hoehe . '" '
            . 'role="img" aria-label="' . e(implode(', ', array_column($reihen, 'label'))) . '">';

        // Gitter und Achsenbeschriftung
        for ($i = 0; $i <= 4; $i++) {
            $wert = $max - ($max - $min) * $i / 4;
            $linie = $padOben + $zeichenHoehe * $i / 4;

            $svg .= sprintf(
                '<line class="sv-chart-grid" x1="%0.1f" y1="%0.1f" x2="%0.1f" y2="%0.1f" />',
                $padLinks,
                $linie,
                self::BREITE - $padRechts,
                $linie
            );

            $svg .= sprintf(
                '<text class="sv-chart-axis" x="%0.1f" y="%0.1f" text-anchor="end">%s</text>',
                $padLinks - 8,
                $linie + 4,
                e(self::formatWert($wert, $format))
            );
        }

        foreach ($reihen as $reihe) {
            $farbe = (string) $reihe['color'];
            $fuellen = (bool) ($reihe['fill'] ?? false);

            foreach (self::segmente($reihe['values']) as $segment) {
                $punkte = [];

                foreach ($segment as $i => $wert) {
                    $punkte[] = sprintf('%0.1f,%0.1f', $x($i), $y((float) $wert));
                }

                if ($punkte === []) {
                    continue;
                }

                if ($fuellen && count($punkte) > 1) {
                    $ersterX = $x((int) array_key_first($segment));
                    $letzterX = $x((int) array_key_last($segment));
                    $boden = $padOben + $zeichenHoehe;

                    $svg .= sprintf(
                        '<polygon fill="%s" opacity="0.12" points="%0.1f,%0.1f %s %0.1f,%0.1f" />',
                        e($farbe),
                        $ersterX,
                        $boden,
                        implode(' ', $punkte),
                        $letzterX,
                        $boden
                    );
                }

                if (count($punkte) === 1) {
                    [$px, $py] = explode(',', $punkte[0]);
                    $svg .= sprintf('<circle cx="%s" cy="%s" r="2.5" fill="%s" />', $px, $py, e($farbe));

                    continue;
                }

                $svg .= sprintf(
                    '<polyline class="sv-chart-line" fill="none" stroke="%s" points="%s" />',
                    e($farbe),
                    implode(' ', $punkte)
                );
            }
        }

        // Zeitachse: Anfang, Mitte, Ende — mehr wird auf schmalen Geräten Brei
        foreach (self::achsenPunkte($beschriftungen, $anzahl) as $i => $text) {
            $anker = $i === 0 ? 'start' : ($i >= $anzahl - 1 ? 'end' : 'middle');

            $svg .= sprintf(
                '<text class="sv-chart-axis" x="%0.1f" y="%d" text-anchor="%s">%s</text>',
                $x($i),
                $hoehe - 8,
                $anker,
                e($text)
            );
        }

        return $svg . '</svg>';
    }

    /**
     * Balken, etwa Traffic je Tag.
     *
     * @param list<array{label: string, value: float, title?: string}> $werte
     * @param array<string, mixed> $optionen height, format, color
     */
    public static function bars(array $werte, array $optionen = []): string
    {
        $hoehe = (int) ($optionen['height'] ?? 160);
        $format = (string) ($optionen['format'] ?? 'bytes');
        $farbe = (string) ($optionen['color'] ?? 'var(--bs-primary)');
        $padLinks = 64;
        $padRechts = 12;
        $padOben = 12;
        $padUnten = 26;

        if ($werte === []) {
            return self::leer($hoehe);
        }

        $max = 0.0;
        foreach ($werte as $eintrag) {
            $max = max($max, (float) $eintrag['value']);
        }

        if ($max <= 0) {
            $max = 1.0;
        }

        $zeichenBreite = self::BREITE - $padLinks - $padRechts;
        $zeichenHoehe = $hoehe - $padOben - $padUnten;
        $schritt = $zeichenBreite / count($werte);
        // Bei wenigen Tagen würde ein Balken sonst zum Block über die halbe Breite
        $balken = max(1.0, min($schritt * 0.7, 48.0));

        $svg = '<svg class="sv-chart" viewBox="0 0 ' . self::BREITE . ' ' . $hoehe . '" '
            . 'role="img" aria-label="' . e((string) ($optionen['label'] ?? implode(', ', array_column($werte, 'label')))) . '">';

        for ($i = 0; $i <= 2; $i++) {
            $wert = $max - $max * $i / 2;
            $linie = $padOben + $zeichenHoehe * $i / 2;

            $svg .= sprintf(
                '<line class="sv-chart-grid" x1="%0.1f" y1="%0.1f" x2="%0.1f" y2="%0.1f" />',
                $padLinks,
                $linie,
                self::BREITE - $padRechts,
                $linie
            );

            $svg .= sprintf(
                '<text class="sv-chart-axis" x="%0.1f" y="%0.1f" text-anchor="end">%s</text>',
                $padLinks - 8,
                $linie + 4,
                e(self::formatWert($wert, $format))
            );
        }

        foreach (array_values($werte) as $i => $eintrag) {
            $wert = (float) $eintrag['value'];
            $h = $max <= 0 ? 0 : $wert / $max * $zeichenHoehe;
            $x = $padLinks + $i * $schritt + ($schritt - $balken) / 2;

            $svg .= sprintf(
                '<rect x="%0.1f" y="%0.1f" width="%0.1f" height="%0.1f" rx="1.5" fill="%s" opacity="%s">'
                . '<title>%s</title></rect>',
                $x,
                $padOben + $zeichenHoehe - $h,
                $balken,
                max(0.0, $h),
                e($farbe),
                $wert > 0 ? '0.85' : '0.25',
                e((string) ($eintrag['title'] ?? ($eintrag['label'] . ': ' . self::formatWert($wert, $format))))
            );
        }

        $erster = $werte[array_key_first($werte)];
        $letzter = $werte[array_key_last($werte)];

        $svg .= sprintf(
            '<text class="sv-chart-axis" x="%0.1f" y="%d" text-anchor="start">%s</text>',
            $padLinks,
            $hoehe - 8,
            e((string) $erster['label'])
        );
        $svg .= sprintf(
            '<text class="sv-chart-axis" x="%0.1f" y="%d" text-anchor="end">%s</text>',
            self::BREITE - $padRechts,
            $hoehe - 8,
            e((string) $letzter['label'])
        );

        return $svg . '</svg>';
    }

    /** Eine kleine Linie ohne Achsen, für die Kacheln oben auf der Seite. */
    public static function spark(array $werte, string $farbe, int $hoehe = 40): string
    {
        $werte = array_values($werte);
        $zahlen = array_values(array_filter($werte, static fn ($w): bool => $w !== null));

        if (count($zahlen) < 2) {
            return '';
        }

        $max = max($zahlen);
        $min = min($zahlen);
        $spanne = $max - $min;
        $anzahl = count($werte);
        $punkte = [];

        foreach ($werte as $i => $wert) {
            if ($wert === null) {
                continue;
            }

            $anteil = $spanne <= 0 ? 0.5 : ((float) $wert - $min) / $spanne;
            $punkte[] = sprintf(
                '%0.1f,%0.1f',
                $anzahl <= 1 ? 0 : $i / ($anzahl - 1) * 200,
                2 + (1 - $anteil) * ($hoehe - 4)
            );
        }

        return '<svg class="sv-spark" viewBox="0 0 200 ' . $hoehe . '" preserveAspectRatio="none" '
            . 'aria-hidden="true"><polyline fill="none" stroke="' . e($farbe) . '" points="'
            . implode(' ', $punkte) . '" /></svg>';
    }

    /**
     * Schmale Säulen über die ganze Breite, ohne Schrift im Bild: Die Beschriftung setzt die Seite als Text daneben,
     * sonst schrumpft sie auf dem Handy mit. Der zweite Wert liegt als Anteil unten in der Säule.
     *
     * @param list<array{value: float, part?: float, title: string, color?: string}> $werte
     */
    public static function columns(array $werte, int $hoehe = 120, string $farbe = 'var(--sv-brand)', string $teilFarbe = '#e03131'): string
    {
        $max = max(1.0, ...array_map(static fn (array $w): float => (float) $w['value'], $werte ?: [['value' => 0]]));
        $svg = '<svg class="sv-columns" style="height:' . $hoehe . 'px" viewBox="0 0 ' . (count($werte) * 10) . ' 100" preserveAspectRatio="none" aria-hidden="true">';
        foreach (array_values($werte) as $i => $w) {
            $h = (float) $w['value'] <= 0 ? 1.5 : max(3.0, (float) $w['value'] / $max * 100);
            $teil = min($h, max(0.0, (float) ($w['part'] ?? 0)) / $max * 100);
            // Die unsichtbare Fläche macht auch einen niedrigen Tag mit der Maus treffbar
            $svg .= sprintf('<g><title>%s</title><rect x="%d" y="0" width="10" height="100" fill="transparent" />'
                . '<rect x="%0.1f" y="%0.2f" width="7" height="%0.2f" fill="%s" opacity="%s" />',
                e($w['title']), $i * 10, $i * 10 + 1.5, 100 - $h, $h, e($w['color'] ?? $farbe), (float) $w['value'] > 0 ? '.85' : '.2');
            if ($teil > 0) {
                $svg .= sprintf('<rect x="%0.1f" y="%0.2f" width="7" height="%0.2f" fill="%s" />', $i * 10 + 1.5, 100 - $teil, $teil, e($teilFarbe));
            }
            $svg .= '</g>';
        }

        return $svg . '</svg>';
    }

    /**
     * Ring aus Anteilen, mit Text in der Mitte. Mit $ganz bleibt der Rest des Rings leer (Belegung gegen eine Grenze).
     *
     * @param list<array{value: float, color: string, title: string}> $teile
     */
    public static function ring(array $teile, string $mitte, ?float $ganz = null): string
    {
        $summe = array_sum(array_map(static fn (array $t): float => max(0.0, (float) $t['value']), $teile));
        $ganz = max($ganz ?? $summe, $summe);
        $svg = '<svg class="sv-ring" viewBox="0 0 100 100" aria-hidden="true"><circle class="sv-ring-track" cx="50" cy="50" r="42" />';
        $start = 0.0;
        foreach ($teile as $t) {
            $anteil = $ganz > 0 ? max(0.0, (float) $t['value']) / $ganz * 100 : 0.0;
            if ($anteil <= 0) {
                continue;
            }
            $svg .= sprintf('<circle cx="50" cy="50" r="42" pathLength="100" stroke="%s" stroke-dasharray="%0.2f 100" stroke-dashoffset="%0.2f"'
                . ' transform="rotate(-90 50 50)"><title>%s</title></circle>', e($t['color']), $anteil, -$start, e($t['title']));
            $start += $anteil;
        }

        return $svg . '<text x="50" y="50" text-anchor="middle" dominant-baseline="central">' . e($mitte) . '</text></svg>';
    }

    // --- Innereien ---------------------------------------------------------

    /**
     * Zusammenhängende Stücke einer Reihe. Jede Lücke beginnt ein neues Stück,
     * die Schlüssel bleiben die ursprünglichen Positionen.
     *
     * @param list<?float> $werte
     * @return list<array<int, float>>
     */
    private static function segmente(array $werte): array
    {
        $stuecke = [];
        $aktuell = [];

        foreach ($werte as $i => $wert) {
            if ($wert === null) {
                if ($aktuell !== []) {
                    $stuecke[] = $aktuell;
                    $aktuell = [];
                }

                continue;
            }

            $aktuell[$i] = (float) $wert;
        }

        if ($aktuell !== []) {
            $stuecke[] = $aktuell;
        }

        return $stuecke;
    }

    /**
     * @param list<array{values: list<?float>}> $reihen
     * @return array{float, float}
     */
    private static function spanne(array $reihen, array $optionen): array
    {
        $alle = [];

        foreach ($reihen as $reihe) {
            foreach ($reihe['values'] as $wert) {
                if ($wert !== null) {
                    $alle[] = (float) $wert;
                }
            }
        }

        $min = (float) ($optionen['min'] ?? 0);
        $max = $optionen['max'] ?? null;

        if ($max === null) {
            $max = $alle === [] ? 1.0 : max($alle);

            // Etwas Luft nach oben, damit die Spitze nicht am Rand klebt
            $max = $max <= 0 ? 1.0 : $max * 1.15;
        }

        if ($alle !== [] && min($alle) < $min) {
            $min = min($alle);
        }

        return [$min, (float) $max];
    }

    /** @return array<int, string> */
    private static function achsenPunkte(array $beschriftungen, int $anzahl): array
    {
        if ($beschriftungen === []) {
            return [];
        }

        $beschriftungen = array_values($beschriftungen);
        $letzter = min($anzahl, count($beschriftungen)) - 1;

        if ($letzter < 1) {
            return [0 => (string) $beschriftungen[0]];
        }

        $mitte = intdiv($letzter, 2);

        return [
            0 => (string) $beschriftungen[0],
            $mitte => (string) $beschriftungen[$mitte],
            $letzter => (string) $beschriftungen[$letzter],
        ];
    }

    private static function formatWert(float $wert, string $format): string
    {
        return match ($format) {
            'bytes' => bytes_text((int) round($wert), 0),
            'rate' => bytes_text((int) round($wert), 0) . '/s',
            'percent' => round($wert) . ' %',
            default => self::zahl($wert),
        };
    }

    /** Genauigkeit nach Größe: an einer Achse mit kleinen Werten hilft eine Stelle mehr. */
    private static function zahl(float $wert): string
    {
        $betrag = abs($wert);

        if ($betrag >= 100) {
            return (string) round($wert);
        }

        return number_format($wert, $betrag >= 10 ? 1 : 2, ',', '.');
    }

    private static function leer(int $hoehe): string
    {
        return '<svg class="sv-chart" viewBox="0 0 ' . self::BREITE . ' ' . $hoehe . '" '
            . 'aria-hidden="true"></svg>';
    }
}
