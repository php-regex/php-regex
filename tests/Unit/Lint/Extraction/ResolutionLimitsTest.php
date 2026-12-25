<?php

declare(strict_types=1);

/*
 * This file is part of the PHPRegex package.
 *
 * (c) Younes ENNAJI <younes.ennaji.pro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PHPRegex\Tests\Unit\Lint\Extraction;

use PhpParser\ParserFactory;
use PHPRegex\Linter\Extraction\ArgumentAwareInterface;
use PHPRegex\Linter\Extraction\ExtractorInterface;
use PHPRegex\Linter\Extraction\NestingLimit;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\QuotedTextFact;
use PHPRegex\Linter\Extraction\ReplacementFact;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Tests\Benchmark\Support\PeakMemory;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the reading of names costs stays bounded: a constant folded to a
 * string past 64 KiB proves nothing, a variable assigned and read
 * thousands of times in one body is read in time that grows with it, not
 * with its square, the values of several operands are not multiplied
 * past the most a composition may give, an array read item by item
 * through a loop is read in time that grows with its items, and an item
 * read by its literal key is found without a walk over the array.
 */
final class ResolutionLimitsTest extends TestCase
{
    use LinearTimeAssertions;
    use TemporaryProject;

    #[Test]
    #[RequiresFunction('memory_reset_peak_usage')]
    public function test_a_constant_doubled_past_the_bound_proves_nothing(): void
    {
        $code = "<?php\n\nfinal class Blow\n{\n    const C0 = 'ab';\n";
        for ($i = 1; $i <= 24; $i++) {
            $code .= \sprintf("    const C%d = self::C%d . self::C%d;\n", $i, $i - 1, $i - 1);
        }
        $code .= "    const RE = '/' . self::C24 . '/';\n\n    public function m(string \$s): int\n    {\n        return preg_match(self::RE, \$s);\n    }\n}\n";
        $file = $this->makeProject(['blow.php' => $code]).'/blow.php';

        foreach ($this->strategies() as $name => $strategy) {
            PeakMemory::reset();
            $before = memory_get_peak_usage();
            $patterns = self::patterns($strategy, $file);
            $grown = memory_get_peak_usage() - $before;

            $this->assertSame([], $patterns, $name);
            $this->assertLessThan(32 * 1024 * 1024, $grown, $name.' grew the memory by '.$grown.' bytes.');
        }
    }

    /**
     * The replacements of a table are one fact of the call that reads
     * them, held once whatever the number of its rows.
     */
    #[Test]
    #[RequiresFunction('memory_reset_peak_usage')]
    public function test_a_table_of_replacements_is_held_once(): void
    {
        $rows = $patterns = $texts = '';
        for ($i = 0; $i < 1100; $i++) {
            $patterns .= \sprintf("    '/(a%1\$d)(b+)x%1\$dy/',\n", $i);
            $texts .= \sprintf("    '\$1-\$2-%d',\n", $i);
            $rows .= \sprintf("    '/(a%1\$d)(b+)x%1\$dy/' => '\$1-\$2-%1\$d',\n", $i);
        }

        $tables = [
            'read in a loop' => ["<?php\nfunction f(\$s) {\n  foreach ([\n".$rows."  ] as \$re => \$to) {\n    \$s = preg_replace(\$re, \$to, \$s);\n  }\n  return \$s;\n}\n", 1],
            'given whole' => ["<?php\nfunction f(\$s) {\n  return preg_replace([\n".$patterns.'], ['.$texts."], \$s);\n}\n", 1100],
        ];
        foreach ($tables as $table => [$code, $pairs]) {
            $file = $this->makeProject(['table.php' => $code]).'/table.php';
            foreach ($this->strategies() as $name => $strategy) {
                $this->assertInstanceOf(ArgumentAwareInterface::class, $strategy, $name);

                PeakMemory::reset();
                $before = memory_get_peak_usage();
                $read = $strategy->extractWithArguments([$file]);
                $grown = memory_get_peak_usage() - $before;

                $facts = [];
                foreach ($read as $occurrence) {
                    if ($occurrence->call instanceof ReplacementFact) {
                        $facts[] = $occurrence->call;
                    }
                }

                $this->assertCount(1, $facts, $name.', '.$table);
                $this->assertCount($pairs, $facts[0]->pairs, $name.', '.$table);
                $this->assertLessThan(32 * 1024 * 1024, $grown, $name.', '.$table.', grew the memory by '.$grown.' bytes.');
                $this->assertLessThan(3 * \strlen($code), \strlen(serialize($facts)), 'What a worker sends back holds the table once.');
            }
        }
    }

