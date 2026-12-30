<?php
/**
 * Plugin Name:       Scraper Check
 * Plugin URI:        https://github.com/JDODER260/wordpress-scraper-check
 * Description:       An "Are you human?" page for the visitors who look like scrapers and AI crawlers, and only for them. Nobody is ever blocked.
 * Version:           0.1.1
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            JDODER260
 * License:           MIT
 * License URI:       https://opensource.org/license/mit
 * Text Domain:       scraper-check
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/core/autoload.php';
foreach (['Plugin', 'Admin', 'Download', 'Table', 'Screen'] as $scraper_check_class) {
    require_once __DIR__ . "/src/$scraper_check_class.php";
}

ScraperCheck\WordPress\Plugin::start(__FILE__);
