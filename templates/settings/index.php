<?php
/**
 * Einstieg in die Einstellungen.
 *
 * @var int $changed Zahl der Betriebseinstellungen, die von der Vorgabe abweichen
 */
$bereiche = [
    'settings.hub_panel' => [
        ['/settings/license', 'ok', 'license.title', 'license.hub'],
        ['/settings/licenses', 'file', 'licenses.title', 'licenses.intro'],
        ['/settings/options', 'settings', 'options.title', 'settings.hub_options'],
        ['/settings/system/security', 'security', 'security.title', 'settings.hub_security'],
        ['/settings/system/notifications', 'info', 'notifications.title', 'notifications.subtitle'],
        ['/settings/themes', 'theme-light', 'themes.title', 'themes.hub'],
        ['/settings/system/plugins', 'package', 'plugins.title', 'plugins.intro'],
        ['/settings/system/extras', 'link', 'extras.title', 'extras.intro'],
        ['/settings/system/analytics', 'activity', 'analytics.title', 'settings.hub_analytics'],
    ],
    'settings.hub_protection' => [
        ['/settings/protection', 'shield', 'protect.title', 'protect.intro'],
        ['/settings/system/ssh', 'ssh', 'ssh.title', 'settings.hub_ssh'],
        ['/settings/system/vpn', 'link', 'vpn.title', 'settings.hub_vpn'],
        ['/settings/system/firewall', 'protected', 'firewall.title', 'settings.hub_firewall'],
        ['/settings/system/ports', 'external', 'ports.title', 'ports.intro'],
    ],
    'settings.hub_server' => [
        ['/settings/system', 'ok', 'settings.system_title', 'settings.hub_system'],
        ['/settings/server-backup', 'disk', 'server_backup.title', 'server_backup.hub'],
        ['/settings/php', 'php', 'settings.php_title', 'settings.hub_php'],
        ['/settings/update', 'refresh', 'update.title', 'update.subtitle'],
        ['/settings/system/docker', 'stack', 'docker.title', 'docker.server_intro'],
        ['/settings/system/sync', 'copy', 'website_sync.server_setup', 'settings.hub_sync'],
        ['/settings/system/cluster', 'stack', 'cluster_setup.title', 'settings.hub_cluster'],
        ['/vms', 'server', 'nav.vms', 'vms.hub'],
        ['/games', 'stack', 'nav.games', 'settings.hub_games'],
        ['/steam', 'play', 'steam.title', 'steam.hub'],
        ['/import/plesk', 'upload', 'plesk.title', 'plesk.subtitle'],
    ],
];
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('nav.settings')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('settings.hub_intro')) ?></p>
</div>

<?php foreach ($bereiche as $ueberschrift => $eintraege): ?>
    <section class="mb-4">
        <h2 class="h6 text-secondary mb-2"><?= e(t($ueberschrift)) ?></h2>
        <div class="card">
            <div class="list-group list-group-flush">
                <?php foreach ($eintraege as [$adresse, $symbol, $titel, $text]): ?>
                    <a class="list-group-item list-group-item-action d-flex align-items-center gap-3 py-3" href="<?= e($adresse) ?>">
                        <?= icon($symbol, 'text-secondary flex-shrink-0') ?>
                        <span class="min-w-0 flex-grow-1">
                            <span class="fw-medium d-block"><?= e(t($titel)) ?></span>
                            <span class="small text-secondary d-block"><?= e(t($text)) ?></span>
                        </span>
                        <?php if ($adresse === '/settings/options' && $changed > 0): ?>
                            <span class="badge text-bg-primary-subtle text-primary-emphasis"><?= e(t('options.changed_count', ['count' => (string) $changed])) ?></span>
                        <?php endif; ?>
                        <?= icon('chevron', 'text-secondary flex-shrink-0') ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
<?php endforeach; ?>
