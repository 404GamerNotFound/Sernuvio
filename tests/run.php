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
    function bytes_text(?int $bytes, int $nachkomma = 1): string
    {
        return $bytes . ' B';
    }
    function duration_text(?int $sekunden): string
    {
        return $sekunden . ' s';
    }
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
use Sernuvio\Core\PanelOptions;
use Sernuvio\Core\ServerProtect;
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
    gleich('"' . str_repeat('k', 255) . '" "kk"', \Sernuvio\Core\DnsRecords::content('TXT', str_repeat('k', 257)), 'langer TXT in Stücken');
    gleich(null, \Sernuvio\Core\DnsRecords::content('TXT', str_repeat('k', 2001)), 'TXT zu lang');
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

pruefe('dns: Wert ersetzen', static function (): void {
    $neu = \Sernuvio\Core\DnsActions::replaced(...);
    gleich(['192.0.2.9', '192.0.2.2'], $neu(['192.0.2.1', '192.0.2.2'], '192.0.2.1', '192.0.2.9'), 'nur der gewählte Wert');
    gleich(['192.0.2.2'], $neu(['192.0.2.1', '192.0.2.2'], '192.0.2.1', '192.0.2.2'), 'kein doppelter Wert');
    gleich(null, $neu(['192.0.2.1'], '192.0.2.7', '192.0.2.9'), 'inzwischen gelöscht');
});

pruefe('Server des Verbunds: jede Quelle zählt, unvollständige Server bleiben sichtbar', function (): void {
    $stand = ['name' => 'x', 'taken_at' => 1000, 'values' => [], 'services' => []];
    $login = ['mode' => 'issuer', 'origin' => 'https://a.test:8443', 'targets' => ['https://b.test:8443']];
    $peers = [
        ['name' => 'Fertig', 'address' => '10.0.0.2', 'role' => 'target', 'status' => $stand],
        ['name' => 'Ohne Hosting', 'address' => '10.0.0.3', 'role' => 'target', 'status' => null],
    ];
    $sync = [['id' => 7, 'address' => '10.0.0.2'], ['id' => 8, 'address' => '10.0.0.3']];
    $hosting = [
        '10.0.0.2' => ['origin' => 'https://b.test:8443', 'public_ip' => '203.0.113.2'],
        '10.0.0.4' => ['origin' => 'https://c.test:8443', 'public_ip' => '203.0.113.4'],
    ];
    $alle = \Sernuvio\Core\ClusterOverview::merge($peers, $sync, $hosting, [7],
        ['10.0.0.1' => 'Ich selbst', '10.0.0.5' => 'HA zwei'], $login, ['10.0.0.1']);
    $nach = array_column($alle, null, 'address');
    gleich(array_keys($nach) === ['10.0.0.4', '10.0.0.2', '10.0.0.5', '10.0.0.3'], true);
    gleich($nach['10.0.0.2']['problems'], []);
    gleich($nach['10.0.0.2']['public_ip'], '203.0.113.2');
    gleich($nach['10.0.0.3']['problems'], ['hosting']);
    gleich($nach['10.0.0.4']['problems'], ['sync']);
    gleich($nach['10.0.0.5']['role'], 'ha');
    gleich(\Sernuvio\Core\ClusterOverview::state($nach['10.0.0.2'], 1100), 'current');
    gleich(\Sernuvio\Core\ClusterOverview::state($nach['10.0.0.2'], 2000), 'stale');
    // Ohne Verbund-Anmeldung war bisher gar kein Knoten zu sehen
    $ohne = \Sernuvio\Core\ClusterOverview::merge($peers, $sync, [], [], [], null, []);
    gleich(array_column($ohne, 'problems'), [['login'], ['login']]);
    // Auf einem Zielserver ist nichts nachzuholen
    gleich(array_column(\Sernuvio\Core\ClusterOverview::merge($peers, $sync, [], [], [], ['mode' => 'target'], []), 'problems'), [[], []]);
});

pruefe('Server des Verbunds: Grund, Alter und Version sind zu sehen', static function (): void {
    $o = \Sernuvio\Core\ClusterOverview::class;
    $e = \Sernuvio\Core\NodeError::class;
    gleich($e::classify(CURLE_SSL_PINNEDPUBKEYNOTMATCH, 0, null), $e::CERTIFICATE);
    gleich($e::classify(CURLE_OPERATION_TIMEDOUT, 0, null), $e::UNREACHABLE);
    gleich($e::classify(CURLE_OPERATION_TIMEDOUT, 0, null, true), $e::TIMEOUT, 'verbunden, aber keine Antwort');
    gleich($e::classify(0, 403, ['ok' => false, 'message' => '']), $e::REFUSED);
    gleich($e::classify(0, 409, ['ok' => false, 'message' => 'Nein']), $e::ANSWERED);
    gleich($e::classify(0, 200, null), $e::OTHER);

    $messung = static fn (int $zeit, array $dazu = []): array => ['name' => 'b', 'taken_at' => $zeit, 'values' => [], 'services' => []] + $dazu;
    $server = ['id' => 7, 'name' => 'B', 'local' => false, 'hosting' => true, 'problems' => [], 'status' => $messung(time() - 7200)];
    gleich($o::stateText($server), t('servers.measured_ago', ['time' => duration_text(7200)]));
    $neu = $o::withAnswer($server, ['status' => $messung(time(), ['version' => '0.18.0'])]);
    gleich([$o::state($neu), $neu['status']['version'], $neu['reason']], ['current', '0.18.0', '']);
    gleich($o::notes($neu, '0.18.1'), [t('servers.version_behind', ['version' => '0.18.0', 'current' => '0.18.1'])]);
    gleich($o::notes($neu, '0.18.0'), []);
    // Kommt nichts mehr an, bleibt die alte Messung stehen, aber mit Grund
    $weg = $o::withAnswer($server, ['reason' => 'certificate', 'presented' => ['pin' => 'x', 'fingerprint' => 'AA']]);
    gleich([$o::state($weg), $o::notes($weg)], ['stale', [t('servers.reason_certificate')]]);
    // Kommen über dieselbe Adresse Messwerte an, liegt es nicht an WireGuard
    $frisch = ['status' => $messung(time() - 60)] + $server;
    gleich([$o::withAnswer($frisch, ['reason' => 'unreachable'])['reason'], $o::withAnswer($server, ['reason' => 'unreachable'])['reason']], ['port', 'unreachable']);
    gleich($o::withAnswer($server, ['reason' => 'unreachable', 'status' => $messung(time() - 60)])['reason'], 'unreachable', 'eine alte Antwort der Leitung zählt nicht als Austausch');
    gleich($o::notes($o::withAnswer($server, []), '1.0.0'), [t('servers.version_unknown', ['current' => '1.0.0'])]);
    foreach ([$e::CERTIFICATE, $e::UNREACHABLE, $e::TIMEOUT, $e::REFUSED, $e::OTHER, 'old', 'port'] as $grund) {
        wahr(t('servers.reason_' . $grund) !== 'servers.reason_' . $grund, $grund);
    }

    $u = \Sernuvio\Core\ClusterUpdates::class;
    gleich($u::behind([1 => ['reachable' => true, 'version' => '0.18.1'], 2 => ['reachable' => true, 'version' => ''],
        3 => ['reachable' => false, 'version' => ''], 4 => ['reachable' => true, 'version' => '0.9.0'],
        5 => ['reachable' => true, 'version' => '', 'manual' => true]], '0.18.1'), [2, 4], 'zu alte Server bekommen keinen Auftrag, den sie nicht kennen');
    $zuAlt = new ReflectionMethod($u, 'tooOld');
    gleich($zuAlt->invoke(null, 0, new $e($e::UNREACHABLE, 'x')), false, 'nicht erreichbar heißt nicht zu alt');
});

pruefe('Hosting-Server: ein neues Zertifikat gilt erst nach der Bestätigung', static function (): void {
    $h = \Sernuvio\Core\ClusterHosting::class;
    $pin = static fn (string $z): string => 'sha256//' . str_repeat($z, 43) . '=';
    gleich($h::pin($pin('a'), null), $pin('a'));
    gleich($h::pin($pin('a'), ['replaces' => $pin('a'), 'pin' => $pin('b')]), $pin('b'));
    gleich($h::pin($pin('c'), ['replaces' => $pin('a'), 'pin' => $pin('b')]), $pin('c'), 'neu eingetragen gewinnt die Datei');
    gleich($h::pin($pin('a'), ['replaces' => $pin('a'), 'pin' => $pin('b') . ';' . $pin('d')]), $pin('a'), 'kein zweiter Schlüssel');
    $schluessel = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['CN' => 'knoten'], $schluessel), null, $schluessel, 2), $zertifikat);
    $gezeigt = $h::identify($zertifikat);
    wahr($h::validPin($gezeigt['pin']), 'Form');
    // Genau so liest ihn cluster-hosting.php aus openssl
    $datei = tempnam(sys_get_temp_dir(), 'sv-pin');
    file_put_contents($datei, $zertifikat);
    $cli = shell_exec('openssl x509 -in ' . escapeshellarg($datei) . ' -pubkey -noout | openssl pkey -pubin -outform DER | openssl dgst -sha256 -binary | openssl base64 -A');
    $abdruck = shell_exec('openssl x509 -in ' . escapeshellarg($datei) . ' -noout -fingerprint -sha256 | cut -d= -f2');
    unlink($datei);
    gleich($gezeigt, ['pin' => 'sha256//' . trim((string) $cli), 'fingerprint' => trim((string) $abdruck)]);
});

pruefe('Hosting-Server: verpasste Updates werden nachts nachgeholt', static function (): void {
    $p = \Sernuvio\Core\PanelUpdate::class;
    $root = new \ReflectionProperty(\Sernuvio\Core\App::class, 'root');
    $alt = $root->isInitialized() ? $root->getValue() : null;
    $tmp = sys_get_temp_dir() . '/sv-nodes-' . bin2hex(random_bytes(4));
    mkdir($tmp . '/storage', 0700, true);
    $root->setValue(null, $tmp);
    try {
        $post = [];
        $lauf = static function (int $zeit, array $h = []) use ($p, &$post): int {
            $vorher = count($post);
            $p::nodesIfDue($zeit, $h + ['enabled' => true, 'available' => false, 'wait' => static fn (): bool => false, 'behind' => static fn (): array => [3],
                'dispatch' => static function (array $ids) use (&$post): array { $post[] = $ids; return []; }]);

            return count($post) - $vorher;
        };
        $t = strtotime('2026-12-26 12:00:00 UTC');
        $nacht = $p::slot($t);
        gleich([0, 0, 1, 0], [$lauf($t), $lauf($nacht - 60), $lauf($nacht + 5), $lauf($nacht + 65)], 'einmal je Nacht');
        $naechste = $p::slot($nacht + 5) + 5;
        gleich([0, 0, 0], [$lauf($naechste, ['enabled' => false]), $lauf($naechste, ['available' => true]), $lauf($naechste, ['wait' => static fn (): bool => true])]);
        gleich([1, [[3], [3]]], [$lauf($naechste), $post]);
    } finally {
        array_map('unlink', glob($tmp . '/storage/*') ?: []);
        rmdir($tmp . '/storage');
        rmdir($tmp);
        $root->setValue(null, $alt);
    }
});

pruefe('Rollen: Verbund-Admins dürfen alles, was Admins dürfen', static function (): void {
    wahr(\Sernuvio\Core\Role::isAdmin('admin') && \Sernuvio\Core\Role::isAdmin('cluster_admin') && !\Sernuvio\Core\Role::isAdmin('user'), 'isAdmin');
    // Ein Vergleich nur mit der Rolle admin schlösse Verbund-Admins aus: immer Role::isAdmin()
    $ordner = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../src', FilesystemIterator::SKIP_DOTS));
    foreach ($ordner as $datei) {
        if ($datei->getExtension() === 'php' && $datei->getFilename() !== 'Role.php') {
            $text = (string) file_get_contents($datei->getPathname());
            gleich(0, preg_match("/[!=]==? *(Role::ADMIN\\b)|\\['role'\\][^\\n]{0,8} *[!=]==? *'admin'|role *(=|<>|!=) *'admin'/", $text), $datei->getFilename());
        }
    }
});

pruefe('vpn: Helfer, Konfiguration und verwaiste Geräte', static function (): void {
    $vpn = \Sernuvio\Core\AdminVpn::class;
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-vpn');
    preg_match_all("/fail\('([a-z_]+)'\)/", $helfer, $m);
    gleich([], array_values(array_diff($m[1], $vpn::ERRORS)), 'Fehlerkennungen');
    $texte = require __DIR__ . '/../lang/de.php';
    foreach ([...$vpn::ERRORS, 'missing', 'unknown'] as $kennung) {
        wahr(isset($texte['vpn.error.' . $kennung]), 'Text ' . $kennung);
    }
    $sudo = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio.sudoers');
    wahr(str_contains($sudo, '/usr/local/sbin/sernuvio-vpn ""') && str_contains($sudo, 'env_keep += "SERNUVIO_VPN"'), 'sudoers');
    foreach (['release-paths.sh', 'apply-release.sh', '../install.sh'] as $datei) {
        wahr(str_contains((string) file_get_contents(__DIR__ . '/../deploy/' . $datei), 'sernuvio-vpn'), $datei);
    }

    $neu = ['ip' => '10.213.77.2', 'server_key' => 'S=', 'server_ip' => '10.213.77.1', 'port' => 51871, 'nets' => ['10.10.0.0/24']];
    $text = $vpn::config('P=', $neu, '2001:db8::1');
    foreach (['PrivateKey = P=', 'Address = 10.213.77.2/32', 'AllowedIPs = 10.213.77.1/32, 10.10.0.0/24', 'Endpoint = [2001:db8::1]:51871'] as $zeile) {
        wahr(str_contains($text, $zeile . "\n"), $zeile);
    }
    wahr(!str_contains($text, '0.0.0.0/0'), 'nie der ganze Verkehr');
    wahr(!$vpn::validEndpoint("a.de\nPostUp = x") && $vpn::validEndpoint('vpn.example.com'), 'Endpunkt');

    $konten = [['id' => 1, 'role' => 'admin'], ['id' => 2, 'role' => 'user'], ['id' => 3, 'role' => 'cluster_admin']];
    $weg = $vpn::orphans([['id' => 'a', 'owner' => 1], ['id' => 'b', 'owner' => 2], ['id' => 'c', 'owner' => 3], ['id' => 'd', 'owner' => 9]], $konten);
    gleich(['b', 'd'], array_column($weg, 'id'), 'kein Administrator mehr');
});

pruefe('steam: Helfer, Katalog, Eingaben und Startbefehle', static function (): void {
    $c = \Sernuvio\Core\SteamCatalog::class;
    $m = \Sernuvio\Core\SteamManager::class;
    $wirft = static function (callable $f): void {
        try {
            $f();
        } catch (RuntimeException) {
            return;
        }
        wahr(false, 'ungültige Eingabe angenommen');
    };
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-steam');
    $texte = require __DIR__ . '/../lang/de.php';
    preg_match_all("/\\bfail\\('([a-z_]+)'/", $helfer, $f);
    preg_match_all("/number\\(\\\$r, '([a-z_]+)'/", $helfer, $z);
    foreach (array_diff(array_unique([...$f[1], ...$z[1]]), ['id', 'lines']) as $kennung) {
        wahr(in_array($kennung, $m::ERRORS, true) && isset($texte['steam.error.' . $kennung]), 'Fehler ' . $kennung);
    }
    foreach ($m::JOB_ERRORS as $kennung) {
        wahr(isset($texte['steam.job_error_' . $kennung]) && str_contains($helfer, "'" . $kennung . "'"), 'Auftrag ' . $kennung);
    }
    wahr(str_contains((string) file_get_contents(__DIR__ . '/../deploy/sernuvio.sudoers'), '/usr/local/sbin/sernuvio-steam ""'), 'sudoers');
    foreach (['apply-release.sh', 'release-paths.sh'] as $datei) {
        wahr(preg_match('/sernuvio-steam\\b/', (string) file_get_contents(__DIR__ . '/../deploy/' . $datei)) === 1, $datei);
    }

    foreach ($c::GAMES as $kennung => $spiel) {
        $kennung = (string) $kennung;
        if ($kennung === $c::CUSTOM) {
            continue;
        }
        $i = ['name' => 'Mein Server'] + array_map(static fn (array $r): string|int => $r[0] === '' ? 'geheim-9' : $r[0], $spiel['fields']);
        $d = $c::definition($kennung, 'Mein Server', $c::settings($kennung, $i));
        gleich($spiel['app'], $d['app'], $kennung);
        wahr(preg_match('/\\{(?!port)/', implode(' ', $d['command'])) === 0, $kennung . ': kein Platzhalter bleibt übrig');
        wahr(str_contains(implode(' ', $d['command']), '{port'), $kennung . ': Port');
        wahr(!isset($spiel['hint']) || isset($texte[$spiel['hint']]), $kennung . ': Hinweis');
        // Was geöffnet wird, muss das Spiel auch benutzen, und umgekehrt darf kein Port außerhalb liegen
        preg_match_all('/\\{port\\+(\\d+)\\}/', implode(' ', $d['command']), $p);
        wahr(array_diff(array_map(intval(...), $p[1]), array_column($d['ports'], 'offset')) === [], $kennung . ': Ports');
    }
    // Leere Angaben lassen ihr Argument ganz weg
    $leer = $c::definition('cs2', 'X', $c::settings('cs2', ['players' => 10, 'map' => 'de_dust2']));
    wahr(!in_array('+sv_password', $leer['command'], true) && !in_array('+sv_setsteamaccount', $leer['command'], true), 'ohne Kennwort und Token');
    // Eine Eingabe wird nicht noch einmal ersetzt
    $doppelt = $c::definition('cs2', '{password}', $c::settings('cs2', ['players' => 10, 'map' => 'x', 'password' => 'geheim']));
    gleich('{password}', $doppelt['command'][array_search('+hostname', $doppelt['command'], true) + 1]);

    foreach ([['valheim', ['password' => 'abc', 'world' => 'W']], ['valheim', ['name' => 'Haus geheim', 'password' => 'Geheim', 'world' => 'W']], ['ark', ['admin' => 'a?b=cde', 'players' => 5, 'map' => 'M']],
        ['rust', ['players' => 0, 'world' => '1']], ['gibtsnicht', []], ['cs2', ['players' => 5, 'map' => 'x', 'beta' => 'a b']],
        ['custom', ['app' => 0, 'file' => 'a', 'ports' => '27015/udp']], ['custom', ['app' => 1, 'file' => 'a/../b', 'ports' => '27015/udp']], ['custom', ['app' => 1, 'file' => 'a', 'ports' => '443/tcp']]] as [$spiel, $i]) {
        $wirft(static fn () => $c::settings($spiel, $i));
    }
    $eigen = $c::definition('custom', 'Mein Name', $c::settings('custom', ['app' => 42, 'file' => './bin/server', 'ports' => '7777/udp, 7779/tcp', 'arguments' => '-n "{name}" -p={port}  -q "a b"']));
    gleich(['bin/server', '-n', 'Mein Name', '-p={port}', '-q', 'a b'], $eigen['command']);
    gleich([7777, [['protocol' => 'udp', 'offset' => 0], ['protocol' => 'tcp', 'offset' => 2]]], [$eigen['default_port'], $eigen['ports']]);
    foreach (['', '27015', '27015/udp 27050/udp', '70000/udp'] as $falsch) {
        $wirft(static fn () => $c::ports($falsch));
    }

    $stand = $m::normalize(['servers' => ['3' => ['status' => 'active', 'port' => 100, 'ports' => [['protocol' => 'tcp', 'offset' => 1]], 'job' => ['state' => 'running', 'action' => 'create', 'percent' => 45.7]], 'x' => 1]]);
    gleich([3], array_keys($stand['servers']));
    $ruhig = ['installed' => true, 'busy' => false, 'status' => 'running', 'updated' => 100, 'job' => null];
    gleich([true, false, false, false], [$m::updateDue($ruhig, 100000), $m::updateDue($ruhig, 3600), $m::updateDue(['status' => 'stopped'] + $ruhig, 100000),
        $m::updateDue(['job' => ['at' => 99000]] + $ruhig, 100000)], 'Update höchstens einmal am Tag und nur für laufende');
    gleich(['running', true, ['101/tcp'], 45], [$stand['servers'][3]['status'], $stand['servers'][3]['busy'], $stand['servers'][3]['ports'], $stand['servers'][3]['job']['percent']]);
});
pruefe('vms: Helfer, Unterstützung, Eingaben und Stand', static function (): void {
    $v = \Sernuvio\Core\VmManager::class;
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-vm');
    preg_match_all("/fail\('([a-z_]+)'/", $helfer, $m);
    preg_match_all('/number\(\$\w+, \'([a-z]+)\'/', $helfer, $n);
    gleich([], array_values(array_diff([...$m[1], ...array_diff($n[1], ['id', 'columns', 'rows', 'days', 'gb'])], $v::ERRORS)), 'Fehlerkennungen');
    $texte = require __DIR__ . '/../lang/de.php';
    foreach ([...$v::ERRORS] as $kennung) {
        wahr(isset($texte['vms.error.' . $kennung]), 'Text ' . $kennung);
    }
    preg_match_all("/^    '([a-z0-9.-]+)' => \['source'/m", $helfer, $images);
    gleich(array_keys(\Sernuvio\Core\VmCatalog::IMAGES), $images[1], 'dieselben Betriebssysteme');
    preg_match("/const JOBS = \[(.*?)\]/", $helfer, $jobs);
    preg_match_all("/'([a-z-]+)'/", $jobs[1], $jobs);
    foreach ($jobs[1] as $aktion) {
        wahr(isset($texte['vms.status_job_' . str_replace('-', '_', $aktion)]), 'Zustand ' . $aktion);
    }
    $sudo = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio.sudoers');
    wahr(str_contains($sudo, '/usr/local/sbin/sernuvio-vm ""') && str_contains($sudo, 'env_keep += "SERNUVIO_VM"'), 'sudoers');
    foreach (['release-paths.sh', 'apply-release.sh', '../install.sh'] as $datei) {
        wahr(preg_match('/sernuvio-vm\b/', (string) file_get_contents(__DIR__ . '/../deploy/' . $datei)) === 1, $datei);
    }

    $da = ['linux' => true, 'container' => false, 'arch' => 'x86_64', 'os' => 'debian', 'version' => '13', 'kvm' => true, 'cpu' => true, 'rented' => false];
    foreach ([[[], 'full', ''], [['container' => true], 'none', 'inside'], [['version' => '12'], 'none', 'os'], [['os' => 'ubuntu', 'version' => '22.04'], 'none', 'os'],
        [['os' => 'rocky', 'version' => '9'], 'none', 'os'], [['arch' => 'i686'], 'none', 'arch'], [['kvm' => false], 'container', 'module'],
        [['kvm' => false, 'cpu' => false, 'rented' => true], 'container', 'nested'], [['kvm' => false, 'cpu' => false], 'container', 'bios'],
        // Debian testing nennt keine Nummer
        [['version' => ''], 'full', '']] as [$anders, $stufe, $grund]) {
        gleich(['level' => $stufe, 'reason' => $grund], \Sernuvio\Core\VmSupport::decide($anders + $da), json_encode($anders));
        wahr($grund === '' || isset($texte['vms.support_' . $grund]), 'Text ' . $grund);
    }

    $gut = ['name' => 'Web1 ', 'type' => 'x', 'image' => 'debian-13', 'cpu' => 1, 'memory_mb' => 512, 'disk_gb' => 5];
    gleich(['name' => 'web1', 'type' => 'vm'], array_slice($v::input($gut), 0, 2));
    foreach ([['name' => '-x'], ['name' => 'a b'], ['name' => "a\n"  . 'b'], ['image' => 'images:x'], ['cpu' => 0], ['memory_mb' => 100], ['disk_gb' => 1]] as $falsch) {
        $abgelehnt = false;
        try {
            $v::input($falsch + $gut);
        } catch (RuntimeException) {
            $abgelehnt = true;
        }
        wahr($abgelehnt, json_encode($falsch));
    }

    $stand = $v::normalize(['machines' => ['sv7' => ['status' => 'komisch', 'job' => ['action' => 'stop', 'state' => 'running']], 'fremd' => [], 'sv8' => 'x']]);
    gleich([7], array_keys($stand['machines']));
    gleich([true, 'stopped', []], [$stand['machines'][7]['busy'], $stand['machines'][7]['status'], $stand['machines'][7]['ports']]);

    wahr($v::allowed(['id' => 1, 'role' => 'cluster_admin'], ['owner_id' => null]), 'Administrator');
    wahr($v::allowed(['id' => 2, 'role' => 'user'], ['owner_id' => 2]), 'Besitzer');
    wahr(!$v::allowed(['id' => 2, 'role' => 'user'], ['owner_id' => 3]) && !$v::allowed(['id' => 0, 'role' => 'user'], ['owner_id' => null]), 'fremd');
    $paket = (string) file_get_contents(__DIR__ . '/../deploy/release-paths.sh');
    foreach (glob(__DIR__ . '/../public/assets/*.js') ?: [] as $js) {
        wahr(str_contains($paket, 'public/assets/' . basename($js) . '|'), basename($js) . ' fehlt im Updatepaket');
    }
    // Windows: nur mit eigener ISO, nur Administratoren
    preg_match("/^const WINDOWS = \[(.*)\];$/m", $helfer, $w);
    preg_match_all("/'(windows-\d+)'/", $w[1], $w);
    $katalog = \Sernuvio\Core\VmCatalog::class;
    gleich([], array_diff($w[1], array_keys($katalog::WINDOWS)), 'dieselben Windows-Versionen');
    gleich('container', $v::input(['type' => 'container'] + $gut)['type']);
    gleich('vm', $v::input(['type' => 'container', 'image' => 'windows-2025', 'memory_mb' => 4096, 'disk_gb' => 40] + $gut)['type'], 'Windows nie als Container');
    $abgelehnt = false;
    try {
        $v::input(['image' => 'windows-2025'] + $gut);
    } catch (RuntimeException) {
        $abgelehnt = true;
    }
    wahr($abgelehnt, 'Windows braucht mehr Speicher');
    $win = $v::normalize(['kvm' => true, 'windows' => ['supported' => true, 'job' => ['state' => 'failed', 'step' => 'read', 'error' => 'not_x64'], 'isos' => ['windows-2025' => ['language' => 'de-DE', 'eval' => true, 'size' => 5,
        'editions' => [['index' => 1, 'name' => 'Core', 'core' => true], ['index' => 2, 'name' => 'Desktop', 'core' => false]]], 'fremd' => ['editions' => [['index' => 1, 'name' => 'x']]]]]]);
    gleich(['windows-2025'], array_keys($win['windows']['isos']));
    gleich([2, [1 => 'Core', 2 => 'Desktop'], 'not_x64'], [$win['windows']['isos']['windows-2025']['default'], $win['windows']['isos']['windows-2025']['editions'], $win['windows']['error']], 'mit Oberfläche als Vorgabe');
    wahr($v::mayUseWindows(['role' => 'cluster_admin'], $win) && !$v::mayUseWindows(['role' => 'user'], $win) && !$v::mayUseWindows(['role' => 'admin'], $stand), 'wer Windows darf');
    foreach (['packages', 'read', 'drivers', 'build', 'prepare'] as $schritt) {
        wahr(isset($texte['vms.windows_step_' . $schritt]) && ($schritt === 'prepare' || str_contains($helfer, "saveWindowsJob('running', '" . $schritt . "'")), 'Schritt ' . $schritt);
    }
    // Ein Stück muss durch die Grenzen von PHP und nginx passen
    $install = (string) file_get_contents(__DIR__ . '/../install.sh');
    wahr(preg_match('/client_max_body_size (\d+)m;/', $install, $nginx) === 1 && \Sernuvio\Core\VmWindows::CHUNK < (int) $nginx[1] * 1048576, 'Stückgröße');

    gleich(['max_vms' => 3, 'max_vm_cpu' => 0, 'max_vm_memory_mb' => 1024, 'max_vm_disk_gb' => 20], \Sernuvio\Core\VmQuota::limit(['max_vms' => 3], ['max_vms' => 1, 'max_vm_cpu' => 0]), 'Konto vor Paket vor Vorgabe');
});

