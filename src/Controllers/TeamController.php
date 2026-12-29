<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use DomainException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Customers;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PlanManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\Role;
use Sernuvio\Core\View;
use Sernuvio\Repositories\GameServerRepository;
use Sernuvio\Repositories\MemberRepository;
use Sernuvio\Repositories\PlanRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\VmRepository;

/**
 * Für ein anderes Konto arbeiten: als Kunde anmelden, weitere Zugänge zum eigenen Konto, Kunden eines Wiederverkäufers.
 * Wer für wen handeln darf, entscheidet Auth::mayActFor(), und zwar bei jeder Anfrage neu.
 */
final class TeamController
{
    private const MAX_MEMBERS = 20;
    private const MAX_CUSTOMERS = 1000;

    // --- In ein Konto wechseln ---------------------------------------------------

    public function start(array $params = []): void
    {
        $ziel = (new UserRepository())->find((int) ($params['id'] ?? 0));
        if ($ziel === null || Auth::mayActFor($ziel) === null) {
            Flash::set('error', t('acting.denied'));
            Response::redirect('/');
        }
        Auth::actFor((int) $ziel['id']);
        AuditLog::record('acting_started', (string) $ziel['email']);
        Response::redirect('/');
    }

    public function stop(array $params = []): void
    {
        $fuer = (int) ($_SESSION['acting_for'] ?? 0);
        Auth::actFor(0);
        Response::redirect(Auth::isAdmin() && $fuer > 0 ? '/users/' . $fuer : '/');
    }

    // --- Weitere Zugänge zum eigenen Konto ---------------------------------------

    public function index(array $params = []): void
    {
        $ich = $this->owner();
        View::render('team/index', [
            'title' => t('team.title'),
            'breadcrumb' => [['label' => t('team.title')]],
            'members' => (new MemberRepository())->membersOf((int) $ich['id']),
            'minLength' => AccountController::minLength(),
        ]);
    }

    /**
     * Gibt es die Adresse schon, bekommt dieses Konto den Zugang und behält sein Kennwort. Die Meldung ist in beiden Fällen
     * gleich, sonst ließe sich hier abfragen, wer ein Konto hat.
     */
    public function store(array $params = []): void
    {
        $ich = $this->owner();
        $email = Input::text('email');
        $kennwort = Input::raw('password');
        $stufe = Input::text('level') === 'manage' ? 'manage' : 'read';
        $mitglieder = new MemberRepository();
        $problem = match (true) {
            filter_var($email, FILTER_VALIDATE_EMAIL) === false || strcasecmp($email, (string) $ich['email']) === 0 => t('flash.user_invalid'),
            count($mitglieder->membersOf((int) $ich['id'])) >= self::MAX_MEMBERS => t('team.too_many', ['max' => self::MAX_MEMBERS]),
            default => AccountController::checkPassword($kennwort, $kennwort, $email),
        };
        if ($problem !== '') {
            Flash::set('error', $problem);
            Response::redirect('/team');
        }
        // Vor der Abfrage gerechnet, damit auch die Dauer nichts verrät
        $hash = password_hash($kennwort, PASSWORD_DEFAULT);
        $konten = new UserRepository();
        $person = $konten->findByEmail($email);
        if ($person === null) {
            try {
                $id = $konten->create($email, mb_substr($email, 0, 80), $hash, Role::USER);
                $konten->markMember($id);
                $konten->setEmailProven($id, false);
            } catch (DomainException) {
                Flash::set('error', t('flash.user_exists'));
                Response::redirect('/team');
            }
        } else {
            $id = (int) $person['id'];
            // Sonst legte jemand vorab ein Konto mit fremder Adresse an und säße nach der Einladung mit im Konto
            if ((int) $person['email_unproven'] === 1 && $mitglieder->level((int) $ich['id'], $id) === null) {
                Flash::set('error', t('team.unproven', ['email' => $email]));
                Response::redirect('/team');
            }
        }
        $mitglieder->put((int) $ich['id'], $id, $stufe);
        AuditLog::record('member_added', $email, $stufe);
        Flash::set('success', t('team.added'));
        Response::redirect('/team');
    }

    public function update(array $params = []): void
    {
        $ich = $this->owner();
        $mitglieder = new MemberRepository();
        $id = (int) ($params['id'] ?? 0);
        if ($mitglieder->level((int) $ich['id'], $id) !== null) {
            $mitglieder->put((int) $ich['id'], $id, Input::text('level') === 'manage' ? 'manage' : 'read');
            Flash::set('success', t('team.saved'));
        }
        Response::redirect('/team');
    }

    public function remove(array $params = []): void
    {
        $ich = $this->owner();
        $id = (int) ($params['id'] ?? 0);
        $person = (new UserRepository())->find($id);
        if ($person !== null && (new MemberRepository())->level((int) $ich['id'], $id) !== null) {
            (new MemberRepository())->remove((int) $ich['id'], $id);
            AuditLog::record('member_removed', (string) $person['email']);
            Flash::set('success', t('team.removed'));
        }
        Response::redirect('/team');
    }

    // --- Kunden eines Wiederverkäufers -------------------------------------------

    public function customers(array $params = []): void
    {
        $ich = $this->reseller();
        View::render('team/customers', [
            'title' => t('customers.title'),
            'breadcrumb' => [['label' => t('customers.title')]],
            'customers' => (new MemberRepository())->customersOf((int) $ich['id']),
            'plans' => (new PlanRepository())->all(),
            'state' => (new PlanManager())->state($ich),
            'minLength' => AccountController::minLength(),
        ]);
    }

