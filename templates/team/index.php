<?php
/** @var list<array<string, mixed>> $members @var int $minLength */
?>
<div class="mb-4">
    <h1 class="h3 mb-1"><?= e(t('team.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('team.intro')) ?></p>
</div>
<?php if ($members !== []): ?>
    <ul class="list-group mb-4">
        <?php foreach ($members as $m): ?>
            <li class="list-group-item d-flex flex-wrap align-items-center justify-content-between gap-2">
                <span class="text-break"><?= e($m['email']) ?></span>
                <span class="d-flex flex-wrap gap-2">
                    <form method="post" action="/team/<?= (int) $m['id'] ?>" class="d-flex gap-2">
                        <?= csrf_field() ?>
                        <select name="level" class="form-select form-select-sm" aria-label="<?= e(t('team.level')) ?>">
                            <?php foreach (['read', 'manage'] as $stufe): ?>
                                <option value="<?= $stufe ?>" <?= $m['level'] === $stufe ? 'selected' : '' ?>><?= e(t('team.level_' . $stufe)) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-sm sv-chip"><?= e(t('common.save')) ?></button>
                    </form>
                    <form method="post" action="/team/<?= (int) $m['id'] ?>/remove" data-sv-confirm="<?= e(t('team.remove_confirm', ['email' => (string) $m['email']])) ?>">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('team.remove')) ?></button>
                    </form>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<form method="post" action="/team" class="card card-body" style="max-width: 40rem">
    <?= csrf_field() ?>
    <h2 class="h5 mb-3"><?= e(t('team.add')) ?></h2>
    <label class="form-label" for="team-email"><?= e(t('users.email')) ?></label>
    <input class="form-control mb-3" type="email" id="team-email" name="email" required maxlength="190" autocomplete="off">
    <label class="form-label" for="team-password"><?= e(t('users.password')) ?></label>
    <input class="form-control" type="password" id="team-password" name="password" required minlength="<?= $minLength ?>" autocomplete="new-password">
    <div class="form-text mb-3"><?= e(t('team.password_hint')) ?></div>
    <label class="form-label" for="team-level"><?= e(t('team.level')) ?></label>
    <select class="form-select" id="team-level" name="level">
        <option value="read"><?= e(t('team.level_read')) ?></option>
        <option value="manage"><?= e(t('team.level_manage')) ?></option>
    </select>
    <div class="form-text mb-3"><?= e(t('team.level_hint')) ?></div>
    <div><button type="submit" class="btn btn-primary"><?= e(t('team.add')) ?></button></div>
</form>
