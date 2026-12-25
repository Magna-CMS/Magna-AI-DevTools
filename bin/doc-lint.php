<?php

declare(strict_types=1);

/*
 * Lints what the docs, the Boost guideline and the skills cite against real
 * Magna checkouts, so a doc cannot keep citing something core has removed.
 *
 * Scanned: docs/**\/*.md, resources/boost/guidelines/core.blade.php and
 * resources/boost/skills/**\/*.md. Skipped: anything under examples/, the
 * fictional acme/ + Acme\ names, placeholders ({vendor}, <name>, *, ...) and URLs.
 *
 * Checked:
 *  - path:    repo-relative paths in inline code (src/Magna/..., config/...,
 *             database/..., routes/..., tests/...). A path is fine when it
 *             exists in any given checkout. Unresolved paths that are about a
 *             plugin, theme or the SDK are only misses when core, SDK and
 *             Pages are all given; otherwise they are reported as skipped.
 *  - class:   fully-qualified Magna\... names (inline code and code fences),
 *             resolved through each checkout's composer.json PSR-4 map: core,
 *             then SDK, then Pages. Classes in other first-party plugin
 *             namespaces (--plugin-ns) are skipped, as no checkout is given.
 *  - command: magna:* artisan commands, against $signature / $name /
 *             #[AsCommand] / Artisan::command() in core and Pages. Commands
 *             of first-party plugins that are not given (--plugin-cmd) are skipped.
 *
 * A line may carry `<!-- doc-lint-ignore: a, b -->` to exempt named citations
 * that are deliberately false ("never in app/Models", "no magna:install command").
 *
 * Output: "file:line: kind: citation (reason)" per miss, then a summary line.
 * Exit 1 on any miss, 2 on bad usage. --json prints a machine-readable report.
 *
 * Usage: php bin/doc-lint.php <core-checkout> [--sdk=<dir>] [--pages=<dir>] [--json]
 */

const CODE_ONLY_ROOTS = ['src', 'config', 'app', 'bootstrap', 'database', 'routes', 'resources', 'tests', 'lang', 'public', 'schemas', 'schema', 'docs', 'bin', '.githooks', '.github'];
// Runtime or user-project locations: not part of any reference checkout.
const RUNTIME_PREFIXES = ['vendor/', 'node_modules/', 'storage/', 'public/build', 'public/storage', 'bootstrap/cache', 'plugins/', 'plugins-dev/', 'themes/', 'database/database.sqlite', 'tests/Feature/<'];
// Namespaces and commands of first-party plugins whose repos are not passed in.
const PLUGIN_NAMESPACES = ['Blog', 'Seo', 'Forms', 'Docs', 'Defence', 'MessageLite', 'PluginManager', 'Licensing'];
const PLUGIN_COMMAND_PREFIXES = ['magna:docs:', 'magna:seo:', 'magna:blog:', 'magna:forms:', 'magna:defence:', 'magna:message-lite:'];
// What the optional checkouts own: skipped (not failed) when that checkout is not given.
const OWNED_BY = [
    'sdk' => ['namespaces' => ['Contracts', 'Plugins', 'Admin', 'Captcha'], 'commands' => []],
    'pages' => ['namespaces' => ['Pages'], 'commands' => ['magna:pages:', 'magna:theme:', 'magna:theme-addon:', 'magna:block:', 'magna:site:']],
];

$root = dirname(__DIR__);
$json = false;
$checkouts = [];
$positional = [];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--json') {
        $json = true;
    } elseif (preg_match('/^--(sdk|pages)=(.+)$/', $arg, $m) === 1) {
        $checkouts[$m[1]] = $m[2];
    } elseif (str_starts_with($arg, '--')) {
        fail("Unknown option {$arg}");
    } else {
        $positional[] = $arg;
    }
}

if (count($positional) !== 1) {
    fail('Usage: php bin/doc-lint.php <core-checkout> [--sdk=<dir>] [--pages=<dir>] [--json]');
}
$checkouts = ['core' => $positional[0]] + $checkouts;

foreach ($checkouts as $name => $dir) {
    $real = realpath($dir);
    if ($real === false || ! is_file($real.'/composer.json')) {
        fail("The {$name} checkout '{$dir}' is not a directory with a composer.json.");
    }
    $checkouts[$name] = str_replace('\\', '/', $real);
}

function fail(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(2);
}

/** @return array<string, list<string>> namespace prefix => directories (absolute) */
function psr4(string $dir): array
{
    $composer = json_decode((string) file_get_contents($dir.'/composer.json'), true);
    $map = [];
    foreach (['autoload', 'autoload-dev'] as $section) {
        foreach ($composer[$section]['psr-4'] ?? [] as $prefix => $paths) {
            foreach ((array) $paths as $path) {
                $map[$prefix][] = rtrim($dir.'/'.$path, '/');
            }
        }
    }

    return $map;
}

