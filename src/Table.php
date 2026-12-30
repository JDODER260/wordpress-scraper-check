<?php

declare(strict_types=1);

namespace ScraperCheck\WordPress;

use ScraperCheck\Store;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Where things are counted: a table of its own, so that all servers of a site share it. Its keys are hashes. What is over is swept away every hour.
 */
final class Table implements Store
{
    private const VERSION = '1';
    private const MADE = 'scraper_check_table';
    private const MOST = 200_000;       // rows of pages and counts; watched addresses and people don't count, so a flood can't push them out

    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- counting must reach the database each time, and at once; a cache would count wrong

    public static function name(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'scraper_check';
    }

    /**
     * Here and not only when the plugin is switched on: an update, or a new site of a network, never runs that.
     */
    public static function make(): void
    {
        global $wpdb;
        if (get_option(self::MADE) !== self::VERSION) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta('CREATE TABLE ' . self::name() . " (
  id varchar(33) NOT NULL,
  value text NOT NULL,
  expires bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (id),
  KEY expires (expires)
) {$wpdb->get_charset_collate()};");
            update_option(self::MADE, self::VERSION, true);
        }
    }

    public function add(string $key, string $value, int $seconds): bool
    {
        global $wpdb;
        $now = time();
        $this->did($wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id = %s AND expires <= %d', self::name(), self::id($key), $now)));

        return $this->did($wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (id, value, expires) VALUES (%s, %s, %d)', self::name(), self::id($key), $value, $now + $seconds))) === 1;
    }

    public function incr(string $key, int $seconds): int
    {
        global $wpdb;
        $now = time();
        // One statement, so that two visits at once are both counted. "value" comes first: it still sees the old "expires".
        $this->did($wpdb->query($wpdb->prepare(
            "INSERT INTO %i (id, value, expires) VALUES (%s, '1', %d) ON DUPLICATE KEY UPDATE value = IF(expires <= %d, '1', value + 1), expires = IF(expires <= %d, %d, expires)",
            self::name(), self::id($key), $now + $seconds, $now, $now, $now + $seconds
        )));

        return (int) $this->get($key);
    }

    public function get(string $key): ?string
    {
        global $wpdb;
        $found = $wpdb->get_var($wpdb->prepare('SELECT value FROM %i WHERE id = %s AND expires > %d', self::name(), self::id($key), time()));

        return $found === null ? null : (string) $found;
    }

    public function set(string $key, string $value, int $seconds): void
    {
        global $wpdb;
        $this->did($wpdb->query($wpdb->prepare(
            'INSERT INTO %i (id, value, expires) VALUES (%s, %s, %d) ON DUPLICATE KEY UPDATE value = %s, expires = %d',
            self::name(), self::id($key), $value, time() + $seconds, $value, time() + $seconds
        )));
    }

    public function delete(string $key): void
    {
        global $wpdb;
        $this->did($wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id = %s', self::name(), self::id($key))));
    }

    /**
     * Every hour: what is over goes. When there is far too much, what would go first goes now.
     */
    public static function sweep(int $most = self::MOST): void
    {
        global $wpdb;
        self::make();
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE expires <= %d', self::name(), time()));
        $first = $wpdb->get_var($wpdb->prepare('SELECT expires FROM %i WHERE id LIKE %s ORDER BY expires DESC LIMIT 1 OFFSET %d', self::name(), 'p%', $most));
        if ($first !== null) {
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id LIKE %s AND expires <= %d', self::name(), 'p%', $first));
        }
    }

    public static function drop(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', self::name())); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin is being deleted
        delete_option(self::MADE);
    }

    // phpcs:enable

    private static function id(string $key): string
    {
        return (preg_match('/^scraper_check:(watched|person|tally):/', $key) ? 'k' : 'p') . md5($key);
    }

    private function did(int|bool $rows): int
    {
        return $rows !== false ? (int) $rows : throw new \RuntimeException('the table can\'t be written');
    }
}
