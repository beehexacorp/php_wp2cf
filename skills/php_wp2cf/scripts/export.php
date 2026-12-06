<?php
// Step 2 — export. Usage: php export.php --out <workspace> [--sample] [--max-pages 5000] [--concurrency 6] [--no-crawl]
// --sample: only 3 pages (homepage, one content page, one listing page) — a quick demo of the migrated site.
// REST metadata + crawl of every public URL. Each URL becomes content/pages/<path>.html = frontmatter (metadata,
// SEO head, shell + fragment ids) + the page's main content HTML. Theme chrome (header/sidebar/footer) is
// deduplicated into content/_data/shells.json, CSS/JS into fragments.json. Same-site assets go to public/.
declare(strict_types=1);
require __DIR__ . '/../lib/util.php';
require __DIR__ . '/../lib/assets.php';
ini_set('memory_limit', '2G');

$a = cli_args();
if (empty($a['out'])) fail('usage: export.php --out <dir>', 2);
$ws = workspace(realpath($a['out']) ?: $a['out']);
$survey = read_json($ws['survey']);
if (!$survey) fail('run survey.php first');
if (($survey['isWordPress'] ?? true) === false) fail("not a WordPress site (see {$ws['survey']}) — wp2cf only migrates WordPress", 3);
$MAX = (int)($a['max-pages'] ?? 5000);
$CONC = (int)($a['concurrency'] ?? 6);
if ($MAX < 1 || $CONC < 1) fail('--max-pages and --concurrency must be at least 1', 2);
$SAMPLE = !empty($a['sample']);
$origin = $survey['origin'];
$hosts = $survey['hosts'];
$inputUrl = str_starts_with($survey['input'], 'http') ? $survey['input'] : 'https://' . $survey['input'];
// example.com/blog redirecting to /blog/: the crawl root is /blog/, not / (only this case; a homepage that
// redirects elsewhere, e.g. / → /en/, keeps the root of the URL as typed)
$typedPath = parse_url($inputUrl, PHP_URL_PATH) ?: '/';
if (!str_ends_with($typedPath, '/') && parse_url($survey['homeUrl'] ?? '', PHP_URL_PATH) === "$typedPath/") $inputUrl = $survey['homeUrl'];
$basePath = preg_replace('#[^/]*$#', '', parse_url($inputUrl, PHP_URL_PATH) ?: '/') ?: '/';
$assets = new Assets($origin, $hosts, $ws['public'], 8, $basePath);

// ---------- 1. REST metadata ----------
$restUrl = function (string $route, string $q = '') use ($survey, $origin): ?string {
    if (!$survey['rest']) return null;
    if (str_contains($survey['rest'], 'rest_route=')) return "$origin/?rest_route=$route" . ($q ? "&$q" : '');
    return rtrim($survey['rest'], '/') . $route . ($q ? "?$q" : '');
};
$restAll = function (string $route, ?string $fields = null) use ($restUrl): array {
    $out = [];
    for ($page = 1; $page < 1000; $page++) {
        try { [$d, $h] = http_json($restUrl($route, "per_page=100&page=$page" . ($fields ? "&_fields=$fields" : ''))); }
        catch (Throwable $e) { if ($e->getCode() === 400 || $page > 1) break; logmsg("REST $route: " . $e->getMessage()); break; }
        array_push($out, ...$d);
        $pages = (int)($h['x-wp-totalpages'] ?? 1);
        if ($page >= $pages || !$d) break;
    }
    return $out;
};
$restOne = function (string $route, string $q = '') use ($restUrl): array { try { return http_json($restUrl($route, $q))[0] ?? []; } catch (Throwable) { return []; } };

