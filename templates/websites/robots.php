<?php
/**
 * robots.txt einer Webseite (Core\RobotsTxt): Art, Vorlagen, Editor mit
 * Prüfung, noindex und ein Tester für einzelne Adressen.
 *
 * @var ?array{mode: string, content: string, noindex: bool, configured: bool} $robots
 * @var array<string, mixed> $website
 * @var bool $canEdit
 * @var bool $managed
 * @var string $url
 */
use Sernuvio\Core\RobotsTxt;

$robots ??= ['mode' => 'site', 'content' => '', 'noindex' => false, 'configured' => false];
$eigene = RobotsTxt::siteFile($website);
$inhalt = $robots['content'] !== '' ? $robots['content']
    : ($eigene ?? RobotsTxt::applyPreset('', 'allow_all', (string) $website['domain'], (bool) ($website['ssl_enabled'] ?? false)));
$hinweise = RobotsTxt::lint($inhalt);
$farbe = ['error' => 'danger', 'warn' => 'warning', 'info' => 'secondary'];
$aus = $canEdit ? '' : 'disabled';

$testAgent = trim((string) ($_GET['robots_agent'] ?? ''));
$testUrl = trim((string) ($_GET['robots_url'] ?? ''));
$test = $testAgent !== '' && $testUrl !== '' && strlen($testAgent) <= 80 && strlen($testUrl) <= 2000
    ? RobotsTxt::test($robots['mode'] === 'managed' ? $robots['content'] : ($eigene ?? ''), $testAgent, $testUrl) : null;
