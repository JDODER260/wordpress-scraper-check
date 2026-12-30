<?php

declare(strict_types=1);

namespace ScraperCheck\Lists;

use ScraperCheck\Data;
use ScraperCheck\Names;

/**
 * Where the address lists come from, and how to read them.
 *
 * This package contains no lists: your server downloads them from the people who make them. The addresses and terms are in
 * data/sources.json. The ones that are off have terms you must read yourself first; name them in lists_on.
 */
final class Sources
{
    private const YOUR_OWN = ['lines', 'prefixes'];     // the formats extra_lists may have
    private const MOST = '340282366920938463463374607431768211455';

    /**
     * What is wrong with lists_on, lists_off and extra_lists, in words.
     *
     * @param array<mixed> $on
     * @param array<mixed> $off
     * @param array<mixed> $extra
     *
     * @return list<string>
     */
    public static function problems(array $on, array $off, array $extra): array
    {
        $all = Data::read('sources');
        $found = [];
        foreach ([...$on, ...$off] as $name) {
            if (!isset($all[$name])) {
                $found[] = "There is no list called '$name'.";
            }
        }
        foreach ($off as $name) {
            if ($all[$name]['needed'] ?? false) {
                $found[] = "'$name' can't be left out: the check needs it.";
            }
        }
        foreach ($extra as $name => $about) {
            if (!is_array($about) || !isset($about['group'], $about['url']) || array_diff_key($about, ['group' => 1, 'url' => 1, 'format' => 1])) {
                $found[] = "'$name' needs a group and a url (and may have a format).";
            } elseif (!in_array($about['group'], ListsFile::groups(), true) || $about['group'] === 'home') {
                $found[] = "'$name': there is no such group.";
            } elseif (!is_string($about['url']) || !preg_match('~^(https|file)://~', $about['url'])) {
                $found[] = "'$name': only https:// and file:// addresses.";
            } elseif (!in_array($about['format'] ?? 'lines', self::YOUR_OWN, true)) {
                $found[] = "'$name': the format is one of " . implode(', ', self::YOUR_OWN) . '.';
            }
        }

        return $found;
    }

    /**
     * The lists a site uses, by name.
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, array{group: string, url: string, format: string, needed: bool}>
     */
    public static function wanted(array $settings): array
    {
        $found = array_filter(
            Data::read('sources'),
            static fn (array $source, string $name): bool => ($source['on'] || in_array($name, $settings['lists_on'], true))
                && ($source['needed'] || !in_array($name, $settings['lists_off'], true))
                && ($source['group'] !== 'home' || $settings['home_countries']),
            ARRAY_FILTER_USE_BOTH
        );
        foreach ($settings['extra_lists'] as $name => $about) {
            $found[$name] = $about + ['format' => 'lines', 'needed' => false];
        }

        return $found;
    }

    /**
     * A downloaded list as joined ranges.
     *
     * @param resource     $file
     * @param list<string> $homeCountries
     */
    public static function read(string $format, $file, array $homeCountries, Names $names): Both
    {
        rewind($file);
        if ($format === 'lines') {
            return Both::of(self::lines($file));
        }
        if (in_array($format, ['prefixes', 'aws', 'oracle'], true)) {
            $found = Data::decode((string) stream_get_contents($file));

            return Both::of(match ($format) {
                'prefixes' => array_map(static fn (array $p): string => (string) ($p['ipv4Prefix'] ?? $p['ipv6Prefix'] ?? ''), self::part($found, 'prefixes')),
                'aws' => [...array_column(self::part($found, 'prefixes'), 'ip_prefix'), ...array_column(self::part($found, 'ipv6_prefixes'), 'ipv6_prefix')],
                'oracle' => array_column(array_merge(...array_column(self::part($found, 'regions'), 'cidrs')), 'cidr'),
            });
        }
        $both = new Both();
        $codes = array_flip(array_map(strtoupper(...), $homeCountries));
        $matches = $format === 'home' ? static fn (string $code): bool => isset($codes[$code]) : $names->company($format);
        while (($row = fgetcsv($file, null, ',', '"', '')) !== false) {
            if (count($row) > 2) {      // first address, last address (as numbers), and what they are
                [$version, $first, $last] = self::ends((string) $row[0], (string) $row[1]);
                if ($matches((string) ($format === 'home' ? $row[2] : end($row)))) {
                    $both->version($version)->add($first, $last);
                }
            }
        }
        $both->join();

        return $both;
    }

    /**
     * One address or network a line; a CSV's first column; more after a ; # or , is left out.
     *
     * @param resource $file
     *
     * @return \Generator<string>
     */
    private static function lines($file): \Generator
    {
        while (($line = fgets($file)) !== false) {
            $line = trim($line);
            $text = substr($line, 0, strcspn($line, ";#, \t\r\n\v\f"));
            if ($text !== '' && (ctype_digit($text[0]) || str_contains($text, ':'))) {
                yield $text;
            }
        }
    }

    /**
     * @param array<mixed> $found
     *
     * @return array<mixed>
     */
    private static function part(array $found, string $name): array
    {
        return is_array($found[$name] ?? null) ? $found[$name] : throw new \UnexpectedValueException("no $name in it"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
    }

    /**
     * @return array{int, int, int} 4 or 6, and both ends as Number has them
     */
    private static function ends(string $first, string $last): array
    {
        foreach ([$first, $last] as $text) {
            if (!ctype_digit($text) || strlen($text) > 39 || (strlen($text) === 39 && strcmp($text, self::MOST) > 0)) {
                throw new \UnexpectedValueException("an address that can't be"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
            }
        }
        if (strlen($last) < strlen($first) || (strlen($last) === strlen($first) && strcmp($last, $first) < 0)) {
            throw new \UnexpectedValueException("an address that can't be"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
        }
        if (strlen($last) <= 10 && (int) $last <= 0xFFFFFFFF) {
            return [4, (int) $first, (int) $last];
        }

        return [6, Number::sixFromDecimal($first), Number::sixFromDecimal($last)];
    }
}
