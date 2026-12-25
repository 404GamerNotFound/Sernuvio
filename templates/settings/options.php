<?php
/**
 * Betriebseinstellungen, je Bereich ein Formular.
 *
 * @var string $group
 * @var array<string, array{form: array<string, mixed>, value: string, base: string, changed: bool, fixed: string}> $fields
 * @var list<string> $invalid
 * @var array<string, string> $placeholders
 */
use Sernuvio\Core\PanelOptions;

$auswahl = static fn (string $key, string $wert): string => t('options.choice.' . $key . '.' . ($wert === '' ? 'none' : $wert));
$anzeige = static function (string $key, array $form, string $wert) use ($auswahl): string {
    return match (true) {
        $form['type'] === 'bool' => t($wert === '1' ? 'options.on' : 'options.off'),
        $form['type'] === 'choice' => $auswahl($key, $wert),
        $wert === '' => t('options.empty'),
        isset($form['unit']) => $wert . ' ' . t('options.unit.' . $form['unit']),
        default => $wert,
    };
};
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('options.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('options.intro')) ?></p>
</div>

<nav class="d-flex flex-wrap gap-2 mb-4" aria-label="<?= e(t('options.groups')) ?>">
    <?php foreach (array_keys(PanelOptions::GROUPS) as $name): ?>
        <a class="btn btn-sm <?= $name === $group ? 'btn-primary' : 'sv-chip' ?>" href="/settings/options?group=<?= e($name) ?>"
           <?= $name === $group ? 'aria-current="page"' : '' ?>><?= e(t('options.group.' . $name)) ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($invalid !== []): ?>
    <div class="alert alert-danger" role="alert"><?= e(t('options.invalid')) ?></div>
<?php endif; ?>

<form method="post" action="/settings/options" class="card">
    <?= csrf_field() ?>
    <input type="hidden" name="group" value="<?= e($group) ?>">
    <?php // Die Eingabetaste löst den ersten Knopf aus: der muss speichern, nicht zurücksetzen ?>
    <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true"></button>
    <div class="list-group list-group-flush">
        <?php foreach ($fields as $key => $feld): ?>
            <?php
            $form = $feld['form'];
            $id = 'sv-o-' . str_replace(['.', '_'], '-', $key);
            $gesperrt = $feld['fixed'] !== '';
            $fehler = in_array($key, $invalid, true);
            $klasse = $fehler ? ' is-invalid' : '';
            $feldname = 'o[' . $key . ']';
            ?>
            <div class="list-group-item py-3">
                <div class="row g-2 align-items-start">
                    <div class="col-12 col-lg-7">
                        <label class="fw-medium" for="<?= e($id) ?>"><?= e(t('options.' . $key)) ?></label>
                        <?php if ($feld['changed']): ?>
                            <span class="badge text-bg-primary-subtle text-primary-emphasis ms-1"><?= e(t('options.changed')) ?></span>
                        <?php endif; ?>
                        <?php if ($form['hint'] ?? false): ?>
                            <div class="small text-secondary"><?= e(t('options.' . $key . '_hint')) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="col-12 col-lg-5">
                        <?php if ($form['type'] === 'bool'): ?>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" id="<?= e($id) ?>" name="<?= e($feldname) ?>" value="1"
                                       <?= $feld['value'] !== '' && $feld['value'] !== '0' ? 'checked' : '' ?> <?= $gesperrt ? 'disabled' : '' ?>>
                            </div>
                        <?php elseif ($form['type'] === 'choice'): ?>
                            <select class="form-select form-select-sm<?= $klasse ?>" id="<?= e($id) ?>" name="<?= e($feldname) ?>" <?= $gesperrt ? 'disabled' : '' ?>>
                                <?php foreach ($form['values'] as $wert): ?>
                                    <option value="<?= e($wert) ?>" <?= $wert === $feld['value'] ? 'selected' : '' ?>><?= e($auswahl($key, $wert)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($form['type'] === 'timezone'): ?>
                            <select class="form-select form-select-sm<?= $klasse ?>" id="<?= e($id) ?>" name="<?= e($feldname) ?>" <?= $gesperrt ? 'disabled' : '' ?>>
                                <?php if ($form['empty'] ?? false): ?><option value=""><?= e(t('options.empty')) ?></option><?php endif; ?>
                                <?php foreach (timezone_identifiers_list() as $zone): ?>
                                    <option value="<?= e($zone) ?>" <?= $zone === $feld['value'] ? 'selected' : '' ?>><?= e($zone) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <div class="input-group input-group-sm has-validation">
                                <?php if ($form['type'] === 'int'): ?>
                                    <?php $faktor = $form['scale'] ?? 1; ?>
                                    <input type="number" class="form-control<?= $klasse ?>" id="<?= e($id) ?>" name="<?= e($feldname) ?>" required
                                           min="<?= e((string) min($form['min'] / $faktor, (float) $feld['value'])) ?>"
                                           max="<?= e((string) max($form['max'] / $faktor, (float) $feld['value'])) ?>"
                                           step="<?= $form['type'] === 'int' && $faktor > 1 ? 'any' : '1' ?>"
                                           value="<?= e($feld['value']) ?>" <?= $gesperrt ? 'disabled' : '' ?>>
                                <?php else: ?>
                                    <input type="text" class="form-control<?= $klasse ?>" id="<?= e($id) ?>" name="<?= e($feldname) ?>"
                                           value="<?= e($feld['value']) ?>" placeholder="<?= e($placeholders[$key] ?? '') ?>"
                                           autocomplete="off" spellcheck="false" <?= $gesperrt ? 'disabled' : '' ?>>
                                <?php endif; ?>
                                <?php if (isset($form['unit'])): ?>
                                    <span class="input-group-text"><?= e(t('options.unit.' . $form['unit'])) ?></span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($fehler): ?>
                            <div class="small text-danger mt-1">
                                <?= e($form['type'] === 'int'
                                    ? t('options.invalid_range', ['min' => PanelOptions::display($form, (string) $form['min']),
                                        'max' => PanelOptions::display($form, (string) $form['max'])])
                                    : t('options.invalid_value')) ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($gesperrt): ?>
                            <div class="form-text"><?= e(t('options.fixed_' . $feld['fixed'], ['name' => (string) ($form['env'] ?? '')])) ?></div>
                        <?php elseif ($feld['changed']): ?>
                            <div class="form-text">
                                <?= e(t('options.default', ['value' => $anzeige($key, $form, $feld['base'])])) ?>
                                <button type="submit" class="btn btn-link btn-sm p-0 align-baseline" name="reset" value="<?= e($key) ?>" formnovalidate>
                                    <?= e(t('options.reset')) ?>
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="card-footer bg-transparent">
        <button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button>
    </div>
</form>
