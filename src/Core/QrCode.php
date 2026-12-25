<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use InvalidArgumentException;

/**
 * QR-Code als SVG (ISO/IEC 18004): Bytes, Fehlerkorrektur L, Version 1 bis 20, feste Maske 0.
 * Selbst gerechnet, weil darin Zugangsdaten stehen: Sie sollen an keinen fremden Dienst.
 */
final class QrCode
{
    /** Fehlerkorrektur L: Prüfbytes je Block und Zahl der Blöcke, je Version */
    private const EC = [7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28];
    private const BLOCKS = [1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8];

    /** @var array<int, array<int, bool>> */
    private array $felder = [];
    /** @var array<int, array<int, bool>> */
    private array $fest = [];

    public static function svg(string $text, string $beschriftung): string
    {
        $felder = self::matrix($text);
        $pfad = '';
        foreach ($felder as $y => $zeile) {
            foreach ($zeile as $x => $dunkel) {
                $pfad .= $dunkel ? 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z' : '';
            }
        }
        $breite = count($felder) + 8;

        // Immer schwarz auf weiß: Umgedreht lesen ihn viele Kameras nicht
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $breite . ' ' . $breite . '" shape-rendering="crispEdges" role="img" aria-label="'
            . htmlspecialchars($beschriftung, ENT_QUOTES) . '"><path fill="#fff" d="M0 0h' . $breite . 'v' . $breite . 'H0z"/><path fill="#000" d="' . $pfad . '"/></svg>';
    }

    /** @return list<list<bool>> Zeilen; true ist dunkel */
    public static function matrix(string $text): array
    {
        for ($version = 1; $version <= 20; $version++) {
            $platz = intdiv(self::rawBits($version), 8) - self::EC[$version - 1] * self::BLOCKS[$version - 1];
            if (strlen($text) * 8 + 4 + ($version < 10 ? 8 : 16) <= $platz * 8) {
                return (new self())->build($version, self::codewords($text, $version, $platz));
            }
        }
        throw new InvalidArgumentException('Text zu lang für einen QR-Code.');
    }

    private static function rawBits(int $v): int
    {
        $bits = (16 * $v + 128) * $v + 64;
        if ($v >= 2) {
            $n = intdiv($v, 7) + 2;
            $bits -= (25 * $n - 10) * $n - 55;
            $bits -= $v >= 7 ? 36 : 0;
        }

        return $bits;
    }

    /** @return list<int> Daten und Prüfbytes, verschränkt */
    private static function codewords(string $text, int $version, int $platz): array
    {
        $bits = '0100' . str_pad(decbin(strlen($text)), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach (str_split($text) as $zeichen) {
            $bits .= str_pad(decbin(ord($zeichen)), 8, '0', STR_PAD_LEFT);
        }
        $bits .= str_repeat('0', min(4, $platz * 8 - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $daten = array_map(bindec(...), str_split($bits, 8));
        for ($i = 0; count($daten) < $platz; $i++) {
            $daten[] = $i % 2 === 0 ? 0xEC : 0x11;
        }

        $zahl = self::BLOCKS[$version - 1];
        $kurz = intdiv($platz, $zahl);
        $lange = $platz % $zahl;
        $teiler = self::divisor(self::EC[$version - 1]);
        $bloecke = $pruef = [];
        for ($i = 0, $ab = 0; $i < $zahl; $i++) {
            $laenge = $kurz + ($i >= $zahl - $lange ? 1 : 0);
            $bloecke[] = array_slice($daten, $ab, $laenge);
            $pruef[] = self::remainder($bloecke[$i], $teiler);
            $ab += $laenge;
        }
        $alle = [];
        foreach ([$bloecke, $pruef] as $gruppe) {
            for ($i = 0; $i < max(array_map(count(...), $gruppe)); $i++) {
                foreach ($gruppe as $block) {
                    if (isset($block[$i])) {
                        $alle[] = $block[$i];
                    }
                }
            }
        }

        return $alle;
    }

    /** Produkt im Körper GF(2^8) mit 0x11D */
    private static function times(int $a, int $b): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($b >> $i) & 1) * $a;
        }

        return $z;
    }

