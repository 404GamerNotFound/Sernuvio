<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DomainException;
use RuntimeException;
use Sernuvio\Controllers\AccountController;
use Sernuvio\Controllers\HostedWebsiteController;
use Sernuvio\Controllers\UserController;
use Sernuvio\Repositories\GameServerRepository;
use Sernuvio\Repositories\LoginLinkRepository;
use Sernuvio\Repositories\MailRepository;
use Sernuvio\Repositories\MemberRepository;
use Sernuvio\Repositories\OwnershipRepository;
use Sernuvio\Repositories\PlanRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\VmRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Kundenkonten von außen führen: anlegen, Paket wechseln, sperren, löschen, anmelden. Gebraucht von der REST-API und damit
 * von Shops wie WHMCS (resources/whmcs), Sperren auch von der Oberfläche.
 *
 * Handeln darf ein Administrator für alle Kunden und ein Wiederverkäufer für seine eigenen (find()). Alles wirft
 * RuntimeException mit übersetzter Meldung.
 */
final class Customers
{
    private const MAX_PER_RESELLER = 1000;
    /** Gültigkeit eines Anmeldelinks in Sekunden. */
    public const LINK_SECONDS = 60;

    public static function mayManage(): bool
    {
        return Auth::isAdmin() || (int) (Auth::user()['reseller'] ?? 0) === 1;
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return array_values(array_filter((new UserRepository())->all(), self::visible(...)));
    }

    /** Ein Kunde, für den das handelnde Konto zuständig ist, sonst null. @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        $user = (new UserRepository())->find($id);

        return $user !== null && self::visible($user) ? $user : null;
    }

    /** @param array<string, mixed> $user */
    private static function visible(array $user): bool
    {
        return $user['role'] === Role::USER && (int) ($user['member_only'] ?? 0) !== 1
            && (Auth::isAdmin() || (self::mayManage() && (int) ($user['reseller_id'] ?? 0) === Auth::id()));
    }

    /** Paket nach Nummer oder Name. @return array<string, mixed> */
    private static function plan(int|string $plan): array
    {
        $pakete = new PlanRepository();
        $name = trim((string) $plan);

        return (ctype_digit($name) ? $pakete->find((int) $name) : null) ?? ($name === '' ? null : $pakete->findByName($name))
            ?? throw new RuntimeException(t('customers.need_plan'));
    }

    /** @return array<string, mixed> das neue Konto */
    public static function create(string $email, string $name, string $password, int|string $plan): array
    {
        $ich = Auth::user() ?? [];
        $paket = self::plan($plan);
        $problem = match (true) {
            filter_var($email, FILTER_VALIDATE_EMAIL) === false || $name === '' || mb_strlen($name) > 100
                || preg_match('/\p{Cc}/u', $name) !== 0 => t('flash.user_invalid'),
            !Auth::isAdmin() && count((new MemberRepository())->customersOf((int) $ich['id'])) >= self::MAX_PER_RESELLER
                => t('team.too_many', ['max' => self::MAX_PER_RESELLER]),
            default => AccountController::checkPassword($password, $password, $email),
        };
        if ($problem !== '') {
            throw new RuntimeException($problem);
        }
        $konten = new UserRepository();
        $id = $konten->create($email, $name, password_hash($password, PASSWORD_DEFAULT), Role::USER);
        if (!Auth::isAdmin()) {
            (new MemberRepository())->assignReseller($id, (int) $ich['id']);
            $konten->setHostingServer($id, $ich['hosting_server_id'] === null ? null : (int) $ich['hosting_server_id']);
        }
        (new PlanRepository())->assign($id, (int) $paket['id']);
        AuditLog::record('user_created', $email);

        return (array) $konten->find($id);
    }

    /** @param array<string, mixed> $user */
    public static function changePlan(array $user, int|string $plan): void
    {
        $lock = ClusterHosting::lock();
        $paket = self::plan($plan);
        (new PlanRepository())->assign((int) $user['id'], (int) $paket['id']);
        FeatureAccess::forget((int) $user['id']);
        AuditLog::record('user_plan_changed', (string) $user['email'], (string) $paket['name']);
    }

    /** @param array<string, mixed> $user */
    public static function changePassword(array $user, string $password): void
    {
        $problem = AccountController::checkPassword($password, $password, (string) $user['email']);
        if ($problem !== '') {
            throw new RuntimeException($problem);
        }
        UserController::setPassword($user, $password);
    }

