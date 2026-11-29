<?php
declare(strict_types=1);

/**
 * Tests ohne Fremdbibliothek: php tests/run.php
 *
 * Geprüft werden die reinen Klassen (keine Datenbank, kein Netz, keine Systembefehle):
 * TOTP nach RFC 6238, Zeitpläne, Protokoll-Drehdateien, Zugriffsauswertung und die
 * Übersetzungsschlüssel. Beendet sich mit 1, wenn ein Test fehlschlägt.
 */

spl_autoload_register(static function (string $klasse): void {
    $prefix = 'Sernuvio\\';
    if (!str_starts_with($klasse, $prefix)) {
        return;
    }
    $datei = __DIR__ . '/../src/' . str_replace('\\', '/', substr($klasse, strlen($prefix))) . '.php';
    if (is_file($datei)) {
        require $datei;
    }
});

// Übersetzungs-Helfer für die Tests: deutsche Texte, Platzhalter :name ersetzt.
if (!function_exists('t')) {
    function t(string $schluessel, array $platzhalter = []): string
    {
        static $texte = null;
        $texte ??= require __DIR__ . '/../lang/de.php';
        $text = $texte[$schluessel] ?? $schluessel;
        foreach ($platzhalter as $name => $wert) {
            $text = str_replace(':' . $name, (string) $wert, $text);
        }

        return $text;
    }
}

use Sernuvio\Core\AccessStats;
use Sernuvio\Core\CronExpression;
use Sernuvio\Core\LogManager;
use Sernuvio\Core\Totp;

$fehler = [];
$anzahl = 0;

function pruefe(string $name, callable $test): void
{
    global $fehler, $anzahl;
    $anzahl++;
    try {
        $test();
    } catch (Throwable $e) {
        $fehler[] = $name . ': ' . $e->getMessage();
    }
}

function gleich(mixed $erwartet, mixed $tatsaechlich, string $hinweis = ''): void
{
    if ($erwartet !== $tatsaechlich) {
        throw new RuntimeException(
            ($hinweis !== '' ? $hinweis . ' — ' : '')
            . 'erwartet ' . var_export($erwartet, true) . ', bekommen ' . var_export($tatsaechlich, true)
        );
    }
}

function wahr(bool $bedingung, string $hinweis): void
{
    if (!$bedingung) {
        throw new RuntimeException($hinweis);
    }
}

// --- TOTP (RFC 6238, Anhang B, SHA-1, geschlüsselt mit "12345678901234567890") ---
$rfcSchluessel = '12345678901234567890';

pruefe('totp: RFC-Vektor Zeit 59 (6 Stellen)', static function () use ($rfcSchluessel): void {
    // RFC gibt 8 Stellen an (94287082); die letzten sechs sind 287082.
    gleich('287082', Totp::codeAt($rfcSchluessel, 1), 'Schritt 1');
});

pruefe('totp: RFC-Vektor Zeit 1111111109', static function () use ($rfcSchluessel): void {
    gleich('081804', Totp::codeAt($rfcSchluessel, intdiv(1111111109, 30)), 'Schritt 37037036');
});

pruefe('totp: base32 Hin- und Rückweg', static function (): void {
    $bin = random_bytes(20);
    gleich($bin, Totp::base32Decode(Totp::base32Encode($bin)));
});

pruefe('totp: Code passt im Fenster und liefert den Schritt', static function () use ($rfcSchluessel): void {
    $secret = Totp::base32Encode($rfcSchluessel);
    gleich(1, Totp::match($secret, '287082', 0, 59), 'gültiger Code bei Zeit 59');
});

pruefe('totp: derselbe Code zweimal wird abgewiesen', static function () use ($rfcSchluessel): void {
    $secret = Totp::base32Encode($rfcSchluessel);
    gleich(null, Totp::match($secret, '287082', 1, 59), 'Wiederverwendung');
});

pruefe('totp: falscher Code wird abgewiesen', static function () use ($rfcSchluessel): void {
    $secret = Totp::base32Encode($rfcSchluessel);
    gleich(null, Totp::match($secret, '000000', 0, 59));
});

// --- Zeitpläne ---
pruefe('cron: gültiger Ausdruck', static function (): void {
    wahr(CronExpression::isValid('0 3 * * *'), 'tägliche Zeit sollte gültig sein');
});

pruefe('cron: ungültiger Ausdruck', static function (): void {
    wahr(!CronExpression::isValid('99 * * * *'), 'Minute 99 darf nicht gültig sein');
});

pruefe('cron: Beschreibung für einen gültigen Ausdruck', static function (): void {
    wahr(is_string(CronExpression::describe('0 3 * * *')), 'täglicher Plan sollte beschrieben werden');
});

pruefe('cron: Beschreibung für einen ungültigen Ausdruck fehlt', static function (): void {
    gleich(null, CronExpression::describe('99 * * * *'));
});

// --- Protokoll-Drehdateien ---
pruefe('logs: gedrehte Dateien in Nummernfolge, Fremdnamen ausgeschlossen', static function (): void {
    $ordner = sys_get_temp_dir() . '/sv-tests-' . bin2hex(random_bytes(4));
    mkdir($ordner);
    try {
        foreach (['access.log', 'access.log.1', 'access.log.2.gz', 'access.log.10', 'access.log.1.bak', 'access.log.x'] as $datei) {
            file_put_contents($ordner . '/' . $datei, 'x');
        }
        mkdir($ordner . '/access.log.3');

        $namen = array_column(LogManager::rotated($ordner . '/access.log'), 'name');
        gleich(['access.log.1', 'access.log.2.gz', 'access.log.10'], $namen);
    } finally {
        foreach (glob($ordner . '/*') ?: [] as $datei) {
            is_dir($datei) ? rmdir($datei) : unlink($datei);
        }
        rmdir($ordner);
    }
});

pruefe('logs: fehlender Ordner ergibt leere Liste', static function (): void {
    gleich([], LogManager::rotated('/nicht/vorhanden/access.log'));
});

// --- Zugriffsauswertung ---
pruefe('stats: Anfragen, Klassen, Pfade ohne Query, IPs, Bytes und Tage', static function (): void {
    $zeilen = [
        '203.0.113.5 - - [26/Nov/2026:10:00:00 +0100] "GET /index.html?x=1 HTTP/1.1" 200 512 "-" "UA"',
        '203.0.113.5 - - [26/Nov/2026:10:01:00 +0100] "GET /index.html HTTP/1.1" 404 100 "-" "UA"',
        '198.51.100.7 - - [25/Nov/2026:23:59:00 +0100] "POST /api HTTP/1.1" 500 - "-" "UA"',
        'das ist keine Protokollzeile',
        '',
    ];
    $r = AccessStats::fromLines($zeilen);

    gleich(3, $r['requests'], 'Anfragen');
    gleich(1, $r['skipped'], 'übersprungen (Leerzeile zählt nicht)');
    gleich(612, $r['bytes'], 'Bytes, "-" zählt nicht');
    gleich(1, $r['classes']['2xx'], '2xx');
    gleich(1, $r['classes']['4xx'], '4xx');
    gleich(1, $r['classes']['5xx'], '5xx');
    gleich(2, $r['paths']['/index.html'] ?? 0, 'Query-String abgeschnitten');
    gleich(2, $r['ips']['203.0.113.5'] ?? 0, 'IP-Zähler');
    gleich(2, $r['days']['2026-11-26'] ?? 0, 'Tageszähler');
    gleich(1, $r['days']['2026-11-25'] ?? 0, 'Tageszähler Vortag');
    gleich([['code' => 404, 'path' => '/index.html', 'count' => 1], ['code' => 500, 'path' => '/api', 'count' => 1]],
        $r['errors'], 'Fehler je Pfad, ohne 2xx');
});

pruefe('stats: Fehler je Pfad und Code, häufigste zuerst, Pfad mit Leerzeichen', static function (): void {
    $zeile = static fn (string $pfad, int $code): string => '203.0.113.9 - - [27/Nov/2026:10:00:00 +0100] "GET ' . $pfad . ' HTTP/1.1" ' . $code . ' 10 "-" "UA"';
    $r = AccessStats::fromLines([
        $zeile('/.git/config', 403), $zeile('/.git/config', 403), $zeile('/.git/config', 403),
        $zeile('/wp-login.php', 404), $zeile('/wp-login.php', 404),
        $zeile('/.git/config', 404), $zeile('/ok', 200), $zeile('/a%20b', 404),
    ]);
    gleich(['code' => 403, 'path' => '/.git/config', 'count' => 3], $r['errors'][0], 'häufigster zuerst');
    gleich(['code' => 404, 'path' => '/wp-login.php', 'count' => 2], $r['errors'][1], 'zweiter');
    gleich(4, count($r['errors']), 'Code und Pfad getrennt gezählt, 200 nicht dabei');
});

pruefe('stats: fehlende Datei ergibt leere Auswertung', static function (): void {
    $r = AccessStats::fromFile('/nicht/vorhanden/access.log');
    gleich(0, $r['requests']);
});

// --- Webhook-Nutzlast ---
pruefe('webhook: Discord bekommt content, begrenzt auf 2000 Zeichen', static function (): void {
    $p = \Sernuvio\Core\NotificationManager::payload(
        'https://discord.com/api/webhooks/1/abc', 'Betreff', str_repeat('x', 3000), 'srv', '2026-11-26 10:00:00'
    );
    gleich(['content'], array_keys($p), 'Schlüssel');
    gleich(2000, mb_strlen($p['content']), 'Länge');
});

pruefe('webhook: andere Adressen bekommen subject, text, host und time', static function (): void {
    $p = \Sernuvio\Core\NotificationManager::payload(
        'https://hooks.example.com/x', 'Betreff', 'Text', 'srv', '2026-11-26 10:00:00'
    );
    gleich(['subject' => 'Betreff', 'text' => 'Text', 'host' => 'srv', 'time' => '2026-11-26 10:00:00'], $p);
});

