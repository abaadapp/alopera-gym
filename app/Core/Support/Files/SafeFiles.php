<?php

namespace App\Core\Support\Files;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;

/**
 * Files a record points at (documents, payment proofs, attachments, chat files), kept as they came — never compressed
 * or changed. The disks are set not to throw (config/filesystems.php), so a refused or short write only returns false;
 * here every write is read back and compared (size and SHA-256) before its path is given out, and a write that did
 * not land whole throws FileNotStored and leaves nothing behind.
 *
 * Written inside a database transaction, the file goes again if that transaction rolls back, so no file stays
 * without its record. A file the record no longer points at is removed with deleteAfterCommit(): only once the new
 * one is saved for good, never before.
 */
final class SafeFiles
{
    /** Copies an upload to $folder under $name (the upload's random hash name by default) without reading it into memory. */
    public static function putUpload(UploadedFile $file, string $folder, string $field = 'file', string $disk = 'local', ?string $name = null): string
    {
        $path = trim($folder, '/').'/'.($name ?? $file->hashName());
        self::makeFolders($disk, $path);
        $source = $file->getRealPath();
        $expected = is_string($source) && is_file($source) ? hash_file('sha256', $source) : false;
        $stream = $expected !== false ? fopen($source, 'rb') : false;
        $written = $stream !== false && Storage::disk($disk)->writeStream($path, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }

        return self::verified($disk, $path, $written, $expected, $field);
    }

    public static function putBytes(string $bytes, string $path, string $field = 'file', string $disk = 'local'): string
    {
        self::makeFolders($disk, $path);

        return self::verified($disk, $path, Storage::disk($disk)->put($path, $bytes), hash('sha256', $bytes), $field);
    }

    /** Removes a file no record points at any more: after the surrounding transaction commits, at once outside one. */
    public static function deleteAfterCommit(?string $path, string $disk = 'local'): void
    {
        if ($path) {
            DB::afterCommit(fn () => Storage::disk($disk)->delete($path));
        }
    }

    public static function sha256(string $disk, string $path): ?string
    {
        $stream = Storage::disk($disk)->exists($path) ? Storage::disk($disk)->readStream($path) : null;
        if (! is_resource($stream)) {
            return null;
        }
        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        fclose($stream);

        return hash_final($context);
    }

    /**
     * Makes the folders $path needs on a local disk, each one the disk's private folder mode (owner and group write,
     * config/filesystems.php) whatever the creating process's umask. Two users write these folders on the server:
     * PHP-FPM (www-data) and the queue worker (deploy, in the www-data group). mkdir takes the umask off its mode, so
     * under the worker's 022 a month's chat folder was made 2750 and the panel could not send a file into it (#376).
     * A folder that cannot be made is left to the write that follows, which then fails and throws FileNotStored.
     */
    private static function makeFolders(string $disk, string $path): void
    {
        $mode = config("filesystems.disks.$disk.permissions.dir.private");
        $storage = Storage::disk($disk);
        if (! is_int($mode) || ! $storage instanceof FilesystemAdapter || ! $storage->getAdapter() instanceof LocalFilesystemAdapter) {
            return;
        }

        $dir = rtrim($storage->path(''), '/');
        foreach (array_slice(explode('/', trim($path, '/')), 0, -1) as $part) {
            $dir .= '/'.$part;
            if (is_dir($dir)) {
                continue;
            }
            if (@mkdir($dir, $mode)) {
                @chmod($dir, $mode);
            } elseif (! is_dir($dir)) {
                return; // refused
            } // else made by another process at the same moment, which sets its mode
        }
    }

    private static function verified(string $disk, string $path, bool $written, string|false $expected, string $field): string
    {
        if (! $written || $expected === false || self::sha256($disk, $path) !== $expected) {
            Storage::disk($disk)->delete($path);
            Log::error('file not stored: the disk refused the write or kept only part of it', ['disk' => $disk, 'path' => $path, 'written' => $written]);

            throw new FileNotStored($field);
        }
        DB::afterRollBack(fn () => Storage::disk($disk)->delete($path));

        return $path;
    }
}
