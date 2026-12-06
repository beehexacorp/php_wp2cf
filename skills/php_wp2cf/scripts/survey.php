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
foreach (array_filter([$apiLink, "$origin/wp-json/", "$origin/?rest_route=/"]) as $c) {
    try { [$d] = http_json($c); if (is_array($d) && isset($d['namespaces'])) { $rest = $c; $restRoot = $d; break; } } catch (Throwable) {}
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
$skipTypes = ['attachment', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'wp_global_styles', 'nav_menu_item'];
if ($rest) {
    try {
        [$d] = http_json($restUrl('/wp/v2/types'));
        foreach ($d as $t) if (!in_array($t['slug'], $skipTypes, true))
            $types[] = ['slug' => $t['slug'], 'rest_base' => $t['rest_base'], 'name' => $t['name'], 'hierarchical' => $t['hierarchical'] ?? false, 'viewable' => $t['viewable'] ?? true];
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

// Theme + plugin fingerprints
$uniq = function (string $re) use ($html) { preg_match_all($re, $html, $m); return array_values(array_unique($m[1])); };
$theme = $uniq('#/wp-content/themes/([^/\'"]+)/#');
$plugins = $uniq('#/wp-content/plugins/([^/\'"]+)/#');
$bodyClass = qs($doc, 'body')?->getAttribute('class') ?? '';
$frontPageId = preg_match('/\bpage-id-(\d+)\b/', $bodyClass, $mm) ? (int)$mm[1] : null;

$samplePost = null;
if ($rest) { try { [$d] = http_json($restUrl('/wp/v2/posts', 'per_page=1&_fields=link')); $samplePost = $d[0]['link'] ?? null; } catch (Throwable) {} }

$risks = [];
if (!$rest) $risks[] = 'REST API disabled/blocked → fallback: crawl sitemap HTML (less metadata).';
$has = fn(string $p) => (bool)array_filter($plugins, fn($x) => str_contains($x, $p));
if ($has('woocommerce') || array_filter($types, fn($t) => $t['slug'] === 'product')) $risks[] = 'WooCommerce: cart/checkout/account cannot run on a static site. Catalog pages can be migrated; selling needs another platform.';
foreach ([['contact-form-7', 'Contact Form 7'], ['wpforms', 'WPForms'], ['gravityforms', 'Gravity Forms'], ['ninja-forms', 'Ninja Forms'], ['fluentform', 'Fluent Forms'], ['elementor-pro', 'Elementor Pro forms']] as [$p, $n])
    if ($has($p)) $risks[] = "$n: forms need a replacement endpoint (Worker / form service).";
foreach (qsa($doc, 'form') as $f) {
    if (!preg_match('/search/i', ($f->getAttribute('role') ?? '') . ($f->getAttribute('class') ?? '') . ($f->getAttribute('action') ?? ''))) { $risks[] = 'Homepage has a non-search <form> → needs a replacement.'; break; }
}
if (qsa($doc, 'form[role=search], form.search-form, input[name=s]')) $risks[] = 'Site search (?s=) will not work statically → replaced by client-side search or removed.';
if ($has('wpml') || $has('polylang') || $has('translatepress')) $risks[] = 'Multilingual plugin detected → verify language URL prefixes and hreflang.';
if ($has('elementor')) $risks[] = 'Elementor: per-page CSS + frontend JS are carried over; check sliders/popups/animations visually.';
if ($has('revslider') || $has('LayerSlider')) $risks[] = 'Slider plugin: JS-driven, check visually.';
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
    'seoPlugin' => (function () use ($restRoot) { foreach ($restRoot['namespaces'] ?? [] as $n) if (preg_match('/yoast|rankmath|aioseo|seopress/i', $n)) return $n; return null; })(),
    'types' => $types, 'counts' => $counts,
    'frontPage' => $frontPageId ? ['type' => 'page', 'id' => $frontPageId] : ['type' => 'posts'],
    'samplePost' => $samplePost, 'permalinkHint' => $samplePost ? parse_url($samplePost, PHP_URL_PATH) : null,
    'theme' => $theme, 'plugins' => $plugins,
    'sitemap' => ['source' => $sitemapSource, 'sources' => array_keys($sitemapFiles), 'count' => count($sitemapUrls)],
    'sitemapPaths' => array_keys($sitemapUrls), 'sitemapQueries' => array_keys($sitemapQueries),
    'risks' => $risks,
];
write_json($ws['survey'], $survey);
logmsg("surveyed $origin: REST " . ($rest ? 'yes' : 'NO') . ', ' . json_encode($counts) . ', sitemap ' . count($sitemapUrls) . ' URLs, theme ' . implode(',', $theme));
echo json_encode([...$survey, 'sitemapPaths' => '(' . count($sitemapUrls) . ' paths)'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
