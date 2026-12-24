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

use Composer\InstalledVersions;
use Composer\Semver\VersionParser;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PHPRegex\Psalm\CallAssertions;
use PHPRegex\Psalm\CallbackParameters;
use PHPRegex\Psalm\PsalmInternals;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psalm\Context;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Provider\FunctionParamsProvider;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\StatementsSource;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Storage\Possibilities;

/**
 * Psalm keeps its internal classes from one minor release to the next only
 * as far as its own code needs: the plugin reaches them through one class,
 * behind one check, so a release that moves one leaves every call to
 * Psalm's stubs instead of failing the run.
 */
final class PsalmInternalsTest extends TestCase
{
    protected function tearDown(): void
    {
        self::forceAvailable(null);
    }

    #[Test]
    public function test_psalm_internals_are_reached_only_through_one_class(): void
    {
        $found = [];
        foreach (glob(\dirname(__DIR__, 4).'/src/Psalm/*.php') ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'Psalm\Internal\\')) {
                $found[] = basename($file);
            }
        }

        $this->assertSame(['PsalmInternals.php'], $found);
    }

    #[Test]
    public function test_psalm_internals_are_available_on_the_installed_psalm(): void
    {
        $this->assertTrue(PsalmInternals::available());
    }

    /**
     * Psalm 6 reads a nested assertion where the condition it stands for is
     * false as it stands, as where the condition is true; 7.2 and later
     * negate it there.
     */
    #[Test]
    public function test_psalm_internals_negate_nested_assertions_from_psalm_7_2_on(): void
    {
        $this->assertSame(InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.2'), PsalmInternals::negatesNestedAssertions());
    }

    /**
     * Psalm 7.30 and later read the condition of a call that asserts
     * something where it is false from the call's assertions alone, ahead
     * of their cache of assertions and of their own reading of the call.
     */
    #[Test]
    public function test_psalm_internals_read_a_call_from_its_assertions_alone_from_psalm_7_30_on(): void
    {
        $this->assertSame(PsalmRun::readsTheConditionOfACallFromItsAssertions(), PsalmInternals::readsCallAssertionsAlone());
    }

    /**
     * Psalm 7 hands a plugin a view of the analyser's node data, not the
     * node data itself: an assertion set on the view would be lost. The
     * assertion is set on the node data the analyser reads.
     */
    #[Test]
    public function test_psalm_internals_assert_sets_both_sides_on_the_analysers_node_data(): void
    {
        $analyzer = self::analyzer();
        $call = self::call();
        $ifTrue = [new Possibilities(0, [new Truthy()])];

        $this->assertTrue(PsalmInternals::assert($analyzer, $call, $ifTrue, []));
        $this->assertSame($ifTrue, $analyzer->node_data->getIfTrueAssertions($call));
        $this->assertSame([], $analyzer->node_data->getIfFalseAssertions($call));
    }

    #[Test]
    public function test_psalm_internals_assert_without_false_side_leaves_it_unset(): void
    {
        $analyzer = self::analyzer();
        $call = self::call();

        $this->assertTrue(PsalmInternals::assert($analyzer, $call, [], null));
        $this->assertSame([], $analyzer->node_data->getIfTrueAssertions($call));
        $this->assertNull($analyzer->node_data->getIfFalseAssertions($call));
    }

    #[Test]
    public function test_psalm_internals_leave_a_source_psalm_does_not_analyse(): void
    {
        $source = $this->createStub(StatementsSource::class);

        $this->assertFalse(PsalmInternals::assert($source, self::call(), [], []));
        $this->assertFalse(PsalmInternals::analyse(new String_('/a/'), $source, new Context()));
        $this->assertTrue(PsalmInternals::functionExists($source, 'preg_match'));
        $this->assertNull(PsalmInternals::parameters($source, 'preg_replace_callback'));
        $this->assertNull(PsalmInternals::scrapedAssertions($source, self::call(), null));
        $this->assertNull(PsalmInternals::cachedAssertions($source, self::call()));
        // Nothing to write to: the call is not even reached.
        PsalmInternals::cacheAssertions($source, self::call(), [['$m' => [[new Truthy()]]]]);
    }

    #[Test]
    public function test_psalm_internals_moved_leave_every_call_to_the_stubs(): void
    {
        self::forceAvailable(false);
        $analyzer = self::analyzer();
        $call = self::call();
        $source = $this->createStub(StatementsSource::class);

        $this->assertFalse(PsalmInternals::available());
        $this->assertFalse(PsalmInternals::assert($analyzer, $call, [], []));
        $this->assertNull($analyzer->node_data->getIfTrueAssertions($call));
        $this->assertFalse(PsalmInternals::analyse(new String_('/a/'), $source, new Context()));
        $this->assertTrue(PsalmInternals::functionExists($source, 'preg_match'));
        $this->assertNull(PsalmInternals::parameters($source, 'preg_replace_callback'));
        $this->assertNull(PsalmInternals::variableId(new Variable('m'), null, null));
        $this->assertNull(PsalmInternals::scrapedAssertions($analyzer, $call, null));
        PsalmInternals::cacheAssertions($analyzer, $call, [['$m' => [[new Truthy()]]]]);
        $this->assertNull($analyzer->node_data->getAssertions($call));
        $analyzer->node_data->setAssertions($call, [['$m' => [[new Truthy()]]]]);
        $this->assertNull(PsalmInternals::cachedAssertions($analyzer, $call));
    }

    /**
     * A call the plugin types asserts nothing once the internals moved, and
     * tells its caller so: what goes with the assertion, as the type
     * $matches has past a loop, is written only where one was set.
     */
    #[Test]
    public function test_psalm_internals_moved_leave_a_typed_call_asserting_nothing(): void
    {
        $analyzer = self::analyzer();
        $call = new FuncCall(new Name('preg_match'), [new Arg(new String_('/(x)/')), new Arg(new Variable('s')), new Arg(new Variable('m'))]);
        $holds = [new Possibilities(2, [new Truthy()])];

        self::forceAvailable(false);
        $this->assertFalse(CallAssertions::assertOnMatch($analyzer, null, $call, $holds, $holds));
        $this->assertFalse(CallAssertions::assertOnResult($analyzer, null, $call, $holds, $holds));

        self::forceAvailable(null);
        $this->assertTrue(CallAssertions::assertOnResult($analyzer, null, $call, $holds, $holds));
    }

    /**
     * Psalm keeps the first parameters a provider gives for a call, and
     * from 7.7 on types the callback of preg_replace_callback() itself,
     * with a provider it registers before any plugin: the plugin's is
     * moved ahead of it. Psalm's own still answers the calls the plugin
     * leaves to it. Every provider shares its handlers up to 7.49; from 7.50
     * on each has its own, and the codebase's is the one Psalm asks.
     */
    #[Test]
    public function test_psalm_internals_ask_the_plugin_first_for_the_callback_parameters(): void
    {
        $handlers = new \ReflectionProperty(FunctionParamsProvider::class, 'handlers');
        $provider = PsalmTypes::codebase()->functions->params_provider;
        $kept = $handlers->getValue($provider);

        try {
            // Psalm's alone: another run may have left the plugin's in the
            // handlers the providers share.
            $handlers->setValue($provider, $handlers->getValue(new FunctionParamsProvider()));
            $psalm = \count(self::handlersOf($handlers, $provider));
            $provider->registerClass(CallbackParameters::class);

            $this->assertTrue(PsalmInternals::askFirst('preg_replace_callback', CallbackParameters::class));
            $askedFor = array_map(static fn (\Closure $handler): ?string => (new \ReflectionFunction($handler))->getClosureScopeClass()?->getName(), self::handlersOf($handlers, $provider));
            $this->assertSame(CallbackParameters::class, $askedFor[0] ?? null);
            $this->assertCount($psalm + 1, $askedFor);
            $this->assertSame($psalm > 0, PsalmInternals::typesPregReplaceCallback());
            $this->assertFalse(PsalmInternals::askFirst('regex_no_such_function', CallbackParameters::class));
        } finally {
            $handlers->setValue($provider, $kept);
        }
    }

    /**
     * @return list<\Closure>
     */
    private static function handlersOf(\ReflectionProperty $handlers, FunctionParamsProvider $provider): array
    {
        $all = $handlers->getValue($provider);
        self::assertIsArray($all);
        $of = $all['preg_replace_callback'] ?? [];
        self::assertIsArray($of);

        return array_values(array_filter($of, static fn (mixed $handler): bool => $handler instanceof \Closure));
    }

    private static function call(): FuncCall
    {
        return new FuncCall(new Name('preg_match'), []);
    }

    /**
     * A statements analyser of a Psalm project, with node data of its own.
     */
    private static function analyzer(): StatementsAnalyzer
    {
        PsalmTypes::codebase();
        $file = new FileAnalyzer(ProjectAnalyzer::getInstance(), __FILE__, basename(__FILE__));
        $constructor = (new \ReflectionClass(StatementsAnalyzer::class))->getConstructor();
        self::assertNotNull($constructor);

        // Psalm 7 adds whether the statements are the file's own scope.
        return (new \ReflectionClass(StatementsAnalyzer::class))->newInstanceArgs(\array_slice([$file, new NodeDataProvider(), true], 0, $constructor->getNumberOfParameters()));
    }

    private static function forceAvailable(?bool $available): void
    {
        (new \ReflectionProperty(PsalmInternals::class, 'available'))->setValue(null, $available);
    }
}
