<?php

declare(strict_types=1);

/**
 * Empty-catch detector, shared by the CLI gate (tools/no-empty-catch.php) and its regression test.
 *
 * Keeping the detection here — rather than inside the CLI script — lets a test execute the exact
 * same code the CI gate runs, without spawning a subprocess and without a second implementation
 * that could drift from the gate it is supposed to protect.
 *
 * This file must stay side-effect free: loading it must not read files, print, or exit.
 */

const SKIPPED_DIRECTORIES = ['/app/Database/'];

/**
 * @return list<string> absolute paths of every scanned PHP file
 */
function scannedFiles(string $root): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $path = $file->getPathname();
        foreach (SKIPPED_DIRECTORIES as $skipped) {
            if (str_contains(str_replace('\\', '/', $path), $skipped)) {
                continue 2;
            }
        }
        $files[] = $path;
    }
    sort($files);

    return $files;
}

/**
 * Every `catch (...) { }` whose body contains only whitespace and comments.
 *
 * @return list<int> line numbers
 */
function emptyCatchLines(string $source): array
{
    $tokens = token_get_all($source);
    $count  = count($tokens);
    $lines  = [];

    for ($index = 0; $index < $count; $index++) {
        $token = $tokens[$index];
        if (! is_array($token) || $token[0] !== T_CATCH) {
            continue;
        }

        // Advance to the opening brace of the catch body.
        $depth   = 0;
        $cursor  = $index;
        $started = false;
        for (; $cursor < $count; $cursor++) {
            $piece = $tokens[$cursor];
            $text  = is_array($piece) ? $piece[1] : $piece;
            if ($text === '{') {
                $depth++;
                $started = true;
                break;
            }
        }
        if (! $started) {
            continue;
        }

        // Walk the body, tracking nesting, and record whether any statement token appears.
        $hasStatement = false;
        for ($cursor++; $cursor < $count; $cursor++) {
            $piece = $tokens[$cursor];
            $text  = is_array($piece) ? $piece[1] : $piece;

            if ($text === '{') {
                $depth++;
                continue;
            }
            if ($text === '}') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
                continue;
            }

            if (is_array($piece)) {
                if (in_array($piece[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $hasStatement = true;
                continue;
            }

            if (trim((string) $text) !== '') {
                $hasStatement = true;
            }
        }

        if (! $hasStatement) {
            $lines[] = $token[2];
        }
    }

    return $lines;
}

/**
 * Locate every empty catch block in app/.
 *
 * Keys are `relative/path.php#ordinal` — the ordinal is the block's position within its file, never
 * a line number, so an unrelated edit above a block cannot silently re-point an allow-list entry.
 *
 * @return array<string, int> key => line number
 */
function findEmptyCatches(string $root): array
{
    $found = [];
    foreach (scannedFiles($root) as $path) {
        $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
        $ordinal  = 0;
        foreach (emptyCatchLines((string) file_get_contents($path)) as $line) {
            $ordinal++;
            $found[$relative . '#' . $ordinal] = $line;
        }
    }
    ksort($found);

    return $found;
}
