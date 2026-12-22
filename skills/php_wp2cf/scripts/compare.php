<?php
// Step 6 — visual comparison old vs new. Usage:
//   php compare.php --out <workspace> --target <http://127.0.0.1:8800 | https://preview…> [--n 12] [--paths /a/,/b/] [--height 3000] [--css-wait 16] [--keep-ab]
// Needs ext-gd, and a browser: preferably Node + Playwright (scripts/shot.mjs scrolls the page, so lazy-loaded images
// load, and freezes animations); otherwise a Chrome/Chromium binary (WP2CF_CHROME, or on PATH, or a Playwright download)
// driven from the command line — that cannot scroll, so lazy-loaded content may differ between old and new: treat its
// numbers as a rough guide only.
// Screenshots both sites at desktop (1366) and mobile (390), computes the % of differing pixels, writes
// migration/compare/<slug>-<vp>.png (old | new | diff side by side) and migration/compare/report.json.
// The agent then LOOKS at the worst images and fixes templates/CSS.
declare(strict_types=1);
require __DIR__ . '/../lib/util.php';
ini_set('memory_limit', '2G');

$a = cli_args();
$ws = workspace(realpath($a['out'] ?? '.') ?: '.');
if (empty($a['target'])) fail('usage: compare.php --out <dir> --target <url>', 2);
$outDir = $ws['root'] . '/migration/compare';
// No way to take or diff screenshots: still write report.json (one "skipped" row with the reason), so the run's
// summary says why there is no visual check instead of silently showing nothing
$skip = function (string $reason, string $fix) use ($outDir): never {
    rrmdir($outDir);
    write_json($outDir . '/report.json', [['skipped' => true, 'reason' => $reason, 'fix' => $fix]]);
    fail("compare skipped: $reason. $fix", 2);
};
if (!extension_loaded('gd')) $skip('PHP extension gd is not loaded (needed for the pixel diff)', 'Install it, e.g. apt install php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-gd');

function find_chrome(): ?string {
    $c = array_filter([getenv('WP2CF_CHROME') ?: null, 'chromium', 'chromium-browser', 'google-chrome', 'google-chrome-stable', 'chrome']);
    foreach ($c as $b) { $p = trim((string)shell_exec('command -v ' . escapeshellarg($b) . ' 2>/dev/null')); if ($p !== '') return $p; }
    foreach (glob(getenv('HOME') . '/.cache/ms-playwright/chromium-*/chrome-linux*/chrome') ?: [] as $p) return $p;
    return null;
}
$chrome = find_chrome();
$node = trim((string)shell_exec('command -v node 2>/dev/null'));
$usePlaywright = false;
if ($node !== '' && !getenv('WP2CF_NO_PLAYWRIGHT')) {
    $t = sys_get_temp_dir() . '/wp2cf-probe-' . getmypid() . '.json';
    file_put_contents($t, '[]');
    exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/shot.mjs') . ' ' . escapeshellarg($t) . ' 2>/dev/null', $o, $rc);
    @unlink($t);
    $usePlaywright = $rc === 0;
}
if (!$usePlaywright && !$chrome) $skip(
    $node === '' ? 'no browser: Node is not installed (Playwright) and no Chrome/Chromium binary was found'
        : (getenv('WP2CF_NO_PLAYWRIGHT') ? 'no browser: WP2CF_NO_PLAYWRIGHT is set and no Chrome/Chromium binary was found'
        : 'no browser: Playwright is not installed for Node and no Chrome/Chromium binary was found'),
    'Install Playwright (npm i -g playwright && npx playwright install chromium) or a Chrome/Chromium binary, or set WP2CF_CHROME=/path/to/chrome');
logmsg('screenshots via ' . ($usePlaywright ? 'Playwright' : "Chrome CLI ($chrome): no scrolling, numbers are a rough guide"));

