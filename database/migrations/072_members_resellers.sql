-- Wiederverkäufer: ein Kunde, der eigene Kunden anlegt. Deren Verbrauch zählt gegen sein Paket.
ALTER TABLE users ADD COLUMN reseller INTEGER NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN reseller_id INTEGER NULL;
-- 1: nur als Zugang zu fremden Konten angelegt; verschwindet mit dem letzten dieser Zugänge.
ALTER TABLE users ADD COLUMN member_only INTEGER NOT NULL DEFAULT 0;
CREATE INDEX idx_users_reseller ON users (reseller_id);

-- Weitere Personen, die im Konto eines Kunden arbeiten, mit eigener Anmeldung (level: manage oder read).
CREATE TABLE account_members (
    owner_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    member_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    level VARCHAR(10) NOT NULL DEFAULT 'read',
    created_at TEXT NOT NULL,
    PRIMARY KEY (owner_id, member_id)
);
CREATE INDEX idx_account_members_member ON account_members (member_id);
