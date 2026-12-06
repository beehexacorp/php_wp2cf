<?php
// Shared helpers for the wp2cf pipeline. PHP 8.4+ (Dom\HTMLDocument), ext-curl, ext-mbstring. No Composer packages.
declare(strict_types=1);

const UA = 'Mozilla/5.0 (compatible; wp2cf-migrator/1.0)';

function logmsg(string ...$a): void { fwrite(STDERR, '[wp2cf] ' . implode(' ', $a) . "\n"); }
function fail(string $m, int $code = 1): never { fwrite(STDERR, $m . "\n"); exit($code); }

/** CLI args: --key value | --key=value | --flag ; positionals in $o['_'] */
function cli_args(?array $argv = null): array {
    $argv ??= array_slice($GLOBALS['argv'], 1);
    $o = ['_' => []];
    for ($i = 0; $i < count($argv); $i++) {
        $a = $argv[$i];
        if (str_starts_with($a, '--')) {
            $kv = explode('=', substr($a, 2), 2);
            if (count($kv) === 2) $o[$kv[0]] = $kv[1];
            elseif (isset($argv[$i + 1]) && !str_starts_with($argv[$i + 1], '--')) $o[$kv[0]] = $argv[++$i];
            else $o[$kv[0]] = true;
        } else $o['_'][] = $a;
    }
    return $o;
}

// ---------- HTTP ----------
/** One response: ['ok','status','url' (final),'body','headers'(lowercase)] */
function http_get(string $url, array $o = []): array {
    $tries = $o['tries'] ?? 4;
    $last = ['ok' => false, 'status' => 0, 'url' => $url, 'body' => '', 'headers' => [], 'error' => ''];
    for ($i = 0; $i < $tries; $i++) {
        $r = http_multi([$url], 1, $o)[0];
        if ($r['status'] === 429 || $r['status'] >= 500 || $r['status'] === 0) { $last = $r; usleep((int)(1_500_000 * (($i + 1) ** 2) / ($r['status'] === 0 ? 2 : 1))); continue; }
        return $r;
    }
    return $last;
}

/** Fetch many URLs concurrently (curl_multi). Returns responses in input order. */
function http_multi(array $urls, int $limit = 6, array $o = []): array {
    $limit = max(1, $limit); // 0 would start nothing and return no results
    $out = [];
    $mh = curl_multi_init();
    $active = [];
    $next = 0;
    $keys = array_keys($urls);
    $hdrs = []; // response headers per handle
    $start = function () use (&$next, &$active, &$hdrs, $mh, $urls, $keys, $o) {
        $k = $keys[$next++];
        $ch = curl_init($urls[$k]);
        $id = (int)$ch;
        $hdrs[$id] = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 8,
            CURLOPT_USERAGENT => UA, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_ENCODING => '', CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER => isset($o['accept']) ? ['Accept: ' . $o['accept']] : [],
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$hdrs, $id) {
                if (str_starts_with($h, 'HTTP/')) $hdrs[$id] = [];
                elseif (str_contains($h, ':')) { [$n, $v] = explode(':', $h, 2); $hdrs[$id][strtolower(trim($n))] = trim($v); }
                return strlen($h);
            },
        ]);
        curl_multi_add_handle($mh, $ch);
        $active[$id] = [$k, $ch];
    };
    while ($next < count($keys) && count($active) < $limit) $start();
    while ($active) {
        curl_multi_exec($mh, $running);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle']; $id = (int)$ch;
            [$k] = $active[$id];
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $body = curl_multi_getcontent($ch) ?? '';
            $err = $info['result'] !== CURLE_OK ? curl_error($ch) : '';
            // a 200 with an empty body (some origins do this under concurrent load) is a failed fetch, not an empty file
            if ($info['result'] !== CURLE_OK) $status = 0; // transfer error (even if headers said 200): never keep a partial body
            if ($status >= 200 && $status < 300 && $status !== 204 && $body === '' && ($hdrs[$id]['content-length'] ?? '') !== '0') { $status = 0; $err = 'empty body'; }
            $out[$k] = [
                'ok' => $status >= 200 && $status < 300, 'status' => $status,
                'url' => curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $urls[$k], 'body' => $body,
                'headers' => $hdrs[$id] ?? [], 'error' => $err,
            ];
            curl_multi_remove_handle($mh, $ch); curl_close($ch);
            unset($active[$id], $hdrs[$id]);
            if ($next < count($keys)) $start();
        }
        if ($active) curl_multi_select($mh, 1.0);
    }
    curl_multi_close($mh);
    $res = [];
    foreach ($keys as $k) $res[$k] = $out[$k];
    return $res;
}

