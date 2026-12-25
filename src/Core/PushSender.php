<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\PushDeviceRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Push-Mitteilungen an die App: dieselben Hinweise wie in der Übersicht (Alerts).
 *
 * Apple nimmt Mitteilungen nur mit dem Schlüssel des App-Anbieters an. Der gehört
 * nicht auf fremde Server, deshalb geht jede Mitteilung über einen Versanddienst
 * (`push.relay_url`, Quelltext im Repository der App unter relay/). Der sieht nur
 * die Gerätekennung und einen verschlüsselten Block: den Schlüssel dazu kennen
 * allein dieses Panel und das Gerät. Ohne eingetragenen Dienst ist alles aus.
 */
final class PushSender
{
    public const DEVICE = '/^[a-f0-9]{64,200}$/D';

    public static function relayUrl(): string
    {
        $url = (string) App::config('push.relay_url', '');

        return str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : '';
    }

    public static function isEnabled(): bool
    {
        return self::relayUrl() !== '' && function_exists('curl_init');
    }

    /**
     * AES-256-GCM in der Form, die CryptoKit als `combined` liest:
     * Nonce (12) + Geheimtext + Prüfwert (16), Base64.
     *
     * @param array<string, mixed> $data
     */
    public static function encrypt(array $data, string $key): string
    {
        if (strlen($key) !== 32) {
            throw new RuntimeException('Push-Schlüssel hat die falsche Länge.');
        }
        $nonce = random_bytes(12);
        $tag = '';
        $text = openssl_encrypt((string) json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($text === false) {
            throw new RuntimeException('Push-Mitteilung ließ sich nicht verschlüsseln.');
        }

        return base64_encode($nonce . $text . $tag);
    }

    /**
     * Was neu ist. Kleinigkeiten melden sich nicht.
     *
     * @param list<array<string, mixed>> $alerts
     * @param list<string> $known
     * @return list<array<string, mixed>>
     */
    public static function fresh(array $alerts, array $known): array
    {
        return array_values(array_filter($alerts, static fn (array $a): bool => $a['level'] !== 'low' && !in_array($a['key'], $known, true)));
    }

    /**
     * Inhalt einer Mitteilung. Apple erlaubt 4 KB; die Texte bleiben deshalb kurz.
     *
     * @param list<array<string, mixed>> $fresh
     * @return array<string, mixed>
     */
    public static function message(array $fresh, string $label): array
    {
        $kurz = static fn (string $text, int $max): string => mb_strimwidth($text, 0, $max, '…');
        $erste = $fresh[0];
        $eine = count($fresh) === 1;

        return [
            'title' => $eine ? $kurz((string) $erste['title'], 160) : t('push.several', ['count' => count($fresh)]),
            'body' => $eine ? $kurz((string) $erste['detail'], 240)
                : implode("\n", array_map(static fn (array $a): string => $kurz((string) $a['title'], 120), array_slice($fresh, 0, 4))),
            'panel' => $label,
            'key' => $eine ? (string) $erste['key'] : '',
            'path' => $eine ? (string) $erste['path'] : '/',
            'website_id' => $eine ? $erste['website_id'] : null,
        ];
    }

    /** Alle Geräte durchgehen; aufgerufen vom Planer. Rückgabe: verschickte Mitteilungen. */
    public function run(): int
    {
        if (!self::isEnabled()) {
            return 0;
        }
        $geraete = new PushDeviceRepository();
        $sprache = Translator::locale();
        $hinweise = [];
        $gesendet = 0;
        try {
            foreach ($geraete->active(date('Y-m-d H:i:s')) as $geraet) {
                $id = (int) $geraet['user_id'];
                Translator::use((string) $geraet['language']);
                $hinweise[$id . $geraet['language']] ??= $this->alerts($id);
                $offen = $hinweise[$id . $geraet['language']];
                $bekannt = (array) json_decode((string) $geraet['known'], true);
                $neu = self::fresh($offen, $bekannt);
                $jetzt = array_column($offen, 'key');
                if ($neu !== []) {
                    $status = $this->send($geraet, self::message($neu, (string) $geraet['label']));
                    if ($status === 410) {
                        // Apple kennt das Gerät nicht mehr: App gelöscht oder Mitteilungen aus
                        $geraete->delete((int) $geraet['token_id']);
                        continue;
                    }
                    if ($status !== 200) {
                        continue; // Stand unverändert, der nächste Takt versucht es wieder
                    }
                    $gesendet++;
                }
                if ($jetzt !== $bekannt) {
                    $geraete->setKnown((int) $geraet['token_id'], $jetzt);
                }
            }
        } finally {
            Translator::use($sprache);
        }

        return $gesendet;
    }

    /** @return list<array<string, mixed>> */
    private function alerts(int $userId): array
    {
        $user = (new UserRepository())->find($userId);
        if ($user === null) {
            return [];
        }
        $admin = Role::isAdmin((string) $user['role']);
        $websites = new WebsiteRepository();

        return Alerts::collect($admin ? $websites->all() : $websites->allForUser($userId), $admin, $userId);
    }

    /** @param array<string, mixed> $geraet @param array<string, mixed> $nachricht */
    private function send(array $geraet, array $nachricht): int
    {
        $schluessel = base64_decode(Crypto::decrypt((string) $geraet['secret_encrypted']), true);
        $curl = curl_init(self::relayUrl());
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'device' => (string) $geraet['device_token'],
                'sandbox' => (int) $geraet['sandbox'] === 1,
                'payload' => self::encrypt($nachricht, (string) $schluessel),
            ], JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
        ]);
        curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status !== 200 && $status !== 410) {
            error_log('Push: Versanddienst antwortet mit ' . $status . ' ' . curl_error($curl));
        }

        return $status;
    }
}
