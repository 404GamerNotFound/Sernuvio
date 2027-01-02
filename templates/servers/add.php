<?php
/**
 * Server aufnehmen: Code anlegen, warten, vergleichen und bestätigen.
 *
 * @var string $problem Warum es gerade nicht geht, sonst leer
 * @var list<array<string, mixed>> $joins siehe ClusterJoin::open()
 * @var string $endpoint Vorschlag für die Adresse dieses Servers
 */
$zustaende = array_column($joins, 'state');
// Steht etwas zum Bestätigen da, lädt die Seite nicht neu: Das nähme das eingetippte Kennwort wieder weg
$warten = array_intersect(['open', 'approved'], $zustaende) !== [] && !in_array('waiting', $zustaende, true);
$farbe = ['waiting' => 'text-bg-warning', 'approved' => 'text-bg-info', 'done' => 'text-bg-success'];
?>
<div class="mb-4"<?= $warten ? ' data-sv-poll="5"' : '' ?>>
    <h1 class="h4 mb-1"><?= e(t('cluster_join.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('cluster_join.intro')) ?></p>
</div>

<?php if ($problem !== ''): ?><div class="alert alert-warning" role="alert"><?= e($problem) ?></div><?php endif; ?>

<?php foreach ($joins as $j): $d = $j['data']; ?>
<section class="card mb-4" id="join-<?= e($j['id']) ?>">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <h2 class="h5 mb-0 text-break"><?= e($j['name']) ?></h2>
        <span class="badge <?= $farbe[$j['state']] ?? 'text-bg-secondary' ?>"><?= e(t('cluster_join.state_' . $j['state'])) ?></span>
    </div>
    <div class="card-body">
        <?php if ($j['state'] === 'open'): ?>
            <p><?= e(t('cluster_join.run_hint')) ?></p>
            <pre class="sv-mono small border rounded p-3 mb-3 text-break" style="white-space: pre-wrap"><?= e($j['command']) ?></pre>
            <button type="button" class="btn btn-primary" data-sv-copy="<?= e($j['command']) ?>" data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
            <p class="small text-secondary mt-3 mb-0"><?= e(t('cluster_join.run_note', ['time' => duration_text(max(60, $j['expires_at'] - time()))])) ?></p>
        <?php elseif ($j['state'] === 'waiting'): ?>
            <p><?= e(t('cluster_join.compare_hint')) ?></p>
            <p class="sv-mono fw-medium text-break mb-3" style="font-size: 1.75rem"><?= e($j['words']) ?></p>
            <dl class="row small mb-3">
                <?php foreach (['host' => $d['host'], 'from' => $d['from'], 'version' => $d['version'], 'fingerprint' => $d['fingerprint']] as $feld => $wert): if ($wert === '') { continue; } ?>
                    <dt class="col-sm-4 col-lg-3 text-secondary fw-normal"><?= e(t('cluster_join.' . $feld)) ?></dt><dd class="col-sm-8 col-lg-9 text-break"><?= e($wert) ?></dd>
                <?php endforeach; ?>
            </dl>
            <form method="post" action="/servers/add/<?= e($j['id']) ?>/confirm">
                <?= csrf_field() ?>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="ip-<?= e($j['id']) ?>"><?= e(t('servers.public_address')) ?></label>
                        <input class="form-control" id="ip-<?= e($j['id']) ?>" name="public_ip" value="<?= e($d['from']) ?>" required autocomplete="off" aria-describedby="ip-hint-<?= e($j['id']) ?>">
                        <div class="form-text" id="ip-hint-<?= e($j['id']) ?>"><?= e(t('cluster_join.public_ip_hint')) ?></div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="pw-<?= e($j['id']) ?>"><?= e(t('account.current_password')) ?></label>
                        <input class="form-control" id="pw-<?= e($j['id']) ?>" type="password" name="current_password" required autocomplete="current-password">
                    </div>
                </div>
                <button class="btn btn-primary mt-3" type="submit"><?= e(t('cluster_join.confirm')) ?></button>
            </form>
        <?php elseif ($j['state'] === 'approved'): ?>
            <?php if ($j['error'] !== ''): ?>
                <div class="alert alert-danger" role="alert"><?= e($j['error']) ?></div>
                <p class="mb-0"><?= e(t('cluster_join.retry_hint')) ?></p>
            <?php else: ?>
                <p class="d-flex gap-2 mb-0"><span class="spinner-border spinner-border-sm mt-1 flex-shrink-0" aria-hidden="true"></span><span><?= e(t('cluster_join.connecting')) ?></span></p>
            <?php endif; ?>
        <?php elseif ($j['state'] === 'done'): ?>
            <p><?= e(t('cluster_join.done_hint')) ?></p>
            <a class="btn sv-chip" href="/servers/<?= (int) $j['server_id'] ?>/connection"><?= e(t('cluster_join.connection')) ?></a>
        <?php else: ?>
            <p class="mb-0"><?= e(t('cluster_join.expired_hint')) ?></p>
        <?php endif; ?>
        <form class="mt-3" method="post" action="/servers/add/<?= e($j['id']) ?>/cancel"<?= $j['state'] === 'approved' ? ' data-sv-confirm="' . e(t('cluster_join.cancel_confirm')) . '"' : '' ?>>
            <?= csrf_field() ?>
            <button class="btn btn-sm sv-chip" type="submit"><?= e(t(in_array($j['state'], ['done', 'expired'], true) ? 'cluster_join.dismiss' : 'common.cancel')) ?></button>
        </form>
    </div>
</section>
<?php endforeach; ?>

<?php // Die Seite lädt sich beim Warten neu, ein halb ausgefülltes Formular wäre dann weg ?>
<?php if ($problem === '' && !$warten): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('cluster_join.new')) ?></h2></div>
    <div class="card-body">
        <form method="post" action="/servers/add">
            <?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="join-name"><?= e(t('cluster_join.name')) ?></label>
                    <input class="form-control" id="join-name" name="name" maxlength="120" required autocomplete="off">
                    <div class="form-text"><?= e(t('cluster_join.name_hint')) ?></div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="join-endpoint"><?= e(t('cluster_join.endpoint')) ?></label>
                    <input class="form-control" id="join-endpoint" name="endpoint" value="<?= e($endpoint) ?>" maxlength="253" required autocapitalize="none" spellcheck="false">
                    <div class="form-text"><?= e(t('cluster_join.endpoint_hint')) ?></div>
                </div>
            </div>
            <button class="btn btn-primary mt-3" type="submit"><?= e(t('cluster_join.create')) ?></button>
        </form>
    </div>
</section>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('cluster_join.what')) ?></h2></div>
    <ul class="card-body mb-0 ps-5">
        <?php foreach (['what_vpn', 'what_empty', 'what_hosting', 'what_not'] as $punkt): ?><li class="mb-1"><?= e(t('cluster_join.' . $punkt)) ?></li><?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>
<p class="small text-secondary"><a href="/settings/system/sync"><?= e(t('cluster_join.by_hand')) ?></a></p>
