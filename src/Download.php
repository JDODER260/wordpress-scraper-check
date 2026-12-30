<?php

declare(strict_types=1);

namespace ScraperCheck\WordPress;

use ScraperCheck\Data;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The two things this asks of the internet, the way WordPress does it: a list, and whether a visitor passed.
 */
final class Download
{
    private const BIGGEST = 80 * 1024 * 1024;       // no list is near this

    /**
     * A list, over https and nothing else, in a file that goes when PHP ends.
     *
     * @return resource
     */
    public static function fetch(string $url)
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $path = wp_tempnam('scraper-check');
        register_shutdown_function('wp_delete_file', $path);
        for ($hop = 0; $hop < 6; $hop++) {
            if (!str_starts_with($url, 'https://')) {
                throw new \RuntimeException('only https:// addresses');
            }
            $said = wp_safe_remote_get($url, [
                'timeout' => 120, 'redirection' => 0, 'stream' => true, 'filename' => $path, 'limit_response_size' => self::BIGGEST,
                'user-agent' => 'Mozilla/5.0 (compatible; address list update)',
            ]);
            if (is_wp_error($said)) {
                throw new \RuntimeException($said->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: the settings page escapes it
            }
            $status = (int) wp_remote_retrieve_response_code($said);
            $onward = wp_remote_retrieve_header($said, 'location');
            if ($status >= 300 && $status < 400 && is_string($onward) && $onward !== '') {
                $url = \WP_Http::make_absolute_url($onward, $url);
                continue;
            }
            if ($status !== 200) {
                throw new \RuntimeException("the server said $status"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a number
            }
            clearstatcache(true, $path);
            if (filesize($path) >= self::BIGGEST) {
                throw new \RuntimeException('far too big');
            }
            $file = fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read line by line: some lists are too big for the memory many sites have

            return $file !== false ? $file : throw new \RuntimeException('the temporary file can\'t be read');
        }
        throw new \RuntimeException('sent on too many times');
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<mixed>
     */
    public static function ask(string $url, array $fields): array
    {
        $said = wp_safe_remote_post($url, ['timeout' => 5, 'redirection' => 0, 'body' => $fields]);
        if (is_wp_error($said)) {
            throw new \RuntimeException($said->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: it goes to the log
        }

        return Data::decode(substr(wp_remote_retrieve_body($said), 0, 65536));
    }
}
