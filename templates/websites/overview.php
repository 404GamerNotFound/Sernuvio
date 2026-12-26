<?php
/**
 * Übersicht einer Webseite: was gerade los ist, danach die Werkzeuge mit ihrem Stand.
 *
 * Das Menü steht links in der Hauptleiste. Hier wiederholt es sich nicht, hier stehen Werte.
 * Jede Karte erscheint nur, wenn der Betrachter die Daten sehen darf (sonst null).
 *
 * @var array<string, mixed> $website
 * @var string $url
 * @var array<string, bool> $tabs            Reiter, die der Betrachter öffnen darf
 * @var ?array<string, mixed> $usage
 * @var ?array<string, mixed> $uptime        UptimeMonitor::summary()
 * @var ?array<string, mixed> $backups
 * @var ?array<string, mixed> $cert
 * @var ?array<string, mixed> $cron
 * @var ?array<string, mixed> $git
 * @var ?array<string, mixed> $malware
 * @var int $wpUpdates
 * @var list<array<string, mixed>> $security
 * @var list<array<string, mixed>> $groups   Werkzeuge je Gruppe
 * @var string $steckbrief                   fertiges HTML: Vorschaubild und Eckdaten
 * @var bool $statistik                      gibt es die Seite Statistik
 */
use Sernuvio\Core\Chart;
use Sernuvio\Core\WebsiteOverview;

$jetzt = time();
$ziel = static fn (string $tab): ?string => ($tabs[$tab] ?? false) ? $url . '?tab=' . $tab . '#sv-' . $tab : null;
$datum = static fn (string $tag): string => date('d.m.', (int) strtotime($tag));
$zahl = static fn (int $wert): string => number_format($wert, 0, ',', '.');
$prozent = static fn (float $wert): string => rtrim(rtrim(number_format($wert, 2, ',', '.'), '0'), ',') . ' %';
$kopf = static function (string $symbol, string $titel, ?string $link = null, string $linkText = ''): void { ?>
    <div class="d-flex align-items-center gap-2 mb-3">
        <?= icon($symbol, 'text-secondary') ?>
        <h2 class="h6 mb-0 flex-grow-1"><?= e($titel) ?></h2>
        <?php if ($link !== null): ?>
            <a class="small text-decoration-none" href="<?= e($link) ?>"><?= e($linkText === '' ? t('overview.open') : $linkText) ?></a>
        <?php endif; ?>
    </div>
<?php };

$tage = $usage['traffic_days'] ?? [];
$summe = WebsiteOverview::traffic($tage);
$erreichbar = ($uptime['available'] ?? false) && ($uptime['enabled'] ?? false) ? WebsiteOverview::uptime((int) $website['id'], $jetzt) : null;

// --- Hinweise: Empfehlungen und alles, was sonst eine Handlung braucht -------
$stufen = ['high' => 'danger', 'medium' => 'warning', 'low' => 'secondary'];
$hinweise = [];
if (($uptime['enabled'] ?? false) && ($uptime['state'] ?? '') === 'down') {
    $hinweise[] = ['danger', t('overview.note_down'), (string) $uptime['last_error'], $ziel('settings')];
}
if (($malware['findings'] ?? []) !== []) {
    $hinweise[] = ['danger', t('overview.note_malware', ['count' => count((array) $malware['findings'])]), '', $url . '/malware'];
}
foreach ($security as $punkt) {
    $hinweise[] = [$stufen[$punkt['level']] ?? 'secondary', t('websec.' . $punkt['key'] . '_title', $punkt['params']), '', $ziel((string) $punkt['tab'])];
}
if ($wpUpdates > 0) {
    $hinweise[] = ['warning', t('overview.note_wordpress', ['count' => $wpUpdates]), '', $url . '/wordpress'];
}
if (($git['behind'] ?? 0) > 0) {
    $hinweise[] = ['secondary', t('tile.git_behind', ['count' => (int) $git['behind']]), '', $ziel('git')];
}
if (($usage['exceeded'] ?? []) !== []) {
    $hinweise[] = ['danger', t('overview.note_quota'), '', $ziel('usage')];
}
$rang = ['danger' => 0, 'warning' => 1, 'secondary' => 2];
usort($hinweise, static fn (array $a, array $b): int => $rang[$a[0]] <=> $rang[$b[0]]);

