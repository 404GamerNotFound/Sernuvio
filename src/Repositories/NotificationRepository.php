<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Versandeinstellungen für Benachrichtigungen und der Zustand je Meldung. */
final class NotificationRepository extends Repository
{
    /** @return array<string, mixed> */
    public function settings(): array
    {
        return $this->fetchOne('SELECT * FROM notification_settings WHERE id = 1') ?? [];
    }

    /** @param array<string, mixed> $v */
    public function saveSettings(array $v): void
    {
        $this->execute(
            'UPDATE notification_settings SET
                enabled = ?, smtp_host = ?, smtp_port = ?, smtp_encryption = ?, smtp_user = ?,
                smtp_password = ?, from_address = ?, to_address = ?, cpu_percent = ?,
                memory_percent = ?, disk_percent = ?, notify_failed_tasks = ?, webhook_url = ?, updated_at = ?
             WHERE id = 1',
            [
                (int) $v['enabled'], (string) $v['smtp_host'], (int) $v['smtp_port'],
                (string) $v['smtp_encryption'], (string) $v['smtp_user'], (string) $v['smtp_password'],
                (string) $v['from_address'], (string) $v['to_address'], (int) $v['cpu_percent'],
                (int) $v['memory_percent'], (int) $v['disk_percent'], (int) $v['notify_failed_tasks'],
                (string) $v['webhook_url'],
                (string) $v['updated_at'],
            ]
        );
    }

    /** @return ?array{alert_key: string, active: int, last_sent_at: ?string} */
    public function state(string $key): ?array
    {
        return $this->fetchOne('SELECT * FROM notification_state WHERE alert_key = ?', [$key]);
    }

    /** @param list<string> $keys */
    public function forget(array $keys): void
    {
        foreach ($keys as $key) {
            $this->execute('DELETE FROM notification_state WHERE alert_key = ?', [$key]);
        }
    }

    /** Ohne Versandzeit bleibt die bisherige erhalten. */
    public function setState(string $key, bool $active, ?string $sentAt): void
    {
        $this->execute(
            'INSERT INTO notification_state (alert_key, active, last_sent_at) VALUES (?, ?, ?)
             ON CONFLICT(alert_key) DO UPDATE SET
                active = excluded.active,
                last_sent_at = COALESCE(excluded.last_sent_at, notification_state.last_sent_at)',
            [$key, (int) $active, $sentAt]
        );
    }
}
