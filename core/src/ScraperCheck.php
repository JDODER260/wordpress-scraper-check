<?php

declare(strict_types=1);

namespace ScraperCheck;

use ScraperCheck\Lists\Address;
use ScraperCheck\Lists\Lists;
use ScraperCheck\Lists\Network;
use ScraperCheck\Lists\Updater;

/**
 * Who gets the "Are you human?" page, and why.
 *
 * It never blocks anybody: a person always gets the check, passes it once and goes on. And a check that breaks stops nobody:
 * whatever goes wrong in here, the visitor gets the page they came for.
 *
 *     (new ScraperCheck(['site_key' => '...', 'secret_key' => '...', 'lists_file' => '...']))->guard();
 */
final class ScraperCheck
{
    public const BIGGEST_FORM = 65536;
    private const OLD = 30;     // days
    private const CSRF_COOKIES = ['csrftoken', 'csrf_token', 'xsrf-token', '_csrf', 'fastapi-csrf-token', Passes::COOKIE];

    /** @var array<string, mixed> every setting, as in Settings::DEFAULTS */
    public readonly array $settings;
    public readonly Watcher $watcher;
    public readonly Lists $lists;
    public readonly Names $names;
    private readonly Store $store;
    /** @var \Closure(): float */
    private readonly \Closure $clock;
    private readonly \Closure $ask;
    private readonly \Closure $fetch;

    /**
     * @param array<mixed>                                              $settings see Settings::DEFAULTS
     * @param (\Closure(): float)|null                                  $clock    these three are for tests
     * @param (\Closure(string, array<string, string>): array<mixed>)|null $ask
     * @param (\Closure(string): resource)|null                         $fetch
     *
     * @throws SettingsError
     */
    public function __construct(array $settings, ?\Closure $clock = null, ?\Closure $ask = null, ?\Closure $fetch = null)
    {
        $this->settings = $s = Settings::make($settings);
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->ask = $ask ?? Web::ask(...);
        $this->fetch = $fetch ?? Web::fetch(...);
        $this->store = $s['store'] ?? new FileStore(($s['lists_file'] === '' ? sys_get_temp_dir() . '/scraper-check' : $s['lists_file']) . '.counts', clock: $this->clock);
        $this->watcher = new Watcher($s, $this->store, $this->clock);
        $this->lists = new Lists($s['lists_file']);
        $this->names = new Names($s['update_names'] && $s['lists_file'] !== '' ? dirname($s['lists_file']) . '/names.json' : '');
    }

    /**
     * For a site without a framework: ends here with the check when somebody is asked, and does nothing else.
     */
    public function guard(?Request $request = null): void
    {
        if (PHP_SAPI === 'cli' && $request === null) {
            return;
        }
        $answer = $this->check($request ?? Request::fromGlobals());
        if ($answer !== null && !headers_sent()) {
            $answer->send($this);
            exit;
        }
    }

    /**
     * The Answer to send instead of the page, or null for "go on".
     */
    public function check(Request $request): ?Answer
    {
        $own = false;
        try {
            $own = $this->isOwnPage($request);
            if ($own) {
                return $this->human($request);
            }
            [$reason, $address] = $this->look($request);
            if ($reason === '') {
                return null;
            }
            $signedIn = $this->settings['signed_in'];
            if ($signedIn !== null && $signedIn($request->native)) {
                if ($address !== null) {
                    $this->watcher->isAPerson($address, true);
                }

                return null;
            }

            return $this->settle($request, $reason);
        } catch (\Throwable $e) {       // the site matters more than who is reading it
            $this->broke($e);

            // The check's own address has no page behind it. Whoever is there wants to go on.
            return $own ? self::goOn('/') : null;
        }
    }

    // ------------------------------------------------------------------ whose address is it

