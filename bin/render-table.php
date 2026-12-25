<?php

declare(strict_types=1);

/**
 * Render one section of bin/inventory.php's JSON as a Markdown table.
 *
 *   php bin/render-table.php <inventory.json> <section> [--origin=core|plugin:blog|...] [--filter=<substring>]
 *
 * Sections: commands, routes, permissions, settings, events, jobs, schedule,
 * admin, sdk, webhooks, config, plugins.
 *
 * Output is meant to be pasted into docs; re-run it when the inventory changes.
 * E-mail addresses and hostnames in cells are redacted. An inventory generated
 * with --all-plugins covers proprietary plugins: never paste from it.
 */

$argv0 = array_slice($argv, 1);
$file = $argv0[0] ?? null;
$section = $argv0[1] ?? null;
$origin = null;
$filter = null;

foreach (array_slice($argv0, 2) as $a) {
    if (str_starts_with($a, '--origin=')) {
        $origin = substr($a, 9);
    } elseif (str_starts_with($a, '--filter=')) {
        $filter = substr($a, 9);
    }
}

if ($file === null || $section === null || ! is_file($file)) {
    fwrite(STDERR, "usage: php bin/render-table.php <inventory.json> <section> [--origin=X] [--filter=text]\n");
    exit(2);
}

$j = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($file)), true);

if (! is_array($j)) {
    fwrite(STDERR, "invalid inventory json\n");
    exit(2);
}

function cell(mixed $v): string
{
    if (is_array($v)) {
        $v = implode(', ', array_map(static fn ($x) => is_scalar($x) ? (string) $x : json_encode($x), $v));
    }

    $v = preg_replace('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/', '[redacted]', (string) $v) ?? '';
    $v = preg_replace('/\b(?!(?:[\w-]+\.)*(?:example|github|laravel|php|filamentphp|composer|packagist|mozilla|w3|schema|json-schema|google|cloudflare|bing|indexnow|sitemaps|yoast|wordpress)\.[a-z]+\b)[\w-]+(?:\.[\w-]+)*\.(?:dev|com|io|net|app|org|co|in)\b/i', '[redacted]', (string) $v) ?? '';

    return str_replace(['|', "\n"], ['\\|', ' '], trim($v));
}

function table(array $head, array $rows): void
{
    echo '| '.implode(' | ', $head)." |\n|".str_repeat('---|', count($head))."\n";

    foreach ($rows as $r) {
        echo '| '.implode(' | ', array_map('cell', $r))." |\n";
    }
}

$short = static fn (string $c): string => (($p = strrpos($c, '\\')) === false ? $c : substr($c, $p + 1));
$keep = static fn (array $r): bool => ($origin === null || ($r['origin'] ?? null) === $origin)
    && ($filter === null || str_contains(json_encode($r, JSON_UNESCAPED_SLASHES), $filter));

