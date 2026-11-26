<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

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
            throw new RuntimeException('SMTP: Server oder Port fehlt.');
        }

        if (!in_array($encryption, ['none', 'starttls', 'ssl'], true)) {
            throw new RuntimeException('SMTP: unbekannte Verschlüsselung.');
        }

        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('SMTP: Absender oder Empfänger ist keine gültige Adresse.');
        }

        $socket = self::connect($host, $port, $encryption);
        $conn = new SmtpConnection($socket);

        try {
            $conn->expect(220);
            $ehlo = $conn->command('EHLO sernuvio.local', 250);

            if ($encryption === 'starttls') {
                $conn->command('STARTTLS', 220);
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('SMTP: STARTTLS ist fehlgeschlagen.');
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
            throw new RuntimeException('SMTP: Verbindung zu ' . $host . ':' . $port . ' fehlgeschlagen (' . $error . ').');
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

        throw new RuntimeException('SMTP: Der Server bietet keine unterstützte Anmeldung an (PLAIN oder LOGIN).');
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
}

/** Ein Gespräch mit dem Server: Befehle senden, Antworten lesen. */
final class SmtpConnection
{
    /** @param resource $socket */
    public function __construct(private $socket)
    {
    }

    /** @param int|list<int> $expected */
    public function command(string $line, int|array $expected): string
    {
        $this->write($line . "\r\n");

        return $this->expect($expected);
    }

    /** @param int|list<int> $expected */
    public function expect(int|array $expected): string
    {
        $reply = $this->read();
        $code = (int) substr($reply, 0, 3);
        $allowed = is_array($expected) ? $expected : [$expected];

        if (!in_array($code, $allowed, true)) {
            throw new \RuntimeException('SMTP: unerwartete Antwort (' . $code . ').');
        }

        return $reply;
    }

    public function write(string $data): void
    {
        if (fwrite($this->socket, $data) === false) {
            throw new \RuntimeException('SMTP: Senden fehlgeschlagen.');
        }
    }

    /** Liest alle Zeilen einer Antwort. Eine Fortsetzungszeile hat „-“ statt „ “ nach dem Code. */
    private function read(): string
    {
        $reply = '';
        do {
            $line = fgets($this->socket, 1024);
            if ($line === false) {
                throw new \RuntimeException('SMTP: Der Server hat die Verbindung beendet.');
            }
            $reply .= $line;
        } while (isset($line[3]) && $line[3] === '-');

        return $reply;
    }
}
