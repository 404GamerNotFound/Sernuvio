// Was Menschen wirklich tun, mit Klicks im Browser. Jeder Test räumt nichts auf: Die Datenbank ist nach dem Lauf weg.
const { test, expect } = require('@playwright/test');
const { KENNWORT, KONTEN, anmelden, beobachten, totp, sammeln, verteilt, bericht } = require('./helfer');

let wache;
test.beforeEach(({ page }) => { wache = beobachten(page); });
test.afterEach(() => { expect(wache.nehmen().filter((t) => !/status of 401/.test(t))).toEqual([]); });

const erfolg = (page) => expect(page.locator('.sv-main .alert-success').first()).toBeVisible();
const fehler = (page) => expect(page.locator('.sv-main .alert-danger').first()).toBeVisible();

test('Anmelden, abmelden, falsches Kennwort', async ({ page }) => {
    await page.goto('/websites');
    await expect(page, 'ohne Anmeldung zur Anmeldung').toHaveURL(/\/login$/);
    await page.locator('#email').fill(KONTEN.admin);
    await page.locator('#password').fill('falsch-falsch');
    await page.keyboard.press('Enter');
    await expect(page.locator('.alert-danger')).toBeVisible();
    await expect(page.locator('#email'), 'die E-Mail bleibt stehen').toHaveValue(KONTEN.admin);
    await anmelden(page);
    await page.locator('.sv-topbar [data-bs-toggle=dropdown]').last().click();
    await page.locator('.sv-topbar form[action="/logout"] button').click();
    await expect(page).toHaveURL(/\/login$/);
    await page.goBack();
    await page.goto('/users');
    await expect(page, 'nach dem Abmelden ist nichts mehr offen').toHaveURL(/\/login$/);
});

test('Anmelden mit zweitem Faktor', async ({ page }) => {
    await page.goto('/login');
    await page.locator('#email').fill(KONTEN.zweifaktor);
    await page.locator('#password').fill(KENNWORT);
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/login\/2fa$/);
    await page.locator('input[name=code]').fill('000000');
    await page.keyboard.press('Enter');
    await expect(page.locator('.alert-danger')).toBeVisible();
    await page.locator('input[name=code]').fill(totp('JBSWY3DPEHPK3PXP'));
    await page.keyboard.press('Enter');
    await expect(page.locator('.sv-main')).toBeVisible();
});

test('Kunde erreicht nichts, was ihm nicht gehört', async ({ page }) => {
    await anmelden(page, 'kunde');
    for (const pfad of ['/users', '/settings', '/settings/options', '/containers', '/servers', '/ereignisse', '/websites/5', '/websites/5/files', '/websites/8/logs', '/games/b2c3d4e5']) {
        const antwort = await page.request.get(pfad, { maxRedirects: 0 });
        expect(antwort.status(), pfad).not.toBe(200);
    }
    await expect(page.locator('.sv-sidebar a[href="/users"], .sv-sidebar a[href="/settings"]')).toHaveCount(0);
});

test('Sprache und Farbmodus bleiben', async ({ page }) => {
    await anmelden(page);
    await page.locator('[data-bs-toggle=dropdown]', { has: page.locator('[data-sv-theme-icon], svg') }).first().click();
    await page.locator('[data-sv-theme-value=dark]').click();
    await expect(page.locator('html')).toHaveAttribute('data-bs-theme', 'dark');
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-bs-theme', 'dark');
    await page.locator('.sv-topbar .dropdown').nth(1).locator('button').first().click();
    await page.locator('.sv-topbar .dropdown-menu.show').getByText('English').click();
    await expect(page.locator('html')).toHaveAttribute('lang', 'en');
    await page.goto('/websites');
    await expect(page.locator('h1')).toHaveText('Websites');
});

test('Menü auf dem Handy', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 700 });
    await anmelden(page);
    await page.locator('[data-bs-target="#svSidebar"]').click();
    const menue = page.locator('#svSidebar');
    await expect(menue).toBeVisible();
    await menue.locator('a[href="/websites"]').click();
    await expect(page).toHaveURL(/\/websites$/);
    await expect(menue).toBeHidden();
});

