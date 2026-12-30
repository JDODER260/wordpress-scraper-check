<?php

declare(strict_types=1);

namespace ScraperCheck;

/**
 * One visit. No framework is known here.
 */
final class Request
{
    /** @var array<string, string> by name in small letters */
    public readonly array $headers;
    /** @var array<string, string> */
    public readonly array $cookies;
    /** Decoded. */
    public readonly string $path;
    public readonly string $query;
    /** The path and query, percent-encoded as they were sent. */
    public readonly string $target;

    /**
     * @param iterable<string, string|list<string>> $headers
     * @param string                                $remote the address of the connection, "" for a socket file
     * @param string                                $prefix where the site is, if it isn't at the top ("/shop"); part of the target already
     * @param string|null                           $route  the framework's pattern for this page ("/item/{id}"), never the page's own address
     * @param (\Closure(int): string)|null          $body   gives at most that many bytes of the form
     * @param mixed                                 $native the framework's own request, for your functions
     * @param string                                $nonce  for a Content-Security-Policy that goes by them
     */
    public function __construct(
        public readonly string $method,
        string $target,
        public readonly bool $https = false,
        public readonly string $remote = '',
        iterable $headers = [],
        public readonly string $prefix = '',
        public readonly ?string $route = null,
        private readonly ?\Closure $body = null,
        public readonly mixed $native = null,
        public readonly string $nonce = '',
    ) {
        $all = [];
        foreach ($headers as $name => $value) {
            $name = strtolower((string) $name);
            $value = is_array($value) ? implode($name === 'cookie' ? '; ' : ', ', $value) : (string) $value;
            $all[$name] = isset($all[$name]) ? $all[$name] . ($name === 'cookie' ? '; ' : ', ') . $value : $value;
        }
        $this->headers = $all;
        // One by one, so that an odd cookie of somebody else's doesn't hide the others.
        $cookies = [];
        foreach (explode(';', $all['cookie'] ?? '') as $piece) {
            if (str_contains($piece, '=')) {
                [$name, $value] = explode('=', $piece, 2);
                $cookies[trim($name)] ??= trim(trim($value), '"');
            }
        }
        $this->cookies = $cookies;
        $this->target = (string) preg_replace('~^https?://[^/?#]*~i', '', $target) ?: '/';
        [$path, $this->query] = [...explode('?', $this->target, 2), ''];
        $this->path = rawurldecode($path);
    }

    /**
     * The visit PHP itself knows of.
     */
    public static function fromGlobals(string $prefix = '', mixed $native = null): self
    {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (is_string($name) && is_string($value) && str_starts_with($name, 'HTTP_')) {
                $headers[strtr(substr($name, 5), '_', '-')] = $value;
            }
        }
        $headers['content-type'] = self::server('CONTENT_TYPE');

        return new self(
            strtoupper(self::server('REQUEST_METHOD') ?: 'GET'),
            self::server('REQUEST_URI') ?: '/',
            !in_array(strtolower(self::server('HTTPS')), ['', 'off', '0'], true),
            self::server('REMOTE_ADDR'),
            $headers,
            rtrim($prefix, '/'),
            body: static fn (int $most): string => (string) file_get_contents('php://input', false, null, 0, $most),
            native: $native ?? $_SERVER,
        );
    }

    public function header(string $name): string
    {
        return $this->headers[$name] ?? '';
    }

    public function agent(): string
    {
        return $this->header('user-agent');
    }

    public function body(int $most): string
    {
        return $this->body === null ? '' : ($this->body)($most);
    }

    private static function server(string $name): string
    {
        return is_string($_SERVER[$name] ?? null) ? $_SERVER[$name] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- src/Plugin.php unslashed it, and it is judged as it was sent
    }
}
