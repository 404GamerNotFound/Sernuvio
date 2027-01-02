// Farbmodus merken und anwenden. Der Vorab-Teil steht im <head> des Layouts,
// damit beim Laden nicht kurz die falsche Variante erscheint.
(function () {
    'use strict';

    var STORAGE_KEY = 'sernuvio-theme';

    function apply(theme) {
        var resolved = theme === 'auto'
            ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
            : theme;
        document.documentElement.setAttribute('data-bs-theme', resolved);
        document.querySelectorAll('[data-sv-theme-value]').forEach(function (item) {
            item.classList.toggle('active', item.getAttribute('data-sv-theme-value') === theme);
        });
    }

    function stored() {
        try {
            return localStorage.getItem(STORAGE_KEY) || 'auto';
        } catch (error) {
            return 'auto';
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        apply(stored());

        document.querySelectorAll('[data-sv-theme-value]').forEach(function (button) {
            button.addEventListener('click', function (event) {
                event.preventDefault();
                var theme = button.getAttribute('data-sv-theme-value');
                try {
                    localStorage.setItem(STORAGE_KEY, theme);
                } catch (error) {
                    // Ohne Speicher gilt die Wahl nur für diese Seite
                }
                apply(theme);
            });
        });

        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function () {
            if (stored() === 'auto') {
                apply('auto');
            }
        });

        var mailDomains = document.querySelector('[data-sv-dkim-url]');
        var dkimBadges = mailDomains && mailDomains.querySelectorAll('[data-sv-dkim-domain]');
        if (dkimBadges && dkimBadges.length) {
            dkimBadges.forEach(function (badge) {
                badge.textContent = mailDomains.dataset.svDkimChecking;
            });
            var dkimRequest = new AbortController();
            var dkimTimeout = setTimeout(function () { dkimRequest.abort(); }, 15000);
            fetch(mailDomains.dataset.svDkimUrl, {
                headers: { 'Accept': 'application/json' },
                signal: dkimRequest.signal
            })
                .then(function (response) { return response.ok ? response.json() : {}; })
                .catch(function () { return {}; })
                .then(function (results) {
                    clearTimeout(dkimTimeout);
                    dkimBadges.forEach(function (badge) {
                        var result = results[badge.dataset.svDkimDomain];
                        badge.textContent = result ? result.text : mailDomains.dataset.svDkimUnavailable;
                        badge.classList.toggle('text-bg-success', result && result.tone === 'success');
                        badge.classList.toggle('text-bg-warning', result && result.tone === 'warning');
                        badge.classList.toggle('text-bg-secondary', !result || result.tone === 'secondary');
                    });
                });
        }

        // Vorschau des Dokumentenverzeichnisses, während die Domain getippt wird
        var domainField = document.querySelector('[data-sv-docroot-source]');
        var preview = document.querySelector('[data-sv-docroot-preview]');

        if (domainField && preview) {
            var base = domainField.getAttribute('data-sv-base') || '';
            var suffix = domainField.getAttribute('data-sv-suffix') || '';

            var update = function () {
                var domain = domainField.value.trim().toLowerCase();
                var shown = domain === '' ? '<domain>' : domain;
                preview.textContent = base + '/' + shown + (suffix === '' ? '' : '/' + suffix);
            };

            domainField.addEventListener('input', update);
            update();
        }

        var cmsAccount = document.querySelector('[data-sv-cms-account]');
        if (cmsAccount) {
            var creationForm = cmsAccount.closest('form');
            var customRoot = creationForm.querySelector('[data-sv-custom-root]');
            var updateStarter = function () {
                var selected = creationForm.querySelector('[name="starter"]:checked');
                var installCms = selected && selected.value !== 'empty';
                cmsAccount.hidden = !installCms;
                cmsAccount.disabled = !installCms;
                if (customRoot) {
                    customRoot.hidden = installCms;
                    customRoot.disabled = installCms;
                }
            };
            creationForm.querySelectorAll('[name="starter"]').forEach(function (input) {
                input.addEventListener('change', updateStarter);
            });
            updateStarter();
        }

        // Auf der PHP-Seite nur die Erweiterungen der gewählten Version zeigen
        var versionSelect = document.querySelector('[data-sv-php-select]');
        if (versionSelect) {
            var groups = document.querySelectorAll('[data-sv-php-group]');

            var showGroup = function () {
                groups.forEach(function (group) {
                    var active = group.getAttribute('data-sv-php-group') === versionSelect.value;
                    group.hidden = !active;
                    // Felder verborgener Gruppen nicht mitschicken
                    group.querySelectorAll('input[type=checkbox]').forEach(function (box) {
                        box.disabled = box.hasAttribute('data-sv-installed') || !active;
                    });
                });
            };

            groups.forEach(function (group) {
                group.querySelectorAll('input[type=checkbox][disabled]').forEach(function (box) {
                    box.setAttribute('data-sv-installed', '1');
                });
            });

            versionSelect.addEventListener('change', showGroup);
            showGroup();
        }

        // Protokollansicht: lädt im Takt nur das nach, was dazugekommen ist.
        // Die Seite selbst wird dabei nicht neu aufgebaut — ein Neuaufbau
        // würde Scrollstand, Filter und Auswahl jedes Mal zurücksetzen.
        var out = document.getElementById('sv-log-out');
        if (out) {
            var url = out.getAttribute('data-sv-log');
            var takt = (parseInt(out.getAttribute('data-sv-log-poll'), 10) || 3) * 1000;
            var maxZeilen = parseInt(out.getAttribute('data-sv-log-max'), 10) || 2000;
            var status = document.getElementById('sv-log-status');
            var live = document.getElementById('sv-log-live');
            var filter = document.getElementById('sv-log-filter');
            var wrap = document.getElementById('sv-log-wrap');
            var offset = -1;
            var laeuft = false;
            var erste = true;

            var amEnde = function () {
                return out.scrollHeight - out.scrollTop - out.clientHeight < 40;
            };

            var passt = function (text) {
                var suche = (filter && filter.value || '').toLowerCase();
                return suche === '' || text.toLowerCase().indexOf(suche) !== -1;
            };

            var anwenden = function () {
                Array.prototype.forEach.call(out.children, function (zeile) {
                    zeile.hidden = !passt(zeile.textContent || '');
                });
            };

            var anhaengen = function (zeilen, neu) {
                var unten = amEnde();

                zeilen.forEach(function (text) {
                    var zeile = document.createElement('div');
                    zeile.textContent = text;

                    // nginx und Apache schreiben die Stufe in eckige Klammern
                    // ([crit], [error]); PHP schreibt "Fatal error". Im
                    // Zugriffsprotokoll steht der Status hinter der Anfrage in
                    // Anführungszeichen — darauf zu prüfen trifft nicht
                    // versehentlich die Zahl der übertragenen Bytes.
                    if (/\[(emerg|alert|crit|error|err)\]/i.test(text)
                        || /\b(fatal error|uncaught|critical|segmentation fault)\b/i.test(text)
                        || /" 5\d\d /.test(text)) {
                        zeile.className = 'sv-log-error';
                    } else if (/\[(warn|warning|notice)\]/i.test(text)
                        || /\b(warning|deprecated)\b/i.test(text)
                        || /" 4\d\d /.test(text)) {
                        zeile.className = 'sv-log-warn';
                    }

                    if (neu && !erste) { zeile.classList.add('sv-log-new'); }
                    zeile.hidden = !passt(text);
                    out.appendChild(zeile);
                });

                while (out.children.length > maxZeilen) {
                    out.removeChild(out.firstChild);
                }

                if (unten) { out.scrollTop = out.scrollHeight; }
            };

            var melden = function (text) { if (status) { status.textContent = text; } };

            var groesse = function (bytes) {
                var sprache = document.documentElement.lang || undefined;
                var zahl = function (wert) {
                    return wert.toLocaleString(sprache, { maximumFractionDigits: 1 });
                };

                if (bytes < 1024) { return bytes + ' B'; }
                if (bytes < 1024 * 1024) { return zahl(bytes / 1024) + ' KB'; }
                return zahl(bytes / 1024 / 1024) + ' MB';
            };

            var holen = function () {
                if (laeuft) { return; }
                laeuft = true;

                fetch(url + '&offset=' + offset, { headers: { 'Accept': 'application/json' } })
                    .then(function (antwort) {
                        if (!antwort.ok) { throw new Error('HTTP ' + antwort.status); }
                        return antwort.json();
                    })
                    .then(function (daten) {
                        if (erste) { out.textContent = ''; }

                        if (!daten.exists) {
                            melden(out.getAttribute('data-sv-log-missing') || 'Noch keine Datei.');
                        } else if (!daten.readable) {
                            melden(out.getAttribute('data-sv-log-denied') || 'Nicht lesbar.');
                        } else {
                            if (daten.rotated) {
                                out.textContent = '';
                            }

                            if (daten.lines && daten.lines.length) {
                                anhaengen(daten.lines, true);
                            }

                            var vorlage = out.getAttribute('data-sv-log-count') || ':lines / :size';
                            melden(vorlage
                                .replace(':lines', String(out.children.length || 0))
                                .replace(':size', groesse(daten.size)));
                        }

                        offset = typeof daten.offset === 'number' ? daten.offset : offset;
                        erste = false;

                        if (out.children.length === 0 && daten.exists && daten.readable) {
                            var leer = document.createElement('div');
                            leer.className = 'sv-log-empty';
                            leer.textContent = out.getAttribute('data-sv-log-quiet') || '';
                            out.appendChild(leer);
                        }
                    })
                    .catch(function (fehler) { melden(String(fehler.message || fehler)); })
                    .then(function () { laeuft = false; });
            };

            holen();
            setInterval(function () {
                if (!live || live.checked) { holen(); }
            }, takt);

            if (filter) { filter.addEventListener('input', anwenden); }
            if (wrap) {
                wrap.addEventListener('click', function () {
                    out.classList.toggle('sv-log-wrap');
                    wrap.classList.toggle('active');
                });
            }
        }

        // Knöpfe, die ein Feld mit einem Wert füllen (Zeitplan-Vorlagen)
        document.querySelectorAll('[data-sv-fill]').forEach(function (button) {
            button.addEventListener('click', function () {
                var field = document.querySelector(button.getAttribute('data-sv-fill'));
                if (!field) { return; }
                field.value = button.getAttribute('data-sv-fill-value') || '';
                field.dispatchEvent(new Event('change', { bubbles: true }));
                field.focus();
            });
        });

        // Zeitplan: die Beschreibung in Worten aktualisiert sich, während man tippt
        document.querySelectorAll('[data-sv-describe]').forEach(function (field) {
            var target = document.querySelector(field.getAttribute('data-sv-describe-target'));
            var url = field.getAttribute('data-sv-describe');
            if (!target || !url) { return; }
            var timer = null;
            var letzte = null;

            function aktualisieren() {
                var wert = field.value.trim();
                if (wert === letzte) { return; }
                letzte = wert;
                fetch(url + '?schedule=' + encodeURIComponent(wert), {
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json' }
                })
                    .then(function (r) { return r.ok ? r.json() : { text: null }; })
                    .then(function (daten) {
                        // Nur übernehmen, wenn das Feld inzwischen noch denselben Wert hat
                        if (field.value.trim() === wert) { target.textContent = daten.text || ''; }
                    })
                    .catch(function () { target.textContent = ''; });
            }

            field.addEventListener('input', function () {
                clearTimeout(timer);
                timer = setTimeout(aktualisieren, 300);
            });
        });

        // Formularbereiche, die von einer Auswahl abhängen (Git-Zugangsart).
        // Ein Bereich heißt data-sv-case="feld:wert1,wert2" und liegt in einem
        // Container mit data-sv-switch="feld". Felder in verborgenen Bereichen
        // werden abgeschaltet, damit sie nicht mitgeschickt werden.
        var switches = document.querySelectorAll('[data-sv-switch]');
        if (switches.length) {
            var applySwitches = function () {
                switches.forEach(function (scope) {
                    var name = scope.getAttribute('data-sv-switch');
                    var value = '';
                    var felder = scope.querySelectorAll('[name="' + name + '"]');
                    // Ohne Auswahlfeld gibt es nichts umzuschalten. Dann alles
                    // stehen lassen, statt jeden Fall auszublenden.
                    if (!felder.length) { return; }
                    felder.forEach(function (input) {
                        if (input.type !== 'radio' || input.checked) { value = input.value; }
                    });
                    scope.querySelectorAll('[data-sv-case^="' + name + ':"]').forEach(function (panel) {
                        var cases = panel.getAttribute('data-sv-case').slice(name.length + 1).split(',');
                        panel.hidden = cases.indexOf(value) === -1;
                    });
                });

                document
                    .querySelectorAll('[data-sv-case] input, [data-sv-case] textarea, [data-sv-case] select')
                    .forEach(function (field) {
                        var node = field.parentElement;
                        var hidden = false;
                        while (node) {
                            if (node.hidden) { hidden = true; break; }
                            node = node.parentElement;
                        }
                        field.disabled = hidden;
                    });
            };

            document.addEventListener('change', function (event) {
                if (event.target && event.target.name) { applySwitches(); }
            });

            applySwitches();
        }

        // Seite nachladen, solange ein Auftrag läuft
        var poll = document.querySelector('[data-sv-poll]');
        if (poll) {
            var seconds = parseInt(poll.getAttribute('data-sv-poll'), 10) || 5;
            // Ein laufender Upload (vms.js) soll dabei nicht abreißen
            window.setInterval(function () { if (!window.svBusy) { window.location.reload(); } }, seconds * 1000);
        }

        // Umbenennen-Dialog mit dem angeklickten Eintrag füllen
        document.querySelectorAll('[data-sv-rename]').forEach(function (renameModal) {
            renameModal.addEventListener('show.bs.modal', function (event) {
                var button = event.relatedTarget;
                if (!button) { return; }
                renameModal.querySelector('[data-sv-rename-path]').value = button.getAttribute('data-sv-path') || '';
                var field = renameModal.querySelector('[data-sv-rename-name]');
                field.value = button.getAttribute('data-sv-name') || '';
                window.setTimeout(function () { field.focus(); field.select(); }, 200);
            });
        });

        // In die Zwischenablage kopieren, z. B. Verbindungsdaten
        document.querySelectorAll('[data-sv-copy]').forEach(function (button) {
            button.addEventListener('click', function () {
                var value = button.getAttribute('data-sv-copy') || '';
                var done = button.getAttribute('data-sv-copied') || 'OK';
                var label = button.innerHTML;

                var finish = function () {
                    button.innerHTML = done;
                    window.setTimeout(function () { button.innerHTML = label; }, 1500);
                };

                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(value).then(finish, function () {});
                    return;
                }

                var field = document.createElement('textarea');
                field.value = value;
                field.setAttribute('readonly', '');
                field.style.position = 'fixed';
                field.style.opacity = '0';
                document.body.appendChild(field);
                field.select();
                try {
                    document.execCommand('copy');
                    finish();
                } catch (error) {
                    // Kopieren nicht möglich, der Wert steht daneben zum Markieren
                }
                document.body.removeChild(field);
            });
        });
    });
})();

