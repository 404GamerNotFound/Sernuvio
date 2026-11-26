<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/** A single local request to the website's FPM pool, never to the panel pool. */
final class CmsFastCgi
{
    private const REQUEST_ID = 1;

    public static function install(string $socket, string $script, string $root, array $data): string
    {
        $stream = @stream_socket_client('unix://' . $socket, $error, $message, 5);
        if ($stream === false) {
            throw new RuntimeException('php');
        }
        stream_set_timeout($stream, 180);
        try {
            $body = json_encode($data, JSON_THROW_ON_ERROR);
            $params = [
                'GATEWAY_INTERFACE' => 'CGI/1.1',
                'REQUEST_METHOD' => 'POST',
                'CONTENT_TYPE' => 'application/json',
                'CONTENT_LENGTH' => (string) strlen($body),
                'SCRIPT_FILENAME' => $script,
                'SCRIPT_NAME' => '/index.php',
                'REQUEST_URI' => '/',
                'DOCUMENT_ROOT' => $root,
                'SERVER_PROTOCOL' => 'HTTP/1.1',
                'SERVER_PORT' => '80',
                'HTTP_HOST' => $data['domain'],
                'SERVER_NAME' => $data['domain'],
                'REMOTE_ADDR' => '127.0.0.1',
            ];
            $encoded = '';
            foreach ($params as $name => $value) {
                $encoded .= self::length(strlen($name)) . self::length(strlen($value)) . $name . $value;
            }

            self::send($stream, 1, pack('nCxxxxx', 1, 0));
            self::send($stream, 4, $encoded);
            self::send($stream, 4, '');
            self::send($stream, 5, $body);
            self::send($stream, 5, '');

            $output = '';
            do {
                $header = unpack('Cversion/Ctype/nid/nlength/Cpadding/x', self::read($stream, 8));
                if ($header['version'] !== 1 || $header['id'] !== self::REQUEST_ID) {
                    throw new RuntimeException('setup');
                }
                $content = self::read($stream, $header['length']);
                self::read($stream, $header['padding']);
                if ($header['type'] === 6) {
                    $output .= $content;
                    if (strlen($output) > 65536) {
                        throw new RuntimeException('setup');
                    }
                }
            } while ($header['type'] !== 3);

            return trim(explode("\r\n\r\n", $output, 2)[1] ?? '');
        } finally {
            fclose($stream);
        }
    }

    private static function length(int $bytes): string
    {
        return $bytes < 128 ? chr($bytes) : pack('N', $bytes | 0x80000000);
    }

    private static function send($stream, int $type, string $content): void
    {
        $packet = pack('CCnnCC', 1, $type, self::REQUEST_ID, strlen($content), 0, 0) . $content;
        while ($packet !== '') {
            $length = fwrite($stream, $packet);
            if ($length === false || $length === 0) {
                throw new RuntimeException('setup');
            }
            $packet = substr($packet, $length);
        }
    }

    private static function read($stream, int $length): string
    {
        $content = '';
        while (strlen($content) < $length) {
            $chunk = fread($stream, $length - strlen($content));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('setup');
            }
            $content .= $chunk;
        }

        return $content;
    }
}
