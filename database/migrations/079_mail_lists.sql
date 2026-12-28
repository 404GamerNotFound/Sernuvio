-- Mailinglisten: eine Adresse, deren Mails an alle Mitglieder gehen (Core\MailLists). members und posters: eine Adresse je Zeile.
CREATE TABLE mail_lists (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id INTEGER NOT NULL REFERENCES mail_domains(id) ON DELETE CASCADE,
    local_part VARCHAR(64) NOT NULL,
    title VARCHAR(80) NOT NULL DEFAULT '',
    contact VARCHAR(254) NOT NULL,
    post VARCHAR(10) NOT NULL DEFAULT 'members',
    reply VARCHAR(10) NOT NULL DEFAULT 'sender',
    members TEXT NOT NULL DEFAULT '',
    posters TEXT NOT NULL DEFAULT '',
    base_url VARCHAR(255) NOT NULL DEFAULT '',
    UNIQUE (domain_id, local_part)
);
