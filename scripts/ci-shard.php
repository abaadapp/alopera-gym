<?php

/*
 * CI runs the PHP tests on several machines at once (.github/workflows/ci.yml, a matrix of shards). This splits the
 * test files between them: every file in exactly one shard, the shards about equally long, the same split on every
 * run. Each file weighs what it took on a full run (tests/ci-timings.json, seconds); a file not listed there weighs
 * the median. The longest files are placed first, each on the shard with the least so far.
 *
 *   php scripts/ci-shard.php <shards> <index 1..shards> > phpunit.shard.xml   the shard's PHPUnit configuration
 *     (CI then puts it in place of phpunit.xml: artisan test takes no second --configuration)
 *   php scripts/ci-shard.php <shards> --plan                                  every shard's files and weight
 *
 * The configuration is phpunit.xml with its test suites replaced by the shard's files: the same settings, groups and
 * environment. Plain PHP, no Laravel.
 */

$root = dirname(__DIR__);

/** @return list<string> every test file, relative to the project, sorted */
function testFiles(string $root): array
{
    $files = [];
    foreach (['tests/Unit', 'tests/Feature'] as $dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }
    sort($files);

    return $files;
}

/**
 * @param  list<string>  $files
 * @param  array<string, float>  $timings
 * @return list<array{weight: float, files: list<string>}>
 */
function plan(array $files, array $timings, int $shards): array
{
    $known = array_values(array_filter(array_map(fn ($f) => $timings[$f] ?? null, $files), fn ($t) => $t !== null));
    sort($known);
    $median = $known ? $known[intdiv(count($known), 2)] : 1.0;

    $weighted = array_map(fn ($f) => [$f, (float) ($timings[$f] ?? $median)], $files);
    // Heaviest first; equal weights by name, so the split is the same on every machine.
    usort($weighted, fn ($a, $b) => $b[1] <=> $a[1] ?: strcmp($a[0], $b[0]));

    $plan = array_fill(0, $shards, ['weight' => 0.0, 'files' => []]);
    foreach ($weighted as [$file, $weight]) {
        $lightest = 0;
        foreach ($plan as $i => $shard) {
            if ($shard['weight'] < $plan[$lightest]['weight']) {
                $lightest = $i;
            }
        }
        $plan[$lightest]['weight'] += $weight;
        $plan[$lightest]['files'][] = $file;
    }
    foreach ($plan as &$shard) {
        sort($shard['files']);
    }

    return $plan;
}

function configuration(string $root, array $files): string
{
    $xml = (string) file_get_contents($root.'/phpunit.xml');
    $entries = implode("\n", array_map(fn ($f) => '            <file>'.htmlspecialchars($f, ENT_XML1).'</file>', $files));
    $suites = "<testsuites>\n        <testsuite name=\"Shard\">\n{$entries}\n        </testsuite>\n    </testsuites>";
    $out = preg_replace('#<testsuites>.*?</testsuites>#s', $suites, $xml, 1, $count);
    if ($count !== 1) {
        fwrite(STDERR, "phpunit.xml has no <testsuites> block\n");
        exit(1);
    }

    return $out;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $shards = (int) ($argv[1] ?? 0);
    $which = $argv[2] ?? '';
    if ($shards < 1 || ($which !== '--plan' && ((int) $which < 1 || (int) $which > $shards))) {
        fwrite(STDERR, "usage: php scripts/ci-shard.php <shards> <index 1..shards | --plan>\n");
        exit(2);
    }
    $timings = json_decode((string) @file_get_contents($root.'/tests/ci-timings.json'), true);
    $plan = plan(testFiles($root), is_array($timings) ? $timings : [], $shards);

    if ($which === '--plan') {
        foreach ($plan as $i => $shard) {
            printf("shard %d: %d files, ~%ds\n", $i + 1, count($shard['files']), (int) round($shard['weight']));
        }
        exit(0);
    }
    echo configuration($root, $plan[(int) $which - 1]['files']);
}
