(() => {
    'use strict';

    const panel = document.querySelector('[data-game-console]');
    if (!panel) return;

    const stateLabels = JSON.parse(panel.dataset.states);
    const statusError = panel.querySelector('[data-game-status-error]');
    const command = panel.querySelector('[data-game-command]');
    const commandMessage = panel.querySelector('[data-game-command-message]');
    const connect = panel.querySelector('[data-game-connect]');
    const output = panel.querySelector('[data-game-output]');
    const socketMessage = panel.querySelector('[data-game-socket-message]');
    const initialConnectLabel = connect?.textContent;
    const consoleToken = new FormData(command).get('_token');
    const lineLimit = 450;
    const lines = [];
    let socket;
    let refreshing = false;
    let listening = false;
    let updatePending = false;

    async function request(url, options) {
        const response = await fetch(url, { ...options, headers: { Accept: 'application/json' }, cache: 'no-store' });
        const type = response.headers.get('content-type') || '';
        const data = type.includes('application/json') ? await response.json() : {};
        if (!response.ok || !type.includes('application/json')) throw new Error(data.error || panel.dataset.requestError);
        return data;
    }

    async function updateStatus() {
        if (document.hidden || updatePending) return;
        updatePending = true;
        try {
            const status = await request(panel.dataset.status);
            panel.querySelector('[data-game-state]').textContent = stateLabels[status.state] || stateLabels.unknown;
            panel.querySelector('[data-game-cpu]').textContent = `${Number(status.cpu).toFixed(1)} %`;
            panel.querySelector('[data-game-memory]').textContent = `${Math.round(status.memory / 1048576)} MB`;
            panel.querySelector('[data-game-disk]').textContent = `${Math.round(status.disk / 1048576)} MB`;
            statusError.hidden = true;
        } catch (error) {
            statusError.textContent = error.message;
            statusError.hidden = false;
        } finally {
            updatePending = false;
        }
    }

    function append(messages) {
        const follow = output.scrollHeight - output.scrollTop - output.clientHeight < 32;
        for (const message of messages) {
            if (typeof message !== 'string') continue;
            const line = message
                .replace(/\x1b\][^\x07\x1b]*(?:\x07|\x1b\\)/g, '')
                .replace(/\x1b\[[0-?]*[ -/]*[@-~]/g, '')
                .slice(0, 2048);
            lines.push(line);
        }
        if (lines.length > lineLimit) lines.splice(0, lines.length - lineLimit);
        output.textContent = lines.join('\n');
        if (follow) output.scrollTop = output.scrollHeight;
    }

    function send(event, args = []) {
        if (socket?.readyState === WebSocket.OPEN) socket.send(JSON.stringify({ event, args }));
    }

    async function authorize() {
        if (refreshing) return;
        refreshing = true;
        const previousSocket = socket;
        try {
            const body = new URLSearchParams({ _token: consoleToken });
            const credentials = await request(panel.dataset.socket, { method: 'POST', body });
            if (previousSocket?.readyState === WebSocket.OPEN && previousSocket.url === credentials.socket) {
                send('auth', [credentials.token]);
                return;
            }
            previousSocket?.close();
            const connection = new WebSocket(credentials.socket);
            socket = connection;
            listening = false;
            connection.addEventListener('open', () => {
                if (socket === connection) send('auth', [credentials.token]);
            });
            connection.addEventListener('message', ({ data }) => {
                if (socket !== connection || typeof data !== 'string' || data.length > 262144) return;
                let message;
                try { message = JSON.parse(data); } catch { return; }
                if (message.event === 'auth success') {
                    socketMessage.textContent = connect.dataset.connected;
                    if (!listening) send('send logs');
                    listening = true;
                } else if (message.event === 'token expiring' || message.event === 'token expired') {
                    void authorize();
                } else if (message.event === 'status') {
                    void updateStatus();
                } else if (['console output', 'install output'].includes(message.event) && Array.isArray(message.args)) {
                    append(message.args);
                }
            });
            connection.addEventListener('close', () => {
                if (socket !== connection) return;
                socketMessage.textContent = connect.dataset.disconnected;
                connect.disabled = false;
                connect.textContent = initialConnectLabel;
            });
        } catch (error) {
            socket?.close();
            socket = null;
            socketMessage.textContent = error.message;
            connect.disabled = false;
            connect.textContent = initialConnectLabel;
        } finally {
            refreshing = false;
        }
    }

    connect?.addEventListener('click', () => {
        connect.disabled = true;
        connect.textContent = connect.dataset.waiting;
        socketMessage.textContent = connect.dataset.waiting;
        void authorize();
    });

    command.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = command.querySelector('button');
        if (button.disabled) return;
        const body = new URLSearchParams(new FormData(command));
        button.disabled = true;
        try {
            const result = await request(command.action, { method: 'POST', body });
            command.elements.command.value = '';
            commandMessage.textContent = result.message;
        } catch (error) {
            commandMessage.textContent = error.message;
        } finally {
            button.disabled = false;
        }
    });

    void updateStatus();
    window.setInterval(updateStatus, 15000);
    document.addEventListener('visibilitychange', updateStatus);
    window.addEventListener('pagehide', () => socket?.close());
})();
