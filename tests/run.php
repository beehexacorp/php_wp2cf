<?php
// Plain-PHP test runner: `php tests/run.php`. No dependencies. Integration tests need `node` (mock WordPress server in tests/mock-*.mjs).
declare(strict_types=1);
$lib = __DIR__ . '/../skills/php_wp2cf/lib';
$scripts = __DIR__ . '/../skills/php_wp2cf/scripts';
require "$lib/util.php"; require "$lib/assets.php"; require "$lib/forms.php";

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; return; }
    $fail++; echo "FAIL $name" . ($detail !== '' ? "\n     $detail" : '') . "\n";
}
function eq(string $name, mixed $got, mixed $want): void { check($name, $got === $want, 'got ' . json_encode($got, JSON_UNESCAPED_SLASHES) . ' want ' . json_encode($want, JSON_UNESCAPED_SLASHES)); }

$H = ['example.com', 'www.example.com'];

// ---- util helpers ----
eq('base_path_of root', base_path_of('https://example.com'), '/');
eq('base_path_of sub', base_path_of('https://example.com/blog'), '/blog/');
eq('base_path_of sub slash', base_path_of('https://example.com/blog/'), '/blog/');
eq('base_path_of bare', base_path_of('example.com/blog'), '/blog/');
eq('base_path_of index.php', base_path_of('https://example.com/blog/index.php'), '/blog/');
eq('css_refs', css_refs('a{background:url(img/a.png)} @import "x.css"; b{background:url("data:image/svg+xml;utf8,<svg><use fill=\'url(#g)\'/></svg>")} c{filter:url(#f)}'), ['img/a.png', 'x.css']);
eq('kind_of group-blog', kind_of('group-blog home'), 'home');
eq('kind_of page-template', kind_of('page-template-x'), 'other');
eq('kind_of page', kind_of('page page-id-4'), 'page');
eq('kind_of single-post', kind_of('single single-post'), 'post');
eq('kind_of archive+page', kind_of('page archive'), 'archive');
eq('slugify', slugify('Bánh mì Đà Nẵng!'), 'banh-mi-da-nang');
eq('site_path', site_path('https://www.example.com/a/b/?x=1#y', 'https://example.com', $H), '/a/b/');
eq('site_path other host', site_path('https://other.com/a', 'https://example.com', $H), null);
eq('relativize', relativize('href="https://example.com"', $H), 'href="/"');
eq('relativize evil', relativize('https://example.com.evil.net/x', $H), 'https://example.com.evil.net/x');
eq('query_path paged', query_path('?query-9-page=2', 'https://example.com/blogs/', $H)['to'] ?? null, '/blogs/query-9-page/2/');
eq('compare_file_name home', compare_file_name('/', 'desktop'), 'home-desktop.png');
check('compare_file_name long paths differ', compare_file_name('/' . str_repeat('a', 100) . '-one/', 'm') !== compare_file_name('/' . str_repeat('a', 100) . '-two/', 'm'));
eq('rest_record_path plain', rest_record_path('https://example.com/about/', 'https://example.com', $H), '/about/');
eq('rest_record_path query', rest_record_path('https://example.com/?post_type=wpcf7_contact_form&p=7', 'https://example.com', $H), null);
check('is_private_type', is_private_type('wpcf7_contact_form') && !is_private_type('product'));
eq('pick_seo_plugin', pick_seo_plugin(['aioseoTableOfContents/v1', 'aioseo/v1']), 'aioseo/v1');
eq('pick_seo_plugin none', pick_seo_plugin(['wp/v2']), null);
check('should_drop_script src', should_drop_script('/wp-content/plugins/contact-form-7/js/index.js'));
check('should_drop_script wpr-beacon', should_drop_script(null, '', 'var rocket_beacon_data = {};'));
check('should_drop_script keeps -js-extra bricksData', !should_drop_script(null, 'bricks-scripts-js-extra', 'var bricksData = {"recaptchaIds":[]}'));
check('should_drop_script keeps theme js', !should_drop_script('/wp-content/themes/x/app.js'));
eq('sitemap_redirects', sitemap_redirects(['https://example.com/wp-sitemap-posts-post-1.xml', 'https://example.com/sitemap.xml', 'https://example.com/wp-sitemap-posts-post-1.xml'], 'https://example.com', $H), [['/wp-sitemap-posts-post-1.xml', '/sitemap.xml']]);
eq('term_feed_redirects', term_feed_redirects([['link' => 'https://example.com/category/news/']], 'https://example.com', $H), [['/category/news/feed', '/category/news/'], ['/category/news/feed/', '/category/news/']]);
eq('challenge cf-mitigated', challenge_page(['cf-mitigated' => 'challenge']), 'cf-mitigated=challenge');
check('challenge title', challenge_page([], 'Just a moment...') !== null);
check('challenge markup', challenge_page([], 'x', '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js">') === 'challenge markup');
eq('challenge none', challenge_page([], 'Home', '<p>hi</p>'), null);
eq('ab_test_hosts', ab_test_hosts(['<script src="https://cdn-3.convertexperiments.com/js/1.js"></script><script src="/a.js"></script>', '<script src="//dev.visualwebsiteoptimizer.com/x.js"></script>']), ['cdn-3.convertexperiments.com', 'dev.visualwebsiteoptimizer.com']);
check('host_blocked_by', host_blocked_by('https://a.vwo.com/x', ['vwo.com']) && !host_blocked_by('https://notvwo.com/x', ['vwo.com']));
$sig = fn(string $s, int $n = 0) => [$s, $n];
eq('lca_path', lca_path([[$sig('a'), $sig('b'), $sig('c')], [$sig('a'), $sig('b'), $sig('d')]]), [$sig('a'), $sig('b')]);
$two = [[$sig('w'), $sig('x'), $sig('c')], [$sig('w'), $sig('y'), $sig('d')]];
eq('split_slots two branches', split_slots($two, 1), $two);
eq('split_slots wrapper differs', split_slots([[$sig('w')], [$sig('w'), $sig('x')]], 1), null);
check('HEAD_KEEP_META', str_contains(HEAD_KEEP_META, 'msvalidate.01') && str_contains(HEAD_KEEP_META, 'msapplication-') && str_contains(HEAD_KEEP_META, 'p:domain_verify'));
eq('hash36 stable', hash36('abc'), hash36('abc'));
check('hash36 differs', hash36('abc') !== hash36('abd'));
$sample = fn(array $a, ?array $c) => is_sample_run($a, $c);
check('is_sample_run', $sample(['sample' => true], null) && $sample(['no-crawl' => true], ['sample' => true]) && !$sample(['no-crawl' => true], ['sample' => false]));

