<?php

namespace Tests\Feature;

use App\Core\Support\Files\SafeFiles;
use App\Modules\Messaging\Services\MediaStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The private disk's folders are written by two users on the server: PHP-FPM (www-data) and the queue worker (deploy, in
 * the www-data group). A folder SafeFiles makes for a file is the disk's private folder mode (02770: owner and group
 * write, the group passed on) whoever makes it, under any umask. Before, the worker (umask 022) made a month's chat
 * folder 2750 when a client's photo came in, and the panel could not send a file into it (#376).
 */
class SharedFoldersTest extends TestCase
{
    private int $umask;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->umask = umask(0022); // the queue worker's on the server
    }

    protected function tearDown(): void
    {
        umask($this->umask);
        parent::tearDown();
    }

    private function mode(string $path): int
    {
        $full = Storage::disk('local')->path($path);
        clearstatcache(true, $full);

        return fileperms($full) & 07777;
    }

    /** @return list<string> every folder above $path, from the top */
    private function foldersOf(string $path): array
    {
        $parts = array_slice(explode('/', $path), 0, -1);

        return array_map(fn (int $i) => implode('/', array_slice($parts, 0, $i + 1)), array_keys($parts));
    }

    public function test_a_chat_file_s_new_folders_are_the_group_s_to_write_under_umask_022(): void
    {
        $this->assertSame(02770, config('filesystems.disks.local.permissions.dir.private'));

        $path = app(MediaStore::class)->storeBytes('photo bytes', 'image/jpeg', 7);

        $this->assertStringStartsWith('whatsapp/7/', $path);
        $this->assertCount(4, $this->foldersOf($path)); // whatsapp, the club, the year, the month
        foreach ($this->foldersOf($path) as $folder) {
            $this->assertSame(02770, $this->mode($folder), $folder);
        }
        $this->assertSame('photo bytes', Storage::disk('local')->get($path));
    }

    public function test_an_upload_s_new_folders_too_and_a_folder_already_there_is_left_as_it_is(): void
    {
        Storage::disk('local')->makeDirectory('tenants/3');
        $before = $this->mode('tenants/3');

        $path = SafeFiles::putUpload(UploadedFile::fake()->create('contract.pdf', 20, 'application/pdf'), 'tenants/3/documents/41');

        $this->assertSame($before, $this->mode('tenants/3'));
        $this->assertSame(02770, $this->mode('tenants/3/documents'));
        $this->assertSame(02770, $this->mode('tenants/3/documents/41'));
        $this->assertTrue(Storage::disk('local')->exists($path));
    }
}