pruefe('qr: Aufbau und Größen', static function (): void {
    $qr = \Sernuvio\Core\QrCode::class;
    foreach ([[17, 21], [18, 25], [230, 53], [231, 57], [858, 97]] as [$laenge, $breite]) {
        $felder = $qr::matrix(str_repeat('a', $laenge));
        gleich($breite, count($felder), $laenge . ' Zeichen');
        gleich($breite, count($felder[0]), 'quadratisch');
    }
    $zu = false;
    try {
        $qr::matrix(str_repeat('a', 859));
    } catch (InvalidArgumentException) {
        $zu = true;
    }
    wahr($zu, 'zu lang');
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
pruefe('Webseiten-Link: HTTPS nur bei lokal verwalteten Webseiten ohne SSL vermeiden', static function (): void {
    $site = ['domain' => 'example.com', 'vhost_managed' => 1, 'ssl_enabled' => 0, 'hosting_server_id' => null];
    $url = \Sernuvio\Core\Hosting::websiteUrl(...);
    gleich('http://example.com', $url($site));
    gleich('https://example.com', $url(array_replace($site, ['ssl_enabled' => 1])));
    gleich('https://example.com', $url(array_replace($site, ['vhost_managed' => 0])));
    gleich('https://example.com', $url(array_replace($site, ['hosting_server_id' => 2])));
});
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
    gleich(10, count($liste), 'ohne DKIM: A, AAAA, MX, zweimal SRV, SPF, DMARC, CAA und A/AAAA für mail.example.com');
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
    wahr(str_contains($helfer, "['issue', 'renew', 'wildcard', 'probe', 'unprobe', 'upload', 'remove', 'forget']"), 'Helfer kennt probe und unprobe');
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

// --- Externe Webseiten übernehmen ---
pruefe('Übernahme: fremde Konfigurationen erkennen', static function (): void {
    $v = \Sernuvio\Core\VhostTakeover::class;
    $dump = "# configuration file /etc/nginx/nginx.conf:\nhttp {}\n"
        . "# configuration file /etc/nginx/sites-enabled/alt.conf:\nserver {\n    server_name www.a.de a.de;\n    return 301 https://\$host;\n}\n"
        . "# configuration file /etc/nginx/sites-enabled/sv.conf:\n# sernuvio:managed\nserver { server_name a.de; }\n"
        . "# configuration file /etc/nginx/sites-enabled/b.conf:\nserver { server_name xa.de b.a.de; }\n";
    gleich(['/etc/nginx/sites-enabled/alt.conf'], $v::matches($dump, ['a.de']), 'fremde Datei gefunden, eigene und ähnliche Namen nicht');
    gleich([], $v::matches($dump, ['c.de']), 'nichts gefunden');
    gleich(null, $v::matches('VirtualHost configuration:', ['a.de']), 'ohne Dateigrenzen unbekannt');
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
    $datei = realpath(sys_get_temp_dir()) . '/sv-sqlite-' . bin2hex(random_bytes(4)) . '.sqlite';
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
pruefe('Serverschutz: rpcbind bleibt zu, SSH-Helfer wird verteilt', static function (): void {
    $lies = static fn (string $datei): string => (string) file_get_contents(__DIR__ . '/../' . $datei);
    $haerten = $lies('deploy/hardening.sh');
    $helfer = $lies('deploy/sernuvio-ssh');
    wahr(preg_match('/^HD_SCHUTZ_SICHERE_PORTS="[^"]*\b111\b/m', $haerten) === 1, 'Port 111 wird nie freigegeben');
    preg_match('/^HD_SSH_VPN_MARKE=(\S+)/m', $haerten, $a);
    preg_match('/^MARKE=(\S+)/m', $helfer, $b);
    gleich($a[1] ?? 'a', $b[1] ?? 'b', 'Installer und Helfer benutzen dieselbe Marke');
    gleich(\Sernuvio\Core\SshGuard::VPN_MARK, $b[1] ?? 'b', 'Oberfläche auch');
    foreach (['deploy/release-paths.sh', 'deploy/apply-release.sh', 'install.sh'] as $datei) {
        wahr(preg_match('/sernuvio-ssh\b/', $lies($datei)) === 1, $datei);
    }
    $sudo = $lies('deploy/sernuvio.sudoers');
    wahr(str_contains($sudo, '/usr/local/sbin/sernuvio-ssh ""') && str_contains($sudo, 'env_keep += "SERNUVIO_SSH"'), 'sudoers');
});
pruefe('SSH-Zugang: Fehler des Helfers übersetzt, Stand in fester Form', static function (): void {
    $g = \Sernuvio\Core\SshGuard::class;
    preg_match_all('/abbruch ([a-z0-9_]+) "/', (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-ssh'), $m);
    $codes = array_values(array_unique($m[1]));
    wahr(count($codes) > 15, 'Kennungen gefunden');
    gleich([], array_values(array_diff($codes, $g::ERRORS)), 'jede Kennung ist bekannt');
    foreach (['de', 'en', 'es', 'fr'] as $sprache) {
        $texte = require __DIR__ . '/../lang/' . $sprache . '.php';
        foreach ($g::ERRORS as $code) {
            wahr(isset($texte['ssh.error.' . $code]), $sprache . ' ssh.error.' . $code);
        }
        foreach ($g::ACTIONS as $aktion) {
            wahr(isset($texte['ssh.done.' . $aktion]), $sprache . ' ssh.done.' . $aktion);
        }
    }
    $leer = $g::normalize([]);
    gleich(['no_cron', 'no_key', 'no_include'], $g::obstacles($leer, 'keys'), 'ohne Angaben ist nichts möglich');
    gleich(['no_cron', 'no_ufw', 'no_vpn'], $g::obstacles($leer, 'vpn'), 'auch nicht über VPN');
    gleich('', $g::normalize(['probe' => '<b>'])['probe'], 'unbekannte Probe');
    $seiten = [['id' => 1, 'domain' => 'a.test', 'hosting_server_id' => null], ['id' => 2, 'domain' => 'b.test', 'hosting_server_id' => 'knoten']];
    $zugaenge = [['type' => 'ssh', 'website_id' => 1, 'username' => 'max'], ['type' => 'ftp', 'website_id' => 1, 'username' => 'ftp1'],
        ['type' => 'ssh', 'website_id' => 2, 'username' => 'fern']];
    gleich(['max (a.test)'], $g::affectedAccounts($zugaenge, $seiten), 'nur SSH, nur dieser Server');
    wahr(str_contains((string) file_get_contents(__DIR__ . '/../deploy/sernuvio-site-isolation'), 'laddr=127.0.0.1'),
        'Isolation fragt sshd mit Serveradresse ab, sonst scheitert die Regel nach LocalAddress');
});
pruefe('Offene Ports: Helfer rechnet richtig, Einschätzung und Schutz', static function (): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/firewall-ports.php') . ' 2>&1', $zeilen, $code);
    gleich(0, $code, implode(' ', $zeilen));
    $p = static fn (int $port, array $mehr = []): array => $mehr + ['port' => $port, 'proto' => 'tcp', 'program' => 'x', 'docker' => false, 'state' => 'open', 'protected' => false];
    $o = \Sernuvio\Core\OpenPorts::class;
    $liste = $o::normalize(['backend' => 'ufw', 'ports' => [$p(443), $p(8443), $p(8080), $p(7777), $p(3306), $p(22, ['protected' => true]),
        $p(8081, ['docker' => true]), $p(25565, ['docker' => true, 'program' => '12345678-1234-1234-1234-123456789abc']), $p(9999, ['state' => 'blocked']), $p(0), 'x']], 8443);
    gleich([3306 => 'high', 8080 => 'medium', 8081 => 'medium', 7777 => 'low', 22 => 'ok', 443 => 'ok', 8443 => 'ok', 25565 => 'ok'], array_column($liste['open'], 'level', 'port'), 'Stufen, Wichtiges zuerst');
    gleich([3306, 8080, 7777], array_column(array_filter($liste['open'], static fn (array $e): bool => $e['closable']), 'port'), 'SSH, Panel, Web und Docker nicht schließbar');
    gleich([9999], array_column($liste['closed'], 'port'), 'von der Firewall geblockt');
    gleich('ok', $o::normalize(['backend' => 'ufw', 'ports' => [$p(5432, ['state' => 'limited'])]], 0)['open'][0]['level'], 'nur einzelne Adressen: kein Alarm');
    $ohne = $o::normalize(['backend' => 'firewalld', 'ports' => [$p(3306)]], 0);
    gleich(false, $ohne['open'][0]['closable'], 'firewalld: nur ansehen');
    try {
        \Sernuvio\Core\FirewallManager::validate('deny', 'public', 'custom', '8080', 'tcp', '');
        wahr(false, 'Quelle public kommt nicht aus dem Formular');
    } catch (RuntimeException) {
    }
});
pruefe('Sicherheit: Sprachtexte und Rettungsweg', static function (): void {
    $de = require __DIR__ . '/../lang/de.php';
    foreach (['login_blocked_network', 'security_changed'] as $aktion) {
        wahr(isset($de['audit.action.' . $aktion]), 'audit.action.' . $aktion);
    }
    wahr(is_file(__DIR__ . '/../bin/security.php'), 'bin/security.php');
    wahr(is_file(__DIR__ . '/../database/migrations/049_security.sql'), 'Migration');
});
pruefe('SSL auf Hosting-Knoten: Antwort des Knotens wird in feste Form gebracht', static function (): void {
    $n = \Sernuvio\Core\HostedCertificates::normalize([]);
    gleich('none', $n['cert']['state'], 'leere Antwort');
    gleich([], $n['jobs'], 'keine Aufträge');
    gleich(null, $n['checks'], 'keine Prüfung');
    gleich(false, $n['ssl_enabled'], 'SSL aus');

    $n = \Sernuvio\Core\HostedCertificates::normalize([
        'cert' => ['state' => 'valid', 'domains' => ['a.test', 7, '*.a.test'], 'expires_at' => '2027-01-01 00:00:00',
            'days_left' => 40, 'issuer' => 'R11'],
        'needed' => ['a.test', ['x']], 'covers' => true, 'busy' => 'ja', 'ssl_enabled' => true,
        'jobs' => [['id' => '20261203-050000-abcdef"><script>', 'action' => 'rm', 'status' => 'kaputt', 'log' => 'ok'], 'unsinn'],
        'checks' => [['host' => 'a.test', 'status' => 'ok', 'code' => 200], ['status' => 'ok']],
    ]);
    gleich('valid', $n['cert']['state'], 'Zustand');
    gleich(['a.test', '*.a.test'], $n['cert']['domains'], 'nur Zeichenketten');
    gleich(['a.test'], $n['needed'], 'Namen');
    gleich(true, $n['covers'], 'deckt ab');
    gleich(false, $n['busy'], 'nur true ist true');
    gleich('20261203-050000-abcdefscript', $n['jobs'][0]['id'], 'Kennung taugt als HTML-Kennung');
    gleich('issue', $n['jobs'][0]['action'], 'unbekannte Aktion');
    gleich(\Sernuvio\Core\CertManager::JOB_PENDING, $n['jobs'][0]['status'], 'unbekannter Zustand');
    gleich(1, count($n['jobs']), 'Unsinn fällt weg');
    gleich(1, count($n['checks']), 'Prüfung ohne Host fällt weg');
    gleich('', $n['checks'][0]['address'], 'fehlende Adresse');

    $n = \Sernuvio\Core\HostedCertificates::normalize(['cert' => ['state' => 'gefälscht', 'expires_at' => 'x']]);
    gleich('none', $n['cert']['state'], 'unbekannter Zustand');
    gleich(null, $n['cert']['expires_at'], 'ohne Zertifikat kein Ablauf');
});
pruefe('SSL auf Hosting-Knoten: Leitung, Routen und Vorlage passen zusammen', static function (): void {
    $knoten = (string) file_get_contents(__DIR__ . '/../src/Controllers/HostingNodeController.php');
    wahr(str_contains($knoten, 'HostedCertificates::OPERATIONS'), 'Knoten nimmt die Aufträge an');
    $routen = (string) file_get_contents(__DIR__ . '/../config/routes.php');
    foreach (['check', 'prepare', 'request', 'renew', 'activate'] as $aktion) {
        wahr(str_contains($routen, "'/websites/{id}/hosting/ssl/" . $aktion . "', [HostedCertController::class, '" . $aktion . "']"), 'Route ' . $aktion);
        wahr(method_exists(\Sernuvio\Controllers\HostedCertController::class, $aktion), 'Methode ' . $aktion);
        wahr(in_array('cert-' . $aktion, \Sernuvio\Core\HostedCertificates::OPERATIONS, true), 'Auftrag cert-' . $aktion);
    }
    $router = (string) file_get_contents(__DIR__ . '/../src/Core/Router.php');
    wahr(str_contains($router, 'HostedCertController::class') && str_contains($router, 'HostedBackupController::class')
        && str_contains($router, 'HostedCronController::class') && str_contains($router, 'HostedLogController::class')
        && str_contains($router, 'HostedRulesController::class') && str_contains($router, 'HostedGitController::class'),
        'Router lässt die Routen für entfernte Webseiten durch');
    $vorlage = (string) file_get_contents(__DIR__ . '/../templates/ssl/panel.php');
    wahr(!str_contains($vorlage, 'action="/websites/<?= $id ?>/ssl/'), 'keine festen Ziele mehr in der Vorlage');
});
pruefe('Sicherungen auf Hosting-Knoten: Antwort des Knotens und Leitung', static function (): void {
    $groesse = static fn (int $b): string => $b . ' B';
    $n = \Sernuvio\Core\HostedBackups::normalize([], $groesse);
    gleich([], $n['list'], 'leer');
    gleich('', $n['free_text'], 'kein freier Platz bekannt');
    gleich(7, $n['keep'], 'Vorgabe Aufbewahrung');

    $n = \Sernuvio\Core\HostedBackups::normalize([
        'list' => [
            ['id' => 3, 'filename' => 'sernuvio-kunde.test-20261203-050000.tar.gz', 'size_bytes' => 2048,
                'contents' => 'files,databases,mail,unsinn', 'databases' => 'db1,,db2', 'exists' => true, 'source' => 'schedule'],
            ['id' => 4, 'filename' => '../../etc/passwd'],
            ['id' => '5', 'filename' => 'sernuvio-kunde.test-20261203-050000.tar.gz'],
        ],
        'jobs' => [['action' => 'rm -rf', 'status' => 'ok', 'duration_ms' => 1200, 'message' => 'fertig']],
        'schedule' => 'stündlich', 'keep' => 500, 'hour' => 42, 'used_bytes' => 10, 'free_bytes' => 20,
        'busy' => true, 'databases' => ['db1', 3],
    ], $groesse);
    gleich(1, count($n['list']), 'fremder Dateiname und Kennung als Text fallen weg');
    gleich(['files', 'databases', 'mail'], $n['list'][0]['contents_list'], 'nur bekannte Teile');
    gleich(['db1', 'db2'], $n['list'][0]['databases_list'], 'leere Namen fallen weg');
    gleich('2048 B', $n['list'][0]['size_text'], 'Größe');
    gleich('create', $n['jobs'][0]['action'], 'unbekannte Aktion');
    gleich('', $n['schedule'], 'unbekannter Zeitplan');
    gleich(\Sernuvio\Core\BackupManager::clampKeep(500), $n['keep'], 'Aufbewahrung begrenzt');
    gleich(3, $n['hour'], 'ungültige Stunde');
    gleich('20 B', $n['free_text'], 'freier Platz');
    gleich(['db1'], $n['databases'], 'Datenbanknamen');
    gleich(true, $n['busy'], 'läuft');

    wahr(\Sernuvio\Core\HostedBackups::CHUNK * 4 / 3 + 4096 < \Sernuvio\Core\ClusterHosting::MAX_MESSAGE,
        'ein Stück passt base64-kodiert in eine Nachricht');
    $knoten = (string) file_get_contents(__DIR__ . '/../src/Controllers/HostingNodeController.php');
    wahr(str_contains($knoten, 'HostedBackups::OPERATIONS'), 'Knoten nimmt die Aufträge an');
    $routen = (string) file_get_contents(__DIR__ . '/../config/routes.php');
    foreach (['create', 'schedule', 'download', 'restore', 'destroy'] as $aktion) {
        wahr(str_contains($routen, "[HostedBackupController::class, '" . $aktion . "']"), 'Route ' . $aktion);
        wahr(method_exists(\Sernuvio\Controllers\HostedBackupController::class, $aktion), 'Methode ' . $aktion);
    }
    $vorlage = (string) file_get_contents(__DIR__ . '/../templates/backups/panel.php');
    wahr(str_contains($vorlage, "\$base ??= '/websites/'"), 'Formularziel einstellbar');
    wahr(substr_count($vorlage, '$offsite && ') === 2, 'Kopien lassen sich ausblenden');
});
pruefe('Aufgaben auf Hosting-Knoten: Antwort des Knotens und Leitung', static function (): void {
    $n = \Sernuvio\Core\HostedCron::normalize(['tasks' => [
        ['id' => 1, 'name' => 'Täglich', 'type' => 'url', 'target' => '/cron.php', 'schedule' => '0 3 * * *', 'enabled' => 1,
            'last_status' => 'ok', 'next' => '04.12.2026 03:00', 'runs' => [['status' => 'ok', 'started_at' => 'x'], 'kaputt']],
        ['id' => '2', 'name' => 'ohne Zahl'],
        ['id' => 3, 'type' => 'shell', 'enabled' => true, 'last_status' => 'gehackt'],
    ], 'alive' => true, 'busy' => 'nein']);
    gleich(2, $n['count'], 'Aufgabe ohne Zahlenkennung fällt weg');
    gleich(1, count($n['tasks'][0]['runs']), 'Lauf ohne Feld fällt weg');
    gleich('url', $n['tasks'][1]['type'], 'unbekannte Art');
    gleich(0, $n['tasks'][1]['enabled'], 'nur 1 ist ein');
    gleich('', $n['tasks'][1]['last_status'], 'unbekannter Zustand');
    gleich(null, $n['tasks'][1]['next'], 'kein nächster Lauf');
    gleich(true, $n['alive'], 'Planer lebt');
    gleich(false, $n['busy'], 'nur true ist true');
    $laeufe = \Sernuvio\Core\HostedCron::normalizeRuns([['status' => 'ok', 'exit_code' => 200, 'source' => 'boese', 'output' => 'fertig'], 5]);
    gleich(1, count($laeufe), 'Unsinn fällt weg');
    gleich('schedule', $laeufe[0]['source'], 'unbekannte Quelle');

    $knoten = (string) file_get_contents(__DIR__ . '/../src/Controllers/HostingNodeController.php');
    wahr(str_contains($knoten, 'HostedCron::OPERATIONS'), 'Knoten nimmt die Aufträge an');
    $routen = (string) file_get_contents(__DIR__ . '/../config/routes.php');
    foreach (['store', 'runs', 'update', 'toggle', 'start', 'destroy'] as $aktion) {
        wahr(str_contains($routen, "[HostedCronController::class, '" . $aktion . "']"), 'Route ' . $aktion);
        wahr(method_exists(\Sernuvio\Controllers\HostedCronController::class, $aktion), 'Methode ' . $aktion);
    }
    foreach (['panel', 'runs'] as $vorlage) {
        $inhalt = (string) file_get_contents(__DIR__ . '/../templates/cron/' . $vorlage . '.php');
        wahr(str_contains($inhalt, "\$base ??= '/websites/'"), 'Formularziel einstellbar in cron/' . $vorlage);
    }
});
pruefe('Protokolle, Schutz und Weiterleitungen auf Hosting-Knoten', static function (): void {
    $i = \Sernuvio\Core\HostedLogs::normalizeIndex(['files' => [['key' => 'access', 'exists' => true, 'size' => 10],
        ['key' => '../../etc/passwd']], 'current' => 'boese', 'rotated' => [['name' => 'access.log.1', 'size' => 5],
        ['name' => '../x']]]);
    // Die Schlüssel kommen aus logs.files der Konfiguration; ohne sie (wie hier) gilt keiner
    $gueltig = \Sernuvio\Core\LogManager::isValidKey('access') ? ['access'] : [];
    gleich($gueltig, array_column($i['files'], 'key'), 'unbekannter Schlüssel fällt weg');
    wahr($i['current'] !== 'boese', 'unbekannte aktuelle Datei wird ersetzt');
    gleich(['access.log.1'], array_column($i['rotated'], 'name'), 'nur harmlose Namen');
    $r = \Sernuvio\Core\HostedLogs::normalizeRead(['lines' => ['a', 3, 'b'], 'offset' => -5, 'exists' => true]);
    gleich(['a', 'b'], $r['lines'], 'nur Zeilen als Text');
    gleich(0, $r['offset'], 'kein negativer Stand');

    $p = \Sernuvio\Core\HostedProtection::normalize(['dirs' => [['id' => 1, 'path' => '/intern', 'realm' => 'Bitte',
        'exists' => true, 'users' => [['id' => 2, 'username' => 'tony', 'password' => '$2y$geheim'], ['id' => 'x']]],
        ['path' => '/ohne-id']], 'limit' => 0]);
    gleich(1, count($p['dirs']), 'Eintrag ohne Kennung fällt weg');
    gleich([['id' => 2, 'username' => 'tony']], $p['dirs'][0]['users'], 'kein Hash, nur Kennung und Name');
    gleich(1, $p['limit'], 'Grenze mindestens 1');

    $w = \Sernuvio\Core\HostedRouting::normalize(['managed' => true, 'redirects' => [['id' => 4, 'source_path' => '/alt',
        'target_url' => 'https://x.test/', 'status_code' => 301], ['source_path' => '/ohne']],
        'hotlink' => ['enabled' => true, 'hosts' => 'cdn.test'], 'errorPages' => ['404' => '<h1>weg</h1>', '503' => null]]);
    gleich(1, count($w['redirects']), 'Weiterleitung ohne Kennung fällt weg');
    gleich('<h1>weg</h1>', $w['errorPages'][404], 'Fehlerseite unter der Zahl, auch wenn JSON Text daraus macht');
    gleich(null, $w['errorPages'][503], 'keine Fehlerseite');

    $knoten = (string) file_get_contents(__DIR__ . '/../src/Controllers/HostingNodeController.php');
    foreach (['HostedLogs', 'HostedProtection', 'HostedRouting'] as $klasse) {
        wahr(str_contains($knoten, $klasse . '::OPERATIONS'), 'Knoten nimmt ' . $klasse . ' an');
    }
    wahr(str_contains($knoten, "'log-read'") && str_contains($knoten, "'backup-chunk'"), 'Leseabrufe ohne globale Sperre');
    $routen = (string) file_get_contents(__DIR__ . '/../config/routes.php');
    foreach (['index', 'tail', 'stats', 'download', 'clear'] as $aktion) {
        wahr(str_contains($routen, "[HostedLogController::class, '" . $aktion . "']"), 'Route Protokolle ' . $aktion);
        wahr(method_exists(\Sernuvio\Controllers\HostedLogController::class, $aktion), 'Methode Protokolle ' . $aktion);
    }
    foreach (['protectStore', 'protectRealm', 'protectDelete', 'protectUserAdd', 'protectUserPassword', 'protectUserDelete',
        'redirectStore', 'redirectDelete', 'hotlink', 'errorPage', 'errorPageDelete'] as $aktion) {
        wahr(str_contains($routen, "[HostedRulesController::class, '" . $aktion . "']"), 'Route ' . $aktion);
        wahr(method_exists(\Sernuvio\Controllers\HostedRulesController::class, $aktion), 'Methode ' . $aktion);
    }
    wahr(substr_count($routen, "[HostedRulesController::class, 'redirect") === 2
        && str_contains($routen, "[HostedRulesController::class, 'hotlink'], true, true"), 'Weiterleitungen nur für Administratoren');
    foreach (['logs/index', 'logs/stats', 'protected/panel', 'routing/panel'] as $vorlage) {
        $inhalt = (string) file_get_contents(__DIR__ . '/../templates/' . $vorlage . '.php');
        wahr(str_contains($inhalt, '$base ??= '), 'Ziel einstellbar in ' . $vorlage);
    }
    $index = (string) file_get_contents(__DIR__ . '/../templates/logs/index.php');
    wahr(!str_contains($index, '/websites/<?= $id ?>/logs'), 'keine festen Protokolladressen mehr');
});
pruefe('Git auf Hosting-Knoten: Isolation, Weiterreichen des Webhooks, Antwort des Knotens', static function (): void {
    // Isolierte Webseite: Klon im storage des Panels, Ziel nur im eigenen Dokumentenverzeichnis
    $jail = '/var/lib/sernuvio/site-jails/svs_0123456789abcdef0123/site';
    $site = ['id' => 7, 'domain' => 'kunde.test', 'document_root' => $jail];
    if (\Sernuvio\Core\SiteIsolation::enabled($site)) {
        $git = new \Sernuvio\Core\GitManager();
        wahr(str_ends_with($git->repoDir($site), '/storage/git-clones/7/repo.git'), 'Klon im storage');
        wahr(!str_starts_with($git->repoDir($site), $jail), 'Klon nicht im Jail');
        gleich($jail, $git->targetBase($site), 'Ziel-Stamm ist das Jail');
        wahr($git->isAllowedTarget($jail, $site), 'Dokumentenverzeichnis erlaubt');
        wahr($git->isAllowedTarget($jail . '/app', $site), 'Unterordner erlaubt');
        wahr(!$git->isAllowedTarget('/var/www/vhosts/kunde.test/x', $site), 'vHost-Stamm nicht erlaubt');
        wahr(!$git->isAllowedTarget($jail . '/../../etc', $site), 'kein Ausbruch mit ..');
    }

    // Webhook: geprüft wird auf dem Server mit dem Geheimnis
    wahr(\Sernuvio\Core\GitWebhook::signatureValid('{}', 'sha256=' . hash_hmac('sha256', '{}', 'g'), 'g'), 'Signatur gültig');
    wahr(!\Sernuvio\Core\GitWebhook::signatureValid('{}', 'sha256=' . hash_hmac('sha256', '{}', 'x'), 'g'), 'falsches Geheimnis');
    $controller = (string) file_get_contents(__DIR__ . '/../src/Controllers/GitWebhookController.php');
    wahr(str_contains($controller, "'git-webhook'") && str_contains($controller, 'sha256=[a-f0-9]{64}'), 'Weiterreichen mit Formprüfung');
    $routen = (string) file_get_contents(__DIR__ . '/../config/routes.php');
    wahr(str_contains($routen, "'/hooks/git/site/{id}', [GitWebhookController::class, 'receiveHosted'], auth: false, csrf: false"), 'Webhook-Route für Knoten');
    foreach (['save', 'newKey', 'probe', 'pull', 'fetch', 'deploy', 'destroy', 'webhook', 'composer'] as $aktion) {
        wahr(str_contains($routen, "[HostedGitController::class, '" . $aktion . "']"), 'Route ' . $aktion);
        wahr(method_exists(\Sernuvio\Controllers\HostedGitController::class, $aktion), 'Methode ' . $aktion);
        wahr(method_exists(\Sernuvio\Controllers\GitController::class, $aktion), 'lokale Methode ' . $aktion);
    }
    $knoten = (string) file_get_contents(__DIR__ . '/../src/Controllers/HostingNodeController.php');
    wahr(str_contains($knoten, 'HostedGit::OPERATIONS'), 'Knoten nimmt Git an');

    $n = \Sernuvio\Core\HostedGit::normalize(['repository' => ['id' => 3, 'url' => 'https://git.test/a.git', 'branch' => 'main',
        'auth_mode' => 'root', 'secret_encrypted' => 'GEHEIM', 'has_secret' => 1], 'commits' => [['commit' => 'abc', 'subject' => 'x'], 'kaputt'],
        'jobs' => [['id' => '1"><b>', 'action' => 'rm', 'status' => 'x']], 'busy' => 1]);
    gleich('none', $n['repository']['auth_mode'], 'unbekannte Anmeldeart');
    wahr(!isset($n['repository']['secret_encrypted']), 'kein Geheimnis in der Ansicht');
    gleich(1, count($n['commits']), 'Unsinn fällt weg');
    gleich('1b', $n['jobs'][0]['id'], 'harmlose Kennung');
    gleich(false, $n['busy'], 'nur true ist true');
    gleich([['error', 'x']], \Sernuvio\Core\HostedGit::messages(['messages' => [['error', 'x'], ['script', 'y'], 'z']]), 'nur bekannte Meldungsarten');
});
pruefe('Hauptleiste: Bereiche der Webseite unter Webseiten', static function (): void {
    \Sernuvio\Core\WebsiteNav::reset();
    gleich(null, \Sernuvio\Core\WebsiteNav::forPath('/websites'), 'Liste ohne Unterpunkte');
    $_SESSION = ['website_nav' => [5 => ['name' => 'Kunde', 'groups' => ['data' => [
        ['label' => 'Dateien', 'icon' => 'files', 'href' => '/websites/5/files', 'locked' => null],
        ['label' => 'Datenbanken', 'icon' => 'database', 'href' => '/websites/5?tab=databases', 'locked' => null],
    ]]]]];
    $nav = \Sernuvio\Core\WebsiteNav::forPath('/websites/5/files');
    wahr($nav !== null && $nav['live'] === false, 'Unterseite: gemerkte Fassung, nur Verweise');
    gleich([true, false], array_column($nav['groups']['data'], 'active'), 'aktiv ist die Seite selbst, nicht ein Reiter');
    gleich(null, $nav['groups']['data'][0]['target'], 'kein Umschalten im Browser');
    \Sernuvio\Core\WebsiteNav::publish(['id' => 5, 'name' => 'Kunde'], ['main' => [['label' => 'Übersicht', 'icon' => 'dashboard',
        'target' => 'sv-manage', 'href' => '/websites/5', 'active' => true, 'badge' => null, 'locked' => null]]]);
    $live = \Sernuvio\Core\WebsiteNav::forPath('/websites/5');
    wahr($live['live'] === true && $live['groups']['main'][0]['target'] === 'sv-manage', 'Detailseite: vollständige Liste');
    \Sernuvio\Core\WebsiteNav::reset();
    $_SESSION = ['website_nav' => [5 => ['name' => 'Kunde', 'groups' => ['data' => [
        ['key' => 'files.title', 'label' => 'Files', 'icon' => 'files', 'href' => '/websites/5/files', 'locked' => null]]]]]];
    gleich(t('files.title'), \Sernuvio\Core\WebsiteNav::forPath('/websites/5/files')['groups']['data'][0]['label'], 'nach einem Sprachwechsel übersetzt');
    $_SESSION = [];
    $leiste = (string) file_get_contents(__DIR__ . '/../templates/partials/sidebar.php');
    wahr(str_contains($leiste, 'WebsiteNav::forPath'), 'Leiste fragt die Bereiche ab');
    $seite = (string) file_get_contents(__DIR__ . '/../templates/websites/show.php');
    wahr(str_contains($seite, 'WebsiteNav::publish(') && str_contains($seite, 'sv-site-nav nav nav-pills d-lg-none'),
        'Detailseite legt die Liste ab und zeigt die Zeile nur auf schmalen Bildschirmen');
});
pruefe('Hauptleiste: wenige Bereiche, verwandte Seiten als Reiter', static function (): void {
    $n = \Sernuvio\Core\MainNav::class;
    $s = static fn (string $area, string $url, array $mehr = []): array => $mehr + ['area' => $area, 'url' => $url, 'label' => $url, 'icon' => 'ok', 'match' => 'prefix'];
    $seiten = [$s('dashboard', '/', ['match' => 'exact']), $s('websites', '/websites'), $s('websites', '/cron'), $s('servers', '/servers'),
        $s('servers', '/settings/system', ['match' => 'exact']), $s('settings', '/settings', ['also' => '/import/plesk']),
        ['url' => '/plugins/demo', 'label' => 'Demo', 'icon' => 'edit', 'match' => 'prefix']];
    $aktiv = static function (string $pfad) use ($n, $seiten): array {
        $aus = [];
        foreach (array_merge(...array_values($n::group($seiten, $pfad))) as $b) {
            if ($b['active']) {
                $aus[] = $b['url'];
            }
        }
        return $aus;
    };
    foreach (['/' => '/', '/websites/5/files' => '/websites', '/cron' => '/websites', '/settings/system' => '/servers', '/settings/system/firewall' => '/settings',
        '/import/plesk' => '/settings', '/plugins/demo/x' => '/plugins/demo'] as $pfad => $ziel) {
        gleich([$ziel], $aktiv($pfad), 'aktiv auf ' . $pfad);
    }
    gleich([], $aktiv('/account'), 'Seite außerhalb der Leiste');
    gleich(['hosting', 'admin', 'plugins'], array_keys($n::group($seiten, '/')), 'Plugins stehen für sich');
    gleich(['/websites', '/cron'], array_column($n::tabs($seiten, '/cron'), 'url'));
    gleich([[], [], []], [$n::tabs($seiten, '/websites/5'), $n::tabs($seiten, '/settings'), $n::tabs([], '/')], 'keine Reiter auf Unterseiten');

    $e = static fn (string $label, array $mehr = []): array => $mehr + ['label' => $label, 'icon' => 'ok', 'href' => '/x', 'badge' => null, 'locked' => null, 'active' => false];
    $a = \Sernuvio\Core\WebsiteNav::sections(['main' => [$e('Übersicht')], 'data' => [$e('Dateien'), $e('Zugänge', ['locked' => 'x'])],
        'dev' => [$e('PHP', ['active' => true]), $e('Git', ['badge' => ['2', 'warning']])], 'security' => [], 'server' => [$e('Einstellungen')]]);
    gleich([null, null, t('website.group_dev'), null], array_column($a, 'title'), 'nur Gruppen mit mehreren Einträgen klappen zu');
    gleich([true, 'warning', 1], [$a[2]['open'], $a[2]['alert'], count($a[1]['items'])]);
});
pruefe('ApiTokens: Form, Kopf und Ablauf', static function (): void {
    $neu = \Sernuvio\Core\ApiTokens::generate();
    wahr(preg_match('/^svt_[a-f0-9]{12}_[a-f0-9]{48}$/', $neu['token']) === 1, 'Form svt_<12>_<48>');
    gleich($neu['lookup'], \Sernuvio\Core\ApiTokens::lookupOf($neu['token']));
    gleich(hash('sha256', $neu['token']), $neu['hash'], 'gespeichert wird nur der Hash');
    gleich(null, \Sernuvio\Core\ApiTokens::lookupOf('svt_ABC_def'), 'falsche Form');
    gleich(null, \Sernuvio\Core\ApiTokens::lookupOf($neu['token'] . "\n"), 'kein Zeilenumbruch am Ende');
    gleich($neu['token'], \Sernuvio\Core\ApiTokens::fromHeader('Bearer ' . $neu['token']));
    gleich($neu['token'], \Sernuvio\Core\ApiTokens::fromHeader('bearer  ' . $neu['token'] . ' '));
    gleich('', \Sernuvio\Core\ApiTokens::fromHeader('Basic YWJjOmRlZg=='));
    gleich('', \Sernuvio\Core\ApiTokens::fromHeader('Bearer a b'));
    gleich(null, \Sernuvio\Core\ApiTokens::expiry(0, 1000000));
    gleich(date('Y-m-d H:i:s', 1000000 + 30 * 86400), \Sernuvio\Core\ApiTokens::expiry(30, 1000000));
    gleich(date('Y-m-d H:i:s', 1000000 + 3650 * 86400), \Sernuvio\Core\ApiTokens::expiry(99999, 1000000), 'gedeckelt');
});
pruefe('API: Routen, Methoden und Schreibrechte', static function (): void {
    $api = \Sernuvio\Controllers\ApiController::class;
    [$route, $werte, $bekannt] = $api::match('GET', '/api/v1/websites/12');
    wahr($route !== null && $bekannt, 'GET /websites/{id}');
    gleich('12', $werte['id'] ?? null);
    [$route, , $bekannt] = $api::match('DELETE', '/api/v1/websites/12');
    wahr($route === null && $bekannt, 'falsche Methode: Pfad bekannt (405)');
    [$route, , $bekannt] = $api::match('GET', '/api/v1/gibtsnicht');
    wahr($route === null && !$bekannt, 'unbekannter Pfad (404)');
    [$route] = $api::match('GET', '/api/v1/websites/12abc');
    wahr($route === null, 'Kennung nur aus Ziffern');
    [$route] = $api::match('GET', '/api/v1/websites/1/logs/../../etc');
    wahr($route === null, 'kein Pfadsprung im Protokollnamen');
    [$route] = $api::match('GET', '/api/v1/me/');
    wahr($route !== null, 'Schrägstrich am Ende egal');
    $oeffentlich = [];
    foreach ($api::routes() as $r) {
        [$methode, $muster, , $schreibt] = $r;
        if (($r[4] ?? false) === true) {
            $oeffentlich[] = $methode . ' ' . $muster;
            wahr(!$schreibt, 'öffentliche Route ohne Schreibrecht: ' . $muster);
            continue;
        }
        if ($methode === 'DELETE' && $muster === '/auth/token') {
            wahr(!$schreibt, 'Abmelden geht auch mit „Nur lesen“');
            continue;
        }
        wahr(($methode === 'POST') === $schreibt, 'nur POST schreibt: ' . $methode . ' ' . $muster);
    }
    gleich(['GET /info', 'POST /auth/login'], $oeffentlich, 'nur Auskunft und Anmeldung ohne Schlüssel');
    [$route] = $api::match('POST', '/api/v1/auth/login');
    wahr(($route[4] ?? false) === true, 'Anmeldung ist öffentlich');
    [$route] = $api::match('DELETE', '/api/v1/auth/token');
    wahr($route !== null && ($route[4] ?? false) === false, 'Abmelden braucht einen Schlüssel');
    foreach (['/websites/3/certificate/renew', '/websites/3/backups/7/restore', '/websites/3/cron/9/toggle',
        '/websites/3/certificate/request', '/websites/3/certificate/activate', '/websites/3/uptime',
        '/websites/3/maintenance', '/websites/3/files', '/websites/3/files/content', '/websites/3/cache',
        '/websites/3/cache/purge', '/dns/zones/example.com./records', '/dns/zones/example.com./records/delete',
        '/mail/domains/1/mailboxes', '/mail/domains/1/aliases', '/mail/mailboxes/1/delete', '/mail/mailboxes/1/vacation',
        '/mail/aliases/1/delete', '/websites/3/docker/restart', '/server/updates/check', '/server/updates/upgrade', '/server/protection/unban'] as $neu) {
        [$route] = $api::match('POST', '/api/v1' . $neu);
        wahr($route !== null && $route[3] === true, 'schreibende App-Route ' . $neu);
    }
    $mcp = (string) file_get_contents(__DIR__ . '/../bin/sernuvio-mcp.php');
    foreach (['list_websites', 'create_backup', 'git_pull', 'run_cron_task', 'read_log', 'server_status',
        'restore_backup', 'renew_certificate', 'toggle_cron_task', 'request_certificate', 'activate_https',
        'get_website_stats', 'set_uptime_monitoring', 'server_history', 'list_events', 'list_alerts', 'search_logs',
        'get_maintenance_mode', 'set_maintenance_mode', 'list_files', 'read_file', 'write_file', 'change_files',
        'set_page_cache', 'purge_page_cache', 'add_dns_record', 'delete_dns_record', 'add_mail_alias', 'delete_mail_alias',
        'delete_mailbox', 'set_vacation_reply', 'get_server_updates', 'run_server_update', 'get_server_protection',
        'unban_address', 'list_open_ports', 'list_containers', 'control_container'] as $werkzeug) {
        wahr(str_contains($mcp, "'" . $werkzeug . "'"), 'MCP-Werkzeug ' . $werkzeug);
    }
});
pruefe('PostgreSQL: fremde SQL-Dateien können keine Befehle von psql ausführen', static function (): void {
    $lauf = static function (string $inhalt): string {
        [$a, $b] = [tempnam(sys_get_temp_dir(), 'sv'), tempnam(sys_get_temp_dir(), 'sv')];
        file_put_contents($a, $inhalt);
        try {
            Sernuvio\Core\Postgres::guard($a, $b, 'wort');

            return (string) file_get_contents($b);
        } finally {
            unlink($a);
            unlink($b);
        }
    };
    gleich("\\restrict wort\nSELECT 1;\n\\! id\n", $lauf("SELECT 1;\n\\! id\n"), 'lehnt psql selbst ab');
    gleich("\\restrict wort\n--\n-- Dump\nCREATE TABLE t();\n", $lauf("--\n-- Dump\n\\restrict Abc1\nCREATE TABLE t();\n\\unrestrict Abc1\n"), 'Klammer von pg_dump fällt weg');
    gleich("\\restrict wort\nSELECT 1;\n\\unrestrict x\n\\restrict y\n", $lauf("SELECT 1;\n\\unrestrict x\n\\restrict y\n"), 'später nicht mehr');
    $weg = '';
    try {
        $lauf('PGDMP123');
    } catch (RuntimeException $e) {
        $weg = $e->getMessage();
    }
    gleich(t('pg.plain_only'), $weg);
});
pruefe('Weitere Nameserver und DNSSEC', static function (): void {
    $z = static fn (string $name, string $typ, string ...$werte): array => ['name' => $name, 'type' => $typ, 'ttl' => 3600, 'records' => array_map(static fn (string $w): array => ['content' => $w, 'disabled' => false], $werte)];
    $zone = [$z('example.com.', 'NS', 'ns1.example.com.')];
    $zwei = [['name' => 'ns2.example.com', 'ip' => '203.0.113.7'], ['name' => 'ns3.example.net', 'ip' => '2001:db8::7']];
    $inhalt = static fn (array $aus): array => array_map(static fn (array $r): array => [$r['name'], $r['type'], array_column($r['records'], 'content')], $aus);
    $zonenStand = ['a.test.' => '5', 'b.test.' => '7s'];
    [$rufen, $stand] = Sernuvio\Core\DnsSecondary::due($zonenStand, ['a.test.' => ['5', 0], 'b.test.' => ['7', 0], 'weg.test.' => ['1', 2]]);
    gleich([['b.test.'], ['a.test.' => ['5', 0], 'b.test.' => ['7s', 2]]], [$rufen, $stand], 'nur nach einer Änderung');
    $zahl = 1;
    while (($n = Sernuvio\Core\DnsSecondary::due($zonenStand, $stand))[0] !== []) {
        [$rufen, $stand] = $n;
        $zahl++;
    }
    gleich(3, $zahl, 'dreimal, dann Ruhe');
    $f = Sernuvio\Core\DnsSecondary::records(...);
    gleich([['example.com.', 'NS', ['ns1.example.com.', 'ns2.example.com.', 'ns3.example.net.']], ['ns2.example.com.', 'A', ['203.0.113.7']]], $inhalt($f('example.com.', $zone, $zwei)));
    $fertig = [$z('example.com.', 'NS', 'ns1.example.com.', 'ns2.example.com.'), $z('ns2.example.com.', 'A', '203.0.113.99')];
    gleich([], $f('example.com.', $fertig, [$zwei[0]]), 'vorhandene Adresse bleibt');
    gleich([['example.com.', 'NS', ['ns1.example.com.']]], $inhalt($f('example.com.', $fertig, [], 'ns2.example.com.')));
    gleich([], $f('example.com.', [$z('example.com.', 'NS', 'ns2.example.com.')], [], 'ns2.example.com.'), 'nie ohne Nameserver');
    $s = Sernuvio\Core\Dnssec::state(...);
    gleich(['off', 'unknown', 'off', 'pending', 'ok', 'broken', 'broken'], [$s(null, []), $s(null, ['1 13 2 ab']), $s([], []), $s([], ['1 13 2 ab']), $s(['1 13 2 AB CD'], ['9 13 2 ff', '1 13 2 abcd']), $s(['1 13 2 aa'], ['1 13 2 bb']), $s(['1 13 2 aa'], [])]);
});
pruefe('Grenzen je Webseite: Paket, Abweichung, Mindestwerte', static function (): void {
    $g = Sernuvio\Core\SiteLimits::class;
    $paket = ['site_cpu_percent' => 50, 'site_memory_mb' => 512, 'max_disk_mb' => 1000];
    gleich(['cpu' => 0, 'memory' => 0, 'disk' => 0], $g::effective([], null));
    gleich(['cpu' => 50, 'memory' => 512, 'disk' => 1064], $g::effective(['quota_cpu_percent' => null], $paket));
    gleich(['cpu' => 0, 'memory' => 64, 'disk' => 264], $g::effective(['quota_cpu_percent' => 0, 'quota_memory_mb' => 10, 'quota_disk_mb' => 200], $paket));
    gleich([null, 0, 5, 6400], [$g::input(' ', 5, 6400), $g::input('0', 5, 6400), $g::input('1', 5, 6400), $g::input('99999', 5, 6400)]);
});
pruefe('SiteFiles: Hash schützt vor Überschreiben, Pfade bleiben im Verzeichnis', static function (): void {
    $wurzel = sys_get_temp_dir() . '/sernuvio-files-' . bin2hex(random_bytes(4));
    mkdir($wurzel . '/ordner', 0700, true);
    file_put_contents($wurzel . '/a.txt', 'alt und lang');
    $seite = ['id' => 0, 'hosting_server_id' => null, 'hosting_key' => null, 'document_root' => $wurzel];
    $scheitert = static function (callable $aufruf): bool {
        try {
            $aufruf();
        } catch (\RuntimeException) {
            return true;
        }

        return false;
    };
    $f = \Sernuvio\Core\SiteFiles::class;
    // Die Tests laufen ohne geladene Konfiguration; dort ist der Dateimanager aus
    $einstellungen = new \ReflectionProperty(\Sernuvio\Core\App::class, 'config');
    $vorher = $einstellungen->getValue();
    $einstellungen->setValue(null, array_replace_recursive($vorher, ['files' => ['enabled' => true]]));
    try {
        wahr($scheitert(static fn () => $f::change($seite, 'save', ['path' => 'a.txt', 'content' => 'neu', 'hash' => sha1('anders')])), 'fremde Änderung');
        gleich('alt und lang', file_get_contents($wurzel . '/a.txt'));
        $f::change($seite, 'save', ['path' => 'a.txt', 'content' => 'neu', 'hash' => sha1('alt und lang')]);
        gleich('neu', file_get_contents($wurzel . '/a.txt'));
        wahr($scheitert(static fn () => $f::change($seite, 'delete', ['path' => ''])), 'nicht die Wurzel');
        wahr($scheitert(static fn () => $f::change($seite, 'delete', ['path' => 'ordner/../../x'])), 'kein Pfadsprung');
        wahr($scheitert(static fn () => $f::change($seite, 'usage', [])), 'nur bekannte Änderungen');
        $f::change($seite, 'delete', ['path' => 'ordner']);
        gleich(['a.txt'], array_column($f::request($seite, 'list')['entries'], 'name'));
    } finally {
        $einstellungen->setValue(null, $vorher);
        @unlink($wurzel . '/a.txt');
        @rmdir($wurzel . '/ordner');
        @rmdir($wurzel);
    }
});
pruefe('DnsActions: Werte eines Eintrags', static function (): void {
    $satz = [['name' => 'a.test.', 'type' => 'A', 'ttl' => 300, 'records' => [['content' => '192.0.2.1'], ['content' => '192.0.2.2']]]];
    gleich(['contents' => ['192.0.2.1', '192.0.2.2'], 'ttl' => 300], \Sernuvio\Core\DnsActions::contentsOf($satz, 'a.test.', 'A'));
    gleich(['contents' => [], 'ttl' => null], \Sernuvio\Core\DnsActions::contentsOf($satz, 'a.test.', 'TXT'));
});
pruefe('PleskImport: Bestand, Schlüssel und Hashes', static function (): void {
    $p = \Sernuvio\Core\PleskImport::class;
    $seiten = $p::parseSites(
        "1\tExample.com\t0\t/var/www/vhosts/example.com/httpdocs\tplesk-php83-fpm\n"
            . "2\talt.test\t16\t/srv/fremd\tplesk-php74-fpm\n3\tkaputt domain\t0\t/var/www/vhosts/x\tNULL\n4\tnur.dom\t0\tNULL\tNULL",
        "1\twww2.example.com\n1\tböse alias\n9\twaise.test",
        "1\twpkunde\twpuser,bad user,zweiter\n1\tBad-Name\tx\n2\tdb_alt\tNULL",
        "1\tinfo\n1\t../evil\n2\tPost"
    );
    gleich(['example.com', 'alt.test', 'nur.dom'], array_column($seiten, 'domain'), 'ungültige Domain fällt weg');
    [$a, $b, $c] = $seiten;
    gleich('active', $a['status']);
    gleich('suspended', $b['status']);
    gleich('8.3', $a['php']);
    gleich(['www2.example.com'], $a['aliases']);
    gleich([['name' => 'wpkunde', 'users' => ['wpuser', 'zweiter']]], $a['databases'], 'ungültiger Benutzer fällt weg');
    gleich([['plesk.skip_database', ['name' => 'Bad-Name']]], $a['skipped']);
    gleich(['info'], $a['mailboxes']);
    gleich('', $b['root'], 'Wurzel außerhalb /var/www/vhosts');
    gleich('plesk.skip_root', $b['skipped'][0][0]);
    gleich(['post'], $b['mailboxes']);
    gleich('', $c['php']);
    gleich('', $c['root']);
    wahr(str_contains($p::note($b['skipped'][0]), '/srv/fremd'), 'Hinweis wird übersetzt');
    gleich('alter Text', $p::note('alter Text'));
    gleich('', $p::note(['fremd.key', []]), 'nur eigene Schlüssel');

    wahr($p::validRoot('/var/www/vhosts/a.de/httpdocs'), 'gültige Wurzel');
    wahr(!$p::validRoot('/var/www/vhosts/a.de/../../etc'), 'kein ..');
    wahr(!$p::validRoot('/var/www/vhosts'), 'nicht der Ordner selbst');
    wahr(!$p::validRoot('/var/www/vhostsx/a'), 'Präfix genau');
    wahr($p::validDbUser('wp_user1') && !$p::validDbUser('a b') && !$p::validDbUser(str_repeat('a', 33)), 'DB-Benutzer');
    gleich('8.3', $p::phpVersion('plesk-php83-fpm'));
    gleich('7.4', $p::phpVersion('plesk-php74-cgi'));
    gleich('8.10', $p::phpVersion('plesk-php810-fpm'));
    gleich('', $p::phpVersion('module'));

    $scan = "# 127.0.0.1:2222 SSH-2.0\n[127.0.0.1]:2222 ssh-ed25519 AAAAC3Nz\n[127.0.0.1]:2222 ssh-ed25519 AAAAC3Nz\n"
        . "[10.0.0.1]:2222 ssh-rsa AAAAB3\n[127.0.0.1]:2222 ssh-dss AAAAB3\n[127.0.0.1]:2222 ssh-rsa AAAA; rm -rf /\n";
    gleich(['[127.0.0.1]:2222 ssh-ed25519 AAAAC3Nz'], $p::parseKeyscan($scan, '127.0.0.1', 2222), 'nur passender Host, bekannte Typen');
    gleich(['plesk.example ecdsa-sha2-nistp256 AAAAE2'], $p::parseKeyscan('plesk.example ecdsa-sha2-nistp256 AAAAE2', 'plesk.example', 22), 'Port 22 ohne Klammern');

    $auth = "+----------+\n| address | flags | password |\n+---+\n| Info@Example.com |  | Geheim 1|x |\n| leer@example.com |  |  |\n| kaputt |  | x |\n";
    gleich(['info@example.com' => 'Geheim 1|x'], $p::parseMailAuth($auth), 'Klartext, leer und ungültig fallen weg');

    gleich('*89AF7B968A4F55F6DEA141974CC0919AD4AEFF4A',
        $p::nativeHash("CREATE USER `wpuser`@`localhost` IDENTIFIED BY PASSWORD '*89AF7B968A4F55F6DEA141974CC0919AD4AEFF4A'"));
    gleich(null, $p::nativeHash("CREATE USER `x`@`%` IDENTIFIED WITH 'caching_sha2_password' AS '\$A\$005\$abc'"));
});
/** Eine Vorlage aus resources/vhost wie VhostManager::render, mit festen Werten. */
function vhostFuerTest(string $server, array $werte): string
{
    $daten = $werte + [
        'marker' => '# sernuvio:managed', 'domain' => 'node.example', 'aliases' => ['www.node.example'],
        'serverNames' => 'node.example www.node.example',
        'documentRoot' => '/var/lib/sernuvio/site-jails/svs_0123456789abcdef0123/site',
        'fpmSocket' => '/run/sernuvio-svs_0123456789abcdef0123/php.sock', 'isolated' => true,
        'acmeRoot' => '/var/lib/sernuvio/site-acme/svs_0123456789abcdef0123', 'phpIndex' => false, 'drupal' => false,
        'ssl' => true, 'httpPort' => 80, 'proxyHealthPath' => '',
        'sslCertificate' => '/etc/letsencrypt/live/node.example/fullchain.pem',
        'sslCertificateKey' => '/etc/letsencrypt/live/node.example/privkey.pem',
        'suspended' => false, 'http2' => 'listen', 'waf' => false, 'wafBlock' => false, 'wafAus' => false,
        'wafRegeln' => '', 'ipv6' => true, 'logDir' => '/var/www/vhosts/node.example/logs',
        'protections' => [
            ['path' => '/', 'realm' => 'Ganze Seite', 'file' => '/var/www/vhosts/node.example/.htpasswd', 'root' => true],
            ['path' => '/admin', 'realm' => 'Admin', 'file' => '/var/www/vhosts/node.example/admin.htpasswd', 'root' => false],
        ],
        'redirects' => [['path' => '/alt.html', 'target' => 'https://node.example/neu', 'code' => 301]],
        'hotlink' => ['hosts' => ['cdn.example']],
        'errorPages' => [404, 503], 'errorDir' => '/var/www/vhosts/node.example/errors',
        'nodePort' => 31005,
        'blocking' => ['agents' => '', 'ips' => []],
        'robots' => ['serve' => false, 'noindex' => false],
    ];
    extract($daten, EXTR_SKIP);
    ob_start();
    require __DIR__ . '/../resources/vhost/' . $server . '.php';

    return rtrim((string) preg_replace("/\n{3,}/", "\n\n", (string) ob_get_clean())) . "\n";
}

pruefe('Node.js: Eingaben, Umgebung und Zustandszeile', static function (): void {
    $n = \Sernuvio\Core\NodeApps::class;
    wahr($n::validDir('') && $n::validDir('app') && $n::validDir('apps/api_1'), 'gültige Verzeichnisse');
    foreach (['../x', 'a/../b', '.hidden', 'a//b', 'a b', '-x', str_repeat('a/', 120)] as $falsch) {
        wahr(!$n::validDir($falsch), 'Verzeichnis abgewiesen: ' . $falsch);
    }
    wahr($n::validEntry('server.js') && $n::validEntry('dist/index.mjs') && $n::validEntry('app.cjs'), 'gültige Startdateien');
    foreach (['-r.js', '../x.js', 'a/./b.js', 'server', 'server.ts', '/abs.js', 'a b.js', 'x.js; rm'] as $falsch) {
        wahr(!$n::validEntry($falsch), 'Startdatei abgewiesen: ' . $falsch);
    }
    wahr($n::validScript('start') && $n::validScript('start:prod'), 'Skript');
    wahr(!$n::validScript('-x') && !$n::validScript('a b') && !$n::validScript(''), 'Skript abgewiesen');
    gleich(['DB_URL' => 'mysql://u:p@h/db', 'Q' => 'a b', 'S' => 'x=y'],
        $n::parseEnv("# Kommentar\nDB_URL=mysql://u:p@h/db\n\nexport Q=\"a b\"\nS='x=y'\n"), 'Textfeld');
    foreach (["PORT=1", "path=/x", "1A=x", "A-B=x", "OHNE"] as $falsch) {
        try {
            $n::parseEnv($falsch);
            wahr(false, 'Umgebung abgewiesen: ' . $falsch);
        } catch (RuntimeException) {
        }
    }
    gleich("A=1\nB=x y", $n::envText(['A' => '1', 'B' => 'x y']));
    gleich(['active' => 'active', 'port' => 31005], $n::lastJson("Created symlink…\n{\"active\":\"active\",\"port\":31005}\n"));
    gleich(null, $n::lastJson('kein JSON'));
    gleich('Created symlink…', $n::cleanOutput("Created symlink…\n{\"active\":\"failed\"}"));
    gleich(['install', 'build'], $n::actions());
    wahr(!$n::validPackage('express'), 'keine Einzelpakete');
    wahr(in_array('nodejs', \Sernuvio\Core\FeatureAccess::FEATURES, true), 'zuschaltbar');
    wahr(!in_array('nodejs', \Sernuvio\Core\FeatureAccess::OPERABLE, true), 'Ausführung, kein Formular');
});
pruefe('Node.js: Helfer, sudo und Einrichtung passen zusammen', static function (): void {
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-node');
    $sudo = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio.sudoers');
    $install = (string) file_get_contents(__DIR__ . '/../install.sh');
    $pfade = (string) file_get_contents(__DIR__ . '/../deploy/release-paths.sh');
    wahr(str_contains($helfer, "const ACTIONS = ['install', 'build', 'start', 'restart', 'stop', 'disable', 'status', 'logs'];"), 'Vorgänge');
    foreach (\Sernuvio\Core\NodeApps::RESERVED_ENV as $name) {
        wahr(str_contains($helfer, "'" . $name . "'"), 'Helfer reserviert ' . $name);
    }
    foreach (['NoNewPrivileges=yes', 'ProtectSystem=strict', "'User=' . \$user", 'Environment=HOST=127.0.0.1', 'MemoryMax='] as $zeile) {
        wahr(str_contains($helfer, $zeile), 'Unit: ' . $zeile);
    }
    wahr(str_contains($sudo, '/usr/local/sbin/sernuvio-node ""') && str_contains($sudo, 'env_keep += "SERNUVIO_NODE"'), 'sudoers');
    wahr(str_contains($install, 'sernuvio-node') && str_contains($install, '/etc/sernuvio/node.ini'), 'install.sh');
    wahr(str_contains($pfade, 'deploy/sernuvio-node') && str_contains($pfade, 'public/assets/nodejs.js'), 'Release');
    wahr(is_file(__DIR__ . '/../database/migrations/053_node_apps.sql'), 'Migration');
});
pruefe('Node.js: Weitergabe in beiden Vorlagen besteht die Positivliste von sernuvio-apply', static function (): void {
    if (!defined('SERNUVIO_APPLY_TEST')) {
        define('SERNUVIO_APPLY_TEST', true);
    }
    if (!function_exists('checkContent')) {
        ob_start();
        require __DIR__ . '/../deploy/sernuvio-apply';
        ob_end_clean();
    }
    $config = ['log_bases' => ['/var/www/vhosts'], 'socket_bases' => ['/run/php']];
    foreach (['nginx', 'apache'] as $server) {
        foreach ([[], ['ssl' => false], ['proxyHealthPath' => '/.sernuvio-health-7', 'ssl' => false, 'httpPort' => 80],
            ['protections' => [], 'redirects' => [], 'hotlink' => null, 'errorPages' => []]] as $abweichung) {
            $text = vhostFuerTest($server, $abweichung);
            wahr(str_contains($text, '127.0.0.1:31005'), $server . ': Weitergabe drin');
            $grund = checkContent($text, $config);
            if ($abweichung === [] || isset($abweichung['protections'])) {
                gleich(null, $grund, $server . ' ' . json_encode($abweichung));
            }
        }
        $ohne = vhostFuerTest($server, ['nodePort' => 0]);
        wahr(!str_contains($ohne, '127.0.0.1:'), $server . ': ohne Anwendung keine Weitergabe');
        gleich(null, checkContent($ohne, $config), $server . ' ohne Anwendung');
        $fremd = str_replace('127.0.0.1:31005', '127.0.0.1:3306', vhostFuerTest($server, []));
        wahr(is_string(checkContent($fremd, $config)), $server . ': Port außerhalb des Bereichs abgewiesen');
        $pausiert = vhostFuerTest($server, ['suspended' => true]);
        wahr(!str_contains($pausiert, '127.0.0.1:'), $server . ': im Wartungsmodus keine Weitergabe');
    }
    $nginx = vhostFuerTest('nginx', []);
    wahr(substr_count($nginx, 'location ^~ /.well-known/acme-challenge/') === 1, 'nginx: Prüfpfad bleibt eigener Block');
    wahr(str_contains($nginx, "location / {\n        auth_basic \"Ganze Seite\";"), 'nginx: Schutz vor der Weitergabe');
    $apache = vhostFuerTest('apache', []);
    wahr(strpos($apache, 'RewriteRule "^/alt\\.html(/|$)"') < strpos($apache, 'http://127.0.0.1:31005/$1 [P,L]'), 'Apache: Weiterleitung vor der Weitergabe');
    wahr(str_contains($apache, '<Location "/">'), 'Apache: Schutz über Location');
});
/** DNS-Antworten aus einer Tabelle: [name|typ|server] => Einträge, null = keine Antwort. */
function dnsFake(array $tabelle, bool $server = true): \Sernuvio\Core\DnsLookup
{
    return new class($tabelle, $server) extends \Sernuvio\Core\DnsLookup {
        public function __construct(private array $t, private bool $s)
        {
            parent::__construct('', '/bin/false');
        }
        public function canAskServers(): bool
        {
            return $this->s;
        }
        public function query(string $name, string $type, string $server = '', bool $recurse = true): ?array
        {
            $schluessel = rtrim($name, '.') . '|' . $type . ($server !== '' ? '|' . $server : '');
            if (array_key_exists($schluessel, $this->t)) {
                $wert = $this->t[$schluessel];
                if ($wert === null) {
                    return null;
                }
                return is_string($wert) ? ['status' => $wert, 'records' => [], 'aa' => false]
                    : ['status' => 'NOERROR', 'records' => $wert, 'aa' => $server !== ''];
            }
            return ['status' => 'NOERROR', 'records' => [], 'aa' => $server !== ''];
        }
    };
}
pruefe('DNS-Diagnose: dig lesen und SPF zerlegen', static function (): void {
    $l = \Sernuvio\Core\DnsLookup::class;
    $dig = ";; Got answer:\n;; ->>HEADER<<- opcode: QUERY, status: NOERROR, id: 1\n;; flags: qr aa rd; QUERY: 1, ANSWER: 2\n\n"
        . "example.com.\t300\tIN\tTXT\t\"v=spf1 \" \"ip4:203.0.113.5 -all\"\nexample.com.\t300\tIN\tTXT\t\"google-site-verification=x\"\n"
        . "example.com.\t300\tIN\tRRSIG\tTXT 13 2 300 ...\n";
    gleich(['status' => 'NOERROR', 'records' => ['v=spf1 ip4:203.0.113.5 -all', 'google-site-verification=x'], 'aa' => true], $l::parseDig($dig, 'TXT'));
    gleich('NXDOMAIN', $l::parseDig(";; ->>HEADER<<- opcode: QUERY, status: NXDOMAIN, id: 2\n;; flags: qr rd ra;", 'A')['status']);
    gleich(null, $l::parseDig(";; connection timed out; no servers could be reached", 'A'));
    gleich('a"b', $l::joinTxt('"a\"b"'));
    $s = \Sernuvio\Core\DnsDiagnosis::analyzeSpf('v=spf1 a mx ip4:203.0.113.5 include:_spf.google.com ~all');
    gleich('~', $s['all']);
    gleich(3, $s['lookups']);
    gleich(['203.0.113.5'], $s['ip4']);
    wahr($s['a'] && $s['mx'] && $s['include'], 'Mechanismen');
    gleich('+', \Sernuvio\Core\DnsDiagnosis::analyzeSpf('v=spf1 +all')['all']);
    gleich(null, \Sernuvio\Core\DnsDiagnosis::analyzeSpf('v=spf1 -a ip4:1.2.3.4')['all']);
    wahr(!\Sernuvio\Core\DnsDiagnosis::analyzeSpf('v=spf1 -a ip4:1.2.3.4')['a'], '-a erlaubt nichts');
});
pruefe('DNS-Diagnose: gesunde Domain hier und typische Fehler', static function (): void {
    $kontext = ['ipv4' => '203.0.113.5', 'ipv6' => '2001:db8::5', 'mail_host' => 'mail.host.example', 'nameservers' => ['ns1.host.example.', 'ns2.host.example.'],
        'website' => true, 'www' => true, 'mail' => null, 'zone_local' => true];
    $gut = [
        'kunde.example|NS' => ['ns1.host.example.', 'ns2.host.example.'],
        'ns1.host.example|A' => ['198.51.100.1'], 'ns2.host.example|A' => ['198.51.100.2'],
        'kunde.example|SOA|198.51.100.1' => ['ns1.host.example. hostmaster.kunde.example. 2026120301 10800 3600 604800 3600'],
        'kunde.example|SOA|198.51.100.2' => ['ns1.host.example. hostmaster.kunde.example. 2026120301 10800 3600 604800 3600'],
        'kunde.example|A' => ['203.0.113.5'], 'kunde.example|AAAA' => ['2001:db8:0::5'], 'www.kunde.example|A' => ['203.0.113.5'],
        'kunde.example|TXT' => ['v=spf1 mx -all'], '_dmarc.kunde.example|TXT' => ['v=DMARC1; p=quarantine'],
        'kunde.example|CAA' => ['0 issue "letsencrypt.org"'],
    ];
    $d = new \Sernuvio\Core\DnsDiagnosis(dnsFake($gut));
    $r = $d->run('Kunde.Example.', $kontext);
    $stand = array_column($r['checks'], 'status', 'id');
    gleich(['ns' => 'ok', 'ns_answer' => 'ok', 'a' => 'ok', 'aaaa' => 'ok', 'www' => 'ok', 'mx' => 'info', 'spf' => 'ok', 'dmarc' => 'ok', 'caa' => 'ok', 'dnssec' => 'info'], $stand);
    gleich(0, $r['counts']['error'] + $r['counts']['warn']);
    $r = (new \Sernuvio\Core\DnsDiagnosis(dnsFake(array_merge($gut, ['kunde.example|MX' => ['10 mail.host.example.']]))))->run('kunde.example', $kontext);
    gleich('warn', array_column($r['checks'], 'status', 'id')['mx'], 'MX zeigt hierher, Mail-Domain fehlt');
    $ohneZone = ['zone_local' => false, 'dns_server' => true] + $kontext;
    $r = (new \Sernuvio\Core\DnsDiagnosis(dnsFake($gut)))->run('kunde.example', $ohneZone);
    gleich('error', array_column($r['checks'], 'status', 'id')['ns'], 'zeigt hierher, Zone fehlt');

    $schlecht = array_merge($gut, [
        'kunde.example|NS' => ['ns1.alt-hoster.example.', 'ns2.alt-hoster.example.'],
        'ns1.alt-hoster.example|A' => ['192.0.2.1'], 'ns2.alt-hoster.example|A' => [],
        'kunde.example|SOA|192.0.2.1' => ['a. b. 1 1 1 1 1'],
        'kunde.example|A' => ['192.0.2.80'], 'kunde.example|AAAA' => [], 'www.kunde.example|A' => [],
        'kunde.example|TXT' => ['v=spf1 a -all', 'v=spf1 +all'], '_dmarc.kunde.example|TXT' => ['v=DMARC1; p=none'],
        'kunde.example|CAA' => ['0 issue "digicert.com"; account=1', '0 iodef "mailto:x@kunde.example"'],
    ]);
    $r = (new \Sernuvio\Core\DnsDiagnosis(dnsFake($schlecht)))->run('kunde.example', $kontext);
    $stand = array_column($r['checks'], 'status', 'id');
    gleich('error', $stand['ns'], 'fremde Nameserver');
    gleich('error', $stand['ns_answer'], 'ein Server ohne Adresse');
    gleich('error', $stand['a'], 'A zeigt woandershin');
    gleich('info', $stand['aaaa'], 'kein AAAA');
    gleich('warn', $stand['www'], 'www fehlt, ist aber Alias');
    gleich('error', $stand['spf'], 'zwei SPF');
    gleich('info', $stand['dmarc'], 'p=none');
    gleich('error', $stand['caa'], 'CAA sperrt LE');
    $r = (new \Sernuvio\Core\DnsDiagnosis(dnsFake(['shop.kunde.example|NS' => [], 'kunde.example|CAA' => ['0 issue "letsencrypt.org"'],
        'shop.kunde.example|A' => ['203.0.113.5']])))->run('shop.kunde.example', ['website' => false, 'mail' => null] + $kontext);
    $stand = array_column($r['checks'], 'status', 'id');
    gleich(['ns' => 'info', 'a' => 'ok', 'mx' => 'info', 'spf' => 'info', 'dmarc' => 'info', 'caa' => 'ok', 'dnssec' => 'info'], $stand, 'Unterdomain erbt NS und CAA');
    wahr(str_contains(array_column($r['checks'], 'message', 'id')['caa'], 'kunde.example'), 'CAA nennt die Elternzone');

    $mail = $kontext + [];
    $mail['website'] = false;
    $mail['mail'] = ['selector' => 'sv', 'public' => 'ABC'];
    $mail['zone_local'] = false;
    $r = (new \Sernuvio\Core\DnsDiagnosis(dnsFake([
        'post.example|NS' => ['ns.a.example.'], 'ns.a.example|A' => ['192.0.2.9'],
        'post.example|SOA|192.0.2.9' => ['a. b. 7 1 1 1 1'],
        'post.example|MX' => ['10 mx.nirgends.example.'], 'post.example|TXT' => ['v=spf1 ip4:192.0.2.1 -all'],
        'sv._domainkey.post.example|TXT' => [],
    ], false)))->run('post.example', $mail);
    $stand = array_column($r['checks'], 'status', 'id');
    gleich('warn', $stand['ns'], 'nur ein Nameserver');
    gleich('info', $stand['ns_answer'], 'ohne dig übersprungen');
    gleich('error', $stand['mx'], 'MX ohne Adresse');
    gleich('warn', $stand['spf'], 'Server fehlt im SPF');
    gleich('error', $stand['dkim'], 'DKIM fehlt');
    gleich('warn', $stand['dmarc'], 'DMARC fehlt bei Mail');

    $r = (new \Sernuvio\Core\DnsDiagnosis(dnsFake(['weg.example|NS' => 'NXDOMAIN'])))->run('weg.example', $kontext);
    gleich([['ns', 'error']], array_map(static fn (array $c): array => [$c['id'], $c['status']], $r['checks']), 'NXDOMAIN beendet');
    $r = (new \Sernuvio\Core\DnsDiagnosis(dnsFake(['still.example|NS' => null])))->run('still.example', $kontext);
    gleich('error', $r['checks'][0]['status'], 'keine Antwort');
});
pruefe('Sperre: Adressen, Muster und Vorlagen bestehen sernuvio-apply', static function (): void {
    $b = \Sernuvio\Core\BotBlocker::class;
    gleich(['ips' => ['203.0.113.7', '198.51.100.0/24', '2001:db8::/32'], 'invalid' => ['10.0.0.0/4', 'kaputt']],
        $b::parseIps("203.0.113.7/32\n198.51.100.9/24 # Kommentar\n2001:db8::1/32, 10.0.0.0/4 kaputt 203.0.113.7"));
    gleich(null, $b::network('::/0'));
    gleich('(?:GPTBot|a\\.b)', $b::pattern(['GPTBot', 'a.b', 'x"y', 'GPTBot']));
    foreach (array_merge($b::TOOLS, $b::SEO, $b::AI) as $name) {
        wahr(preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,40}$/D', $name) === 1, 'Name ' . $name);
    }
    $muster = '/' . $b::pattern($b::AI) . '/i';
    wahr(preg_match($muster, 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)') === 1, 'GPTBot erkannt');
    wahr(preg_match('/' . $b::pattern(array_merge($b::TOOLS, $b::SEO, $b::AI)) . '/i',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36') !== 1, 'Browser nicht');

    if (!defined('SERNUVIO_APPLY_TEST')) {
        define('SERNUVIO_APPLY_TEST', true);
    }
    if (!function_exists('checkContent')) {
        ob_start();
        require __DIR__ . '/../deploy/sernuvio-apply';
        ob_end_clean();
    }
    $config = ['log_bases' => ['/var/www/vhosts'], 'socket_bases' => ['/run/php']];
    $sperre = ['agents' => $b::pattern(array_merge($b::TOOLS, $b::SEO, $b::AI)), 'ips' => ['203.0.113.7', '2001:db8::/32']];
    foreach (['nginx', 'apache'] as $server) {
        foreach ([0, 31005] as $port) {
            $text = vhostFuerTest($server, ['blocking' => $sperre, 'nodePort' => $port]);
            wahr(str_contains($text, '203.0.113.7') && str_contains($text, 'GPTBot'), $server . ': Sperre drin');
            gleich(null, checkContent($text, $config), $server . ' Port ' . $port);
        }
        $fremd = str_replace('(?:sqlmap', '(?:sql"map', vhostFuerTest($server, ['blocking' => $sperre]));
        wahr(is_string(checkContent($fremd, $config)), $server . ': fremdes Muster abgewiesen');
    }
    $nginx = vhostFuerTest('nginx', ['blocking' => $sperre, 'nodePort' => 0, 'ssl' => false]);
    wahr(strpos($nginx, 'deny 203.0.113.7;') < strpos($nginx, 'location / {'), 'nginx: Sperre vor den location-Blöcken');
});
pruefe('Firewall: Eingaben und Schutz vor dem Aussperren', static function (): void {
    $f = \Sernuvio\Core\FirewallManager::class;
    gleich(['action' => 'allow', 'source' => '203.0.113.7', 'ports' => '3306', 'proto' => 'tcp', 'service' => 'mysql', 'note' => 'Büro'],
        $f::validate('allow', '203.0.113.7/32', 'mysql', 'egal', 'udp', "Büro\n"));
    gleich('22,20:21,40000:40100', $f::normalizePorts('22, 20-21; 40000:40100'));
    gleich(null, $f::normalizePorts('0'));
    gleich(null, $f::normalizePorts('70000'));
    gleich(null, $f::normalizePorts('22;rm -rf'));
    gleich('', $f::validate('deny', '198.51.100.0/24', 'all', '', 'tcp', '')['ports']);
    gleich('any', $f::validate('allow', '', 'custom', '8080', 'both', '')['source']);
    foreach ([['deny', '', 'ssh'], ['allow', '', 'all'], ['allow', '0.0.0.0/0', 'ssh'], ['allow', 'x', 'ssh'], ['allow', '1.2.3.4', 'telnet'], ['block', '1.2.3.4', 'ssh']] as [$a, $q, $d]) {
        try {
            $f::validate($a, $q, $d, '', 'tcp', '');
            wahr(false, 'abgewiesen: ' . $a . ' ' . $q . ' ' . $d);
        } catch (RuntimeException) {
        }
    }
    wahr($f::blocksAddress(['action' => 'deny', 'source' => '198.51.100.0/24'], '198.51.100.20'), 'trifft eigene Adresse');
    wahr(!$f::blocksAddress(['action' => 'allow', 'source' => '198.51.100.0/24'], '198.51.100.20'), 'Freigabe trifft nicht');
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-firewall');
    wahr(str_contains($helfer, "fail('Refusing to block every address.')"), 'Helfer verweigert Sperre für alle');
    wahr(str_contains($helfer, "[\$ufw, 'prepend', 'deny']") && str_contains($helfer, 'priority="-10"'), 'Sperren vor Freigaben');
    $sudo = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio.sudoers');
    wahr(str_contains($sudo, '/usr/local/sbin/sernuvio-firewall ""') && str_contains($sudo, 'SERNUVIO_FIREWALL'), 'sudoers');
});
pruefe('robots.txt: Tester nach RFC 9309, Vorlagen und Prüfung', static function (): void {
    $r = \Sernuvio\Core\RobotsTxt::class;
    $txt = "User-agent: *\nDisallow: /privat/\nAllow: /privat/oeffentlich\nDisallow: /*.pdf$\nDisallow: /suche?\n\n"
        . "User-agent: Googlebot\nDisallow: /nur-google/\n\nUser-agent: GPTBot\nUser-agent: CCBot\nDisallow: /\n\nUser-agent: googlebot\nDisallow: /auch/\n";
    $erlaubt = static fn (string $a, string $u): bool => $r::test($txt, $a, $u)['allowed'];
    wahr($erlaubt('Bingbot', '/'), 'Bing darf /');
    wahr(!$erlaubt('Bingbot', '/privat/x'), 'Bing nicht /privat/');
    wahr($erlaubt('Bingbot', '/privat/oeffentlich/a'), 'längere Allow-Regel gewinnt');
    wahr(!$erlaubt('Bingbot', '/a/b.pdf') && $erlaubt('Bingbot', '/a/b.pdf?x=1'), '$ am Ende');
    wahr(!$erlaubt('Bingbot', '/suche?q=1') && $erlaubt('Bingbot', '/suche'), 'Query');
    wahr($erlaubt('Googlebot', '/privat/x'), 'Googlebot hat eigene Gruppe, * gilt nicht');
    wahr(!$erlaubt('Googlebot', '/nur-google/') && !$erlaubt('Googlebot', '/auch/x'), 'Gruppen desselben Namens zusammengelegt');
    wahr(!$erlaubt('Googlebot-News', '/nur-google/'), 'Googlebot-News fällt auf Googlebot zurück');
    wahr(!$erlaubt('GPTBot', '/') && !$erlaubt('ccbot', '/x'), 'Mehrere User-agent-Zeilen einer Gruppe');
    gleich('Disallow: /privat/', $r::test($txt, 'Bingbot', 'https://x.example/privat/a?b')['rule']);
    gleich(['allowed' => true, 'group' => '*', 'rule' => 'Allow: /x', 'line' => 3], $r::test("User-agent: *\nDisallow: /x\nAllow: /x\n", 'a', '/x'), 'Gleichstand: Allow');
    wahr($r::test('', 'Googlebot', '/')['allowed'], 'leer heißt erlaubt');

    $neu = $r::applyPreset("User-agent: *\nDisallow: /alt/\n\nUser-agent: Bingbot\nDisallow: /b/\n\nSitemap: https://x.example/s.xml\n", 'block_all', 'x.example');
    wahr(str_starts_with($neu, "User-agent: *\nDisallow: /\n") && str_contains($neu, "User-agent: Bingbot\nDisallow: /b/")
        && !str_contains($neu, '/alt/'), 'Vorlage ersetzt nur die Gruppe für *');
    $ki = $r::applyPreset($neu, 'ai', 'x.example');
    wahr(str_contains($ki, 'User-agent: Google-Extended') && str_contains($ki, 'User-agent: GPTBot'), 'KI-Gruppe');
    gleich($ki, $r::applyPreset($ki, 'ai', 'x.example'), 'zweimal ändert nichts');
    gleich("User-agent: *\nAllow: /\n\nSitemap: https://x.example/sitemap.xml\n", $r::applyPreset($r::applyPreset('', 'allow_all', 'x.example'), 'sitemap', 'x.example'));
    gleich([], $r::lint($ki), 'Vorlagen erzeugen keine Hinweise');
    gleich([], $r::lint($r::applyPreset('', 'wordpress', 'x.example')), 'WordPress-Vorlage ohne Hinweis');

    $schluessel = array_column($r::lint("Disallow: /x\nUser-agent: *\nDisalow: /y\nAllow: privat\nSitemap: /s.xml\nCrawl-delay: viel\nkaputt\nDisallow: /admin/\n"), 'key');
    foreach (['lint_rule_without_agent', 'lint_unknown_field', 'lint_path_slash', 'lint_sitemap_url', 'lint_crawl_delay', 'lint_syntax', 'lint_reveals'] as $k) {
        wahr(in_array($k, $schluessel, true), 'Prüfung: ' . $k);
    }
    gleich("a\nb\n", $r::normalize("\xEF\xBB\xBFa\r\nb\r\n\r\n"));
    wahr(in_array('robots', \Sernuvio\Core\FeatureAccess::OPERABLE, true), 'für Kunden bedienbar');

    if (!defined('SERNUVIO_APPLY_TEST')) {
        define('SERNUVIO_APPLY_TEST', true);
    }
    if (!function_exists('checkContent')) {
        ob_start();
        require __DIR__ . '/../deploy/sernuvio-apply';
        ob_end_clean();
    }
    $config = ['log_bases' => ['/var/www/vhosts'], 'socket_bases' => ['/run/php']];
    foreach (['nginx', 'apache'] as $server) {
        foreach ([0, 31005] as $port) {
            foreach ([[], ['errorPages' => []]] as $abw) {
                $text = vhostFuerTest($server, $abw + ['nodePort' => $port, 'robots' => ['serve' => true, 'noindex' => true]]);
                wahr(str_contains($text, '/var/www/vhosts/node.example/errors/robots.txt') && str_contains($text, 'X-Robots-Tag'), $server . ': robots drin');
                gleich(null, checkContent($text, $config), $server . ' robots Port ' . $port);
            }
        }
        $fremd = str_replace('/var/www/vhosts/node.example/errors/robots.txt', '/etc/shadow', vhostFuerTest($server, ['robots' => ['serve' => true, 'noindex' => false]]));
        wahr(is_string(checkContent($fremd, $config)), $server . ': robots.txt nur aus dem Fehlerseiten-Ordner');
    }
});
pruefe('WordPress: Härtung in beiden Vorlagen besteht die Positivliste von sernuvio-apply', static function (): void {
    if (!defined('SERNUVIO_APPLY_TEST')) {
        define('SERNUVIO_APPLY_TEST', true);
    }
    if (!function_exists('checkContent')) {
        ob_start();
        require __DIR__ . '/../deploy/sernuvio-apply';
        ob_end_clean();
    }
    $config = ['log_bases' => ['/var/www/vhosts'], 'socket_bases' => ['/run/php']];
    foreach (['nginx', 'apache'] as $server) {
        $an = vhostFuerTest($server, ['nodePort' => 0, 'wordpress' => ['harden' => true, 'xmlrpc' => true]]);
        wahr(str_contains($an, 'xmlrpc') && str_contains($an, 'wp-content/uploads'), $server . ': Regeln drin');
        gleich(null, checkContent($an, $config), $server . ' mit WordPress-Härtung');
        $aus = vhostFuerTest($server, ['nodePort' => 0]);
        wahr(!str_contains($aus, 'xmlrpc') && !str_contains($aus, 'wp-config'), $server . ': ohne Einstellung keine Regeln');
        // Eine abgewandelte Regel (uploads gesperrt, aber .php erlaubt) fällt durch
        $falsch = str_replace('(?:php[0-9]?|phtml|phar)', '(?:phtml)', $an);
        wahr(is_string(checkContent($falsch, $config)), $server . ': abgewandelte Regel abgelehnt');
    }
});
pruefe('WordPress: Zusammenfassung, Prüfpunkte und Erkennung', static function (): void {
    $info = ['installed' => true, 'settings' => ['harden' => 0, 'xmlrpc' => 0], 'scan' => [
        'core_update' => '6.6.1', 'admin_named_admin' => true, 'maintenance' => false,
        'constants' => ['WP_DEBUG' => 'true', 'DISALLOW_FILE_EDIT' => 'false'],
        'plugins' => [['name' => 'a', 'status' => 'active', 'update' => true], ['name' => 'b', 'status' => 'inactive', 'update' => false]],
        'themes' => [['name' => 't', 'status' => 'active', 'update' => true]],
    ]];
    gleich(['plugins' => 2, 'themes' => 1, 'core' => '6.6.1', 'updates' => 3, 'inactive' => 1], \Sernuvio\Core\WordPress::summary($info));
    $schluessel = array_column(\Sernuvio\Core\WordPress::checks($info), 'level', 'key');
    gleich('high', $schluessel['wp_core_outdated'] ?? null, 'Kern veraltet');
    foreach (['wp_extensions_outdated', 'wp_inactive_plugins', 'wp_file_edit', 'wp_debug', 'wp_web_rules', 'wp_admin_user', 'wp_xmlrpc'] as $k) {
        wahr(isset($schluessel[$k]), 'Prüfpunkt ' . $k);
    }
    $gut = ['installed' => true, 'settings' => ['harden' => 1, 'xmlrpc' => 1], 'scan' => [
        'core_update' => '', 'constants' => ['DISALLOW_FILE_EDIT' => 'true'], 'plugins' => [], 'themes' => []]];
    gleich([], \Sernuvio\Core\WordPress::checks($gut), 'gehärtet und aktuell');
    gleich([['key' => 'wp_not_scanned', 'level' => 'low']], \Sernuvio\Core\WordPress::checks(['installed' => true, 'scan' => []]));

    // Beheben: alles Gemeldete außer dem Konto „admin“, und eine Aktualisierung nur, wenn es eine gibt
    $w = \Sernuvio\Core\WordPress::class;
    $schritte = $w::fixable($info);
    gleich(['wp_admin_user'], array_values(array_diff(array_column($w::checks($info), 'key'), array_keys($schritte))), 'nicht behebbar');
    gleich([], $w::fixable($gut), 'nichts zu beheben');
    gleich(['wp_not_scanned' => 'scan'], $w::fixable(['installed' => true, 'scan' => []]));
    $ohne = $info;
    $ohne['scan']['core_update'] = '';
    $ohne['scan']['plugins'][0]['update'] = $ohne['scan']['themes'][0]['update'] = false;
    wahr(!in_array('update', $w::fixable($ohne), true), 'ohne neue Version keine Aktualisierung');
    gleich('', $w::fixWarning(['file-edit', 'harden', 'update']), 'keine Rückfrage ohne Verlust');
    wahr($w::fixWarning(['plugins']) !== '' && $w::fixWarning(['xmlrpc']) !== '', 'Rückfrage');
    preg_match("/'fixes' => array_values\(array_intersect\(\[(.*?)\]/", (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-sitetool'), $m);
    gleich("'" . implode("', '", $w::FIX_STEPS) . "'", $m[1] ?? '', 'Schritte im Panel = im Helfer');
    gleich([], \Sernuvio\Core\WordPress::checks(['installed' => false]));

    $dir = sys_get_temp_dir() . '/sv-wp-' . bin2hex(random_bytes(4));
    mkdir($dir . '/wp-includes', 0700, true);
    file_put_contents($dir . '/wp-includes/version.php', "<?php\n\$wp_version = '6.5.3';\n\$wp_db_version = 57155;\n");
    gleich('6.5.3', \Sernuvio\Core\WordPress::detect(['document_root' => $dir]));
    gleich(null, \Sernuvio\Core\WordPress::detect(['document_root' => $dir . '/nichts']));
    file_put_contents($dir . '/wp-includes/version.php', "<?php\n\$wp_version = '6.5'; system('x');\n");
    gleich('6.5', \Sernuvio\Core\WordPress::detect(['document_root' => $dir]), 'gelesen, nicht geladen');
    exec('rm -rf ' . escapeshellarg($dir));

    wahr(\Sernuvio\Core\WordPress::validPackage('contact-form-7') && \Sernuvio\Core\WordPress::validPackage('woocommerce'), 'Slugs');
    wahr(!\Sernuvio\Core\WordPress::validPackage('--path=/etc') && !\Sernuvio\Core\WordPress::validPackage('a/b')
        && !\Sernuvio\Core\WordPress::validPackage('A b'), 'keine Optionen, keine Pfade');
});
pruefe('Webseiten finden: Übergangenes mit Grund', static function (): void {
    $w = \Sernuvio\Core\WebsiteDiscovery::class;
    $bloecke = $w::nginx("# configuration file /etc/nginx/nginx.conf:\n" . '
        server { listen 80 default_server; root /var/www/html; server_name _; }
        server { server_name _ a.test www.a.test; set $base /var/www/a; root $base/public; }
        server { server_name b.test; listen 443 ssl; location / { root /srv/b; } location /x { root /nix; } }
        server { server_name p.test; location / { proxy_pass http://127.0.0.1:3000; } }
        server { server_name r.test; return 301 https://x.test; }
        server { server_name u.test; return 301 https://u.test; }
        server { server_name u.test; listen 443 ssl; root /srv/u; }
        server { listen 443 ssl default_server; return 444; }
        server { listen 8443 ssl; server_name _; root /opt/s/public; }');
    $gefunden = $w::websites($bloecke, '/opt/s/public', '');
    gleich(['a.test' => '/var/www/a/public', 'b.test' => '/srv/b', 'u.test' => '/srv/u'], array_map(static fn (array $s): string => $s['root'], $gefunden));
    gleich(['www.a.test'], $gefunden['a.test']['aliases']);
    gleich([['', 'unnamed'], ['p.test', 'proxy'], ['r.test', 'redirect'], ['', 'panel']],
        array_map(static fn (array $s): array => [$s['name'], $s['reason']], $w::skipped($bloecke, $gefunden, '/opt/s/public', '')));
});

pruefe('Eigene Container: Formular und Stand', static function (): void {
    $c = \Sernuvio\Core\Containers::class;
    $f = static fn (array $x = []): array => $x + ['name' => 'shop', 'image' => 'nginx:stable'] + $c::blank();
    $s = $c::spec($f(['ports' => "8090:80\r\n127.0.0.1:5433:5432\n\n53000:53/udp", 'volumes' => "/data\n# Kommentar", 'env' => "A=b=c\nB=", 'command' => 'sh -c "echo \\"a b\\"" \'x y\'', 'cpus' => '0,5']));
    gleich([['host' => 8090, 'container' => 80, 'proto' => 'tcp', 'public' => true], ['host' => 5433, 'container' => 5432, 'proto' => 'tcp', 'public' => false], ['host' => 53000, 'container' => 53, 'proto' => 'udp', 'public' => true]], $s['ports']);
    gleich([['/data'], ['A' => 'b=c', 'B' => ''], ['sh', '-c', 'echo "a b"', 'x y'], 0.5], [$s['volumes'], $s['env'], $s['command'], $s['cpus']]);
    foreach ([['name' => 'A'], ['name' => '--x'], ['image' => '--privileged'], ['ports' => '80:80'], ['ports' => '0.0.0.0:8080:80'], ['ports' => '8080'], ['volumes' => '/etc:/etc'], ['volumes' => '/../x'], ['volumes' => '/proc/x'],
        ['volumes' => '/data,readonly'], ['env' => 'geheim'], ['group' => 'A B']] as $falsch) {
        try {
            $c::spec($f($falsch));
        } catch (RuntimeException $e) {
            wahr(!str_starts_with($e->getMessage(), 'ct.'), 'Text zu ' . json_encode($falsch));
            continue;
        }
        throw new RuntimeException('angenommen: ' . json_encode($falsch));
    }
    foreach (array_keys($c::PRESETS) as $k) {
        $b = $c::blank($k);
        $c::spec($b);
        wahr(!str_contains(json_encode($b), '{password}') && $c::PRESETS[$k]['license'] !== '' && str_starts_with($c::PRESETS[$k]['url'], 'https://'), $k);
    }
    $zeile = ['id' => 5];
    $stand = static fn (array $job, bool $busy, array $container): array => ['own' => [['id' => 5, 'busy' => $busy, 'job' => $job]], 'containers' => $container];
    $an = [['own' => 5, 'state' => 'running']];
    gleich(['unknown', 'loading', 'updating', 'running', 'failed', 'missing', 'stopped'], array_map(static fn (?array $x): string => $c::state($zeile, $x)['state'], [null, $stand(['action' => 'save', 'state' => 'running'], true, []), $stand(['action' => 'update'], true, $an),
        $stand(['state' => 'done'], false, $an), $stand(['state' => 'failed', 'error' => 'x'], false, []), $stand([], false, [['own' => 6, 'state' => 'running']]), $stand([], false, [['own' => 5, 'state' => 'exited']])]));
    $z = $c::state($zeile, $stand(['state' => 'failed', 'error' => 'belegt', 'kept' => true], false, $an));
    gleich(['running', 'belegt', true], [$z['state'], $z['error'], $z['kept']], 'alte Fassung läuft, der Fehler bleibt sichtbar');
});

pruefe('Weiterleitungen mit Sprungziel treffen etwas', static function (): void {
    $vorlagen = '';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/templates', FilesystemIterator::SKIP_DOTS)) as $datei) {
        $vorlagen .= file_get_contents((string) $datei);
    }
    foreach (glob(dirname(__DIR__) . '/src/Controllers/*.php') as $datei) {
        preg_match_all("~'[^'\\s]*#([a-z][a-z0-9-]{3,}[a-z0-9])'~", (string) file_get_contents($datei), $ziele);
        foreach (array_unique($ziele[1]) as $ziel) {
            wahr(str_contains($vorlagen, 'id="' . $ziel . '"'), basename($datei) . ': #' . $ziel);
        }
    }
});

pruefe('Suche in den Einstellungen', static function (): void {
    $s = \Sernuvio\Core\SettingsSearch::class;
    $alles = $s::all();
    $urls = array_column($alles, 'url');
    gleich(count($urls), count(array_unique($urls)), 'jeder Eintrag einmal, sonst verschwinden Treffer');
    wahr(count($alles) > 80, 'auch die einzelnen Werte');
    $finde = static fn (string $q): array => array_column($s::find($alles, $q), 'url');
    foreach (['2fa' => '/account#sv-2fa', 'FAIL2BAN' => '/settings/protection', 'docker' => '/containers', 'passwort mindest' => '/settings/options?group=login#sv-o-auth-min-password-length'] as $q => $ziel) {
        wahr(in_array($ziel, $finde((string) $q), true), $q);
    }
    gleich([[], [], []], [$finde(''), $finde('   '), $finde('gibtesnicht')]);
    gleich('/settings/themes', $finde('themes')[0], 'Titel zuerst');
    gleich($finde('schlüssel'), $finde('schlussel'), 'ohne Umlaut');
    $router = (string) file_get_contents(__DIR__ . '/../config/routes.php');
    $konto = (string) file_get_contents(__DIR__ . '/../templates/account/index.php');
    foreach ($urls as $u) {
        wahr(str_contains($router, "'" . strtok(strtok($u, '?'), '#') . "'"), 'Route ' . $u);
        wahr(!str_starts_with($u, '/account#') || str_contains($konto, 'id="' . substr($u, 9) . '"'), 'Karte ' . $u);
    }
});

pruefe('Ansicht: ein Wert namens content verdrängt die Seite nicht', static function (): void {
    $alt = (new ReflectionProperty(\Sernuvio\Core\View::class, 'root'))->getValue();
    $ordner = sys_get_temp_dir() . '/sernuvio-view-' . bin2hex(random_bytes(4));
    mkdir($ordner . '/templates', 0700, true);
    file_put_contents($ordner . '/templates/seite.php', '<textarea><?= htmlspecialchars($content) ?></textarea>');
    file_put_contents($ordner . '/templates/rahmen.php', '[<?= $content ?>]');
    \Sernuvio\Core\View::configure($ordner);
    ob_start();
    try {
        \Sernuvio\Core\View::render('seite', ['content' => '<h1>x</h1>'], 'rahmen');
    } finally {
        $aus = ob_get_clean();
        \Sernuvio\Core\View::configure($alt);
        array_map(unlink(...), glob($ordner . '/templates/*.php'));
        rmdir($ordner . '/templates');
        rmdir($ordner);
    }
    gleich('[<textarea>&lt;h1&gt;x&lt;/h1&gt;</textarea>]', $aus);
});

pruefe('Webmail: Farben des Panels', static function (): void {
    if (!defined('SERNUVIO_SKIN_TEST')) {
        define('SERNUVIO_SKIN_TEST', true);
    }
    require_once __DIR__ . '/../deploy/roundcube-skin.php';
    $css = webmailCss('@charset "utf-8";a{color:#2c363a}#abcdef{background:#2c363a;box-shadow:0 0 1px rgba(55,190,255,.25)}b{background:#37BEFF;color:#37beff}', 'ENDE');
    gleich('@import url("/webmail-theme.css");a{color:var(--sv-text)}#abcdef{background:var(--sv-raised);box-shadow:0 0 1px rgba(var(--sv-brand-rgb),.25)}'
        . "b{background:var(--sv-brand);color:var(--sv-link)}\nENDE", $css);
    gleich('', \Sernuvio\Core\Themes::webmail(null));
    $theme = \Sernuvio\Core\Themes::parse((string) file_get_contents(__DIR__ . '/../resources/themes/example.json'));
    $farben = \Sernuvio\Core\Themes::webmail($theme);
    preg_match_all('/var\((--sv-[a-z-]+)/', file_get_contents(__DIR__ . '/../deploy/roundcube-skin.css') . implode('', WEBMAIL_COLORS + WEBMAIL_TEXT + WEBMAIL_AREAS), $benutzt);
    foreach (array_unique($benutzt[1]) as $name) {
        wahr(str_contains($farben, $name . ':'), 'Theme liefert ' . $name);
    }
});

pruefe('ClamAV: nur bei genug Arbeitsspeicher', static function (): void {
    $m = \Sernuvio\Core\MalwareScan::class;
    gleich([false, true, false], [$m::clamFits("MemTotal:  2000000 kB\nSwapTotal: 0 kB"), $m::clamFits("MemTotal:  2000000 kB\nSwapTotal: 1000000 kB"), $m::clamFits('')]);
    wahr(str_contains((string) file_get_contents(__DIR__ . '/../deploy/clamav.sh'), '-lt ' . $m::CLAM_MEMORY_MB . ' '), 'gleiche Grenze im Skript');
    preg_match("/const TOOLS = \[(.*?)\];/", (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-update'), $t);
    preg_match_all("/'([a-z]+)' => '([a-z-]+\.sh)'/", $t[1], $n);
    $hier = [...array_values(\Sernuvio\Core\SecurityAudit::TOOLS), 'docker'];
    sort($hier);
    gleich($hier, $n[1], 'Panel und Helfer');
    foreach ($n[2] as $skript) {
        wahr(is_file(__DIR__ . '/../deploy/' . $skript), $skript);
    }
});

pruefe('sernuvio-sitetool: Prüfungen und Schadcode-Muster', static function (): void {
    $dir = sys_get_temp_dir() . '/sv-mal-' . bin2hex(random_bytes(4));
    mkdir($dir . '/site/wp-content/uploads/2024', 0700, true);
    mkdir($dir . '/home/tmp', 0700, true);
    file_put_contents($dir . '/site/index.php', "<?php echo 'hallo';\n");
    file_put_contents($dir . '/site/shell.php', "<?php\n\n@eval(base64_decode(\$_POST['x']));\n");
    file_put_contents($dir . '/site/cmd.php', "<?php system(\$_GET['c']);\n");
    file_put_contents($dir . '/site/wp-content/uploads/2024/x.php', "<?php echo 1;\n");
    file_put_contents($dir . '/site/wp-content/uploads/2024/logo.png', "\x89PNG<?php echo 1; ?>");
    file_put_contents($dir . '/site/sauber.js', 'var a = "eval(base64_decode(";');
    $skript = $dir . '/t.php';
    file_put_contents($skript, '<?php define("SERNUVIO_SITETOOL_TEST", true); require ' . var_export(realpath(__DIR__ . '/../deploy/sernuvio-sitetool'), true) . ';'
        . '$l = new Lauf(PHP_BINARY, null, "128M", ' . var_export($dir . '/site', true) . ', ' . var_export($dir . '/home', true) . ', "example.com", false, null, null);'
        . 'ob_start(); $r = malwareScan($l); ob_end_clean();'
        . 'echo json_encode(["r" => $r, "slug" => [slug("akismet"), slug("-x"), slug("a/b"), slug(5)], "host" => [hostname("a.example.de"), hostname("x"), hostname("a..b")]]);');
    $aus = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($skript)), true);
    exec('rm -rf ' . escapeshellarg($dir));
    wahr(is_array($aus), 'Helfer lässt sich im Testmodus laden');
    $funde = [];
    foreach ((array) ($aus['r']['findings'] ?? []) as $f) {
        $funde[$f['path']][] = $f['rule'];
    }
    gleich(['eval_obfuscated'], $funde['shell.php'] ?? null, 'verschleiertes eval');
    gleich(['request_exec'], $funde['cmd.php'] ?? null, 'system($_GET)');
    gleich(['php_in_uploads'], $funde['wp-content/uploads/2024/x.php'] ?? null, 'PHP in uploads');
    gleich(['php_in_image'], $funde['wp-content/uploads/2024/logo.png'] ?? null, 'PHP im Bild');
    wahr(!isset($funde['index.php']) && !isset($funde['sauber.js']), 'Sauberes bleibt sauber');
    $zeilen = array_column(array_filter((array) ($aus['r']['findings'] ?? []), static fn (array $f): bool => $f['path'] === 'shell.php'), 'line');
    gleich([3], array_values($zeilen), 'Zeilennummer des Fundes');
    gleich([true, false, false, false], $aus['slug'] ?? null, 'Slugs im Helfer');
    gleich([true, false, false], $aus['host'] ?? null, 'Domains im Helfer');
});
pruefe('Vorlagen: jeder feste Link führt auf eine Seite', static function (): void {
    preg_match_all("/->get\('([^']+)'/", (string) file_get_contents(__DIR__ . '/../config/routes.php'), $m);
    $muster = array_map(static fn (string $r): string => '#^' . preg_replace('/\\\\\{[a-z_]+\\\\\}/', '[^/]+', preg_quote($r, '#')) . '$#D', $m[1]);
    $fehlt = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../templates', FilesystemIterator::SKIP_DOTS)) as $datei) {
        preg_match_all('#href="(/(?:[^"<]|<\?=.*?\?>)*)"#', (string) file_get_contents((string) $datei), $links);
        foreach ($links[1] as $link) {
            $pfad = (string) preg_replace('/[?\#].*$/', '', (string) preg_replace(['#(?<=[a-z])<\?=.*?\?>$#', '/<\?=.*?\?>/'], ['', '1'], $link));
            if (str_starts_with($pfad, '/assets/') || $pfad === '/webmail/' || array_filter($muster, static fn (string $r): bool => preg_match($r, $pfad) === 1) !== []) {
                continue;
            }
            $fehlt[] = basename((string) $datei) . ': ' . $link;
        }
    }
    gleich([], $fehlt, 'Links ohne Seite');
});
pruefe('sernuvio-sitetool: gemeldete Punkte beheben', static function (): void {
    $dir = sys_get_temp_dir() . '/sv-fix-' . bin2hex(random_bytes(4));
    mkdir($dir);
    // Nachgebautes WP-CLI: schreibt jeden Aufruf mit; „alt“ ist inaktiv, „neu“ inzwischen wieder aktiv
    file_put_contents($dir . '/wp', '<?php $a = implode(" ", array_slice($argv, 5)); file_put_contents(__DIR__ . "/aufrufe", $a . "\n", FILE_APPEND);
        if (str_starts_with($a, "core is-installed")) { exit(is_file(__DIR__ . "/netzwerk") ? 0 : 1); }
        if (str_starts_with($a, "plugin list")) { echo "alt\nfremd\n"; }');
    file_put_contents($dir . '/lauf.php', '<?php define("SERNUVIO_SITETOOL_TEST", true); require '
        . var_export(realpath(__DIR__ . '/../deploy/sernuvio-sitetool'), true) . ';
        $l = new Lauf(PHP_BINARY, __DIR__ . "/wp", "128M", __DIR__, __DIR__, "a.example", false, null, null);
        exit(fix($l, ["fixes" => explode(",", $argv[1]), "packages" => ["alt", "neu"]]));');
    $lauf = static function (string $schritte) use ($dir): array {
        @unlink($dir . '/aufrufe');
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/lauf.php') . ' ' . $schritte . ' 2>&1', $aus, $code);

        return [$code, (string) @file_get_contents($dir . '/aufrufe')];
    };
    // Wie nach der Installation ohne eigenes Konto: nur lesbar. Der hängende Wartungsmodus ist älter als zehn Minuten.
    file_put_contents($dir . '/wp-config.php', '<?php // Inhalt');
    chmod($dir . '/wp-config.php', 0440);
    file_put_contents($dir . '/.maintenance', '<?php $upgrading = 1;');
    [$code, $aufrufe] = $lauf('file-edit,debug,maintenance,plugins');
    gleich(0, $code, 'Rückgabe: ' . $aufrufe);
    clearstatcache();
    wahr(!is_file($dir . '/.maintenance'), 'Wartungsmodus beendet');
    gleich('660', decoct(fileperms($dir . '/wp-config.php') & 0777), 'wp-config.php beschreibbar, nicht für alle');
    gleich('<?php // Inhalt', file_get_contents($dir . '/wp-config.php'), 'Inhalt unverändert');
    gleich([], glob($dir . '/.wp-config-*'), 'keine Reste');
    foreach (['config set DISALLOW_FILE_EDIT true', 'config set WP_DEBUG false', 'config set WP_DEBUG_DISPLAY false'] as $t) {
        wahr(str_contains($aufrufe, $t), $t);
    }
    wahr(str_contains($aufrufe, "plugin delete -- alt\n"), 'nur gemeldete und noch immer inaktive Plugins: ' . $aufrufe);
    [, $aufrufe] = $lauf('file-edit');
    wahr(!str_contains($aufrufe, 'plugin') && !str_contains($aufrufe, 'WP_DEBUG'), 'nur der gewählte Schritt');
    touch($dir . '/netzwerk');
    [, $aufrufe] = $lauf('plugins');
    wahr(!str_contains($aufrufe, 'plugin delete'), 'im Netzwerk wird nichts gelöscht');
    foreach (['wp', 'lauf.php', 'aufrufe', 'netzwerk', 'wp-config.php'] as $d) {
        unlink($dir . '/' . $d);
    }
    rmdir($dir);
});
pruefe('sernuvio-sitetool: Quarantäne verschieben und zurücklegen', static function (): void {
    $dir = sys_get_temp_dir() . '/sv-q-' . bin2hex(random_bytes(4));
    mkdir($dir . '/site/wp-content/uploads', 0700, true);
    mkdir($dir . '/home', 0700, true);
    mkdir($dir . '/aussen', 0700, true);
    file_put_contents($dir . '/site/wp-content/uploads/x.php', '<?php');
    file_put_contents($dir . '/aussen/geheim.txt', 'x');
    symlink($dir . '/aussen/geheim.txt', $dir . '/site/link.txt');
    $skript = $dir . '/t.php';
    file_put_contents($skript, '<?php define("SERNUVIO_SITETOOL_TEST", true); require ' . var_export(realpath(__DIR__ . '/../deploy/sernuvio-sitetool'), true) . ';'
        . '$l = new Lauf(PHP_BINARY, null, "128M", ' . var_export(realpath($dir) . '/site', true) . ', ' . var_export(realpath($dir) . '/home', true) . ', "example.com", false, null, null);'
        . 'ob_start(); $a = quarantine($l, ["wp-content/uploads/x.php", "link.txt"]); $liste = quarantineList($l);'
        . '$weg = !is_file($l->site . "/wp-content/uploads/x.php"); $b = restoreQuarantine($l, $liste[0]["entry"] ?? ""); $c = restoreQuarantine($l, "../../etc");'
        . 'ob_end_clean(); echo json_encode(["a" => $a, "n" => count($liste), "pfad" => $liste[0]["path"] ?? "", "weg" => $weg, "b" => $b, "c" => $c,'
        . '"zurueck" => is_file($l->site . "/wp-content/uploads/x.php"), "aussen" => is_file(' . var_export($dir . '/aussen/geheim.txt', true) . '),'
        . '"rel" => [relativePath("a/b.php"), relativePath("../x"), relativePath("/etc/passwd"), relativePath("a/../../b"), relativePath("a\\\\b")]]);');
    $aus = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($skript)), true);
    exec('rm -rf ' . escapeshellarg($dir));
    gleich(1, $aus['a'] ?? null, 'Symlink übersprungen, daher Teilerfolg');
    gleich(1, $aus['n'] ?? null, 'ein Eintrag in der Quarantäne');
    gleich('wp-content/uploads/x.php', $aus['pfad'] ?? null);
    wahr(($aus['weg'] ?? false) === true && ($aus['zurueck'] ?? false) === true, 'verschoben und zurückgelegt');
    gleich(0, $aus['b'] ?? null, 'Zurücklegen');
    gleich(2, $aus['c'] ?? null, 'fremder Eintrag abgelehnt');
    wahr(($aus['aussen'] ?? false) === true, 'Ziel des Symlinks bleibt, wo es ist');
    gleich([true, false, false, false, false], $aus['rel'] ?? null, 'relative Pfade');
    wahr(\Sernuvio\Core\MalwareScan::validFile('a/b.php') && !\Sernuvio\Core\MalwareScan::validFile('../a')
        && !\Sernuvio\Core\MalwareScan::validFile('/a'), 'validFile im Panel');
});
pruefe('Übersicht einer Webseite: Zahlen und Grafiken', static function (): void {
    if (!function_exists('e')) {
        eval('function e(mixed $w): string { return htmlspecialchars((string) $w, ENT_QUOTES); }');
    }
    $o = \Sernuvio\Core\WebsiteOverview::class;
    $tage = array_map(static fn (int $i): array => ['day' => 'x', 'requests' => $i < 7 ? 10 : ($i < 14 ? 20 : 5), 'bytes' => 1, 'errors' => $i === 14 ? 1 : 0], range(0, 14));
    $s = $o::traffic($tage);
    gleich([215, 1, 0.5, 100, 5], [$s['requests'], $s['errors'], $s['error_rate'], $s['trend'], $s['today']], 'heute zählt nicht im Vergleich');
    gleich([0, null, null], [$o::traffic([])['requests'], $o::traffic([])['error_rate'], $o::traffic([])['trend']], 'ohne Daten');
    $jetzt = gmmktime(12, 30, 0, 12, 26, 2026);
    $u = $o::uptimeFrom([['hour' => '2026-12-26 12', 'checks' => 4, 'ok' => 3, 'ms_sum' => 300], ['hour' => '2026-12-25 01', 'checks' => 2, 'ok' => 0, 'ms_sum' => 0]], $jetzt);
    gleich([30, 75.0, 0.0, null], [count($u['days']), $u['days'][29]['percent'], $u['days'][28]['percent'], $u['days'][27]['percent']], 'ungeprüft ist nicht 0 %');
    gleich(100.0, $u['ms'][23]);
    $b = $o::backupDays([['created_at' => date('Y-m-d 03:00:00', $jetzt), 'size_bytes' => 5], ['created_at' => date('Y-m-d 01:00:00', $jetzt), 'size_bytes' => 9]], $jetzt);
    gleich([14, 9, 0], [count($b), $b[13]['bytes'], $b[12]['bytes']]);
    gleich([3, 2], array_column($o::recent([['time' => 2], ['time' => 0], ['time' => 3], ['time' => 1]], 2), 'time'), 'neueste zuerst, ohne Zeit nie');
    $ring = \Sernuvio\Core\Chart::ring([['value' => 25, 'color' => 'red', 'title' => '<b>']], '1', 100.0);
    wahr(str_contains($ring, 'stroke-dasharray="25.00 100"') && !str_contains($ring, '<b>'), 'Ring gegen eine Grenze, escaped');
    wahr(!str_contains(\Sernuvio\Core\Chart::columns([['value' => 0.0, 'title' => 'a']]), 'NAN'), 'nur Nullen');
});
pruefe('PHP: Vorbild für Erweiterungen und Lücken', static function (): void {
    $p = \Sernuvio\Core\PhpManager::class;
    $da = ['8.4' => ['mysqli', 'opcache', 'pdo_sqlite', 'xml'], '8.5' => ['xml'], '8.6' => ['xml']];
    gleich('8.4', $p::reference('8.6', $da), 'nicht die neueste, sondern die vollständigste');
    gleich('', $p::reference('8.4', $da));
    gleich(['8.5' => '8.4', '8.6' => '8.4'], array_map(strval(...), $p::incomplete($da)));
    gleich([], $p::incomplete(['8.4' => ['opcache', 'xml'], '8.5' => ['xml']]), 'opcache steckt ab 8.5 im Kern');
});
pruefe('Unterdomains: Zuordnung, Reihenfolge, Namen', static function (): void {
    gleich('example.de', \Sernuvio\Core\Subdomains::closestParent('shop.example.de', ['example.de', 'other.de']));
    gleich('shop.example.de', \Sernuvio\Core\Subdomains::closestParent('a.shop.example.de', ['example.de', 'shop.example.de']));
    gleich(null, \Sernuvio\Core\Subdomains::closestParent('myexample.de', ['example.de']), 'kein Suffix ohne Punkt');
    gleich(null, \Sernuvio\Core\Subdomains::closestParent('example.de', ['example.de']));
    wahr(\Sernuvio\Core\Subdomains::validLabel('shop') && \Sernuvio\Core\Subdomains::validLabel('eu.shop'), 'Labels');
    wahr(!\Sernuvio\Core\Subdomains::validLabel('www') && !\Sernuvio\Core\Subdomains::validLabel('-x')
        && !\Sernuvio\Core\Subdomains::validLabel('a..b') && !\Sernuvio\Core\Subdomains::validLabel(''), 'ungültige Labels');
    $liste = [
        ['domain' => 'zeta.de', 'owner_id' => 1], ['domain' => 'shop.alpha.de', 'owner_id' => 1],
        ['domain' => 'alpha.de', 'owner_id' => 1], ['domain' => 'blog.alpha.de', 'owner_id' => 2],
        ['domain' => 'a.shop.alpha.de', 'owner_id' => 1],
    ];
    gleich(['zeta.de', 'alpha.de', 'shop.alpha.de', 'a.shop.alpha.de', 'blog.alpha.de'],
        array_column(\Sernuvio\Core\Subdomains::order($liste), 'domain'), 'Kinder hinter die Eltern, fremder Besitzer bleibt oben');
    gleich('', \Sernuvio\Core\Subdomains::order($liste)[4]['parent_domain'], 'anderer Besitzer: keine Zuordnung');
});
pruefe('PleskImport: Unterdomains stehen unter ihrer Hauptdomain', static function (): void {
    $domains = "1\tzeta.de\t0\t/var/www/vhosts/zeta.de/httpdocs\tplesk-php83-fpm\n"
        . "2\tshop.alpha.de\t0\t/var/www/vhosts/alpha.de/shop\tplesk-php83-fpm\n"
        . "3\talpha.de\t0\t/var/www/vhosts/alpha.de/httpdocs\tplesk-php83-fpm\n";
    $sites = \Sernuvio\Core\PleskImport::parseSites($domains, '', '', '');
    gleich(['zeta.de', 'alpha.de', 'shop.alpha.de'], array_column($sites, 'domain'));
    gleich(['', '', 'alpha.de'], array_column($sites, 'parent'));
});
pruefe('Sicherheitsprüfung: Ampel', static function (): void {
    gleich('green', \Sernuvio\Core\SecurityAudit::light([]));
    gleich('yellow', \Sernuvio\Core\SecurityAudit::light([['level' => 'low'], ['level' => 'medium']]));
    gleich('red', \Sernuvio\Core\SecurityAudit::light([['level' => 'medium'], ['level' => 'high']]));
});
pruefe('WordPress und Schadcode-Suche: Einrichtung vollständig', static function (): void {
    $sudo = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio.sudoers');
    $install = (string) file_get_contents(__DIR__ . '/../install.sh');
    $pfade = (string) file_get_contents(__DIR__ . '/../deploy/release-paths.sh');
    $worker = (string) file_get_contents(__DIR__ . '/../bin/package-worker.php');
    wahr(str_contains($sudo, '/usr/local/sbin/sernuvio-sitetool ""') && str_contains($sudo, 'env_keep += "SERNUVIO_SITETOOL"'), 'sudoers');
    wahr(str_contains($install, 'sernuvio-sitetool') && str_contains($install, '/etc/sernuvio/sitetool.ini') && str_contains((string) file_get_contents(__DIR__ . '/../deploy/wp-cli.sh'), 'sha512sum'), 'install.sh');
    wahr(str_contains($pfade, 'deploy/sernuvio-sitetool'), 'Release');
    wahr(str_contains($worker, "'wordpress' => WordPress::class") && str_contains($worker, "'malware' => MalwareScan::class"), 'Arbeiter');
    wahr(is_file(__DIR__ . '/../database/migrations/056_wordpress.sql') && is_file(__DIR__ . '/../deploy/sitetool.ini.example'), 'Migration und ini');
    gleich(\Sernuvio\Core\WordPress::actions(), array_values(array_diff(
        (function (): array { preg_match("/const ACTIONS = \[(.*?)\];/s", (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-sitetool'), $m);
            preg_match_all("/'([a-z-]+)'/", $m[1], $n); return $n[1]; })(), [...\Sernuvio\Core\MalwareScan::actions(), 'cron-script', 'files-access'])), 'Vorgänge im Panel = im Helfer');
    wahr(is_file(__DIR__ . '/../database/migrations/057_malware_schedule.sql'), 'Migration Zeitplan');
});
pruefe('Seitenvorschau: Hostname stabil, eindeutig, gültig', static function (): void {
    $a = \Sernuvio\Core\SitePreview::hostFor(7, 'shop.example.com', 'preview.test', 'geheim');
    gleich($a, \Sernuvio\Core\SitePreview::hostFor(7, 'shop.example.com', 'preview.test', 'geheim'), 'stabil');
    wahr($a !== \Sernuvio\Core\SitePreview::hostFor(8, 'shop.example.com', 'preview.test', 'geheim'), 'je Webseite anders');
    wahr($a !== \Sernuvio\Core\SitePreview::hostFor(7, 'shop.example.com', 'preview.test', 'anders'), 'je Schlüssel anders');
    wahr(preg_match('/^shop-example-com-[a-f0-9]{8}\.preview\.test$/', $a) === 1, 'Form: ' . $a);
    $lang = \Sernuvio\Core\SitePreview::hostFor(1, str_repeat('a', 60) . '.example', 'preview.test', 'x');
    wahr(strlen(explode('.', $lang)[0]) <= 49 && \Sernuvio\Core\Hosting::isValidHostname($lang), 'lange Domain bleibt gültig');
    wahr(\Sernuvio\Core\SitePreview::validPath('/etc/ssl/a/fullchain.pem') && !\Sernuvio\Core\SitePreview::validPath('/etc/../root/x')
        && !\Sernuvio\Core\SitePreview::validPath('/tmp/x.pem'), 'Zertifikatspfade');
});
pruefe('Seitenvorschau und Seiten-Cache bestehen die Positivliste in beiden Vorlagen', static function (): void {
    if (!defined('SERNUVIO_APPLY_TEST')) {
        define('SERNUVIO_APPLY_TEST', true);
    }
    if (!function_exists('checkContent')) {
        ob_start();
        require __DIR__ . '/../deploy/sernuvio-apply';
        ob_end_clean();
    }
    $config = ['log_bases' => ['/var/www/vhosts'], 'socket_bases' => ['/run/php']];
    $vorschau = ['host' => 'node-example-0a1b2c3d.preview.test', 'domain' => 'node.example', 'https' => true,
        'cert' => '/etc/ssl/svtest/fullchain.pem', 'key' => '/etc/ssl/svtest/privkey.pem', 'target' => 'https'];
    $cache = ['enabled' => true, 'minutes' => 15, 'gen' => 3];
    foreach (['nginx', 'apache'] as $server) {
        foreach ([['preview' => $vorschau], ['preview' => ['https' => false, 'cert' => '', 'key' => '', 'target' => 'http'] + $vorschau, 'ssl' => false]] as $werte) {
            $text = vhostFuerTest($server, $werte + ['nodePort' => 0, 'protections' => []]);
            wahr(str_contains($text, 'node-example-0a1b2c3d.preview.test'), $server . ': Vorschau drin');
            gleich(null, checkContent($text, $config), $server . ' Vorschau ' . json_encode($werte['preview']['target']));
        }
    }
    $mitCache = vhostFuerTest('nginx', ['cache' => $cache, 'nodePort' => 0, 'protections' => []]);
    wahr(str_contains($mitCache, 'fastcgi_cache sernuvio;') && str_contains($mitCache, ':3";'), 'nginx: Cache mit Generation');
    gleich(null, checkContent($mitCache, $config), 'nginx: Cache besteht die Positivliste');
    $geschuetzt = vhostFuerTest('nginx', ['cache' => $cache, 'nodePort' => 0]);
    wahr(!str_contains($geschuetzt, 'fastcgi_cache sernuvio;'), 'nginx: kein Cache bei geschützter ganzer Seite');
});
pruefe('Plesk: DNS-Zone mit neuen Adressen, Kunde und Paket', static function (): void {
    $d = \Sernuvio\Core\PleskDetails::class;
    $zonen = $d::parseDns(implode("\n", [
        "5\tA\texample.com.\t203.0.113.10\t", "5\tA\twww.example.com.\t203.0.113.10\t", "5\tA\textern.example.com.\t198.51.100.7\t",
        "5\tCNAME\tftp.example.com.\texample.com.\t", "5\tMX\texample.com.\tmail.example.com.\t10",
        "5\tTXT\texample.com.\tv=spf1 +a +mx ip4:203.0.113.10 ~all\t", "5\tTXT\tdefault._domainkey.example.com.\tv=DKIM1; p=abc\t",
        "5\tNS\texample.com.\tns1.example.com.\t", "5\tPTR\t10.113.0.203.in-addr.arpa.\texample.com.\t",
        "5\tAAAA\texample.com.\t2001:db8::10\t", "5\tSRV\t_sip._tcp.example.com.\tsip.example.com.\t0 5 5060",
        "5\tA\tfremd.org.\t1.2.3.4\t", "5\tCNAME\tmail.example.com.\texample.com.\t", "5\tA\tmail.example.com.\t203.0.113.10\t",
    ]));
    $ips = $d::parseIps("203.0.113.10\n2001:db8::10\nkaputt\n");
    gleich(['203.0.113.10', '2001:db8::10'], $ips, 'alte IPs');
    $r = $d::rrsets('example.com.', $zonen[5], $ips, '192.0.2.1', '');
    $nach = [];
    foreach ($r['rrsets'] as $rr) {
        $nach[$rr['name'] . ' ' . $rr['type']] = array_column($rr['records'], 'content');
    }
    gleich(['192.0.2.1'], $nach['example.com. A'], 'A umgeschrieben');
    gleich(['192.0.2.1'], $nach['www.example.com. A'], 'www umgeschrieben');
    gleich(['198.51.100.7'], $nach['extern.example.com. A'], 'fremde Adresse bleibt');
    gleich(['10 mail.example.com.'], $nach['example.com. MX'], 'MX mit Vorrang');
    gleich(['"v=spf1 +a +mx ip4:192.0.2.1 ~all"'], $nach['example.com. TXT'], 'SPF umgeschrieben');
    gleich(['0 5 5060 sip.example.com.'], $nach['_sip._tcp.example.com. SRV'], 'SRV');
    wahr(!isset($nach['example.com. NS']) && !isset($nach['example.com. AAAA']) && !isset($nach['default._domainkey.example.com. TXT']),
        'NS, AAAA ohne neue IPv6 und alter DKIM-Schlüssel draußen');
    wahr(!isset($nach['mail.example.com. CNAME']) && isset($nach['mail.example.com. A']), 'CNAME neben A ausgelassen');
    gleich(4, $r['replaced'], 'Zahl der Umschreibungen');
    wahr(count(array_filter($r['skipped'], static fn ($z) => str_contains($z, 'fremd.org'))) === 1, 'fremde Zone ausgelassen');

    $kunden = $d::parseCustomers("5\tmax\tMax Muster\tMax@Example.com\tclient\n6\tadmin\t\tadmin@example.com\tadmin\n7\tx\t\tkaputt\tclient\n");
    gleich(['login' => 'max', 'name' => 'Max Muster', 'email' => 'max@example.com'], $kunden[5], 'Kunde');
    wahr(!isset($kunden[6]) && !isset($kunden[7]), 'Administrator und ungültige Adresse ausgelassen');
    $pakete = $d::parsePlans("5\t2\tStandard\n", "2\tdisk_space\t10737418240\n2\tmax_db\t-1\n2\tmax_box\t20\n2\tunbekannt\t5\n");
    gleich(['name' => 'Standard', 'limits' => ['max_disk_mb' => 10240, 'max_databases' => 0, 'max_mailboxes' => 20]], $pakete[5], 'Paket');

    $sites = \Sernuvio\Core\PleskImport::parseSites("5\texample.com\t0\t/var/www/vhosts/example.com/httpdocs\t\n"
        . "9\tshop.example.com\t0\t/var/www/vhosts/example.com/shop\t\n", '', '', '');
    $sites = \Sernuvio\Core\PleskImport::mergeDetails($sites, ['records' => $zonen, 'ips' => $ips], $kunden, $pakete);
    $nachDomain = array_column($sites, null, 'domain');
    wahr(is_array($nachDomain['example.com']['dns']) && $nachDomain['shop.example.com']['dns'] === null, 'Zone nur bei der Hauptdomain');
    gleich('max@example.com', $nachDomain['shop.example.com']['customer']['email'] ?? '', 'Unterdomain erbt den Kunden');
    gleich('Standard', $nachDomain['shop.example.com']['plan']['name'] ?? '', 'Unterdomain erbt das Paket');
    wahr(in_array('dns', \Sernuvio\Core\PleskImport::PARTS, true), 'DNS als Teil wählbar');
});
pruefe('Schwachstellen-Feed: Stückweise lesen, eindampfen, Versionen abgleichen', static function (): void {
    $v = \Sernuvio\Core\VulnDb::class;
    $satz = static fn (string $id, string $typ, string $slug, array $bereiche, array $behoben, ?float $punkte, string $titel = 'Lücke'): array => [
        'id' => $id, 'title' => $titel, 'cvss' => ['score' => $punkte],
        'software' => [['type' => $typ, 'slug' => $slug, 'affected_versions' => $bereiche, 'patched' => $behoben !== [], 'patched_versions' => $behoben]]];
    $feed = ['a1' => $satz('a1', 'plugin', 'kontakt', ['* - 5.8' => ['from_version' => '*', 'from_inclusive' => true, 'to_version' => '5.8', 'to_inclusive' => false]], ['5.8'], 8.1, 'XSS mit "{Klammern}" und \\ Schrägstrich')];
    // Füllsätze, damit der Feed über mehrere gelesene Stücke geht
    for ($i = 0; $i < 4000; $i++) {
        $feed['f' . $i] = $satz('f' . $i, 'plugin', 'fremd-' . $i, ['1' => ['from_version' => '1.0', 'from_inclusive' => true, 'to_version' => '2.0', 'to_inclusive' => true]], [], 5.0, str_repeat('x}{"', 120));
    }
    $feed['t1'] = $satz('t1', 'theme', 'thema', ['1.0 - 1.2' => ['from_version' => '1.0', 'from_inclusive' => true, 'to_version' => '1.2', 'to_inclusive' => true]], [], null);
    $feed['c1'] = $satz('c1', 'core', 'wordpress', ['6.0 - 6.4.1' => ['from_version' => '6.0', 'from_inclusive' => true, 'to_version' => '6.4.1', 'to_inclusive' => true]], ['6.4.2'], 6.5);
    $datei = tempnam(sys_get_temp_dir(), 'svfeed');
    foreach ([json_encode($feed), json_encode(array_values($feed), JSON_PRETTY_PRINT)] as $inhalt) {
        file_put_contents($datei, $inhalt);
        wahr(filesize($datei) > 2 * 1048576, 'Feed größer als zwei Stücke');
        $erg = $v::buildIndex($datei, ['plugin:kontakt' => true, 'theme:thema' => true, 'core:wordpress' => true]);
        gleich(4003, $erg['records'], 'alle Sätze gelesen');
        gleich(3, $erg['entries'], 'nur Installiertes behalten');
        gleich('XSS mit "{Klammern}" und \\ Schrägstrich', $erg['index']['plugin:kontakt'][0]['title'], 'Text mit Klammern und Escapes heil');
    }
    unlink($datei);
    $index = $erg['index'];
    $info = ['installed' => true, 'version' => '6.4.1', 'scan' => [
        'plugins' => [['name' => 'kontakt', 'title' => 'Kontakt', 'version' => '5.7.9'], ['name' => 'sicher', 'version' => '1.0']],
        'themes' => [['name' => 'thema', 'version' => '1.3']]]];
    $funde = $v::findings($info, $index);
    gleich(['kontakt', 'wordpress'], array_column($funde, 'slug'), 'Plugin und Kern betroffen, schwerster zuerst');
    gleich('5.8', $funde[0]['patched'], 'behoben in');
    $info['scan']['plugins'][0]['version'] = '5.8';
    $info['version'] = '6.4.2';
    gleich([], $v::findings($info, $index), 'nach Aktualisierung nichts mehr');
    wahr($v::affected('1.0', [['1.0', true, '1.2', true]]) && !$v::affected('1.0', [['1.0', false, '1.2', true]])
        && $v::affected('9.9', [['*', true, '*', true]]) && !$v::affected('', [['*', true, '*', true]]), 'Grenzen');
    wahr($v::validKey(str_repeat('a', 40)) && !$v::validKey('kurz') && !$v::validKey(str_repeat('a', 30) . ' x'), 'Schlüsselform');
});
pruefe('Schadcode-Suche: Fehlalarme bleiben still, bis sich die Datei ändert', static function (): void {
    $funde = [['path' => 'a.php', 'rule' => 'eval_obfuscated', 'hash' => str_repeat('a', 40)],
        ['path' => 'a.php', 'rule' => 'php_in_uploads', 'hash' => str_repeat('a', 40)],
        ['path' => 'b.php', 'rule' => 'eval_obfuscated', 'hash' => str_repeat('b', 40)],
        ['path' => 'wp-includes/load.php', 'rule' => 'wp_checksum', 'hash' => '']];
    $stumm = [['path' => 'a.php', 'hash' => str_repeat('a', 40), 'rule' => ''],
        ['path' => 'wp-includes/load.php', 'hash' => '', 'rule' => 'wp_checksum'],
        ['path' => 'b.php', 'hash' => str_repeat('c', 40), 'rule' => '']];
    gleich(['b.php'], array_column(\Sernuvio\Core\MalwareScan::withoutIgnored($funde, $stumm), 'path'),
        'gleiche Prüfsumme still, geänderte Datei (b.php) wieder gemeldet');
    gleich($funde, \Sernuvio\Core\MalwareScan::withoutIgnored($funde, []), 'ohne Liste alles');
    wahr(in_array('malware-purge', \Sernuvio\Core\MalwareScan::actions(), true), 'Endgültig löschen als Vorgang');
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-sitetool');
    wahr(str_contains($helfer, 'function purgeQuarantine') && str_contains($helfer, "sha1_file(\$datei)"), 'Helfer: löschen und Prüfsumme');
    wahr(is_file(__DIR__ . '/../database/migrations/059_malware_ignore.sql'), 'Migration');
});
pruefe('Laravel und Docker: Helfer, Listen und Einrichtung passen zusammen', static function (): void {
    $pa = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-phpapp');
    preg_match('/const ARTISAN = \[(.*?)\n\];/s', $pa, $m);
    preg_match_all("/'([a-z:]+)' =>/", $m[1] ?? '', $n);
    gleich(\Sernuvio\Core\PhpApp::ARTISAN, $n[1], 'artisan-Befehle im Panel = im Helfer');
    wahr(\Sernuvio\Core\PhpApp::validQueues('default,mail') && !\Sernuvio\Core\PhpApp::validQueues('a;b') && \Sernuvio\Core\PhpApp::validQueues(''), 'Warteschlangen');
    wahr(\Sernuvio\Core\PhpApp::validWebDir('public') && !\Sernuvio\Core\PhpApp::validWebDir('../x') && !\Sernuvio\Core\PhpApp::validWebDir('web'), 'Webstamm');
    $do = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-docker');
    foreach (["'--cap-drop', 'ALL'", "'--security-opt', 'no-new-privileges'", "'--read-only'", "'127.0.0.1:' . \$port", 'enable_icc=false', "'--user', (int) \$account['uid']",
        "'/.docker-data'", "in_array(\$image, allowedImages(\$settings), true)"] as $stelle) {
        wahr(str_contains($do, $stelle), 'Docker-Helfer: ' . $stelle);
    }
    wahr(!str_contains($do, "chown(\$daten, (int) \$account['uid']) || !chgrp"), 'folgt keiner Verknüpfung der Webseite');
    // Der Helfer entscheidet, das Panel zeigt an: Beide müssen dieselben Apps kennen
    preg_match('/^const CATALOG = (\[.*?^\]);/ms', $do, $m);
    $helfer = eval('return ' . $m[1] . ';');
    $katalog = \Sernuvio\Core\DockerCatalog::APPS;
    gleich(array_map(static fn (array $a): string => $a['image'], $helfer), array_map(static fn (array $a): string => $a['image'], $katalog), 'Katalog');
    foreach ($katalog as $kennung => $app) {
        wahr(\Sernuvio\Core\DockerApps::validImage($app['image']) && str_starts_with($helfer[$kennung]['data'], '/') && $app['memory'] <= 1024 && $app['port'] >= 1024, $kennung);
        foreach (['', '_after'] as $teil) {
            wahr(t('docker.app_' . $kennung . $teil) !== 'docker.app_' . $kennung . $teil, 'Text ' . $kennung . $teil);
        }
        gleich($kennung, \Sernuvio\Core\DockerCatalog::keyOf($app['image']));
        $env = \Sernuvio\Core\DockerCatalog::env($kennung, ['domain' => 'app.example.de', 'ssl_enabled' => 1]);
        gleich($env, \Sernuvio\Core\NodeApps::parseEnv(\Sernuvio\Core\NodeApps::envText($env)), 'Umgebung ' . $kennung);
    }
    gleich('https://app.example.de', $env = \Sernuvio\Core\DockerCatalog::env('vaultwarden', ['domain' => 'app.example.de', 'ssl_enabled' => 1])['DOMAIN']);
    $d = \Sernuvio\Core\DockerApps::class;
    // Bestand für die API: eigene Container, fremde nur für Administratoren, noch nicht geladene
    gleich([47395635, 1500, 0, null], [$d::bytes('45.2MiB'), $d::bytes('1.5kB'), $d::bytes('0B'), $d::bytes('--')]);
    $roh = [['name' => 'sernuvio-svs_a', 'image' => 'neosmemo/memos:stable', 'state' => 'running', 'cpu' => '1.5%', 'memory' => '10MiB / 256MiB', 'website' => 3],
        ['name' => 'fremd', 'image' => 'x', 'state' => 'exited', 'cpu' => '', 'memory' => '', 'website' => 0]];
    $zeilen = [3 => ['image' => 'neosmemo/memos:stable', 'enabled' => 1, 'memory' => 256], 4 => ['image' => 'eigen/bild', 'enabled' => 1, 'memory' => 64], 9 => ['image' => 'geheim', 'enabled' => 1, 'memory' => 64]];
    $meine = [3 => ['id' => 3, 'domain' => 'a.test'], 4 => ['id' => 4, 'domain' => 'b.test'], 5 => ['id' => 5, 'domain' => 'c.test']];
    $bestand = $d::inventory($roh, $zeilen, $meine, false);
    gleich(['website-3', 'website-4'], array_column($bestand, 'id'), 'Kunde sieht nur eigene');
    gleich(['Memos', 'running', 1.5, 10485760, 268435456], [$bestand[0]['name'], $bestand[0]['state'], $bestand[0]['cpu_percent'], $bestand[0]['memory_used'], $bestand[0]['memory_limit']]);
    gleich(['eigen/bild', 'loading', null], [$bestand[1]['name'], $bestand[1]['state'], $bestand[1]['cpu_percent']]);
    gleich(['website-3', 'fremd', 'website-4'], array_column($d::inventory($roh, $zeilen, $meine, true), 'id'));
    gleich([], $d::allowed(['images' => '']), 'ohne Eintrag nichts');
    gleich(count($katalog) + 1, count($d::allowed(['apps' => '*', 'images' => 'nginx:alpine, --privileged'])));
    gleich(['n8nio/n8n:stable'], $d::allowed(['apps' => 'n8n, gibt-es-nicht']));
    gleich(['new', 'loading', 'running', 'updating', 'failed', 'stopped', 'running'], [$d::state(false, null), $d::state(true, ['active' => 'active', 'container' => '']),
        $d::state(true, ['active' => 'active', 'container' => 'running']), $d::state(true, ['active' => 'active', 'pulling' => true]),
        $d::state(true, ['active' => 'failed']), $d::state(true, null), $d::state(true, ['active' => 'active'])]);
    wahr($d::isGameServer('12345678-1234-1234-1234-123456789abc') && !$d::isGameServer('sernuvio-svs_1'), 'Spieleserver');
    foreach (['nginx:alpine', 'ghcr.io/org/app:1.2', 'registry.example.de:5000/team/app@sha256:' . str_repeat('a', 64)] as $bild) {
        wahr(\Sernuvio\Core\DockerApps::validImage($bild), 'Image gültig: ' . $bild);
    }
    foreach (['-v', 'nginx:alpine --privileged', 'Nginx', 'a;b', ''] as $bild) {
        wahr(!\Sernuvio\Core\DockerApps::validImage($bild), 'Image abgewiesen: ' . $bild);
    }
    $sudo = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio.sudoers');
    $install = (string) file_get_contents(__DIR__ . '/../install.sh');
    $pfade = (string) file_get_contents(__DIR__ . '/../deploy/release-paths.sh');
    foreach (['phpapp' => 'SERNUVIO_PHPAPP', 'docker' => 'SERNUVIO_DOCKER'] as $name => $variable) {
        wahr(str_contains($sudo, '/usr/local/sbin/sernuvio-' . $name . ' ""') && str_contains($sudo, 'env_keep += "' . $variable . '"'), 'sudoers ' . $name);
        wahr(str_contains($install, 'sernuvio-' . $name . ')') || str_contains($install, 'sernuvio-' . $name . ' '), 'install.sh Helfer ' . $name);
        wahr(str_contains($install, '/etc/sernuvio/' . $name . '.ini') && is_file(__DIR__ . '/../deploy/' . $name . '.ini.example'), 'ini ' . $name);
        wahr(str_contains($pfade, 'deploy/sernuvio-' . $name . '|'), 'Release ' . $name);
    }
    $worker = (string) file_get_contents(__DIR__ . '/../bin/package-worker.php');
    wahr(str_contains($worker, "'phpapp' => PhpApp::class"), 'Arbeiter kennt phpapp');
    wahr(is_file(__DIR__ . '/../database/migrations/060_php_apps.sql') && is_file(__DIR__ . '/../database/migrations/061_docker_apps.sql'), 'Migrationen');
    wahr(in_array('phpapp', \Sernuvio\Core\FeatureAccess::FEATURES, true) && in_array('docker', \Sernuvio\Core\FeatureAccess::FEATURES, true), 'Funktionen');
});
pruefe('Redis: Kennwort wird gesetzt und von rspamd und Game-Panel genutzt', static function (): void {
    $skript = (string) file_get_contents(__DIR__ . '/../deploy/redis-secure.sh');
    foreach (['requirepass', 'CONFIG SET requirepass', 'REDISCLI_AUTH', 'REDIS_PASSWORD', 'password = ', '/etc/sernuvio/redis.pass', 'chmod 0640'] as $stelle) {
        wahr(str_contains($skript, $stelle), 'Skript: ' . $stelle);
    }
    wahr(!str_contains($skript, 'redis-cli -a'), 'Kennwort nie auf der Befehlszeile');
    $mail = (string) file_get_contents(__DIR__ . '/../deploy/mail-dns.sh');
    $spiele = (string) file_get_contents(__DIR__ . '/../deploy/game-panel.sh');
    wahr(str_contains($mail, 'redis_absichern') && str_contains($mail, 'REDISCLI_AUTH='), 'mail-dns.sh sichert ab und prüft mit Kennwort');
    wahr(str_contains($spiele, 'redis_absichern'), 'game-panel.sh sichert ab');
});
pruefe('Sicherung: Teile durchblättern und auswählen', static function (): void {
    $b = \Sernuvio\Core\BackupManager::class;
    $index = ['index.php', 'wp-content/', 'wp-content/uploads/', 'wp-content/uploads/a.jpg', 'wp-content/themes/x/style.css', 'readme.txt', 'leer/'];
    gleich(['dirs' => ['leer', 'wp-content'], 'files' => ['index.php', 'readme.txt']], $b::browseIndex($index, ''), 'Wurzel');
    gleich(['dirs' => ['themes', 'uploads'], 'files' => []], $b::browseIndex($index, 'wp-content'), 'Ordner, auch nur implizit (themes)');
    gleich(['dirs' => [], 'files' => ['a.jpg']], $b::browseIndex($index, 'wp-content/uploads/'), 'Unterordner');
    wahr($b::indexHas($index, 'wp-content/themes') && $b::indexHas($index, 'index.php') && !$b::indexHas($index, 'wp-con'), 'indexHas');
    foreach (['a.txt', 'wp-content/', 'ordner/datei mit leer.txt'] as $gut) {
        wahr($b::validRestorePath($gut), 'gültig: ' . $gut);
    }
    foreach (['', '/etc/passwd', '../x', 'a/../b', 'a//b', '-rf', "a\nb", './a'] as $schlecht) {
        wahr(!$b::validRestorePath($schlecht), 'ungültig: ' . json_encode($schlecht));
    }
    wahr(is_file(__DIR__ . '/../database/migrations/062_backup_partial_restore.sql'), 'Migration');
});
pruefe('Erreichbarkeit: erst nach zwei Fehlschlägen melden, Entwarnung beim ersten Erfolg', static function (): void {
    $u = \Sernuvio\Core\UptimeMonitor::class;
    gleich(['state' => 'up', 'fails' => 0, 'event' => null], $u::evaluate('unknown', 0, true), 'erster Erfolg still');
    gleich(['state' => 'up', 'fails' => 1, 'event' => null], $u::evaluate('up', 0, false), 'ein Aussetzer still');
    gleich(['state' => 'down', 'fails' => 2, 'event' => 'down'], $u::evaluate('up', 1, false), 'zweiter Fehlschlag meldet');
    gleich(['state' => 'down', 'fails' => 3, 'event' => null], $u::evaluate('down', 2, false), 'weiter aus: still');
    gleich(['state' => 'up', 'fails' => 0, 'event' => 'up'], $u::evaluate('down', 5, true), 'Entwarnung');
    gleich(['state' => 'down', 'fails' => 2, 'event' => 'down'], $u::evaluate('unknown', 1, false), 'nie erreicht und aus: meldet');
    wahr($u::okStatus(200) && $u::okStatus(301) && $u::okStatus(401) && $u::okStatus(404) && !$u::okStatus(500) && !$u::okStatus(503) && !$u::okStatus(0), 'Status');
    gleich('https://a.example/', $u::url(['domain' => 'a.example', 'ssl_enabled' => 1]), 'https');
    gleich('http://a.example/', $u::url(['domain' => 'a.example', 'ssl_enabled' => 0]), 'http');
});
pruefe('Sicherheits-Header: Vorlagen, Positivliste und Seiten-Cache', static function (): void {
    $h = \Sernuvio\Core\SecurityHeaders::class;
    gleich([], $h::lines('off', true, true), 'aus: nichts, auch kein HSTS');
    wahr(!in_array($h::HSTS, $h::lines('standard', true, false), true), 'HSTS nur mit HTTPS');
    wahr(in_array($h::HSTS, $h::lines('standard', true, true), true) && in_array($h::HSTS_STRICT, $h::lines('strict', true, true), true), 'HSTS je Vorlage');
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-apply');
    foreach ($h::allLines() as $zeile) {
        wahr(str_contains($helfer, "'" . str_replace("'", "\\'", $h::nginx($zeile)) . "'"), 'Helfer kennt nginx: ' . $zeile[0] . ' ' . $zeile[1]);
        wahr(str_contains($helfer, "'" . str_replace("'", "\\'", $h::apache($zeile)) . "'"), 'Helfer kennt Apache: ' . $zeile[0] . ' ' . $zeile[1]);
    }
    if (!defined('SERNUVIO_APPLY_TEST')) {
        define('SERNUVIO_APPLY_TEST', true);
    }
    if (!function_exists('checkContent')) {
        ob_start();
        require __DIR__ . '/../deploy/sernuvio-apply';
        ob_end_clean();
    }
    $config = ['log_bases' => ['/var/www/vhosts'], 'socket_bases' => ['/run/php']];
    $kopf = $h::lines('strict', true, true);
    foreach (['nginx', 'apache'] as $server) {
        $text = vhostFuerTest($server, ['securityHeaders' => $kopf, 'robots' => ['noindex' => true], 'nodePort' => 0, 'protections' => []]);
        wahr(str_contains($text, 'Strict-Transport-Security'), $server . ': HSTS drin');
        gleich(null, checkContent($text, $config), $server . ': besteht die Positivliste');
    }
    // nginx: ein add_header in der PHP-location hebt die geerbten auf — mit Cache werden sie wiederholt
    $mitCache = vhostFuerTest('nginx', ['securityHeaders' => $kopf, 'robots' => ['noindex' => true],
        'cache' => ['enabled' => true, 'minutes' => 5, 'gen' => 1], 'nodePort' => 0, 'protections' => []]);
    wahr(substr_count($mitCache, 'add_header X-Frame-Options "DENY" always;') >= 2, 'Header auch im PHP-Block mit X-Cache');
    wahr(substr_count($mitCache, 'add_header X-Robots-Tag "noindex, nofollow" always;') >= 2, 'noindex auch im PHP-Block mit X-Cache');
    gleich(null, checkContent($mitCache, $config), 'nginx mit Cache besteht die Positivliste');
});
pruefe('Mail: Junk-Lernen über IMAPSieve ist eingerichtet', static function (): void {
    $md = (string) file_get_contents(__DIR__ . '/../deploy/mail-dns.sh');
    wahr(str_contains($md, 'mail_junk_lernen || alles_gut=1'), 'wird bei der Mail-Einrichtung aufgerufen');
    foreach (['imapsieve_mailbox1_name = Junk', 'imapsieve_mailbox2_from = Junk', 'imapsieve_from Junk {', 'learn_spam', 'learn_ham',
        '"Trash"', 'sievec -x'] as $stelle) {
        wahr(str_contains($md, $stelle), 'mail-dns.sh: ' . $stelle);
    }
});
pruefe('Einstellungen: Vorgaben stimmen mit config/app.php überein und sind selbst gültig', static function (): void {
    $config = require __DIR__ . '/../config/app.php';
    foreach (PanelOptions::GROUPS as $felder) {
        foreach ($felder as $key => $form) {
            $gespeichert = PanelOptions::store($form, $form['default']);
            wahr($gespeichert !== null && PanelOptions::valid($form, $gespeichert), 'Vorgabe gültig: ' . $key);
            gleich($form['default'], PanelOptions::cast($form, $gespeichert), 'Vorgabe übersteht Speichern: ' . $key);
            gleich($gespeichert, PanelOptions::parse($form, PanelOptions::display($form, $gespeichert)), 'Anzeige und Eingabe: ' . $key);
            $wert = $config;
            foreach (explode('.', $key) as $teil) {
                $wert = is_array($wert) ? ($wert[$teil] ?? null) : null;
            }
            if ($wert !== null && !(isset($form['env']) && getenv($form['env']))) {
                gleich($wert, $form['default'], 'Vorgabe in config/app.php: ' . $key);
            }
        }
    }
});
pruefe('Einstellungen: jeder Schlüssel wird benutzt und hat Texte', static function (): void {
    $code = '';
    foreach (['src', 'bin', 'templates', 'public'] as $ordner) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../' . $ordner, FilesystemIterator::SKIP_DOTS)) as $datei) {
            if ($datei->getExtension() === 'php' && $datei->getFilename() !== 'PanelOptions.php') {
                $code .= file_get_contents($datei->getPathname());
            }
        }
    }
    $texte = require __DIR__ . '/../lang/de.php';
    foreach (PanelOptions::GROUPS as $gruppe => $felder) {
        wahr(isset($texte['options.group.' . $gruppe]), 'Bereich ' . $gruppe);
        foreach ($felder as $key => $form) {
            wahr(isset($texte['options.' . $key]), 'Text ' . $key);
            gleich($form['hint'] ?? false, isset($texte['options.' . $key . '_hint']), 'Hilfetext ' . $key);
            foreach ($form['values'] ?? [] as $wert) {
                wahr(isset($texte['options.choice.' . $key . '.' . ($wert === '' ? 'none' : $wert)]), 'Auswahl ' . $key . ' ' . $wert);
            }
            wahr(!isset($form['unit']) || isset($texte['options.unit.' . $form['unit']]), 'Einheit ' . $key);
            // dns.* wird als ganzer Abschnitt gelesen, die Ports über ihren Typ
            wahr(str_contains($code, "'" . $key . "'") || str_starts_with($key, 'dns.') || str_starts_with($key, 'hosting.f'),
                'wird nirgends gelesen: ' . $key);
        }
    }
});
pruefe('Einstellungen: nichts, womit man vom Panel auf den Server käme', static function (): void {
    foreach (PanelOptions::GROUPS as $felder) {
        foreach (array_keys($felder) as $key) {
            wahr(preg_match('/(command|binary|binaries|helper|_dir$|\.dir$|_root|_user|_group|_mode|umask|socket|secret|password$|dsn|key_file|api_url|trust_|allow_plain|csp|sandbox|^mysql|^database|^cluster)/', $key) !== 1,
                'gehört nicht in die Oberfläche: ' . $key);
        }
    }
});
pruefe('Einstellungen: Prüfung und Überlagerung', static function (): void {
    $p = static fn (string $key, string $wert): ?string => PanelOptions::parse(PanelOptions::definition($key), $wert);
    gleich('2', $p('backups.hour', '2'));
    gleich(null, $p('backups.hour', '24'));
    gleich(null, $p('backups.hour', '-1'));
    gleich(null, $p('backups.hour', '2; rm'));
    gleich('67108864', $p('files.max_upload_bytes', '64'));
    gleich('2500', $p('screenshots.wait_ms', '2,5'));
    gleich('https://panel.example.com:8443', $p('url', 'https://Panel.example.com:8443/'));
    foreach (['http://panel.example.com', 'https://a.example/pfad', 'https://u:p@a.example', "https://a.example\nX: y", 'javascript:alert(1)'] as $falsch) {
        gleich(null, $p('url', $falsch), $falsch);
    }
    gleich('node_modules,.cache', $p('backups.exclude', 'node_modules, .cache'));
    foreach (['../x', '*', '/etc', '--checkpoint-action=exec', '..'] as $falsch) {
        gleich(null, $p('backups.exclude', $falsch), $falsch);
    }
    gleich(null, $p('name', "Mein\nPanel"));
    gleich('Müller & Co', $p('name', 'Müller & Co'));
    gleich('R{number}-{year}', $p('billing.number_format', 'R{number}-{year}'));
    gleich(null, $p('billing.number_format', 'RE-{number}'));
    gleich(null, $p('timezone', 'Mars/Base'));
    gleich(null, $p('timezone', ''));

    $datei = ['backups' => ['hour' => 3, 'dir' => '/x'], 'hosting' => ['apply_command' => 'a']];
    $neu = PanelOptions::overlay($datei, ['option.backups.hour' => '5', 'option.backups.dir' => '/etc',
        'option.hosting.apply_command' => 'boese', 'option.cron.timeout' => '999999', 'option.uptime.enabled' => '0',
        'option.auth.cookie_secure' => 'always', 'admin_networks' => 'x']);
    gleich(['backups' => ['hour' => 5, 'dir' => '/x'], 'hosting' => ['apply_command' => 'a'], 'uptime' => ['enabled' => false],
        'auth' => ['cookie_secure' => true]], $neu, 'nur bekannte, gültige Einträge gelten');
});
pruefe('Serverschutz: Panel, Helfer, sudo und Paket kennen dieselben Werte', static function (): void {
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-protect');
    wahr(str_contains($helfer, "const TIMES = ['" . implode("', '", ServerProtect::TIMES) . "'];"), 'Zeiten');
    preg_match_all("/fail\('([a-z_]+)'\)/", $helfer, $m);
    // config und reload kommen über eine Variable
    gleich([], array_values(array_diff([...$m[1], 'config', 'reload'], ServerProtect::ERRORS)), 'Fehlerkennungen');
    $texte = require __DIR__ . '/../lang/de.php';
    foreach ([...ServerProtect::ERRORS, 'missing', 'unknown'] as $kennung) {
        wahr(isset($texte['protect.error.' . $kennung]), 'Text ' . $kennung);
    }
    foreach (ServerProtect::TIMES as $zeit) {
        wahr(isset($texte['protect.time.' . $zeit]), 'Text ' . $zeit);
    }
    $sudo = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio.sudoers');
    wahr(str_contains($sudo, '/usr/local/sbin/sernuvio-protect ""') && str_contains($sudo, 'env_keep += "SERNUVIO_PROTECT"'), 'sudoers');
    wahr(str_contains((string) file_get_contents(__DIR__ . '/../deploy/release-paths.sh'), 'deploy/sernuvio-protect|'), 'Updatepaket');
    $stand = ServerProtect::normalize(['installed' => true, 'jails' => [['name' => 'sshd', 'banned' => '1', 'ips' => ['192.0.2.1', '<b>', 5]], 'x'], 'updates' => 'ja']);
    gleich(['192.0.2.1'], $stand['jails'][0]['ips']);
    gleich(1, count($stand['jails']));
    gleich(null, $stand['updates']);
});
pruefe('App-Brücke: nur vorhandene Adressen, nichts aus den gesperrten Bereichen', static function (): void {
    $b = \Sernuvio\Core\AppBridge::class;
    $router = new \Sernuvio\Core\Router();
    require __DIR__ . '/../config/routes.php';
    $pfad = static fn (string $muster): string => (string) preg_replace('/\{\w+\}/', '1', $muster);
    foreach ([...array_keys($b::SCREENS), ...$b::FILES] as $muster) {
        wahr($router->knows('GET', $pfad($muster)), 'GET ' . $muster);
    }
    foreach ($b::ACTIONS as $muster) {
        wahr($router->knows('POST', $pfad($muster)), 'POST ' . $muster);
    }
    foreach ($b::SCREENS as $muster => $methode) {
        wahr(is_callable([\Sernuvio\Core\AppScreens::class, $methode]), 'Bildschirm ' . $methode);
    }
    foreach (['/login', '/account/2fa/enable', '/account/api-tokens', '/settings/system/ssh', '/settings/system/ssh/password',
        '/settings/system/extras', '/billing/invoices/1/pay', '/websites/1/terminal/open', '/import/plesk', '/hooks/git/1', '/oauth/token', '/websites/1/delete/x', '/websites/1/delete?x'] as $zu) {
        wahr(!$b::allows('POST', $zu) && !$b::allows('GET', $zu), $zu);
    }
    wahr(!$b::allows('GET', '/websites/1/delete') && !$b::allows('POST', '/settings') && !$b::allows('POST', '/games/settings'), 'Lesen und Schreiben getrennt');

    gleich(['a' => '5', 'an' => '1', 'liste' => ['x', '2'], 'o' => ['backups.hour' => '4'], 'feature' => ['git' => 'on']],
        $b::fields(['a' => 5, 'an' => true, 'aus' => false, 'leer' => null, 'liste' => ['x', 2, ['y']], 'o[backups.hour]' => '4', 'feature[git]' => 'on']));
    gleich(['o' => 'x'], $b::fields(['o' => 'x', 'o[a]' => 'y']), 'ein Text wird nicht zur Liste');
    // Ohne CSRF-Marke geht nur die Brücke durch den Router
    preg_match_all('/dispatch\([^)]*false\)/', implode('', array_map(static fn (string $d): string => (string) file_get_contents($d),
        [...glob(__DIR__ . '/../src/*/*.php') ?: [], __DIR__ . '/../public/index.php'])), $m);
    gleich(1, count($m[0]), 'CSRF-Ausnahme');
});
pruefe('Spieleserver anlegen: Variablen des Eggs werden abgefragt', static function (): void {
    $m = \Sernuvio\Core\GameServerManager::class;
    $v = static fn (string $env, string $rules, string $vorgabe = '', bool $offen = true): array => ['attributes' => ['env_variable' => $env, 'name' => $env, 'rules' => $rules,
        'default_value' => $vorgabe, 'user_viewable' => $offen, 'user_editable' => $offen]];
    $alle = $m::variables(['relationships' => ['variables' => ['data' => [$v('AUTHKEY', 'required|string|max:36'), $v('PRIVATE', 'required|in:true,false', 'false'), $v('MAP', 'nullable|in:a,b'),
        $v('MUSTER', 'required|regex:/^(x|in:a)$/', 'x'), $v('INTERN', 'required|string', 'fest', false), $v('BÖSE[]', 'required')]]]]);
    gleich(['AUTHKEY', 'PRIVATE', 'MAP', 'MUSTER', 'INTERN'], array_column($alle, 'env'));
    gleich([[], ['true', 'false'], ['', 'a', 'b'], [], []], array_column($alle, 'options'));
    gleich([true, true, false, true, true], array_column($alle, 'required'));
    gleich(4, count($m::askable($alle, false)), 'Kunden sehen nur Freigegebenes');
    $soll = ['AUTHKEY' => 'k', 'PRIVATE' => 'true', 'MAP' => '', 'MUSTER' => 'x'];
    gleich($soll + ['INTERN' => 'fest'], $m::environment($alle, ['AUTHKEY' => ' k ', 'PRIVATE' => 'true', 'INTERN' => 'anders', 'FREMD' => 'x', 'MAP' => ['x']], false));
    gleich('anders', $m::environment($alle, ['AUTHKEY' => 'k', 'INTERN' => 'anders'], true)['INTERN']);
    $fehler = '';
    try {
        $m::environment($alle, [], false);
    } catch (RuntimeException $e) {
        $fehler = $e->getMessage();
    }
    wahr(str_contains($fehler, 'AUTHKEY'), 'Pflichtfeld wird vor dem Aufruf bemängelt');
    $f = \Sernuvio\Core\GameQuota::form(['max_games' => ['limit' => 1, 'used' => 1]], false);
    gleich([false, 1024, null], [$f['fits'], $f['memory'], $f['memory_max']]);
});
pruefe('App-Bildschirme: Werkzeuge mit Beispieldaten, ohne Schlüssel und ohne tote Aktionen', static function (): void {
    $s = \Sernuvio\Core\AppScreens::class;
    $web = ['id' => 3, 'domain' => 'example.test', 'name' => 'A', 'status' => 'active', 'ssl_enabled' => 1];
    $kopf = ['website' => $web, 'ready' => true, 'reason' => '', 'log' => 'Zeile', 'error' => ''];
    $fertig = ['job' => ['state' => 'done', 'action' => 'install']];
    $modul = static fn (string $n, string $stand, bool $neu): array => ['name' => $n, 'title' => $n, 'status' => $stand, 'version' => '1.0',
        'update' => $neu, 'update_version' => '1.1'];
    $vm = ['id' => 7, 'name' => 'web1', 'type' => 'vm', 'image' => 'debian-13', 'cpu' => 1, 'memory_mb' => 1024, 'disk_gb' => 10, 'owner_id' => 1];
    $vmStand = \Sernuvio\Core\VmManager::normalize(['address' => '192.0.2.1', 'machines' => ['sv7' => ['status' => 'running', 'created' => true, 'job' => ['action' => 'start', 'state' => 'failed', 'error' => 'x'],
        'ports' => [['protocol' => 'tcp', 'listen' => 20000, 'target' => 22]], 'snapshots' => [['name' => 's-1', 'created_at' => '2026-12-27T10:00:00Z']]]]]);
    $eggVariablen = [['env' => 'AUTHKEY', 'name' => 'Schlüssel', 'description' => '', 'default' => '', 'required' => true, 'options' => [], 'visible' => true, 'editable' => true],
        ['env' => 'MODUS', 'name' => 'Modus', 'description' => '', 'default' => '1', 'required' => false, 'options' => ['0', '1'], 'visible' => true, 'editable' => true]];
    $steam = ['id' => 3, 'name' => 'Welt', 'game' => 'valheim', 'memory_mb' => 4096, 'cpu' => 0, 'deleting' => 0, 'values' => ['password' => 'geheim1', 'world' => 'W', 'extra' => '', 'beta' => '']];
    $steamStand = \Sernuvio\Core\SteamManager::normalize(['address' => '192.0.2.1', 'memory' => 8000, 'free' => 50, 'servers' => [3 => ['status' => 'active', 'installed' => true, 'port' => 2456, 'memory_used' => 5000000,
        'ports' => [['protocol' => 'udp', 'offset' => 0]], 'job' => ['action' => 'update', 'state' => 'failed', 'error' => 'login']]]]);
    $alle = [
        ['composer', '/websites/3/composer', ['info' => ['has_json' => true, 'packages' => [['name' => 'a/b', 'version' => '1', 'direct' => true]]]] + $fertig],
        ['python', '/websites/3/python', ['info' => ['has_requirements' => false, 'packages' => [['name' => 'x', 'version' => '1']]]] + $fertig],
        ['nodejs', '/websites/3/nodejs', ['info' => ['config' => ['configured' => true, 'port' => 31000, 'env' => ['A' => 'b'], 'mode' => 'npm'],
            'scripts' => ['build' => 'x'], 'name' => 'n'], 'status' => ['active' => 'active', 'memory' => 1000], 'statusError' => ''] + $fertig],
        ['phpapp', '/websites/3/phpapp', ['info' => ['detected' => true, 'has_public' => true, 'settings' => ['worker' => true]],
            'status' => ['worker' => ['active' => 'failed']]] + $fertig],
        ['docker', '/websites/3/docker', ['config' => ['configured' => true, 'port' => 31001, 'image' => 'nginx:1', 'internal_port' => 80, 'memory' => 128, 'cpus' => 0.5,
            'env' => ['K' => 'w']], 'images' => ['nginx:1'], 'memoryMax' => 512, 'cpuMax' => 1.0, 'status' => ['active' => 'inactive'], 'statusError' => '', 'journal' => null]],
        ['wordpress', '/websites/3/wordpress', ['info' => ['installed' => true, 'version' => '7.0', 'settings' => ['harden' => true],
            'scan' => ['plugins' => [$modul('p', 'active', true), $modul('q', 'inactive', false)], 'themes' => [$modul('t', 'parent', false)]]],
            'checks' => [['key' => 'wp_vulnerable', 'level' => 'high']], 'vulnerabilities' => [['name' => 'p', 'version' => '1', 'title' => 'XSS', 'score' => 7.1, 'patched' => '']],
            'summary' => ['updates' => 1], 'cronActive' => false, 'snapshots' => ['20261201-101010']] + $fertig],
        ['malware', '/websites/3/malware', ['info' => ['scanned' => 1000, 'files' => 5, 'seconds' => 1, 'schedule' => 'daily',
            'findings' => [['path' => 'a.php', 'line' => 3, 'rule' => 'eval_obfuscated', 'severity' => 'high'], ['path' => 'b', 'rule' => 'clamav:Eicar', 'severity' => 'low']],
            'quarantine' => [['entry' => 'x', 'path' => 'c.php', 'moved' => '2026-01-01', 'size' => 3]], 'ignored' => [['id' => 1, 'path' => 'd', 'rule' => 'x', 'hash' => 'h']]]] + $fertig],
        ['cronRuns', '/websites/3/cron/1/runs', ['task' => ['name' => 'T', 'running_since' => null], 'runs' => [['started_at' => '2026-01-01', 'status' => 'timeout',
            'duration_ms' => 1200, 'exit_code' => 124, 'output' => 'x']]]],
        ['backupBrowse', '/websites/3/backups/1/browse', ['backup' => ['created_at' => '2026-01-01'], 'dir' => '', 'listing' => ['dirs' => ['httpdocs'], 'files' => ['a']],
            'databases' => ['db1'], 'busy' => false]],
        ['logStats', '/websites/3/logs/stats', ['readable' => true, 'mb' => 5, 'stats' => ['requests' => 3, 'bytes' => 10, 'classes' => ['2xx' => 1, '3xx' => 0, '4xx' => 1, '5xx' => 1],
            'days' => ['2026-01-01' => 3], 'codes' => [200 => 1], 'paths' => ['/' => 3], 'ips' => ['192.0.2.1' => 3], 'errors' => [['code' => 404, 'path' => '/x', 'count' => 1]]]]],
        ['dns', '/dns', ['konfiguriert' => true, 'zonen' => ['example.test.'], 'aktiv' => '', 'dnssec' => null]],
        ['dns', '/dns', ['konfiguriert' => true, 'aktiv' => 'example.test.', 'dnssec' => ['enabled' => true, 'ds' => ['1 13 2 ab'], 'dnskey' => ['257 3 13 x'], 'state' => 'pending']]],
        ['mail', '/mail', ['helperVorhanden' => true, 'domains' => [['id' => 1, 'domain' => 'example.test', 'spam_filter' => 1, 'catch_all' => '', 'forward_to' => '']],
            'konten' => [['id' => 5, 'local_part' => 'info', 'domain' => 'example.test'], ['id' => 6, 'local_part' => 'neu', 'domain' => 'example.test']],
            'uebernahmen' => ['info@example.test' => ['state' => 'failed', 'error' => 'auth', 'copied' => 3, 'found' => 9, 'source' => 'alt@example.org', 'host' => 'imap.example.org']],
            'listen' => [['id' => 2, 'local_part' => 'team', 'domain' => 'example.test', 'title' => 'Team', 'contact' => 'a@example.test', 'members' => "a@example.test\nb@example.test", 'post' => 'members', 'reply' => 'list', 'posters' => '']]]],
        ['copy', '/websites/3/copy', ['source' => $web, 'hasDatabases' => true]],
        ['discover', '/websites/discover', ['ok' => true, 'error' => '', 'helper' => true, 'sites' => [['domain' => 'x.test', 'document_root' => '/var/www/x', 'root_exists' => false]]]],
        ['analytics', '/websites/3/statistik', ['range' => 30, 'error' => null, 'import' => null, 'report' => ['summary' => ['nb_visits' => 12, 'nb_actions' => 40,
            'nb_actions_per_visit' => 3.3, 'bounce_rate' => '40%', 'avg_time_on_site' => 75], 'days' => ['2026-01-01' => ['nb_visits' => 5, 'nb_actions' => 9], '2026-01-02' => []],
            'pages' => [['label' => '/start', 'nb_hits' => 30], ['label' => '/b', 'nb_hits' => 15]], 'referrers' => []]]],
        ['analytics', '/websites/3/statistik', ['range' => 7, 'error' => null, 'import' => ['last' => null, 'error' => 'x'], 'report' => ['summary' => [], 'days' => []]]],
        ['billing', '/billing', ['subscription' => ['status' => 'active', 'current_period_end' => '2026-12-31 00:00:00', 'cancel_at_period_end' => 1], 'methods' => [['id' => 'stripe', 'label' => 'Karte']],
            'invoices' => [['id' => 1, 'number' => 'R1', 'status' => 'open', 'gross_cents' => 1190, 'currency' => 'EUR', 'due_at' => '2026-12-31'],
                ['id' => 2, 'number' => null, 'status' => 'draft', 'gross_cents' => 1, 'currency' => 'EUR']]]],
        ['vms', '/vms', ['admin' => true, 'support' => ['level' => 'container', 'reason' => 'nested'], 'error' => null, 'ready' => true, 'state' => $vmStand, 'quota' => [],
            'vms' => [$vm], 'mayCreate' => true, 'users' => [['id' => 1, 'email' => 'a@example.test']], 'setupProblem' => '', 'job' => null, 'freeGb' => 50]],
        ['vms', '/vms', ['admin' => true, 'support' => ['level' => 'none', 'reason' => 'inside'], 'error' => null, 'ready' => false, 'state' => null, 'quota' => [],
            'vms' => [], 'mayCreate' => false, 'users' => [], 'setupProblem' => '', 'job' => null, 'freeGb' => 50]],
        ['vm', '/vms/7', ['admin' => true, 'vm' => $vm, 'm' => $vmStand['machines'][7], 'state' => $vmStand, 'error' => null]],
        ['vm', '/vms/7', ['admin' => true, 'vm' => ['image' => 'windows-2025'] + $vm, 'm' => $vmStand['machines'][7], 'state' => $vmStand, 'error' => null]],
        ['vm', '/vms/7', ['admin' => false, 'vm' => $vm, 'm' => null, 'state' => null, 'error' => null]],
        ['steam', '/steam', ['ready' => false, 'unsupported' => '', 'setupProblem' => '', 'job' => null, 'state' => null, 'error' => null, 'servers' => []]],
        ['steam', '/steam', ['ready' => true, 'unsupported' => '', 'setupProblem' => '', 'job' => null, 'state' => $steamStand, 'error' => null, 'servers' => [$steam]]],
        ['steamNew', '/steam/new', ['game' => 'rust', 'values' => [], 'state' => $steamStand]],
        ['steamNew', '/steam/new', ['game' => 'custom', 'values' => [], 'state' => null]],
        ['steamServer', '/steam/3', ['server' => $steam, 'm' => $steamStand['servers'][3], 'state' => $steamStand, 'error' => null, 'tab' => 'overview', 'log' => "a\nb", 'path' => '', 'file' => null]],
        ['steamServer', '/steam/3', ['server' => $steam, 'm' => null, 'state' => null, 'error' => 'x', 'tab' => 'overview', 'log' => '', 'path' => '', 'file' => null]],
        ['steamServer', '/steam/3', ['server' => $steam, 'm' => $steamStand['servers'][3], 'state' => $steamStand, 'error' => null, 'tab' => 'files', 'log' => '', 'path' => 'game', 'file' => ['entries' => [['name' => 'a.ini', 'dir' => false, 'size' => 3, 'time' => 0]]]]],
        ['steamServer', '/steam/3', ['server' => $steam, 'm' => $steamStand['servers'][3], 'state' => $steamStand, 'error' => null, 'tab' => 'files', 'log' => '', 'path' => 'game/a.ini', 'file' => ['content' => 'a=1']]],
        ['games', '/games', ['admin' => true, 'canCreate' => true, 'inventory' => [['identifier' => 'abc', 'internal_id' => 1, 'name' => 'S', 'node' => 'n']], 'servers' => [],
            'eggs' => [['id' => 1, 'name' => 'Spiel']]]],
        ['gameNew', '/games/new', ['egg' => null, 'eggs' => [['id' => 1, 'name' => 'Spiel', 'nest' => 'N', 'nest_id' => 1]]]],
        ['gameNew', '/games/new', ['egg' => ['id' => 1, 'name' => 'Spiel', 'variables' => $eggVariablen], 'eggs' => [], 'nodes' => [['id' => 2, 'name' => 'Host', 'maintenance' => true]],
            'form' => \Sernuvio\Core\GameQuota::form([], true)]],
        ['php', '/settings/php', ['overview' => [['version' => '8.3', 'installed' => true, 'extensions' => ['gd']]], 'offeredVersions' => ['8.4'], 'offeredExtensions' => ['gd', 'intl'],
            'selectedVersion' => '8.4', 'support' => [], 'jobs' => [['version' => '8.4', 'status' => 'failed', 'log' => 'E', 'created_at' => 'x', 'fpm' => true]]]],
        ['update', '/settings/update', ['panel' => ['current' => '1.0.0', 'latest' => '1.1.0', 'available' => true, 'error' => '', 'notes' => 'Neu'], 'auto' => ['enabled' => true, 'at' => 0, 'failed' => false],
            'readiness' => ['ok' => true, 'reason' => '', 'hint' => ''], 'busy' => false, 'clusterAvailable' => true, 'nodesBehind' => [1], 'clusterNodes' => [
                1 => ['name' => 'k1', 'reachable' => true, 'ready' => true, 'busy' => false, 'version' => '0.9.0'], 2 => ['name' => 'k2', 'reachable' => false],
                3 => ['name' => 'k3', 'reachable' => true, 'ready' => true, 'busy' => false, 'version' => '', 'manual' => true]],
            'status' => ['reboot_required' => true, 'pending' => [['name' => 'nginx']]], 'jobs' => [['action' => 'panel', 'created_at' => '2026-01-01', 'status' => 'failed', 'log' => 'E']]]],
        ['themes', '/settings/themes', ['active' => 'x', 'custom' => ['accent' => '#112233'], 'themes' => ['x' => ['link' => '', 'fetched_at' => '',
            'theme' => ['name' => 'X', 'description' => '', 'author' => '', 'version' => '1', 'dark' => \Sernuvio\Core\Themes::COLORS['dark']]]]]],
        ['plugins', '/settings/system/plugins', ['command' => 'php plugin.php', 'plugins' => [['key' => 'demo', 'name' => 'Demo', 'version' => '1', 'author' => 'A', 'description' => 'D',
            'enabled' => true, 'problem' => '', 'crashed' => null, 'failure' => ['text' => 'F'], 'settings' => true, 'running' => true]]]],
        ['license', '/settings/license', ['state' => ['type' => 'opensource'], 'report' => null]],
        ['servers', '/servers', ['servers' => [['id' => 4, 'name' => 'k1', 'local' => false, 'hosting' => true, 'role' => 'target', 'problems' => [], 'reason' => 'certificate', 'status' => null,
            'presented' => ['pin' => 'sha256//x', 'fingerprint' => 'AA:BB']]]]],
    ];
    $spiel = ['name' => 'S', 'limits' => ['memory' => 1], 'feature_limits' => ['backups' => 1]];
    foreach (['files' => ['directory' => '/', 'files' => [['name' => 'a.zip', 'is_file' => true, 'size' => 3], ['name' => 'd', 'is_file' => false, 'size' => 0]]],
        'backups' => ['backups' => [['uuid' => 'u', 'name' => 'b', 'created_at' => 'x', 'completed_at' => 'y', 'is_successful' => true]]],
        'startup' => ['startup' => ['data' => [['attributes' => ['name' => 'V', 'env_variable' => 'V', 'is_editable' => true, 'server_value' => 'x']]]]],
        'network' => ['allocations' => [['id' => 1, 'ip' => '192.0.2.1', 'port' => 25565, 'is_default' => false]]],
        'schedules' => ['schedules' => [['id' => 1, 'name' => 'Z', 'is_active' => true, 'cron' => ['minute' => '0']]]], 'settings' => []] as $tab => $daten) {
        $alle[] = ['game', '/games/abc', ['id' => 'abc', 'server' => $spiel, 'tab' => $tab, 'tabs' => [], 'data' => $daten], $tab];
    }

    $bereiche = implode('|', array_unique(array_map(static fn (string $k): string => strtok($k, '.'), array_keys(require __DIR__ . '/../lang/de.php'))));
    $protokoll = tempnam(sys_get_temp_dir(), 'sv');
    $vorherLog = ini_set('error_log', $protokoll);
    \Sernuvio\Core\Auth::actAs(['id' => 1, 'role' => 'admin', 'name' => 'A', 'email' => 'a@example.test']);
    try {
        foreach ($alle as $eintrag) {
            [$methode, $adresse, $daten] = $eintrag;
            $_GET = isset($eintrag[3]) ? ['tab' => $eintrag[3]] : [];
            $bild = $s::$methode($daten + $kopf, $adresse);
            $name = $methode . ($eintrag[3] ?? '');
            wahr($bild['sections'] !== [], $name . ' leer');
            $json = json_encode($bild, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            preg_match_all('/"(?:label|title|text|hint|confirm|footer|badge|subtitle)":"((?:' . $bereiche . ')\.[A-Za-z_.-]+|[^"]*(?<![\w:]):[a-z]{3,}\b[^"]*)"/', $json, $roh);
            gleich([], $roh[1], $name . ': unübersetzt');
        }
        gleich('', (string) file_get_contents($protokoll), 'Aktionen, die auf der Liste fehlen');
        $plugin = new class {
            public function key(): string { return 'demo'; }
            public function name(): string { return 'Demo'; }
            public function label(string $text): string { return $text; }
            public function fields(): array { return ['pw' => ['type' => 'password', 'label' => 'P'], 'an' => ['type' => 'bool', 'label' => 'A']]; }
            public function setting(string $name): string { return $name === 'pw' ? 'streng-geheim' : '1'; }
        };
        $bild = $s::plugin(['plugin' => $plugin], '/settings/system/plugins/demo');
        gleich(['s[pw]' => 'secure', 's[an]' => 'toggle'], array_column($bild['sections'][0]['form']['fields'], 'type', 'name'));
        wahr(!str_contains((string) json_encode($bild), 'streng-geheim'), 'Passwort eines Plugins bleibt auf dem Server');
    } finally {
        $_GET = [];
        ini_set('error_log', (string) $vorherLog);
        unlink($protokoll);
        (new \ReflectionProperty(\Sernuvio\Core\Auth::class, 'user'))->setValue(null, null);
    }
});
pruefe('App-Bildschirme: Statistik mit Verlauf und Balken, SQLite blättern und bearbeiten', static function (): void {
    if (!\Sernuvio\Core\SqliteBrowser::available()) {
        return;
    }
    $s = \Sernuvio\Core\AppScreens::class;
    $datei = (string) tempnam(sys_get_temp_dir(), 'sv');
    $db = new \SQLite3($datei);
    $db->exec("CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT NOT NULL, bild BLOB, \"a[b]\" TEXT);
        INSERT INTO t VALUES (1, 'Anna', x'0001', 'x'), (2, char(10) || 'zwei', NULL, NULL)");
    $db->close();
    $browser = new \Sernuvio\Core\SqliteBrowser($datei, true);
    $info = $browser->table('t');
    $basis = ['website' => ['id' => 3, 'domain' => 'example.test'], 'datei' => ['key' => 'shop', 'name' => 'shop', 'size' => 5, 'writable' => true], 'error' => null,
        'meta' => $browser->meta(), 'tables' => $browser->tables(), 'columns' => $browser->columns('t'), 'rowid' => $browser->rowidName($info), 'current' => $info,
        'indexes' => [], 'rows' => $browser->rows($info, 1, '', false), 'editRow' => null];
    $stand = ['view' => '', 'row' => '', 'page' => 1, 'sort' => '', 'desc' => false];
    $pfad = '/websites/3/sqlite/shop';

    $bild = $s::sqlite(['current' => null, 'state' => $stand] + $basis, $pfad);
    gleich($pfad . '?table=t', $bild['sections'][1]['rows'][0]['path']);
    $bild = $s::sqlite(['state' => $stand] + $basis, $pfad);
    $zeile = $bild['sections'][1]['rows'][0];
    gleich('id: 1', $zeile['title']);
    gleich($pfad . '?table=t&view=edit&row=1', $zeile['path']);
    gleich([true, false], array_column($bild['tabs'], 'selected'));
    $bild = $s::sqlite(['state' => ['view' => 'edit', 'row' => '1'] + $stand, 'editRow' => $browser->row($info, 1)] + $basis, $pfad);
    $felder = array_column($bild['sections'][0]['form']['fields'], 'type', 'name');
    gleich(['values[id]' => 'code', 'values[name]' => 'code'], $felder, 'Binärdaten und Klammern im Namen bleiben außen vor');
    $lesen = ['datei' => ['writable' => false] + $basis['datei'], 'state' => $stand] + $basis;
    gleich('', $s::sqlite($lesen, $pfad)['sections'][1]['rows'][0]['path'], 'nur lesen: kein Bearbeiten');
    $erg = $s::sqliteResult(['state' => ['result' => $browser->query('SELECT id, name FROM t')]] + $basis);
    gleich(2, count($erg['sections'][1]['rows']));
    unlink($datei);

    $bild = $s::analytics(['website' => $basis['website'], 'range' => 7, 'error' => null, 'import' => null, 'report' => ['summary' => ['nb_visits' => 3],
        'days' => ['2026-01-01' => ['nb_visits' => 1], '2026-01-02' => ['nb_visits' => 2]], 'pages' => [['label' => '/a', 'nb_hits' => 4], ['label' => '/b', 'nb_hits' => 1]]]],
        '/websites/3/statistik');
    gleich([1.0, 2.0], $bild['sections'][1]['rows'][0]['series'][0]['values']);
    gleich([1.0, 0.25], array_column($bild['sections'][2]['rows'], 'share'));
});
pruefe('Hochladen auf Knoten: Vorhandenes bleibt, außer Ersetzen ist verlangt', static function (): void {
    $ordner = sys_get_temp_dir() . '/sv-' . bin2hex(random_bytes(6));
    mkdir($ordner . '/sub', 0700, true);
    file_put_contents($ordner . '/sub/a.txt', 'alt');
    file_put_contents($ordner . '/aussen.txt', 'bleibt');
    symlink($ordner . '/aussen.txt', $ordner . '/sub/link.txt');
    $laden = static function (string $name, string $ersetzen) use ($ordner): bool {
        try {
            \Sernuvio\Core\HostedFiles::apply(new \Sernuvio\Core\FileManager($ordner), 'upload',
                ['path' => 'sub', 'name' => $name, 'contents' => base64_encode('neu'), 'replace' => $ersetzen]);
            return true;
        } catch (\RuntimeException) {
            return false;
        }
    };
    gleich([false, 'alt'], [$laden('a.txt', ''), file_get_contents($ordner . '/sub/a.txt')]);
    gleich([true, 'neu'], [$laden('a.txt', '1'), file_get_contents($ordner . '/sub/a.txt')]);
    gleich([false, 'bleibt'], [$laden('link.txt', '1'), file_get_contents($ordner . '/aussen.txt')], 'Verknüpfungen nie überschreiben');
    foreach (['sub/link.txt', 'sub/a.txt', 'aussen.txt'] as $datei) {
        unlink($ordner . '/' . $datei);
    }
    rmdir($ordner . '/sub');
    rmdir($ordner);
});
pruefe('Push: Verschlüsselung, neue Hinweise, kurze Texte', static function (): void {
    $sender = \Sernuvio\Core\PushSender::class;
    $schluessel = str_repeat('k', 32);
    $roh = (string) base64_decode($sender::encrypt(['title' => 'Grüße'], $schluessel), true);
    // Aufbau wie CryptoKit „combined“: Nonce, Text, Prüfwert
    $klar = openssl_decrypt(substr($roh, 12, -16), 'aes-256-gcm', $schluessel, OPENSSL_RAW_DATA, substr($roh, 0, 12), substr($roh, -16));
    gleich(['title' => 'Grüße'], json_decode((string) $klar, true));
    $h = static fn (string $key, string $level = 'high'): array => ['key' => $key, 'level' => $level, 'title' => str_repeat('ä', 500),
        'detail' => str_repeat('ö', 900), 'website_id' => 3, 'path' => '/websites/3'];
    gleich(['b'], array_column($sender::fresh([$h('a'), $h('b'), $h('c', 'low')], ['a']), 'key'));
    foreach ([[$h('a')], array_map($h, ['a', 'b', 'c', 'd', 'e'])] as $liste) {
        wahr(strlen($sender::encrypt($sender::message($liste, '0000-1111'), $schluessel)) < 3500, 'passt in die 4 KB von Apple');
    }
    wahr(!$sender::isEnabled(), 'ohne eingetragenen Versanddienst aus');
    gleich(1, preg_match($sender::DEVICE, str_repeat('0a', 32)));
    gleich(0, preg_match($sender::DEVICE, 'https://example.com'));
});
pruefe('Protokollsuche: neueste zuerst, ohne Groß/Klein, begrenzt, ohne Steuerzeichen', static function (): void {
    $datei = (string) tempnam(sys_get_temp_dir(), 'sv');
    file_put_contents($datei, "eins Timeout\nzwei\ndrei TIMEOUT\x1b[31m\nvier timeout\n");
    [$zeilen, $mehr] = \Sernuvio\Core\LogSearch::grep($datei, 'timeout', 2);
    gleich(['vier timeout', 'drei TIMEOUT[31m'], $zeilen);
    wahr($mehr, 'es gab mehr');
    gleich([[], false], \Sernuvio\Core\LogSearch::grep($datei, 'fehlt', 2));
    unlink($datei);
});
pruefe('Terminal der App: gesperrt, bis das Gerät freigegeben ist', static function (): void {
    $api = new \Sernuvio\Controllers\ApiController();
    $feld = new \ReflectionProperty($api, 'token');
    $darf = new \ReflectionMethod($api, 'terminalAllowed');
    $frei = ['kind' => 'app', 'scope' => 'write', 'terminal' => 1];
    foreach ([[$frei, true], [['terminal' => 0] + $frei, false], [['scope' => 'read'] + $frei, false],
        [['kind' => 'manual'] + $frei, false], [[], false]] as [$token, $soll]) {
        $feld->setValue($api, $token);
        gleich($soll, $darf->invoke($api), json_encode($token));
    }
    // Die App-Brücke darf die Freigabe nicht erreichen, sonst gäbe die App sie sich selbst
    $quelle = (string) file_get_contents(__DIR__ . '/../src/Core/AppBridge.php') . file_get_contents(__DIR__ . '/../src/Core/AppAccountScreens.php');
    wahr(!str_contains($quelle, 'api-tokens'), 'Freigabe nur im Browser');
});
pruefe('Web-Einrichtung: Angaben werden geprüft und zu Schaltern', static function (): void {
    $fakten = ['hostname' => 'server1.example.de', 'apt' => true, 'public_ips' => ['203.0.113.10'], 'ports' => [22, 9000], 'setup_port' => 8444];
    $dns = static fn (string $name): array => ['spiele.example.de' => ['203.0.113.10'], 'wings.example.de' => ['198.51.100.9']][$name] ?? [];
    $a = \Sernuvio\Core\WebSetup::defaults($fakten);
    gleich('spiele.example.de', $a['game_host'], 'Vorschlag aus dem Servernamen');
    gleich('', \Sernuvio\Core\WebSetup::defaults(['hostname' => 'debian'])['game_host'], 'ohne Domain kein Vorschlag');
    $schritt = static function (string $name, array $eingabe) use (&$a, $fakten, $dns): array {
        [$neu, $fehler] = \Sernuvio\Core\WebSetup::apply($name, $a, $eingabe, $fakten, $dns);
        if ($fehler === []) {
            $a = $neu;
        }
        ksort($fehler);

        return $fehler;
    };
    $konto = ['admin_name' => 'Test', 'admin_email' => 'test@example.test', 'admin_password' => 'geheim-1234567', 'admin_password_repeat' => 'geheim-1234567'];
    gleich(['admin_password_repeat' => 'setup.error_password_repeat'], $schritt('account', ['admin_password_repeat' => 'x'] + $konto));
    gleich(['admin_email' => 'setup.error_email'], $schritt('account', ['admin_email' => "a@b.de\n--x"] + $konto));
    gleich([], $schritt('account', $konto));
    foreach (['8444', '9000', '80', '8443;x'] as $port) {
        wahr(isset($schritt('server', ['panel_port' => $port])['panel_port']), 'Port ' . $port);
    }
    foreach (['203.0.113.10', 'server', 'a..de', '-x.de', 'a.de; reboot', '$(id).de'] as $name) {
        wahr(isset($schritt('server', ['panel_port' => '8443', 'server_name' => $name])['server_name']), 'Name ' . $name);
    }
    gleich([], $schritt('server', ['panel_mode' => 'host', 'panel_host' => 'Panel.example.de', 'webserver' => 'apache']));
    gleich(['ignore' => 'setup.error_ignore'], $schritt('services', ['ignore' => '10.0.0.0/33']));
    $db = ['database' => 'external', 'db_host' => 'db.example.de', 'db_port' => '3306', 'db_user' => 'sernuvio', 'db_password' => "a'b"];
    gleich(['db_user' => 'setup.error_db_user'], $schritt('services', ['db_user' => 'root'] + $db));
    gleich([], $schritt('services', $db + ['webmail' => '1', 'auto_updates' => '1', 'docker' => '1']));
    wahr(!$a['webmail'] && !$a['auto_updates'], 'abhängige Dienste fallen mit weg');
    $spiele = ['game_panel' => '1', 'game_node' => '1'];
    gleich(['node_host' => 'setup.error_dns'], $schritt('games', $spiele), 'Wings zeigt woandershin');
    gleich(['game_host' => 'setup.error_hostname_used'], $schritt('games', ['game_panel' => '1', 'game_host' => 'panel.example.de']));
    gleich([], $schritt('games', $spiele + ['dns_anyway' => '1']));

    // „Prüfen“: Stufe und Meldung je Lage
    $pruefen = static function (array $fakten, array $vier, array $sechs = [], array $antwort = [], bool $netz = true) use ($a): array {
        $aus = \Sernuvio\Core\WebSetup::gameChecks($antwort + $a, $fakten + ['public_ips' => ['203.0.113.10'], 'memory' => 8 * 1024 ** 3, 'disk' => 50 * 1024 ** 3],
            static fn (string $name, bool $v6): array => ($v6 ? $sechs : $vier)[$name] ?? [], static fn (string $host): bool => $netz);
        foreach ($aus as $p) {
            wahr(!str_contains(t($p['key'], $p['values']), ':name') && t($p['key']) !== $p['key'], 'Text zu ' . $p['key']);
        }

        return array_map(static fn (array $p): string => $p['state'] . ' ' . substr($p['key'], 12), $aus);
    };
    $gut = ['spiele.example.de' => ['8.8.8.8'], 'wings.example.de' => ['8.8.8.8']];
    $hier = ['public_ips' => ['8.8.8.8'], 'public_ips6' => ['2001:4860::1']];
    gleich(['ok dns_ok', 'ok dns_ok', 'ok ports_ok', 'ok size_ok', 'ok reach_ok'], $pruefen($hier, $gut, ['wings.example.de' => ['2001:4860:0::1']]), 'alles bereit');
    gleich(['fail no_dns', 'fail wrong_dns'], array_slice($pruefen(['public_ips' => ['1.1.1.1']], ['wings.example.de' => ['8.8.8.8']]), 0, 2), 'fehlt oder zeigt woandershin');
    gleich(['fail private_dns', 'warn nat_dns'], array_slice($pruefen(['public_ips' => []], ['spiele.example.de' => ['192.168.1.5']] + $gut), 0, 2), 'hinter NAT');
    wahr(in_array('fail ipv6', $pruefen($hier, $gut, ['spiele.example.de' => ['2606:4700::1']]), true), 'fremder AAAA-Eintrag');
    gleich(['ok dns_ok', 'ok dns_ok', 'fail ports_used', 'fail arch', 'warn container', 'warn memory', 'warn disk', 'fail reach'],
        $pruefen($hier + ['ports' => [22, 80, 8080], 'arch' => 'riscv64', 'container' => 'lxc', 'memory' => 1024 ** 3, 'disk' => 1024 ** 3], $gut, [], [], false), 'Server ungeeignet');
    gleich(['ok dns_ok', 'ok ports_ok', 'ok size_ok', 'ok reach_ok'], $pruefen($hier + ['ports' => [80, 8080], 'webserver_found' => true, 'container' => 'lxc'], $gut, [], ['game_node' => false]), 'ohne Spielhost zählt dessen Bedarf nicht');
    gleich([], $pruefen($hier, $gut, [], ['game_panel' => false]));

    $schalter = \Sernuvio\Core\WebSetup::flags($a);
    foreach (['--webserver=apache', '--panel-host=panel.example.de', '--without-webmail', '--without-hardening', '--with-docker', '--with-game-panel',
        '--game-connect', '--with-game-node', '--game-node-host=wings.example.de', '--game-panel-email=test@example.test'] as $erwartet) {
        wahr(in_array($erwartet, $schalter, true), $erwartet);
    }
    wahr(!str_contains(implode(' ', $schalter), "a'b") && !str_contains(implode(' ', $schalter), 'geheim'), 'Passwörter nie auf der Befehlszeile');
    gleich("a'b", \Sernuvio\Core\WebSetup::secrets($a)['SERNUVIO_SETUP_MYSQL_PASSWORD']);
    // Jeder Schalter muss in install.sh ankommen, sonst bricht der Lauf ab
    $installer = (string) file_get_contents(__DIR__ . '/../install.sh');
    $alle = array_merge($schalter, \Sernuvio\Core\WebSetup::flags(['admin_email' => '', 'server_name' => 'a.example.de', 'panel_mode' => 'port', 'database' => 'none',
        'hardening' => true, 'ignore' => '10.0.0.1', 'import' => false] + $a), \Sernuvio\Core\WebSetup::flags(['database' => 'local'] + $a));
    foreach ($alle as $eintrag) {
        wahr(preg_match('/^ {8}(--[a-z-]+\|)*' . preg_quote(preg_replace('/=.*/s', '=', $eintrag), '/') . '[*|)]/m', $installer) === 1, 'install.sh kennt ' . $eintrag);
    }
    [$ohne] = \Sernuvio\Core\WebSetup::apply('games', $a, ['skip' => '1'] + $spiele, $fakten, $dns);
    wahr(!str_contains(implode(' ', \Sernuvio\Core\WebSetup::flags($ohne)), 'game'), 'Überspringen');

    $log = "\n==> Pakete\n    ✓ nginx\n\n==> Mail\n    ✗ Postfix startet nicht\n    • Hinweis\n";
    gleich(['steps' => [['title' => 'Pakete', 'errors' => 0], ['title' => 'Mail', 'errors' => 1]], 'errors' => ['Postfix startet nicht'], 'notes' => ['Hinweis']],
        \Sernuvio\Core\WebSetup::progress($log));
});
pruefe('Panel-Update: Versionstext wird lesbar und bleibt harmlos', static function (): void {
    gleich('<p><strong>Beta</strong></p><h3 class="h6 mt-3 mb-1">Neu</h3><ul class="mb-2 ps-3"><li><strong>A.</strong> eins <code>x</code></li><li>zwei</li></ul><p>Ende &lt;b&gt;</p>',
        \Sernuvio\Core\PanelUpdate::notesHtml("**Beta**\r\n\r\n## Neu\n\n- **A.** eins `x`\n- zwei\n\n---\nEnde <b>"));
    gleich('', \Sernuvio\Core\PanelUpdate::notesHtml(" \n"));
});
pruefe('Paket: jede Datei aus deploy/ kommt mit', static function (): void {
    // Bis 0.29.1 fehlte sernuvio-sync-bridge@.service wegen des @ in jedem Paket, auch im Quellarchiv
    $wurzel = dirname(__DIR__);
    $dateien = array_values(array_filter(glob($wurzel . '/deploy/*'), is_file(...)));
    exec('bash -c ' . escapeshellarg('. "$0"; for f in "$@"; do release_path "$f" || echo "$f"; done') . ' ' . escapeshellarg($wurzel . '/deploy/release-paths.sh') . ' '
        . implode(' ', array_map(static fn (string $d): string => escapeshellarg('deploy/' . basename($d)), $dateien)), $fehlt);
    gleich([], $fehlt);
    exec('bash -c ' . escapeshellarg('. "$0"; release_path bin/demo.php || release_path resources/demo/stage/stage.php || release_path resources/demo/demo.js || echo draussen') . ' ' . escapeshellarg($wurzel . '/deploy/release-paths.sh'), $demo);
    gleich(['draussen'], $demo, 'Die Demo gehört nicht auf ein Panel');
    // 0.39.0 lehnte jedes Panel ab, das 0.38 als Update bekommen hatte: Dessen Liste nennt die Demo noch
    $frueher = ['bin/demo.php', 'resources/demo/DemoData.php', 'resources/demo/demo.js', 'src/Core/App.php', 'deploy/sernuvio-alt', 'public/assets/alt.svg'];
    $nie = ['config/app.php', 'storage/sernuvio.sqlite', 'storage/x.php', '../etc/passwd', 'src/../config/app.php', '/etc/passwd', 'bin', 'deploy/', 'src//x.php', 'config/app.local.php', '.env', 'public/.env', 'src/a b.php', 'plugins/x.php'];
    exec('bash -c ' . escapeshellarg('. "$0"; for f in "$@"; do release_path_before "$f" && echo "$f"; done; true') . ' ' . escapeshellarg($wurzel . '/deploy/release-paths.sh') . ' '
        . implode(' ', array_map(escapeshellarg(...), [...$frueher, ...$nie])), $erlaubt);
    gleich($frueher, $erlaubt, 'Dateien früherer Versionen');
    wahr(str_contains((string) file_get_contents($wurzel . '/deploy/apply-release.sh'), 'release_path_before "$file" || fail'), 'das Update benutzt diese Regel');
});
pruefe('Spieleserver: kein Platz bei Pterodactyl wird erklärt, Fehler sind rot', static function (): void {
    $f = \Sernuvio\Core\GameServerManager::deploymentProblem(...);
    $port = 'Das Panel hat abgelehnt: No allocations satisfying the requirements for automatic deployment were found.';
    wahr(str_contains((string) $f($port, '25565-25665', true), '25565-25665'), 'nennt den Bereich');
    gleich([t('games.error_full_customer'), t('games.error_no_nodes'), null], [$f($port, '1-2', false),
        $f('No nodes satisfying the requirements specified for automatic deployment could be found.', '', true), $f('The name field is required.', '', true)]);
    // „danger“ kennt partials/flash.php nicht und zeigte es als blauen Hinweis
    foreach (glob(__DIR__ . '/../src/{Controllers,Core}/*.php', GLOB_BRACE) as $datei) {
        preg_match_all("/Flash::set\\('([a-z]+)'/", (string) file_get_contents($datei), $m);
        gleich([], array_values(array_diff($m[1], ['success', 'error', 'info', 'output'])), basename($datei));
    }
});
pruefe('Stündliche Meldung: was, wann und wie sie aufhört', static function (): void {
    $r = \Sernuvio\Core\UsageReport::class;
    gleich('ubuntu 26.04', $r::os("NAME=\"Ubuntu\"\nVERSION_ID=\"26.04\"\nID=ubuntu\nID_LIKE=debian\n"));
    gleich(['debian 13', 'unknown', 'unknown'], [$r::os("ID=debian\nVERSION_ID=\"13\""), $r::os(''), $r::os('ID="$(id)"')]);
    // Kein weiteres Feld ohne Entscheidung: AGENTS.md, „Lizenz“
    gleich([['version', 'php', 'os', 'webserver', 'servers', 'websites', 'game_servers', 'vms'], $r::FIELDS], [$r::FIELDS, array_keys($r::payload())]);
    $a = \Sernuvio\Core\WebSetup::defaults([]);
    wahr($a['usage_report'], 'ab Werk an');
    $schritt = static fn (array $ein, array $fakten): array => \Sernuvio\Core\WebSetup::apply('services', $a, $ein + ['database' => 'none'], $fakten, static fn (): array => [])[0];
    wahr(in_array('--without-usage-report', \Sernuvio\Core\WebSetup::flags($schritt([], [])), true), 'abgewählt');
    wahr(!in_array('--without-usage-report', \Sernuvio\Core\WebSetup::flags($schritt(['usage_report' => '1'], [])), true), 'angewählt');
    wahr(!in_array('--without-usage-report', \Sernuvio\Core\WebSetup::flags($schritt([], ['installed' => true])), true), 'Reparieren ändert den Schalter nicht');
    wahr(str_contains((string) file_get_contents(__DIR__ . '/../install.sh'), '--without-usage-report) OHNE_MELDUNG=1'), 'install.sh kennt den Schalter');

    $wurzel = new ReflectionProperty(\Sernuvio\Core\App::class, 'root');
    $vorher = $wurzel->getValue();
    $tmp = sys_get_temp_dir() . '/sernuvio-meldung-' . bin2hex(random_bytes(4));
    mkdir($tmp . '/storage', 0700, true);
    $wurzel->setValue(null, $tmp);
    $gesendet = [];
    $antwort = true;
    $lauf = static function (int $t) use (&$gesendet, &$antwort, $r): int {
        $gesendet = [];
        $r::runIfDue($t, static function (array $d) use (&$gesendet, &$antwort): bool {
            $gesendet[] = $d;

            return $antwort;
        });

        return count($gesendet);
    };
    try {
        $t = 1_800_000_000;
        gleich([0, 0], [$lauf($t), $lauf($t + 3000)], 'erst Zeit zum Abschalten');
        $antwort = false;
        gleich(1, $lauf($t + 3600));
        $id = $gesendet[0]['id'];
        gleich(0, $lauf($t + 3700), 'nach einem Fehler nicht jede Minute');
        $antwort = true;
        gleich([1, $id], [$lauf($t + 7200), $gesendet[0]['id']], 'gleiche Kennung');
        gleich([0, 0, 1], [$lauf($t + 7200 + 1000), $lauf($t + 7200 + 3540), $lauf($t + 7200 + 3600)], 'einmal in der Stunde');
        // Eine ältere Fassung meldete weniger: das neue Feld erst nach der Zeit zum Abschalten, mit derselben Kennung
        $datei = $tmp . '/storage/usage-report.json';
        $stand = (string) file_get_contents($datei);
        file_put_contents($datei, json_encode(array_diff_key(json_decode($stand, true), ['fields' => 1])));
        $felder = static function () use (&$gesendet): array { return array_keys($gesendet[0] ?? []); };
        gleich([1, ['id', 'version', 'php', 'os', 'webserver']], [$lauf($t + 86400), $felder()], 'Bekanntes läuft weiter, das neue Feld noch nicht');
        gleich([0, 1, ['id', ...$r::FIELDS], $id], [$lauf($t + 86400 + 3000), $lauf($t + 86400 + 3600), $felder(), $gesendet[0]['id'] ?? null], 'neues Feld nach der Frist');
        file_put_contents($datei, $stand);
        $config = new ReflectionProperty(\Sernuvio\Core\App::class, 'config');
        $alt = $config->getValue();
        $config->setValue(null, ['usage_report' => ['enabled' => false]]);
        $jetzt = $t + 7200 + 3660;
        $antwort = false;
        gleich([1, ['id' => $id, 'off' => true], 0], [$lauf($jetzt), $gesendet[0], $lauf($jetzt + 60)], 'Abschalten meldet sich gleich ab');
        $antwort = true;
        gleich([1, 0], [$lauf($jetzt + 3600), $lauf($jetzt + 90000)], 'dann Ruhe');
        $config->setValue(null, $alt);
    } finally {
        $wurzel->setValue(null, $vorher);
        @unlink($tmp . '/storage/usage-report.json');
        rmdir($tmp . '/storage');
        rmdir($tmp);
    }
});
pruefe('Web-Einrichtung: eingerichteter Server wird zuerst geprüft', static function (): void {
    foreach (["server {\n    listen 8443 ssl;\n    listen [::]:8443 ssl;\n    server_name _;" => ['panel_mode' => 'port', 'panel_port' => '8443'],
        "Listen 443\n<VirtualHost *:443>\n    ServerName panel.example.de" => ['panel_mode' => 'host', 'panel_host' => 'panel.example.de'], '# leer' => []] as $vhost => $soll) {
        gleich($soll, \Sernuvio\Core\WebSetup::panelAddress($vhost));
    }
    // Ein fehlender Datenbankzugang wird nachgeholt, außer er wurde abgewählt
    foreach ([['Projekt: /opt/sernuvio', false, 'local'], ["Projekt: x\nDatenbank: ohne\n", false, 'none'], ["Datenbank: ohne\n", true, 'local'], ['', true, 'local']] as [$marke, $da, $soll]) {
        gleich($soll, \Sernuvio\Core\WebSetup::databaseChoice($marke, $da));
    }
    // Was fehlt, wird nicht ungefragt vorgewählt, und die Adresse der Oberfläche bleibt
    $fakten = ['installed' => true, 'current' => ['mail' => false, 'panel_mode' => 'keep', 'webserver' => 'apache', 'import' => false]];
    $a = \Sernuvio\Core\WebSetup::defaults($fakten);
    [$a, $fehler] = \Sernuvio\Core\WebSetup::apply('server', $a, ['webserver' => 'nginx', 'panel_mode' => 'host', 'panel_host' => 'x'], $fakten, static fn (): array => []);
    gleich([], $fehler);
    $schalter = \Sernuvio\Core\WebSetup::flags($a);
    foreach (['--no-panel', '--webserver=apache', '--without-mail', '--no-admin', '--no-import-websites'] as $s) {
        wahr(in_array($s, $schalter, true), $s);
    }
});
pruefe('Lizenz: was eine Bescheinigung wert ist', static function (): void {
    $t = 1_800_000_000;
    $tag = 86400;
    $b = ['type' => 'licensed', 'install_id' => 'i', 'fingerprint' => 'f', 'nonce' => 'n', 'issued_at' => $t, 'valid_until' => $t + 30 * $tag, 'lease_until' => $t + 14 * $tag];
    $wert = static function (?array $b, int $jetzt, string $id = 'i', string $server = 'f', int $seit = 0, int $fremd = 0): string {
        $s = \Sernuvio\Core\License::evaluate($b, $id, $server, $seit, $fremd, $jetzt);

        return $s['type'] . ($s['usable'] ? ' ja' : ' nein');
    };
    gleich('licensed ja', $wert($b, $t + $tag));
    gleich('unreachable nein', $wert($b, $t + 15 * $tag));
    gleich('expired nein', $wert(['valid_until' => $t + 5 * $tag, 'lease_until' => $t + 5 * $tag] + $b, $t + 6 * $tag));
    gleich('trial_expired nein', $wert(['type' => 'trial', 'valid_until' => $t + $tag, 'lease_until' => $t + $tag] + $b, $t + $tag));
    gleich('moved nein', $wert(['type' => 'moved'] + $b, $t));
    gleich('clock nein', $wert($b, $t - $tag));
    gleich('pending ja', $wert(null, $t, seit: $t - $tag));
    gleich('unreachable nein', $wert(null, $t, seit: $t - 8 * $tag));
    gleich('unreachable nein', $wert(null, $t, seit: $t + 8 * $tag), 'Beginn in der Zukunft');
    gleich('pending ja', $wert($b, $t, id: 'andere', seit: $t));
    // Kopierte Datei auf fremdem Server: eine Stunde für die Übernahme im Verbund, dann Schluss
    gleich('licensed ja', $wert($b, $t, server: 'g'));
    gleich('unreachable nein', $wert($b, $t + 7200, server: 'g', fremd: $t));
});
pruefe('Lizenz: Unterschrift', static function (): void {
    $paar = sodium_crypto_sign_keypair();
    $offen = base64_encode(sodium_crypto_sign_publickey($paar));
    $text = json_encode(['type' => 'licensed', 'install_id' => 'i', 'fingerprint' => 'f', 'nonce' => 'n', 'issued_at' => 1, 'valid_until' => 0, 'lease_until' => 2]);
    $sig = base64_encode(sodium_crypto_sign_detached(\Sernuvio\Core\License::CONTEXT . $text, sodium_crypto_sign_secretkey($paar)));
    gleich('licensed', \Sernuvio\Core\License::verify(base64_encode($text), $sig, $offen)['type'] ?? null);
    gleich(null, \Sernuvio\Core\License::verify(base64_encode($text . ' '), $sig, $offen));
    gleich(null, \Sernuvio\Core\License::verify(base64_encode($text), $sig));
    gleich(null, \Sernuvio\Core\License::verify('', '', $offen));
});
pruefe('Lizenz: Open Source ist ab Werk unbegrenzt und fragt niemanden', static function (): void {
    $s = \Sernuvio\Core\License::state();
    gleich(['opensource', true, 0], [$s['type'], $s['usable'], $s['until']]);
    wahr(\Sernuvio\Core\License::permits('/websites'), 'Schreiben erlaubt');
    gleich(false, \Sernuvio\Core\License::refreshIfDue(time()));
    \Sernuvio\Core\License::guard();
    wahr(!str_contains((string) file_get_contents(__DIR__ . '/../config/app.php'), "'required' =>"), 'nicht eingeschaltet');
    wahr(!str_contains((string) file_get_contents(__DIR__ . '/../deploy/sernuvio-apply'), 'license/state.json'), 'Helfer fragt nicht nach einer Lizenz');
    wahr(str_contains((string) file_get_contents(__DIR__ . '/../LICENSE'), 'GNU AFFERO GENERAL PUBLIC LICENSE'), 'Lizenztext liegt bei');
    wahr(str_contains((string) file_get_contents(__DIR__ . '/../NOTICE'), \Sernuvio\Core\License::COPYRIGHT), 'NOTICE nennt den Urheber');
    foreach (['rollout.sh', 'deploy/release-paths.sh', 'install.sh'] as $v) {
        wahr(preg_match('/LICENSE[ |]NOTICE/', (string) file_get_contents(__DIR__ . '/../' . $v)) === 1, 'NOTICE reist mit: ' . $v);
    }
    foreach (['templates/partials/sidebar.php', 'templates/layout-plain.php'] as $v) {
        wahr(str_contains((string) file_get_contents(__DIR__ . '/../' . $v), 'License::source()'), $v);
        wahr(str_contains((string) file_get_contents(__DIR__ . '/../' . $v), 'License::COPYRIGHT'), $v . ' nennt den Urheber');
    }
});
pruefe('Lizenz: Texte zu jedem Stand', static function (): void {
    $de = require __DIR__ . '/../lang/de.php';
    foreach (['opensource', 'node', 'trial', 'licensed', 'pending', 'trial_expired', 'expired', 'unreachable', 'moved', 'revoked', 'unknown_key', 'too_many_moves', 'clock'] as $typ) {
        wahr(isset($de['license.type.' . $typ], $de['license.text.' . $typ]), $typ);
    }
    foreach (['trial', 'trial_expired', 'expired', 'moved', 'revoked', 'unknown_key', 'too_many_moves'] as $typ) {
        wahr(isset($de['license.error.' . $typ]), $typ);
    }
});
pruefe('Lizenz: was ohne gültige Lizenz offen bleibt', static function (): void {
    $muster = (new ReflectionClass(\Sernuvio\Core\License::class))->getConstant('ALLOWED');
    foreach (['/logout', '/account/password', '/settings/license', '/settings/license/check', '/settings/update/upgrade', '/settings/system/ssh', '/websites/4/backups', '/users/3/password'] as $p) {
        gleich(1, preg_match($muster, $p), $p);
    }
    foreach (['/websites', '/websites/4/settings', '/websites/4/backups/3/restore', '/users', '/users/3/plan', '/settings/options', '/accounts', '/settings/licensex'] as $p) {
        gleich(0, preg_match($muster, $p), $p);
    }
});
pruefe('Spieleserver mit einem Klick: wann, und nur vom eigenen Panel aus', static function (): void {
    $g = \Sernuvio\Core\GameSetup::class;
    $u = \Sernuvio\Core\UpdateManager::class;
    gleich($g::NEW, $g::decide(false, false, false, true));
    gleich($g::NEW, $g::decide(false, true, false, true), 'abgebrochener Lauf');
    gleich($g::NODE, $g::decide(true, true, false, true), 'nur der Spielhost fehlt');
    gleich($g::NONE, $g::decide(true, false, false, true), 'Pterodactyl läuft anderswo');
    gleich($g::NONE, $g::decide(true, true, true, true), 'alles da');
    gleich($g::NONE, $g::decide(false, false, false, false), 'ohne apt');
    wahr(!in_array($u::ACTION_GAMES, $u::ACTIONS, true), 'ein Hauptserver kann es auf Hosting-Servern nicht auslösen');
    wahr(!\Sernuvio\Core\AppBridge::allows('POST', '/games/setup'), 'nicht in der App');
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-update');
    $install = (string) file_get_contents(__DIR__ . '/../install.sh');
    preg_match_all("/'(--[a-z-]+=?)'/", substr($helfer, (int) strpos($helfer, 'function gameFlags')), $schalter);
    wahr(count($schalter[1]) >= 9, 'Schalter gefunden');
    foreach ($schalter[1] as $s) {
        wahr(preg_match('/^        (?:-\w\|)?' . $s . (str_ends_with($s, '=') ? '\*' : '') . '(?:\|[^)]*)?\)/m', $install) === 1, 'install.sh kennt ' . $s);
    }
});
pruefe('Eggs: einlesen, vergleichen, GitHub-Links und Ergebnis', static function (): void {
    $g = \Sernuvio\Core\GameEggs::class;
    $egg = static fn (string $name, array $mehr = []): string => (string) json_encode($mehr + ['meta' => ['version' => 'PTDL_v2'], 'name' => $name, 'author' => 'a@example.test',
        'exported_at' => '2026-01-01T00:00:00+00:00', 'docker_images' => ['x' => 'x/y:1'], 'startup' => './run', 'variables' => [['env_variable' => 'A']]]);
    foreach (['pelican' => ['meta' => ['version' => 'PLCN_v3']], 'format' => ['meta' => ['version' => 'X']], 'author' => ['author' => 'niemand'], 'broken' => ['variables' => null],
        '' => []] as $grund => $mehr) {
        gleich($grund, $g::read($egg('E', $mehr))['reason'] ?? null, 'Grund ' . $grund);
    }
    gleich('broken', $g::read($egg('E', ['docker_images' => []]))['reason'], 'ohne Image');
    gleich('', $g::read($egg('E', ['docker_images' => null, 'image' => 'x', 'meta' => ['version' => 'PTDL_v1']]))['reason'], 'altes Format');
    gleich('', $g::read("\xEF\xBB\xBF" . $egg('E'))['reason'], 'mit BOM');
    foreach (['kein json', '[]', '{"a":1}', '3', '{"meta":"x"}'] as $anderes) {
        gleich(null, $g::read($anderes), $anderes);
    }
    $nests = $g::slim([['id' => 1, 'name' => 'Minecraft', 'relationships' => ['servers' => ['data' => [['attributes' => ['egg' => 7]]]],
        'eggs' => ['data' => [['attributes' => ['id' => 6, 'name' => 'Paper', 'author' => 'b@example.test']], ['attributes' => ['id' => 7, 'name' => 'PAPER', 'author' => 'a@example.test', 'script' => ['install' => 'lang']]]]]]]]);
    gleich([0, 1], array_column($nests[0]['eggs'], 'servers'));
    $plan = $g::plan(['a.json' => $egg('Neu'), 'kopie.json' => $egg('Neu'), 'alt.json' => $egg('Neu', ['exported_at' => '2020-01-01T00:00:00+00:00']), 'p.json' => $egg('paper'),
        'x.json' => '{}', 'y.json' => $egg('Neu', ['meta' => ['version' => 'PLCN_v1']])], $nests);
    gleich(['new', 'exists', 'double', 'invalid'], array_column($plan['items'], 'state'));
    gleich([1, 7], [$plan['ignored'], $plan['items'][1]['egg']], 'derselbe Autor gewinnt');

    gleich(['url' => 'https://codeload.github.com/o/r/zip/HEAD', 'folder' => '', 'file' => ''], $g::source('https://github.com/o/r.git'));
    gleich(['url' => 'https://codeload.github.com/o/r/zip/main', 'folder' => 'a b/c', 'file' => ''], $g::source('https://github.com/o/r/tree/main/a%20b/c?x=1'));
    gleich(['url' => 'https://raw.githubusercontent.com/o/r/main/a/egg.json', 'folder' => '', 'file' => 'egg.json'], $g::source('https://github.com/o/r/blob/main/a/egg.json'));
    gleich($g::source('https://github.com/o/r/blob/main/a/egg.json'), $g::source('https://raw.githubusercontent.com/o/r/refs/heads/main/a/egg.json'));
    foreach (['http://github.com/o/r', 'https://github.com/o', 'https://example.test/o/r', 'https://github.com/o/../x', 'https://github.com@example.test/o/r', 'https://github.com/o/r/tree/main/../../x',
        'https://github.com/o/r/tree/main/%2e%2e/x', 'https://github.com/o/r/blob/main'] as $link) {
        $abgelehnt = false;
        try {
            $g::source($link);
        } catch (RuntimeException) {
            $abgelehnt = true;
        }
        wahr($abgelehnt, $link);
    }

    $tmp = tempnam(sys_get_temp_dir(), 'egg');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    foreach (['r-main/a/egg.json' => $egg('A'), 'r-main/b/egg.json' => $egg('B'), 'r-main/ab.json' => $egg('C'), 'r-main/a/liesmich.txt' => 'x', '__MACOSX/a.json' => 'x'] as $name => $inhalt) {
        $zip->addFromString($name, $inhalt);
    }
    $zip->close();
    gleich(['a/egg.json'], array_keys($g::unzip($tmp, 'a', true)));
    gleich(3, count($g::open($tmp, 'x.zip')));
    file_put_contents($tmp, json_encode(['sernuvio-eggs' => ['1.json' => $egg('A'), '2.json' => $egg('B'), 'x' => []]]));
    gleich(['1.json', '2.json'], array_keys($g::open($tmp, 'eggs.json')));
    unlink($tmp);
    gleich(['added' => 2, 'updated' => 1, 'deleted' => 0, 'failed' => ['C: Grund']], $g::result("Auftrag\n[neu] A\n[neu] B\n[ersetzt] D\n[fehler] C: Grund\n"));

    wahr(!in_array(\Sernuvio\Core\UpdateManager::ACTION_EGGS, \Sernuvio\Core\UpdateManager::ACTIONS, true), 'nicht über den Hauptserver');
    wahr(\Sernuvio\Core\AppBridge::allows('GET', '/games/eggs') && !\Sernuvio\Core\AppBridge::allows('POST', '/games/eggs/import'), 'App: nur ansehen');
    $de = require __DIR__ . '/../lang/de.php';
    foreach (['new', 'exists', 'double', 'invalid'] as $s) {
        wahr(isset($de['eggs.state_' . $s]), $s);
    }
    foreach (['pelican', 'format', 'size', 'name', 'author', 'broken'] as $s) {
        wahr(isset($de['eggs.reason_' . $s]), $s);
    }
});
pruefe('Durchgang abbrechen: wartend sofort, laufend über den Helfer', static function (): void {
    $u = \Sernuvio\Core\UpdateManager::class;
    $cfg = new \ReflectionProperty(\Sernuvio\Core\App::class, 'config');
    $alt = $cfg->isInitialized() ? $cfg->getValue() : null;
    $tmp = sys_get_temp_dir() . '/sv-cancel-' . bin2hex(random_bytes(4));
    mkdir($tmp);
    $cfg->setValue(null, ['update' => ['enabled' => true, 'jobs_dir' => $tmp, 'command' => 'true']] + (array) $alt);
    try {
        $m = new $u();
        gleich(false, $m->cancel(), 'nichts da');
        $id = $m->createJob($u::ACTION_CHECK);
        wahr($m->busy() && $m->cancel() && !$m->busy(), 'wartender Auftrag ist sofort weg');
        gleich([$u::JOB_FAILED, false], [$m->jobs(1)[0]['status'], $m->jobs(1)[0]['cancelling']]);
        file_put_contents($tmp . '/29991231-000000-00000a.json', '{"action":"upgrade"}');
        touch($tmp . '/29991231-000000-00000a.running');
        wahr($m->cancel() && is_file($tmp . '/29991231-000000-00000a.cancel') && $m->jobs(1)[0]['cancelling'], 'laufender bekommt den Wunsch');
        wahr($m->busy(), 'und gilt weiter als laufend, bis der Helfer ihn beendet hat');
        touch($tmp . '/29991231-000000-00000a.cancel', time() - 300);
        clearstatcache();
        gleich(false, $m->jobs(1)[0]['cancelling'], 'nach drei Minuten noch einmal möglich');
        wahr(\Sernuvio\Core\AppBridge::allows('POST', '/settings/update/cancel'), 'auch in der App');
        wahr(!in_array($u::CANCEL, $u::ACTIONS, true), 'kein Auftrag');
        wahr(str_contains((string) file_get_contents(__DIR__ . '/../templates/settings/update.php'), 'data-sv-poll'), 'die Seite sieht selbst nach');
    } finally {
        array_map('unlink', glob($tmp . '/*') ?: []);
        rmdir($tmp);
        if ($alt !== null) {
            $cfg->setValue(null, $alt);
        }
    }
});
pruefe('Panel-Update: nur unterschriebene Angaben zählen', static function (): void {
    $paar = sodium_crypto_sign_keypair();
    $offen = base64_encode(sodium_crypto_sign_publickey($paar));
    $m = json_encode(['version' => '1.2.3']);
    $huelle = static fn (string $text, string $unterschrieben): string => (string) json_encode(['manifest' => base64_encode($text),
        'signature' => base64_encode(sodium_crypto_sign_detached(\Sernuvio\Core\PanelUpdate::CONTEXT . $unterschrieben, sodium_crypto_sign_secretkey($paar)))]);
    gleich('1.2.3', \Sernuvio\Core\PanelUpdate::verify($huelle($m, $m), $offen)['version'] ?? null);
    gleich(null, \Sernuvio\Core\PanelUpdate::verify($huelle(str_replace('1.2.3', '9.9.9', $m), $m), $offen));
    gleich(null, \Sernuvio\Core\PanelUpdate::verify($huelle($m, $m)), 'fremder Schlüssel');
    gleich(null, \Sernuvio\Core\PanelUpdate::verify('kein json', $offen));
    $helfer = (string) file_get_contents(__DIR__ . '/../deploy/sernuvio-update');
    wahr(str_contains($helfer, "RELEASE_KEY = '" . \Sernuvio\Core\PanelUpdate::PUBLIC_KEY . "'"), 'gleicher Schlüssel im Helfer');
    wahr(preg_match('/^\d+\.\d+\.\d+$/D', \Sernuvio\Core\Version::NUMBER) === 1, 'Form der Version');
});
pruefe('Panel-Update von selbst: einmal je Nacht, höchstens dreimal, mit Meldung', static function (): void {
    $p = \Sernuvio\Core\PanelUpdate::class;
    $root = new \ReflectionProperty(\Sernuvio\Core\App::class, 'root');
    $alt = $root->isInitialized() ? $root->getValue() : null;
    $tmp = sys_get_temp_dir() . '/sv-auto-' . bin2hex(random_bytes(4));
    mkdir($tmp . '/storage', 0700, true);
    $root->setValue(null, $tmp);
    try {
        $t = strtotime('2026-12-26 12:00:00 UTC');
        $termin = $p::slot($t);
        wahr($termin > $t && $termin <= $t + 86400 && $p::slot($termin) > $termin + 80000, 'nächste Nacht, danach die übernächste');
        $starts = 0;
        $post = [];
        $lage = ['current' => '1.0.0', 'latest' => '1.1.0', 'available' => true];
        $job = [\Sernuvio\Core\UpdateManager::JOB_RUNNING, ''];
        $wartet = $an = false;
        $lauf = static function (int $zeit) use (&$starts, &$post, &$lage, &$job, &$wartet, &$an, $p): int {
            $vorher = $starts;
            $p::autoIfDue($zeit, ['status' => $lage, 'enabled' => $an, 'wait' => static function () use (&$wartet): bool { return $wartet; },
                'start' => static function () use (&$starts): array { $starts++; return ['a' . $starts, []]; },
                'job' => static function () use (&$job): array { return $job; },
                'notify' => static function (bool $gut, string $v, string $d) use (&$post): void { $post[] = [$gut, $v, $d]; }]);

            return $starts - $vorher;
        };
        gleich([0, 0], [$lauf($t), $lauf($termin + 1)], 'abgeschaltet');
        $an = true;
        gleich([0, 0], [$lauf($t), $lauf($termin - 60)], 'erst nachts');
        $wartet = true;
        gleich(0, $lauf($termin + 60), 'nicht während einer Sicherung');
        $wartet = false;
        gleich([1, 0], [$lauf($termin + 120), $lauf($termin + 180)], 'ein Start, dann warten');
        $job = [\Sernuvio\Core\UpdateManager::JOB_FAILED, 'Prüfsumme'];
        $lauf($termin + 240);
        gleich([[false, '1.1.0', 'Prüfsumme']], $post);
        gleich([0, 1], [$lauf($termin + 300), $lauf($termin + 86400 + 120)], 'nächster Versuch erst in der Nacht darauf');
        $lauf($termin + 86400 + 180);
        gleich(1, $lauf($termin + 2 * 86400 + 120));
        $lauf($termin + 2 * 86400 + 180);
        gleich([0, 3], [$lauf($termin + 5 * 86400), count($post)], 'nach drei Versuchen Schluss');
        $lage['latest'] = '1.2.0';
        $t2 = $termin + 6 * 86400;
        gleich([0, 1], [$lauf($t2), $lauf($p::slot($t2) + 5)], 'neue Version, neuer Anlauf; auch nachgeholt');
        $job = [\Sernuvio\Core\UpdateManager::JOB_DONE, ''];
        $lauf($p::slot($t2) + 60);
        gleich(3, count($post), 'der laufende Durchgang kennt noch die alte Version');
        $lage = ['current' => '1.2.0', 'latest' => '1.2.0', 'available' => false];
        $lauf($p::slot($t2) + 120);
        gleich([true, '1.2.0', ''], $post[3] ?? null);
        $lauf($p::slot($t2) + 180);
        gleich([], json_decode((string) file_get_contents($tmp . '/storage/panel-update.json'), true)['auto'], 'aufgeräumt');
    } finally {
        array_map('unlink', glob($tmp . '/storage/*') ?: []);
        rmdir($tmp . '/storage');
        rmdir($tmp);
        $root->setValue(null, $alt ?? dirname(__DIR__));
    }
});
pruefe('Flussbild: Dienste zuordnen, Platz verteilen, nichts doppelt', static function (): void {
    $f = \Sernuvio\Core\ResourceFlow::class;
    $konto = 'svs_' . str_repeat('a1', 10);
    foreach (["sernuvio-$konto.slice" => ['websites', "account:$konto"], "sernuvio-site-$konto.service" => ['websites', "account:$konto"], 'php8.4-fpm.service' => ['websites', 'php'],
        'mariadb.service' => ['databases', 'MySQL / MariaDB'], 'postgresql@17-main.service' => ['databases', 'PostgreSQL'], 'postfix@-.service' => ['mail', 'Postfix'],
        'sernuvio-steam-7.service' => ['games', 'steam:7'], 'lxc.payload.sv3' => ['vms', 'vm:3'], 'incus.service' => ['vms', 'Incus'], 'docker-ab12.scope' => ['containers', 'containers'],
        'nginx.service' => ['panel', 'nginx'], 'ssh.service' => ['system', '']] as $dienst => $soll) {
        gleich($soll, $f::classify($dienst), $dienst);
    }
    gleich(['games', 'containers'], $f::classify('docker-ab12.scope', true), 'Container auf einem Spielhost');

    $sites = [['id' => 1, 'hosting_server_id' => null, 'disk_bytes' => 100, 'db_bytes' => 40, 'backup_bytes' => 300], ['id' => 2, 'hosting_server_id' => 5, 'disk_bytes' => 999, 'db_bytes' => 999, 'backup_bytes' => 999]];
    $platz = $f::disk($sites, ['mail' => ['dev' => 7, 'bytes' => 50], 'mysql' => ['dev' => 7, 'bytes' => 60], 'vms' => ['dev' => 8, 'bytes' => 1000], 'steam' => ['dev' => 7, 'bytes' => 30, 'items' => ['3' => 30]]], 7);
    gleich(['site:1' => 40.0, 'other' => 20.0], $platz['databases'], 'Datenbanken der Webseiten stecken schon im Ordner');
    wahr(!isset($platz['vms']), 'andere Platte zählt hier nicht');
    gleich(['site:1' => 100.0], $platz['websites'], 'Webseite auf einem Knoten zählt hier nicht');
    $b = $f::build($platz, 600, ['site:1' => ['Café', '/websites/1']]);
    gleich(600.0, $b['total']);
    gleich(['backups', 'websites', 'databases', 'mail', 'games', 'system'], array_column($b['groups'], 'key'));
    gleich(60.0, end($b['groups'])['value'], 'Rest');
    gleich(600.0, (float) array_sum(array_column($b['groups'], 'value')));
    gleich(540.0, $f::build($platz, 100, [])['total'], 'Messungen verschiedener Zeit: nie ein negativer Rest');
    $viele = $f::build(['websites' => array_fill_keys(array_map(static fn (int $i): string => "site:$i", range(1, 9)), 10.0)], 0, []);
    gleich([5, 50.0], [count($viele['groups'][0]['items']), $viele['groups'][0]['items'][4]['value']], 'vier einzeln, der Rest gebündelt');

    foreach ([true, false] as $rechts) {
        $l = \Sernuvio\Core\Sankey::layout([...$b['groups'], ...$viele['groups']], 690, 300, 24, $rechts);
        $mitte = $seite = -1.0;
        foreach ($l['groups'] as $g) {
            wahr($g['y'] + $g['h'] / 2 - 12 >= $mitte - 0.01, 'Schrift der Bereiche überlappt');
            $mitte = $g['y'] + $g['h'] / 2 + 12;
            foreach ($g['rows'] as $r) {
                wahr($r['y'] + $r['h'] / 2 - 12 >= $seite - 0.01, 'Schrift der Verbraucher überlappt');
                $seite = $r['y'] + $r['h'] / 2 + 12;
            }
        }
        wahr(max($mitte, $seite) <= $l['height'] + 0.01, 'passt in das Bild');
    }
    $html = \Sernuvio\Core\Sankey::render([['key' => 'mail', 'value' => 1.0, 'items' => [['name' => '<b>x', 'url' => '/a"b', 'value' => 1.0]]]], 1.0, static fn (float $v): string => '1');
    gleich([[], ['x']], array_map(static fn (string $url): array => array_column($f::build(['vms' => ['Incus' => 5.0]], 0, ['Incus' => ['x', $url]])['groups'][0]['items'], 'name'), ['', '/vms/1']), 'ein Eintrag ohne Seite');
    wahr(!str_contains($html, '<b>x') && str_contains($html, '&lt;b&gt;x') && !str_contains($html, '/a"b'), 'Namen werden maskiert');
    $texte = require __DIR__ . '/../lang/de.php';
    $css = (string) file_get_contents(__DIR__ . '/../public/assets/app.css');
    foreach ($f::GROUPS as $g) {
        wahr(isset($texte['flow.group_' . $g]) && substr_count($css, '.sv-flow-' . $g . ' {') === 2, 'Text und Farben ' . $g);
    }
});
pruefe('Flussbild: Messung aus cgroups und Helfer', static function (): void {
    $f = \Sernuvio\Core\ResourceFlow::class;
    $tmp = (string) realpath(sys_get_temp_dir()) . '/sv-flow-' . bin2hex(random_bytes(4));
    $leg = static function (string $pfad, string $inhalt) use ($tmp): void {
        is_dir(dirname($tmp . $pfad)) || mkdir(dirname($tmp . $pfad), 0755, true);
        file_put_contents($tmp . $pfad, $inhalt);
    };
    try {
        $leg('/cg/system.slice/nginx.service/memory.stat', "anon 1000\nfile 99999\nshmem 24\n");
        $leg('/cg/system.slice/nginx.service/cpu.stat', "usage_usec 5000000\n");
        $leg('/cg/system.slice/system-postfix.slice/postfix@-.service/memory.stat', "anon 7\n");
        $konto = 'sernuvio-svs_' . str_repeat('0f', 10) . '.slice';
        $leg('/cg/sernuvio.slice/' . $konto . '/memory.stat', "anon 50\n");
        $leg('/cg/sernuvio.slice/' . $konto . '/sernuvio-node-x.service/memory.stat', "anon 50\n");
        $u = $f::units($tmp . '/cg');
        gleich(['memory' => 1024, 'cpu' => 5000000], $u['nginx.service'], 'ohne Dateicache');
        gleich([7, 50, 3], [$u['postfix@-.service']['memory'], $u[$konto]['memory'], count($u)], 'Dienste einer Webseite zählen nur einmal');
        gleich([], $f::units($tmp . '/fehlt'));

        $leg('/r/var/vmail/a/mail', str_repeat('x', 50000));
        $leg('/r/var/lib/sernuvio-steam/3/spiel', str_repeat('x', 90000));
        $leg('/r/var/lib/sernuvio-steam/fremd/spiel', str_repeat('x', 90000));
        $helfer = dirname(__DIR__) . '/deploy/sernuvio-usage';
        $p = proc_open([PHP_BINARY, $helfer], [1 => ['pipe', 'w']], $r, null, ['SERNUVIO_USAGE_TEST' => $tmp . '/r']);
        $d = json_decode((string) stream_get_contents($r[1]), true);
        proc_close($p);
        gleich(['mail', 'steam'], array_keys($d));
        gleich([3], array_keys($d['steam']['items']), 'nur Nummern');
        wahr($d['mail']['bytes'] >= 49152 && $d['mail']['bytes'] < 200000 && $d['steam']['bytes'] === $d['steam']['items'][3], 'Größen');
        $p = proc_open([PHP_BINARY, $helfer, '/etc'], [2 => ['pipe', 'w']], $r);
        stream_get_contents($r[2]);
        gleich(2, proc_close($p), 'keine Argumente');
    } finally {
        exec('rm -rf ' . escapeshellarg($tmp));
    }
});
pruefe('Paket tauscht jeden installierten Helfer aus', static function (): void {
    $install = (string) file_get_contents(__DIR__ . '/../install.sh');
    preg_match('/^HELFER=\(([^)]+)\)/m', $install, $soll);
    // Der Installer zählt die Zeilen der sudo-Regel gegen diese Liste und spielt sie sonst nicht ein
    preg_match_all('#NOPASSWD: /usr/local/sbin/(\S+)#', (string) file_get_contents(__DIR__ . '/../deploy/sernuvio.sudoers'), $regeln);
    $eigene = explode(' ', $soll[1]);
    sort($eigene);
    sort($regeln[1]);
    gleich($regeln[1], $eigene, 'sudo-Regel und HELFER');
    preg_match('/^HELFER_INTERN=\(([^)]+)\)/m', $install, $intern);
    $soll[1] .= ' ' . $intern[1];
    preg_match('/^for helper in (.+); do/m', (string) file_get_contents(__DIR__ . '/../deploy/apply-release.sh'), $ist);
    gleich([], array_values(array_diff(explode(' ', $soll[1]), explode(' ', $ist[1]))));
});
pruefe('Routen: jede führt zu einer vorhandenen Methode', static function (): void {
    $router = new class {
        /** @var list<array{0: string, 1: string}> */
        public array $ziele = [];
        public function __call(string $art, array $angaben): void
        {
            foreach ($angaben as $a) {
                is_array($a) && isset($a[0], $a[1]) && is_string($a[0]) && $this->ziele[] = $a;
            }
        }
    };
    (static function () use ($router): void {
        $laden = require __DIR__ . '/../config/routes.php';
        is_callable($laden) && $laden($router);
    })();
    wahr(count($router->ziele) > 200, 'Routen gelesen: ' . count($router->ziele));
    gleich([], array_values(array_unique(array_map(static fn (array $z): string => implode('::', $z), array_filter($router->ziele, static fn (array $z): bool => !method_exists($z[0], $z[1]))))));
});
pruefe('install.sh: jeder Schalter hat eine Vorgabe', static function (): void {
    // Mit „set -u“ bricht eine fehlende Vorgabe die Einrichtung mittendrin ab
    $install = (string) file_get_contents(__DIR__ . '/../install.sh');
    preg_match_all('/\$\{?((?:MIT|OHNE)_[A-Z_]+)/', $install, $benutzt);
    preg_match_all('/^((?:MIT|OHNE)_[A-Z_]+)=/m', $install, $gesetzt);
    gleich([], array_values(array_diff(array_unique($benutzt[1]), $gesetzt[1])));
});
pruefe('lang: alle Sprachen haben dieselben Schlüssel', static function (): void {
    $de = array_keys(require __DIR__ . '/../lang/de.php');
    foreach (array_diff(array_keys(\Sernuvio\Core\Translator::SUPPORTED), ['de']) as $sprache) {
        $anderen = array_keys(require __DIR__ . '/../lang/' . $sprache . '.php');
        gleich([], array_values(array_diff($de, $anderen)), 'fehlt in ' . $sprache);
        gleich([], array_values(array_diff($anderen, $de)), 'zu viel in ' . $sprache);
    }
});
pruefe('Plugins: gesperrte Pfade bestehen die Positivliste von sernuvio-apply', static function (): void {
    if (!defined('SERNUVIO_APPLY_TEST')) {
        define('SERNUVIO_APPLY_TEST', true);
    }
    if (!function_exists('checkContent')) {
        ob_start();
        require __DIR__ . '/../deploy/sernuvio-apply';
        ob_end_clean();
    }
    $p = \Sernuvio\Core\Plugins::class;
    $muster = $p::denyPatterns(['cache', '/logs/', 'composer.json', 'a b', '../x', "x\n;", '.git', 'x$'], ['user', 'user'], ['yaml', 'md', 'P;']);
    gleich(['paths' => 'cache|logs|composer\\.json', 'in' => 'user', 'ext' => 'yaml|md'], $muster, 'nur harmlose Namen');
    gleich(['paths' => '', 'in' => '', 'ext' => ''], $p::denyPatterns([], ['user'], []), 'ohne Endung keine Regel');
    $config = ['log_bases' => ['/var/www/vhosts'], 'socket_bases' => ['/run/php']];
    foreach (['nginx', 'apache'] as $server) {
        $an = vhostFuerTest($server, ['nodePort' => 0, 'denied' => $muster]);
        gleich(2, substr_count($an, 'cache|logs') + substr_count($an, 'yaml|md'), $server . ': beide Regeln');
        gleich(null, checkContent($an, $config), $server);
        wahr(!str_contains(vhostFuerTest($server, ['nodePort' => 0]), '(?:)'), $server . ': ohne Plugin keine Regel');
        foreach (['cache; } location / {', 'cache"', 'a(b', 'x y'] as $boese) {
            wahr(is_string(checkContent(str_replace('cache|', $boese . '|', $an), $config)), $server . ': ' . $boese);
        }
    }
});
pruefe('Plugins: plugin.json, Einspielen, CMS-Paket', static function (): void {
    $p = \Sernuvio\Core\Plugins::class;
    $i = \Sernuvio\Core\PluginInstaller::class;
    $c = \Sernuvio\Core\CmsCatalog::class;
    $wirft = static function (callable $f, string $hinweis): void {
        try {
            $f();
        } catch (RuntimeException) {
            return;
        }
        throw new RuntimeException($hinweis . ' ging durch');
    };
    foreach (glob(__DIR__ . '/../resources/plugins/*') as $ordner) {
        $m = $p::manifest($ordner);
        gleich('', $m['error'], basename($ordner));
        gleich(basename($ordner), $m['key']);
        $sprachen = array_map(static fn (string $f): array => array_keys(require $f), glob($ordner . '/lang/*.php'));
        wahr(count(array_unique($sprachen, SORT_REGULAR)) <= 1, basename($ordner) . ': Schlüssel in allen Sprachen gleich');
    }
    $dir = sys_get_temp_dir() . '/sv-plugin-' . bin2hex(random_bytes(4));
    mkdir($dir . '/ziel', 0700, true);
    $manifest = static function (array $m, string $code = '<?php return fn ($p) => null;') use ($dir): string {
        @mkdir($dir . '/q');
        file_put_contents($dir . '/q/plugin.json', json_encode($m + ['key' => 'mein-test', 'name' => 'T', 'version' => '1.0.0', 'api' => 1]));
        file_put_contents($dir . '/q/plugin.php', $code);

        return $dir . '/q';
    };
    try {
        foreach ([['key' => '../x'], ['key' => 'X'], ['version' => 'neu'], ['name' => ''], ['api' => 0], ['docker' => ['a b' => ['image' => 'x', 'port' => 8080]]],
            ['docker' => ['app' => ['image' => '--privileged', 'port' => 8080]]], ['docker' => ['app' => ['image' => 'x/y:1', 'port' => 80]]],
            ['docker' => ['n8n' => ['image' => 'x/y:1', 'port' => 8080]]]] as $falsch) {
            wahr($p::manifest($manifest($falsch))['error'] !== '', json_encode($falsch));
        }
        gleich('x/y:1', $p::manifest($manifest(['docker' => ['app' => ['image' => 'x/y:1', 'port' => 8080]]]))['docker']['app']['image']);

        // ZIP mit einem Ordner darin, dann eine neue Fassung darüber; die Sperre bleibt
        $zip = static function (array $dateien) use ($dir): string {
            $z = new ZipArchive();
            $z->open($dir . '/t.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
            foreach ($dateien as $name => $inhalt) {
                $z->addFromString($name, $inhalt);
            }
            $z->close();

            return $dir . '/t.zip';
        };
        $gut = static fn (string $v): array => ['mein-test/plugin.json' => json_encode(['key' => 'mein-test', 'name' => 'T', 'version' => $v, 'api' => 1]),
            'mein-test/plugin.php' => '<?php return fn ($p) => null;', 'mein-test/lang/de.php' => '<?php return [];'];
        gleich('1.0.0', $i::install($zip($gut('1.0.0') + ['mein-test/alt.php' => '<?php']), $dir . '/ziel')['version']);
        touch($dir . '/ziel/mein-test/.off');
        gleich('1.1.0', $i::install($zip($gut('1.1.0')), $dir . '/ziel')['version']);
        wahr(!is_file($dir . '/ziel/mein-test/alt.php') && is_file($dir . '/ziel/mein-test/.off') && is_file($dir . '/ziel/mein-test/lang/de.php'), 'ersetzt, nicht vermischt');
        foreach (['../boese.php', '/etc/x', 'mein-test/../../x', '.htaccess'] as $name) {
            $wirft(static fn () => $i::install($zip($gut('2.0.0') + [$name => 'x']), $dir . '/ziel'), $name);
        }
        $wirft(static fn () => $i::install($manifest([], '<?php if ('), $dir . '/ziel'), 'Schreibfehler');
        gleich(['mein-test'], array_values(array_diff(scandir($dir . '/ziel'), ['.', '..'])), 'keine Reste');
        gleich('1.1.0', $p::manifest($dir . '/ziel/mein-test')['version'], 'alte Fassung bleibt');

        // CMS-Paket: ohne Prüfsumme nichts, aus dem Zielordner kommt nichts heraus
        $r = ['version' => '1.2', 'url' => 'https://example.com/a.zip', 'sha256' => str_repeat('a', 64)];
        gleich('', $c::pluginRelease($r)['folder']);
        foreach ([['sha256' => ''], ['sha256' => 'x'], ['url' => 'http://example.com/a.zip'], ['folder' => 'a/../b'], ['version' => '']] as $falsch) {
            $wirft(static fn () => $c::pluginRelease($falsch + $r), json_encode($falsch));
        }
        foreach ([['', ''], ['cms', 'cms/']] as $n => [$ordner, $vorn]) {
            mkdir($dir . '/site' . $n);
            $c::extract($zip([$vorn . 'index.php' => 'x', $vorn . 'a/b c (1)+ü.txt' => 'y']), $ordner, $dir . '/site' . $n, null, true);
            gleich('y', file_get_contents($dir . '/site' . $n . '/a/b c (1)+ü.txt'));
        }
        foreach (['../x', 'a/../../x', '/x', 'a//b', "a\nb", 'a\\b', './x'] as $n => $name) {
            mkdir($dir . '/boese' . $n);
            $wirft(static fn () => $c::extract($zip(['index.php' => 'x', $name => 'y']), '', $dir . '/boese' . $n, null, true), $name);
        }
        mkdir($dir . '/streng');
        $wirft(static fn () => $c::extract($zip(['cms/index.php' => 'x', 'cms/b c' => 'y']), 'cms', $dir . '/streng', null), 'eigene CMS bleiben streng');
        $wirft(static fn () => \Sernuvio\Core\CmsInstaller::pluginFiles($dir . '/site0', ['../x.php' => 'x']), 'Datei außerhalb');
        $wirft(static fn () => \Sernuvio\Core\CmsInstaller::pluginFiles($dir . '/site0', ['.user.ini' => 'x']), 'versteckte Datei');
    } finally {
        $i::remove($dir);
    }
});
pruefe('Grav: Konto darf in die Oberfläche, Konten und Einstellungen sind gesperrt', static function (): void {
    $p = \Sernuvio\Core\Plugins::class;
    $p::bootForTest($p::manifest(__DIR__ . '/../resources/plugins/grav'));
    try {
        $grav = $p::cms()['grav'];
        $dateien = ($grav['configure'])(['username' => 'Chef', 'email' => 'a@b.de', 'password' => "x'y: z", 'name' => 'N', 'domain' => 'a.de', 'database' => null]);
        $konto = $dateien['user/accounts/chef.yaml'];
        wahr(str_contains($konto, "  api:\n    super: true\n"), 'Recht für die Admin-Oberfläche ab Grav 2');
        wahr(!str_contains($konto, "x'y"), 'Passwort nur als Hash');
        $m = $p::denyPatterns($grav['deny'], $grav['deny_in'], $grav['deny_ext']);
        $zu = static fn (string $x): bool => preg_match('#^/(?:' . $m['paths'] . ')(?:/|$)#i', $x) === 1
            || preg_match('#^/(?:' . $m['in'] . ')/.*\.(?:' . $m['ext'] . ')(?:/|$)#i', $x) === 1;
        foreach (['/user/accounts/chef.yaml', '/user/config/site.yaml', '/user/data/x.json', '/logs/a', '/images/x.php', '/images/x.php/a.png', '/composer.json'] as $x) {
            wahr($zu($x), $x);
        }
        foreach (['/', '/admin', '/index.php', '/robots.txt', '/user/themes/q/a.css', '/images/a.jpg', '/tests', '/api/v1/me'] as $x) {
            wahr(!$zu($x), $x);
        }
        // Ohne Datenbank: Ein fehlender MySQL-Zugang darf Grav nicht verhindern
        $braucht = new ReflectionMethod(\Sernuvio\Core\CmsInstaller::class, 'needsDatabase');
        gleich([false, true, true], array_map(static fn (string $c): bool => $braucht->invoke(null, $c), ['grav', 'wordpress', 'drupal']));
    } finally {
        $p::forgetAll();
    }
});
pruefe('Plugins: kommen nicht über das Panel auf den Server', static function (): void {
    $quelle = (string) file_get_contents(__DIR__ . '/../src/Controllers/PluginController.php');
    wahr(!str_contains($quelle, 'PluginInstaller') && !str_contains($quelle, '_FILES'), 'kein Hochladen');
    wahr(!str_contains((string) file_get_contents(__DIR__ . '/../src/Core/PanelOptions.php'), "'plugins."), 'nicht in den Einstellungen');
    // Was die Anleitung nennt, muss es geben, und umgekehrt
    $doku = (string) file_get_contents(__DIR__ . '/../docs/plugins.md');
    foreach ((new ReflectionClass(\Sernuvio\Plugin\Plugin::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
        wahr($m->isConstructor() || str_contains($doku, $m->getName() . '('), 'docs/plugins.md: ' . $m->getName());
    }
});
pruefe('PHP: nur neue, freigegebene Versionen kommen von selbst', static function (): void {
    $r = \Sernuvio\Core\PhpReleases::class;
    $stand = ['8.1' => $r::EOL, '8.3' => $r::SECURITY, '8.4' => $r::ACTIVE, '8.5' => $r::ACTIVE, '8.6' => $r::ACTIVE];
    $neu = static fn (array $da, array $quelle): array => \Sernuvio\Core\PhpManager::newVersions($quelle, $da, static fn (string $v): string => $stand[$v] ?? $r::UNKNOWN);
    gleich(['8.5', '8.6'], $neu(['8.4'], ['8.1', '8.3', '8.4', '8.6', '8.5', '8.7', '9.0']), 'ältere und noch nicht freigegebene bleiben weg');
    gleich([], $neu(['8.4', '8.6'], ['8.5', '8.6']), 'eine ausgelassene Version kommt nicht nachträglich');
    gleich([], $neu([], ['8.5']), 'ohne vorhandene Version entscheidet install.sh');

    // Leere Ordner wie /etc/php/7.4 sind keine installierte Version
    $tmp = sys_get_temp_dir() . '/sernuvio-php-' . bin2hex(random_bytes(4));
    foreach (['etc/5.6', 'etc/7.4/mods-available', 'etc/8.3/fpm', 'etc/8.4', 'etc/8.5', 'bin'] as $ordner) {
        mkdir($tmp . '/' . $ordner, 0700, true);
    }
    touch($tmp . '/bin/php8.4');
    touch($tmp . '/bin/php-fpm8.4');
    touch($tmp . '/bin/php8.5');
    $m = new \Sernuvio\Core\PhpManager();
    foreach (['debian', 'rhel'] as $name) {
        $profil = require __DIR__ . '/../resources/php/' . $name . '.php';
        wahr(isset($profil['cli_binary'], $profil['fpm_binary']), $name . ': Programme genannt');
    }
    (new ReflectionProperty($m, 'profile'))->setValue($m, ['version_glob' => $tmp . '/etc/*', 'version_pattern' => '/^\d+\.\d+$/',
        'cli_binary' => $tmp . '/bin/php{v}', 'fpm_binary' => $tmp . '/bin/php-fpm{v}']);
    gleich(['8.4', '8.5'], $m->installedVersions(), 'nur was es wirklich gibt');
    gleich([true, false, false], [$m->fpmInstalled('8.4'), $m->fpmInstalled('8.5'), $m->fpmInstalled('8.3')], 'FPM');
    exec('rm -rf ' . escapeshellarg($tmp));
});
pruefe('Themes: nur Links zu GitHub, nur geprüfte Werte', static function (): void {
    $t = \Sernuvio\Core\Themes::class;
    $scheitert = static function (callable $f): bool {
        try {
            $f();
        } catch (RuntimeException) {
            return true;
        }
        return false;
    };
    gleich('https://raw.githubusercontent.com/a/b.c/HEAD/theme.json', $t::source(' github.com/a/b.c.git ')['raw']);
    gleich('https://github.com/a/b', $t::source('https://www.github.com/a/b/')['link']);
    gleich('https://raw.githubusercontent.com/a/b/main/x/y/theme.json', $t::source('https://github.com/a/b/tree/main/x/y')['raw']);
    foreach (['', 'http://github.com/a/b', 'https://github.com/a', 'https://github.com.example.org/a/b', 'https://example.org/github.com/a/b', 'https://github.com/a/b/tree/main/../../c/d',
        'https://github.com/../b', 'https://github.com/a/b?x=1', 'https://x@github.com/a/b', "https://github.com/a/b\n", 'https://github.com/a/b/blob/main/theme.json'] as $link) {
        gleich(!str_contains($link, "\n"), $scheitert(static fn () => $t::source($link)), 'Link: ' . $link);
    }
    $roh = (string) file_get_contents(__DIR__ . '/../resources/themes/example.json');
    $css = $t::css($t::parse($roh));
    wahr(str_contains($css, '--sv-brand:#0f6b6f') && str_contains($css, '--sv-on-brand:#000000'), 'Schrift auf hellen Knöpfen wird dunkel');
    wahr(preg_match('/[<>@\\\\]|url|expression/i', $css) !== 1, 'das CSS kann weder nachladen noch ausbrechen');
    $mit = static fn (array $neu): callable => static fn () => $t::parse((string) json_encode(array_replace_recursive(json_decode($roh, true), $neu)));
    foreach ([['light' => ['primary' => '#fff;}body{display:none']], ['light' => ['primary' => 'red']], ['light' => ['primary' => "#ffffff\n"]], ['light' => 'x'], ['radius' => '6px'], ['radius' => 99],
        ['font' => 'Comic'], ['name' => ''], ['name' => ['x']], ['light' => ['text' => '#fefefe']], ['dark' => ['sidebar_text' => '#071418']]] as $neu) {
        wahr($scheitert($mit($neu)), 'abgelehnt: ' . json_encode($neu));
    }
    wahr($scheitert(static fn () => $t::parse('{"name":"x"}')) && $scheitert(static fn () => $t::parse('<html>')), 'ohne Farben oder ohne JSON');
    wahr(!isset($t::parse((string) json_encode(['css' => 'x', 'light' => ['evil' => 'x']] + json_decode($roh, true)))['css']), 'Unbekanntes fällt weg');
    $nur = $t::css($t::parse('{"name":"x","dark":{"primary":"#4fb8ae"}}'));
    wahr(!str_contains($nur, '"light"') && str_contains($nur, '"dark"'), 'ein Modus genügt');
    foreach ([['nav' => 'x;}'], ['pattern' => 'url(x)'], ['density' => 1], ['font_size' => 40], ['sidebar_width' => 900], ['light' => ['heading' => '#fefefe']], ['dark' => ['topbar_text' => '#0d2126']]] as $neu) {
        wahr($scheitert($mit($neu)), 'abgelehnt: ' . json_encode($neu));
    }
    // Jeder Wert jeder Angabe gibt harmloses CSS, und Anpassungen halten jedes Theme lesbar
    foreach ($t::STYLE + ['font' => array_keys($t::FONTS)] as $name => $werte) {
        foreach ($werte as $wert) {
            $css = $t::css($t::customize($t::parse($roh), $t::cleanCustom([$name => $wert])));
            wahr(preg_match('/[<>@\\\\]|url|expression/i', $css) !== 1 && substr_count($css, '{') === substr_count($css, '}'), $name . ' ' . $wert);
        }
    }
    foreach (['#ffffff', '#000000', '#ffff00', '#0000ff', '#ff0000', '#808080'] as $farbe) {
        foreach ([$roh, (string) json_encode(['name' => 'x'] + $t::COLORS), '{"name":"x","dark":{"primary":"#4fb8ae"}}'] as $basis) {
            gleich($farbe, $t::customize($t::parse($basis), ['accent' => $farbe])['light']['primary'], 'Hauptfarbe ' . $farbe);
        }
    }
    gleich(['font' => 'serif', 'radius' => 8], $t::cleanCustom(['font' => 'serif', 'radius' => '8', 'accent' => 'red', 'nav' => '', 'font_size' => '99', 'x' => 'y']), 'nur Bekanntes');
    // Die Vorgaben müssen selbst durch die Prüfung kommen
    $t::parse((string) json_encode(['name' => 'x'] + $t::COLORS));
    wahr(!str_contains((string) file_get_contents(__DIR__ . '/../src/Core/Themes.php'), 'FOLLOWLOCATION => true'), 'keine Umleitung auf fremde Ziele');
});
pruefe('licenses: jede Gruppe mit Angaben, Erkennung am Text, Themes und Plugins', static function (): void {
    $l = \Sernuvio\Core\Licenses::class;
    foreach ($l::catalog() as $gruppe => $eintraege) {
        foreach ($eintraege as $e) {
            wahr($e['name'] !== '' && $e['license'] !== '' && preg_match('#^https?://#', $e['url']) === 1, $gruppe . ': ' . $e['name']);
            foreach ($l::links($e['license']) as [$name, $adresse]) {
                wahr($adresse !== '' || in_array($name, ['Public Domain', 'Sustainable Use License', 'Steam Subscriber Agreement'], true), 'Lizenztext zu ' . $name);
            }
            wahr($e['text'] === '' || is_file(dirname(__DIR__) . '/public' . $e['text']), 'Datei ' . $e['text']);
        }
    }
    $wurzel = dirname(__DIR__);
    gleich('AGPL-3.0', $l::detect((string) file_get_contents($wurzel . '/LICENSE')));
    gleich('MIT', $l::detect((string) file_get_contents($wurzel . '/public/assets/vendor/bootstrap-LICENSE.txt')));
    gleich('GPL-3.0', $l::detect("GNU GENERAL PUBLIC LICENSE\n   Version 3, 29 June 2007"));
    gleich('BSD-2-Clause', $l::detect('Redistribution and use in source and binary forms, with or without modification'));
    gleich('', $l::detect('Alle Rechte vorbehalten'));
    gleich([['MIT', 'https://spdx.org/licenses/MIT.html'], ['Eigene', '']], $l::links('MIT / Eigene'));

    $dir = sys_get_temp_dir() . '/sv-lizenz-' . bin2hex(random_bytes(4)) . '/probe';
    mkdir($dir, 0700, true);
    file_put_contents($dir . '/plugin.php', '<?php');
    file_put_contents($dir . '/LICENSE', (string) file_get_contents($wurzel . '/public/assets/vendor/bootstrap-LICENSE.txt'));
    file_put_contents($dir . '/plugin.json', json_encode(['key' => 'probe', 'name' => 'Probe', 'version' => '1.0.0', 'api' => 1,
        'includes' => [['name' => 'Teil', 'license' => 'ISC', 'url' => 'javascript:alert(1)'], 'Unsinn'],
        'docker' => ['kiste' => ['name' => 'Kiste', 'image' => 'beispiel/kiste:1', 'port' => 8080, 'license' => 'Apache-2.0', 'url' => 'https://example.test']]]));
    $teile = $l::plugin((array) \Sernuvio\Core\Plugins::manifest($dir));
    array_map('unlink', glob($dir . '/*') ?: []);
    rmdir($dir);
    rmdir(dirname($dir));
    gleich([['Probe', 'MIT', ''], ['Teil', 'ISC', ''], ['Kiste', 'Apache-2.0', 'https://example.test']],
        array_map(static fn (array $e): array => [$e['name'], $e['license'], $e['url']], $teile));
    gleich('MIT', \Sernuvio\Core\Themes::parse((string) file_get_contents($wurzel . '/resources/themes/example.json'))['license']);
});

pruefe('lang: Platzhalter stimmen in allen Sprachen überein', static function (): void {
    $platzhalter = static function (string $text): array {
        preg_match_all('/(?<![\w:\/.\[]):[a-z_]+\d?|%[sd]/', $text, $m);
        $namen = array_unique($m[0]);
        sort($namen);
        return $namen;
    };
    $de = require __DIR__ . '/../lang/de.php';
    foreach (array_diff(array_keys(\Sernuvio\Core\Translator::SUPPORTED), ['de']) as $sprache) {
        $falsch = [];
        foreach (require __DIR__ . '/../lang/' . $sprache . '.php' as $schluessel => $text) {
            // Währung vor oder nach dem Betrag, je nach Sprache
            if ($schluessel !== 'money.format' && $platzhalter($text) !== $platzhalter($de[$schluessel])) {
                $falsch[] = $schluessel;
            }
        }
        gleich([], $falsch, 'Platzhalter in ' . $sprache);
    }
});

pruefe('Serversicherung: Formular, Fälligkeit und Probleme', static function (): void {
    $s = \Sernuvio\Core\ServerBackup::class;
    $r = $s::request(['type' => 's3', 'endpoint' => 'https://S3.example.test/', 'bucket' => '/eimer/', 'region' => '', 'key_id' => 'K', 'secret' => 'x', 'hour' => '3', 'daily' => '7', 'enabled' => '1']);
    gleich(['s3.example.test', 'eimer', 'us-east-1', 3, true], [$r['target']['endpoint'], $r['target']['path'], $r['target']['region'], $r['hour'], $r['enabled']]);
    gleich(22, $s::request(['type' => 'sftp', 'host' => 'H.test'])['target']['port']);
    try {
        $s::request(['type' => 'ftp']);
        gleich(true, false, 'unbekanntes Ziel');
    } catch (RuntimeException) {
    }
    gleich(false, $s::due($s::normalize([]), new DateTimeImmutable()), 'ohne Ziel nie fällig');
    $stand = static fn (array $lauf, array $mehr = []): array => \Sernuvio\Core\ServerBackup::normalize($mehr + ['configured' => true, 'hour' => 2, 'run' => $lauf]);
    $zeit = static fn (string $t): DateTimeImmutable => new DateTimeImmutable($t);
    $am = static fn (string $t): int => (new DateTimeImmutable($t))->getTimestamp();
    gleich(true, $s::due($stand([]), $zeit('2026-12-27 12:00')), 'noch nie');
    gleich(false, $s::due($stand(['started' => $am('2026-12-26 02:00'), 'state' => 'ok']), $zeit('2026-12-27 01:59')));
    gleich(true, $s::due($stand(['started' => $am('2026-12-26 02:00'), 'state' => 'ok']), $zeit('2026-12-27 02:00')));
    gleich(true, $s::due($stand(['started' => $am('2026-12-26 02:00'), 'state' => 'failed']), $zeit('2026-12-27 09:00')), 'nachholen');
    gleich(false, $s::due($stand(['started' => $am('2026-12-26 02:00'), 'state' => 'running']), $zeit('2026-12-27 09:00')));
    gleich(false, $s::due($stand([], ['enabled' => false]), $zeit('2026-12-27 09:00')));
    $jetzt = $am('2026-12-27 12:00');
    gleich(['', 'failed', 'stale', ''], [$s::problem($stand(['state' => 'ok', 'ok_at' => $jetzt - 86400]), $jetzt), $s::problem($stand(['state' => 'failed']), $jetzt),
        $s::problem($stand(['state' => 'ok', 'ok_at' => $jetzt - 4 * 86400]), $jetzt), $s::problem($stand(['state' => 'ok', 'ok_at' => $jetzt - 4 * 86400], ['enabled' => false]), $jetzt)]);
});

pruefe('Fehlertexte der neuen Helfer', static function (): void {
    $wurzel = dirname(__DIR__);
    $de = require $wurzel . '/lang/de.php';
    foreach (['server_backup' => [\Sernuvio\Core\ServerBackup::ERRORS, 'sernuvio-serverbackup'], 'ftp' => [\Sernuvio\Core\FtpAccounts::ERRORS, 'sernuvio-ftp']] as $bereich => [$liste, $helfer]) {
        preg_match_all("/\bfail\('([a-z_]+)'(?=[,)])/", (string) file_get_contents($wurzel . '/deploy/' . $helfer), $m);
        gleich([], array_values(array_diff($m[1], $liste)), $helfer);
        foreach ($liste as $fehler) {
            gleich(true, isset($de["$bereich.error.$fehler"]), "$bereich.error.$fehler");
        }
    }
});

pruefe('FTP-Zugänge: Namen, Ordner und Liste für den Helfer', static function (): void {
    $f = \Sernuvio\Core\FtpAccounts::class;
    gleich([true, true, false, false, false, false], array_map($f::validName(...), ['web', 'a.b-1', 'Web', 'a:b', '-x', "a\n"]));
    gleich(['', 'wp-content/uploads', null, null, null], array_map($f::path(...), ['/', '/wp-content/uploads/', '../x', 'a//b', '.git']));
    $z = ['username' => 'web@a.test', 'website_id' => 3, 'website_domain' => 'a.test', 'website_document_root' => '/var/www/vhosts/a.test/', 'path' => '', 'secret_hash' => '$6$x', 'website_status' => 'active', 'hosting_server_id' => null];
    gleich([['name' => 'web@a.test', 'id' => 3, 'domain' => 'a.test', 'origin' => 'a.test', 'root' => '/var/www/vhosts/a.test', 'sub' => '', 'hash' => '$6$x']],
        $f::accounts([$z, ['website_status' => 'suspended'] + $z, ['hosting_server_id' => 'zwei'] + $z]));
});

pruefe('Mail: Sendelimit und erlaubte Absender', static function (): void {
    $wurzel = dirname(__DIR__);
    $m = \Sernuvio\Core\MailManager::class;
    gleich([null, 0, 500, false, false, false], array_map($m::sendLimit(...), [' ', '0', '500', '-1', '1000000', 'viel']));
    gleich(['b@a.test'], array_keys($m::blocked(['a@a.test' => ['blocked_at' => 5], 'b@a.test' => ['blocked_at' => 50], 'c@a.test' => []], 10)));
    $konto = ['local_part' => 'info', 'domain' => 'a.test', 'password_hash' => 'x'];
    $s = $m::state([], [$konto, $konto + ['send_any' => 1, 'send_limit' => 0]], [], 150);
    gleich([150, null, false, 0, true], [$s['send_limit_default'], $s['accounts'][0]['send_limit'], $s['accounts'][0]['send_any'], $s['accounts'][1]['send_limit'], $s['accounts'][1]['send_any']]);

    // Die Karte für Postfix aus dem root-Helfer, in einem eigenen Prozess
    $code = 'putenv("SERNUVIO_MAIL_TEST=functions"); require $argv[1]; $d = ["catch_all" => "", "weiter" => ""];'
        . 'echo "\n#", json_encode(absender(["a.test" => ["catch_all" => "info@a.test"] + $d, "b.test" => ["weiter" => "a.test"] + $d, "c.test" => $d],'
        . '["info@a.test" => false, "shop@a.test" => true, "x@c.test" => false], ["verkauf@a.test" => "info@a.test", "extern@c.test" => "wer@fremd.test"]));';
    ['code' => $ende, 'output' => $text] = \Sernuvio\Core\ProcessRunner::run([PHP_BINARY, '-r', $code, '--', $wurzel . '/deploy/sernuvio-mail'], null, [], 20);
    gleich(0, $ende, $text);
    $karte = json_decode(substr($text, strrpos($text, "\n#") + 2), true);
    gleich(['info@a.test', 'shop@a.test'], $karte['info@a.test'], 'shop darf mit jeder Adresse seiner Domain');
    gleich(['shop@a.test'], $karte['shop@a.test']);
    gleich(['info@a.test', 'shop@a.test'], $karte['verkauf@a.test']);
    gleich(['info@a.test', 'shop@a.test'], $karte['@a.test'], 'Catch-All und freigegebenes Postfach');
    gleich(['info@a.test'], $karte['info@b.test'], 'weitergeleitete Domain');
    gleich([['x@c.test'], ['-'], false], [$karte['x@c.test'], $karte['extern@c.test'], isset($karte['@c.test'])]);
});

pruefe('Mail: der Dienst für das Sendelimit zählt Empfänger je Stunde', static function (): void {
    $wurzel = dirname(__DIR__);
    $grenzen = tempnam(sys_get_temp_dir(), 'sv');
    $db = tempnam(sys_get_temp_dir(), 'sv');
    file_put_contents($grenzen, "* 5\nviel@a.test 0\n");
    $frage = static fn (string $wer, int $zahl, string $phase = 'DATA'): string => "request=smtpd_access_policy\nprotocol_state=$phase\nsasl_username=$wer\nrecipient_count=$zahl\n\n";
    $p = proc_open([PHP_BINARY, $wurzel . '/deploy/sernuvio-mail-policy'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $rohre, null, ['SERNUVIO_POLICY_LIMITS' => $grenzen, 'SERNUVIO_POLICY_DB' => $db]);
    fwrite($rohre[0], $frage('Info@a.test', 3) . $frage('info@a.test', 9, 'RCPT') . $frage('info@a.test', 2) . $frage('info@a.test', 1) . $frage('viel@a.test', 900) . $frage('', 50) . $frage('neu@a.test', 5));
    fclose($rohre[0]);
    $antworten = array_map(static fn (string $z): string => substr($z, 7, 5), array_filter(explode("\n", (string) stream_get_contents($rohre[1])), static fn (string $z): bool => str_starts_with($z, 'action=')));
    proc_close($p);
    $gesperrt = (new PDO('sqlite:' . $db))->query('SELECT login FROM blocked')->fetchAll(PDO::FETCH_COLUMN);
    unlink($grenzen);
    unlink($db);
    gleich(['DUNNO', 'DUNNO', 'DUNNO', '450 4', 'DUNNO', 'DUNNO', 'DUNNO'], array_values($antworten));
    gleich(['info@a.test'], $gesperrt);
});

pruefe('cPanel-Umzug: Bestand, Zone, Weiterleitungen und Kennwörter', static function (): void {
    $c = \Sernuvio\Core\CpanelDetails::class;
    $konten = ['data' => ['acct' => [
        ['user' => 'muster', 'domain' => 'muster.test', 'email' => 'Chef@muster.test, zwei@x.test', 'plan' => 'Gross', 'suspended' => 0, 'disklimit' => '5120M', 'maxsql' => '10', 'maxpop' => 'unlimited', 'maxaddons' => '3'],
        ['user' => 'root;x', 'domain' => 'b.test'], ['user' => 'zu', 'plan' => 'undefined', 'suspended' => 1]]]];
    $d = static fn (string $name, string $art, string $root, string $user = 'muster'): array => ['domain' => $name, 'domain_type' => $art, 'docroot' => $root, 'user' => $user, 'php_version' => 'ea-php82'];
    $domains = ['data' => ['domains' => [
        $d('muster.test', 'main', '/home/muster/public_html'), $d('zusatz.test', 'addon', '/home/muster/public_html/zusatz.test'),
        $d('zusatz.muster.test', 'sub', '/home/muster/public_html/zusatz.test'), $d('blog.muster.test', 'sub', '/home2/muster/blog'),
        $d('alias.test', 'parked', '/home/muster/public_html'), $d('zu.test', 'main', '/home/zu/../root', 'zu'), $d('fremd.test', 'main', '/home/b/x', 'root;x')]]];
    $dbs = ['muster' => ['result' => ['data' => [['database' => 'muster_wp1', 'users' => ['muster_wp', 'x y']], ['database' => 'Muster-GROSS', 'users' => []]]]]];
    $pops = ['muster' => ['result' => ['data' => [['email' => 'info@muster.test'], ['email' => 'info@zusatz.test'], ['email' => '../x@muster.test'], ['email' => 'muster']]]]];
    $sites = array_column($c::parse($konten, $domains, $dbs, $pops), null, 'domain');
    $namen = array_keys($sites);
    sort($namen);
    gleich(['blog.muster.test', 'muster.test', 'zu.test', 'zusatz.test'], $namen, 'Unterdomain einer Zusatzdomain und Alias sind keine eigenen Webseiten');
    $m = $sites['muster.test'];
    gleich([['alias.test'], [['name' => 'muster_wp1', 'users' => ['muster_wp']]], ['info'], ['zusatz.test'], '8.2'], [$m['aliases'], $m['databases'], $m['mailboxes'], $m['excludes'], $m['php']]);
    gleich(['chef@muster.test', ['max_disk_mb' => 5120, 'max_databases' => 10, 'max_mailboxes' => 0, 'max_websites' => 4]], [$m['customer']['email'], $m['plan']['limits']]);
    gleich(['muster.test', '/home2/muster', []], [$sites['blog.muster.test']['parent'], $sites['blog.muster.test']['home'], $sites['blog.muster.test']['databases']]);
    gleich(['suspended', '', null, null], [$sites['zu.test']['status'], $sites['zu.test']['root'], $sites['zu.test']['plan'], $sites['zu.test']['customer']], 'Pfad nach oben abgewiesen');

    $zone = $c::records(['data' => ['zone' => [['record' => [['type' => 'SOA', 'name' => 'muster.test.'], ['type' => 'A', 'name' => 'muster.test.', 'address' => '192.0.2.1'],
        ['type' => 'A', 'name' => 'cpanel.muster.test.', 'address' => '192.0.2.1'], ['type' => 'MX', 'name' => 'muster.test.', 'exchange' => 'muster.test', 'preference' => '0'],
        ['type' => 'TXT', 'name' => 'muster.test.', 'txtdata' => 'v=spf1 ip4:192.0.2.1 -all']]]]]], 'muster.test');
    gleich(['A', 'MX', 'TXT'], array_column($zone, 'type'));
    $r = \Sernuvio\Core\PleskDetails::rrsets('muster.test.', $zone, ['192.0.2.1'], '198.51.100.7', '');
    gleich(2, $r['replaced'], 'Adresse und SPF umgeschrieben');
    gleich(['info' => ['a@x.test', 'b@x.test']], $c::forwards("info@muster.test: a@x.test, b@x.test\n*: muster\nprog@muster.test: \"|/usr/bin/php x\"\nweg@muster.test: :fail: nein\n", 'muster.test'));
    $hash = '$6$salz$' . str_repeat('a', 86);
    gleich(['info' => $hash], $c::shadow("info:$hash:17000::::::\nalt:\$1\$x\$abc:1::::::\n"));
});

pruefe('Domain ändern: Konto bleibt, Ordner und Namen ziehen mit', static function (): void {
    $i = \Sernuvio\Core\SiteIsolation::class;
    $r = \Sernuvio\Core\WebsiteRename::class;
    $basis = dirname(\Sernuvio\Core\GitManager::websiteDir('x'));
    $site = ['id' => 7, 'domain' => 'alt.test', 'aliases' => 'www.alt.test neu.test', 'ssl_enabled' => 1, 'document_root' => $basis . '/alt.test/httpdocs', 'origin_domain' => null];
    $neu = $r::renamed($site, 'neu.test', true);
    gleich(['neu.test', 'www.alt.test alt.test', $basis . '/neu.test/httpdocs', 0], [$neu['domain'], $neu['aliases'], $neu['document_root'], $neu['ssl_enabled']]);
    gleich($i::account($site), $i::account($neu), 'gleiches Systemkonto');
    gleich(\Sernuvio\Core\FpmPool::name($site), \Sernuvio\Core\FpmPool::name($neu), 'gleicher PHP-Pool');
    // Isoliert: Der Pfad hängt am Konto, nicht an der Domain. Auch nach der zweiten Änderung
    $iso = ['document_root' => $i::root($site)] + $site;
    $zwei = $r::renamed($r::renamed($iso, 'neu.test', false), 'dritte.test', false);
    wahr($i::enabled($zwei) && $zwei['document_root'] === $iso['document_root'] && $zwei['origin_domain'] === 'alt.test' && $zwei['aliases'] === 'www.alt.test', 'bleibt isoliert');
    // Eigener Ordner außerhalb bleibt, ein ähnlich beginnender Name auch
    gleich('/srv/web', $r::renamed(['document_root' => '/srv/web'] + $site, 'neu.test', false)['document_root']);
    gleich($basis . '/alt.test2/x', $r::renamed(['document_root' => $basis . '/alt.test2/x'] + $site, 'neu.test', false)['document_root']);
});

pruefe('Mailkontingent: bei Wiederverkäufern gilt die engere Grenze', static function (): void {
    $q = \Sernuvio\Core\MailQuota::class;
    $werte = static fn (int $grenze, int $belegt): array => ['limits' => array_fill_keys($q::LIMITS, $grenze), 'used' => array_fill_keys($q::COUNTED, $belegt)];
    gleich([10, 9], [($e = $q::tighter($werte(5, 1), $werte(10, 9)))['limits']['max_mailboxes'], $e['used']['max_mailboxes']], 'Gruppe ist fast voll');
    gleich([5, 1], [($e = $q::tighter($werte(5, 1), $werte(0, 900)))['limits']['max_mailboxes'], $e['used']['max_mailboxes']], 'ohne Grenze der Gruppe');
    gleich([10, 10], [($e = $q::tighter($werte(0, 1), $werte(10, 10)))['limits']['max_mailboxes'], $e['used']['max_mailboxes']], 'Kunde ohne eigene Grenze');
});

pruefe('Mail: Webseiten werden am Konto ihrer Verbindung erkannt und gezählt', static function (): void {
    $dir = sys_get_temp_dir() . '/sv-pol-' . bin2hex(random_bytes(4));
    mkdir($dir);
    $ich = posix_getpwuid(posix_geteuid())['name'];
    // 40000 → 25 gehört dem laufenden Konto; 40001 ist die Gegenseite (Postfix, root) und darf nicht zählen
    file_put_contents($dir . '/tcp', "  sl  local_address rem_address st\n   0: 0100007F:9C40 0100007F:0019 01 00000000:00000000 00:00000000 00000000 " . posix_geteuid() . " 0 1\n   1: 0100007F:0019 0100007F:9C41 01 0:0 0:0 0 0 0 2\n");
    file_put_contents($dir . '/tcp6', "  sl\n   0: 00000000000000000000000001000000:9C42 00000000000000000000000001000000:0019 01 0:0 0:0 0 " . posix_geteuid() . " 0 3\n");
    $frage = static fn (string $ip, int $port, int $zahl): string => "protocol_state=DATA\nsasl_username=\nclient_address=$ip\nclient_port=$port\nrecipient_count=$zahl\n\n";
    $lauf = static function (string $grenzen, string $fragen) use ($dir): array {
        file_put_contents($dir . '/limits', $grenzen);
        $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/deploy/sernuvio-mail-policy'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $r, null,
            ['SERNUVIO_POLICY_LIMITS' => $dir . '/limits', 'SERNUVIO_POLICY_DB' => $dir . '/db', 'SERNUVIO_POLICY_PROC' => $dir]);
        fwrite($r[0], $fragen);
        fclose($r[0]);
        preg_match_all('/^action=(\S+)/m', (string) stream_get_contents($r[1]), $m);
        proc_close($p);

        return $m[1];
    };
    $alle = $frage('127.0.0.1', 40000, 4) . $frage('::1', 40002, 2) . $frage('127.0.0.1', 40001, 99) . $frage('203.0.113.5', 40000, 99) . $frage('::1', 40002, 1);
    gleich(['DUNNO', '450', 'DUNNO', 'DUNNO', 'DUNNO'], $lauf("* 1\nweb:* 5\nweb:$ich 5\n", $alle), 'gemeinsames Konto, IPv4 und IPv6 zusammen');
    gleich(['DUNNO', 'DUNNO', 'DUNNO', 'DUNNO', 'DUNNO'], $lauf("* 1\nweb:* 5\n", $alle), 'fremde Konten bleiben unberührt');
    gleich(['web:' . $ich], (new PDO('sqlite:' . $dir . '/db'))->query('SELECT DISTINCT login FROM sent')->fetchAll(PDO::FETCH_COLUMN));
    array_map(unlink(...), glob($dir . '/*'));
    rmdir($dir);
    $w = ['id' => 7, 'domain' => 'a.test'];
    gleich(['a.test', t('mail.web_shared'), 'x@a.test'], [\Sernuvio\Core\MailManager::senderName('web:' . \Sernuvio\Core\SiteIsolation::account($w), [$w]),
        \Sernuvio\Core\MailManager::senderName('web:www-data', [$w]), \Sernuvio\Core\MailManager::senderName('x@a.test', [$w])]);
});

pruefe('sernuvio-sendmail: Kopf, Empfänger und Übergabe per SMTP', static function (): void {
    $helfer = dirname(__DIR__) . '/deploy/sernuvio-sendmail';
    // Kleiner SMTP-Server in einem eigenen Prozess: schreibt mit und lehnt „voll@“ ab
    $server = proc_open([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n";
        for ($n = 0; $n < 2; $n++) { $c = stream_socket_accept($s, 20); fwrite($c, "220 x\r\n"); $data = false;
        while (($z = fgets($c)) !== false) { fwrite(STDERR, $z); $b = strtoupper(substr($z, 0, 4));
            if ($data) { if ($z === ".\r\n") { $data = false; fwrite($c, "250 ok\r\n"); } continue; }
            if ($b === "DATA") { $data = true; fwrite($c, "354 los\r\n"); } elseif ($b === "QUIT") { fwrite($c, "221 x\r\n"); break; }
            elseif ($b === "EHLO") { fwrite($c, "250-x\r\n250 SIZE 1\r\n"); } else { fwrite($c, str_contains($z, "voll@") ? "450 voll\r\n" : "250 ok\r\n"); } } fclose($c); }'],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $rohre);
    $adresse = trim((string) fgets($rohre[1]));
    $senden = static function (string $mail, array $optionen) use ($helfer, $adresse): int {
        $p = proc_open([PHP_BINARY, $helfer, ...$optionen], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $r, null, ['SERNUVIO_SENDMAIL_HOST' => $adresse]);
        fwrite($r[0], $mail);
        fclose($r[0]);
        stream_get_contents($r[2]);

        return proc_close($p);
    };
    gleich(0, $senden("To: \"Muster, A <x>\" <a@x.test>,\n b@x.test\nCc: Team: c@x.test;\nBcc: geheim@x.test\nSubject: Hallo\n\n.Punkt\nText\n", ['-t', '-i', '-fshop@a.test']), 'angenommen');
    gleich(75, $senden("Subject: x\n\ny", ['-i', '-f', 'shop@a.test', 'voll@x.test']), 'abgelehnt: PHP erfährt es');
    $text = (string) stream_get_contents($rohre[2]);
    proc_close($server);
    preg_match_all('/^RCPT TO:<(.*)>/m', $text, $an);
    gleich(['a@x.test', 'b@x.test', 'c@x.test', 'geheim@x.test', 'voll@x.test'], $an[1]);
    wahr(str_contains($text, "MAIL FROM:<shop@a.test>\r\n") && str_contains($text, "\r\n\r\n..Punkt\r\nText\r\n.\r\n"), 'Absender und verdoppelter Punkt');
    wahr(!str_contains($text, 'Bcc') && str_contains($text, 'From: shop@a.test') && str_contains($text, 'Message-ID: <') && str_contains($text, "\r\nDate: "), 'Bcc fehlt, Pflichtköpfe ergänzt');
});

pruefe('Mail: Zustellprotokoll und Dateien für Mailprogramme', static function (): void {
    $zeilen = [
        "2026-12-27T21:00:01.123456+01:00 host postfix/qmgr[10]: ABC1234567: from=<info@a.test>, size=900, nrcpt=2 (queue active)",
        "2026-12-27T21:00:02+01:00 host postfix/smtp[11]: ABC1234567: to=<kunde@gross.test>, relay=mx.gross.test[192.0.2.1]:25, delay=1, dsn=2.0.0, status=sent (250 ok (id 5))",
        "Dec 27 21:00:03 host postfix/smtp[11]: ABC1234567: to=<weg@gross.test>, orig_to=<x@a.test>, relay=none, delay=1, dsn=5.1.1, status=bounced (unknown user)",
        "Dec 27 21:00:04 host postfix/submission/smtpd[12]: connect from x",
        "Dec 27 21:00:05 host postfix/smtpd[12]: NOQUEUE: reject: RCPT from x[192.0.2.9]: 554 5.7.1 <info@b.test>: Relay access denied; from=<spam@bad.test> to=<info@b.test> proto=ESMTP helo=<x>",
        "Dec 27 21:00:06 host postfix/cleanup[13]: DEF1234567: milter-reject: END-OF-MESSAGE from x[192.0.2.9]: 5.7.1 Spam message rejected; from=<spam@bad.test> to=<info@a.test> proto=ESMTP",
        'Dec 27 21:00:07 host sshd[1]: status=sent (egal)',
    ];
    $code = 'putenv("SERNUVIO_MAIL_TEST=functions"); require $argv[1]; $z = json_decode($argv[2], true);'
        . 'echo "\n#", json_encode([protokoll($z, "", null), protokoll($z, "KUNDE@", null), protokoll($z, "", ["b.test"]), protokoll($z, "", [])]);';
    ['output' => $text] = \Sernuvio\Core\ProcessRunner::run([PHP_BINARY, '-r', $code, '--', dirname(__DIR__) . '/deploy/sernuvio-mail', json_encode($zeilen)], null, [], 20);
    [$alle, $suche, $b, $keine] = json_decode(substr($text, strrpos($text, "\n#") + 2), true);
    gleich(['rejected', 'rejected', 'bounced', 'sent'], array_column($alle, 'state'), 'neueste zuerst');
    gleich([['time' => '2026-12-27T21:00:02+01:00', 'from' => 'info@a.test', 'to' => 'kunde@gross.test', 'state' => 'sent', 'reason' => '250 ok (id 5)']], $suche);
    gleich(['info@b.test'], array_column($b, 'to'), 'Kunde sieht nur seine Domain');
    gleich([], $keine);

    $m = \Sernuvio\Core\MailSetup::class;
    foreach ([$m::thunderbird('a&b.test', 'mail.a.test'), $m::outlook('mail.a.test'), $m::appleProfile('info@a.test', 'mail.a.test'), $m::appleProfile('info@a.test', 'mail.a.test', 'a.test')] as $xml) {
        $x = simplexml_load_string($xml);
        wahr($x !== false && str_contains($xml, 'mail.a.test') && str_starts_with($xml, '<?xml'), 'gültiges XML');
    }
    $config = ['log_bases' => ['/var/www/vhosts'], 'socket_bases' => ['/run/php']];
    foreach (['nginx', 'apache'] as $server) {
        foreach ([0, 31005] as $port) {
            $conf = vhostFuerTest($server, ['nodePort' => $port, 'errorPages' => [], 'robots' => ['serve' => false, 'noindex' => false, 'mail' => true, 'dav' => true]]);
            wahr(str_contains($conf, 'mail-autodiscover.xml') && str_contains($conf, '127.0.0.1:5232'), $server . ' liefert die Dateien aus');
            gleich(null, checkContent($conf, $config), $server . ' besteht die Positivliste');
        }
    }
});

pruefe('Eigenes Zertifikat: Schlüssel, Namen, Kette und Laufzeit', static function (): void {
    $cnf = tempnam(sys_get_temp_dir(), 'sv');
    file_put_contents($cnf, "[req]\ndistinguished_name=d\n[d]\n[ca]\nbasicConstraints=CA:TRUE\n[s]\nsubjectAltName=DNS:a.test,DNS:*.a.test\n");
    $neu = static function (string $name, string $art, mixed $ca = null, mixed $caKey = null) use ($cnf): array {
        $o = ['config' => $cnf, 'digest_alg' => 'sha256', 'x509_extensions' => $art, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $k = openssl_pkey_new($o);
        $c = openssl_csr_sign(openssl_csr_new(['commonName' => $name], $k, $o), $ca, $caKey ?? $k, 30, $o, random_int(1, 99999));
        openssl_x509_export($c, $pem);
        openssl_pkey_export($k, $privat, null, $o);

        return [$pem, $privat, $c, $k];
    };
    $ca = $neu('Pruefstelle', 'ca');
    $s = $neu('a.test', 's', $ca[2], $ca[3]);
    $fremd = $neu('b.test', 's');
    unlink($cnf);
    $c = \Sernuvio\Core\CustomCertificate::class;
    // Falsche Reihenfolge, Windows-Zeilen und alles in einem Feld
    $r = $c::check(str_replace("\n", "\r\n", $ca[0] . $s[0] . $s[1]), '', ['a.test', 'www.a.test', 'c.test'], time());
    gleich([['a.test', '*.a.test'], ['c.test'], true], [$r['names'], $r['missing'], $r['chain']]);
    gleich(true, str_contains(strtok($r['pem'], "\n"), 'PRIVATE KEY') && strpos($r['pem'], $s[0]) < strpos($r['pem'], $ca[0]), 'Schlüssel, Zertifikat, Kette');
    gleich(false, $c::check($s[0], $s[1], ['a.test'], time())['chain'], 'fehlende Zwischenzertifikate');
    foreach (['error_match' => [$fremd[0], $s[1], ['a.test'], time()], 'error_key' => [$s[0], '', ['a.test'], time()], 'error_cert' => ['', $s[1], ['a.test'], time()], 'error_name' => [$s[0], $s[1], ['c.test'], time()],
        'error_expired' => [$s[0], $s[1], ['a.test'], time() + 40 * 86400], 'error_not_yet' => [$s[0], $s[1], ['a.test'], time() - 86400],
        'error_encrypted' => [$s[0], '-----BEGIN ENCRYPTED PRIVATE KEY-----', ['a.test'], time()], 'error_size' => [str_repeat('x', 70000), '', [], time()]] as $grund => $args) {
        $bekommen = 'angenommen';
        try {
            $c::check(...$args);
        } catch (RuntimeException $e) {
            $bekommen = $e->getMessage();
        }
        gleich(t('cert_own.' . $grund, ['domain' => 'c.test', 'names' => 'a.test, *.a.test']), $bekommen);
    }
});

echo $anzahl . ' Tests, ' . count($fehler) . ' fehlgeschlagen' . PHP_EOL;
foreach ($fehler as $zeile) {
    echo '  FEHLER ' . $zeile . PHP_EOL;
}
exit($fehler === [] ? 0 : 1);
