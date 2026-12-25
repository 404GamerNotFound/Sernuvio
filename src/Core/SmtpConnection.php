<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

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
                throw new \RuntimeException(t('msg.smtp_der_server_hat_die_verbindung_beendet'));
            }
            $reply .= $line;
        } while (isset($line[3]) && $line[3] === '-');

        return $reply;
    }
}
