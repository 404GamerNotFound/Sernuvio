// Geht jede Seite durch, die sich über Links erreichen lässt: Fehler, Breite auf dem Handy, doppelte Kennungen, tote Verweise, Bedienbarkeit.
const { test, expect } = require('@playwright/test');
const { AxeBuilder } = require('@axe-core/playwright');
const { anmelden, sammeln, verteilt, bericht } = require('./helfer');

const START = { admin: ['/'], kunde: ['/'], '': ['/login', '/password/forgot'] };

/** Zu schwache Schrift nach Farben zusammengefasst, alles andere nach dem Element. */
function axeText(v, n) {
    const f = v.id === 'color-contrast' && n.any[0] ? n.any[0].data : null;

    return f ? `Schrift zu schwach: ${f.fgColor} auf ${f.bgColor} (${f.contrastRatio}, nötig ${f.expectedContrastRatio}), etwa ${n.html.replace(/\s+/g, ' ').match(/class="[^"]*"/) || n.target}`
        : `Bedienbarkeit ${v.id}: ${n.html.replace(/\s+/g, ' ').slice(0, 130)}`;
}

/** Läuft im Browser: was an der fertigen Seite nicht stimmt. */
function untersuchen() {
    const funde = [];
    const wer = (e) => e.tagName.toLowerCase() + (e.id ? '#' + e.id : '') + [...e.classList].slice(0, 3).map((k) => '.' + k).join('');
    const ids = new Map();
    document.querySelectorAll('[id]').forEach((e) => ids.set(e.id, (ids.get(e.id) || 0) + 1));
    ids.forEach((n, id) => { if (n > 1) { funde.push(`Kennung doppelt: #${id}`); } });
    document.querySelectorAll('label[for]').forEach((e) => { if (!ids.has(e.htmlFor)) { funde.push(`Beschriftung ohne Feld: for="${e.htmlFor}"`); } });
    document.querySelectorAll('[data-bs-target], [data-bs-toggle][href^="#"]').forEach((e) => {
        const ziel = e.getAttribute('data-bs-target') || e.getAttribute('href');
        if (ziel.startsWith('#') && ziel.length > 1 && !document.querySelector(ziel)) { funde.push(`Knopf ohne Ziel: ${ziel}`); }
    });
    document.querySelectorAll('a[href^="#"]:not([data-bs-toggle])').forEach((e) => {
        const ziel = e.getAttribute('href').slice(1);
        if (ziel !== '' && !ids.has(ziel)) { funde.push(`Sprungziel fehlt: #${ziel}`); }
    });
    // Klassen nach Art von Bootstrap, die es nicht gibt: Dann fehlt eine Gestaltung, ohne dass etwas meckert
    const regeln = [...document.styleSheets].flatMap((b) => [...b.cssRules]).map((r) => r.cssText).join('\n');
    const bekannt = new Set([...regeln.matchAll(/\.([a-zA-Z][\w-]*)/g)].map((m) => m[1]));
    new Set([...document.querySelectorAll('[class]')].flatMap((e) => [...e.classList])).forEach((k) => {
        if (/^(text|bg|border|min|max|btn|badge|d|m[tbesxy]?|p[tbesxy]?|gap|flex|align|justify|[wh]|rounded|fw|fs|col|overflow|position|opacity|shadow|link|alert|table|order|sticky)-/.test(k) && !bekannt.has(k)) { funde.push(`Klasse gibt es nicht: ${k}`); }
    });
    // Texte ohne Übersetzung zeigen ihren Schlüssel, vergessene Werte ihren Platzhalter
    const gang = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    while (gang.nextNode()) {
        const e = gang.currentNode.parentElement, text = gang.currentNode.data.trim();
        if (!e || e.closest('script, style, code, pre, textarea, .sv-mono, .font-monospace, option')) { continue; }
        if (/^[a-z_]{2,20}(\.[a-z0-9_]{2,}){1,4}$/.test(text) && text.includes('_')) { funde.push(`Schlüssel statt Text: ${text}`); }
        const platz = text.match(/(?:^|\s)(:[a-z]{3,})(?=\s|$|[.,])/);
        if (platz) { funde.push(`Platzhalter nicht ersetzt: ${platz[1]} in „${text.slice(0, 60)}“`); }
    }
    // Breiter als der Bildschirm: nennt den ersten Schuldigen, der nicht selbst scrollt
    const breite = document.documentElement.clientWidth;
    if (document.documentElement.scrollWidth > breite + 1) {
        const scrollt = (e) => { for (let p = e.parentElement; p && p !== document.body; p = p.parentElement) { if (/auto|scroll|hidden|clip/.test(getComputedStyle(p).overflowX)) { return true; } } return false; };
        const schuld = [...document.body.querySelectorAll('*')].filter((e) => e.getBoundingClientRect().right > breite + 1 && !scrollt(e) && getComputedStyle(e).position !== 'fixed');
        const e = schuld.filter((x) => !schuld.some((y) => y !== x && x.contains(y)))[0];
        funde.push(`Seite ist breiter als der Bildschirm (${document.documentElement.scrollWidth} statt ${breite}): ${e ? wer(e) + ' „' + (e.textContent || e.value || '').trim().slice(0, 40) + '“' : '?'}`);
        window.uiSchuld = [...document.body.querySelectorAll('*')].filter((x) => x.getBoundingClientRect().right > breite + 1).map(wer);
    }

    return funde;
}

