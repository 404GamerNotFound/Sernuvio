<?php
/**
 * Die Terminalfläche.
 *
 * Alles, was das Skript braucht, steht in Datenattributen: die strenge CSP
 * lässt keinen Code im Markup zu, und Übersetzungen gehören ohnehin nicht ins
 * Skript.
 *
 * @var string $openUrl   Adresse, an die der Beginn gemeldet wird
 * @var string $hint      Ein Satz darüber, wo diese Shell landet
 * @var bool   $ready
 * @var string $notReady
 * @var array<int|string, string> $servers  Auswahl des Zielservers, leer wenn es nur einen gibt
 */
$servers ??= [];
$gewaehlt = \Sernuvio\Core\Input::query('server');
?>
<?php if (!$ready): ?>
    <div class="alert alert-warning mb-0" role="alert"><?= e($notReady) ?></div>
<?php else: ?>
    <div class="sv-terminal" data-sv-terminal
         data-sv-terminal-open="<?= e($openUrl) ?>"
         data-sv-terminal-csrf="<?= e(\Sernuvio\Core\Csrf::token()) ?>"
         data-sv-text-connecting="<?= e(t('terminal.connecting')) ?>"
         data-sv-text-running="<?= e(t('terminal.running')) ?>"
         data-sv-text-closed="<?= e(t('terminal.closed')) ?>"
         data-sv-text-idle="<?= e(t('terminal.closed_idle')) ?>"
         data-sv-text-expired="<?= e(t('terminal.closed_expired')) ?>"
         data-sv-text-failed="<?= e(t('terminal.failed')) ?>">

        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
            <span class="d-flex align-items-center gap-2 flex-wrap">
                <?php if ($servers !== []): ?>
                    <label class="small text-secondary" for="sv-terminal-server"><?= e(t('terminal.server')) ?></label>
                    <select class="form-select form-select-sm w-auto" id="sv-terminal-server"
                            data-sv-terminal-server>
                        <option value="local"><?= e(t('terminal.server_local')) ?></option>
                        <?php foreach ($servers as $kennung => $name): ?>
                            <option value="<?= e((string) $kennung) ?>"<?= (string) $kennung === $gewaehlt ? ' selected' : '' ?>><?= e($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <span class="small text-secondary" data-sv-terminal-status><?= e(t('terminal.idle')) ?></span>
            </span>
            <span class="d-flex gap-2">
                <button type="button" class="btn btn-sm btn-primary" data-sv-terminal-start>
                    <?= e(t('terminal.start')) ?>
                </button>
                <button type="button" class="btn btn-sm sv-chip" data-sv-terminal-stop>
                    <?= e(t('terminal.stop')) ?>
                </button>
            </span>
        </div>

        <div class="sv-terminal-screen" data-sv-terminal-screen></div>

        <p class="small text-secondary mt-2 mb-0"><?= e($hint) ?></p>
    </div>
<?php endif; ?>