// Kopfkästchen einer Tabelle: schaltet alle Kästchen derselben Gruppe mit.
// Nur Bequemlichkeit — ohne JavaScript hakt man eben einzeln an.
(function () {
    document.addEventListener('change', function (ereignis) {
        var kopf = ereignis.target.closest('[data-sv-toggle-all]');
        if (!kopf) {
            return;
        }

        var tabelle = kopf.closest('table');
        if (!tabelle) {
            return;
        }

        var gruppe = kopf.getAttribute('data-sv-toggle-all');
        var kaestchen = tabelle.querySelectorAll(
            'tbody input[type="checkbox"][name^="' + gruppe + '["]'
        );

        Array.prototype.forEach.call(kaestchen, function (feld) {
            feld.checked = kopf.checked;
        });
    });
})();

// Rückfrage vor einer Aktion, die sich nicht zurücknehmen lässt.
//
// Früher stand das als onsubmit direkt im Formular. Das kostete zwei Dinge:
// die Inhaltsregel (CSP) muss eingebettete Handler sonst erlauben, und ein
// Apostroph in einer Übersetzung zerlegte den Aufruf. Beides ist mit einem
// Attribut und einem Zuhörer erledigt.
(function () {
    document.addEventListener('submit', function (ereignis) {
        var formular = ereignis.target;
        if (!formular || typeof formular.getAttribute !== 'function') {
            return;
        }

        // Auch am auslösenden Knopf: ein Formular mit mehreren Knöpfen fragt
        // nur bei dem nach, der etwas löscht.
        var knopf = ereignis.submitter;
        var frage = (knopf && knopf.getAttribute('data-sv-confirm')) || formular.getAttribute('data-sv-confirm');
        if (frage && !window.confirm(frage)) {
            ereignis.preventDefault();
            ereignis.stopPropagation();
        }
    }, true);

    // Knöpfe, die in einer aufklappbaren Zeile liegen, sollen diese nicht
    // auf- oder zuklappen. Ohne das öffnet jeder Klick auf "phpMyAdmin"
    // nebenbei die Zeile.
    document.addEventListener('click', function (ereignis) {
        if (ereignis.target.closest && ereignis.target.closest('[data-sv-stop]')) {
            ereignis.stopPropagation();
        }
    });

    // Verbindungsdaten in der Zeile zeigen, statt auf eine eigene Seite zu
    // führen. Ohne JavaScript bleibt das Formular, was es ist: ein POST auf
    // die alte Seite. Deshalb wird hier abgefangen und nicht ersetzt.
    //
    // Abgerufen wird erst auf Klick. Die Passwörter stehen damit nicht in
    // jeder ausgelieferten Seite, sondern nur dort, wo jemand danach fragt.
    document.addEventListener('submit', function (ereignis) {
        var formular = ereignis.target;
        if (!formular || !formular.getAttribute || !formular.getAttribute('data-sv-connection')) {
            return;
        }

        var ziel = document.getElementById(formular.getAttribute('data-sv-connection-target'));
        if (!ziel || !window.fetch) {
            return;
        }

        ereignis.preventDefault();

        if (!ziel.hidden) {
            ziel.hidden = true;
            ziel.textContent = '';
            return;
        }

        var merkmal = formular.querySelector('[name="_token"]');
        var daten = new FormData();
        daten.append('_token', merkmal ? merkmal.value : '');

        ziel.hidden = false;
        ziel.textContent = '…';

        fetch(formular.getAttribute('data-sv-connection'), {
            method: 'POST',
            body: daten,
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
        })
            .then(function (antwort) {
                if (!antwort.ok) { throw new Error('http'); }
                return antwort.json();
            })
            .then(function (werte) { zeichneVerbindung(ziel, werte); })
            .catch(function () {
                ziel.textContent = formular.getAttribute('data-sv-connection-error') || 'Fehler';
            });
    });

    // Aufbau von Hand, nicht über innerHTML: die Werte kommen aus der
    // Datenbank und haben in keinem Markup etwas zu suchen.
    function zeichneVerbindung(ziel, werte) {
        ziel.textContent = '';

        var kasten = document.createElement('div');
        kasten.className = 'border rounded p-2 bg-body-tertiary';

        var liste = document.createElement('dl');
        liste.className = 'row row-cols-1 row-cols-md-2 g-2 mb-0 small';

        (werte.fields || []).forEach(function (feld) {
            var spalte = document.createElement('div');
            spalte.className = 'col d-flex align-items-center gap-2';

            var name = document.createElement('dt');
            name.className = 'text-secondary fw-normal';
            name.style.minWidth = '7rem';
            name.textContent = feld.label;

            var wert = document.createElement('dd');
            wert.className = 'sv-mono mb-0 text-break flex-grow-1';
            wert.textContent = feld.value;

            var knopf = document.createElement('button');
            knopf.type = 'button';
            knopf.className = 'btn btn-sm sv-chip';
            knopf.textContent = werte.copy_label || 'Kopieren';
            knopf.setAttribute('data-sv-copy', feld.value);
            knopf.setAttribute('data-sv-copied', werte.copied_label || 'OK');
            knopf.addEventListener('click', function () {
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(feld.value).then(function () {
                        var vorher = knopf.textContent;
                        knopf.textContent = werte.copied_label || 'OK';
                        window.setTimeout(function () { knopf.textContent = vorher; }, 1500);
                    }, function () {});
                }
            });

            spalte.appendChild(name);
            spalte.appendChild(wert);
            spalte.appendChild(knopf);
            liste.appendChild(spalte);
        });

        kasten.appendChild(liste);

        if (werte.grants && werte.grants.length) {
            var rechte = document.createElement('p');
            rechte.className = 'small text-secondary mt-2 mb-0';
            rechte.textContent = (werte.grants_label || '') + ' ' + werte.grants.join(' · ');
            kasten.appendChild(rechte);
        }

        ziel.appendChild(kasten);
    }
})();

