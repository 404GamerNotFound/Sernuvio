<?php
declare(strict_types=1);
/**
 * Spiegelung, wie der Kunde sie sieht.
 *
 * Nicht die Admin-Tabelle in grau: der Kunde hat hier eine andere Frage als
 * der Administrator. Ihn interessiert, wohin seine Webseite gespiegelt wird,
 * ob die letzte Übertragung durchlief — und vor allem die **öffentliche IP**,
 * denn die trägt er bei seinem DNS-Anbieter ein. Die WireGuard-Adresse, mit
 * der die Server untereinander reden, nützt ihm nichts und steht deshalb
 * nicht hier.
 *
 * @var list<array<string, mixed>> $servers   eingerichtete Zielserver
 * @var array<int, array<string, mixed>> $targets  Ziele dieser Webseite
 * @var array<int, array{name: string, public_ip: string}> $nodes
 */
$gewaehlt = array_values(array_filter(
    $servers,
    static fn (array $server): bool => isset($targets[(int) $server['id']])
));
?>
<section class="card mt-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('refresh', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('website_sync.public_title')) ?></span>
    </div>

    <?php if ($gewaehlt === []): ?>
        <div class="card-body">
            <p class="small text-secondary mb-0"><?= e(t('website_sync.public_none')) ?></p>
        </div>
    <?php else: ?>
        <div class="card-body pb-0">
            <p class="small text-secondary"><?= e(t('website_sync.public_hint')) ?></p>
        </div>
        <ul class="list-group list-group-flush">
            <?php foreach ($gewaehlt as $server): ?>
                <?php
                $serverId = (int) $server['id'];
                $ziel = $targets[$serverId];
                $ip = $nodes[$serverId]['public_ip'] ?? null;
                $status = (string) ($ziel['status'] ?? 'pending');
                // Dieselben Benennungen wie in der Admin-Ansicht, damit über
                // dieselbe Übertragung nicht zwei verschiedene Worte stehen.
                $text = match ($status) {
                    'running' => t('website_sync.running'),
                    'ok' => t('website_sync.ok'),
                    'warning' => t('website_sync.warning'),
                    'snapshot' => t('website_sync.snapshot_failed'),
                    'failed' => t('website_sync.failed'),
                    default => t('website_sync.pending'),
                };
                $ton = match ($status) {
                    'ok' => 'bg-success-subtle text-success-emphasis border-success-subtle',
                    'failed', 'snapshot' => 'bg-danger-subtle text-danger-emphasis border-danger-subtle',
                    'warning' => 'bg-warning-subtle text-warning-emphasis border-warning-subtle',
                    'running' => 'bg-info-subtle text-info-emphasis border-info-subtle',
                    default => 'text-bg-light',
                };
                $zeit = (int) ($ziel['last_success'] ?? 0);
                ?>
                <li class="list-group-item">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <span class="fw-medium"><?= e($server['name']) ?></span>
                        <span class="badge border <?= $ton ?>">
                            <?= e($text) ?>
                        </span>
                    </div>
                    <div class="small text-secondary mt-1">
                        <?php if ($ip !== null): ?>
                            <span class="d-inline-flex align-items-center gap-1">
                                <?= e(t('website_sync.public_ip')) ?>:
                                <code class="sv-mono"><?= e($ip) ?></code>
                            </span>
                        <?php else: ?>
                            <?= e(t('website_sync.public_ip_unknown')) ?>
                        <?php endif; ?>
                        <?php if ($zeit > 0): ?>
                            <span class="ms-2">
                                <?= e(t('website_sync.last_success', ['time' => date('Y-m-d H:i', $zeit)])) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        <div class="card-body pt-3">
            <p class="small text-secondary mb-0"><?= e(t('website_sync.public_dns')) ?></p>
        </div>
    <?php endif; ?>
</section>
