<?php
declare(strict_types=1);

/** @var array<string, mixed> $facts */
use Sernuvio\Core\View;

$gb = 1024 ** 3;
$zeilen = [
    'setup.fact_os' => $facts['os'],
    'setup.fact_name' => $facts['hostname'],
    'setup.fact_address' => $facts['address'],
    'setup.fact_memory' => bytes_text($facts['memory']) . ' · ' . t('setup.fact_cores', ['count' => (int) $facts['cores']]),
    'setup.fact_disk' => bytes_text($facts['disk']),
];
$hinweise = array_keys(array_filter([
    'setup.note_no_apt' => !$facts['apt'],
    'setup.note_memory' => $facts['memory'] !== null && $facts['memory'] < 3.5 * $gb,
    'setup.note_disk' => $facts['disk'] !== null && $facts['disk'] < 15 * $gb,
    'setup.note_nat' => $facts['public_ips'] === [],
]));
?>
<h1 class="h4"><?= e(t('setup.check_title')) ?></h1>
<p class="text-secondary"><?= e(t('setup.check_intro')) ?></p>
<dl class="sv-setup-list">
    <?php foreach ($zeilen as $label => $wert): ?>
        <div><dt><?= e(t($label)) ?></dt><dd><?= e($wert) ?></dd></div>
    <?php endforeach; ?>
</dl>
<?php foreach ($hinweise as $hinweis): ?>
    <p class="small d-flex gap-2 mb-2"><?= icon('info', 'text-secondary flex-shrink-0 mt-1') ?><span><?= e(t($hinweis)) ?></span></p>
<?php endforeach; ?>
<form method="post" action="/step">
    <?= View::partial('setup/form', compact('step', 'csrf', 'reached')) ?>
</form>