pruefe('webhook: Discord-Unterdomäne erkannt, fremde Domäne mit Discord im Namen nicht', static function (): void {
    $a = \Sernuvio\Core\NotificationManager::payload('https://ptb.discord.com/api/webhooks/1/a', 's', 't', 'h', 'z');
    gleich(['content'], array_keys($a));
    $b = \Sernuvio\Core\NotificationManager::payload('https://discord.com.evil.example/x', 's', 't', 'h', 'z');
    gleich(['subject', 'text', 'host', 'time'], array_keys($b));
});

pruefe('webhook: Telegram bekommt chat_id und text, begrenzt auf 4096 Zeichen', static function (): void {
    $p = \Sernuvio\Core\NotificationManager::payload(
        'https://api.telegram.org/bot123:abc/sendMessage?chat_id=-1001', 'Betreff', str_repeat('y', 5000), 'srv', 'z'
    );
    gleich(['chat_id', 'text'], array_keys($p), 'Schlüssel');
    gleich('-1001', $p['chat_id'], 'chat_id');
    gleich(4096, mb_strlen($p['text']), 'Länge');
});

pruefe('webhook: Adressprüfung', static function (): void {
    $pruefe = [\Sernuvio\Core\NotificationManager::class, 'webhookProblem'];
    gleich(null, $pruefe(''), 'leer ist erlaubt (kein Webhook)');
    gleich(null, $pruefe('https://hooks.example.com/x'), 'gewöhnliche https-Adresse');
    gleich('notifications.error_webhook', $pruefe('http://hooks.example.com/x'), 'ohne https');
    gleich('notifications.error_webhook', $pruefe('https://hooks.example.com/a b'), 'mit Leerzeichen');
    gleich(null, $pruefe('https://api.telegram.org/bot123:abc/sendMessage?chat_id=-1001'), 'Telegram vollständig');
    gleich('notifications.error_telegram', $pruefe('https://api.telegram.org/bot123:abc/sendMessage'), 'Telegram ohne Chat');
    gleich('notifications.error_telegram', $pruefe('https://api.telegram.org/sendMessage?chat_id=1'), 'Telegram ohne Token-Pfad');
});

// --- Vorschaubild-Pfad ---
pruefe('vorschau: Pfadprüfung', static function (): void {
    $pruefe = [\Sernuvio\Core\ScreenshotManager::class, 'pathProblem'];
    gleich(null, $pruefe('/'), 'Startseite');
    gleich(null, $pruefe('/shop?x=1'), 'Unterseite mit Abfrage');
    gleich('flash.shot_path_invalid', $pruefe('shop'), 'ohne führenden Schrägstrich');
    gleich('flash.shot_path_invalid', $pruefe(''), 'leer');
    gleich('flash.shot_path_invalid', $pruefe('/a b'), 'Leerzeichen');
    gleich('flash.shot_path_invalid', $pruefe('/../etc'), 'Zwei Punkte');
    gleich('flash.shot_path_invalid', $pruefe('/a\\b'), 'Backslash');
    gleich('flash.shot_path_invalid', $pruefe('/' . str_repeat('x', 200)), 'zu lang');
});

pruefe('vorschau: Verkleinern behält das Seitenverhältnis', static function (): void {
    if (!function_exists('imagecreatetruecolor')) {
        return; // ohne GD nicht prüfbar, dann wird der Test ausgelassen
    }
    $dir = sys_get_temp_dir() . '/sv-shrink-' . bin2hex(random_bytes(3));
    mkdir($dir);
    try {
        $quelle = $dir . '/gross.png';
        $ziel = $dir . '/klein.png';
        $bild = imagecreatetruecolor(800, 400);
        imagepng($bild, $quelle);
        imagedestroy($bild);

        gleich(true, \Sernuvio\Core\ScreenshotManager::shrinkImage($quelle, $ziel, 320), 'geschrieben');
        gleich(320, getimagesize($ziel)[0], 'Breite');
        gleich(160, getimagesize($ziel)[1], 'Höhe im Verhältnis');
    } finally {
        foreach (glob($dir . '/*') ?: [] as $datei) {
            unlink($datei);
        }
        rmdir($dir);
    }
});

// --- Traffic-Grenze ---
pruefe('traffic: Grenze', static function (): void {
    $pruefe = [\Sernuvio\Core\QuotaManager::class, 'trafficExceeded'];
    gleich(false, $pruefe(10, 0), 'ohne Grenze');
    gleich(false, $pruefe(99, 100), 'darunter');
    gleich(true, $pruefe(100, 100), 'genau erreicht');
    gleich(true, $pruefe(150, 100), 'darüber');
});

// --- Webhook zum Veröffentlichen ---
pruefe('git-webhook: Signatur nach HMAC-SHA256-Testvektor', static function (): void {
    // Vektor: HMAC-SHA256("The quick brown fox jumps over the lazy dog", Schlüssel "key")
    $body = 'The quick brown fox jumps over the lazy dog';
    $gut = 'sha256=f7bc83f430538424b13298e6aa6fb143ef4d59a14946175997479dbc2d1a3cd8';
    $ok = [\Sernuvio\Core\GitWebhook::class, 'signatureValid'];
    gleich(true, $ok($body, $gut, 'key'), 'gültige Signatur');
    gleich(false, $ok($body, str_replace('sha256=f', 'sha256=0', $gut), 'key'), 'verfälscht');
    gleich(false, $ok($body, substr($gut, 7), 'key'), 'ohne Präfix');
    gleich(false, $ok($body, $gut, 'anders'), 'falsches Geheimnis');
    gleich(false, $ok($body, $gut, ''), 'leeres Geheimnis');
    gleich(false, $ok($body . ' ', $gut, 'key'), 'verändertes Body');
});

pruefe('git-webhook: Branch aus dem Push', static function (): void {
    $b = [\Sernuvio\Core\GitWebhook::class, 'pushedBranch'];
    gleich('main', $b('{"ref":"refs/heads/main"}'), 'Branch');
    gleich('feature/x', $b('{"ref":"refs/heads/feature/x"}'), 'Branch mit Schrägstrich');
    gleich(null, $b('{"ref":"refs/tags/v1"}'), 'Tag zählt nicht');
    gleich(null, $b('kein json'), 'ungültiges JSON');
    gleich(null, $b('{}'), 'ohne ref');
});

pruefe('git-webhook: Geheimnis ist lang genug', static function (): void {
    gleich(40, strlen(\Sernuvio\Core\GitWebhook::newSecret()));
});

// --- Entfernte Kopie: Signatur und Adressen ---
pruefe('s3: Signatur stimmt mit dem Beispiel von AWS überein', static function (): void {
    $kopf = \Sernuvio\Core\SigV4::sign(
        'GET', 'examplebucket.s3.amazonaws.com', '/test.txt', '', 'us-east-1',
        'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
        new \DateTimeImmutable('2013-05-24T00:00:00Z'),
        ['range' => 'bytes=0-9']
    );
    wahr(str_ends_with($kopf['authorization'], 'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41'),
        'Signatur weicht ab: ' . $kopf['authorization']);
});

pruefe('remote: Adressprüfung für S3 und FTPS', static function (): void {
    $schluessel = 'AKIAABCDEFGH12345678';
    gleich(null, \Sernuvio\Core\BackupRemote::problem('s3://s3.eu-central-1.amazonaws.com/sicherung/web?region=eu-central-1', $schluessel), 'gültige S3-Adresse');
    gleich('backup.remote_invalid', \Sernuvio\Core\BackupRemote::problem('s3://s3.example.com/Gross?region=eu-central-1', $schluessel), 'Bucket mit Großbuchstaben');
    gleich('backup.remote_invalid', \Sernuvio\Core\BackupRemote::problem('s3://s3.example.com/bucket', $schluessel), 'ohne Region');
    gleich('backup.remote_invalid', \Sernuvio\Core\BackupRemote::problem('s3://s3.example.com/bucket?region=eu-central-1', 'kurz'), 'Schlüssel zu kurz');
    gleich(null, \Sernuvio\Core\BackupRemote::problem('ftps://ftp.example.com/backups', 'anna'), 'gültiges FTPS');
    gleich('backup.remote_invalid', \Sernuvio\Core\BackupRemote::problem('ftp://ftp.example.com/backups', 'anna'), 'Klartext-FTP');
    gleich('https://s3.example.com/bucket/pre/a%20b.tar.gz', \Sernuvio\Core\BackupRemote::target('s3://s3.example.com/bucket/pre?region=x', 'a b.tar.gz'), 'S3-Zieladresse');
    $hostkey = 'ssh-ed25519:AAAAC3NzaC1lZDI1NTE5AAAAIAfXwTxKdP4EZOOQGwRp7YEGAb201abyAN+1imlBoMAK';
    gleich(null, \Sernuvio\Core\BackupRemote::problem('sftp://ftp.example.com/backups?hostkey=' . $hostkey, 'anna'), 'gültige SFTP-Adresse');
    gleich('backup.remote_invalid', \Sernuvio\Core\BackupRemote::problem('sftp://ftp.example.com/backups', 'anna'), 'SFTP ohne Host-Schlüssel');
    gleich('backup.remote_invalid', \Sernuvio\Core\BackupRemote::problem('sftp://ftp.example.com/a b?hostkey=' . $hostkey, 'anna'), 'SFTP mit Leerzeichen im Pfad');
    gleich('[ftp.example.com]:2222 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAfXwTxKdP4EZOOQGwRp7YEGAb201abyAN+1imlBoMAK' . "\n", \Sernuvio\Core\BackupRemote::knownHostsLine('sftp://ftp.example.com:2222/backups?hostkey=' . $hostkey), 'known_hosts mit Port');
    gleich('sftp://ftp.example.com/backups/a.tar.gz', \Sernuvio\Core\BackupRemote::target('sftp://ftp.example.com/backups?hostkey=' . $hostkey, 'a.tar.gz'), 'SFTP-Zieladresse ohne Abfrage');
});

