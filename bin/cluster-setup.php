<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterSetup;
use Sernuvio\Core\ClusterSetupPreflight;

try {
    App::init(dirname(__DIR__));
    $mode = $argv[1] ?? '';
    $role = $argv[3] ?? '';
    if (!(count($argv) === 3 && $mode === '--check')
        && !(count($argv) === 4 && in_array($mode, ['--install', '--extend'], true)
            && in_array($role, ['active', 'standby'], true))) {
        throw new InvalidArgumentException(t('cluster_setup.cli_usage'));
    }

    $file = $argv[2];
    $json = is_file($file) ? @file_get_contents($file, false, null, 0, 65537) : false;
    if ($json === false || strlen($json) > 65536) {
        throw new RuntimeException(t('cluster_setup.cli_read', ['path' => $file]));
    }

    $input = json_decode($json, true);
    if (!is_array($input) || !str_starts_with(ltrim($json), '{')) {
        throw new RuntimeException(t('cluster_setup.cli_json'));
    }

    $form = ClusterSetup::formFor($input);
    if (count($form['servers']) < ClusterSetup::MIN_SERVERS) {
        throw new RuntimeException(t('cluster_setup.cli_nodes'));
    }

    $serverErrors = ClusterSetup::serverErrors($form['servers']);
    $infrastructureErrors = ClusterSetup::infrastructureErrors($form['infrastructure']);
    if ($serverErrors !== [] || $infrastructureErrors !== []) {
        foreach ($serverErrors as $index => $fields) {
            foreach ($fields as $field => $message) {
                fwrite(STDERR, sprintf("%s [%s] %s\n", t('cluster_setup.node', ['number' => $index + 1]), $field, t($message)));
            }
        }
        foreach ($infrastructureErrors as $field => $message) {
            fwrite(STDERR, sprintf("[%s] %s\n", $field, t($message)));
        }
        exit(1);
    }

    $config = ClusterSetup::normalized($input, $form);
    if ($mode !== '--check') {
        $extend = $mode === '--extend';
        ClusterSetupPreflight::install($config, App::root(), $role, $extend);
        echo t($extend ? 'cluster_setup.cli_extended' : 'cluster_setup.cli_installed', ['path' => ClusterSetup::CONFIG_PATH]) . "\n";
    } else {
        echo t('cluster_setup.cli_valid', ['count' => count($config['servers'])]) . "\n";
        foreach (ClusterSetupPreflight::summary(ClusterSetupPreflight::local($config, App::root())) as $check) {
            printf("[%s] %s – %s\n", t($check['ok'] ? 'settings.state_ok' : 'settings.state_warn'), $check['label'], $check['status']);
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
