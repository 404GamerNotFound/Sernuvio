-- Sendelimit je Postfach: NULL = Vorgabe aus den Einstellungen, 0 = keine Grenze, sonst Empfänger je Stunde.
ALTER TABLE mail_accounts ADD COLUMN send_limit INTEGER NULL;
-- 1: darf mit jeder Adresse der eigenen Domain senden, sonst nur mit der eigenen und ihren Aliassen.
ALTER TABLE mail_accounts ADD COLUMN send_any INTEGER NOT NULL DEFAULT 0;

-- Von Sernuvio angelegte FTP- und SFTP-Zugänge. 0: nur gespeicherte Verbindungsdaten eines fremden Kontos.
ALTER TABLE access_credentials ADD COLUMN managed INTEGER NOT NULL DEFAULT 0;
-- Unterordner der Webseite, leer = ganzer Ordner.
ALTER TABLE access_credentials ADD COLUMN path TEXT NOT NULL DEFAULT '';
-- SHA512-CRYPT für den FTP-Dienst; er bekommt nie das Kennwort selbst.
ALTER TABLE access_credentials ADD COLUMN secret_hash TEXT NOT NULL DEFAULT '';