// Umfang der Serveraktualisierung: nur dieser Server oder der ganze Verbund.
//
// Der Umschalter steht neben den beiden Knöpfen, der Wert muss aber in dem
// Formular landen, das abgeschickt wird. Beim Umschalten wandert er deshalb
// in alle versteckten Felder. Ohne JavaScript bleibt es bei "local" — dem
// Wert, der schon im Markup steht; der ganze Verbund lässt sich dann nicht
// auf einmal anstoßen, aber der eigene Server sehr wohl.
(function () {
    document.addEventListener('change', function (ereignis) {
        var schalter = ereignis.target.closest('[data-sv-scope]');
        if (!schalter || !schalter.checked) { return; }

        document.querySelectorAll('[data-sv-scope-target]').forEach(function (feld) {
            feld.value = schalter.value;
        });
    });
})();

// „Alle auswählen" in Tabellen mit Häkchen (WordPress-Übersicht). Der Wert
// von data-sv-check-all ist der Name der Häkchen; gesperrte bleiben aus.
(function () {
    document.addEventListener('change', function (ereignis) {
        var alle = ereignis.target.closest('[data-sv-check-all]');
        if (!alle) { return; }

        var name = alle.getAttribute('data-sv-check-all');
        document.querySelectorAll('input[type="checkbox"]').forEach(function (feld) {
            if (feld.name === name && !feld.disabled) { feld.checked = alle.checked; }
        });
    });
})();

