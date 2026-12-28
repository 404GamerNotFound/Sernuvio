<?php
declare(strict_types=1);

/**
 * @var array<string, mixed> $a
 * @var array<string, mixed> $facts
 * @var string $csrf
 */
$ja = static fn (string $text = ''): string => $text === '' ? t('setup.yes') : $text;
$nein = t('setup.no');
$gruppen = [
    'account' => ['auth.email' => $a['admin_email'] === '' ? t('setup.account_none') : $a['admin_email']],
    'server' => [
        'setup.server_name' => $a['server_name'] === '' ? t('setup.unchanged') : $a['server_name'],
        'setup.webserver' => $a['webserver'] === 'apache' ? 'Apache' : 'nginx',
        'setup.panel_address' => $a['panel_mode'] === 'keep' ? t('setup.unchanged') : ($a['panel_mode'] === 'host' ? $a['panel_host'] : t('setup.panel_port_label') . ' ' . $a['panel_port']),
    ],
    'services' => [
        'setup.database' => t('setup.database_' . $a['database']),
        'setup.service_dns' => $a['dns'] ? $ja() : $nein,
        'setup.service_mail' => $a['mail'] ? $ja() : $nein,
        'setup.service_webmail' => $a['webmail'] ? $ja() : $nein,
        'setup.service_calendar' => $a['calendar'] ? $ja() : $nein,
        'setup.service_analytics' => $a['analytics'] ? $ja() : $nein,
        'setup.service_vms' => $a['vms'] ? $ja() : $nein,
        'setup.service_steam' => $a['steam'] ? $ja() : $nein,
        'setup.service_ftp' => $a['ftp'] ? $ja() : $nein,
        'setup.service_disk_quota' => $a['disk_quota'] ? $ja() : $nein,
        'setup.service_postgres' => $a['postgres'] ? $ja() : $nein,
        'setup.service_docker' => $a['docker'] ? $ja() : $nein,
        'setup.service_hardening' => $a['hardening'] ? $ja() : $nein,
        'setup.service_auto_updates' => $a['auto_updates'] ? $ja() : $nein,
    ],
    'games' => [
        'setup.game_panel' => $a['game_panel'] ? $a['game_host'] : $nein,
        'setup.game_node' => $a['game_node'] ? $a['node_host'] : $nein,
    ],
];
?>
<h1 class="h4"><?= e(t('setup.review_title')) ?></h1>
<p class="text-secondary"><?= e(t('setup.review_intro')) ?></p>
<?php foreach ($gruppen as $name => $zeilen): ?>
    <section class="mb-3">
        <div class="d-flex justify-content-between align-items-baseline">
            <h2 class="h6 mb-0"><?= e(t('setup.step_' . $name)) ?></h2>
            <a class="small" href="/?step=<?= e($name) ?>"><?= e(t('setup.change')) ?><span class="visually-hidden">: <?= e(t('setup.step_' . $name)) ?></span></a>
        </div>
        <dl class="sv-setup-list">
            <?php foreach ($zeilen as $label => $wert): ?>
                <div><dt><?= e(t($label)) ?></dt><dd class="<?= $wert === $nein ? 'text-secondary' : '' ?>"><?= e($wert) ?></dd></div>
            <?php endforeach; ?>
        </dl>
    </section>
<?php endforeach; ?>
<form method="post" action="/install" class="mt-4">
    <input type="hidden" name="_token" value="<?= e($csrf) ?>">
    <button class="btn btn-primary btn-lg" type="submit"><?= e(t('setup.start')) ?></button>
    <p class="small text-secondary mt-2 mb-0"><?= e(t('setup.start_hint')) ?></p>
</form>
