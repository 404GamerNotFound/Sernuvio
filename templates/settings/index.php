<?php
/**
 * Einstieg in die Einstellungen.
 *
 * @var int $changed Zahl der Betriebseinstellungen, die von der Vorgabe abweichen
 * @var list<array{url: string, icon: string, title: string, text: string, words: string}> $entries
 * @var list<array{url: string, icon: string, title: string, text: string, words: string}> $found
 * @var string $query
 */
use Sernuvio\Core\SettingsSearch;

?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('nav.settings')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('settings.hub_intro')) ?></p>
</div>

<?php // Mit JavaScript filtert app.js beim Tippen, ohne lädt das Formular die Treffer ?>
<form method="get" action="/settings" role="search" class="mb-4" data-sv-settings-search>
    <label class="visually-hidden" for="sv-settings-q"><?= e(t('settings.search')) ?></label>
    <div class="input-group">
        <span class="input-group-text"><?= icon('search') ?></span>
        <input type="search" class="form-control" id="sv-settings-q" name="q" value="<?= e($query) ?>" maxlength="100"
               placeholder="<?= e(t('settings.search_placeholder')) ?>" autocomplete="off" spellcheck="false">
    </div>
</form>

<section class="mb-4" id="sv-settings-found" aria-live="polite" <?= $query === '' ? 'hidden' : '' ?>>
    <div class="card">
        <div class="list-group list-group-flush">
            <?php $treffer = array_flip(array_column($found, 'url')); ?>
            <?php foreach ([...$found, ...array_filter($entries, static fn (array $x): bool => !isset($treffer[$x['url']]))] as $x): ?>
                <a class="list-group-item list-group-item-action align-items-center gap-3 py-2 <?= isset($treffer[$x['url']]) ? 'd-flex' : 'd-none' ?>"
                   href="<?= e($x['url']) ?>" data-words="<?= e($x['words']) ?>" data-title="<?= e(SettingsSearch::plain($x['title'])) ?>">
                    <?= icon($x['icon'], 'text-secondary flex-shrink-0') ?>
                    <span class="min-w-0 flex-grow-1">
                        <span class="fw-medium d-block"><?= e($x['title']) ?></span>
                        <span class="small text-secondary d-block"><?= e($x['text']) ?></span>
                    </span>
                    <?= icon('chevron', 'text-secondary flex-shrink-0') ?>
                </a>
            <?php endforeach; ?>
            <p class="list-group-item text-secondary mb-0 py-3" id="sv-settings-none" <?= $found === [] ? '' : 'hidden' ?>><?= e(t('settings.search_none')) ?></p>
        </div>
    </div>
</section>

<div id="sv-settings-all" <?= $query === '' ? '' : 'hidden' ?>>
<?php foreach (SettingsSearch::PAGES as $ueberschrift => $eintraege): ?>
    <section class="mb-4">
        <h2 class="h6 text-secondary mb-2"><?= e(t($ueberschrift)) ?></h2>
        <div class="card">
            <div class="list-group list-group-flush">
                <?php foreach ($eintraege as [$adresse, $symbol, $titel, $text]): ?>
                    <a class="list-group-item list-group-item-action d-flex align-items-center gap-3 py-3" href="<?= e($adresse) ?>">
                        <?= icon($symbol, 'text-secondary flex-shrink-0') ?>
                        <span class="min-w-0 flex-grow-1">
                            <span class="fw-medium d-block"><?= e(t($titel)) ?></span>
                            <span class="small text-secondary d-block"><?= e(t($text)) ?></span>
                        </span>
                        <?php if ($adresse === '/settings/options' && $changed > 0): ?>
                            <span class="badge text-bg-primary-subtle text-primary-emphasis"><?= e(t('options.changed_count', ['count' => (string) $changed])) ?></span>
                        <?php endif; ?>
                        <?= icon('chevron', 'text-secondary flex-shrink-0') ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
<?php endforeach; ?>
</div>
