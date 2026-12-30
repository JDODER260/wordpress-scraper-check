<?php
// Asks a real WordPress for its pages: php tests/run.php <a WordPress folder with sqlite-database-integration in its plugins>
declare(strict_types=1);

$site = strtr((string) realpath($argv[1]), '\\', '/');
$url = 'http://127.0.0.1:' . ($argv[2] ?? 41891);
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/install.php') . ' ' . escapeshellarg($site) . " $url", $code);
$code === 0 || exit(1);
$null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
$server = proc_open([PHP_BINARY, '-S', substr($url, 7), '-t', $site, __DIR__ . '/router.php'], [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
register_shutdown_function(static function () use ($server): void {
    proc_terminate($server);
});

$jar = [];
$get = static function (string $path, string $address = '8.20.30.40', ?array $form = null, bool $me = false, string $cookie = '') use ($url, &$jar): array {
    $headers = [
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36',
        'Accept-Language: en-US,en;q=0.9', 'Sec-Fetch-Mode: navigate', "X-Real-IP: $address", 'Content-Type: application/x-www-form-urlencoded',
        'Cookie: ' . implode('; ', array_filter([$cookie, ...($me ? array_map(static fn ($n, $v) => "$n=$v", array_keys($jar), $jar) : [])])),
    ];
    $context = stream_context_create(['http' => ['method' => $form === null ? 'GET' : 'POST', 'content' => http_build_query($form ?? []), 'header' => $headers, 'ignore_errors' => true, 'follow_location' => 0]]);
    for ($try = 0; !($file = @fopen($url . $path, 'rb', false, $context)) && $try < 50; $try++) {
        usleep(100_000);
    }
    $lines = stream_get_meta_data($file)['wrapper_data'];
    foreach ($me ? $lines : [] as $line) {
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $line, $found)) {
            $jar[$found[1]] = $found[2];
        }
    }

    return [(int) explode(' ', $lines[0])[1], (string) stream_get_contents($file), implode("\n", $lines)];
};
$bad = 0;
$is = static function (string $what, mixed $expected, mixed $found) use (&$bad): void {
    $ok = is_string($expected) && is_string($found) ? str_contains($found, $expected) : $expected === $found;
    echo $ok ? 'ok    ' : 'WRONG ', $what, "\n";
    if (!$ok) {
        $bad++;
        echo '      expected ', json_encode($expected), ', got ', substr((string) json_encode($found), 0, 700), "\n";
    }
};
$cloud = '3.10.20.30';

$is('no keys and no lists: nobody is asked', [200, 200], [$get('/')[0], $get('/', $cloud)[0]]);
$get('/wp-login.php', me: true);
$is('signing in', 302, $get('/wp-login.php', form: ['log' => 'me', 'pwd' => 'pw', 'wp-submit' => 'x', 'testcookie' => 1], me: true)[0]);
[$status, $page] = $get('/wp-admin/options-general.php?page=scraper-check', me: true);
$is('the settings page', [200, true], [$status, str_contains($page, 'Nobody is asked yet.') && str_contains($page, 'site_key and secret_key')]);
$is('...is for the owner only', 302, $get('/wp-admin/options-general.php?page=scraper-check')[0]);
preg_match('/name="_wpnonce" value="([^"]+)"[^>]*>(?=<input type="hidden" name="_wp_http_referer"[^>]*>\s*<input type="hidden" name="scraper_check\[form\]")/', $page, $nonce);
$save = static fn (array $more): array => $get('/wp-admin/options.php', form: ['option_page' => 'scraper-check', 'action' => 'update', '_wpnonce' => $nonce[1] ?? '', '_wp_http_referer' => '/wp-admin/options-general.php?page=scraper-check', 'scraper_check' => $more + [
    'form' => 1, 'enabled' => 1, 'behind_cloudflare' => 1, 'robots' => 1, 'provider' => 'turnstile', 'site_key' => 'site-key', 'secret_key' => '', 'pages_a_minute' => 60,
    'address_header' => 'X-Real-IP', 'contact' => '/contact/', 'home_countries' => 'US', 'exempt_paths' => "/webhooks/\r\n", 'allow_ips' => '9.9.8.7',
]], me: true);
$is('saving the settings', 302, $save(['secret_key' => 'secret-key'])[0]);
$folder = glob("$site/wp-content/uploads/scraper-check-*")[0] ?? '';
$is('a shut folder of its own', true, $folder !== '' && is_file("$folder/.htaccess") && is_file("$folder/index.php"));
copy(__DIR__ . '/test-lists.bin', "$folder/addresses.bin");
[, $page] = $get('/wp-admin/options-general.php?page=scraper-check', me: true);
$is('it works now', 'The check is working.', $page);
$is('the secret key is not shown', false, str_contains($page, 'secret-key"') || str_contains($page, 'value="secret-key'));

