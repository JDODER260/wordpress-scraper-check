<?php

declare(strict_types=1);

namespace ScraperCheck;

/**
 * Everything the "Are you human?" page needs. Nothing in it is escaped yet: a template of your own must do that.
 */
final class Page
{
    public const NO_STORE = [
        ['X-Robots-Tag', 'noindex, nofollow'],
        ['Cache-Control', 'max-age=0, no-cache, no-store, must-revalidate, private'],
        ['Vary', 'Accept-Language, Cookie'],
    ];

    /**
     * @param string                                  $action   where the form posts to
     * @param string                                  $style    the address of the style sheet
     * @param bool                                    $failed   they tried, and it didn't work
     * @param array<string, mixed>                    $provider script, css_class, field
     * @param array{href: string, text: string}|null  $contact
     * @param array<string, string>                   $words
     */
    public function __construct(
        public readonly string $action,
        public readonly string $style,
        public readonly string $next,
        public readonly string $why,
        public readonly bool $failed,
        public readonly string $siteKey,
        public readonly array $provider,
        public readonly ?array $contact,
        public readonly string $lang,
        public readonly array $words,
        public readonly string $nonce = '',
    ) {
    }

    /**
     * Where to go on to: a path on this site, or "/". Never another site.
     */
    public static function nextPath(string $text): string
    {
        return preg_match('~^/(?![/\\\\])[^\\\\\x00-\x1f\x7f]*\z~', $text) ? $text : '/';
    }

    /**
     * The best of our languages for an Accept-Language header.
     */
    public static function language(string $accept): string
    {
        $ours = ['pt' => 'pt-BR'];
        foreach (array_keys(Data::read('words')) as $tag) {
            $ours[strtolower((string) $tag)] = (string) $tag;
        }
        $ours['pt'] = 'pt-BR';
        [$best, $howMuch] = ['en', 0.0];
        foreach (explode(',', substr($accept, 0, 1000)) as $piece) {
            [$tag, $rest] = [...explode(';', strtolower(trim($piece)), 2), ''];
            $worth = 1.0;
            if ($rest !== '') {
                if (!preg_match('/^\s*q\s*=\s*([01](?:\.\d{0,3})?)\s*\z/', $rest, $q)) {
                    continue;
                }
                $worth = (float) $q[1];
            }
            $found = $ours[$tag] ?? $ours[explode('-', $tag)[0]] ?? null;
            if ($found !== null && $worth > $howMuch) {
                [$best, $howMuch] = [$found, $worth];
            }
        }

        return $best;
    }

    /**
     * The contact setting as a link, or null. The text is empty for a page: the page has words for that.
     *
     * @return array{href: string, text: string}|null
     */
    public static function contactLink(string $said): ?array
    {
        $said = trim($said);
        if (preg_match('~^(?:/(?!/)\S*|https?://\S+)\z~', $said)) {
            return ['href' => $said, 'text' => ''];
        }
        $plain = (string) preg_replace('/^(mailto|tel):/', '', $said);
        if (preg_match('~^[^@\s/:?]+@[^@\s/:?]+\z~', $plain)) {
            return ['href' => "mailto:$plain", 'text' => $plain];
        }
        if (preg_match('/^\+?[\d\s().-]{5,}\z/', $plain)) {
            return ['href' => 'tel:' . preg_replace('/[^\d+]/', '', $plain), 'text' => $plain];
        }

        return null;
    }

    public function html(): string
    {
        $e = static fn (mixed $text): string => htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $w = array_map($e, $this->words);
        $nonce = $this->nonce !== '' ? " nonce=\"{$e($this->nonce)}\"" : '';
        $failed = $this->failed ? "\n  <p class=\"error\" role=\"alert\">{$w['failed']}</p>" : '';
        $contact = '';
        if ($this->contact !== null) {
            $contact = "\n  <p>{$w['cant']} <a href=\"{$e($this->contact['href'])}\">" . ($e($this->contact['text']) ?: $w['contact']) . '</a></p>';
        }

        return <<<HTML
            <!doctype html>
            <html lang="{$e($this->lang)}">
            <head>
              <meta charset="utf-8">
              <meta name="viewport" content="width=device-width, initial-scale=1">
              <title>{$w['title']}</title>
              <link rel="stylesheet" href="{$e($this->style)}">
              <script src="{$e($this->provider['script'])}"$nonce async defer></script>
            </head>
            <body>
            <main>
              <h1>{$w['title']}</h1>
              <p>{$w['intro']}</p>$failed
              <form method="post" action="{$e($this->action)}">
                <input type="hidden" name="next" value="{$e($this->next)}">
                <input type="hidden" name="why" value="{$e($this->why)}">
                <div class="{$e($this->provider['css_class'])}" data-sitekey="{$e($this->siteKey)}"></div>
                <button type="submit">{$w['continue']}</button>
              </form>
              <noscript><p>{$w['noscript']}</p></noscript>
              <p class="small">{$w['cookies']}</p>$contact
            </main>
            </body>
            </html>

            HTML;
    }
}
