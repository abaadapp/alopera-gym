<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** ZKTeco PUSH capture: a listed device's requests are recorded and answered "OK"; anything else is a 404. */
class ZkPushCaptureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/zkpush-'.getmypid());
        File::deleteDirectory($this->dir);
        config([
            'logging.channels.zkpush.path' => $this->dir.'/zkpush.log',
            'services.zk_push.capture_serials' => ['AJE1260501144'],
            'services.zk_push.capture_max_bytes' => 32,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function logged(): string
    {
        $files = File::glob($this->dir.'/zkpush*.log');

        return $files ? File::get($files[0]) : '';
    }

    public function test_a_listed_device_is_recorded_and_answered_ok(): void
    {
        $this->get('/iclock/cdata?SN=AJE1260501144&options=all&pushver=3.1.6')
            ->assertOk()->assertSeeText('OK')->assertHeader('Content-Type', 'text/plain; charset=UTF-8');

        $this->call('POST', '/iclock/cdata?SN=AJE1260501144&table=rtlog', [], [], [], ['CONTENT_TYPE' => 'text/plain'], "time=2026-12-04 10:00:00\tpin=7\tevent=0")
            ->assertOk()->assertSeeText('OK');

        $log = $this->logged();
        $this->assertStringContainsString('zkpush GET /iclock/cdata', $log);
        $this->assertStringContainsString('"pushver":"3.1.6"', $log);
        $this->assertStringContainsString('zkpush POST /iclock/cdata', $log);
        $this->assertStringContainsString('pin=7', $log);
    }

    public function test_a_long_body_is_cut(): void
    {
        $this->call('POST', '/iclock/cdata?SN=AJE1260501144&table=ATTPHOTO', [], [], [], [], str_repeat('A', 500))->assertOk();

        $log = $this->logged();
        $this->assertStringContainsString('"bytes":500', $log);
        $this->assertStringContainsString('"truncated":true', $log);
        $this->assertStringNotContainsString(str_repeat('A', 33), $log);
    }

    public function test_an_unlisted_or_missing_serial_is_not_found_and_not_recorded(): void
    {
        $this->get('/iclock/cdata?SN=OTHER123')->assertNotFound();
        $this->get('/iclock/getrequest')->assertNotFound();
        $this->post('/iclock/cdata?SN=OTHER123', ['x' => 'y'])->assertNotFound();

        $this->assertSame('', $this->logged());
    }

    public function test_nothing_is_captured_when_no_serial_is_listed(): void
    {
        config(['services.zk_push.capture_serials' => []]);

        $this->get('/iclock/cdata?SN=AJE1260501144')->assertNotFound();
        $this->assertSame('', $this->logged());
    }
}
