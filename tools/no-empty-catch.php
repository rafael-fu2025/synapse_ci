<?php

declare(strict_types=1);

/**
 * Empty-catch lint (CWE-390 / OWASP A09:2021 Security Logging and Monitoring Failures).
 *
 * An empty `catch` block discards the failure with no log, no alert and no recovery, so a
 * production outage or an active attack becomes invisible. This lint fails when a statement
 * catches a Throwable and does nothing with it.
 *
 * The gate is a RATCHET, not an allow-list: tools/no-empty-catch-baseline.json records the current
 * ceiling, and the build fails when the count rises above it. The baseline is a ceiling, never an
 * approval — every counted block is an unremediated CWE-390 finding and the number must only go
 * down. Lower it as blocks are fixed.
 *
 * Detection lives in tools/no-empty-catch-detector.php so the regression test can execute the very
 * same code this gate runs.
 *
 * Usage:
 *   php tools/no-empty-catch.php                    # exit 1 when the count exceeds the baseline
 *   php tools/no-empty-catch.php --write-baseline   # re-record the ceiling (only after a real fix)
 *   php tools/no-empty-catch.php --list             # print every empty catch
 */

require_once __DIR__ . '/no-empty-catch-detector.php';

$root      = dirname(__DIR__);
$arguments = $argv ?? [];
$listOnly  = in_array('--list', $arguments, true);
$write     = in_array('--write-baseline', $arguments, true);

$found = findEmptyCatches($root);

if ($listOnly) {
    foreach ($found as $key => $line) {
        echo $key . ' (line ' . $line . ')' . PHP_EOL;
    }
    exit(0);
}

$baselinePath = __DIR__ . '/no-empty-catch-baseline.json';

if ($write) {
    $decoded = is_file($baselinePath)
        ? json_decode((string) file_get_contents($baselinePath), true)
        : null;
    $note = is_array($decoded) && is_string($decoded['note'] ?? null)
        ? $decoded['note']
        : 'Ratchet ceiling, NOT an approval.';

    file_put_contents(
        $baselinePath,
        json_encode(['count' => count($found), 'note' => $note], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL
    );
    echo sprintf('Recorded baseline of %d empty catch block(s).', count($found)), PHP_EOL;
    exit(0);
}

$baseline = 0;
if (is_file($baselinePath)) {
    $decoded  = json_decode((string) file_get_contents($baselinePath), true);
    $baseline = is_array($decoded) ? (int) ($decoded['count'] ?? 0) : 0;
}

$current = count($found);

if ($current > $baseline) {
    fwrite(STDERR, sprintf(
        'Empty-catch lint failed: %d empty catch block(s), baseline is %d. A catch block swallows its exception without logging or recovery (CWE-390).' . PHP_EOL,
        $current,
        $baseline
    ) . PHP_EOL);

    $perFile = [];
    foreach (array_keys($found) as $key) {
        $file = substr($key, 0, (int) strrpos($key, '#'));
        $perFile[$file] = ($perFile[$file] ?? 0) + 1;
    }
    arsort($perFile);
    foreach ($perFile as $file => $count) {
        fwrite(STDERR, sprintf('  %-64s %d', $file, $count) . PHP_EOL);
    }

    fwrite(STDERR, PHP_EOL . 'Log the failure (App\Services\Logging\SafeExceptionLogger) or, if the increase is intentional, re-run with --write-baseline.' . PHP_EOL);
    exit(1);
}

echo sprintf(
    'Empty-catch lint passed (%d empty catch block(s); ratchet baseline %d). The baseline is a ceiling, not an approval: these blocks are tracked for remediation, not endorsed.',
    $current,
    $baseline
), PHP_EOL;
exit(0);
