<?php
declare(strict_types=1);

use Sernuvio\Core\License;
use Sernuvio\Core\Licenses;

/**
 * Fremde Software und ihre Lizenzen.
 *
 * @var array<string, list<array{name: string, license: string, url: string, note: string, text: string, present: bool}>> $groups
 */
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('licenses.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('licenses.intro')) ?> <a href="/settings/license">Sernuvio: AGPL-3.0, <?= e(License::COPYRIGHT) ?></a></p>
</div>

<?php foreach ($groups as $gruppe => $eintraege): ?>
    <section class="card mb-3" id="sv-licenses-<?= e($gruppe) ?>">
        <div class="card-header bg-transparent">
            <h2 class="h6 mb-1"><?= e(t('licenses.' . $gruppe)) ?></h2>
            <p class="small text-secondary mb-0"><?= e(t('licenses.' . $gruppe . '_text')) ?></p>
        </div>
        <?php if ($eintraege === []): ?><p class="card-body text-secondary mb-0"><?= e(t('licenses.none')) ?></p><?php endif; ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($eintraege as $l): ?>
                <li class="list-group-item d-flex flex-wrap align-items-baseline column-gap-3">
                    <span class="min-w-0 me-auto">
                        <?php if ($l['url'] !== ''): ?>
                            <a class="fw-medium" href="<?= e($l['url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($l['name']) ?></a>
                        <?php else: ?>
                            <span class="fw-medium"><?= e($l['name']) ?></span>
                        <?php endif; ?>
                        <?php if ($l['present']): ?><span class="badge text-bg-success ms-1"><?= e(t('licenses.present')) ?></span><?php endif; ?>
                        <?php if ($l['note'] !== ''): ?><span class="small text-secondary d-block"><?= e($l['note']) ?></span><?php endif; ?>
                        <?php if ($l['license'] === 'Sustainable Use License'): ?>
                            <span class="small text-warning-emphasis d-block"><?= e(t('licenses.restricted')) ?></span>
                        <?php elseif ($l['license'] === 'Steam Subscriber Agreement'): ?>
                            <span class="small text-warning-emphasis d-block"><?= e(t('licenses.steam')) ?></span>
                        <?php endif; ?>
                    </span>
                    <span class="small text-end">
                        <?php if ($l['license'] === ''): ?><span class="text-warning-emphasis"><?= e(t('licenses.unknown')) ?></span><?php endif; ?>
                        <?php foreach (Licenses::links($l['license']) as $i => [$name, $adresse]): ?><?= $i > 0 ? ' / ' : '' ?><?php if ($adresse !== ''): ?><a href="<?= e($adresse) ?>" target="_blank" rel="noopener noreferrer"><?= e($name) ?></a><?php else: ?><?= e($name) ?><?php endif; ?><?php endforeach; ?>
                        <?php if ($l['text'] !== ''): ?> · <a href="<?= e($l['text']) ?>" target="_blank"><?= e(t('license.os_text')) ?></a><?php endif; ?>
                    </span>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endforeach; ?>
