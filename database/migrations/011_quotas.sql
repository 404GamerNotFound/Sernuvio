-- Quoten je Webseite.
--
-- Durchgesetzt wird in der Anwendung, nicht vom Dateisystem: echte Quoten des
-- Kernels brauchen einen eigenen Systembenutzer je Webseite, den es (noch)
-- nicht gibt. Sernuvio misst also selbst und sagt nein, wo es nein sagen kann:
-- beim Hochladen, beim Anlegen einer Datenbank, eines Zugangs, einer Aufgabe.
-- Wer per FTP oder SSH an der Oberfläche vorbeiarbeitet, kann die Grenze
-- überschreiten — das sieht man dann in der Anzeige.
--
-- 0 heißt überall: keine Grenze.
ALTER TABLE websites ADD COLUMN quota_disk_mb INTEGER NOT NULL DEFAULT 0;
ALTER TABLE websites ADD COLUMN quota_db_mb INTEGER NOT NULL DEFAULT 0;
ALTER TABLE websites ADD COLUMN quota_traffic_mb INTEGER NOT NULL DEFAULT 0;
ALTER TABLE websites ADD COLUMN quota_databases INTEGER NOT NULL DEFAULT 0;
ALTER TABLE websites ADD COLUMN quota_credentials INTEGER NOT NULL DEFAULT 0;
ALTER TABLE websites ADD COLUMN quota_tasks INTEGER NOT NULL DEFAULT 0;

-- Gemessene Belegung. Das Durchzählen eines Dokumentenverzeichnisses kostet
-- Zeit, deshalb steht das Ergebnis hier und wird vom Planer aufgefrischt —
-- eine Seite, die das bei jedem Aufruf neu zählt, wird mit der Zeit zäh.
CREATE TABLE IF NOT EXISTS website_usage (
    website_id INTEGER PRIMARY KEY REFERENCES websites(id) ON DELETE CASCADE,

    -- Dokumentenverzeichnis
    disk_bytes INTEGER NOT NULL DEFAULT 0,
    disk_files INTEGER NOT NULL DEFAULT 0,

    -- Summe der Datenbanken dieser Webseite
    db_bytes INTEGER NOT NULL DEFAULT 0,

    -- Sicherungen. Zählt nicht gegen die Quote der Webseite, sie liegen
    -- außerhalb — gezeigt wird es trotzdem, der Platz ist ja belegt.
    backup_bytes INTEGER NOT NULL DEFAULT 0,

    measured_at TEXT,
    duration_ms INTEGER
);
