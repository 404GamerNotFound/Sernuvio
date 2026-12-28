<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Wer darf in wessen Konto arbeiten, und welche Kunden gehören zu welchem Wiederverkäufer? */
final class MemberRepository extends Repository
{
    /** Personen mit Zugang zu diesem Konto. @return list<array<string, mixed>> */
    public function membersOf(int $ownerId): array
    {
        return $this->fetchAll('SELECT u.id, u.email, m.level, m.created_at FROM account_members m
            JOIN users u ON u.id = m.member_id WHERE m.owner_id = ? ORDER BY u.email', [$ownerId]);
    }

    /** Konten, in denen diese Person arbeiten darf. @return list<array<string, mixed>> */
    public function accountsFor(int $memberId): array
    {
        return $this->fetchAll('SELECT u.id, u.name, m.level FROM account_members m
            JOIN users u ON u.id = m.owner_id WHERE m.member_id = ? ORDER BY u.name', [$memberId]);
    }

    public function level(int $ownerId, int $memberId): ?string
    {
        $zeile = $this->fetchOne('SELECT level FROM account_members WHERE owner_id = ? AND member_id = ?', [$ownerId, $memberId]);

        return $zeile === null ? null : (string) $zeile['level'];
    }

    public function put(int $ownerId, int $memberId, string $level): void
    {
        $this->execute('DELETE FROM account_members WHERE owner_id = ? AND member_id = ?', [$ownerId, $memberId]);
        $this->execute('INSERT INTO account_members (owner_id, member_id, level, created_at) VALUES (?, ?, ?, ?)',
            [$ownerId, $memberId, $level, gmdate('Y-m-d H:i:s')]);
    }

    public function remove(int $ownerId, int $memberId): void
    {
        $this->execute('DELETE FROM account_members WHERE owner_id = ? AND member_id = ?', [$ownerId, $memberId]);
        $this->prune();
    }

    /** Konten, die nur für einen Zugang angelegt wurden und keinen mehr haben. */
    public function prune(): void
    {
        $this->execute('DELETE FROM users WHERE member_only = 1 AND plan_id IS NULL AND role = ?
            AND id NOT IN (SELECT member_id FROM account_members)
            AND id NOT IN (SELECT owner_id FROM websites WHERE owner_id IS NOT NULL)', ['user']);
    }

    /** @return list<array<string, mixed>> */
    public function customersOf(int $resellerId): array
    {
        return $this->fetchAll('SELECT u.id, u.name, u.email, u.plan_id, u.suspended_at, u.suspend_reason, p.name AS plan_name,
                (SELECT COUNT(*) FROM websites w WHERE w.owner_id = u.id) AS website_count
            FROM users u LEFT JOIN plans p ON p.id = u.plan_id WHERE u.reseller_id = ? ORDER BY u.name', [$resellerId]);
    }

    public function assignReseller(int $userId, ?int $resellerId): void
    {
        $this->execute("UPDATE users SET reseller_id = ? WHERE id = ? AND role = 'user' AND reseller = 0", [$resellerId, $userId]);
    }

    /** Wiederverkäufer ein- oder ausschalten. Beim Ausschalten gehören seine Kunden wieder direkt zum Panel. */
    public function setReseller(int $userId, bool $an): void
    {
        $this->execute("UPDATE users SET reseller = ?, reseller_id = NULL WHERE id = ? AND role = 'user'", [$an ? 1 : 0, $userId]);
        $an || $this->execute('UPDATE users SET reseller_id = NULL WHERE reseller_id = ?', [$userId]);
    }

    /** @return list<array<string, mixed>> */
    public function resellers(): array
    {
        return $this->fetchAll('SELECT id, name FROM users WHERE reseller = 1 ORDER BY name');
    }
}