    /**
     * The visitor's real address, or null when it can't be told for sure, and how that was found out.
     *
     * address_header is read only when the connection comes from this server, a private network or a trusted proxy. Every proxy
     * adds an entry on the right, so it is read from there, past our own proxies, to the first address that isn't ours: anything
     * further left is only what the visitor typed.
     *
     * When that address is Cloudflare's, the visitor is the one Cloudflare names. If it names nobody, nobody is judged: that
     * would be judging everybody at once.
     *
     * @return array{Address|null, string}
     */
    public function trace(Request $request): array
    {
        $s = $this->settings;
        [$address, $how] = [Address::parse($request->remote), 'the connection itself'];
        if ($s['address_header'] !== '' && ($address === null || $this->isOurs($address))) {
            foreach (array_reverse(explode(',', $request->header(strtolower($s['address_header'])))) as $entry) {
                $said = Address::parse(self::withoutPort($entry));
                if ($said === null) {
                    break;
                }
                [$address, $how] = [$said, $s['address_header']];
                if (!$this->isOurs($said)) {
                    break;
                }
            }
        }
        if ($address === null) {
            return [null, 'no address at all'];
        }
        if (Lists::isLocal($address)) {
            return [$address, "$how: this server or a private network"];
        }
        if (self::among($address, $s['trusted_proxies'])) {
            return [null, "one of trusted_proxies, which didn't say who it is"];
        }
        if ($s['behind_cloudflare'] && $this->lists->isCloudflare($address)) {
            $named = Address::parse($request->header('cf-connecting-ip'));
            if ($named !== null && !Lists::isLocal($named)) {
                return [$named, 'CF-Connecting-IP, from Cloudflare'];
            }

            return self::among($address, $s['ask_ips'])
                ? [$address, "$how, one of Cloudflare's own in ask_ips"]
                : [null, "from Cloudflare, which didn't say who it is"];
        }

        return [$address, $how];
    }

    public function isHttps(Request $request): bool
    {
        if ($request->https) {
            return true;
        }
        $said = explode(',', $request->header('x-forwarded-proto'));
        $remote = Address::parse($request->remote);

        return strtolower(trim(end($said))) === 'https' && ($remote === null || $this->isOurs($remote));
    }

    // ------------------------------------------------------------------ the rules

    /**
     * Switched on, and the check itself can work: it has its keys and its lists.
     */
    public function isOn(): bool
    {
        $s = $this->settings;

        return $s['enabled'] && $s['site_key'] !== '' && $s['secret_key'] !== '' && $this->lists->ready();
    }

    /**
     * Whether this is something no check may ever stop. For a site that has a check of its own for everybody.
     */
    public function neverAsked(Request $request): bool
    {
        try {
            return is_string($this->leftAlone($request));
        } catch (\Throwable $e) {
            $this->broke($e);

            return false;
        }
    }

