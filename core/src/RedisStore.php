<?php

declare(strict_types=1);

namespace ScraperCheck;

/**
 * In Redis, shared by all your servers: new RedisStore($redis), with the phpredis extension or Predis.
 */
final class RedisStore implements Store
{
    private const INCR = "local n = redis.call('INCR', KEYS[1]) if n == 1 then redis.call('EXPIRE', KEYS[1], ARGV[1]) end return n";

    /**
     * @param object $redis connected already: \Redis or \Predis\ClientInterface
     */
    public function __construct(private readonly object $redis)
    {
    }

    public function add(string $key, string $value, int $seconds): bool
    {
        if ($this->redis instanceof \Predis\ClientInterface) {
            return $this->redis->set($key, $value, 'EX', $seconds, 'NX') !== null;
        }

        return (bool) $this->redis->set($key, $value, ['nx', 'ex' => $seconds]);
    }

    public function incr(string $key, int $seconds): int
    {
        if ($this->redis instanceof \Predis\ClientInterface) {
            return (int) $this->redis->eval(self::INCR, 1, $key, $seconds);
        }
        $count = $this->redis->eval(self::INCR, [$key, $seconds], 1);

        return is_int($count) ? $count : throw new \RuntimeException('Redis: ' . $this->redis->getLastError());
    }

    public function get(string $key): ?string
    {
        $found = $this->redis->get($key);

        return is_string($found) ? $found : null;
    }

    public function set(string $key, string $value, int $seconds): void
    {
        $this->redis->setex($key, $seconds, $value);
    }

    public function delete(string $key): void
    {
        $this->redis->del($key);
    }
}
