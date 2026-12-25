<?php
/**
 * Von außen erreichbare Ports.
 *
 * @var ?array{backend: ?string, open: list<array<string, mixed>>, closed: list<array<string, mixed>>} $ports
 * @var list<array<string, mixed>> $closedRules von hier geschlossene Ports
 */
$farbe = ['high' => 'danger', 'medium' => 'warning', 'low' => 'secondary', 'ok' => 'success'];
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('ports.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('ports.intro')) ?></p>
    </div>
    <a class="btn sv-chip" href="/settings/system/ports"><?= icon('refresh') ?><span class="ms-1"><?= e(t('secaudit.refresh')) ?></span></a>
</div>

<?php if ($ports === null): ?>
    <div class="alert alert-warning"><?= e(t('ports.unavailable')) ?></div>
<?php else: ?>
    <?php if ($ports['backend'] === null): ?>
        <div class="alert alert-warning"><?= e(t('ports.no_firewall')) ?></div>
    <?php elseif ($ports['backend'] !== 'ufw'): ?>
        <div class="alert alert-info"><?= e(t('ports.only_ufw')) ?></div>
    <?php endif; ?>

    <section class="card mb-4">
        <div class="card-header bg-transparent fw-medium"><?= e(t('ports.open_heading')) ?></div>
        <?php if ($ports['open'] === []): ?>
            <div class="sv-empty"><?= icon('ok', 'mb-2') ?><p class="mb-0"><?= e(t('ports.none')) ?></p></div>
        <?php else: ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($ports['open'] as $eintrag): ?>
                    <?php $name = $eintrag['port'] . '/' . $eintrag['proto']; ?>
                    <li class="list-group-item d-flex flex-wrap align-items-center gap-3">
                        <span class="badge text-bg-<?= e($farbe[$eintrag['level']]) ?>"><?= e(t('ports.level_' . $eintrag['level'])) ?></span>
                        <div style="flex: 1 1 0; min-width: 12rem">
                            <div><span class="sv-mono fw-medium"><?= e($name) ?></span>
                                <?= e($eintrag['program'] !== '' ? $eintrag['program'] : t('ports.unknown_program')) ?>
                                <?php if ($eintrag['docker']): ?><span class="badge text-bg-info ms-1">Docker</span><?php endif; ?></div>
                            <?php if ($eintrag['state'] === 'limited'): ?>
                                <div class="small text-secondary"><?= e(t('ports.limited')) ?></div>
                            <?php elseif ($eintrag['level'] !== 'ok'): ?>
                                <div class="small text-secondary"><?= e(t('ports.hint_' . $eintrag['level'])) ?></div>
                            <?php endif; ?>
                            <?php if ($eintrag['docker'] && $eintrag['level'] !== 'ok'): ?>
                                <div class="small text-secondary"><?= e(t('ports.docker_hint')) ?>
                                    <span class="sv-mono">127.0.0.1:<?= (int) $eintrag['port'] ?>:…</span></div>
                            <?php endif; ?>
                        </div>
                        <?php if ($eintrag['closable']): ?>
                            <form method="post" action="/settings/system/ports" data-sv-confirm="<?= e(t('ports.close_confirm', ['port' => $name])) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="port" value="<?= (int) $eintrag['port'] ?>">
                                <input type="hidden" name="proto" value="<?= e($eintrag['proto']) ?>">
                                <button type="submit" class="btn btn-sm <?= $eintrag['level'] === 'ok' ? 'sv-chip' : 'btn-outline-danger' ?>"><?= e(t('ports.close')) ?></button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <div class="card-footer bg-transparent small text-secondary"><?= e(t('ports.footer')) ?></div>
    </section>

    <?php if ($closedRules !== []): ?>
        <section class="card mb-4">
            <div class="card-header bg-transparent fw-medium"><?= e(t('ports.closed_heading')) ?></div>
            <ul class="list-group list-group-flush">
                <?php foreach ($closedRules as $regel): ?>
                    <li class="list-group-item d-flex flex-wrap align-items-center gap-3">
                        <div class="flex-grow-1"><span class="sv-mono fw-medium"><?= e($regel['ports'] . '/' . $regel['proto']) ?></span> <?= e((string) $regel['note']) ?></div>
                        <form method="post" action="/settings/system/firewall/<?= (int) $regel['id'] ?>/delete"
                              data-sv-confirm="<?= e(t('ports.reopen_confirm')) ?>">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm sv-chip"><?= e(t('ports.reopen')) ?></button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($ports['closed'] !== []): ?>
        <details>
            <summary class="text-secondary"><?= e(t('ports.blocked_heading', ['count' => count($ports['closed'])])) ?></summary>
            <p class="sv-mono small mt-2 mb-0"><?php foreach ($ports['closed'] as $eintrag): ?>
                <?= e($eintrag['port'] . '/' . $eintrag['proto'] . ($eintrag['program'] !== '' ? ' ' . $eintrag['program'] : '')) ?><br>
            <?php endforeach; ?></p>
        </details>
    <?php endif; ?>
<?php endif; ?>
