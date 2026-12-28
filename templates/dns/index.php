<?php
/**
 * @var bool $konfiguriert
 * @var list<string> $zonen
 * @var string $aktiv
 * @var list<array{name: string, type: string, ttl: int, content: string}> $eintraege
 * @var list<string> $typen
 * @var int $standardTtl
 * @var ?string $fehler
 */
?>
<div class="mb-4">
    <h1 class="h3 mb-1"><?= e(t('dns.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('dns.intro')) ?></p>
</div>

<?php if (!$konfiguriert): ?>
    <div class="alert alert-warning"><?= e(t('dns.not_configured')) ?></div>
<?php else: ?>
    <?php if ($fehler !== null): ?>
        <div class="alert alert-danger"><?= e($fehler) ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-12 col-lg-4">
            <div class="card mb-4">
                <div class="card-header"><?= e(t('dns.zones')) ?></div>
                <div class="list-group list-group-flush">
                    <?php if ($zonen === []): ?>
                        <div class="list-group-item text-secondary"><?= e(t('dns.zones_empty')) ?></div>
                    <?php endif; ?>
                    <?php foreach ($zonen as $zone): ?>
                        <a class="list-group-item list-group-item-action<?= $zone === $aktiv ? ' active' : '' ?>"
                           href="/dns?zone=<?= e(rawurlencode($zone)) ?>"><?= e($zone) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
            <form method="post" action="/dns/zones" class="card card-body mb-4">
                <?= csrf_field() ?>
                <label for="zone" class="form-label"><?= e(t('dns.zone_name')) ?></label>
                <div class="input-group">
                    <input type="text" class="form-control" id="zone" name="zone" required placeholder="example.com">
                    <button type="submit" class="btn btn-primary"><?= e(t('dns.create_zone')) ?></button>
                </div>
            </form>
            <?php require __DIR__ . '/secondary.php'; ?>
        </div>

        <div class="col-12 col-lg-8">
            <?php if ($aktiv === ''): ?>
                <div class="card card-body text-secondary"><?= e(t('dns.choose_zone')) ?></div>
            <?php else: ?>
                <div class="card mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span class="fw-semibold"><?= e($aktiv) ?></span>
                        <a class="btn btn-sm btn-outline-secondary ms-auto me-2" href="/dns/diagnose?domain=<?= e(rawurlencode(rtrim($aktiv, '.'))) ?>"><?= e(t('dnsdiag.run')) ?></a>
                        <form method="post" action="/dns/zones/delete" class="m-0">
                            <?= csrf_field() ?>
                            <input type="hidden" name="zone" value="<?= e($aktiv) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('dns.delete_zone')) ?></button>
                        </form>
                    </div>
                    <form method="post" action="/dns/vorlagen" class="card-body border-bottom">
                        <?= csrf_field() ?>
                        <input type="hidden" name="zone" value="<?= e($aktiv) ?>">
                        <p class="small text-secondary mb-2"><?= e(t('dns.apply_templates_hint')) ?></p>
                        <button type="submit" class="btn btn-sm btn-outline-primary"><?= e(t('dns.apply_templates')) ?></button>
                    </form>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th scope="col"><?= e(t('dns.col_name')) ?></th>
                                    <th scope="col"><?= e(t('dns.col_type')) ?></th>
                                    <th scope="col"><?= e(t('dns.col_ttl')) ?></th>
                                    <th scope="col"><?= e(t('dns.col_content')) ?></th>
                                    <th scope="col"></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if ($eintraege === []): ?>
                                <tr><td colspan="5" class="text-secondary"><?= e(t('dns.empty')) ?></td></tr>
                            <?php endif; ?>
                            <?php foreach ($eintraege as $eintrag): ?>
                                <tr>
                                    <td class="sv-mono"><?= e($eintrag['name']) ?></td>
                                    <td><?= e($eintrag['type']) ?></td>
                                    <td><?= e((string) $eintrag['ttl']) ?></td>
                                    <td class="sv-mono text-break"><?= e($eintrag['content']) ?></td>
                                    <td class="text-end">
                                        <form method="post" action="/dns/records/delete" class="m-0">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="zone" value="<?= e($aktiv) ?>">
                                            <input type="hidden" name="name" value="<?= e($eintrag['name']) ?>">
                                            <input type="hidden" name="type" value="<?= e($eintrag['type']) ?>">
                                            <input type="hidden" name="content" value="<?= e($eintrag['content']) ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('dns.delete_record')) ?></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <?php require __DIR__ . '/dnssec.php'; ?>

                <form method="post" action="/dns/records" class="card card-body">
                    <?= csrf_field() ?>
                    <input type="hidden" name="zone" value="<?= e($aktiv) ?>">
                    <h2 class="h6"><?= e(t('dns.add_record')) ?></h2>
                    <div class="row g-2">
                        <div class="col-12 col-md-3">
                            <label for="name" class="form-label"><?= e(t('dns.col_name')) ?></label>
                            <input type="text" class="form-control" id="name" name="name" placeholder="@">
                            <div class="form-text"><?= e(t('dns.name_hint')) ?></div>
                        </div>
                        <div class="col-6 col-md-2">
                            <label for="type" class="form-label"><?= e(t('dns.col_type')) ?></label>
                            <select class="form-select" id="type" name="type">
                                <?php foreach ($typen as $typ): ?>
                                    <option value="<?= e($typ) ?>"><?= e($typ) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-md-2">
                            <label for="ttl" class="form-label"><?= e(t('dns.col_ttl')) ?></label>
                            <input type="number" class="form-control" id="ttl" name="ttl" min="60" max="86400" value="<?= e((string) $standardTtl) ?>">
                        </div>
                        <div class="col-12 col-md-5">
                            <label for="content" class="form-label"><?= e(t('dns.col_content')) ?></label>
                            <input type="text" class="form-control sv-mono" id="content" name="content" required>
                            <div class="form-text"><?= e(t('dns.content_hint')) ?></div>
                        </div>
                    </div>
                    <div class="mt-3">
                        <button type="submit" class="btn btn-primary"><?= e(t('dns.add_record')) ?></button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>
