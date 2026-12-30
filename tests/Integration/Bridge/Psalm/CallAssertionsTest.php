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

namespace PHPRegex\Tests\Integration\Bridge\Psalm;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPRegex\Psalm\CallAssertions;
use PHPRegex\Psalm\PsalmInternals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Storage\Possibilities;

/**
 * A call on the left of a && or a || says nothing of a variable the right
 * operand writes: the plugin reads the operands before Psalm does, each of
 * them once, and a call that is to say nothing asserts nothing.
 */
final class CallAssertionsTest extends TestCase
{
    /**
     * The left call writes $m. Where the right operand writes $m too, or
     * may write any variable, the call asserts nothing of it; a function
     * written in the right operand writes its own $m, unless it is a
     * closure that takes the variable by reference.
     */
    #[Test]
    #[DataProvider('provideRightOperands')]
    public function test_call_assertions_say_nothing_of_matches_the_right_operand_may_write(string $right, bool $silent): void
    {
        $analyzer = self::analyzer();
        $condition = self::condition("preg_match('/(x)/', \$s, \$m) && ".$right);
        $call = $condition->left;
        $this->assertInstanceOf(FuncCall::class, $call);

        CallAssertions::mark($condition, $analyzer, null);

        // False where the call is to say nothing of its third argument, $m.
        $this->assertSame(!$silent, CallAssertions::assertOnResult($analyzer, null, $call, [new Possibilities(2, [new Truthy()])], []));
    }

    /**
     * @return iterable<string, array{right: string, silent: bool}>
     */
    public static function provideRightOperands(): iterable
    {
        yield 'an assignment to $m' => ['right' => '($m = [$t])', 'silent' => true];
        yield 'an assignment to an element of $m' => ['right' => '($m[1] = $t)', 'silent' => true];
        yield 'an assignment to another variable' => ['right' => '($n = [$t])', 'silent' => false];
        yield 'a preg_match() call writing $m' => ['right' => "preg_match('/(a)/', \$t, \$m)", 'silent' => true];
        yield 'a preg_match() call writing another variable' => ['right' => "preg_match('/(a)/', \$t, \$n)", 'silent' => false];
        yield 'a call that reads $m' => ['right' => "compact('m')", 'silent' => false];
        yield 'extract()' => ['right' => "extract(['m' => [\$t]])", 'silent' => true];
        yield 'extract(), fully qualified and in capitals' => ['right' => "\\EXTRACT(['m' => [\$t]])", 'silent' => true];
        yield 'eval' => ['right' => "eval('return true;')", 'silent' => true];
        yield 'an include' => ['right' => '(include $t)', 'silent' => true];
        yield 'a require_once' => ['right' => '(require_once $t)', 'silent' => true];
        yield 'an assignment to a variable variable' => ['right' => '($$t = [$t])', 'silent' => true];
        yield 'an assignment to an element of a variable variable' => ['right' => '($$t[0] = $t)', 'silent' => true];
        yield 'an increment of a variable variable' => ['right' => '++$$t', 'silent' => true];
        yield 'an assignment to an element of another variable, by a key that is a call' => ['right' => '($n[strlen($t)] = $t)', 'silent' => false];
        yield 'an arrow function writing its own $m' => ['right' => "array_filter([\$t], static fn (string \$u): bool => (bool) preg_match('/(a)/', \$u, \$m))", 'silent' => false];
        yield 'a closure assigning its own $m' => ['right' => "array_filter([\$t], static function (string \$u): bool { \$m = \$u; return '' !== \$m; })", 'silent' => false];
        yield 'a closure calling extract() on its own variables' => ['right' => "array_filter([\$t], static function (string \$u): bool { return 0 < extract(['m' => \$u]); })", 'silent' => false];
        yield 'a closure taking $m by reference' => ['right' => '(static function () use (&$m, $t): bool { $m = [$t]; return true; })()', 'silent' => true];
        yield 'a closure taking another variable by reference' => ['right' => '(static function () use (&$n, $t): bool { $n = [$t]; return true; })()', 'silent' => false];
        yield 'a closure taking $m by value' => ['right' => '(static function () use ($m, $t): bool { $m = [$t]; return true; })()', 'silent' => false];
        yield 'an anonymous class whose method assigns its own $m' => ['right' => '(new class { public function fill(string $t): bool { $m = [$t]; return true; } })->fill($t)', 'silent' => false];
        yield 'an anonymous class constructed with an assignment to $m' => ['right' => '(new class($m = [$t]) { public function __construct(public array $m) {} })->m', 'silent' => true];
    }

