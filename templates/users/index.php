<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('users.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('users.subtitle')) ?></p>
    </div>
    <button type="button" class="btn btn-primary d-inline-flex align-items-center gap-2"
            data-bs-toggle="modal" data-bs-target="#svNewUser">
        <?= icon('add') ?><span><?= e(t('users.add')) ?></span>
    </button>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col"><?= e(t('users.name')) ?></th>
                    <th scope="col"><?= e(t('users.email')) ?></th>
                    <th scope="col"><?= e(t('users.role')) ?></th>
                    <th scope="col"><?= e(t('plans.single')) ?></th>
                    <th scope="col"><?= e(t('users.access_count')) ?></th>
                    <th scope="col" class="text-end"><?= e(t('common.actions')) ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $user): ?>
                <?php $isAdminRow = \Sernuvio\Core\Role::isAdmin((string) $user['role']); ?>
                <tr>
                    <td>
                        <a class="text-decoration-none fw-medium" href="/users/<?= (int) $user['id'] ?>">
                            <?= e($user['name']) ?>
                        </a>
                    </td>
                    <td class="text-secondary"><?= e($user['email']) ?></td>
                    <td>
                        <span class="badge <?= $isAdminRow ? 'text-bg-primary' : 'text-bg-light border' ?>">
                            <?= e(t('role.' . $user['role'])) ?>
                        </span>
                    </td>
                    <td>
                        <?php if ($isAdminRow): ?>
                            <span class="small text-secondary">—</span>
                        <?php elseif (($user['plan_name'] ?? null) !== null): ?>
                            <a class="badge text-bg-light border text-decoration-none"
                               href="/plans/<?= (int) $user['plan_id'] ?>"><?= e($user['plan_name']) ?></a>
                            <span class="small text-secondary ms-1">
                                <?= e(t('plans.site_count', ['count' => (int) ($user['website_count'] ?? 0)])) ?>
                            </span>
                        <?php else: ?>
                            <span class="small text-secondary"><?= e(t('plan.none')) ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($isAdminRow): ?>
                            <span class="small text-secondary"><?= e(t('users.admin_all_access')) ?></span>
                        <?php else: ?>
                            <span class="badge text-bg-light border"><?= (int) $user['access_count'] ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end">
                        <div class="d-inline-flex gap-1">
                            <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                               href="/users/<?= (int) $user['id'] ?>" aria-label="<?= e(t('users.manage_access') . ': ' . $user['name']) ?>">
                                <?= icon('assign') ?>
                                <span class="d-none d-xl-inline"><?= e(t('users.manage_access')) ?></span>
                            </a>
                            <form method="post" action="/users/<?= (int) $user['id'] ?>/delete"
                                  data-sv-confirm="<?= e(t('users.delete_confirm')) ?>">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm btn-outline-danger"
                                        title="<?= e(t('common.delete')) ?>"><?= icon('delete') ?></button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="modal fade" id="svNewUser" tabindex="-1" aria-labelledby="svNewUserTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" action="/users" novalidate>
            <?= csrf_field() ?>
            <div class="modal-header">
                <h2 class="modal-title h5" id="svNewUserTitle"><?= e(t('users.add')) ?></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('common.close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label for="user-name" class="form-label"><?= e(t('users.name')) ?></label>
                    <input type="text" class="form-control" id="user-name" name="name" required>
                </div>
                <div class="mb-3">
                    <label for="user-email" class="form-label"><?= e(t('users.email')) ?></label>
                    <input type="email" class="form-control" id="user-email" name="email" required autocomplete="off">
                </div>
                <div class="mb-3">
                    <label for="user-password" class="form-label"><?= e(t('users.password')) ?></label>
                    <input type="password" class="form-control" id="user-password" name="password"
                           minlength="8" required autocomplete="new-password">
                    <div class="form-text"><?= e(t('users.password_hint', ['min' => 8])) ?></div>
                </div>
                <div>
                    <label for="user-role" class="form-label"><?= e(t('users.role')) ?></label>
                    <select class="form-select" id="user-role" name="role">
                        <?php foreach ($roles as $role): ?>
                            <option value="<?= e($role) ?>"<?= $role === 'user' ? ' selected' : '' ?>>
                                <?= e(t('role.' . $role)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text"><?= e(t('users.role_hint')) ?></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn sv-chip" data-bs-dismiss="modal"><?= e(t('common.cancel')) ?></button>
                <button type="submit" class="btn btn-primary"><?= e(t('users.add')) ?></button>
            </div>
        </form>
    </div>
</div>
