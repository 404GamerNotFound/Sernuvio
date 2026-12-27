<?php
/** @var ?array<string, mixed> $m Stand des Servers, siehe SteamManager::normalize() */
[$farbe, $text] = match (true) {
    $m === null => ['text-bg-secondary', 'unknown'],
    $m['busy'] => ['text-bg-info', 'job_' . $m['job']['action']],
    !$m['installed'] => ['text-bg-danger', 'create_failed'],
    default => [['running' => 'text-bg-success', 'starting' => 'text-bg-info', 'stopping' => 'text-bg-info', 'failed' => 'text-bg-danger'][$m['status']] ?? 'text-bg-secondary', $m['status']],
};
?>
<span class="badge <?= $farbe ?>"><?= e(t('steam.status_' . $text)) ?><?= $m !== null && $m['busy'] && $m['job']['percent'] > 0 ? ' ' . $m['job']['percent'] . ' %' : '' ?></span>
