<?php

declare(strict_types=1);

namespace ScraperCheck;

use ScraperCheck\Lists\WholeFile;

/**
 * In files, so that it works on every host. All of PHP's processes on one machine share them.
 *
 * Things are kept in at most 256 files, each held shut while it is changed. When one is full, what was used longest ago goes;
 * watched addresses and people are in files of their own, so that a flood of visitors can't push them out.
 */
final class FileStore implements Store
{
    /** The files hold addresses. If somebody put the folder where the web server shows it, this keeps them from being read. */
    private const START = "<?php exit; ?>\n";

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param int $most how many pages and counts are kept, and how many watched addresses and people
     */
    public function __construct(private readonly string $folder, private readonly int $most = 100_000, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function add(string $key, string $value, int $seconds): bool
    {
        return $this->change($key, static function (?array $row, float $now) use ($value, $seconds): array {
            return $row === null ? [[$value, $now + $seconds], true] : [$row, false];
        });
    }

    public function incr(string $key, int $seconds): int
    {
        return $this->change($key, static function (?array $row, float $now) use ($seconds): array {
            $count = (int) ($row[0] ?? 0) + 1;

            return [[(string) $count, $row[1] ?? $now + $seconds], $count];
        });
    }

    public function get(string $key): ?string
    {
        $path = $this->path($key);
        $file = is_file($path) ? @fopen($path, 'rb') : false;
        if ($file === false) {
            return null;
        }
        flock($file, LOCK_SH);
        $row = self::read($file)[$key] ?? null;
        fclose($file);

        return $row !== null && $row[1] > ($this->clock)() ? $row[0] : null;
    }

    public function set(string $key, string $value, int $seconds): void
    {
        $this->change($key, static fn (?array $row, float $now): array => [[$value, $now + $seconds], null]);
    }

    public function delete(string $key): void
    {
        if (is_file($this->path($key))) {
            $this->change($key, static fn (): array => [null, null]);
        }
    }

    /**
     * @param \Closure(array{string, float}|null, float): array{array{string, float}|null, mixed} $how
     */
    private function change(string $key, \Closure $how): mixed
    {
        WholeFile::folder($this->folder);
        $file = @fopen($this->path($key), 'c+b');
        if ($file === false || !flock($file, LOCK_EX)) {
            throw new \RuntimeException("{$this->folder} can't be written");
        }
        try {
            $now = ($this->clock)();
            $rows = self::read($file);
            $row = $rows[$key] ?? null;
            unset($rows[$key]);         // it goes to the end: used last
            [$new, $said] = $how($row !== null && $row[1] > $now ? $row : null, $now);
            if ($new !== null) {
                $rows[$key] = $new;
            }
            if ($new === $row) {
                return $said;           // nothing changed, so nothing is written
            }
            $rows = array_filter($rows, static fn (array $one): bool => $one[1] > $now);
            $most = max(1, intdiv($this->most, 128));
            if (count($rows) > $most) {
                $rows = array_slice($rows, -$most, null, true);
            }
            $text = self::START . json_encode($rows, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_FORCE_OBJECT);
            if (!rewind($file) || !ftruncate($file, 0) || fwrite($file, $text) !== strlen($text)) {
                throw new \RuntimeException('the disk is full, or the file can\'t be written');
            }

            return $said;
        } finally {
            fclose($file);
        }
    }

    private function path(string $key): string
    {
        $kind = preg_match('/^scraper_check:(watched|person|tally):/', $key) ? 'kept' : 'pages';

        return "{$this->folder}/$kind-" . sprintf('%02x', crc32($key) & 127) . '.php';
    }

    /**
     * @param resource $file
     *
     * @return array<string, array{string, float}>
     */
    private static function read($file): array
    {
        $rows = json_decode(substr((string) stream_get_contents($file), strlen(self::START)), true);

        return is_array($rows) ? array_filter($rows, static fn (mixed $row): bool => is_array($row) && is_string($row[0] ?? null) && is_numeric($row[1] ?? null)) : [];
    }
}