// --- Ereignisprotokoll ---
pruefe('audit: Steuerzeichen raus, Länge begrenzt', static function (): void {
    gleich('a b c', \Sernuvio\Core\AuditLog::clean("a\nb\tc", 50), 'Steuerzeichen');
    gleich(5, mb_strlen(\Sernuvio\Core\AuditLog::clean(str_repeat('ä', 20), 5)), 'Länge in Zeichen');
});

// --- DNS ---
pruefe('dns: Zone und Name', static function (): void {
    gleich('example.com.', \Sernuvio\Core\DnsRecords::zone('Example.COM.'), 'Zone normalisiert');
    gleich(null, \Sernuvio\Core\DnsRecords::zone('localhost'), 'ohne Punkt keine Zone');
    gleich(null, \Sernuvio\Core\DnsRecords::zone('-bad.example.com'), 'Bindestrich vorne');
    gleich('example.com.', \Sernuvio\Core\DnsRecords::recordName('example.com.', '@'), 'Apex');
    gleich('www.example.com.', \Sernuvio\Core\DnsRecords::recordName('example.com.', 'www'), 'relativer Name');
    gleich('mail.example.com.', \Sernuvio\Core\DnsRecords::recordName('example.com.', 'mail.example.com'), 'vollständiger Name');
    gleich(null, \Sernuvio\Core\DnsRecords::recordName('example.com.', 'fremd.example.org'), 'außerhalb der Zone');
    gleich(null, \Sernuvio\Core\DnsRecords::recordName('example.com.', 'a b'), 'Leerzeichen im Namen');
});

pruefe('dns: TTL-Grenzen', static function (): void {
    gleich(60, \Sernuvio\Core\DnsRecords::ttl('60'), 'untere Grenze');
    gleich(86400, \Sernuvio\Core\DnsRecords::ttl(86400), 'obere Grenze');
    gleich(null, \Sernuvio\Core\DnsRecords::ttl(59), 'zu klein');
    gleich(null, \Sernuvio\Core\DnsRecords::ttl(86401), 'zu groß');
    gleich(null, \Sernuvio\Core\DnsRecords::ttl('12x'), 'keine Zahl');
});

pruefe('dns: Inhalte je Typ', static function (): void {
    gleich('192.0.2.10', \Sernuvio\Core\DnsRecords::content('A', '192.0.2.10'), 'A');
    gleich(null, \Sernuvio\Core\DnsRecords::content('A', '2001:db8::1'), 'A mit IPv6');
    gleich('2001:db8::1', \Sernuvio\Core\DnsRecords::content('AAAA', '2001:db8::1'), 'AAAA');
    gleich('10 mail.example.com.', \Sernuvio\Core\DnsRecords::content('MX', '10 mail.example.com'), 'MX');
    gleich(null, \Sernuvio\Core\DnsRecords::content('MX', '70000 mail.example.com'), 'MX-Priorität zu groß');
    gleich('10 5 443 srv.example.com.', \Sernuvio\Core\DnsRecords::content('SRV', '10 5 443 srv.example.com'), 'SRV');
    gleich('"v=spf1 -all"', \Sernuvio\Core\DnsRecords::content('TXT', 'v=spf1 -all'), 'TXT in Anführungszeichen');
    gleich(null, \Sernuvio\Core\DnsRecords::content('TXT', 'a"b'), 'TXT mit Anführungszeichen');
    gleich('0 issue "letsencrypt.org"', \Sernuvio\Core\DnsRecords::content('CAA', '0 issue "letsencrypt.org"'), 'CAA');
    gleich(null, \Sernuvio\Core\DnsRecords::content('SOA', 'x'), 'unbekannter Typ');
    gleich(null, \Sernuvio\Core\DnsRecords::content('A', "1.2.3.4\n"), 'Steuerzeichen');
});

pruefe('dns: RRset-Körper', static function (): void {
    $körper = \Sernuvio\Core\DnsRecords::ersetzen('www.example.com.', 'A', 300, ['192.0.2.1', '192.0.2.2']);
    gleich('REPLACE', $körper['changetype'], 'Änderungsart');
    gleich([['content' => '192.0.2.1', 'disabled' => false], ['content' => '192.0.2.2', 'disabled' => false]], $körper['records'], 'Inhalte');
    gleich('DELETE', \Sernuvio\Core\DnsRecords::loeschen('www.example.com.', 'A')['changetype'], 'Löschen');
});

pruefe('dns: nur lokale API-Adresse', static function (): void {
    wahr(\Sernuvio\Core\PowerDns::validUrl('http://127.0.0.1:8081'), 'Loopback erlaubt');
    wahr(\Sernuvio\Core\PowerDns::validUrl('http://localhost:8081'), 'localhost erlaubt');
    wahr(!\Sernuvio\Core\PowerDns::validUrl('http://10.0.0.5:8081'), 'fremde Adresse abgelehnt');
    wahr(!\Sernuvio\Core\PowerDns::validUrl('https://127.0.0.1:8081'), 'https abgelehnt');
    wahr(!\Sernuvio\Core\PowerDns::validUrl('http://user:pw@127.0.0.1:8081'), 'Zugangsdaten abgelehnt');
});

// --- Mail ---
pruefe('mail: Adressen und Domains', static function (): void {
    gleich('info', \Sernuvio\Core\MailManager::localPart('Info'), 'lokaler Teil');
    gleich(null, \Sernuvio\Core\MailManager::localPart('.info'), 'Punkt vorne');
    gleich(null, \Sernuvio\Core\MailManager::localPart('a b'), 'Leerzeichen');
    gleich('example.com', \Sernuvio\Core\MailManager::domain(' example.com '), 'Domain');
    gleich(null, \Sernuvio\Core\MailManager::domain('nur-einwort'), 'ohne Punkt');
    gleich('a@b.org', \Sernuvio\Core\MailManager::destination('A@B.org'), 'Ziel');
    gleich(null, \Sernuvio\Core\MailManager::destination('keine-adresse'), 'kein @');
});

pruefe('mail: Passwort-Regeln und SHA512-CRYPT', static function (): void {
    wahr(!\Sernuvio\Core\MailManager::validPassword('kurz'), 'zu kurz');
    wahr(\Sernuvio\Core\MailManager::validPassword('ein sicheres Passwort'), 'lang genug');
    wahr(!\Sernuvio\Core\MailManager::validPassword("langes\nPasswort1234"), 'Steuerzeichen');
    $hash = \Sernuvio\Core\MailManager::hashPassword('ein sicheres Passwort');
    wahr(preg_match('/^\$6\$[.\/0-9A-Za-z]{1,16}\$[.\/0-9A-Za-z]{86}$/', $hash) === 1, 'Format passt zum Helfer: ' . $hash);
    wahr(crypt('ein sicheres Passwort', $hash) === $hash, 'Hash prüft das Passwort');
});

pruefe('mail: Zustand für den Helfer', static function (): void {
    $zustand = \Sernuvio\Core\MailManager::state(
        [['domain' => 'example.com', 'dkim_selector' => 'sernuvio', 'dkim_private' => '']],
        [['domain' => 'example.com', 'local_part' => 'info', 'password_hash' => '$6$x$y']],
        [['domain' => 'example.com', 'local_part' => 'hilfe', 'destination' => 'a@b.org']]
    );
    gleich('info@example.com', $zustand['accounts'][0]['address'], 'Konto-Adresse');
    gleich('hilfe@example.com', $zustand['aliases'][0]['source'], 'Alias-Quelle');
    gleich('a@b.org', $zustand['aliases'][0]['destination'], 'Alias-Ziel');
});

pruefe('mail: DKIM-Schlüssel und TXT-Eintrag', static function (): void {
    $schluessel = \Sernuvio\Core\MailManager::generateDkim();
    wahr(str_contains($schluessel['private'], 'PRIVATE KEY'), 'privater Schlüssel als PEM');
    wahr(preg_match('/^[A-Za-z0-9+\/=]+$/', $schluessel['public']) === 1, 'öffentlicher Teil ohne Kopfzeilen');
    gleich('v=DKIM1; k=rsa; p=' . $schluessel['public'], \Sernuvio\Core\MailManager::dkimRecord($schluessel['public']), 'TXT-Eintrag');
});

pruefe('mail: DNS bestätigt nur einen eindeutigen DKIM-Schlüssel', static function (): void {
    $schluessel = 'YWJjZA==';
    $status = static fn (array|false $antwort): string =>
        \Sernuvio\Core\MailManager::evaluateDkimDns($antwort, $schluessel);

    gleich('verified', $status([['txt' => 'v=DKIM1; p=YWJj ZA==; t=s;']]), 'optionale Tags und Leerzeichen');
    gleich('verified', $status([['txt' => 'k=rsa; p=YWJjZA==']]), 'DKIM-Version als Standard');
    gleich('missing', $status([]), 'kein TXT-Eintrag');
    gleich('unavailable', $status(false), 'DNS-Abfrage fehlgeschlagen');
    gleich('mismatch', $status([['txt' => 'p=YWJjZQ==']]), 'fremder Schlüssel');
    gleich('mismatch', $status([['txt' => 'p=']]), 'widerrufener Schlüssel');
    gleich('mismatch', $status([['txt' => 'k=ed25519; p=YWJjZA==']]), 'falscher Schlüsseltyp');
    gleich('mismatch', $status([['txt' => 'v=DKIM2; p=YWJjZA==']]), 'falsche Version');
    gleich('mismatch', $status([['txt' => 'p=YWJjZA==; p=YWJjZA==']]), 'doppeltes Tag');
    gleich('mismatch', $status([['txt' => 'p=YWJjZA=='], ['txt' => 'p=YWJjZQ==']]), 'mehrere TXT-Einträge');
});

