<?php
// Step 1 — survey a public WordPress site. Usage: php survey.php <url> --out <workspace>
// Writes migration/survey.json: REST availability, counts, post types, permalinks, theme/plugins, sitemaps, risks.
declare(strict_types=1);
require __DIR__ . '/../lib/util.php';

$a = cli_args();
$input = $a['_'][0] ?? null;
if (!$input || empty($a['out'])) fail('usage: survey.php <url> --out <dir>', 2);
// exit codes: 0 = WordPress, surveyed · 3 = not WordPress (report printed, nothing else done) · 1 = homepage unreachable
$ws = workspace($a['out']);

$home = http_get(str_starts_with($input, 'http') ? $input : "https://$input", ['tries' => 2]);
if ($home['status'] === 0) fail("homepage unreachable: {$home['error']}");
if (!$home['ok']) fail("homepage HTTP {$home['status']}");
$u = parse_url($home['url']);
$origin = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : ''); // after redirects
$hosts = site_hosts($origin);
$html = $home['body'];
$doc = dom($html);

$apiLink = qs($doc, 'link[rel="https://api.w.org/"]')?->getAttribute('href');
$rest = null; $restRoot = null;
foreach (array_unique(array_filter([$apiLink, "$origin/wp-json/", "$origin/?rest_route=/"])) as $c) {
    try { [$d] = http_json($c, 2); if (is_array($d) && isset($d['namespaces'])) { $rest = $c; $restRoot = $d; break; } } catch (Throwable) {}
}

