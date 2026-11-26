/**
 * Das Web-Terminal.
 *
 * Verständigung über kurze Abrufe, nicht über eine stehende Verbindung. Das
 * sieht altmodisch aus und ist hier trotzdem richtig:
 *
 *   - PHP-FPM hat eine feste Zahl an Arbeitern. Eine stehende Verbindung je
 *     offenem Terminal belegt einen davon, und bei zehn Arbeitern genügen
 *     zehn Terminals, um das ganze Panel stillzulegen.
 *   - Für Webseiten auf einem Nebenserver muss dieselbe Verständigung über
 *     WireGuard weitergereicht werden. Frage und Antwort lassen sich
 *     weiterreichen, ein offener Strom nicht.
 *
 * Damit Tippen trotzdem flüssig wirkt, richtet sich der Abstand nach dem
 * Betrieb: solange etwas passiert, wird schnell nachgefragt, danach immer
 * langsamer. Ein untätiges Terminal fragt einmal pro Sekunde.
 */
(function () {
    'use strict';

    var wurzel = document.querySelector('[data-sv-terminal]');

    if (!wurzel || typeof window.Terminal !== 'function') {
        return;
    }

    var SCHNELL = 60;
    var LANGSAM = 1000;

    var flaeche = wurzel.querySelector('[data-sv-terminal-screen]');
    var startKnopf = wurzel.querySelector('[data-sv-terminal-start]');
    var serverWahl = wurzel.querySelector('[data-sv-terminal-server]');
    var endeKnopf = wurzel.querySelector('[data-sv-terminal-stop]');
    var lage = wurzel.querySelector('[data-sv-terminal-status]');

    var oeffnenUrl = wurzel.getAttribute('data-sv-terminal-open') || '';
    var marke = wurzel.getAttribute('data-sv-terminal-csrf') || '';
    var texte = {
        connecting: wurzel.getAttribute('data-sv-text-connecting') || '…',
        running: wurzel.getAttribute('data-sv-text-running') || '',
        closed: wurzel.getAttribute('data-sv-text-closed') || '',
        idle: wurzel.getAttribute('data-sv-text-idle') || '',
        expired: wurzel.getAttribute('data-sv-text-expired') || '',
        failed: wurzel.getAttribute('data-sv-text-failed') || ''
    };

    var term = null;
    var passer = null;
    var token = '';
    var stelle = 0;
    var laeuft = false;
    var abstand = SCHNELL;
    var wecker = null;
    var warteschlange = '';
    var sendet = false;

    var melden = function (text, ton) {
        if (!lage) { return; }
        lage.textContent = text;
        lage.className = 'small ' + (ton || 'text-secondary');
    };

    /** Bytes aus Base64 — nicht Zeichen: eine Shell gibt einen Bytestrom aus. */
    var ausBase64 = function (wert) {
        var roh = window.atob(wert);
        var bytes = new Uint8Array(roh.length);
        for (var i = 0; i < roh.length; i++) { bytes[i] = roh.charCodeAt(i); }
        return bytes;
    };

    var nachBase64 = function (text) {
        var bytes = new TextEncoder().encode(text);
        var roh = '';
        for (var i = 0; i < bytes.length; i++) { roh += String.fromCharCode(bytes[i]); }
        return window.btoa(roh);
    };

    var senden = function () {
        if (sendet || warteschlange === '' || token === '') { return; }

        var stueck = warteschlange;
        warteschlange = '';
        sendet = true;

        var daten = new FormData();
        daten.append('_token', marke);
        daten.append('data', nachBase64(stueck));

        fetch('/terminal/' + token + '/input', { method: 'POST', body: daten })
            .then(function (antwort) {
                if (!antwort.ok) { throw new Error('HTTP ' + antwort.status); }
            })
            .catch(function () {
                beenden(texte.failed, 'text-danger');
            })
            .finally(function () {
                sendet = false;
                abstand = SCHNELL;
                if (warteschlange !== '') { senden(); }
            });
    };

    var holen = function () {
        if (!laeuft || token === '') { return; }

        fetch('/terminal/' + token + '/output?since=' + stelle, {
            headers: { 'Accept': 'application/json' }
        })
            .then(function (antwort) {
                if (!antwort.ok) { throw new Error('HTTP ' + antwort.status); }
                return antwort.json();
            })
            .then(function (daten) {
                if (daten.data) {
                    term.write(ausBase64(daten.data));
                    abstand = SCHNELL;
                } else {
                    // Nichts Neues: langsam zurückfahren, aber nie ganz aufhören.
                    abstand = Math.min(LANGSAM, Math.round(abstand * 1.5));
                }

                stelle = daten.offset;

                if (daten.closed) {
                    var text = texte.closed;
                    if (daten.reason === 'idle') { text = texte.idle; }
                    if (daten.reason === 'expired') { text = texte.expired; }
                    beenden(text, 'text-secondary');
                    return;
                }

                wecker = window.setTimeout(holen, abstand);
            })
            .catch(function () {
                beenden(texte.failed, 'text-danger');
            });
    };

    var beenden = function (text, ton) {
        laeuft = false;
        if (wecker) { window.clearTimeout(wecker); wecker = null; }
        melden(text, ton);
        if (startKnopf) { startKnopf.disabled = false; }
        if (serverWahl) { serverWahl.disabled = false; }
        if (endeKnopf) { endeKnopf.disabled = true; }
        if (term) { term.options.cursorBlink = false; }
    };

    var aufbauen = function () {
        if (term) { return; }

        term = new window.Terminal({
            cursorBlink: true,
            fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
            fontSize: 13,
            scrollback: 5000,
            // Die Farben kommen aus dem Farbmodus des Panels, damit das
            // Terminal nicht als weisser Kasten im dunklen Panel steht.
            theme: document.documentElement.getAttribute('data-bs-theme') === 'dark'
                ? { background: '#11151c', foreground: '#dfe5ee', cursor: '#dfe5ee' }
                : { background: '#1b2026', foreground: '#e6eaf0', cursor: '#e6eaf0' }
        });

        if (window.FitAddon && window.FitAddon.FitAddon) {
            passer = new window.FitAddon.FitAddon();
            term.loadAddon(passer);
        }

        term.open(flaeche);
        if (passer) { passer.fit(); }

        term.onData(function (text) {
            if (!laeuft) { return; }
            warteschlange += text;
            senden();
        });
    };

    var starten = function () {
        aufbauen();
        term.reset();
        melden(texte.connecting, 'text-secondary');

        if (startKnopf) { startKnopf.disabled = true; }

        var daten = new FormData();
        daten.append('_token', marke);
        daten.append('columns', String(term.cols));
        daten.append('rows', String(term.rows));

        // Welcher Server. Ohne Auswahlfeld bleibt es bei diesem hier; das
        // Feld gibt es nur, wenn es überhaupt Knoten gibt.
        if (serverWahl) { daten.append('server', serverWahl.value); }

        fetch(oeffnenUrl, { method: 'POST', body: daten })
            .then(function (antwort) { return antwort.json(); })
            .then(function (antwort) {
                if (!antwort.token) {
                    beenden(antwort.error || texte.failed, 'text-danger');
                    return;
                }

                token = antwort.token;
                stelle = 0;
                laeuft = true;
                abstand = SCHNELL;
                if (endeKnopf) { endeKnopf.disabled = false; }
                // Während eine Shell läuft, wäre ein Wechsel des Servers
                // irreführend: er beträfe erst die nächste Sitzung.
                if (serverWahl) { serverWahl.disabled = true; }
                melden(texte.running, 'text-success');
                term.focus();
                holen();
            })
            .catch(function () {
                beenden(texte.failed, 'text-danger');
            });
    };

    if (startKnopf) {
        startKnopf.addEventListener('click', starten);
    }

    if (endeKnopf) {
        endeKnopf.disabled = true;
        endeKnopf.addEventListener('click', function () {
            if (token === '') { return; }

            var daten = new FormData();
            daten.append('_token', marke);
            fetch('/terminal/' + token + '/close', { method: 'POST', body: daten });
        });
    }

    // Fenstergröße: die Fläche darf sich anpassen, das Terminal auf der
    // anderen Seite erfährt davon nicht. Eine laufende Shell behält die
    // Größe, mit der sie gestartet ist — ein Terminal, das mitten im Satz
    // seine Zeilenzahl ändert, zeichnet sowieso falsch.
    window.addEventListener('resize', function () {
        if (passer && term && !laeuft) { passer.fit(); }
    });

    // Beim Verlassen der Seite aufräumen, statt eine Sitzung bis zum
    // Zeitablauf stehen zu lassen.
    window.addEventListener('pagehide', function () {
        if (token === '' || !laeuft) { return; }
        var daten = new FormData();
        daten.append('_token', marke);
        navigator.sendBeacon('/terminal/' + token + '/close', daten);
    });
}());