/** @param array<string, array<string, list<string>>> $maps */
function classResolves(string $class, array $maps): bool
{
    foreach ($maps as $map) {
        foreach ($map as $prefix => $dirs) {
            if (! str_starts_with($class.'\\', $prefix)) {
                continue;
            }
            $rest = str_replace('\\', '/', substr($class.'\\', strlen($prefix), -1));
            foreach ($dirs as $dir) {
                if ($rest === '' || is_file("{$dir}/{$rest}.php") || is_dir("{$dir}/{$rest}")) {
                    return true;
                }
            }
        }
    }

    return false;
}

/** @return array<string, true> command names declared in a checkout's PHP */
function commandsIn(string $dir): array
{
    $found = [];
    $patterns = [
        '/\$signature\s*=\s*[\'"]([a-z][\w:-]*)/',
        '/\$name\s*=\s*[\'"]([a-z][\w:-]*)[\'"]/',
        '/AsCommand\(\s*(?:name:\s*)?[\'"]([a-z][\w:-]*)[\'"]/',
        '/Artisan::command\(\s*[\'"]([a-z][\w:-]*)/',
    ];

    foreach (['src', 'app', 'routes'] as $sub) {
        if (! is_dir("{$dir}/{$sub}")) {
            continue;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$dir}/{$sub}", FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (! str_contains($code, 'magna:')) {
                continue;
            }
            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, $code, $m) > 0) {
                    foreach ($m[1] as $name) {
                        $found[$name] = true;
                    }
                }
            }
        }
    }

    return $found;
}

/** @return list<string> */
function scanTargets(string $root): array
{
    $files = [];
    $docs = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/docs', FilesystemIterator::SKIP_DOTS));
    $skills = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/resources/boost/skills', FilesystemIterator::SKIP_DOTS));
    foreach ([$docs, $skills] as $iterator) {
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'md') {
                $files[] = str_replace('\\', '/', $file->getPathname());
            }
        }
    }
    $files[] = $root.'/resources/boost/guidelines/core.blade.php';
    $files = array_values(array_filter($files, static fn (string $f): bool => ! str_contains($f, '/examples/')));
    sort($files);

    return $files;
}

/** The name of the not-given checkout that owns this namespace or command, if any. */
function missingOwner(array $checkouts, string $kind, string $name): ?string
{
    foreach (OWNED_BY as $owner => $owns) {
        foreach ($owns[$kind] as $prefix) {
            if (! isset($checkouts[$owner]) && ($kind === 'namespaces' ? $name === $prefix : str_starts_with($name.':', $prefix))) {
                return $owner;
            }
        }
    }

    return null;
}

function isPlaceholder(string $text): bool
{
    return preg_match('/[{}<>*$]|\.\.|\bacme\b|Acme\\\\/i', $text) === 1;
}

$maps = array_map('psr4', $checkouts);
$commands = [];
foreach (array_diff_key($checkouts, ['sdk' => 1]) as $dir) {
    $commands += commandsIn($dir);
}

$misses = [];
$skipped = [];
$counts = ['path' => 0, 'class' => 0, 'command' => 0];

/** @param array<string, mixed> $ctx */
function record(array &$list, array $ctx, string $kind, string $citation, string $reason): void
{
    $list[] = ['file' => $ctx['file'], 'line' => $ctx['line'], 'kind' => $kind, 'citation' => $citation, 'reason' => $reason];
}

