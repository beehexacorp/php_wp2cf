<?php
// Downloads same-site static assets into public/ at the SAME path, so every old URL keeps working.
// CSS is parsed for url()/@import and fetched recursively; absolute site URLs inside CSS are relativized.
declare(strict_types=1);

const ASSET_EXT = '/\.(jpe?g|png|gif|webp|avif|svg|ico|bmp|tiff?|css|js|mjs|json|map|woff2?|ttf|otf|eot|mp4|m4v|mov|webm|ogg|ogv|mp3|wav|m4a|flac|pdf|docx?|xlsx?|pptx?|zip|rar|7z|csv|txt|xml|gz|webmanifest|lottie|vtt|glb|gltf)$/i';
const MAX_FILE = 25 * 1024 * 1024; // Workers static assets per-file limit

final class Assets {
    public array $seen = [];   // path => 'ok' | 'pending' | 'missing:404' | 'missing:redirect-loop' | 'too-large' | 'error'
    public array $queue = [];  // path => true
    public array $sources = []; // static path => URL to download it from, when they differ (concatenated files)
    public array $guessed = []; // speculative paths (image names found in theme JS, wp2cf PR #84): a 404 there is not a problem
    public array $jsImages = []; // theme/plugin root => image file names seen as "/name.ext" literals in its JS
    public function __construct(public string $origin, public array $hosts, public string $publicDir, public int $concurrency = 8, public string $basePath = '/') {}

    public function isAsset(?string $p): bool {
        return $p !== null && $p !== '' && preg_match(ASSET_EXT, $p)
            && !str_starts_with($p, '/__wp2cf/') && !str_starts_with($p, '/wp-admin') && !str_starts_with($p, '/wp-json')
            && (str_starts_with($p, $this->basePath) || preg_match('#^/(wp-content|wp-includes)/#', $p)); // subdirectory installs: stay inside the site
    }

