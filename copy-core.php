<?php
/**
 * Puts scraper-check for PHP into core/: php copy-core.php ../scraper-check-php
 * With --check nothing is written, and it says whether core/ is what it should be.
 *
 * Two things are left out or added, because wordpress.org asks for them: what WordPress has a way of its own for (src/ here does that),
 * and a word to its checker where a rule doesn't fit, always with the reason. Nothing else is changed.
 */
declare(strict_types=1);

$from = rtrim($argv[1] ?? '../scraper-check-php', '/');
$into = __DIR__ . '/core';
$check = in_array('--check', $argv, true);

const OURS = [
    'src/Web.php',              // Download.php: WordPress's own requests
    'src/FileStore.php',        // Table.php: a table in WordPress's database
    'src/RedisStore.php',
    'src/StandardPage.php',     // Screen.php: escaped and enqueued the WordPress way
    'src/Program.php',          // WP-CLI
    'src/Middleware.php',
    'src/Testing.php',
    'data/test-lists.bin',
];
const THROWN = ['WordPress.Security.EscapeOutput.ExceptionNotEscaped', 'not output: whoever shows this text escapes it'];
const SEEKS = 'the 5 MB list is searched where it lies, a few bytes at a time; WP_Filesystem can only load it whole';
const SWAPS = 'written piece by piece beside the old file and then swapped in; WP_Filesystem can only write it whole from memory';
const FILES = 'WordPress.WP.AlternativeFunctions.file_system_operations_';
const WORDS = [
    'src/ScraperCheck.php' => [["isn't an address.\"", ...THROWN], ['error_log(', 'WordPress.PHP.DevelopmentFunctions.error_log_error_log', 'the plugin gives a log of its own']],
    'src/Answer.php' => [['echo $this->body', 'WordPress.Security.EscapeOutput.OutputNotEscaped', 'the whole page, in which src/Screen.php escaped every part; or the style sheet']],
    'src/Data.php' => [['has no text called', ...THROWN]],
    'src/Settings.php' => [['throw new SettingsError', ...THROWN], ['$_SERVER[$variable]', 'WordPress.Security.ValidatedSanitizedInput', 'the names of environment variables are fixed']],
    'src/Request.php' => [['$_SERVER[$name]', 'WordPress.Security.ValidatedSanitizedInput', 'src/Plugin.php unslashed it, and it is judged as it was sent']],
    'src/Names.php' => [['throw new \\UnexpectedValueException("', ...THROWN], ['raw.githubusercontent.com', 'PluginCheck.CodeAnalysis.Offloading.OffloadedContent', 'a list of names in JSON, not a script, style or picture']],
    'src/Lists/Sources.php' => [['throw new', ...THROWN], ['no $name in it', ...THROWN]],
    'src/Lists/Updater.php' => [['throw ', ...THROWN]],
    'src/Lists/WholeFile.php' => [
        ['throw new', ...THROWN], ['@fopen(', FILES . 'fopen', SWAPS], ['fclose(', FILES . 'fclose', SWAPS], ['@fwrite(', FILES . 'fwrite', SWAPS],
        ['@unlink(', 'WordPress.WP.AlternativeFunctions.unlink_unlink', SWAPS], ['@rename(', 'WordPress.WP.AlternativeFunctions.rename_rename', SWAPS], ['@mkdir(', FILES . 'mkdir', SWAPS],
    ],
    'src/Lists/ListsFile.php' => [['@fopen(', FILES . 'fopen', SEEKS], ['fclose(', FILES . 'fclose', SEEKS], ['fread(', FILES . 'fread', SEEKS]],
];

$dressed = static function (string $name, string $text): string {
    if ($name === 'autoload.php') {
        return str_replace("\nspl_autoload_register(", "\nif (!defined('ABSPATH')) {\n    exit;\n}\n\nspl_autoload_register(", $text, $done) ?: exit('autoload.php has changed');
    }
    foreach (WORDS[$name] ?? [] as [$part, $rule, $reason]) {
        $found = 0;
        $lines = explode("\n", $text);
        foreach ($lines as $i => $line) {
            if (str_contains($line, $part) && !str_starts_with(ltrim($line), '*')) {
                $found++;
                $lines[$i] = str_contains($line, '// phpcs:ignore ') ? str_replace('// phpcs:ignore ', "// phpcs:ignore $rule, ", $line) : "$line // phpcs:ignore $rule -- $reason";
            }
        }
        $found > 0 || exit("$name has no $part any more: look at WORDS in copy-core.php\n");
        $text = implode("\n", $lines);
    }

    return $text;
};

$made = [];
foreach (['autoload.php', 'LICENSE'] as $name) {
    $made[$name] = $dressed($name, strtr((string) file_get_contents("$from/$name"), ["\r\n" => "\n"]));
}
foreach (['src', 'data'] as $folder) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$from/$folder", FilesystemIterator::SKIP_DOTS)) as $file) {
        $name = strtr(substr((string) $file, strlen($from) + 1), '\\', '/');
        if (!in_array($name, OURS, true)) {
            $made[$name] = $dressed($name, strtr((string) file_get_contents((string) $file), ["\r\n" => "\n"]));
        }
    }
}
$there = [];
if (is_dir($into)) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($into, FilesystemIterator::SKIP_DOTS)) as $file) {
        $there[strtr(substr((string) $file, strlen($into) + 1), '\\', '/')] = strtr((string) file_get_contents((string) $file), ["\r\n" => "\n"]);
    }
}
ksort($made);
ksort($there);
if ($check) {
    echo $made === $there ? "the same\n" : "not the same\n";
    exit($made === $there ? 0 : 1);
}
foreach (array_diff_key($there, $made) as $name => $_) {
    unlink("$into/$name");
}
foreach ($made as $name => $text) {
    is_dir(dirname("$into/$name")) || mkdir(dirname("$into/$name"), 0755, true);
    file_put_contents("$into/$name", $text);
}
echo count($made), " files\n";