// --- Zuletzt passiert --------------------------------------------------------
$ereignisse = [];
foreach (array_slice($backups['list'] ?? [], 0, 3) as $sicherung) {
    $ereignisse[] = ['time' => (int) strtotime((string) $sicherung['created_at']), 'icon' => 'disk', 'ok' => true, 'url' => (string) $ziel('backups'),
        'text' => t('overview.event_backup', ['size' => bytes_text((int) $sicherung['size_bytes'])])];
}
foreach ($backups['jobs'] ?? [] as $vorgang) {
    if (($vorgang['status'] ?? '') === 'failed') {
        $ereignisse[] = ['time' => (int) strtotime((string) ($vorgang['finished_at'] ?? '')), 'icon' => 'disk', 'ok' => false,
            'url' => (string) $ziel('backups'), 'text' => t('overview.event_backup_failed')];
    }
}
foreach ($cron['tasks'] ?? [] as $aufgabe) {
    $gut = ($aufgabe['last_status'] ?? '') === 'ok';
    $ereignisse[] = ['time' => (int) strtotime((string) ($aufgabe['last_run_at'] ?? '')), 'icon' => 'cron', 'ok' => $gut, 'url' => (string) $ziel('cron'),
        'text' => t($gut ? 'overview.event_task' : 'overview.event_task_failed', ['name' => (string) $aufgabe['name']])];
}
if (($git['repository']['last_deployed_at'] ?? '') !== '' && $git['repository']['last_deployed_at'] !== null) {
    $ereignisse[] = ['time' => (int) strtotime($git['repository']['last_deployed_at'] . ' UTC'), 'icon' => 'git', 'ok' => true, 'url' => (string) $ziel('git'),
        'text' => t('overview.event_deploy', ['branch' => (string) $git['repository']['branch'], 'commit' => substr((string) $git['repository']['last_commit'], 0, 7)])];
}
if (($malware['scanned'] ?? 0) > 0) {
    $ereignisse[] = ['time' => (int) $malware['scanned'], 'icon' => 'bug', 'ok' => ($malware['findings'] ?? []) === [], 'url' => $url . '/malware',
        'text' => t('overview.event_malware')];
}
$ereignisse[] = ['time' => (int) strtotime($website['created_at'] . ' UTC'), 'icon' => 'websites', 'ok' => true, 'url' => '', 'text' => t('overview.event_created')];
$ereignisse = WebsiteOverview::recent($ereignisse);
?>
<div class="row g-3 mb-3">
    <?php if ($usage !== null): ?>
        <div class="col-12 col-xl-8">
            <section class="card h-100"><div class="card-body d-flex flex-column">
                <?php $kopf('activity', t('overview.traffic'), $statistik ? $url . '/statistik' : $ziel('usage'), $statistik ? t('website.tab_analytics') : ''); ?>
                <?php if ($tage === []): ?>
                    <p class="text-secondary mb-0"><?= e(match ($usage['traffic_status']) {
                        'disabled' => t('quota.traffic_disabled'),
                        'invalid' => t('quota.traffic_invalid'),
                        'missing' => t('quota.traffic_missing'),
                        'unreadable' => t('quota.traffic_unreadable'),
                        default => t('quota.traffic_empty'),
                    }) ?></p>
                <?php else: ?>
                    <dl class="sv-figures mb-3">
                        <div><dt><?= e(t('overview.requests')) ?></dt>
                            <dd><?= e($zahl($summe['requests'])) ?>
                                <?php if ($summe['trend'] !== null): ?>
                                    <small title="<?= e(t('overview.trend_hint')) ?>"><?= $summe['trend'] > 0 ? '▲' : ($summe['trend'] < 0 ? '▼' : '=') ?> <?= abs($summe['trend']) ?> %</small>
                                <?php endif; ?></dd></div>
                        <div><dt><?= e(t('overview.today')) ?></dt><dd><?= e($zahl($summe['today'])) ?></dd></div>
                        <div><dt><?= e(t('overview.transferred')) ?></dt><dd><?= e(bytes_text($summe['bytes'])) ?></dd></div>
                        <?php if ($summe['error_rate'] !== null): ?>
                            <div><dt><span class="sv-dot" style="background:#e03131"></span><?= e(t('overview.errors')) ?></dt><dd><?= e($prozent($summe['error_rate'])) ?></dd></div>
                        <?php endif; ?>
                    </dl>
                    <div class="sv-columns-fill">
                        <?= Chart::columns(array_map(static fn (array $t): array => [
                            'value' => (float) $t['requests'], 'part' => (float) $t['errors'],
                            'title' => t('overview.day_title', ['day' => $datum((string) $t['day']), 'requests' => $zahl((int) $t['requests']),
                                'errors' => $zahl((int) $t['errors']), 'size' => bytes_text((int) $t['bytes'])]),
                        ], $tage), 170) ?>
                        <div class="sv-axis"><span><?= e($datum((string) $tage[0]['day'])) ?></span><span><?= e(t('overview.days_30')) ?></span><span><?= e(t('overview.today')) ?></span></div>
                    </div>
                <?php endif; ?>
            </div></section>
        </div>
    <?php endif; ?>
    <div class="col-12<?= $usage !== null ? ' col-xl-4' : '' ?>"><section class="card h-100"><div class="card-body"><?= $steckbrief ?></div></section></div>

    <?php if ($erreichbar !== null): ?>
        <div class="col-12 col-md-6 col-xxl-3">
            <section class="card h-100"><div class="card-body d-flex flex-column">
                <?php $kopf('check', t('overview.uptime'), $ziel('settings') === null ? null : $url . '?tab=settings#sv-uptime'); ?>
                <div class="sv-metric-value<?= $uptime['state'] === 'down' ? ' text-danger' : '' ?>">
                    <?= e($uptime['state'] === 'down' ? t('uptime.fact_down') : (($uptime['month'] ?? null) === null ? '–' : $prozent((float) $uptime['month']))) ?>
                </div>
                <div class="sv-metric-note mb-3"><?= e(($uptime['avg_ms'] ?? null) === null ? t(($uptime['month'] ?? null) === null ? 'overview.uptime_none' : 'overview.uptime_silent') : t('overview.uptime_ms', ['ms' => $zahl((int) $uptime['avg_ms'])])) ?></div>
                <div class="mt-auto">
                    <?php // Ein Strich je Tag; die Höhe sagt nichts, nur die Farbe ?>
                    <?= Chart::columns(array_map(static fn (array $t): array => [
                        'value' => $t['percent'] === null ? 0.0 : 1.0,
                        'color' => $t['percent'] === null ? 'var(--bs-secondary-color)' : ($t['percent'] >= 99.9 ? '#2f9e44' : ($t['percent'] >= 95 ? '#f59f00' : '#e03131')),
                        'title' => $datum($t['day']) . ' · ' . ($t['percent'] === null ? t('overview.not_checked') : $prozent($t['percent'])),
                    ], $erreichbar['days']), 34) ?>
                    <div class="sv-axis"><span><?= e(t('overview.days_30')) ?></span><span><?= e(t('overview.today')) ?></span></div>
                </div>
            </div></section>
        </div>
    <?php endif; ?>

    <?php if (isset($usage['usage']['measured_at'])): ?>
        <?php
        $belegt = $usage['usage'];
        $grenze = (int) ($usage['state']['disk']['limit'] ?? 0);
        // Mit Grenze zeigt der Ring, wie voll die Webseite ist; Datenbanken und Sicherungen zählen dort nicht mit
        $teile = [['value' => (float) $belegt['disk'], 'color' => 'var(--sv-brand)', 'title' => t('files.title') . ': ' . bytes_text((int) $belegt['disk'])]];
        if ($grenze === 0) {
            $teile[] = ['value' => (float) $belegt['databases'], 'color' => '#12b886', 'title' => t('tile.databases') . ': ' . bytes_text((int) $belegt['databases'])];
            $teile[] = ['value' => (float) $belegt['backups'], 'color' => '#868e96', 'title' => t('tile.backups') . ': ' . bytes_text((int) $belegt['backups'])];
        }
        $alles = (int) $belegt['disk'] + (int) $belegt['databases'] + (int) $belegt['backups'];
        ?>
        <div class="col-12 col-md-6 col-xxl-3">
            <section class="card h-100"><div class="card-body">
                <?php $kopf('folder', t('overview.storage'), $ziel('usage')); ?>
                <div class="d-flex align-items-center gap-2">
                    <?= Chart::ring($teile, $grenze > 0 ? round($belegt['disk'] / $grenze * 100) . ' %' : bytes_text($alles, 0), $grenze > 0 ? (float) $grenze : null) ?>
                    <ul class="sv-legend">
                        <li><span class="sv-dot" style="background:var(--sv-brand)"></span><?= e(t('files.title')) ?><strong><?= e(bytes_text((int) $belegt['disk'], (int) $belegt['disk'] >= 104857600 ? 0 : 1)) ?></strong></li>
                        <li><span class="sv-dot" style="background:#12b886"></span><?= e(t('tile.databases')) ?><strong><?= e(bytes_text((int) $belegt['databases'], (int) $belegt['databases'] >= 104857600 ? 0 : 1)) ?></strong></li>
                        <li><span class="sv-dot" style="background:#868e96"></span><?= e(t('tile.backups')) ?><strong><?= e(bytes_text((int) $belegt['backups'], (int) $belegt['backups'] >= 104857600 ? 0 : 1)) ?></strong></li>
                    </ul>
                </div>
                <div class="sv-metric-note mt-3"><?= e($grenze > 0 ? t('overview.storage_limit', ['limit' => bytes_text($grenze, 0)])
                    : t('overview.files', ['count' => $zahl((int) $belegt['disk_files'])])) ?></div>
            </div></section>
        </div>
    <?php endif; ?>

    <?php if ($backups !== null): ?>
        <?php $letzte = $backups['list'][0] ?? null; ?>
        <div class="col-12 col-md-6 col-xxl-3">
            <section class="card h-100"><div class="card-body d-flex flex-column">
                <?php $kopf('disk', t('tile.backups'), $ziel('backups')); ?>
                <div class="sv-metric-value"><?= e($letzte === null ? t('overview.backup_none') : WebsiteOverview::ago((int) strtotime((string) $letzte['created_at']), $jetzt)) ?></div>
                <div class="sv-metric-note mb-3">
                    <?= e(in_array($backups['schedule'], ['daily', 'weekly'], true)
                        ? t('overview.backup_' . $backups['schedule'], ['hour' => (int) $backups['hour'], 'count' => count($backups['list'])])
                        : t('overview.backup_manual', ['count' => count($backups['list'])])) ?>
                </div>
                <div class="mt-auto">
                    <?= Chart::columns(array_map(static fn (array $t): array => ['value' => (float) $t['bytes'], 'color' => $t['bytes'] > 0 ? '#2f9e44' : 'var(--bs-secondary-color)',
                        'title' => $datum($t['day']) . ' · ' . ($t['bytes'] > 0 ? bytes_text($t['bytes']) : t('overview.backup_gap'))],
                        WebsiteOverview::backupDays($backups['list'], $jetzt)), 34) ?>
                    <div class="sv-axis"><span><?= e(t('overview.days_14')) ?></span><span><?= e(t('overview.today')) ?></span></div>
                </div>
            </div></section>
        </div>
    <?php endif; ?>

    <?php if ($cert !== null): ?>
        <?php
        $rest = $cert['status']['days_left'];
        $farbe = $rest === null || $rest <= 0 ? '#e03131' : ($rest <= 14 ? '#f59f00' : '#2f9e44');
        ?>
        <div class="col-12 col-md-6 col-xxl-3">
            <section class="card h-100"><div class="card-body">
                <?php $kopf('ssl', t('overview.certificate'), $ziel('ssl')); ?>
                <div class="d-flex align-items-center gap-3">
                    <?php // Voller Ring = 90 Tage, die übliche Laufzeit von Let's Encrypt ?>
                    <?= Chart::ring([['value' => (float) max(0, min(90, (int) $rest)), 'color' => $farbe, 'title' => t('overview.days_left', ['count' => (int) $rest])]],
                        $rest === null ? '–' : (string) max(0, (int) $rest), 90.0) ?>
                    <div class="min-w-0">
                        <div class="fw-medium"><?= e(t('cert.state_' . $cert['status']['state'])) ?></div>
                        <?php if ($rest !== null): ?>
                            <div class="sv-metric-note"><?= e(t('overview.days_left', ['count' => max(0, (int) $rest)])) ?></div>
                            <div class="sv-metric-note"><?= e(t('tile.ssl_expiry', ['date' => date('d.m.Y', (int) strtotime((string) $cert['status']['expires_at']))])) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div></section>
        </div>
    <?php endif; ?>

    <?php if ($usage !== null): ?>
        <div class="col-12 col-xl-6">
            <section class="card h-100"><div class="card-body">
                <?php $kopf('security', t('overview.notes'), count($hinweise) > 5 ? $ziel('security') : null, t('overview.all_notes', ['count' => count($hinweise)])); ?>
                <?php if ($hinweise === []): ?>
                    <p class="d-flex gap-2 mb-0"><?= icon('ok', 'text-success mt-1 flex-shrink-0') ?><span><?= e(t('websec.all_good')) ?></span></p>
                <?php else: ?>
                    <ul class="sv-lines">
                        <?php foreach (array_slice($hinweise, 0, 5) as [$ton, $text, $zusatz, $link]): ?>
                            <li>
                                <span class="sv-dot text-bg-<?= e($ton) ?>"></span>
                                <span class="min-w-0 flex-grow-1"><?= e($text) ?><?php if ($zusatz !== ''): ?><span class="d-block sv-metric-note text-break"><?= e($zusatz) ?></span><?php endif; ?></span>
                                <?php if ($link !== null): ?><a class="small text-decoration-none" href="<?= e($link) ?>"><?= e(t('websec.fix')) ?></a><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div></section>
        </div>
        <div class="col-12 col-xl-6">
            <section class="card h-100"><div class="card-body">
                <?php $kopf('clock', t('overview.recent')); ?>
                <ul class="sv-lines">
                    <?php foreach ($ereignisse as $ereignis): ?>
                        <li>
                            <?= icon($ereignis['icon'], ($ereignis['ok'] ? 'text-secondary' : 'text-danger') . ' flex-shrink-0') ?>
                            <span class="min-w-0 flex-grow-1 text-break<?= $ereignis['ok'] ? '' : ' text-danger' ?>">
                                <?php if ($ereignis['url'] !== ''): ?><a class="text-reset text-decoration-none" href="<?= e($ereignis['url']) ?>"><?= e($ereignis['text']) ?></a>
                                <?php else: ?><?= e($ereignis['text']) ?><?php endif; ?>
                            </span>
                            <time class="sv-metric-note text-nowrap" datetime="<?= e(date('c', $ereignis['time'])) ?>" title="<?= e(date('d.m.Y H:i', $ereignis['time'])) ?>"><?= e(WebsiteOverview::ago($ereignis['time'], $jetzt)) ?></time>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div></section>
        </div>
    <?php endif; ?>
