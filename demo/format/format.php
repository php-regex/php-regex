<?php

declare(strict_types=1);

use PHPRegex\Toolkit\Regex;

/**
 * Example: Lay a long pattern out over lines, and compact it back
 *
 * This example demonstrates:
 * - format(): the pattern over lines under the x flag, for a given width
 * - compact(): the same pattern back on one line, without x or layout
 * - Both spellings matching the same subjects, groups included
 */

require_once __DIR__ . '/../../vendor/autoload.php';

$pattern = '/^(?<user>[\w.+-]+)@(?<domain>(?:[a-z0-9-]+\.)+[a-z]{2,})$/i';

$regex = Regex::create();

echo "=== Formatting ===\n";
echo "Pattern: {$pattern}\n\n";

$laidOut = $regex->format($pattern, 40);

echo "Laid out for a width of 40:\n";
echo $laidOut->pattern . "\n\n";

$fits = $regex->format($pattern, 120);

echo 'For a width of 120: ' . ($fits->isChanged() ? 'laid out' : 'left as written, it fits') . "\n\n";

echo "=== Compacting ===\n";

$compacted = $regex->compact($laidOut->pattern);

echo "{$compacted->pattern}\n";
echo 'The pattern as first written: ' . ($compacted->pattern === $pattern ? '✓ yes' : '✗ no') . "\n\n";

echo "=== Same Matches ===\n";

foreach (['jane.doe+news@mail.example.org', 'not an address'] as $subject) {
    $before = preg_match($pattern, $subject, $matchesBefore);
    $after = preg_match($laidOut->pattern, $subject, $matchesAfter);

    echo ($before === $after && $matchesBefore === $matchesAfter ? '✓' : '✗')
        . " {$subject}: " . (1 === $before ? "user \"{$matchesBefore['user']}\", domain \"{$matchesBefore['domain']}\"" : 'no match') . "\n";
}

echo "\nThe formatter never returns a layout that would not read back as the\n";
echo "same pattern, so a long pattern can be laid out for review and compacted\n";
echo "again without a change in what it matches.\n";
