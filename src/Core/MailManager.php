<?php

declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\MailRepository;
use Sernuvio\Repositories\OwnershipRepository;
use Sernuvio\Repositories\UserRepository;

/**
 * Mail auf dem eigenen Server: Prüfung der Eingaben, Passwörter, DKIM-Schlüssel
 * und die Übergabe des Gesamtzustands an den Root-Helfer sernuvio-mail. Der
 * Helfer schreibt die Dateien für Postfix und Dovecot jedes Mal vollständig neu.
 */
final class MailManager
{
    public const HELPER = 'sernuvio-mail';
    public const MIN_PASSWORD = 12;
    public const MAX_PASSWORD = 256;
    public const SELECTOR = 'sernuvio';
    public const MAX_VACATION_TEXT = 4000;
    public const MAX_VACATION_SUBJECT = 200;
    public const VACATION_DAYS = 3;
    public const MAX_QUOTA_MB = 1048576;
    /** Empfänger je Stunde und Postfach, wenn nichts anderes eingestellt ist */
    public const SEND_LIMIT = 200;
    private const APPLIED = 'mail_send_limit_applied';

    private const SALT_ZEICHEN = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public static function domain(string $eingabe): ?string
    {
        $domain = strtolower(trim($eingabe));

        return Hosting::isValidHostname($domain) ? $domain : null;
    }

    public static function localPart(string $eingabe): ?string
    {
        $name = strtolower(trim($eingabe));

        return preg_match('/^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?$/', $name) === 1 ? $name : null;
    }