    /**
     * Would this address be asked, and why? It counts nothing.
     *
     * @return array<string, string>
     */
    public function explain(string $text, string $agent = ''): array
    {
        $address = Address::parse($text) ?? throw new \InvalidArgumentException("'$text' isn't an address."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
        $never = $this->letThrough($address, $agent);
        $reason = $never !== '' ? '' : $this->onAList($address, $agent);

        return [
            'Address' => $address->text(),
            'On the lists as' => implode(', ', $this->lists->groupsOf($address)) ?: 'nothing',
            'Asked' => match (true) {
                !$this->isOn() => 'no: the check is off, or has no keys or no lists',
                $never !== '' => "never: $never",
                $reason !== '' => 'yes: ' . self::why()[$reason],
                default => 'not for its address or name. What it does can still change that',
            },
        ];
    }

    /**
     * ["cloud" => "Rented server", ...]
     *
     * @return array<string, string>
     */
    public static function why(): array
    {
        return Data::read('rules')['why'];
    }

    /**
     * @return array{string, Address|null} the reason or "", and whose address could be a person's after all
     */
    private function look(Request $request): array
    {
        if (!$this->isOn()) {
            return ['', null];
        }
        $address = $this->leftAlone($request);
        if (is_string($address)) {
            return ['', null];
        }
        $passed = Passes::read($this->settings['secret_key'], $request->cookies[Passes::COOKIE] ?? '', ($this->clock)());
        if ($passed !== '') {
            // Counted by the pass, not the address: a school behind one address shares no limit, and passing again starts a new
            // count. There is nobody to unwatch, so no address either.
            return [$this->watcher->tooMany("pass:$passed", $request->target) ? 'pages' : '', null];
        }

        return [$this->reason($request, $address), $address];
    }

    /**
     * Why this is never asked, in words, or else the visitor's address.
     */
    private function leftAlone(Request $request): string|Address
    {
        $s = $this->settings;
        if ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return 'not a GET for a page';
        }
        if (self::begins($request->path, [...Data::texts('rules', 'not_pages'), ...$s['exempt_paths'], ...$s['static_paths']])
            || $request->path === (preg_split('/[?#]/', $s['contact'])[0] ?? '')
            || preg_match('~^/sitemap.*\.(?:xml|xml\.gz|txt)\z~s', $request->path)) {
            return 'not a page (exempt_paths, static_paths, robots.txt...)';
        }
        if (Names::has(Names::anyOf($s['allow_names']), $request->agent())) {
            return 'its name is in allow_names';
        }
        [$address] = $this->trace($request);
        if ($address === null) {
            return "its address can't be told";
        }
        if (Lists::isLocal($address)) {
            $this->hiddenVisitors($request);
        }

        return $this->letThrough($address, $request->agent()) ?: $address;
    }

    /**
     * Why nobody at this address is ever asked, in words, or "".
     */
    private function letThrough(Address $address, string $agent): string
    {
        return match (true) {
            Lists::isLocal($address) => 'this server or a private network',
            $this->lists->inside('search', $address) => "a search engine's own crawler",
            // By name only while the lists don't have the monitors' addresses.
            $this->lists->inside('monitors', $address) || (self::rule('monitors', $agent) && !$this->lists->has('monitors')) => 'an uptime monitor',
            self::among($address, $this->settings['allow_ips']) => 'in allow_ips',
            default => '',
        };
    }

    /**
     * What the names, the lists and the traffic watcher have on somebody, before looking at what they do.
     */
    private function onAList(Address $address, string $agent): string
    {
        $s = $this->settings;

        return match (true) {
            $this->names->isScraper($agent) || Names::has(Names::anyOf($s['ask_names']), $agent) => 'name',
            self::among($address, $s['ask_ips']) || $this->lists->inside('scrapers', $address) => 'scraper',
            $this->lists->inside('vpn', $address) => 'vpn',
            // Nobody lives at Cloudflare's: that is a program on its own servers.
            $this->lists->inside('cloud', $address) || $this->lists->isCloudflare($address) => 'cloud',
            $s['ask_abroad'] && $this->lists->abroad($address) => 'abroad',
            $this->watcher->isWatched($address) => 'watcher',
            default => '',
        };
    }

    private function reason(Request $request, Address $address): string
    {
        [$s, $agent] = [$this->settings, $request->agent()];
        if (Watcher::isHidden($request->path, $s['not_hidden'])) {
            $this->watcher->catch($address, Watcher::HIDDEN_FILE);

            return 'watcher';
        }
        if ($this->watcher->tooMany($address->text(), $request->target)) {
            return 'pages';
        }
        $reason = $this->onAList($address, $agent);
        if ($reason === 'watcher') {
            $this->watcher->seenAgain($address);
        }
        if ($reason !== '') {
            return $reason;
        }
        if ($this->isHttps($request) && self::notABrowser($request)) {      // browsers send those headers over https only
            return 'browser';
        }
        if (self::rule('honest', $agent)) {         // bots that say so: link previews, other search engines
            return '';
        }
        if ($s['visitor_cookie'] !== '' && $this->watcher->neverKeepsCookies($address, isset($request->cookies[$s['visitor_cookie']]), $request->route)) {
            return 'watcher';
        }

        return $this->straightThere($request) ? 'direct' : '';
    }

