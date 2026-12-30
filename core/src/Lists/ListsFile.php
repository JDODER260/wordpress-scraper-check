<?php

declare(strict_types=1);

namespace ScraperCheck\Lists;

use ScraperCheck\Data;

/**
 * The packed file of address ranges. It is searched where it lies: a visitor's page never loads its 5 MB.
 *
 * "ADDRLST1", the length of the head (uint32), the head in JSON, and then for every group, first IPv4 (uint32) and
 * then IPv6 (uint64, the /64), all first addresses in order and after them all last ones. Little-endian.
 */
final class ListsFile
{
    public const MAGIC = 'ADDRLST1';
    private const BIGGEST_HEAD = 1 << 20;
    private const READ_AT_ONCE = 512;       // numbers: when so few are left, they are read in one go

    /** @var array<string, array{at: int, count: int}> "cloud.4" => where its first addresses begin, and how many */
    private array $parts = [];

    /**
     * @param resource $file
     */
    private function __construct(private $file, public readonly int $built)
    {
    }

    public function __destruct()
    {
        fclose($this->file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the 5 MB list is searched where it lies, a few bytes at a time; WP_Filesystem can only load it whole
    }

    /**
     * @return list<string> in the file's order: a new group goes at the end, and only there
     */
    public static function groups(): array
    {
        return Data::texts('networks', 'groups');
    }

    /**
     * @throws BadLists when it isn't there, isn't whole, or is something else
     */
    public static function open(string $path): self
    {
        $file = is_file($path) ? @fopen($path, 'rb') : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the 5 MB list is searched where it lies, a few bytes at a time; WP_Filesystem can only load it whole
        if ($file === false) {
            throw new BadLists('there is no such file, or it may not be read');
        }
        stream_set_read_buffer($file, 0);       // every read is a few bytes somewhere else
        $start = (string) fread($file, 12); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- the 5 MB list is searched where it lies, a few bytes at a time; WP_Filesystem can only load it whole
        $length = strlen($start) === 12 && str_starts_with($start, self::MAGIC) ? self::numbers('V', substr($start, 8))[0] : 0;
        if ($length < 2 || $length > self::BIGGEST_HEAD) {
            fclose($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the 5 MB list is searched where it lies, a few bytes at a time; WP_Filesystem can only load it whole
            throw new BadLists('not an address list');
        }
        try {
            $head = Data::decode(self::exactly($file, 12, $length));
        } catch (\JsonException | \UnexpectedValueException) {
            $head = [];
        }
        $built = $head['built'] ?? null;
        $lists = new self($file, is_int($built) ? $built : 0);
        $end = $lists->place(12 + $length, is_array($head['counts'] ?? null) ? $head['counts'] : []);
        if ($lists->built <= 0) {
            throw new BadLists('not an address list');
        }
        if ((fstat($file)['size'] ?? 0) < $end) {
            throw new BadLists('half a file');
        }

        return $lists;
    }

    public function count(string $group, int $version): int
    {
        return $this->parts["$group.$version"]['count'] ?? 0;
    }

    public function holds(string $group, Address $address): bool
    {
        $count = $this->count($group, $address->version());
        if ($count === 0) {
            return false;
        }
        $begin = $this->parts["$group.{$address->version()}"]['at'];
        $number = $address->number();
        $size = $address->version() === 4 ? 4 : 8;
        [$low, $high] = [0, $count];            // the last range that begins at or before the address is in between
        while ($high - $low > self::READ_AT_ONCE) {
            $middle = intdiv($low + $high, 2);
            if ($this->read($begin + $middle * $size, 1, $size)[0] <= $number) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }
        $found = null;
        foreach ($this->read($begin + $low * $size, $high - $low, $size) as $i => $first) {
            if ($first > $number) {
                break;
            }
            $found = $low + $i;
        }

        return $found !== null && $number <= $this->read($begin + ($count + $found) * $size, 1, $size)[0];
    }

    /**
     * @param array<mixed> $counts
     *
     * @return int where the file should end
     */
    private function place(int $at, array $counts): int
    {
        foreach (self::groups() as $group) {
            foreach ([4 => 4, 6 => 8] as $version => $size) {
                $count = $counts["$group.$version"] ?? 0;
                if (!is_int($count) || $count < 0 || $count > 1 << 30) {
                    throw new BadLists('not an address list');
                }
                $this->parts["$group.$version"] = ['at' => $at, 'count' => $count];
                $at += 2 * $count * $size;
            }
        }

        return $at;
    }

    /**
     * @return non-empty-list<int> as Number has them
     */
    private function read(int $at, int $count, int $size): array
    {
        $bytes = self::exactly($this->file, $at, $count * $size);

        return $size === 4 ? self::numbers('V*', $bytes) : array_map(Number::sixFromBits(...), self::numbers('P*', $bytes));
    }

    /**
     * @param resource $file
     */
    private static function exactly($file, int $at, int $length): string
    {
        fseek($file, $at);
        $bytes = $length > 0 ? stream_get_contents($file, $length) : '';
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new BadLists('half a file');
        }

        return $bytes;
    }

    /**
     * @return non-empty-list<int>
     */
    private static function numbers(string $format, string $bytes): array
    {
        /** @var non-empty-list<int> */
        return array_values(unpack($format, $bytes) ?: throw new BadLists('half a file'));
    }
}
