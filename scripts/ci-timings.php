<?php

/*
 * Refresh tests/ci-timings.json, the weights scripts/ci-shard.php balances the CI shards by, from a full local run:
 *
 *   php artisan test --log-junit /tmp/junit.xml
 *   php scripts/ci-timings.php /tmp/junit.xml > tests/ci-timings.json
 *
 * Seconds per test file (its test classes' time added), rounded to a tenth, sorted by file. Plain PHP, no Laravel.
 */

$xml = @simplexml_load_file($argv[1] ?? '');
if ($xml === false) {
    fwrite(STDERR, "usage: php scripts/ci-timings.php <junit.xml>\n");
    exit(2);
}
$times = [];
foreach ($xml->xpath('//testsuite[@file]') as $suite) {
    // From any checkout's path (a run in another folder or worktree): the project-relative tests/… part.
    if (! preg_match('#(tests/(?:Unit|Feature)/.+)$#', (string) $suite['file'], $m)) {
        continue;
    }
    $file = $m[1];
    // A class suite holds its own test cases (and data-set suites); count each class once, by its own suite.
    if (! str_ends_with($file, 'Test.php') || $suite->xpath('ancestor::testsuite[@file="'.$suite['file'].'"]')) {
        continue;
    }
    $times[$file] = ($times[$file] ?? 0) + (float) $suite['time'];
}
ksort($times);
echo json_encode(array_map(fn ($t) => round($t, 1), $times), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
