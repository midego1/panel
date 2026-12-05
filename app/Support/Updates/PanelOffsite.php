<?php

namespace App\Support\Updates;

use App\Support\Backups\S3Bucket;
use App\Support\Monitors\HostResolver;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Sends one of the install's backups to an S3 destination: encrypted to the
 * recovery key as it's read (PanelBackupCipher), uploaded in parts once it's
 * bigger than one part, then the oldest beyond the number to keep are
 * removed. Only objects this install named are ever removed:
 * {prefix}/serveros-panel/{install id}/{yyyymmdd-hhmmss}.tar.enc.
 *
 * @phpstan-import-type Settings from S3Bucket
 */
final class PanelOffsite
{
    /** Every part but the last is this size: S3 wants at least 5 MiB, R2 the same size for each. */
    public const int PART_BYTES = 16 * 1024 * 1024;

    private const int TRIES = 3;

    public function __construct(private readonly HostResolver $resolver, private readonly int $partBytes = self::PART_BYTES) {}

    public static function folder(string $installId): string
    {
        return 'serveros-panel/'.$installId;
    }

    /**
     * @param  resource  $in  the backup, as a tar of database.dump, storage.tar.gz and env
     * @param  Settings  $settings
     * @return array{key: string, bytes: int, removed: int, warning: string|null}
     *
     * @throws RuntimeException when the backup didn't get there
     */
    public function send($in, array $settings, string $public, string $folder, string $stamp, int $keep): array
    {
        if (preg_match('/^\d{8}-\d{6}$/', $stamp) !== 1) {
            throw new RuntimeException("{$stamp} isn’t a backup’s name.");
        }
        $bucket = new S3Bucket($settings, $this->resolver);
        $key = $bucket->key("{$folder}/{$stamp}.tar.enc");

        $buffer = '';
        $bytes = 0;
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
            }, $public);

            if ($uploadId === null) {
                $this->retry(fn () => $bucket->put($key, $buffer));
            } else {
                $number = count($etags) + 1;
                $etags[$number] = $this->retry(fn () => $bucket->uploadPart($key, $uploadId, $number, $buffer));
                $bucket->finishUpload($key, $uploadId, $etags);
            }
        } catch (RuntimeException $e) {
            if ($uploadId !== null) {
                $bucket->abortUpload($key, $uploadId);
            }
            throw $e;
        }

        try {
            return ['key' => $key, 'bytes' => $bytes, 'removed' => $this->prune($bucket, $bucket->key($folder), $key, $keep), 'warning' => null];
        } catch (RuntimeException $e) {
            return ['key' => $key, 'bytes' => $bytes, 'removed' => 0, 'warning' => 'The backup got there, but older ones weren’t removed: '.$e->getMessage()];
        }
    }

    /** Removes this install's oldest backups beyond $keep, never the one just sent. */
    private function prune(S3Bucket $bucket, string $folder, string $sent, int $keep): int
    {
        $pattern = '#^'.preg_quote($folder, '#').'/\d{8}-\d{6}\.tar\.enc$#';
        $ours = array_values(array_filter($bucket->keys($folder.'/'), fn (string $k) => preg_match($pattern, $k) === 1));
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
