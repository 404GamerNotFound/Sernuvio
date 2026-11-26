-- Ereignisprotokoll: wer hat wann welchen Vorgang ausgelöst. Nur Administratoren sehen es.
-- Geschrieben wird von Core\AuditLog. Die Konto-Kennung hat keinen Fremdschlüssel, damit der
-- Verlauf bleibt, auch wenn ein Benutzer gelöscht wird.
CREATE TABLE IF NOT EXISTS audit_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    action TEXT NOT NULL,
    target TEXT NOT NULL DEFAULT '',
    detail TEXT NOT NULL DEFAULT '',
    user_id INTEGER,
    user_email TEXT NOT NULL DEFAULT '',
    ip TEXT NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_log (created_at);
