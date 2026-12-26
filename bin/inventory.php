<?php

declare(strict_types=1);

/**
 * Magna AI DevTools — mechanical feature inventory.
 *
 *   php bin/inventory.php <path-to-magna-core-checkout> [--sdk=<sdk-path>] [--all-plugins] [--pretty] [--out=<file>]
 *
 * Boots the given core checkout READ-ONLY (no migrations, no writes, no queue
 * work) and prints a JSON inventory of everything a plugin/theme/core
 * developer or app integrator can touch: CLI commands, HTTP routes,
 * permissions, settings classes, events, SDK contracts, config keys, admin
 * pages/resources, queued jobs, scheduled tasks and the public surface of the
 * first-party plugins.
 *
 * Public-safety: only core, the SDK and the six public first-party plugins are
 * reported (see PUBLIC_PLUGINS); proprietary plugins are left out. Config and
 * environment values are never printed — only key names and types; e-mail
 * addresses, local paths and hostnames in source text are redacted. Pass
 * --all-plugins to include every plugin in the checkout (local use only; never
 * commit that output).
 *
 * This is the seed of the Phase 2 doc-lint task: docs/COVERAGE.md and every
 * generated table in docs/reference/ derive from this output.
 */

const PUBLIC_PLUGINS = ['pages', 'forms', 'blog', 'docs', 'seo', 'message-lite'];

/** Inventory keys whose values are free text taken from source, where hostnames are redacted. */
const FREE_TEXT_KEYS = ['description', 'doc', 'summary', 'default', 'command', 'methods', 'payload'];

$args = array_slice($argv, 1);
$core = null;
$sdk = null;
$allPlugins = false;
$pretty = false;
$outFile = null;

foreach ($args as $arg) {
    if (str_starts_with($arg, '--sdk=')) {
        $sdk = substr($arg, 6);
    } elseif ($arg === '--all-plugins') {
        $allPlugins = true;
    } elseif (str_starts_with($arg, '--out=')) {
        $outFile = substr($arg, 6);
    } elseif ($arg === '--pretty') {
        $pretty = true;
    } elseif ($core === null && ! str_starts_with($arg, '--')) {
        $core = $arg;
    }
}

if ($core === null || ! is_file(rtrim($core, '/\\').'/artisan')) {
    fwrite(STDERR, "usage: php bin/inventory.php <magna-core-checkout> [--sdk=<path>] [--all-plugins] [--pretty] [--out=<file>]\n");
    exit(2);
}

$core = str_replace('\\', '/', realpath($core));
$sdk ??= (is_dir($core.'/vendor/magna-cms/plugin-sdk/src') ? $core.'/vendor/magna-cms/plugin-sdk' : dirname($core).'/magna-plugin-sdk');
$sdk = str_replace('\\', '/', (string) realpath($sdk));

require $core.'/vendor/autoload.php';
$app = require $core.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

/** Path helpers ----------------------------------------------------------- */

function norm(string $p): string
{
    return str_replace('\\', '/', $p);
}

/** Returns "core", "sdk", "plugin:<slug>" or "vendor". */
function originOf(?string $file, string $core, string $sdk): string
{
    if ($file === null || $file === '') {
        return 'unknown';
    }

    $file = norm((string) (realpath($file) ?: $file));

    if (preg_match('#/plugins-dev/magna/([^/]+)/#', $file, $m) === 1) {
        return 'plugin:'.$m[1];
    }

    if (preg_match('#/vendor/magna-cms/([^/]+)/#', $file, $m) === 1 && $m[1] !== 'plugin-sdk') {
        return 'plugin:'.$m[1];
    }

    if ($sdk !== '' && str_starts_with($file, $sdk.'/')) {
        return 'sdk';
    }

    if (str_starts_with($file, $core.'/src/') || str_starts_with($file, $core.'/app/') || str_starts_with($file, $core.'/routes/')) {
        return 'core';
    }

    return 'vendor';
}

