<?php

declare(strict_types=1);

/*
 * Checks resources/boost/guidelines/*.blade.php the way Boost consumes them:
 * each file is compiled and rendered with Laravel's Blade engine.
 *
 * - Rendering must not throw.
 * - The guideline is prose, so Blade must leave it untouched: the compiled
 *   template must equal the source. A stray "@" directive or "{{" in prose
 *   would otherwise be executed or swallowed when Boost renders it.
 *
 * Needs the dev dependencies (composer install). Exit 1 on any failure.
 *
 * Usage: php bin/check-guideline.php [repo-root]
 */

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;

$root = realpath($argv[1] ?? dirname(__DIR__));
if ($root === false) {
    fwrite(STDERR, "Repository root not found.\n");
    exit(2);
}

require dirname(__DIR__).'/vendor/autoload.php';

$cache = sys_get_temp_dir().'/magna-devtools-blade-'.getmypid();
@mkdir($cache, 0777, true);

$compiler = new BladeCompiler(new Filesystem, $cache);
$files = glob($root.'/resources/boost/guidelines/*.blade.php') ?: [];
$errors = [];

if ($files === []) {
    $errors[] = 'resources/boost/guidelines: no guidelines found';
}

foreach ($files as $file) {
    $label = 'resources/boost/guidelines/'.basename($file);
    $source = (string) file_get_contents($file);
    $compiled = $compiler->compileString($source);

    if (rtrim($compiled) !== rtrim($source)) {
        $errors[] = "{$label}: Blade changes the text when compiling it; remove \"@\" directives and \"{{\" from the prose";
    }

    try {
        $render = static function (string $__php): string {
            ob_start();
            eval('?>'.$__php);

            return (string) ob_get_clean();
        };
        $output = $render($compiled);

        if (trim($output) === '') {
            $errors[] = "{$label}: renders to an empty string";
        }
    } catch (Throwable $e) {
        $errors[] = "{$label}: rendering failed: ".$e->getMessage();
    }
}

(new Filesystem)->deleteDirectory($cache);

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors).PHP_EOL);
    exit(1);
}

echo count($files)." guideline(s) OK.\n";