    #[Test]
    public function test_a_variable_reused_many_times_is_read_in_linear_time(): void
    {
        // Eight times the calls: linear work takes about 8 times as long,
        // quadratic about 64 times. The bound sits between the two, and the
        // two readings run in turn: a machine slower for a while slows both.
        foreach ($this->strategies() as $name => $strategy) {
            [$small, $large] = CpuClock::leastInTurn([$this->readingCalls($strategy, 500), $this->readingCalls($strategy, 4000)]);

            $this->assertLessThan(24 * max($small, 0.001), $large, \sprintf('%s: %.3fs for 500 calls, %.3fs for 4000.', $name, $small, $large));
        }
    }

    /**
     * The same for a variable whose text each call quotes, and for a
     * parameter each of them quotes too.
     */
    #[Test]
    public function test_a_quoted_variable_assigned_many_times_is_read_in_linear_time(): void
    {
        foreach ($this->strategies() as $name => $strategy) {
            ['small' => $small, 'large' => $large] = CpuClock::leastInTurn(['small' => $this->quoting($strategy, 150), 'large' => $this->quoting($strategy, 2400)]);

            $this->assertLessThan(64 * $small, $large, \sprintf('%s: %.3fs for 150 assignments, %.3fs for 2400.', $name, $small, $large));
        }
    }

    /**
     * What a source of many units says of a quoted parameter is read once,
     * whatever stands on one line.
     */
    #[Test]
    public function test_a_source_that_quotes_a_parameter_is_read_in_linear_time(): void
    {
        $call = "return preg_match('/' . preg_quote(\$q) . '/', \$s);";
        $sources = [
            'a "@param" on one line' => [4096, static fn (int $size): string => "<?php\nfunction f(\$q, \$s) { /* ".str_repeat('@param string $a ', $size).'*/ '.$call.' }'],
        ];

        foreach ($sources as $unit => [$size, $source]) {
            foreach ($this->strategies() as $name => $strategy) {
                $this->assertInstanceOf(ArgumentAwareInterface::class, $strategy, $name);
                $this->assertLinearTime(function (int $size) use ($strategy, $source): void {
                    $file = $this->makeProject(['source.php' => $source($size)]).'/source.php';

                    $this->assertCount(1, array_filter($strategy->extractWithArguments([$file]), static fn (PatternOccurrence $occurrence): bool => $occurrence->call instanceof QuotedTextFact));
                }, $size, $name.', '.$unit);
            }
        }
    }

    /**
     * A source that nests its brackets a thousand deep is read, and one that
     * nests them deeper is not, and says so. PHP compiles none past ten
     * thousand, whose tree ended it as it was freed.
     */
    #[Test]
    public function test_a_source_whose_brackets_nest_too_deep_is_not_read(): void
    {
        $this->assertSame(1, preg_match('/b/', 'b'));

        $shapes = [
            'preg_quote(' => [')', 1], "sprintf('%s'," => [')', 1], "implode('', [" => ['])', 2], 'match (true) { default =>' => ['}', 1], '[' => [']', 1], '$a[' => [']', 1],
            '"{$a[' => [']}"', 2], "'x' . (" => [')', 1], '($c =' => [')', 1], 'function () { return !' => ['; }', 1],
        ];
        foreach ($shapes as $open => [$close, $brackets]) {
            // The brackets of preg_match() hold the others.
            foreach ([intdiv(999, $brackets) => null, intdiv(999, $brackets) + 1 => 1001, 60_000 => 60_000 * $brackets + 1] as $levels => $refused) {
                $code = "<?php\npreg_match('/a' . ".str_repeat($open, $levels).'$q'.str_repeat($close, $levels)." . '/', 'a');\npreg_match('/b/', 'b');\n";
                $file = $this->makeProject(['nested.php' => $code]).'/nested.php';

                foreach ($this->strategies() as $name => $strategy) {
                    $occurrences = $strategy->extract([$file]);

                    $this->assertCount(1, $occurrences, $name.', '.$open.' '.$levels.' times');
                    $this->assertSame(
                        null === $refused ? ['/b/', null] : ['', \sprintf('Not linted: the brackets of this file nest %d deep, more than the 1000 that are read. Exclude the file.', $refused)],
                        [$occurrences[0]->pattern, $occurrences[0]->unread],
                        $name.', '.$open.' '.$levels.' times',
                    );
                }
            }
        }
    }

