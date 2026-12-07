<?php

// Usage: php benchmarks/compiler.php /path/to/phase-3.1/src/Cache/AuthorizationCompiler.php [fixture.json]
require __DIR__.'/../src/Cache/AuthorizationSnapshot.php';
require __DIR__.'/../src/Cache/AuthorizationCompiler.php';

use Tetranyble\Kinship\Cache\AuthorizationCompiler;
use Tetranyble\Kinship\Cache\BaselineCompiler;

if (! isset($argv[1]) || ! is_file($argv[1])) {
    fwrite(STDERR, "Supply a trusted Phase 3.1 AuthorizationCompiler.php file.\n");
    exit(1);
}
$source = file_get_contents($argv[1]);
// Isolate the baseline class in the same namespace; only the name is changed.
$source = str_replace('final class AuthorizationCompiler', 'final class BaselineCompiler', $source, $replacements);
if ($replacements !== 1) {
    throw new RuntimeException('Unexpected baseline source.');
}
$tmp = tempnam(sys_get_temp_dir(), 'kinship-baseline-');
try {
    file_put_contents($tmp, $source);
    require $tmp;
} finally {
    unlink($tmp);
}
$now = strtotime('2026-12-06 12:00:00 UTC');
if (isset($argv[2])) {
    $rows = json_decode(file_get_contents($argv[2]), false, 512, JSON_THROW_ON_ERROR);
} else {
    $rows = [];
    for ($unit = 1; $unit <= 300; $unit++) {
        $rows[] = (object) ['name' => null, 'unit_id' => $unit, 'starts_at' => null, 'expires_at' => null];
        for ($permission = 1; $permission <= 160; $permission++) {
            $rows[] = (object) ['name' => 'permission.'.$permission, 'unit_id' => $unit,
                'starts_at' => '2026-12-01 12:00:00', 'expires_at' => '2026-12-20 12:00:00'];
        }
    }
}
$cases = ['phase_3_1' => new BaselineCompiler, 'phase_3_2' => new AuthorizationCompiler];
foreach ([$now, $now - 86400, $now + 14 * 86400] as $date) {
    if ($cases['phase_3_1']->compile($rows, $date)->payload() !== $cases['phase_3_2']->compile($rows, $date)->payload()) {
        throw new LogicException('Snapshot payload mismatch.');
    }
}
$times = ['phase_3_1' => [], 'phase_3_2' => []];
for ($i = 0; $i < 9; $i++) {
    foreach ($i % 2 ? array_reverse($cases, true) : $cases as $name => $compiler) {
        $start = hrtime(true);
        $snapshot = $compiler->compile($rows, $now);
        $times[$name][] = (hrtime(true) - $start) / 1e6;
        unset($snapshot);
    }
}
$median = [];
foreach ($times as $name => $samples) {
    sort($samples);
    $median[$name] = $samples[4];
}
echo json_encode(['php' => PHP_VERSION, 'rows' => count($rows), 'samples_ms' => $times,
    'median_ms' => $median, 'speedup' => $median['phase_3_1'] / $median['phase_3_2'],
    'identical_payload_at_three_times' => true], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
