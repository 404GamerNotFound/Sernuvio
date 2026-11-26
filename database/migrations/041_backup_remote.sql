-- Entfernte Kopie der Sicherungen per FTPS. Leere Adresse heißt: aus.
-- Das Passwort liegt verschlüsselt (Crypto) in backup_remote_secret.
ALTER TABLE websites ADD COLUMN backup_remote_url TEXT NOT NULL DEFAULT '';
ALTER TABLE websites ADD COLUMN backup_remote_user TEXT NOT NULL DEFAULT '';
ALTER TABLE websites ADD COLUMN backup_remote_secret TEXT NOT NULL DEFAULT '';
