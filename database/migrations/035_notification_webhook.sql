-- Webhook-Adresse für Benachrichtigungen. Leer heißt: kein Webhook.
ALTER TABLE notification_settings ADD COLUMN webhook_url TEXT NOT NULL DEFAULT '';
