<?php
/** DNSSEC der gewählten Zone. @var array{enabled: bool, ds: list<string>, dnskey: list<string>, state: string}|null $dnssec @var string $aktiv */
if ($dnssec === null) {
    return;
}
$farbe = ['off' => 'secondary', 'pending' => 'warning', 'ok' => 'success', 'broken' => 'danger', 'unknown' => 'secondary'];
?>
<div class="card mb-4">
    <div class="card-header d-flex flex-wrap align-items-center gap-2">
        <span class="fw-semibold me-auto">DNSSEC</span>
        <span class="badge text-bg-<?= e($farbe[$dnssec['state']]) ?>"><?= e(t('dnssec.state_' . $dnssec['state'])) ?></span>
    </div>
    <div class="card-body">
        <p class="small text-secondary"><?= e(t('dnssec.text_' . $dnssec['state'])) ?></p>
        <?php foreach (['DS' => $dnssec['ds'], 'DNSKEY' => $dnssec['dnskey']] as $art => $werte): foreach ($werte as $wert): ?>
            <div class="d-flex align-items-start gap-2 mb-2">
                <code class="text-break small flex-grow-1"><?= e($art) ?> <?= e($wert) ?></code>
                <button type="button" class="btn btn-sm sv-chip" data-sv-copy="<?= e($wert) ?>" data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
            </div>
        <?php endforeach; endforeach; ?>
        <form method="post" action="/dns/dnssec" class="mt-3"<?= $dnssec['enabled'] ? ' data-sv-confirm="' . e(t('dnssec.disable_confirm')) . '"' : '' ?>>
            <?= csrf_field() ?>
            <input type="hidden" name="zone" value="<?= e($aktiv) ?>">
            <input type="hidden" name="enable" value="<?= $dnssec['enabled'] ? '0' : '1' ?>">
            <button type="submit" class="btn btn-sm <?= $dnssec['enabled'] ? 'btn-outline-danger' : 'btn-outline-primary' ?>"><?= e(t($dnssec['enabled'] ? 'dnssec.disable' : 'dnssec.enable')) ?></button>
        </form>
    </div>
</div>
