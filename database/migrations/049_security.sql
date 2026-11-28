-- Sicherheitseinstellungen der Oberfläche als Name und Wert: erlaubte Netze für
-- Administratoren, Pflicht zur Zwei-Faktor-Anmeldung, Sicherheitsmeldungen.
-- Fehlt ein Eintrag, gilt die Vorgabe aus Core\SecuritySettings.
CREATE TABLE IF NOT EXISTS panel_settings (
    name TEXT PRIMARY KEY,
    value TEXT NOT NULL DEFAULT '',
    updated_at TEXT
);
