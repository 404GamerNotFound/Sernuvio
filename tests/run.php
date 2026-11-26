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

// --- Übersetzungen ---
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