    /** @return list<int> */
    private static function divisor(int $grad): array
    {
        $ergebnis = array_fill(0, $grad, 0);
        $ergebnis[$grad - 1] = 1;
        for ($i = 0, $wurzel = 1; $i < $grad; $i++, $wurzel = self::times($wurzel, 2)) {
            for ($j = 0; $j < $grad; $j++) {
                $ergebnis[$j] = self::times($ergebnis[$j], $wurzel) ^ ($ergebnis[$j + 1] ?? 0);
            }
        }

        return $ergebnis;
    }

    /** @param list<int> $daten @param list<int> $teiler @return list<int> */
    private static function remainder(array $daten, array $teiler): array
    {
        $rest = array_fill(0, count($teiler), 0);
        foreach ($daten as $byte) {
            $faktor = $byte ^ array_shift($rest);
            $rest[] = 0;
            foreach ($teiler as $i => $wert) {
                $rest[$i] ^= self::times($wert, $faktor);
            }
        }

        return $rest;
    }

    private function set(int $x, int $y, bool $dunkel): void
    {
        $this->felder[$y][$x] = $dunkel;
        $this->fest[$y][$x] = true;
    }

    /** @param list<int> $worte @return list<list<bool>> */
    private function build(int $version, array $worte): array
    {
        $breite = $version * 4 + 17;
        $this->felder = $this->fest = array_fill(0, $breite, array_fill(0, $breite, false));
        for ($i = 0; $i < $breite; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$breite - 4, 3], [3, $breite - 4]] as [$mx, $my]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $abstand = max(abs($dx), abs($dy));
                    if (isset($this->felder[$my + $dy][$mx + $dx])) {
                        $this->set($mx + $dx, $my + $dy, $abstand !== 2 && $abstand !== 4);
                    }
                }
            }
        }
        $lagen = self::alignment($version, $breite);
        $letzte = count($lagen) - 1;
        foreach ($lagen as $i => $x) {
            foreach ($lagen as $j => $y) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $letzte) || ($i === $letzte && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($x + $dx, $y + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->format($breite);
        if ($version >= 7) {
            $rest = $version;
            for ($i = 0; $i < 12; $i++) {
                $rest = ($rest << 1) ^ (($rest >> 11) * 0x1F25);
            }
            $bits = $version << 12 | $rest;
            for ($i = 0; $i < 18; $i++) {
                $a = $breite - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($a, $b, (($bits >> $i) & 1) === 1);
                $this->set($b, $a, (($bits >> $i) & 1) === 1);
            }
        }

        $i = 0;
        for ($rechts = $breite - 1; $rechts >= 1; $rechts -= 2) {
            if ($rechts === 6) {
                $rechts = 5;
            }
            for ($v = 0; $v < $breite; $v++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $rechts - $j;
                    $y = (($rechts + 1) & 2) === 0 ? $breite - 1 - $v : $v;
                    if (!$this->fest[$y][$x]) {
                        $bit = $i < count($worte) * 8 && (($worte[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $this->felder[$y][$x] = $bit !== (($x + $y) % 2 === 0);
                        $i++;
                    }
                }
            }
        }

        return $this->felder;
    }

    /** @return list<int> */
    private static function alignment(int $version, int $breite): array
    {
        if ($version === 1) {
            return [];
        }
        $zahl = intdiv($version, 7) + 2;
        $schritt = intdiv($version * 8 + $zahl * 3 + 5, $zahl * 4 - 4) * 2;
        $lagen = [];
        for ($i = 0, $lage = $breite - 7; $i < $zahl - 1; $i++, $lage -= $schritt) {
            array_unshift($lagen, $lage);
        }

        return [6, ...$lagen];
    }

    /** Fehlerkorrektur L (01) und Maske 0, an beiden Stellen */
    private function format(int $breite): void
    {
        $rest = 0b01000;
        for ($i = 0; $i < 10; $i++) {
            $rest = ($rest << 1) ^ (($rest >> 9) * 0x537);
        }
        $bits = (0b01000 << 10 | $rest) ^ 0x5412;
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $bit($i));
        }
        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set($breite - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $breite - 15 + $i, $bit($i));
        }
        $this->set(8, $breite - 8, true);
    }
}
