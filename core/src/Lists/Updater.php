<?php

declare(strict_types=1);

namespace ScraperCheck\Lists;

use ScraperCheck\Names;
use ScraperCheck\Web;

/**
 * Downloading every list and saving the file.
 */
final class Updater
{
    /**
     * One list being down is only reported, unless it is a needed one. A pile that came back far too small or too wide is
     * refused, and the old file kept.
     *
     * @param array<string, mixed>        $settings
     * @param \Closure(string): resource  $fetch
     * @param \Closure(string): void      $say
     *
     * @return array<string, int> how many addresses or networks each list had
     */
    public static function update(array $settings, Names $names, \Closure $fetch, \Closure $say, ?Lists $inUse = null): array
    {
        if ($settings['lists_file'] === '') {
            throw new Refused("lists_file isn't set, so there is nowhere to save the lists."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
        }
        if ($settings['update_names']) {
            try {
                $names->save((string) stream_get_contents($fetch(Names::URL)));
                $say('Newest names: saved');
            } catch (\Throwable $e) {       // the ones we have are fine
                $say("Newest names: skipped ({$e->getMessage()})");
            }
        }
        $wanted = Sources::wanted($settings);
        uasort($wanted, static fn (array $a, array $b): int => $a['url'] <=> $b['url']);      // one download for two lists
        $groups = array_fill_keys(ListsFile::groups(), null);
        $counted = [];
        [$last, $file] = ['', null];
        foreach ($wanted as $name => $source) {
            try {
                if ($last !== $source['url']) {
                    [$last, $file] = ['', null];        // let go of the old one first: some are large
                    [$last, $file] = [$source['url'], $fetch($source['url'])];
                }
                $found = Sources::read($source['format'], $file, $settings['home_countries'], $names);
            } catch (\Throwable $e) {       // one list down shouldn't lose the others
                if ($source['needed']) {
                    throw new Refused("$name: {$e->getMessage()} (needed; the old file is kept)", 0, $e); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
                }
                $say("$name: skipped ({$e->getMessage()})");
                continue;
            }
            $counted[$name] = $found->count();
            $groups[$source['group']] ??= new Both();
            $groups[$source['group']]->addAll($found);
            $say("$name: {$found->count()}");
        }
        $groups = array_map(static fn (?Both $both): Both => $both ?? new Both(), $groups);
        foreach ($groups as $both) {
            $both->join();
        }
        self::refuseOdd($groups, $settings['home_countries']);
        $inUse?->close();
        ListsWriter::save($settings['lists_file'], $groups, $counted, time());

        return $counted;
    }

    /**
     * Half a list of a country would send half its people to the check, and so on: refuse those.
     *
     * @param array<string, Both> $groups
     * @param list<string>        $homeCountries
     */
    private static function refuseOdd(array $groups, array $homeCountries): void
    {
        $size = static function (string $group) use ($groups): int {
            $all = 0;
            foreach ($groups[$group]->four->rows() as $first => $last) {
                $all += $last - $first + 1;
            }

            return $all;
        };
        $wrong = [];
        if ($homeCountries !== []) {
            $usa = in_array('US', array_map(strtoupper(...), $homeCountries), true);       // the one whose size is known here
            if ($size('home') === 0 || ($usa && ($size('home') < 1_200_000_000 || $groups['home']->six->count() < 10_000))) {
                $wrong[] = 'home countries';
            }
        }
        if ($groups['cloud']->four->count() < 1000) {
            $wrong[] = 'cloud';
        }
        if ($groups['search']->four->count() === 0) {
            $wrong[] = 'search';
        }
        foreach (['cloud', 'scrapers', 'vpn'] as $group) {      // nobody's list covers a quarter of the internet
            if ($size($group) > 1_100_000_000) {
                $wrong[] = $group;
            }
        }
        foreach (['search', 'monitors'] as $group) {            // let through without a look, so these must stay small
            if ($size($group) > 20_000_000) {
                $wrong[] = $group;
            }
        }
        if ($wrong !== []) {
            throw new Refused('Came back wrong, the old file is kept: ' . implode(', ', $wrong)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
        }
    }
}
