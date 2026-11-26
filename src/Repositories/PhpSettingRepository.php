<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\PhpSettings;
use Sernuvio\Core\Repository;

/** PHP-Einstellungen je Webseite. Eine Zeile je gesetzter Einstellung. */
final class PhpSettingRepository extends Repository
{
    /**
     * Die gesetzten Werte einer Webseite als Name => Wert.
     *
     * @return array<string, string>
     */
    public function forWebsite(int $websiteId): array
    {
        $aus = [];

        foreach ($this->fetchAll(
            'SELECT name, value FROM website_php_settings WHERE website_id = ? ORDER BY name',
            [$websiteId]
        ) as $zeile) {
            $name = (string) $zeile['name'];

            // Was nicht mehr auf der Positivliste steht, zählt nicht mehr
            if (PhpSettings::isAllowed($name)) {
                $aus[$name] = (string) $zeile['value'];
            }
        }

        return $aus;
    }

    public function set(int $websiteId, string $name, string $value): void
    {
        $this->execute(
            'INSERT INTO website_php_settings (website_id, name, value, updated_at)
             VALUES (?, ?, ?, datetime(\'now\'))
             ON CONFLICT (website_id, name) DO UPDATE SET
                 value = excluded.value,
                 updated_at = excluded.updated_at',
            [$websiteId, $name, $value]
        );
    }

    public function unset(int $websiteId, string $name): void
    {
        $this->execute(
            'DELETE FROM website_php_settings WHERE website_id = ? AND name = ?',
            [$websiteId, $name]
        );
    }

    public function clear(int $websiteId): int
    {
        return $this->execute('DELETE FROM website_php_settings WHERE website_id = ?', [$websiteId]);
    }

    public function countForWebsite(int $websiteId): int
    {
        $zeile = $this->fetchOne(
            'SELECT COUNT(*) AS anzahl FROM website_php_settings WHERE website_id = ?',
            [$websiteId]
        );

        return (int) ($zeile['anzahl'] ?? 0);
    }
}