    /**
     * A call written inside a function of the left operand is no call of
     * the condition: its $m is the function's, and it keeps what it asserts
     * of it, whatever the right operand writes.
     */
    #[Test]
    public function test_call_assertions_leave_a_call_inside_a_function_of_the_left_operand(): void
    {
        $analyzer = self::analyzer();
        $condition = self::condition("array_filter([\$s], static fn (string \$u): bool => (bool) preg_match('/(x)/', \$u, \$m)) && preg_match('/(a)/', \$t, \$m)");
        $call = (new NodeFinder())->findFirst($condition->left, static fn (Node $node): bool => $node instanceof FuncCall && $node->name instanceof Name && 'preg_match' === $node->name->toString());
        $this->assertInstanceOf(FuncCall::class, $call);

        CallAssertions::mark($condition, $analyzer, null);

        $this->assertTrue(CallAssertions::assertOnResult($analyzer, null, $call, [new Possibilities(2, [new Truthy()])], []));
    }

    /**
     * Each call writes its third argument. Whatever the shape of the
     * condition, a call says nothing of it where an operand that runs after
     * the call, in an operation the call stands on the left of, writes it
     * again.
     *
     * @param list<bool> $silent whether each call, in the order of the source, says nothing of its third argument
     */
    #[Test]
    #[DataProvider('provideConditionsOfSeveralCalls')]
    public function test_call_assertions_say_nothing_of_matches_a_later_operand_writes(string $condition, array $silent): void
    {
        $finder = new NodeFinder();

        // The outermost operation first, as Psalm reaches them in a condition; then the innermost first, as it reaches a && of the condition of a loop before the || it stands in.
        foreach (['the outermost first' => false, 'the innermost first' => true] as $order => $reversed) {
            $analyzer = self::analyzer();
            $root = self::condition($condition);
            $operations = $finder->find($root, static fn (Node $node): bool => $node instanceof BooleanAnd || $node instanceof BooleanOr || $node instanceof LogicalAnd || $node instanceof LogicalOr);
            foreach ($reversed ? array_reverse($operations) : $operations as $operation) {
                $this->assertInstanceOf(BinaryOp::class, $operation);
                CallAssertions::mark($operation, $analyzer, null);
            }

            $calls = $finder->findInstanceOf($root, FuncCall::class);
            usort($calls, static fn (FuncCall $one, FuncCall $other): int => $one->getStartFilePos() <=> $other->getStartFilePos());

            $this->assertSame($silent, array_map(static fn (FuncCall $call): bool => !CallAssertions::assertOnResult($analyzer, null, $call, [new Possibilities(2, [new Truthy()])], []), $calls), $order);
        }
    }