// --- Eigener PHP-FPM-Pool je Webseite ---
pruefe('fpm: Name, Socket und Inhalt', static function (): void {
    $seite = ['id' => 7, 'domain' => 'example.com', 'document_root' => '/var/www/vhosts/example.com/httpdocs/', 'fpm_pool' => 1];
    $name = \Sernuvio\Core\FpmPool::name($seite);
    wahr(preg_match('/^sernuvio-[a-f0-9]{20}$/', $name) === 1, 'Poolname: ' . $name);
    gleich('/run/php/' . $name . '.sock', \Sernuvio\Core\FpmPool::socket($seite), 'Socket');
    $inhalt = \Sernuvio\Core\FpmPool::config($seite, 'www-data', 5);
    gleich(null, \Sernuvio\Core\FpmPool::check($inhalt, $name, 'www-data'), 'erzeugter Inhalt besteht die Prüfung');
    wahr(str_contains($inhalt, 'chdir = /var/www/vhosts/example.com/httpdocs') && !str_contains($inhalt, 'httpdocs/\n'), 'chdir ohne Schrägstrich am Ende');
    wahr(str_contains($inhalt, 'php_admin_value[open_basedir] = /var/www/vhosts/example.com/httpdocs/:/tmp/'), 'open_basedir');
});

pruefe('fpm: Prüfung lehnt Fremdes ab', static function (): void {
    $name = 'sernuvio-0123456789abcdef0123';
    $kopf = '[' . $name . ']' . "\n";
    wahr(\Sernuvio\Core\FpmPool::check($kopf . "user = root\n", $name, 'www-data') !== null, 'root als Benutzer');
    wahr(\Sernuvio\Core\FpmPool::check($kopf . "user = www-data\nlisten = /run/php/other.sock\n", $name, 'www-data') !== null, 'fremder Socket');
    wahr(\Sernuvio\Core\FpmPool::check($kopf . "user = www-data\nauto_prepend_file = /etc/x\n", $name, 'www-data') !== null, 'unbekannte Richtlinie');
    wahr(\Sernuvio\Core\FpmPool::check($kopf . "pm.max_children = 500\n", $name, 'www-data') !== null, 'zu viele Kinder');
    wahr(\Sernuvio\Core\FpmPool::check("[anders]\n", $name, 'www-data') !== null, 'falscher Abschnittsname');
    wahr(\Sernuvio\Core\FpmPool::check($kopf . "chdir = /var/www/../etc\n", $name, 'www-data') !== null, 'Pfad mit ..');
});

// --- Kontingent und Weiterleitung je Postfach ---
pruefe('Postfach: Kontingent und Weiterleitung prüfen', static function (): void {
    gleich(0, \Sernuvio\Core\MailManager::quotaMb(''), 'leer = keine Grenze');
    gleich(500, \Sernuvio\Core\MailManager::quotaMb(' 500 '), 'Zahl');
    gleich(null, \Sernuvio\Core\MailManager::quotaMb('-1'), 'negativ');
    gleich(null, \Sernuvio\Core\MailManager::quotaMb('1.5'), 'Komma');
    gleich(null, \Sernuvio\Core\MailManager::quotaMb('2000000'), 'zu groß');
    gleich('', \Sernuvio\Core\MailManager::mailboxForward('', 'a@b.de'), 'leer = aus');
    gleich('x@y.de', \Sernuvio\Core\MailManager::mailboxForward('X@Y.de', 'a@b.de'), 'Ziel');
    gleich(null, \Sernuvio\Core\MailManager::mailboxForward('A@b.de', 'a@b.de'), 'nicht auf sich selbst');
});
pruefe('Mail: Vorschläge aus den Domains der Webseiten', static function (): void {
    gleich(['example.org', 'shop.example.com'],
        \Sernuvio\Core\MailManager::candidates(['www.example.com', 'Example.com', 'shop.example.com', 'example.org', 'kaputt_'], ['example.com']),
        'ohne www, ohne vorhandene, ohne ungültige, sortiert');
});
pruefe('Postfach: Verbrauch aus doveadm lesen', static function (): void {
    $aus = "Username\tQuota name\tType\tValue\tLimit\t%\nmax@a.test\tPostfach\tSTORAGE\t3616\t1024\t353\nmax@a.test\tPostfach\tMESSAGE\t5\t-\t0\ninfo@a.test\tPostfach\tSTORAGE\t12\t-\t0\n";
    $v = \Sernuvio\Core\MailManager::parseQuota($aus);
    gleich(['used_kb' => 3616, 'limit_kb' => 1024], $v['max@a.test'], 'mit Grenze');
    gleich(['used_kb' => 12, 'limit_kb' => null], $v['info@a.test'], 'ohne Grenze');
    gleich(2, count($v), 'nur STORAGE-Zeilen');
});

// --- Mail in Sicherungen ---
pruefe('Sicherung: Mail-Domains einer Webseite', static function (): void {
    $w = ['domain' => 'example.com', 'aliases' => "www.example.com example.org"];
    gleich(['example.com', 'example.org'], \Sernuvio\Core\MailBackup::domainsFor($w, ['example.org', 'fremd.de', 'Example.com']), 'Domain und Alias');
    gleich([], \Sernuvio\Core\MailBackup::domainsFor($w, ['fremd.de']), 'keine');
    wahr(in_array('mail', \Sernuvio\Core\BackupManager::cleanScope(['mail', 'files', 'quatsch']), true), 'Umfang mail bekannt');
});

// --- Wildcard-Zertifikate ---
pruefe('Zertifikate: Wildcard deckt genau eine Ebene', static function (): void {
    $z = ['example.com', '*.example.com'];
    wahr(\Sernuvio\Core\CertManager::nameCovered('www.example.com', $z), 'www');
    wahr(\Sernuvio\Core\CertManager::nameCovered('example.com', $z), 'Apex ausdrücklich');
    wahr(!\Sernuvio\Core\CertManager::nameCovered('a.b.example.com', $z), 'zwei Ebenen nicht');
    wahr(!\Sernuvio\Core\CertManager::nameCovered('example.com', ['*.example.com']), 'Apex nicht durch Wildcard');
    wahr(!\Sernuvio\Core\CertManager::nameCovered('evilexample.com', $z), 'kein Suffix-Trick');
});
pruefe('Zertifikate: Namen für Wildcard und weitere Hostnamen', static function (): void {
    $n = \Sernuvio\Core\CertManager::wildcardNames('example.com', ['www.example.com', 'shop.example.com', 'example.org', 'a.b.example.com']);
    gleich(['example.com', '*.example.com'], $n['wildcard'], 'Basis');
    gleich(['example.org', 'a.b.example.com'], $n['extra'], 'nur nicht abgedeckte');
});
pruefe('Zertifikate: Delegation und Zone', static function (): void {
    wahr(\Sernuvio\Core\CertManager::delegatedTo(['NS1.Example.net.', 'other.net'], ['ns1.example.net.']), 'gefunden');
    wahr(!\Sernuvio\Core\CertManager::delegatedTo(['ns.fremd.de'], ['ns1.example.net.']), 'fremd');
    wahr(!\Sernuvio\Core\CertManager::delegatedTo([], ['ns1.example.net.']), 'nichts gefunden');
    gleich('sub.example.com.', \Sernuvio\Core\DnsRecords::zoneFor('www.sub.example.com', ['example.com.', 'sub.example.com.']), 'längste Zone');
    gleich('example.com.', \Sernuvio\Core\DnsRecords::zoneFor('example.com', ['example.com.']), 'Apex');
    gleich(null, \Sernuvio\Core\DnsRecords::zoneFor('notexample.com', ['example.com.']), 'kein Suffix-Trick');
});

// --- Mail-Extras ---
pruefe('Mail: Weiterleitung ganzer Domains', static function (): void {
    gleich('', \Sernuvio\Core\MailManager::forwardTarget('  ', 'a.de'), 'leer = aus');
    gleich('b.de', \Sernuvio\Core\MailManager::forwardTarget('B.de', 'a.de'), 'klein geschrieben');
    gleich(null, \Sernuvio\Core\MailManager::forwardTarget('a.de', 'a.de'), 'nicht auf sich selbst');
    gleich(null, \Sernuvio\Core\MailManager::forwardTarget('info@b.de', 'a.de'), 'keine Adresse');
    gleich(null, \Sernuvio\Core\MailManager::forwardTarget('localhost', 'a.de'), 'Name ohne Punkt');
});
pruefe('Mail: Catch-All', static function (): void {
    gleich('', \Sernuvio\Core\MailManager::catchAll('', 'a.de', []), 'leer = aus');
    gleich('chef@b.de', \Sernuvio\Core\MailManager::catchAll('Chef@B.de', 'a.de', []), 'fremde Domain frei');
    gleich('info@a.de', \Sernuvio\Core\MailManager::catchAll('info@a.de', 'a.de', ['info']), 'eigenes Postfach');
    gleich(null, \Sernuvio\Core\MailManager::catchAll('fehlt@a.de', 'a.de', ['info']), 'kein Postfach: Schleife');
    gleich(null, \Sernuvio\Core\MailManager::catchAll('kein-at', 'a.de', []), 'ungültig');
});
pruefe('Mail: Abwesenheitsnotiz prüfen und als Sieve maskieren', static function (): void {
    gleich("Hallo\nZeile", \Sernuvio\Core\MailManager::vacationText("Hallo\r\nZeile  "), 'Zeilenenden vereinheitlicht');
    gleich(null, \Sernuvio\Core\MailManager::vacationText("a\x00b"), 'Nullbyte');
    gleich(null, \Sernuvio\Core\MailManager::vacationText(str_repeat('x', 4001)), 'zu lang');
    gleich(null, \Sernuvio\Core\MailManager::vacationSubject("a\nb"), 'Betreff mit Umbruch');
    $skript = \Sernuvio\Core\MailManager::vacationScript('Bin "weg"', "C:\\Pfad\nGrüße");
    gleich("require [\"vacation\"];\nvacation :days 3 :subject \"Bin \\\"weg\\\"\" \"C:\\\\Pfad\nGrüße\";\n", $skript, 'maskiert');
    wahr(str_contains(\Sernuvio\Core\MailManager::vacationScript('', 'x'), '"Automatische Antwort"'), 'Standardbetreff');
});
pruefe('Mail: Zustand mit Zusatzfeldern und Vorgaben', static function (): void {
    $z = \Sernuvio\Core\MailManager::state(
        [['domain' => 'a.de', 'dkim_selector' => 's', 'dkim_private' => '', 'spam_filter' => 0, 'catch_all' => 'x@b.de', 'forward_to' => ''],
         ['domain' => 'c.de', 'dkim_selector' => 's', 'dkim_private' => '']],
        [['domain' => 'a.de', 'local_part' => 'info', 'password_hash' => 'h', 'vacation_subject' => 'S', 'vacation_text' => 'T']],
        []
    );
    gleich(false, $z['domains'][0]['spam_filter'], 'Spamfilter aus');
    gleich(true, $z['domains'][1]['spam_filter'], 'Vorgabe an');
    gleich('', $z['domains'][1]['forward_to'], 'Vorgabe keine Weiterleitung');
    gleich('T', $z['accounts'][0]['vacation_text'], 'Text übergeben');
});

