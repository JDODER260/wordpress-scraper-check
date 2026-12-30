<?php

declare(strict_types=1);

namespace ScraperCheck\Lists;

/**
 * Addresses as whole numbers: an IPv4 address as it is, an IPv6 one as the first half of it.
 *
 * That half is 64 bits without a sign, and PHP's numbers have one. So its highest bit is kept the other way
 * round: then PHP's own <, > and sort() put them in the right order. sixFromBits() goes both ways.
 */
final class Number
{
    public static function ofBytes(string $bytes): int
    {
        return strlen($bytes) === 4 ? self::unpack('N', $bytes) : self::sixFromBits(self::unpack('J', substr($bytes, 0, 8)));
    }

    public static function sixFromBits(int $bits): int
    {
        return $bits ^ PHP_INT_MIN;
    }

    /**
     * The first 64 bits of an IPv6 address written as one decimal number of up to 39 digits, which PHP can't hold.
     */
    public static function sixFromDecimal(string $digits): int
    {
        $parts = [0, 0, 0, 0];      // 32 bits each, the lowest first
        foreach (str_split(str_pad($digits, 45, '0', STR_PAD_LEFT), 9) as $nine) {
            $carry = (int) $nine;
            foreach ($parts as $i => $part) {
                $carry += $part * 1_000_000_000;
                $parts[$i] = $carry & 0xFFFFFFFF;
                $carry >>= 32;
            }
        }

        return self::sixFromBits($parts[3] << 32 | $parts[2]);
    }

    private static function unpack(string $format, string $bytes): int
    {
        $found = unpack($format, $bytes);

        return is_array($found) && is_int($found[1]) ? $found[1] : throw new \LogicException('not an address');
    }
}