$survey = read_json($ws['survey']);
$index = read_json($ws['root'] . '/migration/index.json', []);
rrmdir($outDir);
@mkdir($outDir, 0777, true);
$H = (int)($a['height'] ?? 3000);
// max seconds to wait for delayed CSS (Perfmatters wakes it on interaction or after 15 s); 0 = don't wait
$CSS_WAIT_MS = (int)((isset($a['css-wait']) && $a['css-wait'] !== true && is_numeric($a['css-wait']) ? (float)$a['css-wait'] : 16) * 1000);
const MAX_H = 5000;        // composite PNG shows at most this many px (the diff % covers the whole page)
const MAX_CAPTURE = 16000; // screenshot/scroll cap for extremely tall pages
// A/B-testing scripts (survey.abTesting) only run on the live domain and rewrite the page there (#40): block them on BOTH sides.
$AB_BLOCK = !empty($a['keep-ab']) ? [] : ($survey['abTesting'] ?? []);
if ($AB_BLOCK) fwrite(STDERR, '[compare] blocking A/B-testing hosts on both sides: ' . implode(', ', $AB_BLOCK) . " (--keep-ab to allow)\n");

if (!empty($a['paths'])) $paths = explode(',', (string)$a['paths']);
else {
    $n = (int)($a['n'] ?? 12);
    $byKind = [];
    foreach ($index as $i) $byKind[$i['kind']] ??= $i['permalink'];
    $set = array_flip([read_json($ws['data'] . '/site.json', [])['basePath'] ?? '/', ...array_values($byKind)]);
    $rest = array_values(array_filter(array_column($index, 'permalink'), fn($p) => !isset($set[$p])));
    mt_srand(7);
    while (count($set) < $n && $rest) { $k = mt_rand(0, count($rest) - 1); $set[array_splice($rest, $k, 1)[0]] = true; }
    $paths = array_keys($set);
}