// ---------- Is this WordPress? Checked before anything else; a non-WordPress site stops here ----------
$wpCheck = (function () use ($home, $html, $doc, $origin, $hosts, $rest, $restRoot, $apiLink): array {
    $h = $home['headers'];
    $gen = (string)(qs($doc, 'meta[name=generator]')?->getAttribute('content') ?? '');
    $sameSite = function (string $re) use ($html, $origin, $hosts): bool { // asset paths on this site (not hotlinked)
        preg_match_all('#(?:src|href)=["\']([^"\']*' . $re . '[^"\']*)["\']#i', $html, $m);
        foreach ($m[1] as $u) if (site_path($u, $origin, $hosts) !== null) return true;
        return false;
    };
    $signals = [
        // strong: any one of these is enough
        ['WordPress REST API (wp/v2) answers', 'strong', $rest !== null && in_array('wp/v2', $restRoot['namespaces'] ?? [], true)],
        ['<meta name="generator"> says WordPress', 'strong', (bool)preg_match('/^WordPress\b/i', $gen)],
        ['REST discovery link (rel="https://api.w.org/") in HTML or Link header', 'strong', $apiLink !== null || str_contains($h['link'] ?? '', 'api.w.org')],
        // medium: two are needed
        ['/wp-content/ assets served from this site', 'medium', $sameSite('/wp-content/')],
        ['/wp-includes/ assets served from this site', 'medium', $sameSite('/wp-includes/')],
        ['RSD / xmlrpc.php link or X-Pingback header', 'medium', (bool)preg_match('#xmlrpc\.php#i', $html) || isset($h['x-pingback'])],
        ['WordPress emoji / block library scripts', 'medium', (bool)preg_match('#wp-emoji-release|wp-block-library|wpemojiSettings#', $html)],
    ];
    $strong = array_filter($signals, fn($s) => $s[1] === 'strong' && $s[2]);
    $medium = array_filter($signals, fn($s) => $s[1] === 'medium' && $s[2]);
    $isWp = $strong || count($medium) >= 2;
    // what else it may be (markers only, for the report)
    $hints = [];
    foreach ([
        'Shopify' => '#cdn\.shopify\.com|Shopify\.theme#', 'Wix' => '#static\.wixstatic\.com|wix-code#', 'Squarespace' => '#static1\.squarespace\.com|Squarespace#',
        'Webflow' => '#data-wf-site|webflow\.js|assets\.website-files\.com#', 'Drupal' => '#/sites/default/files/|Drupal\.settings|drupal\.js#',
        'Joomla' => '#/media/jui/|/media/system/js/|content="Joomla#', 'Ghost' => '#ghost-(?:url|portal)|content="Ghost#', 'Next.js' => '#__NEXT_DATA__|/_next/static/#',
        'Nuxt' => '#__NUXT__|/_nuxt/#', 'Gatsby' => '#___gatsby#', 'Astro' => '#/_astro/#', 'Hugo' => '#content="Hugo#', 'Jekyll' => '#content="Jekyll#',
        'Magento' => '#/static/version\d+/frontend/|mage/cookies|"Magento_\w+/js/#', 'PrestaShop' => '#var prestashop\b|/modules/ps_\w+/#', 'HubSpot CMS' => '#/_hcms/|hubspotusercontent|hs-sites\.com#', 'Framer' => '#framerusercontent\.com#',
    ] as $name => $re) if (preg_match($re, $html)) $hints[] = $name;
    if ($gen !== '' && !preg_match('/^WordPress\b/i', $gen)) array_unshift($hints, "generator: $gen");
    return [
        'isWordPress' => $isWp,
        'rule' => 'WordPress if at least 1 strong signal or 2 medium signals',
        'signals' => array_map(fn($s) => ['signal' => $s[0], 'weight' => $s[1], 'found' => $s[2]], $signals),
        'otherPlatformHints' => array_values(array_unique($hints)),
        'server' => $h['server'] ?? null, 'poweredBy' => $h['x-powered-by'] ?? null,
        'finalUrl' => $home['url'], 'status' => $home['status'],
    ];
})();
if ($wpCheck['isWordPress']) logmsg('WordPress detected: ' . implode('; ', array_column(array_filter($wpCheck['signals'], fn($s) => $s['found']), 'signal')));
else {
    write_json($ws['survey'], ['input' => $input, 'homeUrl' => $home['url'], 'origin' => $origin, 'surveyedAt' => gmdate('c'), 'isWordPress' => false, 'wordpressCheck' => $wpCheck]);
    $line = fn($s) => sprintf('  [%s] %-6s %s', $s['found'] ? 'x' : ' ', $s['weight'], $s['signal']);
    fwrite(STDERR, implode("\n", [
        '', "wp2cf: $origin is NOT a WordPress site — nothing was migrated.", '',
        "  URL checked : {$home['url']} (HTTP {$home['status']})",
        '  Rule        : ' . $wpCheck['rule'], '  Signals     :',
        ...array_map($line, $wpCheck['signals']),
        '  Looks like  : ' . ($wpCheck['otherPlatformHints'] ? implode(', ', $wpCheck['otherPlatformHints']) : 'no known platform marker'),
        '  Server      : ' . ($wpCheck['server'] ?? '-') . ($wpCheck['poweredBy'] ? " / {$wpCheck['poweredBy']}" : ''),
        "  Report      : {$ws['survey']}", '',
        'wp2cf only migrates WordPress sites. If this is WordPress behind a proxy or with these markers removed,',
        'check that the homepage HTML or /wp-json/ is reachable without login.', '',
    ]) . "\n");
    echo json_encode(['isWordPress' => false, 'wordpressCheck' => $wpCheck], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(3);
}

$restUrl = function (string $route, string $q = '') use ($rest, $origin): ?string {
    if (!$rest) return null;
    if (str_contains($rest, 'rest_route=')) return "$origin/?rest_route=$route" . ($q ? "&$q" : '');
    return rtrim($rest, '/') . $route . ($q ? "?$q" : '');
};
$total = function (string $route) use ($restUrl) {
    $r = http_get($restUrl($route, 'per_page=1'), ['accept' => 'application/json']);
    if (!$r['ok']) return ['error' => $r['status']];
    return isset($r['headers']['x-wp-total']) ? (int)$r['headers']['x-wp-total'] : -1;
};

$counts = []; $types = [];
if ($rest) {
    try {
        [$d] = http_json($restUrl('/wp/v2/types'));
        foreach ($d as $t) if ($t['slug'] !== 'attachment' && !is_private_type($t['slug']))
            $types[] = ['slug' => $t['slug'], 'rest_base' => $t['rest_base'], 'name' => $t['name'], 'hierarchical' => $t['hierarchical'] ?? false];
    } catch (Throwable) { $types = [['slug' => 'post', 'rest_base' => 'posts'], ['slug' => 'page', 'rest_base' => 'pages']]; }
    foreach ($types as $t) $counts[$t['rest_base']] = $total("/wp/v2/{$t['rest_base']}");
    foreach (['categories', 'tags', 'users', 'media', 'comments'] as $r) $counts[$r] = $total("/wp/v2/$r");
}

// Sitemaps (recursive)
$sitemapUrls = []; $sitemapQueries = []; $sitemapFiles = []; $seenSm = []; $sitemapSource = null;
$robots = http_get("$origin/robots.txt", ['tries' => 2]);
preg_match_all('/^sitemap:\s*(\S+)/im', $robots['body'], $m);
$smRoots = array_merge($m[1], ["$origin/wp-sitemap.xml", "$origin/sitemap_index.xml", "$origin/sitemap.xml"]);
$walk = function (string $url, int $depth = 0) use (&$walk, &$seenSm, &$sitemapSource, &$sitemapFiles, &$sitemapUrls, &$sitemapQueries, $origin, $hosts) {
    if (isset($seenSm[$url]) || $depth > 3) return;
    $seenSm[$url] = true;
    $r = http_get($url, ['tries' => 2]);
    if (!$r['ok'] || !preg_match('/<(urlset|sitemapindex)/', $r['body'])) return;
    if ($r['url'] !== $url) { if (isset($seenSm[$r['url']])) return; $seenSm[$r['url']] = true; } // /wp-sitemap.xml and /sitemap.xml may both 301 to the same index: walk it once
    $sitemapSource ??= $url; $sitemapFiles[$url] = true;
    preg_match_all('/<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]]+?)\s*(?:\]\]>)?\s*<\/loc>/', $r['body'], $mm);
    $locs = array_map(fn($l) => str_replace('&amp;', '&', $l), $mm[1]);
    if (str_contains($r['body'], '<sitemapindex')) foreach ($locs as $l) $walk($l, $depth + 1);
    else foreach ($locs as $l) {
        if ($q = query_path($l, $origin, $hosts)) $sitemapQueries[$q['from']] = true;
        elseif ($p = site_path($l, $origin, $hosts)) $sitemapUrls[$p] = true;
    }
};
foreach ($smRoots as $s) $walk($s); // robots.txt may list only one sub-sitemap; wp-sitemap.xml / Yoast's index has the rest

$bodyClass = qs($doc, 'body')?->getAttribute('class') ?? '';
$frontPageId = preg_match('/\bpage-id-(\d+)\b/', $bodyClass, $mm) ? (int)$mm[1] : null;

$samplePost = null;
if ($rest) { try { [$d] = http_json($restUrl('/wp/v2/posts', 'per_page=1&_fields=link')); $samplePost = $d[0]['link'] ?? null; } catch (Throwable) {} }

// ---- Sample extra pages: some plugins only load assets/forms on subpages ----
const SAMPLE_KEY = '/contact|lien-he|quiz|test|shop|cart|checkout|booking|form|survey|login|account/i';
$hrefOf = function (string $u) use ($origin): ?string { // like new URL(u, origin).href
    $p = resolve_url($u, $origin);
    return $p ? $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . $p['path'] . (isset($p['query']) ? '?' . $p['query'] : '') : null;
};
$sampleUrls = []; // url => why
$addSample = function (?string $u, string $why) use (&$sampleUrls, $hrefOf, $hosts, $home): void {
    if (!$u || count($sampleUrls) >= 8) return;
    $h = $hrefOf($u);
    if ($h !== null && in_array(parse_url($h, PHP_URL_HOST), $hosts, true) && $h !== $home['url']) $sampleUrls[$h] = $why;
};
$addSample($samplePost, 'recent-post');
$pageLinks = [];
if ($rest) { try { [$d] = http_json($restUrl('/wp/v2/pages', 'per_page=100&_fields=link,slug')); $pageLinks = array_map(fn($x) => $x['link'], $d); } catch (Throwable) {} }
if (!$pageLinks) $pageLinks = array_values(array_filter(array_keys($sitemapUrls), fn($u) => count(array_filter(explode('/', $u))) <= 2)); // REST off → sitemap
foreach (array_slice(array_values(array_filter($pageLinks, fn($l) => preg_match(SAMPLE_KEY, $l))), 0, 3) as $l) $addSample($l, 'keyword-page');
if (!array_filter($pageLinks, fn($l) => preg_match(SAMPLE_KEY, $l))) $addSample($pageLinks[0] ?? null, 'page');
// one URL per custom post type (quiz, event, course, ...) found in the sitemap
$cptSeen = [];
$cptBases = [];
foreach ($types as $t) if (!in_array($t['slug'], ['post', 'page'], true)) { $cptBases[$t['slug']] = true; $cptBases[$t['rest_base']] = true; }
foreach (array_keys($sitemapUrls) as $u) { $seg = array_values(array_filter(explode('/', $u)))[0] ?? ''; if ($seg !== '' && isset($cptBases[$seg]) && !isset($cptSeen[$seg])) { $cptSeen[$seg] = true; $addSample($u, "cpt:$seg"); } }

$pages = [['url' => $home['url'], 'why' => 'home', 'text' => $html]];
foreach ($sampleUrls as $u => $why) { $r = http_get($u, ['tries' => 4]); if ($r['ok']) $pages[] = ['url' => $r['url'], 'why' => $why, 'text' => $r['body']]; }

// ---- Fingerprints across every sampled page ----
$uniqAll = function (string $re) use ($pages): array {
    $o = [];
    foreach ($pages as $p) { preg_match_all($re, $p['text'], $m); foreach ($m[1] as $x) $o[strtolower($x)] = true; }
    return array_keys($o);
};
$theme = [];
foreach ($pages as $p) { preg_match_all('#/wp-content/themes/([^/\'"]+)/#', $p['text'], $m); foreach ($m[1] as $x) $theme[$x] = true; }
$theme = array_keys($theme);
$plugins = $uniqAll('#/wp-content/plugins/([^/\'"?]+)/#');
$namespaces = $restRoot['namespaces'] ?? [];
$typeSlugs = array_column($types, 'slug');
$sitemapNames = array_map(fn($u) => strtolower(basename($u)), array_keys($sitemapFiles));
// single normalized signal list consumed by has()
$signals = array_values(array_unique([...$plugins, ...array_map('strtolower', $namespaces), ...array_map('strtolower', $typeSlugs), ...$sitemapNames]));
$has = function (string ...$ps) use ($signals): bool {
    foreach ($ps as $p) foreach ($signals as $x) if (str_contains($x, strtolower($p))) return true;
    return false;
};
$D = array_map(fn($p) => $p + ['doc' => dom($p['text'])], $pages);

// Hidden dynamic endpoints: admin-ajax / custom REST routes referenced in scripts (not <link rel>)
$scriptText = fn(array $d) => implode("\n", array_map(fn($el) => ($el->getAttribute('src') ?? '') . ' ' . $el->textContent, qsa($d['doc'], 'script')));
$ajaxPages = array_values(array_map(fn($d) => $d['url'], array_filter($D, fn($d) => preg_match('/admin-ajax\.php/', $scriptText($d)))));
// who references it: handle of the localized-vars script (<id>-js-extra) or script src, plus any action names near it
$ajaxSources = []; $ajaxActions = [];
foreach ($D as $d) foreach (qsa($d['doc'], 'script') as $el) {
    $src = $el->getAttribute('src') ?? ''; $body = $el->textContent; $id = $el->getAttribute('id') ?? '';
    if (!preg_match('/admin-ajax\.php/', $src . $body)) continue;
    $plug = preg_match('#/wp-content/(?:plugins|themes)/([^/\'"?\\\\]+)/#', $src . $body, $pm) ? $pm[1] : null;
    $ajaxSources[$plug ?: (preg_replace('/-js(-extra|-before|-after)?$/', '', $id) ?: 'inline')] = true;
    preg_match_all('/["\']?action["\']?\s*[:=]\s*["\']([\w-]+)["\']|[?&]action=([\w-]+)/', $body, $am, PREG_SET_ORDER);
    foreach ($am as $x) $ajaxActions[($x[1] ?? '') ?: ($x[2] ?? '')] = true;
}
$ajaxSources = array_map('strval', array_keys($ajaxSources)); $ajaxActions = array_map('strval', array_keys($ajaxActions));
$restPostRoutes = [];
foreach ($D as $d) { preg_match_all('#/wp-json/((?!wp/v2|oembed)[\w.-]+/v\d+[^"\'\s\\\\)]*)#', $scriptText($d), $rm); foreach ($rm[1] as $x) $restPostRoutes[implode('/', array_slice(explode('/', $x), 0, 2))] = true; }
$restPostRoutes = array_map('strval', array_keys($restPostRoutes));

// ---- External embeds: third-party forms/schedulers that render in the browser (no <form> in the raw HTML) ----
// Generic rule: any off-origin script / iframe / <form action> is a candidate. providers.json only names it (and filters noise).
$providerDb = json_decode((string)file_get_contents(__DIR__ . '/providers.json'), true);
$hostIn = function (string $h, array $list): bool { foreach ($list as $x) if ($h === $x || str_ends_with($h, ".$x")) return true; return false; };
$providerOf = function (string $h) use ($providerDb, $hostIn): ?array { foreach ($providerDb['providers'] as $p) if ($hostIn($h, $p['hosts'])) return $p; return null; };
$externalHost = function (array $d, string $u) use ($hosts): ?string {
    $x = resolve_url($u, $d['url']);
    return $x && !in_array($x['host'], $hosts, true) ? strtolower($x['host']) : null;
};
$isSearchForm = fn(Dom\Element $f) => (bool)preg_match('/search/i', ($f->getAttribute('role') ?? '') . ($f->getAttribute('class') ?? '') . ($f->getAttribute('action') ?? ''));
$embedMap = [];
$noteEmbed = function (array $d, ?string $provider, string $kind, string $via, ?string $host) use (&$embedMap): void {
    $k = ($provider ?? '') . '|' . $via . '|' . ($provider ? '' : $host);
    $embedMap[$k] ??= ['provider' => $provider, 'kind' => $kind, 'via' => $via, 'hosts' => [], 'pages' => []];
    if ($host) $embedMap[$k]['hosts'][$host] = true;
    $embedMap[$k]['pages'][(string)parse_url($d['url'], PHP_URL_PATH)] = true;
};
foreach ($D as $d) {
    foreach ([['script[src]', 'src', 'script'], ['iframe[src]', 'src', 'iframe'], ['form[action]', 'action', 'form-action']] as [$sel, $attr, $via]) {
        foreach (qsa($d['doc'], $sel) as $el) {
            if ($via === 'form-action' && $isSearchForm($el)) continue;
            $h = $externalHost($d, (string)$el->getAttribute($attr));
            if (!$h || $hostIn($h, $providerDb['ignore'])) continue;
            $p = $providerOf($h);
            $noteEmbed($d, $p['name'] ?? null, $p['kind'] ?? 'unknown', $via, $h);
        }
    }
    $code = $scriptText($d);
    foreach ($providerDb['providers'] as $p) {
        foreach ($p['patterns'] ?? [] as $re) if (@preg_match('/' . str_replace('/', '\/', $re) . '/', $code)) { $noteEmbed($d, $p['name'], $p['kind'], 'inline', null); break; }
        foreach ($p['selectors'] ?? [] as $sel) if (qsa($d['doc'], $sel)) { $noteEmbed($d, $p['name'], $p['kind'], 'selector', null); break; }
    }
}
$externalEmbeds = array_map(function ($e) { $h = array_keys($e['hosts']); sort($h, SORT_STRING); $pg = array_keys($e['pages']); sort($pg, SORT_STRING); return ['provider' => $e['provider'], 'kind' => $e['kind'], 'via' => $e['via'], 'hosts' => $h, 'pages' => array_map('strval', $pg)]; }, array_values($embedMap));
usort($externalEmbeds, fn($x, $y) => strcmp($x['provider'] ?? '~', $y['provider'] ?? '~') ?: strcmp($x['via'], $y['via'])); // byte order (wp2cf uses locale order)
$knownEmbeds = array_values(array_unique(array_filter(array_column($externalEmbeds, 'provider'))));
// unclassified <script> hosts are mostly trackers/widgets: kept in survey.json only; iframes and form actions are likely user-facing
$unclassifiedEmbeds = [];
foreach ($externalEmbeds as $e) if (!$e['provider'] && $e['via'] !== 'script') foreach ($e['hosts'] as $h) $unclassifiedEmbeds[$h] = true;
$unclassifiedEmbeds = array_keys($unclassifiedEmbeds); sort($unclassifiedEmbeds, SORT_STRING);

$abTesting = ab_test_hosts(array_column($pages, 'text'));
$risks = [];
$risk = function (string $m) use (&$risks): void { if (!in_array($m, $risks, true)) $risks[] = $m; };
if (!$rest) $risk('REST API disabled/blocked → fallback: crawl sitemap HTML (less metadata).');
if ($has('woocommerce', 'wc/', 'wc-') || in_array('product', $typeSlugs, true)) $risk('WooCommerce: cart/checkout/account cannot run on a static site. Catalog pages can be migrated; selling needs another platform.');
if ($has('edd/', 'easy-digital-downloads') || in_array('download', $typeSlugs, true)) $risk('Easy Digital Downloads: purchase/download flow cannot run on a static site.');
// CF7, WPForms, Gravity, Elementor forms are converted by export: no risk here. What export cannot convert is reported per form
// in migration/forms.json and fails verify. (wp2cf PR #86, not yet merged)
$FORM_NO_ADAPTER = 'no converter yet: its forms are left as exported (they will not work statically), reported in migration/forms.json, and verify fails until they are replaced by hand or acknowledged.';
foreach ([
    [['ninja-forms', 'ninja_forms'], 'Ninja Forms'],
    [['fluentform', 'fluent-form'], 'Fluent Forms'], [['formidable', 'frm/'], 'Formidable Forms'], [['forminator'], 'Forminator'],
    [['everest-forms', 'everest_form'], 'Everest Forms'], [['jetform'], 'JetFormBuilder'], [['happyforms'], 'Happy Forms'],
] as [$ps, $n]) if ($has(...$ps)) $risk("$n: $FORM_NO_ADAPTER");
if ($has('quiz-survey-master', 'quiz-master-next', 'qsm', 'qsm_quiz')) $risk('Quiz Survey Master: quizzes submit via admin-ajax.php and will break statically → rebuild as client JS + Worker endpoint, or remove.');
if ($has('learnpress', 'lp_course', 'ldlms', 'sfwd-', 'learndash', 'tutor', 'lifterlms')) $risk('LMS plugin: enrolment/progress/quizzes are server-side and cannot run statically.');
if ($has('tribe_events', 'the-events-calendar', 'tribe/')) $risk('Events calendar: dynamic views/ticketing need a replacement; static event pages only.');
if ($has('wp-rocket', 'siteground-optimizer', 'w3-total-cache', 'litespeed', 'autoptimize', 'wp-super-cache')) $risk('Cache/optimizer plugin: minified/combined bundles may hide other plugins; output is already optimized — verify asset URLs resolve after rewrite.');
if ($has('wp-rocket')) $risk('WP Rocket: its beacon (wpr-beacon, rocket_beacon_data) is dropped because it posts to admin-ajax.php. Keep the delay-JS loader (type="text/rocketlazyloadscript") and LazyLoad (data-lazy-src); per-URL rocket-critical-css is large on full runs. A site\'s own RUM beacon posting to /wp-json/… will 404: remove it or point it at a Worker.');
if ($abTesting) $risk('A/B-testing / personalization script (' . implode(', ', $abTesting) . '): it rewrites the live page only on the real domain, so old-vs-new compare differs by design (CTA text/blocks injected). Not data loss: it runs again after go-live. compare blocks these hosts on both sides (--keep-ab to allow them).');
if ($has('redirection', 'safe-redirect-manager')) $risk('Redirect plugin (Redirection / Safe Redirect Manager): its rules are not public, so only redirects met while crawling are kept. Ask the site owner to export the rules (CSV) and add them to _redirects, or old URLs nothing links to any more will 404.');
$localForms = fn(array $d) => array_filter(qsa($d['doc'], 'form'), fn($f) => !$isSearchForm($f) && !$externalHost($d, (string)($f->getAttribute('action') ?? '')));
$formPages = array_filter($D, fn($d) => (bool)$localForms($d));
if ($formPages) $risk('Non-search <form> found (' . implode(', ', array_map(fn($d) => (string)parse_url($d['url'], PHP_URL_PATH), $formPages)) . ') → needs a replacement.');
if ($knownEmbeds || $unclassifiedEmbeds) $risk('External embeds (' . implode(', ', [...$knownEmbeds, ...array_map(fn($h) => "unclassified: $h", $unclassifiedEmbeds)]) . ') render in the browser or post to a third party, so they keep working on a static site; list them for the go-live "re-test forms" step. Embeds that need their calling <script> in place may break if body scripts are moved (#47).');
if (array_filter($D, fn($d) => qsa($d['doc'], 'form[role=search], form.search-form, input[name=s]'))) $risk('Site search (?s=) will not work statically → replaced by client-side search or removed.');
if (array_filter($D, fn($d) => qsa($d['doc'], '#respond, form#commentform, form[action*="wp-comments-post"]'))) $risk('Comment form found → new comments cannot be posted statically (existing ones kept as HTML).');
if ($has('wpml', 'polylang', 'translatepress')) $risk('Multilingual plugin detected → verify language URL prefixes and hreflang.');
if ($has('elementor')) $risk('Elementor: per-page CSS + frontend JS are carried over; check sliders/popups/animations visually.');
if ($has('js_composer')) $risk('WPBakery (js_composer): check stretched rows, waypoints animations and tabs visually; vc_grid loads its items via admin-ajax.php and cannot work statically.');
if ($has('revslider', 'layerslider')) $risk('Slider plugin: JS-driven, check visually.');
if ($ajaxPages) $risk('admin-ajax.php referenced in scripts on ' . count($ajaxPages) . ' sampled page(s) (from: ' . (implode(', ', $ajaxSources) ?: 'unknown') . ($ajaxActions ? '; actions: ' . implode(', ', $ajaxActions) : '') . ') → AJAX calls will fail statically; most are unused boilerplate (ajaxurl vars), but check any feature on that list (forms, search, load-more, carts).');
if ($restPostRoutes) $risk('Custom REST routes referenced in scripts (' . implode(', ', $restPostRoutes) . ') → dynamic calls will fail statically.');
if (is_int($counts['comments'] ?? null) && $counts['comments'] > 0) $risks[] = "{$counts['comments']} public comments: kept as static HTML; new comments disabled.";
if (is_int($counts['media'] ?? null) && $counts['media'] > 15000) $risks[] = 'Very large media library: Workers static assets max ~20k files per version — may need R2 for uploads.';

ksort($sitemapUrls); ksort($sitemapQueries);
$survey = [
    'input' => $input, 'homeUrl' => $home['url'], 'origin' => $origin, 'hosts' => $hosts, 'surveyedAt' => gmdate('c'),
    'name' => $restRoot['name'] ?? (qs($doc, 'meta[property="og:site_name"]')?->getAttribute('content') ?: trim(qs($doc, 'title')?->textContent ?? '')),
    'description' => $restRoot['description'] ?? '',
    'lang' => qs($doc, 'html')?->getAttribute('lang') ?: 'en',
    'generator' => qs($doc, 'meta[name=generator]')?->getAttribute('content'),
    'isWordPress' => true, 'wordpressCheck' => $wpCheck,
    'rest' => $rest, 'namespaces' => $restRoot['namespaces'] ?? [],
    'seoPlugin' => pick_seo_plugin($restRoot['namespaces'] ?? []),
    'abTesting' => $abTesting,
    'types' => $types, 'counts' => $counts,
    'frontPage' => $frontPageId ? ['type' => 'page', 'id' => $frontPageId] : ['type' => 'posts'],
    'samplePost' => $samplePost, 'permalinkHint' => $samplePost ? parse_url($samplePost, PHP_URL_PATH) : null,
    'theme' => $theme, 'plugins' => $plugins,
    'pluginSignals' => ['assets' => $plugins, 'namespaces' => $namespaces, 'postTypes' => $typeSlugs, 'sitemapFiles' => $sitemapNames],
    'sampledPages' => array_map(fn($p) => ['url' => $p['url'], 'why' => $p['why']], $pages),
    'externalEmbeds' => $externalEmbeds,
    'dynamicEndpoints' => ['adminAjaxPages' => $ajaxPages, 'adminAjaxSources' => $ajaxSources, 'adminAjaxActions' => $ajaxActions, 'restRoutes' => $restPostRoutes],
    'sitemap' => ['source' => $sitemapSource, 'sources' => array_keys($sitemapFiles), 'count' => count($sitemapUrls)],
    'sitemapPaths' => array_keys($sitemapUrls), 'sitemapQueries' => array_keys($sitemapQueries),
    'risks' => $risks,
];
write_json($ws['survey'], $survey);
logmsg("surveyed $origin: REST " . ($rest ? 'yes' : 'NO') . ', ' . json_encode($counts) . ', sitemap ' . count($sitemapUrls) . ' URLs, theme ' . implode(',', $theme));
echo json_encode([...$survey, 'sitemapPaths' => '(' . count($sitemapUrls) . ' paths)'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