// --- DNS-Vorlagen ---
pruefe('DNS-Vorlagen: Standardeinträge mit gültigen Inhalten', static function (): void {
    $liste = \Sernuvio\Core\DnsTemplates::build('Example.com', '192.0.2.10', '2001:db8::10', 'mail.example.com', null);
    gleich(8, count($liste), 'ohne DKIM: A, AAAA, MX, SPF, DMARC, CAA und A/AAAA für mail.example.com');
    $namen = array_map(static fn (array $v): string => $v['type'] . ' ' . $v['name'], $liste);
    wahr(in_array('CAA example.com.', $namen, true), 'CAA am Apex');
    wahr(in_array('A example.com.', $namen, true), 'A am Apex mit Punkt');
    wahr(in_array('TXT _dmarc.example.com.', $namen, true), 'DMARC am Unterpunkt');
    foreach ($liste as $v) {
        wahr(str_ends_with($v['name'], '.'), 'Name endet auf Punkt: ' . $v['name']);
    }
    $spf = array_values(array_filter($liste, static fn (array $v): bool => $v['prefix'] === '"v=spf1'));
    gleich('"v=spf1 mx -all"', $spf[0]['content'] ?? null, 'SPF-Inhalt');
});
pruefe('DNS-Vorlagen: DKIM in Stücke, jedes unter 255 Zeichen', static function (): void {
    $schluessel = str_repeat('ABCD', 100);
    $liste = \Sernuvio\Core\DnsTemplates::build('example.com', '', '', 'mail.example.com', $schluessel);
    $dkim = array_values(array_filter($liste, static fn (array $v): bool => str_starts_with($v['name'], 'sernuvio._domainkey.')));
    wahr(count($dkim) === 1, 'DKIM-Eintrag vorhanden');
    preg_match_all('/"([^"]*)"/', $dkim[0]['content'] ?? '', $teile);
    wahr(count($teile[1]) >= 2, 'DKIM in mehrere Stücke geteilt');
    foreach ($teile[1] as $teil) {
        wahr(strlen($teil) <= 200, 'Stück zu lang');
    }
    gleich('v=DKIM1; k=rsa; p=' . $schluessel, implode('', $teile[1]), 'DKIM-Wert vollständig');
});
pruefe('DNS-Vorlagen: Mailname in der Zone bekommt A und AAAA', static function (): void {
    $liste = \Sernuvio\Core\DnsTemplates::build('example.com', '192.0.2.10', '2001:db8::10', 'mail.example.com', null);
    $namen = array_map(static fn (array $v): string => $v['type'] . ' ' . $v['name'], $liste);
    wahr(in_array('A mail.example.com.', $namen, true), 'A für mail.example.com');
    wahr(in_array('AAAA mail.example.com.', $namen, true), 'AAAA für mail.example.com');
    $fremd = \Sernuvio\Core\DnsTemplates::build('example.com', '192.0.2.10', '', 'host.anders.de', null);
    $namen = array_map(static fn (array $v): string => $v['type'] . ' ' . $v['name'], $fremd);
    wahr(!in_array('A host.anders.de.', $namen, true), 'kein Eintrag für fremden Mailnamen');
});
pruefe('DNS-Vorgaben: Konfiguration vor Erkennung, private Adressen verworfen', static function (): void {
    $d = \Sernuvio\Core\DnsTemplates::defaults([], ['ipv4' => '10.0.0.5', 'ipv6' => 'fd00::1', 'mail_host' => 'ispconfig', 'nameservers' => ['ns1']]);
    gleich('', $d['ipv4'], 'private IPv4 verworfen');
    gleich('', $d['ipv6'], 'ULA verworfen');
    gleich('', $d['mail_host'], 'Name ohne Punkt verworfen');
    gleich([], $d['nameservers'], 'NS ohne Punkt verworfen');
    $d = \Sernuvio\Core\DnsTemplates::defaults(['ipv4' => '203.0.113.7'], ['ipv4' => '198.51.100.1', 'mail_host' => 'Host.Example.com', 'nameservers' => ['host.example.com']]);
    gleich('203.0.113.7', $d['ipv4'], 'Konfiguration gewinnt');
    gleich('host.example.com', $d['mail_host'], 'Mailname klein, ohne Punkt am Ende');
    gleich(['host.example.com.'], $d['nameservers'], 'NS mit Punkt am Ende');
});
pruefe('DNS-Vorlagen: ungültige Zone ergibt nichts', static function (): void {
    gleich([], \Sernuvio\Core\DnsTemplates::build('nicht gültig_', '192.0.2.1', '', 'mail.x.de', null), 'leere Liste');
});

// --- Übersetzungen ---
pruefe('lang: jede Zertifikats-Aktion und jeder Sicherungsumfang hat einen Text', static function (): void {
    $de = require __DIR__ . '/../lang/de.php';
    foreach (\Sernuvio\Core\CertManager::ACTIONS as $aktion) {
        wahr(isset($de['cert.action_' . $aktion]), 'cert.action_' . $aktion);
    }
    foreach (\Sernuvio\Core\BackupManager::SCOPES as $teil) {
        wahr(isset($de['backup.scope_' . $teil]), 'backup.scope_' . $teil);
    }
});
pruefe('Webserver: Sperre versteckter Pfade in Vorlagen und Positivliste des Helfers', static function (): void {
    $nginx = file_get_contents(__DIR__ . '/../resources/vhost/nginx.php');
    $apache = file_get_contents(__DIR__ . '/../resources/vhost/apache.php');
    $helfer = file_get_contents(__DIR__ . '/../deploy/sernuvio-apply');
    $nginxZeile = 'if ($uri ~ "/\\.(?!well-known/|sernuvio-errors/)") { return 404; }';
    $apacheZeile = 'RewriteRule "(^|/)\\.(?!well-known/|sernuvio-errors/)" - [R=404,L]';
    wahr(str_contains($nginx, str_replace('\\', '\\\\', $nginxZeile)), 'nginx-Vorlage');
    wahr(str_contains($helfer, str_replace('\\', '\\\\', $nginxZeile)), 'Helfer kennt nginx-Zeile');
    wahr(str_contains($apache, $apacheZeile), 'Apache-Vorlage');
    wahr(str_contains($helfer, str_replace('\\', '\\\\', $apacheZeile)), 'Helfer kennt Apache-Zeile');
    wahr(str_contains($apache, '<DirectoryMatch "/\\.(?!well-known)[^/]+">'), 'Ordnersperre für alle Apache-Webseiten');
    wahr(preg_match('/if \(\$isolated\)[^}]*DirectoryMatch/s', $apache) !== 1, 'nicht nur für isolierte');
    // Die Regel selbst: was gesperrt wird und was nicht
    $re = '#/\.(?!well-known/|sernuvio-errors/)#';
    foreach (['/.git/config', '/.env', '/a/.svn/entries', '/.versteckt/x.php', '/geheim/.git/HEAD'] as $pfad) {
        wahr(preg_match($re, $pfad) === 1, 'gesperrt: ' . $pfad);
    }
    foreach (['/', '/index.php', '/.well-known/acme-challenge/abc', '/.well-known/security.txt', '/datei.tar.gz', '/a.b/c'] as $pfad) {
        wahr(preg_match($re, $pfad) !== 1, 'erlaubt: ' . $pfad);
    }
});
// --- Mail-Kontingente ---
pruefe('Mail-Kontingent: Benutzer vor Paket, leer heißt Paket, sonst keine Grenze', static function (): void {
    $q = \Sernuvio\Core\MailQuota::class;
    $paket = ['max_mail_domains' => 2, 'max_mailboxes' => 5, 'max_mail_aliases' => 0, 'max_mail_storage_mb' => 1000, 'mailbox_quota_mb' => 300];
    $g = $q::limit(['max_mailboxes' => 8, 'max_mail_domains' => null], $paket);
    gleich(8, $g['max_mailboxes'], 'Benutzer gewinnt');
    gleich(2, $g['max_mail_domains'], 'NULL übernimmt das Paket');
    gleich(0, $q::limit([], null)['max_mailboxes'], 'ohne Paket keine Grenze');
    wahr(!$q::limited($q::limit([], null)), 'ohne Grenze nicht begrenzt');
    wahr($q::limited($g), 'mit Grenze begrenzt');
    gleich(['max_mail_domains', 'max_mailboxes', 'max_mail_aliases', 'max_mail_storage_mb', 'mailbox_quota_mb'], $q::LIMITS, 'Felder');
    $de = require __DIR__ . '/../lang/de.php';
    foreach ($q::LIMITS as $feld) {
        wahr(in_array($feld, \Sernuvio\Repositories\PlanRepository::LIMITS, true), 'Paket speichert ' . $feld);
        wahr(isset($de['mail.quota_' . $feld]), 'Text mail.quota_' . $feld);
    }
});
pruefe('Mail-Kontingent: Anzahl, Größe neuer Postfächer, Ändern der Größe', static function (): void {
    $q = \Sernuvio\Core\MailQuota::class;
    $g = ['max_mail_domains' => 1, 'max_mailboxes' => 3, 'max_mail_aliases' => 0, 'max_mail_storage_mb' => 1000, 'mailbox_quota_mb' => 300];
    gleich(null, $q::countProblem('max_mailboxes', $g, ['max_mailboxes' => 2]), 'drittes passt');
    gleich('mail.quota_exceeded', $q::countProblem('max_mailboxes', $g, ['max_mailboxes' => 3])[0] ?? null, 'viertes nicht');
    gleich(null, $q::countProblem('max_mail_aliases', $g, ['max_mail_aliases' => 999]), '0 heißt unbegrenzt');
    gleich(300, $q::newMailboxSize($g, ['max_mail_storage_mb' => 0]), 'Vorgabe je Postfach');
    gleich(100, $q::newMailboxSize($g, ['max_mail_storage_mb' => 900]), 'gedeckelt durch freien Speicher');
    gleich(null, $q::newMailboxSize($g, ['max_mail_storage_mb' => 1000]), 'voll');
    gleich(1000, $q::newMailboxSize(['max_mail_storage_mb' => 1000], ['max_mail_storage_mb' => 0]), 'ohne Vorgabe der ganze freie Speicher');
    gleich(0, $q::newMailboxSize(['mailbox_quota_mb' => 0], []), 'ohne Grenzen unbegrenzt');
    gleich(250, $q::newMailboxSize(['mailbox_quota_mb' => 250], []), 'nur Größe je Postfach');
    gleich('mail.quota_need_size', $q::sizeProblem(0, 300, $g, ['max_mail_storage_mb' => 600])[0] ?? null, 'unbegrenzt nicht erlaubt');
    gleich('mail.quota_mailbox_too_big', $q::sizeProblem(301, 300, $g, ['max_mail_storage_mb' => 600])[0] ?? null, 'über der Größe je Postfach');
    gleich(null, $q::sizeProblem(300, 200, $g, ['max_mail_storage_mb' => 900]), 'genau bis zur Grenze');
    gleich('mail.quota_storage_full', $q::sizeProblem(300, 200, $g, ['max_mail_storage_mb' => 950])[0] ?? null, 'Speicher reicht nicht');
    gleich(null, $q::sizeProblem(100, 300, $g, ['max_mail_storage_mb' => 5000]), 'verkleinern geht auch über der Grenze');
    gleich(null, $q::sizeProblem(0, 0, ['mailbox_quota_mb' => 0, 'max_mail_storage_mb' => 0], []), 'ohne Grenzen alles');
});

