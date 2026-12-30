<?php

declare(strict_types=1);

namespace ScraperCheck;

/**
 * Remembering who passed: a signed cookie. v1.<id>.<until>.<signature>, the same in every language's version.
 */
final class Passes
{
    public const COOKIE = 'scraper_check_pass';

    public static function make(string $secret, float $until): string
    {
        $text = 'v1.' . bin2hex(random_bytes(8)) . '.' . (int) $until;

        return "$text." . self::signature($secret, $text);
    }

    /**
     * What tells this pass from others, or "" for one that is no good or has run out.
     */
    public static function read(string $secret, string $cookie, float $now): string
    {
        if ($secret === '' || !preg_match('/^(v1\.([0-9a-f]{16})\.([0-9]{1,12}))\.([0-9a-f]{64})\z/', $cookie, $found)) {
            return '';
        }

        return hash_equals(self::signature($secret, $found[1]), $found[4]) && $now < (int) $found[3] ? $found[2] : '';
    }

    public static function header(string $value, int $seconds, bool $https): string
    {
        return self::COOKIE . "=$value; Path=/; Max-Age=$seconds; HttpOnly; SameSite=Lax" . ($https ? '; Secure' : '');
    }

    public static function signature(string $secret, string $text): string
    {
        return hash_hmac('sha256', $text, hash('sha256', "scraper-check pass v1:$secret", true));
    }
}