    /**
     * The brackets of a text, of a comment or of calls beside one another
     * nest nothing.
     */
    #[Test]
    public function test_brackets_that_do_not_nest_are_not_counted(): void
    {
        $this->assertSame(1, preg_match('/b/', 'b'));

        $code = "<?php\n\$a = '".str_repeat('(', 1500)."';\n// ".str_repeat('[{', 1500)."\n".str_repeat("f([]);\n", 1500)."preg_match('/b/', 'b');\n";
        $file = $this->makeProject(['flat.php' => $code]).'/flat.php';

        foreach ($this->strategies() as $name => $strategy) {
            $this->assertSame(['/b/'], self::patterns($strategy, $file), $name);
        }
    }

    /**
     * Counting the brackets of a source takes no more memory than the parser
     * then takes to read its tokens: the budget is judged for the parser.
     */
    #[Test]
    #[RequiresFunction('memory_reset_peak_usage')]
    public function test_the_brackets_are_counted_in_the_memory_of_the_parser(): void
    {
        $source = "<?php\n\$a = [".str_repeat('[],', 1100)."];\n".str_repeat(' a', 50_000);
        $grown = [];
        foreach (['read' => static fn (): array => \PhpToken::tokenize($source), 'counted' => static fn (): ?string => NestingLimit::refusal($source)] as $step => $run) {
            gc_collect_cycles();
            PeakMemory::reset();
            $before = memory_get_usage();
            $run();
            $grown[$step] = memory_get_peak_usage() - $before;
        }

        $this->assertLessThan(1.2 * $grown['read'], $grown['counted']);
    }

    /**
     * An item is read by its key however many calls hold it: read without
     * one, it would be any of the array.
     */
    #[Test]
    public function test_an_item_held_by_many_calls_is_read_by_its_key(): void
    {
        $map = ['ok' => '/a/', 'bad' => '/(/'];
        $this->assertSame('/a/', \sprintf('%s', \sprintf('%s', $map['ok'])));
        $this->assertSame(1, preg_match($map['ok'], 'a'));
        $this->assertFalse(EngineProbe::compiles($map['bad']));

        foreach (["'ok'", "sprintf('%s', 'ok')"] as $key) {
            $code = "<?php\n\$map = ['ok' => '/a/', 'bad' => '/(/'];\npreg_match(".str_repeat("sprintf('%s', ", 40).'$map['.$key.']'.str_repeat(')', 40).", 'a');\n";
            $file = $this->makeProject(['item.php' => $code]).'/item.php';

            foreach ($this->strategies() as $name => $strategy) {
                $this->assertSame(['/a/'], self::patterns($strategy, $file), $name.', '.$key);
            }
        }
    }

