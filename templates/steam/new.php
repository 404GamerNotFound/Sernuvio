<?php
/**
 * @var string $game
 * @var array<string, mixed> $values Eingaben nach einem Fehler
 * @var ?array<string, mixed> $state
 */
use Sernuvio\Core\SteamCatalog;
use Sernuvio\Core\View;

$spiel = SteamCatalog::GAMES[$game];
$werte = $values + ['name' => $spiel['name'], 'memory_mb' => $spiel['memory'], 'cpu' => 0, 'port' => ''] + array_map(static fn (array $r): string|int => $r[0], $spiel['fields']);
$werte['port'] = $werte['port'] ?: '';
$werte['app'] = ($werte['app'] ?? 0) ?: '';
$gesamt = $state['memory'] ?? 0;
?>
<h1 class="h4 mb-1"><?= e(t('steam.new', ['game' => SteamCatalog::name($game)])) ?></h1>
<p class="text-secondary"><?= e(t('steam.new_intro', ['size' => $spiel['disk'], 'free' => $state['free'] ?? 0])) ?></p>

<?php if ($gesamt > 0 && $spiel['memory'] > $gesamt): ?><div class="alert alert-warning" role="alert"><?= e(t('steam.memory_low', ['need' => bytes_text($spiel['memory'] * 1048576), 'have' => bytes_text($gesamt * 1048576)])) ?></div><?php endif; ?>
<?php if (isset($spiel['hint'])): ?><div class="alert alert-info" role="note"><?= e(t($spiel['hint'])) ?></div><?php endif; ?>
<?php if ($game === SteamCatalog::CUSTOM): ?><div class="alert alert-info" role="note"><?= e(t('steam.hint_custom')) ?></div><?php endif; ?>

<form method="post" action="/steam" class="card">
    <?= csrf_field() ?>
    <input type="hidden" name="game" value="<?= e($game) ?>">
    <div class="card-body">
        <?= View::partial('steam/fields', ['game' => $game, 'v' => $werte, 'new' => true, 'total' => $gesamt]) ?>
        <div class="d-flex flex-wrap gap-2 mt-4">
            <button class="btn btn-primary" type="submit"><?= e(t('steam.install')) ?></button>
            <a class="btn sv-chip" href="/steam"><?= e(t('common.cancel')) ?></a>
        </div>
    </div>
</form>
