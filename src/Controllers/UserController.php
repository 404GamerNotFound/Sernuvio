<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use DomainException;
use PDOException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\ClusterLogin;
use Sernuvio\Core\Billing;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\GameQuota;
use Sernuvio\Core\MailQuota;
use Sernuvio\Core\GameServerManager;
use Sernuvio\Core\Input;
use Sernuvio\Core\PlanManager;
use Sernuvio\Core\QuotaManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\Role;
use Sernuvio\Core\View;
use Sernuvio\Core\VmQuota;
use Sernuvio\Repositories\AccessRepository;
use Sernuvio\Repositories\CredentialRepository;
use Sernuvio\Repositories\FeatureRepository;
use Sernuvio\Repositories\GameServerRepository;
use Sernuvio\Repositories\InvoiceRepository;
use Sernuvio\Repositories\MemberRepository;
use Sernuvio\Repositories\PlanRepository;
use Sernuvio\Repositories\SubscriptionRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\VmRepository;
use Sernuvio\Repositories\WebsiteRepository;

final class UserController
{
    private const MIN_PASSWORD_LENGTH = 8;

    public function index(array $params = []): void
    {
        View::render('users/index', [
            'title' => t('users.title'),
            'breadcrumb' => [['label' => t('users.title')]],
            'users' => (new UserRepository())->all(),
            'roles' => ClusterLogin::canIssue() ? Role::all() : [Role::ADMIN, Role::USER],
        ]);
    }

    public function show(array $params = []): void
    {
        $user = (new UserRepository())->find((int) ($params['id'] ?? 0));
        if ($user === null) {
            $this->notFound();

            return;
        }

        $assigned = (new AccessRepository())->forUser((int) $user['id']);
        $assignedIds = array_map(static fn (array $row): int => (int) $row['id'], $assigned);

        // Für das Zuweisungsformular nur Zugänge anbieten, die noch nicht vergeben sind
        $available = array_values(array_filter(
            (new CredentialRepository())->all(),
            static fn (array $row): bool => !in_array((int) $row['id'], $assignedIds, true)
        ));

        $pakete = new PlanManager();
        $plan = $pakete->planOf($user);

        $funktionen = new FeatureRepository();
        $abrechnung = Billing::isEnabled() && !Role::isAdmin((string) $user['role']);

        View::render('users/show', [
            'billingEnabled' => $abrechnung,
            'subscription' => $abrechnung
                ? (new SubscriptionRepository())->activeForUser((int) $user['id']) : null,
            'purchasablePlans' => $abrechnung ? (new PlanRepository())->purchasable() : [],
            'invoices' => $abrechnung
                ? (new InvoiceRepository())->forUser((int) $user['id'], 20) : [],
            'features' => FeatureAccess::forUser($user),
            'featureOverrides' => $funktionen->forUser((int) $user['id']),
            'planFeatures' => $funktionen->forPlan((int) ($user['plan_id'] ?? 0)),
            'hostingNodes' => $user['role'] === 'user' ? ClusterHosting::nodes() : [],
            'plan' => $plan,
            'plans' => (new PlanRepository())->all(),
            'planState' => $pakete->state($user, $plan),
            'gameState' => Role::isAdmin((string) $user['role']) ? [] : GameQuota::state($user, $plan),
            'vmState' => Role::isAdmin((string) $user['role']) ? [] : VmQuota::state($user, $plan),
            'mailState' => MailQuota::state($user, $plan),
            'ownedSites' => (new WebsiteRepository())->ownedBy((int) $user['id']),
            'resellers' => (new MemberRepository())->resellers(),
            'resellerCustomers' => (new MemberRepository())->customersOf((int) $user['id']),
            'members' => (new MemberRepository())->membersOf((int) $user['id']),
            'title' => (string) $user['name'],
            'breadcrumb' => [
                ['label' => t('users.title'), 'url' => '/users'],
                ['label' => (string) $user['name']],
            ],
            'user' => $user,
            'assigned' => $assigned,
            'available' => $available,
            'minLength' => AccountController::minLength(),
        ]);
    }