$keep = static function (string $origin) use ($allPlugins): bool {
    if ($origin === 'core' || $origin === 'sdk') {
        return true;
    }

    if (str_starts_with($origin, 'plugin:')) {
        return $allPlugins || in_array(substr($origin, 7), PUBLIC_PLUGINS, true);
    }

    return false;
};

/** Path relative to the core checkout; only the file name for anything outside it (symlinked SDK or plugin). */
$rel = static function (?string $f) use ($core): ?string {
    if ($f === null) {
        return null;
    }

    $f = norm((string) (realpath($f) ?: $f));

    return str_starts_with($f, $core.'/') ? substr($f, strlen($core) + 1) : basename($f);
};

/** Class discovery -------------------------------------------------------- */

/** @return list<string> */
function phpFiles(string $dir): array
{
    if (! is_dir($dir)) {
        return [];
    }

    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

    foreach ($it as $f) {
        $p = norm($f->getPathname());

        if ($f->isFile() && str_ends_with($p, '.php') && ! str_contains($p, '/vendor/') && ! str_contains($p, '/node_modules/') && ! str_contains($p, '/tests/') && ! str_contains($p, '/database/')) {
            $out[] = $p;
        }
    }

    sort($out);

    return $out;
}

function classOfFile(string $file): ?string
{
    $src = (string) file_get_contents($file);

    if (preg_match('/^namespace\s+([^;]+);/m', $src, $ns) !== 1 || preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|enum|trait)\s+(\w+)/m', $src, $c) !== 1) {
        return null;
    }

    return trim($ns[1]).'\\'.$c[1];
}

/** Scan roots: core src + app + public plugins (+ sdk). */
$scanRoots = [$core.'/src', $core.'/app'];
$pluginDirs = [];

foreach (glob($core.'/plugins-dev/magna/*', GLOB_ONLYDIR) ?: [] as $d) {
    $slug = basename($d);

    if ($allPlugins || in_array($slug, PUBLIC_PLUGINS, true)) {
        $pluginDirs[$slug] = norm($d);
        $scanRoots[] = norm($d).'/src';
    }
}

$classFiles = [];

foreach ($scanRoots as $root) {
    foreach (phpFiles($root) as $file) {
        $cls = classOfFile($file);

        if ($cls !== null) {
            $classFiles[$cls] = $file;
        }
    }
}

$load = static function (string $cls, string $file): bool {
    try {
        if (class_exists($cls) || interface_exists($cls) || enum_exists($cls)) {
            return true;
        }

        require_once $file;

        return class_exists($cls) || interface_exists($cls) || enum_exists($cls);
    } catch (Throwable) {
        return false;
    }
};

/** Reflection helpers ----------------------------------------------------- */

function typeStr(?ReflectionType $t): string
{
    return $t === null ? 'mixed' : (string) $t;
}

function sigOf(ReflectionMethod $m): string
{
    $params = [];

    foreach ($m->getParameters() as $p) {
        $s = ($p->hasType() ? typeStr($p->getType()).' ' : '').($p->isVariadic() ? '...' : '').'$'.$p->getName();

        if ($p->isDefaultValueAvailable()) {
            try {
                $s .= ' = '.preg_replace('/\s+/', ' ', var_export($p->getDefaultValue(), true));
            } catch (Throwable) {
                $s .= ' = …';
            }
        }

        $params[] = $s;
    }

    return ($m->isStatic() ? 'static ' : '').$m->getName().'('.implode(', ', $params).')'.($m->hasReturnType() ? ': '.typeStr($m->getReturnType()) : '');
}

function redactHosts(string $text): string
{
    return preg_replace('/\b(?!(?:[\w-]+\.)*(?:example|github|laravel|php|filamentphp|composer|packagist|mozilla|w3|schema|json-schema|google|cloudflare|bing|indexnow|sitemaps|yoast|wordpress)\.[a-z]+\b)[\w-]+(?:\.[\w-]+)*\.(?:dev|com|io|net|app|org|co|in)\b/i', '[redacted]', $text) ?? '';
}