$VIEWPORTS = [['desktop', 1366, null], ['mobile', 390, 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1']];

function shot(string $chrome, string $url, int $w, int $h, ?string $ua, string $file): bool {
    $cmd = [$chrome, '--headless=new', '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--force-device-scale-factor=1',
        "--window-size=$w,$h", '--virtual-time-budget=' . (getenv('WP2CF_WAIT_MS') ?: '15000'), '--run-all-compositor-stages-before-draw', "--screenshot=$file"];
    if ($ua) $cmd[] = "--user-agent=$ua";
    $cmd[] = $url;
    @unlink($file);
    $p = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($p)) return false;
    $t = time();
    while (($s = proc_get_status($p))['running']) { if (time() - $t > 90) { proc_terminate($p, 9); break; } usleep(200000); }
    proc_close($p);
    return is_file($file) && filesize($file) > 0;
}
/** Last row that is not (almost) white — page content height inside the fixed-size screenshot. */
function content_height(GdImage $im): int {
    $w = imagesx($im); $h = imagesy($im);
    for ($y = $h - 1; $y >= 0; $y--) for ($x = 0; $x < $w; $x += 3) {
        $c = imagecolorat($im, $x, $y);
        if ((($c >> 16) & 255) < 250 || (($c >> 8) & 255) < 250 || ($c & 255) < 250) return $y + 1;
    }
    return 1;
}
function load_png(string $f): ?GdImage { $im = @imagecreatefrompng($f); return $im ?: null; }

// jobs: every (viewport, path) × (old, new)
$tmp = sys_get_temp_dir() . '/wp2cf-compare-' . getmypid();
@mkdir($tmp);
$jobs = [];
// query pages were exported under a static path (/blog/?paged=2 → /blog/page/2/): screenshot the old site at its
// original URL (crawl.json queries: static path → old URL)
$oldUrlOf = read_json($ws['root'] . '/migration/crawl.json', [])['queries'] ?? [];
$encPath = fn(string $p) => implode('/', array_map('rawurlencode', explode('/', $p)));
foreach ($VIEWPORTS as [$vp, $w, $ua]) foreach ($paths as $i => $p) {
    $enc = $encPath($p);
    $old = $oldUrlOf[$p] ?? null;
    $oldEnc = $old === null ? $enc : $encPath(explode('?', $old, 2)[0]) . (str_contains($old, '?') ? '?' . explode('?', $old, 2)[1] : '');
    $jobs[] = ['vp' => $vp, 'path' => $p, 'width' => $w, 'ua' => $ua, 'url' => rtrim($survey['origin'], '/') . $oldEnc, 'out' => "$tmp/" . count($jobs) . '-old.png', 'which' => 'old'];
    $jobs[] = ['vp' => $vp, 'path' => $p, 'width' => $w, 'ua' => $ua, 'url' => rtrim((string)$a['target'], '/') . $enc, 'out' => "$tmp/" . count($jobs) . '-new.png', 'which' => 'new'];
}
$done = [];
if ($usePlaywright) {
    file_put_contents("$tmp/jobs.json", json_encode(array_map(fn($j) => ['url' => $j['url'], 'width' => $j['width'], 'height' => 900, 'ua' => $j['ua'], 'out' => $j['out'], 'block' => $AB_BLOCK, 'cssWait' => $CSS_WAIT_MS], $jobs)));
    $out = shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/shot.mjs') . ' ' . escapeshellarg("$tmp/jobs.json") . ' 2>&1');
    foreach (json_decode(trim((string)preg_replace('/^.*\n(?=\[)/s', '', (string)$out)), true) ?: [] as $r) $done[$r['out']] = $r;
} else {
    foreach ($jobs as $j) $done[$j['out']] = ['ok' => shot($chrome, $j['url'], $j['width'], $H, $j['ua'], $j['out']), 'status' => 'ok'];
}

$report = [];
for ($k = 0; $k < count($jobs); $k += 2) {
    [$jo, $jn] = [$jobs[$k], $jobs[$k + 1]];
    $so = $done[$jo['out']] ?? ['ok' => false]; $sn = $done[$jn['out']] ?? ['ok' => false];
    $okO = !empty($so['ok']); $okN = !empty($sn['ok']);
    $st = fn(array $x, bool $ok) => $ok ? 'ok' : (str_starts_with((string)($x['status'] ?? ''), 'blocked') ? $x['status'] : ($usePlaywright && !empty($x['status']) ? $x['status'] : 'screenshot failed'));
    $r = ['path' => $jo['path'], 'viewport' => $jo['vp'], 'old' => $st($so, $okO), 'new' => $st($sn, $okN)];
    $A = $okO ? load_png($jo['out']) : null; $B = $okN ? load_png($jn['out']) : null;
    if ($A && $B) {
        $w = $jo['width'];
        if ($usePlaywright) { $hA = (int)($so['height'] ?? imagesy($A)); $hB = (int)($sn['height'] ?? imagesy($B)); } else { $hA = content_height($A); $hB = content_height($B); }
        // a page whose JS runs a layout away (e.g. masonry on mobile: 7,000,000 px tall) cannot be diffed meaningfully
        $runaway = $usePlaywright && max($hA, $hB) > 2 * MAX_CAPTURE && max($hA, $hB) > 10 * min($hA, $hB);
        if ($runaway) $r['unreliable'] = ($hA > $hB ? 'old' : 'new') . " page height " . max($hA, $hB) . "px vs " . min($hA, $hB) . "px: layout runaway on that side, not diffed";
        else {
            // diff the WHOLE page (a missing/extra region on one side counts against white); the composite PNG shows at most the top MAX_H px
            $capA = imagesy($A); $capB = imagesy($B);
            $hFull = $usePlaywright ? max($capA, $capB) : min($H, max($hA, $hB));
            $hImg = min($hFull, MAX_H);
            $out = imagecreatetruecolor($w * 3 + 20, $hImg);
            imagefill($out, 0, 0, imagecolorallocate($out, 136, 136, 136));
            $white = imagecolorallocate($out, 255, 255, 255);
            imagefilledrectangle($out, 0, 0, $w - 1, $hImg - 1, $white); imagefilledrectangle($out, $w + 10, 0, 2 * $w + 9, $hImg - 1, $white);
            imagecopy($out, $A, 0, 0, 0, 0, $w, min($hImg, $capA)); imagecopy($out, $B, $w + 10, 0, 0, 0, $w, min($hImg, $capB));
            $bad = 0; $wA = imagesx($A); $wB = imagesx($B);
            for ($y = 0; $y < $hFull; $y++) for ($x = 0; $x < $w; $x++) {
                $c1 = ($y < $capA && $x < $wA) ? imagecolorat($A, $x, $y) : 0xFFFFFF; $c2 = ($y < $capB && $x < $wB) ? imagecolorat($B, $x, $y) : 0xFFFFFF;
                $d = abs((($c1 >> 16) & 255) - (($c2 >> 16) & 255)) + abs((($c1 >> 8) & 255) - (($c2 >> 8) & 255)) + abs(($c1 & 255) - ($c2 & 255));
                if ($d > 48) { $bad++; if ($y < $hImg) imagesetpixel($out, $w * 2 + 20 + $x, $y, 0xFF0000); }
                elseif ($y < $hImg) { $g = ((($c1 >> 16) & 255) + (($c1 >> 8) & 255) + ($c1 & 255)) / 3; $v = (int)(200 + $g / 5); imagesetpixel($out, $w * 2 + 20 + $x, $y, ($v << 16) | ($v << 8) | $v); }
            }
            $file = $outDir . '/' . compare_file_name($jo['path'], $jo['vp']);
            imagepng($out, $file);
            $r += ['diffPct' => round(100 * $bad / ($w * $hFull), 2), 'heightOld' => $hA, 'heightNew' => $hB, 'image' => 'migration/compare/' . basename($file)];
            // a height difference means content was added or lost, even when the overlapping pixels match
            $delta = abs($hA - $hB);
            if ($delta > max(50, (int)round(max($hA, $hB) * 0.01))) $r['heightMismatch'] = $delta;
        }
    }
    // images stuck unloaded on the new site that load on the old one: a lazy-load / swiper script did not run. By URL, not by count.
    if (!empty($so['images']) && !empty($sn['images'])) {
        $r['imagesOld'] = $so['images']['unloaded']; $r['imagesNew'] = $sn['images']['unloaded'];
        $extra = array_values(array_diff($sn['images']['urls'], $so['images']['urls']));
        if ($extra) $r['imagesNotLoaded'] = ['extra' => count($extra), 'sample' => array_slice($extra, 0, 8)];
    }
    $report[] = $r;
    logmsg("compare {$jo['vp']} {$jo['path']} → " . (isset($r['unreliable']) ? "NOT DIFFED ({$r['unreliable']})" : ($r['diffPct'] ?? $r['new']) . '%')
        . (isset($r['heightMismatch']) ? " (height Δ{$r['heightMismatch']}px)" : '')
        . (isset($r['imagesNotLoaded']) ? " ({$r['imagesNotLoaded']['extra']} more unloaded images than old: {$r['imagesNotLoaded']['sample'][0]})" : ''));
}
foreach (glob("$tmp/*") ?: [] as $f) @unlink($f);
@rmdir($tmp);
usort($report, fn($x, $y) => ($y['diffPct'] ?? 999) <=> ($x['diffPct'] ?? 999));
write_json($outDir . '/report.json', $report);
$ok = array_filter($report, fn($r) => isset($r['diffPct']));
$blocked = array_filter($report, fn($r) => str_starts_with((string)$r['old'], 'blocked') || str_starts_with((string)$r['new'], 'blocked'));
foreach ($blocked as $b) fwrite(STDERR, "[compare] WARNING {$b['viewport']} {$b['path']} not compared — old: {$b['old']}, new: {$b['new']}\n");
$unreliable = array_filter($report, fn($r) => isset($r['unreliable']));
foreach ($unreliable as $u) fwrite(STDERR, "[compare] WARNING {$u['viewport']} {$u['path']} not compared — {$u['unreliable']}\n");
echo json_encode(['samples' => count($report), 'avgDiffPct' => $ok ? round(array_sum(array_column($ok, 'diffPct')) / count($ok), 2) : null,
    'blocked' => count($blocked), 'unreliable' => count($unreliable),
    'heightMismatches' => count(array_filter($report, fn($r) => isset($r['heightMismatch']))),
    'imageProblems' => count(array_filter($report, fn($r) => isset($r['imagesNotLoaded']))), 'worst' => array_slice($report, 0, 6)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
