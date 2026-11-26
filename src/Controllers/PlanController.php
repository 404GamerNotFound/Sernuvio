<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use PDOException;
use Sernuvio\Core\App;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Money;
use Sernuvio\Core\QuotaManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Payments\Gateways;
use Sernuvio\Repositories\FeatureRepository;
use Sernuvio\Repositories\PlanRepository;

/**
 * Pakete anlegen, ändern, löschen.
 *
 * Ein Paket ist nur eine Zeile mit Zahlen — die Arbeit steckt darin, dass
 * keine davon ein Konto aussperrt, das längst mehr belegt. Deshalb ändert
 * eine Änderung am Paket nie die Quoten bestehender Webseiten, und das
 * Löschen nimmt den Konten nur das Paket, nicht sich selbst.
 */
final class PlanController
{
    private const MAX_NAME = 60;

    /**
     * Welche Zahlarten eingerichtet sind — und wohin sie melden sollen.
     *
     * Steht auf der Paketseite, weil hier die Preise stehen und ein Preis
     * ohne eine funktionierende Zahlart nur ein Wunsch ist. Die Adresse für
     * die Meldungen muss beim Anbieter eingetragen werden; sie hier zu
     * zeigen erspart das Zusammensuchen und die Tippfehler.
     *
     * Schlüssel tauchen nicht auf, nur ob welche hinterlegt sind.
     *
     * @return list<array{id: string, label: string, ready: bool, webhook: string}>
     */
    private function zahlarten(): array
    {
        $aus = [];

        foreach (Gateways::all() as $anbieter) {
            if ($anbieter->id() === 'manual') {
                continue;
            }

            $aus[] = [
                'id' => $anbieter->id(),
                'label' => $anbieter->label(),
                'ready' => $anbieter->isConfigured(),
                'webhook' => Gateways::webhookUrl($anbieter->id()),
            ];
        }

        return $aus;
    }

    public function index(array $params = []): void
    {
        View::render('plans/index', [
            'title' => t('plans.title'),
            'breadcrumb' => [['label' => t('plans.title')]],
            'plans' => (new PlanRepository())->all(),
            'limits' => PlanRepository::LIMITS,
            'providers' => $this->zahlarten(),
            'billingEnabled' => App::config('billing.enabled', false) === true,
        ]);
    }

    public function edit(array $params = []): void
    {
        $plan = (new PlanRepository())->find((int) ($params['id'] ?? 0));
        if ($plan === null) {
            Flash::set('error', t('flash.plan_missing'));
            Response::redirect('/plans');
        }

        View::render('plans/form', [
            'features' => (new FeatureRepository())->forPlan((int) $plan['id']),
            'title' => (string) $plan['name'],
            'breadcrumb' => [
                ['label' => t('plans.title'), 'url' => '/plans'],
                ['label' => (string) $plan['name']],
            ],
            'plan' => $plan,
        ]);
    }

    public function store(array $params = []): void
    {
        $name = Input::text('name');
        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            Flash::set('error', t('flash.plan_invalid'));
            Response::redirect('/plans');
        }

        try {
            $id = (new PlanRepository())->create(
                $name,
                mb_substr(Input::text('description'), 0, 200),
                QuotaManager::clampLimit(Input::int('sort_order')),
                $this->grenzenAusFormular()
            );
            Flash::set('success', t('flash.plan_created', ['name' => $name]));
            Response::redirect('/plans/' . $id);
        } catch (PDOException $exception) {
            Flash::set('error', $exception->getCode() === '23000'
                ? t('flash.plan_exists', ['name' => $name])
                : t('flash.database_error', ['message' => $exception->getMessage()]));
            Response::redirect('/plans');
        }
    }

    public function update(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $pakete = new PlanRepository();

        if ($pakete->find($id) === null) {
            Flash::set('error', t('flash.plan_missing'));
            Response::redirect('/plans');
        }

        $name = Input::text('name');
        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            Flash::set('error', t('flash.plan_invalid'));
            Response::redirect('/plans/' . $id);
        }

        try {
            $pakete->update(
                $id,
                $name,
                mb_substr(Input::text('description'), 0, 200),
                QuotaManager::clampLimit(Input::int('sort_order')),
                $this->grenzenAusFormular()
            );
            $pakete->setPrices(
                $id,
                Input::text('currency'),
                [
                    'price_monthly_cents' => Money::parse(Input::text('price_monthly')),
                    'price_yearly_cents' => Money::parse(Input::text('price_yearly')),
                    'setup_cents' => Money::parse(Input::text('setup')),
                    'vat_percent' => $this->satzAusFormular(),
                ],
                Input::text('purchasable') === '1'
            );
            (new FeatureRepository())->setPlanFeatures($id, $this->funktionenAusFormular());
            FeatureAccess::forgetPlan($id);
            Flash::set('success', t('flash.plan_saved', ['name' => $name]));
        } catch (PDOException $exception) {
            Flash::set('error', $exception->getCode() === '23000'
                ? t('flash.plan_exists', ['name' => $name])
                : t('flash.database_error', ['message' => $exception->getMessage()]));
        }

        Response::redirect('/plans/' . $id);
    }

    /**
     * Löschen. Verlangt den getippten Namen — an einem Paket hängen Konten,
     * und ein Fehlgriff in einer Liste gleichartiger Zeilen ist zu leicht.
     */
    public function destroy(array $params = []): void
    {
        $pakete = new PlanRepository();
        $plan = $pakete->find((int) ($params['id'] ?? 0));

        if ($plan === null) {
            Flash::set('error', t('flash.plan_missing'));
            Response::redirect('/plans');
        }

        if (Input::text('confirm') !== (string) $plan['name']) {
            Flash::set('error', t('flash.plan_confirm_mismatch', ['name' => (string) $plan['name']]));
            Response::redirect('/plans');
        }

        $betroffen = (int) ($plan['user_count'] ?? 0);
        (new FeatureRepository())->forgetPlan((int) $plan['id']);
        $pakete->delete((int) $plan['id']);

        Flash::set('success', $betroffen > 0
            ? t('flash.plan_deleted_with_users', ['name' => (string) $plan['name'], 'count' => $betroffen])
            : t('flash.plan_deleted', ['name' => (string) $plan['name']]));

        Response::redirect('/plans');
    }

    /**
     * Der Steuersatz aus dem Formular, in Hundertstel Prozent.
     *
     * Eingegeben wird „19" oder „8,1" — gespeichert wird 1900 bzw. 810.
     * Money::parse rechnet genau so: zwei Nachkommastellen, ganzzahlig.
     */
    private function satzAusFormular(): int
    {
        return Money::clampVat(Money::parse(Input::text('vat_percent')));
    }

    /**
     * Die angekreuzten Funktionen. Nicht angekreuzt heißt abgewählt — ein
     * Formular überträgt leere Kästchen nicht, also entscheidet immer der
     * vollständige Stand des Formulars, nie ein Rest von vorher.
     *
     * @return list<string>
     */
    private function funktionenAusFormular(): array
    {
        $gewaehlt = $_POST['features'] ?? [];

        return is_array($gewaehlt)
            ? array_values(array_filter(
                array_map(strval(...), $gewaehlt),
                FeatureAccess::isFeature(...)
            ))
            : [];
    }

    /** @return array<string, int> */
    private function grenzenAusFormular(): array
    {
        $werte = [];
        foreach (PlanRepository::LIMITS as $feld) {
            if (array_key_exists($feld, $_POST)) {
                $werte[$feld] = QuotaManager::clampLimit(Input::int($feld));
            }
        }

        return $werte;
    }
}
