<?php

declare(strict_types=1);

use PHPRegex\Toolkit\Regex;

/**
 * Example: Read what a failed validation carries
 *
 * This example demonstrates:
 * - validate() gives an invalid pattern back as a result, where parse() throws
 * - The message, the stable error code and its category
 * - The offset of the fault and the caret snippet that points at it
 * - The hint, when the library knows how to fix the pattern
 */

require_once __DIR__ . '/../../vendor/autoload.php';

$patterns = [
    'an unclosed group' => '/(?<year>\d{4})-(?<month>\d{2}/',
    'a range written backwards' => '/[z-a]/',
    'a quantifier whose bounds are swapped' => '/\d{4,2}/',
    'a lookbehind without a maximum length' => '/(?<=a+)b/',
    'a flag PHP does not know' => '/abc/k',
];

$regex = Regex::create();

echo "=== Validation Errors ===\n";

foreach ($patterns as $what => $pattern) {
    $result = $regex->validate($pattern);

    echo "\n{$pattern}  ({$what})\n";

    if ($result->isValid) {
        echo "  ✓ Valid\n";

        continue;
    }

    echo "  ✗ {$result->error}\n";
    echo '  Code:     ' . ($result->errorCode?->value ?? '(none)') . "\n";
    echo '  Category: ' . ($result->category?->value ?? '(none)') . "\n";

    if (null !== $result->offset) {
        echo "  Offset:   {$result->offset}\n";
    }

    if (null !== $result->caretSnippet && '' !== $result->caretSnippet) {
        foreach (explode("\n", $result->caretSnippet) as $line) {
            echo "    {$line}\n";
        }
    }

    if (null !== $result->hint && '' !== $result->hint) {
        echo "  Hint:     {$result->hint}\n";
    }
}

echo "\nThe code is the stable part: match on it in your own tooling, and show\n";
echo "the message, the snippet and the hint to the person who wrote the pattern.\n";