    /**
     * What a function does that tells every parameter is noted once.
     */
    #[Test]
    public function test_a_source_with_no_quoted_text_to_report_is_read_in_linear_time(): void
    {
        $sources = [
            'a variable named at run time' => [8192, static fn (int $size): string => "<?php\nfunction f(".implode(', ', array_map(static fn (int $i): string => '$q'.$i, range(1, $size))).") {\npreg_match('/' . preg_quote(\$q1) . '/', '');\n".str_repeat('$$a;', $size).'}'],
        ];

        foreach ($sources as $unit => [$size, $source]) {
            $strategy = new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native());
            $this->assertLinearTime(function (int $size) use ($strategy, $source): void {
                $file = $this->makeProject(['source.php' => $source($size)]).'/source.php';

                $this->assertSame([], array_filter($strategy->extractWithArguments([$file]), static fn (PatternOccurrence $occurrence): bool => $occurrence->call instanceof QuotedTextFact));
            }, $size, $unit);
        }
    }

    /**
     * A function in another one, whose parameters are read once, and a test
     * in the subject of another, which is read once. Sixteen times the
     * levels: linear work takes some 16 times as long, and reading what each
     * level holds again took 80 and 220 times.
     */
    #[Test]
    public function test_a_nested_source_is_read_in_linear_time(): void
    {
        $sources = [
            'a function in another' => static function (int $size): string {
                $code = "<?php\nfunction f(\$q, \$s) { return preg_match('/' . preg_quote(\$q) . '/', \$s); }";
                for ($i = 0; $i < $size; $i++) {
                    $code .= \sprintf("\nfunction f%1\$d(\$a%1\$d) { \$b = 1;", $i);
                }

                return $code.str_repeat(' }', $size);
            },
            'a test in the subject of another' => static fn (int $size): string => "<?php\n\$x = ".str_repeat("!preg_match('/a/', ", $size).implode('.', array_fill(0, 100 * $size, '$s')).str_repeat(')', $size).';',
        ];

        foreach ($sources as $unit => $source) {
            $reading = function (int $size) use ($source): \Closure {
                $file = $this->makeProject(['source.php' => $source($size)]).'/source.php';

                return static function () use ($file): void {
                    foreach ((new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()))->extractWithArguments([$file]) as $occurrence) {
                        self::assertNull($occurrence->unread);
                    }
                };
            };
            [$small, $large] = CpuClock::leastInTurn([$reading(60), $reading(960)]);

            $this->assertLessThan(36 * $small, $large, \sprintf('%s: %.4fs for 60 levels, %.4fs for 960.', $unit, $small, $large));
        }
    }

    /**
     * An item of an item is not followed, and a condition in parentheses is
     * read where it stands: neither keeps something for each level around it.
     */
    #[Test]
    #[RequiresFunction('memory_reset_peak_usage')]
    public function test_items_and_conditions_one_in_another_are_read_in_bounded_memory(): void
    {
        $this->assertSame(1, preg_match('/b/', 'b'));

        $sources = [
            'an item of an item' => 'preg_match($q'.str_repeat('[0]', 30_000).", 'a');\npreg_match('/b/', 'b');",
            'a condition in another' => 'if ('.str_repeat('(PHP_VERSION_ID >= 80000 && ', 990).'true'.str_repeat(')', 990).") { preg_match('/b/', 'b'); }",
        ];
        foreach ($sources as $unit => $source) {
            $file = $this->makeProject(['source.php' => "<?php\n".$source."\n"]).'/source.php';

            gc_collect_cycles();
            PeakMemory::reset();
            $before = memory_get_usage();
            $patterns = self::patterns(new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()), $file);
            $grown = memory_get_peak_usage() - $before;

            $this->assertSame(['/b/'], $patterns, $unit);
            $this->assertLessThan(32 * 1024 * 1024, $grown, $unit.' grew the memory by '.$grown.' bytes.');
        }
    }

    /**
     * A constant the project may define first makes each replacement ask
     * whether it reads it: that is told once for a variable many calls
     * read, directly or in a longer text.
     */
    #[Test]
    public function test_a_replacement_beside_a_default_is_read_in_linear_time(): void
    {
        foreach (['$r', "'x' . \$r", 'C . $r'] as $replacement) {
            foreach ($this->strategies() as $name => $strategy) {
                $this->assertInstanceOf(ArgumentAwareInterface::class, $strategy, $name);
                $this->assertLinearTime(function (int $size) use ($strategy, $replacement): void {
                    $code = "<?php\ndefined('C') || define('C', 'x');\nfunction f(\$s, \$k) {\n    if (\$k === -1) { \$r = '\$0'; }\n";
                    for ($i = 0; $i < $size; $i++) {
                        $code .= \sprintf("    elseif (\$k === %1\$d) { \$r = 'b%1\$d'; }\n", $i);
                    }
                    $code .= str_repeat("    \$s = preg_replace('/a/', ".$replacement.", \$s);\n", $size)."}\n";
                    $file = $this->makeProject(['default.php' => $code]).'/default.php';

                    $this->assertNotSame([], $strategy->extractWithArguments([$file]));
                }, 1000, $name.', a replacement '.$replacement);
            }
        }
    }

    /**
     * The same when each call looks for every match: each looping call
     * the variable meets again adds its loop to the literals of the first
     * read once, whatever the number of such calls.
     */
    #[Test]
    public function test_a_variable_reused_many_times_by_a_loop_is_read_in_linear_time(): void
    {
        foreach ($this->strategies() as $name => $strategy) {
            [$small, $large] = CpuClock::leastInTurn([$this->readingCalls($strategy, 500, 'preg_match_all'), $this->readingCalls($strategy, 4000, 'preg_match_all')]);

            $this->assertLessThan(24 * max($small, 0.001), $large, \sprintf('%s: %.3fs for 500 calls, %.3fs for 4000.', $name, $small, $large));
        }
    }

    /**
     * Twelve operands of 32 values each would give 32 to the power of 12
     * strings: two operands of several values are not multiplied, and
     * the product is never built. Nothing is known of the argument, and
     * no pattern is read.
     */
    #[Test]
    #[RequiresFunction('memory_reset_peak_usage')]
    public function test_a_product_of_sets_is_abandoned_past_the_cap_without_being_built(): void
    {
        $file = $this->makeProject(['product.php' => self::productOf(12, 32)]).'/product.php';

        foreach ($this->strategies() as $name => $strategy) {
            $this->assertInstanceOf(ArgumentAwareInterface::class, $strategy, $name);

            PeakMemory::reset();
            $before = memory_get_peak_usage();
            $read = $strategy->extractWithArguments([$file]);
            $grown = memory_get_peak_usage() - $before;

            $patterns = [];
            $states = [];
            foreach ($read as $occurrence) {
                if (null === $occurrence->state) {
                    $patterns[] = $occurrence->pattern;
                } else {
                    $states[] = $occurrence->state;
                }
            }

            $this->assertSame([], $patterns, $name);
            $this->assertSame(['opaque'], $states, $name);
            $this->assertLessThan(32 * 1024 * 1024, $grown, $name.' grew the memory by '.$grown.' bytes.');
        }
    }

    /**
     * Eight times the operands, each of 33 values, one past what a
     * composition may give: the composition is abandoned at the first of
     * them, and the reading takes about 8 times as long, not 8 times 8.
     */
    #[Test]
    public function test_a_product_of_sets_past_the_cap_is_abandoned_in_linear_time(): void
    {
        foreach ($this->strategies() as $name => $strategy) {
            [$small, $large] = CpuClock::leastInTurn([$this->readingProduct($strategy, 16), $this->readingProduct($strategy, 128)]);

            $this->assertLessThan(24 * max($small, 0.001), $large, \sprintf('%s: %.3fs for 16 operands, %.3fs for 128.', $name, $small, $large));
        }
    }

    /**
     * Twelve constants of 32 values each, joined in one argument, would
     * give 32 to the power of 12 strings: the product is never built.
     * Nothing is known of the argument, and no pattern is read.
     */
    #[Test]
    #[RequiresFunction('memory_reset_peak_usage')]
    public function test_a_product_of_constants_of_several_values_is_abandoned_without_being_built(): void
    {
        $code = "<?php\n\n";
        $joined = "'/^'";
        for ($constant = 1; $constant <= 12; $constant++) {
            $code .= \sprintf("define('SET_%d', match (\\PHP_INT_SIZE) {\n", $constant);
            for ($value = 1; $value < 32; $value++) {
                $code .= \sprintf("    %d => 'c%dv%d',\n", $value, $constant, $value);
            }
            $code .= \sprintf("    default => 'c%dv32',\n});\n", $constant);
            $joined .= \sprintf(' . SET_%d', $constant);
        }
        $code .= "\nfunction f(string \$s): int\n{\n    return preg_match(".$joined." . '$/', \$s);\n}\n";
        $file = $this->makeProject(['constants.php' => $code]).'/constants.php';

        foreach ($this->strategies() as $name => $strategy) {
            $this->assertInstanceOf(ArgumentAwareInterface::class, $strategy, $name);

            PeakMemory::reset();
            $before = memory_get_peak_usage();
            $read = $strategy->extractWithArguments([$file]);
            $grown = memory_get_peak_usage() - $before;

            $patterns = [];
            $states = [];
            foreach ($read as $occurrence) {
                if (null === $occurrence->state) {
                    $patterns[] = $occurrence->pattern;
                } else {
                    $states[] = $occurrence->state;
                }
            }

            $this->assertSame([], $patterns, $name);
            $this->assertSame(['opaque'], $states, $name);
            $this->assertLessThan(32 * 1024 * 1024, $grown, $name.' grew the memory by '.$grown.' bytes.');
        }
    }

    /**
     * An array of 2,000 patterns read through a foreach whose body calls
     * four functions: each item is read once, where it is written, and
     * eight times the items take about 8 times as long, not 8 times 8.
     */
    #[Test]
    public function test_an_array_read_through_a_foreach_at_several_calls_is_read_in_linear_time(): void
    {
        foreach ($this->strategies() as $name => $strategy) {
            [$small, $large] = CpuClock::leastInTurn([$this->readingLoop($strategy, 250), $this->readingLoop($strategy, 2000)]);

            $this->assertLessThan(24 * max($small, 0.001), $large, \sprintf('%s: %.3fs for 250 items, %.3fs for 2000.', $name, $small, $large));
        }
    }

    /**
     * A variable assigned and joined to literals thousands of times in a
     * row: the first read has one assignment before it and is read; each
     * read after it has several, and is not. Telling so for eight times
     * the reads takes about 8 times as long, not 8 times 8.
     */
    #[Test]
    public function test_a_variable_reassigned_before_each_composed_read_is_read_in_linear_time(): void
    {
        foreach ($this->strategies() as $name => $strategy) {
            [$small, $large] = CpuClock::leastInTurn([$this->readingComposedReads($strategy, 500), $this->readingComposedReads($strategy, 4000)]);

            $this->assertLessThan(24 * max($small, 0.001), $large, \sprintf('%s: %.3fs for 500 reads, %.3fs for 4000.', $name, $small, $large));
        }
    }

    /**
     * A constant holding 2,000 patterns, each read once by its literal
     * key: an item is found by its key, whatever the number of the items
     * beside it. The reading takes about what reading 2,000 constants
     * takes, each declared and read once; a walk over the array at each
     * read takes six to ten times that at this size, and the bound sits
     * between the two.
     */
    #[Test]
    public function test_the_items_of_a_class_constant_read_by_literal_keys_cost_what_as_many_constants_cost(): void
    {
        $this->assertItemsReadByKeyCostWhatConstantsCost(false);
    }

    /**
     * The same items in a local array, assigned once and read 2,000
     * times by a literal key.
     */
    #[Test]
    public function test_the_items_of_a_local_array_read_by_literal_keys_cost_what_as_many_constants_cost(): void
    {
        $this->assertItemsReadByKeyCostWhatConstantsCost(true);
    }

    private function assertItemsReadByKeyCostWhatConstantsCost(bool $local): void
    {
        $items = 2000;

        foreach ($this->strategies() as $name => $strategy) {
            [$constants, $byKey] = CpuClock::leastInTurn([
                $this->readingItems($strategy, self::constantsReadOnce($items), $items),
                $this->readingItems($strategy, self::itemsReadByKey($items, $local), $items),
            ]);

            $this->assertLessThan(3 * max($constants, 0.001), $byKey, \sprintf('%s: %.3fs for %d constants read once each, %.3fs for %d items read by their keys.', $name, $constants, $items, $byKey, $items));
        }
    }

    /**
     * The reading of a file that holds as many patterns, each read once,
     * to time once it is checked.
     *
     * @return \Closure(): void
     */
    private function readingItems(ExtractorInterface $strategy, string $code, int $items): \Closure
    {
        $file = $this->makeProject(['items.php' => $code]).'/items.php';

        $patterns = self::patterns($strategy, $file);

        $this->assertCount($items, array_unique($patterns));

        return static function () use ($strategy, $file): void {
            self::patterns($strategy, $file);
        };
    }

    /**
     * A class whose method reads each item of an array once, by its
     * literal key: the array is a constant of the class, or a variable
     * the method assigns once.
     */
    private static function itemsReadByKey(int $items, bool $local): string
    {
        $map = '';
        $reads = '';
        for ($i = 0; $i < $items; $i++) {
            $map .= \sprintf("        'k%d' => '/item-%d/',\n", $i, $i);
            $reads .= \sprintf("        \$found += preg_match(%s['k%d'], \$s);\n", $local ? '$map' : 'self::MAP', $i);
        }

        return "<?php\n\nfinal class Lookup\n{\n"
            .($local ? '' : "    private const MAP = [\n".$map."    ];\n\n")
            ."    public function f(string \$s): int\n    {\n"
            .($local ? "        \$map = [\n".$map."        ];\n" : '')
            ."        \$found = 0;\n".$reads."\n        return \$found;\n    }\n}\n";
    }

    /**
     * The same patterns, each the value of a constant of its own, read
     * once by its name.
     */
    private static function constantsReadOnce(int $items): string
    {
        $constants = '';
        $reads = '';
        for ($i = 0; $i < $items; $i++) {
            $constants .= \sprintf("    private const K%d = '/item-%d/';\n", $i, $i);
            $reads .= \sprintf("        \$found += preg_match(self::K%d, \$s);\n", $i);
        }

        return "<?php\n\nfinal class Lookup\n{\n".$constants."\n    public function f(string \$s): int\n    {\n        \$found = 0;\n".$reads."\n        return \$found;\n    }\n}\n";
    }

    /**
     * @return \Closure(): void
     */
    private function readingLoop(ExtractorInterface $strategy, int $items): \Closure
    {
        $code = "<?php\n\nfunction f(string \$s): int\n{\n    \$found = 0;\n    foreach ([\n";
        for ($i = 0; $i < $items; $i++) {
            $code .= \sprintf("        '/item-%d/',\n", $i);
        }
        $code .= "    ] as \$re) {\n        \$found += preg_match(\$re, \$s) + preg_match_all(\$re, \$s) + \\count(preg_split(\$re, \$s) ?: []) + \\count(preg_grep(\$re, [\$s]) ?: []);\n    }\n\n    return \$found;\n}\n";
        $file = $this->makeProject(['loop.php' => $code]).'/loop.php';

        $patterns = self::patterns($strategy, $file);

        $this->assertCount($items, $patterns);

        return static function () use ($strategy, $file): void {
            self::patterns($strategy, $file);
        };
    }

    /**
     * @return \Closure(): void
     */
    private function readingProduct(ExtractorInterface $strategy, int $operands): \Closure
    {
        $file = $this->makeProject(['product.php' => self::productOf($operands, 33)]).'/product.php';

        $patterns = self::patterns($strategy, $file);

        $this->assertSame([], $patterns);

        return static function () use ($strategy, $file): void {
            self::patterns($strategy, $file);
        };
    }

    /**
     * A function giving each of its variables as many values by one
     * assignment, the arms of a match, then reading the pattern all of
     * them are joined into: each operand is an exact set, and only their
     * product leaves the argument unread.
     */
    private static function productOf(int $operands, int $values): string
    {
        $code = "<?php\n\nfunction f(string \$s, int \$k): int\n{\n";
        $joined = "'/^'";
        for ($operand = 1; $operand <= $operands; $operand++) {
            $code .= \sprintf("    \$v%d = match (\$k) {\n", $operand);
            for ($value = 1; $value < $values; $value++) {
                $code .= \sprintf("        %d => 'o%dv%d',\n", $value, $operand, $value);
            }
            $code .= \sprintf("        default => 'o%dv0',\n    };\n", $operand);
            $joined .= \sprintf(' . $v%d', $operand);
        }

        return $code."\n    return preg_match(".$joined." . '$/', \$s);\n}\n";
    }

    /**
     * @return \Closure(): void
     */
    private function readingComposedReads(ExtractorInterface $strategy, int $reads): \Closure
    {
        $code = "<?php\n\nfunction f(\$s)\n{\n";
        for ($i = 0; $i < $reads; $i++) {
            $code .= \sprintf("    \$part = 'a%d'; preg_match('/' . \$part . '/', \$s);\n", $i);
        }
        $file = $this->makeProject(['composed.php' => $code."}\n"]).'/composed.php';

        $this->assertInstanceOf(ArgumentAwareInterface::class, $strategy);
        $read = $strategy->extractWithArguments([$file]);

        $patterns = [];
        $states = [];
        foreach ($read as $occurrence) {
            if (null === $occurrence->state) {
                $patterns[] = $occurrence->pattern;
            } else {
                $states[$occurrence->state] = ($states[$occurrence->state] ?? 0) + 1;
            }
        }

        // One assignment is written before the first read alone.
        ksort($states);
        $this->assertSame(['/a0/'], $patterns);
        $this->assertSame(['constant' => 1, 'opaque' => $reads - 1], $states);

        return static function () use ($strategy, $file): void {
            $strategy->extractWithArguments([$file]);
        };
    }

    /**
     * @return \Closure(): void
     */
    private function readingCalls(ExtractorInterface $strategy, int $calls, string $function = 'preg_match'): \Closure
    {
        $code = "<?php\n\nfunction f(\$s)\n{\n";
        for ($i = 0; $i < $calls; $i++) {
            $code .= \sprintf("    \$re = '/a%d/'; %s(\$re, \$s);\n", $i, $function);
        }
        $file = $this->makeProject(['same.php' => $code."}\n"]).'/same.php';

        $patterns = self::patterns($strategy, $file);

        $this->assertCount($calls, $patterns);

        return static function () use ($strategy, $file): void {
            self::patterns($strategy, $file);
        };
    }

    /**
     * Reads a file that quotes a variable after each of its assignments,
     * written once whatever the number of readings.
     *
     * @return \Closure(): void
     */
    private function quoting(ExtractorInterface $strategy, int $assignments): \Closure
    {
        $code = "<?php\n\nfunction f(\$s, string \$q)\n{\n";
        for ($i = 0; $i < $assignments; $i++) {
            $code .= \sprintf("    \$x = 'b%1\$d'; preg_match('/a%1\$d' . preg_quote(\$x) . preg_quote(\$q) . '/', \$s);\n", $i);
        }
        $file = $this->makeProject(['quoted.php' => $code."}\n"]).'/quoted.php';

        $this->assertInstanceOf(ArgumentAwareInterface::class, $strategy);
        $quoted = array_filter($strategy->extractWithArguments([$file]), static fn (PatternOccurrence $occurrence): bool => $occurrence->call instanceof QuotedTextFact);
        $this->assertCount($assignments, $quoted);

        return static function () use ($strategy, $file): void {
            $strategy->extractWithArguments([$file]);
        };
    }

    /**
     * @return iterable<string, ExtractorInterface>
     */
    private function strategies(): iterable
    {
        yield 'tokenizer' => new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native());
        if (class_exists(ParserFactory::class)) {
            yield 'php-parser' => new PhpParserExtractionStrategy([], PatternFunctionRegistry::native());
        }
    }

    /**
     * @return list<string>
     */
    private static function patterns(ExtractorInterface $strategy, string $file): array
    {
        return array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $strategy->extract([$file])));
    }
}
