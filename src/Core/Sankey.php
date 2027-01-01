<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Flussbild: links das Ganze, in der Mitte die Bereiche, rechts die größten Verbraucher.
 *
 * Nur die Bänder sind SVG und dehnen sich mit der Breite. Namen und Zahlen sind gewöhnlicher Text darüber, sonst
 * schrumpften sie auf dem Handy mit. Ohne JavaScript; Farben über CSS-Klassen (app.css, sv-flow-*).
 */
final class Sankey
{
    private const GAP = 8;

    /**
     * Lage aller Teile in Pixeln von oben. Rein, getestet.
     *
     * @param list<array{key: string, value: float, items: list<array{name: string, url: string, value: float}>}> $groups
     * @param int $slot Mindesthöhe je Eintrag, damit die Schrift nicht übereinander liegt
     * @return array{height: float, root: array{y: float, h: float}, groups: list<array<string, mixed>>}
     */
    public static function layout(array $groups, float $total, int $flow = 300, int $slot = 24, bool $items = true): array
    {
        $scale = $total > 0 ? $flow / $total : 0.0;
        $right = 0.0;
        $middle = 0.0;
        foreach ($groups as &$group) {
            $group['h'] = $group['value'] * $scale;
            $group['rows'] = [];
            $start = $right;
            foreach ($items ? $group['items'] : [] as $item) {
                $item['h'] = $item['value'] * $scale;
                $room = max($item['h'], (float) $slot);
                $item['y'] = $right + ($room - $item['h']) / 2;
                $right += $room + self::GAP;
                $group['rows'][] = $item;
            }
            $room = max($group['h'], (float) $slot);
            // Ein Bereich steht auf Höhe seiner Verbraucher, aber nie über dem Bereich davor
            $middle = max($middle, $start + max(0.0, ($right - $start - self::GAP - $room) / 2));
            $group['y'] = $middle + ($room - $group['h']) / 2;
            $middle += $room + self::GAP;
            $right = $items ? max($right, $group['rows'] === [] ? $middle : $right) : 0.0;
        }
        unset($group);
        $height = max($right, $middle, $flow + self::GAP) - self::GAP;

        return ['height' => $height, 'root' => ['y' => ($height - $flow) / 2, 'h' => (float) $flow], 'groups' => $groups];
    }

    /**
     * @param list<array<string, mixed>> $groups
     * @param callable(float): string $format
     */
    public static function render(array $groups, float $total, callable $format, bool $items = true): string
    {
        $l = self::layout($groups, $total, $items ? 300 : 240, $items ? 24 : 40, $items);
        $share = static fn (float $v): string => $total > 0 ? number_format($v / $total * 100, 1, ',', '') . ' %' : '';
        // Spalten in Prozent der Breite
        $mid = $items ? 27 : 34;
        $end = 68;
        $bands = '';
        $labels = sprintf('<span class="sv-flow-node" style="left:0;top:%0.1fpx;height:%0.1fpx"></span>', $l['root']['y'], $l['root']['h']);
        $from = $l['root']['y'];
        foreach ($l['groups'] as $g) {
            $class = 'sv-flow-' . $g['key'];
            $name = t('flow.group_' . $g['key']);
            $bands .= '<g class="' . $class . '">' . self::band(0, $from, $mid * 10, $g['y'], $g['h'], $name . ': ' . $format($g['value']) . ' · ' . $share($g['value']));
            $from += $g['h'];
            $labels .= sprintf('<span class="sv-flow-node %s" style="left:%d%%;top:%0.1fpx;height:%0.1fpx"></span>', $class, $mid, $g['y'], max(2.0, $g['h']))
                . sprintf('<span class="sv-flow-label" style="left:%d%%;top:%0.1fpx;max-width:%d%%"><strong>%s</strong> <span>%s</span></span>', $mid,
                    $g['y'] + $g['h'] / 2, $items ? $end - $mid - 2 : 100 - $mid, e($name), e($format($g['value'])));
            $out = $g['y'];
            foreach ($g['rows'] as $row) {
                $bands .= self::band($mid * 10, $out, $end * 10, $row['y'], $row['h'], $row['name'] . ': ' . $format($row['value']) . ' · ' . $share($row['value']));
                $out += $row['h'];
                $text = '<strong>' . e($row['name']) . '</strong> <span>' . e($format($row['value'])) . '</span>';
                $labels .= sprintf('<span class="sv-flow-node %s" style="left:%d%%;top:%0.1fpx;height:%0.1fpx"></span>', $class, $end, $row['y'], max(2.0, $row['h']))
                    . sprintf('<%1$s class="sv-flow-label" style="left:%2$d%%;top:%3$0.1fpx;max-width:%4$d%%"%5$s>%6$s</%1$s>', $row['url'] !== '' ? 'a' : 'span', $end,
                        $row['y'] + $row['h'] / 2, 100 - $end, $row['url'] !== '' ? ' href="' . e($row['url']) . '"' : '', $text);
            }
            $bands .= '</g>';
        }

        return sprintf('<div class="sv-flow" style="height:%0.1fpx"><svg viewBox="0 0 1000 %0.1f" preserveAspectRatio="none" aria-hidden="true">%s</svg>%s</div>',
            $l['height'], $l['height'], $bands, $labels);
    }

    private static function band(float $x1, float $y1, float $x2, float $y2, float $h, string $title): string
    {
        $h = max($h, 1.0);
        $c = ($x1 + $x2) / 2;

        return sprintf('<path d="M%1$0.1f %2$0.1fC%3$0.1f %2$0.1f %3$0.1f %5$0.1f %4$0.1f %5$0.1fV%7$0.1fC%3$0.1f %7$0.1f %3$0.1f %6$0.1f %1$0.1f %6$0.1fZ"><title>%8$s</title></path>',
            $x1, $y1, $c, $x2, $y2, $y1 + $h, $y2 + $h, e($title));
    }
}
