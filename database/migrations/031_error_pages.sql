-- Eigene Fehlerseiten je Webseite, für die Codes 404 und 503.
--
-- Der HTML-Text steht hier und zusätzlich als Datei im Ordner der Webseite
-- (<vhost_root>/<domain>/errors/<code>.html). Den Webserver zeigt er auf diese
-- Datei, nicht auf den Text in der Datenbank.
CREATE TABLE IF NOT EXISTS website_error_pages (
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
    status_code INTEGER NOT NULL,
    html TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT (datetime('now')),
    PRIMARY KEY (website_id, status_code)
);