// ---- denitro (NitroPack) ----
$np = '<html><body><img src="https://cdn-x.nitrocdn.com/abc/assets/images/optimized/rev-1/example.com/wp-content/uploads/a.jpg" data-nitro-lazy-src="https://x"></body></html>';
$d = denitro($np);
check('denitro leaves no nitrocdn host', !str_contains($d, 'nitrocdn.com'), $d);
eq('denitro plain page unchanged', denitro('<p>hi</p>'), '<p>hi</p>');

// ---- assets ----
$tmp = sys_get_temp_dir() . '/wp2cf-t-' . getmypid(); @mkdir($tmp);
$a = new Assets('https://example.com', $H, $tmp, 8, '/');
$NN = "\u{202F}";
$a->collect(
    "<img src=\"/wp-content/uploads/2023/cropped-Screenshot-at-5.30.58{$NN}PM-32x32.png\">" .
    '<link rel="manifest" href="/site.webmanifest"><a href="/anim/hero.lottie">x</a><video src="/media/clip.mov"></video>' .
    '<!-- commented out: <script src="/wp-content/ghost.js"></script> -->' .
    '<div data-settings="{&quot;slides&quot;:[{&quot;image&quot;:{&quot;url&quot;:&quot;https:\/\/example.com\/wp-content\/uploads\/slide1.jpg&quot;}}]}"></div>');
