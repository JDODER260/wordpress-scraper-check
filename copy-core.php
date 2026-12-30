<?php
/**
 * Puts scraper-check for PHP into core/, unchanged. A plugin has to bring everything along: php copy-core.php ../scraper-check-php
 */
declare(strict_types=1);

$from = rtrim($argv[1] ?? '../scraper-check-php', '/');
$into = __DIR__ . '/core';
$wanted = ['autoload.php', 'LICENSE'];
foreach (['src', 'data'] as $folder) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$from/$folder", FilesystemIterator::SKIP_DOTS)) as $file) {
        $name = strtr(substr((string) $file, strlen($from) + 1), '\\', '/');
        if (!in_array($name, ['src/Middleware.php', 'src/Testing.php', 'data/test-lists.bin'], true)) {
            $wanted[] = $name;
        }
    }
}
foreach ($wanted as $name) {
    @mkdir(dirname("$into/$name"), 0755, true);
    copy("$from/$name", "$into/$name") || exit("$name could not be copied\n");
}
echo count($wanted), " files\n";
