<?php

declare(strict_types=1);

namespace ScraperCheck;

/**
 * Letting the check's box through a site's Content-Security-Policy, on the check page only.
 */
final class Csp
{
    public static function isPolicy(string $header): bool
    {
        return in_array(strtolower(trim($header)), ['content-security-policy', 'content-security-policy-report-only'], true);
    }

    /**
     * @return array<string, list<string>>
     */
    public static function read(string $policy): array
    {
        $out = [];
        foreach (explode(';', $policy) as $part) {
            $words = preg_split('/\s+/', $part, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($words !== []) {
                $out[strtolower($words[0])] ??= array_slice($words, 1);
            }
        }

        return $out;
    }

    /**
     * The same policy, with the provider's scripts and frames let in.
     *
     * One without script-src (or frame-src) goes by a broader one, so that is copied first: a script-src with nothing but
     * the provider in it would shut the site's own scripts out.
     *
     * @param array<string, list<string>> $policy
     *
     * @return array<string, list<string>>
     */
    public static function withCheck(array $policy, string $provider = 'turnstile'): array
    {
        $changed = $policy;
        foreach (['script-src' => ['script-src', 'default-src'], 'frame-src' => ['frame-src', 'child-src', 'default-src'], 'script-src-elem' => ['script-src-elem']] as $name => $places) {
            foreach ($places as $place) {
                if (isset($policy[$place])) {
                    $kept = array_filter($policy[$place], static fn (string $value): bool => $value !== "'none'");
                    $changed[$name] = array_values(array_unique([...$kept, ...Data::read('providers')[$provider]['hosts']]));
                    break;
                }
            }
        }

        return $changed;
    }

    /**
     * The same for a header as it is sent. It may hold several policies, with commas between them.
     */
    public static function header(string $value, string $provider): string
    {
        $all = [];
        foreach (explode(',', $value) as $one) {
            if (trim($one) !== '') {
                $changed = self::withCheck(self::read($one), $provider);
                $all[] = implode('; ', array_map(static fn (string $name, array $values): string => implode(' ', [$name, ...$values]), array_keys($changed), $changed));
            }
        }

        return implode(', ', $all);
    }
}