    /**
     * Sperren: keine Anmeldung, laufende Webseiten angehalten, Postfächer nehmen weiter an, lassen aber niemanden hinein und
     * versenden nichts. Gelöscht wird nichts. Kunden eines Wiederverkäufers laufen weiter, wenn nur er gesperrt wird.
     *
     * @param array<string, mixed> $user
     * @return list<string> Was nicht geklappt hat
     */
    public static function suspend(array $user, string $reason = ''): array
    {
        $id = (int) $user['id'];
        $reason = mb_substr(trim((string) preg_replace('/\p{Cc}+/u', ' ', $reason)), 0, 250);
        (new UserRepository())->setSuspended($id, true, $reason);
        $rest = [];
        $webseiten = new WebsiteRepository();
        foreach ($webseiten->ownedBy($id) as $site) {
            if ($site['status'] !== 'active') {
                continue;
            }
            // Vorher gemerkt: Bricht es mittendrin ab, findet das Freischalten die Webseite trotzdem
            $webseiten->markSuspendedByAccount((int) $site['id'], true);
            $rest = [...$rest, ...self::status($site, 'suspended')];
        }
        AuditLog::record('user_suspended', (string) $user['email'], $reason);

        return [...$rest, ...self::mail()];
    }

    /** @param array<string, mixed> $user @return list<string> Was nicht geklappt hat */
    public static function unsuspend(array $user): array
    {
        $id = (int) $user['id'];
        (new UserRepository())->setSuspended($id, false, '');
        $rest = [];
        $webseiten = new WebsiteRepository();
        foreach ($webseiten->ownedBy($id) as $site) {
            if ((int) $site['suspended_by_account'] !== 1) {
                continue;
            }
            $fehler = $site['status'] === 'suspended' ? self::status($site, 'active') : [];
            if ($fehler === []) {
                $webseiten->markSuspendedByAccount((int) $site['id'], false);
            }
            $rest = [...$rest, ...$fehler];
        }
        AuditLog::record('user_unsuspended', (string) $user['email']);

        return [...$rest, ...self::mail()];
    }

    /** @param array<string, mixed> $site @return list<string> */
    private static function status(array $site, string $status): array
    {
        try {
            if ($site['hosting_server_id'] !== null) {
                ClusterHosting::request($site, 'site-status', ['status' => $status]);
                (new WebsiteRepository())->setStatus((int) $site['id'], $status);
            } elseif ((int) $site['vhost_managed'] === 1) {
                MovePackage::setStatus($site, $status);
            } else {
                // Den Server-Block dieser Webseite schreibt jemand anderes
                (new WebsiteRepository())->setStatus((int) $site['id'], $status);

                return [t('customers.site_external', ['domain' => (string) $site['domain']])];
            }

            return [];
        } catch (Throwable $fehler) {
            error_log('Sernuvio: Status von ' . $site['domain'] . ': ' . $fehler->getMessage());

            return [$site['domain'] . ': ' . ($fehler instanceof RuntimeException ? $fehler->getMessage() : t('hosting.unavailable'))];
        }
    }

    /** @return list<string> */
    private static function mail(): array
    {
        if ((new MailRepository())->domains() === []) {
            return [];
        }
        try {
            MailManager::sync();

            return [];
        } catch (Throwable $fehler) {
            return [t('mail.title') . ': ' . $fehler->getMessage()];
        }
    }

    /**
     * Konto löschen. Mit $purge verschwinden vorher seine Webseiten samt Datenbanken, seine Mail-Domains und DNS-Zonen; ohne
     * bricht es ab, solange es noch etwas besitzt. Scheitert eine Webseite, bleibt das Konto stehen, und ein zweiter Aufruf
     * macht weiter.
     *
     * @param array<string, mixed> $user
     * @return list<string> Hinweise
     */
    public static function delete(array $user, bool $purge): array
    {
        $id = (int) $user['id'];
        $webseiten = (new WebsiteRepository())->ownedBy($id);
        if ((new VmRepository())->hasOwned($id) || (new GameServerRepository())->hasOwned($id) || (new GameServerRepository())->pending($id) !== null
            || (new MemberRepository())->customersOf($id) !== [] || (!$purge && $webseiten !== [])) {
            throw new RuntimeException(t('customers.not_empty'));
        }
        $rest = [];
        if ($purge) {
            $namen = (new OwnershipRepository())->domainsOf($id);
            $zonen = (new OwnershipRepository())->zonesOf($id);
            // Zuerst die Postfächer: Danach gehören die Domains niemandem mehr
            $mail = new MailRepository();
            $weg = false;
            foreach ($namen as $name) {
                $domain = $mail->findDomainByName($name);
                if ($domain !== null) {
                    $mail->deleteDomain((int) $domain['id']);
                    $weg = true;
                }
            }
            $rest = $weg ? self::mail() : [];
            foreach ($webseiten as $site) {
                $rest = [...$rest, ...HostedWebsiteController::remove($site)];
            }
            $dns = $zonen === [] ? null : PowerDns::fromConfig();
            foreach ($dns === null ? [] : $zonen as $zone) {
                try {
                    $dns->deleteZone($zone);
                    (new OwnershipRepository())->deleteZoneOwner($zone);
                } catch (Throwable $fehler) {
                    $rest[] = $zone . ': ' . $fehler->getMessage();
                }
            }
        }
        (new UserRepository())->delete($id);
        AuditLog::record('user_deleted', (string) $user['email']);

        return $rest;
    }

