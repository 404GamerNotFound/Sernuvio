<?php

declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Domains, Konten und Aliase für Mail. Löschen einer Domain entfernt ihre Konten und Aliase. */
final class MailRepository extends Repository
{
    /** @return list<array<string, mixed>> */
    public function domains(): array
    {
        return $this->fetchAll('SELECT * FROM mail_domains ORDER BY domain');
    }

    public function findDomain(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM mail_domains WHERE id = ?', [$id]);
    }

    public function findDomainByName(string $domain): ?array
    {
        return $this->fetchOne('SELECT * FROM mail_domains WHERE domain = ?', [$domain]);
    }

    public function addDomain(string $domain, string $selector, string $public, string $private): int
    {
        \Sernuvio\Core\License::guard();

        return $this->insert(
            'INSERT INTO mail_domains (domain, dkim_selector, dkim_public, dkim_private) VALUES (?, ?, ?, ?)',
            [$domain, $selector, $public, $private]
        );
    }

    public function updateDomainSettings(int $id, bool $spamFilter, string $catchAll, string $forwardTo): void
    {
        $this->execute(
            'UPDATE mail_domains SET spam_filter = ?, catch_all = ?, forward_to = ? WHERE id = ?',
            [$spamFilter ? 1 : 0, $catchAll, $forwardTo, $id]
        );
    }

    /** @return list<string> lokale Teile der Postfächer einer Domain */
    public function accountLocalParts(int $domainId): array
    {
        $zeilen = $this->fetchAll('SELECT local_part FROM mail_accounts WHERE domain_id = ?', [$domainId]);

        return array_values(array_map(static fn (array $z): string => (string) $z['local_part'], $zeilen));
    }

    public function setMailboxSettings(int $accountId, int $quotaMb, string $forwardTo, bool $keep): void
    {
        $this->execute(
            'UPDATE mail_accounts SET quota_mb = ?, forward_to = ?, forward_keep = ? WHERE id = ?',
            [$quotaMb, $forwardTo, $keep ? 1 : 0, $accountId]
        );
    }

    /** @param ?int $limit null = Vorgabe, 0 = keine Grenze */
    public function setSending(int $accountId, ?int $limit, bool $any): void
    {
        $this->execute('UPDATE mail_accounts SET send_limit = ?, send_any = ? WHERE id = ?', [$limit, $any ? 1 : 0, $accountId]);
    }

    public function setVacation(int $accountId, string $subject, string $text): void
    {
        $this->execute(
            'UPDATE mail_accounts SET vacation_subject = ?, vacation_text = ? WHERE id = ?',
            [$subject, $text, $accountId]
        );
    }

    public function deleteDomain(int $id): void
    {
        $this->transaction(function () use ($id): void {
            $this->execute('DELETE FROM mail_accounts WHERE domain_id = ?', [$id]);
            $this->execute('DELETE FROM mail_aliases WHERE domain_id = ?', [$id]);
            $this->execute('DELETE FROM mail_lists WHERE domain_id = ?', [$id]);
            $this->execute('DELETE FROM mail_domains WHERE id = ?', [$id]);
        });
    }

    /** @return list<array<string, mixed>> */
    public function accounts(): array
    {
        return $this->fetchAll(
            'SELECT a.id, a.local_part, a.password_hash, a.domain_id, a.vacation_subject, a.vacation_text, a.quota_mb, a.forward_to, a.forward_keep, a.send_limit, a.send_any, d.domain
             FROM mail_accounts a JOIN mail_domains d ON d.id = a.domain_id
             ORDER BY d.domain, a.local_part'
        );
    }

    public function findAccount(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM mail_accounts WHERE id = ?', [$id]);
    }

