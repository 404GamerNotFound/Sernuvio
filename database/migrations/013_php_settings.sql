-- PHP-Einstellungen je Webseite.
--
-- Umgesetzt über eine .user.ini im Dokumentenverzeichnis: die liest PHP unter
-- FPM je Verzeichnis, ohne Neustart, ohne root, bei nginx wie bei Apache
-- gleichermaßen. Was dort stehen darf, ist auf eine Positivliste begrenzt —
-- Einstellungen der Stufe PHP_INI_SYSTEM (etwa disable_functions) wirken in
-- einer .user.ini ohnehin nicht und gehören später in einen eigenen FPM-Pool.
--
-- Eine Zeile je Einstellung: so lässt sich einzeln prüfen und einzeln löschen.
CREATE TABLE IF NOT EXISTS website_php_settings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,

    name TEXT NOT NULL,
    value TEXT NOT NULL,

    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_php_setting ON website_php_settings (website_id, name);
