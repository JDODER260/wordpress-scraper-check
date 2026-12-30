# Scraper Check for WordPress

An **"Are you human?" page for the visitors of your WordPress site who look like scrapers and AI crawlers**, and only for them.

Most people never see it. A visitor who does ticks a box once and isn't asked again for 12 hours. **No address is ever blocked**:
everybody gets the check instead, so a real person behind a VPN can go on.

## Set it up

You need WordPress 6.4 or newer and PHP 8.1 or newer.

1. Download `scraper-check.zip` from the [newest release](https://github.com/JDODER260/wordpress-scraper-check/releases/latest).
2. In WordPress: **Plugins > Add Plugin > Upload Plugin**, pick the file, **Install Now**, **Activate**.
3. Make two free keys for your site at [Cloudflare Turnstile](https://www.cloudflare.com/products/turnstile/) (or hCaptcha, or reCAPTCHA v2).
   Your site doesn't have to be behind Cloudflare.
4. Put them in at **Settings > Scraper Check**. The page says "The check is working" once the address lists are there too: they are downloaded by themselves in the
   first minutes, and every week after that.

Not sure yet? Tick **only watch** first: it counts who would be asked, and asks nobody.

**Look at one thing:** the settings page says which address it takes *you* for. If that isn't yours, there is a proxy in front of your site, and nobody can be told
from anybody else until you fill in the **Address header**. Your host knows which one.

## Who is asked

Programs that say they are scrapers, addresses of known scrapers, rented servers, VPNs and Tor, browsers that don't send what a real one always
sends, whoever asks for hidden files like `/.env`, and anybody who opens more than 60 different pages in a minute.

**Never asked:** people who are signed in, whoever passed, the real crawlers of Google, Bing, Apple and DuckDuckGo,
uptime monitors, your own server, and anything but opening a page. When something breaks (the store, the lists, the provider), the visitor gets through.

## In WordPress

* **Never asked at:** the admin pages, signing in, feeds, sitemaps, `/wp-json/`, admin-ajax, WooCommerce's calls, and files.
* **A cache in front** (a caching plugin that serves saved pages, a CDN, your host's own) answers for the pages it kept, and those never reach the check. It is never
  the check that is saved.
* **The secret key** can be in `wp-config.php` instead: `define('SCRAPER_CHECK_SECRET_KEY', '...');`, and `SCRAPER_CHECK_SITE_KEY` alike.
* **Something wrong, and you can't get in?** `define('SCRAPER_CHECK_OFF', true);` in `wp-config.php` switches it off. (Signing in is never asked anyway.)
* **Every other setting** of [scraper-check](https://github.com/JDODER260/scraper-check-php#settings), in code:

```php
add_filter('scraper_check_settings', function (array $settings) {
    $settings['ask_names'] = ['SomeBot'];
    return $settings;
});
```

* **WP-CLI:** `wp scraper-check explain 203.0.113.9` says whether an address would be asked and why. Also `report`, `kept-about` and `update-lists`.
* **Deleting the plugin** deletes everything it kept.

* Your server sends nothing about your visitors to anybody. Only who is asked meets the provider, who then sees their address and browser.
  [Words for your privacy policy](https://jdoder260.github.io/django-scraper-check/legal/).
* **Not in this version**, but in [the one for Django](https://github.com/JDODER260/django-scraper-check): learning from your own visits, and admin pages.
* A scraper that runs a real browser on a home connection and reads slowly gets in. This makes copying a whole site slow and dear, not impossible.

## Use at your own risk

This comes as it is, with no warranty. You are responsible for your own site and for keeping to the laws that apply to it. As far as the law allows, the
authors aren't liable for anything that comes from using it. [The whole notice](https://github.com/JDODER260/wordpress-scraper-check/blob/main/DISCLAIMER.md).

[MIT](https://github.com/JDODER260/wordpress-scraper-check/blob/main/LICENSE). This project has nothing to do with Cloudflare, hCaptcha, Google or any other company named here.
