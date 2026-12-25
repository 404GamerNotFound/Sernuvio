<?php
/**
 * Git-Anbindung einer Webseite.
 *
 * @var array<string, mixed> $website
 * @var ?array<string, mixed> $repository  Ohne Geheimnis; null = noch nicht verbunden
 * @var bool $cloned
 * @var list<array<string, mixed>> $commits
 * @var ?int $behind
 * @var list<string> $branches             Branches, die im Klon liegen
 * @var list<array<string, mixed>> $jobs
 * @var bool $busy
 * @var ?string $gitVersion                null = git liegt nicht vor
 * @var string $targetPath
 * @var string $websiteDir             wo ein eigenes Ziel liegen darf (GitManager::targetBase())
 * @var string $base                   Ziel der Formulare; für Webseiten auf einem Hosting-Knoten
 *                                     /websites/{id}/hosting/git (HostedGitController)
 */
use Sernuvio\Core\GitManager;
use Sernuvio\Core\SiteIsolation;

$id = (int) $website['id'];
$base ??= '/websites/' . $id . '/git';

$jobBadge = [
    GitManager::JOB_PENDING => ['secondary', 'settings.job_pending'],
    GitManager::JOB_RUNNING => ['info', 'settings.job_running'],
    GitManager::JOB_DONE => ['success', 'settings.job_done'],
    GitManager::JOB_FAILED => ['danger', 'settings.job_failed'],
];

$mode = $repository === null ? 'none' : (string) $repository['auth_mode'];
$deployed = $repository === null ? '' : (string) $repository['last_commit'];
?>
<?php if ($gitVersion === null): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div>
            <div class="fw-medium"><?= e(t('git.missing_title')) ?></div>
            <div class="small"><?= e(t('git.missing_hint')) ?></div>
        </div>
    </div>
<?php endif; ?>

<?php if ($repository === null): ?>
    <div class="card mb-3">
        <div class="card-header bg-transparent d-flex align-items-center gap-2">
            <?= icon('git', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('git.title')) ?></span>
        </div>
        <div class="card-body">
            <p class="text-secondary mb-0"><?= e(t('git.intro')) ?></p>
        </div>
    </div>
