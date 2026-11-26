<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\App;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Payments\Gateways;
use Sernuvio\Payments\PaymentException;
use Sernuvio\Payments\PaypalGateway;
use Sernuvio\Repositories\InvoiceRepository;
use Sernuvio\Repositories\SubscriptionRepository;

/**
 * Der Weg, auf dem ein Kunde seine eigene Rechnung bezahlt.
 *
 * Alles andere am Abrechnungsteil ist Administratorensache
 * (BillingController). Hier ist das Gegenteil: ein Kunde sieht **nur seine
 * eigenen** Rechnungen und kann an ihnen auch nur eines tun — bezahlen.
 *
 * ZWEI REGELN, die den ganzen Controller tragen:
 *
 * **Die Rechnungskennung aus der Adresse beweist nichts.** Jede Rechnung
 * wird geladen und dann gegen das angemeldete Konto geprüft. Ohne diese
 * Prüfung könnte jeder Kunde durch Hochzählen die Rechnungen aller anderen
 * ansehen — die Art Fehler, die niemandem auffällt, bis sie jemandem
 * auffällt.
 *
 * **Die Rückkehr des Kunden bucht nichts.** Die Seite nach dem Bezahlen sagt
 * "danke" und sonst nichts; bezahlt ist eine Rechnung, wenn der Webhook das
 * sagt. Wer hier buchen würde, hätte eine Anwendung, in der man sich durch
 * Aufrufen einer Adresse selbst eine Rechnung quittiert.
 */
final class CheckoutController
{
    /** Die eigenen Rechnungen und der eigene Vertrag. */
    public function mine(): void
    {
        if (!$this->abrechnungAn()) {
            $this->notFound();

            return;
        }

        $user = Auth::user();
        if ($user === null) {
            Response::redirect('/login');
        }

        $rechnungen = new InvoiceRepository();
        $zahlarten = [];

        foreach (Gateways::configured() as $anbieter) {
            // Überweisung erscheint nicht als Knopf: dafür gibt es keine
            // Bezahlseite, sondern die Bankverbindung auf der Rechnung.
            if ($anbieter->id() !== 'manual') {
                $zahlarten[] = ['id' => $anbieter->id(), 'label' => $anbieter->label()];
            }
        }

        View::render('billing/mine', [
            'title' => t('billing.my_invoices'),
            'subscription' => (new SubscriptionRepository())->activeForUser((int) $user['id']),
            'invoices' => $rechnungen->forUser((int) $user['id']),
            'methods' => $zahlarten,
            'baseUrlMissing' => App::baseUrl() === '',
        ]);
    }

    /** Einen Bezahlvorgang beginnen und den Kunden zum Anbieter schicken. */
    public function start(array $params = []): void
    {
        if (!$this->abrechnungAn()) {
            $this->notFound();

            return;
        }

        $rechnung = $this->eigene((int) ($params['id'] ?? 0));

        if ((string) $rechnung['status'] !== 'open') {
            Flash::set('error', t('billing.not_open'));
            Response::redirect('/billing');
        }

        $anbieter = Gateways::get(Input::text('provider'));

        if ($anbieter === null || !$anbieter->isConfigured() || $anbieter->id() === 'manual') {
            Flash::set('error', t('billing.method_unavailable'));
            Response::redirect('/billing');
        }

        $basis = App::baseUrl();
        if ($basis === '') {
            // Ohne eigene Adresse kann der Anbieter nicht zurückrufen. Das
            // hier abzufangen ist freundlicher, als den Kunden auf eine
            // Bezahlseite zu schicken, von der er nicht zurückfindet.
            Flash::set('error', t('billing.base_url_missing'));
            Response::redirect('/billing');
        }

        $id = (int) $rechnung['id'];

        try {
            $sitzung = $anbieter->createCheckout(
                $rechnung,
                $basis . '/billing/invoices/' . $id . '/return',
                $basis . '/billing/invoices/' . $id . '/abort',
            );
        } catch (PaymentException $fehler) {
            Flash::set('error', $fehler->getMessage());
            Response::redirect('/billing');
        }

        // Der Versuch wird vermerkt, bevor der Kunde das Haus verlässt. Kommt
        // er nie zurück und meldet sich auch der Anbieter nicht, steht
        // hinterher wenigstens da, dass es einen Versuch gab — sonst ist ein
        // verschwundener Vorgang nicht von einem nie begonnenen zu
        // unterscheiden.
        (new InvoiceRepository())->addPayment([
            'invoice_id' => $id,
            'provider' => $anbieter->id(),
            'provider_reference' => (string) $sitzung['reference'],
            'status' => 'pending',
            'amount_cents' => (int) $rechnung['gross_cents'],
            'currency' => (string) $rechnung['currency'],
        ]);

        Response::external((string) $sitzung['url'], $anbieter->checkoutHosts());
    }

