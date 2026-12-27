<?php
declare(strict_types=1);

/**
 * @var array{id: int, name: string, nest: string, variables: list<array<string, mixed>>} $egg
 * @var list<array{id: int, name: string, memory: ?int, disk: ?int, maintenance: bool}> $nodes
 * @var array{memory: int, disk: int, cpu: int, memory_max: ?int, disk_max: ?int, cpu_max: int, fits: bool} $form
 * @var array<string, mixed> $old Eingaben des gescheiterten Versuchs
 */
$wert = static fn (string $feld, int $vorgabe): int => (int) ($old[$feld] ?? $vorgabe);
?>
<h1 class="h4 mb-1"><?= e($egg['name']) ?></h1>
<p class="text-secondary"><?= e(t('games.create_heading')) ?></p>

<?php if (!$form['fits']): ?>
<div class="alert alert-warning" role="alert"><?= e(t('games.capacity_exhausted')) ?></div>
<?php else: ?>
<form method="post" action="/games/create" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="egg" value="<?= (int) $egg['id'] ?>">
    <section class="card mb-4">
        <div class="card-body row g-3">
            <div class="col-12">
                <label class="form-label" for="name"><?= e(t('games.server_name')) ?></label>
                <input class="form-control" id="name" name="name" maxlength="60" value="<?= e($old['name'] ?? '') ?>" required>
            </div>
            <?php if ($admin): ?>
            <div class="col-12">
                <label class="form-label" for="node"><?= e(t('games.node')) ?></label>
                <select class="form-select" id="node" name="node" aria-describedby="game-node-help">
                    <option value="0"><?= e(t('games.node_auto')) ?></option>
                    <?php foreach ($nodes as $node): ?>
                        <option value="<?= $node['id'] ?>"<?= $node['maintenance'] ? ' disabled' : '' ?><?= $wert('node', 0) === $node['id'] ? ' selected' : '' ?>>
                            <?= e($node['name']) ?> · <?= e($node['maintenance'] ? t('games.node_maintenance') : t('games.node_capacity', [
                                'memory' => $node['memory'] === null ? t('games.node_unlimited') : (string) $node['memory'] . ' MB',
                                'disk' => $node['disk'] === null ? t('games.node_unlimited') : (string) $node['disk'] . ' MB',
                            ])) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text" id="game-node-help"><?= e(t($nodes === [] ? 'games.node_empty' : 'games.node_hint')) ?></div>
            </div>
            <?php endif; ?>
            <div class="col-md-4">
                <label class="form-label" for="memory"><?= e(t('games.memory')) ?></label>
                <input class="form-control" id="memory" name="memory" type="number" min="256" value="<?= $wert('memory', $form['memory']) ?>"<?= $form['memory_max'] === null ? '' : ' max="' . $form['memory_max'] . '"' ?> required>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="disk"><?= e(t('games.disk')) ?></label>
                <input class="form-control" id="disk" name="disk" type="number" min="512" value="<?= $wert('disk', $form['disk']) ?>"<?= $form['disk_max'] === null ? '' : ' max="' . $form['disk_max'] . '"' ?> required>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="cpu"><?= e(t('games.cpu')) ?></label>
                <input class="form-control" id="cpu" name="cpu" type="number" min="<?= $admin ? 0 : 1 ?>" max="<?= $form['cpu_max'] ?>" value="<?= $wert('cpu', $form['cpu']) ?>" required>
                <?php if ($admin): ?><div class="form-text"><?= e(t('games.cpu_hint')) ?></div><?php endif; ?>
            </div>
        </div>
    </section>

    <?php if ($egg['variables'] !== []): ?>
    <section class="card mb-4">
        <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('eggs.variables')) ?></h2></div>
        <div class="card-body row g-3">
            <p class="text-secondary mb-0"><?= e(t('games.variables_hint')) ?></p>
            <?php foreach ($egg['variables'] as $n => $v): $id = 'env-' . $n; $jetzt = is_scalar($old['env'][$v['env']] ?? null) ? (string) $old['env'][$v['env']] : $v['default']; ?>
            <div class="col-md-6">
                <label class="form-label" for="<?= $id ?>"><?= e($v['name']) ?><?php if ($v['required']): ?> <span class="text-danger" aria-hidden="true">*</span><?php endif; ?></label>
                <?php if ($v['options'] !== []): ?>
                <select class="form-select" id="<?= $id ?>" name="env[<?= e($v['env']) ?>]"<?= $v['required'] ? ' required' : '' ?>>
                    <?php foreach ($v['options'] as $o): ?><option value="<?= e($o) ?>"<?= $o === $jetzt ? ' selected' : '' ?>><?= e($o === '' ? '–' : $o) ?></option><?php endforeach; ?>
                </select>
                <?php else: ?>
                <input class="form-control" id="<?= $id ?>" name="env[<?= e($v['env']) ?>]" value="<?= e($jetzt) ?>" autocapitalize="none" spellcheck="false"<?= $v['required'] ? ' required' : '' ?>>
                <?php endif; ?>
                <?php if ($v['description'] !== ''): ?><div class="form-text text-break"><?= e($v['description']) ?></div><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <button class="btn btn-primary" type="submit"><?= e(t('games.install')) ?></button>
    <a class="btn sv-chip" href="/games"><?= e(t('common.cancel')) ?></a>
</form>
<?php endif; ?>
