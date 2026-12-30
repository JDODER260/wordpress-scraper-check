<?php

declare(strict_types=1);

namespace ScraperCheck\Lists;

/**
 * Writing a file beside the old one and swapping it in, so that a full disk or a crash leaves the old one.
 */
final class WholeFile
{
    /**
     * @param \Closure(resource): void $fill
     */
    public static function write(string $path, \Closure $fill): void
    {
        self::folder(dirname($path));
        $part = $path . '.' . getmypid() . '.part';
        $file = @fopen($part, 'wb');
        if ($file === false) {
            throw new \RuntimeException("$path can't be written");
        }
        try {
            $fill($file);
            if (!fflush($file)) {
                throw new \RuntimeException("$path can't be written");
            }
            fclose($file);
            self::swap($part, $path);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            if (is_file($part)) {
                @unlink($part);
            }
        }
    }

    public static function folder(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0755, true) && !is_dir($path)) {
            throw new \RuntimeException("the folder $path can't be made");
        }
    }

    /**
     * @param resource $file
     */
    public static function put($file, string $bytes): void
    {
        if (@fwrite($file, $bytes) !== strlen($bytes)) {
            throw new \RuntimeException('the disk is full, or the file can\'t be written');
        }
    }

    /**
     * Windows says no while somebody has the old file open for a moment, so it is asked a few times.
     */
    private static function swap(string $part, string $path): void
    {
        for ($try = 1; !@rename($part, $path); $try++) {
            if ($try === 20) {
                throw new \RuntimeException("$path can't be replaced");
            }
            usleep(50_000);
        }
    }
}
