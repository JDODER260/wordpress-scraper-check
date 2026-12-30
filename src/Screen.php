<?php

declare(strict_types=1);

namespace ScraperCheck\WordPress;

use ScraperCheck\Page;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The check itself. A page of its own, not one of the theme's: it has to work on every site, and be light.
 */
final class Screen
{
    public static function of(Page $page): string
    {
        $w = $page->words;
        $style = plugins_url('core/data/human.css', Plugin::file());
        wp_register_style('scraper-check', $style, [], Plugin::VERSION);
        wp_register_script('scraper-check-provider', $page->provider['script'], [], null, ['strategy' => 'async', 'in_footer' => false]); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- it is the provider's, who takes no version
        ob_start();
        ?>
<!doctype html>
<html lang="<?php echo esc_attr($page->lang); ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?php echo esc_html($w['title']); ?></title>
  <?php
        wp_styles()->do_items(['scraper-check']);
        wp_scripts()->do_items(['scraper-check-provider']);
        ?>
</head>
<body>
<main>
  <h1><?php echo esc_html($w['title']); ?></h1>
  <p><?php echo esc_html($w['intro']); ?></p>
  <?php if ($page->failed) { ?>
  <p class="error" role="alert"><?php echo esc_html($w['failed']); ?></p>
  <?php } ?>
  <form method="post" action="<?php echo esc_attr($page->action); ?>">
    <input type="hidden" name="next" value="<?php echo esc_attr($page->next); ?>">
    <input type="hidden" name="why" value="<?php echo esc_attr($page->why); ?>">
    <div class="<?php echo esc_attr($page->provider['css_class']); ?>" data-sitekey="<?php echo esc_attr($page->siteKey); ?>"></div>
    <button type="submit"><?php echo esc_html($w['continue']); ?></button>
  </form>
  <noscript><p><?php echo esc_html($w['noscript']); ?></p></noscript>
  <p class="small"><?php echo esc_html($w['cookies']); ?></p>
  <?php if ($page->contact !== null) { ?>
  <p><?php echo esc_html($w['cant']); ?> <a href="<?php echo esc_url($page->contact['href']); ?>"><?php echo esc_html($page->contact['text'] ?: $w['contact']); ?></a></p>
  <?php } ?>
</main>
</body>
</html>
        <?php

        return (string) ob_get_clean();
    }
}
