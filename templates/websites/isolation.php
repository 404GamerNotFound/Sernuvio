<?php
use Sernuvio\Core\App;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\SiteIsolation;

$available = SiteIsolation::available();
$isolated = SiteIsolation::enabled($website);
$base = '/websites/' . (int) $website['id'] . '/isolation';
$keys = $isolated ? SiteIsolation::keys($website) : [];
$host = Hosting::accessHost();
$port = (int) App::config('hosting.ssh_port', 22);
?>

<section class="card mb-3" id="sv-isolation" aria-labelledby="isolation-title">
    <div class="card-body">
        <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-2">
            <h2 class="h5 mb-0" id="isolation-title"><?= e(t('isolation.title')) ?></h2>
            <?php if ($isolated): ?>
                <span class="badge text-bg-success"><?= e(t('isolation.active')) ?></span>
            <?php endif; ?>
        </div>

        <?php if (!$available): ?>
            <p class="text-secondary mb-0"><?= e(t('isolation.unavailable')) ?></p>
        <?php elseif (!$isolated): ?>
            <p class="mb-2"><?= e(t('isolation.description')) ?></p>
            <p class="small text-secondary"><?= e(t('isolation.migration')) ?></p>
            <?php if ($website['status'] === 'suspended' && (bool) $website['vhost_managed']): ?>
                <form method="post" action="<?= e($base) ?>">
                    <?= csrf_field() ?>
                    <button class="btn btn-primary" type="submit"><?= e(t('isolation.enable')) ?></button>
                </form>
            <?php else: ?>
                <a class="btn btn-outline-secondary" href="/websites/<?= (int) $website['id'] ?>?tab=settings">
                    <?= e(t('isolation.open_settings')) ?>
                </a>
            <?php endif; ?>
        <?php else: ?>
            <?php if ($website['status'] === 'suspended'): ?>
                <p class="small text-secondary"><?= e(t('isolation.resume')) ?></p>
            <?php endif; ?>
            <?php if ((bool) $website['ssl_enabled']): ?>
                <p class="small text-secondary"><?= e(t('isolation.certificate')) ?></p>
            <?php endif; ?>
            <dl class="row mb-2 small">
                <dt class="col-sm-4"><?= e(t('isolation.user')) ?></dt>
                <dd class="col-sm-8"><code><?= e(SiteIsolation::account($website)) ?></code></dd>
                <dt class="col-sm-4"><?= e(t('isolation.host')) ?></dt>
                <dd class="col-sm-8"><code><?= e($host ?? '–') ?></code></dd>
                <dt class="col-sm-4"><?= e(t('isolation.port')) ?></dt>
                <dd class="col-sm-8"><code><?= $port ?></code></dd>
                <dt class="col-sm-4"><?= e(t('isolation.remote_path')) ?></dt>
                <dd class="col-sm-8"><code>/site</code></dd>
            </dl>

            <?php if ($keys !== []): ?>
                <ul class="list-group mb-3" aria-label="<?= e(t('isolation.keys')) ?>">
                    <?php foreach ($keys as $key => $fingerprint): ?>
                        <li class="list-group-item d-flex align-items-center justify-content-between gap-2 flex-wrap">
                            <code class="text-break"><?= e($fingerprint) ?></code>
                            <form method="post" action="<?= e($base . '/keys/revoke') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="public_key" value="ssh-ed25519 <?= e($key) ?>">
                                <button class="btn btn-sm btn-outline-danger" type="submit"><?= e(t('isolation.revoke')) ?></button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <form method="post" action="<?= e($base . '/keys') ?>">
                <?= csrf_field() ?>
                <label for="site-isolation-key" class="form-label"><?= e(t('isolation.public_key')) ?></label>
                <div class="d-flex align-items-start gap-2 flex-wrap">
                    <input type="text" name="public_key" id="site-isolation-key" maxlength="1024" required
                           class="form-control sv-mono flex-grow-1 w-auto" placeholder="ssh-ed25519 AAAA…"
                           aria-describedby="site-isolation-key-help">
                    <button class="btn btn-primary" type="submit"><?= e(t('isolation.add_key')) ?></button>
                </div>
                <p class="form-text mb-0" id="site-isolation-key-help"><?= e(t('isolation.public_key_help')) ?></p>
            </form>
        <?php endif; ?>
    </div>
</section>