    /**
     * @return iterable<string, array{condition: string, silent: list<bool>}>
     */
    public static function provideConditionsOfSeveralCalls(): iterable
    {
        yield 'three calls writing $m' => [
            'condition' => "preg_match('/(x)/', \$s, \$m) && preg_match('/(a)/', \$t, \$m) && preg_match('/(b)/', \$u, \$m)",
            'silent' => [true, true, false],
        ];
        yield 'the call between writes another variable' => [
            'condition' => "preg_match('/(x)/', \$s, \$m) && preg_match('/(a)/', \$t, \$n) && preg_match('/(b)/', \$u, \$m)",
            'silent' => [true, false, false],
        ];
        yield 'the right operand is a || whose second call writes $m' => [
            'condition' => "preg_match('/(x)/', \$s, \$m) && (preg_match('/(a)/', \$t, \$n) || preg_match('/(b)/', \$u, \$m))",
            'silent' => [true, false, false],
        ];
        yield 'the left operand is a || whose second call writes what the right operand writes' => [
            'condition' => "(preg_match('/(x)/', \$s, \$m) || preg_match('/(a)/', \$t, \$n)) && preg_match('/(b)/', \$u, \$n)",
            'silent' => [false, true, false],
        ];
        yield 'a || whose right operand is a &&' => [
            'condition' => "preg_match('/(x)/', \$s, \$m) || preg_match('/(a)/', \$t, \$m) && preg_match('/(b)/', \$u, \$n)",
            'silent' => [true, false, false],
        ];
        yield 'a negated && on the left' => [
            'condition' => "!(preg_match('/(x)/', \$s, \$m) && preg_match('/(a)/', \$t, \$n)) && preg_match('/(b)/', \$u, \$m)",
            'silent' => [true, false, false],
        ];
        yield 'a negated && on the left, whose calls write the same variable' => [
            'condition' => "!(preg_match('/(x)/', \$s, \$m) && preg_match('/(a)/', \$t, \$m)) && preg_match('/(b)/', \$u, \$n)",
            'silent' => [true, false, false],
        ];
        yield 'and and or' => [
            'condition' => "preg_match('/(x)/', \$s, \$m) and preg_match('/(a)/', \$t, \$m) or preg_match('/(b)/', \$u, \$m)",
            'silent' => [true, true, false],
        ];
        yield 'a ternary on the right, one of whose calls writes $m' => [
            'condition' => "preg_match('/(x)/', \$s, \$m) && ('' === \$t ? preg_match('/(a)/', \$t, \$n) : preg_match('/(b)/', \$u, \$m))",
            'silent' => [true, false, false],
        ];
        yield 'four calls, the last two in parentheses' => [
            'condition' => "preg_match('/(x)/', \$s, \$m) && preg_match('/(a)/', \$t, \$n) && (preg_match('/(b)/', \$u, \$n) || preg_match('/(c)/', \$u, \$m))",
            'silent' => [true, true, false, false],
        ];
        yield 'no call writes what another one wrote' => [
            'condition' => "preg_match('/(x)/', \$s, \$m) && preg_match('/(a)/', \$t, \$n) && preg_match('/(b)/', \$u, \$o)",
            'silent' => [false, false, false],
        ];
    }

    /**
     * A chain of preg_match() calls joined by && is one tree of n - 1
     * operations, the left operand of each the chain before it. Psalm asks
     * for each of them before it reads its operands, more than once: the
     * whole chain is read on the first, each node once, and never again.
     */
    #[Test]
    #[DataProvider('provideChainLengths')]
    public function test_call_assertions_read_each_node_of_a_chain_once(int $calls): void
    {
        $analyzer = self::analyzer();
        $operands = [];
        for ($i = 0; $i < $calls; $i++) {
            $operands[] = \sprintf("preg_match('/(x)(y%d)?/', \$s, \$m)", $i);
        }

        $condition = self::condition(implode(' && ', $operands));
        $finder = new NodeFinder();
        $operations = $finder->findInstanceOf($condition, BooleanAnd::class);
        $this->assertCount($calls - 1, $operations);
        $this->assertSame($condition, $operations[0]);

        $read = 0;
        // The outermost first, as Psalm reaches them, and each three times, as it asks on a condition.
        foreach ($operations as $operation) {
            $read += CallAssertions::mark($operation, $analyzer, null) + CallAssertions::mark($operation, $analyzer, null) + CallAssertions::mark($operation, $analyzer, null);
        }

        $this->assertSame(\count($finder->find($condition, static fn (Node $node): bool => true)), $read);

        // Every call but the last has one after it that writes $m again.
        $silent = 0;
        foreach ($finder->findInstanceOf($condition, FuncCall::class) as $call) {
            $silent += (int) !CallAssertions::assertOnResult($analyzer, null, $call, [new Possibilities(2, [new Truthy()])], []);
        }

        $this->assertSame($calls - 1, $silent);
    }

