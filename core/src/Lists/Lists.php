<?php

declare(strict_types=1);

namespace ScraperCheck\Lists;

use ScraperCheck\Data;

/**
 * The address lists a site goes by. The file is opened when first needed, and looked at again later by programs that keep running.
 */
final class Lists
{
    private const RECHECK = 600;        // seconds between looks for a newer file
    private const RECHECK_NONE = 15;    // the same while there is no file at all

    private ?ListsFile $file = null;
    private ?string $which = null;
    private float $looked = -INF;
    /** @var array<string, list<Network>> */
    private static array $fixed = [];

    public function __construct(private readonly string $path)
    {
    }

    /**
     * This computer or a private network: the proxy beside the site, a health check, tests.
     */
    public static function isLocal(Address $address): bool
    {
        $in = static function (string $which) use ($address): bool {
            foreach (self::fixed($which) as $network) {
                if ($network->holdsExactly($address)) {
                    return true;
                }
            }

            return false;
        };

        return $in('local') && !$in('local_except');
    }

    /**
     * Let go of the file, so that it can be replaced, and look again at the next question.
     */
    public function close(): void
    {
        [$this->file, $this->which, $this->looked] = [null, null, -INF];
    }

    /**
     * Without lists Google's crawler can't be told from somebody using its name, so then nobody is asked.
     */
    public function ready(): bool
    {
        return $this->has('search');
    }

    public function has(string $group): bool
    {
        $file = $this->file();

        return $file !== null && $file->count($group, 4) + $file->count($group, 6) > 0;
    }

    public function inside(string $group, Address $address): bool
    {
        return $this->file()?->holds($group, $address) ?? false;
    }

    /**
     * Days since the lists were made, or null without any.
     */
    public function age(): ?float
    {
        return $this->ready() ? (time() - $this->file()->built) / 86400 : null;
    }

    /**
     * @return list<string>
     */
    public function groupsOf(Address $address): array
    {
        return array_values(array_filter(ListsFile::groups(), fn (string $group): bool => $this->inside($group, $address)));
    }

    public function isCloudflare(Address $address): bool
    {
        foreach (self::fixed('cloudflare') as $network) {
            if ($network->holds($address)) {
                return true;
            }
        }

        return $this->inside('cloudflare', $address);
    }

    /**
     * Outside home_countries. False too when it can't be told.
     */
    public function abroad(Address $address): bool
    {
        return ($this->file()?->count('home', $address->version()) ?? 0) > 0 && !$this->inside('home', $address);
    }

    private function file(): ?ListsFile
    {
        $now = hrtime(true) / 1e9;
        if ($now - $this->looked >= ($this->file === null ? self::RECHECK_NONE : self::RECHECK)) {
            $this->looked = $now;
            clearstatcache(true, $this->path);
            $which = $this->path !== '' && is_file($this->path) ? filemtime($this->path) . '-' . filesize($this->path) : null;
            if ($which !== null && $which !== $this->which) {
                try {
                    [$this->file, $this->which] = [ListsFile::open($this->path), $which];
                } catch (BadLists) {
                    // what we have is better
                }
            }
        }

        return $this->file;
    }

    /**
     * @return list<Network>
     */
    private static function fixed(string $which): array
    {
        return self::$fixed[$which] ??= array_values(array_filter(array_map(Network::parse(...), Data::texts('networks', $which))));
    }
}
