<?php

declare(strict_types=1);

namespace ScraperCheck\Lists;

/**
 * An internet address. IPv6 is looked up by its /64: one home, or one server.
 */
final class Address
{
    private const MAPPED = "\0\0\0\0\0\0\0\0\0\0\xff\xff";     // an IPv4 address dressed as IPv6

    private function __construct(public readonly string $bytes)
    {
    }

    public static function parse(?string $text): ?self
    {
        $text = trim((string) $text, " \t\r\n\v\f");
        if (str_contains($text, ':')) {
            $text = (string) preg_replace('/(?<=.)%[^%]+\z/', '', $text);       // fe80::1%eth0
        }
        $bytes = self::bytesOf($text);
        if ($bytes === null) {
            return null;
        }

        return new self(str_starts_with($bytes, self::MAPPED) ? substr($bytes, 12) : $bytes);
    }

    /**
     * The 4 or 16 bytes of an address. filter_var first: inet_pton takes "01.2.3.4" on some systems.
     */
    public static function bytesOf(string $text): ?string
    {
        if (filter_var($text, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $bytes = inet_pton($text);

        return $bytes === false ? null : $bytes;
    }

    public function version(): int
    {
        return strlen($this->bytes) === 4 ? 4 : 6;
    }

    /**
     * What the lists are searched for. See Number.
     */
    public function number(): int
    {
        return Number::ofBytes($this->bytes);
    }

    public function text(): string
    {
        return (string) inet_ntop($this->bytes);
    }

    /**
     * How it is written down in the store: itself, or its /64.
     */
    public function name(): string
    {
        return $this->version() === 4 ? $this->text() : inet_ntop(substr($this->bytes, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * The 256 addresses an IPv4 address is one of.
     */
    public function around(): ?string
    {
        return $this->version() === 4 ? inet_ntop(substr($this->bytes, 0, 3) . "\0") . '/24' : null;
    }
}
