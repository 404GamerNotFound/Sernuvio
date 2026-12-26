<?php
declare(strict_types=1);

namespace Plugin\Demo;

use PDO;

/** Klassen eines Plugins liegen in src/ und heißen Plugin\<Kennung>\… */
final class Notes
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function get(int $website): string
    {
        $s = $this->db->prepare('SELECT text FROM plugin_demo_notes WHERE website_id = ?');
        $s->execute([$website]);

        return (string) $s->fetchColumn();
    }

    public function set(int $website, string $text): void
    {
        $this->db->prepare('DELETE FROM plugin_demo_notes WHERE website_id = ?')->execute([$website]);
        if ($text !== '') {
            $this->db->prepare('INSERT INTO plugin_demo_notes (website_id, text, updated_at) VALUES (?, ?, ?)')
                ->execute([$website, $text, gmdate('Y-m-d H:i:s')]);
        }
    }

    /** @return list<array{website_id: int, domain: string, text: string}> */
    public function all(): array
    {
        return $this->db->query('SELECT n.website_id, w.domain, n.text FROM plugin_demo_notes n JOIN websites w ON w.id = n.website_id ORDER BY n.updated_at DESC')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Notizen gelöschter Webseiten entfernen. */
    public function cleanup(): void
    {
        $this->db->exec('DELETE FROM plugin_demo_notes WHERE website_id NOT IN (SELECT id FROM websites)');
    }
}