    /** Jetpack / Page Optimize concatenation (#5): <link href="/_static/??/a.css,/b.css?m=1"> or "/_static/??-eJz…".
     *  The files to join are in the query string, which a static host drops, so the page loses all that CSS/JS.
     *  Each such URL is downloaded once under a static name (/_static/wp2cf-<hash36>.css|js) and the tag points there.
     *  Works on the raw HTML string, so tags inside <noscript> are rewritten too. */
    public function rewriteConcat(string $html, ?string $pageUrl = null): string {
        if (!str_contains($html, '??')) return $html;
        $pageUrl ??= $this->origin;
        return preg_replace_callback('/<(link|script)\b[^>]*>/i', function ($tm) use ($pageUrl) {
            $tag = $tm[0]; $name = $tm[1];
            return preg_replace_callback('/(\s(?:href|src)=)(["\'])([^"\']*?\/_static\/\?\?[^"\']*)\2/i', function ($m) use ($tag, $name, $pageUrl) {
                [$all, $attr, $q, $val] = $m;
                $u = resolve_url(str_replace('&amp;', '&', $val), $pageUrl);
                if (!$u || !in_array($u['host'], $this->hosts, true)) return $all;
                $js = strtolower($name) === 'script' || preg_match('/\bas=["\']?script\b|\brel=["\']?modulepreload\b/i', $tag);
                $dir = decoded_path($u['path']);
                if ($dir === null) return $all;
                $query = $u['query'] ?? '';
                $p = $dir . 'wp2cf-' . hash36($u['path'] . ($query !== '' ? '?' . $query : '')) . '.' . ($js ? 'js' : 'css');
                $this->sources[$p] = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '') . $u['path'] . ($query !== '' ? '?' . $query : '');
                if (!isset($this->seen[$p])) $this->queue[$p] = true;
                return $attr . $q . $p . $q;
            }, $tag);
        }, $html);
    }

    /** Scan an HTML/CSS/JSON string for same-site asset URLs and queue them. */
    public function collect(?string $str, ?string $base = null): void {
        if (!$str) return;
        $base ??= $this->origin;
        // Drop HTML comments first: a commented-out <script src>/<link> must not be queued as a (missing) asset.
        // JSON inside an HTML attribute (Elementor data-settings, galleries, sliders) has its quotes as &quot; / &#34; / &#039;:
        // decode them, otherwise the URL runs on to "….jpeg&quot;}" and is rejected as a non-asset.
        $s = preg_replace('/<!--.*?-->/s', '', $str) ?? $str;
        $s = preg_replace('/&(?:quot|apos|#0*34|#0*39|#x0*22|#x0*27);/i', '"', $s) ?? $s;
        $s = str_replace('\/', '/', $s);
        preg_match_all('#(?:https?:)?//[^ \t\n\r\f\v"\'()<>,]+|(?<=["\'( \t\n\r\f\v,=])/(?!/)[^ \t\n\r\f\v"\'()<>,]+#', $s, $m);
        foreach ($m[0] as $u) {
            $u = rtrim(str_replace('&amp;', '&', $u), '.;');
            $p = site_path($u, $base, $this->hosts);
            if ($this->isAsset($p) && !isset($this->seen[$p])) $this->queue[$p] = true;
        }
        // relative references (images/logo.png, ../uploads/x.jpg) in HTML attributes, resolved against $base,
        // which should be the URL of the page the HTML comes from
        preg_match_all('#\b(?:src|href|data-src|data-lazy-src|poster)=["\']([^"\'\s]+)["\']|\bsrcset=["\']([^"\']+)["\']#i', $s, $mm, PREG_SET_ORDER);
        foreach ($mm as $m) {
            $cands = !empty($m[2]) ? array_map(fn($x) => preg_split('/\s+/', trim($x))[0], explode(',', $m[2])) : [$m[1]];
            foreach ($cands as $u) {
                $u = str_replace('&amp;', '&', $u);
                if ($u === '' || $u[0] === '/' || $u[0] === '#' || $u[0] === '?' || $u[0] === '{' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $u)) continue;
                $p = site_path($u, $base, $this->hosts);
                if ($this->isAsset($p) && !isset($this->seen[$p])) $this->queue[$p] = true;
            }
        }
    }

    public function flush(): void {
        for (;;) {
            while ($this->queue) {
                $batch = array_keys($this->queue);
                $this->queue = [];
                $todo = [];
                foreach ($batch as $p) {
                    if (isset($this->seen[$p])) continue;
                    $dest = $this->publicDir . $p;
                    if (is_file($dest) && filesize($dest) > 0 && !str_ends_with($p, '.css')) {
                        if (str_ends_with($p, '.js')) { $t = (string)file_get_contents($dest); $this->collectChunks($t, $p); $this->collectJsImages($t, $p); } // reruns (--no-crawl) must find the chunks too
                        $this->seen[$p] = 'ok'; continue;
                    }
                    $this->seen[$p] = 'pending';
                    $todo[$p] = $this->sources[$p] ?? rtrim($this->origin, '/') . implode('/', array_map('rawurlencode', explode('/', $p)));
                }
                foreach (array_chunk($todo, 40, true) as $chunk) {
                    $res = http_many($chunk, $this->concurrency, 3);
                    foreach ($res as $p => $r) $this->store($p, $chunk[$p], $r);
                }
            }
            $this->guessJsImages(); // after the queue drained, so the theme's known image folders are known
            if (!$this->queue) break;
        }
    }

    /** Theme JS often builds image URLs by concatenation (`AV2.img + "/warehouse.jpg"`, with the folder set from PHP): no HTML
     *  or CSS mentions them, so they were never downloaded (wp2cf PR #84, not yet merged). For every "/name.ext" literal found in a
     *  theme/plugin script, try the folders that already hold images downloaded from the same theme/plugin (plus the usual
     *  assets/img names). Unresolved guesses are dropped silently: a literal is only a hint. */
    private function guessJsImages(): void {
        foreach ($this->jsImages as $root => $names) {
            unset($this->jsImages[$root]);
            $dirs = [];
            foreach ($this->seen as $q => $v) if ($v === 'ok' && str_starts_with($q, $root . '/') && preg_match('/\.(jpe?g|png|gif|webp|avif|svg)$/i', $q)) $dirs[dirname($q)] = true;
            foreach (['assets/img', 'assets/images', 'img', 'images'] as $d) $dirs["$root/$d"] = true;
            foreach (array_keys($dirs) as $d) foreach (array_keys($names) as $n) {
                $q = "$d/$n";
                if (isset($this->seen[$q]) || isset($this->queue[$q]) || !$this->isAsset($q)) continue;
                $this->guessed[$q] = true; $this->queue[$q] = true;
            }
        }
    }
    private function collectJsImages(string $js, string $p): void {
        if (!preg_match('#^(/(?:[^/]+/)*?wp-content/(?:themes|plugins)/[^/]+)/#', $p, $m0) || strlen($js) > 2000000) return;
        preg_match_all('#["\']/([\w-][\w.-]*\.(?:jpe?g|png|gif|webp|avif|svg))["\']#i', $js, $mm);
        $names = array_flip($mm[1]);
        if (!$names || count($names) > 60) return; // a long list is a data table, not a few concatenated paths
        $this->jsImages[$m0[1]] = ($this->jsImages[$m0[1]] ?? []) + $names;
    }

    /** Webpack runtimes (Elementor / Elementor Pro: webpack.runtime.min.js, webpack-pro.runtime.min.js) load their chunks at run
     *  time from a name table inside the file ("<name>.<20 hex>.bundle.min.js"). No HTML or CSS mentions them, so they were never
     *  downloaded: the handlers (background slideshow, nav menu, carousel, …) then 404 on the new site. Chunks sit in the runtime's
     *  own directory. Elementor 4 (wp2cf PR #81, not yet merged): frontend.js loads handlers with __elementorLoadChunk("<name>")
     *  from <assets>/js/chunks/<name>[.min].js (no hash). */
    public function collectChunks(string $js, string $p): void {
        $dir = dirname($p);
        if (str_contains($js, '__elementorLoadChunk')) {
            $suffix = preg_match('#js/chunks/["\']\s*\+\s*\w+\s*\+\s*["\']([^"\']*)["\']#', $js, $sm) ? $sm[1] : '.js';
            preg_match_all('/__elementorLoadChunk\(\s*["\']([\w-]+)["\']\s*\)/', $js, $em);
            foreach ($em[1] as $name) {
                $q = norm_posix("$dir/chunks/$name$suffix");
                if ($this->isAsset($q) && !isset($this->seen[$q])) $this->queue[$q] = true;
            }
        }
        if (!str_contains($js, '__webpack_require__')) return; // skips the (large) ordinary scripts
        preg_match_all('#["\']((?:[\w-]+/)*(?:[\w-]+\.)?[0-9a-f]{16,32}\.(?:bundle\.)?(?:min\.)?js)["\']#', $js, $m);
        foreach ($m[1] as $f) {
            $q = norm_posix("$dir/$f");
            if ($this->isAsset($q) && !isset($this->seen[$q])) $this->queue[$q] = true;
        }
    }

    private function store(string $p, string $url, array $r): void {
        if (!$r['ok']) {
            if (isset($this->guessed[$p])) { unset($this->seen[$p]); return; }
            if (!empty($r['redirect_loop'])) { $this->seen[$p] = 'missing:redirect-loop'; return; } // origin answers 301 → same URL for a missing file
            $this->seen[$p] = $r['status'] ? "missing:{$r['status']}" : 'error'; if (!$r['status']) logmsg('asset error', $p, $r['error']); return;
        }
        if (strlen($r['body']) > MAX_FILE) { $this->seen[$p] = 'too-large'; logmsg('too large (>25MB), left on origin:', $p); return; }
        $dest = $this->publicDir . $p;
        $body = $r['body'];
        if (str_ends_with($p, '.css')) { $this->collectCss($body, $url); $body = relativize($body, $this->hosts); }
        $dir = dirname($dest);
        if ((!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) || @file_put_contents($dest, $body) !== strlen($body)) {
            $this->seen[$p] = 'error'; logmsg('asset not written', $p, '(a file and a folder share this path, or the disk is full)'); return;
        }
        if (str_ends_with($p, '.js')) { $this->collectChunks($body, $p); $this->collectJsImages($body, $p); }
        $this->seen[$p] = 'ok';
    }

    public function collectCss(string $css, string $base): void {
        foreach (css_refs($css) as $u) {
            $p = site_path($u, $base, $this->hosts);
            if ($this->isAsset($p) && !isset($this->seen[$p])) $this->queue[$p] = true;
        }
    }

    public function summary(): array {
        $s = [];
        foreach ($this->seen as $v) { $k = explode(':', $v)[0]; $s[$k] = ($s[$k] ?? 0) + 1; }
        return $s;
    }
    public function problems(): array {
        $o = [];
        foreach ($this->seen as $p => $v) if ($v !== 'ok') $o[] = ['path' => $p, 'status' => $v];
        return $o;
    }
}
