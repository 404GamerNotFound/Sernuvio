<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\MailRepository;

/**
 * Postfächer, Aliase und Abwesenheitsnotizen, gemeinsam für MailController und REST-API.
 *
 * Jede Methode prüft Freischaltung, Eigentum und Kontingent selbst und gibt die Erfolgsmeldung
 * zurück. Abgelehnt wird mit RuntimeException und übersetzter Meldung.
 */
final class MailActions
{
    public static function addAccount(int $domainId, string $localPart, string $password): string
    {
        $repo = new MailRepository();
        [$domain, $local] = self::address($repo, $domainId, $localPart);
        if (!MailManager::validPassword($password)) {
            throw new RuntimeException(t('mail.invalid_password', ['min' => MailManager::MIN_PASSWORD]));
        }
        if ($repo->findAccountAddress($domainId, $local) !== null) {
            throw new RuntimeException(t('mail.account_exists'));
        }
        if ($repo->findAliasAddress($domainId, $local) !== null || MailLists::isList($repo, $domainId, $local)) {
            throw new RuntimeException(t('mail.alias_conflict'));
        }

        // Kontingent des Kontos: Anzahl und Größe. Mit Speichergrenze bekommt jedes neue
        // Postfach eine Größe, sonst ließe sich der Speicher unbegrenzt überbuchen.
        $size = 0;
        $owner = MailQuota::accountFor($domain);
        if ($owner !== null) {
            $used = $owner['used'];
            self::refuse(MailQuota::countProblem('max_mailboxes', $owner['limits'], $used));
            $size = MailQuota::newMailboxSize($owner['limits'], $used);
            if ($size === null) {
                self::refuse(['mail.quota_storage_full', ['free' => 0, 'limit' => $owner['limits']['max_mail_storage_mb']]]);
            }
        }

        $id = $repo->addAccount($domainId, $local, MailManager::hashPassword($password));
        if ($size > 0) {
            $repo->setMailboxSettings($id, (int) $size, '', true);
        }

        return self::finish('mail_account_changed', $local . '@' . $domain, 'mail.account_saved');
    }

    public static function deleteAccount(int $id): string
    {
        $repo = new MailRepository();
        [$account, $domain] = self::account($repo, $id);
        $repo->deleteAccount($id);

        return self::finish('mail_account_changed', $account['local_part'] . '@' . $domain, 'mail.account_deleted');
    }

    /** Neues Kennwort setzen, ohne das alte zu kennen: für den Besitzer der Domain und Administratoren. */
    public static function setPassword(int $id, string $password): string
    {
        $repo = new MailRepository();
        [$account, $domain] = self::account($repo, $id);
        if (!MailManager::validPassword($password)) {
            throw new RuntimeException(t('mail.invalid_password', ['min' => MailManager::MIN_PASSWORD]));
        }
        $repo->setPassword($id, MailManager::hashPassword($password));

        return self::finish('mail_password_changed', $account['local_part'] . '@' . $domain, 'mail.password_saved');
    }

    /** Der Benutzer eines Postfachs ändert sein Kennwort selbst, aus dem Webmail. */
    public static function changeOwnPassword(string $address, string $current, string $new): void
    {
        $address = strtolower(trim($address));
        $key = 'mailbox:' . substr($address, 0, 254);
        // Vom Webmail auf diesem Server nur je Postfach gezählt. Die Adresse ist aber von überall erreichbar: Von außen zählt auch
        // der Absender, sonst ließe sich ein Kennwort an allen Postfächern durchprobieren.
        $fremd = !LoginGuard::fromHere();
        if (LoginGuard::lockedFor($key, $fremd) !== null) {
            throw new RuntimeException(t('mail.password_locked'));
        }
        $repo = new MailRepository();
        [$local, $domain] = array_pad(explode('@', $address, 2), 2, '');
        $row = $repo->findDomainByName($domain);
        $account = $row === null ? null : $repo->findAccountAddress((int) $row['id'], $local);
        // Auch ohne Postfach gerechnet, sonst verriete die Dauer, welche es gibt
        $hash = $account === null ? '$6$sernuvio0000000$' : (string) $account['password_hash'];
        $ok = hash_equals($hash, (string) crypt(substr($current, 0, MailManager::MAX_PASSWORD), $hash));
        if ($account === null || !$ok) {
            LoginGuard::recordFailure($key, $fremd, false);
            throw new RuntimeException(t('mail.password_wrong'));
        }
        if (!MailManager::validPassword($new)) {
            throw new RuntimeException(t('mail.invalid_password', ['min' => MailManager::MIN_PASSWORD]));
        }
        LoginGuard::clear($key);
        $repo->setPassword((int) $account['id'], MailManager::hashPassword($new));
        try {
            MailManager::sync();
        } catch (RuntimeException $fehler) {
            // Sonst gälte im Panel ein anderes Kennwort als am Mailserver
            $repo->setPassword((int) $account['id'], $hash);
            error_log('Kennwort eines Postfachs nicht übernommen: ' . $fehler->getMessage());
            throw new RuntimeException(t('mail.password_not_applied'));
        }
        AuditLog::record('mail_password_changed', $address, 'webmail');
    }

