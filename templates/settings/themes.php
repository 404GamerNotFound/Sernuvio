<?php
declare(strict_types=1);

use Sernuvio\Core\Themes;

/**
 * Aussehen des Panels.
 *
 * @var array<string, array{link: string, theme: array<string, mixed>, fetched_at: string}> $themes
 * @var string $active
 * @var array<string, int|string> $custom
 */
$sernuvio = ['name' => 'Sernuvio', 'description' => t('themes.default_text'), 'author' => '', 'version' => '', 'radius' => 10] + Themes::COLORS;

// Kleine Skizze der Oberfläche in den Farben des Themes, je Modus eine
$skizze = static function (array $theme, string $modus): void {
    $f = $theme[$modus] ?? Themes::COLORS[$modus];
    $r = min(8, intdiv($theme['radius'], 2));
    ?>
    <svg class="sv-theme-preview" viewBox="0 0 200 112" role="img" aria-label="<?= e($theme['name'] . ', ' . t('nav.theme_' . $modus)) ?>">
        <rect width="200" height="112" fill="<?= e($f['background']) ?>"/>
        <rect width="52" height="112" fill="<?= e($f['sidebar']) ?>"/>
        <rect x="8" y="9" width="9" height="9" rx="2" fill="<?= e($f['primary']) ?>"/>
        <rect x="21" y="11" width="22" height="5" rx="1" fill="<?= e($f['sidebar_strong']) ?>"/>
        <rect x="5" y="27" width="42" height="13" rx="<?= $r / 2 ?>" fill="<?= e($f['sidebar_active']) ?>"/>
        <rect x="9" y="31" width="5" height="5" rx="1" fill="<?= e($f['sidebar_accent']) ?>"/>
        <rect x="18" y="32" width="22" height="3" rx="1" fill="<?= e($f['sidebar_strong']) ?>"/>
        <?php foreach ([48, 60, 72] as $y): ?>
            <rect x="9" y="<?= $y - 1 ?>" width="5" height="5" rx="1" fill="<?= e($f['sidebar_text']) ?>"/>
            <rect x="18" y="<?= $y ?>" width="20" height="3" rx="1" fill="<?= e($f['sidebar_text']) ?>"/>
        <?php endforeach; ?>
        <rect x="62" y="11" width="46" height="6" rx="1" fill="<?= e($f['text']) ?>"/>
        <rect x="160" y="8" width="30" height="12" rx="<?= $r / 2 ?>" fill="<?= e($f['primary']) ?>"/>
        <rect x="62.5" y="28.5" width="127" height="73" rx="<?= $r ?>" fill="<?= e($f['surface']) ?>" stroke="<?= e($f['border']) ?>"/>
        <?php foreach ([40, 61, 82] as $y): ?>
            <rect x="71" y="<?= $y ?>" width="38" height="4" rx="1" fill="<?= e($f['text']) ?>"/>
            <rect x="71" y="<?= $y + 7 ?>" width="62" height="3" rx="1" fill="<?= e($f['muted']) ?>"/>
            <rect x="162" y="<?= $y + 2 ?>" width="18" height="4" rx="1" fill="<?= e($f['link']) ?>"/>
        <?php endforeach; ?>
    </svg>
    <?php
};
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('themes.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('themes.intro')) ?></p>
</div>

<div class="row g-3 mb-4">
    <?php foreach (['' => ['link' => '', 'fetched_at' => '', 'theme' => $sernuvio]] + $themes as $key => $eintrag): ?>
        <?php $theme = $eintrag['theme']; $an = $key === $active; ?>
        <div class="col-md-6 col-xl-4">
            <section class="card h-100 <?= $an ? 'border-primary' : '' ?>">
                <div class="card-body d-flex flex-column">
                    <div class="d-flex gap-2 mb-3">
                        <?php $skizze($theme, 'light'); $skizze($theme, 'dark'); ?>
                    </div>
                    <div class="d-flex align-items-center justify-content-between gap-2">
                        <h2 class="h6 mb-0 text-break"><?= e($theme['name']) ?></h2>
                        <?php if ($an): ?><span class="badge text-bg-success"><?= e(t('themes.in_use')) ?></span><?php endif; ?>
                    </div>
                    <?php if ($theme['description'] !== ''): ?><p class="small text-secondary mb-0 mt-1"><?= e($theme['description']) ?></p><?php endif; ?>
                    <?php if ($eintrag['link'] !== ''): ?>
                        <a class="small text-break mt-2" href="<?= e($eintrag['link']) ?>" target="_blank" rel="noopener noreferrer"><?= e(substr($eintrag['link'], strlen('https://github.com/'))) ?></a>
                        <span class="small text-secondary"><?= e(implode(' · ', array_filter([$theme['version'], $theme['author'],
                            $eintrag['fetched_at'] === '' ? '' : t('themes.fetched', ['time' => $eintrag['fetched_at']])]))) ?></span>
                    <?php endif; ?>
                    <div class="d-flex flex-wrap gap-2 mt-auto pt-3">
                        <?php if (!$an): ?>
                            <form method="post" action="/settings/themes/activate"><?= csrf_field() ?>
                                <input type="hidden" name="theme" value="<?= e($key) ?>">
                                <button type="submit" class="btn btn-sm btn-primary"><?= e(t('themes.use')) ?></button>
                            </form>
                        <?php endif; ?>
                        <?php if ($key !== ''): ?>
                            <form method="post" action="/settings/themes/<?= e($key) ?>/refresh"><?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm sv-chip"><?= e(t('themes.refresh')) ?></button>
                            </form>
                        <?php endif; ?>
                        <?php if ($key !== '' && $key !== Themes::DEFAULT_KEY): ?>
                            <form method="post" action="/settings/themes/<?= e($key) ?>/delete" data-sv-confirm="<?= e(t('themes.remove_confirm', ['name' => $theme['name']])) ?>"><?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm sv-chip"><?= e(t('themes.remove')) ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </section>
        </div>
    <?php endforeach; ?>
</div>

<section class="card mb-4" id="sv-theme-custom">
    <div class="card-body">
        <h2 class="h6"><?= e(t('themes.custom')) ?></h2>
        <p class="small text-secondary"><?= e(t('themes.custom_text')) ?></p>
        <form method="post" action="/settings/themes/custom"><?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-sm-6 col-lg-3">
                    <label class="form-label" for="sv-accent"><?= e(t('themes.o.accent')) ?></label>
                    <div class="d-flex align-items-center gap-2">
                        <input class="form-control form-control-color" type="color" id="sv-accent" name="accent" data-sv-sets="sv-own-accent"
                               value="<?= e((string) ($custom['accent'] ?? $themes[$active]['theme']['light']['primary'] ?? $themes[$active]['theme']['dark']['primary'] ?? Themes::COLORS['light']['primary'])) ?>">
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="sv-own-accent" name="own_accent" value="1"<?= isset($custom['accent']) ? ' checked' : '' ?>>
                            <label class="form-check-label small" for="sv-own-accent"><?= e(t('themes.own_accent')) ?></label>
                        </div>
                    </div>
                </div>
                <?php foreach (['font' => array_keys(Themes::FONTS)] + Themes::STYLE + Themes::CHOICES as $name => $auswahl): ?>
                    <div class="col-sm-6 col-lg-3">
                        <label class="form-label" for="sv-o-<?= e($name) ?>"><?= e(t('themes.o.' . $name)) ?></label>
                        <select class="form-select" id="sv-o-<?= e($name) ?>" name="<?= e($name) ?>">
                            <option value=""><?= e(t('themes.as_theme')) ?></option>
                            <?php foreach ($auswahl as $wert): ?>
                                <option value="<?= e((string) $wert) ?>"<?= ($custom[$name] ?? null) === $wert ? ' selected' : '' ?>><?=
                                    e(is_int($wert) ? $wert . ' px' : t('themes.v.' . (str_ends_with($name, 'font') ? 'font' : $name) . '_' . $wert)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="d-flex flex-wrap gap-2 mt-3">
                <button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button>
                <?php if ($custom !== []): ?><button type="submit" class="btn sv-chip" name="reset" value="1"><?= e(t('themes.reset')) ?></button><?php endif; ?>
            </div>
        </form>
        <p class="small text-secondary mt-3 mb-0"><?= e(t('themes.name_hint')) ?> <a href="/settings/options"><?= e(t('options.title')) ?></a></p>
    </div>
</section>

<section class="card">
    <div class="card-body">
        <h2 class="h6"><?= e(t('themes.add')) ?></h2>
        <form method="post" action="/settings/themes"><?= csrf_field() ?>
            <label class="form-label" for="sv-theme-link"><?= e(t('themes.link')) ?></label>
            <div class="d-flex flex-wrap gap-2">
                <input class="form-control flex-grow-1 w-auto" id="sv-theme-link" name="link" type="text" inputmode="url" autocomplete="off" spellcheck="false" required
                       maxlength="300" placeholder="https://github.com/name/repository" aria-describedby="sv-theme-hint">
                <button type="submit" class="btn btn-primary"><?= e(t('themes.add_button')) ?></button>
            </div>
            <div class="form-text" id="sv-theme-hint"><?= e(t('themes.link_hint')) ?></div>
        </form>
        <p class="small text-secondary mt-3 mb-0"><?= e(t('themes.own')) ?> <a href="<?= e(Themes::DEFAULT_LINK) ?>" target="_blank" rel="noopener noreferrer"><?= e(t('themes.own_link')) ?></a></p>
    </div>
</section>
