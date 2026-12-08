<?php

declare(strict_types=1);

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;

/**
 * Example: Find a string two patterns both match
 *
 * This example demonstrates:
 * - LanguageSolver::intersection(): can two patterns match the same string?
 * - The example string that proves an overlap
 * - A proof that two patterns never overlap, with no subject to try
 * - Whole strings by default, or a search with MatchMode::Partial
 */

require_once __DIR__ . '/../../vendor/autoload.php';

$solver = new LanguageSolver();

echo "=== Pattern Intersection ===\n";
echo "Two routes, two requirements: can one path satisfy both, whole?\n\n";

$pairs = [
    'an order by number, an order by reference' => ['/order\/\d+/', '/order\/[a-z0-9]+/'],
    'an order by number, an order by name' => ['/order\/\d+/', '/order\/[a-z]+/'],
    'a date, a year and a week' => ['/\d{4}-\d{2}-\d{2}/', '/\d{4}-W\d{2}/'],
    'a slug, the word "new"' => ['/[a-z0-9-]+/', '/new/'],
];

foreach ($pairs as $what => [$left, $right]) {
    $result = $solver->intersection($left, $right);

    echo "{$left}  and  {$right}  ({$what})\n";
    echo $result->isEmpty
        ? "  ✓ No string matches both\n\n"
        : "  ✗ Both match: \"{$result->example}\"\n\n";
}

echo "=== Whole Strings, or a Search ===\n\n";

[$left, $right] = $pairs['an order by number, an order by name'];
$search = $solver->intersection($left, $right, new SolverOptions(MatchMode::Partial));

echo "{$left}  and  {$right}  as preg_match() searches\n";
echo $search->isEmpty
    ? "  ✓ No subject holds a match of both\n\n"
    : "  ✗ Both find a match in: \"{$search->example}\"\n\n";

echo "By default the solver judges whole strings, as a router matches a\n";
echo "requirement; MatchMode::Partial judges the way preg_match() searches a\n";
echo "subject. Either way the answer covers every string, not a sample: an\n";
echo "overlap comes with the string to write the test with.\n";
