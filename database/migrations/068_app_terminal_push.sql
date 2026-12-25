-- Terminal in der App: je angemeldetem Gerät von Hand im Browser freigegeben (mit Passwort).
-- Ein gestohlener App-Schlüssel allein öffnet damit keine Shell.
ALTER TABLE api_tokens ADD COLUMN terminal INTEGER NOT NULL DEFAULT 0;

-- Push-Mitteilungen der App. Hängt am App-Schlüssel und verschwindet mit ihm.
-- secret_encrypted: Schlüssel, mit dem die Mitteilung für genau dieses Gerät verschlüsselt wird.
-- known: Kennungen der schon gemeldeten Hinweise (JSON), wie notification_state für E-Mails.
CREATE TABLE push_devices (
    token_id INTEGER PRIMARY KEY,
    device_token VARCHAR(200) NOT NULL,
    secret_encrypted TEXT NOT NULL,
    sandbox INTEGER NOT NULL DEFAULT 0,
    label VARCHAR(64) NOT NULL DEFAULT '',
    language VARCHAR(5) NOT NULL DEFAULT 'de',
    known TEXT NOT NULL,
    created_at VARCHAR(19) NOT NULL,
    FOREIGN KEY (token_id) REFERENCES api_tokens(id) ON DELETE CASCADE
);
