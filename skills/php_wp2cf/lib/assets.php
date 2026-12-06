<?php
// Downloads same-site static assets into public/ at the SAME path, so every old URL keeps working.
// CSS is parsed for url()/@import and fetched recursively; absolute site URLs inside CSS are relativized.
declare(strict_types=1);

const ASSET_EXT = '/\.(jpe?g|png|gif|webp|avif|svg|ico|bmp|tiff?|css|js|mjs|json|map|woff2?|ttf|otf|eot|mp4|webm|ogg|mp3|wav|m4a|pdf|docx?|xlsx?|pptx?|zip|rar|7z|csv|txt|xml|gz)$/i';
const MAX_FILE = 25 * 1024 * 1024; // Workers static assets per-file limit

final class Assets {
    public array $seen = [];   // path => 'ok' | 'pending' | 'missing:404' | 'too-large' | 'error'
    public array $queue = [];  // path => true
    public function __construct(public string $origin, public array $hosts, public string $publicDir, public int $concurrency = 8, public string $basePath = '/') {}

    public function isAsset(?string $p): bool {
        return $p !== null && $p !== '' && preg_match(ASSET_EXT, $p)
            && !str_starts_with($p, '/wp-admin') && !str_starts_with($p, '/wp-json')
            && (str_starts_with($p, $this->basePath) || preg_match('#^/(wp-content|wp-includes)/#', $p)); // subdirectory installs: stay inside the site
    }

    /** Scan an HTML/CSS/JSON string for same-site asset URLs and queue them. */
    public function collect(?string $str, ?string $base = null): void {
        if (!$str) return;
        $base ??= $this->origin;
        $s = str_replace('\/', '/', $str);
        preg_match_all('#(?:https?:)?//[^\s"\'()<>,]+|(?<=["\'(\s,=])/(?!/)[^\s"\'()<>,]+#', $s, $m);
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
        while ($this->queue) {
            $batch = array_keys($this->queue);
            $this->queue = [];
            $todo = [];
            foreach ($batch as $p) {
                if (isset($this->seen[$p])) continue;
                $dest = $this->publicDir . $p;
                if (is_file($dest) && filesize($dest) > 0 && !str_ends_with($p, '.css')) { $this->seen[$p] = 'ok'; continue; }
                $this->seen[$p] = 'pending';
                $todo[$p] = rtrim($this->origin, '/') . implode('/', array_map('rawurlencode', explode('/', $p)));
            }
            foreach (array_chunk($todo, 40, true) as $chunk) {
                $res = http_many($chunk, $this->concurrency, 3);
                foreach ($res as $p => $r) $this->store($p, $chunk[$p], $r);
            }
        }
    }

    private function store(string $p, string $url, array $r): void {
        if (!$r['ok']) { $this->seen[$p] = $r['status'] ? "missing:{$r['status']}" : 'error'; if (!$r['status']) logmsg('asset error', $p, $r['error']); return; }
        if (strlen($r['body']) > MAX_FILE) { $this->seen[$p] = 'too-large'; logmsg('too large (>25MB), left on origin:', $p); return; }
        $dest = $this->publicDir . $p;
        $body = $r['body'];
        if (str_ends_with($p, '.css')) { $this->collectCss($body, $url); $body = relativize($body, $this->hosts); }
        $dir = dirname($dest);
        if ((!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) || @file_put_contents($dest, $body) !== strlen($body)) {
            $this->seen[$p] = 'error'; logmsg('asset not written', $p, '(a file and a folder share this path, or the disk is full)'); return;
        }
        $this->seen[$p] = 'ok';
    }

    public function collectCss(string $css, string $base): void {
        preg_match_all('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)|@import\s+([\'"])([^\'"]+)\3/', $css, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $u = trim(($x[2] ?? '') ?: ($x[4] ?? ''));
            if ($u === '' || str_starts_with($u, 'data:')) continue;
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