pruefe('Auffang-Server: im Installer, ohne Verwaltungsmarke, beide Webserver', static function (): void {
    $installer = (string) file_get_contents(__DIR__ . '/../install.sh');
    $datei = (string) file_get_contents(__DIR__ . '/../deploy/default-vhost.sh');
    wahr(str_contains($installer, '. "$PROJEKT/deploy/default-vhost.sh"') && str_contains($installer, 'dv_einrichten'), 'install.sh ruft ihn auf');
    // Mit der Marke hielte sernuvio-apply die Datei für eine verwaiste Webseite und löschte sie
    wahr(!str_contains($datei, '# sernuvio:managed'), 'keine Verwaltungsmarke');
    wahr(str_contains($datei, 'listen 443 ssl default_server;') && str_contains($datei, 'ssl_reject_handshake on;'), 'nginx');
    wahr(str_contains($datei, '000-sernuvio-default.conf') && str_contains($datei, '<VirtualHost *:443>'), 'Apache, sortiert vor jeder Domain');
    wahr(str_contains($datei, 'dv_fremder_standard_nginx'), 'fremder default_server wird respektiert');
});

pruefe('ACME-Prüfung: Prüfdatei notfalls über den Helfer, mit denselben Pfadregeln wie certbot', static function (): void {
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-cert');
    wahr(str_contains($helfer, "['issue', 'renew', 'wildcard', 'probe', 'unprobe']"), 'Helfer kennt probe und unprobe');
    wahr(str_contains($helfer, 'function webrootErlaubt('), 'gemeinsame Pfadprüfung');
    wahr(str_contains($helfer, "preg_match('/^sernuvio-[a-f0-9]{36}$/D', \$token)"), 'Name der Prüfdatei streng');
    $check = (string) file_get_contents(__DIR__ . '/../src/Core/AcmeCheck.php');
    wahr(str_contains($check, "probeFile('probe'") && str_contains($check, "probeFile('unprobe'"), 'AcmeCheck nutzt den Helfer');
    $de = require __DIR__ . '/../lang/de.php';
    foreach (['cert.check_symlink', 'cert.check_owner', 'cert.check_helper_failed', 'cert.check_busy'] as $k) {
        wahr(isset($de[$k]), $k);
    }
});

pruefe('Zertifikatshelfer: reload_command fehlt nie mehr, Erneuerung folgt current', static function (): void {
    $vorlage = (string) file_get_contents(__DIR__ . '/../deploy/cert.conf.example');
    $installer = (string) file_get_contents(__DIR__ . '/../install.sh');
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-cert');
    // konf_anlegen kommentiert bei Apache die nginx-Zeile aus und braucht eine Apache-Zeile zum Einschalten
    wahr(str_contains($vorlage, "\n; reload_command = /bin/systemctl reload apache2\n"), 'Apache-Zeile in der Vorlage');
    wahr(str_contains($installer, "\ncert_conf_nachziehen\n") && str_contains($installer, 'cert_conf_nachziehen() {'), 'Installer repariert alte cert.conf');
    wahr(str_contains($helfer, 'function defaultReload()'), 'Helfer erkennt den Webserver selbst');
    wahr(str_contains($helfer, "escapeshellarg(\$isolatedRoot ? \$realWebroot : rtrim(\$webroot, '/'))"), 'certbot bekommt den gespeicherten Pfad');
    // Was konf_anlegen bei Apache aus der Vorlage macht
    $apache = preg_replace(['/^reload_command = \/bin\/systemctl reload nginx$/m', '/^; reload_command = \/bin\/systemctl reload apache2$/m'],
        ['; reload_command = /bin/systemctl reload nginx', 'reload_command = /bin/systemctl reload apache2'], $vorlage);
    wahr(preg_match('/^reload_command = \/bin\/systemctl reload apache2$/m', (string) $apache) === 1, 'nach dem Tausch aktiv');
});

pruefe('ACME-Prüfung: Umleitungen wie Let\'s Encrypt', static function (): void {
    $a = \Sernuvio\Core\AcmeCheck::class;
    gleich('https://a.de/.well-known/acme-challenge/t', $a::redirectTarget('http://a.de/.well-known/acme-challenge/t', 'https://a.de/.well-known/acme-challenge/t'), 'http auf https');
    gleich('http://a.de/y?z=1', $a::redirectTarget('http://a.de/x', '/y?z=1'), 'relativ zum Host');
    gleich('https://b.de/q', $a::redirectTarget('https://a.de/x', '//b.de/q'), 'ohne Schema');
    gleich('https://www.a.de:443/x', $a::redirectTarget('http://a.de/x', 'https://www.a.de:443/x'), 'Port 443 erlaubt');
    gleich(null, $a::redirectTarget('http://a.de/x', 'http://a.de:8080/x'), 'anderer Port nicht');
    gleich(null, $a::redirectTarget('http://a.de/x', 'ftp://a.de/x'), 'anderes Schema nicht');
    gleich(null, $a::redirectTarget('http://a.de/x', 'https://1.2.3.4/x'), 'IP-Adresse nicht');
    gleich(null, $a::redirectTarget('http://a.de/x', 'https://u:p@a.de/x'), 'Zugangsdaten nicht');
    gleich(null, $a::redirectTarget('http://a.de/x', "https://a.de/x\nSet-Cookie: y"), 'Steuerzeichen nicht');
    gleich(null, $a::redirectTarget('http://a.de/x', 'relativ/ohne/strich'), 'relativer Pfad ohne Schrägstrich nicht');
    wahr($a::passed([['status' => 'ok'], ['status' => 'ok_redirect']]), 'Umleitung mit Prüfdatei besteht');
    wahr(!$a::passed([['status' => 'ok'], ['status' => 'redirect']]), 'gescheiterte Umleitung nicht');
    wahr(!$a::passed([]), 'leer nicht');
    $de = require __DIR__ . '/../lang/de.php';
    foreach (['target', 'dns', 'loop', 'connection', 'http', 'content'] as $grund) {
        wahr(isset($de['cert.check_reason_' . $grund]), 'Text für ' . $grund);
    }
});