?>
<section class="card mb-3" id="sv-robots">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center gap-2">
        <?= icon('files', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('robots.title')) ?></span>
        <span class="badge <?= $robots['mode'] === 'managed' ? 'text-bg-success' : 'text-bg-secondary' ?> ms-auto">
            <?= e(t('robots.mode_' . $robots['mode'] . '_short')) ?></span>
        <?php if ($robots['noindex']): ?>
            <span class="badge text-bg-warning">noindex</span>
        <?php endif; ?>
    </div>
    <form method="post" action="<?= e($url) ?>/robots" class="card-body">
        <?= csrf_field() ?>
        <p class="small text-secondary"><?= e(t('robots.intro')) ?></p>

        <div class="mb-3">
            <?php foreach (RobotsTxt::MODES as $modus): ?>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="mode" id="sv-robots-<?= e($modus) ?>" value="<?= e($modus) ?>"
                           <?= $robots['mode'] === $modus ? 'checked' : '' ?> <?= $aus ?>>
                    <label class="form-check-label" for="sv-robots-<?= e($modus) ?>">
                        <?= e(t('robots.mode_' . $modus)) ?>
                        <span class="d-block small text-secondary"><?= e(t('robots.mode_' . $modus . '_hint')) ?></span>
                    </label>
                </div>
            <?php endforeach; ?>
            <?php if ($eigene !== null): ?>
                <div class="small mt-2 <?= $robots['mode'] === 'managed' ? 'text-warning-emphasis' : 'text-secondary' ?>">
                    <?= e($robots['mode'] === 'managed' ? t('robots.site_file_hidden') : t('robots.site_file_present')) ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($canEdit): ?>
            <div class="mb-2 small text-secondary"><?= e(t('robots.presets')) ?></div>
            <div class="d-flex flex-wrap gap-2 mb-3">
                <?php foreach (RobotsTxt::PRESETS as $vorlage): ?>
                    <button type="submit" name="preset" value="<?= e($vorlage) ?>" class="btn btn-sm sv-chip"
                            title="<?= e(t('robots.preset_' . $vorlage . '_hint')) ?>"><?= e(t('robots.preset_' . $vorlage)) ?></button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <label class="form-label" for="sv-robots-content"><?= e(t('robots.content')) ?></label>
        <textarea class="form-control form-control-sm sv-mono" id="sv-robots-content" name="content" rows="12" spellcheck="false"
                  <?= $canEdit ? '' : 'readonly' ?>><?= e($inhalt) ?></textarea>

        <?php if ($hinweise !== []): ?>
            <ul class="list-unstyled small mt-2 mb-0">
                <?php foreach ($hinweise as $h): ?>
                    <li class="d-flex gap-2 align-items-start mb-1">
                        <span class="badge text-bg-<?= e($farbe[$h['level']]) ?>"><?= e(t('robots.level_' . $h['level'])) ?></span>
                        <span><?= $h['line'] > 0 ? e(t('robots.line', ['line' => $h['line']])) . ' ' : '' ?><?= e(t('robots.' . $h['key'], $h['params'])) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <div class="small text-success mt-2"><?= e(t('robots.lint_ok')) ?></div>
        <?php endif; ?>

        <div class="form-check form-switch mt-3">
            <input class="form-check-input" type="checkbox" role="switch" id="sv-robots-noindex" name="noindex" value="1"
                   <?= $robots['noindex'] ? 'checked' : '' ?> <?= $aus ?>>
            <label class="form-check-label" for="sv-robots-noindex">
                <?= e(t('robots.noindex')) ?>
                <span class="d-block small text-secondary"><?= e(t('robots.noindex_hint')) ?></span>
            </label>
        </div>

        <?php if ($canEdit): ?>
            <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
                <button type="submit" class="btn btn-sm btn-primary"><?= e(t('common.save')) ?></button>
                <span class="small text-secondary"><?= e($managed ? t('blocking.applies') : t('blocking.not_managed')) ?></span>
            </div>
        <?php else: ?>
            <p class="small text-secondary mt-3 mb-0"><?= e(t('blocking.read_only')) ?></p>
        <?php endif; ?>
    </form>

    <form method="get" action="<?= e($url) ?>#sv-robots" class="card-body border-top">
        <input type="hidden" name="tab" value="security">
        <div class="fw-medium mb-2"><?= e(t('robots.tester')) ?></div>
        <div class="row g-2 align-items-end">
            <div class="col-12 col-md-4">
                <label class="form-label small" for="sv-robots-agent"><?= e(t('robots.tester_agent')) ?></label>
                <input type="text" class="form-control form-control-sm sv-mono" id="sv-robots-agent" name="robots_agent" maxlength="80"
                       value="<?= e($testAgent !== '' ? $testAgent : 'Googlebot') ?>" list="sv-robots-agents">
                <datalist id="sv-robots-agents">
                    <?php foreach (['Googlebot', 'Googlebot-Image', 'Bingbot', 'GPTBot', 'ClaudeBot', 'Google-Extended', 'CCBot', 'AhrefsBot', 'SemrushBot'] as $name): ?>
                        <option value="<?= e($name) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="col-12 col-md-6">
                <label class="form-label small" for="sv-robots-url"><?= e(t('robots.tester_url')) ?></label>
                <input type="text" class="form-control form-control-sm sv-mono" id="sv-robots-url" name="robots_url" maxlength="2000"
                       value="<?= e($testUrl !== '' ? $testUrl : '/') ?>" placeholder="/shop/warenkorb?id=1">
            </div>
            <div class="col-12 col-md-2">
                <button type="submit" class="btn btn-sm sv-chip w-100"><?= e(t('robots.tester_run')) ?></button>
            </div>
        </div>
        <?php if ($test !== null): ?>
            <div class="alert alert-<?= $test['allowed'] ? 'success' : 'warning' ?> small mt-3 mb-0">
                <strong><?= e($test['allowed'] ? t('robots.tester_allowed', ['agent' => $testAgent, 'url' => RobotsTxt::pathOf($testUrl)])
                    : t('robots.tester_blocked', ['agent' => $testAgent, 'url' => RobotsTxt::pathOf($testUrl)])) ?></strong>
                <div class="mt-1">
                    <?= e($test['group'] === '' ? t('robots.tester_no_group')
                        : t('robots.tester_group', ['group' => $test['group']]) . ' ' . ($test['rule'] === null ? t('robots.tester_no_rule')
                            : t('robots.tester_rule', ['rule' => $test['rule'], 'line' => $test['line']]))) ?>
                </div>
            </div>
        <?php endif; ?>
        <div class="form-text"><?= e(t('robots.tester_hint')) ?></div>
    </form>
</section>
