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
        if (!empty($r['redirect_loop'])) return $r; // 301 → the same URL (a missing file on some hosts): retrying cannot help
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
    $start = function (?string $k = null) use (&$next, &$active, &$hdrs, $mh, $urls, $keys, $o) {
        $k ??= $keys[$next++];
        $ch = curl_init($urls[$k]);
        $id = (int)$ch;
        $hdrs[$id] = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 8,
            CURLOPT_USERAGENT => UA, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_ENCODING => '', CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            ...(!empty($GLOBALS['WP2CF_CAINFO']) ? [CURLOPT_CAINFO => $GLOBALS['WP2CF_CAINFO']] : []),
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
            // server sends no intermediate certificate (browsers cope, curl/OpenSSL does not): repair once per host, retry at once
            static $repaired = [];
            if ($info['result'] === 60 || $info['result'] === 77) {
                $u = parse_url($urls[$k]); $hk = ($u['host'] ?? '') . ':' . ($u['port'] ?? 443);
                if (($u['scheme'] ?? '') === 'https' && !isset($repaired[$hk])) {
                    $repaired[$hk] = true;
                    try {
                        $n = tls_repair_chain($u['host'], (int)($u['port'] ?? 443));
                        if ($n) {
                            logmsg("{$u['host']} sends an incomplete certificate chain; fetched $n missing intermediate certificate(s) from the certificate's AIA URL");
                            curl_multi_remove_handle($mh, $ch); curl_close($ch); unset($active[$id], $hdrs[$id]);
                            $start($k);
                            continue;
                        }
                    } catch (Throwable $e) { logmsg("could not repair the certificate chain of {$urls[$k]}: " . $e->getMessage()); }
                }
            }
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $body = curl_multi_getcontent($ch) ?? '';
            $err = $info['result'] !== CURLE_OK ? curl_error($ch) : '';
            // a 200 with an empty body (some origins do this under concurrent load) is a failed fetch, not an empty file
            if ($info['result'] !== CURLE_OK) $status = 0; // transfer error (even if headers said 200): never keep a partial body
            if ($status >= 200 && $status < 300 && $status !== 204 && $body === '' && ($hdrs[$id]['content-length'] ?? '') !== '0') { $status = 0; $err = 'empty body'; }
            $out[$k] = [
                'ok' => $status >= 200 && $status < 300, 'status' => $status,
                'url' => curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $urls[$k], 'body' => $body,
                'headers' => $hdrs[$id] ?? [], 'error' => $err, 'redirect_loop' => $info['result'] === CURLE_TOO_MANY_REDIRECTS,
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
        $retry = array_filter($res, fn($r) => empty($r['redirect_loop']) && ($r['status'] === 0 || $r['status'] === 429 || $r['status'] >= 500));
        if (!$retry) break;
        sleep($t * 2);
        $again = http_multi(array_intersect_key($urls, $retry), max(1, intdiv($limit, 2)), $o);
        foreach ($again as $k => $r) $res[$k] = $r;
    }
    return $res;
}

