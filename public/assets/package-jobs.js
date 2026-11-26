/**
 * Verfolgt einen laufenden Paketvorgang — für Composer wie für Python.
 *
 * Einer für beide: an der Oberfläche unterscheiden sich die zwei Werkzeuge
 * nur im Inhalt, nicht im Ablauf. Dasselbe Verfahren wie beim Terminal und
 * aus denselben Gründen: kurze
 * Abrufe statt einer stehenden Verbindung, weil PHP-FPM Anfragen beantwortet
 * und keine Verbindungen hält, und weil sich Frage und Antwort im Cluster
 * weiterreichen lassen.
 *
 * Hier darf es aber ruhiger zugehen als beim Tippen: ein `job update`
 * dauert Minuten, und eine Sekunde Abstand merkt beim Lesen eines Protokolls
 * niemand.
 */
(function () {
    'use strict';

    var wurzel = document.querySelector('[data-sv-job]');

    if (!wurzel || wurzel.getAttribute('data-sv-job-running') !== '1') {
        return;
    }

    var url = wurzel.getAttribute('data-sv-job-url') || '';
    var protokoll = wurzel.querySelector('[data-sv-job-log]');
    var lage = wurzel.querySelector('[data-sv-job-status]');
    var stelle = parseInt(wurzel.getAttribute('data-sv-job-offset') || '0', 10);
    var texte = {
        done: wurzel.getAttribute('data-sv-text-done') || '',
        failed: wurzel.getAttribute('data-sv-text-failed') || ''
    };

    var anhaengen = function (text) {
        if (!protokoll || text === '') { return; }

        var amEnde = protokoll.scrollTop + protokoll.clientHeight >= protokoll.scrollHeight - 20;
        protokoll.textContent += text;

        // Nur mitscrollen, wenn der Leser ohnehin unten steht. Wer nach oben
        // gescrollt hat, liest etwas und will nicht weggerissen werden.
        if (amEnde) { protokoll.scrollTop = protokoll.scrollHeight; }
    };

    var ausBase64 = function (wert) {
        var roh = window.atob(wert);
        var bytes = new Uint8Array(roh.length);
        for (var i = 0; i < roh.length; i++) { bytes[i] = roh.charCodeAt(i); }
        return new TextDecoder().decode(bytes);
    };

    var fertig = function (zustand) {
        if (lage) {
            lage.textContent = zustand === 'done' ? texte.done : texte.failed;
            lage.className = 'small ' + (zustand === 'done' ? 'text-success' : 'text-danger');
        }

        // Neu laden, damit Paketliste und Knöpfe wieder stimmen. Das ist
        // billiger und ehrlicher, als beides im Browser nachzubauen.
        window.setTimeout(function () { window.location.reload(); }, 1200);
    };

    var holen = function () {
        fetch(url + '?since=' + stelle, { headers: { 'Accept': 'application/json' } })
            .then(function (antwort) {
                if (!antwort.ok) { throw new Error('HTTP ' + antwort.status); }
                return antwort.json();
            })
            .then(function (daten) {
                if (daten.log) { anhaengen(ausBase64(daten.log)); }
                stelle = daten.offset;

                if (daten.state === 'done' || daten.state === 'failed') {
                    fertig(daten.state);

                    return;
                }

                window.setTimeout(holen, 1000);
            })
            .catch(function () {
                // Einmal aussetzen und weiter: ein Paketlauf überlebt
                // eine abgerissene Anfrage, die Seite soll das auch.
                window.setTimeout(holen, 3000);
            });
    };

    if (protokoll) { protokoll.scrollTop = protokoll.scrollHeight; }
    window.setTimeout(holen, 800);
}());