/** Retrying concurrent fetch: failed (429/5xx/network) URLs are retried up to $tries times. */
function http_many(array $urls, int $limit = 6, int $tries = 3, array $o = []): array {
    $res = http_multi($urls, $limit, $o);
    for ($t = 1; $t < $tries; $t++) {
        $retry = array_filter($res, fn($r) => $r['status'] === 0 || $r['status'] === 429 || $r['status'] >= 500);
        if (!$retry) break;
        sleep($t * 2);
        $again = http_multi(array_intersect_key($urls, $retry), max(1, intdiv($limit, 2)), $o);
        foreach ($again as $k => $r) $res[$k] = $r;
    }
    return $res;
}

/** GET JSON; some hosts prepend garbage (BOM, PHP notices). Returns [data, headers] or throws. */
function http_json(string $url): array {
    $r = http_get($url, ['accept' => 'application/json']);
    if (!$r['ok']) throw new RuntimeException("HTTP {$r['status']} $url", $r['status']);
    $t = $r['body'];
    if (preg_match('/[\[{]/', $t, $m, PREG_OFFSET_CAPTURE) && $m[0][1] > 0) $t = substr($t, $m[0][1]);
    $d = json_decode($t, true);
    if ($d === null && json_last_error() !== JSON_ERROR_NONE) throw new RuntimeException("bad JSON $url", 0);
    return [$d, $r['headers']];
}

// ---------- files ----------
/** Decode JSONC (wrangler.jsonc): line and block comments and trailing commas outside strings. Null if invalid. */
function jsonc_decode(string $s): ?array {
    $out = ''; $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        $c = $s[$i];
        if ($c === '"') { // copy a string literal as is
            $j = $i + 1;
            while ($j < $n && $s[$j] !== '"') $j += $s[$j] === '\\' ? 2 : 1;
            $out .= substr($s, $i, $j - $i + 1); $i = $j; continue;
        }
        if ($c === '/' && ($s[$i + 1] ?? '') === '/') { while ($i < $n && $s[$i] !== "\n") $i++; $out .= "\n"; continue; }
        if ($c === '/' && ($s[$i + 1] ?? '') === '*') { $e = strpos($s, '*/', $i + 2); if ($e === false) return null; $i = $e + 1; continue; }
        if ($c === ',') { // drop a comma followed only by whitespace/comments before } or ]
            $rest = substr($s, $i + 1);
            $rest = preg_replace('#^(?:\s+|//[^\n]*|/\*.*?\*/)*#s', '', $rest);
            if ($rest !== '' && ($rest[0] === '}' || $rest[0] === ']')) continue;
        }
        $out .= $c;
    }
    $d = json_decode($out, true);
    return is_array($d) ? $d : null;
}
function read_json(string $p, mixed $fallback = null): mixed {
    if (!is_file($p)) return $fallback;
    $d = json_decode((string)file_get_contents($p), true);
    return $d ?? $fallback;
}
function write_file(string $p, string $v): void {
    $d = dirname($p);
    if (!is_dir($d) && !@mkdir($d, 0777, true) && !is_dir($d)) fail("cannot create folder $d (a file with that name exists?)");
    if (@file_put_contents($p, $v) !== strlen($v)) fail("cannot write $p");
}
function write_json(string $p, mixed $v): void { write_file($p, json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n"); }
function rrmdir(string $d): void {
    if (!is_dir($d)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f)
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    rmdir($d);
}
/** All files below $dir: relative path ('/a/b') => size */
function list_files(string $dir): array {
    $o = [];
    if (!is_dir($dir)) return $o;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f)
        if ($f->isFile()) $o['/' . str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1))] = $f->getSize();
    ksort($o);
    return $o;
}
function copy_tree(string $src, string $dst): void {
    foreach (list_files($src) as $rel => $_) {
        $d = dirname($dst . $rel);
        if (!is_dir($d) && !@mkdir($d, 0777, true) && !is_dir($d)) fail("cannot create folder $d (a file with that name exists?)");
        if (!@copy($src . $rel, $dst . $rel)) fail("cannot copy $src$rel to $dst$rel");
    }
}

