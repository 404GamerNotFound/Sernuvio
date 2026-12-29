<?php
declare(strict_types=1);

/**
 * @var array{type: string, usable: bool, until: int, key_hint: string, checked_at: int, error: string} $state
 * @var string $shop
 * @var string $source
 * @var array<string, string>|null $report was gemeldet wird, null: abgeschaltet
 */
$typ = $state['type'];
$tage = $state['until'] > 0 ? max(0, (int) ceil(($state['until'] - time()) / 86400)) : 0;
if ($typ === 'opensource'): ?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('license.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('license.os_intro')) ?></p>
</div>
<div class="card" style="max-width: 44rem">
    <div class="card-body">
        <span class="badge text-bg-success mb-2"><?= e(t('license.type.opensource')) ?></span>
        <?php if (\Sernuvio\Core\Version::STAGE !== ''): ?><p class="mb-2"><?= e(t('license.beta')) ?></p><?php endif; ?>
        <p><?= e(t('license.text.opensource')) ?></p>
        <p><?= e(t('license.os_modified')) ?></p>
        <p><?= e(t('license.os_author', ['copyright' => \Sernuvio\Core\License::COPYRIGHT])) ?></p>
        <p><?= e(t('license.os_warranty')) ?></p>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-primary" href="<?= e($source) ?>" target="_blank" rel="noopener"><?= e(t('license.source')) ?></a>
            <a class="btn sv-chip" href="https://www.gnu.org/licenses/agpl-3.0.html" target="_blank" rel="noopener"><?= e(t('license.os_text')) ?></a>
            <a class="btn sv-chip" href="/settings/licenses"><?= e(t('licenses.title')) ?></a>
        </div>
    </div>
</div>
<div class="card mt-4" style="max-width: 44rem">
    <div class="card-body">
        <h2 class="h6"><?= e(t('usage_report.title')) ?></h2>
        <p><?= e(t($report === null ? 'usage_report.off' : 'usage_report.on')) ?></p>
        <?php if ($report !== null): ?>
            <dl class="row small">
                <dt class="col-sm-4 fw-normal text-secondary"><?= e(t('usage_report.id')) ?></dt><dd class="col-sm-8"><?= e(t('usage_report.id_text')) ?></dd>
                <?php foreach (['version' => 'Sernuvio', 'os' => t('usage_report.os'), 'php' => 'PHP', 'webserver' => t('usage_report.webserver'), 'servers' => t('usage_report.servers'),
                    'websites' => t('usage_report.websites'), 'game_servers' => t('usage_report.game_servers'), 'vms' => t('usage_report.vms')] as $feld => $name): ?>
                    <dt class="col-sm-4 fw-normal text-secondary"><?= e($name) ?></dt><dd class="col-sm-8 sv-mono"><?= e((string) ($report[$feld] ?? '–')) ?></dd>
                <?php endforeach; ?>
            </dl>
        <?php endif; ?>
        <a class="btn sv-chip" href="/settings/options?group=general"><?= e(t('usage_report.change')) ?></a>
        <p class="small mt-3 mb-0"><a href="https://sernuvio.de/datenschutz#panel" target="_blank" rel="noopener"><?= e(t('usage_report.privacy')) ?></a></p>
    </div>
</div>
<?php return; endif;
$farbe = !$state['usable'] ? 'danger' : ($typ === 'licensed' || $typ === 'node' ? 'success' : 'warning');
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('license.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('license.intro')) ?></p>
</div>

<div class="card mb-4" style="max-width: 44rem">
    <div class="card-body">
        <span class="badge text-bg-<?= e($farbe) ?> mb-2"><?= e(t('license.type.' . $typ)) ?></span>
        <p class="mb-3"><?= e(t('license.text.' . $typ, ['days' => $tage, 'date' => $state['until'] > 0 ? date('d.m.Y', $state['until']) : ''])) ?></p>
        <?php if (!$state['usable']): ?><p class="mb-3"><?= e(t('license.locked_detail')) ?></p><?php endif; ?>
        <?php if ($typ === 'licensed' && $state['until'] > 0): ?><p class="mb-3"><?= e(t('license.valid_until', ['date' => date('d.m.Y', $state['until'])])) ?></p><?php endif; ?>
        <dl class="row small mb-0">
            <?php if ($state['key_hint'] !== ''): ?>
                <dt class="col-sm-4 fw-normal text-secondary"><?= e(t('license.key')) ?></dt><dd class="col-sm-8 sv-mono"><?= e($state['key_hint']) ?></dd>
            <?php endif; ?>
            <?php if ($state['install_id'] !== ''): ?>
                <dt class="col-sm-4 fw-normal text-secondary"><?= e(t('license.install_id')) ?></dt><dd class="col-sm-8 sv-mono text-break"><?= e($state['install_id']) ?></dd>
            <?php endif; ?>
            <?php if ($state['checked_at'] > 0): ?>
                <dt class="col-sm-4 fw-normal text-secondary"><?= e(t('license.checked_at')) ?></dt><dd class="col-sm-8"><?= e(date('d.m.Y H:i', $state['checked_at'])) ?></dd>
            <?php endif; ?>
            <?php if ($state['error'] !== ''): ?>
                <dt class="col-sm-4 fw-normal text-secondary"><?= e(t('license.last_error')) ?></dt><dd class="col-sm-8"><?= e($state['error']) ?></dd>
            <?php endif; ?>
        </dl>
    </div>
</div>

<?php if ($typ !== 'node'): ?>
<div class="card" style="max-width: 44rem">
    <div class="card-body">
        <h2 class="h6"><?= e(t($state['key_hint'] === '' ? 'license.enter' : 'license.replace')) ?></h2>
        <form method="post" action="/settings/license" class="mb-3">
            <?= csrf_field() ?>
            <label class="form-label" for="key"><?= e(t('license.key')) ?></label>
            <div class="d-flex flex-wrap gap-2">
                <input class="form-control sv-mono flex-grow-1 w-auto" id="key" name="key" maxlength="60" required autocomplete="off" spellcheck="false"
                       autocapitalize="characters" placeholder="SVO-XXXXX-XXXXX-XXXXX-XXXXX-XXXXX">
                <button class="btn btn-primary" type="submit"><?= e(t('license.activate')) ?></button>
            </div>
            <div class="form-text"><?= e(t('license.move_hint')) ?></div>
        </form>
        <div class="d-flex flex-wrap gap-2">
            <?php if (!($typ === 'licensed' && $state['until'] === 0)): ?><a class="btn sv-chip" href="<?= e($shop) ?>/kaufen" target="_blank" rel="noopener"><?= e(t($state['key_hint'] === '' ? 'license.buy' : 'license.extend')) ?></a><?php endif; ?>
            <form method="post" action="/settings/license/check"><?= csrf_field() ?><button class="btn sv-chip" type="submit"><?= e(t('license.check_now')) ?></button></form>
        </div>
        <p class="small text-secondary mt-3 mb-0"><?= e(t('license.privacy')) ?></p>
    </div>
</div>
<?php endif; ?>