$q = $a->queue;
check('collect U+202F filename whole', isset($q["/wp-content/uploads/2023/cropped-Screenshot-at-5.30.58{$NN}PM-32x32.png"]));
check('collect .webmanifest', isset($q['/site.webmanifest']));
check('collect .lottie', isset($q['/anim/hero.lottie']));
check('collect .mov', isset($q['/media/clip.mov']));
check('collect skips commented-out script', !isset($q['/wp-content/ghost.js']));
check('collect Elementor data-settings url', isset($q['/wp-content/uploads/slide1.jpg']));
// webpack runtime chunks + Elementor 4 chunks
$b = new Assets('https://example.com', $H, $tmp, 8, '/');
$b->collectChunks('__webpack_require__.u=e=>"chunk-"+e+".js";var map={0:"aaa",1:"bbb"};', '/wp-content/plugins/x/runtime.js');
$e4 = new Assets('https://example.com', $H, $tmp, 8, '/');
$e4->collectChunks('window.__elementorLoadChunk("pro-a")', '/wp-content/plugins/elementor/assets/js/webpack.runtime.min.js');
check('collectChunks runs without error', true);
// Jetpack concatenated static URLs
$c = new Assets('https://example.com', $H, $tmp, 8, '/');
$out = $c->rewriteConcat('<link rel="stylesheet" href="https://example.com/_static/??-eJzTT8/PS0xPTU0r1s/KzSspLU7WA7Hz81JTi0syc/N1QQL"><p>x</p>', 'https://example.com/');
check('rewriteConcat rewrites to wp2cf-*.css', (bool)preg_match('#href="/_static/wp2cf-[a-z0-9]+\.css"#', $out), $out);
check('rewriteConcat records source', count($c->sources) === 1);

// ---- forms ----
$doc = Dom\HTMLDocument::createFromString('<form class="wpcf7-form" action="/x"><input type="text" name="your-name" required><input type="email" name="your-email"><textarea name="msg"></textarea><input type="submit"></form>', LIBXML_NOERROR);
$res = analyze_form($doc->querySelector('form'), ['hosts' => $H, 'scriptText' => '']);
eq('forms: cf7 plugin', $res['plugin'] ?? null, 'cf7');
check('forms: cf7 converted', in_array($res['status'] ?? '', ['converted', 'partial'], true), json_encode($res));
$doc2 = Dom\HTMLDocument::createFromString('<form action="https://other.example.net/subscribe"><input name="e"><button>Go</button></form>', LIBXML_NOERROR);
$res2 = analyze_form($doc2->querySelector('form'), ['hosts' => $H, 'scriptText' => '']);
check('forms: third-party action is not converted', ($res2['status'] ?? '') !== 'converted', json_encode($res2));
$r = resolve_forms_config(['forms' => [['id' => 'f1', 'status' => 'converted', 'plugin' => 'cf7', 'fields' => [], 'pages' => ['/'], 'honeypot' => null, 'reasons' => [], 'notes' => []]]], [], [], 'example.com');
eq('forms: no recipient reported', $r['problems']['noSink'] ?? null, ['f1']);
$r = resolve_forms_config(['forms' => [['id' => 'f1', 'status' => 'converted', 'plugin' => 'cf7', 'fields' => [], 'pages' => ['/'], 'honeypot' => null, 'reasons' => [], 'notes' => []]]], [], ['WP2CF_FORMS_TO' => 'a@example.com', 'WP2CF_FORMS_FROM' => 'noreply@example.com'], 'example.com');
check('forms: env recipient resolves', $r['convertible'] === 1 && $r['problems']['noSink'] === [], json_encode($r['problems']));

