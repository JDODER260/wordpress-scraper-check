<?php

declare(strict_types=1);

namespace ScraperCheck\WordPress;

use ScraperCheck\ScraperCheck;
use ScraperCheck\Settings;
use ScraperCheck\SettingsError;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Settings > Scraper Check.
 */
final class Admin
{
    private const PAGE = 'scraper-check';
    private const MAY = 'manage_options';
    private const LISTS = ['exempt_paths', 'allow_ips', 'home_countries'];

    public static function start(string $file): void
    {
        add_action('admin_menu', static function (): void {
            add_options_page('Scraper Check', 'Scraper Check', self::MAY, self::PAGE, [self::class, 'page']);
        });
        add_action('admin_init', static function (): void {
            register_setting(self::PAGE, Plugin::OPTION, ['type' => 'array', 'sanitize_callback' => [self::class, 'sanitize'], 'show_in_rest' => false]);
            wp_add_privacy_policy_content('Scraper Check', wp_kses_post(wpautop(__(
                "To keep scrapers away, this site looks at your internet address, what your browser says it is and how many pages it opens, and may show you a short check. Counts are kept for a day; addresses that behave like programs for up to 30 days. Whoever does the check also meets its provider (Cloudflare Turnstile, hCaptcha or Google reCAPTCHA), who sees your address and browser. Passing sets a cookie that lasts 12 hours.",
                'scraper-check'
            ))));
        });
        add_action('admin_post_scraper_check_update', static function (): void {
            if (!current_user_can(self::MAY)) {
                wp_die('', '', 403);
            }
            check_admin_referer('scraper_check_update');
            Plugin::updateSoon();
            wp_safe_redirect(self::address(['updating' => 1]));
            exit;
        });
        add_filter('plugin_action_links_' . plugin_basename($file), static function (array $links): array {
            return [sprintf('<a href="%s">%s</a>', esc_url(self::address()), esc_html__('Settings', 'scraper-check')), ...$links];
        });
    }

    /**
     * What the form sent, checked. When something can't be right, nothing is changed.
     */
    public static function sanitize(mixed $sent): array
    {
        $old = (array) get_option(Plugin::OPTION, []);
        if (!is_array($sent) || !isset($sent['form'])) {
            return is_array($sent) ? $sent : $old;      // not from the page: WordPress, or your own code
        }
        $text = static fn (string $name): string => trim(sanitize_text_field((string) ($sent[$name] ?? '')));
        $new = [
            'provider' => $text('provider'), 'site_key' => $text('site_key'), 'secret_key' => $text('secret_key') ?: (string) ($old['secret_key'] ?? ''),
            'address_header' => $text('address_header'), 'contact' => $text('contact'), 'pages_a_minute' => (int) $text('pages_a_minute'),
        ];
        foreach (['enabled', 'only_watch', 'ask_abroad', 'behind_cloudflare', 'robots'] as $name) {
            $new[$name] = !empty($sent[$name]);
        }
        foreach (self::LISTS as $name) {
            $new[$name] = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', sanitize_textarea_field((string) ($sent[$name] ?? ''))) ?: [])));
        }
        $new += $old;       // settings this page doesn't show
        try {
            Settings::make(array_diff_key($new, ['robots' => 1]));
        } catch (SettingsError $e) {
            add_settings_error(Plugin::OPTION, 'wrong', nl2br(esc_html($e->getMessage())));

            return $old;
        }
        if (($new['home_countries'] ?? []) !== ($old['home_countries'] ?? ['US'])) {
            wp_schedule_single_event(time() + 5, Plugin::UPDATE, [time()]);
        }

        return $new;
    }

