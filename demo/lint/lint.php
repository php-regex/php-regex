<?php

declare(strict_types=1);

use PHPRegex\Toolkit\Regex;

/**
 * Example: Lint patterns, one by one or straight from PHP source
 *
 * This example demonstrates:
 * - lint() through the facade: the rule violations of one pattern
 * - Reading a violation: its rule id, its severity, its message and its hint
 * - Underlining the part of the pattern a violation names, from its offsets
 * - patternsIn(): the patterns a PHP source hands to the preg_*() functions
 */

require_once __DIR__ . '/../../vendor/autoload.php';

$regex = Regex::create();

/**
 * Prints the violations of a pattern, each under the part it names.
 */
$report = static function (string $pattern) use ($regex): void {
    echo "\n{$pattern}\n";

    $violations = $regex->lint($pattern);

    if ([] === $violations) {
        echo "  ✓ Nothing to report\n";

        return;
    }

    foreach ($violations as $violation) {
        // The offsets count bytes of the pattern body: the opening
        // delimiter stands before it.
        if (null !== $violation->offset && null !== $violation->end) {
            echo ' ' . str_repeat(' ', $violation->offset) . str_repeat('^', max(1, $violation->end - $violation->offset)) . "\n";
        }

        echo "  [{$violation->severity->value}] {$violation->id}\n";
        echo "  {$violation->message}\n";

        if (null !== $violation->hint) {
            echo "  Hint: {$violation->hint}\n";
        }
    }
};

echo "=== Linting One Pattern ===\n";

$report('/^[a-zA-Z0-9_]+$/i');
$report('/(jpg|png|gif|jpg)$/');
$report('/^(\d{1})+$/');
$report('/^\d{4}-\d{2}-\d{2}$/');

echo "\n=== Linting the Patterns of a PHP Source ===\n";

$source = <<<'PHP'
    <?php

    if (preg_match('/^[A-Z]{3}-\d+$/i', $reference)) {
        return;
    }

    $words = preg_split('/\s+/m', $line);
    PHP;

foreach ($regex->patternsIn($source) as $pattern) {
    $report($pattern);
}

echo "\nlint() runs the rules alone. The \"regex lint\" command adds validation,\n";
echo "the optimizer's suggestions, the ReDoS analysis on request (--redos),\n";
echo "inline ignores and a baseline, over a whole codebase:\n";
echo "vendor/bin/regex lint src/\n";
