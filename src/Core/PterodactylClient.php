<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Schlanker HTTP-Client für die Application- und Client-API von Pterodactyl.
 *
 * Nur Aufrufe, die Sernuvio braucht. TLS wird immer geprüft, Weiterleitungen
 * werden nicht gefolgt, damit der Schlüssel nie an einen anderen Host geht.
 * Der API-Schlüssel erscheint in keiner Fehlermeldung.
 */
final class PterodactylClient
{
    private const TIMEOUT = 20;
    private const MAX_RESPONSE = 8388608;
    private const ACCEPT = 'Application/vnd.pterodactyl.v1+json';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
    ) {
    }

    /** @param array<string, string> $query @return array<string, mixed> */
    public function get(string $path, array $query = [], int $limit = self::MAX_RESPONSE): array
    {
        return $this->json('GET', $path, null, $query, $limit);
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    public function post(string $path, array $body): array
    {
        return $this->json('POST', $path, $body, []);
    }

    /** @param ?array<string, mixed> $body @return array<string, mixed> */
    public function change(string $method, string $path, ?array $body = null): array
    {
        return $this->json($method, $path, $body, []);
    }

    /** @param array<string, string> $query */
    public function text(string $path, array $query): string
    {
        return $this->request('GET', $path, null, $query, 'application/json', 524288);
    }

    /** @param array<string, string> $query */
    public function write(string $path, array $query, string $contents): void
    {
        $this->request('POST', $path, $contents, $query, 'application/octet-stream');
    }

    /** @return list<array<string, mixed>> */
    public function items(string $path, array $query = [], int $limit = self::MAX_RESPONSE): array
    {
        $items = [];
        $page = 1;
        do {
            $response = $this->get($path, $query + ['page' => (string) $page], $limit);
            if (!is_array($response['data'] ?? null)) {
                throw new RuntimeException(t('games.error_unexpected'));
            }
            foreach ($response['data'] as $item) {
                $items[] = $item['attributes'];
            }
            ++$page;
        } while ($page <= (int) ($response['meta']['pagination']['total_pages'] ?? 1));

        return $items;
    }

    private function json(string $method, string $path, ?array $body, array $query, int $limit = self::MAX_RESPONSE): array
    {
        $raw = $this->request($method, $path, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $query, limit: $limit);
        if ($raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException(t('games.error_unexpected'));
        }

        return $data;
    }

    /**
     * @param array<string, string> $query
     */
    private function request(string $method, string $path, ?string $body, array $query, string $type = 'application/json', int $limit = self::MAX_RESPONSE): string
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException(t('games.error_curl'));
        }

        $url = rtrim($this->baseUrl, '/') . $path . ($query === [] ? '' : '?' . http_build_query($query));
        $curl = curl_init($url);

        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Accept: ' . self::ACCEPT,
            'Content-Type: ' . $type,
            'User-Agent: Sernuvio',
        ];

        $response = '';
        $tooLarge = false;
        curl_setopt_array($curl, [
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, &$tooLarge, $limit): int {
                if (strlen($response) + strlen($chunk) > $limit) {
                    $tooLarge = true;
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);

        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }

        $raw = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($tooLarge) {
            throw new RuntimeException(t('games.error_response_size'));
        }
        if ($raw === false) {
            // Die Fehlermeldung von curl enthält keinen Schlüssel, aber auch keine Adresse mit Zugangsdaten
            throw new RuntimeException(t('games.error_connection', ['error' => $error]));
        }

        if ($code < 200 || $code >= 300) {
            $data = json_decode($response, true);
            $detail = str_replace($this->apiKey, '[…]', (string) ($data['errors'][0]['detail'] ?? ('HTTP ' . $code)));

            throw new RuntimeException(t('games.error_api', ['detail' => $detail]), $code);
        }

        return $response;
    }
}