/** Frontmatter: `key: <json>` lines (JSON ⊂ YAML) — trivially parseable, still human-editable. */
function frontmatter(array $obj, string $body): string {
    $lines = [];
    foreach ($obj as $k => $v) if ($v !== null) $lines[] = $k . ': ' . json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    return "---\n" . implode("\n", $lines) . "\n---\n" . $body . "\n";
}
function parse_frontmatter(string $raw): array {
    if (!preg_match('/\A---\r?\n(.*?)\r?\n---\r?\n?/s', $raw, $m)) return [[], $raw];
    $fm = [];
    foreach (preg_split('/\r?\n/', $m[1]) as $line) {
        if (!preg_match('/^([A-Za-z0-9_]+):\s*(.*)$/', $line, $mm)) continue;
        $fm[$mm[1]] = json_decode($mm[2], true);
    }
    return [$fm, substr($raw, strlen($m[0]))];
}

// ---------- URLs ----------
function site_hosts(string $origin): array {
    $h = preg_replace('/^www\./', '', parse_url($origin, PHP_URL_HOST));
    return [$h, "www.$h"];
}
/** Resolve $u against $base like new URL($u,$base). Returns parsed parts or null. */
function resolve_url(string $u, string $base): ?array {
    $u = trim(html_entity_decode($u));
    if ($u === '' || preg_match('/^(mailto|tel|javascript|data|sms):/i', $u)) return null;
    if (str_starts_with($u, '//')) $u = (parse_url($base, PHP_URL_SCHEME) ?: 'https') . ':' . $u;
    $b = parse_url($base);
    if (!isset($b['host'])) return null;
    if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $u)) {
        $origin = ($b['scheme'] ?? 'https') . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($u, '/')) $u = $origin . $u;
        elseif (str_starts_with($u, '?')) $u = $origin . ($b['path'] ?? '/') . $u;
        elseif (str_starts_with($u, '#')) $u = $origin . ($b['path'] ?? '/') . (isset($b['query']) ? '?' . $b['query'] : '') . $u;
        else { $dir = preg_replace('#[^/]*$#', '', $b['path'] ?? '/'); $u = $origin . $dir . $u; }
    }
    $p = parse_url($u);
    if (!$p || !isset($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true)) return null;
    // normalise dot segments
    $path = $p['path'] ?? '/';
    $segs = []; foreach (explode('/', $path) as $i => $s) { if ($s === '..') array_pop($segs); elseif ($s !== '.') $segs[] = $s; }
    $path = implode('/', $segs); if ($path === '' || $path[0] !== '/') $path = '/' . ltrim($path, '/');
    $p['path'] = $path; $p['host'] = strtolower($p['host']);
    return $p;
}
/** Path of a URL if it belongs to the site, else null. Keeps trailing slash, drops query/hash. */
function site_path(string $u, string $base, array $hosts): ?string {
    $p = resolve_url($u, $base);
    if (!$p || !in_array($p['host'], $hosts, true)) return null;
    return decoded_path($p['path']);
}
/** Percent-decode a URL path and remove dot segments again, so an encoded "%2E%2E%2F" cannot climb out of the
 *  site root (the path is used for file names). Null for paths with NUL bytes. */
function decoded_path(string $path): ?string {
    $d = rawurldecode($path);
    if (str_contains($d, "\0")) return null;
    $segs = [];
    foreach (explode('/', $d) as $s) { if ($s === '..') { if (count($segs) > 1) array_pop($segs); } elseif ($s !== '.') $segs[] = $s; }
    $d = implode('/', $segs);
    return ($d === '' || $d[0] !== '/') ? '/' . ltrim($d, '/') : $d;
}
const CONTENT_QUERY = '/^(query-\d+-page|paged|page|page_id|p|cat|tag|author|m|year|monthnum|day|cpage|e-page-[\w-]+|product-page)$/';
/** Static path for a same-site URL whose query string selects content, else null:
 *  /blogs/?query-9-page=2 → [from=>'/blogs/?query-9-page=2', to=>'/blogs/query-9-page/2/', base=>'/blogs/', key=>'query-9-page=2'] */
