<?php

declare(strict_types=1);

/**
 * Find named placeholders reused inside a single prepared statement.
 *
 * WHY THIS EXISTS
 * ───────────────
 * With PDO::ATTR_EMULATE_PREPARES => false — the setting that makes SQL
 * injection structurally impossible — MySQL native prepares do NOT allow the
 * same named parameter to appear twice:
 *
 *     WHERE email = :identifier OR username = :identifier     ← HY093 at runtime
 *
 * It is valid-looking SQL that throws only when that code path runs. The bug
 * this tool was written for was on the LOGIN path, so nobody could sign in —
 * found by running the test suite, not by reading the code.
 *
 * Usage: php tools/check_placeholders.php
 * Exit code 1 if anything is found, so it can gate a commit.
 */

/**
 * Extract just the SQL string literal handed to prepare().
 *
 * A naive "everything up to the closing paren" also swallows a chained
 * ->execute([...]) array, where the same placeholder name legitimately appears
 * again as an array key. That produced seven false positives on this tool's
 * first run — a reminder that a checker reporting problems is not the same as a
 * checker being right.
 *
 * @return string[]
 */
function sqlLiteralsIn(string $source): array
{
    $literals = [];
    $length   = strlen($source);
    $offset   = 0;

    while (($position = strpos($source, 'prepare(', $offset)) !== false) {
        $i = $position + strlen('prepare(');

        while ($i < $length && ctype_space($source[$i])) {
            $i++;
        }

        // Not a string literal (a variable, a concatenation) — nothing to read.
        if ($i >= $length || ($source[$i] !== "'" && $source[$i] !== '"')) {
            $offset = $position + 8;
            continue;
        }

        $quote = $source[$i];
        $i++;
        $literal = '';

        while ($i < $length) {
            if ($source[$i] === '\\') {
                $literal .= $source[$i] . ($source[$i + 1] ?? '');
                $i += 2;
                continue;
            }

            if ($source[$i] === $quote) {
                break;
            }

            $literal .= $source[$i];
            $i++;
        }

        $literals[] = $literal;
        $offset     = $i + 1;
    }

    return $literals;
}

/** @return string[] */
function phpFilesIn(array $roots): array
{
    $files = [];

    foreach ($roots as $root) {
        if (!is_dir($root)) {
            continue;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }

    sort($files);

    return $files;
}

$files    = phpFilesIn(['app', 'database']);
$problems = 0;
$scanned  = 0;

foreach ($files as $file) {
    foreach (sqlLiteralsIn((string) file_get_contents($file)) as $literal) {
        if (!preg_match('/\b(SELECT|INSERT|UPDATE|DELETE|REPLACE)\b/i', $literal)) {
            continue;   // not SQL
        }

        $scanned++;

        // Strip SQL comments so a placeholder named in a comment does not count.
        $sql = (string) preg_replace('/--[^\n]*/', '', $literal);

        preg_match_all('/:(\w+)/', $sql, $found);

        foreach (array_count_values($found[1]) as $name => $count) {
            if ($count > 1) {
                echo "DUPLICATE  {$file}\n";
                echo "           :{$name} appears {$count} times in one prepared statement.\n";
                echo "           MySQL native prepares reject this (HY093). Use distinct names.\n\n";
                $problems++;
            }
        }
    }
}

printf(
    "%s (%d statements across %d files)\n",
    $problems === 0 ? 'No reused named placeholders found.' : "{$problems} problem(s) found.",
    $scanned,
    count($files)
);

exit($problems === 0 ? 0 : 1);
