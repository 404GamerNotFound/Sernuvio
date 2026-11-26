-- Pakete: benannte Kontingente, die einem Benutzerkonto zugewiesen werden.
--
-- Die sechs Quoten aus 011 hängen an der *Webseite*. Ein Paket hängt am
-- *Konto* und beantwortet die Frage davor: wie viel darf diesem Kunden
-- insgesamt zugewiesen werden, und womit startet eine neue Webseite?
--
-- Paket und Rolle sind getrennt. Die Rolle regelt, was jemand darf
-- (Administrator oder Benutzer), das Paket nur, wie viel. Administratoren
-- bekommen kein Paket; für sie gilt keine Grenze.
--
-- 0 heißt überall: keine Grenze.
CREATE TABLE IF NOT EXISTS plans (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    description TEXT NOT NULL DEFAULT '',

    -- Reihenfolge in der Oberfläche. Gleiche Werte sortieren nach Name.
    sort_order INTEGER NOT NULL DEFAULT 0,

    -- Gesamtzahlen je Konto, über alle Webseiten des Benutzers hinweg.
    max_websites INTEGER NOT NULL DEFAULT 0,
    max_databases INTEGER NOT NULL DEFAULT 0,
    max_credentials INTEGER NOT NULL DEFAULT 0,
    max_tasks INTEGER NOT NULL DEFAULT 0,
    max_disk_mb INTEGER NOT NULL DEFAULT 0,
    max_traffic_mb INTEGER NOT NULL DEFAULT 0,

    -- Vorgaben, die eine neu angelegte Webseite dieses Benutzers erbt.
    -- Sie landen als Kopie in den quota_*-Spalten der Webseite und lassen
    -- sich dort einzeln nachjustieren: ein Paket ist eine Vorlage, keine
    -- Fernsteuerung. Sonst änderte eine Korrektur am Paket rückwirkend die
    -- Grenzen laufender Webseiten.
    site_disk_mb INTEGER NOT NULL DEFAULT 0,
    site_db_mb INTEGER NOT NULL DEFAULT 0,
    site_traffic_mb INTEGER NOT NULL DEFAULT 0,
    site_databases INTEGER NOT NULL DEFAULT 0,
    site_credentials INTEGER NOT NULL DEFAULT 0,
    site_tasks INTEGER NOT NULL DEFAULT 0,

    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

-- Kein ON DELETE CASCADE: wird ein Paket gelöscht, soll das Konto bleiben.
-- Der Löschweg in der Oberfläche fragt vorher, wohin die Konten sollen.
ALTER TABLE users ADD COLUMN plan_id INTEGER DEFAULT NULL REFERENCES plans(id) ON DELETE SET NULL;

-- Besitzer einer Webseite. Bisher gehörte eine Webseite niemandem; der
-- Zugriff lief ausschließlich über zugewiesene Zugänge. Bestandswebseiten
-- bleiben ohne Besitzer und damit wie bisher reine Administratorensache.
ALTER TABLE websites ADD COLUMN owner_id INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL;

CREATE INDEX IF NOT EXISTS idx_websites_owner ON websites (owner_id);
CREATE INDEX IF NOT EXISTS idx_users_plan ON users (plan_id);

-- Drei Pakete als Startpunkt. Frei umbenennbar, änderbar und löschbar —
-- wer eigene Namen und Stufen will, legt sie in der Oberfläche an.
INSERT INTO plans (name, description, sort_order,
    max_websites, max_databases, max_credentials, max_tasks, max_disk_mb, max_traffic_mb,
    site_disk_mb, site_db_mb, site_traffic_mb, site_databases, site_credentials, site_tasks)
VALUES
    ('Premium 1', 'Einstieg: eine Webseite', 1,
        1,  2,  2,  5,   5120,   51200,
        5120,  1024,  51200,  2,  2,  5),
    ('Premium 2', 'Mehrere Webseiten, mehr Platz', 2,
        5, 10, 10, 25,  25600,  256000,
        5120,  2048,  51200,  5,  5, 10),
    ('Premium 3', 'Ohne enge Grenzen', 3,
        25, 50, 50, 100, 102400, 1024000,
        10240, 4096, 102400, 10, 10, 25);
