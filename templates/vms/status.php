<?php
/** @var ?array<string, mixed> $m Stand der Maschine */
[$farbe, $text] = match (true) {
    $m === null => ['text-bg-secondary', 'unknown'],
    $m['busy'] => ['text-bg-info', 'job_' . str_replace('-', '_', $m['job']['action'])],
    !$m['created'] => ['text-bg-danger', 'create_failed'],
    $m['status'] === 'running' => ['text-bg-success', 'running'],
    $m['status'] === 'stopped' => ['text-bg-secondary', 'stopped'],
    default => ['text-bg-danger', $m['status']],
};
?>
<span class="badge <?= $farbe ?>"><?php if ($m !== null && $m['busy']): ?><span class="spinner-border spinner-border-sm me-1" style="width: .7rem; height: .7rem; border-width: .12em" aria-hidden="true"></span><?php endif; ?><?= e(t('vms.status_' . $text)) ?></span>
