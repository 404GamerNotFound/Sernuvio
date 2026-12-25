<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Geräte, die Push-Mitteilungen bekommen. Eines je App-Schlüssel. */
final class PushDeviceRepository extends Repository
{
    public function find(int $tokenId): ?array
    {
        return $this->fetchOne('SELECT * FROM push_devices WHERE token_id = ?', [$tokenId]);
    }

    /** @param list<string> $known */
    public function save(int $tokenId, string $deviceToken, string $secret, bool $sandbox, string $label, string $language, array $known): void
    {
        // Dasselbe Gerät unter einem früheren Schlüssel bekäme jede Meldung doppelt
        $this->execute('DELETE FROM push_devices WHERE token_id = ? OR (device_token = ? AND label = ?)', [$tokenId, $deviceToken, $label]);
        $this->insert(
            'INSERT INTO push_devices (token_id, device_token, secret_encrypted, sandbox, label, language, known, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$tokenId, $deviceToken, $secret, $sandbox ? 1 : 0, $label, $language, json_encode($known), date('Y-m-d H:i:s')]
        );
    }

    public function delete(int $tokenId): void
    {
        $this->execute('DELETE FROM push_devices WHERE token_id = ?', [$tokenId]);
    }

    /** @param list<string> $known */
    public function setKnown(int $tokenId, array $known): void
    {
        $this->execute('UPDATE push_devices SET known = ? WHERE token_id = ?', [json_encode($known), $tokenId]);
    }

    /** @return list<array<string, mixed>> Geräte, deren App-Schlüssel noch gilt */
    public function active(string $now): array
    {
        return $this->fetchAll(
            "SELECT p.*, t.user_id FROM push_devices p
             JOIN api_tokens t ON t.id = p.token_id
             JOIN users u ON u.id = t.user_id
             WHERE t.kind = 'app' AND (t.expires_at IS NULL OR t.expires_at > ?) AND t.session_version = u.session_version
             ORDER BY t.user_id, p.token_id",
            [$now]
        );
    }
}
