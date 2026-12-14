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
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPRegex\Psalm\CallAssertions;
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
 * operand writes: the plugin reads the operands before Psalm does, and a
 * call that is to say nothing asserts nothing.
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
