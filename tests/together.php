<?php
// What four processes counted together.
$_SERVER += ['HTTP_HOST' => 'x', 'REQUEST_URI' => '/'];
require $argv[1] . '/wp-load.php';
echo (new ScraperCheck\WordPress\Table())->get('together');
