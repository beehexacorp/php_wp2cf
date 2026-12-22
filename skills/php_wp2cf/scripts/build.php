<?php
// Step 4 — static build (replaces Astro). Usage: php build.php --out <workspace> [--preview]
// content/pages/**/*.html + content/_data/*.json + public/  →  dist/ (what the Cloudflare Worker serves).
// Each page = original <head> fragments + SEO tags, the theme shell, the page body. Also sitemap.xml, feed.xml, 404.html.
declare(strict_types=1);
require __DIR__ . '/../lib/util.php';
ini_set('memory_limit', '2G');

$a = cli_args();
$ws = workspace(realpath($a['out'] ?? '.') ?: ($a['out'] ?? '.'));
$preview = !empty($a['preview']) || getenv('PUBLIC_PREVIEW') === '1';
$dist = $ws['root'] . '/dist';
$site = read_json($ws['data'] . '/site.json') ?? fail('no content/_data/site.json — run export.php first');
$shells = read_json($ws['data'] . '/shells.json', []);
$fragments = read_json($ws['data'] . '/fragments.json', []);

$items = [];
foreach (list_files($ws['content'] . '/pages') as $rel => $_) {
    if (!str_ends_with($rel, '.html')) continue;
    [$fm, $body] = parse_frontmatter((string)file_get_contents($ws['content'] . '/pages' . $rel));
    if (empty($fm['permalink'])) continue;
    $items[] = $fm + ['body' => rtrim($body, "\n")];
}
usort($items, fn($x, $y) => strcmp($x['permalink'], $y['permalink']));

// most used shell — for pages that have none (404, new pages)
$counts = [];
foreach ($items as $i) if (!empty($i['shell']) && isset($shells[$i['shell']])) $counts[$i['shell']] = ($counts[$i['shell']] ?? 0) + 1;
arsort($counts);
$defaultShell = $counts ? $shells[array_key_first($counts)] : ['before' => '', 'after' => ''];

/** Re-add WordPress "current menu item" state for this page (stripped so shells dedupe). */
function mark_current(string $html, string $permalink): string {
    $esc = preg_quote($permalink, '/');
    return preg_replace_callback('/(<li[^>]*class=")([^"]*)("[^>]*>\s*<a[^>]*href="' . $esc . '")/', function ($m) {
        return $m[1] . $m[2] . ' current-menu-item current_page_item' . preg_replace('/<a/', '<a aria-current="page"', $m[3], 1);
    }, $html);
}
$frag = fn(?array $ids) => implode("\n", array_map(fn($id) => $fragments[$id] ?? '', $ids ?? []));
$attr = fn(string $s) => str_replace(['&', '"', '<', '>'], ['&amp;', '&quot;', '&lt;', '&gt;'], $s);

/** Extra attributes of <html>/<body> (dir="rtl", class="no-js", data-theme…) after the main one, `$skip` excluded. */
function extra_attrs(?array $attrs, string $skip, callable $attr): string {
    $o = '';
    foreach ($attrs ?? [] as $k => $v) if ($k !== $skip && preg_match('/^[^\s"\'<>\/=]+$/', (string)$k)) $o .= ' ' . $k . '="' . $attr((string)$v) . '"';
    return $o;
}

function render(array $it, array $site, array $shells, array $defaultShell, callable $frag, callable $attr, bool $preview): string {
    $shell = !empty($it['fullBody']) ? ['before' => '', 'after' => '']
        : ((!empty($it['shell']) && isset($shells[$it['shell']])) ? $shells[$it['shell']] : $defaultShell);
    $title = esc_html($it['title'] ?? '');
    // /__wp2cf-self__ = "this page's own path" in a form action of the shared chrome (export normalizes it)
    $fill = fn(string $h) => str_replace('/__wp2cf-self__', $it['permalink'], str_replace('<!--WP2CF-TITLE-->', $title, mark_current($h, $it['permalink'])));
    if (!empty($shell['parts'])) {
        // multi-slot shell: several content slots, their bodies joined by SLOT_MARK in the page file; a body without the marker
        // (404, new pages) goes into the shell's main slot
        $n = count($shell['parts']) - 1;
        $slots = str_contains($it['body'], SLOT_MARK) ? explode(SLOT_MARK, $it['body'])
            : array_map(fn($i) => $i === ($shell['main'] ?? 0) ? $it['body'] : '', range(0, $n - 1));
        $html = '';
        foreach ($shell['parts'] as $i => $part) $html .= $fill($part) . ($slots[$i] ?? '');
    } else $html = $fill($shell['before']) . $it['body'] . $fill($shell['after']);
    // Old query URLs of this page (/blogs/?query-9-page=2, /?p=12): a static host serves this page for them, so send
    // the visitor to where that content lives now. Keys = content params only, sorted (see lib/util.php).
    $alias = '';
    if (!empty($it['queryAliases'])) {
        $json = str_replace('<', '<', json_encode($it['queryAliases'], JSON_UNESCAPED_SLASHES));
        $alias = '<script id="wp2cf-query-alias">(function(m){var q=location.search.slice(1).split(\'&\').filter(function(x){return /^(query-\\d+-page|paged|page|page_id|p|cat|tag|author|m|year|monthnum|day|cpage|e-page-[\\w-]+|product-page)=[\\w-]+$/.test(x)}).sort().join(\'&\');if(q&&m[q])location.replace(m[q]+location.hash)})(' . $json . ')</script>';
    }
    $seo = !empty($it['seo']) ? $it['seo'] : '<title>' . esc_html($it['title'] ?? $site['name']) . '</title>';
    return '<!doctype html>' . "\n" . '<html lang="' . $attr($it['lang'] ?? $site['lang'] ?? 'en') . '"' . extra_attrs($it['htmlAttrs'] ?? null, 'lang', $attr) . ">\n<head>\n<meta charset=\"utf-8\" />\n"
        . ($alias ? $alias . "\n" : '') . ($preview ? "<meta name=\"robots\" content=\"noindex, nofollow\" />\n" : '')
        . $seo . "\n" . '<link rel="alternate" type="application/rss+xml" title="' . $attr((string)$site['name']) . '" href="/feed.xml" />' . "\n"
        . $frag($it['head'] ?? null) . "\n</head>\n<body class=\"" . $attr($it['bodyClass'] ?? '') . '"' . extra_attrs($it['bodyAttrs'] ?? null, 'class', $attr) . ">\n"
        . $html . "\n" . $frag($it['foot'] ?? null) . "\n</body>\n</html>\n";
}

