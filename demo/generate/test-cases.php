<?php

declare(strict_types=1);

use PHPRegex\Generator\TestCaseGenerator;
use PHPRegex\Toolkit\Regex;

/**
 * Example: Generate matching and non-matching test cases
 *
 * This example demonstrates:
 * - TestCaseGenerator, a visitor run on the parsed pattern
 * - Subjects the pattern matches, and near misses it must refuse
 * - Each case checked here against the real engine with preg_match()
 */

require_once __DIR__ . '/../../vendor/autoload.php';

$patterns = [
    '/^\d{4}-\d{2}-\d{2}$/',
    '/^[a-z]+@[a-z]+\.com$/',
    '/^#[0-9a-f]{6}$/i',
];

$regex = Regex::create();
$generator = new TestCaseGenerator();

echo "=== Test Case Generation ===\n\n";

foreach ($patterns as $pattern) {
    $cases = $regex->parse($pattern)->accept($generator);

    echo "Pattern: {$pattern}\n";

    foreach ($cases['matching'] as $subject) {
        echo '  ' . (1 === preg_match($pattern, $subject) ? '✓' : '✗') . ' matches ' . json_encode($subject, \JSON_UNESCAPED_SLASHES) . "\n";
    }

    foreach ($cases['non_matching'] as $subject) {
        echo '  ' . (0 === preg_match($pattern, $subject) ? '✓' : '✗') . ' refuses ' . json_encode($subject, \JSON_UNESCAPED_SLASHES) . "\n";
    }

    echo "\n";
}

echo "The non-matching cases are built from the pattern itself — a character\n";
echo "replaced, a repeat cut short — which is where a hand-written suite has\n";
echo "gaps. Paste both lists into a data provider and the pattern is pinned\n";
echo "from both sides.\n";
