-- Sicherheits-Header je Webseite (Core\SecurityHeaders): Vorlage und HSTS-Schalter.
CREATE TABLE IF NOT EXISTS website_headers (
    website_id INTEGER PRIMARY KEY REFERENCES websites(id) ON DELETE CASCADE,
    preset TEXT NOT NULL DEFAULT 'off',
    hsts INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL
);
