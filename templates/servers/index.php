<?php
declare(strict_types=1);

/**
 * @var list<array<string, mixed>> $servers dieser Server zuerst
 * @var list<string> $loginOnly Panels, die nur für die Anmeldung bekannt sind
 * @var ?string $ha active, standby oder null
 */
use Sernuvio\Core\ClusterOverview;

$balken = static function (string $label, ?float $prozent, string $text): void { ?>
    <div>
        <div class="d-flex justify-content-between gap-2 small">
            <span class="text-secondary"><?= e($label) ?></span>
            <span><?= e($text) ?></span>
        </div>
        <div class="sv-quota mt-1" aria-hidden="true">
            <div class="sv-quota-fill<?= $prozent >= 90 ? ' is-over' : ($prozent >= 75 ? ' is-warn' : '') ?>"
                 style="width: <?= e((string) max(0, min(100, (float) $prozent))) ?>%"></div>
        </div>
    </div>
<?php };
$belegung = static fn (array $w, string $k): string => isset($w[$k . '_used'], $w[$k . '_total'])
    ? bytes_text((int) $w[$k . '_used']) . ' ' . t('monitor.of_total', ['total' => bytes_text((int) $w[$k . '_total'])]) : '—';
$ton = ['current' => 'success', 'stale' => 'warning', 'pending' => 'secondary'];
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1"><?= e(t('nav.servers')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('servers.intro')) ?></p>
    </div>
    <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="/servers/add">
        <?= icon('add') ?><?= e(t('cluster_join.title')) ?>
    </a>
</div>

<?php if ($ha !== null): ?>
    <p class="small text-secondary"><?= e(t('website_sync.ha_' . $ha)) ?></p>
<?php endif; ?>

