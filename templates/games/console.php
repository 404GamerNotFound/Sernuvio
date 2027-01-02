<?php
$signals = ['start' => t('games.start'), 'stop' => t('games.stop'), 'restart' => t('games.restart'), 'kill' => t('games.kill')];
$states = [
    'running' => t('games.state_running'), 'offline' => t('games.state_offline'),
    'starting' => t('games.state_starting'), 'stopping' => t('games.state_stopping'),
    'unknown' => t('games.state_unknown'),
];
$primary = null;
foreach ($server['relationships']['allocations']['data'] ?? [] as $allocation) {
    $a = $allocation['attributes'];
    if (!empty($a['is_default'])) {
        $primary = ($a['ip_alias'] ?: $a['ip']) . ':' . $a['port'];
        break;
    }
}
?>
<div data-game-console data-status="<?= e($base) ?>/status" data-socket="<?= e($base) ?>/websocket"
     data-states="<?= e(json_encode($states, JSON_UNESCAPED_UNICODE)) ?>" data-request-error="<?= e(t('games.request_error')) ?>">
    <div class="card mb-3">
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-start justify-content-between gap-3">
                <dl class="d-flex flex-wrap gap-4 mb-0">
                    <div><dt class="small text-secondary"><?= e(t('games.status')) ?></dt><dd class="mb-0" data-game-state><?= e($server['status'] ?? t('games.state_unknown')) ?></dd></div>
                    <div><dt class="small text-secondary">CPU</dt><dd class="mb-0" data-game-cpu>—</dd></div>
                    <div><dt class="small text-secondary">RAM</dt><dd class="mb-0" data-game-memory>—</dd></div>
                    <div><dt class="small text-secondary"><?= e(t('games.disk_short')) ?></dt><dd class="mb-0" data-game-disk>—</dd></div>
                    <?php if ($primary !== null): ?>
                        <div><dt class="small text-secondary"><?= e(t('games.connect_address')) ?></dt><dd class="mb-0"><code><?= e($primary) ?></code></dd></div>
                    <?php endif; ?>
                </dl>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($signals as $signal => $label): ?>
                        <form method="post" action="<?= e($base) ?>/power" <?= $signal === 'kill' ? 'data-sv-confirm="' . e(t('games.confirm_kill')) . '"' : '' ?>>
                            <?= csrf_field() ?>
                            <button name="signal" value="<?= e($signal) ?>" class="btn btn-sm <?= $signal === 'start' ? 'btn-primary' : ($signal === 'kill' ? 'btn-outline-danger' : 'sv-chip') ?>"><?= e($label) ?></button>
                        </form>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="small text-secondary mt-2" data-game-status-error role="status" hidden></div>
        </div>
    </div>
    <div class="card">
        <div class="card-header bg-transparent d-flex align-items-center justify-content-between gap-2">
            <h2 class="h5 mb-0"><?= e(t('games.console')) ?></h2>
            <?php if (!empty($data['socket_ready'])): ?>
                <button class="btn btn-sm sv-chip" type="button" data-game-connect
                        data-waiting="<?= e(t('games.console_connecting')) ?>" data-connected="<?= e(t('games.console_connected')) ?>"
                        data-disconnected="<?= e(t('games.console_disconnected')) ?>"><?= e(t('games.console_connect')) ?></button>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <?php if (!empty($data['socket_ready'])): ?>
                <pre class="bg-body-tertiary border rounded p-3 mb-2 small text-body" style="height: 22rem; overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere;" role="log" aria-label="<?= e(t('games.console_output')) ?>" tabindex="0" data-game-output></pre>
                <div class="small text-secondary mb-3" data-game-socket-message role="status"><?= e(t('games.console_ready')) ?></div>
            <?php endif; ?>
            <form method="post" action="<?= e($base) ?>/command" data-game-command>
                <?= csrf_field() ?>
                <label class="form-label" for="game-command"><?= e(t('games.command')) ?></label>
                <div class="input-group">
                    <input id="game-command" name="command" class="form-control font-monospace" maxlength="1024" autocomplete="off" required>
                    <button class="btn btn-primary"><?= e(t('games.send')) ?></button>
                </div>
                <div class="form-text" data-game-command-message role="status"></div>
            </form>
        </div>
    </div>
</div>
<script src="<?= e(asset('/assets/game-console.js')) ?>" defer></script>