for (const rolle of ['admin', 'kunde', '']) {
    for (const [ansicht, optionen] of [
        ['Rechner, hell', { viewport: { width: 1280, height: 900 }, colorScheme: 'light' }],
        ['Handy, dunkel', { viewport: { width: 375, height: 800 }, colorScheme: 'dark', hasTouch: true }],
    ]) {
        test(`Seiten: ${rolle || 'ohne Anmeldung'}, ${ansicht}`, async ({ browser, baseURL }) => {
            const o = { ...optionen, baseURL, locale: 'de-DE', timezoneId: 'Europe/Berlin' };
            const context = await browser.newContext(o);
            if (rolle) { await anmelden(await context.newPage(), rolle); }
            const { seiten, funde: tot } = await sammeln(context.request, START[rolle], 2);
            await context.close();
            const funde = tot.map((t) => ({ pfad: t.split(': ')[0], text: t.slice(t.indexOf(': ') + 2) }));
            await verteilt(browser, o, rolle, seiten, async (page, pfad, wache) => {
                const merken = (text) => funde.push({ pfad, text });
                try {
                    await page.goto(pfad, { waitUntil: 'load' });
                    (await page.evaluate(untersuchen)).forEach(merken);
                    // Reiter in Klappgruppen kennt ARIA nicht; die Bereiche der Webseite bleiben trotzdem mit Tastatur bedienbar
                    const axe = await new AxeBuilder({ page }).disableRules(['aria-required-children', 'aria-required-parent']).withTags(['wcag2a', 'wcag2aa']).analyze();
                    axe.violations.filter((v) => ['serious', 'critical'].includes(v.impact)).forEach((v) => v.nodes.forEach((n) => merken(axeText(v, n))));
                } catch (fehler) {
                    merken('Test: ' + fehler.message.split('\n')[0]);
                }
                wache.nehmen().forEach(merken);
            });
            console.log(`${seiten.length} Seiten geprüft`);
            const beispiele = new Map(funde.filter((f) => f.text.includes(', etwa ')).map((f) => f.text.split(', etwa ')));
            beispiele.forEach((wo, was) => console.log(`${was}: ${wo}`));
            expect(bericht(funde.map((f) => ({ ...f, text: f.text.replace(/, etwa .*$/, '') }))).join('\n'), `${seiten.length} Seiten`).toBe('');
        });
    }
}
