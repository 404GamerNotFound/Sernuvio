<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;
use Sernuvio\Core\WebsiteLogin;

/** Der Anmeldedienst einer Webseite: Anwender, Freigaben, Codes und Zugriffsmerkmale. */
final class WebsiteLoginRepository extends Repository
{
    // --- Anwender ----------------------------------------------------------

    public function forWebsite(int $websiteId): ?array
    {
        return $this->fetchOne('SELECT * FROM website_login_clients WHERE website_id = ?', [$websiteId]);
    }

    public function findByClientId(string $clientId): ?array
    {
        return $this->fetchOne('SELECT * FROM website_login_clients WHERE client_id = ?', [$clientId]);
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->fetchAll(
            'SELECT c.*, w.domain, w.name AS website_name
             FROM website_login_clients c JOIN websites w ON w.id = c.website_id
             ORDER BY w.domain'
        );
    }

    public function create(int $websiteId, string $clientId, string $secretHash, string $redirectUris, string $access): int
    {
        return $this->insert(
            'INSERT INTO website_login_clients (website_id, client_id, secret_hash, redirect_uris, access)
             VALUES (?, ?, ?, ?, ?)',
            [$websiteId, $clientId, $secretHash, $redirectUris, $access]
        );
    }

    public function update(int $id, string $redirectUris, string $access, bool $enabled): bool
    {
        return $this->execute(
            'UPDATE website_login_clients SET redirect_uris = ?, access = ?, enabled = ? WHERE id = ?',
            [$redirectUris, $access, $enabled ? 1 : 0, $id]
        ) > 0;
    }

    public function setSecret(int $id, string $secretHash): bool
    {
        return $this->execute('UPDATE website_login_clients SET secret_hash = ? WHERE id = ?', [$secretHash, $id]) > 0;
    }

    /**
     * Den Anmeldedienst abschaffen.
     *
     * Codes, Zugriffsmerkmale und Zustimmungen hängen per Fremdschlüssel
     * daran und gehen mit. Wer wieder einen Dienst einrichtet, bekommt eine
     * neue Kennung und ein neues Geheimnis — die alten gelten nirgends mehr.
     */
    public function delete(int $id): bool
    {
        return $this->execute('DELETE FROM website_login_clients WHERE id = ?', [$id]) > 0;
    }

    // --- Namentliche Freigabe ---------------------------------------------

    /** @return list<int> */
    public function members(int $clientId): array
    {
        $ids = [];
        foreach ($this->fetchAll('SELECT user_id FROM website_login_members WHERE client_id = ?', [$clientId]) as $zeile) {
            $ids[] = (int) $zeile['user_id'];
        }

        return $ids;
    }

    /** @param list<int> $userIds */
    public function replaceMembers(int $clientId, array $userIds): void
    {
        $this->execute('DELETE FROM website_login_members WHERE client_id = ?', [$clientId]);

        foreach (array_values(array_unique($userIds)) as $userId) {
            $this->execute(
                'INSERT OR IGNORE INTO website_login_members (client_id, user_id) VALUES (?, ?)',
                [$clientId, $userId]
            );
        }
    }

    // --- Zustimmung --------------------------------------------------------

    public function hasConsent(int $clientId, int $userId, string $scope): bool
    {
        $zeile = $this->fetchOne(
            'SELECT scope FROM website_login_consent WHERE client_id = ? AND user_id = ?',
            [$clientId, $userId]
        );
        if ($zeile === null) {
            return false;
        }

        // Fragt die Webseite mehr ab als beim letzten Mal, wird erneut
        // gefragt. Eine Zustimmung zu "wer ich bin" ist keine Zustimmung zu
        // "und meine E-Mail-Adresse".
        $zugestimmt = WebsiteLogin::scopes((string) $zeile['scope']);
        foreach (WebsiteLogin::scopes($scope) as $bereich) {
            if (!in_array($bereich, $zugestimmt, true)) {
                return false;
            }
        }

        return true;
    }