    /** Einmaliger Link zur Anmeldung als dieser Kunde, eine Minute gültig. @param array<string, mixed> $user */
    public static function loginLink(array $user): string
    {
        $basis = App::baseUrl();
        if ($basis === '') {
            throw new RuntimeException(t('customers.no_url'));
        }
        if (($user['suspended_at'] ?? null) !== null) {
            throw new RuntimeException(t('auth.suspended'));
        }
        $token = bin2hex(random_bytes(32));
        (new LoginLinkRepository())->add(hash('sha256', $token), (int) $user['id'], time() + self::LINK_SECONDS);
        AuditLog::record('login_link_created', (string) $user['email']);

        return $basis . '/login/link?token=' . $token;
    }

    /** Löst einen Link ein; er gilt danach nicht mehr. @return array<string, mixed>|null */
    public static function redeem(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return null;
        }
        $id = (new LoginLinkRepository())->take(hash('sha256', $token), time());
        $user = $id === null ? null : (new UserRepository())->find($id);

        return $user !== null && $user['role'] === Role::USER && $user['suspended_at'] === null ? $user : null;
    }

    /**
     * Webseite für einen Kunden, wie er sie selbst anlegen würde: mit eigenem Systemkonto und in den Grenzen seines Pakets.
     *
     * @param array<string, mixed> $user
     * @param array{username: string, email: string, password: string}|null $wordpress
     * @return array{site: array<string, mixed>, problem: string} problem: angelegt, aber noch nicht eingerichtet
     */
    public static function createWebsite(array $user, string $domain, string $name = '', ?array $wordpress = null): array
    {
        $domain = strtolower(trim($domain));
        if (($user['suspended_at'] ?? null) !== null) {
            throw new RuntimeException(t('auth.suspended'));
        }
        if ($wordpress !== null && !CmsInstaller::validAccount($wordpress['username'], $wordpress['email'], $wordpress['password'])) {
            throw new RuntimeException(t('cms.invalid_account'));
        }
        $lock = ClusterHosting::lock();
        Plugins::emit('website.creating', ['name' => $name === '' ? $domain : $name, 'domain' => $domain, 'cms' => $wordpress === null ? 'empty' : 'wordpress', 'user' => Auth::user()]);
        $id = HostedWebsiteController::reserve($name === '' ? $domain : $name, $domain, $user, $wordpress, true);
        AuditLog::record('website_created', $domain);
        $problem = '';
        try {
            HostedWebsiteController::setUp((array) (new WebsiteRepository())->find($id));
        } catch (Throwable $fehler) {
            error_log('Sernuvio: ' . $domain . ' einrichten: ' . $fehler->getMessage());
            $problem = $fehler instanceof RuntimeException ? $fehler->getMessage() : t('hosting.unavailable');
        }

        return ['site' => (array) (new WebsiteRepository())->find($id), 'problem' => $problem];
    }

    /** Für die API. @param array<string, mixed> $user @return array<string, mixed> */
    public static function data(array $user, bool $usage = false): array
    {
        $plan = (new PlanManager())->planOf($user);
        $aus = ['id' => (int) $user['id'], 'email' => (string) $user['email'], 'name' => (string) $user['name'],
            'plan' => $plan === null ? null : ['id' => (int) $plan['id'], 'name' => (string) $plan['name']],
            'suspended' => $user['suspended_at'] !== null, 'suspend_reason' => (string) $user['suspend_reason'],
            'reseller_id' => $user['reseller_id'] === null ? null : (int) $user['reseller_id'], 'created_at' => (string) $user['created_at']];
        if ($usage) {
            // limit 0 = keine Grenze
            $aus['usage'] = array_map(static fn (array $z): array => ['used' => (int) $z['used'], 'limit' => (int) $z['limit']], (new PlanManager())->state($user, $plan));
            $aus['websites'] = array_map(static fn (array $w): array => ['id' => (int) $w['id'], 'domain' => (string) $w['domain'], 'status' => (string) $w['status']],
                (new WebsiteRepository())->ownedBy((int) $user['id']));
        }

        return $aus;
    }
}
