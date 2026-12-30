<?php
/**
 * Deleting the plugin takes everything of it away.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$scraper_check_folder = get_option('scraper_check_folder');
if (is_string($scraper_check_folder) && preg_match('/^scraper-check-[a-z0-9]{16}$/', $scraper_check_folder)) {
    $scraper_check_folder = wp_upload_dir(null, false)['basedir'] . '/' . $scraper_check_folder;
    foreach (["$scraper_check_folder/counts", $scraper_check_folder] as $scraper_check_one) {
        foreach (is_dir($scraper_check_one) ? scandir($scraper_check_one) : [] as $scraper_check_file) {
            if (is_file("$scraper_check_one/$scraper_check_file")) {
                wp_delete_file("$scraper_check_one/$scraper_check_file");
            }
        }
        @rmdir($scraper_check_one);
    }
}
foreach (['scraper_check', 'scraper_check_folder', 'scraper_check_last_update'] as $scraper_check_option) {
    delete_option($scraper_check_option);
}
wp_unschedule_hook('scraper_check_update');
