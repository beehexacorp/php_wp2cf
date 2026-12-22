<?php
// Step 5 — verify the build (dist/) against the old site. Usage: php verify.php --out <workspace> [--strict-links]
// Checks: every crawled URL + every old-sitemap URL is served (file or redirect), internal links/assets resolve,
// Workers static-asset limits. Writes migration/verify.json; exit 1 if any old URL would 404.
// --strict-links: broken internal links/assets also fail (deploy.sh uses it for production).
// --allow-partial: a deliberately capped crawl (--max-pages) is not an error, only a warning. For preview deploys; every URL that was
// not exported must still be served or redirected (e.g. to the old site), or the check fails as usual.
declare(strict_types=1);
require __DIR__ . '/../lib/util.php';
require __DIR__ . '/../lib/forms.php';
ini_set('memory_limit', '2G');

const ASSET_EXT_RE = '/\.(jpe?g|png|gif|webp|avif|svg|ico|css|js|mjs|woff2?|ttf|otf|eot|mp4|webm|pdf)$/i';
$a = cli_args();
$ws = workspace(realpath($a['out'] ?? '.') ?: '.');
$dist = $ws['root'] . '/dist';
if (!is_dir($dist)) fail('no dist/ — run build.php first', 2);
$survey = read_json($ws['survey'], []);
$crawl = read_json($ws['root'] . '/migration/crawl.json', ['pages' => []]);
$assetsJson = read_json($ws['root'] . '/migration/assets.json', ['problems' => []]);
$files = list_files($dist);

$redirects = [];
if (is_file($dist . '/_redirects')) foreach (explode("\n", (string)file_get_contents($dist . '/_redirects')) as $l) {
    $parts = preg_split('/\s+/', trim($l));
    if (($parts[0] ?? '') !== '' && !str_starts_with($parts[0], '#') && isset($parts[1])) $redirects[] = [rawurldecode($parts[0]), $parts[1]];
}
$redirected = function (string $p) use ($redirects): bool {
    foreach ($redirects as [$f]) if ($f === $p || $f === rtrim($p, '/') || (str_ends_with($f, '*') && str_starts_with($p, substr($f, 0, -1)))) return true;
    return false;
};
function norm_path(string $p): string {
    $segs = []; foreach (explode('/', $p) as $s) { if ($s === '..') array_pop($segs); elseif ($s !== '.') $segs[] = $s; }
    return implode('/', $segs);
}
$served = function (string $p) use ($files, $redirected): ?string {
    $clean = norm_path(preg_split('/[?#]/', $p)[0]);
    if (isset($files[$clean])) return 'file';
    $noSlash = rtrim($clean, '/');
    if (isset($files["$noSlash/index.html"]) || isset($files["$noSlash.html"]) || ($clean === '/' && isset($files['/index.html']))) return 'page';
    if ($redirected($clean)) return 'redirect';
    return null;
};

$missingOld = [];
$basePath = read_json($ws['data'] . '/site.json', [])['basePath'] ?? '/';
$hosts = $survey['hosts'] ?? [];
$origin = $survey['origin'] ?? 'https://example.invalid';
// pages that were already gone on the old site (listed in its sitemap, but 404/410 when crawled)
$goneOnOld = [];
foreach ($crawl['failures'] ?? [] as [$p, $s]) if ($s === 404 || $s === 410 || $s === 'redirect-loop') $goneOnOld[$p] = true;
// sample runs only promise their 3 target pages
if (!empty($crawl['sample'])) $oldPaths = array_values(array_filter($crawl['sample']['targets'], fn($p) => isset($crawl['pages'][$p])));
else $oldPaths = array_values(array_unique(array_filter(
    [...array_filter(array_keys($crawl['pages']), fn($p) => !isset($crawl['queries'][$p])), ...array_filter($survey['sitemapPaths'] ?? [], fn($p) => !isset($goneOnOld[$p]))],
    fn($p) => str_starts_with($p, $basePath))));
$oldSet = array_flip($oldPaths);
foreach ($oldPaths as $p) if (!$served($p)) $missingOld[] = $p;

