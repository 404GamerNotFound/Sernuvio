<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use DomainException;
use Sernuvio\Core\Database;
use Sernuvio\Core\Repository;
use Sernuvio\Core\Role;

final class UserRepository extends Repository
{
    private const PUBLIC_COLUMNS = 'id, email, name, role, created_at, session_version, plan_id, hosting_server_id,
        reseller, reseller_id, member_only, notices, locale, suspended_at, suspend_reason, max_games, max_game_memory_mb, max_game_disk_mb, max_game_cpu_percent, max_vms, max_vm_cpu, max_vm_memory_mb, max_vm_disk_gb,
        max_mail_domains, max_mailboxes, max_mail_aliases, max_mail_storage_mb, mailbox_quota_mb, email_unproven, username';

    /** @param array<string, ?int> $limits NULL übernimmt den Wert aus dem Paket */
    public function setMailLimits(int $id, array $limits): void
    {
        $this->execute("UPDATE users SET max_mail_domains = ?, max_mailboxes = ?, max_mail_aliases = ?,
            max_mail_storage_mb = ?, mailbox_quota_mb = ? WHERE id = ? AND role = 'user'", [
            $limits['max_mail_domains'], $limits['max_mailboxes'], $limits['max_mail_aliases'],
            $limits['max_mail_storage_mb'], $limits['mailbox_quota_mb'], $id,
        ]);
    }

    public function setGameLimits(int $id, array $limits): void
    {
        $this->execute("UPDATE users SET max_games = ?, max_game_memory_mb = ?,
            max_game_disk_mb = ?, max_game_cpu_percent = ? WHERE id = ? AND role = 'user'", [
            $limits['max_games'], $limits['max_game_memory_mb'], $limits['max_game_disk_mb'],
            $limits['max_game_cpu_percent'], $id,
        ]);
    }

    /** @param array<string, ?int> $limits NULL übernimmt den Wert aus dem Paket */
    public function setVmLimits(int $id, array $limits): void
    {
        $this->execute("UPDATE users SET max_vms = ?, max_vm_cpu = ?, max_vm_memory_mb = ?, max_vm_disk_gb = ? WHERE id = ? AND role = 'user'",
            [$limits['max_vms'], $limits['max_vm_cpu'], $limits['max_vm_memory_mb'], $limits['max_vm_disk_gb'], $id]);
    }

    public function setHostingServer(int $id, ?int $server): void
    {
        $this->execute("UPDATE users SET hosting_server_id = ? WHERE id = ? AND role = 'user'", [$server, $id]);
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->fetchAll(
            'SELECT ' . self::PUBLIC_COLUMNS . ',
                    (SELECT COUNT(*) FROM user_website_access a WHERE a.user_id = users.id) AS access_count,
                    (SELECT p.name FROM plans p WHERE p.id = users.plan_id) AS plan_name,
                    (SELECT COUNT(*) FROM websites w WHERE w.owner_id = users.id) AS website_count
             FROM users
             ORDER BY role, name'
        );
    }

    /**
     * Konten, denen eine Webseite gehören kann. Administratoren sind keine
     * Kunden; ihnen etwas zuzuweisen hieße nur, das Feld zu füllen.
     *
     * @return list<array<string, mixed>>
     */
    public function allWithoutAdmins(): array
    {
        return $this->fetchAll(
            "SELECT id, email, name, role, plan_id FROM users WHERE role = 'user' ORDER BY name"
        );
    }

    /**
     * Die Kennungen aller Konten eines Pakets.
     * @return list<int>
     */
    public function idsForPlan(int $planId): array
    {
        return array_map(
            static fn (array $zeile): int => (int) $zeile['id'],
            $this->fetchAll('SELECT id FROM users WHERE plan_id = ?', [$planId])
        );
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT ' . self::PUBLIC_COLUMNS . ' FROM users WHERE id = ?', [$id]);
    }

    /** Liefert auch password_hash. Nur für die Anmeldung verwenden. */
    /**
     * Mit Passwort-Hash. Nur zum Prüfen eines Passworts — find() lässt ihn
     * bewusst weg, damit er nicht durch die halbe Anwendung gereicht wird.
     */
    public function findWithHash(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM users WHERE id = ?', [$id]);
    }

    public function findByEmail(string $email): ?array
    {
        $email = trim($email);
        $exact = $this->fetchOne('SELECT * FROM users WHERE email = ?', [$email]);
        if ($exact !== null) {
            return $exact;
        }

        // Bei alten Konten mit mehreren Schreibweisen bleibt nur der exakte Login eindeutig.
        $matches = $this->fetchAll('SELECT * FROM users WHERE LOWER(email) = LOWER(?) LIMIT 2', [$email]);

        return count($matches) === 1 ? $matches[0] : null;
    }

    /** Für die Anmeldung: E-Mail-Adresse oder Benutzername. Ein Benutzername enthält nie ein @. */
    public function findByLogin(string $login): ?array
    {
        $login = trim($login);

        return str_contains($login, '@') ? $this->findByEmail($login)
            : ($login === '' ? null : $this->fetchOne('SELECT * FROM users WHERE username = ?', [strtolower($login)]) ?? $this->findByEmail($login));
    }

    /** '' oder der Schlüssel der Meldung. Ohne @, sonst ließe sich die Adresse eines anderen belegen. */
    public static function usernameProblem(string $username): string
    {
        return preg_match('/^[a-z0-9][a-z0-9._-]{2,31}$/D', $username) === 1 ? '' : 'account.username_invalid';
    }

    /** Leer nimmt den Namen weg. false: schon vergeben. */
    public function updateUsername(int $id, string $username): bool
    {
        if ($username === '') {
            $this->execute('UPDATE users SET username = NULL WHERE id = ?', [$id]);

            return true;
        }

        return $this->execute('UPDATE users SET username = ? WHERE id = ? AND NOT EXISTS (SELECT 1 FROM users o WHERE o.username = ? AND o.id <> ?)',
            [$username, $id, $username, $id]) > 0;
    }

    public function create(string $email, string $name, string $passwordHash, string $role): int
    {
        $inserted = $this->execute(
            'INSERT INTO users (email, name, password_hash, role)
             SELECT ?, ?, ?, ? WHERE NOT EXISTS (SELECT 1 FROM users WHERE LOWER(email) = LOWER(?))',
            [$email, $name, $passwordHash, $role, $email]
        );
        if ($inserted !== 1) {
            throw new DomainException('Email address already in use.');
        }

        return (int) Database::connection()->lastInsertId();
    }

    /**
     * Neues Passwort — und im gleichen Zug ein Schritt in der Sitzungszählung.
     *
     * Beides gehört zusammen in eine Anweisung: wer ein Passwort ändert, will
     * nicht, dass die alte Sitzung weiterläuft. Setzt ein Administrator das
     * Passwort eines übernommenen Kontos zurück, endet damit auch der Zugriff,
     * der ihn dazu gebracht hat. Wer sein eigenes Passwort ändert, bleibt
     * angemeldet: dort wird der neue Stand in die eigene Sitzung übernommen
     * (siehe Auth::refreshSessionVersion()).
     */
    public function updatePassword(int $id, string $passwordHash): bool
    {
        return $this->execute(
            'UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?',
            [$passwordHash, $id]
        ) > 0;
    }

    public function sessionVersion(int $id): int
    {
        $zeile = $this->fetchOne('SELECT session_version FROM users WHERE id = ?', [$id]);

        return $zeile === null ? 0 : (int) $zeile['session_version'];
    }

    /**
     * Die Anmeldeadresse setzen. Ist sie bei einem anderen Konto schon vergeben
     * (ohne Rücksicht auf Groß- und Kleinschreibung), passiert nichts: false.
     * Prüfung und Schreiben stehen in einem Befehl, damit zwei Änderungen sich
     * nicht gegenseitig überholen.
     */
    public function updateEmail(int $id, string $email): bool
    {
        return $this->execute(
            'UPDATE users SET email = ?, email_unproven = 1 WHERE id = ?
               AND NOT EXISTS (SELECT 1 FROM users o WHERE LOWER(o.email) = LOWER(?) AND o.id <> ?)',
            [$email, $id, $email, $id]
        ) > 0;
    }

    /** Gehört die Adresse wirklich dem, der das Konto benutzt? Bewiesen hat es, wer den Link aus einer E-Mail öffnet. */
    public function setEmailProven(int $id, bool $proven): void
    {
        $this->execute('UPDATE users SET email_unproven = ? WHERE id = ?', [$proven ? 0 : 1, $id]);
    }

    /** Dieses Konto gibt es nur als Zugang zu einem anderen (account_members). */
    public function markMember(int $id): void
    {
        $this->execute('UPDATE users SET member_only = 1 WHERE id = ?', [$id]);
    }

    /** @return list<int> Nummern gesperrter Konten */
    public function suspended(): array
    {
        return array_map(static fn (array $z): int => (int) $z['id'], $this->fetchAll('SELECT id FROM users WHERE suspended_at IS NOT NULL'));
    }

    public function setSuspended(int $id, bool $suspended, string $reason): void
    {
        $this->execute('UPDATE users SET suspended_at = ?, suspend_reason = ? WHERE id = ?', [$suspended ? date('Y-m-d H:i:s') : null, $reason, $id]);
    }

    /** Warnungen per E-Mail an dieses Konto (Core\CustomerNotices). */
    public function setNotices(int $id, bool $enabled): void
    {
        $this->execute('UPDATE users SET notices = ? WHERE id = ?', [$enabled ? 1 : 0, $id]);
    }

    /** Sprache der letzten Anmeldung, für E-Mails an dieses Konto. */
    public function rememberLocale(int $id, string $locale): void
    {
        $this->execute('UPDATE users SET locale = ? WHERE id = ? AND locale <> ?', [$locale, $id, $locale]);
    }

    public function updateName(int $id, string $name): bool
    {
        return $this->execute('UPDATE users SET name = ? WHERE id = ?', [$name, $id]) > 0;
    }

    public function delete(int $id): bool
    {
        $this->execute('UPDATE users SET reseller_id = NULL WHERE reseller_id = ?', [$id]);
        $weg = $this->execute('DELETE FROM users WHERE id = ?', [$id]) > 0;
        (new MemberRepository())->prune();

        return $weg;
    }

    public function count(): int
    {
        return (int) $this->fetchOne('SELECT COUNT(*) AS c FROM users')['c'];
    }

    /** Verbund-Admins zählen mit: Sie verwalten dieses Panel genauso. */
    public function countAdmins(): int
    {
        return (int) $this->fetchOne('SELECT COUNT(*) AS c FROM users WHERE role IN (?, ?)', [Role::ADMIN, Role::CLUSTER_ADMIN])['c'];
    }
}
