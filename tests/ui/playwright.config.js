// Oberflächentests, siehe docs/ui-tests.md
const { defineConfig } = require('@playwright/test');

// Jede Gruppe hat ihr eigenes Panel: Was die Formulare anrichten, sollen die anderen nicht sehen.
const gruppen = { seiten: 8141, ablauf: 8142, formulare: 8143 };

module.exports = defineConfig({
    testDir: __dirname,
    timeout: 240000,
    workers: process.env.CI ? 2 : 4,
    forbidOnly: !!process.env.CI,
    reporter: process.env.CI ? [['list'], ['github'], ['html', { open: 'never' }]] : [['list'], ['html', { open: 'never' }]],
    use: {
        // Auf dem eigenen Rechner das installierte Chrome, auf GitHub das Chromium von Playwright
        channel: process.env.CI ? undefined : 'chrome',
        locale: 'de-DE',
        timezoneId: 'Europe/Berlin',
        actionTimeout: 10000,
        screenshot: 'only-on-failure',
        trace: process.env.CI ? 'retain-on-failure' : 'off',
    },
    projects: Object.entries(gruppen).map(([name, port]) => ({
        name,
        testMatch: name + '.spec.js',
        use: { baseURL: `http://127.0.0.1:${port}` },
    })),
    webServer: Object.values(gruppen).map((port) => ({
        command: `exec php ${JSON.stringify(__dirname + '/server.php')} ${port}`,
        url: `http://127.0.0.1:${port}/login`,
        timeout: 60000,
        reuseExistingServer: false,
        gracefulShutdown: { signal: 'SIGTERM', timeout: 5000 },
        stderr: 'ignore',
    })),
});
