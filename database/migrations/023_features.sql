-- Zuschaltbare Funktionen.
--
-- Ein Paket bringt eine Grundausstattung mit; je Konto lässt sich davon
-- abweichen. Das ist der Unterschied zu den Grenzen aus 019: eine Grenze
-- sagt „wie viel", eine Funktion sagt „ob überhaupt".
--
-- Freigeschaltet heißt ansehen, nicht bedienen. Alle schreibenden Routen
-- bleiben Administratoren vorbehalten; die Freischaltung macht dem Besitzer
-- nur den Reiter sichtbar. Darum steht hier auch keine Rechteprüfung — die
-- sitzt weiterhin im Router.
CREATE TABLE IF NOT EXISTS plan_features (
    plan_id INTEGER NOT NULL,
    feature TEXT NOT NULL,
    PRIMARY KEY (plan_id, feature)
);

-- Übersteuerung je Konto. enabled = 1 schaltet frei, 0 nimmt weg — auch
-- dann, wenn das Paket die Funktion mitbringt. Ohne Zeile gilt das Paket.
--
-- Zwei Werte statt „Zeile vorhanden = an": sonst ließe sich einem einzelnen
-- Kunden nichts wegnehmen, ohne ihm ein eigenes Paket zu bauen.
CREATE TABLE IF NOT EXISTS user_features (
    user_id INTEGER NOT NULL,
    feature TEXT NOT NULL,
    enabled INTEGER NOT NULL DEFAULT 1,
    PRIMARY KEY (user_id, feature)
);

CREATE INDEX IF NOT EXISTS idx_plan_features_plan ON plan_features (plan_id);
CREATE INDEX IF NOT EXISTS idx_user_features_user ON user_features (user_id);
