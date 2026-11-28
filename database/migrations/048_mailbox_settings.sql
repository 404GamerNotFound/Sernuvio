-- Postfach-Kontingent in MB (0 = keine Grenze) und Weiterleitung je Postfach, wahlweise mit Kopie.
ALTER TABLE mail_accounts ADD COLUMN quota_mb INTEGER NOT NULL DEFAULT 0;
ALTER TABLE mail_accounts ADD COLUMN forward_to TEXT NOT NULL DEFAULT '';
ALTER TABLE mail_accounts ADD COLUMN forward_keep INTEGER NOT NULL DEFAULT 1;