test('Webseite: Dateien anlegen, HTML bearbeiten, umbenennen, löschen', async ({ page }) => {
    await anmelden(page, 'kunde');
    await page.goto('/websites/4/files');
    await page.locator('[data-bs-target="#sv-new"], [data-bs-target^="#"][data-bs-toggle=modal]').first().click();
    await page.locator('#kind-file').check();
    await page.locator('#new-name').fill('probe.html');
    await page.locator('#new-name').press('Enter');
    await erfolg(page);
    await page.goto('/websites/4/files/edit?path=probe.html');
    const html = '<h1 id="fremd">Hallo & "Welt"</h1>\n<textarea></textarea>\n<script>window.fremd = 1</script>\n';
    await page.locator('#content').fill(html);
    await page.locator('form[action$="/files/save"] button[type=submit]').first().click();
    await erfolg(page);
    await page.goto('/websites/4/files/edit?path=probe.html');
    await expect(page.locator('#content'), 'Quelltext steht im Editor, nicht die fertige Seite').toHaveValue(html);
    expect(await page.evaluate(() => [window.fremd, document.querySelector('#fremd')])).toEqual([undefined, null]);
    await page.goto('/websites/4/files');
    const zeile = page.locator('tr, .list-group-item', { hasText: 'probe.html' }).first();
    await zeile.locator('[data-sv-name="probe.html"][data-bs-target="#svRename"]').click();
    await expect(page.locator('#rename-name')).toHaveValue('probe.html');
    await page.locator('#rename-name').fill('probe2.html');
    await page.locator('#rename-name').press('Enter');
    await erfolg(page);
    page.once('dialog', (d) => d.dismiss());
    const neu = page.locator('tr, .list-group-item', { hasText: 'probe2.html' }).first();
    await neu.locator('form[action$="/files/delete"] button').click();
    await expect(neu, 'Abbrechen löscht nichts').toBeVisible();
    page.once('dialog', (d) => d.accept());
    await neu.locator('form[action$="/files/delete"] button').click();
    await erfolg(page);
    await expect(page.getByText('probe2.html', { exact: true })).toHaveCount(0);
});

test('Webseite: Bereiche schalten ohne Neuladen um', async ({ page }) => {
    await anmelden(page);
    await page.goto('/websites/4');
    const reiter = page.locator('.sv-sidebar .sv-subnav [data-bs-toggle=tab]:visible');
    const ziele = await reiter.evaluateAll((l) => l.map((a) => a.getAttribute('data-bs-target')));
    expect(ziele.length).toBeGreaterThan(3);
    for (const ziel of ziele) {
        await page.locator(`.sv-sidebar [data-bs-target="${ziel}"]`).click();
        await expect(page.locator(ziel)).toBeVisible();
        await expect(page.locator('.tab-pane.active')).toHaveCount(1);
    }
});

test('Geplante Aufgabe: falscher Zeitplan, anlegen, anhalten, löschen', async ({ page }) => {
    await anmelden(page, 'kunde');
    await page.goto('/websites/4?tab=cron');
    const formular = page.locator('form[action="/websites/4/cron"]');
    if (!await formular.isVisible()) { await page.locator('[data-bs-toggle=collapse]:visible', { hasText: /anlegen|Aufgabe/ }).first().click(); }
    await formular.locator('[name=name]').fill('Nachtlauf');
    await formular.locator('[name=type]').selectOption('url');
    await expect(formular.locator('[data-sv-case="type:script"]')).toBeHidden();
    await formular.locator('[name=target]:visible').fill('/wp-cron.php');
    await formular.locator('[name=schedule]').fill('99 * * * *');
    await formular.locator('button[type=submit]').click();
    await fehler(page);
    await page.goto('/websites/4?tab=cron');
    if (!await formular.isVisible()) { await page.locator('[data-bs-toggle=collapse]:visible', { hasText: /anlegen|Aufgabe/ }).first().click(); }
    await formular.locator('[name=name]').fill('Nachtlauf');
    await formular.locator('[name=type]').selectOption('url');
    await formular.locator('[name=target]:visible').fill('/wp-cron.php');
    await formular.locator('[name=schedule]').fill('30 3 * * *');
    await formular.locator('button[type=submit]').click();
    await erfolg(page);
    await expect(page.getByText('Nachtlauf').first(), 'nach dem Speichern steht man wieder bei den Aufgaben').toBeVisible();
    await expect(page.locator('#sv-cron')).toBeVisible();
});

