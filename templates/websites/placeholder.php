<?php
declare(strict_types=1);

use Sernuvio\Core\Translator;
?>
<!doctype html>
<html lang="<?= e(Translator::locale()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($domain) ?></title>
    <style>
        * { box-sizing: border-box; }
        :root { color-scheme: dark; }
        body {
            margin: 0;
            min-height: 100svh;
            display: grid;
            place-items: center;
            padding: clamp(1rem, 6vw, 5rem);
            color: #f1f5ff;
            background: radial-gradient(ellipse at 95% 0%, #213d62, transparent 55%),
                radial-gradient(ellipse at 0% 110%, #133d3b, transparent 55%), #0b1424;
            font-family: system-ui, sans-serif;
        }
        main {
            width: min(100%, 53rem);
            padding: clamp(2rem, 7vw, 5rem);
            border: 1px solid #58708e;
            border-radius: 1.75rem;
            background: #101e34;
            box-shadow: 0 2rem 6rem #050a14a0;
        }
        .status { display: flex; align-items: center; gap: .65rem; color: #b1f4d5; font-weight: 600; }
        .status::before { content: ""; width: .6rem; height: .6rem; border-radius: 50%; background: #8cf0bd; }
        h1 { margin: 1.25rem 0 1rem; font-size: clamp(1.9rem, 6.5vw, 4.5rem); line-height: 1.08; overflow-wrap: anywhere; }
        p { color: #c3cfe2; font-size: clamp(1rem, 2.5vw, 1.2rem); line-height: 1.6; }
        footer { margin-top: 2.7rem; padding-top: 1.1rem; border-top: 1px solid #3b526d; color: #aebed6; font-size: .875rem; }
    </style>
</head>
<body>
    <main>
        <div class="status"><?= e(t('placeholder.ready')) ?></div>
        <h1><?= e($domain) ?></h1>
        <p><?= e(t('placeholder.information')) ?></p>
        <footer>Sernuvio</footer>
    </main>
</body>
</html>
