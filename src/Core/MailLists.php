<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\MailRepository;

/**
 * Mailinglisten: eine Adresse, deren Mails an alle Mitglieder gehen.
 *
 * Verteilt wird auf dem Server von deploy/sernuvio-mail-list; hier stehen Regeln und Speicherung. Abmelden kann sich jeder
 * selbst über einen Link in den Kopfzeilen, den Mailprogramme als „Abmelden“ zeigen. Er trägt eine Prüfsumme statt einer
 * Anmeldung und kann nur das: diese eine Adresse aus dieser einen Liste nehmen.
 */
final class MailLists
{
    public const MAX_MEMBERS = 500;
    public const POST = ['members', 'posters', 'all'];
    public const REPLY = ['sender', 'list'];

    /** @return array{list: list<string>, bad: list<string>} Adressen einer Eingabe, eine je Zeile oder mit Komma */
    public static function addresses(string $text): array
    {
        $gut = $schlecht = [];
        foreach (preg_split('/[\s,;]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $a) {
            $a = trim($a, '<>');
            filter_var($a, FILTER_VALIDATE_EMAIL) !== false && strlen($a) <= 254 ? $gut[$a] = true : $schlecht[] = mb_substr($a, 0, 80);
        }
        ksort($gut);

        return ['list' => array_map(strval(...), array_keys($gut)), 'bad' => $schlecht];
    }

    /** Anlegen (ohne id) oder ändern. @param array<string, string> $e */
    public static function save(int $id, array $e): string
    {
        $repo = new MailRepository();
        if ($id > 0) {
            $liste = self::own($repo, $id);
        } else {
            $domain = $repo->findDomain((int) $e['domain_id']);
            $lokal = MailManager::localPart($e['local_part']);
            if ($domain === null || $lokal === null || str_ends_with($lokal, '-bounces')) {
                throw new RuntimeException(t('mail.invalid_address'));
            }
            MailActions::authorize((string) $domain['domain']);
            if (self::taken($repo, (int) $domain['id'], $lokal) || self::taken($repo, (int) $domain['id'], $lokal . '-bounces')) {
                throw new RuntimeException(t('mail.alias_exists'));
            }
            MailActions::checkCount((string) $domain['domain'], 'max_mail_aliases');
            $liste = ['id' => 0, 'domain_id' => (int) $domain['id'], 'domain' => $domain['domain'], 'local_part' => $lokal];
        }
        $adresse = $liste['local_part'] . '@' . $liste['domain'];
        $titel = trim((string) preg_replace('/[\x00-\x1f\x7f"<>\[\]]+/', ' ', $e['title']));
        $kontakt = self::addresses($e['contact']);
        $mitglieder = self::addresses($e['members']);
        $schreiber = self::addresses($e['posters']);
        if ($mitglieder['bad'] !== [] || $schreiber['bad'] !== [] || $kontakt['bad'] !== [] || count($kontakt['list']) !== 1) {
            throw new RuntimeException(t('mail_list.invalid_member', ['address' => implode(', ', array_slice([...$kontakt['bad'], ...$mitglieder['bad'], ...$schreiber['bad']], 0, 5))]));
        }
        if (count($mitglieder['list']) > self::MAX_MEMBERS || count($schreiber['list']) > self::MAX_MEMBERS) {
            throw new RuntimeException(t('mail_list.too_many', ['max' => self::MAX_MEMBERS]));
        }
        // Mails an sich selbst kreisten
        if (array_intersect([$adresse, $liste['local_part'] . '-bounces@' . $liste['domain']], [...$mitglieder['list'], ...$kontakt['list']]) !== []) {
            throw new RuntimeException(t('mail.alias_loop'));
        }
        $repo->saveList(['id' => (int) $liste['id'], 'domain_id' => (int) $liste['domain_id'], 'local_part' => $liste['local_part'], 'title' => mb_substr($titel, 0, 80), 'contact' => $kontakt['list'][0],
            'post' => in_array($e['post'], self::POST, true) ? $e['post'] : 'members', 'reply' => in_array($e['reply'], self::REPLY, true) ? $e['reply'] : 'sender',
            'members' => implode("\n", $mitglieder['list']), 'posters' => implode("\n", $schreiber['list']), 'base_url' => App::baseUrl()]);

        return MailActions::finish('mail_alias_changed', $adresse, 'mail_list.saved');
    }

    public static function delete(int $id): string
    {
        $repo = new MailRepository();
        $liste = self::own($repo, $id);
        $repo->deleteList($id);

        return MailActions::finish('mail_alias_changed', $liste['local_part'] . '@' . $liste['domain'], 'mail_list.deleted');
    }

    /** @return array<string, mixed> */
    private static function own(MailRepository $repo, int $id): array
    {
        $liste = $repo->findList($id) ?? throw new RuntimeException(t('mail.not_found'));
        MailActions::authorize((string) $liste['domain']);

        return $liste;
    }

    /** Belegt eine Liste, ein Postfach oder ein Alias den Namen? Auch der für Fehlermeldungen einer Liste zählt. */
    public static function taken(MailRepository $repo, int $domainId, string $lokal): bool
    {
        return $repo->findAccountAddress($domainId, $lokal) !== null || $repo->findAliasAddress($domainId, $lokal) !== null || self::isList($repo, $domainId, $lokal);
    }

    public static function isList(MailRepository $repo, int $domainId, string $lokal): bool
    {
        return array_filter($repo->lists(), static fn (array $l): bool => (int) $l['domain_id'] === $domainId && in_array($lokal, [$l['local_part'], $l['local_part'] . '-bounces'], true)) !== [];
    }

    /** Womit die Prüfsummen der Abmeldelinks einer Liste entstehen. Verlässt den Server nicht. */
    private static function secret(int $id): string
    {
        return hash_hmac('sha256', 'mail-list:' . $id, (string) App::config('secret'));
    }

    /** Was der Helfer auf dem Server bekommt. @return list<array<string, mixed>> */
    public static function state(): array
    {
        $zeilen = static fn (string $t): array => $t === '' ? [] : explode("\n", $t);

        return array_map(static fn (array $l): array => [
            'address' => $l['local_part'] . '@' . $l['domain'], 'title' => (string) $l['title'], 'contact' => (string) $l['contact'], 'post' => (string) $l['post'], 'reply' => (string) $l['reply'],
            'members' => $zeilen((string) $l['members']), 'posters' => $zeilen((string) $l['posters']),
            'secret' => self::secret((int) $l['id']), 'leave_url' => (string) $l['base_url'] === '' ? '' : $l['base_url'] . '/list/leave?l=' . (int) $l['id'],
        ], (new MailRepository())->lists());
    }

    /** @return array<string, mixed>|null die Liste, wenn Link und Prüfsumme stimmen */
    public static function check(int $id, string $adresse, string $summe): ?array
    {
        $liste = (new MailRepository())->findList($id);

        return $liste !== null && hash_equals(substr(hash_hmac('sha256', strtolower($adresse), self::secret($id)), 0, 32), $summe) ? $liste : null;
    }

    /** @param array<string, mixed> $liste */
    public static function leave(array $liste, string $adresse): void
    {
        $rest = array_diff(explode("\n", (string) $liste['members']), [strtolower($adresse)]);
        (new MailRepository())->setListMembers((int) $liste['id'], implode("\n", $rest));
        MailManager::sync();
    }
}
