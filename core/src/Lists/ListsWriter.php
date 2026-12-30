<?php

declare(strict_types=1);

namespace ScraperCheck\Lists;

/**
 * Writes the packed file that ListsFile reads.
 */
final class ListsWriter
{
    private const AT_ONCE = 4096;

    /**
     * Whole, then swapped in, so nobody ever reads half a file.
     *
     * @param array<string, Both> $groups  joined up
     * @param array<string, int>  $sources how many addresses or networks each list had
     */
    public static function save(string $path, array $groups, array $sources, int $built): void
    {
        $counts = [];
        foreach (ListsFile::groups() as $group) {
            foreach ([4, 6] as $version) {
                $counts["$group.$version"] = isset($groups[$group]) ? $groups[$group]->version($version)->count() : 0;
            }
        }
        // Objects, because an empty array would be written as a list and other languages read an object there.
        $head = json_encode(
            ['built' => $built, 'sources' => (object) $sources, 'counts' => (object) $counts],
            JSON_THROW_ON_ERROR
        );
        WholeFile::write($path, function ($file) use ($head, $groups): void {
            WholeFile::put($file, ListsFile::MAGIC . pack('V', strlen($head)) . $head);
            foreach (ListsFile::groups() as $group) {
                foreach ([4, 6] as $version) {
                    $rows = isset($groups[$group]) ? $groups[$group]->version($version)->rows() : [];
                    self::numbers($file, array_keys($rows), $version);
                    self::numbers($file, array_values($rows), $version);
                }
            }
        });
    }

    /**
     * @param resource  $file
     * @param list<int> $numbers
     */
    private static function numbers($file, array $numbers, int $version): void
    {
        for ($i = 0; $i < count($numbers); $i += self::AT_ONCE) {
            $some = array_slice($numbers, $i, self::AT_ONCE);
            WholeFile::put($file, $version === 4 ? pack('V*', ...$some) : pack('P*', ...array_map(Number::sixFromBits(...), $some)));
        }
    }
}
