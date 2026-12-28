-- Prozessor und Arbeitsspeicher je Webseite (Core\SiteLimits). NULL = aus dem Paket, 0 = keine eigene Grenze.
ALTER TABLE websites ADD COLUMN quota_cpu_percent INTEGER NULL;
ALTER TABLE websites ADD COLUMN quota_memory_mb INTEGER NULL;
-- Was zuletzt auf dem Server gesetzt wurde, damit nur Änderungen den root-Helfer brauchen
ALTER TABLE websites ADD COLUMN limits_applied VARCHAR(80) NOT NULL DEFAULT '';
ALTER TABLE websites ADD COLUMN limits_retry_at INTEGER NOT NULL DEFAULT 0;
ALTER TABLE websites ADD COLUMN limits_fixed INTEGER NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN site_cpu_percent INTEGER NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN site_memory_mb INTEGER NOT NULL DEFAULT 0;
