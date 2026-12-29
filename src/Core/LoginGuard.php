<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use PDOException;

/**
 * Schutz der Anmeldung gegen Durchprobieren.
 *
 * Gezählt werden nur Fehlversuche, getrennt nach Absenderadresse und nach
 * eingegebenem Konto. Beides ist nötig:
 *
 *   - Ohne Zählung je Konto könnte jemand aus einem Botnetz heraus ein
 *     einzelnes Konto bearbeiten, ohne je ein IP-Limit zu reißen.
 *   - Ohne Zählung je Adresse könnte jemand von einer Stelle aus viele Konten
 *     mit je wenigen Versuchen durchgehen.
 *
 * Die Sperre läuft von selbst ab; es gibt nichts zu entsperren. Eine
 * erfolgreiche Anmeldung löscht die Zähler des Kontos.
 */
final class LoginGuard
{
    /** Absender der Anfrage, soweit er sich sagen lässt. */
    public static function clientIp(): string
    {
        if ((bool) App::config('auth.trust_forwarded_for', false)) {
            $kopf = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');

            if ($kopf !== '') {
                // Der Proxy hängt hinten an; der letzte Eintrag ist der, den er
                // selbst gesehen hat, und damit der einzige vertrauenswürdige.
                $teile = array_map('trim', explode(',', $kopf));
                $letzter = (string) end($teile);

                if (filter_var($letzter, FILTER_VALIDATE_IP) !== false) {
                    return $letzter;
                }
            }
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
    }

    /** Bei IPv6 gehört ein ganzes /64 zu einem Anschluss. Je Adresse gezählt, hätte jeder beliebig viele Versuche. */
    public static function network(string $ip): string
    {
        $roh = @inet_pton($ip);
        if ($roh === false || strlen($roh) !== 16) {
            return $ip;
        }

        return str_starts_with($roh, str_repeat("\0", 10) . "\xff\xff") ? (string) inet_ntop(substr($roh, 12))
            : inet_ntop(substr($roh, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /** Kommt die Anfrage von diesem Server selbst, etwa vom Webmail? */
    public static function fromHere(): bool
    {
        $ip = self::clientIp();

        return $ip !== '' && (in_array($ip, ['127.0.0.1', '::1'], true) || $ip === trim((string) ($_SERVER['SERVER_ADDR'] ?? ''), '[]'));
    }

    /**
     * Ist die Anmeldung gerade gesperrt? Liefert die Sekunden bis zum Ablauf,
     * oder null, wenn nichts im Weg steht.
     */
    public static function lockedFor(string $email, bool $byAddress = true): ?int
    {
        $fenster = max(1, (int) App::config('auth.window_minutes', 15));
        $seit = self::stamp(time() - $fenster * 60);

        $proKonto = max(1, (int) App::config('auth.max_per_account', 5));
        $proIp = max(1, (int) App::config('auth.max_per_ip', 20));

        $email = self::normalize($email);
        $ip = $byAddress ? self::network(self::clientIp()) : '';

        try {
            $db = Database::connection();

            if ($email !== '') {
                $statement = $db->prepare(
                    'SELECT COUNT(*) AS c, MIN(created_at) AS erster
                     FROM login_attempts WHERE email = ? AND created_at >= ?'
                );
                $statement->execute([$email, $seit]);
                $zeile = $statement->fetch();

                if ((int) $zeile['c'] >= $proKonto) {
                    return self::remaining((string) $zeile['erster'], $fenster);
                }
            }

            if ($ip !== '') {
                $statement = $db->prepare(
                    'SELECT COUNT(*) AS c, MIN(created_at) AS erster
                     FROM login_attempts WHERE ip = ? AND created_at >= ?'
                );
                $statement->execute([$ip, $seit]);
                $zeile = $statement->fetch();

                if ((int) $zeile['c'] >= $proIp) {
                    return self::remaining((string) $zeile['erster'], $fenster);
                }
            }
        } catch (PDOException $fehler) {
            // Fehlt die Tabelle (Migration noch nicht gelaufen), wird nicht
            // gesperrt. Lieber ungeschützt als ausgesperrt. Bei jedem anderen
            // Fehler wäre das eine Einladung: Wer die Datenbank beschäftigt,
            // schaltete damit die Sperre ab.
            if (self::tableMissing($fehler)) {
                return null;
            }
            error_log('Anmeldesperre nicht prüfbar: ' . $fehler->getMessage());

            return 60;
        }

        return null;
    }

    private static function tableMissing(PDOException $fehler): bool
    {
        return $fehler->getCode() === '42S02' || str_contains($fehler->getMessage(), 'no such table');
    }

    /**
     * Hält einen Fehlversuch fest. Ohne $byAddress nur je Konto: Kommt der Aufruf vom eigenen Server, träfe eine Sperre
     * der Adresse alle, und Fail2ban sperrte den Server aus.
     */
    public static function recordFailure(string $email, bool $byAddress = true, bool $report = true): void
    {
        try {
            Database::connection()
                ->prepare('INSERT INTO login_attempts (ip, email, created_at) VALUES (?, ?, ?)')
                ->execute([$byAddress ? self::network(self::clientIp()) : '', self::normalize($email), self::stamp(time())]);
        } catch (PDOException) {
            // Siehe oben
        }

        if ($byAddress && $report) {
            self::report();
        }
        self::prune();
    }

    /**
     * Eine Zeile ins Systemprotokoll, die Fail2ban liest (Filter sernuvio-panel).
     * Ohne Konto: die Adresse genügt zum Sperren, die E-Mail gehört nicht ins Journal.
     */
    private static function report(): void
    {
        $ip = self::clientIp();
        if ($ip === '' || !function_exists('syslog')) {
            return;
        }
        if (@openlog('sernuvio-panel', LOG_PID, LOG_AUTH)) {
            @syslog(LOG_WARNING, 'authentication failure; rhost=' . $ip);
            @closelog();
        }
    }

    /**
     * Fehlversuche der letzten Sekunden, für die Sicherheitsmeldung.
     *
     * @return array{count: int, top: list<array{ip: string, count: int}>}
     */
    public static function recentFailures(int $seconds): array
    {
        $seit = self::stamp(time() - max(60, $seconds));

        try {
            $db = Database::connection();
            $statement = $db->prepare('SELECT COUNT(*) AS c FROM login_attempts WHERE created_at >= ?');
            $statement->execute([$seit]);
            $anzahl = (int) $statement->fetch()['c'];

            $statement = $db->prepare(
                'SELECT ip, COUNT(*) AS c FROM login_attempts WHERE created_at >= ?
                 GROUP BY ip ORDER BY c DESC, ip LIMIT 5'
            );
            $statement->execute([$seit]);
            $top = [];
            foreach ($statement->fetchAll() as $zeile) {
                $top[] = ['ip' => (string) $zeile['ip'], 'count' => (int) $zeile['c']];
            }

            return ['count' => $anzahl, 'top' => $top];
        } catch (PDOException) {
            return ['count' => 0, 'top' => []];
        }
    }

    /**
     * Nach einer erfolgreichen Anmeldung sind die Zähler dieses Kontos hinfällig. Die der Adresse bleiben: Sonst
     * setzte ein eigenes Konto die Sperre zurück, während man von derselben Stelle aus fremde durchprobiert.
     */
    public static function clear(string $email): void
    {
        $email = self::normalize($email);
        if ($email === '') {
            return;
        }

        try {
            Database::connection()
                ->prepare('DELETE FROM login_attempts WHERE email = ?')
                ->execute([$email]);
        } catch (PDOException) {
            // Siehe oben
        }
    }

    /**
     * Räumt weg, was älter ist als ein paar Fenster, mindestens aber zwei
     * Stunden stehen bleibt: die Sicherheitsmeldung zählt die letzte Stunde.
     */
    public static function prune(): void
    {
        $fenster = max(1, (int) App::config('auth.window_minutes', 15));
        $behalten = max($fenster * 60 * 4, 7200);

        try {
            Database::connection()
                ->prepare('DELETE FROM login_attempts WHERE created_at < ?')
                ->execute([self::stamp(time() - $behalten)]);
        } catch (PDOException) {
            // Siehe oben
        }
    }

    /** Wie viele Fehlversuche stehen für dieses Konto noch offen? */
    public static function remainingTries(string $email): ?int
    {
        $email = self::normalize($email);
        if ($email === '') {
            return null;
        }

        $fenster = max(1, (int) App::config('auth.window_minutes', 15));
        $proKonto = max(1, (int) App::config('auth.max_per_account', 5));

        try {
            $statement = Database::connection()->prepare(
                'SELECT COUNT(*) AS c FROM login_attempts WHERE email = ? AND created_at >= ?'
            );
            $statement->execute([$email, self::stamp(time() - $fenster * 60)]);

            return max(0, $proKonto - (int) $statement->fetch()['c']);
        } catch (PDOException) {
            return null;
        }
    }

    private static function remaining(string $erster, int $fensterMinuten): int
    {
        $zeit = strtotime($erster . ' UTC');

        if ($zeit === false) {
            return $fensterMinuten * 60;
        }

        return max(1, $zeit + $fensterMinuten * 60 - time());
    }

    private static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private static function stamp(int $zeit): string
    {
        return gmdate('Y-m-d H:i:s', $zeit);
    }
}
