<?php
/** @var string $state siehe Containers::state() */
$farbe = ['running' => 'text-bg-success', 'loading' => 'text-bg-info', 'updating' => 'text-bg-info', 'restarting' => 'text-bg-warning', 'failed' => 'text-bg-danger'][$state] ?? 'text-bg-secondary';
?>
<span class="badge <?= $farbe ?>"><?= e(t('ct.state_' . $state)) ?></span>
