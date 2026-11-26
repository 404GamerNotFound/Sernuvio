-- Zusätzliche Hosting-Angaben pro Webseite, die die Detailseite anzeigt und bearbeitet.
ALTER TABLE websites ADD COLUMN php_version TEXT NOT NULL DEFAULT '';
ALTER TABLE websites ADD COLUMN ssl_enabled INTEGER NOT NULL DEFAULT 0;
ALTER TABLE websites ADD COLUMN status TEXT NOT NULL DEFAULT 'active';

CREATE INDEX IF NOT EXISTS idx_credentials_website ON access_credentials (website_id);
CREATE INDEX IF NOT EXISTS idx_access_credential ON user_website_access (access_credential_id);
