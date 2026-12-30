<?php

declare(strict_types=1);

namespace ScraperCheck;

/**
 * Where things are counted and remembered. One that throws stops nobody: the visitor is let through.
 */
interface Store
{
    /** Only if the key isn't there; whether it was put there. */
    public function add(string $key, string $value, int $seconds): bool;

    /** One more. A new key starts at 1 and lives that long. */
    public function incr(string $key, int $seconds): int;

    public function get(string $key): ?string;

    public function set(string $key, string $value, int $seconds): void;

    public function delete(string $key): void;
}
