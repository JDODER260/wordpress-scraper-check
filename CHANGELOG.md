# What changed

## 0.1.1

Made the WordPress way, as WordPress's own Plugin Check asks: counts are in a table of the site's own database, so several servers share them; lists come
through WordPress's own requests, which bring their certificates along; the check's script and style are enqueued. `SCRAPER_CHECK_OFF` in `wp-config.php`
switches it off. Needs WordPress 6.5.

## 0.1.0

The first one: scraper-check for WordPress.
