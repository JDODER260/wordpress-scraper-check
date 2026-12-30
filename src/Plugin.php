<?php

declare(strict_types=1);

namespace ScraperCheck\WordPress;

use ScraperCheck\Cli;
use ScraperCheck\Request;
use ScraperCheck\ScraperCheck;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * All rules are in core/. This is only what WordPress needs on top.
 */
final class Plugin
{
    public const OPTION = 'scraper_check';
    public const FOLDER = 'scraper_check_folder';
    public const LAST = 'scraper_check_last_update';
    public const UPDATE = 'scraper_check_update';

    public const SWEEP = 'scraper_check_sweep';
    public const VERSION = '0.1.1';

    private static ?ScraperCheck $check = null;
    private static string $file = '';

    public static function start(string $file): void
    {
        self::$file = $file;
        add_action('init', [self::class, 'look'], 0);       // who is signed in is known by then, and no page is being made yet
        add_action(self::UPDATE, [self::class, 'update']);
        add_action(self::SWEEP, [Table::class, 'sweep'], 10, 0);
        add_filter('robots_txt', [self::class, 'robots'], 20);
        register_activation_hook($file, [self::class, 'activate']);
        register_deactivation_hook($file, static function (): void {
            wp_unschedule_hook(self::UPDATE);
            wp_unschedule_hook(self::SWEEP);
        });
        if (is_admin()) {
            Admin::start($file);
        }
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('scraper-check', [self::class, 'command']);
        }
    }

    /**
     * Your settings. Constants in wp-config.php win: SCRAPER_CHECK_SITE_KEY and SCRAPER_CHECK_SECRET_KEY.
     *
     * @return array<string, mixed> as in core/src/Settings.php, and "robots"
     */
    public static function options(): array
    {
        $found = get_option(self::OPTION);
        $found = is_array($found) ? $found : [];
        foreach (['site_key' => 'SCRAPER_CHECK_SITE_KEY', 'secret_key' => 'SCRAPER_CHECK_SECRET_KEY'] as $name => $constant) {
            if (defined($constant)) {
                $found[$name] = (string) constant($constant);
            }
        }

        if (defined('SCRAPER_CHECK_OFF') && constant('SCRAPER_CHECK_OFF')) {
            $found['enabled'] = false;
        }

        return $found;
    }

    /** The plugin's main file. */
    public static function file(): string
    {
        return self::$file;
    }

    public static function check(): ScraperCheck
    {
        return self::$check ??= self::make(self::options());
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function make(array $options): ScraperCheck
    {
        $home = self::home();
        $folder = self::folder();
        Table::make();
        unset($options['robots']);
        $at = static fn (array $paths): array => array_map(static fn (string $path): string => $home . $path, $paths);
        $settings = [
            'lists_file' => "$folder/addresses.bin",
            'store' => new Table(),
            'template' => Screen::of(...),
            'log' => static function (string $level, string $text): void {
                error_log("scraper-check: $text"); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the owner has to be able to find out what is wrong
            },
            // Without pretty addresses the web server sends only index.php to WordPress.
            'human_path' => get_option('permalink_structure') ? '/are-you-human/' : '/index.php/are-you-human/',
            'signed_in' => static fn (): bool => is_user_logged_in(),
            ...$options,
        ];
        // What programs are meant to use, and what is no hidden file on a WordPress site.
        $settings['exempt_paths'] = [
            ...($settings['exempt_paths'] ?? []),
            ...$at(['/wp-json/', '/feed/', '/comments/feed/', '/wp-sitemap', '/sitemap', '/wc-api/', '/wp-cron.php', '/xmlrpc.php']),
        ];
        $settings['not_hidden'] = [...($settings['not_hidden'] ?? []), '/wp-', '/xmlrpc.php', '/wordpress'];

        /** For developers: change any setting here. All of them are in core/src/Settings.php. */
        $settings = (array) apply_filters('scraper_check_settings', $settings);

        /** For tests: a function to ask in place of Turnstile, hCaptcha or reCAPTCHA. */
        return new ScraperCheck($settings, ask: apply_filters('scraper_check_provider', Download::ask(...)), fetch: Download::fetch(...));
    }

    public static function look(): void
    {
        if (PHP_SAPI === 'cli' || is_admin() || wp_doing_ajax() || wp_doing_cron() || is_login() || defined('XMLRPC_REQUEST')
            || isset($_GET['rest_route']) || isset($_GET['feed']) || isset($_GET['wc-ajax'])) {     // phpcs:ignore WordPress.Security.NonceVerification
            return;
        }
        try {
            $request = self::request();
            if (preg_match('~/(?:feed|rdf|rss2?|atom)/?\z~', $request->path)) {
                return;
            }
            $check = self::check();
            $answer = $check->check($request);
        } catch (\Throwable $e) {       // the site matters more than who is reading it
            error_log('scraper-check: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the owner has to be able to find out what is wrong

            return;
        }
        if ($answer !== null && !headers_sent()) {
            // So that no caching plugin keeps the check as the page.
            defined('DONOTCACHEPAGE') || define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name the caching plugins look for
            do_action('litespeed_control_set_nocache', 'scraper-check'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook
            $answer->send($check);
            exit;
        }
    }

    /**
     * The visit. WordPress puts backslashes into $_SERVER, which have to go first.
     */
    public static function request(): Request
    {
        $theirs = $_SERVER;
        $_SERVER = wp_unslash($_SERVER);
        try {
            return Request::fromGlobals(self::home());
        } finally {
            $_SERVER = $theirs;
        }
    }

    /**
     * Download the newest lists. WordPress does this every week.
     */
    public static function update(): void
    {
        wp_raise_memory_limit('cron');
        if (function_exists('set_time_limit')) {
            @set_time_limit(600);       // phpcs:ignore
        }
        try {
            $said = sprintf('%d lists', count(self::check()->updateLists()));
            $ok = true;
        } catch (\Throwable $e) {
            [$said, $ok] = [$e->getMessage(), false];
        }
        update_option(self::LAST, ['time' => time(), 'ok' => $ok, 'said' => $said], false);
    }

    /**
     * Now, beside this visit. The page that asked for it doesn't wait.
     */
    public static function updateSoon(): void
    {
        wp_schedule_single_event(time() - 1, self::UPDATE, [time()]);
        spawn_cron();
    }

    public static function activate(): void
    {
        self::folder();
        if (!wp_next_scheduled(self::UPDATE)) {
            wp_schedule_event(time() + 30, 'weekly', self::UPDATE);
        }
        if (!wp_next_scheduled(self::SWEEP)) {
            wp_schedule_event(time() + 3600, 'hourly', self::SWEEP);
        }
    }

    public static function robots(string $text): string
    {
        return empty(self::options()['robots']) ? $text : rtrim($text) . "\n\n" . implode("\n", self::check()->robotsLines()) . "\n";
    }

    /**
     * The address lists, who was asked, and what is kept about an address.
     *
     * ## OPTIONS
     *
     * <what>
     * : update-lists, explain, report or kept-about
     *
     * [<about>]
     * : an address, or for report: how many days
     *
     * [--name=<name>]
     * : for explain: the browser's name it used
     *
     * [--delete]
     * : for kept-about: delete it all
     *
     * @param list<string>          $args
     * @param array<string, string> $more
     */
    public static function command(array $args, array $more): void
    {
        \WP_CLI::halt(Cli::run(self::check(), $args[0], $args[1] ?? '', (string) ($more['name'] ?? ''), isset($more['delete']), static fn (string $text) => \WP_CLI::line($text)));
    }

    /**
     * Where the site is, if it isn't at the top: "/blog".
     */
    private static function home(): string
    {
        return rtrim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/');
    }

    /**
     * A folder of our own in uploads, the one place a plugin may always write. Its name can't be guessed, and it is shut.
     */
    private static function folder(): string
    {
        $name = get_option(self::FOLDER);
        if (!is_string($name) || $name === '') {
            $name = 'scraper-check-' . strtolower(wp_generate_password(16, false));
            update_option(self::FOLDER, $name, true);
        }
        $folder = wp_upload_dir(null, false)['basedir'] . "/$name";
        if (!is_dir($folder) && wp_mkdir_p($folder)) {
            file_put_contents("$folder/index.php", "<?php\n");
            file_put_contents("$folder/.htaccess", "Require all denied\n");
        }

        return $folder;
    }
}