// old query URLs (/blogs/?query-9-page=2, /?p=12): a static host serves the base page for them, so they are covered
// only if the base page carries the alias script and the target exists
$htmlOf = function (string $p) use ($files, $dist): string {
    $n = rtrim($p, '/');
    foreach (["$n/index.html", "$n.html", $p === '/' ? '/index.html' : null] as $f) if ($f && isset($files[$f])) return (string)file_get_contents($dist . $f);
    return '';
};
$aliasCache = [];
$aliases = function (string $b) use (&$aliasCache, $htmlOf): array {
    if (!isset($aliasCache[$b])) {
        $o = [];
        if (preg_match('/<script id="wp2cf-query-alias">[\s\S]*?\}\)\((\{[\s\S]*?\})\)<\/script>/', $htmlOf($b), $m)) $o = json_decode($m[1], true) ?: [];
        $aliasCache[$b] = $o;
    }
    return $aliasCache[$b];
};
$oldQueries = !empty($crawl['sample']) ? [] : [...array_values($crawl['queries'] ?? []), ...array_values(array_filter(array_map(fn($r) => $r[0], $crawl['redirects'] ?? []), fn($f) => str_contains($f, '?')))];
foreach (array_unique($oldQueries) as $from) {
    $oldSet[$from] = true;
    [$b, $key] = explode('?', $from, 2) + [1 => ''];
    $t = $aliases($b)[$key] ?? null;
    if (!$t || !$served($t)) $missingOld[] = $from;
}