$is('a person at home', [200, true], [($home = $get('/'))[0], str_contains($home[1], '<!-- the page -->')]);
[$status, $page, $headers] = $get("/?s=o'neil&b=2", $cloud);
$is('a rented server', [403, true], [$status, str_contains($page, 'class="cf-turnstile" data-sitekey="site-key"')]);
$is('...keeps where they were going, without backslashes', 'name="next" value="/?s=o', $page);
$is('...no backslash', false, str_contains($page, '\\'));
$is('...no cache keeps it', 'no-store', $headers);
$is('the style sheet', 'text/css', $get('/are-you-human/style.css', $cloud)[2]);
$is('...the page has it, and the provider\'s script', [1, 1], [preg_match('~<link rel=.stylesheet.[^>]+human\.css~', $page), preg_match('~<script(?=[^>]* async)[^>]+challenges\.cloudflare\.com~', $page)]);
$is('not passed', 403, $get('/are-you-human/', $cloud, ['cf-turnstile-response' => 'bad'])[0]);
[$status, , $headers] = $get('/are-you-human/', $cloud, ['cf-turnstile-response' => 'good', 'next' => '/sample-page/', 'why' => 'cloud']);
$is('passed', [303, true], [$status, str_contains($headers, 'Location: /sample-page/')]);
preg_match('/scraper_check_pass=[^;]+/', $headers, $pass);
$is('...and not asked again', 200, $get('/sample-page/', $cloud, cookie: $pass[0] ?? '')[0]);
$is('who is signed in is not asked', 200, $get('/', $cloud, me: true)[0]);
foreach (['/feed/', '/hello-world/feed/', '/wp-json/', '/?rest_route=/', '/wp-login.php', '/wp-sitemap.xml', '/robots.txt', '/wp-includes/css/buttons.css'] as $path) {
    $is("not asked at $path", 200, $get($path, $cloud)[0]);
}
$is('not asked at an address of yours', 404, $get('/webhooks/x', $cloud)[0]);
$is('robots.txt asks the AI crawlers', 'User-agent: GPTBot', $get('/robots.txt')[1]);
$is('a hidden file, and who asked for one', [403, 403], [$get('/.env', '8.20.30.99')[0], $get('/', '8.20.30.99')[0]]);
$is('/wp-login.php is no hidden file here', 200, $get('/', '8.20.30.40')[0]);
$save(['address_header' => 'HTTP_X_REAL_IP']);
[, $page] = $get('/wp-admin/options-general.php?page=scraper-check&settings-updated=true', me: true);
$run = static fn (string $script, string ...$more): array => [PHP_BINARY, __DIR__ . "/$script", $site, ...$more];
$is('the table', 'the table is good', trim((string) shell_exec(implode(' ', array_map(escapeshellarg(...), $run('table.php'))))));
$all = array_map(static fn () => proc_open($run('table.php', '50'), [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $_), range(1, 4));
foreach ($all as $one) {
    while (proc_get_status($one)['running']) {
        usleep(20_000);
    }
}
$table = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/together.php') . ' ' . escapeshellarg($site)));
$is('four at once, 50 each', '200', $table);
$is('a mistake is told, and changes nothing', [true, 403], [str_contains($page, 'address_header is the header as it is sent'), $get('/', $cloud)[0]]);
$is('the week on the settings page', 'Rented server: ', $page);
$log = array_filter(explode("\n", (string) @file_get_contents("$site/wp-content/debug.log")), static fn (string $line): bool => $line !== '' && !str_contains($line, 'WordPress.org'));
$is('nothing of ours in WordPress\'s error log', [], array_values($log));

if (in_array('keep', $argv, true)) {
    echo "running at $url: ", $get('/', me: true)[0], "\n";
    sleep(240);
}
$config = (string) file_get_contents("$site/wp-config.php");
file_put_contents("$site/wp-config.php", str_replace('<?php', "<?php\ndefine('SCRAPER_CHECK_OFF', true);", $config));
sleep(3);        // opcache looks at a file again after two seconds
$is('switched off in wp-config.php', 200, $get('/', $cloud)[0]);
file_put_contents("$site/wp-config.php", $config);

// Deleting it.
$said = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/delete.php') . ' ' . escapeshellarg($site));
$is('deleting it leaves nothing', ['planned gone', false], [trim((string) $said), is_dir($folder)]);
echo $bad === 0 ? "all good\n" : "$bad wrong\n";
exit($bad === 0 ? 0 : 1);
