-- WordPress-Verwaltung je Webseite (Core\WordPress).
--   harden       Webserver-Regeln: wp-config.php, readme/license, PHP in uploads und
--                wp-includes direkt aufgerufen werden gesperrt
--   xmlrpc       xmlrpc.php sperren (Jetpack und manche Apps brauchen es)
--   auto_update  'off' | 'minor' (nur Sicherheits- und Wartungsversionen) | 'all'
--   smart        vor jeder Aktualisierung Stand und Probe, bei Bruch zurückrollen
--   cron_task_id geplante Aufgabe, die wp-cron.php statt der Besucher aufruft
--   last_auto    Zeitpunkt des letzten automatischen Laufs
CREATE TABLE IF NOT EXISTS wordpress_sites (
    website_id INTEGER PRIMARY KEY REFERENCES websites(id) ON DELETE CASCADE,
    harden INTEGER NOT NULL DEFAULT 0,
    xmlrpc INTEGER NOT NULL DEFAULT 0,
    auto_update TEXT NOT NULL DEFAULT 'off',
    smart INTEGER NOT NULL DEFAULT 1,
    cron_task_id INTEGER,
    last_auto TEXT,
    updated_at TEXT NOT NULL
);

-- Neue zuschaltbare Funktionen: »wordpress« (WordPress-Verwaltung der eigenen
-- Webseiten) und »malware« (Schadcode-Suche). Bestehende Pakete bekommen beide.
INSERT OR IGNORE INTO plan_features (plan_id, feature) SELECT id, 'wordpress' FROM plans;
INSERT OR IGNORE INTO plan_features (plan_id, feature) SELECT id, 'malware' FROM plans;