    /**
     * Die Seite nach dem Bezahlen.
     *
     * Sie stellt nichts fest, sie zeigt nur den Stand an. Steht die Rechnung
     * noch auf offen, ist das kein Fehler: bei Lastschrift und Überweisung
     * über einen Anbieter dauert es Tage, und auch bei Karte kann der Webhook
     * ein paar Sekunden hinterherlaufen.
     */
    public function done(array $params = []): void
    {
        if (!$this->abrechnungAn()) {
            $this->notFound();

            return;
        }

        $rechnung = $this->eigene((int) ($params['id'] ?? 0));

        // Der eine Fall, in dem hier doch etwas geschieht: PayPal braucht
        // nach der Zustimmung noch den Einzug. Normalerweise löst ihn die
        // Meldung CHECKOUT.ORDER.APPROVED aus — ist bei PayPal kein Webhook
        // eingerichtet, ist dies die einzige Stelle, an der er passieren
        // kann. Zweimal einziehen ist unschädlich.
        $marke = Input::query('token');
        $paypal = Gateways::get('paypal');

        if ($marke !== '' && $paypal instanceof PaypalGateway && $paypal->isConfigured()) {
            try {
                $paypal->capture($marke);
            } catch (PaymentException $fehler) {
                // Dem Kunden hilft diese Meldung nicht weiter; der Webhook
                // kann es ohnehin noch richten.
                error_log('Sernuvio PayPal-Einzug auf der Rückkehrseite: ' . $fehler->getMessage());
            }
        }

        View::render('billing/thanks', [
            'title' => t('billing.thanks_title'),
            // Frisch laden: der Webhook kann in der Zwischenzeit da gewesen sein.
            'invoice' => (new InvoiceRepository())->find((int) $rechnung['id']),
            'aborted' => false,
        ]);
    }

    /** Der Kunde hat beim Anbieter abgebrochen. */
    public function abort(array $params = []): void
    {
        if (!$this->abrechnungAn()) {
            $this->notFound();

            return;
        }

        $rechnung = $this->eigene((int) ($params['id'] ?? 0));

        View::render('billing/thanks', [
            'title' => t('billing.aborted_title'),
            'invoice' => $rechnung,
            'aborted' => true,
        ]);
    }

    /**
     * Ist die Abrechnung überhaupt eingeschaltet?
     *
     * Die Navigationsleiste blendet den Eintrag aus, wenn nicht — das genügt
     * aber nicht: eine Adresse, die niemand verlinkt, ist immer noch
     * erreichbar. Wer sie bei abgeschalteter Abrechnung aufruft, soll nicht
     * eine Seite sehen, auf der er zum Bezahlen aufgefordert wird.
     */
    private function abrechnungAn(): bool
    {
        return App::config('billing.enabled', false) === true;
    }

    private function notFound(): void
    {
        http_response_code(404);
        View::render('error', [
            'title' => t('error.title', ['code' => 404]),
            'code' => 404,
            'message' => t('error.404'),
        ]);
    }

    /**
     * Eine Rechnung laden, die dem angemeldeten Konto gehört.
     *
     * Gibt es sie nicht oder gehört sie jemand anderem, ist die Antwort
     * dieselbe. Ein Unterschied wäre eine Auskunft darüber, welche
     * Rechnungsnummern vergeben sind.
     *
     * @return array<string, mixed>
     */
    private function eigene(int $id): array
    {
        $user = Auth::user();
        if ($user === null) {
            Response::redirect('/login');
        }

        $rechnung = (new InvoiceRepository())->find($id);

        if ($rechnung === null || (int) $rechnung['user_id'] !== (int) $user['id']) {
            Flash::set('error', t('billing.invoice_missing'));
            Response::redirect('/billing');
        }

        return $rechnung;
    }
}
