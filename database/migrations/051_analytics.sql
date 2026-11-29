-- Statistik über Matomo (Core\Analytics, Core\AnalyticsImport).
-- Kennung der Matomo-Seite je Webseite und ein Prüfwert ihrer Adressen (nur auf dem Hauptserver gefüllt).
ALTER TABLE websites ADD COLUMN analytics_site_id INTEGER DEFAULT NULL;
ALTER TABLE websites ADD COLUMN analytics_urls TEXT NOT NULL DEFAULT '';

-- Wie weit jedes Zugriffsprotokoll dieses Servers schon an Matomo gegangen ist.
-- Jeder Server hat seine eigene Datenbank und damit seinen eigenen Stand.
CREATE TABLE IF NOT EXISTS analytics_offsets (
    path TEXT PRIMARY KEY,
    inode INTEGER NOT NULL,
    position INTEGER NOT NULL,
    updated_at TEXT
);