    /**
     * A program: no name, a program's name, or a browser's name without what it always sends.
     */
    private static function notABrowser(Request $request): bool
    {
        $agent = $request->agent();
        if ($agent === '' || self::rule('programs', $agent)) {
            return true;
        }
        if (self::rule('honest', $agent) || !str_starts_with($agent, 'Mozilla/')) {
            return false;
        }
        if (!isset($request->headers['accept-language'])) {
            return true;
        }

        return preg_match('~' . Data::text('rules', 'sends_fetch_mode') . '~', $agent, $version)
            && (int) substr($version[1], 0, 6) >= Data::read('rules')['sends_fetch_mode_since'] && !isset($request->headers['sec-fetch-mode']);
    }

    /**
     * At one of ask_straight_to, from nowhere (typed in, a bookmark, a link in a message) and with no cookie.
     */
    private function straightThere(Request $request): bool
    {
        $s = $this->settings;
        if (!self::begins($request->path, $s['ask_straight_to']) || $request->header('referer') !== '' || ($request->headers['sec-fetch-site'] ?? 'none') !== 'none') {
            return false;
        }

        return $s['visitor_cookie'] !== ''
            ? !isset($request->cookies[$s['visitor_cookie']])
            : array_diff(array_map(strtolower(...), array_map(strval(...), array_keys($request->cookies))), self::CSRF_COOKIES) === [];
    }

    /**
     * Every visitor looks like this server: say so, because then nobody is ever asked.
     */
    private function hiddenVisitors(Request $request): void
    {
        $host = preg_replace('/:\d+\z/', '', $request->header('host'));
        if ($this->settings['address_header'] === '' && !in_array($host, ['', 'localhost', '127.0.0.1', '[::1]'], true)
            && (isset($request->headers['x-forwarded-for']) || isset($request->headers['x-real-ip'])) && $this->store->add('scraper_check:told:header', '1', 86400)) {
            $this->log('warning', "visitors come through a proxy, but address_header isn't set, so nobody is asked anything");
        }
    }

    private function settle(Request $request, string $reason): ?Answer
    {
        $this->watcher->tally($reason);
        $this->call('on_asked', $request, $reason);

        return $this->settings['only_watch'] ? null : $this->page($request, $request->target, why: $reason);
    }

    // ------------------------------------------------------------------ the check's own page

    /**
     * Whether this is the check's own address. Frameworks that look for a page first must ask this before.
     */
    public function isOwnPage(Request $request): bool
    {
        $own = rtrim($request->prefix . $this->settings['human_path'], '/');

        return in_array($request->path, [$own, "$own/", "$own/style.css"], true);
    }

    /**
     * The form posts here, and passing goes on to the page they wanted.
     */
    private function human(Request $request): Answer
    {
        if (str_ends_with($request->path, '/style.css')) {
            return self::sent($request, 200, [['Content-Type', 'text/css; charset=utf-8'], ['Cache-Control', 'public, max-age=86400']], (string) file_get_contents(Data::FOLDER . 'human.css'));
        }
        if (!in_array($request->method, ['GET', 'HEAD', 'POST'], true)) {
            return self::sent($request, 405, [['Content-Type', 'text/plain'], ['Allow', 'GET, HEAD, POST']], '');
        }
        $s = $this->settings;
        $form = $request->method === 'POST' ? $this->form($request) : [];
        $onward = Page::nextPath($form['next'] ?? self::fields($request->query)['next'] ?? '/');
        if (!$this->isOn()) {
            return self::goOn($onward);
        }
        if ($request->method !== 'POST') {
            return $this->page($request, $onward, 200);
        }
        $why = isset(self::why()[$form['why'] ?? '']) ? $form['why'] : '';
        if (!$this->verify($form[$this->provider()['field']] ?? '')) {
            return $this->page($request, $onward, why: $why, failed: true);
        }
        $seconds = (int) ($s['pass_hours'] * 3600);
        $answer = self::goOn($onward);
        $answer->headers[] = ['Set-Cookie', Passes::header(Passes::make($s['secret_key'], ($this->clock)() + $seconds), $seconds, $this->isHttps($request))];
        try {
            $this->call('on_passed', $request, $why);
            [$address] = $this->trace($request);
            if ($address !== null && !Lists::isLocal($address)) {
                $this->watcher->isAPerson($address);
            }
            $this->watcher->tally('passed');
            if ($why !== '') {
                $this->watcher->tally("ok-$why");
            }
        } catch (\Throwable $e) {       // they passed, whatever the store does
            $this->broke($e);
        }

        return $answer;
    }

