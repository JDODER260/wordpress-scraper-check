<?php
// Makes a WordPress with this plugin in it, on SQLite, or on the MySQL of WP_TEST_DB_HOST, WP_TEST_DB_USER, WP_TEST_DB_PASSWORD (in a database called wordpress): php tests/install.php <a WordPress folder> <its address>
declare(strict_types=1);

[, $site, $url] = $argv;
$plugin = "$site/wp-content/plugins/scraper-check";
$copy = static function (string $from, string $to) use (&$copy): void {
    if (is_dir($from)) {
        @mkdir($to, 0755, true);
        foreach (array_diff((array) scandir($from), ['.', '..', '.git', 'tests', 'site']) as $name) {
            $copy("$from/$name", "$to/$name");
        }
    } else {
        copy($from, $to);
    }
};
$copy(dirname(__DIR__), $plugin);
$mysql = (string) getenv('WP_TEST_DB_HOST');
$sqlite = "$site/wp-content/plugins/sqlite-database-integration";
if ($mysql === '') {
    file_put_contents("$site/wp-content/db.php", strtr((string) file_get_contents("$sqlite/db.copy"), ['{SQLITE_IMPLEMENTATION_FOLDER_PATH}' => $sqlite, '{SQLITE_PLUGIN}' => 'sqlite-database-integration/load.php']));
}
@mkdir("$site/wp-content/mu-plugins");
file_put_contents("$site/wp-content/mu-plugins/pretend.php", <<<'PHP'
<?php
add_filter('scraper_check_provider', static fn () => static fn (string $url, array $fields): array => ['success' => $fields['response'] === 'good']);
add_filter('pre_http_request', static fn () => new WP_Error('none', 'no internet in these tests'));
add_action('wp_head', static fn () => print('<!-- the page -->'));
PHP);
$config = "<?php\ndefine('DB_NAME', 'wordpress'); define('DB_USER', '" . getenv('WP_TEST_DB_USER') . "'); define('DB_PASSWORD', '" . getenv('WP_TEST_DB_PASSWORD') . "'); define('DB_HOST', '$mysql'); define('DB_CHARSET', 'utf8mb4');\n\$table_prefix = 'wp_';\n"
    . "define('WP_DEBUG', true); define('WP_DEBUG_DISPLAY', false); define('WP_DEBUG_LOG', true); define('DISABLE_WP_CRON', true);\n";
foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $name) {
    $config .= "define('$name', '" . bin2hex(random_bytes(20)) . "');\n";
}
file_put_contents("$site/wp-config.php", "$config\ndefined('ABSPATH') || define('ABSPATH', __DIR__ . '/');\nrequire_once ABSPATH . 'wp-settings.php';\n");

$_SERVER += ['HTTP_HOST' => (string) parse_url($url, PHP_URL_HOST) . ':' . parse_url($url, PHP_URL_PORT), 'REQUEST_URI' => '/', 'SERVER_PROTOCOL' => 'HTTP/1.1'];
define('WP_INSTALLING', true);
define('WP_SITEURL', $url);
require "$site/wp-config.php";
require ABSPATH . 'wp-admin/includes/upgrade.php';
wp_install('Shop', 'me', 'me@example.com', true, '', 'pw');
update_option('siteurl', $url);
update_option('home', $url);
update_option('permalink_structure', '/%postname%/');
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$wrong = activate_plugin('scraper-check/scraper-check.php');
echo is_wp_error($wrong) ? $wrong->get_error_message() : 'installed', "\n";
