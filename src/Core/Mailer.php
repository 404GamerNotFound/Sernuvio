<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\NotificationRepository;

/**
 * Versand einer Textmail über SMTP, ohne fremde Bibliothek.
 *
 * Unterstützt: unverschlüsselt, STARTTLS und SSL/TLS (Port 465). Die
 * Zertifikatsprüfung ist immer an. Anmeldung mit AUTH PLAIN oder AUTH LOGIN,
 * je nachdem, was der Server anbietet.
 *
 * Das Kennwort erscheint in keiner Fehlermeldung. Der Aufrufer übergibt es
 * im Klartext, nachdem er es entschlüsselt hat, und behält es nicht.
 */
final class Mailer
{
    private const TIMEOUT = 15;

    /**
     * @param array{host: string, port: int, encryption: string, user: string, password: string, from: string} $smtp
     */
    public static function send(array $smtp, string $to, string $subject, string $body): void
    {
        $host = trim($smtp['host']);
        $port = (int) $smtp['port'];
        $encryption = $smtp['encryption'];
        $from = self::clean($smtp['from']);
        $to = self::clean($to);

        if ($host === '' || $port < 1 || $port > 65535) {
            throw new RuntimeException(t('msg.smtp_server_oder_port_fehlt'));
        }

        if (!in_array($encryption, ['none', 'starttls', 'ssl'], true)) {
            throw new RuntimeException(t('msg.smtp_unbekannte_verschluesselung'));
        }

        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException(t('msg.smtp_absender_oder_empfaenger_ist_keine_gu'));
        }

        $socket = self::connect($host, $port, $encryption);
        $conn = new SmtpConnection($socket);

        try {
            $conn->expect(220);
            $ehlo = $conn->command('EHLO sernuvio.local', 250);

            if ($encryption === 'starttls') {
                $conn->command('STARTTLS', 220);
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException(t('msg.smtp_starttls_ist_fehlgeschlagen'));
                }
                $ehlo = $conn->command('EHLO sernuvio.local', 250);
            }

            if ($smtp['user'] !== '') {
                self::authenticate($conn, $ehlo, $smtp['user'], $smtp['password']);
            }

            $conn->command('MAIL FROM:<' . $from . '>', 250);
            $conn->command('RCPT TO:<' . $to . '>', [250, 251]);
            $conn->command('DATA', 354);
            $conn->write(self::message($from, $to, $subject, $body) . "\r\n.\r\n");
            $conn->expect(250);
            // Keine Antwort mehr abwarten: die Mail ist angenommen, und ein
            // Server, der danach die Leitung schließt, soll keinen Fehler melden.
            $conn->write("QUIT\r\n");
        } finally {
            fclose($socket);
        }
    }

    /** @return resource */
    private static function connect(string $host, int $port, string $encryption)
    {
        $scheme = $encryption === 'ssl' ? 'ssl' : 'tcp';
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]]);

        $errno = 0;
        $error = '';
        $socket = @stream_socket_client(
            sprintf('%s://%s:%d', $scheme, $host, $port),
            $errno,
            $error,
            self::TIMEOUT,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if ($socket === false) {
            throw new RuntimeException(t('msg.smtp_verbindung_zu_fehlgeschlagen', ['v1' => $host, 'v2' => $port, 'v3' => $error]));
        }

        stream_set_timeout($socket, self::TIMEOUT);

        return $socket;
    }

    private static function authenticate(SmtpConnection $conn, string $ehlo, string $user, string $password): void
    {
        $mechanisms = '';
        foreach (explode("\n", $ehlo) as $line) {
            if (preg_match('/^250[ -]AUTH[ =](.+)$/i', rtrim($line)) === 1) {
                $mechanisms = strtoupper((string) preg_replace('/^250[ -]AUTH[ =]/i', '', rtrim($line)));
            }
        }

        if (str_contains($mechanisms, 'PLAIN')) {
            $conn->command('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $password), 235);

            return;
        }

        if (str_contains($mechanisms, 'LOGIN')) {
            $conn->command('AUTH LOGIN', 334);
            $conn->command(base64_encode($user), 334);
            $conn->command(base64_encode($password), 235);

            return;
        }

        throw new RuntimeException(t('msg.smtp_der_server_bietet_keine_unterstuetzte'));
    }

    /** Eine Kopfzeile darf keinen Zeilenumbruch enthalten, sonst ließen sich weitere Kopfzeilen einschleusen. */
    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/[\r\n\x00]+/', ' ', $value));
    }

    private static function message(string $from, string $to, string $subject, string $body): string
    {
        $subjectHeader = '=?UTF-8?B?' . base64_encode(self::clean($subject)) . '?=';
        $encodedBody = rtrim(chunk_split(base64_encode(str_replace("\r\n", "\n", $body)), 76, "\r\n"));

        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'From: Sernuvio <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . $subjectHeader,
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@sernuvio.local>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];

        return implode("\r\n", $headers) . "\r\n\r\n" . $encodedBody;
    }

    /** Versandeinstellungen, oder null, wenn keine nutzbaren hinterlegt sind. @return array<string, mixed>|null */
    public static function configured(): ?array
    {
        $einstellungen = (new NotificationRepository())->settings();
        if (trim((string) ($einstellungen['smtp_host'] ?? '')) === ''
            || trim((string) ($einstellungen['from_address'] ?? '')) === '') {
            return null;
        }

        $kennwort = (string) ($einstellungen['smtp_password'] ?? '');

        return [
            'host' => (string) $einstellungen['smtp_host'],
            'port' => (int) ($einstellungen['smtp_port'] ?? 587),
            'encryption' => (string) ($einstellungen['smtp_encryption'] ?? 'starttls'),
            'user' => (string) ($einstellungen['smtp_user'] ?? ''),
            'password' => $kennwort === '' ? '' : Crypto::decrypt($kennwort),
            'from' => (string) $einstellungen['from_address'],
        ];
    }
}
