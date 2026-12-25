<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Ein Zeitplan in der Schreibweise von cron, mit fünf Feldern:
 *
 *     Minute  Stunde  Tag des Monats  Monat  Wochentag
 *     0-59    0-23    1-31            1-12   0-6 (0 und 7 sind Sonntag)
 *
 * Erlaubt sind je Feld: *, eine Zahl, eine Liste (1,15), ein Bereich (1-5),
 * ein Schritt (*\/10, 1-20/5) und die Namen der Monate und Wochentage (jan, mon).
 * Dazu die gebräuchlichen Abkürzungen @hourly, @daily, @weekly, @monthly, @yearly.
 *
 * Die Eigenheit von cron bei Tag und Wochentag ist übernommen: sind **beide**
 * eingeschränkt, läuft die Aufgabe, wenn **eines von beiden** passt. "1 des
 * Monats und montags" heißt also: am Ersten und zusätzlich an jedem Montag.
 */
final class CronExpression
{
    private const ABKUERZUNGEN = [
        '@yearly' => '0 0 1 1 *',
        '@annually' => '0 0 1 1 *',
        '@monthly' => '0 0 1 * *',
        '@weekly' => '0 0 * * 0',
        '@daily' => '0 0 * * *',
        '@midnight' => '0 0 * * *',
        '@hourly' => '0 * * * *',
    ];