    /** Weiterleitungsziel: eine vollständige Adresse, auch außerhalb des Servers. */
    public static function destination(string $eingabe): ?string
    {
        $adresse = strtolower(trim($eingabe));
        if (strlen($adresse) > 254 || filter_var($adresse, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $adresse;
    }

    /**
     * Ziel einer Weiterleitung ganzer Domains: eine andere gültige Domain.
     * Leer heißt "keine Weiterleitung" und ist gültig.
     */
    public static function forwardTarget(string $eingabe, string $eigeneDomain): ?string
    {
        $ziel = strtolower(trim($eingabe));
        if ($ziel === '') {
            return '';
        }
        $ziel = self::domain($ziel);

        return $ziel === null || $ziel === $eigeneDomain || !str_contains($ziel, '.') ? null : $ziel;
    }

    /**
     * Catch-All-Ziel einer Domain. Liegt das Ziel in derselben Domain, muss es ein Postfach sein:
     * sonst fängt der Catch-All die eigene Weiterleitung wieder auf und die Mail kreist.
     *
     * @param list<string> $postfaecher lokale Teile der Postfächer dieser Domain
     */
    public static function catchAll(string $eingabe, string $eigeneDomain, array $postfaecher): ?string
    {
        if (trim($eingabe) === '') {
            return '';
        }
        $ziel = self::destination($eingabe);
        if ($ziel === null) {
            return null;
        }
        [$lokal, $domain] = explode('@', $ziel, 2);
        if ($domain === $eigeneDomain && !in_array($lokal, $postfaecher, true)) {
            return null;
        }

        return $ziel;
    }

    /**
     * Domains von Webseiten, für die E-Mail noch nicht eingerichtet ist. Hostnamen mit "www."
     * fallen weg: die nimmt niemand als Mail-Domain, und die Domain selbst steht ohnehin dabei.
     *
     * @param list<string> $webseitenNamen
     * @param list<string> $mailDomains
     * @return list<string>
     */
    public static function candidates(array $webseitenNamen, array $mailDomains): array
    {
        $vorhanden = array_map('strtolower', $mailDomains);
        $liste = [];
        foreach ($webseitenNamen as $name) {
            $name = strtolower($name);
            if (str_starts_with($name, 'www.') || in_array($name, $vorhanden, true) || self::domain($name) === null) {
                continue;
            }
            $liste[$name] = true;
        }
        $liste = array_keys($liste);
        sort($liste);

        return $liste;
    }

    /** Kontingent in MB: 0 heißt keine Grenze. Nur ganze Zahlen bis 1 TB. */
    public static function quotaMb(string $eingabe): ?int
    {
        $wert = trim($eingabe);
        if ($wert === '') {
            return 0;
        }
        if (preg_match('/^\d{1,7}$/', $wert) !== 1 || (int) $wert > self::MAX_QUOTA_MB) {
            return null;
        }

        return (int) $wert;
    }

    /** Weiterleitung eines Postfachs: leer = aus, sonst eine Adresse, nicht die eigene. */
    public static function mailboxForward(string $eingabe, string $eigeneAdresse): ?string
    {
        if (trim($eingabe) === '') {
            return '';
        }
        $ziel = self::destination($eingabe);

        return $ziel === null || $ziel === strtolower($eigeneAdresse) ? null : $ziel;
    }

    /**
     * Verbrauch aus "doveadm -f tab quota get -A": Adresse => [used_kb, limit_kb|null].
     *
     * @return array<string, array{used_kb: int, limit_kb: ?int}>
     */
    public static function parseQuota(string $ausgabe): array
    {
        $liste = [];
        foreach (preg_split('/\R/', $ausgabe) ?: [] as $zeile) {
            $teile = explode("\t", $zeile);
            if (count($teile) < 5 || $teile[2] !== 'STORAGE' || !str_contains($teile[0], '@')) {
                continue;
            }
            $liste[strtolower($teile[0])] = [
                'used_kb' => (int) $teile[3],
                'limit_kb' => ctype_digit($teile[4]) ? (int) $teile[4] : null,
            ];
        }

        return $liste;
    }

    /**
     * Verbrauch aller Postfächer über den Helfer. Leer, wenn es keine Kontingente gibt
     * oder der Helfer nicht antwortet: die Seite soll daran nicht scheitern.
     *
     * @return array<string, array{used_kb: int, limit_kb: ?int}>
     */
    public static function usage(): array
    {
        if (!is_file('/usr/local/sbin/' . self::HELPER)) {
            return [];
        }
        $ergebnis = ProcessRunner::helper('/usr/local/sbin/' . self::HELPER, ['action' => 'usage'], 30, '');

        return $ergebnis['code'] === 0 ? self::parseQuota($ergebnis['output']) : [];
    }

    /** Betreff der Abwesenheitsnotiz: eine Zeile, ohne Steuerzeichen. */
    public static function vacationSubject(string $eingabe): ?string
    {
        $betreff = trim($eingabe);
        if (mb_strlen($betreff) > self::MAX_VACATION_SUBJECT || preg_match('/[\x00-\x1f\x7f]/u', $betreff) === 1
            || !mb_check_encoding($betreff, 'UTF-8')) {
            return null;
        }

        return $betreff;
    }

    /** Text der Abwesenheitsnotiz: Zeilenumbrüche erlaubt, sonst keine Steuerzeichen. Leer = aus. */
    public static function vacationText(string $eingabe): ?string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $eingabe));
        if (mb_strlen($text) > self::MAX_VACATION_TEXT || preg_match('/[\x00-\x09\x0b-\x1f\x7f]/u', $text) === 1
            || !mb_check_encoding($text, 'UTF-8')) {
            return null;
        }

