-- Schlüssel, die eine App bei der Anmeldung erhält (POST /api/v1/auth/login).
-- kind: 'manual' (auf der Kontoseite angelegt) oder 'app' (Anmeldung einer App).
-- device: Kennung des Geräts, damit eine erneute Anmeldung den alten Schlüssel ersetzt.
-- session_version: Stand des Kontos bei der Anmeldung. Ändert sich das Passwort,
-- sind App-Schlüssel hinfällig wie Browser-Sitzungen. Bestehende Schlüssel bleiben
-- 'manual' und unberührt.
ALTER TABLE api_tokens ADD COLUMN kind TEXT NOT NULL DEFAULT 'manual';
ALTER TABLE api_tokens ADD COLUMN device TEXT NOT NULL DEFAULT '';
ALTER TABLE api_tokens ADD COLUMN session_version INTEGER;
