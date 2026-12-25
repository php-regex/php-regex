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

namespace PHPRegex\Tests\Unit\Packages;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Model\Dfa;
use PHPRegex\Automata\Model\DfaState;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Mcp\ToolCatalog;
use PHPRegex\Mcp\ToolDefinition;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Analysis\LiteralSet;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Exception\FormattingException;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Exception\LexerException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Exception\RegexException;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\Validation\RangeDiff;
use PHPRegex\PHPStan\RegexPatternArgumentRule;
use PHPRegex\PHPStan\RegexPatternRule;
use PHPRegex\Rector\AlphabeticAssertionToClassicRector;
use PHPRegex\Rector\EscapeLiteralBraceRector;
use PHPRegex\Rector\EscapeNulByteRector;
use PHPRegex\Rector\PossessiveRepeatOnceRector;
use PHPRegex\Rector\PregMatchToStringComparisonRector;
use PHPRegex\Rector\PregReplaceToStrReplaceRector;
use PHPRegex\Rector\PregSplitToExplodeRector;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Members of public classes that only the library calls or reads: the
 * parts of a result or an exception the library builds, the plumbing one
 * service hands another, and what the lint keeps on a value it gives an
 * extension point. They say @internal, so a minor release may change them.
 */
final class InternalMembersTest extends TestCase
{
    /**
     * @param class-string $class
     */
    #[Test]
    #[DataProvider('provideInternalMembers')]
    public function test_a_member_only_the_library_calls_says_it_is_internal(string $class, string $method): void
    {
        $docComment = (string) (new \ReflectionMethod($class, $method))->getDocComment();

        $this->assertMatchesRegularExpression('/^\s*\*\s*@internal\b/m', $docComment, $class.'::'.$method.'()');
    }

    /**
     * @param class-string $class
     */
    #[Test]
    #[DataProvider('provideInternalProperties')]
    public function test_a_property_only_the_library_reads_says_it_is_internal(string $class, string $property): void
    {
        $docComment = (string) (new \ReflectionProperty($class, $property))->getDocComment();

        $this->assertMatchesRegularExpression('/^\s*\*\s*@internal\b/m', $docComment, $class.'::$'.$property);
    }

    /**
     * @return iterable<string, array{class: class-string, method: string}>
     */
    public static function provideInternalMembers(): iterable
    {
        $members = [
            PcreEngine::class => ['prepare', 'matchAll'],
            PcreTarget::class => ['cacheKey'],
            // What the lint's project target and a verdict print of the
            // releases judged with older rules.
            RangeDiff::class => ['judgedWith', 'notice'],
            // regex.json and the PHPStan parameters spell the options in
            // camelCase; a caller of the library passes OptimizerOptions.
            OptimizerOptions::class => ['fromCamelCaseArray'],
            LengthRangeCalculator::class => ['followingCalls'],
            FormattingException::class => ['__construct'],
            PatternPrinter::class => ['forFormatting', 'forCompacting', 'refusal', 'resetState', 'flags', 'underFlags', 'scope', 'restoreScope', 'countCapture', 'groupOpening', 'conditionText', 'quotedRunPieces', 'separator', 'opensConstruct', 'escapeString'],
            LiteralSet::class => ['__construct', 'empty', 'fromString', 'concat', 'unite'],
            Dfa::class => ['__construct'],
            DfaState::class => ['__construct', 'packedRanges', 'byteTransitions'],
            // The checks the optimizer and the linter ask of a rewrite, and
            // the key the solver stores a DFA under: the packages that ask
            // them may not reach an internal class of the solver's package.
            LanguageSolver::class => ['matchEquivalentIn', 'runsOfEveryCall', 'readAlike', 'rewritesAlikeInPlace', 'dfaCacheKey'],
            // How the solver searches, and how long for a caller that has to
            // answer in time.
            SolverOptions::class => ['withStrategy', 'strategy', 'withStatesRead', 'statesRead'],
            RegexException::class => ['__construct'],
            InvalidRegexOptionException::class => ['__construct'],
            ParserException::class => ['__construct', 'withContext'],
            LexerException::class => ['__construct', 'withContext'],
            SemanticErrorException::class => ['__construct'],
            ComplexityException::class => ['__construct'],
            TranspileException::class => ['__construct'],
            SampleGenerationException::class => ['__construct'],
            PatternOccurrence::class => ['__construct'],
            // The rules PHPStan builds from extension.neon, and those Rector
            // builds from the rule's class name.
            RegexPatternRule::class => ['__construct'],
            RegexPatternArgumentRule::class => ['__construct'],
            PregMatchToStringComparisonRector::class => ['__construct'],
            PregReplaceToStrReplaceRector::class => ['__construct'],
            PregSplitToExplodeRector::class => ['__construct'],
            EscapeLiteralBraceRector::class => ['__construct'],
            AlphabeticAssertionToClassicRector::class => ['__construct'],
            EscapeNulByteRector::class => ['__construct'],
            PossessiveRepeatOnceRector::class => ['__construct'],
            // Every tool of the catalog is announced read-only: a tool of
            // the application's own is no extension point. The server empties
            // what the catalog keeps after each call.
            ToolCatalog::class => ['with', 'forget'],
            ToolDefinition::class => ['__construct'],
        ];

        foreach ($members as $class => $methods) {
            foreach ($methods as $method) {
                yield substr($class, (int) strrpos($class, '\\') + 1).'::'.$method => ['class' => $class, 'method' => $method];
            }
        }
    }

    /**
     * @return iterable<string, array{class: class-string, property: string}>
     */
    public static function provideInternalProperties(): iterable
    {
        $members = [
            // An extractor of your own reads $pattern, $file, $line, $column
            // and $source; the rest is what the lint keeps of the files it
            // reads.
            PatternOccurrence::class => ['displayPattern', 'location', 'isIgnored', 'fileOffset', 'unread', 'parserFallback', 'ignores', 'guard', 'targets', 'argumentOffset', 'argumentLength', 'state', 'expression', 'variant', 'everyMatch', 'everyMatchElsewhere'],
        ];

        foreach ($members as $class => $properties) {
            foreach ($properties as $property) {
                yield substr($class, (int) strrpos($class, '\\') + 1).'::$'.$property => ['class' => $class, 'property' => $property];
            }
        }
    }
}
