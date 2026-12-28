-- Gesperrte Konten (Core\Customers). suspended_by_account merkt, welche Webseiten mit dem Konto angehalten wurden.
ALTER TABLE users ADD COLUMN suspended_at TEXT NULL;
ALTER TABLE users ADD COLUMN suspend_reason VARCHAR(255) NOT NULL DEFAULT '';
ALTER TABLE websites ADD COLUMN suspended_by_account INTEGER NOT NULL DEFAULT 0;

-- Anmeldung ohne Kennwort über einen einmaligen Link, etwa aus dem Kundenbereich eines Shops
CREATE TABLE login_links (
    token_hash VARCHAR(64) NOT NULL PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    expires_at INTEGER NOT NULL
);
