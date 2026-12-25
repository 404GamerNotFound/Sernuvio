-- PHP-Anwendungen mit artisan (Laravel) je Webseite (Core\PhpApp).
--   web_dir            Unterordner als Webstamm ('' oder 'public'); nur bei isolierten Webseiten
--   worker / scheduler Queue-Worker und Laravel-Planer als systemd-Dienst an/aus
--   queues             Warteschlangen für queue:work, durch Komma getrennt
--   migrate_on_deploy  artisan migrate --force beim Veröffentlichen
--   deploy_after_git   nach jeder Git-Veröffentlichung den Ablauf starten
ALTER TABLE websites ADD COLUMN web_dir TEXT NOT NULL DEFAULT '';

CREATE TABLE IF NOT EXISTS website_phpapp (
    website_id INTEGER PRIMARY KEY REFERENCES websites(id) ON DELETE CASCADE,
    worker INTEGER NOT NULL DEFAULT 0,
    scheduler INTEGER NOT NULL DEFAULT 0,
    queues TEXT NOT NULL DEFAULT '',
    memory INTEGER NOT NULL DEFAULT 256,
    migrate_on_deploy INTEGER NOT NULL DEFAULT 1,
    deploy_after_git INTEGER NOT NULL DEFAULT 1,
    updated_at TEXT NOT NULL
);

-- Neue zuschaltbare Funktion »phpapp«: wie Node.js eine Ausführung, die
-- dauerhaft läuft. Pakete, die Node.js haben, bekommen sie auch.
INSERT OR IGNORE INTO plan_features (plan_id, feature) SELECT plan_id, 'phpapp' FROM plan_features WHERE feature = 'nodejs';