    /**
     * True if the provider says so, or can't be asked: a person must always be able to go on. The visitor's address isn't sent
     * along. None of them needs it.
     */
    private function verify(string $token): bool
    {
        if ($token === '' || strlen($token) > 8192) {
            return false;
        }
        try {
            $said = ($this->ask)($this->provider()['verify_url'], ['secret' => $this->settings['secret_key'], 'response' => $token]);
            $passed = ($said['success'] ?? null) === true;
            $errors = implode(' ', array_filter((array) ($said['error-codes'] ?? []), is_string(...)));
        } catch (\Throwable $e) {       // down, slow, or an answer that makes no sense
            $this->log('warning', "{$this->settings['provider']} could not check a visitor (" . $e::class . '); letting them through');

            return true;
        }
        if (!$passed && str_contains($errors, 'secret')) {
            $this->log('error', 'secret_key is wrong, so everybody who answers the check gets through');

            return true;
        }

        return $passed;
    }

    /**
     * @return array<string, string>
     */
    private function form(Request $request): array
    {
        $body = $request->body(self::BIGGEST_FORM + 1);
        $isForm = str_starts_with($request->header('content-type'), 'application/x-www-form-urlencoded');

        return $isForm && strlen($body) <= self::BIGGEST_FORM ? self::fields($body) : [];
    }

    /**
     * The first of each name. PHP's own reading would take the last, and make lists of some.
     *
     * @return array<string, string>
     */
    private static function fields(string $text): array
    {
        $pieces = explode('&', $text);
        $out = [];
        foreach (count($pieces) > 50 ? [] : $pieces as $piece) {
            [$name, $value] = [...explode('=', $piece, 2), ''];
            if ($value !== '') {
                $out[urldecode($name)] ??= urldecode($value);
            }
        }

        return $out;
    }

    /**
     * The check itself. 403 so no search engine or cache keeps it as the page that was asked for.
     */
    private function page(Request $request, string $onward, int $status = 403, string $why = '', bool $failed = false): Answer
    {
        $s = $this->settings;
        $action = $request->prefix . $s['human_path'];
        $lang = Page::language($request->header('accept-language'));
        $page = new Page(
            $action, rtrim($action, '/') . '/style.css', Page::nextPath($onward), $why, $failed, $s['site_key'], $this->provider(),
            Page::contactLink($s['contact']), $lang, Data::read('words')[$lang], $request->nonce
        );
        $html = $s['template'] !== null ? (string) $s['template']($page) : $page->html();

        return self::sent($request, $status, [['Content-Type', 'text/html; charset=utf-8'], ...Page::NO_STORE], $html, true);
    }

    /**
     * @param list<array{string, string}> $headers
     */
    private static function sent(Request $request, int $status, array $headers, string $body, bool $asking = false): Answer
    {
        return new Answer($status, [...$headers, ['Content-Length', (string) strlen($body)]], $request->method === 'HEAD' ? '' : $body, $asking);
    }

    private static function goOn(string $where): Answer
    {
        $location = preg_replace_callback('~[^A-Za-z0-9/:;?#\[\]@!$&\'()*+,=%._\~-]~', static fn (array $found): string => rawurlencode($found[0]), $where);

        return new Answer(303, [['Location', (string) $location], ['Content-Type', 'text/plain'], ['Cache-Control', 'no-store'], ['Content-Length', '0']]);
    }

