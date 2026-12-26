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

use PHPRegex\Linter\Extraction\PatternFunction;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\PregFunctions;
use PHPRegex\Linter\PatternUse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PatternFunctionTest extends TestCase
{
    /**
     * @return iterable<string, array{function: PatternFunction, source: string}>
     */
    public static function provideSources(): iterable
    {
        yield 'function' => ['function' => new PatternFunction('preg_match'), 'source' => 'preg_match()'];
        yield 'static method' => ['function' => new PatternFunction('Preg::match'), 'source' => 'Preg::match()'];
        yield 'constructor' => ['function' => new PatternFunction('RegexIterator', 1, kind: PatternFunction::KIND_CONSTRUCTOR), 'source' => 'new RegexIterator()'];
        yield 'attribute' => ['function' => new PatternFunction('Regex', kind: PatternFunction::KIND_ATTRIBUTE), 'source' => '#[Regex]'];
    }

    #[Test]
    #[DataProvider('provideSources')]
    public function test_source_names_the_call_as_the_code_writes_it(PatternFunction $function, string $source): void
    {
        $this->assertSame($source, $function->source());
    }

    /**
     * Each function eachArgument() gives reads one argument: split again,
     * it is itself.
     */
    #[Test]
    public function test_each_argument_gives_functions_reading_one_argument_each(): void
    {
        $function = new PatternFunction('between', 1, moreArgumentIndexes: [2, 3], parameterNames: ['from'], moreParameterNames: [['to']]);

        $split = $function->eachArgument();

        $this->assertSame(
            [[1, ['from'], [], []], [2, ['to'], [], []], [3, ['pattern'], [], []]],
            array_map(static fn (PatternFunction $each): array => [$each->argumentIndex, $each->parameterNames, $each->moreArgumentIndexes, $each->moreParameterNames], $split),
        );
        foreach ($split as $each) {
            $this->assertSame([$each], $each->eachArgument());
        }
    }

    /**
     * @return iterable<string, array{function: PatternFunction, use: PatternUse}>
     */
    public static function provideUses(): iterable
    {
        $native = PatternFunctionRegistry::native();
        $iterator = $native->lookupConstructor('RegexIterator');
        self::assertInstanceOf(PatternFunction::class, $iterator);

        foreach (['preg_match' => PatternUse::Match, 'preg_match_all' => PatternUse::Match, 'preg_grep' => PatternUse::Match, 'preg_replace' => PatternUse::Replace, 'preg_replace_callback' => PatternUse::Replace, 'preg_replace_callback_array' => PatternUse::Replace, 'preg_filter' => PatternUse::Replace, 'preg_split' => PatternUse::Split, 'filter_var' => PatternUse::Match] as $name => $use) {
            $function = $native->lookupFunction($name);
            self::assertInstanceOf(PatternFunction::class, $function);
            yield $name => ['function' => $function, 'use' => $use];
        }

        $split = $native->lookupFunction('preg_split');
        $replace = $native->lookupFunction('preg_replace');
        self::assertInstanceOf(PatternFunction::class, $split);
        self::assertInstanceOf(PatternFunction::class, $replace);
        // A literal limit bounds the loop, not what the call does.
        yield 'preg_split with a limit' => ['function' => $split->bounded(), 'use' => PatternUse::Split];
        yield 'preg_replace with a limit' => ['function' => $replace->bounded(), 'use' => PatternUse::Replace];
        yield 'RegexIterator, mode left out' => ['function' => $iterator, 'use' => PatternUse::Match];
        yield 'RegexIterator::MATCH' => ['function' => $iterator->decidedBy(0), 'use' => PatternUse::Match];
        yield 'RegexIterator::SPLIT' => ['function' => $iterator->decidedBy(3), 'use' => PatternUse::Split];
        yield 'RegexIterator::REPLACE' => ['function' => $iterator->decidedBy(4), 'use' => PatternUse::Replace];
        yield 'RegexIterator, mode unknown' => ['function' => $iterator->decidedBy(null), 'use' => PatternUse::Unknown];
        yield 'the loop of preg_match()' => ['function' => new PatternFunction('match', everyMatch: PregFunctions::MATCH_LOOP), 'use' => PatternUse::Match];
        yield 'a loop of no preg function' => ['function' => new PatternFunction('match', everyMatch: 'other'), 'use' => PatternUse::Unknown];
        yield 'a use given' => ['function' => new PatternFunction('match', use: PatternUse::Split), 'use' => PatternUse::Split];
    }

    #[Test]
    #[DataProvider('provideUses')]
    public function test_use_says_what_the_call_does_with_its_pattern(PatternFunction $function, PatternUse $use): void
    {
        $this->assertSame($use, $function->use);
        foreach ($function->eachArgument() as $each) {
            $this->assertSame($use, $each->use);
        }
    }

    /**
     * A function the configuration names, or a marker declares, may match,
     * replace or split: what it does with the pattern is unknown.
     */
    #[Test]
    public function test_a_function_the_project_names_is_of_unknown_use(): void
    {
        $configured = PatternFunctionRegistry::native()->withCustomFunctions(['strip#0', 'App\\Text::strip#0']);
        // Two declarations of one function read the union of the
        // parameters they mark.
        $declared = PatternFunctionRegistry::native()->withDeclaredFunctions(['strip#0', 'strip#1', 'App\\Text::strip#0']);

        foreach ([$configured, $declared] as $registry) {
            foreach ([$registry->lookupFunction('strip'), $registry->lookupMethod('App\\Text', 'strip')] as $function) {
                $this->assertInstanceOf(PatternFunction::class, $function);
                $this->assertSame(PatternUse::Unknown, $function->use);
            }
        }
        $this->assertSame([1], $declared->lookupFunction('strip')?->moreArgumentIndexes);
    }

    /**
     * @return iterable<string, array{function: PatternFunction|null, argument: array{int, string}|null}>
     */
    public static function provideReplacements(): iterable
    {
        $registry = PatternFunctionRegistry::defaults();
        yield 'preg_replace' => ['function' => $registry->lookupFunction('preg_replace'), 'argument' => [1, 'replacement']];
        yield 'preg_filter' => ['function' => $registry->lookupFunction('preg_filter'), 'argument' => [1, 'replacement']];
        yield 'composer/pcre' => ['function' => $registry->lookupMethod('Composer\Pcre\Preg', 'replace'), 'argument' => [1, 'replacement']];
        yield 'nette/utils' => ['function' => $registry->lookupMethod('Nette\Utils\Strings', 'replace'), 'argument' => [2, 'replacement']];
        yield 'illuminate/support' => ['function' => $registry->lookupMethod('Illuminate\Support\Str', 'replaceMatches'), 'argument' => [1, 'replace']];
        yield 'a callback' => ['function' => $registry->lookupFunction('preg_replace_callback'), 'argument' => null];
        yield 'preg_split' => ['function' => $registry->lookupFunction('preg_split'), 'argument' => null];
        // Its replacement is a property, which no argument gives.
        yield 'RegexIterator' => ['function' => $registry->lookupConstructor('RegexIterator')?->decidedBy(\RegexIterator::REPLACE), 'argument' => null];
    }

    /**
     * Where the text that replaces the matches is given does not depend on
     * what else is known of the call: a limit, or the mode of an iterator.
     *
     * @param array{int, string}|null $argument
     */
    #[Test]
    #[DataProvider('provideReplacements')]
    public function test_the_replacement_is_where_the_function_takes_it(?PatternFunction $function, ?array $argument): void
    {
        $this->assertInstanceOf(PatternFunction::class, $function);
        $this->assertSame([$argument, $argument], [$function->replacementArgument, $function->bounded()->replacementArgument]);
    }
}
