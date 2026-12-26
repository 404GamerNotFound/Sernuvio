<?php
declare(strict_types=1);

namespace Sernuvio\Payments;

use Sernuvio\Core\App;

/**
 * Welche Zahlarten es gibt und welche davon eingerichtet sind.
 *
 * Zugangsdaten stehen in `/etc/sernuvio/payments.json`, einer Datei, die root
 * gehört — nicht in `config/app.php`, das im Projektordner liegt und damit
 * in jedem Backup und jedem FTP-Upload mitreist. Dieselbe Trennung wie bei
 * den übrigen Helfern.
 */
final class Gateways
{
    public const CONFIG_FILE = '/etc/sernuvio/payments.json';

    /** @var array<string, PaymentGateway>|null */
    private static ?array $gemerkt = null;

    /** @return array<string, PaymentGateway> */
    public static function all(): array
    {
        if (self::$gemerkt !== null) {
            return self::$gemerkt;
        }

        $einstellungen = self::settings();
        $anbieter = [...\Sernuvio\Core\Plugins::gateways(), new BankTransfer()];

        // Stripe und PayPal tauchen nur auf, wenn für sie etwas hinterlegt
        // ist. Eine Zahlart anzubieten, die beim Klick scheitert, ist
        // schlimmer, als sie wegzulassen.
        foreach (['stripe' => StripeGateway::class, 'paypal' => PaypalGateway::class] as $name => $klasse) {
            $anbieter[] = new $klasse($einstellungen[$name] ?? []);
        }

        $karte = [];
        foreach ($anbieter as $eintrag) {
            $karte[$eintrag->id()] = $eintrag;
        }

        return self::$gemerkt = $karte;
    }

    /** Nur die, die auch funktionieren. @return array<string, PaymentGateway> */
    public static function configured(): array
    {
        return array_filter(self::all(), static fn (PaymentGateway $g): bool => $g->isConfigured());
    }

    public static function get(string $id): ?PaymentGateway
    {
        return self::all()[$id] ?? null;
    }

    public static function forget(): void
    {
        self::$gemerkt = null;
    }

    /** @return array<string, array<string, mixed>> */
    private static function settings(): array
    {
        $roh = @file_get_contents(self::CONFIG_FILE);
        $daten = is_string($roh) ? json_decode($roh, true) : null;

        if (!is_array($daten)) {
            return [];
        }

        $aus = [];
        foreach ($daten as $name => $eintrag) {
            if (is_string($name) && is_array($eintrag)) {
                $aus[$name] = $eintrag;
            }
        }

        return $aus;
    }

    /** Die Adresse, an die ein Anbieter seine Meldungen schickt. */
    public static function webhookUrl(string $anbieter): string
    {
        return App::baseUrl() . '/payments/webhook/' . $anbieter;
    }
}
