<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Die Git-Anbindungen der Webseiten. Je Webseite höchstens eine. */
final class GitRepository extends Repository
{
    /** Ohne das verschlüsselte Geheimnis: für die Anzeige. */
    public function forWebsite(int $websiteId): ?array
    {
        return $this->fetchOne(
            'SELECT id, website_id, url, branch, auth_mode, username, public_key, target_path,
                    cloned_at, last_commit, last_deployed_at, created_at, composer_after_deploy,
                    CASE WHEN secret_encrypted = \'\' THEN 0 ELSE 1 END AS has_secret,
                    CASE WHEN webhook_secret_encrypted = \'\' THEN 0 ELSE 1 END AS has_webhook
             FROM git_repositories WHERE website_id = ?',
            [$websiteId]
        );
    }

    /** Liegt das Ziel der Veröffentlichung im umbenannten Ordner der Webseite, zieht der gespeicherte Pfad mit. */
    public function moveTarget(int $websiteId, string $from, string $to): void
    {
        foreach ($this->fetchAll('SELECT id, target_path FROM git_repositories WHERE website_id = ?', [$websiteId]) as $z) {
            if (str_starts_with((string) $z['target_path'] . '/', $from . '/')) {
                $this->execute('UPDATE git_repositories SET target_path = ? WHERE id = ?', [$to . substr((string) $z['target_path'], strlen($from)), (int) $z['id']]);
            }
        }
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT id, website_id, url, branch, auth_mode, username, public_key, target_path,
                    cloned_at, last_commit, last_deployed_at, created_at, composer_after_deploy,
                    CASE WHEN secret_encrypted = \'\' THEN 0 ELSE 1 END AS has_secret,
                    CASE WHEN webhook_secret_encrypted = \'\' THEN 0 ELSE 1 END AS has_webhook
             FROM git_repositories WHERE id = ?',
            [$id]
        );
    }

    /** Mit Geheimnis. Nur für den Zugriff aufs Repository, nie für die Anzeige. */
    public function findWithSecret(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM git_repositories WHERE id = ?', [$id]);
    }

    public function findWithSecretForWebsite(int $websiteId): ?array
    {
        return $this->fetchOne('SELECT * FROM git_repositories WHERE website_id = ?', [$websiteId]);
    }

    public function create(
        int $websiteId,
        string $url,
        string $branch,
        string $authMode,
        string $username,
        string $secretEncrypted,
        string $publicKey,
        string $targetPath
    ): int {
        return $this->insert(
            'INSERT INTO git_repositories
                (website_id, url, branch, auth_mode, username, secret_encrypted, public_key, target_path)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$websiteId, $url, $branch, $authMode, $username, $secretEncrypted, $publicKey, $targetPath]
        );
    }

    /** Stammdaten ändern. Das Geheimnis bleibt, wenn null übergeben wird. */
    public function update(
        int $id,
        string $url,
        string $branch,
        string $authMode,
        string $username,
        string $targetPath,
        ?string $secretEncrypted = null,
        ?string $publicKey = null
    ): bool {
        $sql = 'UPDATE git_repositories
                SET url = ?, branch = ?, auth_mode = ?, username = ?, target_path = ?';
        $params = [$url, $branch, $authMode, $username, $targetPath];

        if ($secretEncrypted !== null) {
            $sql .= ', secret_encrypted = ?';
            $params[] = $secretEncrypted;
        }

        if ($publicKey !== null) {
            $sql .= ', public_key = ?';
            $params[] = $publicKey;
        }

        $sql .= ' WHERE id = ?';
        $params[] = $id;

        return $this->execute($sql, $params) > 0;
    }

    public function markCloned(int $id): bool
    {
        return $this->execute(
            'UPDATE git_repositories SET cloned_at = datetime(\'now\') WHERE id = ?',
            [$id]
        ) > 0;
    }

    public function markDeployed(int $id, string $commit): bool
    {
        return $this->execute(
            'UPDATE git_repositories SET last_commit = ?, last_deployed_at = datetime(\'now\') WHERE id = ?',
            [$commit, $id]
        ) > 0;
    }

    /** Setzt den Klonzeitpunkt und den veröffentlichten Stand zurück. */
    public function resetState(int $id): bool
    {
        return $this->execute(
            'UPDATE git_repositories SET cloned_at = NULL, last_commit = \'\', last_deployed_at = NULL WHERE id = ?',
            [$id]
        ) > 0;
    }

    /** Das verschlüsselte Webhook-Geheimnis, oder null, wenn das Repository nicht existiert. */
    public function setComposerAfterDeploy(int $id, bool $an): bool
    {
        return $this->execute('UPDATE git_repositories SET composer_after_deploy = ? WHERE id = ?', [$an ? 1 : 0, $id]) > 0;
    }

    public function webhookSecret(int $id): ?string
    {
        $zeile = $this->fetchOne('SELECT webhook_secret_encrypted FROM git_repositories WHERE id = ?', [$id]);

        return $zeile === null ? null : (string) $zeile['webhook_secret_encrypted'];
    }

    public function setWebhookSecret(int $id, string $verschluesselt): bool
    {
        return $this->execute(
            'UPDATE git_repositories SET webhook_secret_encrypted = ? WHERE id = ?',
            [$verschluesselt, $id]
        ) > 0;
    }

    public function delete(int $id): bool
    {
        return $this->execute('DELETE FROM git_repositories WHERE id = ?', [$id]) > 0;
    }

    /** Alle Verbindungen, für das reihum Aktualisieren aus einem Cronjob. @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->fetchAll(
            'SELECT g.id, g.website_id, g.branch, g.cloned_at, w.domain
             FROM git_repositories g
             JOIN websites w ON w.id = g.website_id
             ORDER BY w.domain'
        );
    }

    public function countAll(): int
    {
        return (int) $this->fetchOne('SELECT COUNT(*) AS c FROM git_repositories')['c'];
    }
}
