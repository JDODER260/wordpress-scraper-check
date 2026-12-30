<?php

declare(strict_types=1);

namespace ScraperCheck;

use ScraperCheck\Lists\Address;
use ScraperCheck\Lists\Refused;

/**
 * What can be asked by hand: update-lists, explain, kept-about, report.
 */
final class Cli
{
    private const HELP = 'scraper-check --config=settings.php <what>' . "\n"
        . '' . "\n"
        . '  update-lists                         download the newest address lists; do this every week' . "\n"
        . '  explain <address> [<browser name>]   would this address be asked, and why?' . "\n"
        . '  report [<days>]                      who was asked, day by day' . "\n"
        . '  kept-about <address> [--delete]      everything kept about an address; --delete takes it away' . "\n"
        . '' . "\n"
        . '--config is a PHP file that returns your settings, or a JSON file. --lists-file=<path> does without one.' . "\n"
        . '';

    /**
     * One command. A framework's own commands use this too.
     *
     * @param \Closure(string): void $say
     */
    public static function run(ScraperCheck $check, string $what, string $about, string $agent, bool $delete, \Closure $say): int
    {
        return match ($what) {
            'update-lists' => self::updateLists($check, $say),
            'explain' => self::explain($check, $about, $agent, $say),
            'report' => self::report($check, max(1, (int) ($about ?: 7)), $say),
            'kept-about' => self::keptAbout($check, $about, $delete, $say),
            default => self::help($say),
        };
    }

    private static function help(\Closure $say): int
    {
        $say(self::HELP);

        return 2;
    }

    public static function updateLists(ScraperCheck $check, \Closure $say): int
    {
        try {
            $counted = $check->updateLists($say);
        } catch (Refused $e) {
            $say($e->getMessage());

            return 1;
        }
        $say('Saved ' . count($counted) . " lists to {$check->settings['lists_file']}");

        return 0;
    }

    public static function explain(ScraperCheck $check, string $address, string $agent, \Closure $say): int
    {
        try {
            foreach ($check->explain($address, $agent) as $what => $answer) {
                $say("$what: $answer");
            }
        } catch (\InvalidArgumentException $e) {
            $say($e->getMessage());

            return 1;
        }
        foreach ($check->worries() as $worry) {
            $say("Mind: $worry");
        }

        return 0;
    }

    public static function report(ScraperCheck $check, int $days, \Closure $say): int
    {
        $age = $check->lists->age();
        $say($age === null ? 'No address lists yet: nobody is asked.' : 'Address lists: ' . round($age) . ' days old');
        $why = ScraperCheck::why();
        foreach ($check->watcher->totals($days) as $day => $row) {
            $asked = array_intersect_key($row, $why);
            arsort($asked);
            $say("$day: asked " . array_sum($asked) . ', passed ' . ($row['passed'] ?? 0));
            foreach ($asked as $what => $count) {
                $say("    $why[$what]: $count (" . ($row["ok-$what"] ?? 0) . ' passed)');
            }
        }

        return 0;
    }

    public static function keptAbout(ScraperCheck $check, string $text, bool $delete, \Closure $say): int
    {
        $address = Address::parse($text);
        if ($address === null) {
            $say("'$text' isn't an address.");

            return 1;
        }
        $kept = $check->watcher->keptAbout($address);
        foreach ($kept as $key => $value) {
            $say("$key = $value");
        }
        if ($delete) {
            $check->watcher->forgetAbout($address);
        }
        $say($kept === [] ? 'Nothing is kept.' : ($delete ? 'Deleted.' : count($kept) . ' things. --delete takes them away.'));

        return 0;
    }
}
