-- Das Web-Terminal.
--
-- Diese Tabelle ist nicht die Sitzung — die lebt in Dateien unter
-- storage/terminal/ und ist nach Minuten wieder weg. Sie ist die Spur.
--
-- Ein Hostinganbieter muss beantworten können, wer wann eine Shell auf
-- welcher Webseite offen hatte, und zwar auch dann noch, wenn die Frage erst
-- Monate später gestellt wird, weil etwas aufgefallen ist. Eine Zeile je
-- Sitzung kostet nichts und ist die einzige Stelle, an der diese Frage
-- hinterher beantwortbar bleibt.
--
-- Was hier bewusst NICHT steht: was getippt oder ausgegeben wurde. Eine
-- Mitschrift der Shell wäre eine Datei, in der früher oder später ein
-- Kennwort steht, das jemand eingetippt hat — und sie läge dann für immer in
-- der Datenbank des Panels.

CREATE TABLE IF NOT EXISTS terminal_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,

    -- Die Sitzungskennung. Dient hier nur dem Wiederfinden; ihre Rolle als
    -- Ausweis endet, sobald die Sitzung geschlossen ist.
    token TEXT NOT NULL UNIQUE,

    user_id INTEGER NOT NULL,

    -- 0 bei der Adminshell: die gehört keiner Webseite.
    website_id INTEGER NOT NULL DEFAULT 0,

    -- Die Domain als Text, nicht als Verweis. Wird die Webseite gelöscht,
    -- soll in der Spur trotzdem stehen, worauf jemand eine Shell hatte.
    domain TEXT NOT NULL DEFAULT '',

    mode TEXT NOT NULL DEFAULT 'site',               -- site | admin

    -- Unter welchem Konto die Shell lief. Bei einer Webseite das abgeleitete
    -- svs_-Konto, bei der Adminshell der Panel- oder der eingetragene Benutzer.
    account TEXT NOT NULL DEFAULT '',

    -- Leer, solange die Webseite auf diesem Server liegt.
    node TEXT NOT NULL DEFAULT '',

    ip TEXT NOT NULL DEFAULT '',

    opened_at TEXT NOT NULL DEFAULT (datetime('now')),
    closed_at TEXT,

    -- Warum Schluss war: leer (Shell beendet), closed, idle, expired.
    reason TEXT NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS idx_terminal_user ON terminal_sessions(user_id, opened_at);
CREATE INDEX IF NOT EXISTS idx_terminal_open ON terminal_sessions(closed_at);

-- Das Terminal als zuschaltbare Funktion. Anders als die übrigen gewährt
-- dieser Schalter wirklich Ausführung; siehe src/Core/Terminal.php.