switch ($section) {
    case 'commands':
        $rows = [];

        foreach (array_filter($j['commands'], $keep) as $c) {
            $args = array_map(static fn ($a) => ($a['required'] ? '' : '[').$a['name'].($a['array'] ? '*' : '').($a['required'] ? '' : ']'), $c['arguments']);
            $opts = array_map(static fn ($o) => $o['name'].($o['takes_value'] ? '=' : ''), $c['options']);
            $rows[] = ['`'.$c['name'].'`', implode(' ', $args), implode(' ', $opts), $c['description'], $c['origin']];
        }

        table(['Command', 'Arguments', 'Options', 'Description', 'Origin'], $rows);
        break;

    case 'routes':
        $rows = [];

        foreach (array_filter($j['routes'], $keep) as $r) {
            $mw = array_values(array_filter($r['middleware'], static fn ($m) => ! in_array($m, ['web', 'api'], true) && ! str_starts_with($m, 'Illuminate\\Routing\\Middleware\\SubstituteBindings')));
            $rows[] = [implode('/', $r['methods']), '`'.$r['uri'].'`', $r['name'] ?? '', $short(explode('@', (string) $r['handler'])[0]).(str_contains((string) $r['handler'], '@') ? '@'.explode('@', (string) $r['handler'])[1] : ''), implode(', ', array_map($short, $mw))];
        }

        table(['Method', 'URI', 'Name', 'Handler', 'Middleware'], $rows);
        break;

    case 'permissions':
        table(['Key', 'Description', 'Origin'], array_map(static fn ($p) => ['`'.$p['key'].'`', $p['description'], $p['origin']], array_filter($j['permissions'], $keep)));
        break;

    case 'settings':
        foreach (array_filter($j['settings'], $keep) as $s) {
            echo "\n#### `{$s['class']}` — group `{$s['group']}` ({$s['origin']})\n\n";
            table(['Field', 'Type', 'Default', 'Secret', 'Note'], array_map(static fn ($f) => ['`'.$f['name'].'`', $f['type'], var_export($f['default'], true), $f['secret'] ? 'yes' : '', $f['doc']], $s['fields']));
        }
        break;

    case 'events':
        table(['Event', 'Constructor payload', 'Origin'], array_map(static fn ($e) => ['`'.$e['class'].'`', array_map(static fn ($p) => '`'.$p.'`', $e['payload']), $e['origin']], array_filter($j['events'], $keep)));
        break;

    case 'jobs':
        table(['Class', 'Kind', 'Queue', 'Tries', 'Timeout', 'Origin'], array_map(static fn ($e) => ['`'.$e['class'].'`', $e['kind'], $e['queue'] ?? 'default', $e['tries'] ?? '', $e['timeout'] ?? '', $e['origin']], array_filter($j['jobs'], $keep)));
        break;

    case 'schedule':
        table(['Cron', 'Command', 'No overlap'], array_map(static fn ($e) => ['`'.$e['cron'].'`', '`'.$e['command'].'`', $e['without_overlapping'] ? 'yes' : ''], $j['schedule']));
        break;

    case 'admin':
        table(['Kind', 'Class', 'Slug', 'Group', 'Origin'], array_map(static fn ($e) => [$e['kind'], '`'.$e['class'].'`', $e['slug'] ?? '', $e['navigation_group'] ?? '', $e['origin']], array_filter($j['admin'], $keep)));
        break;

    case 'sdk':
        foreach (array_filter($j['sdk'], static fn ($r) => $filter === null || str_contains($r['class'], $filter)) as $c) {
            echo "\n#### `{$c['class']}` ({$c['kind']})\n\n".($c['summary'] !== '' ? $c['summary']."\n\n" : '');

            foreach ($c['methods'] as $m) {
                echo "- `$m`\n";
            }

            foreach ($c['cases'] ?? [] as $case) {
                echo "- case `$case`\n";
            }
        }
        break;

    case 'webhooks':
        table(['Event', 'Payload keys'], array_map(static fn ($w) => ['`'.$w['event'].'`', array_map(static fn ($k) => '`'.$k.'`', $w['payload_keys'])], $j['webhook_events']));
        break;

    case 'config':
        foreach ($j['config_defaults'] as $ns => $d) {
            echo "\n#### `src/Magna/Config/defaults/{$ns}.php`\n\n";
            table(['Key', 'Type'], array_map(static fn ($k, $t) => ['`'.$k.'`', $t], array_keys($d['keys']), $d['keys']));
            echo "\nEnvironment variables read: ".implode(', ', array_map(static fn ($e) => '`'.$e.'`', $d['env_vars']))."\n";
        }
        break;

    case 'plugins':
        foreach ($j['plugins'] as $slug => $p) {
            echo "\n#### `$slug` v{$p['version']}\n\n- Entry: `{$p['entry']}`\n- Contracts: ".cell(array_map(static fn ($c) => '`'.$c.'`', $p['contracts_implemented']))."\n- Commands: ".cell(array_map(static fn ($c) => '`'.$c.'`', $p['commands']))."\n- Routes: {$p['route_count']}\n- Settings: ".cell($p['settings'])."\n- Events: ".cell($p['events'])."\n- Permissions: ".cell($p['permissions'])."\n";
        }
        break;

    default:
        fwrite(STDERR, "unknown section\n");
        exit(2);
}
