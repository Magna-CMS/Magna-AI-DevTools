<?php

declare(strict_types=1);

/*
 * Checks every resources/boost/skills/<name>/SKILL.md:
 *
 * - starts with a YAML frontmatter block delimited by "---" lines;
 * - has a non-empty `name` equal to the skill's directory name;
 * - has a non-empty `description` (agents auto-select skills from it, so it
 *   must say when to use the skill: it must contain "Use when").
 *
 * Exit 1 on any failure.
 *
 * Usage: php bin/check-skills.php [repo-root]
 */

$root = realpath($argv[1] ?? dirname(__DIR__));
if ($root === false) {
    fwrite(STDERR, "Repository root not found.\n");
    exit(2);
}

$skillsDir = $root.'/resources/boost/skills';
$dirs = glob($skillsDir.'/*', GLOB_ONLYDIR) ?: [];
$errors = [];

if ($dirs === []) {
    $errors[] = 'resources/boost/skills: no skills found';
}

foreach ($dirs as $dir) {
    $skill = basename($dir);
    $file = $dir.'/SKILL.md';
    $label = "resources/boost/skills/{$skill}/SKILL.md";

    if (! is_file($file)) {
        $errors[] = "{$label}: missing";

        continue;
    }

    $text = str_replace("\r\n", "\n", (string) file_get_contents($file));

    if (preg_match('/\A---\n(.*?)\n---\n/s', $text, $match) !== 1) {
        $errors[] = "{$label}: no frontmatter block delimited by --- lines";

        continue;
    }

    $fields = [];
    foreach (explode("\n", $match[1]) as $line) {
        if (preg_match('/^([A-Za-z_-]+):\s*(.*)$/', $line, $pair) === 1) {
            $fields[$pair[1]] = trim($pair[2], " \t\"'");
        }
    }

    $name = $fields['name'] ?? '';
    $description = $fields['description'] ?? '';

    if ($name === '') {
        $errors[] = "{$label}: frontmatter has no name";
    } elseif ($name !== $skill) {
        $errors[] = "{$label}: name \"{$name}\" does not match directory \"{$skill}\"";
    }

    if ($description === '') {
        $errors[] = "{$label}: frontmatter has no description";
    } elseif (stripos($description, 'use when') === false) {
        $errors[] = "{$label}: description must say when to use the skill (\"Use when ...\")";
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors).PHP_EOL);
    exit(1);
}

echo count($dirs)." skills OK.\n";
