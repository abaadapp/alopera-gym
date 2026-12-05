<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * CI splits the PHP tests between machines (scripts/ci-shard.php). A file left out of every shard would never run and
 * CI would still pass, so: every test file in exactly one shard, for any number of shards, and each shard's
 * configuration is phpunit.xml with only its files.
 */
class CiShardTest extends TestCase
{
    private static string $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(__DIR__, 2);
        require_once self::$root.'/scripts/ci-shard.php';
    }

    public function test_every_test_file_is_in_exactly_one_shard(): void
    {
        $files = \testFiles(self::$root);
        $this->assertContains('tests/Unit/CiShardTest.php', $files);
        $this->assertGreaterThan(100, count($files));
        $timings = json_decode((string) file_get_contents(self::$root.'/tests/ci-timings.json'), true);

        foreach ([1, 3, 8, 12] as $shards) {
            $plan = \plan($files, $timings, $shards);
            $placed = array_merge(...array_column($plan, 'files'));
            sort($placed);
            $this->assertSame($files, $placed, "{$shards} shards: each file once");
        }
    }

    public function test_the_split_is_balanced_and_the_same_every_time(): void
    {
        $files = ['tests/Feature/ATest.php', 'tests/Feature/BTest.php', 'tests/Feature/CTest.php', 'tests/Feature/DTest.php', 'tests/Unit/NewTest.php'];
        $timings = ['tests/Feature/ATest.php' => 100, 'tests/Feature/BTest.php' => 60, 'tests/Feature/CTest.php' => 40, 'tests/Feature/DTest.php' => 10];

        $plan = \plan($files, $timings, 2);
        // A 100, then B 60 and the unknown file (the median, 60), then C 40 and D 10, each on the lighter shard.
        $this->assertSame(['tests/Feature/ATest.php', 'tests/Feature/CTest.php'], $plan[0]['files']);
        $this->assertSame(['tests/Feature/BTest.php', 'tests/Feature/DTest.php', 'tests/Unit/NewTest.php'], $plan[1]['files']);
        $this->assertSame([140.0, 130.0], array_column($plan, 'weight'));
        $this->assertSame($plan, \plan(array_reverse($files), $timings, 2));
    }

    public function test_a_shards_configuration_is_phpunit_xml_with_only_its_files(): void
    {
        $xml = \configuration(self::$root, ['tests/Unit/CiShardTest.php', 'tests/Feature/ZkPushTest.php']);
        $doc = simplexml_load_string($xml);
        $this->assertNotFalse($doc);
        $this->assertSame(['tests/Unit/CiShardTest.php', 'tests/Feature/ZkPushTest.php'], array_map('strval', $doc->xpath('//testsuites/testsuite/file')));
        $this->assertCount(0, $doc->xpath('//testsuites/testsuite/directory'));
        $this->assertSame('alopera_gym_testing', (string) $doc->xpath('//php/env[@name="DB_DATABASE"]')[0]['value'], 'the same environment');
        $this->assertSame('spaces-live', (string) $doc->xpath('//groups/exclude/group')[0], 'the same groups');
    }
}