    public static function page(): void
    {
        $o = Plugin::options() + ['robots' => false] + Settings::DEFAULTS;
        $check = Plugin::check();
        $last = (array) get_option(Plugin::LAST, []);
        $row = static function (string $label, string $field, string $help = ''): void {
            printf('<tr><th scope="row">%s</th><td>%s%s</td></tr>', esc_html($label), $field, $help === '' ? '' : '<p class="description">' . wp_kses_post($help) . '</p>');     // phpcs:ignore -- the fields are escaped where they are made
        };
        $name = static fn (string $setting): string => esc_attr(Plugin::OPTION . "[$setting]");
        $input = static fn (string $setting, string $type = 'text', string $more = ''): string => sprintf('<input class="regular-text" type="%s" name="%s" value="%s" aria-label="%s" %s>', $type, $name($setting), esc_attr((string) $o[$setting]), esc_attr($setting), $more);
        $tick = static fn (string $setting, string $label): string => sprintf('<label><input type="checkbox" name="%s" value="1" %s> %s</label>', $name($setting), checked((bool) $o[$setting], true, false), esc_html($label));
        $lines = static fn (string $setting, int $rows): string => sprintf('<textarea class="regular-text code" rows="%d" name="%s" aria-label="%s">%s</textarea>', $rows, $name($setting), esc_attr($setting), esc_textarea(implode("\n", (array) $o[$setting])));
        ?>
        <div class="wrap">
            <h1>Scraper Check</h1>
            <p><?php esc_html_e('Visitors who look like scrapers or AI crawlers get a short "Are you human?" check. Everybody else never sees it, and nobody is ever blocked.', 'scraper-check'); ?></p>
            <?php self::status($check, $last); ?>
            <form method="post" action="options.php">
                <?php settings_fields(self::PAGE); ?>
                <input type="hidden" name="<?php echo $name('form'); // phpcs:ignore ?>" value="1">
                <h2><?php esc_html_e('1. The two keys', 'scraper-check'); ?></h2>
                <table class="form-table" role="presentation"><?php
                    $row(__('Who draws the check', 'scraper-check'), sprintf('<select name="%s" aria-label="provider">%s</select>', $name('provider'), implode('', array_map(static fn (string $value, string $label): string => sprintf('<option value="%s" %s>%s</option>', $value, selected($o['provider'], $value, false), esc_html($label)), ['turnstile', 'hcaptcha', 'recaptcha'], ['Cloudflare Turnstile', 'hCaptcha', 'Google reCAPTCHA v2']))),
                        __('Make a free pair of keys at <a href="https://www.cloudflare.com/products/turnstile/">Cloudflare Turnstile</a>. Your site doesn\'t have to be at Cloudflare.', 'scraper-check')); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- a link for the owner to press; nothing is loaded from there
                    $row(__('Site key', 'scraper-check'), $input('site_key'));
                    $row(__('Secret key', 'scraper-check'), sprintf('<input class="regular-text" type="password" name="%s" value="" autocomplete="off" aria-label="secret_key" placeholder="%s">', $name('secret_key'), $o['secret_key'] !== '' ? esc_attr__('Saved. Type here only to change it.', 'scraper-check') : ''));
                ?></table>
                <h2><?php esc_html_e('2. Who is asked', 'scraper-check'); ?></h2>
                <table class="form-table" role="presentation"><?php
                    $row(__('The check', 'scraper-check'), $tick('enabled', __('is on', 'scraper-check')) . '<br>' . $tick('only_watch', __('only watch: count who would be asked, but ask nobody', 'scraper-check')));
                    $row(__('Other countries', 'scraper-check'), $tick('ask_abroad', __('also ask everybody from outside these countries:', 'scraper-check')) . '<br>' . $lines('home_countries', 2), __('Two letters each, like US and CA. The address lists are downloaded again when this changes.', 'scraper-check'));
                    $row(__('Pages a minute', 'scraper-check'), $input('pages_a_minute', 'number', 'min="1"'), __('Who opens more different pages than this is asked.', 'scraper-check'));
                    $row(__('Never asked at', 'scraper-check'), $lines('exempt_paths', 3), __('Beginnings of addresses that programs are meant to use, one a line, like /webhooks/. WordPress\'s own are left alone already: feeds, sitemaps, /wp-json/, signing in.', 'scraper-check'));
                    $row(__('Never ask these', 'scraper-check'), $lines('allow_ips', 3), __('Internet addresses or networks, one a line: your office, a service that visits your site.', 'scraper-check'));
                    $row('robots.txt', $tick('robots', __('ask the AI crawlers to stay out there too', 'scraper-check')));
                ?></table>
                <h2><?php esc_html_e('3. Good to set', 'scraper-check'); ?></h2>
                <table class="form-table" role="presentation"><?php
                    $row(__('Contact', 'scraper-check'), $input('contact'), __('For who can\'t do the check: an email address, a phone number, or a page like /contact/.', 'scraper-check'));
                    $row(__('Address header', 'scraper-check'), $input('address_header', 'text', 'placeholder="X-Real-IP"'), self::whoAreYou($check));
                    $row('Cloudflare', $tick('behind_cloudflare', __('believe Cloudflare when it says who a visitor is', 'scraper-check')), __('Leave this ticked, unless your site is surely not behind Cloudflare.', 'scraper-check'));
                ?></table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    /**
     * @param array<string, mixed> $last
     */
    private static function status(ScraperCheck $check, array $last): void
    {
        $worries = $check->worries();
        printf('<div class="notice notice-%s inline"><p><strong>%s</strong></p>', $check->isOn() && $worries === [] ? 'success' : 'warning', $check->isOn() ? esc_html__('The check is working.', 'scraper-check') : esc_html__('Nobody is asked yet.', 'scraper-check'));
        foreach ($worries as $worry) {
            printf('<p>%s</p>', esc_html($worry));
        }
        $age = $check->lists->age();
        if ($age !== null) {
            /* translators: %d: a number of days */
            printf('<p>%s</p>', esc_html(sprintf(__('Address lists: %d days old. They are downloaded again every week.', 'scraper-check'), max(0, (int) $age))));
        }
        if (isset($last['ok']) && !$last['ok']) {
            printf('<p>%s %s</p>', esc_html__('The last download didn\'t work:', 'scraper-check'), esc_html((string) ($last['said'] ?? '')));
        }
        if (isset($_GET['updating'])) {     // phpcs:ignore WordPress.Security.NonceVerification
            printf('<p>%s</p>', esc_html__('The lists are being downloaded. Open this page again in a minute.', 'scraper-check'));
        }
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="scraper_check_update">', esc_url(admin_url('admin-post.php')));
        wp_nonce_field('scraper_check_update');
        printf('<p><button class="button">%s</button></p></form></div>', esc_html__('Download the address lists now', 'scraper-check'));
        $why = ScraperCheck::why();
        printf('<h2>%s</h2><table class="widefat striped" style="max-width:50em"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th></tr></thead><tbody>', esc_html__('The last 7 days', 'scraper-check'), esc_html__('Day', 'scraper-check'), esc_html__('Asked', 'scraper-check'), esc_html__('Passed', 'scraper-check'), esc_html__('Why they were asked', 'scraper-check'));
        foreach ($check->watcher->totals(7) as $day => $counts) {
            $asked = array_intersect_key($counts, $why);
            arsort($asked);
            printf('<tr><td>%s</td><td>%d</td><td>%d</td><td>%s</td></tr>', esc_html($day), (int) array_sum($asked), (int) ($counts['passed'] ?? 0), esc_html(implode(', ', array_map(static fn (string $what, int $n): string => "$why[$what]: $n", array_keys($asked), $asked))));
        }
        echo '</tbody></table>';
    }

    /**
     * The commonest mistake is a proxy in front that nobody told us of. This lets the owner see it.
     */
    private static function whoAreYou(ScraperCheck $check): string
    {
        $request = Plugin::request();
        [$address, $how] = $check->trace($request);
        /* translators: 1: an internet address, 2: how it was found out */
        $said = sprintf(__('Right now this site takes <strong>you</strong> for %1$s (%2$s). If that isn\'t your own address, there is a proxy in front of your site: ask your host in which header it writes the visitor\'s address.', 'scraper-check'), '<code>' . esc_html($address?->text() ?? '?') . '</code>', esc_html($how));
        foreach (['x-real-ip' => 'X-Real-IP', 'x-forwarded-for' => 'X-Forwarded-For'] as $small => $name) {
            if ($request->header($small) !== '') {
                /* translators: 1: a header's name, 2: its value */
                $said .= ' ' . sprintf(__('%1$s says %2$s.', 'scraper-check'), "<code>$name</code>", '<code>' . esc_html($request->header($small)) . '</code>');
            }
        }

        return $said;
    }

    /**
     * @param array<string, int> $more
     */
    private static function address(array $more = []): string
    {
        return add_query_arg(['page' => self::PAGE] + $more, admin_url('options-general.php'));
    }
}
