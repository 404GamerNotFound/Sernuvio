/**
 * Eggs für Spieleserver: suchen, auswählen und viele Dateien auf einmal hochladen.
 * Ohne JavaScript geht alles außer der Suche, dann aber mit höchstens 20 Dateien je Upload.
 */
(function () {
    'use strict';

    document.querySelectorAll('[data-sv-eggs]').forEach(function (form) {
        var haken = Array.prototype.slice.call(form.querySelectorAll('li input[type="checkbox"]'));
        var zeilen = Array.prototype.slice.call(form.querySelectorAll('[data-sv-eggs-text]'));
        var suche = form.querySelector('[data-sv-eggs-search]');
        var zahl = form.querySelector('[data-sv-eggs-count]');
        var nest = form.querySelector('select[name="nest"]');
        var neu = form.querySelector('[data-sv-eggs-new]');

        form.querySelectorAll('[data-sv-eggs-tools]').forEach(function (t) { t.classList.remove('d-none'); });

        function zaehlen() {
            var n = haken.filter(function (h) { return h.checked && !h.disabled; }).length;
            if (!zahl) { return; }
            zahl.textContent = n > 0 ? '(' + n + ')' : '';
            var knopf = zahl.closest('button');
            if (!knopf.hasAttribute('data-sv-fest')) { knopf.disabled = n === 0; }
        }
        // Während ein Auftrag läuft, bleibt der Knopf gesperrt
        if (zahl && zahl.closest('button').disabled) { zahl.closest('button').setAttribute('data-sv-fest', ''); }

        function filtern() {
            var worte = suche.value.toLowerCase().split(/\s+/).filter(Boolean);
            zeilen.forEach(function (z) {
                var text = z.getAttribute('data-sv-eggs-text');
                var passt = worte.every(function (w) { return text.indexOf(w) !== -1; });
                z.classList.toggle('d-none', !passt);
                z.classList.toggle('d-flex', passt);
            });
            form.querySelectorAll('[data-sv-eggs-nest]').forEach(function (n) {
                var treffer = n.querySelector('[data-sv-eggs-text]:not(.d-none)') !== null;
                n.classList.toggle('d-none', worte.length > 0 && !treffer);
                if (worte.length > 0 && treffer) { n.open = true; }
            });
        }
        if (suche) {
            suche.addEventListener('input', filtern);
            // Enter soll suchen und nicht das Formular absenden
            suche.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
        }

        form.querySelectorAll('[data-sv-eggs-pick]').forEach(function (knopf) {
            knopf.addEventListener('click', function () {
                var art = knopf.getAttribute('data-sv-eggs-pick');
                haken.forEach(function (h) {
                    // Mit einer Suche gilt der Knopf nur für das, was man sieht
                    if (h.disabled || h.closest('li').classList.contains('d-none')) { return; }
                    var stand = h.getAttribute('data-sv-state');
                    h.checked = art === 'all' ? stand !== 'double' : (art === 'new' && stand === 'new');
                });
                zaehlen();
            });
        });
        form.addEventListener('change', zaehlen);

        if (nest && neu) {
            var zeigen = function () { neu.classList.toggle('d-none', nest.value !== '0'); };
            nest.addEventListener('change', zeigen);
            zeigen();
        }
        zaehlen();
    });

    // PHP nimmt je Upload höchstens 20 Dateien an und lässt den Rest still weg. Darum wird aus vielen Eggs eine Datei.
    document.querySelectorAll('[data-sv-eggs-upload]').forEach(function (form) {
        var feld = form.querySelector('input[type="file"]');
        form.addEventListener('submit', function (ereignis) {
            // Das Nachladen während eines Imports soll den Upload nicht abreißen
            window.svBusy = true;
            var dateien = Array.prototype.slice.call(feld.files);
            var eggs = dateien.filter(function (d) { return /\.json$/i.test(d.name); });
            if (eggs.length < 2 || typeof DataTransfer === 'undefined') { return; }
            ereignis.preventDefault();
            Promise.all(eggs.map(function (d) { return d.text(); })).then(function (texte) {
                var alle = {};
                texte.forEach(function (text, i) {
                    var name = eggs[i].name;
                    while (Object.prototype.hasOwnProperty.call(alle, name)) { name = '_' + name; }
                    alle[name] = text;
                });
                var neu = new DataTransfer();
                neu.items.add(new File([JSON.stringify({ 'sernuvio-eggs': alle })], 'eggs.json', { type: 'application/json' }));
                dateien.forEach(function (d) { if (eggs.indexOf(d) === -1) { neu.items.add(d); } });
                feld.files = neu.files;
                form.submit();
            }).catch(function () { form.submit(); });
        });
    });
}());