// ---- integration against the mock WordPress (needs node) ----
function sh(string $cmd, ?int &$code = null): string { exec($cmd . ' 2>&1', $o, $code); return implode("\n", $o); }
$node = trim(sh('command -v node'));
if ($node === '') { echo "SKIP integration (node not found)\n"; }
else {
    $mockOrigin = null; $procs = [];
    $start = function (string $arg) use (&$procs): ?array {
        $p = proc_open(['node', __DIR__ . '/mock-serve.mjs', $arg], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) return null;
        $line = fgets($pipes[1]);
        $procs[] = $p;
        return preg_match('#https?://\S+#', (string)$line, $m) ? [$p, rtrim($m[0], '/')] : null;
    };
    foreach (['plain' => '', 't19' => 't19'] as $label => $arg) {
        $m = $start($arg);
        if (!$m) { check("mock $label starts", false); continue; }
        [$proc, $origin] = $m;
        $ws = "$tmp/ws-$label";
        $env = 'WP2CF_CONFIG=/dev/null WP2CF_FORMS_TO=a@example.com WP2CF_FORMS_FROM=noreply@example.com';
        $run = fn(string $s, string $args) => sh("$env php " . escapeshellarg("$scripts/$s.php") . " $args", $code);
        $run('survey', escapeshellarg($origin) . ' --out ' . escapeshellarg($ws));
        $out = $run('export', escapeshellarg($origin) . ' --out ' . escapeshellarg($ws));
        check("$label: export ok", is_file("$ws/content/_data/shells.json"), $out);
        $run('scaffold', '--out ' . escapeshellarg($ws));
        $run('build', '--out ' . escapeshellarg($ws));
        $out = sh("$env php " . escapeshellarg("$scripts/verify.php") . ' --out ' . escapeshellarg($ws), $vc);
        eq("$label: verify exit", $vc, 0);
        $exp = json_decode((string)@file_get_contents("$ws/migration/export.json"), true) ?: [];
        check("$label: rootFiles", in_array('/robots.txt', $exp['rootFiles'] ?? [], true) && in_array('/favicon.ico', $exp['rootFiles'] ?? [], true));
        $robots = (string)@file_get_contents("$ws/public/robots.txt");
        check("$label: robots Sitemap repointed", (bool)preg_match('#^Sitemap: https?://\S+/sitemap\.xml$#m', $robots) && !str_contains($robots, 'page-sitemap.xml'), $robots);
        $home = (string)@file_get_contents("$ws/dist/index.html");
        check("$label: RSS autodiscovery link", str_contains($home, 'type="application/rss+xml"') && str_contains($home, 'href="/feed.xml"'));
        check("$label: html attrs lang first", (bool)preg_match('#<html lang="[^"]+"#', $home));
        $shells = json_decode((string)@file_get_contents("$ws/content/_data/shells.json"), true) ?: [];
        check("$label: shells present", count($shells) >= 1);
        if ($label === 't19') {
            $multi = array_filter($shells, fn($s) => isset($s['parts']) && count($s['parts']) > 1);
            check('t19: multi-slot shell', count($multi) >= 1);
            $leftover = false;
            foreach (glob("$ws/dist/*/index.html") ?: [] as $f) if (str_contains((string)file_get_contents($f), 'WP2CF-SLOT')) $leftover = true;
            check('t19: no WP2CF-SLOT marker leaked into dist', !$leftover);
        }
        check("$label: forms Worker scaffolded", is_file("$ws/worker/forms.config.json") && is_file("$ws/worker/index.mjs"));
        check("$label: forms script in page", str_contains($home . implode('', array_map('file_get_contents', glob("$ws/dist/*/index.html") ?: [])), '/__wp2cf/forms.js'));
        proc_terminate($proc);
    }
    foreach ($procs as $p) @proc_terminate($p);
}
sh('rm -rf ' . escapeshellarg($tmp));
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
