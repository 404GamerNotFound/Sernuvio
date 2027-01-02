<?php
/**
 * Protokolle einer Webseite, mit laufendem Nachladen.
 *
 * @var array<string, mixed> $website
 * @var list<array{key: string, label: string, path: string, exists: bool, readable: bool, size: int, modified: ?int}> $files
 * @var string $current
 * @var string $dir
 * @var bool $any
 * @var int $poll
 * @var int $maxLines
 * @var list<array{name: string, size: int, modified: int}> $rotated
 * @var string $current
 * @var string $base      Adresse der Protokolle; für Webseiten auf einem Hosting-Knoten
 *                        /websites/{id}/hosting/logs (HostedLogController)
 */
$id = (int) $website['id'];
$base ??= '/websites/' . $id . '/logs';

$groesse = static function (int $bytes): string {
    if ($bytes < 1024) {
        return $bytes . ' B';
    }

    $einheiten = ['KB', 'MB', 'GB'];
    $wert = $bytes / 1024;

    foreach ($einheiten as $einheit) {
        if ($wert < 1024 || $einheit === 'GB') {
            return number_format($wert, $wert < 10 ? 1 : 0, ',', '.') . ' ' . $einheit;
        }

        $wert /= 1024;
    }

    return $bytes . ' B';
};
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div class="min-w-0">
        <h1 class="h4 mb-1"><?= e(t('logs.title')) ?></h1>
        <p class="text-secondary mb-0 small sv-mono text-break"><?= e($dir) ?></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="<?= e($base) ?>/stats">
            <?= icon('stack') ?><span><?= e(t('logs.stats_link')) ?></span>
        </a>
        <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="/websites/<?= $id ?>">
        <?= icon('back') ?><span><?= e((string) $website['name']) ?></span>
        </a>
    </div>
</div>

<?php if (!$any): ?>
    <div class="alert alert-info d-flex align-items-start gap-2" role="alert">
        <?= icon('info', 'mt-1 flex-shrink-0') ?>
        <div>
            <div class="fw-medium"><?= e(t('logs.none_yet')) ?></div>
            <div class="small"><?= e(t('logs.none_yet_hint')) ?></div>
        </div>
    </div>
<?php endif; ?>

<div class="card">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center gap-2">
        <ul class="nav nav-pills flex-grow-1 gap-1">
            <?php foreach ($files as $datei): ?>
                <li class="nav-item">
                    <a class="nav-link py-1 px-2 <?= $datei['key'] === $current ? 'active' : '' ?>"
                       href="<?= e($base) ?>?file=<?= e($datei['key']) ?>">
                        <?= e(t('logs.file_' . $datei['key'])) ?>
                        <?php if ($datei['exists']): ?>
                            <span class="small">· <?= e($groesse($datei['size'])) ?></span>
                        <?php endif; ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>

        <div class="form-check form-switch mb-0 me-2">
            <input class="form-check-input" type="checkbox" role="switch" id="sv-log-live" checked>
            <label class="form-check-label small" for="sv-log-live"><?= e(t('logs.live')) ?></label>
        </div>

        <input type="search" class="form-control form-control-sm w-auto" id="sv-log-filter"
               placeholder="<?= e(t('logs.filter')) ?>" autocomplete="off" spellcheck="false">

        <button type="button" class="btn btn-sm sv-chip" id="sv-log-wrap" title="<?= e(t('logs.wrap')) ?>">
            <?= icon('files') ?>
        </button>

        <form method="post" action="<?= e($base) ?>/clear" class="d-inline"
              data-sv-confirm="<?= e(t('logs.clear_confirm')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="file" value="<?= e($current) ?>">
            <button type="submit" class="btn btn-sm sv-chip text-danger" title="<?= e(t('logs.clear')) ?>">
                <?= icon('delete') ?>
            </button>
        </form>
    </div>

    <div class="card-body p-0">
        <pre class="sv-log mb-0" id="sv-log-out" tabindex="0"
             data-sv-log="<?= e($base) ?>/tail?file=<?= e($current) ?>"
             data-sv-log-poll="<?= (int) $poll ?>"
             data-sv-log-max="<?= (int) $maxLines ?>"
             data-sv-log-missing="<?= e(t('logs.state_missing')) ?>"
             data-sv-log-denied="<?= e(t('logs.state_denied')) ?>"
             data-sv-log-quiet="<?= e(t('logs.state_empty')) ?>"
             data-sv-log-count="<?= e(t('logs.counter')) ?>"><?= e(t('logs.loading')) ?></pre>
    </div>

    <div class="card-footer bg-transparent d-flex flex-wrap align-items-center gap-3 small text-secondary">
        <span id="sv-log-status"><?= e(t('logs.loading')) ?></span>
        <span class="ms-auto"><?= e(t('logs.max_lines', ['count' => $maxLines])) ?></span>
    </div>
</div>

<?php if ($rotated !== []): ?>
    <div class="card mt-4">
        <div class="card-header bg-transparent fw-medium"><?= e(t('logs.rotated_title')) ?></div>
        <div class="card-body">
            <p class="small text-secondary mb-3"><?= e(t('logs.rotated_hint')) ?></p>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <tbody>
                        <?php foreach ($rotated as $datei): ?>
                            <tr>
                                <td class="sv-mono small text-break"><?= e($datei['name']) ?></td>
                                <td class="small text-secondary"><?= e($groesse((int) $datei['size'])) ?></td>
                                <td class="small text-secondary"><?= e(date('d.m.Y H:i', (int) $datei['modified'])) ?></td>
                                <td class="text-end">
                                    <a class="btn btn-sm sv-chip" href="<?= e($base) ?>/rotated?key=<?= e(rawurlencode((string) $current)) ?>&amp;name=<?= e(rawurlencode($datei['name'])) ?>">
                                        <?= e(t('logs.download')) ?>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php else: ?>
    <p class="small text-secondary mt-4 mb-0"><?= e(t('logs.rotated_none')) ?></p>
<?php endif; ?>
