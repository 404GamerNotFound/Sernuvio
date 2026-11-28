-- Mail auf dem eigenen Server (Postfix und Dovecot). Passwörter nur als SHA512-CRYPT,
-- der DKIM-Schlüssel verschlüsselt (Crypto). Webmail ist nicht Teil davon.
CREATE TABLE mail_domains (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain TEXT NOT NULL UNIQUE,
    dkim_selector TEXT NOT NULL DEFAULT 'sernuvio',
    dkim_public TEXT NOT NULL DEFAULT '',
    dkim_private TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE mail_accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id INTEGER NOT NULL,
    local_part TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (domain_id, local_part)
);
CREATE TABLE mail_aliases (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain_id INTEGER NOT NULL,
    local_part TEXT NOT NULL,
    destination TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (domain_id, local_part)
);