/** Last pass over the whole inventory: e-mail addresses and local paths everywhere, hostnames in free text. */
function scrub(mixed $value, bool $freeText = false): mixed
{
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            $value[$key] = scrub($item, $freeText || in_array($key, FREE_TEXT_KEYS, true));
        }

        return $value;
    }

    if (! is_string($value)) {
        return $value;
    }

    $value = preg_replace(
        ['/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/', '#(?<![\w:/])(?:[A-Za-z]:[\\\\/]|/(?:home|Users|var|srv|opt|tmp|mnt)/)[^\s\'"]*#'],
        ['[redacted]', '[path]'],
        $value,
    ) ?? '';

    return $freeText ? redactHosts($value) : $value;
}

function docFirstLine(?string $doc): string
{
    if ($doc === null || $doc === false) {
        return '';
    }

    foreach (preg_split('/\R/', $doc) ?: [] as $line) {
        $line = trim($line, " \t/*");

        if ($line !== '' && ! str_starts_with($line, '@')) {
            // Public-safety: never let private hostnames through doc comments.
            return redactHosts($line);
        }
    }

    return '';
}

$inv = [
    'meta' => [
        'generated_with' => 'bin/inventory.php',
        'core_version' => null,
        'sdk_version' => null,
        'php' => PHP_VERSION,
        'laravel' => $app->version(),
        'public_plugins' => PUBLIC_PLUGINS,
        'all_plugins' => $allPlugins,
    ],
];

// Versions (declared files, never env) --------------------------------------
$gitTag = static function (string $dir): ?string {
    $out = @shell_exec('git -C '.escapeshellarg($dir).' describe --tags --abbrev=0 2>&1');

    return is_string($out) && preg_match('/^v?\d+\.\d+\.\d+/', trim($out)) === 1 ? trim($out) : null;
};
$inv['meta']['core_version'] = $gitTag($core);
$inv['meta']['sdk_version'] = $sdk !== '' ? $gitTag($sdk) : null;
// 1. CLI --------------------------------------------------------------------
$commands = [];

foreach (Artisan::all() as $name => $cmd) {
    $file = (new ReflectionClass($cmd))->getFileName() ?: null;
    $origin = originOf($file, $core, $sdk);

    if (! $keep($origin) || ! str_contains($name, ':') ) {
        continue;
    }

    $def = $cmd->getDefinition();
    $commands[] = [
        'name' => $name,
        'description' => $cmd->getDescription(),
        'origin' => $origin,
        'class' => $cmd::class,
        'arguments' => array_values(array_map(static fn ($a) => [
            'name' => $a->getName(), 'required' => $a->isRequired(), 'array' => $a->isArray(), 'description' => $a->getDescription(),
        ], $def->getArguments())),
        'options' => array_values(array_map(static fn ($o) => [
            'name' => '--'.$o->getName(), 'shortcut' => $o->getShortcut(), 'takes_value' => $o->acceptValue(), 'description' => $o->getDescription(),
        ], array_filter($def->getOptions(), static fn ($o) => ! in_array($o->getName(), ['help', 'quiet', 'verbose', 'version', 'ansi', 'no-ansi', 'no-interaction', 'env'], true)))),
    ];
}

usort($commands, static fn ($a, $b) => strcmp($a['name'], $b['name']));
$inv['commands'] = $commands;
$commandNames = array_flip(array_column($commands, 'name'));

// 2. HTTP routes ---------------------------------------------------------------
$routes = [];
$aliases = app('router')->getMiddleware();

/** Private plugins can attach middleware to public routes; drop those names too. */
$publicMiddleware = static function (string $middleware) use ($aliases, $keep, $core, $sdk, $allPlugins): bool {
    $name = explode(':', $middleware, 2)[0];
    $cls = $aliases[$name] ?? $name;

    if ($allPlugins || ! str_starts_with($cls, 'Magna') || ! class_exists($cls)) {
        return true;
    }

    return $keep(originOf((new ReflectionClass($cls))->getFileName() ?: null, $core, $sdk));
};

