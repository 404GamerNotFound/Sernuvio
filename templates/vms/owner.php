<?php /** @var string $id @var list<array<string, mixed>> $users @var int $selected */ ?>
<select class="form-select" id="<?= e($id) ?>" name="owner_id">
    <option value="0"><?= e(t('vms.no_owner')) ?></option>
    <?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>"<?= (int) $u['id'] === $selected ? ' selected' : '' ?>><?= e($u['name'] . ' (' . $u['email'] . ')') ?></option><?php endforeach; ?>
</select>
