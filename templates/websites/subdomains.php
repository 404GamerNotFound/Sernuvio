<?php
/**
 * Unterdomains dieser Webseite (Core\Subdomains): eigene Webseiten mit eigenem
 * Verzeichnis. Aliase — weitere Namen für dasselbe Verzeichnis — stehen in den
 * Einstellungen.
 *
 * @var array<string, mixed> $website
 * @var list<array<string, mixed>> $subdomains
 * @var array<string, mixed>|null $parent
 * @var bool $canAdd
 */
$id = (int) $website['id'];
?>
<section class="card mb-3" id="sv-subdomains">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('websites', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('subdomain.title')) ?></span>
        <?php if ($subdomains !== []): ?>
            <span class="badge border bg-secondary-subtle text-secondary-emphasis border-secondary-subtle"><?= count($subdomains) ?></span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <?php if ($parent !== null): ?>
            <p class="small mb-3"><?= e(t('subdomain.of', ['domain' => (string) $parent['domain']])) ?>
                · <a href="/websites/<?= (int) $parent['id'] ?>"><?= e((string) $parent['name']) ?></a></p>
        <?php endif; ?>
        <?php if ($subdomains !== []): ?>
            <ul class="list-unstyled mb-3">
                <?php foreach ($subdomains as $kind): ?>
                    <li class="d-flex align-items-center gap-2 py-1">
                        <span class="text-secondary" aria-hidden="true">↳</span>
                        <a href="/websites/<?= (int) $kind['id'] ?>" class="text-decoration-none"><?= e((string) $kind['domain']) ?></a>
                        <?php if ((string) $kind['status'] !== 'active'): ?>
                            <span class="badge text-bg-warning"><?= e(t('website.status_suspended')) ?></span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="small text-secondary"><?= e(t('subdomain.none')) ?></p>
        <?php endif; ?>
        <?php if ($canAdd): ?>
            <form method="post" action="/websites/<?= $id ?>/subdomains" class="row g-2 align-items-end">
                <?= csrf_field() ?>
                <div class="col-12 col-md-8">
                    <label class="form-label small" for="sv-subdomain-label"><?= e(t('subdomain.label')) ?></label>
                    <div class="input-group input-group-sm">
                        <input type="text" class="form-control sv-mono" id="sv-subdomain-label" name="label" required
                               maxlength="120" pattern="[a-z0-9]([a-z0-9.\-]*[a-z0-9])?" placeholder="shop" autocomplete="off" spellcheck="false">
                        <span class="input-group-text sv-mono">.<?= e((string) $website['domain']) ?></span>
                    </div>
                </div>
                <div class="col-12 col-md-4">
                    <button type="submit" class="btn btn-sm btn-primary w-100"><?= e(t('subdomain.add')) ?></button>
                </div>
            </form>
            <div class="form-text"><?= e(t('subdomain.hint')) ?></div>
        <?php endif; ?>
    </div>
</section>