foreach (Route::getRoutes() as $route) {
    $action = $route->getAction();
    $file = null;

    if (isset($action['uses']) && $action['uses'] instanceof Closure) {
        $file = (new ReflectionFunction($action['uses']))->getFileName();
        $handler = 'Closure';
    } else {
        $handler = (string) ($action['controller'] ?? 'unknown');
        $cls = explode('@', $handler)[0];
        $file = class_exists($cls) ? (new ReflectionClass($cls))->getFileName() : null;
    }

    $origin = originOf($file ?: null, $core, $sdk);

    if (! $keep($origin)) {
        continue;
    }

    $uri = $route->uri();

    if (preg_match('#^(_ignition|sanctum|livewire|filament|storage/|up$)#', $uri) === 1) {
        continue;
    }

    $routes[] = [
        'methods' => array_values(array_diff($route->methods(), ['HEAD'])),
        'uri' => '/'.ltrim($uri, '/'),
        'name' => $route->getName(),
        'handler' => $handler,
        'origin' => $origin,
        'middleware' => array_values(array_filter(array_map(static fn ($m) => is_string($m) ? $m : 'closure', $route->gatherMiddleware()), $publicMiddleware)),
    ];
}

usort($routes, static fn ($a, $b) => [$a['uri'], $a['methods']] <=> [$b['uri'], $b['methods']]);
$inv['routes'] = $routes;

// 3. Permissions ----------------------------------------------------------------
$registry = app(Magna\Auth\PermissionRegistry::class)->all();

// A key is public only if its literal text appears in core source or in a public
// plugin (source or manifest). Keys only registered by private plugins, or built
// at runtime, never reach the output. Runtime-built per-content-type keys
// (content.<handle>.<verb>) are summarised as one pattern row.
$publicText = [];
$literalOrigin = [];

foreach (array_merge([$core.'/src', $core.'/app'], array_map(static fn ($d) => $d, array_values($pluginDirs))) as $root) {
    foreach (phpFiles($root) as $file) {
        $publicText[norm($file)] = (string) file_get_contents($file);
    }
}

foreach ($pluginDirs as $dir) {
    if (is_file($dir.'/magna.json')) {
        $publicText[$dir.'/magna.json'] = (string) file_get_contents($dir.'/magna.json');
    }
}

foreach ($publicText as $path => $text) {
    if (preg_match_all('/[\'"]([a-z0-9_-]+(?:\.[a-z0-9_-]+)+)[\'"]/', $text, $mm)) {
        foreach ($mm[1] as $lit) {
            $literalOrigin[$lit] ??= $path;
        }
    }
}

$perms = [];
$dynamic = false;

foreach ($registry as $key => $desc) {
    $foundIn = $literalOrigin[$key] ?? null;

    if ($foundIn === null) {
        if (str_starts_with($key, 'content.') && ! $allPlugins) {
            $dynamic = true;

            continue;
        }

        if (! $allPlugins) {
            continue;
        }
    }

    $perms[] = ['key' => $key, 'description' => $desc, 'origin' => $foundIn === null ? 'runtime' : originOf($foundIn, $core, $sdk)];
}

if ($dynamic) {
    $perms[] = ['key' => 'content.{handle}.{view|create|update|delete|publish}', 'description' => 'Registered per content type at boot from the schema registry', 'origin' => 'core'];
}
$inv['permissions'] = $perms;

// 4–7. Class-driven inventories --------------------------------------------------
$settings = [];
$events = [];
$jobs = [];
$filament = [];
$listeners = [];

