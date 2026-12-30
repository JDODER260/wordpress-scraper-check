<?php

declare(strict_types=1);

namespace ScraperCheck\Lists;

/**
 * The ranges of one list or group: IPv4 and IPv6 apart.
 */
final class Both
{
    public readonly Spans $four;
    public readonly Spans $six;

    public function __construct()
    {
        $this->four = new Spans();
        $this->six = new Spans();
    }

    /**
     * @param iterable<string> $networks what isn't an address or a network is left out
     */
    public static function of(iterable $networks): self
    {
        $both = new self();
        foreach ($networks as $text) {
            $both->addNetwork($text);
        }
        $both->join();

        return $both;
    }

    public function addNetwork(string $text): void
    {
        $network = Network::parse($text);
        if ($network !== null) {
            $this->version($network->version())->add($network->first(), $network->last());
        }
    }

    public function version(int $version): Spans
    {
        return $version === 4 ? $this->four : $this->six;
    }

    public function addAll(self $others): void
    {
        $this->four->addAll($others->four);
        $this->six->addAll($others->six);
    }

    public function join(): void
    {
        $this->four->join();
        $this->six->join();
    }

    public function count(): int
    {
        return $this->four->count() + $this->six->count();
    }
}
