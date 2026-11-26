-- Preise, Verträge, Rechnungen.
--
-- Drei Regeln, die überall in diesen Tabellen gelten:
--
--   1. Beträge sind **ganze Cent** in INTEGER. Niemals Fließkomma. 0,1 + 0,2
--      ist in Fließkomma nicht 0,3, und bei Geld fällt das irgendwann jemandem
--      auf die Füße.
--   2. Preis und Steuersatz werden beim Abschluss **kopiert**, nicht
--      verknüpft. Wer morgen das Paket teurer macht, ändert damit nicht, was
--      ein Kunde gestern unterschrieben hat — und schon gar nicht, was auf
--      einer gestellten Rechnung steht.
--   3. Steuersätze stehen in **Hundertstel Prozent**: 1900 ist 19,00 %. Damit
--      sind auch 8,10 % oder 2,50 % abbildbar, ohne Fließkomma.
--
-- Was hier NICHT steht: Kartendaten, Bankverbindungen, Zugangsdaten eines
-- Zahlungsanbieters. Die gehören nach /etc/sernuvio/payments.json, das root
-- gehört, oder gar nicht hierher — beim Anbieter liegen sie sicherer.

-- --- Preise am Paket -------------------------------------------------------

ALTER TABLE plans ADD COLUMN currency TEXT NOT NULL DEFAULT 'EUR';
ALTER TABLE plans ADD COLUMN price_monthly_cents INTEGER NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN price_yearly_cents INTEGER NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN setup_cents INTEGER NOT NULL DEFAULT 0;

-- Nettopreise sind gespeichert, der Satz steht daneben. Brutto lässt sich
-- daraus immer ausrechnen, umgekehrt nicht ohne Rundungsverlust.
ALTER TABLE plans ADD COLUMN vat_percent INTEGER NOT NULL DEFAULT 1900;

-- Ein Paket mit Preis 0 ist kostenlos, nicht „noch nicht gepflegt".
-- Unterschieden wird über dieses Feld: nur was buchbar ist, taucht beim
-- Kunden überhaupt auf.
ALTER TABLE plans ADD COLUMN purchasable INTEGER NOT NULL DEFAULT 0;

-- --- Verträge --------------------------------------------------------------

CREATE TABLE IF NOT EXISTS subscriptions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,

    -- Das Paket darf verschwinden, ohne den Vertrag mitzureißen: was
    -- vereinbart wurde, steht in den Kopien darunter.
    plan_id INTEGER,
    plan_name TEXT NOT NULL DEFAULT '',

    period TEXT NOT NULL DEFAULT 'monthly',          -- monthly | yearly
    status TEXT NOT NULL DEFAULT 'pending',          -- pending | active | past_due | canceled | ended

    currency TEXT NOT NULL DEFAULT 'EUR',
    price_cents INTEGER NOT NULL DEFAULT 0,          -- netto, je Zeitraum
    vat_percent INTEGER NOT NULL DEFAULT 0,

    started_at TEXT,
    period_start TEXT,
    period_end TEXT,

    -- Gekündigt zum Ende des laufenden Zeitraums: der Vertrag bleibt aktiv,
    -- bis period_end erreicht ist. Sofort abschalten wäre eine Leistung, die
    -- bezahlt wurde und nicht erbracht wird.
    cancel_at_period_end INTEGER NOT NULL DEFAULT 0,
    canceled_at TEXT,
    ended_at TEXT,

    provider TEXT NOT NULL DEFAULT '',               -- manual | stripe | paypal
    provider_reference TEXT NOT NULL DEFAULT '',

    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_subscriptions_user ON subscriptions (user_id);
CREATE INDEX IF NOT EXISTS idx_subscriptions_due ON subscriptions (status, period_end);

-- --- Rechnungen ------------------------------------------------------------

-- Eine gestellte Rechnung wird nicht mehr geändert und nicht gelöscht.
-- Falsch gestellt heißt stornieren und neu stellen, nicht nachbessern.
CREATE TABLE IF NOT EXISTS invoices (
    id INTEGER PRIMARY KEY AUTOINCREMENT,

    -- Erst beim Stellen vergeben. Ein Entwurf verbraucht keine Nummer,
    -- sonst entstünden Lücken im Nummernkreis.
    number TEXT UNIQUE,

    user_id INTEGER NOT NULL,
    subscription_id INTEGER,

    status TEXT NOT NULL DEFAULT 'draft',            -- draft | open | paid | void

    currency TEXT NOT NULL DEFAULT 'EUR',
    net_cents INTEGER NOT NULL DEFAULT 0,
    vat_cents INTEGER NOT NULL DEFAULT 0,
    gross_cents INTEGER NOT NULL DEFAULT 0,
    vat_percent INTEGER NOT NULL DEFAULT 0,

    -- Anschrift zum Zeitpunkt des Stellens, als Text. Ändert der Kunde
    -- später seinen Namen, bleibt die Rechnung, wie sie verschickt wurde.
    bill_to TEXT NOT NULL DEFAULT '',

    period_start TEXT,
    period_end TEXT,
    issued_at TEXT,
    due_at TEXT,
    paid_at TEXT,

    -- Storno: zeigt auf die Rechnung, die aufgehoben wird.
    voids_invoice_id INTEGER,
    void_reason TEXT NOT NULL DEFAULT '',

    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_invoices_user ON invoices (user_id, created_at);
CREATE INDEX IF NOT EXISTS idx_invoices_status ON invoices (status, due_at);

CREATE TABLE IF NOT EXISTS invoice_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    invoice_id INTEGER NOT NULL,
    position INTEGER NOT NULL DEFAULT 0,
    description TEXT NOT NULL DEFAULT '',
    quantity INTEGER NOT NULL DEFAULT 1,
    unit_net_cents INTEGER NOT NULL DEFAULT 0,
    net_cents INTEGER NOT NULL DEFAULT 0,
    vat_percent INTEGER NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS idx_invoice_items_invoice ON invoice_items (invoice_id, position);

-- Der Nummernkreis, je Jahr fortlaufend und ohne Lücken. Eine Zeile je Jahr,
-- hochgezählt in einer Transaktion — zwei gleichzeitige Rechnungen dürfen
-- niemals dieselbe Nummer bekommen.
CREATE TABLE IF NOT EXISTS invoice_numbers (
    year INTEGER PRIMARY KEY,
    last_number INTEGER NOT NULL DEFAULT 0
);

-- --- Zahlungen -------------------------------------------------------------

CREATE TABLE IF NOT EXISTS payments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    invoice_id INTEGER NOT NULL,
    provider TEXT NOT NULL DEFAULT 'manual',
    provider_reference TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'pending',          -- pending | settled | failed | refunded
    amount_cents INTEGER NOT NULL DEFAULT 0,
    currency TEXT NOT NULL DEFAULT 'EUR',
    note TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    settled_at TEXT
);

CREATE INDEX IF NOT EXISTS idx_payments_invoice ON payments (invoice_id);

-- Ereignisse der Anbieter, nur zur Wiedererkennung. Stripe und PayPal liefern
-- dieselbe Meldung mehrfach, wenn die erste Antwort ausbleibt; ohne diese
-- Tabelle würde eine Zahlung dann zweimal verbucht.
CREATE TABLE IF NOT EXISTS payment_events (
    provider TEXT NOT NULL,
    event_id TEXT NOT NULL,
    received_at TEXT NOT NULL DEFAULT (datetime('now')),
    PRIMARY KEY (provider, event_id)
);
