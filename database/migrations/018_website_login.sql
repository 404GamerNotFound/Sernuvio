-- Anmeldedienst je Webseite: eine Webseite lässt ihre Besucher mit dem
-- Sernuvio-Konto anmelden, statt eine eigene Benutzerverwaltung zu führen.
--
-- Gesprochen wird OpenID Connect (Authorization Code mit PKCE). Nicht, weil
-- es das einfachste wäre, sondern weil es das einzige ist, für das WordPress,
-- Nextcloud, Gitea, Grafana und Matomo fertige Anschlüsse mitbringen. Ein
-- eigenes Verfahren hieße: in jede Webseite eigenes PHP einbauen.
--
-- Jede Webseite ist genau ein Anwender ("Client"). Mehrere Anmeldedienste für
-- eine Webseite gibt es nicht: die Webseite ist der Anwender.
CREATE TABLE IF NOT EXISTS website_login_clients (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    website_id INTEGER NOT NULL UNIQUE REFERENCES websites(id) ON DELETE CASCADE,

    -- Die Kennung, die in der Webseite hinterlegt wird. Zufällig, nicht die
    -- Domain: eine umgezogene Webseite behält damit ihren Zugang.
    client_id TEXT NOT NULL UNIQUE,

    -- Das Geheimnis steht nur als Hash hier. Sernuvio zeigt es ein einziges
    -- Mal nach dem Anlegen an; danach kann es niemand mehr auslesen, auch
    -- nicht mit Lesezugriff auf die Datenbank. Wer es verliert, lässt ein
    -- neues ausstellen.
    secret_hash TEXT NOT NULL,

    -- Erlaubte Rücksprungadressen, eine je Zeile. Verglichen wird auf
    -- Zeichengleichheit: kein Präfix, kein Platzhalter. Eine Adresse, die
    -- "fast passt", ist der Weg, auf dem ein Code bei jemand anderem landet.
    redirect_uris TEXT NOT NULL DEFAULT '',

    -- Wer sich anmelden darf:
    --   all    - jedes Konto des Panels
    --   admins - nur Konten mit einer Administratorrolle
    --   list   - nur die in website_login_members eingetragenen Konten
    access TEXT NOT NULL DEFAULT 'admins' CHECK (access IN ('all', 'admins', 'list')),

    enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

-- Die namentliche Freigabe für access = 'list'.
CREATE TABLE IF NOT EXISTS website_login_members (
    client_id INTEGER NOT NULL REFERENCES website_login_clients(id) ON DELETE CASCADE,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    PRIMARY KEY (client_id, user_id)
);

-- Der Code aus dem Rücksprung. Er lebt eine Minute, gilt einmal und ist an
-- Webseite, Rücksprungadresse und PKCE-Prüfwert gebunden.
--
-- Gespeichert wird nur der Hash. Der Code steht in der Adresszeile des
-- Browsers und damit in jedem Zugriffsprotokoll, durch das der Rücksprung
-- läuft; aus der Datenbank soll er nicht ein zweites Mal zu holen sein.
CREATE TABLE IF NOT EXISTS website_login_codes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code_hash TEXT NOT NULL UNIQUE,
    client_id INTEGER NOT NULL REFERENCES website_login_clients(id) ON DELETE CASCADE,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,

    redirect_uri TEXT NOT NULL,
    challenge TEXT NOT NULL,
    nonce TEXT NOT NULL DEFAULT '',
    scope TEXT NOT NULL DEFAULT 'openid',

    -- Stand der Sitzungszählung des Kontos beim Anmelden. Wechselt das
    -- Passwort, zählt sie weiter und der Code ist hinfällig.
    user_version INTEGER NOT NULL DEFAULT 0,

    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

-- Das Zugriffsmerkmal, mit dem die Webseite die Angaben zum Konto abruft.
--
-- Bewusst in der Datenbank und nicht als in sich prüfbares Merkmal: so lässt
-- sich eine Anmeldung zurücknehmen. Ein gelöschtes Konto, ein geändertes
-- Passwort, ein abgeschalteter Anmeldedienst — jedes davon soll sofort
-- wirken, nicht erst nach Ablauf der Gültigkeit.
CREATE TABLE IF NOT EXISTS website_login_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    token_hash TEXT NOT NULL UNIQUE,
    client_id INTEGER NOT NULL REFERENCES website_login_clients(id) ON DELETE CASCADE,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,

    scope TEXT NOT NULL DEFAULT 'openid',
    user_version INTEGER NOT NULL DEFAULT 0,

    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

-- Die einmalige Zustimmung eines Kontos für eine Webseite. Ohne sie müsste
-- jede Anmeldung bestätigt werden; das wäre bei einem täglich genutzten
-- Zugang keine Sicherheit, sondern ein Klick, den man wegklickt.
CREATE TABLE IF NOT EXISTS website_login_consent (
    client_id INTEGER NOT NULL REFERENCES website_login_clients(id) ON DELETE CASCADE,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    scope TEXT NOT NULL DEFAULT 'openid',
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    PRIMARY KEY (client_id, user_id)
);

CREATE INDEX IF NOT EXISTS idx_login_codes_expiry ON website_login_codes (expires_at);
CREATE INDEX IF NOT EXISTS idx_login_tokens_expiry ON website_login_tokens (expires_at);
CREATE INDEX IF NOT EXISTS idx_login_tokens_user ON website_login_tokens (user_id);