foreach ($classFiles as $cls => $file) {
    $origin = originOf($file, $core, $sdk);

    if (! $keep($origin) || ! $load($cls, $file)) {
        continue;
    }

    $rc = new ReflectionClass($cls);

    if ($rc->isAbstract() && ! $rc->isInterface()) {
        continue;
    }

    // Settings classes.
    if ($rc->isSubclassOf(Magna\Settings\Settings::class)) {
        $fields = [];

        foreach ($rc->getProperties(ReflectionProperty::IS_PUBLIC) as $p) {
            if ($p->isStatic()) {
                continue;
            }

            $default = null;

            if ($p->hasDefaultValue()) {
                $default = $p->getDefaultValue();
            }

            $secret = $p->getAttributes(Magna\Settings\Attributes\Secret::class) !== [];

            $fields[] = [
                'name' => $p->getName(),
                'type' => typeStr($p->getType()),
                'default' => $secret ? '[secret]' : (is_scalar($default) || $default === null ? $default : (is_array($default) ? '[array('.count($default).')]' : '[object]')),
                'secret' => $secret,
                'doc' => docFirstLine($p->getDocComment() ?: null),
            ];
        }

        $group = null;

        try {
            $group = $cls::group();
        } catch (Throwable) {
        }

        $settings[] = ['class' => $cls, 'group' => $group, 'origin' => $origin, 'file' => $rel($file), 'fields' => $fields];

        continue;
    }

    // Events: classes in an Events namespace.
    if (preg_match('/\\\\Events\\\\[A-Za-z]+$/', $cls) === 1) {
        $payload = [];

        if ($ctor = $rc->getConstructor()) {
            foreach ($ctor->getParameters() as $p) {
                $payload[] = typeStr($p->getType()).' $'.$p->getName();
            }
        }

        $events[] = ['class' => $cls, 'origin' => $origin, 'payload' => $payload, 'broadcasts' => $rc->implementsInterface(Illuminate\Contracts\Broadcasting\ShouldBroadcast::class), 'file' => $rel($file)];

        continue;
    }

    // Queued jobs / queued listeners / notifications.
    if ($rc->implementsInterface(Illuminate\Contracts\Queue\ShouldQueue::class)) {
        $dflt = $rc->getDefaultProperties();
        $kind = match (true) {
            str_contains($cls, '\\Listeners\\') => 'listener',
            $rc->isSubclassOf(Illuminate\Notifications\Notification::class) => 'notification',
            default => 'job',
        };
        $jobs[] = [
            'class' => $cls,
            'kind' => $kind,
            'origin' => $origin,
            'queue' => $dflt['queue'] ?? null,
            'tries' => $dflt['tries'] ?? null,
            'timeout' => $dflt['timeout'] ?? null,
            'backoff' => $dflt['backoff'] ?? null,
            'file' => $rel($file),
        ];

        continue;
    }

    // Filament pages / resources / widgets.
    foreach (['resource' => Filament\Resources\Resource::class, 'page' => Filament\Pages\Page::class, 'widget' => Filament\Widgets\Widget::class] as $kind => $base) {
        if ($rc->isSubclassOf($base) && ! str_contains($cls, '\\Pages\\') || ($kind === 'page' && $rc->isSubclassOf($base))) {
            $inv_kind = $rc->isSubclassOf(Filament\Resources\Pages\Page::class) ? 'resource-page' : $kind;

            if ($inv_kind === 'resource-page') {
                continue 2;
            }

            $entry = ['class' => $cls, 'kind' => $inv_kind, 'origin' => $origin, 'file' => $rel($file)];

            try {
                $entry['slug'] = $rc->hasMethod('getSlug') ? $cls::getSlug() : null;
            } catch (Throwable) {
                $entry['slug'] = null;
            }

            $dp = $rc->getDefaultProperties();
            $entry['navigation_group'] = is_string($dp['navigationGroup'] ?? null) ? $dp['navigationGroup'] : null;
            $entry['navigation_label'] = is_string($dp['navigationLabel'] ?? null) ? $dp['navigationLabel'] : null;
            $entry['model'] = is_string($dp['model'] ?? null) ? $dp['model'] : null;

            $filament[] = $entry;

            continue 2;
        }
    }
}

$sorter = static fn ($a, $b) => strcmp($a['class'], $b['class']);
usort($settings, $sorter);
usort($events, $sorter);
usort($jobs, $sorter);
usort($filament, $sorter);
$inv['settings'] = $settings;
$inv['events'] = $events;
$inv['jobs'] = $jobs;
$inv['admin'] = $filament;

