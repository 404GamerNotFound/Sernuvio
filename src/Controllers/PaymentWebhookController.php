<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\Billing;
use Sernuvio\Core\Security;
use Sernuvio\Payments\Gateways;
use Sernuvio\Payments\PaymentException;
use Throwable;

/**
 * Meldungen der Zahlungsanbieter.
 *
 * Die einzige Stelle der Anwendung, an der jemand ohne Anmeldung etwas
 * auslöst, das Geld betrifft. Entsprechend eng:
 *
 *   - **Der Gateway prüft die Signatur, nicht dieser Controller.** Jeder
 *     Anbieter macht das anders — Stripe rechnet lokal, PayPal fragt beim
 *     eigenen Server nach. Hier steht nur der Ablauf drumherum.
 *   - **Doppelte Zustellung wird abgefangen.** Stripe und PayPal schicken
 *     dieselbe Meldung erneut, wenn die erste Antwort ausbleibt. Ohne das
 *     würde eine Zahlung zweimal verbucht.
 *   - **Nach außen wird nichts verraten.** Ob eine Rechnung existiert, ob
 *     die Signatur falsch war, ob der Anbieter eingerichtet ist — all das
 *     wäre für jemanden, der hier probiert, eine Auskunft. Es gibt 204 oder
 *     400, und sonst nichts.
 *
 * Die 204 bei einer Meldung ohne Belang ist Absicht: sagt man dem Anbieter
 * nicht, dass man sie bekommen hat, schickt er sie stundenlang weiter.
 */
final class PaymentWebhookController
{
    /** Mehr als das schickt kein Anbieter. Alles darüber wird nicht gelesen. */
    private const MAX_BODY = 262144;

    public function receive(array $params = []): void
    {
        Security::sendHeaders();

        $anbieter = Gateways::get((string) ($params['provider'] ?? ''));
        if ($anbieter === null || !$anbieter->isConfigured()) {
            $this->antwort(404);

            return;
        }

        $rumpf = file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if ($rumpf === false || strlen($rumpf) > self::MAX_BODY) {
            $this->antwort(413);

            return;
        }

        try {
            $ereignis = $anbieter->parseWebhook($rumpf, $this->headers());
        } catch (PaymentException) {
            // Signatur stimmt nicht. Kein Hinweis darauf, was gefehlt hat.
            $this->antwort(400);

            return;
        } catch (Throwable $fehler) {
            error_log('Sernuvio Zahlungs-Webhook: ' . $fehler->getMessage());
            $this->antwort(500);

            return;
        }

        if ($ereignis === null) {
            // Echt, aber ohne Belang. Bestätigen, damit der Anbieter aufhört.
            $this->antwort(204);

            return;
        }

        try {
            (new Billing())->applyEvent($ereignis);
        } catch (Throwable $fehler) {
            error_log('Sernuvio Zahlungsbuchung: ' . $fehler->getMessage());
            $this->antwort(500);

            return;
        }

        $this->antwort(204);
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        $aus = [];
        foreach ($_SERVER as $name => $wert) {
            if (is_string($name) && str_starts_with($name, 'HTTP_') && is_string($wert)) {
                $aus[strtolower(str_replace('_', '-', substr($name, 5)))] = $wert;
            }
        }

        return $aus;
    }

    private function antwort(int $status): void
    {
        http_response_code($status);
        header('Cache-Control: no-store');
    }
}
