=== Scraper Check ===
Contributors: jdoder260
Tags: anti-scraping, bots, ai crawler, turnstile, captcha
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.1
License: MIT
License URI: https://opensource.org/license/mit

An "Are you human?" page for the visitors who look like scrapers and AI crawlers, and only for them. Nobody is ever blocked.

== Description ==

Most people never see it. A visitor who does ticks a box once and isn't asked again for 12 hours. No address is ever blocked: everybody gets the check instead, so a real person behind a VPN can go on.

Asked are programs that say they are scrapers, addresses of known scrapers, rented servers, VPNs and Tor, browsers that don't send what a real one always sends, whoever asks for hidden files, and anybody who opens more than 60 different pages in a minute.

Never asked are people who are signed in, whoever passed, the real crawlers of Google, Bing, Apple and DuckDuckGo, uptime monitors, feeds, sitemaps and the REST API.

== External services ==

* The check itself is drawn by Cloudflare Turnstile, hCaptcha or Google reCAPTCHA, whichever you choose. Only a visitor who is asked meets it; it then sees their address and browser. When they answer, your server sends the answer's token and your secret key to it. [Cloudflare's terms](https://www.cloudflare.com/website-terms/) and [privacy policy](https://www.cloudflare.com/privacypolicy/), [hCaptcha's terms](https://www.hcaptcha.com/terms) and [privacy policy](https://www.hcaptcha.com/privacy), [Google's terms](https://policies.google.com/terms) and [privacy policy](https://policies.google.com/privacy).
* Once a week your server downloads public lists of internet addresses (of search engines, rented servers, VPNs and countries) from the ones who make them, such as GitHub, Google and Amazon. Nothing about your site or its visitors is sent along. All of them are named, with their terms, in core/data/sources.json.

== Installation ==

1. Install and activate the plugin.
2. Make two free keys at Cloudflare Turnstile, hCaptcha or Google reCAPTCHA v2.
3. Put them in at Settings > Scraper Check.

== Frequently Asked Questions ==

= I use a caching plugin =

It answers for the pages it kept, and those never reach the check. It is never the check that is saved.

= Does it stop every scraper? =

No. One that runs a real browser on a home connection and reads slowly gets in. This makes copying a whole site slow and dear, not impossible. It comes as it is, with no warranty: use at your own risk.

== Changelog ==

= 0.1.1 =
Made the WordPress way: counts are in a table of the site's own database, so several servers share them, and lists come through WordPress's own requests.

= 0.1.0 =
The first one.