    private const MONATE = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
    ];

    private const WOCHENTAGE = [
        'sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6,
    ];

    /** @var list<int> */
    private array $minutes;
    /** @var list<int> */
    private array $hours;
    /** @var list<int> */
    private array $daysOfMonth;
    /** @var list<int> */
    private array $months;
    /** @var list<int> */
    private array $daysOfWeek;

    private bool $domRestricted;
    private bool $dowRestricted;

    private function __construct(string $expression)
    {
        $expression = strtolower(trim($expression));
        $expression = self::ABKUERZUNGEN[$expression] ?? $expression;

        $fields = preg_split('/\s+/', $expression) ?: [];
        if (count($fields) !== 5) {
            throw new InvalidArgumentException(t('msg.ein_zeitplan_braucht_genau_fuenf_felder'));
        }

        $this->minutes = self::field($fields[0], 0, 59, [], 'Minute');
        $this->hours = self::field($fields[1], 0, 23, [], 'Stunde');
        $this->daysOfMonth = self::field($fields[2], 1, 31, [], 'Tag');
        $this->months = self::field($fields[3], 1, 12, self::MONATE, 'Monat');
        $this->daysOfWeek = self::field(
            // 7 ist ebenfalls Sonntag
            (string) preg_replace('/\b7\b/', '0', $fields[4]),
            0,
            6,
            self::WOCHENTAGE,
            'Wochentag'
        );

        $this->domRestricted = trim($fields[2]) !== '*';
        $this->dowRestricted = trim($fields[4]) !== '*';
    }

    public static function parse(string $expression): self
    {
        return new self($expression);
    }

    public static function isValid(string $expression): bool
    {
        if ($expression === '' || strlen($expression) > 120) {
            return false;
        }

        try {
            new self($expression);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** Warum ein Zeitplan nicht passt. Leer heißt: er passt. */
    public static function problem(string $expression): string
    {
        if (strlen($expression) > 120) {
            return t('msg.der_zeitplan_ist_zu_lang');
        }

        try {
            new self($expression);

            return '';
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }
    }

    /**
     * Ein einzelnes Feld in die Liste der erlaubten Werte auflösen.
     *
     * @param array<string, int> $names
     * @return list<int>
     */
    private static function field(string $field, int $min, int $max, array $names, string $label): array
    {
        $field = trim($field);
        if ($field === '') {
            throw new InvalidArgumentException(t('msg.das_feld_ist_leer', ['v1' => $label]));
        }

        $allowed = [];

        foreach (explode(',', $field) as $part) {
            $part = trim($part);
            if ($part === '') {
                throw new InvalidArgumentException(t('msg.das_feld_hat_einen_leeren_eintrag', ['v1' => $label]));
            }

            $step = 1;
            if (str_contains($part, '/')) {
                [$part, $stepText] = explode('/', $part, 2);
                $part = trim($part);

                if (preg_match('/^\d{1,3}$/', trim($stepText)) !== 1) {
                    throw new InvalidArgumentException(t('msg.ungueltige_schrittweite_im_feld', ['v1' => $label]));
                }

                $step = (int) $stepText;
                if ($step < 1) {
                    throw new InvalidArgumentException(t('msg.die_schrittweite_im_feld_muss_groesser_als', ['v1' => $label]));
                }
            }

            if ($part === '*') {
                $from = $min;
                $to = $max;
            } elseif (str_contains($part, '-')) {
                [$fromText, $toText] = explode('-', $part, 2);
                $from = self::value($fromText, $names, $min, $max, $label);
                $to = self::value($toText, $names, $min, $max, $label);

                if ($from > $to) {
                    throw new InvalidArgumentException(t('msg.im_feld_laeuft_ein_bereich_rueckwaerts', ['v1' => $label]));
                }
            } else {
                $from = $to = self::value($part, $names, $min, $max, $label);

                // "5/10" meint wie bei cron "ab 5 in Zehnerschritten", nicht "nur 5"
                if ($step > 1) {
                    $to = $max;
                }
            }

            for ($value = $from; $value <= $to; $value += $step) {
                $allowed[$value] = true;
            }
        }

        $values = array_keys($allowed);
        sort($values);

        return $values;
    }

    /** @param array<string, int> $names */
    private static function value(string $text, array $names, int $min, int $max, string $label): int
    {
        $text = trim($text);

        if (isset($names[$text])) {
            return $names[$text];
        }

        if (preg_match('/^\d{1,2}$/', $text) !== 1) {
            throw new InvalidArgumentException(t('msg.ungueltiger_wert_im_feld', ['v1' => $text, 'v2' => $label]));
        }

        $value = (int) $text;
        if ($value < $min || $value > $max) {
            throw new InvalidArgumentException(
                t('msg.der_wert_liegt_im_feld_ausserhalb_von', ['v1' => $value, 'v2' => $label, 'v3' => $min, 'v4' => $max])
            );
        }

        return $value;
    }

    /** Passt dieser Zeitpunkt, auf die Minute genau? */
    public function matches(DateTimeImmutable $time): bool
    {
        if (!in_array((int) $time->format('i'), $this->minutes, true)) {
            return false;
        }

        if (!in_array((int) $time->format('G'), $this->hours, true)) {
            return false;
        }

        if (!in_array((int) $time->format('n'), $this->months, true)) {
            return false;
        }

        return $this->dayMatches($time);
    }

    private function dayMatches(DateTimeImmutable $time): bool
    {
        $dom = in_array((int) $time->format('j'), $this->daysOfMonth, true);
        $dow = in_array((int) $time->format('w'), $this->daysOfWeek, true);

        // Die Eigenheit von cron: sind beide gesetzt, reicht eines von beiden
        if ($this->domRestricted && $this->dowRestricted) {
            return $dom || $dow;
        }

        return $dom && $dow;
    }

    /**
     * Der nächste Zeitpunkt nach dem übergebenen. Gesucht wird tageweise, nicht
     * minütlich: ein Zeitplan wie "0 3 29 2 *" (29. Februar) braucht sonst
     * Millionen Schritte.
     */
    public function nextRun(?DateTimeImmutable $after = null, int $maxDays = 1500): ?DateTimeImmutable
    {
        $after = $after ?? new DateTimeImmutable('now');
        $start = $after->setTime((int) $after->format('G'), (int) $after->format('i'), 0)
            ->modify('+1 minute');

        $day = $start->setTime(0, 0);

        for ($i = 0; $i <= $maxDays; $i++) {
            if (in_array((int) $day->format('n'), $this->months, true) && $this->dayMatches($day)) {
                foreach ($this->hours as $hour) {
                    foreach ($this->minutes as $minute) {
                        $candidate = $day->setTime($hour, $minute, 0);

                        if ($candidate >= $start) {
                            return $candidate;
                        }
                    }
                }
            }

            $day = $day->modify('+1 day');
        }

        return null;
    }

    /**
     * Die nächsten Zeitpunkte, für die Vorschau in der Oberfläche.
     * @return list<DateTimeImmutable>
     */
    public function nextRuns(int $count = 3, ?DateTimeImmutable $after = null): array
    {
        $runs = [];
        $cursor = $after ?? new DateTimeImmutable('now');

        for ($i = 0; $i < max(1, min(10, $count)); $i++) {
            $next = $this->nextRun($cursor);
            if ($next === null) {
                break;
            }

            $runs[] = $next;
            $cursor = $next;
        }

        return $runs;
    }

    /**
     * Alle passenden Minuten in einem Zeitfenster. Damit holt der Planer nach,
     * was liegen geblieben ist, wenn er eine Weile nicht lief.
     *
     * @return list<DateTimeImmutable>
     */
    public function matchesBetween(DateTimeImmutable $from, DateTimeImmutable $to, int $maxMinutes = 120): array
    {
        $treffer = [];
        $cursor = $from->setTime((int) $from->format('G'), (int) $from->format('i'), 0);
        $schritte = 0;

        while ($cursor <= $to && $schritte < $maxMinutes) {
            if ($this->matches($cursor)) {
                $treffer[] = $cursor;
            }

            $cursor = $cursor->modify('+1 minute');
            $schritte++;
        }

        return $treffer;
    }

    /** Die Zeitzone, in der geplant wird: die des Servers. */
    /**
     * Erkennt die häufigen Muster und liefert den Textschlüssel samt Platzhaltern,
     * oder null, wenn der Ausdruck keines davon ist. Mehr als diese Muster wird
     * nicht übersetzt; alles andere bleibt in der Cron-Schreibweise stehen.
     *
     * @return array{0: string, 1: array<string, int|string>}|null
     */
    public static function plain(string $expression): ?array
    {
        $feld = preg_split('/\s+/', trim($expression)) ?: [];
        if (count($feld) !== 5) {
            return null;
        }
        [$minute, $stunde, $tag, $monat, $wochentag] = $feld;
        if ($monat !== '*') {
            return null;
        }

        if ($stunde === '*' && $tag === '*' && $wochentag === '*' && preg_match('/^\*\/(\d+)$/', $minute, $m) === 1) {
            return ['cron.desc_every_minutes', ['n' => (int) $m[1]]];
        }

        if (!ctype_digit($minute) || (int) $minute > 59) {
            return null;
        }
        $minuteText = str_pad($minute, 2, '0', STR_PAD_LEFT);

        if ($stunde === '*' && $tag === '*' && $wochentag === '*') {
            return ['cron.desc_hourly', ['minute' => $minuteText]];
        }

        if ($tag === '*' && $wochentag === '*' && preg_match('/^\*\/(\d+)$/', $stunde, $m) === 1) {
            return ['cron.desc_every_hours', ['n' => (int) $m[1], 'minute' => $minuteText]];
        }

        if (!ctype_digit($stunde) || (int) $stunde > 23) {
            return null;
        }
        $zeit = str_pad($stunde, 2, '0', STR_PAD_LEFT) . ':' . $minuteText;

        if ($tag === '*' && $wochentag === '*') {
            return ['cron.desc_daily', ['time' => $zeit]];
        }

        if ($tag === '*' && $wochentag === '1-5') {
            return ['cron.desc_weekdays', ['time' => $zeit]];
        }

        if ($tag === '*' && ctype_digit($wochentag) && (int) $wochentag <= 7) {
            return ['cron.desc_weekly', ['day' => 'cron.day_' . ((int) $wochentag % 7), 'time' => $zeit]];
        }

        if ($wochentag === '*' && ctype_digit($tag) && (int) $tag >= 1 && (int) $tag <= 31) {
            return ['cron.desc_monthly', ['day' => (int) $tag, 'time' => $zeit]];
        }

        return null;
    }

    /** Der Ausdruck in Worten, in der Sprache der Oberfläche. null, wenn er kein bekanntes Muster ist. */
    public static function describe(string $expression): ?string
    {
        $muster = self::plain($expression);
        if ($muster === null) {
            return null;
        }

        [$schluessel, $platzhalter] = $muster;
        if (isset($platzhalter['day']) && is_string($platzhalter['day']) && str_starts_with($platzhalter['day'], 'cron.day_')) {
            $platzhalter['day'] = t($platzhalter['day']);
        }

        return t($schluessel, $platzhalter);
    }

    public static function timezone(): DateTimeZone
    {
        return new DateTimeZone(date_default_timezone_get());
    }
}