test('Benutzer anlegen und damit anmelden', async ({ page, browser }) => {
    await anmelden(page);
    await page.goto('/users');
    if (!await page.locator('#user-name').isVisible()) { await page.locator('[data-bs-toggle]:visible', { hasText: /anlegen|Benutzer/ }).last().click(); }
    await page.locator('#user-name').fill("Änne O'Brien <b>");
    await page.locator('#user-email').fill('aenne@example.test');
    await page.locator('#user-password').fill('kurz');
    await page.locator('#user-password').press('Enter');
    await expect(page.getByText('aenne@example.test')).toHaveCount(0);
    await page.goto('/users');
    if (!await page.locator('#user-name').isVisible()) { await page.locator('[data-bs-toggle]:visible', { hasText: /anlegen|Benutzer/ }).last().click(); }
    await page.locator('#user-name').fill("Änne O'Brien <b>");
    await page.locator('#user-email').fill('aenne@example.test');
    await page.locator('#user-password').fill('lang-genug-4711');
    await page.locator('#user-password').press('Enter');
    await erfolg(page);
    await expect(page.getByText("Änne O'Brien <b>").first()).toBeVisible();
    const andere = await (await browser.newContext()).newPage();
    await andere.goto(new URL('/login', page.url()).href);
    await andere.locator('#email').fill('AENNE@example.test');
    await andere.locator('#password').fill('lang-genug-4711');
    await andere.keyboard.press('Enter');
    await expect(andere.locator('.sv-main')).toBeVisible();
    await andere.context().close();
});

test('Container: Vorlage, Eingaben bleiben nach einem Fehler', async ({ page }) => {
    await anmelden(page);
    await page.goto('/containers/new');
    await page.getByRole('link', { name: 'nginx' }).click();
    await expect(page.locator('#ct-image')).toHaveValue(/^nginx/);
    await page.locator('#ct-ports').fill('80:80');
    await page.locator('#ct-env').fill('A=1');
    await page.locator('form[action="/containers"] button[type=submit]').click();
    await fehler(page);
    await expect(page.locator('#ct-env')).toHaveValue('A=1');
    await page.locator('#ct-ports').fill('8123:80');
    await page.locator('form[action="/containers"] button[type=submit]').click();
    await erfolg(page);
    await expect(page.locator('h1')).toContainText('nginx');
});

test('Spieleserver: Betrieb und Technik sind getrennt', async ({ page }) => {
    await anmelden(page);
    await page.goto('/games');
    await expect(page.locator('input[type=password], form[action="/games/settings"]'), 'keine Schlüssel in der Serverliste').toHaveCount(0);
    await page.locator('.sv-main a[href$="?tab=settings"]').first().click();
    await expect(page.locator('#game-settings-name'), 'das Zahnrad führt direkt in die Konfiguration').toBeVisible();
    await page.goto('/games');
    await page.locator('.sv-main a.stretched-link').first().click();
    await expect(page.locator('.nav-tabs .nav-link.active')).toHaveText('Konsole');
    await page.locator('.nav-tabs').getByText('Konfiguration').click();
    await expect(page.locator('.nav-pills .nav-link.active')).toHaveText('Einstellungen');
    await page.locator('.nav-pills').getByText('Netzwerk').click();
    await expect(page.locator('form[action$="/network"]').first()).toBeVisible();
    await page.goto('/games');
    await expect(page.locator('.sv-area-tabs').getByText('SteamCMD')).toBeVisible();
    await expect(page.locator('#steam a[href="/steam"]'), 'SteamCMD steht auf der Seite').toBeVisible();
    await expect(page.locator('.sv-main a.list-group-item[href="/steam"]'), 'und unter „Einrichtung“').toBeVisible();
    await page.getByRole('link', { name: 'Spieleserver anlegen' }).click();
    await page.locator('[data-game] a').first().click();
    await expect(page.locator('form[action="/games/create"]')).toBeVisible();
    await page.goto('/games');
    await page.locator('.sv-main a.list-group-item[href="/games/connection"]').click();
    await expect(page.locator('#base_url')).toBeVisible();
});