    public function rememberConsent(int $clientId, int $userId, string $scope): void
    {
        $this->execute(
            'INSERT INTO website_login_consent (client_id, user_id, scope) VALUES (?, ?, ?)
             ON CONFLICT (client_id, user_id) DO UPDATE SET scope = excluded.scope',
            [$clientId, $userId, $scope]
        );
    }

    public function forgetConsent(int $clientId): int
    {
        return $this->execute('DELETE FROM website_login_consent WHERE client_id = ?', [$clientId]);
    }

    // --- Codes -------------------------------------------------------------

    /** @param list<string> $scopes */
    public function createCode(
        string $codeHash,
        int $clientId,
        int $userId,
        string $redirectUri,
        string $challenge,
        string $nonce,
        array $scopes,
        int $userVersion,
        int $expiresAt
    ): int {
        return $this->insert(
            'INSERT INTO website_login_codes
                (code_hash, client_id, user_id, redirect_uri, challenge, nonce, scope, user_version, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$codeHash, $clientId, $userId, $redirectUri, $challenge, $nonce,
                implode(' ', $scopes), $userVersion, $this->stamp($expiresAt)]
        );
    }

    /**
     * Den Code einlösen: holen und im gleichen Zug löschen.
     *
     * Gelöscht wird über die Anzahl betroffener Zeilen. Zwei gleichzeitige
     * Einlösungen sehen beide die Zeile; nur bei einer von beiden trifft das
     * DELETE sie noch an. So gilt der Code wirklich einmal, auch ohne
     * Transaktion um beides.
     */
    public function claimCode(string $codeHash): ?array
    {
        $zeile = $this->fetchOne('SELECT * FROM website_login_codes WHERE code_hash = ?', [$codeHash]);
        if ($zeile === null) {
            return null;
        }

        if ($this->execute('DELETE FROM website_login_codes WHERE id = ?', [(int) $zeile['id']]) !== 1) {
            return null;
        }

        return $zeile;
    }

    // --- Zugriffsmerkmale --------------------------------------------------

    /** @param list<string> $scopes */
    public function createToken(string $tokenHash, int $clientId, int $userId, array $scopes, int $userVersion, int $expiresAt): int
    {
        return $this->insert(
            'INSERT INTO website_login_tokens (token_hash, client_id, user_id, scope, user_version, expires_at)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$tokenHash, $clientId, $userId, implode(' ', $scopes), $userVersion, $this->stamp($expiresAt)]
        );
    }

    public function findToken(string $tokenHash): ?array
    {
        return $this->fetchOne(
            "SELECT t.*, c.client_id AS client_key, c.enabled, c.website_id
             FROM website_login_tokens t JOIN website_login_clients c ON c.id = t.client_id
             WHERE t.token_hash = ? AND t.expires_at > datetime('now')",
            [$tokenHash]
        );
    }

    public function countTokens(int $clientId): int
    {
        $zeile = $this->fetchOne(
            "SELECT COUNT(*) AS anzahl FROM website_login_tokens
             WHERE client_id = ? AND expires_at > datetime('now')",
            [$clientId]
        );

        return (int) ($zeile['anzahl'] ?? 0);
    }

    /** Alle laufenden Anmeldungen einer Webseite beenden. */
    public function revokeTokens(int $clientId): int
    {
        return $this->execute('DELETE FROM website_login_tokens WHERE client_id = ?', [$clientId]);
    }

    /**
     * Abgelaufene Codes und Merkmale wegräumen.
     *
     * Läuft bei jeder Ausstellung mit. Ein eigener Zeitplan wäre eine
     * Stellschraube mehr, die vergessen werden kann; hier räumt der auf, der
     * auch Dreck macht.
     */
    public function purgeExpired(): void
    {
        $this->execute("DELETE FROM website_login_codes WHERE expires_at <= datetime('now')");
        $this->execute("DELETE FROM website_login_tokens WHERE expires_at <= datetime('now')");
    }

    private function stamp(int $zeitpunkt): string
    {
        return gmdate('Y-m-d H:i:s', $zeitpunkt);
    }
}
