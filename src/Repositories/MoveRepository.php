<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use InvalidArgumentException;
use Sernuvio\Core\Repository;

/** Einstellungen einer Webseite als Zeilen mitnehmen (Core\MovePackage) und den Server in ihrem Eintrag umstellen. */
final class MoveRepository extends Repository
{
    /** Tabellen mit website_id, deren Zeilen unverändert auf einen anderen Server passen. */
    public const TABLES = ['website_redirects', 'website_hotlink', 'website_php_settings', 'website_robots', 'website_headers',
        'website_blocking', 'website_maintenance', 'website_cache', 'website_error_pages', 'protected_dirs', 'cron_tasks'];

    /** @return list<array<string, mixed>> */
    public function rows(string $table, int $websiteId): array
    {
        return $this->fetchAll('SELECT * FROM ' . self::table($table) . ' WHERE website_id = ?', [$websiteId]);
    }

    /** @param array<string, mixed> $row Spalten, die es hier nicht gibt, fallen weg */
    public function put(string $table, int $websiteId, array $row): int
    {
        $da = $this->columns(self::table($table));
        unset($row['id']);
        $row = array_filter(array_intersect_key(['website_id' => $websiteId] + $row, array_flip($da)),
            static fn (mixed $wert): bool => $wert === null || is_scalar($wert));
        $row['website_id'] = $websiteId;

        return $this->insert('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES ('
            . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
    }

    public function clear(int $websiteId): void
    {
        foreach (self::TABLES as $table) {
            $this->execute('DELETE FROM ' . $table . ' WHERE website_id = ?', [$websiteId]);
        }
    }

    /** Die Webseite liegt jetzt auf diesem Server; null = hier. */
    public function assign(int $websiteId, ?int $server, string $key, string $root, string $version, string $status): void
    {
        $this->execute('UPDATE websites SET hosting_server_id = ?, hosting_key = ?, document_root = ?, php_version = ?, status = ?, vhost_managed = ?, ssl_enabled = 0, fpm_pool = 0 WHERE id = ?',
            [$server, $key, $root, $version, $status, $server === null ? 1 : 0, $websiteId]);
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        $abfrage = \Sernuvio\Core\Database::connection()->query('SELECT * FROM ' . $table . ' WHERE 1 = 0');
        $aus = [];
        for ($i = 0; $i < $abfrage->columnCount(); $i++) {
            $aus[] = (string) $abfrage->getColumnMeta($i)['name'];
        }

        return $aus;
    }

    private static function table(string $table): string
    {
        return in_array($table, self::TABLES, true) ? $table : throw new InvalidArgumentException('table');
    }
}