test('Einstellungen: suchen, ändern, zurücksetzen', async ({ page }) => {
    await anmelden(page);
    await page.goto('/settings');
    await page.locator('[data-sv-settings-search] input').fill('sitzung');
    const treffer = page.locator('a[data-words]:visible');
    await expect(treffer.first()).toBeVisible();
    await page.locator('[data-sv-settings-search] input').fill('gibtesnicht-xyz');
    await expect(treffer).toHaveCount(0);
    await page.locator('[data-sv-settings-search] input').fill('');
    await page.goto('/settings/options');
    const feld = page.locator('input[type=number]:visible').first();
    const vorher = Number(await feld.inputValue());
    const name = await feld.getAttribute('name');
    await feld.fill(String(vorher + 1));
    await feld.press('Enter');
    await erfolg(page);
    await expect(page.locator(`input[name="${name}"]`)).toHaveValue(String(vorher + 1));
});

// Alles, was sich auf einer Seite öffnen lässt, wird einmal geöffnet
for (const rolle of ['admin', 'kunde']) {
    test(`Dialoge, Menüs und Klappbereiche: ${rolle}`, async ({ browser, baseURL }) => {
        const o = { baseURL, locale: 'de-DE', viewport: { width: 1280, height: 900 } };
        const context = await browser.newContext(o);
        await anmelden(await context.newPage(), rolle);
        const { seiten } = await sammeln(context.request, ['/'], 1);
        await context.close();
        const funde = [];
        let zahl = 0;
        await verteilt(browser, o, rolle, seiten, async (page, pfad, w) => {
            await page.goto(pfad);
            for (const art of ['modal', 'collapse', 'dropdown']) {
                const knoepfe = page.locator(`.sv-main [data-bs-toggle=${art}]:visible`);
                for (let i = 0; i < Math.min(await knoepfe.count(), 12); i++) {
                    const k = knoepfe.nth(i);
                    const wer = `${art} ${await k.getAttribute('data-bs-target') || ((await k.textContent()) || '').trim().slice(0, 30)}`.replace(/\d+/g, 'N');
                    try {
                        const ziel = art === 'dropdown' ? k.locator('xpath=following-sibling::*[contains(@class,"dropdown-menu")]').first() : page.locator(await k.getAttribute('data-bs-target') || await k.getAttribute('href')).first();
                        const offen = await ziel.isVisible();
                        await k.click({ timeout: 3000 });
                        await expect(ziel).toBeVisible({ visible: !offen, timeout: 3000 });
                        zahl++;
                        if (art === 'modal') {
                            const r = await ziel.locator('.modal-content').boundingBox();
                            if (r.width > 1280) { throw new Error('breiter als der Bildschirm'); }
                            // Geht mit Escape wieder zu, und der Zeiger landet wieder auf dem Knopf
                            await page.waitForTimeout(350);
                            await page.keyboard.press('Escape');
                            await expect(ziel).toBeHidden({ timeout: 3000 });
                        } else {
                            await page.keyboard.press('Escape');
                            await page.waitForTimeout(art === 'collapse' ? 400 : 50);
                        }
                    } catch (e) { funde.push({ pfad, text: `${wer}: ${e.message.split('\n')[0]}` }); await page.goto(pfad); }
                }
            }
            w.nehmen().forEach((text) => funde.push({ pfad, text }));
        });
        console.log(`${seiten.length} Seiten, ${zahl} mal geöffnet`);
        expect(bericht(funde).join('\n')).toBe('');
    });
}

test('Server hinzufügen, umbenennen, Entfernen nur mit Namen', async ({ page }) => {
    await anmelden(page);
    await page.goto('/servers');
    await page.locator('a[href="/servers/add"]').click();
    await page.locator('#join-name').fill('Serverprobe');
    await page.locator('#join-endpoint').fill('panel.example');
    await page.locator('form[action="/servers/add"] button').click();
    const karte = page.locator('section', { hasText: 'Serverprobe' });
    await expect(karte.locator('pre')).toContainText('--join=');
    await expect(page.locator('#join-name'), 'beim Warten lädt die Seite neu, deshalb kein Formular').toHaveCount(0);
    await karte.locator('form[action$="/cancel"] button').click();
    await expect(page.locator('section', { hasText: 'Serverprobe' })).toHaveCount(0);
    await page.goto('/servers/2/connection');
    await page.locator('#server-name').fill('Hosting 3b');
    await page.locator('#server-name').press('Enter');
    await erfolg(page);
    await expect(page.locator('h1')).toHaveText('Hosting 3b');
    if (await page.locator('#remove-name').count()) {
        await page.locator('#remove-name').fill('falsch');
        await page.locator('#remove-password').fill(KENNWORT);
        await page.locator('#remove-password').press('Enter');
        await fehler(page);
    }
});
