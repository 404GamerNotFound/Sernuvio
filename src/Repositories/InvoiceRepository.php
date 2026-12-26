<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use DateTimeImmutable;
use RuntimeException;
use Sernuvio\Core\Repository;

/**
 * Rechnungen, Posten und Zahlungen.
 *
 * Zwei Dinge, die hier anders sind als im Rest der Anwendung:
 *
 *   - **Eine gestellte Rechnung wird nicht geändert und nicht gelöscht.**
 *     Falsch gestellt heißt stornieren und neu stellen. `update()` gibt es
 *     deshalb nicht; es gibt `markPaid()` und `void()`, und beide ändern nur
 *     den Zustand, nie die Beträge.
 *   - **Die Nummer wird erst beim Stellen vergeben**, in einer Transaktion.
 *     Ein Entwurf verbraucht keine Nummer — sonst entstünden Lücken im
 *     Nummernkreis, und genau die will ein Prüfer nicht sehen.
 *
 * @see database/migrations/024_billing.sql
 */
final class InvoiceRepository extends Repository
{
    public const STATUSES = ['draft', 'open', 'paid', 'void'];

    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM invoices WHERE id = ?', [$id]);
    }

    public function findByNumber(string $nummer): ?array
    {
        return $this->fetchOne('SELECT * FROM invoices WHERE number = ?', [$nummer]);
    }

    /** @return list<array<string, mixed>> */
    public function forUser(int $userId, int $limit = 50): array
    {
        return $this->fetchAll(
            'SELECT * FROM invoices WHERE user_id = ? ORDER BY id DESC LIMIT ?',
            [$userId, max(1, $limit)]
        );
    }

    /** @return list<array<string, mixed>> */
    public function items(int $invoiceId): array
    {
        return $this->fetchAll(
            'SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY position, id',
            [$invoiceId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function payments(int $invoiceId): array
    {
        return $this->fetchAll(
            'SELECT * FROM payments WHERE invoice_id = ? ORDER BY id',
            [$invoiceId]
        );
    }

    /**
     * Einen Entwurf anlegen. Noch ohne Nummer — die kommt beim Stellen.
     *
     * @param array<string, mixed> $kopf
     * @param list<array<string, mixed>> $posten
     */
    public function createDraft(array $kopf, array $posten): int
    {
        return $this->transaction(function () use ($kopf, $posten): int {
            $spalten = ['user_id', 'subscription_id', 'currency', 'net_cents', 'vat_cents',
                'gross_cents', 'vat_percent', 'bill_to', 'period_start', 'period_end',
                'due_at', 'voids_invoice_id', 'void_reason'];

            $id = $this->insert(
                'INSERT INTO invoices (status, ' . implode(', ', $spalten) . ')
                 VALUES (\'draft\', ' . implode(', ', array_fill(0, count($spalten), '?')) . ')',
                // currency, bill_to und void_reason sind NOT NULL; die
                // Datums- und Verweisfelder dürfen leer bleiben.
                array_map(
                    static fn (string $feld): mixed => $kopf[$feld] ?? match ($feld) {
                        'currency' => 'EUR',
                        'bill_to', 'void_reason' => '',
                        'net_cents', 'vat_cents', 'gross_cents', 'vat_percent' => 0,
                        default => null,
                    },
                    $spalten
                )
            );

            foreach (array_values($posten) as $nummer => $posten_zeile) {
                $this->execute(
                    'INSERT INTO invoice_items
                        (invoice_id, position, description, quantity, unit_net_cents, net_cents, vat_percent)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [
                        $id,
                        $nummer + 1,
                        (string) ($posten_zeile['description'] ?? ''),
                        max(1, (int) ($posten_zeile['quantity'] ?? 1)),
                        (int) ($posten_zeile['unit_net_cents'] ?? 0),
                        (int) ($posten_zeile['net_cents'] ?? 0),
                        (int) ($posten_zeile['vat_percent'] ?? 0),
                    ]
                );
            }

            return $id;
        });
    }

    /**
     * Den Entwurf stellen: Nummer vergeben, Datum setzen, Zustand auf offen.
     *
     * Die Nummer wird in derselben Transaktion hochgezählt und vergeben.
     * Zwei gleichzeitige Rechnungen bekommen damit niemals dieselbe — und
     * weil nichts dazwischen abbrechen kann, auch keine Lücke.
     */
    public function issue(int $id, DateTimeImmutable $zeitpunkt, string $format): string
    {
        return $this->transaction(function () use ($id, $zeitpunkt, $format): string {
            $rechnung = $this->fetchOne('SELECT status, number FROM invoices WHERE id = ?', [$id]);
            if ($rechnung === null) {
                throw new RuntimeException(t('billing.invoice_missing'));
            }
            if (($rechnung['number'] ?? null) !== null) {
                // Schon gestellt. Zweimal stellen würde eine Nummer
                // verbrauchen und die Rechnung doppelt in die Bücher bringen.
                return (string) $rechnung['number'];
            }

            $jahr = (int) $zeitpunkt->format('Y');
            $this->execute(
                'INSERT INTO invoice_numbers (year, last_number) VALUES (?, 0)
                 ON CONFLICT (year) DO NOTHING',
                [$jahr]
            );
            $this->execute(
                'UPDATE invoice_numbers SET last_number = last_number + 1 WHERE year = ?',
                [$jahr]
            );
            $zeile = $this->fetchOne('SELECT last_number FROM invoice_numbers WHERE year = ?', [$jahr]);
            $laufend = (int) ($zeile['last_number'] ?? 0);

            $nummer = strtr($format, [
                '{year}' => (string) $jahr,
                '{number}' => str_pad((string) $laufend, 4, '0', STR_PAD_LEFT),
            ]);

            $this->execute(
                "UPDATE invoices SET number = ?, status = 'open', issued_at = ? WHERE id = ?",
                [$nummer, $zeitpunkt->format('Y-m-d H:i:s'), $id]
            );

            return $nummer;
        });
    }

    public function markPaid(int $id, DateTimeImmutable $zeitpunkt): bool
    {
        return $this->execute(
            "UPDATE invoices SET status = 'paid', paid_at = ? WHERE id = ? AND status = 'open'",
            [$zeitpunkt->format('Y-m-d H:i:s'), $id]
        ) > 0;
    }

    /**
     * Stornieren. Die Rechnung bleibt stehen, sie gilt nur nicht mehr.
     * Gelöscht wird nichts: eine Nummer, die vergeben war, verschwindet
     * nicht wieder aus den Büchern.
     */
    public function void(int $id, string $grund): bool
    {
        return $this->execute(
            "UPDATE invoices SET status = 'void', void_reason = ? WHERE id = ? AND status IN ('draft', 'open')",
            [mb_substr($grund, 0, 200), $id]
        ) > 0;
    }

    /** @param array<string, mixed> $werte */
    public function addPayment(array $werte): int
    {
        return $this->insert(
            'INSERT INTO payments (invoice_id, provider, provider_reference, status,
                amount_cents, currency, note, settled_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                (int) $werte['invoice_id'],
                (string) ($werte['provider'] ?? 'manual'),
                (string) ($werte['provider_reference'] ?? ''),
                (string) ($werte['status'] ?? 'pending'),
                (int) ($werte['amount_cents'] ?? 0),
                (string) ($werte['currency'] ?? 'EUR'),
                mb_substr((string) ($werte['note'] ?? ''), 0, 200),
                $werte['settled_at'] ?? null,
            ]
        );
    }

    /**
     * Hat dieser Anbieter dieses Ereignis schon geliefert?
     *
     * Stripe und PayPal schicken dieselbe Meldung erneut, wenn die erste
     * Antwort ausbleibt. Ohne diese Frage würde eine Zahlung zweimal
     * verbucht — und der Kunde bekäme eine Gutschrift, die ihm nicht zusteht.
     */
    public function rememberEvent(string $anbieter, string $ereignis): bool
    {
        return $this->execute(
            'INSERT INTO payment_events (provider, event_id) VALUES (?, ?)
             ON CONFLICT (provider, event_id) DO NOTHING',
            [$anbieter, $ereignis]
        ) > 0;
    }

    /** Alte Ereigniskennungen entfernen: Nach Tagen wiederholt kein Anbieter mehr eine Meldung. */
    public function pruneEvents(): void
    {
        $this->execute("DELETE FROM payment_events WHERE received_at < datetime('now', '-365 days')");
    }

    /**
     * Mehrere Schritte der Abrechnung als Einheit, auch über andere Repositories hinweg.
     *
     * @template T
     * @param callable(): T $arbeit
     * @return T
     */
    public function atomic(callable $arbeit): mixed
    {
        return $this->transaction($arbeit);
    }

    /** @return list<array<string, mixed>> */
    public function open(int $limit = 100): array
    {
        return $this->fetchAll(
            "SELECT * FROM invoices WHERE status = 'open' ORDER BY due_at LIMIT ?",
            [max(1, $limit)]
        );
    }
}
