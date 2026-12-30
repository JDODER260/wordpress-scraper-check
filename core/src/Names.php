<?php

declare(strict_types=1);

namespace ScraperCheck;

/**
 * Names: of scrapers, of hosting and VPN companies, and of the AI crawlers for robots.txt.
 *
 * With update_names the update also downloads the newest ones. What comes from there is treated as a stranger's: plain names
 * only, never patterns, not too many, and none that a real browser, a search engine or a link preview has.
 */
final class Names
{
    public const URL = 'https://raw.githubusercontent.com/JDODER260/django-scraper-check/main/scraper_check/data/names.json'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- a list of names in JSON, not a script, style or picture
    private const KINDS = ['scrapers', 'hosting', 'vpn', 'not_hosting', 'robots'];

    /** @var array<string, list<string>>|null */
    private ?array $now = null;
    private ?string $pattern = null;

    /**
     * @param string $downloaded where newer ones are kept, or ""
     */
    public function __construct(private readonly string $downloaded = '')
    {
    }

    /**
     * @return array<string, list<string>>
     */
    public function current(): array
    {
        if ($this->now === null) {
            $this->now = Data::read('names');
            if ($this->downloaded !== '' && is_file($this->downloaded)) {
                try {
                    $this->now = self::checked(Data::decode((string) file_get_contents($this->downloaded)));
                } catch (\UnexpectedValueException | \JsonException) {
                    // what we have is better
                }
            }
        }

        return $this->now;
    }

    public function isScraper(string $agent): bool
    {
        $this->pattern ??= self::anyOf($this->current()['scrapers']);

        return self::has($this->pattern, $agent);
    }

    /**
     * A pattern that finds any of these pieces of text, or "" for no names.
     *
     * @param iterable<string> $names
     */
    public static function anyOf(iterable $names): string
    {
        $pieces = [];
        foreach ($names as $name) {
            if ($name !== '') {
                $pieces[] = preg_quote($name, '~');
            }
        }

        return $pieces === [] ? '' : '~' . implode('|', $pieces) . '~i';
    }

    public static function has(string $pattern, string $text): bool
    {
        return $pattern !== '' && preg_match($pattern, $text) === 1;
    }

    /**
     * The names, or an UnexpectedValueException saying what is wrong with them.
     *
     * @param array<mixed> $found
     *
     * @return array<string, list<string>>
     */
    public static function checked(array $found): array
    {
        $rules = Data::read('rules');
        $out = [];
        foreach (self::KINDS as $kind) {
            $names = $found[$kind] ?? null;
            if (!is_array($names) || !array_is_list($names)) {
                throw new \UnexpectedValueException('not a list of names');
            }
            if (count($names) > $rules['most_names']) {
                throw new \UnexpectedValueException("too many names in $kind"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
            }
            foreach ($names as $name) {
                if (!is_string($name) || !preg_match('~^(?:' . $rules['plain_name'] . ')\z~', $name)) {
                    throw new \UnexpectedValueException("not a plain name in $kind"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
                }
            }
            $out[$kind] = $names;
        }
        foreach ($out['scrapers'] as $name) {
            foreach ($rules['innocent'] as $agent) {
                if (strlen($name) < 5 || stripos($agent, $name) !== false) {
                    throw new \UnexpectedValueException("'$name' would match people's browsers or a search engine"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
                }
            }
        }
        foreach ([...$out['hosting'], ...$out['vpn']] as $name) {
            foreach ($rules['home_companies'] as $home) {
                if (stripos($home, $name) !== false || stripos($name, $home) !== false) {
                    throw new \UnexpectedValueException("'$name' would match people's home connections"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
                }
            }
        }

        return $out;
    }

    /**
     * Keep a downloaded names.json, if there is nothing wrong with it.
     */
    public function save(string $text): void
    {
        $names = self::checked(Data::decode($text));
        Lists\WholeFile::write($this->downloaded, static fn ($file) => Lists\WholeFile::put($file, json_encode($names, JSON_THROW_ON_ERROR)));
        $this->now = $this->pattern = null;
    }

    /**
     * A function that says whether the owner of a network, as the routing tables name it, is a "hosting" or a "vpn" company.
     *
     * @return \Closure(string): bool
     */
    public function company(string $kind): \Closure
    {
        $words = static fn (array $names): string => '~(?<![a-z0-9])(?:' . implode('|', array_map(static fn (string $name): string => preg_quote($name, '~'), $names)) . ')(?![a-z0-9])~i';
        $yes = $words($this->current()[$kind]);
        $no = $words($this->current()['not_hosting']);
        $also = $kind === 'hosting' ? '~' . Data::read('rules')['host_in_it'] . '~i' : '';
        $known = [];        // a company has many networks

        return static function (string $owner) use ($yes, $no, $also, &$known): bool {
            if (!isset($known[$owner])) {
                $plain = strtr($owner, '-_,', '   ');
                $known[$owner] = (self::has($yes, $plain) || self::has($also, $plain)) && !self::has($no, $plain);
            }

            return $known[$owner];
        };
    }
}
