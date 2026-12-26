<?php
declare(strict_types=1);

/**
 * Ergebnis von „Prüfen“ für Spieleserver, in der Web-Einrichtung und unter „Spieleserver“.
 *
 * @var list<array{state: string, key: string, values: array<string, string>}> $checks
 */
$stufen = array_column($checks, 'state');
$stufe = in_array('fail', $stufen, true) ? 'fail' : (in_array('warn', $stufen, true) ? 'warn' : 'ok');
$bild = ['ok' => ['check', 'text-success'], 'warn' => ['warn', 'text-warning'], 'fail' => ['close', 'text-danger']];
?>
<h2 class="h6 mt-4"><?= e(t('setup.games_result_' . $stufe)) ?></h2>
<ul class="list-unstyled mb-0">
    <?php foreach ($checks as $punkt): ?>
        <li class="d-flex gap-2 mb-2"><?= icon($bild[$punkt['state']][0], $bild[$punkt['state']][1] . ' flex-shrink-0 mt-1') ?>
            <span class="text-break"><span class="visually-hidden"><?= e(t('setup.state_' . $punkt['state'])) ?>: </span><?= e(t($punkt['key'], $punkt['values'])) ?></span></li>
    <?php endforeach; ?>
</ul>