// --- SQLite ansehen und bearbeiten ---
pruefe('SQLite-Browser: Aufteilen, Sperren, Transaktion, Zeilen', static function (): void {
    $s = \Sernuvio\Core\SqliteBrowser::class;
    $teile = $s::split("select 1; select ';' x; -- k;\nCREATE TRIGGER t AFTER INSERT ON a BEGIN UPDATE a SET b=1; DELETE FROM a; END; select [a;b];");
    gleich(4, count($teile), 'Anweisungen getrennt');
    wahr(str_ends_with($teile[2], 'DELETE FROM a; END') && $teile[1] === "select ';' x" && $teile[3] === 'select [a;b]', 'Trigger und Zeichenketten bleiben ganz');
    if (!$s::available()) {
        return;
    }
    $datei = sys_get_temp_dir() . '/sv-sqlite-' . bin2hex(random_bytes(4)) . '.sqlite';
    $db = new SQLite3($datei);
    $db->exec("CREATE TABLE p(id INTEGER PRIMARY KEY, name TEXT NOT NULL, bild BLOB); INSERT INTO p(name, bild) VALUES ('a', x'00'), ('b', NULL); CREATE TABLE w(k TEXT PRIMARY KEY) WITHOUT ROWID");
    $db->close();
    try {
        $b = new $s($datei, true);
        foreach (["ATTACH '/etc/hostname' AS x", "/* */ attach '/tmp/x' as x", "VACUUM INTO '/tmp/x.sqlite'", "SELECT load_extension('x')"] as $sql) {
            $fehler = '';
            try {
                $b->query($sql);
            } catch (Throwable $e) {
                $fehler = $e->getMessage();
            }
            gleich(t('sqlbrowser.query_forbidden'), $fehler, 'gesperrt: ' . $sql);
        }
        try {
            $b->query("INSERT INTO p(name) VALUES ('c'); INSERT INTO fehlt VALUES (1)");
        } catch (Throwable) {
        }
        gleich(2, $b->query('SELECT COUNT(*) FROM p')['rows'][0][0]['text'] === '2' ? 2 : 0, 'Transaktion zurückgenommen');
        $p = $b->table('p');
        $id = $b->saveRow($p, null, ['name' => 'neu', 'fremd' => 'x']);
        $b->saveRow($p, $id, ['name' => 'geändert']);
        gleich('geändert', $b->row($p, $id)['name']['value'], 'Zeile gespeichert');
        gleich('blob', $b->rows($p, 1, 'id', false)['rows'][0]['cells'][2]['kind'], 'Blob erkannt');
        gleich(null, $b->rowidName($b->table('w')), 'WITHOUT ROWID nicht einzeln bearbeitbar');
        $b->deleteRow($p, $id);
        $lesend = new $s($datei, false);
        $fehler = '';
        try {
            $lesend->query('DELETE FROM p');
        } catch (Throwable $e) {
            $fehler = $e->getMessage();
        }
        gleich(t('sqlbrowser.readonly_error'), $fehler, 'nur lesend');
    } finally {
        @unlink($datei);
    }
});

// --- Statistik (Matomo) ---
pruefe('Statistik: Protokollzeilen werden zu Tracking-Aufrufen, wie bei import_logs.py', static function (): void {
    $i = \Sernuvio\Core\AnalyticsImport::class;
    $ua = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0';
    $zeile = static fn (string $pfad, int $status = 200, string $agent = '', string $methode = 'GET', string $ref = 'https://suche.example/?q=x'): string
        => '203.0.113.9 - - [28/Nov/2026:17:01:02 +0100] "' . $methode . ' ' . $pfad . ' HTTP/1.1" ' . $status . ' 512 "' . $ref . '" "' . ($agent === '' ? $ua : $agent) . "\"\n";
    $a = $i::request($zeile('/kontakt?x=1'), 7, 'https://a.de');
    wahr($a !== null, 'Seitenaufruf zählt');
    parse_str(substr((string) $a, 1), $p);
    gleich('7', $p['idsite'] ?? null, 'Seite');
    gleich('https://a.de/kontakt?x=1', $p['url'] ?? null, 'Adresse mit Host der Datei');
    gleich('2026-11-28 16:01:02', $p['cdt'] ?? null, 'Zeit in UTC');
    gleich('203.0.113.9', $p['cip'] ?? null, 'Adresse des Besuchers (kürzt Matomo)');
    gleich('https://suche.example/?q=x', $p['urlref'] ?? null, 'Verweis');
    wahr(!isset($p['download']), 'kein Download');
    parse_str(substr((string) $i::request($zeile('/datei.pdf'), 7, 'https://a.de'), 1), $d);
    gleich('https://a.de/datei.pdf', $d['download'] ?? null, 'PDF als Download');
    gleich(null, $i::request($zeile('/bild.png'), 7, 'https://a.de'), 'statische Datei nicht');
    gleich(null, $i::request($zeile('/app.js?v=2'), 7, 'https://a.de'), 'Skript mit Abfrage nicht');
    gleich(null, $i::request($zeile('/x', 404), 7, 'https://a.de'), '404 nicht');
    gleich(null, $i::request($zeile('/x', 301), 7, 'https://a.de'), 'Umleitung nicht');
    wahr($i::request($zeile('/x', 304), 7, 'https://a.de') !== null, '304 zählt');
    gleich(null, $i::request($zeile('/x', 200, '', 'POST'), 7, 'https://a.de'), 'POST nicht');
    gleich(null, $i::request($zeile('/x', 200, 'Mozilla/5.0 (compatible; Googlebot/2.1)'), 7, 'https://a.de'), 'Bot nicht');
    gleich(null, $i::request($zeile('/x', 200, 'curl/8.5.0'), 7, 'https://a.de'), 'curl nicht');
    gleich(null, $i::request($zeile('/x', 200, '-'), 7, 'https://a.de'), 'ohne Browserkennung nicht');
    gleich(null, $i::request($zeile('/.well-known/acme-challenge/t'), 7, 'https://a.de'), 'ACME nicht');
    gleich(null, $i::request($zeile('/wp-cron.php?doing=1'), 7, 'https://a.de'), 'wp-cron nicht');
    gleich(null, $i::request('kaputte Zeile', 7, 'https://a.de'), 'unlesbare Zeile nicht');
    wahr($i::request($zeile('/x', 200, $ua, 'GET', '-'), 7, 'https://a.de') !== null, 'ohne Verweis zählt');
});
pruefe('Statistik: Konfiguration, Adressen, Kanal zu den Knoten', static function (): void {
    $a = \Sernuvio\Core\Analytics::class;
    gleich('https://10.0.0.1:8443/analytics/', $a::validUrl('https://10.0.0.1:8443/analytics'), 'Schrägstrich am Ende');
    gleich(null, $a::validUrl('ftp://x/analytics/'), 'nur http(s)');
    gleich(null, $a::validUrl('https://u:p@x/analytics/'), 'keine Zugangsdaten');
    gleich(null, $a::validUrl('https://x/analytics/?token_auth=1'), 'keine Abfrage');
    $t = str_repeat('a', 32);
    wahr($a::normalize(['import_url' => 'https://x/analytics/', 'import_token' => $t], 'node') !== null, 'Knoten braucht nur Import');
    gleich(null, $a::normalize(['import_url' => 'https://x/analytics/', 'import_token' => $t], 'primary'), 'Hauptserver braucht Superuser-Schlüssel');
    gleich(null, $a::normalize(['import_url' => 'https://x/analytics/', 'import_token' => 'zu-kurz'], 'node'), 'Schlüssel geprüft');
    gleich(['https://a.de', 'http://a.de', 'https://www.a.de', 'http://www.a.de'], $a::siteUrls(['domain' => 'A.de', 'aliases' => 'www.a.de']), 'Domain und Aliasse');
    $knoten = (string) file_get_contents(__DIR__ . '/../src/Controllers/HostingNodeController.php');
    wahr(str_contains($knoten, "\$operation === 'analytics-config'") && str_contains($knoten, 'WebsiteSync::privateAddress((string) ($_SERVER[\'REMOTE_ADDR\']'), 'Knoten baut die Adresse aus dem privaten Absender');
    $installer = (string) file_get_contents(__DIR__ . '/../install.sh');
    wahr(str_contains($installer, '. "$PROJEKT/deploy/analytics.sh"') && str_contains($installer, '--without-analytics'), 'Installer');
    $sh = (string) file_get_contents(__DIR__ . '/../deploy/analytics.sh');
    $upd = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-analytics-update');
    wahr(str_contains($upd, 'MA_GPG_FPR=F529A27008477483777FC23D63BB30D0E5D2C749') && str_contains($upd, 'VALIDSIG $MA_GPG_FPR'), 'Signatur geprüft');
    wahr(str_contains($upd, 'flock -n') && str_contains($upd, 'mysqldump') && str_contains($upd, 'zurück auf'), 'Aktualisierung: Sperre, Sicherung, Rückfall');
    wahr(str_contains($sh, '$MA_UPDATE --php') && str_contains($sh, 'sernuvio-analytics-update'), 'Aktualisierung täglich');
    wahr(str_contains($sh, 'return 404;') && str_contains($sh, '(config|tmp|core|lang|vendor|misc/user)'), 'nginx: Positivliste');
    // Anmeldung in Matomo: Schlüssel nur auf dem Hauptserver, Plugin prüft Signatur, Ablauf und Nonce
    $geheim = str_repeat('ab', 32);
    $primaer = ['import_url' => 'https://x/analytics/', 'import_token' => $t, 'api_url' => 'https://x/analytics/', 'token' => $t, 'sso_secret' => $geheim];
    gleich($geheim, $a::normalize($primaer, 'primary')['sso_secret'], 'SSO-Schlüssel auf dem Hauptserver');
    gleich('', $a::normalize($primaer, 'node')['sso_secret'], 'nie auf Knoten');
    gleich('', $a::normalize(['sso_secret' => 'kurz'] + $primaer, 'primary')['sso_secret'], 'SSO-Schlüssel geprüft');
    $plugin = (string) file_get_contents(__DIR__ . '/../deploy/matomo-plugin/SernuvioLogin/Controller.php');
    wahr(str_contains($plugin, 'hash_equals(hash_hmac(\'sha256\'') && str_contains($plugin, 'OPTION_NONCE') && str_contains($plugin, 'MAX_AGE'), 'Plugin prüft Ticket');
    wahr(str_contains($plugin, "'view'") && str_contains($plugin, 'setSuperUserAccess'), 'Plugin gleicht Rechte ab');
    $de = require __DIR__ . '/../lang/de.php';
    foreach (['visits', 'visitors', 'pageviews', 'bounce', 'duration', 'top_pages', 'top_referrers', 'channels', 'browsers', 'devices', 'downloads', 'role_primary', 'role_node'] as $k) {
        wahr(isset($de['analytics.' . $k]), 'analytics.' . $k);
    }
});

