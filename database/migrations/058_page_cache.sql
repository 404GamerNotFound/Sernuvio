-- Seiten-Cache von nginx je Webseite (Core\PageCache).
--   enabled  an/aus
--   minutes  wie lange eine Seite gilt (1–1440)
--   gen      Generation im Cache-Schlüssel; Erhöhen = Cache leeren
CREATE TABLE IF NOT EXISTS website_cache (
    website_id INTEGER PRIMARY KEY REFERENCES websites(id) ON DELETE CASCADE,
    enabled INTEGER NOT NULL DEFAULT 0,
    minutes INTEGER NOT NULL DEFAULT 10,
    gen INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL
);

-- Neue zuschaltbare Funktion »cache« (Seiten-Cache der eigenen Webseiten).
INSERT OR IGNORE INTO plan_features (plan_id, feature) SELECT id, 'cache' FROM plans;