// Seitenleiste: Wechselt der Bereich der Webseite, klappt seine Gruppe auf.
// Nach dem Speichern führt das Panel zurück auf /websites/4#sv-cron: den Bereich öffnen, in dem das Ziel liegt
(function () {
    var oeffnen = function () {
        var ziel = /^#[\w-]+$/.test(window.location.hash) ? document.querySelector(window.location.hash) : null;
        var bereich = ziel && ziel.closest('.tab-pane');
        if (!bereich) { return; }
        var reiter = document.querySelector('[data-bs-toggle="tab"][data-bs-target="#' + bereich.id + '"]');
        if (reiter && !bereich.classList.contains('active')) { window.bootstrap.Tab.getOrCreateInstance(reiter).show(); }
        if (ziel !== bereich) { ziel.scrollIntoView(); } else { window.scrollTo(0, 0); }
    };
    document.addEventListener('DOMContentLoaded', oeffnen);
    window.addEventListener('hashchange', oeffnen);
}());

// Lange Listen beim Tippen kürzen: data-sv-filter nennt die Einträge, leere Gruppen verschwinden mit
document.addEventListener('input', function (ereignis) {
    var feld = ereignis.target.closest('[data-sv-filter]');
    if (!feld) { return; }
    var worte = feld.value.toLowerCase().split(/\s+/).filter(Boolean);
    document.querySelectorAll(feld.getAttribute('data-sv-filter')).forEach(function (e) {
        var text = e.textContent.toLowerCase();
        e.classList.toggle('d-none', !worte.every(function (w) { return text.indexOf(w) !== -1; }));
    });
    document.querySelectorAll('[data-sv-filter-group]').forEach(function (g) {
        g.classList.toggle('d-none', g.querySelector(feld.getAttribute('data-sv-filter') + ':not(.d-none)') === null);
    });
});

