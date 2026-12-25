-- robots.txt je Webseite (Core\RobotsTxt). mode 'site' = die Webseite liefert ihre eigene
-- (Datei im Dokumentenverzeichnis oder vom CMS erzeugt), 'managed' = der Webserver liefert
-- den gespeicherten Inhalt aus einem Ordner neben dem Dokumentenverzeichnis aus.
-- noindex = Kopfzeile X-Robots-Tag: noindex, nofollow für alle Antworten (Staging).
CREATE TABLE IF NOT EXISTS website_robots (
    website_id INTEGER PRIMARY KEY REFERENCES websites(id) ON DELETE CASCADE,
    mode TEXT NOT NULL DEFAULT 'site',
    content TEXT NOT NULL DEFAULT '',
    noindex INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL
);

-- Neue zuschaltbare Funktion »robots« (robots.txt und IP-/Bot-Sperre der eigenen Webseiten).
-- Bestehende Pakete bekommen sie gleich mit; abschalten lässt sie sich am Paket oder Konto.
INSERT OR IGNORE INTO plan_features (plan_id, feature) SELECT id, 'robots' FROM plans;
