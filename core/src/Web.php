<?php

declare(strict_types=1);

namespace ScraperCheck;

/**
 * The two things this asks of the internet: a list, and whether a visitor passed. With curl if PHP has it, else without.
 */
final class Web
{
    private const BIGGEST = 80 * 1024 * 1024;       // no list is near this
    private const AGENT = 'Mozilla/5.0 (compatible; address list update)';

    /** A file of certificates to believe, for a server whose PHP has none set up. Empty: whatever PHP has. */
    public static string $certificates = '';

    /**
     * A list, over https (or a file of the site's own), in a file that goes by itself.
     *
     * @return resource
     */
    public static function fetch(string $url)
    {
        if (str_starts_with($url, 'file://')) {
            $file = @fopen(substr($url, DIRECTORY_SEPARATOR === '\\' ? 8 : 7), 'rb');

            return $file !== false ? $file : throw new \RuntimeException('there is no such file');
        }
        $into = tmpfile() ?: throw new \RuntimeException('no room for a temporary file');
        for ($hop = 0; $hop < 6; $hop++) {
            if (!str_starts_with($url, 'https://')) {
                throw new \RuntimeException($hop > 0 ? "sent on to an address that isn't https" : 'only https:// and file:// addresses');
            }
            [$status, $onward] = self::once($url, null, 60, $into);
            if ($status >= 300 && $status < 400 && $onward !== '') {
                $url = str_starts_with($onward, '/') ? preg_replace('~^(https://[^/]+).*~', '$1', $url) . $onward : $onward;
                ftruncate($into, 0);
                rewind($into);
                continue;
            }
            if ($status !== 200) {
                throw new \RuntimeException("the server said $status");
            }
            rewind($into);

            return $into;
        }
        throw new \RuntimeException('sent on too many times');
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<mixed>
     */
    public static function ask(string $url, array $fields): array
    {
        $into = fopen('php://temp', 'w+b') ?: throw new \RuntimeException('no memory');
        self::once($url, http_build_query($fields), 5, $into);
        rewind($into);

        return Data::decode((string) stream_get_contents($into, 65536));
    }

    /**
     * @param resource $into
     *
     * @return array{int, string} the status, and where it was sent on to
     */
    private static function once(string $url, ?string $post, int $seconds, $into): array
    {
        if (!function_exists('curl_init')) {
            return self::withoutCurl($url, $post, $seconds, $into);
        }
        $size = 0;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_USERAGENT => self::AGENT, CURLOPT_CONNECTTIMEOUT => min($seconds, 15), CURLOPT_TIMEOUT => $post === null ? 600 : $seconds,
            CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => $seconds, CURLOPT_ENCODING => '',
            CURLOPT_WRITEFUNCTION => static function ($curl, string $bytes) use (&$size, $into): int {
                $size += strlen($bytes);

                return $size > self::BIGGEST ? 0 : (int) fwrite($into, $bytes);
            },
        ] + ($post === null ? [] : [CURLOPT_POSTFIELDS => $post])
            + (self::$certificates === '' ? [] : [CURLOPT_CAINFO => self::$certificates]));
        if (curl_exec($curl) === false) {
            throw new \RuntimeException($size > self::BIGGEST ? 'far too big' : curl_error($curl));
        }

        return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL)];
    }

    /**
     * @param resource $into
     *
     * @return array{int, string}
     */
    private static function withoutCurl(string $url, ?string $post, int $seconds, $into): array
    {
        $about = ['timeout' => $seconds, 'user_agent' => self::AGENT, 'follow_location' => 0, 'ignore_errors' => true];
        if ($post !== null) {
            $about += ['method' => 'POST', 'content' => $post, 'header' => 'Content-Type: application/x-www-form-urlencoded'];
        }
        $from = @fopen($url, 'rb', false, stream_context_create(['http' => $about, 'ssl' => self::$certificates === '' ? [] : ['cafile' => self::$certificates]]));
        if ($from === false) {
            throw new \RuntimeException('it could not be reached');
        }
        [$status, $onward] = [0, ''];
        foreach ((array) (stream_get_meta_data($from)['wrapper_data'] ?? []) as $line) {
            if (preg_match('~^HTTP/\S+ (\d{3})~', (string) $line, $found)) {
                $status = (int) $found[1];
            } elseif (stripos((string) $line, 'location:') === 0) {
                $onward = trim(substr((string) $line, 9));
            }
        }
        $size = stream_copy_to_stream($from, $into, self::BIGGEST + 1);
        $cut = stream_get_meta_data($from)['timed_out'];
        fclose($from);
        if ($cut || $size > self::BIGGEST) {
            throw new \RuntimeException($cut ? 'it stopped in the middle' : 'far too big');
        }

        return [$status, $onward];
    }
}
