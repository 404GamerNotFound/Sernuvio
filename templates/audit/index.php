<?php
/**
 * @var list<array<string, mixed>> $eintraege
 * @var int $seite
 * @var int $seiten
 */
use Sernuvio\Core\App;

$tage = (int) App::config('audit.keep_days', 365);
?>
<div class="mb-4">
    <h1 class="h3 mb-1"><?= e(t('audit.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('audit.intro', ['days' => $tage])) ?></p>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col"><?= e(t('audit.col_time')) ?></th>
                    <th scope="col"><?= e(t('audit.col_user')) ?></th>
                    <th scope="col"><?= e(t('audit.col_action')) ?></th>
                    <th scope="col"><?= e(t('audit.col_target')) ?></th>
                    <th scope="col"><?= e(t('audit.col_ip')) ?></th>
                </tr>
            </thead>
            <tbody>
            <?php if ($eintraege === []): ?>
                <tr><td colspan="5" class="text-secondary"><?= e(t('audit.empty')) ?></td></tr>
            <?php endif; ?>
            <?php foreach ($eintraege as $zeile): ?>
                <?php $konto = (string) $zeile['user_email']; ?>
                <tr>
                    <td class="small text-nowrap"><?= e(date('d.m.Y H:i:s', strtotime((string) $zeile['created_at'] . ' UTC'))) ?></td>
                    <td class="<?= $konto === '' ? 'text-secondary' : '' ?>"><?= e($konto !== '' ? $konto : t('audit.anonymous')) ?></td>
                    <td><?= e(t('audit.action.' . (string) $zeile['action'])) ?></td>
                    <td class="sv-mono small"><?= e((string) $zeile['target']) ?></td>
                    <td class="small text-secondary"><?= e((string) $zeile['ip']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($seiten > 1): ?>
<nav class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3" aria-label="<?= e(t('audit.title')) ?>">
    <div>
        <?php if ($seite > 1): ?>
            <a class="btn btn-sm sv-chip" href="/ereignisse?seite=<?= $seite - 1 ?>"><?= e(t('audit.prev')) ?></a>
        <?php endif; ?>
    </div>
    <span class="small text-secondary"><?= e(t('audit.page', ['page' => $seite, 'pages' => $seiten])) ?></span>
    <div>
        <?php if ($seite < $seiten): ?>
            <a class="btn btn-sm sv-chip" href="/ereignisse?seite=<?= $seite + 1 ?>"><?= e(t('audit.next')) ?></a>
        <?php endif; ?>
    </div>
</nav>
<?php endif; ?>
