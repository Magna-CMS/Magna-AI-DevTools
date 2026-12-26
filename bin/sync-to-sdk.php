<?php

declare(strict_types=1);

/*
 * Copies the Boost guideline and skills from this repository into a Magna
 * Plugin SDK checkout, so projects that only require the SDK become
 * Magna-aware too (PLAN.md, decision 3). This repository is the single
 * source; the SDK copy is generated and must never be edited by hand.
 *
 * What it writes in the SDK checkout:
 * - resources/boost/guidelines/core.blade.php
 * - resources/boost/skills/<skill>/... (every skill; skills no longer in this
 *   repository are removed from the SDK)
 * - resources/boost/GENERATED.md, naming the source commit
 *
 * Nothing outside resources/boost/ is touched. Run it on a branch of the SDK,
 * review the diff, and release it as an SDK patch.
 *
 * Usage: php bin/sync-to-sdk.php <path-to-sdk-checkout> [--check]
 *   --check  write nothing; exit 1 if the SDK copy differs from this repository
 */

$args = array_slice($argv, 1);
$check = in_array('--check', $args, true);
$paths = array_values(array_filter($args, static fn (string $arg): bool => $arg !== '--check'));

if (count($paths) !== 1) {
    fwrite(STDERR, "Usage: php bin/sync-to-sdk.php <path-to-sdk-checkout> [--check]\n");
    exit(2);
}

$source = dirname(__DIR__).'/resources/boost';
$sdk = realpath($paths[0]);

if ($sdk === false || ! is_file($sdk.'/composer.json')) {
    fwrite(STDERR, "Not an SDK checkout: {$paths[0]}\n");
    exit(2);
}

$composer = json_decode((string) file_get_contents($sdk.'/composer.json'), true);
if (! is_array($composer) || ($composer['name'] ?? null) !== 'magna-cms/plugin-sdk') {
    fwrite(STDERR, "composer.json in {$sdk} is not magna-cms/plugin-sdk.\n");
    exit(2);
}

$target = $sdk.'/resources/boost';

/**
 * Files under $dir as relative path => contents, with "/" separators.
 *
 * @return array<string, string>
 */
function snapshot(string $dir): array
{
    if (! is_dir($dir)) {
        return [];
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile()) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            $files[$relative] = str_replace("\r\n", "\n", (string) file_get_contents($file->getPathname()));
        }
    }

    ksort($files);

    return $files;
}

$wanted = [];
foreach (snapshot($source) as $relative => $contents) {
    if ($relative === 'guidelines/core.blade.php' || str_starts_with($relative, 'skills/')) {
        $wanted[$relative] = $contents;
    }
}

if (! isset($wanted['guidelines/core.blade.php'])) {
    fwrite(STDERR, "Source guideline resources/boost/guidelines/core.blade.php not found.\n");
    exit(2);
}

$commit = trim((string) shell_exec('git -C '.escapeshellarg(dirname(__DIR__)).' rev-parse --short HEAD'));
$wanted['GENERATED.md'] = "# Generated — do not edit\n\n"
    ."Copied from [Magna-CMS/Magna-AI-DevTools](https://github.com/Magna-CMS/Magna-AI-DevTools)"
    .($commit !== '' ? " at `{$commit}`" : '')." by `bin/sync-to-sdk.php`.\n"
    ."Change the guideline and skills there, then re-run the sync.\n";

$current = snapshot($target);

if ($check) {
    $compare = static function (array $files): array {
        unset($files['GENERATED.md']);

        return $files;
    };

    if ($compare($current) === $compare($wanted)) {
        echo "SDK copy is in sync.\n";
        exit(0);
    }

    foreach (array_keys($compare($wanted) + $compare($current)) as $relative) {
        if (($current[$relative] ?? null) !== ($wanted[$relative] ?? null)) {
            fwrite(STDERR, "differs: resources/boost/{$relative}\n");
        }
    }

    exit(1);
}

foreach (array_diff_key($current, $wanted) as $relative => $_) {
    unlink($target.'/'.$relative);
    echo "removed  resources/boost/{$relative}\n";
}

foreach ($wanted as $relative => $contents) {
    $path = $target.'/'.$relative;

    if (($current[$relative] ?? null) === $contents) {
        continue;
    }

    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }

    file_put_contents($path, $contents);
    echo (isset($current[$relative]) ? 'updated  ' : 'added    ')."resources/boost/{$relative}\n";
}

// Remove directories left empty by removed skills.
$dirs = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST,
);
foreach ($dirs as $dir) {
    if ($dir instanceof SplFileInfo && $dir->isDir() && (scandir($dir->getPathname()) ?: []) === ['.', '..']) {
        rmdir($dir->getPathname());
    }
}

echo "SDK copy written to {$target}.\n";
