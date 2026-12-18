<?php

namespace App\Agent\Quota;

/**
 * At most N answers streamed at once: each one keeps an Apache worker busy for its whole length (40 workers, prefork). A slot is an exclusive
 * flock on a small file, so it disappears with the process even when the worker dies. Returns null when all slots are busy.
 */
final class StreamSlots
{
    /** @return resource|null a handle to keep until the answer ends, then pass to release() */
    public static function acquire(?int $max = null)
    {
        $max ??= (int) config('agent.quota.max_streams', 6);
        $dir = storage_path('framework/agent-slots');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        for ($i = 0; $i < $max; $i++) {
            $handle = @fopen("{$dir}/slot{$i}", 'c');
            if ($handle && flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            if ($handle) {
                fclose($handle);
            }
        }

        return null;
    }

    /** @param resource|null $handle */
    public static function release($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