function query_path(string $u, string $base, array $hosts): ?array {
    $p = resolve_url($u, $base);
    if (!$p || !in_array($p['host'], $hosts, true) || empty($p['query'])) return null;
    parse_str_pairs($p['query'], $pairs);
    $kept = array_values(array_filter($pairs, fn($kv) => preg_match(CONTENT_QUERY, $kv[0]) && preg_match('/^[\w-]+$/', $kv[1])));
    if (!$kept) return null;
    usort($kept, fn($a, $b) => strcmp($a[0], $b[0]));
    $basePath = decoded_path($p['path']);
    if ($basePath === null) return null;
    $key = implode('&', array_map(fn($kv) => "$kv[0]=$kv[1]", $kept));
    $dir = str_ends_with($basePath, '/') ? $basePath : "$basePath/";
    $to = $dir . implode('', array_map(fn($kv) => preg_match('/^(paged|page)$/', $kv[0]) ? "page/$kv[1]/" : "$kv[0]/$kv[1]/", $kept));
    return ['from' => "$basePath?$key", 'to' => $to, 'base' => $basePath, 'key' => $key];
}
function parse_str_pairs(string $q, ?array &$out): void {
    $out = [];
    foreach (explode('&', $q) as $part) { if ($part === '') continue; $kv = explode('=', $part, 2); $out[] = [urldecode($kv[0]), urldecode($kv[1] ?? '')]; }
}
/** Rewrite absolute same-site URLs to root-relative: https://site.com/a -> /a ; https:\/\/site.com\/a -> \/a */
function relativize(string $s, array $hosts): string {
    foreach ($hosts as $h) {
        $esc = preg_quote($h, '/');
        $s = preg_replace('/https?:\\\\\/\\\\\/' . $esc . '(?:\\\\\/|(?=["\'\s?#)<,]|$))/', '\\/', $s);
        $s = preg_replace('/(?<![\w.-])(?:https?:)?\/\/' . $esc . '(?:\/|(?=["\'\s?#)<,]|$))/', '/', $s);
    }
    return $s;
}
function slugify(string $s): string {
    $s = mb_strtolower($s);
    $s = str_replace('đ', 'd', $s);
    if (class_exists('Normalizer')) $s = preg_replace('/\p{Mn}/u', '', Normalizer::normalize($s, Normalizer::FORM_D));
    $s = trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-');
    $s = substr($s, 0, 80);
    return $s === '' ? 'item' : $s;
}
function hash36(string $s): string { return base_convert(substr(hash('sha1', $s), 0, 12), 16, 36); }

function workspace(string $dir): array {
    return [
        'root' => $dir, 'survey' => "$dir/migration/survey.json", 'raw' => "$dir/migration/raw",
        'report' => "$dir/migration/report.md", 'content' => "$dir/content", 'data' => "$dir/content/_data", 'public' => "$dir/public",
    ];
}

// ---------- DOM ----------
function dom(string $html): Dom\HTMLDocument { return Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR); }
// PHP 8.4 compatibility: Dom\Element::$outerHTML and ParentNode::$children only exist from PHP 8.5
function outer_html(Dom\Element $e): string { return PHP_VERSION_ID >= 80500 ? $e->outerHTML : $e->ownerDocument->saveHtml($e); }
/** @return Dom\Element[] */
function child_elements(Dom\Element $e): array {
    if (PHP_VERSION_ID >= 80500) return iterator_to_array($e->children, false);
    $o = []; foreach ($e->childNodes as $c) if ($c instanceof Dom\Element) $o[] = $c;
    return $o;
}
function outer(Dom\Node $n): string { return $n instanceof Dom\Element ? outer_html($n) : ($n->textContent ?? ''); }
function qsa(Dom\Node $root, string $sel): array {
    try { return iterator_to_array($root->querySelectorAll($sel), false); } catch (Throwable) { return []; }
}
function qs(Dom\Node $root, string $sel): ?Dom\Element { try { return $root->querySelector($sel); } catch (Throwable) { return null; } }
function esc_html(string $s): string { return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $s); }
function text_of(string $html): string { return trim(preg_replace('/\s+/u', ' ', dom('<body>' . $html)->body->textContent ?? '')); }
