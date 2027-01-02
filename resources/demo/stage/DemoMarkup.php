<?php
declare(strict_types=1);

/**
 * Macht aus einer Seite des Panels eine Seite der Demo: gleiche Ansicht, aber kein Ziel mehr, das etwas auslöst.
 * Das Panel schreibt seine Attribute immer in doppelten Anführungszeichen; was davon abweicht, lässt den Bau scheitern.
 */
final class DemoMarkup
{
    /** @var array<string, true> Dateien unter public/assets, die die Seite braucht */
    public array $assets = [];

    /**
     * @param array<string, true> $known Schlüssel rolle|sprache|pfad aller Seiten
     * @param list<string> $scripts
     * @param array<string, string> $answers Abruf der Seite => JSON, das er bekäme
     */
    public function __construct(private readonly string $role, private readonly string $lang, private readonly string $path, private readonly array $known,
        private readonly array $scripts, private readonly string $version, private readonly array $answers, private readonly array $texts)
    {
    }

    public function clean(string $html): string
    {
        $html = (string) preg_replace('~<!--.*?-->~s', '', $html);
        // Skripte: nur die eigenen aus public/assets, nie eingebetteter Code
        $html = (string) preg_replace_callback('~<script\b([^>]*)>(.*?)</script>~s', function (array $m): string {
            return preg_match('~\ssrc="/assets/([A-Za-z0-9./_-]+\.js)(?:\?[^"]*)?"~', $m[1], $src) === 1 && in_array($src[1], $this->scripts, true)
                ? '<script src="' . $this->asset($src[1]) . '"></script>' : '';
        }, $html);
        $html = (string) preg_replace('~ nonce="[^"]*"~', '', $html);
        $html = (string) preg_replace('~\s*<input type="hidden" name="_token"[^>]*>~', '', $html);
        $html = (string) preg_replace_callback('~<([a-zA-Z][a-zA-Z0-9]*)((?:\s+[^\s=>"\'/]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'))?)*)\s*(/?)>~',
            fn (array $m): string => '<' . $m[1] . $this->attributes(strtolower($m[1]), $m[2]) . $m[3] . '>', $html);
        $html = str_replace('</head>', '<script src="' . $this->asset('demo-theme.js') . '"></script>' . "\n</head>", $html);
        $html = (string) preg_replace('~<title>(.*?)</title>~s', '<title>$1 · Demo</title>', $html, 1);
        $html = (string) preg_replace('~(<div class="sv-main">|<div class="sv-auth">)~', $this->role === 'guest' ? $this->banner() . '$1' : '$1' . $this->banner(), $html, 1);
        $answers = '';
        foreach ($this->answers as $url => $json) {
            $answers .= '<script type="application/json" data-demo-answer="' . self::e($url) . '">' . str_replace(['<', '>', '&'], ['\u003c', '\u003e', '\u0026'], $json) . "</script>\n";
        }
        // Vor allen übrigen Skripten: demo.js ersetzt fetch()
        $position = strpos($html, '<script src="' . $this->asset('vendor/bootstrap.bundle.min.js'));
        if ($position === false || !str_contains($html, 'id="demo-banner"')) {
            throw new RuntimeException('Page without layout: ' . $this->path);
        }
        $html = substr($html, 0, $position) . $answers . '<script src="' . $this->asset('demo.js') . "\"></script>\n" . substr($html, $position);
        $this->audit($html);

        return $html;
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function asset(string $path): string
    {
        $this->assets[$path] = true;

        return '/assets/' . $path . '?v=' . $this->version;
    }

    /** @var array<string, string> Die meisten Tags gleichen sich von Seite zu Seite: Leiste, Symbole, Knöpfe */
    private static array $seen = [];

    private function attributes(string $tag, string $raw): string
    {
        // Nur was nicht von der Adresse der Seite abhängt und keine Datei nach sich zieht
        if ($raw === '' || strlen($raw) > 400 || $tag === 'img' || $tag === 'link' || str_contains($raw, 'href="?') || str_contains($raw, '/language/')) {
            return $this->rebuild($tag, $raw);
        }

        return self::$seen[$this->role . $this->lang . $tag . $raw] ??= $this->rebuild($tag, $raw);
    }

    /** @param string $raw alles zwischen Name und Ende des Tags */
    private function rebuild(string $tag, string $raw): string
    {
        preg_match_all('~\s+([^\s=>"\'/]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'))?~', $raw, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $a = [];
        foreach ($found as $m) {
            $a[strtolower($m[1])] = $m[2] ?? $m[3];
        }
        $name = $tag === 'svg' || $tag === 'path' ? null : $a;
        if ($name === null) {
            return $raw;
        }
        unset($a['formaction'], $a['formtarget'], $a['srcdoc'], $a['srcset'], $a['ping'], $a['download'], $a['background']);
        foreach (array_keys($a) as $key) {
            // Neu laden nach Zeit: Hier ändert sich nichts
            if (str_starts_with($key, 'on') || str_starts_with($key, 'data-sv-poll') || str_contains($key, 'csrf')) {
                unset($a[$key]);
            }
        }
        if ($tag === 'form') {
            $action = (string) ($a['action'] ?? '');
            $go = match (true) {
                $action === '/login' => '/', $action === '/logout' => '/login', $action === '/password/forgot' => '/login',
                $action === '/acting/2/start' => '/?view=customer', default => null,
            };
            unset($a['action'], $a['target'], $a['enctype']);
            $a['method'] = 'post';
            $a['autocomplete'] = 'off';
            if ($go !== null) {
                $a['data-demo-go'] = $go . (str_contains($go, '?') ? '&amp;' : '?') . 'lang=' . $this->lang;
            }
        }
        if ($tag === 'input') {
            // Ein Kennwort hat in einer Demo nichts verloren: Die Felder sehen echt aus, nehmen aber nichts an
            if (($a['type'] ?? '') === 'password') {
                $a['readonly'] = null;
                $a['autocomplete'] = 'off';
                $a['value'] = $this->role === 'guest' ? 'demo' : '';
            } elseif (($a['type'] ?? '') === 'file') {
                $a['disabled'] = null;
            } elseif ($this->role === 'guest' && ($a['type'] ?? '') === 'email') {
                $a['value'] = 'mira@example.test';
            }
        }
        if ($tag === 'a' && array_key_exists('href', $a)) {
            $a = $this->link($a);
        }
        if ($tag === 'img') {
            $src = html_entity_decode((string) ($a['src'] ?? ''), ENT_QUOTES | ENT_HTML5);
            if (preg_match('~^/websites/(\d+)/screenshot(\?size=klein)?~', $src, $m) === 1) {
                $a['src'] = $this->asset('demo/' . $m[1] . (($m[2] ?? '') !== '' ? '-klein' : '') . '.png');
            } elseif ($src === '') {
                unset($a['src']);
            } elseif (!str_starts_with($src, 'data:image/') && !str_starts_with($src, '/assets/')) {
                throw new RuntimeException('Unknown image on ' . $this->path . ': ' . $src);
            }
        }
        if ($tag === 'link' && !(($a['rel'] ?? '') === 'icon' && str_starts_with((string) ($a['href'] ?? ''), 'data:image/svg+xml,'))) {
            if (preg_match('~^/assets/([A-Za-z0-9./_-]+\.css)~', (string) ($a['href'] ?? ''), $m) !== 1) {
                throw new RuntimeException('Unknown style sheet on ' . $this->path);
            }
            $a['href'] = $this->asset($m[1]);
        }
        $out = '';
        foreach ($a as $key => $value) {
            $out .= ' ' . $key . ($value === null ? '' : '="' . str_replace('"', '&quot;', $value) . '"');
        }

        return $out;
    }

    /** @param array<string, string|null> $a @return array<string, string|null> */
    private function link(array $a): array
    {
        $href = html_entity_decode((string) $a['href'], ENT_QUOTES | ENT_HTML5);
        if ($href === '' || str_starts_with($href, '#')) {
            return $a;
        }
        if (preg_match('~^/language/(de|en|es|fr)$~D', $href, $m) === 1) {
            $a['href'] = self::e($this->url($this->path, $m[1]));
            return $a;
        }
        // Echte Ziele im Netz bleiben, erfundene Webseiten gibt es nicht
        if (preg_match('~^https://(?![^/]*\.(?:example|test|invalid)(?:[:/]|$))[a-z0-9.-]+(?:/|$)~', $href) === 1) {
            return ['rel' => 'noopener noreferrer', 'target' => '_blank'] + $a;
        }
        $route = DemoBuild::route($href, $this->path);
        $fragment = parse_url($href, PHP_URL_FRAGMENT);
        foreach ([$this->role, 'guest'] as $role) {
            if ($route !== null && isset($this->known[$role . '|' . $this->lang . '|' . $route])) {
                $a['href'] = self::e($this->url($route, $this->lang) . (is_string($fragment) ? '#' . $fragment : ''));
                unset($a['target']);
                return $a;
            }
        }
        $a['href'] = '#demo-banner';
        $a['data-demo-off'] = null;
        unset($a['target']);

        return $a;
    }

    private function url(string $route, string $lang): string
    {
        return $route . (str_contains($route, '?') ? '&' : '?') . ($this->role === 'customer' ? 'view=customer&' : '') . 'lang=' . $lang;
    }

    private function banner(): string
    {
        $t = fn (string $key): string => self::e($this->texts[$this->lang][$key]);
        $switch = '';
        foreach (['admin' => ['demo.as_admin', ''], 'customer' => ['demo.as_customer', 'view=customer&amp;']] as $role => [$label, $query]) {
            $active = $role === $this->role;
            $switch .= '<a class="btn btn-sm ' . ($active ? 'btn-primary' : 'sv-chip') . '"' . ($active ? ' aria-current="true"' : '') . ' href="/?' . $query . 'lang=' . $this->lang . '">' . $t($label) . '</a>';
        }

        return '<div class="alert alert-warning rounded-0 border-0 border-bottom mb-0 py-2 px-3 d-flex flex-wrap align-items-center gap-2 small" id="demo-banner" role="note">'
            . '<span class="flex-grow-1"><strong>' . $t('demo.mode') . '</strong> · ' . $t('demo.readonly') . '</span>'
            . ($this->role === 'guest' ? '' : '<span class="text-secondary">' . $t('demo.view_as') . '</span><span class="btn-group btn-group-sm">' . $switch . '</span>')
            . '</div><div class="alert alert-info shadow position-fixed bottom-0 end-0 m-3 d-none" style="z-index: 1090; max-width: 26rem" id="demo-message" role="status"'
            . ' data-simulated="' . $t('demo.simulated') . '" data-off="' . $t('demo.not_available') . '" data-shell="' . $t('demo.shell') . '"></div>';
    }

    /** Letzte Kontrolle, unabhängig von den Ersetzungen darüber. */
    private function audit(string $html): void
    {
        $forbidden = [
            'inline script' => '~<script(?![^>]*\ssrc="/assets/)(?![^>]*type="application/json")~i', 'event handler' => '~<[a-z][^>]*\son[a-z]+\s*=~i',
            'frame or object' => '~<(?:iframe|object|embed|base|applet|meta http-equiv)\b~i', 'form target' => '~<(?:form|button|input)\b[^>]*\s(?:action|formaction)\s*=~i',
            'token' => '~name="_token"|\snonce=~i', 'javascript link' => '~(?:href|src)="\s*(?:javascript|vbscript|data:text)~i', 'build path' => '~sernuvio-stage|/app/storage|/private/|/Users/|/home/~',
            'remote load' => '~<(?:img|script|link|source|video|audio)\b[^>]*\s(?:src|href)="(?:https?:)?//~i',
            'secret' => '~BEGIN (?:[A-Z]+ )?PRIVATE KEY-----\s*[A-Za-z0-9+/]{16}|\$2y\$|public-demo-key~',
        ];
        foreach ($forbidden as $what => $pattern) {
            if (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE) === 1) {
                throw new RuntimeException($what . ' on ' . $this->path . ': ' . substr($html, max(0, $m[0][1] - 60), 200));
            }
        }
    }
}