<div class="row row-cols-1 row-cols-xl-2 g-3">
    <?php foreach ($servers as $s): ?>
        <?php
        $stand = ClusterOverview::state($s);
        $w = $s['status']['values'] ?? [];
        $cpu = isset($w['cpu_percent']) ? (float) $w['cpu_percent'] : null;
        $angaben = array_filter([
            'servers.version' => $s['status']['version'] ?? '',
            'servers.private_address' => $s['address'],
            'servers.public_address' => $s['public_ip'],
            'monitor.peer_uptime' => isset($w['uptime']) ? duration_text((int) $w['uptime']) : null,
        ]);
        ?>
        <div class="col">
            <section class="card h-100">
                <div class="card-body d-flex flex-column gap-3">
                    <div class="d-flex align-items-start justify-content-between gap-3">
                        <div class="min-w-0">
                            <h2 class="h6 mb-1 text-break"><?= e($s['name']) ?></h2>
                            <p class="small text-secondary mb-0">
                                <?= e(($s['local'] ? t('website_sync.this_server') . ' · ' : '') . t('website_sync.role_' . $s['role'])) ?>
                            </p>
                        </div>
                        <span class="small flex-shrink-0 text-<?= $ton[$stand] ?>-emphasis"><?= e(ClusterOverview::stateText($s)) ?></span>
                    </div>

                    <?php if ($s['status'] === null): ?>
                        <p class="small text-secondary mb-0"><?= e(t('monitor.peer_missing')) ?></p>
                    <?php else: ?>
                        <div class="d-grid gap-2">
                            <?php
                            $balken(t('monitor.cpu'), $cpu, $cpu === null ? '—' : round($cpu, 1) . ' %');
                            $balken(t('monitor.memory'), percent_of($w['mem_used'] ?? null, $w['mem_total'] ?? null), $belegung($w, 'mem'));
                            $balken(t('monitor.disk'), percent_of($w['disk_used'] ?? null, $w['disk_total'] ?? null), $belegung($w, 'disk'));
                            ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($angaben !== []): ?>
                        <dl class="small mb-0">
                            <?php foreach ($angaben as $label => $wert): ?>
                                <div class="d-flex justify-content-between gap-3">
                                    <dt class="fw-normal text-secondary"><?= e(t($label)) ?></dt>
                                    <dd class="mb-0 text-break"><?= e($wert) ?></dd>
                                </div>
                            <?php endforeach; ?>
                        </dl>
                    <?php endif; ?>

                    <?php if (($s['status']['services'] ?? []) !== []): ?>
                        <div class="d-flex flex-wrap gap-3 small">
                            <?php foreach ($s['status']['services'] as $dienst): ?>
                                <span class="d-inline-flex align-items-center gap-1 <?= $dienst['running'] ? '' : 'text-danger-emphasis' ?>">
                                    <?= icon($dienst['running'] ? 'ok' : 'warn', $dienst['running'] ? 'text-success-emphasis' : '') ?><?= e($dienst['name']) ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php foreach (ClusterOverview::notes($s) as $hinweis): ?>
                        <p class="small mb-0 d-flex gap-2">
                            <?= icon($s['reason'] === '' ? 'info' : 'warn', ($s['reason'] === '' ? 'text-secondary' : 'text-warning-emphasis') . ' flex-shrink-0 mt-1') ?>
                            <span class="min-w-0 text-break"><?= e($hinweis) ?></span>
                        </p>
                    <?php endforeach; ?>

                    <?php if ($s['presented'] !== null): ?>
                        <form method="post" action="/servers/<?= (int) $s['id'] ?>/certificate" class="d-grid gap-2">
                            <?= csrf_field() ?>
                            <input type="hidden" name="pin" value="<?= e((string) $s['presented']['pin']) ?>">
                            <div class="small">
                                <span class="text-secondary"><?= e(t('servers.certificate_new')) ?></span>
                                <span class="sv-mono text-break d-block"><?= e((string) $s['presented']['fingerprint']) ?></span>
                            </div>
                            <p class="small text-secondary mb-0"><?= e(t('servers.certificate_hint')) ?> <code>sudo sernuvio-panel-cert --fingerprint</code></p>
                            <div class="d-flex flex-wrap gap-2">
                                <input class="form-control form-control-sm w-auto flex-grow-1" type="password" name="current_password" required autocomplete="current-password"
                                       placeholder="<?= e(t('account.current_password')) ?>" aria-label="<?= e(t('account.current_password')) ?>">
                                <button type="submit" class="btn btn-sm btn-primary"><?= e(t('servers.certificate_confirm')) ?></button>
                            </div>
                        </form>
                    <?php endif; ?>

                    <?php if ($s['local'] || $s['hosting']): ?>
                        <div class="d-flex flex-wrap gap-2 mt-auto">
                            <a class="btn btn-sm sv-chip" href="/terminal<?= $s['local'] ? '' : '?server=' . (int) $s['id'] ?>"><?= e(t('nav.terminal')) ?></a>
                            <a class="btn btn-sm sv-chip" href="/settings/update"><?= e(t('update.title')) ?></a>
                            <?php if (!$s['local']): ?>
                                <a class="btn btn-sm sv-chip" href="/servers/<?= (int) $s['id'] ?>/connection"><?= e(t('cluster_join.connection')) ?></a>
                            <?php endif; ?>
                            <?php if ($s['local']): ?>
                                <a class="btn btn-sm sv-chip" href="/monitor"><?= e(t('monitor.title')) ?></a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    <?php endforeach; ?>
</div>

<?php if ($loginOnly !== []): ?>
    <section class="card mt-3">
        <div class="card-body">
            <h2 class="h6"><?= e(t('servers.login_only')) ?></h2>
            <p class="small text-secondary"><?= e(t('servers.login_only_hint')) ?></p>
            <ul class="small mb-0">
                <?php foreach ($loginOnly as $adresse): ?><li class="text-break"><?= e($adresse) ?></li><?php endforeach; ?>
            </ul>
        </div>
    </section>
<?php endif; ?>
