/* Web-Einrichtung: Code aus der Adresse, abhängige Schalter, laufendes Protokoll. */
(function () {
    'use strict';

    // Neuer Link im selben Tab ändert nur die Raute; ohne Neuladen bliebe die alte Seite stehen
    window.addEventListener('hashchange', function () { location.reload(); });

    // Der Link aus dem Terminal trägt den Code hinter der Raute: So steht er in keinem Protokoll
    var codeForm = document.querySelector('[data-setup-code]');
    if (codeForm && location.hash.length > 10) {
        codeForm.elements.code.value = decodeURIComponent(location.hash.slice(1));
        history.replaceState(null, '', '/');
        codeForm.submit();
        return;
    }

    // Was zu einem Schalter gehört, verschwindet mit ihm
    var abhaengig = document.querySelectorAll('[data-setup-needs]');
    function anpassen() {
        abhaengig.forEach(function (teil) {
            var name = teil.getAttribute('data-setup-needs');
            var an = true;
            while (name) {
                var schalter = document.getElementById(name);
                an = an && schalter.checked;
                var oben = schalter.closest('[data-setup-needs]');
                name = oben && oben.getAttribute('data-setup-needs');
            }
            teil.hidden = !an;
        });
    }
    if (abhaengig.length) {
        document.addEventListener('change', anpassen);
        anpassen();
    }

    // Die Anleitung zeigt den Namen, der gerade im Feld steht
    document.querySelectorAll('[data-setup-echo]').forEach(function (stelle) {
        var feld = document.getElementById(stelle.getAttribute('data-setup-echo'));
        feld.addEventListener('input', function () {
            stelle.textContent = feld.value.trim().toLowerCase() || stelle.getAttribute('data-example');
        });
    });

    // „Prüfen“ dauert einige Sekunden. Erst nach dem Absenden sperren, sonst fehlt der Knopf im Formular
    document.querySelectorAll('[data-setup-check]').forEach(function (knopf) {
        var text = knopf.textContent;
        knopf.addEventListener('click', function () {
            setTimeout(function () { knopf.disabled = true; knopf.textContent = knopf.getAttribute('data-setup-check'); }, 0);
        });
        window.addEventListener('pageshow', function () { knopf.disabled = false; knopf.textContent = text; });
    });

    // Systemprüfung läuft noch
    if (document.querySelector('[data-setup-reload]')) {
        setTimeout(function () { location.reload(); }, 1500);
    }

    // Laufende Einrichtung
    var lauf = document.querySelector('[data-setup-progress]');
    if (!lauf) { return; }
    var log = lauf.querySelector('[data-setup-log]');
    var aktuell = lauf.querySelector('[data-setup-current]');
    var weg = lauf.querySelector('[data-setup-lost]');
    var stelle = parseInt(lauf.getAttribute('data-next'), 10) || 0;
    var fehlschlaege = 0;
    log.scrollTop = log.scrollHeight;

    function fragen() {
        fetch('/status?from=' + stelle, { cache: 'no-store' }).then(function (antwort) {
            if (antwort.status === 403) { location.reload(); }
            return antwort.json();
        }).then(function (stand) {
            fehlschlaege = 0;
            weg.hidden = true;
            if (stand.done) { location.reload(); return; }
            if (stand.log) {
                var unten = log.scrollHeight - log.scrollTop - log.clientHeight < 40;
                log.appendChild(document.createTextNode(stand.log));
                if (unten) { log.scrollTop = log.scrollHeight; }
            }
            stelle = stand.next;
            if (stand.steps.length) { aktuell.textContent = stand.steps[stand.steps.length - 1].title; }
            setTimeout(fragen, 2000);
        }).catch(function () {
            fehlschlaege += 1;
            weg.hidden = fehlschlaege < 3;
            setTimeout(fragen, 3000);
        });
    }
    setTimeout(fragen, 1000);
})();