// Event listeners wired through Event::listen / subscribers are runtime state: report the registered map.
$dispatcher = app('events');
$wired = [];

foreach (['Magna\\', 'Illuminate\\Auth\\Events\\Login', 'Illuminate\\Auth\\Events\\Failed'] as $prefix) {
    foreach ((new ReflectionProperty($dispatcher, 'listeners'))->getValue($dispatcher) as $event => $ls) {
        // Event class names from private plugins must not appear.
        if (! $allPlugins && str_starts_with((string) $event, 'Magna\\')
            && ! (class_exists((string) $event) && $keep(originOf((new ReflectionClass((string) $event))->getFileName() ?: null, $core, $sdk)))) {
            continue;
        }

        if (str_starts_with((string) $event, $prefix) && ! isset($wired[$event])) {
            $wired[$event] = count($ls);
        }
    }
}

ksort($wired);
$inv['event_listener_counts'] = $wired;

// 8. Scheduled tasks ----------------------------------------------------------------
$sched = [];

foreach (app(Illuminate\Console\Scheduling\Schedule::class)->events() as $e) {
    $cmd = trim((string) $e->command) !== '' ? (string) $e->command : (string) $e->description;
    $cmd = preg_replace('/^.*?artisan["\']?\s+/', '', $cmd) ?? $cmd;
    $base = explode(' ', trim($cmd))[0];

    if (! $allPlugins && ! isset($commandNames[$base])) {
        continue;
    }

    $sched[] = ['command' => trim($cmd), 'cron' => $e->expression, 'without_overlapping' => (bool) $e->withoutOverlapping, 'on_one_server' => (bool) $e->onOneServer];
}

usort($sched, static fn ($a, $b) => strcmp($a['command'], $b['command']));
$inv['schedule'] = $sched;

// 8b. Core webhook event catalogue (parsed from the subscriber; plugins add more via RegistersWebhookEvents)
$webhooks = [];
$subscriber = $core.'/src/Magna/Webhooks/WebhookEventSubscriber.php';

if (is_file($subscriber)) {
    $src = (string) file_get_contents($subscriber);

    if (preg_match_all("/dispatch\\('([a-z_.]+)', \\[(.*?)\\]\\);/s", $src, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            preg_match_all("/'([a-z_]+)' =>/", $m[2], $keys);
            $webhooks[] = ['event' => $m[1], 'payload_keys' => $keys[1]];
        }
    }
}

$inv['webhook_events'] = $webhooks;

// 9. SDK surface -------------------------------------------------------------------------
$sdkOut = [];

foreach (['Contracts', 'Nav', 'Captcha', 'Plugins'] as $dirName) {
    foreach (phpFiles($sdk.'/src/'.$dirName) as $file) {
        $cls = classOfFile($file);

        if ($cls === null || ! $load($cls, $file)) {
            continue;
        }

        $rc = new ReflectionClass($cls);
        $kind = $rc->isInterface() ? 'interface' : ($rc->isEnum() ? 'enum' : ($rc->isAbstract() ? 'abstract class' : 'class'));
        $methods = [];

        foreach ($rc->getMethods(ReflectionMethod::IS_PUBLIC) as $mth) {
            if ($mth->getDeclaringClass()->getName() === $cls) {
                $methods[] = sigOf($mth);
            }
        }

        $entry = [
            'class' => $cls,
            'kind' => $kind,
            'dir' => $dirName,
            'summary' => docFirstLine($rc->getDocComment() ?: null),
            'extends' => $rc->getParentClass() ? $rc->getParentClass()->getName() : null,
            'implements' => array_values($rc->getInterfaceNames()),
            'methods' => $methods,
        ];

        if ($rc->isEnum()) {
            $entry['cases'] = array_map(static fn ($c) => $c->getName().($c instanceof ReflectionEnumBackedCase ? ' = '.var_export($c->getBackingValue(), true) : ''), (new ReflectionEnum($cls))->getCases());
        }

        $sdkOut[] = $entry;
    }
}

