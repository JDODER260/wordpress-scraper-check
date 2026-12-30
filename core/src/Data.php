<?php

declare(strict_types=1);

namespace ScraperCheck;

/**
 * The shared data every language's version goes by: data/*.json, copied unchanged.
 */
final class Data
{
    public const FOLDER = __DIR__ . '/../data/';

    /** @var array<string, array<mixed>> */
    private static array $read = [];

    /**
     * @return array<mixed>
     */
    public static function read(string $name): array
    {
        return self::$read[$name] ??= self::decode((string) file_get_contents(self::FOLDER . $name . '.json'));
    }

    public static function text(string $name, string $key): string
    {
        $text = self::read($name)[$key] ?? null;

        return is_string($text) ? $text : throw new \LogicException("data/$name.json has no text called $key"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: whoever shows this text escapes it
    }

    /**
     * @return list<string>
     */
    public static function texts(string $name, string $key): array
    {
        $texts = self::read($name)[$key] ?? null;

        return is_array($texts) ? array_values(array_filter($texts, is_string(...))) : [];
    }

    /**
     * @return array<mixed>
     */
    public static function decode(string $json): array
    {
        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        return is_array($data) ? $data : throw new \UnexpectedValueException('not a list or an object');
    }
}