rrmdir($dist);
@mkdir($dist, 0777, true);
copy_tree($ws['public'], $dist); // uploads, theme/plugin assets, _redirects, _headers

foreach ($items as $it) {
    $dir = trim($it['permalink'], '/');
    write_file($dist . '/' . ($dir === '' ? '' : $dir . '/') . 'index.html', render($it, $site, $shells, $defaultShell, $frag, $attr, $preview));
}

// 404: reuse the head (theme CSS) of the homepage so it looks like the site
$home = null;
foreach ($items as $i) if ($i['permalink'] === $site['basePath']) { $home = $i; break; }
$home ??= $items[0] ?? [];
$name = $site['name'];
write_file($dist . '/404.html', render([
    'permalink' => '/404/', 'title' => "404 – $name", 'head' => $home['head'] ?? [], 'foot' => $home['foot'] ?? [], 'lang' => $home['lang'] ?? null, 'bodyClass' => 'error404',
    'seo' => '<title>' . esc_html("404 – $name") . '</title><meta name="robots" content="noindex">',
    'body' => '<section class="error-404 not-found" style="padding:4rem 1rem;text-align:center"><h1 class="page-title">404</h1><p>Page not found.</p><p><a href="' . $attr($site['basePath']) . '">← ' . esc_html($name) . '</a></p></section>',
], $site, $shells, ['before' => '', 'after' => ''], $frag, $attr, $preview));

$absUrl = fn(string $p) => rtrim($site['origin'], '/') . implode('/', array_map('rawurlencode', explode('/', $p)));
// sitemap.xml: indexable, non-paginated, non-query pages
$urls = [];
foreach ($items as $i) {
    if (preg_match('/<meta[^>]+name=["\']robots["\'][^>]+noindex/i', $i['seo'] ?? '') || !empty($i['queryOf']) || preg_match('#/page/\d+/?$#', $i['permalink'])) continue;
    $lm = $i['modified'] ?? $i['date'] ?? null;
    $urls[] = '<url><loc>' . esc_html($absUrl($i['permalink'])) . '</loc>' . ($lm ? '<lastmod>' . substr($lm, 0, 10) . '</lastmod>' : '') . '</url>';
}
write_file($dist . '/sitemap.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n" . implode("\n", $urls) . "\n</urlset>\n");
// feed.xml: 20 newest posts
$posts = array_values(array_filter($items, fn($i) => ($i['kind'] ?? '') === 'post' && !empty($i['date'])));
usort($posts, fn($x, $y) => strcmp($y['date'], $x['date']));
$entries = array_map(function ($p) use ($absUrl, $site) {
    $l = $absUrl($p['permalink']);
    // WordPress feeds identify items by the post id; keeping it stops feed readers / RSS-to-email from re-sending every post
    $guid = !empty($p['id']) ? '<guid isPermaLink="false">' . esc_html($site['origin'] . $site['basePath'] . '?p=' . $p['id']) . '</guid>' : "<guid>$l</guid>";
    return '<item><title>' . esc_html($p['title'] ?? '') . "</title><link>$l</link>$guid<pubDate>" . gmdate('D, d M Y H:i:s', strtotime($p['date'])) . ' GMT</pubDate><description>' . esc_html($p['excerpt'] ?? '') . '</description></item>';
}, array_slice($posts, 0, 20));
write_file($dist . '/feed.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss version=\"2.0\"><channel><title>" . esc_html($site['name']) . '</title><link>' . esc_html(rtrim($site['origin'], '/') . $site['basePath']) . '</link><description>' . esc_html($site['description'] ?? '') . "</description>\n" . implode("\n", $entries) . "\n</channel></rss>\n");

if ($preview && @file_put_contents($dist . '/_headers', "\n/*\n  X-Robots-Tag: noindex, nofollow\n", FILE_APPEND) === false) fail("cannot write $dist/_headers (preview noindex header)");
logmsg('built ' . count($items) . ' pages → ' . $dist . ($preview ? ' (preview, noindex)' : ''));
echo json_encode(['pages' => count($items), 'dist' => $dist, 'preview' => $preview]), "\n";