usort($sdkOut, $sorter);
$inv['sdk'] = $sdkOut;

// 10. Config keys (names + types only; NEVER values) ------------------------------------------
$cfg = [];
$flatten = static function (array $a, string $prefix) use (&$flatten, &$cfg): void {
    foreach ($a as $k => $v) {
        $key = $prefix === '' ? (string) $k : $prefix.'.'.$k;

        if (is_array($v) && $v !== [] && ! array_is_list($v)) {
            $flatten($v, $key);
        } else {
            $cfg[$key] = is_array($v) ? 'array' : get_debug_type($v);
        }
    }
};

foreach (glob($core.'/src/Magna/Config/defaults/*.php') ?: [] as $f) {
    $data = require $f;
    $ns = basename($f, '.php');
    $src = (string) file_get_contents($f);
    preg_match_all("/env\(\s*'([A-Z0-9_]+)'/", $src, $envm);
    $cfg = [];
    $flatten((array) $data, $ns === 'magna' ? 'magna' : $ns);
    $inv['config_defaults'][$ns] = ['keys' => $cfg, 'env_vars' => array_values(array_unique($envm[1]))];
}

$cfg = [];
// Only sections core itself ships: plugins can merge their own keys under `magna`.
$runtime = (array) config('magna');

if (! $allPlugins) {
    $runtime = array_intersect_key($runtime, (array) require $core.'/src/Magna/Config/defaults/magna.php');
}

$flatten($runtime, 'magna');
$inv['config_runtime_keys'] = $cfg;

// 11. First-party plugin public surface -----------------------------------------------------------
$plugins = [];

foreach ($pluginDirs as $slug => $dir) {
    $mf = json_decode((string) @file_get_contents($dir.'/magna.json'), true) ?: [];
    $entryCls = $mf['entry'] ?? null;
    $contracts = [];

    if (is_string($entryCls) && ($file = $classFiles[$entryCls] ?? null) && $load($entryCls, $file)) {
        $contracts = array_values(array_filter(
            (new ReflectionClass($entryCls))->getInterfaceNames(),
            static fn ($i) => str_starts_with($i, 'Magna\\Contracts\\') || str_starts_with($i, 'Magna\\Plugins\\'),
        ));
    }

    $origin = 'plugin:'.$slug;
    $plugins[$slug] = [
        'name' => $mf['name'] ?? null,
        'version' => $mf['version'] ?? null,
        'compat' => $mf['compat'] ?? null,
        'requires' => $mf['requires'] ?? null,
        'provides' => $mf['provides'] ?? null,
        'entry' => $entryCls,
        'contracts_implemented' => $contracts,
        'permissions' => array_values(array_map(static fn ($k) => is_array($k) ? ($k['key'] ?? '?') : $k, (array) ($mf['permissions'] ?? []))),
        'commands' => array_values(array_column(array_filter($commands, static fn ($c) => $c['origin'] === $origin), 'name')),
        'route_count' => count(array_filter($routes, static fn ($r) => $r['origin'] === $origin)),
        'settings' => array_values(array_column(array_filter($settings, static fn ($s) => $s['origin'] === $origin), 'class')),
        'events' => array_values(array_column(array_filter($events, static fn ($s) => $s['origin'] === $origin), 'class')),
        'jobs' => array_values(array_column(array_filter($jobs, static fn ($s) => $s['origin'] === $origin), 'class')),
        'admin' => array_values(array_map(static fn ($a) => $a['kind'].': '.$a['class'], array_filter($filament, static fn ($a) => $a['origin'] === $origin))),
    ];
}

$inv['plugins'] = $plugins;

// Core filament panel pages are listed in $inv['admin'] (kind: page|resource|widget).

$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | ($pretty ? JSON_PRETTY_PRINT : 0);
$json = json_encode(scrub($inv), $flags | JSON_PARTIAL_OUTPUT_ON_ERROR)."\n";
if ($outFile !== null) {
    file_put_contents($outFile, $json);
} else {
    echo $json;
}
