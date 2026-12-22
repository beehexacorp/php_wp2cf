<?php
// Prints the final JSON summary of a run. Usage: php summary.php <workspace> [preview-url]
declare(strict_types=1);
require __DIR__ . '/../lib/util.php';
$ws = realpath($argv[1] ?? '.') ?: '.';
$r = fn(string $f) => read_json("$ws/migration/$f", []);
$s = $r('survey.json'); $e = $r('export.json'); $v = $r('verify.json'); $c = $r('compare/report.json');
$d = array_values(array_filter($c, fn($x) => isset($x['diffPct'])));
$skipped = $c[0]['skipped'] ?? false ? "skipped: {$c[0]['reason']}" : ($c ? 'no screenshots succeeded (see migration/compare/report.json)' : 'skipped');
echo json_encode([
    'workspace' => $ws, 'mode' => !empty($e['sample']) ? 'sample (3 pages)' : 'full', 'preview' => ($argv[2] ?? '') ?: null,
    'origin' => $s['origin'] ?? null, 'isWordPress' => $s['isWordPress'] ?? null, 'risks' => $s['risks'] ?? null, 'export' => $e, 'coverage' => $v['coverage'] ?? null,
    'missingOld' => count($v['missingOld'] ?? []), 'brokenInternal' => $v['brokenInternal'] ?? null,
    'assetsLeftOnOrigin' => count($v['assetsLeftOnOrigin'] ?? []), 'pagesWithForms' => $v['pagesWithForms'] ?? null, 'forms' => $v['forms'] ?? null,
    'visual' => $d ? [
        'avgDiffPct' => round(array_sum(array_column($d, 'diffPct')) / count($d), 2),
        'heightMismatches' => count(array_filter($d, fn($x) => !empty($x['heightMismatch']))),
        'blocked' => count(array_filter($c, fn($x) => str_starts_with((string)($x['old'] ?? ''), 'blocked') || str_starts_with((string)($x['new'] ?? ''), 'blocked'))),
        'worst' => array_map(fn($x) => "{$x['viewport']} {$x['path']} {$x['diffPct']}%" . (!empty($x['heightMismatch']) ? " Δ{$x['heightMismatch']}px" : ''), array_slice($d, 0, 5)),
    ] : $skipped,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
