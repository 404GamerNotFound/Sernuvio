-- Wem eine Mail-Domain zuletzt gehörte, nachdem ihre Webseite gelöscht oder umbenannt wurde (CustomerAccess::nameProblem).
-- NULL: unbekannt oder vom Administrator angelegt.
ALTER TABLE mail_domains ADD COLUMN owner_id INTEGER NULL;
-- 1: Jemand anderes hat das Konto angelegt oder die Adresse geändert, und niemand hat bewiesen, dass sie ihm gehört.
ALTER TABLE users ADD COLUMN email_unproven INTEGER NOT NULL DEFAULT 0;
