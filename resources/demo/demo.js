/**
 * Macht die echten Seiten zur Demo: Formulare und gesperrte Links zeigen einen Hinweis, Abrufe beantwortet die Seite
 * selbst. Nichts verlässt den Browser; die Inhaltsregel (CSP) sperrt Abrufe und Formulare zusätzlich.
 * Läuft vor den Skripten des Panels.
 */
(function () {
    'use strict';

    var message = document.getElementById('demo-message');
    var timer = null;

    function say(text, label) {
        if (!message) { return; }
        message.textContent = (label ? label + ' — ' : '') + text;
        message.classList.remove('d-none');
        window.clearTimeout(timer);
        timer = window.setTimeout(function () { message.classList.add('d-none'); }, 5000);
    }

    function simulated(form, button) {
        var modal = form && form.closest('.modal');
        if (modal && window.bootstrap) { window.bootstrap.Modal.getOrCreateInstance(modal).hide(); }
        say(message ? message.dataset.simulated : '', button ? button.textContent.trim().slice(0, 60) : '');
    }

    // Am Fenster, also nach den Rückfragen des Panels: Wer dort abbricht, bekommt auch hier keinen Hinweis
    window.addEventListener('submit', function (event) {
        var stopped = event.defaultPrevented;
        event.preventDefault();
        if (stopped) { return; }
        var go = event.target.getAttribute('data-demo-go');
        if (go && go.charAt(0) === '/' && go.charAt(1) !== '/') { window.location.assign(go); return; }
        simulated(event.target, event.submitter);
    });
    HTMLFormElement.prototype.submit = function () { simulated(this, null); };

    document.addEventListener('click', function (event) {
        var link = event.target.closest && event.target.closest('[data-demo-off]');
        if (link) {
            event.preventDefault();
            say(message ? message.dataset.off : '');
        }
    });

    // --- Antworten, die sonst der Server gäbe --------------------------------------------------------------------

    var answers = {};
    document.querySelectorAll('script[data-demo-answer]').forEach(function (element) {
        answers[element.getAttribute('data-demo-answer')] = element.textContent;
    });

    function json(data, status) {
        return Promise.resolve(new Response(typeof data === 'string' ? data : JSON.stringify(data), { status: status || 200, headers: { 'Content-Type': 'application/json' } }));
    }

    window.fetch = function (address, options) {
        var url = String(address);
        if (/\/(?:terminal|console)\/open$/.test(url)) { shell.start(url); return json({ token: 'demo' }); }
        if (url.indexOf('/terminal/demo/input') === 0) { shell.input(options.body.get('data')); return json({}); }
        if (url.indexOf('/terminal/demo/output') === 0) { return json(shell.output(Number(url.split('since=')[1]) || 0)); }
        if (url.indexOf('/terminal/demo/close') === 0) { shell.closed = true; return json({}); }
        var key = url.replace(/[?&]offset=(-?\d+)$/, '');
        if (answers[key]) {
            // Beim zweiten Mal hat ein Protokoll nichts Neues
            var data = JSON.parse(answers[key]);
            if (/offset=\d/.test(url)) { data.lines = []; }
            return json(data);
        }

        return json({ error: message ? message.dataset.simulated : '' }, 503);
    };
    window.XMLHttpRequest = undefined;
    window.WebSocket = undefined;

    /** Eine Shell, die keine ist: ein paar feste Antworten, sonst der Hinweis auf die Demo. */
    var shell = {
        out: '', line: '', closed: false, prompt: '$ ', files: '',
        start: function (url) {
            var site = url.indexOf('/websites/') === 0;
            this.out = '';
            this.line = '';
            this.closed = false;
            this.prompt = site ? '/site $ ' : (url.indexOf('/vms/') === 0 ? 'root@build-server:~# ' : 'sernuvio@server1:~$ ');
            this.home = site ? '/site' : (url.indexOf('/vms/') === 0 ? '/root' : '/opt/sernuvio');
            this.files = site ? 'package.json  public  server.js  src' : (url.indexOf('/vms/') === 0 ? 'backup.sh  notes.txt' : 'bin  config  lang  public  src  storage  templates');
            this.out = (message ? message.dataset.shell : '') + '\r\n\r\n' + this.prompt;
        },
        run: function (line) {
            var fixed = {
                '': '', help: 'help  ls  pwd  whoami  uptime  df  free  clear', ls: this.files, pwd: this.home, whoami: this.home === '/site' ? 'svs_48106afc77ed74f13a8d' : (this.home === '/root' ? 'root' : 'sernuvio'),
                uptime: ' 21:14:02 up 41 days,  3:12,  1 user,  load average: 0.62, 0.58, 0.55',
                df: 'Filesystem      Size  Used Avail Use% Mounted on\r\n/dev/sda1       447G  160G  288G  36% /',
                free: '               total        used        free   available\r\nMem:            15Gi       6.4Gi       4.9Gi       9.6Gi'
            };
            var name = line.trim().split(/\s+/)[0];
            if (name === 'clear') { return '\x1b[2J\x1b[H'; }
            var text = Object.prototype.hasOwnProperty.call(fixed, name) ? fixed[name] : (message ? message.dataset.shell : '');
            return text === '' ? '' : text + '\r\n';
        },
        input: function (data) {
            var typed = window.atob(data);
            for (var i = 0; i < typed.length; i++) {
                var c = typed.charAt(i);
                if (c === '\r') { this.out += '\r\n' + this.run(this.line) + this.prompt; this.line = ''; }
                else if (c === '\x7f') { if (this.line !== '') { this.line = this.line.slice(0, -1); this.out += '\b \b'; } }
                else if (c === '\x03') { this.out += '^C\r\n' + this.prompt; this.line = ''; }
                else if (c === '\x1b') { break; }
                else if (c >= ' ' && this.line.length < 200) { this.line += c; this.out += c; }
            }
        },
        output: function (since) {
            var bytes = new TextEncoder().encode(this.out);
            var raw = '';
            bytes.slice(since).forEach(function (b) { raw += String.fromCharCode(b); });
            return { data: raw === '' ? '' : window.btoa(raw), offset: bytes.length, closed: this.closed, reason: 'closed' };
        }
    };

    // Die Konsole eines Spieleservers bekäme ihre Zeilen von dessen Spielhost
    var console_ = document.querySelector('[data-game-output]');
    if (console_) {
        console_.textContent = ['[20:58:11 INFO]: Starting minecraft server version 1.21.11', '[20:58:14 INFO]: Preparing level "world"', '[20:58:19 INFO]: Preparing spawn area: 100%',
            '[20:58:19 INFO]: Done (8.214s)! For help, type "help"', '[21:02:40 INFO]: Fiete joined the game', '[21:03:02 INFO]: Karla joined the game', '[21:09:31 INFO]: Saved the game'].join('\n') + '\n';
    }
})();
