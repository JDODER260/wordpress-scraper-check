<?php
// Deactivates and deletes the plugin, as the Plugins page does.
$_SERVER += ['HTTP_HOST' => 'x', 'REQUEST_URI' => '/'];
require $argv[1] . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
echo wp_next_scheduled('scraper_check_update') ? 'planned ' : '';
deactivate_plugins('scraper-check/scraper-check.php');
uninstall_plugin('scraper-check/scraper-check.php');
echo wp_next_scheduled('scraper_check_update') ? 'still planned' : 'gone', get_option('scraper_check') === false ? '' : ' but kept';
