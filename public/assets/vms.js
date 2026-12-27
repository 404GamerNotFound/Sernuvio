/**
 * Virtuelle Maschinen: Felder je Betriebssystem, Upload der ISO-Datei für Windows und der Bildschirm im Browser.
 */
(function () {
    'use strict';

    // --- Felder je Betriebssystem -------------------------------------------

    document.querySelectorAll('[data-sv-vm-form]').forEach(function (form) {
        var wahl = form.querySelector('select[name="image"]');
        var edition = form.querySelector('select[name="edition"]');
        var editionen = edition ? Array.prototype.slice.call(edition.options) : [];

        function anpassen() {
            var bild = wahl.value;
            var art = bild === 'windows' ? 'missing' : (bild.indexOf('windows-') === 0 ? 'windows' : 'linux');
            form.querySelectorAll('[data-sv-os]').forEach(function (teil) {
                var fuer = teil.getAttribute('data-sv-os');
                // Ohne ISO-Datei geht es noch nicht weiter: nur der Hinweis bleibt stehen
                var zeigen = fuer === art || (fuer === 'any' && art !== 'missing') || (fuer === 'linux' && art === 'missing' && teil.tagName === 'SPAN');
                teil.classList.toggle('d-none', !zeigen);
                teil.querySelectorAll('input, select, textarea').forEach(function (feld) {
                    if (feld.type !== 'file') { feld.disabled = !zeigen; }
                });
            });
            if (art !== 'windows') { return; }
            if (edition) {
                edition.innerHTML = '';
                editionen.forEach(function (o) {
                    if (o.getAttribute('data-sv-image') === bild) {
                        edition.appendChild(o);
                        if (o.hasAttribute('data-sv-default')) { o.selected = true; }
                    }
                });
            }
            [['memory_mb', 4096], ['disk_gb', 40]].forEach(function (paar) {
                var feld = form.querySelector('[name="' + paar[0] + '"]');
                if (feld && parseInt(feld.value, 10) < paar[1]) {
                    feld.value = feld.max ? Math.min(paar[1], parseInt(feld.max, 10)) : paar[1];
                }
            });
        }

        wahl.addEventListener('change', anpassen);
        anpassen();
    });

    // --- Upload -------------------------------------------------------------

    document.querySelectorAll('[data-sv-iso]').forEach(function (kasten) {
        var feld = kasten.querySelector('input[type="file"]');
        var los = kasten.querySelector('[data-sv-iso-start]');
        var halt = kasten.querySelector('[data-sv-iso-stop]');
        var rahmen = kasten.querySelector('[data-sv-iso-progress]');
        var balken = rahmen.querySelector('.progress-bar');
        var text = kasten.querySelector('[data-sv-iso-text]');
        var laeuft = false;
        var anfrage = null;

        function sagen(worte, fehler) {
            text.textContent = worte;
            text.classList.toggle('text-danger', !!fehler);
        }

        function schicken(daten, fortschritt) {
            return new Promise(function (gut, schlecht) {
                var form = new FormData();
                form.append('_token', kasten.getAttribute('data-sv-iso-csrf'));
                Object.keys(daten).forEach(function (k) { form.append(k, daten[k]); });
                anfrage = new XMLHttpRequest();
                anfrage.open('POST', '/vms/windows/upload');
                anfrage.setRequestHeader('Accept', 'application/json');
                if (fortschritt) { anfrage.upload.onprogress = fortschritt; }
                anfrage.onload = function () {
                    var antwort = null;
                    try { antwort = JSON.parse(anfrage.responseText); } catch (e) { /* unten */ }
                    if (anfrage.status === 200 && antwort) { gut(antwort); return; }
                    // Was der Server selbst ablehnt, wird beim zweiten Versuch nicht besser
                    schlecht({ endgueltig: !!(antwort && antwort.error) || anfrage.status === 419 || anfrage.status === 413, text: antwort && antwort.error });
                };
                anfrage.onerror = anfrage.ontimeout = function () { schlecht({ endgueltig: false }); };
                anfrage.onabort = function () { schlecht({ angehalten: true }); };
                anfrage.send(form);
            });
        }

        function zeigen(da, gesamt) {
            var prozent = Math.floor(100 * da / gesamt);
            balken.style.width = prozent + '%';
            rahmen.firstElementChild.setAttribute('aria-valuenow', String(prozent));
            sagen(prozent + ' % · ' + (da / 1e9).toFixed(1) + ' / ' + (gesamt / 1e9).toFixed(1) + ' GB');
        }

        function warten(ms) { return new Promise(function (r) { window.setTimeout(r, ms); }); }

        async function hochladen(datei) {
            var stand = await schicken({ step: 'start', name: datei.name, size: datei.size });
            var stelle = stand.offset;
            var versuche = 0;
            while (stelle < datei.size) {
                if (!laeuft) { throw { angehalten: true }; }
                zeigen(stelle, datei.size);
                try {
                    var ab = stelle;
                    var antwort = await schicken({ step: 'chunk', id: stand.id, offset: ab, data: datei.slice(ab, ab + stand.chunk) }, function (e) {
                        zeigen(Math.min(datei.size, ab + e.loaded), datei.size);
                    });
                    stelle = antwort.offset;
                    versuche = 0;
                } catch (e) {
                    if (e.angehalten || e.endgueltig || ++versuche > 8) { throw e; }
                    sagen(kasten.getAttribute('data-sv-iso-retry'));
                    await warten(Math.min(30000, 1000 * Math.pow(2, versuche)));
                }
            }
            zeigen(datei.size, datei.size);
            await schicken({ step: 'finish', id: stand.id, size: datei.size });
        }

        function schalten(an) {
            laeuft = an;
            window.svBusy = an;
            feld.disabled = an;
            los.classList.toggle('d-none', an);
            halt.classList.toggle('d-none', !an);
            rahmen.classList.toggle('d-none', false);
        }

        feld.addEventListener('change', function () { los.disabled = feld.files.length === 0; });
        halt.addEventListener('click', function () { laeuft = false; if (anfrage) { anfrage.abort(); } });
        window.addEventListener('beforeunload', function (e) { if (laeuft) { e.preventDefault(); } });
        los.addEventListener('click', function () {
            schalten(true);
            hochladen(feld.files[0]).then(function () {
                laeuft = false;
                sagen(kasten.getAttribute('data-sv-iso-done'));
                window.location.hash = 'vm-windows';
                window.location.reload();
            }, function (e) {
                schalten(false);
                if (!e.angehalten) { sagen(e.text || kasten.getAttribute('data-sv-iso-failed'), true); }
            });
        });
    });

    // --- Bildschirm ---------------------------------------------------------
    //
    // Wie das Terminal in kurzen Abrufen: Jeder schickt die Eingaben seit dem letzten und bekommt ein Bild,
    // falls es sich geändert hat.

    var schirm = document.querySelector('[data-sv-screen]');
    if (!schirm) { return; }
    var bild = schirm.querySelector('img');
    var meldung = schirm.querySelector('[data-sv-screen-text]');
    var eingaben = [];
    var gedrueckt = {};
    var kennung = '';
    var takt = null;
    var unterwegs = false;
    var ruhe = 0;

    function abrufen() {
        window.clearTimeout(takt);
        if (unterwegs || document.hidden) { return; }
        unterwegs = true;
        var form = new FormData();
        var jetzt = eingaben.splice(0, 100);
        form.append('_token', schirm.getAttribute('data-sv-screen-csrf'));
        form.append('events', JSON.stringify(jetzt));
        form.append('since', kennung);
        fetch(schirm.getAttribute('data-sv-screen'), { method: 'POST', body: form, headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (d) {
            if (d.error) { throw new Error(d.error); }
            kennung = d.id;
            ruhe = d.png || jetzt.length ? 0 : ruhe + 1;
            if (d.png) {
                bild.width = d.width;
                bild.height = d.height;
                bild.src = 'data:image/png;base64,' + d.png;
            }
            meldung.textContent = '';
            weiter(ruhe > 5 ? 2000 : 400);
        }).catch(function (e) {
            meldung.textContent = e instanceof SyntaxError || e instanceof TypeError ? schirm.getAttribute('data-sv-screen-wait') : e.message;
            weiter(4000);
        });
    }

    function weiter(ms) {
        unterwegs = false;
        takt = window.setTimeout(abrufen, eingaben.length ? 30 : ms);
    }

    function eingeben(e) {
        eingaben.push(e);
        if (!unterwegs) { window.clearTimeout(takt); takt = window.setTimeout(abrufen, 30); }
    }

    function stelle(e) {
        var r = bild.getBoundingClientRect();
        return { x: Math.round(32767 * (e.clientX - r.left) / r.width), y: Math.round(32767 * (e.clientY - r.top) / r.height) };
    }

    function knopf(e, unten) {
        var p = stelle(e);
        eingeben({ x: p.x, y: p.y, button: e.button, down: unten });
    }

    function taste(code, unten) {
        if (unten) { gedrueckt[code] = true; } else { delete gedrueckt[code]; }
        eingeben({ key: code, down: unten });
    }

    function loslassen() { Object.keys(gedrueckt).forEach(function (code) { taste(code, false); }); }

    bild.addEventListener('mousemove', function (e) {
        var p = stelle(e);
        var letzte = eingaben[eingaben.length - 1];
        // Nur die letzte Stelle zählt
        if (letzte && letzte.x !== undefined && letzte.button === undefined) { letzte.x = p.x; letzte.y = p.y; } else { eingeben(p); }
    });
    bild.addEventListener('mousedown', function (e) { e.preventDefault(); bild.focus(); knopf(e, true); });
    bild.addEventListener('mouseup', function (e) { e.preventDefault(); knopf(e, false); });
    bild.addEventListener('contextmenu', function (e) { e.preventDefault(); });
    bild.addEventListener('wheel', function (e) {
        e.preventDefault();
        var b = e.deltaY < 0 ? 3 : 4;
        eingeben({ button: b, down: true });
        eingeben({ button: b, down: false });
    }, { passive: false });
    bild.addEventListener('keydown', function (e) { e.preventDefault(); if (e.code) { taste(e.code, true); } });
    bild.addEventListener('keyup', function (e) { e.preventDefault(); if (e.code) { taste(e.code, false); } });
    bild.addEventListener('blur', loslassen);
    schirm.querySelectorAll('[data-sv-screen-keys]').forEach(function (k) {
        k.addEventListener('click', function () {
            var tasten = k.getAttribute('data-sv-screen-keys').split(' ');
            tasten.forEach(function (c) { taste(c, true); });
            tasten.reverse().forEach(function (c) { taste(c, false); });
            bild.focus();
        });
    });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { abrufen(); } });
    abrufen();
})();