    public function store(array $params = []): void
    {
        $email = Input::text('email');
        $name = Input::text('name');
        $password = Input::raw('password');
        $role = Input::text('role');

        if (
            filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || $name === ''
            || !Role::isValid($role)
            || ($role === Role::CLUSTER_ADMIN && (!ClusterLogin::canIssue()
                || strlen($email) > 254 || preg_match('/^[^\p{Cc}]{1,80}$/uD', $name) !== 1))
        ) {
            Flash::set('error', t('flash.user_invalid'));
            Response::redirect('/users');
        }

        if ($role === Role::CLUSTER_ADMIN && ($problem = AccountController::checkPassword($password, $password, $email)) !== '') {
            Flash::set('error', $problem);
            Response::redirect('/users');
        }

        if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
            Flash::set('error', t('flash.password_too_short', ['min' => self::MIN_PASSWORD_LENGTH]));
            Response::redirect('/users');
        }

        try {
            (new UserRepository())->create($email, $name, password_hash($password, PASSWORD_DEFAULT), $role);
            AuditLog::record('user_created', $email);
            Flash::set('success', t('flash.user_created'));
        } catch (DomainException) {
            Flash::set('error', t('flash.user_exists'));
        } catch (PDOException $exception) {
            Flash::set('error', $exception->getCode() === '23000'
                ? t('flash.user_exists')
                : t('flash.database_error', ['message' => $exception->getMessage()]));
        }

