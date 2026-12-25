<?php
/**
 * Reiter Sicherheit: Empfehlungen aus der Einrichtung dieser Webseite (Core\WebsiteSecurity).
 *
 * @var list<array{level: string, key: string, params: array<string, string>, tab: string}> $security
 * @var array<string, bool> $tabs  welche Reiter der Betrachter öffnen darf
 * @var string $url  Adresse der Webseite im Panel
 */
$farbe = ['high' => 'danger', 'medium' => 'warning', 'low' => 'secondary'];
?>
<section class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('security', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('websec.title')) ?></span>
    </div>
    <?php if ($security === []): ?>
        <div class="card-body d-flex align-items-start gap-2">
            <?= icon('ok', 'text-success mt-1') ?>
            <div><?= e(t('websec.all_good')) ?></div>
        </div>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($security as $punkt): ?>
                <li class="list-group-item d-flex flex-wrap align-items-start gap-3">
                    <span class="badge text-bg-<?= e($farbe[$punkt['level']] ?? 'secondary') ?> mt-1">
                        <?= e(t('websec.level_' . $punkt['level'])) ?>
                    </span>
                    <div class="flex-grow-1" style="min-width: 16rem">
                        <div class="fw-medium"><?= e(t('websec.' . $punkt['key'] . '_title', $punkt['params'])) ?></div>
                        <div class="small text-secondary"><?= e(t('websec.' . $punkt['key'], $punkt['params'])) ?></div>
                    </div>
                    <?php if ($punkt['tab'] !== '' && ($tabs[$punkt['tab']] ?? false)): ?>
                        <a class="btn btn-sm sv-chip" href="<?= e($url . '?tab=' . $punkt['tab'] . '#sv-' . $punkt['tab']) ?>"><?= e(t('websec.fix')) ?></a>
                    <?php elseif ($punkt['key'] === 'owner_no_2fa'): ?>
                        <a class="btn btn-sm sv-chip" href="/account#sv-2fa"><?= e(t('websec.fix')) ?></a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <div class="card-footer bg-transparent small text-secondary"><?= e(t('websec.hint')) ?></div>
</section>
<?= \Sernuvio\Core\View::partial('websites/robots', ['robots' => $robots ?? null, 'website' => $website ?? [], 'canEdit' => $canEdit ?? false, 'managed' => $managed ?? true, 'url' => $url]) ?>
<?= \Sernuvio\Core\View::partial('websites/maintenance', ['maintenance' => $maintenance ?? null, 'canEdit' => $canEdit ?? false, 'managed' => $managed ?? true, 'url' => $url]) ?>
<?php
/**
 * IP- und Bot-Sperre (Core\BotBlocker). Bedienen dürfen Administratoren; alle
 * anderen sehen, was gesperrt ist.
 *
 * @var array{tools: bool, seo: bool, ai: bool, ips: list<string>} $blocking
 * @var bool $canEdit  Administrator oder Besitzer mit der Funktion »robots«
 * @var bool $managed
 */
$blocking ??= ['tools' => false, 'seo' => false, 'ai' => false, 'ips' => []];
$canEdit ??= false;
$managed ??= true;
$isAdmin = $canEdit;
$listen = ['tools' => \Sernuvio\Core\BotBlocker::TOOLS, 'seo' => \Sernuvio\Core\BotBlocker::SEO, 'ai' => \Sernuvio\Core\BotBlocker::AI];
?>
<section class="card mb-3" id="sv-blocking">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('shield', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('blocking.title')) ?></span>
        <?php $anzahl = count(array_filter([$blocking['tools'], $blocking['seo'], $blocking['ai']])) + count($blocking['ips']); ?>
        <span class="badge <?= $anzahl > 0 ? 'text-bg-success' : 'text-bg-secondary' ?> ms-auto">
            <?= e($anzahl > 0 ? t('blocking.active') : t('blocking.inactive')) ?>
        </span>
    </div>
    <form method="post" action="<?= e($url) ?>/blocking" class="card-body">
        <?= csrf_field() ?>
        <p class="small text-secondary"><?= e(t('blocking.intro')) ?></p>
        <?php foreach ($listen as $schluessel => $namen): ?>
            <div class="form-check form-switch mb-2">
                <input class="form-check-input" type="checkbox" role="switch" id="sv-block-<?= e($schluessel) ?>"
                       name="block_<?= e($schluessel) ?>" value="1" <?= $blocking[$schluessel] ? 'checked' : '' ?> <?= $isAdmin ? '' : 'disabled' ?>>
                <label class="form-check-label" for="sv-block-<?= e($schluessel) ?>">
                    <span class="fw-medium"><?= e(t('blocking.list_' . $schluessel)) ?></span>
                    <span class="d-block small text-secondary"><?= e(t('blocking.list_' . $schluessel . '_hint')) ?></span>
                    <details class="small text-secondary">
                        <summary><?= e(t('blocking.show_list', ['count' => count($namen)])) ?></summary>
                        <span class="sv-mono"><?= e(implode(', ', $namen)) ?></span>
                    </details>
                </label>
            </div>
        <?php endforeach; ?>
        <label for="sv-block-ips" class="form-label mt-2"><?= e(t('blocking.ips')) ?></label>
        <textarea class="form-control form-control-sm sv-mono" id="sv-block-ips" name="ips" rows="4" spellcheck="false"
                  placeholder="203.0.113.7&#10;198.51.100.0/24&#10;2001:db8::/32" <?= $isAdmin ? '' : 'disabled' ?>><?= e(implode("\n", $blocking['ips'])) ?></textarea>
        <div class="form-text"><?= e(t('blocking.ips_hint', ['max' => \Sernuvio\Core\BotBlocker::MAX_IPS])) ?></div>
        <?php if ($isAdmin): ?>
            <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
                <button type="submit" class="btn btn-sm btn-primary"><?= e(t('common.save')) ?></button>
                <span class="small text-secondary"><?= e($managed ? t('blocking.applies') : t('blocking.not_managed')) ?></span>
            </div>
        <?php else: ?>
            <p class="small text-secondary mt-3 mb-0"><?= e(t('blocking.read_only')) ?></p>
        <?php endif; ?>
    </form>
</section>
