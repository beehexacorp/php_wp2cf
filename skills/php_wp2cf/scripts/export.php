<?php
// Step 2 — export. Usage: php export.php --out <workspace> [--sample] [--max-pages 5000] [--max-paginate N] [--concurrency 6] [--no-crawl]
// --sample: only 3 pages (homepage, one content page, one listing page) — a quick demo of the migrated site.
// REST metadata + crawl of every public URL. Each URL becomes content/pages/<path>.html = frontmatter (metadata,
// SEO head, shell + fragment ids) + the page's main content HTML. Theme chrome (header/sidebar/footer) is
// deduplicated into content/_data/shells.json, CSS/JS into fragments.json. Same-site assets go to public/.
declare(strict_types=1);
require __DIR__ . '/../lib/util.php';
require __DIR__ . '/../lib/assets.php';
require __DIR__ . '/../lib/forms.php';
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
// --max-paginate N: do not follow /page/N/ above N (0 = off). Some themes (Houzez agency/agent pages) answer 200 for ANY page
// number with a "next" link, which makes the crawl endless; the skipped pages redirect to their base page.
$MAX_PAGINATE = (int)($a['max-paginate'] ?? 0);
if ($MAX_PAGINATE < 0) fail('--max-paginate must be 0 (off) or a positive number', 2);
const PAGINATED = '#^(.*/)page/(\d+)/?$#';
$crawlFile = $ws['root'] . '/migration/crawl.json';
$crawl = !empty($a['no-crawl']) ? read_json($crawlFile) : null;
$SAMPLE = is_sample_run($a, $crawl);
$origin = $survey['origin'];
$hosts = $survey['hosts'];
$inputUrl = str_starts_with($survey['input'], 'http') ? $survey['input'] : 'https://' . $survey['input'];
// example.com/blog redirecting to /blog/: the crawl root is /blog/, not / (only this case; a homepage that
// redirects elsewhere, e.g. / → /en/, keeps the root of the URL as typed)
$typedPath = parse_url($inputUrl, PHP_URL_PATH) ?: '/';
if (!str_ends_with($typedPath, '/') && parse_url($survey['homeUrl'] ?? '', PHP_URL_PATH) === "$typedPath/") $inputUrl = $survey['homeUrl'];
$basePath = base_path_of($inputUrl); // example.com/blog (no trailing slash) is the /blog/ subdirectory
$assets = new Assets($origin, $hosts, $ws['public'], 8, $basePath);
$formRegistry = new FormRegistry();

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
$addMeta = function (array $items, string $restBase) use (&$meta, $origin, $hosts) {
    foreach ($items as $it) {
        $p = !empty($it['link']) ? rest_record_path($it['link'], $origin, $hosts) : null;
        if ($p !== null && !(isset($meta[$p]) && ($meta[$p]['type'] ?? null) !== ($it['type'] ?? null))) $meta[$p] = $it + ['rest_base' => $restBase];
    }
};
$addMedia = function (array $list) use (&$mediaById, $assets, $origin, $hosts) { foreach ($list as $m) { $mediaById[$m['id']] = ['src' => site_path($m['source_url'], $origin, $hosts) ?? $m['source_url'], 'alt' => $m['alt_text'] ?? '']; $assets->collect(json_encode($m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $origin); } };
if ($survey['rest'] && !$SAMPLE) {
    $inSitemap = array_flip($survey['sitemapPaths'] ?? []);
    foreach ($survey['types'] as $t) {
        $n = $survey['counts'][$t['rest_base']] ?? null;
        if (!is_int($n) || $n <= 0 || is_private_type($t['slug'] ?? '')) continue;
        $items = $restAll("/wp/v2/{$t['rest_base']}", $itemFields);
        // a custom type none of whose records is in the sitemap is internal (its links answer 500)
        if (!in_array($t['slug'] ?? '', ['post', 'page'], true) && $inSitemap
            && !array_filter($items, fn($it) => !empty($it['link']) && isset($inSitemap[rest_record_path($it['link'], $origin, $hosts) ?? "\0"]))) {
            logmsg("REST {$t['rest_base']}: " . count($items) . ' skipped (not in the sitemap, not a public type)'); continue;
        }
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
if (!$crawl) {
    $SKIP = '#^/(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php|wp-signup\.php|wp-activate\.php|cgi-bin)|/(feed|trackback)/?$|/amp/?$#';
    $queue = []; $seen = []; $truncated = 0; $queries = []; $skippedPaginate = [];
    $enqueue = function (?string $p) use (&$queue, &$seen, &$truncated, &$skippedPaginate, $basePath, $SKIP, $assets, $MAX, $MAX_PAGINATE) {
        if (!$p || isset($seen[$p])) return;
        if (!str_starts_with($p, $basePath) || preg_match($SKIP, $p) || $assets->isAsset($p)) return;
        if ($MAX_PAGINATE && preg_match(PAGINATED, $p, $pm) && (int)$pm[2] > $MAX_PAGINATE) { $seen[$p] = true; $skippedPaginate[] = [$p, $pm[1]]; return; }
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
        if (!$listingPicks) {
            // no REST terms and no taxonomy sitemap (REST blocked, sitemaps for posts/pages only): take a listing linked from the
            // homepage or the content page — a category/tag/author archive first, else the posts page under a usual name
            $POSTS_PAGE = '#^/(blogs?|news|articles|insights|journal|posts|stories|updates|magazine)/?$#i';
            $linked = [];
            foreach (array_filter([$basePath, $contentPicks[0] ?? null]) as $p) {
                $res = http_get($origin . implode('/', array_map('rawurlencode', explode('/', $p))), ['tries' => 2]);
                $html = $res['ok'] ? $res['body'] : '';
                preg_match_all('/href=["\']([^"\'#?]+)["\']/', $html, $hm);
                foreach ($hm[1] as $h) {
                    $l = site_path(str_replace('&amp;', '&', $h), $origin, $hosts);
                    if ($l !== null && str_starts_with($l, $basePath) && $l !== $basePath && !$assets->isAsset($l) && !preg_match($SKIP, $l)) $linked[] = (str_ends_with($l, '/') || preg_match('/\.\w+$/', $l)) ? $l : "$l/";
                }
            }
            $found = array_values(array_filter(array_unique($linked), fn($l) => !in_array($l, $contentPicks, true)));
            $listingPicks = array_slice([...array_filter($found, $isListing), ...array_filter($found, fn($l) => preg_match($POSTS_PAGE, substr($l, strlen($basePath) - 1)))], 0, 2);
        }
        if (!$listingPicks && $contentPicks) $listingPicks[] = "{$basePath}page/2/";
        $crawl['sample'] = ['targets' => array_values(array_filter([$basePath, $contentPicks[0] ?? null, $listingPicks[0] ?? null])), 'references' => array_values(array_filter([$contentPicks[1] ?? null, $listingPicks[1] ?? null]))];
        logmsg('sample: ' . implode(' , ', $crawl['sample']['targets']) . ' (refs: ' . (implode(' , ', $crawl['sample']['references']) ?: 'none') . ')');
        foreach ([...$crawl['sample']['targets'], ...$crawl['sample']['references']] as $p) $enqueue($p);
    } else {
        $enqueue($basePath);
        // With a small --max-pages the first URLs queued are the ones exported, so take them round-robin across content types
        // (pages, properties, agencies, categories, …) instead of all pages first: a capped run then still covers every template.
        $typeGroups = [];
        foreach ($meta as $p => $m) $typeGroups[$m['rest_base']][] = $p;
        foreach (['categories', 'tags', 'authors'] as $k) $typeGroups["term:$k"] = array_map(fn($t) => site_path($t['link'], $origin, $hosts), $terms[$k]);
        $lists = array_values($typeGroups);
        for ($i = 0; array_filter($lists, fn($l) => $i < count($l)); $i++) foreach ($lists as $l) if ($i < count($l)) $enqueue($l[$i]);
        foreach ($survey['sitemapPaths'] ?? [] as $p) $enqueue($p);
        foreach ($survey['sitemapQueries'] ?? [] as $u) $enqueueQuery(query_path($u, $origin, $hosts));
    }
    @mkdir($ws['raw'], 0777, true);
    $done = 0; $nitroBypassed = 0;
    while ($queue) {
        $batch = $queue; $queue = [];
        foreach (array_chunk($batch, 60) as $chunk) {
            $urls = [];
            foreach ($chunk as $p) { $old = $queries[$p] ?? $p; $urls[$p] = $origin . implode('/', array_map('rawurlencode', explode('/', explode('?', $old)[0]))) . (str_contains($old, '?') ? '?' . explode('?', $old, 2)[1] : ''); }
            $res = http_many($urls, $CONC, 3);
            foreach ($chunk as $p) {
                $r = $res[$p]; $old = $queries[$p] ?? $p; $url = $urls[$p];
                if ($r['status'] === 0) { $crawl['failures'][] = [$old, !empty($r['redirect_loop']) ? 'redirect-loop' : 'error']; continue; }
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
                // NitroPack serves a rewritten page (lazy media, delayed scripts, device-specific CSS); ?nonitro=1 returns the original page
                // (wp2cf PR #81, not yet merged)
                if (preg_match('/\bNPRL\b|nitrocdn\.com/', $html)) {
                    $pu = $r['url'] . (str_contains($r['url'], '?') ? '&' : '?') . 'nonitro=1';
                    if (preg_match('/[?&]nonitro=[^&#]*/', $r['url'])) $pu = preg_replace('/([?&])nonitro=[^&#]*/', '$1nonitro=1', $r['url']);
                    $plain = http_get($pu, ['tries' => 2]);
                    $ph = $plain['ok'] && str_contains($plain['headers']['content-type'] ?? '', 'text/html') ? $plain['body'] : '';
                    if ($ph !== '' && !preg_match('/\bNPRL\b/', $ph)) { $html = $ph; $nitroBypassed++; }
                }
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
    if ($nitroBypassed) logmsg("NitroPack detected: fetched $nitroBypassed page(s) with ?nonitro=1 (original WordPress HTML, no lazy-load/delayed-script rewriting)");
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
    if ($skippedPaginate) {
        foreach ($skippedPaginate as [$p, $base]) $crawl['redirects'][] = [$p, $base, 301];
        logmsg("--max-paginate $MAX_PAGINATE: " . count($skippedPaginate) . ' deeper /page/N/ URLs not crawled, redirected to their base page');
    }
    if ($truncated) logmsg("WARNING: crawl stopped at --max-pages $MAX: $truncated more URLs were found and NOT exported — rerun with a higher --max-pages");
    write_json($crawlFile, $crawl);
}
$pagePaths = array_keys($crawl['pages']);
logmsg('crawl: ' . count($pagePaths) . ' pages (' . count($crawl['queries'] ?? []) . ' from query URLs), ' . count($crawl['redirects']) . ' redirects, ' . count($crawl['failures']) . ' failures');

// ---------- 3. Split every page into: head/foot fragments, theme shell, editable content ----------
$shells = []; $fragments = [];
// WordPress "where am I" state classes (menus, page lists, category lists) — differ per page, never part of the shell
const NAV_STATE_CLASS = '/^(current[-_](menu|page|post|cat|category|tag)[-_a-z]*|aria-current)$/';
const SEO_SEL = 'head title, head meta[name=description], head meta[name=robots], head meta[name^="twitter:"], head meta[property^="og:"], head meta[property^="article:"], head link[rel=canonical], head link[rel=alternate][hreflang], head link[rel=prev], head link[rel=next], script[type="application/ld+json"]';
const HEAD_KEEP = 'link[rel=stylesheet], link[rel=preload], link[rel=preconnect], link[rel=dns-prefetch], link[rel=icon], link[rel="shortcut icon"], link[rel=apple-touch-icon], link[rel=modulepreload], style, script, noscript, meta[name=viewport], meta[name=theme-color], ' . HEAD_KEEP_META;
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
// URL a page had on the old site (base for its relative asset references)
$urlOfPage = fn(string $p): string => $origin . implode('/', array_map('rawurlencode', explode('/', explode('?', $queryOld[$p] ?? $p)[0])));
$readRaw = fn(string $p): string => $hideNoscript($assets->rewriteConcat(denitro((string)file_get_contents($ws['raw'] . '/' . $crawl['pages'][$p])), $urlOfPage($p)));

$frag = function (string $html) use (&$fragments, $hosts, $assets, &$restoreNoscript): ?string {
    $h = trim(relativize($restoreNoscript($html), $hosts));
    if ($h === '') return null;
    $id = hash36($h);
    $fragments[$id] ??= $h;
    $assets->collect($h);
    return $id;
};

/** Parse + clean one page; pull SEO tags and CSS/JS out of the DOM. Deterministic (same input → same DOM). */
$prepare = function (string $p) use ($readRaw, $meta, $queryOld, $origin, $hosts, $resolveQuery, $frag, &$noscripts, $formRegistry): array {
    $doc = dom($readRaw($p));
    foreach (qsa($doc, STRIP_SEL) as $n) $n->remove();
    $forms = [];
    $convertedHere = false;
    $scriptText = implode("\n", array_map(fn($x) => $x->textContent, qsa($doc, 'script')));
    foreach (qsa($doc, 'form') as $f) {
        $kind = ($f->matches('.search-form, [role=search]') || qsa($f, 'input[name=s]')) ? 'search' : ($f->matches('.comment-form, #commentform') ? 'comment' : 'form');
        if ($kind === 'comment') { ($f->closest('#respond, .comment-respond') ?? $f)->remove(); continue; }
        if ($kind === 'form') { // before the hidden inputs go: adapters read form ids from them (wp2cf PR #86, not yet merged)
            $res = analyze_form($f, ['hosts' => $hosts, 'scriptText' => $scriptText]);
            $formRegistry->add($res, $p);
            if ($res['status'] === 'converted' || $res['status'] === 'partial') { apply_conversion($f, $res); $convertedHere = true; }
        }
        if ($kind !== 'search') foreach (qsa($f, 'input[type=hidden]:not([data-wp2cf-keep])') as $h) $h->remove(); // nonces/post ids: useless statically, break dedupe
        $forms[] = $kind . ':' . substr($f->getAttribute('id') ?: ($f->getAttribute('class') ?: ($f->getAttribute('action') ?: '')), 0, 60);
        $f->setAttribute('data-wp2cf-form', $kind);
    }
    if ($convertedHere && $doc->body) { $sc = $doc->createElement('script'); $sc->setAttribute('src', FORM_SCRIPT); $sc->setAttribute('defer', ''); $doc->body->appendChild($sc); }
    // links like ?query-9-page=2 would serve the base page on a static host → point them at the exported page
    $pageUrl = $origin . implode('/', array_map('rawurlencode', explode('/', explode('?', $queryOld[$p] ?? $p)[0])));
    foreach (qsa($doc, 'a[href*="?"]') as $el) {
        $href = $el->getAttribute('href');
        $q = query_path(str_replace('&amp;', '&', $href), $pageUrl, $hosts);
        $t = $q ? $resolveQuery($q['from']) : null;
        if ($t) { $r = resolve_url($href, $pageUrl); $el->setAttribute('href', $t . (isset($r['fragment']) ? '#' . $r['fragment'] : '')); }
    }
    foreach (qsa($doc, '[data-nonce], [data-wp-nonce]') as $n) { $n->removeAttribute('data-nonce'); $n->removeAttribute('data-wp-nonce'); }
    $seo = implode("\n", array_map(fn($e) => outer_html($e), qsa($doc, SEO_SEL)));
    $title = trim(qs($doc, 'head title')?->textContent ?? '');
    foreach (qsa($doc, SEO_SEL) as $n) $n->remove();
    // drop by src (external) or by id + opening code (inline) — never by a word buried in a config object
    // (e.g. a theme's settings JSON mentioning "recaptcha" must survive, the theme JS needs it)
    $keep = function (Dom\Element $el) use ($frag): ?string {
        if ($el->localName === 'script') {
            if (should_drop_script($el->getAttribute('src') ?: null, (string)($el->getAttribute('id') ?? ''), $el->textContent)) return null;
        }
        return $frag(outer_html($el));
    };
    $head = [];
    if ($doc->head) foreach (child_elements($doc->head) as $c) if ($c->matches(HEAD_KEEP)) { $id = $keep($c); if ($id) $head[] = $id; }
    // scripts/styles in <body> become foot fragments (order kept); removed from the DOM so shells stay clean
    $foot = [];
    foreach (qsa($doc, 'body script, body style, body link[rel=stylesheet]') as $el) {
        if ($el->matches('script[type="application/ld+json"]')) continue;
        $id = $keep($el); if ($id) $foot[] = $id;
        $el->remove();
    }
    // <noscript> that only holds stylesheet links (WP Rocket/Bricks async-CSS fallback): the same sheets are already foot
    // fragments, and the list differs per page, so it would split the shell
    foreach (qsa($doc, 'body template[data-wp2cf-ns]') as $t) {
        $raw = $noscripts[$t->getAttribute('data-wp2cf-ns')] ?? '';
        $inner = preg_replace('#^<noscript\b[^>]*>|</noscript>$#i', '', $raw);
        if (preg_match('/^\s*(<link\b[^>]*>\s*)+$/i', $inner)) $t->remove();
    }
    $m = $meta[$p] ?? null;
    $pageTitle = ($m ? text_of($m['title']['rendered'] ?? '') : '') ?: trim(qs($doc, 'h1')?->textContent ?? '');
    return ['doc' => $doc, 'seo' => $seo, 'title' => $title, 'head' => $head, 'foot' => $foot, 'forms' => $forms, 'pageTitle' => $pageTitle,
        'pagePath' => array_values(array_filter([$p, $queryOld[$p] ?? null])),
        'bodyClass' => trim(preg_replace('/\s+/', ' ', $doc->body?->getAttribute('class') ?? '')), 'lang' => $doc->documentElement?->getAttribute('lang') ?: null,
        'htmlAttrs' => attrs_of($doc->documentElement), 'bodyAttrs' => attrs_of($doc->body, ['class'])];
};

/** All attributes of <html>/<body> (dir="rtl", class="no-js", data-theme…) as an ordered map; null when none. */
function attrs_of(?Dom\Element $e, array $skip = []): ?array {
    if (!$e) return null;
    $a = [];
    foreach ($e->attributes as $at) $a[$at->name] = $at->value;
    foreach ($skip as $k) unset($a[$k]);
    if (isset($a['class'])) $a['class'] = trim(preg_replace('/\s+/', ' ', $a['class']));
    return $a ?: null;
}

// Class tokens naming the page being rendered (body_class/post_class/term/author archives): zeroed in the shell.
const PAGE_ID_CLASS = '/^(postid|page-id|parent-pageid|post|term|category|tag|author|attachmentid|attachment-id|cat|taxonomy-id|archive-id)-\d+$/';
// Stable numeric ids of theme/menu/widget items: identical on every page, only ignored when comparing pages.
const ITEM_ID_CLASS = '/^(menu-item|page-item|cat-item|tag-item|comment|wp-image|wp-att|widget|elementor-element|elementor|elementor-column)-\d+$/';
// Page-state classes that only exist on some pages (never in the shell, nor in comparisons)
const STATE_CLASS = '/^(logged-in|admin-bar|customize-support|no-customize-support|wp-singular|paged|paged-\d+|single-paged-\d+|page-paged-\d+|archive-paged-\d+|search-results|search-no-results|error404|hentry|status-[a-z]+|sticky)$/';
// Placeholder for "this page's own path" in a form action; build swaps in the current permalink.
const SELF_ACTION = '/__wp2cf-self__';

/** Normalize one class="…" value. mode 'shell': only page-specific tokens zeroed. mode 'compare': also item ids and state. */
function norm_class(string $c, string $mode = 'shell'): string {
    $out = [];
    foreach (preg_split('/\s+/', $c, -1, PREG_SPLIT_NO_EMPTY) as $t) {
        if (preg_match(NAV_STATE_CLASS, $t)) continue;
        if ($mode === 'compare' && preg_match(STATE_CLASS, $t)) continue;
        if (preg_match(PAGE_ID_CLASS, $t)) $out[] = preg_replace('/\d+$/', '0', $t);
        elseif ($mode === 'compare' && preg_match(ITEM_ID_CLASS, $t)) $out[] = preg_replace('/\d+$/', '0', $t);
        else $out[] = $t;
    }
    return implode(' ', $out);
}
// pagePath: the exported path, or [path, original ?query URL] for pages that came from a query alias
function is_own_path(string $v, array|string $pagePath): bool {
    if ($v === '') return true;
    foreach ((array)$pagePath as $x) {
        $x = $x === null ? '' : preg_replace('#^https?://[^/]+#', '', $x);
        if ($x === '') continue;
        if ($v === $x || $v === preg_replace('#/$#', '', $x) || (preg_match('/^[?#&]/', substr($v, strlen($x))) && str_starts_with($v, $x))) return true;
    }
    return false;
}
/** Undo WP Rocket LazyLoad: <img src="data:image/svg+xml…" data-lazy-src="X"><noscript><img src="X"></noscript> → <img src="X">.
 *  Pages WP Rocket has not optimized yet carry the plain <img>, so both must hash the same. */
function unlazy(string $html): string {
    return preg_replace_callback('#<img\b[^>]*\sdata-lazy-src\s*=[^>]*>(\s*<noscript>[\s\S]*?</noscript>)?#i', function ($mm) {
        $whole = $mm[0];
        $tag = substr($whole, 0, strpos($whole, '>') + 1); // the placeholder <img>; its <noscript> twin is dropped
        $val = function (string $n) use ($tag): ?string {
            if (!preg_match('/\sdata-lazy-' . $n . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $m, PREG_UNMATCHED_AS_NULL)) return null;
            return $m[1] ?? $m[2];
        };
        $src = $val('src');
        if ($src === null || $src === '') return $whole;
        // swap values in place so the attribute order matches a page WP Rocket never touched
        $t = preg_replace_callback('/\ssrc\s*=\s*("[^"]*"|\'[^\']*\')/i', fn() => " src=\"$src\"", $tag, 1);
        foreach (['srcset', 'sizes'] as $n) {
            $v = $val($n);
            if ($v !== null && $v !== '') $t = preg_replace_callback('/\s' . $n . '\s*=\s*("[^"]*"|\'[^\']*\')/i', fn() => " $n=\"$v\"", $t, 1);
        }
        return preg_replace('/\sdata-lazy-(src|srcset|sizes)\s*=\s*("[^"]*"|\'[^\']*\')/i', '', $t);
    }, $html);
}

/** Remove page-specific noise so the same theme chrome hashes the same on every page.
 *  mode 'shell' (stored/hashed shells) or 'compare' (is this the same element on two pages?). $keepIds: keep Bricks element ids
 *  (stored shells keep the real ids, because Bricks' saved CSS targets #brxe-xxxxxx; they are renumbered only to HASH a shell). */
$normalize = function (string $html, ?string $title, string $mode = 'shell', array|string $pagePath = '', bool $keepIds = false) use ($hosts, &$restoreNoscript): string {
    $n = 0;
    $out = unlazy(relativize($restoreNoscript($html), $hosts)); // noscript twins of lazy images are visible to unlazy()
    $out = preg_replace('/\s+aria-current="page"/', '', $out);
    $out = preg_replace('/\s+data-rocket-location-hash="[^"]*"/', '', $out);                      // WP Rocket: only on pages it has processed
    $out = preg_replace_callback('/\bid="brxe-[0-9a-f]{6}"/', function ($m) use (&$n, $keepIds) { return $keepIds ? $m[0] : 'id="brxe-' . ($n++) . '"'; }, $out); // Bricks element ids
    $out = preg_replace('/\bgf_browser_\w+/', 'gf_browser_chrome', $out);                           // Gravity Forms: class follows the crawler's UA/page
    $out = preg_replace_callback('/class="([^"]*)"/', fn($m) => 'class="' . norm_class($m[1], $mode) . '"', $out);
    if ($pagePath) // <form action> pointing at the page itself (Gravity Forms in header/footer): same chrome on every page
        $out = preg_replace_callback('/<form\b[^>]*>/i', fn($m) => str_contains($m[0], 'data-wp2cf-form="search"') ? $m[0] // a search form's action is the search endpoint, not the page
            : preg_replace_callback('/(\saction=)"([^"]*)"/i', fn($a) => is_own_path($a[2], $pagePath) ? $a[1] . '"' . SELF_ACTION . '"' : $a[0], $m[0], 1), $out);
    if ($mode === 'shell') $out = rtrim(preg_replace_callback('/>[ \t\n\r\f\v]+</', fn($w) => str_contains($w[0], "\n") ? ">\n<" : '> <', $out), " \t\n\r\f\v"); // whitespace left where per-page nodes were removed
    if ($title && mb_strlen($title) > 3) {
        // a menu link to this very page often has the page title as its text: that is chrome, not the title slot
        $kept = [];
        if ($pagePath) $out = preg_replace_callback('/(<a\b[^>]*?\shref=")([^"#?]*)("[^>]*>)([^<>]+)(?=<\/a>)/i', function ($m) use ($title, $pagePath, &$kept) {
            if (($m[4] === $title || $m[4] === esc_html($title)) && is_own_path($m[2], $pagePath)) { $kept[] = $m[4]; return $m[1] . $m[2] . $m[3] . '@@WP2CF-KEEP' . (count($kept) - 1) . '@@'; }
            return $m[0];
        }, $out);
        $vs = array_unique([$title, esc_html($title), str_replace('"', '&quot;', esc_html($title)), str_replace(["'", '–'], ['&#8217;', '&#8211;'], $title), str_replace(["'", '–'], ['&#8217;', '&#8211;'], esc_html($title))]);
        foreach ($vs as $v) $out = str_replace(">$v<", '><!--WP2CF-TITLE--><', $out);
        $out = preg_replace_callback('/@@WP2CF-KEEP(\d+)@@/', fn($m) => $kept[(int)$m[1]], $out);
    }
    return $out;
};

function kids(Dom\Element $e): array { return child_elements($e); }
function own_text(Dom\Element $e): string { $t = ''; foreach ($e->childNodes as $n) if ($n->nodeType === XML_TEXT_NODE) $t .= $n->data; return trim(preg_replace('/\s+/', ' ', $t)); }
function attrs_json(Dom\Element $e, string $pagePath_unused = ''): string { $o = []; foreach ($e->attributes as $at) $o[$at->name] = $at->value; return json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
/** Attributes of an element as compared between pages: state/item-id class tokens dropped, a form's own-path action unified. */
function attrs_cmp(Dom\Element $e, array|string $pagePath): array {
    $o = [];
    foreach ($e->attributes as $at) $o[$at->name] = $at->value;
    if (isset($o['class'])) $o['class'] = norm_class($o['class'], 'compare');
    if ($e->localName === 'form' && ($o['data-wp2cf-form'] ?? '') !== 'search' && isset($o['action']) && is_own_path($o['action'], $pagePath)) $o['action'] = SELF_ACTION;
    return $o;
}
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
    $html = fn(Dom\Element $e) => $e->localName === 'body' ? $e->innerHTML : outer_html($e);
    if ($normalize($html($a), $A['pageTitle'], 'compare', $A['pagePath']) === $normalize($html($b), $B['pageTitle'], 'compare', $B['pagePath'])) return;
    $top = count($pth) === 0; // <body>: its class is stored per page, so don't let it count as a difference
    if (!$top && (own_text($a) !== own_text($b) || $normalize(json_encode(attrs_cmp($a, $A['pagePath']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $A['pageTitle'], 'compare') !== $normalize(json_encode(attrs_cmp($b, $B['pagePath']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $B['pageTitle'], 'compare'))) { $out[] = $pth; return; }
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
$slotPaths = []; // template key => [paths] when the content is spread over the page wrapper (multi-slot shell, wp2cf #49)
const MAX_SLOTS = 4;
foreach ($groups as $k => $ps) {
    if (count($ps) < 2) { $rootPath[$k] = null; continue; }
    $picks = array_values(array_unique([$ps[0], $ps[intdiv(count($ps), 2)], $ps[count($ps) - 1]]));
    $S = array_map($prepare, $picks);
    $diffs = [];
    for ($i = 1; $i < count($S); $i++) $diffPaths($S[0], $S[0]['doc']->body, $S[$i], $S[$i]['doc']->body, [], $diffs);
    $single = $diffs ? $lca($diffs) : null;
    $rootPath[$k] = $single;
    // The differing part sits in several places under one wrapper (twentynineteen: featured image + title inside header#masthead,
    // article in #content → LCA = #page): one content root would swallow header, menu and footer into every page. Only when
    // that single root leaves a shell under 10% of the page, and splitting gives one 4x bigger (and over 20%), use one slot per branch instead.
    if ($single) {
        $d0 = $S[0]['doc'];
        $len = fn(Dom\Element $n) => mb_strlen(outer_html($n));
        $total = mb_strlen($d0->body->innerHTML);
        $node = $nodeAt($d0, $single);
        $singleShell = $node ? $total - $len($node) : $total;
        $cand = $singleShell < $total * 0.1 ? split_slots($diffs, count($single)) : null;
        $nodes = $cand ? array_map(fn($x) => $nodeAt($d0, $x), $cand) : null;
        if ($nodes && count($nodes) > 1 && count($nodes) <= MAX_SLOTS && !in_array(null, $nodes, true)) {
            $multiShell = $total - array_sum(array_map($len, $nodes));
            if ($multiShell > 4 * $singleShell && $multiShell > $total * 0.2) $slotPaths[$k] = $cand;
        }
    }
}

$refs = array_flip($crawl['sample']['references'] ?? []);
$pages = [];
foreach ($groups as $k => $ps) {
    foreach ($ps as $p) {
        if (isset($refs[$p])) continue; // sample references only helped find the shell
        $P = $prepare($p);
        $doc = $P['doc'];
        $rp = $rootPath[$k];
        $sp = $slotPaths[$k] ?? null;
        $slotNodes = $sp ? array_map(fn($x) => $nodeAt($doc, $x), $sp) : null;
        if ($slotNodes && in_array(null, $slotNodes, true)) $slotNodes = null; // this page lacks a slot: single-root fallback
        if ($slotNodes) {
            $all = qsa($doc->body, '*');
            $order = function (Dom\Element $n) use ($all): int { foreach ($all as $i => $e) if ($e->isSameNode($n)) return $i; return -1; };
            usort($slotNodes, fn($x, $y) => $order($x) <=> $order($y));
            $slots = array_map(fn($n) => outer_html($n), $slotNodes);
            foreach ($slotNodes as $n) $n->replaceWith($doc->createComment('WP2CF-CONTENT'));
            $parts = explode('<!--WP2CF-CONTENT-->', $normalize($doc->body->innerHTML, $P['pageTitle'], 'shell', $P['pagePath']));
            $shellId = hash36(implode(SLOT_MARK, $parts));
            if (!isset($shells[$shellId])) {
                $keep = explode('<!--WP2CF-CONTENT-->', $normalize($doc->body->innerHTML, $P['pageTitle'], 'shell', $P['pagePath'], true)); // original element ids
                // before/after stay empty: a template that predates slots renders no chrome rather than a wrong page.
                // main = slot that gets a body without slots (404); the first one on a tie
                $main = 0; foreach ($slots as $i => $sl) if (mb_strlen($sl) > mb_strlen($slots[$main])) $main = $i;
                $shells[$shellId] = ['before' => '', 'after' => '', 'parts' => count($keep) === count($parts) ? $keep : $parts, 'main' => $main, 'sample' => $p];
                $assets->collect(implode('', $parts), $urlOfPage($p));
            }
            $body = relativize(implode(SLOT_MARK, $slots), $hosts);
            $assets->collect($body, $urlOfPage($p));
            unset($P['doc']);
            $pages[$p] = $P + ['body' => $body, 'shellId' => $shellId];
            continue;
        }
        $node = $rp ? $nodeAt($doc, $rp) : null;
        if (!$node) $node = $mainFallback($doc);
        $shellId = null;
        if ($node->isSameNode($doc->body)) {
            $body = $doc->body->innerHTML;
        } else {
            $body = outer_html($node);
            $node->replaceWith($doc->createComment('WP2CF-CONTENT'));
            $parts = explode('<!--WP2CF-CONTENT-->', $normalize($doc->body->innerHTML, $P['pageTitle'], 'shell', $P['pagePath']), 2);
            $before = $parts[0]; $after = $parts[1] ?? '';
            $shellId = hash36($before . $after);
            if (!isset($shells[$shellId])) {
                $kp = explode('<!--WP2CF-CONTENT-->', $normalize($doc->body->innerHTML, $P['pageTitle'], 'shell', $P['pagePath'], true), 2); // original element ids
                $shells[$shellId] = ['before' => $kp[0], 'after' => $kp[1] ?? '', 'sample' => $p]; $assets->collect($kp[0] . ($kp[1] ?? ''), $urlOfPage($p));
            }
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
$toOrigin = function (string $html) use ($crawl, $assets, $migrated, $origin, $hosts): string {
    if (empty($crawl['sample'])) return $html;
    return sample_links_to_origin($html, $origin, $hosts, fn(string $d) => $assets->isAsset($d) || isset($migrated[rtrim($d, '/') ?: '/']));
};
foreach ($shells as &$sh) {
    $sh['before'] = $toOrigin($restoreNoscript($sh['before'])); $sh['after'] = $toOrigin($restoreNoscript($sh['after']));
    if (isset($sh['parts'])) $sh['parts'] = array_map(fn($x) => $toOrigin($restoreNoscript($x)), $sh['parts']);
}
unset($sh);
foreach ($pages as &$c) { $c['body'] = $toOrigin($restoreNoscript($c['body'])); $c['seo'] = $restoreNoscript($c['seo']); }
unset($c);
foreach ($shells as $sh) $assets->collect($sh['before'] . $sh['after'] . implode('', $sh['parts'] ?? []), $urlOfPage($sh['sample'] ?? '/')); // noscript contents (e.g. <img> fallbacks) were hidden while collecting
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
        'kind' => $m ? $m['type'] : kind_of($c['bodyClass']),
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
        'htmlAttrs' => $c['htmlAttrs'],
        'bodyAttrs' => $c['bodyAttrs'],
        'htmlAttrs' => $c['htmlAttrs'],
        'bodyAttrs' => $c['bodyAttrs'],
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
write_json($ws['root'] . '/migration/forms.json', $formRegistry->toJson());
write_json($ws['data'] . '/site.json', ['name' => $survey['name'], 'description' => $survey['description'], 'origin' => $origin, 'lang' => $survey['lang'], 'basePath' => $basePath, 'exportedAt' => gmdate('c')]);
usort($index, fn($x, $y) => strcmp($x['permalink'], $y['permalink']));
write_json($ws['root'] . '/migration/index.json', $index);
write_json($ws['root'] . '/migration/redirects.json', $crawl['redirects']);
write_json($ws['root'] . '/migration/failures.json', $crawl['failures']);

// ---------- 5. Assets ----------
logmsg('downloading assets (' . count($assets->queue) . ' queued)…');
$assets->flush();
write_json($ws['root'] . '/migration/assets.json', ['summary' => $assets->summary(), 'problems' => $assets->problems()]);

// ---------- 5b. Root files (robots.txt, favicon, ads.txt, …) ----------
// These live at the site root and are usually not linked from any page, so the asset collector never sees them.
// Losing robots.txt at go-live drops the owner's crawl rules; /favicon.ico is requested directly by browsers.
$rootFiles = [];
$copyRoot = function (string $p, ?callable $transform = null) use ($ws, $origin, &$rootFiles): void {
    $dest = $ws['public'] . $p;
    if (is_file($dest)) { $rootFiles[] = $p; return; } // keep a file the agent added by hand
    $r = http_get($origin . $p, ['tries' => 2]);
    if (!$r['ok'] || strlen($r['body']) > MAX_FILE) return; // leave it out if the old site does not serve it
    write_file($dest, $transform ? $transform($r['body']) : $r['body']);
    $rootFiles[] = $p;
};
// robots.txt: keep the crawl rules, repoint any Sitemap: lines at the new single sitemap on the same host.
$copyRoot('/robots.txt', fn(string $txt) => rtrim(preg_replace('/\n{3,}/', "\n\n", preg_replace('/^sitemap:\s*\S+\s*$/im', '', $txt))) . "\nSitemap: $origin/sitemap.xml\n");
foreach (['/favicon.ico', '/ads.txt', '/app-ads.txt', '/.well-known/security.txt'] as $p) $copyRoot($p);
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
    'forms' => $formRegistry->toJson()['counts'],
    'rootFiles' => $rootFiles,
];
write_json($ws['root'] . '/migration/export.json', $result);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
