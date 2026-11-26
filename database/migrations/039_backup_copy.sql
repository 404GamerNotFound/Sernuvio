-- Zweite Kopie jeder Sicherung: Zielordner je Webseite. Leer heißt: keine Kopie.
ALTER TABLE websites ADD COLUMN backup_copy_dir TEXT NOT NULL DEFAULT '';
