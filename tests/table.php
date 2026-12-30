<?php
// The table that counts, inside a real WordPress: php tests/table.php <a WordPress folder> [<only count this often>]
declare(strict_types=1);

$_SERVER += ['HTTP_HOST' => 'x', 'REQUEST_URI' => '/'];
require $argv[1] . '/wp-load.php';

use ScraperCheck\WordPress\Table;

Table::make();
$table = new Table();
if (isset($argv[2])) {
    for ($i = 0; $i < (int) $argv[2]; $i++) {
        $table->incr('together', 600);
    }
    exit;
}
global $wpdb;
$wrong = [];
$is = static function (string $what, mixed $expected, mixed $found) use (&$wrong): void {
    if ($expected !== $found) {
        $wrong[] = "$what: expected " . json_encode($expected) . ', got ' . json_encode($found);
    }
};
$old = static function (string $key) use ($wpdb): void {      // as if its time were over
    $wpdb->query($wpdb->prepare('UPDATE %i SET expires = %d WHERE id LIKE %s', Table::name(), time() - 1, '%' . md5($key)));
};
$is('counting', [1, 2, 3, '3'], [$table->incr('n', 60), $table->incr('n', 60), $table->incr('n', 60), $table->get('n')]);
$old('n');
$is('over', [null, 1, 2], [$table->get('n'), $table->incr('n', 60), $table->incr('n', 60)]);
$is('add', [true, false, 'x'], [$table->add('a', 'x', 60), $table->add('a', 'y', 60), $table->get('a')]);
$old('a');
$is('add again when over', [true, 'z'], [$table->add('a', 'z', 60), $table->get('a')]);
$table->set('s', "it's \"ü\" \\ %d", 60);
$table->set('s', "it's \"ü\" \\ %s", 60);
$is('set', "it's \"ü\" \\ %s", $table->get('s'));
$is('big and small letters are two keys', [1, 1], [$table->incr('Key', 60), $table->incr('KEY', 60)]);
$table->delete('s');
$is('delete', null, $table->get('s'));
$table->set('scraper_check:watched:x', 'kept', 60);
$old('Key');
$count = static fn (): int => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', Table::name()));
$before = $count();
Table::sweep();
$is('sweeping takes what is over', $before - 1, $count());
Table::sweep(0);
$is('too much: only what is kept stays', [null, 'kept'], [$table->get('n'), $table->get('scraper_check:watched:x')]);
echo $wpdb->last_error, implode("\n", $wrong) ?: 'the table is good';