        Response::redirect('/users');
    }

    /**
     * Passwort eines Kontos zurücksetzen. Ohne das wäre ein Kunde, der sein
     * Passwort vergisst, auf einen Zugang zum Server angewiesen.
     */
    public function resetPassword(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $user = (new UserRepository())->find($id);

        if ($user === null) {
            Flash::set('error', t('flash.user_not_found'));
            Response::redirect('/users');
        }

        $neu = Input::raw('new_password');
        $wiederholung = Input::raw('new_password_confirm');

        $problem = AccountController::checkPassword($neu, $wiederholung, (string) $user['email']);
        if ($problem !== '') {
            Flash::set('error', $problem);
            Response::redirect('/users/' . $id);
        }

        self::setPassword($user, $neu);
        Flash::set('success', t('flash.user_password_changed', ['email' => (string) $user['email']]));
        Response::redirect('/users/' . $id);
    }

    /** Neues, schon geprüftes Kennwort setzen und das Konto überall abmelden. @param array<string, mixed> $user */
    public static function setPassword(array $user, string $neu): void
    {
        $id = (int) $user['id'];
        (new UserRepository())->updatePassword($id, password_hash($neu, PASSWORD_DEFAULT));
        Auth::isAdmin() && (new UserRepository())->setEmailProven($id, true);
        AuditLog::record('user_password_reset', (string) $user['email']);
        // Ein zurückgesetztes Konto ist auf allen Geräten abgemeldet, auch dem eigenen.
        (new \Sernuvio\Repositories\SessionRepository())->deleteAll($id);
        // Auch die API-Schlüssel: Wer das Konto übernommen hatte, kann sich welche angelegt haben
        (new \Sernuvio\Repositories\ApiTokenRepository())->deleteAll($id);
    }

    /** Wiederverkäufer ein- oder ausschalten, oder das Konto einem Wiederverkäufer zuordnen. */
    public function assignReseller(array $params = []): void
    {
        $lock = ClusterHosting::lock();
        $id = (int) ($params['id'] ?? 0);
        $user = (new UserRepository())->find($id);
        if ($user === null || Role::isAdmin((string) $user['role'])) {
            $this->notFound();

            return;
        }
        $konten = new MemberRepository();
        $wahl = Input::text('reseller');
        $an = $wahl === 'self';
        $zu = $an ? 0 : (int) $wahl;
        if ($zu > 0 && ($zu === $id || !in_array($zu, array_map(static fn (array $r): int => (int) $r['id'], $konten->resellers()), true))) {
            Flash::set('error', t('flash.user_not_found'));
            Response::redirect('/users/' . $id);
        }
        if ($an !== ((int) $user['reseller'] === 1)) {
            $konten->setReseller($id, $an);
        }
        $an || $konten->assignReseller($id, $zu > 0 ? $zu : null);
        FeatureAccess::forget($id);
        AuditLog::record('user_reseller_changed', (string) $user['email']);
        Flash::set('success', t('team.saved'));
        Response::redirect('/users/' . $id);
    }

    public function destroy(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $repository = new UserRepository();
        $user = $repository->find($id);

        if ($user === null) {
            Flash::set('error', t('flash.user_not_found'));
            Response::redirect('/users');
        }

        if ($id === Auth::id()) {
            Flash::set('error', t('flash.user_self_delete'));
            Response::redirect('/users');
        }

        // Es muss immer mindestens ein Administrator übrig bleiben
        if (Role::isAdmin((string) $user['role']) && $repository->countAdmins() <= 1) {
            Flash::set('error', t('flash.user_last_admin'));
            Response::redirect('/users');
        }

        try {
            GameServerManager::withProvisionLock(static function () use ($id, $repository, $user): void {
                if ((new GameServerRepository())->pending($id) !== null) {
                    throw new \RuntimeException(t('games.user_pending_delete'));
                }
                if ((new VmRepository())->hasOwned($id)) {
                    throw new \RuntimeException(t('vms.user_delete'));
                }
                $repository->delete($id);
                AuditLog::record('user_deleted', (string) $user['email']);
            });
        } catch (\RuntimeException $failure) {
            Flash::set('error', $failure->getMessage());
            Response::redirect('/users/' . $id);
        }
        Flash::set('success', t('flash.user_deleted'));
        Response::redirect('/users');
    }

    /**
     * Paket zuweisen oder abnehmen.
     *
     * Abgenommen wird ohne Rückfrage: ein Konto ohne Paket hat keine Grenze,
     * da geht nichts verloren. Zugewiesen wird auch dann, wenn das Konto
     * schon mehr belegt, als das Paket erlaubt — sonst ließe sich ein Kunde
     * nicht herabstufen. Angelegt wird ab dann nichts mehr; die Anzeige
     * zeigt die Überschreitung rot.
     */
    public function assignPlan(array $params = []): void
    {
        $lock = ClusterHosting::lock();
        $id = (int) ($params['id'] ?? 0);
        $user = (new UserRepository())->find($id);

        if ($user === null) {
            $this->notFound();

            return;
        }

        if (Role::isAdmin((string) $user['role'])) {
            Flash::set('error', t('flash.plan_not_for_admin'));
            Response::redirect('/users/' . $id);
        }

        $pakete = new PlanRepository();
        $planId = Input::int('plan_id');
        $plan = $planId > 0 ? $pakete->find($planId) : null;

        if ($planId > 0 && $plan === null) {
            Flash::set('error', t('flash.plan_missing'));
            Response::redirect('/users/' . $id);
        }

        AuditLog::record('user_plan_changed', (string) $user['email'], (string) ($plan['name'] ?? ''));
        $pakete->assign($id, $plan === null ? null : (int) $plan['id']);

        Flash::set('success', $plan === null
            ? t('flash.plan_removed')
            : t('flash.plan_assigned', ['name' => (string) $plan['name']]));

        Response::redirect('/users/' . $id);
    }

    public function assignHostingServer(array $params): void
    {
        $lock = ClusterHosting::lock();
        $id = (int) ($params['id'] ?? 0);
        $users = new UserRepository();
        $user = $users->find($id);
        if ($user === null || $user['role'] !== 'user') {
            $this->notFound();
            return;
        }

        $selection = filter_var($_POST['hosting_server_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($selection === false || ($selection > 0 && !isset(ClusterHosting::nodes()[$selection]))) {
            Flash::set('error', t('hosting.unavailable'));
            Response::redirect('/users/' . $id);
        }

        $assigned = $selection > 0 ? $selection : null;
        if ((int) $user['hosting_server_id'] !== $selection) {
            foreach ((new WebsiteRepository())->ownedBy($id) as $website) {
                if ((int) $website['hosting_server_id'] !== $selection) {
                    Flash::set('error', t('hosting.move_required'));
                    Response::redirect('/users/' . $id);
                }
            }
        }
        $users->setHostingServer($id, $assigned);
        Flash::set('success', t('hosting.server_saved'));
        Response::redirect('/users/' . $id);
    }

    /**
     * Zuschaltbare Funktionen eines Kontos setzen.
     *
     * Das Formular überträgt für jede Funktion einen der drei Stände, also
     * entscheidet immer der vollständige Stand des Formulars. Ein fehlender
     * Eintrag heißt „wie im Paket" und nicht „unverändert" — sonst bliebe
     * nach einem Teilabsenden ein Rest von vorher stehen.
     */
    public function assignFeatures(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $user = (new UserRepository())->find($id);

        if ($user === null) {
            $this->notFound();

            return;
        }

        if (Role::isAdmin((string) $user['role'])) {
            Flash::set('error', t('flash.feature_not_for_admin'));
            Response::redirect('/users/' . $id);
        }

        $eingaben = $_POST['feature'] ?? [];
        $funktionen = new FeatureRepository();

        foreach (FeatureAccess::all() as $kennung) {
            $wert = is_array($eingaben) ? ($eingaben[$kennung] ?? 'plan') : 'plan';
            $funktionen->setUserFeature($id, $kennung, match ($wert) {
                'on' => true,
                'off' => false,
                default => null,
            });
        }

        FeatureAccess::forget($id);
        Flash::set('success', t('flash.features_saved'));
        Response::redirect('/users/' . $id);
    }

    public function grantAccess(array $params = []): void
    {
        $userId = (int) ($params['id'] ?? 0);
        $credentialId = Input::int('credential_id');

        if ((new UserRepository())->find($userId) === null) {
            $this->notFound();

            return;
        }

        if ((new CredentialRepository())->find($credentialId) === null) {
            Flash::set('error', t('flash.credential_not_found'));
            Response::redirect('/users/' . $userId);
        }

        (new AccessRepository())->grant($userId, $credentialId);
        Flash::set('success', t('flash.access_granted'));
        Response::redirect('/users/' . $userId);
    }

    public function assignGameLimits(array $params = []): void
    {
        $this->saveLimits($params, GameQuota::LIMITS, 'games', 'game', (new UserRepository())->setGameLimits(...));
    }

    public function assignMailLimits(array $params = []): void
    {
        $this->saveLimits($params, MailQuota::LIMITS, 'mail', 'mail', (new UserRepository())->setMailLimits(...));
    }

    public function assignVmLimits(array $params = []): void
    {
        $this->saveLimits($params, VmQuota::LIMITS, 'vms', 'vm', (new UserRepository())->setVmLimits(...));
    }

    /**
     * Kontingent am Benutzer. Ein leeres Feld übernimmt den Wert aus dem Paket.
     *
     * @param list<string> $fields
     * @param callable(int, array<string, ?int>): void $save
     */
    private function saveLimits(array $params, array $fields, string $texts, string $kind, callable $save): void
    {
        $id = (int) ($params['id'] ?? 0);
        $user = (new UserRepository())->find($id);
        if ($user === null || $user['role'] !== Role::USER) {
            $this->notFound();
            return;
        }
        $limits = [];
        foreach ($fields as $field) {
            $raw = $_POST[$field] ?? '';
            if (!is_string($raw) || ($raw !== '' && (!ctype_digit($raw) || (int) $raw !== QuotaManager::clampLimit((int) $raw)))) {
                Flash::set('error', t('games.quota_invalid'));
                Response::redirect('/users/' . $id . '#' . $kind . '-limits');
            }
            $limits[$field] = $raw === '' ? null : (int) $raw;
        }
        $save($id, $limits);
        AuditLog::record($kind . '_limits_changed', (string) $user['email']);
        Flash::set('success', t($texts . '.quota_saved'));
        Response::redirect('/users/' . $id . '#' . $kind . '-limits');
    }

    public function revokeAccess(array $params = []): void
    {
        $userId = (int) ($params['id'] ?? 0);
        $credentialId = (int) ($params['credentialId'] ?? 0);

        $revoked = (new AccessRepository())->revoke($userId, $credentialId);
        Flash::set(
            $revoked ? 'success' : 'error',
            t($revoked ? 'flash.access_revoked' : 'flash.access_not_found')
        );
        Response::redirect('/users/' . $userId);
    }

    private function notFound(): void
    {
        http_response_code(404);
        View::render('error', [
            'title' => t('error.title', ['code' => 404]),
            'code' => 404,
            'message' => t('flash.user_not_found'),
        ]);
    }
}
