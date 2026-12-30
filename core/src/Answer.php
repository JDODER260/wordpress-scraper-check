<?php

declare(strict_types=1);

namespace ScraperCheck;

/**
 * What to send instead of the page.
 */
final class Answer
{
    /**
     * @param list<array{string, string}> $headers
     * @param bool                        $asking  true when it is the check itself
     */
    public function __construct(
        public readonly int $status,
        public array $headers,
        public readonly string $body = '',
        public readonly bool $asking = false,
    ) {
    }

    /**
     * Send it, with PHP's own functions. A Content-Security-Policy that was set already gets the check's box let in.
     */
    public function send(?ScraperCheck $check = null): void
    {
        foreach ($this->asking && $check !== null ? headers_list() : [] as $line) {
            [$name, $value] = [...explode(':', $line, 2), ''];
            if (Csp::isPolicy($name)) {
                header("$name: " . $check->csp(trim($value)));
            }
        }
        http_response_code($this->status);
        foreach ($this->headers as [$name, $value]) {
            header("$name: $value", $name !== 'Set-Cookie');
        }
        echo $this->body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the whole page, in which src/Screen.php escaped every part; or the style sheet
    }
}
