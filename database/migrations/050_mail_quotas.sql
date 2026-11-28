-- Mail-Kontingente je Paket und je Benutzer (Core\MailQuota).
-- Im Paket heißt 0 keine Grenze; bestehende Pakete bleiben damit, wie sie waren.
-- Am Benutzer heißt NULL: Wert aus dem Paket übernehmen, wie bei den Spieleservern.
ALTER TABLE plans ADD COLUMN max_mail_domains INTEGER NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN max_mailboxes INTEGER NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN max_mail_aliases INTEGER NOT NULL DEFAULT 0;
-- Summe der Postfachgrößen des Kontos
ALTER TABLE plans ADD COLUMN max_mail_storage_mb INTEGER NOT NULL DEFAULT 0;
-- Größe je Postfach: Vorgabe für neue und Obergrenze für jedes einzelne
ALTER TABLE plans ADD COLUMN mailbox_quota_mb INTEGER NOT NULL DEFAULT 0;

ALTER TABLE users ADD COLUMN max_mail_domains INTEGER;
ALTER TABLE users ADD COLUMN max_mailboxes INTEGER;
ALTER TABLE users ADD COLUMN max_mail_aliases INTEGER;
ALTER TABLE users ADD COLUMN max_mail_storage_mb INTEGER;
ALTER TABLE users ADD COLUMN mailbox_quota_mb INTEGER;
