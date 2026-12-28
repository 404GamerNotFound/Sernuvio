# Sernuvio mit WHMCS

Bestellt jemand Webhosting in WHMCS, legt das Modul Konto und Webseite an, sperrt bei offener Rechnung und löscht nach der Kündigung.

1. `resources/whmcs/sernuvio` aus dem Panel nach `modules/servers/sernuvio` in WHMCS kopieren.
2. Im Panel **Mein Konto → API-Schlüssel** einen Schlüssel mit „Lesen und ändern“ anlegen, als Administrator oder als Wiederverkäufer.
   Ein Wiederverkäufer legt damit nur eigene Kunden an, in den Grenzen seines Pakets.
3. In WHMCS unter **System Settings → Servers** einen Server vom Typ *Sernuvio* anlegen: Hostname und Port (8443), der Schlüssel in das Feld
   **Access Hash**. „Test Connection“ muss gelingen.
4. Beim Produkt unter **Module Settings** *Sernuvio* wählen und den Namen des Pakets eintragen, wie er im Panel steht.

**Zertifikat:** Es muss für den Hostnamen gültig sein. Hat das Panel ein selbst ausgestelltes, gehört in die zweite Zeile von „Access Hash“ sein
öffentlicher Schlüssel. Auf dem Server des Panels zeigt ihn:

```bash
openssl x509 -in /etc/sernuvio/panel/cert.pem -pubkey -noout | openssl pkey -pubin -outform DER | openssl dgst -sha256 -binary | openssl base64 -A | sed 's#^#sha256//#'
```

| In WHMCS | Im Panel |
|---|---|
| Create | Konto mit Paket, auf Wunsch gleich die bestellte Domain als Webseite |
| Suspend / Unsuspend | Webseiten angehalten, keine Anmeldung, auch nicht an Postfächern; Mails kommen weiter an |
| Terminate | Konto gelöscht. Mit „Delete data“ samt Webseiten, Datenbanken, Mail-Domains und DNS-Zonen, sonst nur, wenn es leer ist |
| Change Package, Change Password | dasselbe im Panel |
| Login to control panel | Anmeldung ohne Kennwort über einen Link, der einmal und eine Minute gilt |
| Usage Update | Speicherplatz und Traffic |

- Der Benutzername in WHMCS ist die E-Mail-Adresse des Kontos. Ein Konto hat genau ein Paket: Bei einer zweiten Bestellung derselben Person wird aus
  `name@example.com` deshalb `name+<Bestellnummer>@example.com`.
- Das Kennwort aus WHMCS muss die Mindestlänge des Panels haben (Vorgabe 10 Zeichen).
- **Nicht gegen ein echtes WHMCS geprüft**, nur gegen die API des Panels mit nachgebautem WHMCS.

Andere Shops können dieselben Adressen selbst aufrufen, siehe [api.md](api.md).
