<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use DateTimeImmutable;
use RuntimeException;
use Sernuvio\Core\Billing;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\Role;
use Sernuvio\Repositories\InvoiceRepository;
use Sernuvio\Repositories\PlanRepository;
use Sernuvio\Repositories\SubscriptionRepository;
use Sernuvio\Repositories\UserRepository;

/**
 * Verträge und Rechnungen bedienen.
 *
 * Alles hier ist Administratorensache. Ein Kunde, der sich selbst eine
 * Rechnung als bezahlt markieren könnte, wäre ein Kunde, der nie wieder
 * bezahlt — und ein Kunde, der sich selbst ein Paket bucht, muss das über
 * einen Bezahlvorgang tun, nicht über einen Knopf.
 */
final class BillingController
{
    public function subscribe(array $params = []): void
    {
        $user = $this->kunde($params);
        $plan = (new PlanRepository())->find(Input::int('plan_id'));

        if ($plan === null || (int) ($plan['purchasable'] ?? 0) !== 1) {
            Flash::set('error', t('billing.plan_not_purchasable'));
            Response::redirect('/users/' . (int) $user['id']);
        }

        try {
            (new Billing())->subscribe($user, $plan, Input::text('period') ?: 'monthly');
            Flash::set('success', t('billing.subscribed', ['plan' => (string) $plan['name']]));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }

        Response::redirect('/users/' . (int) $user['id']);
    }

    public function cancel(array $params = []): void
    {
        $user = $this->kunde($params);
        $vertrag = (new SubscriptionRepository())->activeForUser((int) $user['id']);

        if ($vertrag !== null) {
            (new Billing())->cancel((int) $vertrag['id']);
            Flash::set('success', t('billing.canceled_at_end'));
        }

        Response::redirect('/users/' . (int) $user['id']);
    }

    public function resume(array $params = []): void
    {
        $user = $this->kunde($params);
        $vertrag = (new SubscriptionRepository())->activeForUser((int) $user['id']);

        if ($vertrag !== null) {
            (new Billing())->resume((int) $vertrag['id']);
            Flash::set('success', t('billing.resumed'));
        }

        Response::redirect('/users/' . (int) $user['id']);
    }

    /** Eine Rechnung für den laufenden Zeitraum stellen. */
    public function invoice(array $params = []): void
    {
        $user = $this->kunde($params);
        $vertrag = (new SubscriptionRepository())->activeForUser((int) $user['id']);

        if ($vertrag === null) {
            Flash::set('error', t('billing.no_subscription'));
            Response::redirect('/users/' . (int) $user['id']);
        }

        try {
            $id = (new Billing())->invoiceFor($vertrag);
            $rechnung = (new InvoiceRepository())->find($id);
            Flash::set('success', t('billing.invoice_created', [
                'number' => (string) ($rechnung['number'] ?? ''),
            ]));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }

        Response::redirect('/users/' . (int) $user['id']);
    }

    /** Eine Überweisung von Hand abhaken. */
    public function settle(array $params = []): void
    {
        $rechnungen = new InvoiceRepository();
        $rechnung = $rechnungen->find((int) ($params['id'] ?? 0));

        if ($rechnung === null) {
            Flash::set('error', t('billing.invoice_missing'));
            Response::redirect('/users');
        }

        if ((new Billing())->settleManually((int) $rechnung['id'], Input::text('note'))) {
            Flash::set('success', t('billing.marked_paid', ['number' => (string) $rechnung['number']]));
        } else {
            Flash::set('error', t('billing.not_open'));
        }

        Response::redirect('/users/' . (int) $rechnung['user_id']);
    }

    /**
     * Stornieren. Die Rechnung bleibt in den Büchern, sie gilt nur nicht
     * mehr — gelöscht wird eine vergebene Nummer nicht.
     */
    public function void(array $params = []): void
    {
        $rechnungen = new InvoiceRepository();
        $rechnung = $rechnungen->find((int) ($params['id'] ?? 0));

        if ($rechnung === null) {
            Flash::set('error', t('billing.invoice_missing'));
            Response::redirect('/users');
        }

        if ($rechnungen->void((int) $rechnung['id'], Input::text('reason'))) {
            Flash::set('success', t('billing.voided', ['number' => (string) $rechnung['number']]));
        } else {
            Flash::set('error', t('billing.not_open'));
        }

        Response::redirect('/users/' . (int) $rechnung['user_id']);
    }

    /** @return array<string, mixed> */
    private function kunde(array $params): array
    {
        $user = (new UserRepository())->find((int) ($params['id'] ?? 0));

        if ($user === null) {
            Flash::set('error', t('flash.user_not_found'));
            Response::redirect('/users');
        }

        if (Role::isAdmin((string) $user['role'])) {
            Flash::set('error', t('billing.not_for_admin'));
            Response::redirect('/users/' . (int) $user['id']);
        }

        return $user;
    }
}