// Was seitlich oder nach unten scrollt, muss auch mit der Tastatur erreichbar sein
(function () {
    var pruefen = function () {
        document.querySelectorAll('pre, .table-responsive').forEach(function (e) {
            if ((e.scrollWidth > e.clientWidth || e.scrollHeight > e.clientHeight) && !e.hasAttribute('tabindex')) { e.setAttribute('tabindex', '0'); }
        });
    };
    window.addEventListener('load', pruefen);
    window.addEventListener('resize', pruefen);
}());

document.addEventListener('shown.bs.tab', function (ereignis) {
    var gruppe = ereignis.target.closest('.sv-subnav-group');
    if (gruppe) { gruppe.open = true; }
});

// Themes anpassen: Das Farbfeld gilt nur mit „Eigene Farbe“, wer es benutzt, meint das.
document.addEventListener('input', function (ereignis) {
    var haken = ereignis.target.closest('[data-sv-sets]');
    if (haken) { document.getElementById(haken.getAttribute('data-sv-sets')).checked = true; }
});

// Suche in den Einstellungen: filtert beim Tippen, was die Seite schon mitbringt.
(function () {
    var form = document.querySelector('[data-sv-settings-search]');
    if (!form) { return; }

    var feld = form.querySelector('input');
    var liste = document.getElementById('sv-settings-found');
    var leer = document.getElementById('sv-settings-none');
    var treffer = [];
    // Wie SettingsSearch::plain()
    var schlicht = function (text) {
        return text.toLowerCase().replace(/ß/g, 'ss').replace(/œ/g, 'oe').normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/-/g, '').replace(/’/g, "'");
    };
    var suchen = function () {
        var worte = schlicht(feld.value).split(/\s+/).filter(Boolean);
        var alle = Array.from(liste.querySelectorAll('a'));
        treffer = worte.length === 0 ? [] : alle.filter(function (a) {
            return worte.every(function (w) { return a.getAttribute('data-words').indexOf(w) !== -1; });
        });
        var imTitel = function (a) { return worte.every(function (w) { return a.getAttribute('data-title').indexOf(w) !== -1; }) ? 0 : 1; };
        treffer.sort(function (a, b) { return imTitel(a) - imTitel(b); });
        alle.forEach(function (a) { a.classList.add('d-none'); a.classList.remove('d-flex'); });
        treffer.forEach(function (a) { a.classList.add('d-flex'); a.classList.remove('d-none'); liste.querySelector('.list-group').insertBefore(a, leer); });
        leer.hidden = treffer.length > 0;
        liste.hidden = worte.length === 0;
        document.getElementById('sv-settings-all').hidden = worte.length > 0;
    };
    feld.addEventListener('input', suchen);
    // Auch nach „Zurück“, wenn der Browser das Feld wieder füllt
    window.addEventListener('pageshow', function () { if (feld.value !== '') { suchen(); } });
    form.addEventListener('submit', function (ereignis) {
        ereignis.preventDefault();
        if (treffer.length > 0) { window.location.href = treffer[0].href; }
    });
})();
