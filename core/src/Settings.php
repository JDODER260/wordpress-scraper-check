<?php

declare(strict_types=1);

namespace ScraperCheck;

use ScraperCheck\Lists\Network;
use ScraperCheck\Lists\Sources;

/**
 * Every setting, with what it is when you leave it out, and what can be wrong with one.
 */
final class Settings
{
    public const DEFAULTS = [
        'enabled' => true,
        // Who draws the check: "turnstile", "hcaptcha" or "recaptcha". The two keys come from them. Without both keys nobody
        // is ever asked. Left out: SCRAPER_CHECK_SITE_KEY and SCRAPER_CHECK_SECRET_KEY in the environment.
        'provider' => 'turnstile',
        'site_key' => '',
        'secret_key' => '',
        // Where the address lists are saved, outside the folder your web server shows. Without that file nobody is ever asked.
        'lists_file' => '',
        // true = the update also downloads the newest names of scrapers from django-scraper-check's page on GitHub.
        'update_names' => false,
        // Lists (by the names in data/sources.json) to leave out, or to add from the ones that are off.
        'lists_off' => [],
        'lists_on' => [],
        // Lists of your own: ['The office VPN' => ['group' => 'vpn', 'url' => 'https://...']]
        'extra_lists' => [],
        // The header your own proxy writes the visitor's address in: "X-Real-IP", or "X-Forwarded-For", which is read from the
        // right. Empty when there is no proxy.
        'address_header' => '',
        // Proxies of yours with public addresses (a load balancer, a CDN). Private ones needn't be here.
        'trusted_proxies' => [],
        // false = Cloudflare isn't in front of this site, so whoever comes from there is a program on its servers.
        'behind_cloudflare' => true,
        // true = count who would be asked, but show the check to nobody.
        'only_watch' => false,
        // true = also ask everybody from outside home_countries. Update the lists after changing those.
        'ask_abroad' => false,
        'home_countries' => ['US'],
        // Addresses or networks: never asked (your own server's, the office's), and always asked.
        'allow_ips' => [],
        'ask_ips' => [],
        // Parts of a browser's name (User-Agent): always asked, and never asked. Anybody can type a name.
        'ask_names' => [],
        'allow_names' => [],
        // Beginnings of addresses that aren't pages: an API, webhooks, downloads. Never asked.
        'exempt_paths' => [],
        // The same, for the folders your files (pictures, scripts, styles) are in.
        'static_paths' => [],
        // Beginnings of addresses that are never taken for hidden files.
        'not_hidden' => [],
        // A cookie EVERY visitor gets on their first page, if your site has one: who never keeps it is a program.
        'visitor_cookie' => '',
        // Beginnings of addresses where a visitor with no cookie and no page before it is asked at once. It can ask real people
        // who open a link from an email or a message.
        'ask_straight_to' => [],
        // Different pages one visitor may open before being asked (again).
        'pages_a_minute' => 60,
        'pages_an_hour' => 600,
        'pass_hours' => 12,
        // Days an address the traffic watcher caught is kept after it was last seen.
        'keep_days' => 30,
        // For who can't do the check: an email address, a phone number, or a page ("/contact/", never asked).
        'contact' => '',
        // The check's own address. The check answers it itself.
        'human_path' => '/are-you-human/',
        // Where things are counted: a Store. null = in files, in a folder beside lists_file.
        'store' => null,
        // Called with the framework's request: true for people who are never asked.
        'signed_in' => null,
        // Called with the framework's request and the reason, when somebody is asked and when somebody passed.
        'on_asked' => null,
        'on_passed' => null,
        // Called with a Page, gives the HTML: your own page in place of the built-in one.
        'template' => null,
        // Called with "warning" or "error" and a text, or a PSR-3 logger. null = PHP's own error log.
        'log' => null,
    ];
    private const FROM_ENVIRONMENT = ['site_key' => 'SCRAPER_CHECK_SITE_KEY', 'secret_key' => 'SCRAPER_CHECK_SECRET_KEY'];
    private const PATHS = ['exempt_paths', 'static_paths', 'not_hidden', 'ask_straight_to'];
    private const NETWORKS = ['allow_ips', 'ask_ips', 'trusted_proxies'];