    public static function setVacation(int $id, bool $enabled, string $subject, string $text): string
    {
        $repo = new MailRepository();
        [$account, $domain] = self::account($repo, $id);
        $text = $enabled ? MailManager::vacationText($text) : '';
        $subject = MailManager::vacationSubject($subject);
        if ($text === null || $subject === null) {
            throw new RuntimeException(t('mail.invalid_vacation', ['max' => MailManager::MAX_VACATION_TEXT]));
        }
        if ($enabled && $text === '') {
            throw new RuntimeException(t('mail.vacation_empty'));
        }
        $repo->setVacation($id, $subject, $text);

        return self::finish('mail_account_changed', $account['local_part'] . '@' . $domain,
            $text === '' ? 'mail.vacation_off' : 'mail.vacation_on');
    }

    public static function addAlias(int $domainId, string $localPart, string $destination): string
    {
        $repo = new MailRepository();
        [$domain, $local] = self::address($repo, $domainId, $localPart);
        $target = MailManager::destination($destination);
        if ($target === null) {
            throw new RuntimeException(t('mail.invalid_destination'));
        }
        if ($target === $local . '@' . $domain) {
            throw new RuntimeException(t('mail.alias_loop'));
        }
        if (MailLists::taken($repo, $domainId, $local)) {
            throw new RuntimeException(t('mail.alias_exists'));
        }
        self::checkCount($domain, 'max_mail_aliases');
        $repo->addAlias($domainId, $local, $target);

        return self::finish('mail_alias_changed', $local . '@' . $domain, 'mail.alias_saved');
    }

    public static function deleteAlias(int $id): string
    {
        $repo = new MailRepository();
        foreach ($repo->aliases() as $alias) {
            if ((int) $alias['id'] === $id) {
                self::authorize((string) $alias['domain']);
                $repo->deleteAlias($id);

                return self::finish('mail_alias_changed', $alias['local_part'] . '@' . $alias['domain'], 'mail.alias_deleted');
            }
        }

        throw new RuntimeException(t('mail.not_found'));
    }

    /** Passt noch eine Domain, ein Postfach oder ein Alias ins Kontingent des Kontos dieser Domain? */
    public static function checkCount(string $domain, string $field): void
    {
        $owner = MailQuota::accountFor($domain);
        if ($owner !== null) {
            self::refuse(MailQuota::countProblem($field, $owner['limits'], $owner['used']));
        }
    }

    public static function authorize(string $domain): void
    {
        if (!CustomerAccess::may('mail')) {
            throw new RuntimeException(t('mail.no_access'));
        }
        if (!CustomerAccess::ownsDomain($domain)) {
            throw new RuntimeException(t('mail.not_yours'));
        }
    }

    /** @return array{0: string, 1: string} Domain und geprüfter Teil vor dem @ */
    private static function address(MailRepository $repo, int $domainId, string $localPart): array
    {
        $domain = $repo->findDomain($domainId);
        $local = MailManager::localPart($localPart);
        if ($domain === null || $local === null) {
            throw new RuntimeException(t('mail.invalid_address'));
        }
        self::authorize((string) $domain['domain']);

        return [(string) $domain['domain'], $local];
    }

    /** @return array{0: array<string, mixed>, 1: string} Postfach und Domain */
    private static function account(MailRepository $repo, int $id): array
    {
        $account = $repo->findAccount($id);
        $domain = $account === null ? null : $repo->findDomain((int) $account['domain_id']);
        if ($account === null || $domain === null) {
            throw new RuntimeException(t('mail.not_found'));
        }
        self::authorize((string) $domain['domain']);

        return [$account, (string) $domain['domain']];
    }

    /** @param array{0: string, 1: array<string, int|string>}|null $problem */
    private static function refuse(?array $problem): void
    {
        if ($problem !== null) {
            throw new RuntimeException(t($problem[0], $problem[1]));
        }
    }

    /** Gespeichert ist gespeichert; schlägt die Übergabe an den Mailserver fehl, sagt die Meldung das. */
    public static function finish(string $event, string $address, string $message): string
    {
        AuditLog::record($event, $address);
        try {
            MailManager::sync();
        } catch (RuntimeException $e) {
            throw new RuntimeException(t('mail.saved_not_applied') . ' ' . $e->getMessage());
        }

        return t($message);
    }
}
