<?php

declare(strict_types=1);

use PHPRegex\Toolkit\Regex;

/**
 * Example: Transpile a pattern to another regex dialect
 *
 * This example demonstrates:
 * - transpile() through the facade
 * - The ready-to-paste literal for JavaScript and Python
 * - Reading the warnings when a dialect needs a workaround
 * - Go and Rust, whose linear-time engines refuse what they cannot match
 */

require_once __DIR__ . '/../../vendor/autoload.php';

$pattern = '/(?P<word>\w+)\k{word}/i';

echo "=== Pattern Transpilation ===\n";
echo "Pattern: {$pattern}\n\n";

$regex = Regex::create();

foreach (['javascript', 'python'] as $target) {
    $result = $regex->transpile($pattern, $target);

    echo "Target: {$target}\n";
    echo "  Literal:      {$result->literal}\n";
    echo "  Constructor:  {$result->constructor}\n";

    if ($result->warnings !== []) {
        echo "  Warnings:\n";

        foreach ($result->warnings as $warning) {
            echo "    - {$warning}\n";
        }
    }

    echo "\n";
}

echo "The transpiler rewrites what the target dialect lacks — here the named\n";
echo "backreference — and tells you exactly what it had to change.\n";

// Go's regexp and Rust's regex match in linear time: they keep no text to
// match again, so the backreference above has no equivalent there. The
// transpiler says so instead of writing a pattern that matches otherwise.
$date = '/^(?<year>\d{4})-(?<month>\d{2})$/D';

echo "\n=== Go and Rust ===\n";
echo "Pattern: {$date}\n\n";

foreach (['go', 'rust'] as $target) {
    $result = $regex->transpile($date, $target);

    echo "Target: {$target}\n";
    echo "  Literal:      {$result->literal}\n";
    echo "  Constructor:  {$result->constructor}\n";

    foreach ($result->notes as $note) {
        echo "  Note:         {$note}\n";
    }

    try {
        $regex->transpile($pattern, $target);
    } catch (\PHPRegex\Transpiler\Exception\TranspileException $e) {
        echo "  Refused:      {$pattern}\n";
        echo "                {$e->getMessage()}\n";
    }

    echo "\n";
}
