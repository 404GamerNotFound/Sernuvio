// Gemeinsames der Oberflächentests
const { createHmac } = require('crypto');
const { expect } = require('@playwright/test');

const KENNWORT = 'oberflaeche-test';
const KONTEN = { admin: 'mira@example.test', kunde: 'post@cafe-morgenrot.example', zweifaktor: 'werkstatt@tischlerei-brandt.example' };

/** Was auf einer Seite nie vorkommen darf: Fehler von PHP, von JavaScript, der Inhaltsregel und fehlende Dateien. */
function beobachten(page) {
    const funde = [];
    page.on('response', (antwort) => {
        const url = new URL(antwort.url());
        const problem = antwort.headers()['x-ui-problem'];
        if (problem) { funde.push(`PHP bei ${url.pathname}: ` + JSON.parse(Buffer.from(problem, 'base64').toString()).join(' | ')); }
        if (antwort.status() >= 500) { funde.push(`${antwort.status()} bei ${url.pathname}`); }
    });
    page.on('pageerror', (fehler) => funde.push('JavaScript: ' + fehler.message));
    page.on('console', (zeile) => {
        // Vorschaubilder, die es nicht gibt, meldet der Browser ohne unser Zutun
        if (zeile.type() === 'error') { funde.push('Konsole: ' + zeile.text() + ' ' + (zeile.location().url || '').replace(/^https?:\/\/[^/]+/, '')); }
    });

    return { nehmen: () => funde.splice(0) };
}

async function anmelden(page, rolle = 'admin') {
    await page.goto('/login');
    await page.locator('#email').fill(KONTEN[rolle]);
    await page.locator('#password').fill(KENNWORT);
    await page.locator('form[action="/login"] button[type=submit]').click();
    await expect(page.locator('.sv-main')).toBeVisible();
}

/** Code einer Authenticator-App, RFC 6238. */
function totp(geheimnis, zeit = Date.now()) {
    const bits = [...geheimnis].map((z) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(z).toString(2).padStart(5, '0')).join('');
    const schluessel = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
    const zaehler = Buffer.alloc(8);
    zaehler.writeBigUInt64BE(BigInt(Math.floor(zeit / 30000)));
    const h = createHmac('sha1', schluessel).update(zaehler).digest();

    return String((h.readUInt32BE(h[19] & 15) & 0x7fffffff) % 1e6).padStart(6, '0');
}

/** Gleiche Seiten für andere Nummern: /websites/4/files und /websites/5/files haben dasselbe Muster. */
const muster = (pfad) => pfad.replace(/\/\d+(?=\/|$|\?)/g, '/N').replace(/=[^&]*/g, '=…');

/** Alle Seiten, die sich über Links erreichen lassen; je Muster höchstens `je`. */
const AUSLASSEN = /^\/(language|acting|logout|api|oauth|analytics|analytics-login|webmail|tools|list|p|cluster-login|login)(\/|$)|\/(download|export|zip|tail|rotated|status|output|journal|profile|screenshot|describe|dkim-status|return|abort)$|^\/websites\/\d+\/hosting\//;
async function sammeln(request, start, je) {
    const gesehen = new Map(), seiten = [], funde = [], schlange = [...start];
    const kennen = new Set(schlange);
    while (schlange.length > 0) {
        await Promise.all(schlange.splice(0, 6).map(async (pfad) => {
            const antwort = await request.get(pfad);
            const problem = antwort.headers()['x-ui-problem'];
            if (problem) { funde.push(`${pfad}: PHP ` + Buffer.from(problem, 'base64').toString()); }
            if (antwort.status() >= 400) { funde.push(`${pfad}: Link endet mit ${antwort.status()}`); return; }
            const html = await antwort.text();
            if (!html.includes('<html')) { return; }
            seiten.push(pfad);
            for (const [, roh] of html.matchAll(/<a\b[^>]*?\shref="([^"]*)"/g)) {
                const ziel = roh.replace(/&amp;/g, '&').replace(/&#0?39;/g, "'").split('#')[0];
                const voll = ziel.startsWith('?') ? pfad.split('?')[0] + ziel : ziel;
                if (!voll.startsWith('/') || voll.startsWith('//') || kennen.has(voll) || AUSLASSEN.test(voll.split('?')[0]) || /[?&](sort|dir|desc|seite|page|offset|q|refresh|fresh)=/.test(voll)) { continue; }
                const m = muster(voll);
                if ((gesehen.get(m) || 0) >= je) { continue; }
                gesehen.set(m, (gesehen.get(m) || 0) + 1);
                kennen.add(voll);
                schlange.push(voll);
            }
        }));
    }

    return { seiten: seiten.sort(), funde };
}

/** Mehrere Tabs nebeneinander, jeder mit eigener Sitzung (PHP arbeitet je Sitzung nur eine Anfrage zugleich ab). */
async function verteilt(browser, optionen, rolle, liste, arbeit, tabs = 5) {
    const rest = [...liste];
    await Promise.all(Array.from({ length: Math.min(tabs, rest.length) }, async () => {
        const context = await browser.newContext(optionen);
        const page = await context.newPage();
        const wache = beobachten(page);
        if (rolle) { await anmelden(page, rolle); }
        wache.nehmen();
        for (let pfad = rest.shift(); pfad !== undefined; pfad = rest.shift()) { await arbeit(page, pfad, wache); }
        await context.close();
    }));
}

/** Gleiche Funde auf vielen Seiten zu einer Zeile. */
function bericht(funde) {
    const nach = new Map();
    for (const { pfad, text } of funde) { nach.set(text, [...(nach.get(text) || []), pfad]); }

    return [...nach].sort((a, b) => b[1].length - a[1].length).map(([text, wo]) => `${text}\n      auf ${wo.length}: ${[...new Set(wo)].slice(0, 4).join('  ')}`);
}

module.exports = { KENNWORT, KONTEN, beobachten, anmelden, totp, muster, sammeln, verteilt, bericht };
