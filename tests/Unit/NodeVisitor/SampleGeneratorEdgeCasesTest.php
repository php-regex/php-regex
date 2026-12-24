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

namespace PHPRegex\Tests\Unit\NodeVisitor;

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\PreparedPattern;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharLiteralType;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\NodeVisitorInterface;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\VersionCondition;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SampleGeneratorEdgeCasesTest extends TestCase
{
    use PhpUnitForwardCompat;

    #[Test]
    public function test_range_fallbacks_for_non_literal_nodes(): void
    {
        $generator = new SampleGenerator();
        $range = new RangeNode(new CharTypeNode('d', 0, 0), new LiteralNode('z', 0, 0), 0, 0);

        $result = $range->accept($generator);

        $this->assertNotSame('', $result);
    }

    #[Test]
    public function test_range_ord_fallback_returns_start_value(): void
    {
        $generator = new SampleGenerator();
        $range = new RangeNode(new LiteralNode('z', 0, 0), new LiteralNode('a', 0, 0), 0, 0);

        $result = $range->accept($generator);

        $this->assertSame('z', $result);
    }

    #[Test]
    public function test_backref_returns_captured_values(): void
    {
        $generator = new SampleGenerator();
        $ref = new \ReflectionClass($generator);
        $captures = $ref->getProperty('captures');
        $captures->setValue($generator, [1 => 'match1', 'name' => 'named']);

        $numeric = (new BackrefNode('1', 0, 0))->accept($generator);
        $named = (new BackrefNode('name', 0, 0))->accept($generator);

        $this->assertSame('match1', $numeric);
        $this->assertSame('named', $named);
    }

    #[Test]
    public function test_range_with_empty_start_returns_single_character(): void
    {
        $generator = new SampleGenerator();
        $range = new RangeNode(new LiteralNode('', 0, 0), new LiteralNode('a', 0, 0), 0, 0);

        $result = $range->accept($generator);

        $this->assertSame(1, \strlen($result));
    }

    #[Test]
    public function test_control_char_handles_out_of_range_and_valid_values(): void
    {
        $generator = new SampleGenerator();

        $this->assertSame('?', (new ControlCharNode('A', 0x1FF, 0, 0))->accept($generator));
        $this->assertSame('A', (new ControlCharNode('A', 0x41, 0, 0))->accept($generator));
    }

    #[Test]
    public function test_char_literal_out_of_range_returns_question(): void
    {
        $generator = new SampleGenerator();
        $result = (new CharLiteralNode('\\x{110000}', 0x110000, CharLiteralType::Unicode, 0, 0))->accept($generator);

        $this->assertSame('?', $result);
    }

    /**
     * Oracle: a surrogate is no character, mb_chr() gives none for it.
     */
    #[Test]
    public function test_char_literal_of_a_surrogate_returns_question(): void
    {
        $this->assertFalse(mb_chr(0xD800, 'UTF-8'));

        $result = (new CharLiteralNode('\\x{D800}', 0xD800, CharLiteralType::Unicode, 0, 0))->accept(new SampleGenerator());

        $this->assertSame('?', $result);
    }

    /**
     * A set is asked of the engine as the pattern writes it. One that
     * refuses to be written with an exception of the library, in a tree
     * built by hand, is asked nothing: a negated one gives the character
     * it always gave, and one beside a word boundary keeps the character
     * it drew.
     */
    #[Test]
    public function test_a_set_that_cannot_be_written_keeps_what_it_drew(): void
    {
        $unwritten = new class implements NodeInterface {
            public function accept(NodeVisitorInterface $visitor): string
            {
                if ($visitor instanceof SampleGenerator) {
                    return '-';
                }

                throw new SampleGenerationException('This node is not written.');
            }

            public function getStartPosition(): int
            {
                return 0;
            }

            public function getEndPosition(): int
            {
                return 0;
            }

            public function getChildren(): array
            {
                return [];
            }
        };

        $negated = new RegexNode(new CharClassNode($unwritten, true, 0, 0), '', '/', 0, 0);
        $this->assertSame('!', $negated->accept(new SampleGenerator(seed: 1)));

        // "-\b[...]": a word character is asked of the set, which drew none.
        $afterBoundary = new SequenceNode([new LiteralNode('-', 0, 1), new AssertionNode('b', 1, 3), new CharClassNode($unwritten, false, 3, 6)], 0, 6);
        $this->assertSame('--', (new RegexNode($afterBoundary, '', '/', 0, 6))->accept(new SampleGenerator(seed: 1)));

        // "[...]\b-": the set would end with a word character, and drew none.
        $beforeBoundary = new SequenceNode([new CharClassNode($unwritten, false, 0, 3), new AssertionNode('b', 3, 5), new LiteralNode('-', 5, 6)], 0, 6);
        $this->assertSame('--', (new RegexNode($beforeBoundary, '', '/', 0, 6))->accept(new SampleGenerator(seed: 1)));
    }

    /**
     * Any other failure of a node is no set that cannot be written: it is
     * a fault of the tree, and is told as it is.
     */
    #[Test]
    public function test_a_node_that_fails_otherwise_is_not_read_as_unwritten(): void
    {
        $broken = new class implements NodeInterface {
            public function accept(NodeVisitorInterface $visitor): string
            {
                if ($visitor instanceof SampleGenerator) {
                    return '-';
                }

                throw new \LogicException('This node is broken.');
            }

            public function getStartPosition(): int
            {
                return 0;
            }

            public function getEndPosition(): int
            {
                return 0;
            }

            public function getChildren(): array
            {
                return [];
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('This node is broken.');

        (new RegexNode(new CharClassNode($broken, true, 0, 0), '', '/', 0, 0))->accept(new SampleGenerator(seed: 1));
    }

    #[Test]
    public function test_subroutine_recursion_depth_returns_empty(): void
    {
        $generator = new SampleGenerator();
        $maxDepth = (new \ReflectionClass(SampleGenerator::class))->getConstant('MAX_RECURSION_DEPTH');

        $this->setPrivate($generator, 'recursionDepth', $maxDepth);
        $this->setPrivate($generator, 'pattern', new PreparedPattern(new RegexNode(new LiteralNode('a', 0, 0), '', '/', 0, 0)));

        $result = (new SubroutineNode('1', '1', 0, 0))->accept($generator);

        $this->assertSame('', $result);
    }

    #[Test]
    public function test_subroutine_unresolved_reference_throws(): void
    {
        $generator = new SampleGenerator();
        $this->setPrivate($generator, 'pattern', new PreparedPattern(new RegexNode(new LiteralNode('a', 0, 0), '', '/', 0, 0)));

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('Sample generation for subroutines is not supported.');

        (new SubroutineNode('99', '99', 0, 0))->accept($generator);
    }

    #[Test]
    public function test_define_limit_match_and_callout_return_empty(): void
    {
        $generator = new SampleGenerator();

        $this->assertSame('', (new DefineNode(new LiteralNode('a', 0, 0), 0, 0))->accept($generator));
        $this->assertSame('', (new LimitMatchNode(10, 0, 0))->accept($generator));
        $this->assertSame('', (new CalloutNode('callout', true, 0, 0))->accept($generator));
        $this->assertSame('', (new PcreVerbNode('FAIL', 0, 0))->accept($generator));
    }

    #[Test]
    public function test_parse_quantifier_range_adjusts_when_max_less_than_min(): void
    {
        $generator = new SampleGenerator();

        $range = $this->invokePrivate($generator, 'parseQuantifierRange', [new QuantifierNode(new LiteralNode('a', 0, 1), '{5,2}', QuantifierType::Greedy, 0, 1)]);

        $this->assertSame([5, 5], $range);
    }

    #[Test]
    public function test_random_int_falls_back_on_exception(): void
    {
        $generator = new SampleGenerator();

        // No draw spans more than 2^32 values: the twister refuses, and the
        // lower bound is taken.
        $value = $this->invokePrivate($generator, 'randomInt', [5, \PHP_INT_MAX]);

        $this->assertSame(5, $value);
    }

    #[Test]
    public function test_apply_lookaround_hints_skips_empty_prefix_suffix(): void
    {
        $generator = new SampleGenerator();
        $this->setPrivate($generator, 'requiredPrefixes', ['', 'pre']);
        $this->setPrivate($generator, 'requiredSuffixes', ['', 'suf']);

        $result = $this->invokePrivate($generator, 'applyLookaroundHints', ['value']);

        $this->assertSame('prevaluesuf', $result);
    }

    #[Test]
    public function test_is_condition_satisfied_branches(): void
    {

        // A lookaround may hold or not, depending on the text around the
        // sample: over enough tries, both branches are taken.
        $negative = new GroupNode(new LiteralNode('a', 0, 0), GroupType::LookaheadNegative, null, null, 0, 0);
        $positive = new GroupNode(new LiteralNode('a', 0, 0), GroupType::LookaheadPositive, null, null, 0, 0);
        $generator = new SampleGenerator(seed: 7);
        $taken = ['negative' => [], 'positive' => []];
        for ($try = 0; $try < 32; $try++) {
            foreach (['negative' => $negative, 'positive' => $positive] as $kind => $condition) {
                $satisfied = $this->invokePrivate($generator, 'isConditionSatisfied', [$condition]);
                $this->assertIsBool($satisfied);
                $taken[$kind][$satisfied ? 'yes' : 'no'] = true;
            }
        }
        $this->assertCount(2, $taken['negative']);
        $this->assertCount(2, $taken['positive']);

        $nonLookaround = new GroupNode(new LiteralNode('a', 0, 0), GroupType::NonCapturing, null, null, 0, 0);
        $this->assertTrue($this->invokePrivate($generator, 'isConditionSatisfied', [$nonLookaround]));

        $assertion = new AssertionNode('A', 0, 0);
        $this->assertTrue($this->invokePrivate($generator, 'isConditionSatisfied', [$assertion]));

        $fallback = $this->invokePrivate($generator, 'isConditionSatisfied', [new LiteralNode('b', 0, 0)]);
        $this->assertIsBool($fallback);
    }

    #[Test]
    public function test_a_version_condition_is_judged_as_each_release_reads_it(): void
    {
        // pcre2test: before 10.47 a one-digit minor counts tens ("10.5" is
        // 10.50, "10.4" is 10.40); from 10.47 it is read whole.
        $holds = static fn (string $operator, string $version, int $major, int $minor): bool => true === VersionCondition::holdsOn($operator, $version, new PcreTarget(\PHP_VERSION_ID, $major.'.'.$minor));

        $this->assertFalse($holds('>=', '10.5', 10, 42));
        $this->assertFalse($holds('>=', '10.5', 10, 46));
        $this->assertTrue($holds('>=', '10.5', 10, 47));
        $this->assertTrue($holds('>=', '10.5', 10, 49));
        $this->assertTrue($holds('>=', '10.05', 10, 42));
        $this->assertTrue($holds('=', '10.4', 10, 40));
        $this->assertFalse($holds('=', '10.4', 10, 47));
        $this->assertTrue($holds('>=', '9.99', 10, 40));
        $this->assertFalse($holds('>=', '11', 10, 49));

        // A sample follows the branch the running engine takes.
        $pattern = '/^(?(VERSION>=10.5)yes|no)$/';
        $this->assertSame(1, preg_match($pattern, (new SampleGenerator())->generate($pattern)));
        $this->assertSame(preg_match($pattern, 'yes') ? 'yes' : 'no', RegexParser::create()->parse($pattern)->accept(new SampleGenerator()));
    }

    #[Test]
    public function test_a_condition_on_a_group_asks_whether_it_captured(): void
    {
        $generator = new SampleGenerator();
        $this->setPrivate($generator, 'captures', [2 => 'value', 'name' => 'named']);

        $this->assertTrue($this->invokePrivate($generator, 'isConditionSatisfied', [new BackrefNode('name', 0, 0)]));
        $this->assertTrue($this->invokePrivate($generator, 'isConditionSatisfied', [new BackrefNode('\\2', 0, 0)]));
        $this->assertFalse($this->invokePrivate($generator, 'isConditionSatisfied', [new BackrefNode('missing', 0, 0)]));
    }

    #[Test]
    public function test_collect_groups_handles_define(): void
    {
        $group = new GroupNode(new LiteralNode('a', 0, 0), GroupType::Capturing, null, null, 0, 0);
        $define = new DefineNode($group, 0, 0);

        $map = (new PreparedPattern(new RegexNode($define, '', '/', 0, 0)))->groupsByNumber;
        $this->assertNotEmpty($map);
    }

    #[Test]
    public function test_resolve_subroutine_target_reference_cases(): void
    {
        // "(?-1)(x)(a)(b)(?-1)": a relative call counts the groups opened before it.
        $callBefore = new SubroutineNode('-1', '-1', 0, 0);
        $callAfter = new SubroutineNode('-1', '-1', 9, 13);
        $groupFirst = new GroupNode(new LiteralNode('x', 1, 2), GroupType::Capturing, null, null, 0, 3);
        $groupOne = new GroupNode(new LiteralNode('a', 4, 5), GroupType::Capturing, null, null, 3, 6);
        $groupThree = new GroupNode(new LiteralNode('b', 7, 8), GroupType::Capturing, null, null, 6, 9);
        $root = new SequenceNode([$callBefore, $groupFirst, $groupOne, $groupThree, $callAfter], 0, 13);
        $pattern = new PreparedPattern(new RegexNode($root, '', '/', 0, 13));

        $numeric = $pattern->called(new SubroutineNode('2', '2', 9, 13));
        $this->assertSame($groupOne, $numeric);

        $negative = $pattern->called($callAfter);
        $this->assertSame($groupThree, $negative);

        $nullNegative = $pattern->called($callBefore);
        $this->assertNull($nullNegative);

        $rootReturn = $pattern->called(new SubroutineNode('R', 'R', 0, 0));
        $this->assertSame($root, $rootReturn);
    }

    /**
     * @param array<int, mixed> $args
     */
    private function invokePrivate(object $target, string $method, array $args = []): mixed
    {
        $ref = new \ReflectionClass($target);
        $refMethod = $ref->getMethod($method);

        return $refMethod->invokeArgs($target, $args);
    }

    private function setPrivate(object $target, string $property, mixed $value): void
    {
        $ref = new \ReflectionProperty($target, $property);
        $ref->setValue($target, $value);
    }
}