<?php else: ?>
    <div class="card mb-3"<?= $busy ? ' data-sv-poll="5"' : '' ?>>
        <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
            <span class="d-flex align-items-center gap-2">
                <?= icon('git', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('git.title')) ?></span>
                <?php if (!$cloned): ?>
                    <span class="badge text-bg-secondary"><?= e(t('git.state_pending')) ?></span>
                <?php elseif ($behind === null || $deployed === ''): ?>
                    <span class="badge text-bg-info"><?= e(t('git.state_cloned')) ?></span>
                <?php elseif ($behind === 0): ?>
                    <span class="badge text-bg-success"><?= e(t('git.state_current')) ?></span>
                <?php else: ?>
                    <span class="badge text-bg-warning"><?= e(t('git.state_behind', ['count' => $behind])) ?></span>
                <?php endif; ?>
            </span>
            <?php if ($busy): ?>
                <span class="small text-secondary"><?= e(t('settings.auto_refresh')) ?></span>
            <?php endif; ?>
        </div>

        <div class="card-body">
            <dl class="sv-kv mb-3">
                <dt><?= e(t('git.url')) ?></dt>
                <dd class="sv-mono text-break"><?= e((string) $repository['url']) ?></dd>
                <dt><?= e(t('git.branch')) ?></dt>
                <dd class="sv-mono"><?= e((string) $repository['branch']) ?></dd>
                <dt><?= e(t('git.auth')) ?></dt>
                <dd><?= e(t('git.auth_' . $mode)) ?></dd>
                <dt><?= e(t('git.target')) ?></dt>
                <dd class="sv-mono text-break"><?= e($targetPath) ?></dd>
                <?php if ($deployed !== ''): ?>
                    <dt><?= e(t('git.deployed')) ?></dt>
                    <dd>
                        <code class="sv-mono"><?= e(substr($deployed, 0, 8)) ?></code>
                        <?php if ((string) $repository['last_deployed_at'] !== ''): ?>
                            <span class="text-secondary small ms-1"><?= e((string) $repository['last_deployed_at']) ?></span>
                        <?php endif; ?>
                    </dd>
                <?php endif; ?>
            </dl>

            <?php if (!$cloned): ?>
                <div class="alert alert-info d-flex align-items-start gap-2" role="alert">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?>
                    <div><?= e(t('git.not_cloned_hint')) ?></div>
                </div>
            <?php endif; ?>

            <div class="d-flex flex-wrap gap-2">
                <form method="post" action="<?= e($base) ?>/pull">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2"
                            <?= $busy ? 'disabled' : '' ?>>
                        <?= icon($cloned ? 'refresh' : 'download') ?>
                        <span><?= e($cloned ? t('git.update') : t('git.clone')) ?></span>
                    </button>
                </form>

                <?php if ($cloned): ?>
                    <form method="post" action="<?= e($base) ?>/fetch">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn sv-chip d-inline-flex align-items-center gap-2"
                                <?= $busy ? 'disabled' : '' ?>>
                            <?= icon('download') ?><span><?= e(t('git.fetch_only')) ?></span>
                        </button>
                    </form>

                    <form method="post" action="<?= e($base) ?>/deploy">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn sv-chip d-inline-flex align-items-center gap-2"
                                <?= $busy ? 'disabled' : '' ?>>
                            <?= icon('upload') ?><span><?= e(t('git.deploy_only')) ?></span>
                        </button>
                    </form>
                <?php endif; ?>

                <form method="post" action="<?= e($base) ?>/probe">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn sv-chip d-inline-flex align-items-center gap-2"
                            <?= $busy ? 'disabled' : '' ?>>
                        <?= icon('link') ?><span><?= e(t('git.probe')) ?></span>
                    </button>
                </form>
            </div>

            <p class="small text-secondary mt-3 mb-0 d-inline-flex align-items-start gap-1">
                <?= icon('info', 'mt-1 flex-shrink-0') ?>
                <span><?= e(t('git.deploy_hint')) ?></span>
            </p>

            <?php if ($repository !== null): ?>
                <?php $hatWebhook = isset($repository['has_webhook'])
                    ? (int) $repository['has_webhook'] === 1
                    : (string) ($repository['webhook_secret_encrypted'] ?? '') !== ''; ?>
                <div class="mt-3">
                    <form method="post" action="<?= e($base) ?>/webhook" class="d-flex flex-wrap align-items-center gap-2">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn sv-chip d-inline-flex align-items-center gap-2"
                                <?= $busy ? 'disabled' : '' ?>>
                            <?= icon('key') ?><span><?= e(t($hatWebhook ? 'git.webhook_rotate' : 'git.webhook_create')) ?></span>
                        </button>
                        <span class="small text-secondary"><?= e(t($hatWebhook ? 'git.webhook_active' : 'git.webhook_none')) ?></span>
                    </form>
                    <p class="small text-secondary mt-2 mb-0"><?= e(t('git.webhook_hint')) ?></p>
                </div>
                <?php $composerAn = (int) ($repository['composer_after_deploy'] ?? 0) === 1; ?>
                <div class="mt-3">
                    <form method="post" action="<?= e($base) ?>/composer" class="d-flex flex-wrap align-items-center gap-2">
                        <?= csrf_field() ?>
                        <input type="hidden" name="enabled" value="<?= $composerAn ? '0' : '1' ?>">
                        <button type="submit" class="btn sv-chip d-inline-flex align-items-center gap-2"
                                <?= $busy ? 'disabled' : '' ?>>
                            <?= icon('check') ?><span><?= e(t($composerAn ? 'git.composer_disable' : 'git.composer_enable')) ?></span>
                        </button>
                        <span class="small text-secondary"><?= e(t($composerAn ? 'git.composer_active' : 'git.composer_none')) ?></span>
                    </form>
                    <p class="small text-secondary mt-2 mb-0"><?= e(t('git.composer_hint')) ?></p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($mode === 'key'): ?>
        <div class="card mb-3">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('key', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('git.deploy_key')) ?></span>
            </div>
            <div class="card-body">
                <?php if ((string) $repository['public_key'] !== ''): ?>
                    <p class="small text-secondary"><?= e(t('git.deploy_key_hint')) ?></p>
                    <div class="d-flex align-items-start gap-2">
                        <pre class="sv-output flex-grow-1 mb-0"><?= e((string) $repository['public_key']) ?></pre>
                        <button type="button" class="btn btn-sm sv-chip flex-shrink-0"
                                data-sv-copy="<?= e((string) $repository['public_key']) ?>"
                                data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                    </div>
                <?php else: ?>
                    <p class="small text-secondary mb-0"><?= e(t('git.deploy_key_own')) ?></p>
                <?php endif; ?>

                <form method="post" action="<?= e($base) ?>/key" class="mt-3"
                      data-sv-confirm="<?= e(t('git.key_confirm')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
                        <?= icon('key') ?><span><?= e(t('git.key_new')) ?></span>
                    </button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($commits !== []): ?>
        <div class="card mb-3">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('clock', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('git.history')) ?></span>
                <span class="small text-secondary ms-auto sv-mono"><?= e((string) $repository['branch']) ?></span>
            </div>
            <div class="list-group list-group-flush">
                <?php foreach ($commits as $index => $commit): ?>
                    <div class="list-group-item">
                        <div class="d-flex flex-wrap align-items-baseline gap-2">
                            <code class="sv-mono small"><?= e($commit['short']) ?></code>
                            <span class="text-break"><?= e($commit['subject']) ?></span>
                            <?php if ($commit['commit'] === $deployed): ?>
                                <span class="badge text-bg-success-subtle text-success-emphasis">
                                    <?= e(t('git.commit_live')) ?>
                                </span>
                            <?php elseif ($deployed !== '' && $index === 0): ?>
                                <span class="badge text-bg-warning-subtle text-warning-emphasis">
                                    <?= e(t('git.commit_newest')) ?>
                                </span>
                            <?php endif; ?>
                            <span class="small text-secondary ms-auto">
                                <?= e($commit['author']) ?> ·
                                <?= e(date('d.m.Y H:i', (int) strtotime((string) $commit['date']))) ?>
                            </span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('settings', 'text-secondary') ?>
        <span class="fw-medium"><?= e($repository === null ? t('git.connect') : t('git.settings')) ?></span>
    </div>
    <div class="card-body">
        <form method="post" action="<?= e($base) ?>" data-sv-switch="auth_mode">
            <?= csrf_field() ?>

            <div class="row g-3">
                <div class="col-12 col-lg-8">
                    <label class="form-label" for="sv-git-url"><?= e(t('git.url')) ?></label>
                    <input type="text" class="form-control sv-mono" id="sv-git-url" name="url" required
                           spellcheck="false" autocapitalize="off" autocomplete="off"
                           value="<?= e($repository === null ? '' : (string) $repository['url']) ?>"
                           placeholder="https://github.com/benutzer/projekt.git">
                    <div class="form-text"><?= e(t('git.url_hint')) ?></div>
                </div>

                <div class="col-12 col-lg-4">
                    <label class="form-label" for="sv-git-branch"><?= e(t('git.branch')) ?></label>
                    <input type="text" class="form-control sv-mono" id="sv-git-branch" name="branch"
                           spellcheck="false" autocapitalize="off" autocomplete="off"
                           list="<?= $branches === [] ? '' : 'sv-git-branches' ?>"
                           value="<?= e($repository === null ? 'main' : (string) $repository['branch']) ?>"
                           placeholder="main">
                    <?php if ($branches !== []): ?>
                        <datalist id="sv-git-branches">
                            <?php foreach ($branches as $branch): ?>
                                <option value="<?= e($branch) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                        <div class="form-text"><?= e(t('git.branch_known', ['count' => count($branches)])) ?></div>
                    <?php endif; ?>
                </div>

                <div class="col-12">
                    <label class="form-label" for="sv-git-target"><?= e(t('git.target')) ?></label>
                    <input type="text" class="form-control sv-mono" id="sv-git-target" name="target_path"
                           spellcheck="false" autocapitalize="off" autocomplete="off"
                           value="<?= e($repository === null ? '' : (string) $repository['target_path']) ?>"
                           placeholder="<?= e(SiteIsolation::displayRoot($website)) ?>">
                    <div class="form-text"><?= e(t('git.target_hint', ['dir' => $websiteDir])) ?></div>
                </div>

                <div class="col-12">
                    <span class="form-label d-block"><?= e(t('git.auth')) ?></span>

                    <?php foreach (['none', 'token', 'key'] as $option): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="auth_mode"
                                   id="sv-git-auth-<?= e($option) ?>" value="<?= e($option) ?>"
                                   <?= $mode === $option ? 'checked' : '' ?>>
                            <label class="form-check-label" for="sv-git-auth-<?= e($option) ?>">
                                <?= e(t('git.auth_' . $option)) ?>
                                <span class="d-block small text-secondary"><?= e(t('git.auth_' . $option . '_hint')) ?></span>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Zugang über Token (HTTPS) -->
                <div class="col-12" data-sv-case="auth_mode:token">
                    <div class="border rounded p-3">
                        <div class="row g-3">
                            <div class="col-12 col-lg-5">
                                <label class="form-label" for="sv-git-username"><?= e(t('git.username')) ?></label>
                                <input type="text" class="form-control sv-mono" id="sv-git-username" name="username"
                                       spellcheck="false" autocapitalize="off" autocomplete="off"
                                       value="<?= e($repository === null ? '' : (string) $repository['username']) ?>"
                                       placeholder="x-access-token">
                                <div class="form-text"><?= e(t('git.username_hint')) ?></div>
                            </div>
                            <div class="col-12 col-lg-7">
                                <label class="form-label" for="sv-git-token"><?= e(t('git.token')) ?></label>
                                <input type="password" class="form-control sv-mono" id="sv-git-token" name="secret"
                                       autocomplete="new-password"
                                       placeholder="<?= e($mode === 'token' && ($repository['has_secret'] ?? 0)
                                           ? t('git.secret_kept')
                                           : t('git.token_placeholder')) ?>">
                                <div class="form-text"><?= e(t('git.token_hint')) ?></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Zugang über Deploy-Key (SSH) -->
                <div class="col-12" data-sv-case="auth_mode:key">
                    <div class="border rounded p-3" data-sv-switch="key_source">
                        <label class="form-label" for="sv-git-keysource"><?= e(t('git.key_source')) ?></label>
                        <select class="form-select" id="sv-git-keysource" name="key_source">
                            <option value="generate"><?= e(t('git.key_generate')) ?></option>
                            <option value="own" <?= $mode === 'key' && (string) $repository['public_key'] === ''
                                && ($repository['has_secret'] ?? 0) ? 'selected' : '' ?>>
                                <?= e(t('git.key_own')) ?>
                            </option>
                        </select>
                        <div class="form-text"><?= e(t('git.key_source_hint')) ?></div>

                        <div class="mt-3" data-sv-case="key_source:own">
                            <label class="form-label" for="sv-git-key"><?= e(t('git.key_private')) ?></label>
                            <textarea class="form-control sv-mono" id="sv-git-key" name="secret" rows="6"
                                      spellcheck="false" autocapitalize="off"
                                      placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"></textarea>
                            <div class="form-text"><?= e(t('git.key_private_hint')) ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2 mt-3">
                <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2">
                    <?= icon($repository === null ? 'link' : 'check') ?>
                    <span><?= e($repository === null ? t('git.connect') : t('common.save')) ?></span>
                </button>
            </div>
        </form>
    </div>
