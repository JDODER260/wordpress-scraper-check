<?php

declare(strict_types=1);

namespace ScraperCheck\Lists;

/**
 * An address, or a network such as 203.0.113.0/24.
 */
final class Network
{
    private function __construct(private readonly string $bytes, private readonly int $length)
    {
    }

    public static function parse(string $text): ?self
    {
        [$address, $length] = [...explode('/', trim($text), 2), null];
        $bytes = Address::bytesOf((string) $address);
        if ($bytes === null) {
            return null;
        }
        $most = strlen($bytes) * 8;
        if ($length === null) {
            return new self($bytes, $most);
        }

        return preg_match('/^\d{1,3}\z/', $length) && (int) $length <= $most ? new self($bytes, (int) $length) : null;
    }

    public function version(): int
    {
        return strlen($this->bytes) === 4 ? 4 : 6;
    }

    public function first(): int
    {
        return $this->end(false);
    }

    public function last(): int
    {
        return $this->end(true);
    }

    /**
     * Whether an address is in it; an IPv6 one goes by its /64.
     */
    public function holds(Address $address): bool
    {
        return $address->version() === $this->version()
            && $address->number() >= $this->first() && $address->number() <= $this->last();
    }

    /**
     * The same to the last bit: ::1 is this computer, ::2 isn't.
     */
    public function holdsExactly(Address $address): bool
    {
        if ($address->version() !== $this->version()) {
            return false;
        }
        [$whole, $bits] = [intdiv($this->length, 8), $this->length % 8];
        if (strncmp($address->bytes, $this->bytes, $whole) !== 0) {
            return false;
        }

        return $bits === 0 || (ord($address->bytes[$whole]) ^ ord($this->bytes[$whole])) >> (8 - $bits) === 0;
    }

    private function end(bool $last): int
    {
        $number = Number::ofBytes($this->bytes);
        if ($this->version() === 4) {
            return self::fill($number, 32 - $this->length, $last);
        }

        return Number::sixFromBits(self::fill(Number::sixFromBits($number), max(0, 64 - $this->length), $last));
    }

    /**
     * The lowest or the highest number that differs from this one only in its last $free bits.
     */
    private static function fill(int $bits, int $free, bool $ones): int
    {
        return $ones ? $bits | ~(-1 << $free) : $bits & (-1 << $free);
    }
}
