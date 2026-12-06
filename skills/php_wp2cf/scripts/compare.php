<?php
// Step 6 — visual comparison old vs new. Usage:
//   php compare.php --out <workspace> --target <http://127.0.0.1:8800 | https://preview…> [--n 12] [--paths /a/,/b/] [--height 3000]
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
    file_put_contents("$tmp/jobs.json", json_encode(array_map(fn($j) => ['url' => $j['url'], 'width' => $j['width'], 'height' => 900, 'ua' => $j['ua'], 'out' => $j['out']], $jobs)));
    $out = shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/shot.mjs') . ' ' . escapeshellarg("$tmp/jobs.json") . ' 2>&1');
    foreach (json_decode(trim((string)preg_replace('/^.*\n(?=\[)/s', '', (string)$out)), true) ?: [] as $r) $done[$r['out']] = !empty($r['ok']);
} else {
    foreach ($jobs as $j) $done[$j['out']] = shot($chrome, $j['url'], $j['width'], $H, $j['ua'], $j['out']);
}

$report = [];
for ($k = 0; $k < count($jobs); $k += 2) {
    [$jo, $jn] = [$jobs[$k], $jobs[$k + 1]];
    $okO = !empty($done[$jo['out']]); $okN = !empty($done[$jn['out']]);
    $r = ['path' => $jo['path'], 'viewport' => $jo['vp'], 'old' => $okO ? 'ok' : 'screenshot failed', 'new' => $okN ? 'ok' : 'screenshot failed'];
    $A = $okO ? load_png($jo['out']) : null; $B = $okN ? load_png($jn['out']) : null;
    if ($A && $B) {
        $w = $jo['width'];
        if ($usePlaywright) { $hA = imagesy($A); $hB = imagesy($B); } else { $hA = content_height($A); $hB = content_height($B); }
        $hh = min($usePlaywright ? 5000 : $H, max($hA, $hB));
        $ca = imagecreatetruecolor($w, $hh); $cb = imagecreatetruecolor($w, $hh);
        $white = imagecolorallocate($ca, 255, 255, 255); imagefill($ca, 0, 0, $white); imagefill($cb, 0, 0, imagecolorallocate($cb, 255, 255, 255));
        imagecopy($ca, $A, 0, 0, 0, 0, $w, min($hh, imagesy($A))); imagecopy($cb, $B, 0, 0, 0, 0, $w, min($hh, imagesy($B)));
        $out = imagecreatetruecolor($w * 3 + 20, $hh);
        imagefill($out, 0, 0, imagecolorallocate($out, 136, 136, 136));
        imagecopy($out, $ca, 0, 0, 0, 0, $w, $hh);
        imagecopy($out, $cb, $w + 10, 0, 0, 0, $w, $hh);
        $red = imagecolorallocate($out, 255, 0, 0);
        $bad = 0;
        for ($y = 0; $y < $hh; $y++) for ($x = 0; $x < $w; $x++) {
            $c1 = imagecolorat($ca, $x, $y); $c2 = imagecolorat($cb, $x, $y);
            $d = abs((($c1 >> 16) & 255) - (($c2 >> 16) & 255)) + abs((($c1 >> 8) & 255) - (($c2 >> 8) & 255)) + abs(($c1 & 255) - ($c2 & 255));
            if ($d > 48) { $bad++; imagesetpixel($out, $w * 2 + 20 + $x, $y, 0xFF0000); }
            else { $g = ((($c1 >> 16) & 255) + (($c1 >> 8) & 255) + ($c1 & 255)) / 3; $v = (int)(200 + $g / 5); imagesetpixel($out, $w * 2 + 20 + $x, $y, ($v << 16) | ($v << 8) | $v); }
        }
        $file = $outDir . '/' . (trim($jo['path'], '/') !== '' ? slugify($jo['path']) : 'home') . '-' . $jo['vp'] . '.png';
        imagepng($out, $file);
        $r += ['diffPct' => round(100 * $bad / ($w * $hh), 2), 'heightOld' => $hA, 'heightNew' => $hB, 'image' => 'migration/compare/' . basename($file)];
    }
    $report[] = $r;
    logmsg("compare {$jo['vp']} {$jo['path']} → " . ($r['diffPct'] ?? $r['new']) . '%');
}
foreach (glob("$tmp/*") ?: [] as $f) @unlink($f);
@rmdir($tmp);
usort($report, fn($x, $y) => ($y['diffPct'] ?? 999) <=> ($x['diffPct'] ?? 999));
write_json($outDir . '/report.json', $report);
$ok = array_filter($report, fn($r) => isset($r['diffPct']));
echo json_encode(['samples' => count($report), 'avgDiffPct' => $ok ? round(array_sum(array_column($ok, 'diffPct')) / count($ok), 2) : null, 'worst' => array_slice($report, 0, 6)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