$meta = [];   // path => REST record
$terms = ['categories' => [], 'tags' => [], 'authors' => []];
$mediaById = [];
$itemFields = 'id,type,date,date_gmt,modified,modified_gmt,slug,status,link,title,excerpt,author,featured_media,categories,tags,parent,menu_order,template,comment_status';
$addMeta = function (array $items, string $restBase) use (&$meta, $origin, $hosts) { foreach ($items as $it) if (!empty($it['link']) && ($p = site_path($it['link'], $origin, $hosts))) $meta[$p] = $it + ['rest_base' => $restBase]; };
$addMedia = function (array $list) use (&$mediaById, $assets, $origin, $hosts) { foreach ($list as $m) { $mediaById[$m['id']] = ['src' => site_path($m['source_url'], $origin, $hosts) ?? $m['source_url'], 'alt' => $m['alt_text'] ?? '']; $assets->collect(json_encode($m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $origin); } };
if ($survey['rest'] && !$SAMPLE) {
    foreach ($survey['types'] as $t) {
        $n = $survey['counts'][$t['rest_base']] ?? null;
        if (!is_int($n) || $n <= 0) continue;
        $items = $restAll("/wp/v2/{$t['rest_base']}", $itemFields);
        logmsg("REST {$t['rest_base']}: " . count($items));
        $addMeta($items, $t['rest_base']);
    }
    $terms['categories'] = $restAll('/wp/v2/categories', 'id,name,slug,description,parent,count,link');
    $terms['tags'] = $restAll('/wp/v2/tags', 'id,name,slug,description,count,link');
    $terms['authors'] = $restAll('/wp/v2/users', 'id,name,slug,description,link');
    $addMedia($restAll('/wp/v2/media', 'id,source_url,alt_text,media_details')); // every generated size, so srcset/lightbox links keep working
    logmsg(count($terms['categories']) . ' categories, ' . count($terms['tags']) . ' tags, ' . count($terms['authors']) . ' authors, ' . count($mediaById) . ' media');
} elseif ($survey['rest']) {
    $addMeta($restOne('/wp/v2/posts', "per_page=2&_fields=$itemFields"), 'posts');
    if (!$meta) $addMeta(array_slice(array_filter($restOne('/wp/v2/pages', "per_page=5&_fields=$itemFields"), fn($x) => site_path($x['link'], $origin, $hosts) !== $basePath), 0, 2), 'pages');
    $terms['categories'] = array_values(array_filter($restOne('/wp/v2/categories', 'per_page=100&orderby=count&order=desc&_fields=id,name,slug,description,parent,count,link'), fn($c) => ($c['count'] ?? 0) > 0));
    $ids = function (string $k) use ($meta) { $v = []; foreach ($meta as $m) foreach ((array)($m[$k] ?? []) as $x) if ($x) $v[$x] = true; return implode(',', array_keys($v)); };
    if ($ids('tags')) $terms['tags'] = $restOne('/wp/v2/tags', 'include=' . $ids('tags') . '&_fields=id,name,slug,description,count,link');
    if ($ids('author')) $terms['authors'] = $restOne('/wp/v2/users', 'include=' . $ids('author') . '&_fields=id,name,slug,description,link');
    if ($ids('featured_media')) $addMedia($restOne('/wp/v2/media', 'include=' . $ids('featured_media') . '&_fields=id,source_url,alt_text,media_details'));
}

// ---------- 2. Crawl (raw HTML kept in migration/raw → rerun later steps with --no-crawl) ----------
$crawlFile = $ws['root'] . '/migration/crawl.json';
$crawl = !empty($a['no-crawl']) ? read_json($crawlFile) : null;
if (!$crawl) {
    $SKIP = '#^/(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php|wp-signup\.php|wp-activate\.php|cgi-bin)|/(feed|trackback)/?$|/amp/?$#';
    $queue = []; $seen = []; $truncated = 0; $queries = [];
    $enqueue = function (?string $p) use (&$queue, &$seen, &$truncated, $basePath, $SKIP, $assets, $MAX) {
        if (!$p || isset($seen[$p])) return;
        if (!str_starts_with($p, $basePath) || preg_match($SKIP, $p) || $assets->isAsset($p)) return;
        if (count($seen) >= $MAX) { $truncated++; return; }
        $seen[$p] = true; $queue[] = $p;
    };
    // query-string URLs that select content (?query-9-page=2, ?paged=2, ?page_id=5 …): crawled at their original
    // URL, stored under a static path ($queries: static path => old URL)
    $enqueueQuery = function (?array $q) use (&$queries, &$seen, $basePath, $SKIP, $enqueue) {
        if (!$q || isset($seen[$q['to']]) || !str_starts_with($q['base'], $basePath) || preg_match($SKIP, $q['base'])) return;
        $queries[$q['to']] = $q['from'];
        $enqueue($q['to']);
    };
    $crawl = ['pages' => [], 'queries' => [], 'aliases' => [], 'redirects' => [], 'failures' => []];
    if ($SAMPLE) {
        // targets = homepage + one content page + one listing page; references = one more page of the same
        // templates, fetched only so the theme shell can be found by diffing (they are not exported)
        $isListing = fn($p) => (bool)preg_match('#/(category|tag|author)/|/page/\d+/?$#', $p);
        $content = array_values(array_filter(array_keys($meta), fn($p) => $p !== $basePath));
        $fromSitemap = array_values(array_filter($survey['sitemapPaths'] ?? [], fn($p) => $p !== $basePath && str_starts_with($p, $basePath)));
        $contentPicks = array_slice($content ?: array_values(array_filter($fromSitemap, fn($p) => !$isListing($p))), 0, 2);
        $catLinks = array_values(array_filter(array_map(fn($c) => site_path($c['link'], $origin, $hosts), $terms['categories'])));
        $listingPicks = array_slice($catLinks ?: array_values(array_filter($fromSitemap, $isListing)), 0, 2);
        if (!$listingPicks && $content) $listingPicks[] = "{$basePath}page/2/";
        $crawl['sample'] = ['targets' => array_values(array_filter([$basePath, $contentPicks[0] ?? null, $listingPicks[0] ?? null])), 'references' => array_values(array_filter([$contentPicks[1] ?? null, $listingPicks[1] ?? null]))];
        logmsg('sample: ' . implode(' , ', $crawl['sample']['targets']) . ' (refs: ' . (implode(' , ', $crawl['sample']['references']) ?: 'none') . ')');
        foreach ([...$crawl['sample']['targets'], ...$crawl['sample']['references']] as $p) $enqueue($p);
    } else {
        $enqueue($basePath);
        foreach (array_keys($meta) as $p) $enqueue($p);
        foreach ($survey['sitemapPaths'] ?? [] as $p) $enqueue($p);
        foreach ($survey['sitemapQueries'] ?? [] as $u) $enqueueQuery(query_path($u, $origin, $hosts));
        foreach ([...$terms['categories'], ...$terms['tags'], ...$terms['authors']] as $t) $enqueue(site_path($t['link'], $origin, $hosts));
    }
    @mkdir($ws['raw'], 0777, true);
    $done = 0;
    while ($queue) {
        $batch = $queue; $queue = [];
        foreach (array_chunk($batch, 60) as $chunk) {
            $urls = [];
            foreach ($chunk as $p) { $old = $queries[$p] ?? $p; $urls[$p] = $origin . implode('/', array_map('rawurlencode', explode('/', explode('?', $old)[0]))) . (str_contains($old, '?') ? '?' . explode('?', $old, 2)[1] : ''); }
            $res = http_many($urls, $CONC, 3);
            foreach ($chunk as $p) {
                $r = $res[$p]; $old = $queries[$p] ?? $p; $url = $urls[$p];
                if ($r['status'] === 0) { $crawl['failures'][] = [$old, 'error']; continue; }
                $finalPath = site_path($r['url'], $origin, $hosts);
                $finalQ = query_path($r['url'], $origin, $hosts);
                $finalOld = $finalQ ? $finalQ['from'] : $finalPath;
                if ($finalOld !== $old) { // e.g. ?p=12 → /hello-world/ on a site with pretty permalinks
                    $crawl['redirects'][] = [$old, $finalOld ?: $r['url'], 301];
                    if ($finalQ) $enqueueQuery($finalQ); else $enqueue($finalPath);
                    continue;
                }
                if (!$r['ok']) { $crawl['failures'][] = [$old, $r['status']]; continue; }
                if (!str_contains($r['headers']['content-type'] ?? '', 'text/html')) continue;
                $html = $r['body'];
                $file = hash36($p) . '.html';
                write_file($ws['raw'] . '/' . $file, $html);
                $crawl['pages'][$p] = $file;
                if (!$SAMPLE) {
                    preg_match_all('/(?:href|src)=["\']([^"\'#]+)[^"\']*["\']/', $html, $mm);  // links + iframes (WP post embeds)
                    foreach ($mm[1] as $raw) {
                        $raw = str_replace('&amp;', '&', $raw);
                        if (!str_contains($raw, '?')) $enqueue(site_path($raw, $url, $hosts));
                        elseif ($q = query_path($raw, $url, $hosts)) $enqueueQuery($q);
                        else $enqueue(site_path($raw, $url, $hosts));
                    }
                }
                if (++$done % 50 === 0) logmsg("crawled $done, queued " . count($queue) . ', seen ' . count($seen));
            }
        }
    }
    // a query the old site ignored (same main content as its base page) is not a page of its own: keep it as an
    // alias of the base page — a static host serves the base page for it anyway
    $mainText = function (string $file) use ($ws): string {
        $d = dom((string)file_get_contents($ws['raw'] . '/' . $file));
        foreach (qsa($d, 'script, style, noscript, form') as $n) $n->remove();
        // text plus image/link/embed targets (query strings dropped), so a page 2 with other images but the same
        // captions is not mistaken for page 1
        $refs = [];
        foreach (qsa($d, 'img[src], img[data-src], source[srcset], a[href], iframe[src], video[src]') as $n)
            foreach (['src', 'data-src', 'srcset', 'href'] as $k) if ($n->hasAttribute($k)) $refs[] = preg_replace('/\?[^\s,]*/', '', $n->getAttribute($k));
        sort($refs);
        return trim(preg_replace('/\s+/u', ' ', $d->body?->textContent ?? '')) . "\n" . implode("\n", array_unique($refs));
    };
    foreach ($queries as $to => $from) {
        $b = explode('?', $from)[0];
        if (!isset($crawl['pages'][$to])) continue;
        if (isset($crawl['pages'][$b]) && $mainText($crawl['pages'][$to]) === $mainText($crawl['pages'][$b])) {
            $crawl['aliases'][$from] = $b; unset($crawl['pages'][$to], $queries[$to]);
        }
    }
    foreach (array_keys($queries) as $to) if (!isset($crawl['pages'][$to])) unset($queries[$to]);
    $crawl['queries'] = $queries;
    $crawl['truncated'] = $truncated;
    if ($truncated) logmsg("WARNING: crawl stopped at --max-pages $MAX: $truncated more URLs were found and NOT exported — rerun with a higher --max-pages");
    write_json($crawlFile, $crawl);
}
$pagePaths = array_keys($crawl['pages']);
logmsg('crawl: ' . count($pagePaths) . ' pages (' . count($crawl['queries'] ?? []) . ' from query URLs), ' . count($crawl['redirects']) . ' redirects, ' . count($crawl['failures']) . ' failures');

// ---------- 3. Split every page into: head/foot fragments, theme shell, editable content ----------
$shells = []; $fragments = [];
const DROP_SCRIPT = '/wp-emoji|emoji-release|comment-reply|contact-form-7|wpcf7|recaptcha|grecaptcha|hcaptcha|turnstile|admin-bar|stats\.wp\.com|akismet|wpforms|gravityforms|gform|ninja-forms|fluentform|wp-api-fetch|wp\.apiFetch\.nonce|wpApiSettings|speculationrules|jetpack-stats|_stq\b/i';
const NAV_STATE = '/\b(current-menu-item|current_page_item|current-menu-ancestor|current-menu-parent|current_page_parent|current_page_ancestor|current-cat|current-post-ancestor)\b/';
const SEO_SEL = 'head title, head meta[name=description], head meta[name=robots], head meta[name^="twitter:"], head meta[property^="og:"], head meta[property^="article:"], head link[rel=canonical], head link[rel=alternate][hreflang], head link[rel=prev], head link[rel=next], script[type="application/ld+json"]';
const HEAD_KEEP = 'link[rel=stylesheet], link[rel=preload], link[rel=preconnect], link[rel=dns-prefetch], link[rel=icon], link[rel="shortcut icon"], link[rel=apple-touch-icon], link[rel=modulepreload], style, script, noscript, meta[name=viewport], meta[name=theme-color], meta[name="google-site-verification"], meta[name="facebook-domain-verification"]';
const STRIP_SEL = '#wpadminbar, link[rel=EditURI], link[rel=wlwmanifest], link[rel=pingback], link[rel=shortlink], link[rel="https://api.w.org/"], link[rel=profile], meta[name=generator], link[type="application/json+oembed"], link[type="text/xml+oembed"], link[rel=alternate][type="application/rss+xml"], link[rel=alternate][type="application/atom+xml"]';

// query-string URLs → where they live on the static site (own page, base page, or redirect target)
$queryOld = $crawl['queries'] ?? [];
$queryTarget = [];
foreach ($queryOld as $to => $from) $queryTarget[$from] = $to;
foreach ($crawl['aliases'] ?? [] as $from => $b) $queryTarget[$from] = $b;
foreach ($crawl['redirects'] as [$from, $to]) if (str_contains($from, '?') && str_starts_with((string)$to, '/')) $queryTarget[$from] = $to;
$resolveQuery = function (string $from) use ($queryTarget): ?string { $t = $queryTarget[$from] ?? null; if ($t && str_contains($t, '?')) $t = $queryTarget[$t] ?? null; return $t && !str_contains($t, '?') ? $t : null; };
// PHP's HTML5 parser runs with scripting OFF, so a <noscript> in <head> that holds an <img> ends the head early and every
// later <link>/<style> lands in <body> (browsers and cheerio parse with scripting ON, where noscript is plain text).
// Each <noscript> is therefore swapped for an inert <template> placeholder before parsing and restored when writing.
$noscripts = [];
$hideNoscript = function (string $html) use (&$noscripts): string {
    return preg_replace_callback('#(<script\b.*?</script>)|(<noscript\b[^>]*>.*?</noscript>)#is', function ($m) use (&$noscripts) {
        if ($m[1] !== '') return $m[1];
        $id = hash36($m[2]);
        $noscripts[$id] = $m[2];
        return '<template data-wp2cf-ns="' . $id . '"></template>';
    }, $html);
};
$restoreNoscript = function (string $html) use (&$noscripts): string {
    // Dom\HTMLDocument writes the SVG attribute xml:space back as plain `space`; put the prefix back
    if (str_contains($html, ' space="')) $html = preg_replace('/(<(?:svg|text|tspan|style|script|pre)\b[^>]*?)\sspace="(preserve|default)"/i', '$1 xml:space="$2"', $html);
    if (!str_contains($html, 'data-wp2cf-ns=')) return $html;
    return preg_replace_callback('#<template data-wp2cf-ns="([a-z0-9]+)"></template>#', fn($m) => $noscripts[$m[1]] ?? '', $html);
};
$readRaw = fn(string $p): string => $hideNoscript((string)file_get_contents($ws['raw'] . '/' . $crawl['pages'][$p]));

$frag = function (string $html) use (&$fragments, $hosts, $assets, &$restoreNoscript): ?string {
    $h = trim(relativize($restoreNoscript($html), $hosts));
    if ($h === '') return null;
    $id = hash36($h);
    $fragments[$id] ??= $h;
    $assets->collect($h);
    return $id;
};

/** Parse + clean one page; pull SEO tags and CSS/JS out of the DOM. Deterministic (same input → same DOM). */
$prepare = function (string $p) use ($readRaw, $meta, $queryOld, $origin, $hosts, $resolveQuery, $frag): array {
    $doc = dom($readRaw($p));
    foreach (qsa($doc, STRIP_SEL) as $n) $n->remove();
    $forms = [];
    foreach (qsa($doc, 'form') as $f) {
        $kind = ($f->matches('.search-form, [role=search]') || qsa($f, 'input[name=s]')) ? 'search' : ($f->matches('.comment-form, #commentform') ? 'comment' : 'form');
        if ($kind === 'comment') { ($f->closest('#respond, .comment-respond') ?? $f)->remove(); continue; }
        if ($kind !== 'search') foreach (qsa($f, 'input[type=hidden]') as $h) $h->remove(); // nonces/post ids: useless statically, break dedupe
        $forms[] = $kind . ':' . substr($f->getAttribute('id') ?: ($f->getAttribute('class') ?: ($f->getAttribute('action') ?: '')), 0, 60);
        $f->setAttribute('data-wp2cf-form', $kind);
    }
    // links like ?query-9-page=2 would serve the base page on a static host → point them at the exported page
    $pageUrl = $origin . implode('/', array_map('rawurlencode', explode('/', explode('?', $queryOld[$p] ?? $p)[0])));
    foreach (qsa($doc, 'a[href*="?"]') as $el) {
        $href = $el->getAttribute('href');
        $q = query_path(str_replace('&amp;', '&', $href), $pageUrl, $hosts);
        $t = $q ? $resolveQuery($q['from']) : null;
        if ($t) { $r = resolve_url($href, $pageUrl); $el->setAttribute('href', $t . (isset($r['fragment']) ? '#' . $r['fragment'] : '')); }
    }
    foreach (qsa($doc, '[data-nonce], [data-wp-nonce]') as $n) { $n->removeAttribute('data-nonce'); $n->removeAttribute('data-wp-nonce'); }
    $seo = implode("\n", array_map(fn($e) => $e->outerHTML, qsa($doc, SEO_SEL)));
    $title = trim(qs($doc, 'head title')?->textContent ?? '');
    foreach (qsa($doc, SEO_SEL) as $n) $n->remove();
    // drop by src (external) or by id + opening code (inline) — never by a word buried in a config object
    // (e.g. a theme's settings JSON mentioning "recaptcha" must survive, the theme JS needs it)
    $keep = function (Dom\Element $el) use ($frag): ?string {
        if ($el->localName === 'script') {
            $src = $el->getAttribute('src');
            if (preg_match(DROP_SCRIPT, $src ?: (($el->getAttribute('id') ?? '') . ' ' . substr($el->textContent, 0, 300)))) return null;
        }
        return $frag($el->outerHTML);
    };
    $head = [];
    if ($doc->head) foreach ($doc->head->children as $c) if ($c->matches(HEAD_KEEP)) { $id = $keep($c); if ($id) $head[] = $id; }
    // scripts/styles in <body> become foot fragments (order kept); removed from the DOM so shells stay clean
    $foot = [];
    foreach (qsa($doc, 'body script, body style, body link[rel=stylesheet]') as $el) {
        if ($el->matches('script[type="application/ld+json"]')) continue;
        $id = $keep($el); if ($id) $foot[] = $id;
        $el->remove();
    }
    $m = $meta[$p] ?? null;
    $pageTitle = ($m ? text_of($m['title']['rendered'] ?? '') : '') ?: trim(qs($doc, 'h1')?->textContent ?? '');
    return ['doc' => $doc, 'seo' => $seo, 'title' => $title, 'head' => $head, 'foot' => $foot, 'forms' => $forms, 'pageTitle' => $pageTitle,
        'bodyClass' => trim(preg_replace('/\s+/', ' ', $doc->body?->getAttribute('class') ?? '')), 'lang' => $doc->documentElement?->getAttribute('lang') ?: null];
};

/** Remove page-specific noise so the same theme chrome hashes the same on every page. */
$normalize = function (string $html, ?string $title) use ($hosts): string {
    $out = relativize($html, $hosts);
    $out = preg_replace(NAV_STATE, '', $out);
    $out = preg_replace('/\s+aria-current="page"/', '', $out);
    $out = preg_replace_callback('/class="([^"]*)"/', fn($m) => 'class="' . trim(preg_replace('/\s+/', ' ', $m[1])) . '"', $out);
    $out = preg_replace('/\b(postid|page-id|post|term|category-id|tag-id|author-id)-\d+\b/', '$1-0', $out);
    if ($title && mb_strlen($title) > 3) {
        $vs = array_unique([$title, esc_html($title), str_replace('"', '&quot;', esc_html($title)), str_replace(["'", '–'], ['&#8217;', '&#8211;'], $title), str_replace(["'", '–'], ['&#8217;', '&#8211;'], esc_html($title))]);
        foreach ($vs as $v) $out = str_replace(">$v<", '><!--WP2CF-TITLE--><', $out);
    }
    return $out;
};

function kids(Dom\Element $e): array { return iterator_to_array($e->children, false); }
function own_text(Dom\Element $e): string { $t = ''; foreach ($e->childNodes as $n) if ($n->nodeType === XML_TEXT_NODE) $t .= $n->data; return trim(preg_replace('/\s+/', ' ', $t)); }
function attrs_json(Dom\Element $e): string { $o = []; foreach ($e->attributes as $at) $o[$at->name] = $at->value; return json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
/** Element signature used to align children across pages: tag#id.firstClass (numbers normalized). */
function sig(Dom\Element $e): string {
    $cls = preg_split('/\s+/', trim($e->getAttribute('class') ?? ''))[0] ?? '';
    return $e->localName . '#' . preg_replace('/\d+/', '0', $e->getAttribute('id') ?? '') . '.' . preg_replace('/\d+/', '0', $cls);
}
/** Path step = [signature, nth child with that signature] — robust to extra/missing siblings. */
function step(Dom\Element $e): array {
    $s = sig($e); $n = 0;
    foreach (kids($e->parentElement) as $c) { if ($c->isSameNode($e)) break; if (sig($c) === $s) $n++; }
    return [$s, $n];
}
/** LCS alignment of two child lists by signature → matched index pairs. */
function align_kids(array $ca, array $cb): array {
    $A = array_map('sig', $ca); $B = array_map('sig', $cb);
    $na = count($A); $nb = count($B);
    $L = array_fill(0, $na + 1, array_fill(0, $nb + 1, 0));
    for ($i = $na - 1; $i >= 0; $i--) for ($j = $nb - 1; $j >= 0; $j--)
        $L[$i][$j] = $A[$i] === $B[$j] ? $L[$i + 1][$j + 1] + 1 : max($L[$i + 1][$j], $L[$i][$j + 1]);
    $pairs = [];
    for ($i = 0, $j = 0; $i < $na && $j < $nb;) {
        if ($A[$i] === $B[$j]) { $pairs[] = [$i, $j]; $i++; $j++; }
        elseif ($L[$i + 1][$j] >= $L[$i][$j + 1]) $i++; else $j++;
    }
    return $pairs;
}
/** Paths (from <body>, in signature steps) where two pages differ. Unmatched extra siblings are ignored (they
 *  just produce a shell variant); a node with no alignable children counts as one difference. */
$diffPaths = function (array $A, Dom\Element $a, array $B, Dom\Element $b, array $pth, array &$out) use (&$diffPaths, $normalize): void {
    $html = fn(Dom\Element $e) => $e->localName === 'body' ? $e->innerHTML : $e->outerHTML;
    if ($normalize($html($a), $A['pageTitle']) === $normalize($html($b), $B['pageTitle'])) return;
    $top = count($pth) === 0; // <body>: its class is stored per page, so don't let it count as a difference
    if (!$top && (own_text($a) !== own_text($b) || $normalize(attrs_json($a), $A['pageTitle']) !== $normalize(attrs_json($b), $B['pageTitle']))) { $out[] = $pth; return; }
    $ca = kids($a); $cb = kids($b);
    $pairs = align_kids($ca, $cb);
    if (!$pairs) { $out[] = $pth; return; }
    if (!$top && count($pairs) < max(count($ca), count($cb)) / 2) { $out[] = $pth; return; } // most children unmatched: page-specific
    foreach ($pairs as [$i, $j]) $diffPaths($A, $ca[$i], $B, $cb[$j], [...$pth, step($ca[$i])], $out);
};
$lca = function (array $paths): array {
    $acc = array_shift($paths);
    foreach ($paths as $p) { $i = 0; while ($i < count($acc) && $i < count($p) && $acc[$i] === $p[$i]) $i++; $acc = array_slice($acc, 0, $i); }
    return $acc;
};
$mainFallback = function (Dom\HTMLDocument $d): Dom\Element {
    foreach (['main', '[role=main]', '#main', '#primary', '.site-main', '#content', '.content-area'] as $sel) {
        $el = qs($d, $sel);
        if ($el && !$el->closest('header, footer, nav')) return $el;
    }
    return $d->body;
};
$nodeAt = function (Dom\HTMLDocument $d, array $pth): ?Dom\Element {
    $cur = $d->body;
    foreach ($pth as [$s, $n]) {
        $m = array_values(array_filter(kids($cur), fn($x) => sig($x) === $s));
        $cur = $m[$n] ?? null;
        if (!$cur) return null;
    }
    return $cur;
};

// group pages by template, find the content root of each template by diffing 3 spread-out samples
const TEMPLATE_CLASS = '/^(home|blog|archive|category|tag|author|date|search|single|page|attachment|error404|single-[a-z-]+|page-template[\w-]*|post-type-archive[\w-]*|[\w-]*sidebar[\w-]*|elementor-template[\w-]*|elementor-page|wp-custom-logo|wp-embed-responsive)$/';
$templateKey = function (string $cls): string { $c = array_filter(explode(' ', $cls), fn($x) => preg_match(TEMPLATE_CLASS, $x)); sort($c); return implode(' ', $c); };
$groups = [];
foreach ($pagePaths as $p) {
    preg_match('/<body[^>]*class=["\']([^"\']*)["\']/', $readRaw($p), $m);
    $groups[$templateKey(trim(preg_replace('/\s+/', ' ', $m[1] ?? '')))][] = $p;
}
$rootPath = [];
foreach ($groups as $k => $ps) {
    if (count($ps) < 2) { $rootPath[$k] = null; continue; }
    $picks = array_values(array_unique([$ps[0], $ps[intdiv(count($ps), 2)], $ps[count($ps) - 1]]));
    $S = array_map($prepare, $picks);
    $diffs = [];
    for ($i = 1; $i < count($S); $i++) $diffPaths($S[0], $S[0]['doc']->body, $S[$i], $S[$i]['doc']->body, [], $diffs);
    $rootPath[$k] = $diffs ? $lca($diffs) : null;
}

// URL a page had on the old site (base for its relative asset references)
$urlOfPage = fn(string $p): string => $origin . implode('/', array_map('rawurlencode', explode('/', explode('?', $queryOld[$p] ?? $p)[0])));
$refs = array_flip($crawl['sample']['references'] ?? []);
$pages = [];
foreach ($groups as $k => $ps) {
    foreach ($ps as $p) {
        if (isset($refs[$p])) continue; // sample references only helped find the shell
        $P = $prepare($p);
        $doc = $P['doc'];
        $rp = $rootPath[$k];
        $node = $rp ? $nodeAt($doc, $rp) : null;
        if (!$node) $node = $mainFallback($doc);
        $shellId = null;
        if ($node->isSameNode($doc->body)) {
            $body = $doc->body->innerHTML;
        } else {
            $body = $node->outerHTML;
            $node->replaceWith($doc->createComment('WP2CF-CONTENT'));
            $parts = explode('<!--WP2CF-CONTENT-->', $normalize($doc->body->innerHTML, $P['pageTitle']), 2);
            $before = $parts[0]; $after = $parts[1] ?? '';
            $shellId = hash36($before . $after);
            if (!isset($shells[$shellId])) { $shells[$shellId] = ['before' => $before, 'after' => $after, 'sample' => $p]; $assets->collect($before . $after, $urlOfPage($p)); }
        }
        $body = relativize($body, $hosts);
        $assets->collect($body, $urlOfPage($p));
        unset($P['doc']);
        $pages[$p] = $P + ['body' => $body, 'shellId' => $shellId];
    }
}

// ---------- 4. Write content ----------
rrmdir($ws['content'] . '/pages');
// sample: links to pages that were not migrated go to the live site, so the demo has no dead links
$migrated = [];
foreach (array_keys($pages) as $p) $migrated[rtrim($p, '/') ?: '/'] = true;
$toOrigin = function (string $html) use ($crawl, $assets, $migrated, $origin): string {
    if (empty($crawl['sample'])) return $html;
    return preg_replace_callback('/(href=["\'])(\/(?!\/)[^"\'#?]*)/', function ($m) use ($assets, $migrated, $origin) {
        $d = rawurldecode($m[2]);
        return $assets->isAsset($d) || isset($migrated[rtrim($d, '/') ?: '/']) ? $m[0] : $m[1] . $origin . $m[2];
    }, $html);
};
foreach ($shells as &$sh) { $sh['before'] = $toOrigin($restoreNoscript($sh['before'])); $sh['after'] = $toOrigin($restoreNoscript($sh['after'])); }
unset($sh);
foreach ($pages as &$c) { $c['body'] = $toOrigin($restoreNoscript($c['body'])); $c['seo'] = $restoreNoscript($c['seo']); }
unset($c);
foreach ($shells as $sh) $assets->collect($sh['before'] . $sh['after'], $urlOfPage($sh['sample'] ?? '/')); // noscript contents (e.g. <img> fallbacks) were hidden while collecting
foreach ($pages as $p => $c) $assets->collect($c['body'], $urlOfPage($p));
$catById = array_column($terms['categories'], 'slug', 'id');
$tagById = array_column($terms['tags'], 'slug', 'id');
$userById = array_column($terms['authors'], 'slug', 'id');
// one file per page; build reads the permalink from the frontmatter, so a colliding name (/ and /index/, /a and /a/)
// just gets a suffix instead of overwriting the other page
$usedFiles = [];
$fileFor = function (string $p) use ($ws, &$usedFiles): string {
    $name = trim($p, '/') ?: 'index';
    for ($n = 2, $try = $name; isset($usedFiles[strtolower($try)]); $n++) $try = "$name~$n";
    $usedFiles[strtolower($try)] = true;
    return $ws['content'] . '/pages/' . $try . '.html';
};
$kindOf = function (string $cls): string {
    $h = fn($w) => (bool)preg_match("/\\b$w\\b/", $cls);
    return $h('single-post') ? 'post' : ($h('page') && !$h('archive') && !$h('blog') ? 'page'
        : ($h('category') ? 'category' : ($h('tag') ? 'tag' : ($h('author') ? 'author' : ($h('date') ? 'date' : ($h('home') || $h('blog') ? 'home' : ($h('archive') ? 'archive' : ($h('single') ? 'single' : 'other'))))))));
};
// per base page: old query string -> new location (build.php sends visitors of the old URL there)
$aliasesByBase = [];
foreach (array_keys($queryTarget) as $from) {
    [$b, $key] = explode('?', $from, 2) + [1 => ''];
    $t = $resolveQuery($from);
    if ($t && $t !== $b) $aliasesByBase[$b][$key] = $t;
}
$index = [];
foreach ($pages as $p => $c) {
    $m = $meta[$p] ?? null;
    $fm = [
        'permalink' => $p,
        'kind' => $m ? $m['type'] : $kindOf($c['bodyClass']),
        'title' => $c['pageTitle'] ?: $c['title'],
        'id' => $m['id'] ?? null,
        'date' => !empty($m['date_gmt']) ? $m['date_gmt'] . 'Z' : null,
        'modified' => !empty($m['modified_gmt']) ? $m['modified_gmt'] . 'Z' : null,
        'author' => !empty($m['author']) ? ($userById[$m['author']] ?? null) : null,
        'categories' => !empty($m['categories']) ? array_values(array_filter(array_map(fn($i) => $catById[$i] ?? null, $m['categories']))) : null,
        'tags' => !empty($m['tags']) ? array_values(array_filter(array_map(fn($i) => $tagById[$i] ?? null, $m['tags']))) : null,
        'excerpt' => !empty($m['excerpt']) ? mb_substr(text_of($m['excerpt']['rendered'] ?? ''), 0, 400) : null,
        'featuredImage' => !empty($m['featured_media']) ? ($mediaById[$m['featured_media']]['src'] ?? null) : null,
        'parent' => $m['parent'] ?? null ?: null,
        'menuOrder' => $m['menu_order'] ?? null ?: null,
        'forms' => $c['forms'] ?: null,
        'queryOf' => $queryOld[$p] ?? null, // this page was /base/?query on the old site
        'queryAliases' => $aliasesByBase[$p] ?? null,
        'lang' => $c['lang'],
        'bodyClass' => $c['bodyClass'],
        'shell' => $c['shellId'],
        'fullBody' => $c['shellId'] === null ? true : null, // whole <body> exported (theme chrome included): build adds no shell
        'head' => $c['head'], 'foot' => $c['foot'],
        'seo' => $c['seo'] ?: null, // raw: absolute URLs stay valid after DNS cutover
    ];
    write_file($fileFor($p), frontmatter($fm, $c['body']));
    $index[] = ['permalink' => $p, 'kind' => $fm['kind'], 'title' => $fm['title'], 'date' => $fm['date'], 'forms' => count($c['forms']), 'shell' => $fm['shell']];
}
write_json($ws['data'] . '/shells.json', $shells);
write_json($ws['data'] . '/fragments.json', $fragments);
write_json($ws['data'] . '/taxonomies.json', $terms);
write_json($ws['data'] . '/site.json', ['name' => $survey['name'], 'description' => $survey['description'], 'origin' => $origin, 'lang' => $survey['lang'], 'basePath' => $basePath, 'exportedAt' => gmdate('c')]);
usort($index, fn($x, $y) => strcmp($x['permalink'], $y['permalink']));
write_json($ws['root'] . '/migration/index.json', $index);
write_json($ws['root'] . '/migration/redirects.json', $crawl['redirects']);
write_json($ws['root'] . '/migration/failures.json', $crawl['failures']);

// ---------- 5. Assets ----------
logmsg('downloading assets (' . count($assets->queue) . ' queued)…');
$assets->flush();
write_json($ws['root'] . '/migration/assets.json', ['summary' => $assets->summary(), 'problems' => $assets->problems()]);
$kinds = [];
foreach ($index as $i) $kinds[$i['kind']] = ($kinds[$i['kind']] ?? 0) + 1;
$result = [
    'pages' => count($pages), 'kinds' => $kinds, 'templates' => count($groups),
    'shells' => count($shells), 'fragments' => count($fragments),
    'redirects' => count($crawl['redirects']), 'failures' => count($crawl['failures']),
    'queryPages' => count(array_filter(array_keys($queryOld), fn($p) => isset($pages[$p]))),
    'crawlTruncated' => $crawl['truncated'] ?? 0,
    'restItemsNotCrawled' => !empty($crawl['sample']) ? 0 : count(array_filter(array_keys($meta), fn($p) => !isset($pages[$p]))),
    'sample' => $crawl['sample']['targets'] ?? null,
    'assets' => $assets->summary(), 'pagesWithForms' => count(array_filter($index, fn($i) => $i['forms'])),
];
write_json($ws['root'] . '/migration/export.json', $result);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
