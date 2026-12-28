<?php
/**
 * DNS-Diagnose einer Domain.
 *
 * @var string $eingabe
 * @var ?array<string, mixed> $ergebnis
 * @var ?string $fehler
 * @var list<string> $vorschlaege
 */
$stil = [
    'ok' => ['success', 'check', 'dnsdiag.state_ok'],
    'info' => ['secondary', 'info', 'dnsdiag.state_info'],
    'warn' => ['warning', 'warning', 'dnsdiag.state_warn'],
    'error' => ['danger', 'x', 'dnsdiag.state_error'],
];
$titel = ['ns' => 'NS', 'ns_answer' => t('dnsdiag.check_ns_answer'), 'a' => 'A', 'aaaa' => 'AAAA', 'www' => 'www',
    'mx' => 'MX', 'spf' => 'SPF', 'dkim' => 'DKIM', 'dmarc' => 'DMARC', 'caa' => 'CAA', 'dnssec' => 'DNSSEC'];
?>
<div class="mb-4">
    <h1 class="h3 mb-1"><?= e(t('dnsdiag.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('dnsdiag.intro')) ?></p>
</div>

<form method="get" action="/dns/diagnose" class="card card-body mb-4">
    <label for="sv-diag-domain" class="form-label"><?= e(t('dnsdiag.domain')) ?></label>
    <div class="input-group">
        <input type="text" class="form-control sv-mono" id="sv-diag-domain" name="domain" required maxlength="253"
               value="<?= e($eingabe) ?>" placeholder="example.com" list="sv-diag-domains" autocomplete="off">
        <button type="submit" class="btn btn-primary"><?= e(t('dnsdiag.run')) ?></button>
    </div>
    <datalist id="sv-diag-domains">
        <?php foreach ($vorschlaege as $name): ?>
            <option value="<?= e($name) ?>"></option>
        <?php endforeach; ?>
    </datalist>
    <div class="form-text"><?= e(t('dnsdiag.hint')) ?></div>
</form>

<?php if ($fehler !== null): ?>
    <div class="alert alert-warning"><?= e($fehler) ?></div>
<?php elseif ($ergebnis !== null): ?>
    <?php $z = $ergebnis['counts']; $k = $ergebnis['context']; ?>
    <div class="card mb-3">
        <div class="card-body d-flex flex-wrap align-items-center gap-3">
            <span class="fw-semibold sv-mono"><?= e($ergebnis['domain']) ?></span>
            <?php foreach (['error', 'warn', 'ok', 'info'] as $s): ?>
                <?php if ($z[$s] > 0): ?>
                    <span class="badge text-bg-<?= e($stil[$s][0]) ?>"><?= (int) $z[$s] ?> <?= e(t($stil[$s][2])) ?></span>
                <?php endif; ?>
            <?php endforeach; ?>
            <span class="small text-secondary ms-auto">
                <?= e(implode(' · ', array_filter([
                    $k['website'] ? t('dnsdiag.ctx_website') : null,
                    $k['mail'] !== null ? t('dnsdiag.ctx_mail') : null,
                    $k['zone_local'] ? t('dnsdiag.ctx_zone') : null,
                ])) ?: t('dnsdiag.ctx_none')) ?>
            </span>
        </div>
    </div>

    <div class="card mb-3">
        <ul class="list-group list-group-flush">
            <?php foreach ($ergebnis['checks'] as $pruefung): ?>
                <?php [$ton, $symbol] = $stil[$pruefung['status']]; ?>
                <li class="list-group-item d-flex gap-3 align-items-start">
                    <span class="badge text-bg-<?= e($ton) ?> mt-1" style="min-width:4.5rem"><?= e($titel[$pruefung['id']] ?? $pruefung['id']) ?></span>
                    <div class="min-w-0 flex-grow-1">
                        <div><?= e($pruefung['message']) ?></div>
                        <?php if ($pruefung['records'] !== []): ?>
                            <div class="small text-secondary sv-mono mt-1 text-break">
                                <?php foreach ($pruefung['records'] as $zeile): ?>
                                    <div><?= e($zeile) ?></div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <span class="small text-<?= e($ton) ?> text-nowrap"><?= e(t($stil[$pruefung['status']][2])) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
    <p class="small text-secondary">
        <?= e($ergebnis['servers'] ? t('dnsdiag.footer') : t('dnsdiag.footer_nodig')) ?>
    </p>
<?php endif; ?>
