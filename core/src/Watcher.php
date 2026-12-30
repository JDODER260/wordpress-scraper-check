<?php

declare(strict_types=1);

namespace ScraperCheck;

use ScraperCheck\Lists\Address;

/**
 * The traffic watcher: finds addresses that behave like programs, from what they ask for, and counts.
 *
 * Hidden files: nobody's browser asks for /.env, so one request is enough. Never keeps a cookie: many page loads in a day, and
 * hardly any of them brings back the cookie the site gave out. What it finds gets the check for keep_days after it was last
 * seen, never a block. Nobody is watched where somebody signed in in the last keep_days, or passed in the last pass_hours.
 */
final class Watcher
{
    public const HIDDEN_FILE = 'hidden file';
    public const NO_COOKIE = 'never keeps a cookie';
    private const DAY = 86400;
    private const WINDOWS = [60, 3600];

    private readonly int $keep;
    private readonly int $pass;
    /** @var array<int, int|float> */
    private readonly array $limits;

    /**
     * @param array<string, mixed>  $settings
     * @param \Closure(): float     $clock
     */
    public function __construct(array $settings, private readonly Store $store, private readonly \Closure $clock)
    {
        $this->keep = max(1, (int) ($settings['keep_days'] * self::DAY));
        $this->pass = max(1, (int) ($settings['pass_hours'] * 3600));
        $this->limits = [60 => $settings['pages_a_minute'], 3600 => $settings['pages_an_hour']];
    }

