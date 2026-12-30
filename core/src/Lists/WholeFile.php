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
        $file = @fopen($part, 'wb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- written piece by piece beside the old file and then swapped in; WP_Filesystem can only write it whole from memory
        if ($file === false) {
            throw new \RuntimeException("$path can't be written"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
        }
        try {
            $fill($file);
            if (!fflush($file)) {
                throw new \RuntimeException("$path can't be written"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
            }
            fclose($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- written piece by piece beside the old file and then swapped in; WP_Filesystem can only write it whole from memory
            self::swap($part, $path);
        } finally {
            if (is_resource($file)) {
                fclose($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- written piece by piece beside the old file and then swapped in; WP_Filesystem can only write it whole from memory
            }
            if (is_file($part)) {
                @unlink($part); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- written piece by piece beside the old file and then swapped in; WP_Filesystem can only write it whole from memory
            }
        }
    }

    public static function folder(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0755, true) && !is_dir($path)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- written piece by piece beside the old file and then swapped in; WP_Filesystem can only write it whole from memory
            throw new \RuntimeException("the folder $path can't be made"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
        }
    }

    /**
     * @param resource $file
     */
    public static function put($file, string $bytes): void
    {
        if (@fwrite($file, $bytes) !== strlen($bytes)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- written piece by piece beside the old file and then swapped in; WP_Filesystem can only write it whole from memory
            throw new \RuntimeException('the disk is full, or the file can\'t be written'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
        }
    }

    /**
     * Windows says no while somebody has the old file open for a moment, so it is asked a few times.
     */
    private static function swap(string $part, string $path): void
    {
        for ($try = 1; !@rename($part, $path); $try++) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- written piece by piece beside the old file and then swapped in; WP_Filesystem can only write it whole from memory
            if ($try === 20) {
                throw new \RuntimeException("$path can't be replaced"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
            }
            usleep(50_000);
        }
    }
}
