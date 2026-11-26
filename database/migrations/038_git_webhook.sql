-- Geheimnis für den Webhook zum Veröffentlichen, verschlüsselt. Leer heißt: kein Webhook.
ALTER TABLE git_repositories ADD COLUMN webhook_secret_encrypted TEXT NOT NULL DEFAULT '';