/** GET JSON; some hosts prepend garbage (BOM, PHP notices). Returns [data, headers] or throws. */
function http_json(string $url, ?int $tries = null): array {
    $r = http_get($url, ['accept' => 'application/json'] + ($tries ? ['tries' => $tries] : []));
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


// ---------- wp2cf 2026-12 sync: helpers shared by survey / export / assets / scaffold / verify / compare ----------

/** Base path of a site or subdirectory URL: https://example.com/blog -> /blog/, /blog/index.php -> /blog/ (wp2cf basePathOf). */
function base_path_of(string $input): string {
    $u = parse_url(str_starts_with($input, 'http') ? $input : "https://$input");
    $path = $u['path'] ?? '/';
    $clean = preg_replace('#/[^/]*\.[^/]+$#', '/', $path);
    return str_ends_with($clean, '/') ? $clean : "$clean/";
}

/** File references in CSS: url(...) and @import. Skips data: URIs (including any url(#id) nested inside inline SVG)
 *  and fragment-only refs (#id / %23id), which are never files. */
function css_refs(string $css): array {
    $out = [];
    $stripped = preg_replace('/url\(\s*([\'"]?)data:.*?\1\s*\)/is', 'url()', $css) ?? $css;
    preg_match_all('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)|@import\s+([\'"])([^\'"]+)\3/i', $stripped, $m, PREG_SET_ORDER);
    foreach ($m as $x) {
        $u = trim(($x[2] ?? '') !== '' ? $x[2] : ($x[4] ?? ''));
        if ($u === '' || preg_match('/^data:/i', $u) || $u[0] === '#' || preg_match('/^%23/i', $u)) continue;
        $out[] = $u;
    }
    return $out;
}

/** Page kind from <body class>: whole class tokens only ('group-blog' is not 'blog', 'page-template-x' is not 'page'). */
function kind_of(string $cls): string {
    $c = array_flip(array_values(array_filter(preg_split('/\s+/', $cls))));
    $has = function (string ...$n) use ($c): bool { foreach ($n as $x) if (isset($c[$x])) return true; return false; };
    return isset($c['single-post']) ? 'post'
        : (isset($c['page']) && !$has('archive', 'blog') ? 'page'
        : (isset($c['category']) ? 'category' : (isset($c['tag']) ? 'tag' : (isset($c['author']) ? 'author'
        : (isset($c['date']) ? 'date' : ($has('home', 'blog') ? 'home' : (isset($c['archive']) ? 'archive' : (isset($c['single']) ? 'single' : 'other'))))))));
}

/** Scripts that must not reach the static site (forms, captcha, stats, WP REST nonces, WP Rocket beacon). */
const DROP_SCRIPT = '/wpr-beacon|rocket_beacon_data|wp-emoji|emoji-release|comment-reply|contact-form-7|wpcf7|recaptcha|grecaptcha|hcaptcha|turnstile|admin-bar|stats\.wp\.com|akismet|wpforms|gravityforms|gform|ninja-forms|fluentform|wp-api-fetch|wp\.apiFetch\.nonce|wpApiSettings|speculationrules|jetpack-stats|_stq\b/i';
/** Decide by src (external) or by id + opening code (inline), never by a word buried in a config object.
 *  WordPress localize/inline data (id ends -js-extra/-js-before/-js-after): id + the variable name it starts with only,
 *  so a 300-character window cannot catch a key like Bricks' "recaptchaIds" inside bricksData. */
function should_drop_script(?string $src, string $id = '', string $code = ''): bool {
    if ($src !== null && $src !== '') return (bool)preg_match(DROP_SCRIPT, $src);
    if (preg_match('/-js-(extra|before|after)$/', $id)) {
        preg_match('/^\s*(?:var\s+|let\s+|const\s+|window\.)?[\w.$]+/', $code, $m);
        return (bool)preg_match(DROP_SCRIPT, $id . ' ' . ($m[0] ?? ''));
    }
    return (bool)preg_match(DROP_SCRIPT, $id . ' ' . mb_substr($code, 0, 300));
}

/** REST records keyed by site path. A record whose link has a query string (`/?post_type=wpcf7_contact_form&p=7`) would
 *  collapse to '/' and overwrite the home page, so it has no path. */
function rest_record_path(string $link, string $base, array $hosts): ?string {
    $p = resolve_url($link, $base);
    if (!$p || !empty($p['query'])) return null;
    return site_path($link, $base, $hosts);
}
/** Post types that are WordPress/plugin internals, never public pages. */
const PRIVATE_TYPES = ['wpcf7_contact_form', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_font_family', 'wp_font_face',
    'wp_global_styles', 'nav_menu_item', 'acf-field-group', 'acf-field', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page', 'shop_order', 'shop_coupon',
    'shop_order_refund', 'revision', 'customize_changeset', 'oembed_cache', 'user_request', 'scheduled-action', 'elementor_library'];
function is_private_type(string $slug): bool { return in_array($slug, PRIVATE_TYPES, true); }
/** The SEO plugin's own REST namespace; add-ons like aioseoTableOfContents/v1 must not win. */
function pick_seo_plugin(?array $namespaces): ?string {
    foreach (['yoast/v1', 'rankmath/v1', 'aioseo/v1', 'seopress/v1'] as $n) if (in_array($n, $namespaces ?? [], true)) return $n;
    return null;
}
/** Compare screenshot file name; the hash keeps long paths sharing an 80-char prefix apart. */
function compare_file_name(string $p, string $viewport): string {
    $trimmed = trim($p, '/');
    return ($trimmed !== '' ? slugify($p) . '-' . hash36($p) : 'home') . "-$viewport.png";
}
/** Redirects for every sitemap file the old site had (Yoast sub-sitemaps, numbered ones, wp-sitemap-*) → the new /sitemap.xml. */
function sitemap_redirects(?array $sources, string $origin, array $hosts): array {
    $out = []; $seen = [];
    foreach ($sources ?? [] as $u) {
        $p = site_path($u, $origin, $hosts);
        if ($p !== null && preg_match('/\.xml$/i', $p) && $p !== '/sitemap.xml' && !isset($seen[$p])) { $seen[$p] = true; $out[] = [$p, '/sitemap.xml']; }
    }
    return $out;
}
/** WordPress serves a feed under every term archive (/category/x/feed/); the static site has none: send readers to the term page. */
function term_feed_redirects(array $terms, string $origin, array $hosts): array {
    $out = [];
    foreach ($terms as $t) {
        $p = !empty($t['link']) ? site_path($t['link'], $origin, $hosts) : null;
        if ($p === null || $p === '/' || !str_ends_with($p, '/')) continue;
        $out[] = ["{$p}feed", $p]; $out[] = ["{$p}feed/", $p];
    }
    return $out;
}
/** Sample runs: links to pages that were not migrated go to the live site. A link whose query selects content
 *  (/?p=12, ?cat=3) cannot be served by a static host (it ignores the query), so it is never "migrated". */
function sample_links_to_origin(string $html, string $origin, array $hosts, callable $keep): string {
    return preg_replace_callback('/(href=["\'])(\/(?!\/)[^"\'#]*)/', function ($m) use ($origin, $hosts, $keep) {
        [$pre, $p] = [$m[1], $m[2]];
        if (str_contains($p, '?') && query_path(str_replace('&amp;', '&', $p), $origin, $hosts)) return $pre . $origin . $p;
        $d = rawurldecode(explode('?', $p)[0]);
        return $keep($d) ? $m[0] : $pre . $origin . $p;
    }, $html);
}
/** --no-crawl reruns the REST/media step too, so it must keep the sample mode of the crawl it reuses (#20). */
function is_sample_run(array $a, ?array $crawl): bool { return !empty($a['sample']) || (!empty($a['no-crawl']) && !empty($crawl['sample'])); }
/** <head> metas kept verbatim: site-verification of any webmaster tool, author, Windows tile (#30). */
const HEAD_KEEP_META = 'meta[name$="-verification"], meta[name="msvalidate.01"], meta[name="p:domain_verify"], meta[name="author"], meta[name^="msapplication-"]';

/** Why a fetched page is a bot-challenge interstitial (Cloudflare Turnstile & co.), else null. */
function challenge_page(array $headers = [], string $title = '', string $html = ''): ?string {
    if (strtolower((string)($headers['cf-mitigated'] ?? '')) === 'challenge') return 'cf-mitigated=challenge';
    if (preg_match('/just a moment|performing security verification|attention required/i', $title)) return 'challenge page "' . mb_substr($title, 0, 60) . '"';
    if (preg_match('#challenges\.cloudflare\.com/turnstile|_cf_chl_opt|cdn-cgi/challenge-platform#i', $html)) return 'challenge markup';
    return null;
}
/** A/B-testing / personalization services. Their script rewrites the page on the live domain only, so old-vs-new
 *  screenshots differ by design (#40). Not data loss: it runs again after go-live. */
const AB_TEST_HOST = '/(^|\.)(convertexperiments\.com|convert\.com|visualwebsiteoptimizer\.com|vwo\.com|optimizely\.com|abtasty\.com|kameleoon\.(com|eu)|dynamicyield\.com|googleoptimize\.com|growthbook\.io)$/i';
/** Hosts of A/B-testing scripts loaded via <script src> in the given HTML documents (sorted, unique). */
function ab_test_hosts(array $htmls): array {
    $hosts = [];
    foreach ($htmls as $html) {
        preg_match_all('/<script\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', (string)$html, $m);
        foreach ($m[1] as $u) { $p = resolve_url($u, 'https://x.invalid/'); $h = $p['host'] ?? ''; if ($h !== '' && preg_match(AB_TEST_HOST, $h)) $hosts[strtolower($h)] = true; }
    }
    $o = array_keys($hosts); sort($o, SORT_STRING);
    return $o;
}
/** True when `url` is on one of `hosts` or a subdomain of it. */
function host_blocked_by(string $url, array $hosts): bool {
    $h = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($h === '') return false;
    foreach ($hosts as $b) if ($h === $b || str_ends_with($h, ".$b")) return true;
    return false;
}

// ---- multi-slot shells (#49 / wp2cf PR #75) ----
/** Joins a page's slot bodies inside one content file (a shell with `parts` has count(parts) - 1 slots). */
const SLOT_MARK = '<!--WP2CF-SLOT-->';
/** Longest common prefix of element paths (arrays of [signature, nth]) = the lowest common ancestor. */
function lca_path(array $paths): array {
    $acc = array_shift($paths);
    foreach ($paths as $p) { $i = 0; while ($i < count($acc) && $i < count($p) && $acc[$i] === $p[$i]) $i++; $acc = array_slice($acc, 0, $i); }
    return $acc;
}
/** When what differs between pages is spread over a wrapper (path `$base` deep), return one slot path per branch under it
 *  (document order of first diff), instead of the wrapper itself. null when a difference sits on the wrapper. */
function split_slots(array $paths, int $base): ?array {
    $groups = [];
    foreach ($paths as $p) {
        if (count($p) <= $base) return null;
        $groups[$p[$base][0] . "\0" . $p[$base][1]][] = $p;
    }
    return array_map('lca_path', array_values($groups));
}

/** Undo NitroPack's page rewriting so the export sees the plain WordPress page (wp2cf PR #81, not yet merged): its CDN
 *  URLs point back at the origin, lazy-loaded media get their real src/srcset, deferred styles and delayed scripts are
 *  put back where they were, and its own runtime (loader, web worker, lazy-loader) is removed. */
function denitro(string $html): string {
    if (!preg_match('/nitro-?pack|nitrocdn|\bnprl\b/i', $html)) return $html;
    $meta = function (string $b): array { $d = json_decode((string)base64_decode($b, false), true); return is_array($d) ? $d : []; };
    $unCdn = fn(string $u): string => preg_replace(
        ['#https?://[a-z0-9-]+\.nitrocdn\.com/[A-Za-z0-9]+/assets/[a-z]+/[a-z]+/rev-[0-9a-f]+/([^/"\'\s)]+\.[^/"\'\s)]+)/#i', '#/nitro-min-[0-9a-f]{32}\.#i'],
        ['https://$1/', '/'], $u);
    // 1. external scripts live in a list inside the loader; a <template data-nitro-marker-id> marks where each one was
    $ext = [];
    preg_match_all('/NPRL\.registerScript\("([^"]*)",\s*"([^"]*)",\s*"([^"]*)"\)/', $html, $mm, PREG_SET_ORDER);
    foreach ($mm as $m) $ext[$m[2]] = ['url' => $m[1]] + $meta($m[3]);
    $inline = [];
    $out = preg_replace_callback('#<script\b([^>]*\btype="nitropack/inlinescript"[^>]*)>([\s\S]*?)</script>#i', function ($m) use (&$inline) {
        if (preg_match('/\bid="([^"]*)"/', $m[1], $im)) $inline[$im[1]] = "<script id=\"{$im[1]}\">{$m[2]}</script>";
        return '';
    }, $html);
    $out = preg_replace_callback('#<template\b[^>]*\bdata-nitro-marker-id="([^"]*)"[^>]*>\s*</template>#i', function ($m) use ($ext, $inline, $unCdn) {
        $id = $m[1];
        if (isset($ext[$id])) {
            $e = $ext[$id];
            $at = '';
            foreach ((array)($e['attributes'] ?? []) as $k => $v) if (preg_match('/^[\w:-]+$/', (string)$k) && is_string($v) && $k !== 'id') $at .= " $k=\"" . str_replace('"', '&quot;', $v) . '"';
            return '<script src="' . $unCdn($e['canonicalLink'] ?? $e['url']) . "\" id=\"$id\"$at></script>";
        }
        return $inline[$id] ?? '';
    }, $out);
    $out = $unCdn($out);
    // the loader / lazy-loader / web worker (own <script> tags)
    $out = preg_replace('#<script\b[^>]*\b(?:id="nprl"|nitro-exclude|id="nitro-web-worker"|id="nitro-boot-resource-loader")[^>]*>[\s\S]*?</script>#i', '', $out);
    $out = preg_replace_callback('#<script\b([^>]*)>([\s\S]*?)</script>#i', fn($m) =>
        !preg_match('#\bsrc=|type="application/(?:ld\+)?json"#', $m[1]) && preg_match('/\bNPRL\b|NitroScrollHelper|nitroScrollPos|[?&]nonitro\b|nitro[-_]?(?:lazy|og-src|cover)/i', $m[2]) ? '' : $m[0], $out);
    $out = preg_replace(['#<style\b[^>]*>\s*\.nitro-cover\{[^}]*\}\s*</style>#i', '#<link\b[^>]*rel="preconnect"[^>]*nitrocdn[^>]*>#i', '/\snitro-exclude(?:="[^"]*")?/i'], '', $out);
    // deferred styles are parked in a <noscript> and re-inserted by the loader: put them back in place
    $out = preg_replace('#<noscript\b[^>]*\bid="nitro-deferred-styles"[^>]*>([\s\S]*?)</noscript>#i', '$1', $out);
    $out = preg_replace('#<[a-z]+\b[^>]*\bid="nitro-deferred-styles-marker"[^>]*>(?:</[a-z]+>)?#i', '', $out);
    $out = preg_replace('/\s(?:onload|onerror)="NPRL\.[^"]*"/', '', $out);
    // lazy media: nitro-lazy-src/srcset/poster → real attributes
    $out = preg_replace_callback('#<(img|source|video|iframe)\b[^>]*\bnitro-lazy[^>]*>#i', function ($m) {
        $tag = $m[0]; $t = $tag;
        foreach (['src', 'srcset', 'poster'] as $n) {
            if (!preg_match('/\snitro-lazy-' . $n . '="([^"]*)"/i', $tag, $g)) continue;
            $t = preg_replace('/\s' . $n . '="[^"]*"/i', '', $t, 1);  // drop the placeholder first
            $t = preg_replace('/<([a-z]+)/i', '<$1 ' . $n . '="' . str_replace(['\\', '$'], ['\\\\', '\\$'], $g[1]) . '"', $t, 1);
        }
        return $t;
    }, $out);
    $out = preg_replace(['/\snitro-(?:lazy-(?:srcset|src|poster|empty|bg|render)|og-src)(?![\w-])(?:="[^"]*")?/i', '/\sdata-nitro-[a-z-]+(?:="[^"]*")?/i'], '', $out);
    return preg_replace_callback('/\sclass="([^"]*)"/', fn($m) => preg_match('/\bnitro-lazy\b/', $m[1]) ? ' class="' . trim(preg_replace('/\s*\bnitro-lazy\b/', '', $m[1])) . '"' : $m[0], $out);
}

/** path.posix.join / normalize: collapse "." and ".." segments of a slash path. */
function norm_posix(string $p): string {
    $segs = [];
    foreach (explode('/', $p) as $i => $s) { if ($s === '..') { if (count($segs) > 1) array_pop($segs); } elseif ($s !== '.' && !($s === '' && $i > 0)) $segs[] = $s; }
    return implode('/', $segs);
}

// ---- incomplete TLS chains (wp2cf tlschain.mjs) ----
// Some WordPress hosts send only the leaf certificate and omit the intermediate(s). Browsers follow the certificate's AIA
// "CA Issuers" URL to fetch the missing one; curl/OpenSSL does not, so every request fails with a verification error.
// Only NON-self-signed certificates are added: they still have to chain up to a root already trusted, so this never adds
// a trust anchor and never disables verification.
function tls_aia_issuer_url(string $infoAccess): ?string { return preg_match('/CA Issuers - URI:(\S+)/', $infoAccess, $m) ? $m[1] : null; }
/** Fetches the missing intermediates of host:port into a CA bundle used by every later request. Returns how many were added. */
function tls_repair_chain(string $host, int $port = 443, ?callable $fetch = null): int {
    $fetch ??= function (string $url): string {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => true, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]);
        $b = curl_exec($c); $st = curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c);
        if ($b === false || $st >= 400) throw new RuntimeException("HTTP $st");
        return (string)$b;
    };
    // verification is off ONLY to read the certificate the server presents; nothing is requested over this socket
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'capture_peer_cert' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $s = @stream_socket_client("ssl://$host:$port", $en, $es, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) throw new RuntimeException("TLS connect failed: $es");
    $leaf = stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? null;
    fclose($s);
    if (!$leaf) throw new RuntimeException('no peer certificate');
    $added = [];
    $cert = $leaf;
    for ($i = 0; $i < 5; $i++) {
        $info = openssl_x509_parse($cert);
        $url = tls_aia_issuer_url((string)($info['extensions']['authorityInfoAccess'] ?? ''));
        if (!$url) break;
        try { $der = $fetch($url); } catch (Throwable) { break; }
        $pem = str_contains($der, '-----BEGIN') ? $der : "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
        $issuer = @openssl_x509_read($pem);
        if (!$issuer) break;
        $ii = openssl_x509_parse($issuer);
        if (($ii['subject'] ?? 1) == ($ii['issuer'] ?? 2) && openssl_x509_verify($issuer, openssl_pkey_get_public($issuer)) === 1) break; // self-signed root: never add a trust anchor from the network
        openssl_x509_export($issuer, $out);
        $added[] = $out;
        $cert = $issuer;
    }
    if ($added) {
        $loc = openssl_get_cert_locations();
        $base = '';
        foreach ([$GLOBALS['WP2CF_CAINFO'] ?? null, ini_get('curl.cainfo') ?: null, $loc['default_cert_file'] ?? null, '/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt'] as $f)
            if ($f && is_file($f)) { $base = (string)file_get_contents($f); break; }
        $file = sys_get_temp_dir() . '/wp2cf-ca-' . getmypid() . '.pem';
        file_put_contents($file, $base . "\n" . implode("\n", $added));
        $GLOBALS['WP2CF_CAINFO'] = $file;
        register_shutdown_function(fn() => @unlink($file));
    }
    return count($added);
}