        return $text;
    }

    /**
     * Sieve-Skript für die Abwesenheitsnotiz. Zeichenketten in Anführungszeichen; Backslash und
     * Anführungszeichen werden maskiert. Der Helfer baut dasselbe Skript nach denselben Regeln.
     */
    public static function vacationScript(string $betreff, string $text): string
    {
        $q = static fn (string $s): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
        $betreff = $betreff === '' ? 'Automatische Antwort' : $betreff;

        return "require [\"vacation\"];\n"
            . 'vacation :days ' . self::VACATION_DAYS . ' :subject ' . $q($betreff) . ' ' . $q($text) . ";\n";
    }

    public static function validPassword(string $passwort): bool
    {
        $laenge = strlen($passwort);

        return $laenge >= self::MIN_PASSWORD && $laenge <= self::MAX_PASSWORD
            && preg_match('/[\x00-\x1f\x7f]/', $passwort) !== 1;
    }

    /** SHA512-CRYPT in der Form $6$salt$hash, wie Dovecot sie mit {SHA512-CRYPT} liest. */
    public static function hashPassword(string $passwort): string
    {
        $salt = '';
        for ($i = 0; $i < 16; $i++) {
            $salt .= self::SALT_ZEICHEN[random_int(0, strlen(self::SALT_ZEICHEN) - 1)];
        }

        $hash = crypt($passwort, '$6$' . $salt . '$');
        if (!is_string($hash) || !str_starts_with($hash, '$6$')) {
            throw new RuntimeException(t('mail.hash_failed'));
        }

        return $hash;
    }

    /** @return array{private: string, public: string} PEM-Schlüssel und der öffentliche Teil ohne Kopfzeilen */
    public static function generateDkim(): array
    {
        $schluessel = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        if ($schluessel === false || !openssl_pkey_export($schluessel, $pem)) {
            throw new RuntimeException(t('mail.dkim_failed'));
        }

        $details = openssl_pkey_get_details($schluessel);
        $oeffentlich = is_array($details) ? (string) ($details['key'] ?? '') : '';
        $body = preg_replace('/-----[^-]+-----|\s+/', '', $oeffentlich) ?? '';
        if ($body === '') {
            throw new RuntimeException(t('mail.dkim_failed'));
        }

        return ['private' => $pem, 'public' => $body];
    }

    /** Der TXT-Eintrag, den man beim DNS-Anbieter oder über den eigenen DNS-Server setzt. */
    public static function dkimRecord(string $publicKey): string
    {
        return 'v=DKIM1; k=rsa; p=' . $publicKey;
    }

    public static function dkimDnsStatus(string $domain, string $selector, string $publicKey): string
    {
        $name = DnsRecords::fqdn($selector . '._domainkey.' . $domain);
        if ($selector === '' || $publicKey === '' || $name === null) {
            return 'unavailable';
        }

        return self::evaluateDkimDns(@dns_get_record($name, DNS_TXT), $publicKey);
    }

    /** @param list<array<string, mixed>>|false $records */
    public static function evaluateDkimDns(array|false $records, string $publicKey): string
    {
        if ($records === false || $publicKey === '') {
            return 'unavailable';
        }

        $values = array_column($records, 'txt');
        if ($values === []) {
            return 'missing';
        }
        if (count($values) !== 1) {
            return 'mismatch';
        }

        // PHP setzt die Teilstrings desselben TXT-Eintrags bereits in »txt« zusammen.
        $value = trim($values[0]);
        if (str_ends_with($value, ';')) {
            $value = substr($value, 0, -1);
        }
        $tags = [];
        foreach (explode(';', $value) as $part) {
            if (preg_match('/^([A-Za-z][A-Za-z0-9_]*)\s*=\s*(.*)$/sD', trim($part), $tag) !== 1 || isset($tags[$tag[1]])) {
                return 'mismatch';
            }
            $tags[$tag[1]] = $tag[2];
        }

        $key = preg_replace('/[ \t\r\n]+/', '', $tags['p'] ?? '');
        $versionMatches = !isset($tags['v']) || (array_key_first($tags) === 'v' && $tags['v'] === 'DKIM1');

        return $versionMatches && ($tags['k'] ?? 'rsa') === 'rsa' && $key === $publicKey ? 'verified' : 'mismatch';
    }

    /**
     * Gesamtzustand für den Helfer. Rein, damit die Tests ihn prüfen können.
     *
     * Fehlende Zusatzfelder (spam_filter, catch_all, forward_to, vacation_*) gelten als Vorgabe:
     * Spamfilter an, kein Catch-All, keine Weiterleitung, keine Abwesenheitsnotiz.
     *
     * @param list<array<string, mixed>> $domains
     * @param list<array<string, mixed>> $konten
     * @param list<array{domain: string, local_part: string, destination: string}> $aliase
     * @return array<string, mixed>
     */
    public static function state(array $domains, array $konten, array $aliase, int $sendLimit = self::SEND_LIMIT, int $webLimit = self::SEND_LIMIT): array
    {
        return [
            'send_limit_default' => $sendLimit,
            'web_limit' => $webLimit,
            'domains' => array_map(static fn (array $d): array => [
                'domain' => $d['domain'],
                'dkim_selector' => $d['dkim_selector'],
                'dkim_private' => $d['dkim_private'],
                'spam_filter' => (int) ($d['spam_filter'] ?? 1) === 1,
                'catch_all' => (string) ($d['catch_all'] ?? ''),
                'forward_to' => (string) ($d['forward_to'] ?? ''),
            ], $domains),
            'accounts' => array_map(static fn (array $k): array => [
                'address' => $k['local_part'] . '@' . $k['domain'],
                'hash' => $k['password_hash'],
                'vacation_subject' => (string) ($k['vacation_subject'] ?? ''),
                'vacation_text' => (string) ($k['vacation_text'] ?? ''),
                'quota_mb' => (int) ($k['quota_mb'] ?? 0),
                'forward_to' => (string) ($k['forward_to'] ?? ''),
                'forward_keep' => (int) ($k['forward_keep'] ?? 1) === 1,
                'send_any' => (int) ($k['send_any'] ?? 0) === 1,
                'send_limit' => isset($k['send_limit']) ? (int) $k['send_limit'] : null,
            ], $konten),
            'aliases' => array_map(static fn (array $a): array => [
                'source' => $a['local_part'] . '@' . $a['domain'],
                'destination' => $a['destination'],
            ], $aliase),
        ];
    }

    /** Liest den gesamten Zustand aus der Datenbank und übergibt ihn dem Helfer. */
    /**
     * Postfächer gesperrter Konten nehmen weiter an, aber niemand kommt hinein: Sie bekommen ein Kennwort, das keiner kennt.
     *
     * @param list<array<string, mixed>> $konten
     * @return list<array<string, mixed>>
     */
    private static function withoutSuspended(array $konten): array
    {
        $gesperrt = [];
        foreach ((new UserRepository())->suspended() as $id) {
            $gesperrt += array_fill_keys((new OwnershipRepository())->domainsOf($id), true);
        }
        $hash = $gesperrt === [] ? '' : self::hashPassword(bin2hex(random_bytes(24)));

        return array_map(static fn (array $k): array => isset($gesperrt[strtolower((string) $k['domain'])]) ? ['password_hash' => $hash] + $k : $k, $konten);
    }

    public static function sync(): void
    {
        $repo = new MailRepository();
        $domains = [];
        foreach ($repo->domains() as $row) {
            $privat = (string) $row['dkim_private'] === '' ? '' : Crypto::decrypt((string) $row['dkim_private']);
            $domains[] = [
                'domain' => (string) $row['domain'],
                'dkim_selector' => (string) $row['dkim_selector'],
                'dkim_private' => $privat,
                'spam_filter' => (int) $row['spam_filter'],
                'catch_all' => (string) $row['catch_all'],
                'forward_to' => (string) $row['forward_to'],
            ];
        }

        self::run(self::state($domains, self::withoutSuspended($repo->accounts()), $repo->aliases(), self::defaultSendLimit(), self::webLimit()) + ['lists' => MailLists::state()]);
        SecuritySettings::save([self::APPLIED => self::wanted()]);
        MailSetup::refresh();
    }

    public static function defaultSendLimit(): int
    {
        return max(0, (int) App::config('mail.send_limit', self::SEND_LIMIT));
    }

    /** Mails je Stunde und Webseite; Webseiten ohne eigenes Konto teilen sich die Grenze. 0 = keine. */
    public static function webLimit(): int
    {
        return max(0, (int) App::config('mail.web_limit', self::SEND_LIMIT));
    }

    /** Was der Helfer umgesetzt haben muss. Eine neue PHP-Version braucht die Umleitung ebenfalls. */
    private static function wanted(): string
    {
        return self::defaultSendLimit() . ' ' . self::webLimit() . ' ' . count(glob('/etc/php/*/fpm/conf.d', GLOB_ONLYDIR) ?: [])
            // Mit Filtern im Webmail zieht die Abwesenheitsnotiz an einen anderen Ort
            . (str_contains((string) @file_get_contents('/etc/dovecot/conf.d/91-sernuvio-sieve.conf'), 'sernuvio-vacation.sieve') ? ' filter' : '');
    }

    /**
     * Anmeldename des Sendelimits, wie ihn ein Mensch versteht: bei Webseiten die Domain.
     *
     * @param list<array<string, mixed>> $websites
     */
    public static function senderName(string $login, array $websites): string
    {
        if (!str_starts_with($login, 'web:')) {
            return $login;
        }
        foreach ($websites as $w) {
            if ($login === 'web:' . SiteIsolation::account($w)) {
                return (string) $w['domain'];
            }
        }

        return t('mail.web_shared');
    }

    /** Planer: nach einem Update und nach einer anderen Vorgabe einmal an Postfix übergeben, Zählerstände merken. */
    public static function tick(): void
    {
        // Auch ohne Postfächer: Webseiten verschicken trotzdem Mails
        if (!is_file('/usr/local/sbin/' . self::HELPER) || !is_file('/etc/postfix/sernuvio_virtual_domains')) {
            return;
        }
        if (SecuritySettings::get(self::APPLIED) !== self::wanted()) {
            self::sync();
        }
        $stand = self::command(['action' => 'sending']);
        @file_put_contents(App::root() . '/storage/mail-sending.json', json_encode((object) $stand), LOCK_EX);
        $gebremst = self::blocked($stand, time() - 3600);
        (new NotificationManager())->mailLimit(array_map(static fn (string|int $wer): string => self::senderName((string) $wer, (new \Sernuvio\Repositories\WebsiteRepository())->all()), array_keys($gebremst)));
    }

    /**
     * Was jedes Postfach zuletzt verschickt hat, Stand des letzten Takts.
     *
     * @return array<string, array{hour: int, day: int, blocked_at: int, blocked: int}>
     */
    public static function sending(): array
    {
        $daten = json_decode((string) @file_get_contents(App::root() . '/storage/mail-sending.json'), true);

        return array_map(static fn (array $z): array => ['hour' => (int) ($z['hour'] ?? 0), 'day' => (int) ($z['day'] ?? 0), 'blocked_at' => (int) ($z['blocked_at'] ?? 0),
            'blocked' => (int) ($z['blocked'] ?? 0)], array_filter(is_array($daten) ? $daten : [], is_array(...)));
    }

    /** Postfächer, die seit $ab an ihrer Grenze waren. Rein, für Tests. @param array<string, array<string, int>> $stand @return array<string, array<string, int>> */
    public static function blocked(array $stand, int $ab): array
    {
        return array_filter($stand, static fn (array $z): bool => ($z['blocked_at'] ?? 0) > $ab);
    }

    /** Eingabe für das Sendelimit: leer = Vorgabe (null), 0 = keine Grenze. false: ungültig. */
    public static function sendLimit(string $eingabe): int|null|false
    {
        $wert = trim($eingabe);

        return match (true) {
            $wert === '' => null,
            preg_match('/^\d{1,6}$/D', $wert) === 1 => (int) $wert,
            default => false,
        };
    }

    // --- Warteschlange -----------------------------------------------------

    /** @return array{total: int, senders: array<string, int>, messages: list<array<string, mixed>>} */
    public static function queue(): array
    {
        $r = self::command(['action' => 'queue']);

        return ['total' => (int) ($r['total'] ?? 0), 'senders' => array_map(intval(...), (array) ($r['senders'] ?? [])),
            'messages' => array_values(array_map(static fn (array $m): array => ['id' => (string) $m['id'], 'queue' => (string) $m['queue'], 'time' => (int) $m['time'], 'size' => (int) $m['size'],
                'sender' => (string) $m['sender'], 'count' => (int) $m['count'], 'recipients' => array_map(static fn (array $e): array => ['address' => (string) $e['address'], 'reason' => (string) $e['reason']],
                    (array) $m['recipients'])], (array) ($r['messages'] ?? [])))];
    }

    /**
     * Was aus Mails wurde, aus dem Protokoll von Postfix, neueste zuerst.
     *
     * @param ?list<string> $domains null = alle (Administratoren)
     * @return list<array{time: string, from: string, to: string, state: string, reason: string}>
     */
    public static function log(string $query, ?array $domains): array
    {
        if ($domains === []) {
            return [];
        }

        return array_values(array_map(static function (array $m): array {
            $zeit = strtotime((string) $m['time']);

            return ['time' => $zeit === false ? (string) $m['time'] : date('d.m.Y H:i:s', $zeit), 'from' => (string) $m['from'], 'to' => (string) $m['to'],
                'state' => in_array($m['state'], ['sent', 'deferred', 'bounced', 'rejected'], true) ? $m['state'] : 'deferred', 'reason' => (string) $m['reason']];
        }, array_filter(self::command(['action' => 'log', 'query' => mb_substr(trim($query), 0, 200), 'domains' => $domains]), is_array(...))));
    }

    public static function flushQueue(): void
    {
        self::command(['action' => 'queue-flush']);
    }

    /** Eine Mail (Kennung) oder alles eines Absenders löschen. @return int Zahl der gelöschten Mails */
    public static function deleteQueued(string $id, ?string $sender = null): int
    {
        return (int) (self::command(['action' => 'queue-delete'] + ($sender === null ? ['id' => $id] : ['sender' => $sender]))['deleted'] ?? 0);
    }

    /**
     * Alte Mails eines Postfachs von einem anderen Anbieter holen, im Hintergrund. Das Kennwort dort wird nirgends gespeichert.
     */
    public static function fetch(string $adresse, string $server, string $nutzer, string $kennwort, int $grenzeMb): void
    {
        [$host, $port] = self::imapServer($server) ?? throw new RuntimeException(t('mail_fetch.invalid_server'));
        if ($nutzer === '' || $kennwort === '' || strlen($nutzer) > 255 || strlen($kennwort) > 255) {
            throw new RuntimeException(t('mail_fetch.invalid_login'));
        }
        self::command(['action' => 'fetch', 'address' => $adresse, 'host' => $host, 'port' => $port, 'user' => $nutzer, 'password' => $kennwort, 'quota_mb' => $grenzeMb]);
    }

    /** @return array{0: string, 1: int}|null Server und Port; nur die beiden Ports von IMAP, immer verschlüsselt */
    public static function imapServer(string $eingabe): ?array
    {
        $teile = explode(':', strtolower(trim($eingabe)));
        $port = $teile[1] ?? '993';

        return count($teile) <= 2 && Hosting::isValidHostname($teile[0]) && in_array($port, ['993', '143'], true) ? [$teile[0], (int) $port] : null;
    }

    /** Bekannte Fehlerkennung einer Übernahme, sonst „server“; dazu gibt es mail_fetch.error_… */
    public static function fetchReason(string $kennung): string
    {
        return in_array($kennung, ['host', 'private', 'tls', 'auth', 'connect', 'quota', 'lost', 'renumbered', 'interrupted'], true) ? $kennung : 'server';
    }

    /** @return array<string, array<string, mixed>> Stand der Übernahmen je Postfach */
    public static function fetches(): array
    {
        try {
            return array_filter(self::command(['action' => 'fetch-status']), 'is_array');
        } catch (RuntimeException) {
            return [];
        }
    }

    /** @param array<string, mixed> $auftrag @return array<string, mixed> */
    private static function command(array $auftrag): array
    {
        $r = ProcessRunner::run(['sudo', '-n', '/usr/local/sbin/' . self::HELPER], null, ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], 60, 4194304,
            t('mail.helper_unavailable'), json_encode($auftrag, JSON_THROW_ON_ERROR));
        if ($r['code'] !== 0) {
            throw new RuntimeException(t('mail.command_failed') . ' ' . mb_substr(trim(mb_scrub($r['output'])), 0, 400));
        }

        return (array) json_decode(trim($r['output']), true);
    }

    /** @param array<string, mixed> $state */
    private static function run(array $state): void
    {
        $ergebnis = ProcessRunner::helper('/usr/local/sbin/' . self::HELPER, $state, 300, t('mail.helper_unavailable'));
        if ($ergebnis['code'] === -1) {
            throw new RuntimeException(t('mail.helper_unavailable'));
        }
        if ($ergebnis['code'] !== 0) {
            throw new RuntimeException(t('mail.sync_failed') . ' ' . $ergebnis['output']);
        }
    }
}
