<?php
declare(strict_types=1);

namespace Sernuvio\Payments;

/**
 * Ein Zahlungsanbieter.
 *
 * Geschnitten nach dem, was Stripe und PayPal gemeinsam haben, und das ist
 * weniger, als ihre SDKs vermuten lassen. Beide laufen nach demselben Muster:
 *
 *   1. Die Anwendung fragt nach einer Bezahlseite für einen Betrag.
 *   2. Der Kunde geht dorthin und bezahlt — **außerhalb** dieser Anwendung.
 *   3. Der Anbieter meldet das Ergebnis über einen Webhook zurück.
 *   4. Der Kunde landet wieder auf einer Seite der Anwendung.
 *
 * Entscheidend ist Schritt 2: **Kartennummern, Bankverbindungen und Passwörter
 * berührt Sernuvio nie.** Sie werden beim Anbieter eingegeben, nicht hier.
 * Eine Umsetzung dieser Schnittstelle, die ein Kartenfeld in die eigene
 * Oberfläche holt, ist falsch gebaut — dann gelten plötzlich die Regeln von
 * PCI-DSS für diesen Server.
 *
 * Verlassen wird sich auf Schritt 3, nicht auf Schritt 4. Die Rückkehr des
 * Kunden ist ein Hinweis, keine Tatsache: Browser schließen sich, Netze
 * brechen ab, und die Adresse lässt sich tippen. Gebucht wird, was der
 * Webhook sagt — und der wird geprüft, bevor man ihm glaubt.
 */
interface PaymentGateway
{
    /** Die Kennung, die in `payments.provider` und `subscriptions.provider` steht. */
    public function id(): string;

    /** Der Name für die Oberfläche. */
    public function label(): string;

    /**
     * Ist der Anbieter eingerichtet?
     *
     * Ohne Zugangsdaten gibt es keine Bezahlseite. Die Oberfläche fragt das,
     * bevor sie die Zahlart überhaupt anbietet.
     */
    public function isConfigured(): bool;

    /**
     * Eine Bezahlseite für eine Rechnung.
     *
     * @param array<string, mixed> $invoice Die Rechnung, wie sie in der Datenbank steht
     * @param string $returnUrl Wohin der Kunde nach dem Bezahlen zurückkehrt
     * @param string $cancelUrl Wohin bei Abbruch
     * @return array{url: string, reference: string} Adresse und die Kennung des Vorgangs beim Anbieter
     * @throws PaymentException wenn der Anbieter nicht eingerichtet ist oder nein sagt
     */
    public function createCheckout(array $invoice, string $returnUrl, string $cancelUrl): array;

    /**
     * Die Rechnernamen, auf die eine Bezahlseite dieses Anbieters liegen darf.
     *
     * Steht hier und nicht im Controller, damit ein neuer Anbieter seine
     * eigenen Namen mitbringt. Ein Controller mit einer Liste aller Anbieter
     * wäre die Stelle, die beim nächsten Anbieter vergessen wird — und die
     * Weiterleitung würde dann still auf die Startseite führen.
     *
     * @return list<string>
     */
    public function checkoutHosts(): array;

    /**
     * Eine Webhook-Meldung prüfen und auswerten.
     *
     * Die Prüfung der Signatur gehört **hierher**, nicht in den Controller:
     * sie ist bei jedem Anbieter anders, und eine ungeprüfte Meldung ist
     * nichts weiter als ein fremder, der behauptet, es sei Geld geflossen.
     *
     * @param string $body Der rohe Rumpf der Anfrage, unverändert
     * @param array<string, string> $headers
     * @return PaymentEvent|null null, wenn die Meldung echt, aber ohne Belang ist
     * @throws PaymentException wenn die Signatur nicht stimmt
     */
    public function parseWebhook(string $body, array $headers): ?PaymentEvent;
}
