-- Teilweise wiederherstellen (BackupManager::restore mit Pfaden): ausgewählte
-- Dateien/Ordner und Datenbanken eines Vorgangs, als JSON-Liste. Leer = alles.
ALTER TABLE backup_jobs ADD COLUMN paths TEXT NOT NULL DEFAULT '';
ALTER TABLE backup_jobs ADD COLUMN only_databases TEXT NOT NULL DEFAULT '';
