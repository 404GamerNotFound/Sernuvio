<?php
use Sernuvio\Core\SiteIsolation;

$isSsh = (string) $credential['type'] === 'ssh';

// Der Pfad, den *dieser* Zugang nach dem Verbinden sieht. Bei einer
// isolierten Webseite ist das nicht der Pfad des Wirts: sshd setzt
// ChrootDirectory auf das Jail, also heißt das Verzeichnis dort /site.
$webseite = ['id' => (int) $credential['website_id'],
    'domain' => (string) $credential['website_domain'],
    'origin_domain' => $credential['origin_domain'] ?? null,
    'document_root' => (string) $credential['website_document_root']];
$eigen = (int) ($credential['managed'] ?? 0) === 1;
// Eigene Zugänge landen direkt in ihrem Ordner und sehen darüber nichts
$verzeichnis = $eigen ? '/' : SiteIsolation::displayRoot($webseite);
$sftpPort = \Sernuvio\Core\FtpAccounts::SFTP_PORT;
$command = $eigen ? 'sftp -P ' . $sftpPort . ' -o User=' . escapeshellarg((string) $credential['username']) . ' ' . escapeshellarg((string) $credential['host']) : ($isSsh
    ? 'ssh -p ' . (int) $credential['port'] . ' -- ' . escapeshellarg($credential['username'] . '@' . $credential['host'])
    : 'ftp -p ' . escapeshellarg((string) $credential['host']) . ' ' . (int) $credential['port']);
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('credentials.connection_info')) ?></h1>
        <p class="text-secondary mb-0">
            <a class="text-decoration-none" href="/websites/<?= (int) $credential['website_id'] ?>">
                <?= e($credential['website_name']) ?>
            </a>
            · <?= e($credential['website_domain']) ?>
        </p>
    </div>
    <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="/credentials">
        <?= icon('back') ?><span><?= e(t('credentials.title')) ?></span>
    </a>
</div>

<div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
    <div><?= e(t('credentials.reveal_warning')) ?></div>
</div>

<div class="card">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon($isSsh ? 'ssh' : 'ftp', 'text-secondary') ?>
        <span class="fw-medium"><?= e($eigen ? 'SFTP / FTP' : strtoupper((string) $credential['type'])) ?></span>
    </div>
    <div class="card-body">
        <?php
        $rows = [
            ['label' => t('credentials.host'), 'value' => (string) $credential['host']],
            ['label' => $eigen ? t('ftp.port_sftp') : t('credentials.port'), 'value' => (string) ($eigen ? $sftpPort : (int) $credential['port'])],
            ...($eigen ? [['label' => t('ftp.port_ftp'), 'value' => (string) (int) $credential['port']]] : []),
            ['label' => t('credentials.website'), 'value' => (string) $credential['website_domain']],
            ['label' => t('credentials.website_directory'), 'value' => $verzeichnis],
            ['label' => t('credentials.username'), 'value' => (string) $credential['username']],
            ['label' => t('credentials.password'), 'value' => $password],
        ];
        ?>
        <?php foreach ($rows as $row): ?>
            <div class="row align-items-center g-2 py-2 border-bottom">
                <div class="col-12 col-sm-3 text-secondary small"><?= e($row['label']) ?></div>
                <div class="col-12 col-sm-7">
                    <code class="sv-mono user-select-all"><?= e($row['value']) ?></code>
                </div>
                <div class="col-12 col-sm-2 text-sm-end">
                    <button type="button" class="btn btn-sm sv-chip"
                            data-sv-copy="<?= e($row['value']) ?>"
                            data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                </div>
            </div>
        <?php endforeach; ?>

        <div class="row align-items-center g-2 pt-3">
            <div class="col-12 col-sm-3 text-secondary small"><?= e(t('credentials.command')) ?></div>
            <div class="col-12 col-sm-7"><code class="sv-mono user-select-all"><?= e($command) ?></code></div>
            <div class="col-12 col-sm-2 text-sm-end">
                <button type="button" class="btn btn-sm sv-chip"
                        data-sv-copy="<?= e($command) ?>"
                        data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
            </div>
        </div>
    </div>
</div>
