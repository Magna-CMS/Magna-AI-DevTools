<?php

declare(strict_types=1);

/*
 * Checks local links in the repository's Markdown files.
 *
 * - Every relative Markdown link target ([text](path) or [text](path#anchor))
 *   must exist on disk, resolved against the linking file's directory.
 * - docs/README.md is the agents' index: every backticked `*.md` path in it
 *   must exist under docs/, and every docs/**\/*.md file must be listed.
 *
 * External (http, https, mailto) links are not fetched. Exit 1 on any failure.
 *
 * Usage: php bin/check-links.php [repo-root]
 */

$root = realpath($argv[1] ?? dirname(__DIR__));
if ($root === false) {
    fwrite(STDERR, "Repository root not found.\n");
    exit(2);
}

$errors = [];

/** @return list<string> */
function markdownFiles(string $root): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $file): bool => ! in_array($file->getFilename(), ['vendor', 'node_modules', '.git'], true),
        ),
    );

    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && strtolower($file->getExtension()) === 'md') {
            $files[] = $file->getPathname();
        }
    }

    sort($files);

    return $files;
}

function relative(string $root, string $path): string
{
    return str_replace('\\', '/', substr($path, strlen($root) + 1));
}

foreach (markdownFiles($root) as $file) {
    $text = (string) file_get_contents($file);
    // Ignore fenced code blocks and inline code spans: their brackets are
    // code (regexes, arrays), not links.
    $text = (string) preg_replace('/^```.*?^```/ms', '', $text);
    $text = (string) preg_replace('/`[^`\n]*`/', '', $text);

    preg_match_all('/\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $text, $matches);

    foreach ($matches[1] as $target) {
        if (preg_match('#^(https?:|mailto:|\#)#i', $target) === 1) {
            continue;
        }

        $path = rawurldecode(explode('#', $target, 2)[0]);
        $resolved = dirname($file).DIRECTORY_SEPARATOR.$path;

        if (! file_exists($resolved)) {
            $errors[] = relative($root, $file).": broken link to {$target}";
        }
    }
}

$docs = $root.DIRECTORY_SEPARATOR.'docs';
$index = $docs.DIRECTORY_SEPARATOR.'README.md';

if (! is_file($index)) {
    $errors[] = 'docs/README.md: index is missing';
} else {
    preg_match_all('/`((?:[a-z0-9-]+\/)*[A-Za-z0-9-]+\.md)`/', (string) file_get_contents($index), $matches);
    $listed = array_unique($matches[1]);

    foreach ($listed as $path) {
        if (! is_file($docs.DIRECTORY_SEPARATOR.$path)) {
            $errors[] = "docs/README.md: lists {$path}, which does not exist";
        }
    }

    foreach (markdownFiles($docs) as $file) {
        $path = relative($docs, $file);
        if ($path !== 'README.md' && ! in_array($path, $listed, true)) {
            $errors[] = "docs/README.md: {$path} is not listed in the index";
        }
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors).PHP_EOL);
    exit(1);
}

echo "Links OK.\n";