// --- Sicherheitsempfehlungen je Webseite ---
pruefe('Webseiten-Sicherheit: Regeln, Reihenfolge, unbekannt heißt still', static function (): void {
    $w = \Sernuvio\Core\WebsiteSecurity::class;
    $schluessel = static fn (array $f): array => array_map(static fn (array $e): string => $e['key'], $w::advise($f));
    gleich([], $w::advise([]), 'ohne Fakten keine Empfehlung');
    gleich([], $w::advise(['status' => 'suspended', 'ssl_enabled' => false]), 'gesperrte Webseite: nichts');
    $schlecht = [
        'status' => 'active', 'ssl_enabled' => true, 'cert_state' => 'expiring', 'cert_days' => 9, 'cert_covers' => false,
        'vhost_managed' => true, 'vhost_status' => 'outdated', 'php_version' => '7.4', 'php_phase' => 'eol',
        'display_errors' => true, 'isolated' => false, 'isolation_available' => true, 'fpm_pool' => false,
        'waf_available' => true, 'waf_mode' => 'off', 'backups_enabled' => true, 'backup_count' => 0,
        'backup_schedule' => '', 'backup_offsite' => false, 'ftp_credentials' => 2, 'owner_2fa' => false,
    ];
    $liste = $w::advise($schlecht);
    gleich(['php_eol', 'no_backup', 'cert_expiring', 'cert_names', 'vhost_outdated', 'display_errors', 'not_isolated',
        'waf_off', 'no_schedule', 'no_offsite', 'ftp', 'owner_no_2fa'], array_map(static fn (array $e): string => $e['key'], $liste), 'alle, wichtigste zuerst');
    gleich(['high', 'high'], [$liste[0]['level'], $liste[1]['level']], 'wichtig vorne');
    gleich('9', $liste[2]['params']['days'], 'Tage als Text');
    gleich(9, $w::urgent($liste), 'Abzeichen zählt ohne Hinweise (ftp, owner_no_2fa, no_offsite sind Hinweise)');
    gleich(['ssl_off'], $schluessel(['ssl_enabled' => false]), 'HTTPS aus');
    gleich(['cert_missing'], $schluessel(['ssl_enabled' => true, 'cert_state' => 'none']), 'kein Zertifikat');
    gleich([], $schluessel(['ssl_enabled' => true, 'cert_state' => 'valid', 'cert_covers' => true]), 'gültig');
    gleich(['no_fpm_pool'], $schluessel(['isolated' => false, 'isolation_available' => false, 'fpm_pool' => false]), 'ohne Isolation: Pool');
    gleich([], $schluessel(['isolated' => true, 'fpm_pool' => null]), 'isoliert: nichts');
    gleich(['waf_detect'], $schluessel(['waf_available' => true, 'waf_mode' => 'detect']), 'nach Beobachtung blockieren');
    gleich([], $schluessel(['waf_available' => false, 'waf_mode' => 'off']), 'ohne ModSecurity kein Rat dazu');
    gleich(['backup_old', 'no_schedule'], $schluessel(['backups_enabled' => true, 'backup_count' => 3, 'backup_age_days' => 12,
        'backup_schedule' => '', 'backup_offsite' => true]), 'alte Sicherung');
    gleich([], $schluessel(['backups_enabled' => true, 'backup_count' => 3, 'backup_age_days' => 12,
        'backup_schedule' => 'daily', 'backup_offsite' => true]), 'mit Zeitplan zählt das Alter nicht');
    gleich(['php_security'], $schluessel(['php_phase' => 'security', 'php_version' => '8.2']), 'nur Sicherheitsupdates');
    $de = require __DIR__ . '/../lang/de.php';
    foreach ($liste as $e) {
        wahr(isset($de['websec.' . $e['key']], $de['websec.' . $e['key'] . '_title']), 'Texte für ' . $e['key']);
    }
    foreach (['php_security', 'ssl_off', 'cert_missing', 'cert_expired', 'waf_detect', 'backup_old', 'no_fpm_pool'] as $k) {
        wahr(isset($de['websec.' . $k], $de['websec.' . $k . '_title']), 'Texte für ' . $k);
    }
});

// --- Sicherheit ---
pruefe('Admin-Netze: Schreibweise, Hostbits, Familien, Fehler', static function (): void {
    $n = \Sernuvio\Core\AdminNetworks::class;
    gleich('10.253.44.0/24', $n::normalize('10.253.44.7/24'), 'Hostbits auf null');
    gleich('203.0.113.10/32', $n::normalize('203.0.113.10'), 'einzelne Adresse');
    gleich('2001:db8::/48', $n::normalize('2001:DB8:0:0::1/48'), 'IPv6 kanonisch');
    gleich(null, $n::normalize('10.0.0.0/33'), 'Präfix zu groß');
    gleich(null, $n::normalize('example.com'), 'kein Name');
    gleich(null, $n::normalize('10.0.0.0/8/1'), 'zwei Schrägstriche');
    $p = $n::parse("10.0.0.0/8, 192.0.2.1\n\n2001:db8::/32 ; quatsch 10.0.0.1/8");
    gleich(['10.0.0.0/8', '192.0.2.1/32', '2001:db8::/32'], $p['networks'], 'bereinigt, doppelt entfernt');
    gleich(['quatsch'], $p['invalid'], 'Fehler benannt');
    wahr($n::contains('10.20.30.40', ['10.0.0.0/8']), 'im Netz');
    wahr(!$n::contains('11.0.0.1', ['10.0.0.0/8']), 'außerhalb');
    wahr($n::contains('2001:db8:1::5', ['2001:db8::/32']), 'IPv6 im Netz');
    wahr(!$n::contains('::ffff:10.0.0.1', ['10.0.0.0/8']), 'keine Vermischung der Familien');
    wahr(!$n::contains('', ['0.0.0.0/0']), 'leere Adresse nie');
    wahr($n::contains('8.8.8.8', ['0.0.0.0/0']), '0.0.0.0/0 erlaubt alles IPv4');
    wahr($n::contains('192.0.2.200', ['192.0.2.128/25']) && !$n::contains('192.0.2.127', ['192.0.2.128/25']), 'Grenze im Byte');
    wahr($n::isLoopback('127.0.0.1') && $n::isLoopback('::1') && !$n::isLoopback('10.0.0.1'), 'Loopback');
});
pruefe('WAF: drei Modi, je eigene Regeldatei, Helfer kennt beide', static function (): void {
    $w = \Sernuvio\Core\Waf::class;
    gleich('block', $w::normalize('block'), 'blockieren');
    gleich('off', $w::normalize('BLOCK'), 'unbekannt heißt aus');
    gleich($w::BLOCK_RULES_FILE, $w::rulesFile('block'), 'Datei des Blockmodus');
    gleich($w::RULES_FILE, $w::rulesFile('detect'), 'Datei des Protokollmodus');
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-apply');
    preg_match("/'%waf%' => '([^']+)'/", $helfer, $m);
    $muster = '/^' . ($m[1] ?? 'x') . '$/';
    wahr(preg_match($muster, $w::RULES_FILE) === 1, 'Helfer nimmt Protokolldatei');
    wahr(preg_match($muster, $w::BLOCK_RULES_FILE) === 1, 'Helfer nimmt Blockdatei');
    wahr(preg_match($muster, '/etc/sernuvio/modsec/../../shadow') !== 1, 'sonst nichts');
    wahr(str_contains($helfer, "'SecRuleEngine On',"), 'Helfer kennt SecRuleEngine On');
    $apache = (string) file_get_contents(__DIR__ . '/../resources/vhost/apache.php');
    wahr(substr_count($apache, "SecRuleEngine <?= \$wafBlock ? 'On' : 'DetectionOnly' ?>") === 2, 'beide Apache-Blöcke');
    $haerten = (string) file_get_contents(__DIR__ . '/../deploy/hardening.sh');
    wahr(str_contains($haerten, 'sernuvio-block.conf'), 'Serverschutz legt die Blockdatei an');
});
pruefe('Sicherheit: Fail2ban-Filter passt zur Zeile der Anmeldung', static function (): void {
    $guard = (string) file_get_contents(__DIR__ . '/../src/Core/LoginGuard.php');
    $haerten = (string) file_get_contents(__DIR__ . '/../deploy/hardening.sh');
    wahr(str_contains($guard, "openlog('sernuvio-panel'"), 'Kennung im Journal');
    wahr(str_contains($guard, "'authentication failure; rhost=' . \$ip"), 'Text der Zeile');
    wahr(str_contains($haerten, 'journalmatch = SYSLOG_IDENTIFIER=sernuvio-panel'), 'Filter liest dieselbe Kennung');
    wahr(str_contains($haerten, 'authentication failure; rhost=<HOST>'), 'Filter erwartet denselben Text');
});
pruefe('Sicherheit: Sprachtexte und Rettungsweg', static function (): void {
    $de = require __DIR__ . '/../lang/de.php';
    foreach (['login_blocked_network', 'security_changed'] as $aktion) {
        wahr(isset($de['audit.action.' . $aktion]), 'audit.action.' . $aktion);
    }
    wahr(is_file(__DIR__ . '/../bin/security.php'), 'bin/security.php');
    wahr(is_file(__DIR__ . '/../database/migrations/049_security.sql'), 'Migration');
});
pruefe('lang: alle Sprachen haben dieselben Schlüssel', static function (): void {
    $de = array_keys(require __DIR__ . '/../lang/de.php');
    foreach (['en', 'es'] as $sprache) {
        $anderen = array_keys(require __DIR__ . '/../lang/' . $sprache . '.php');
        gleich([], array_values(array_diff($de, $anderen)), 'fehlt in ' . $sprache);
        gleich([], array_values(array_diff($anderen, $de)), 'zu viel in ' . $sprache);
    }
});

echo $anzahl . ' Tests, ' . count($fehler) . ' fehlgeschlagen' . PHP_EOL;
foreach ($fehler as $zeile) {
    echo '  FEHLER ' . $zeile . PHP_EOL;
}
exit($fehler === [] ? 0 : 1);