foreach (scanTargets($root) as $file) {
    $relative = substr($file, strlen(str_replace('\\', '/', $root)) + 1);
    $pluginDoc = preg_match('#^docs/(plugin-development|theme-development|reference/first-party-plugins)#', $relative) === 1;
    $inFence = false;

    foreach (preg_split('/\r\n|\n|\r/', (string) file_get_contents($file)) ?: [] as $index => $line) {
        $ctx = ['file' => $relative, 'line' => $index + 1];

        if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
            $inFence = ! $inFence;

            continue;
        }

        $ignored = [];
        if (preg_match('/<!--\s*doc-lint-ignore:\s*(.+?)\s*-->/', $line, $ig) === 1) {
            $ignored = array_map('trim', explode(',', $ig[1]));
            $line = str_replace($ig[0], '', $line);
        }
        $line = (string) preg_replace('#https?://[^\s)>`]+#', '', $line);
        $spans = [];
        if ($inFence) {
            $spans[] = $line;
        } elseif (preg_match_all('/`([^`]+)`/', $line, $m) > 0) {
            $spans = $m[1];
        }

        foreach ($spans as $span) {
            $isInline = ! $inFence;

            // 1. Paths: only a whole inline span that is a path.
            if ($isInline && preg_match('#^(\.?[A-Za-z0-9_-]+(?:/[A-Za-z0-9_.@-]+)*/?)(?::\d+|::\w+)?$#', trim($span), $p) === 1 && str_contains($p[1], '/')) {
                $path = $p[1];
                if (in_array($path, $ignored, true)) {
                    continue;
                }
                $top = explode('/', $path)[0];
                $skip = ! in_array($top, CODE_ONLY_ROOTS, true) || isPlaceholder($path);
                foreach (RUNTIME_PREFIXES as $prefix) {
                    $skip = $skip || str_starts_with($path, $prefix);
                }
                if (! $skip) {
                    $counts['path']++;
                    $exists = false;
                    foreach ([...array_values($checkouts), $root] as $dir) {
                        $exists = $exists || file_exists($dir.'/'.rtrim($path, '/'));
                    }
                    if (! $exists) {
                        $pluginScope = ($pluginDoc || preg_match('/\b(plugin|SDK|Pages|theme)\b/i', $line) === 1) && ! str_starts_with($path, 'src/Magna/');
                        $checkable = (isset($checkouts['pages']) && (basename($relative) === 'pages.md' || preg_match('/\bPages\b/', $line) === 1))
                            || (isset($checkouts['sdk']) && preg_match('/\bSDK\b|plugin-sdk/', $line) === 1);
                        if ($pluginScope && ! $checkable) {
                            record($skipped, $ctx, 'path', $path, 'path in a plugin, theme or SDK not given; cannot check');
                        } else {
                            record($misses, $ctx, 'path', $path, 'not found in '.implode(', ', array_keys($checkouts)));
                        }
                    }
                }
            }

            // 2. Fully-qualified classes (also in code fences).
            if (preg_match_all('/(?<![\w\\\\])Magna(?:\\\\{1,2}[A-Za-z_]\w*)+(?:\\\\{1,2}[*{])?/', $span, $m) > 0) {
                foreach ($m[0] as $raw) {
                    $class = (string) preg_replace('/\\\\{1,2}/', '\\', $raw);
                    $class = rtrim($class, '\\*{');
                    if (in_array($class, $ignored, true)) {
                        continue;
                    }
                    if (stripos($class, 'acme') !== false) {
                        continue;
                    }
                    $counts['class']++;
                    $namespace = explode('\\', $class)[1] ?? '';
                    $parts = explode('\\', $class);
                    $last = end($parts);
                    $ok = classResolves($class, $maps)
                        || (ctype_lower($last[0]) && classResolves(implode('\\', array_slice($parts, 0, -1)), $maps));
                    if ($ok) {
                        continue;
                    }
                    if (($owner = missingOwner($checkouts, 'namespaces', $namespace)) !== null) {
                        record($skipped, $ctx, 'class', $class, "owned by the {$owner} checkout; --{$owner} not given");
                    } elseif (in_array($namespace, PLUGIN_NAMESPACES, true)) {
                        record($skipped, $ctx, 'class', $class, "first-party plugin namespace Magna\\{$namespace}; no checkout given");
                    } else {
                        record($misses, $ctx, 'class', $class, 'no PSR-4 match in '.implode(', ', array_keys($checkouts)));
                    }
                }
            }

            // 3. artisan commands (also in code fences).
            if (preg_match_all('/(?<![\w:\/.-])magna:[a-z][a-z0-9-]*(?::[a-z][a-z0-9-]*)*(?![\w:*-])/', $span, $m) > 0) {
                foreach ($m[0] as $command) {
                    if (stripos($command, 'acme') !== false) {
                        continue;
                    }
                    if (in_array($command, $ignored, true)) {
                        continue;
                    }
                    $counts['command']++;
                    if (isset($commands[$command])) {
                        continue;
                    }
                    $other = array_filter(PLUGIN_COMMAND_PREFIXES, static fn (string $prefix): bool => str_starts_with($command.':', $prefix));
                    if (($owner = missingOwner($checkouts, 'commands', $command)) !== null) {
                        record($skipped, $ctx, 'command', $command, "owned by the {$owner} checkout; --{$owner} not given");
                    } elseif ($other !== []) {
                        record($skipped, $ctx, 'command', $command, 'first-party plugin command; no checkout given');
                    } else {
                        record($misses, $ctx, 'command', $command, 'no matching signature in '.implode(', ', array_diff(array_keys($checkouts), ['sdk'])));
                    }
                }
            }
        }
    }
}

$summary = sprintf(
    'doc-lint: %d paths, %d classes, %d commands checked; %d misses, %d skipped.',
    $counts['path'], $counts['class'], $counts['command'], count($misses), count($skipped),
);

if ($json) {
    echo json_encode(['checkouts' => $checkouts, 'checked' => $counts, 'misses' => $misses, 'skipped' => $skipped], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL;
} else {
    foreach ($misses as $miss) {
        fwrite(STDERR, "{$miss['file']}:{$miss['line']}: {$miss['kind']}: {$miss['citation']} ({$miss['reason']})".PHP_EOL);
    }
    echo $summary.PHP_EOL;
}

exit($misses === [] ? 0 : 1);