    /**
     * @param list<string> $butNot
     */
    public static function isHidden(string $path, array $butNot = []): bool
    {
        if (!preg_match('~' . Data::text('rules', 'hidden') . '~i', $path)) {
            return false;
        }
        foreach ($butNot as $start) {
            if (stripos($path, $start) === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Page loads without the cookie and with it, over that long: is it a program?
     */
    public static function mostlyWithout(int $without, int $kept, float $seconds): bool
    {
        $rules = Data::read('rules')['watcher'];

        return $without >= $rules['many'] && $seconds >= $rules['spread_seconds'] && $without >= $rules['mostly'] * ($without + $kept);
    }

    public function isWatched(Address $address): bool
    {
        return $this->store->get(self::watched($address)) !== null;
    }

    /**
     * Watch this address from now on. True if it is watched.
     */
    public function catch(Address $address, string $reason, string $detail = ''): bool
    {
        $person = self::person($address);
        if ($this->store->get($person) !== null || $this->store->get("$person:passed") !== null) {
            return false;
        }
        $this->remember($address, $reason, $detail);

        return true;
    }

    /**
     * A watched address came back: its time starts again (written down once an hour at most).
     */
    public function seenAgain(Address $address): void
    {
        if ($this->store->add(self::watched($address) . ':seen', '1', 3600)) {
            $this->remember($address);
        }
    }

    /**
     * Somebody signed in or passed the check here: not watched any more, and not again for a while.
     */
    public function isAPerson(Address $address, bool $signedIn = false): void
    {
        // Passing goes under a name of its own, so that it never shortens the other.
        $this->store->set(self::person($address) . ($signedIn ? '' : ':passed'), '1', $signedIn ? $this->keep : $this->pass);
        $this->store->delete(self::watched($address));
    }

    /**
     * Count this page; true once it is over either limit. Only different pages count: some pages reload themselves every few
     * seconds, and nobody copies a site by reloading.
     */
    public function tooMany(string $who, string $target): bool
    {
        if (!$this->store->add("scraper_check:page:$who:" . substr(hash('sha256', $target), 0, 16), '1', 3600)) {
            return false;
        }
        $over = false;
        foreach ($this->limits as $window => $most) {
            $over = $this->store->incr($this->pages($who, $window), $window + 5) > $most || $over;
        }

        return $over;
    }

    /**
     * Count this page load; true once the address is one that never keeps the cookie.
     */
    public function neverKeepsCookies(Address $address, bool $hasCookie, ?string $route): bool
    {
        $base = "scraper_check:day:{$this->day()}:{$address->name()}";
        if ($hasCookie) {
            $this->store->incr("$base:kept", self::DAY);

            return false;
        }
        $now = ($this->clock)();
        $this->store->add("$base:first", (string) (int) $now, self::DAY);
        $without = $this->store->incr("$base:without", self::DAY);
        $kept = (int) $this->store->get("$base:kept");
        $first = (int) ($this->store->get("$base:first") ?? $now);

        return self::mostlyWithout($without, $kept, $now - $first)
            && $this->catch($address, self::NO_COOKIE, "$without visits" . ($route !== null ? ", last to $route" : ''));
    }

    /**
     * One more check shown (its reason), or "passed", for the owner's daily totals.
     */
    public function tally(string $what): void
    {
        $this->store->incr("scraper_check:tally:{$this->day()}:$what", 366 * self::DAY);
    }

    /**
     * ["2026-12-30" => ["cloud" => 12, "passed" => 1, "ok-cloud" => 1], ...], the newest day first.
     *
     * @return array<string, array<string, int>>
     */
    public function totals(int $days = 7): array
    {
        $reasons = array_keys(Data::read('rules')['why']);
        $kinds = [...$reasons, 'passed', ...array_map(static fn (string $reason): string => "ok-$reason", $reasons)];
        $out = [];
        for ($ago = 0; $ago < $days; $ago++) {
            $day = $this->day($ago);
            $row = [];
            foreach ($kinds as $what) {
                $row[$what] = (int) $this->store->get("scraper_check:tally:$day:$what");
            }
            $out[$day] = array_filter($row);
        }

        return $out;
    }

    /**
     * Everything kept about somebody, for when they ask. Not which pages were opened: that is only kept as fingerprints, for
     * an hour.
     *
     * @return array<string, string>
     */
    public function keptAbout(Address $address): array
    {
        $found = [];
        foreach ($this->names($address) as $key) {
            $value = $this->store->get($key);
            if ($value !== null) {
                $found[$key] = $value;
            }
        }

        return $found;
    }

    public function forgetAbout(Address $address): void
    {
        foreach ($this->names($address) as $key) {
            $this->store->delete($key);
        }
    }

    private function remember(Address $address, string $reason = '', string $detail = ''): void
    {
        $now = (int) ($this->clock)();
        $row = json_decode($this->store->get(self::watched($address)) ?? '', true);
        if (!is_array($row) || !isset($row['last_seen'])) {
            $row = ['reason' => $reason, 'detail' => substr($detail, 0, 200), 'first_seen' => $now];
        }
        $this->store->set(self::watched($address), (string) json_encode([...$row, 'last_seen' => $now], JSON_INVALID_UTF8_SUBSTITUTE), $this->keep);
    }

    private function day(int $ago = 0): string
    {
        return gmdate('Y-m-d', (int) ($this->clock)() - $ago * self::DAY);
    }

    private static function watched(Address $address): string
    {
        return "scraper_check:watched:{$address->name()}";
    }

    private static function person(Address $address): string
    {
        return "scraper_check:person:{$address->name()}";
    }

    private function pages(string $who, int $window, int $ago = 0): string
    {
        return "scraper_check:pages:$window:$who:" . (intdiv((int) ($this->clock)(), $window) - $ago);
    }

    /**
     * @return list<string>
     */
    private function names(Address $address): array
    {
        $names = [self::watched($address), self::watched($address) . ':seen', self::person($address), self::person($address) . ':passed'];
        foreach ([0, 1] as $ago) {
            foreach (['first', 'kept', 'without'] as $what) {
                $names[] = "scraper_check:day:{$this->day($ago)}:{$address->name()}:$what";
            }
            foreach (self::WINDOWS as $window) {
                $names[] = $this->pages($address->text(), $window, $ago);
            }
        }

        return $names;
    }
}
