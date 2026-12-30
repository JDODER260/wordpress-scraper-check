<?php
/**
 * Deleting the plugin takes everything of it away.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/core/autoload.php';
require_once __DIR__ . '/src/Table.php';
require_once ABSPATH . 'wp-admin/includes/file.php';

$scraper_check_folder = get_option('scraper_check_folder');
if (is_string($scraper_check_folder) && preg_match('/^scraper-check-[a-z0-9]{16}$/', $scraper_check_folder) && WP_Filesystem()) {
    $GLOBALS['wp_filesystem']->delete(wp_upload_dir(null, false)['basedir'] . '/' . $scraper_check_folder, true);
}
foreach (['scraper_check', 'scraper_check_folder', 'scraper_check_last_update'] as $scraper_check_option) {
    delete_option($scraper_check_option);
}
ScraperCheck\WordPress\Table::drop();
wp_unschedule_hook('scraper_check_update');
wp_unschedule_hook('scraper_check_sweep');
