<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Rechnen mit Geld.
 *
 * Alles in **ganzen Cent**, alles in `int`. Fließkomma kommt hier nicht vor:
 * 0,1 + 0,2 ist in Fließkomma nicht 0,3, und bei Beträgen fällt das
 * irgendwann jemandem auf die Füße — meistens dem Kunden, der einen Cent
 * zu viel bezahlt hat, und dann dem Steuerberater.
 *
 * Steuersätze stehen in **Hundertstel Prozent**: 1900 ist 19,00 %. Damit
 * sind 8,10 % oder 2,50 % abbildbar, ohne dafür Fließkomma zu brauchen.
 */
final class Money
{
    /** 19,00 % — der deutsche Regelsatz, als Vorgabe. */
    public const DEFAULT_VAT = 1900;

    /** Mehr ist kein Steuersatz mehr, sondern ein Tippfehler. */
    public const MAX_VAT = 10000;

    /** Eine Milliarde Cent. Darüber ist etwas anderes falsch. */
    public const MAX_CENTS = 100000000000;

    /**
     * Die Steuer auf einen Nettobetrag.
     *
     * Kaufmännisch gerundet, und zwar **auf den Gesamtbetrag einer Position**,
     * nicht je Stück. Wer je Stück rundet und dann summiert, kommt bei
     * zwölf Posten auf einen anderen Betrag als der Prüfer.
     */
    public static function vat(int $nettoCent, int $satz): int
    {
        if ($nettoCent === 0 || $satz <= 0) {
            return 0;
        }

        $satz = self::clampVat($satz);

        // intdiv auf (netto * satz + halber Teiler) rundet kaufmännisch,
        // ohne je eine Fließkommazahl anzufassen. Negative Beträge (Storno)
        // runden symmetrisch, darum das Vorzeichen getrennt.
        $teiler = 100 * 100;
        $zaehler = abs($nettoCent) * $satz;
        $betrag = intdiv($zaehler + intdiv($teiler, 2), $teiler);

        return $nettoCent < 0 ? -$betrag : $betrag;
    }

    public static function gross(int $nettoCent, int $satz): int
    {
        return $nettoCent + self::vat($nettoCent, $satz);
    }

    public static function clampVat(int $satz): int
    {
        return max(0, min(self::MAX_VAT, $satz));
    }

    public static function clampCents(int $cent): int
    {
        return max(-self::MAX_CENTS, min(self::MAX_CENTS, $cent));
    }

    /**
     * Eine Eingabe aus einem Formular in Cent.
     *
     * Nimmt „12,90", „12.90", „12" und „1 299,00". Was nicht nach einem
     * Betrag aussieht, wird zu 0 — nicht zu einer Ausnahme: ein leeres Feld
     * ist kein Fehler, sondern ein Paket ohne Preis.
     */
    public static function parse(string $eingabe): int
    {
        $text = str_replace([' ', "\u{00A0}", "'"], '', trim($eingabe));
        if ($text === '') {
            return 0;
        }

        // Bei „1.299,00" ist der Punkt Tausendertrennung, bei „1,299.00" das
        // Komma. Entscheidend ist, welches Zeichen zuletzt kommt.
        $letztesKomma = strrpos($text, ',');
        $letzterPunkt = strrpos($text, '.');

        if ($letztesKomma !== false && ($letzterPunkt === false || $letztesKomma > $letzterPunkt)) {
            $text = str_replace('.', '', $text);
            $text = str_replace(',', '.', $text);
        } else {
            $text = str_replace(',', '', $text);
        }

        if (preg_match('/^-?\d+(\.\d*)?$/D', $text) !== 1) {
            return 0;
        }

        $negativ = $text[0] === '-';
        $text = ltrim($text, '-');
        [$ganz, $bruch] = array_pad(explode('.', $text, 2), 2, '');
        $bruch = substr(str_pad($bruch, 2, '0'), 0, 2);

        $cent = (int) $ganz * 100 + (int) $bruch;

        return self::clampCents($negativ ? -$cent : $cent);
    }

    /**
     * Ein Betrag zum Anzeigen, in der Sprache des Panels.
     *
     * Ohne intl-Erweiterung, die nicht überall installiert ist: das Format
     * kommt aus den Übersetzungen, damit „1.234,56 €" und "€1,234.56" beide
     * möglich sind.
     */
    public static function format(int $cent, string $waehrung = 'EUR'): string
    {
        $negativ = $cent < 0;
        $cent = abs($cent);
        $ganz = intdiv($cent, 100);
        $bruch = $cent % 100;

        $tausender = t('money.thousands_separator');
        $dezimal = t('money.decimal_separator');
        $zahl = number_format($ganz, 0, '.', $tausender) . $dezimal . str_pad((string) $bruch, 2, '0', STR_PAD_LEFT);

        return ($negativ ? '-' : '') . t('money.format', [
            'amount' => $zahl,
            'currency' => self::symbol($waehrung),
        ]);
    }

    /** Die drei Währungen, die eine eigene Schreibweise verdienen. */
    public static function symbol(string $waehrung): string
    {
        return match (strtoupper($waehrung)) {
            'EUR' => '€',
            'USD' => '$',
            'GBP' => '£',
            default => strtoupper($waehrung),
        };
    }

    /** Nur Währungen, die wie ein ISO-Code aussehen. */
    public static function currency(string $waehrung): string
    {
        $code = strtoupper(trim($waehrung));

        return preg_match('/^[A-Z]{3}$/D', $code) === 1 ? $code : 'EUR';
    }

    /** Ein Steuersatz zum Anzeigen: 1900 wird zu „19 %", 810 zu „8,1 %". */
    public static function vatText(int $satz): string
    {
        $satz = self::clampVat($satz);
        $ganz = intdiv($satz, 100);
        $bruch = $satz % 100;

        if ($bruch === 0) {
            return $ganz . ' %';
        }

        $text = rtrim(str_pad((string) $bruch, 2, '0', STR_PAD_LEFT), '0');

        return $ganz . t('money.decimal_separator') . $text . ' %';
    }
}