</div>

<?php if ($repository !== null): ?>
    <?php if ($jobs !== []): ?>
        <div class="card mb-3">
            <div class="card-header bg-transparent fw-medium"><?= e(t('settings.jobs')) ?></div>
            <div class="list-group list-group-flush">
                <?php foreach ($jobs as $job): ?>
                    <?php [$jTone, $jLabel] = $jobBadge[$job['status']] ?? $jobBadge[GitManager::JOB_PENDING]; ?>
                    <div class="list-group-item">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="badge text-bg-<?= e($jTone) ?>"><?= e(t($jLabel)) ?></span>
                            <span class="fw-medium"><?= e(t('git.action_' . (string) $job['action'])) ?></span>
                            <span class="small text-secondary ms-auto"><?= e((string) ($job['created_at'] ?? '')) ?></span>
                            <?php if (($job['log'] ?? '') !== ''): ?>
                                <a class="small text-decoration-none" data-bs-toggle="collapse"
                                   href="#sv-git-job-<?= e((string) $job['id']) ?>" role="button">
                                    <?= e(t('settings.show_log')) ?>
                                </a>
                            <?php endif; ?>
                        </div>
                        <?php if (($job['log'] ?? '') !== ''): ?>
                            <div class="collapse mt-2" id="sv-git-job-<?= e((string) $job['id']) ?>">
                                <pre class="sv-output mb-0"><?= e((string) $job['log']) ?></pre>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div class="min-w-0">
                <div class="fw-medium"><?= e(t('git.disconnect')) ?></div>
                <div class="small text-secondary"><?= e(t('git.disconnect_hint')) ?></div>
            </div>
            <form method="post" action="<?= e($base) ?>/delete" class="d-flex flex-wrap align-items-center gap-3"
                  data-sv-confirm="<?= e(t('git.disconnect_confirm')) ?>">
                <?= csrf_field() ?>
                <div class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" value="1" id="sv-git-remove"
                           name="remove_clone" <?= $cloned ? 'checked' : 'disabled' ?>>
                    <label class="form-check-label small" for="sv-git-remove"><?= e(t('git.remove_clone')) ?></label>
                </div>
                <button type="submit" class="btn btn-outline-danger d-inline-flex align-items-center gap-2">
                    <?= icon('delete') ?><span><?= e(t('git.disconnect')) ?></span>
                </button>
            </form>
        </div>
    </div>
<?php endif; ?>
