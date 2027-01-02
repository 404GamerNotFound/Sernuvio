// Schickt jedes Formular ab, das sich finden lässt: bösartig, leer und wie vorbelegt. Erwartet wird nie Erfolg, sondern dass das Panel
// ordentlich antwortet: kein Fehler von PHP, kein 500 und danach nirgends eingeschleustes HTML.
const { test, expect } = require('@playwright/test');
const { anmelden, sammeln, muster, verteilt, bericht } = require('./helfer');

// Was die Sitzung beendet, das eigene Konto aussperrt oder in ein anderes Konto wechselt
const NICHT = /^\/(logout|language|acting|account\/(password|email|sessions|2fa)|settings\/(system\/)?security|users\/1\/|login)/;
const MARKE = '"><i data-ui-fremd></i>\'<script>window.uiFremd=1</script>';

test.describe.configure({ mode: 'serial' });

for (const rolle of ['kunde', 'admin']) {
    test(`Formulare: ${rolle}`, async ({ browser, baseURL }) => {
        const o = { baseURL, locale: 'de-DE' };
        const funde = [];
        const context = await browser.newContext(o);
        await anmelden(await context.newPage(), rolle);
        const { seiten } = await sammeln(context.request, ['/'], 1);
        const formulare = new Map();
        await verteilt(browser, o, rolle, seiten, async (page, pfad) => {
            await page.goto(pfad, { waitUntil: 'domcontentloaded' });
            for (const f of await page.evaluate(() => [...document.forms].filter((x) => x.getAttribute('method') === 'post').map((x, i) => ({
                i: [...document.forms].indexOf(x), ziel: new URL(x.getAttribute('action') || location.pathname, location.href).pathname, felder: [...new Set([...x.elements].map((e) => e.name).filter(Boolean))].sort().join(),
                art: [...x.querySelectorAll('input[type=hidden][name=action]')].map((e) => e.value).join(),
            })))) {
                const kennung = muster(f.ziel) + ' ' + f.felder + ' ' + f.art;
                if (!NICHT.test(f.ziel) && !formulare.has(kennung)) { formulare.set(kennung, { ...f, pfad }); }
            }
        });
        for (const art of ['bösartig', 'leer', 'vorbelegt']) {
            await verteilt(browser, o, rolle, [...formulare.values()], async (page, f, wache) => {
                await page.goto(f.pfad, { waitUntil: 'domcontentloaded' });
                wache.nehmen();
                // Das Formular wird an seinem Ziel erkannt: Nach früheren Einsendungen kann sich die Seite verändert haben
                const status = await page.evaluate(async ({ f, art, MARKE }) => {
                    const form = [...document.forms].find((x) => new URL(x.getAttribute('action') || location.pathname, location.href).pathname === f.ziel && [...new Set([...x.elements].map((e) => e.name).filter(Boolean))].sort().join() === f.felder);
                    if (!form) { return 0; }
                    const daten = new FormData(form);
                    for (const e of form.elements) {
                        if (!e.name || e.name === '_token' || e.disabled || (e.type === 'hidden' && art !== 'bösartig')) { continue; }
                        if (e.type === 'file') { daten.set(e.name, new File(art === 'leer' ? [] : ['<b>x</b>'], art === 'leer' ? '' : 'x"<i data-ui-fremd>.txt')); continue; }
                        if (art === 'leer') { daten.set(e.name, ''); }
                        if (art === 'bösartig') {
                            if (e.type === 'checkbox' || e.type === 'radio') { if (!/\[\]$/.test(e.name)) { daten.set(e.name, MARKE); } continue; }
                            daten.set(e.name, e.type === 'number' ? '-99999999999999999999' : MARKE);
                        }
                    }
                    try {
                        return (await fetch(form.getAttribute('action') || location.pathname, { method: 'POST', body: form.getAttribute('enctype') === 'multipart/form-data' ? daten : new URLSearchParams([...daten].filter(([, w]) => typeof w === 'string')) })).status;
                    } catch (fehler) { return String(fehler); }
                }, { f, art, MARKE });
                wache.nehmen().filter((t) => !/status of 4\d\d|Failed to fetch|Content Security Policy/.test(t)).forEach((text) => funde.push({ pfad: `${f.pfad} → ${f.ziel} (${art})`, text }));
                if (typeof status === 'string' || status >= 500) { funde.push({ pfad: `${f.pfad} → ${f.ziel} (${art})`, text: 'Antwort ' + status }); }
                // Meldungen mit dem eingegebenen Text erscheinen auf der nächsten Seite
                await page.goto('/account', { waitUntil: 'domcontentloaded' });
                if (await page.locator('[data-ui-fremd]').count() > 0) { funde.push({ pfad: `${f.pfad} → ${f.ziel} (${art})`, text: 'Eingeschleustes HTML in der Meldung' }); }
            });
        }
        const danach = await sammeln(context.request, ['/'], 2);
        await context.close();
        danach.funde.forEach((t) => funde.push({ pfad: 'danach', text: t }));
        await verteilt(browser, o, rolle, danach.seiten, async (page, pfad, wache) => {
            await page.goto(pfad, { waitUntil: 'domcontentloaded' });
            if (await page.evaluate(() => document.querySelector('[data-ui-fremd]') !== null || window.uiFremd === 1)) { funde.push({ pfad, text: 'Eingeschleustes HTML auf der Seite' }); }
            wache.nehmen().forEach((text) => funde.push({ pfad, text }));
        });
        console.log(`${formulare.size} Formulare, danach ${danach.seiten.length} Seiten geprüft`);
        expect(bericht(funde).join('\n')).toBe('');
    });
}
