<?php
declare(strict_types=1);

/**
 * Prüft die Übersetzungen:
 *  - haben alle Sprachdateien die gleichen Schlüssel?
 *  - existiert jeder im Code verwendete Schlüssel?
 *  - gibt es Schlüssel, die nirgends verwendet werden?
 *
 * Aufruf: php bin/check-translations.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\Translator;

$root = dirname(__DIR__);
$errors = 0;

/** @var array<string, array<string, string>> $sets */
$sets = [];
foreach (array_keys(Translator::SUPPORTED) as $locale) {
    $file = $root . '/lang/' . $locale . '.php';
    if (!is_file($file)) {
        fwrite(STDERR, "Sprachdatei fehlt: lang/$locale.php\n");
        $errors++;
        continue;
    }
    $sets[$locale] = require $file;
}

$reference = array_key_first($sets);
$referenceKeys = array_keys($sets[$reference] ?? []);

foreach ($sets as $locale => $messages) {
    if ($locale === $reference) {
        continue;
    }
    foreach (array_diff($referenceKeys, array_keys($messages)) as $key) {
        fwrite(STDERR, "In lang/$locale.php fehlt: $key\n");
        $errors++;
    }
    foreach (array_diff(array_keys($messages), $referenceKeys) as $key) {
        fwrite(STDERR, "In lang/$locale.php überzählig: $key\n");
        $errors++;
    }
}

/**
 * Sammelt PHP-Dateien rekursiv. Bewusst mit scandir statt RecursiveDirectoryIterator,
 * weil der Iterator auf manchen Dateisystemen (z. B. Netzlaufwerken) nichts liefert.
 *
 * @return list<string> Pfade relativ zum Projektverzeichnis
 */
$collect = static function (string $base, string $prefix = '') use (&$collect): array {
    $found = [];
    foreach (scandir($base) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = $base . '/' . $entry;
        $relative = $prefix === '' ? $entry : $prefix . '/' . $entry;

        if (is_dir($path)) {
            if (in_array($relative, ['lang', 'vendor', 'storage', '.git'], true)) {
                continue;
            }
            $found = array_merge($found, $collect($path, $relative));
            continue;
        }

        if (str_ends_with($entry, '.php')) {
            $found[] = $relative;
        }
    }

    return $found;
};

// Im Code verwendete Schlüssel sammeln.
// $called:    direkt als t('...') aufgerufen. Diese müssen übersetzt sein.
// $mentioned: irgendwo als Zeichenkette vorhanden, etwa in t($x ? 'a.b' : 'c.d')
//             oder in einer Zuordnungstabelle. Reicht, um einen Schlüssel als genutzt zu zählen.
$called = [];
$mentioned = [];

foreach ($collect($root) as $path) {
    $code = (string) file_get_contents($root . '/' . $path);

    preg_match_all("/(?<!->)\bt\(\s*'([a-z0-9_.]+)'/", $code, $direct);
    foreach ($direct[1] as $key) {
        // Zusammengesetzte Aufrufe wie t('role.' . $role) liefern nur den Anfang
        if (str_ends_with($key, '.') || str_ends_with($key, '_')) {
            continue;
        }
        $called[$key] = $path;
    }

    preg_match_all("/'([a-z][a-z0-9_]*\.[a-z0-9_.]+)'/", $code, $literals);
    foreach ($literals[1] as $key) {
        $mentioned[$key] = $path;
    }
}

foreach ($called as $key => $path) {
    if (!array_key_exists($key, $sets[$reference] ?? [])) {
        fwrite(STDERR, "Verwendet, aber nicht übersetzt: $key ($path)\n");
        $errors++;
    }
}

// Zusammengesetzte Schlüssel wie t('role.' . $role) lassen sich nicht automatisch finden.
$dynamicPrefixes = ['notices.', 'autossl.', 'mail_fetch.error_', 'mail_list.post_', 'mail_list.reply_', 'dns2.state_', 'dnssec.', 'dnsdiag.', 'app.job_', 'role.', 'error.', 'website.status_', 'cert.action_', 'cert.state_',
    'git.action_', 'git.auth_', 'git.state_', 'flash.git_job_', 'settings.state_', 'logs.file_',
    'cron.status_', 'cron.type_', 'cron.source_', 'cron.preset_', 'options.', 'protect.time.', 'protect.error.', 'vpn.error.'];
$unused = [];
foreach ($referenceKeys as $key) {
    if (isset($mentioned[$key])) {
        continue;
    }
    foreach ($dynamicPrefixes as $prefix) {
        if (str_starts_with($key, $prefix)) {
            continue 2;
        }
    }
    $unused[] = $key;
}

foreach ($unused as $key) {
    echo "Hinweis: nicht verwendet: $key\n";
}

if ($errors > 0) {
    fwrite(STDERR, "\n$errors Problem(e) gefunden.\n");
    exit(1);
}

printf("%d Schlüssel, %d Sprachen, keine Fehler.\n", count($referenceKeys), count($sets));
