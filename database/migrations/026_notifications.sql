-- Benachrichtigungen per E-Mail: Versandeinstellungen und Schwellwerte.
--
-- Eine einzige Zeile (id = 1). Das Kennwort des SMTP-Zugangs steht
-- verschlüsselt über Crypto::encrypt() und verlässt die Datenbank nie
-- unverschlüsselt; die Oberfläche zeigt nur, ob ein Kennwort gesetzt ist.
CREATE TABLE IF NOT EXISTS notification_settings (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    enabled INTEGER NOT NULL DEFAULT 0,
    smtp_host TEXT NOT NULL DEFAULT '',
    smtp_port INTEGER NOT NULL DEFAULT 587,
    smtp_encryption TEXT NOT NULL DEFAULT 'starttls',
    smtp_user TEXT NOT NULL DEFAULT '',
    smtp_password TEXT NOT NULL DEFAULT '',
    from_address TEXT NOT NULL DEFAULT '',
    to_address TEXT NOT NULL DEFAULT '',
    cpu_percent INTEGER NOT NULL DEFAULT 90,
    memory_percent INTEGER NOT NULL DEFAULT 90,
    disk_percent INTEGER NOT NULL DEFAULT 90,
    notify_failed_tasks INTEGER NOT NULL DEFAULT 1,
    updated_at TEXT
);

INSERT OR IGNORE INTO notification_settings (id) VALUES (1);

-- Zustand je Meldung. Eine Meldung geht nur beim Wechsel aus dem Normalzustand
-- hinaus raus (und beim Zurückkommen), nicht bei jeder Messung erneut — sonst
-- schickt eine dauerhaft volle Platte alle fünf Minuten eine Mail.
CREATE TABLE IF NOT EXISTS notification_state (
    alert_key TEXT PRIMARY KEY,
    active INTEGER NOT NULL DEFAULT 0,
    last_sent_at TEXT
);
