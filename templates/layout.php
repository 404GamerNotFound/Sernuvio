<?php
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Migrator;
use Sernuvio\Core\SystemCheck;
use Sernuvio\Core\Translator;
use Sernuvio\Core\View;

$currentPath = '/' . trim((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? ''), '/');
$breadcrumb = $breadcrumb ?? [];
$sidebar = View::partial('partials/sidebar', ['currentPath' => $currentPath]);
?>
<!doctype html>
<html lang="<?= e(Translator::locale()) ?>">
<head>
    <?= View::partial('partials/head', ['title' => $title ?? '', 'styles' => $styles ?? []]) ?>
</head>
<body>
<div class="sv-shell">
    <aside class="sv-sidebar sv-sidebar-panel d-none d-lg-flex"><?= $sidebar ?></aside>

    <div class="offcanvas offcanvas-start sv-sidebar-panel d-lg-none" tabindex="-1" id="svSidebar"
         aria-label="<?= e(t('nav.menu')) ?>" style="--bs-offcanvas-width: var(--sv-sidebar-width)">
        <?= View::partial('partials/sidebar', ['currentPath' => $currentPath, 'offcanvas' => true]) ?>
    </div>

    <div class="sv-main">
        <?= View::partial('partials/topbar', ['breadcrumb' => $breadcrumb]) ?>
        <main class="sv-content">
            <?php
            $pendingMigrations = Auth::isAdmin() ? Migrator::pendingForApp() : [];

            // Einrichtung: nur die schnellen Punkte, die auf jeder Seite tragbar sind.
            // Die Migrationen stehen schon im Banner darüber und bleiben hier außen vor.
            $setupOpen = [];
            if (Auth::isAdmin()) {
                $setupInstalled = SystemCheck::installed();

                foreach ((new SystemCheck())->quick() as $check) {
                    if ($check['state'] === SystemCheck::FAIL && $check['id'] !== 'database') {
                        $setupOpen[] = $check;
                    }
                }
            }
            ?>
            <?php if (Auth::isAdmin() && (!$setupInstalled || $setupOpen !== [])): ?>
                <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div class="min-w-0">
                        <div class="fw-medium">
                            <?= e($setupOpen === []
                                ? t('setup.not_run')
                                : t('setup.incomplete', ['count' => count($setupOpen)])) ?>
                        </div>
                        <?php if ($setupOpen !== []): ?>
                            <div class="small">
                                <?= e(implode(', ', array_map(
                                    static fn (array $c): string => $c['label'] . ': ' . $c['detail'],
                                    array_slice($setupOpen, 0, 3)
                                ))) ?>
                            </div>
                        <?php endif; ?>
                        <div class="small mt-1">
                            <code class="sv-mono">sudo ./install.sh</code>
                            · <a href="/settings/system"><?= e(t('setup.show_checks')) ?></a>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
            <?php if ($pendingMigrations !== []): ?>
                <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div>
                        <div><?= e(t('migrations.pending', ['count' => count($pendingMigrations)])) ?></div>
                        <code class="sv-mono d-block mt-1">php bin/migrate.php</code>
                        <div class="small text-secondary mt-1"><?= e(implode(', ', $pendingMigrations)) ?></div>
                    </div>
                </div>
            <?php endif; ?>
            <?= View::partial('partials/flash', ['messages' => Flash::pull()]) ?>
            <?= $content ?>
        </main>
    </div>
</div>
<script src="<?= e(asset('/assets/vendor/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset('/assets/app.js')) ?>"></script>
<?php
/**
 * Seiteneigene Skripte.
 *
 * Nicht alles gehört in jede Seite: xterm.js sind knapp 300 KB, die nur zwei
 * Seiten brauchen. Eine Ansicht gibt über $scripts an, was sie zusätzlich
 * braucht; der Pfad kommt aus der Ansicht und nie aus einer Eingabe.
 */
foreach (($scripts ?? []) as $script): ?>
<script src="<?= e(asset($script)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