    // ------------------------------------------------------------------ for the owner

    /**
     * A Content-Security-Policy header with the check's box let in: for the check page only.
     */
    public function csp(string $policy): string
    {
        return Csp::header($policy, $this->settings['provider']);
    }

    /**
     * robots.txt's part for the AI crawlers. $allow stays open to them.
     *
     * @param list<string> $allow
     *
     * @return list<string>
     */
    public function robotsLines(array $allow = []): array
    {
        return [
            '# AI crawlers: please stay out.',
            ...array_map(static fn (string $name): string => "User-agent: $name", $this->names->current()['robots']),
            ...array_map(static fn (string $path): string => "Allow: $path", $allow),
            'Disallow: /',
        ];
    }

    /**
     * Download every list now. Lists\Refused if they aren't good enough; the old file is kept then.
     *
     * @param (\Closure(string): void)|null $say
     *
     * @return array<string, int>
     */
    public function updateLists(?\Closure $say = null): array
    {
        return Updater::update($this->settings, $this->names, $this->fetch, $say ?? static function (string $text): void {
        }, $this->lists);
    }

    /**
     * What isn't wrong, but means that nobody is asked, or not what you'd think.
     *
     * @return list<string>
     */
    public function worries(): array
    {
        $found = Settings::worries($this->settings);
        $age = $this->lists->age();
        if ($this->settings['lists_file'] !== '' && $age === null) {
            $found[] = 'There are no address lists yet, so nobody is asked anything.';
        } elseif ($age > self::OLD) {
            $found[] = 'The address lists are over ' . self::OLD . ' days old. Addresses change hands, so people get asked for nothing. Update them every week.';
        }

        return $found;
    }

    // ------------------------------------------------------------------ small things

    /**
     * @return array<string, mixed>
     */
    private function provider(): array
    {
        return Data::read('providers')[$this->settings['provider']];
    }

    private function isOurs(Address $address): bool
    {
        return Lists::isLocal($address) || self::among($address, $this->settings['trusted_proxies']);
    }

    /**
     * @param list<string> $networks
     */
    private static function among(Address $address, array $networks): bool
    {
        foreach ($networks as $text) {
            if (Network::parse($text)?->holds($address)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $starts
     */
    private static function begins(string $path, array $starts): bool
    {
        foreach ($starts as $start) {
            if (str_starts_with($path, $start)) {
                return true;
            }
        }

        return false;
    }

    private static function rule(string $name, string $text): bool
    {
        return preg_match('~' . Data::text('rules', $name) . '~i', $text) === 1;
    }

    /**
     * Some load balancers write 203.0.113.9:51234 or [2001:db8::1]:51234.
     */
    private static function withoutPort(string $text): string
    {
        $text = trim($text);
        if (str_starts_with($text, '[')) {
            return explode(']', substr($text, 1))[0];
        }

        return substr_count($text, ':') === 1 ? explode(':', $text)[0] : $text;
    }

    private function call(string $setting, Request $request, string $why): void
    {
        try {
            if ($this->settings[$setting] !== null) {
                $this->settings[$setting]($request->native, $why);
            }
        } catch (\Throwable $e) {       // whatever the site's own code does
            $this->broke($e);
        }
    }

    private function broke(\Throwable $e): void
    {
        $this->log('error', "something failed, so this visitor wasn't stopped: " . $e::class . ": {$e->getMessage()} at " . basename($e->getFile()) . ":{$e->getLine()}");
    }

    private function log(string $level, string $text): void
    {
        try {
            $log = $this->settings['log'];
            match (true) {
                $log === null => error_log("scraper-check: $text"), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the plugin gives a log of its own
                is_callable($log) => $log($level, "scraper-check: $text"),
                default => $log->$level("scraper-check: $text"),
            };
        } catch (\Throwable) {
        }
    }
}