    public function findAccountAddress(int $domainId, string $localPart): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM mail_accounts WHERE domain_id = ? AND local_part = ?',
            [$domainId, $localPart]
        );
    }

    public function addAccount(int $domainId, string $localPart, string $hash): int
    {
        return $this->insert(
            'INSERT INTO mail_accounts (domain_id, local_part, password_hash) VALUES (?, ?, ?)',
            [$domainId, $localPart, $hash]
        );
    }

    public function setPassword(int $accountId, string $hash): void
    {
        $this->execute('UPDATE mail_accounts SET password_hash = ? WHERE id = ?', [$hash, $accountId]);
    }

    /** Löscht ein Postfach. Zeigte der Catch-All seiner Domain darauf, wird er entfernt (sonst kreist die Mail). */
    public function deleteAccount(int $id): void
    {
        $this->transaction(function () use ($id): void {
            $konto = $this->fetchOne(
                'SELECT a.local_part, d.id AS domain_id, d.domain FROM mail_accounts a
                 JOIN mail_domains d ON d.id = a.domain_id WHERE a.id = ?',
                [$id]
            );
            $this->execute('DELETE FROM mail_accounts WHERE id = ?', [$id]);
            if ($konto !== null) {
                $this->execute(
                    "UPDATE mail_domains SET catch_all = '' WHERE id = ? AND catch_all = ?",
                    [(int) $konto['domain_id'], $konto['local_part'] . '@' . $konto['domain']]
                );
            }
        });
    }

    /** @return list<array<string, mixed>> */
    public function aliases(): array
    {
        return $this->fetchAll(
            'SELECT al.id, al.local_part, al.destination, al.domain_id, d.domain
             FROM mail_aliases al JOIN mail_domains d ON d.id = al.domain_id
             ORDER BY d.domain, al.local_part'
        );
    }

    public function findAliasAddress(int $domainId, string $localPart): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM mail_aliases WHERE domain_id = ? AND local_part = ?',
            [$domainId, $localPart]
        );
    }

    public function addAlias(int $domainId, string $localPart, string $destination): int
    {
        return $this->insert(
            'INSERT INTO mail_aliases (domain_id, local_part, destination) VALUES (?, ?, ?)',
            [$domainId, $localPart, $destination]
        );
    }

    /** @return list<array<string, mixed>> */
    public function lists(): array
    {
        return $this->fetchAll('SELECT l.*, d.domain FROM mail_lists l JOIN mail_domains d ON d.id = l.domain_id ORDER BY d.domain, l.local_part');
    }

    public function findList(int $id): ?array
    {
        return $this->fetchOne('SELECT l.*, d.domain FROM mail_lists l JOIN mail_domains d ON d.id = l.domain_id WHERE l.id = ?', [$id]);
    }

    /** @param array<string, int|string> $l id 0: neu */
    public function saveList(array $l): void
    {
        $werte = [$l['title'], $l['contact'], $l['post'], $l['reply'], $l['members'], $l['posters']];
        if ($l['id'] > 0) {
            // Ohne bekannte Adresse der Oberfläche bleibt die alte
            $this->execute("UPDATE mail_lists SET title = ?, contact = ?, post = ?, reply = ?, members = ?, posters = ?, base_url = CASE WHEN ? = '' THEN base_url ELSE ? END WHERE id = ?",
                [...$werte, $l['base_url'], $l['base_url'], $l['id']]);
        } else {
            $this->execute('INSERT INTO mail_lists (title, contact, post, reply, members, posters, base_url, domain_id, local_part) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [...$werte, $l['base_url'], $l['domain_id'], $l['local_part']]);
        }
    }

    public function setListMembers(int $id, string $members): void
    {
        $this->execute('UPDATE mail_lists SET members = ? WHERE id = ?', [$members, $id]);
    }

    public function deleteList(int $id): void
    {
        $this->execute('DELETE FROM mail_lists WHERE id = ?', [$id]);
    }

    public function deleteAlias(int $id): void
    {
        $this->execute('DELETE FROM mail_aliases WHERE id = ?', [$id]);
    }
}