    /**
     * @param array<mixed> $given
     *
     * @return array<string, mixed> every setting there is
     */
    public static function make(array $given): array
    {
        foreach (self::FROM_ENVIRONMENT as $name => $variable) {
            $given[$name] ??= (string) ($_SERVER[$variable] ?? $_ENV[$variable] ?? getenv($variable)); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- the names of environment variables are fixed
        }
        $wrong = self::problems($given);
        if ($wrong !== []) {
            throw new SettingsError(implode("\n", $wrong)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
        }

        /** @var array<string, mixed> */
        return [...self::DEFAULTS, ...$given];
    }

    /**
     * The settings in a file: JSON, or PHP that returns them.
     *
     * @return array<mixed>
     */
    public static function fromFile(string $path): array
    {
        $found = str_ends_with($path, '.php') ? require $path : json_decode((string) file_get_contents($path), true);

        return is_array($found) ? $found : throw new SettingsError(basename($path) . ' holds no settings.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
    }

    /**
     * What isn't wrong, but means that nobody is asked, or not what you'd think.
     *
     * @param array<string, mixed> $s
     *
     * @return list<string>
     */
    public static function worries(array $s): array
    {
        $found = [];
        if ($s['contact'] !== '' && Page::contactLink($s['contact']) === null) {
            $found[] = 'contact is an email address, a phone number, or a page: "/contact/" or "https://...". It isn\'t shown now.';
        }
        foreach (['exempt_paths', 'static_paths'] as $name) {
            if (in_array('/', $s[$name], true)) {
                $found[] = "$name has \"/\" in it, which every address begins with, so nobody is ever asked. To switch the check off, set enabled to false.";
            }
        }
        if ($s['ask_abroad'] && !$s['home_countries']) {
            $found[] = 'ask_abroad is on without any home_countries, so nobody is asked for being abroad.';
        }
        if ($s['enabled'] && $s['only_watch']) {
            $found[] = 'only_watch is on: it counts who would be asked, and asks nobody.';
        }
        if ($s['enabled'] && ($s['site_key'] === '' || $s['secret_key'] === '')) {
            $found[] = 'site_key and secret_key aren\'t both set, so nobody is asked anything.';
        } elseif ($s['enabled'] && $s['lists_file'] === '') {
            $found[] = 'lists_file isn\'t set, so nobody is asked anything.';
        }

        return $found;
    }

    /**
     * @param array<mixed> $given
     *
     * @return list<string>
     */
    private static function problems(array $given): array
    {
        $wrong = [];
        foreach ($given as $name => $value) {
            if (!array_key_exists($name, self::DEFAULTS)) {
                $also = strtolower((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', '_', (string) $name));
                $wrong[] = "There is no setting called '$name'." . (array_key_exists($also, self::DEFAULTS) ? " It is called '$also'." : '');
            } elseif (($said = self::wrongType($name, $value)) !== null) {
                $wrong[] = $said;
            }
        }
        if ($wrong !== []) {        // the rest would only trip over them
            return $wrong;
        }
        $said = [...self::DEFAULTS, ...$given];
        $providers = array_keys(Data::read('providers'));
        if (!in_array($said['provider'], $providers, true)) {
            $wrong[] = 'provider is one of ' . implode(', ', $providers) . '.';
        }
        foreach (self::PATHS as $name) {
            foreach ($said[$name] as $path) {
                if (!str_starts_with($path, '/')) {
                    $wrong[] = "$name: '$path' doesn't start with a /.";
                }
            }
        }
        foreach (self::NETWORKS as $name) {
            foreach ($said[$name] as $text) {
                if (Network::parse($text) === null) {
                    $wrong[] = "$name: '$text' isn't an address or a network.";
                }
            }
        }
        foreach (Sources::problems($said['lists_on'], $said['lists_off'], $said['extra_lists']) as $text) {
            $wrong[] = "The lists: $text";
        }
        if (!preg_match('~^(/[A-Za-z0-9._\~-]+)+/?\z~', $said['human_path'])) {
            $wrong[] = "human_path is a path of its own on this site, like '/are-you-human/', not '{$said['human_path']}'.";
        }
        $header = $said['address_header'];
        if ($header !== '' && (!preg_match('/^[A-Za-z0-9!#$%&\'*+.^`|~-]+\z/', $header) || stripos($header, 'HTTP-') === 0)) {
            $plain = ucwords(strtolower(strtr((string) preg_replace('/^HTTP[_-]/i', '', $header), '_', '-')), '-');
            $wrong[] = "address_header is the header as it is sent: '$plain'.";
        }

        return $wrong;
    }

    private static function wrongType(string $name, mixed $value): ?string
    {
        $usual = self::DEFAULTS[$name];
        if ($name === 'store') {
            return $value === null || $value instanceof Store ? null : 'store is an object that implements ScraperCheck\Store.';
        }
        if ($name === 'log') {
            return $value === null || is_callable($value) || (is_object($value) && method_exists($value, 'warning')) ? null : 'log is a function or a PSR-3 logger.';
        }
        $right = match (true) {
            $usual === null => $value === null || is_callable($value),
            is_bool($usual) => is_bool($value),
            is_int($usual) => (is_int($value) || is_float($value)) && $value > 0 && $value < INF,
            is_string($usual) => is_string($value),
            default => is_array($value),
        };
        if ($right && is_array($value) && $name !== 'extra_lists') {
            foreach ($value as $one) {
                if (!is_string($one)) {
                    return "$name: " . get_debug_type($one) . " isn't text.";
                }
            }
        }

        return $right ? null : "$name is " . match (true) {
            $usual === null => 'a function.',
            is_bool($usual) => 'true or false.',
            is_int($usual) => 'a number above 0.',
            is_string($usual) => 'text.',
            default => 'a list.',
        };
    }
}