// internal links / assets in built HTML
$broken = []; $queryLinks = [];
foreach ($files as $f => $_) {
    if (!str_ends_with($f, '.html')) continue;
    // Drop HTML comments: a commented-out <script src>/<link> is not a live link, so it is not a broken one.
    $html = preg_replace('/<!--.*?-->/s', '', (string)file_get_contents($dist . $f)) ?? '';
    $pageUrl = rtrim($origin, '/') . preg_replace('#index\.html$#', '', $f);
    if (preg_match_all('/<a\s[^>]*?href=["\']([^"\']*\?[^"\']*)["\']/', $html, $mq)) foreach ($mq[1] as $href) {
        $q = query_path(str_replace('&amp;', '&', $href), $pageUrl, $hosts);
        if (!$q || (($al = $aliases($q['base'])[$q['key']] ?? null) && $served($al))) continue;
        if (!in_array($f, $queryLinks[$q['from']] ?? [], true) && count($queryLinks[$q['from']] ?? []) < 3) $queryLinks[$q['from']][] = $f;
    }
    preg_match_all('/(?:href|src|data-src|poster)=["\'](\/(?!\/)[^"\'#? \t\n\r\f\v]*)|srcset=["\']([^"\']+)["\']|url\((?:[\'"]?)(\/(?!\/)[^\'")?#]+)/', $html, $mm, PREG_SET_ORDER);
    foreach ($mm as $m) {
        $targets = !empty($m[2]) ? array_values(array_filter(array_map(fn($s) => preg_split('/\s+/', trim($s))[0], explode(',', $m[2])), fn($s) => str_starts_with($s, '/') && !str_starts_with($s, '//'))) : [($m[1] ?? '') ?: ($m[3] ?? '')];
        foreach ($targets as $t) {
            $t = rawurldecode(str_replace('&amp;', '&', $t));
            if ($t === '' || $served($t) || str_starts_with($t, '/__wp2cf/')) continue; // /__wp2cf/*: answered by the forms Worker, not a file
            if (!in_array($f, $broken[$t] ?? [], true) && count($broken[$t] ?? []) < 3) $broken[$t][] = $f;
        }
    }
}
// CSS url() references
foreach ($files as $f => $_) {
    if (!str_ends_with($f, '.css')) continue;
    $css = (string)file_get_contents($dist . $f);
    foreach (css_refs($css) as $u) {
        if (preg_match('#^(https?:)?//#', $u)) continue;
        $t = preg_split('/[?#]/', norm_path(str_starts_with($u, '/') ? $u : dirname($f) . '/' . $u))[0];
        if (!$served($t) && !in_array($f, $broken[$t] ?? [], true) && count($broken[$t] ?? []) < 3) $broken[$t][] = $f;
    }
}
$empty = array_keys(array_filter($files, fn($s, $f) => $s === 0 && preg_match(ASSET_EXT_RE, $f), ARRAY_FILTER_USE_BOTH)); // a 0-byte image/CSS/JS is a failed download
$big = array_keys(array_filter($files, fn($s) => $s > 25 * 1024 * 1024));
$formsPages = array_column(array_filter(read_json($ws['root'] . '/migration/index.json', []), fn($i) => !empty($i['forms'])), 'permalink');
$missingOld = array_values(array_unique($missingOld));
// Forms: converted forms need a recipient; unsupported ones must be acknowledged (with a reason) in forms.local.json. Never silent.
$formsDef = read_json($ws['root'] . '/migration/forms.json');
$fr = resolve_forms_config($formsDef, read_json($ws['root'] . '/forms.local.json', []), getenv(), preg_replace('/^www\./', '', (string)parse_url($origin, PHP_URL_HOST)));
$formsWorkerOk = !$fr['convertible'] || is_file($ws['root'] . '/worker/forms.config.json');
$formsFail = count($fr['problems']['noSink']) + count($fr['problems']['unacknowledged']) + count($fr['problems']['badAck']) + ($formsWorkerOk ? 0 : 1);
$formsReport = ['converted' => $fr['convertible']] + (array)($formsDef['counts'] ?? []) + ['noRecipient' => $fr['problems']['noSink'], 'unsupportedUnacknowledged' => $fr['problems']['unacknowledged'], 'acknowledgementWithoutReason' => $fr['problems']['badAck'], 'partial' => $fr['problems']['partial'], 'ignored' => count($fr['problems']['ignored']), 'workerConfigMissing' => !$formsWorkerOk];
foreach ($fr['problems']['unacknowledged'] as $f) fwrite(STDERR, "verify: form NOT converted ({$f['plugin']}): " . implode('; ', $f['reasons']) . ' — on ' . implode(', ', array_slice($f['pages'], 0, 3)) . ". Fix, or acknowledge in forms.local.json: \"acknowledged\": { \"{$f['id']}\": \"<reason>\" }\n");
foreach ($fr['problems']['noSink'] as $f) fwrite(STDERR, "verify: form $f has no recipient: set \"to\" in forms.local.json (or WP2CF_FORMS_TO) and re-run scaffold\n");
if (!$formsWorkerOk) fwrite(STDERR, "verify: forms were converted but worker/forms.config.json is missing: run scaffold\n");
foreach ($fr['problems']['partial'] as $f) fwrite(STDERR, "verify: warning, form {$f['id']} converted with losses: " . implode('; ', $f['reasons']) . "\n");
$result = [
    'forms' => $formsReport,
    'oldUrls' => count($oldSet), 'oldUrlsServed' => count($oldSet) - count($missingOld),
    'coverage' => $oldSet ? round(100 * (count($oldSet) - count($missingOld)) / count($oldSet), 2) : 0,
    'missingOld' => array_slice($missingOld, 0, 200), 'goneOnOld' => array_slice(array_keys($goneOnOld), 0, 100),
    'crawlTruncated' => $crawl['truncated'] ?? 0,
    'brokenInternal' => count($broken), 'queryLinks' => count($queryLinks),
    'queryLinksSample' => array_map(fn($t, $p) => ['target' => $t, 'on' => $p], array_slice(array_keys($queryLinks), 0, 50), array_slice(array_values($queryLinks), 0, 50)),
    'brokenSample' => array_map(fn($t, $p) => ['target' => $t, 'on' => $p], array_slice(array_keys($broken), 0, 100), array_slice(array_values($broken), 0, 100)),
    'emptyFiles' => array_slice($empty, 0, 100), 'distFiles' => count($files), 'fileLimitOk' => count($files) <= 20000, 'filesOver25MB' => $big,
    'assetsLeftOnOrigin' => array_column(array_filter($assetsJson['problems'], fn($p) => $p['status'] === 'too-large'), 'path'),
    'pagesWithForms' => count($formsPages), 'redirects' => count($redirects),
    'partial' => !empty($a['allow-partial']) && !empty($crawl['truncated']),
];
write_json($ws['root'] . '/migration/verify.json', $result);
echo json_encode([...$result, 'missingOld' => array_slice($result['missingOld'], 0, 20), 'brokenSample' => array_slice($result['brokenSample'], 0, 20)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
if ($result['partial']) fwrite(STDERR, "verify: partial export allowed: {$crawl['truncated']} URLs were not crawled; they must redirect before go-live (not a production-ready result)\n");
exit($formsFail || $missingOld || (empty($crawl['sample']) && $queryLinks) || (!empty($a['strict-links']) && $broken) || $empty || (($crawl['truncated'] ?? 0) && empty($a['allow-partial'])) || $big || !$result['fileLimitOk'] ? 1 : 0);