</div>

<?php $gesperrt = []; ?>
<section class="card mb-3" aria-label="<?= e(t('overview.tools')) ?>">
    <div class="card-body">
        <div class="row g-4">
            <?php foreach ($groups as $gruppe): ?>
                <div class="col-12 col-md-6 col-xl-4">
                    <h2 class="sv-tools-title"><?= e($gruppe['title']) ?></h2>
                    <ul class="sv-tools">
                        <?php foreach ($gruppe['tiles'] as $werkzeug): ?>
                            <?php if ($werkzeug['unavailable']) { $gesperrt[] = $werkzeug; continue; } ?>
                            <li><a href="<?= e($werkzeug['href']) ?>">
                                <?= icon($werkzeug['icon']) ?>
                                <span class="sv-tools-name"><?= e($werkzeug['title']) ?></span>
                                <span class="sv-tools-note"><?= e($werkzeug['short'] ?? $werkzeug['note']) ?></span>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if ($gesperrt !== []): ?>
            <p class="small text-secondary mt-3 mb-0"><?= e(t('overview.unavailable')) ?>
                <?php foreach ($gesperrt as $i => $werkzeug): ?><?= $i > 0 ? ' · ' : '' ?><a class="link-secondary" href="<?= e($werkzeug['href']) ?>"><?= e($werkzeug['title']) ?></a><?php endforeach; ?>
            </p>
        <?php endif; ?>
    </div>
</section>
