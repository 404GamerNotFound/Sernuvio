<?php if ($address !== null): ?>
    <?php if (filter_var($address, FILTER_VALIDATE_IP) !== false): ?>
        <p class="form-text mb-0"><?= e(t('hosting.dns_hint')) ?></p>
        <code><?= e($domain . '  ' . (str_contains($address, ':') ? 'AAAA' : 'A') . '  ' . $address) ?></code>
    <?php else: ?>
        <p class="form-text mb-0"><?= e(t('hosting.server_address')) ?> <code><?= e($address) ?></code></p>
    <?php endif; ?>
<?php endif; ?>
