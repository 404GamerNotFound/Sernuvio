/**
 * Journal einer Node.js-Anwendung auf Knopfdruck laden.
 *
 * Nicht beim Aufruf der Seite: journalctl über sudo kostet einen Helferlauf,
 * und meistens will niemand das Journal sehen, sondern nur, ob die Anwendung
 * läuft.
 */
(function () {
    'use strict';

    var wurzel = document.querySelector('[data-sv-node-journal]');
    if (!wurzel) { return; }

    var knopf = wurzel.querySelector('[data-sv-node-journal-load]');
    var ausgabe = wurzel.querySelector('[data-sv-node-journal-log]');
    var hinweis = wurzel.querySelector('[data-sv-node-journal-hint]');
    var url = wurzel.getAttribute('data-sv-node-journal-url') || '';

    var ausBase64 = function (wert) {
        var roh = window.atob(wert);
        var bytes = new Uint8Array(roh.length);
        for (var i = 0; i < roh.length; i++) { bytes[i] = roh.charCodeAt(i); }
        return new TextDecoder().decode(bytes);
    };

    var zeigen = function (text, fehler) {
        if (hinweis) { hinweis.hidden = !fehler; if (fehler) { hinweis.textContent = text; } }
        if (ausgabe) {
            ausgabe.hidden = !!fehler;
            if (!fehler) {
                ausgabe.textContent = text;
                ausgabe.scrollTop = ausgabe.scrollHeight;
            }
        }
    };

    if (!knopf) { return; }
    knopf.addEventListener('click', function () {
        knopf.disabled = true;
        fetch(url + '?lines=300', { headers: { 'Accept': 'application/json' } })
            .then(function (antwort) { return antwort.json(); })
            .then(function (daten) {
                if (daten.error) { zeigen(String(daten.error), true); return; }
                var text = daten.log ? ausBase64(daten.log) : '';
                zeigen(text.trim() === '' ? (wurzel.getAttribute('data-sv-text-empty') || '') : text, false);
            })
            .catch(function () { zeigen(wurzel.getAttribute('data-sv-text-error') || '', true); })
            .then(function () { knopf.disabled = false; });
    });
}());