    public function storeCustomer(array $params = []): void
    {
        $ich = $this->reseller();
        $email = Input::text('email');
        $name = Input::text('name');
        $kennwort = Input::raw('password');
        $plan = (new PlanRepository())->find(Input::int('plan_id'));
        $problem = match (true) {
            filter_var($email, FILTER_VALIDATE_EMAIL) === false || $name === '' || mb_strlen($name) > 100 => t('flash.user_invalid'),
            $plan === null => t('customers.need_plan'),
            count((new MemberRepository())->customersOf((int) $ich['id'])) >= self::MAX_CUSTOMERS => t('team.too_many', ['max' => self::MAX_CUSTOMERS]),
            default => AccountController::checkPassword($kennwort, $kennwort, $email),
        };
        if ($problem !== '') {
            Flash::set('error', $problem);
            Response::redirect('/customers');
        }
        try {
            $konten = new UserRepository();
            $id = $konten->create($email, $name, password_hash($kennwort, PASSWORD_DEFAULT), Role::USER);
            (new MemberRepository())->assignReseller($id, (int) $ich['id']);
            $konten->setEmailProven($id, false);
            (new PlanRepository())->assign($id, (int) $plan['id']);
            $konten->setHostingServer($id, $ich['hosting_server_id'] === null ? null : (int) $ich['hosting_server_id']);
            AuditLog::record('user_created', $email);
            Flash::set('success', t('flash.user_created'));
        } catch (DomainException) {
            Flash::set('error', t('flash.user_exists'));
        }
        Response::redirect('/customers');
    }

    /** Konto sperren oder freigeben, vom Administrator oder Wiederverkäufer. */
    public function suspend(array $params = []): void
    {
        $kunde = Customers::find((int) ($params['id'] ?? 0));
        $zurueck = Auth::isAdmin() ? '/users' . ($kunde === null ? '' : '/' . $kunde['id']) : '/customers';
        if ($kunde === null) {
            Flash::set('error', t('flash.user_not_found'));
            Response::redirect($zurueck);
        }
        $an = $kunde['suspended_at'] === null;
        $rest = $an ? Customers::suspend($kunde, Input::text('reason')) : Customers::unsuspend($kunde);
        Flash::set('success', t($an ? 'customers.suspended' : 'customers.unsuspended'));
        foreach ($rest as $hinweis) {
            Flash::set('error', $hinweis);
        }
        Response::redirect($zurueck);
    }

    public function customerPlan(array $params = []): void
    {
        $kunde = $this->customer($params);
        $plan = (new PlanRepository())->find(Input::int('plan_id'));
        if ($plan === null) {
            Flash::set('error', t('customers.need_plan'));
        } else {
            (new PlanRepository())->assign((int) $kunde['id'], (int) $plan['id']);
            AuditLog::record('user_plan_changed', (string) $kunde['email'], (string) $plan['name']);
            Flash::set('success', t('team.saved'));
        }
        Response::redirect('/customers');
    }

    public function customerPassword(array $params = []): void
    {
        $kunde = $this->customer($params);
        $neu = Input::raw('new_password');
        $problem = AccountController::checkPassword($neu, $neu, (string) $kunde['email']);
        if ($problem !== '') {
            Flash::set('error', $problem);
            Response::redirect('/customers');
        }
        UserController::setPassword($kunde, $neu);
        Flash::set('success', t('flash.user_password_changed', ['email' => (string) $kunde['email']]));
        Response::redirect('/customers');
    }

    public function customerDelete(array $params = []): void
    {
        $kunde = $this->customer($params);
        $id = (int) $kunde['id'];
        if ((new PlanManager())->usage($id)['websites'] > 0 || (new VmRepository())->hasOwned($id) || (new GameServerRepository())->hasOwned($id)
            || (new GameServerRepository())->pending($id) !== null) {
            Flash::set('error', t('customers.not_empty'));
            Response::redirect('/customers');
        }
        (new UserRepository())->delete($id);
        AuditLog::record('user_deleted', (string) $kunde['email']);
        Flash::set('success', t('flash.user_deleted'));
        Response::redirect('/customers');
    }

    /** Das Konto, dessen Zugänge verwaltet werden. Wer selbst nur Zugang hat, kommt hier nicht hin (Router). @return array<string, mixed> */
    private function owner(): array
    {
        $ich = Auth::user();
        if ($ich === null || Auth::isAdmin() || !isset($ich['id'])) {
            Response::redirect('/users');
        }

        return $ich;
    }

    /** @return array<string, mixed> */
    private function reseller(): array
    {
        $ich = Auth::user();
        if ($ich === null || (int) ($ich['reseller'] ?? 0) !== 1) {
            Response::redirect('/');
        }

        return $ich;
    }

    /** @return array<string, mixed> */
    private function customer(array $params): array
    {
        $ich = $this->reseller();
        $kunde = (new UserRepository())->find((int) ($params['id'] ?? 0));
        if ($kunde === null || $kunde['role'] !== Role::USER || (int) $kunde['reseller_id'] !== (int) $ich['id']) {
            Flash::set('error', t('flash.user_not_found'));
            Response::redirect('/customers');
        }

        return $kunde;
    }
}
