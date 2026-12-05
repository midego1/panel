<?php

namespace App\Support\Updates;

use App\Support\Backups\S3Bucket;
use App\Support\Monitors\HostResolver;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Sends one of the install's backups to an S3 destination, in two steps.
 * send() encrypts it to the recovery key as it's read (PanelBackupCipher)
 * and uploads it, in parts once it's bigger than one part. finish() then
 * removes the oldest beyond the number to keep, and serveros-panel only asks
 * for that once the whole backup was read without an error; otherwise it
 * asks discard() to remove what was sent. Only objects this install named
 * are ever removed: {prefix}/serveros-panel/{install id}/{yyyymmdd-hhmmss}.tar.enc.
 *
 * @phpstan-import-type Settings from S3Bucket
 */
final class PanelOffsite
{
    /** Every part but the last is this size: S3 wants at least 5 MiB, R2 the same size for each. */
    public const int PART_BYTES = 16 * 1024 * 1024;

    private const int TRIES = 3;

    /** A tar ends with two empty 512-byte blocks. */
    private const int TAR_END = 1024;

    public function __construct(private readonly HostResolver $resolver, private readonly int $partBytes = self::PART_BYTES) {}

    public static function folder(string $installId): string
    {
        return 'serveros-panel/'.$installId;
    }

    /**
     * Encrypts and uploads the backup. When the tar doesn't end the way a
     * whole one does, nothing is sent: a short backup never looks whole.
     *
     * @param  resource  $in  the backup, as a tar of database.dump, storage.tar.gz and env
     * @param  Settings  $settings
     * @return array{key: string, bytes: int}
     *
     * @throws Throwable when the backup didn't get there
     */
    public function send($in, array $settings, string $public, string $folder, string $stamp): array
    {
        $bucket = new S3Bucket($settings, $this->resolver);
        $key = self::object($bucket, $folder, $stamp);

        $buffer = '';
        $bytes = 0;
        $size = 0;
        $tail = '';
        $uploadId = null;
        $etags = [];
        try {
            PanelBackupCipher::encrypt($in, function (string $piece) use (&$buffer, &$bytes, &$uploadId, &$etags, $bucket, $key): void {
                $buffer .= $piece;
                $bytes += strlen($piece);
                // A full part goes once more follows it, so the last part is never empty.
                while (strlen($buffer) > $this->partBytes) {
                    $uploadId ??= $bucket->startUpload($key);
                    $number = count($etags) + 1;
                    $etags[$number] = $this->retry(fn () => $bucket->uploadPart($key, $uploadId, $number, substr($buffer, 0, $this->partBytes)));
                    $buffer = substr($buffer, $this->partBytes);
                }
            }, $public, function (string $chunk, bool $last) use (&$size, &$tail): void {
                $size += strlen($chunk);
                $tail = substr($tail.$chunk, -self::TAR_END);
                if ($last && ($size < self::TAR_END || $size % 512 !== 0 || $tail !== str_repeat("\0", self::TAR_END))) {
                    throw new RuntimeException('The backup from the server ended early, so it wasn’t sent.');
                }
            });

            if ($uploadId === null) {
                $this->retry(fn () => $bucket->put($key, $buffer));
            } else {
                $number = count($etags) + 1;
                $etags[$number] = $this->retry(fn () => $bucket->uploadPart($key, $uploadId, $number, $buffer));
                $bucket->finishUpload($key, $uploadId, $etags);
            }
        } catch (Throwable $e) {
            if ($uploadId !== null) {
                $bucket->abortUpload($key, $uploadId);
            }
            throw $e;
        }

        return ['key' => $key, 'bytes' => $bytes];
    }

    /**
     * After the server read the whole backup without an error: removes this
     * install's oldest beyond $keep, never the one just sent.
     *
     * @param  Settings  $settings
     *
     * @throws RuntimeException
     */
    public function finish(array $settings, string $folder, string $stamp, int $keep): int
    {
        $bucket = new S3Bucket($settings, $this->resolver);
        $sent = self::object($bucket, $folder, $stamp);
        $prefix = $bucket->key($folder);
        $pattern = '#^'.preg_quote($prefix, '#').'/\d{8}-\d{6}\.tar\.enc$#';
        $ours = array_values(array_filter($bucket->keys($prefix.'/'), fn (string $k) => preg_match($pattern, $k) === 1));
        if (! in_array($sent, $ours, true)) {
            throw new RuntimeException("{$stamp}.tar.enc isn’t at the destination, so no older backups were removed.");
        }
        rsort($ours, SORT_STRING);

        $removed = 0;
        foreach (array_slice($ours, max(1, $keep)) as $old) {
            if ($old !== $sent) {
                $bucket->delete($old);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Removes a backup that was sent while the server failed to read it
     * whole, so it can't be mistaken for a good one.
     *
     * @param  Settings  $settings
     *
     * @throws RuntimeException
     */
    public function discard(array $settings, string $folder, string $stamp): void
    {
        $bucket = new S3Bucket($settings, $this->resolver);
        $bucket->delete(self::object($bucket, $folder, $stamp));
    }

    private static function object(S3Bucket $bucket, string $folder, string $stamp): string
    {
        if (preg_match('/^\d{8}-\d{6}$/', $stamp) !== 1) {
            throw new RuntimeException("{$stamp} isn’t a backup’s name.");
        }

        return $bucket->key("{$folder}/{$stamp}.tar.enc");
    }

    /**
     * @template T
     *
     * @param  callable(): T  $request
     * @return T
     */
    private function retry(callable $request): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return $request();
            } catch (RuntimeException $e) {
                if ($try >= self::TRIES) {
                    throw $e;
                }
                Sleep::usleep(500_000 * $try);
            }
        }
    }
}