    /**
     * @return iterable<string, array{calls: int}>
     */
    public static function provideChainLengths(): iterable
    {
        yield '40 calls' => ['calls' => 40];
        yield '160 calls' => ['calls' => 160];
    }

    /**
     * Psalm analyses a method of a trait once for each class that uses it,
     * over the same nodes, and self::$m names another property in each: a
     * condition read for one class is read again for the next, and once
     * for each.
     */
    #[Test]
    public function test_call_assertions_read_a_condition_again_for_another_class(): void
    {
        $analyzer = self::analyzer();
        $condition = self::condition("preg_match('/(x)/', \$s, self::\$m) && preg_match('/(a)/', \$t, self::\$m)");
        $call = $condition->left;
        $this->assertInstanceOf(FuncCall::class, $call);

        $read = [];
        foreach (['App\First', 'App\Second'] as $class) {
            $read[$class] = [CallAssertions::mark($condition, $analyzer, $class), CallAssertions::mark($condition, $analyzer, $class)];

            // The right call writes the property of that class again: the left one says nothing of it.
            $this->assertFalse(CallAssertions::assertOnResult($analyzer, $class, $call, [new Possibilities(2, [new Truthy()])], []), $class);
        }

        $nodes = \count((new NodeFinder())->find($condition, static fn (Node $node): bool => true));
        $this->assertSame(['App\First' => [$nodes, 0], 'App\Second' => [$nodes, 0]], $read);
    }

    /**
     * preg_match(...) is the function, not a call: it has no argument, and
     * the plugin drops nothing of it where it is compared.
     */
    #[Test]
    #[DataProvider('provideFirstClassCallables')]
    public function test_call_assertions_drop_nothing_of_a_first_class_callable(string $callable): void
    {
        $analyzer = self::analyzer();
        $comparison = self::condition('$matcher === '.$callable);
        $call = (new NodeFinder())->findFirstInstanceOf($comparison, FuncCall::class);
        $this->assertInstanceOf(FuncCall::class, $call);

        $cached = [['$m' => [[new Truthy()]]]];
        PsalmInternals::cacheAssertions($analyzer, $call, $cached);

        CallAssertions::dropAssertions($comparison, $analyzer, null);

        $this->assertSame($cached, PsalmInternals::cachedAssertions($analyzer, $call));
    }

    /**
     * @return iterable<string, array{callable: string}>
     */
    public static function provideFirstClassCallables(): iterable
    {
        yield 'preg_match(...)' => ['callable' => 'preg_match(...)'];
        yield 'preg_match(...), silenced' => ['callable' => '@preg_match(...)'];
        yield 'preg_match_all(...)' => ['callable' => 'preg_match_all(...)'];
    }

    private static function condition(string $code): BinaryOp
    {
        $statements = (new ParserFactory())->createForHostVersion()->parse('<?php '.$code.';') ?? [];
        $statement = $statements[0] ?? null;
        self::assertInstanceOf(Expression::class, $statement);
        self::assertInstanceOf(BinaryOp::class, $statement->expr);

        return $statement->expr;
    }

    private static function analyzer(): StatementsAnalyzer
    {
        PsalmTypes::codebase();
        $file = new FileAnalyzer(ProjectAnalyzer::getInstance(), __FILE__, basename(__FILE__));
        $constructor = (new \ReflectionClass(StatementsAnalyzer::class))->getConstructor();
        self::assertNotNull($constructor);

        // Psalm 7 adds whether the statements are the file's own scope.
        return (new \ReflectionClass(StatementsAnalyzer::class))->newInstanceArgs(\array_slice([$file, new NodeDataProvider(), true], 0, $constructor->getNumberOfParameters()));
    }
}
