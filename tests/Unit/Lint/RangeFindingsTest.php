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

namespace PHPRegex\Tests\Unit\Lint;

use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\RangeFindings;
use PHPRegex\Linter\Rule\UselessIFlagRule;
use PHPRegex\Linter\SilentMeaningChange;
use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Validation\TargetVerdict;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PcreRule;
use PHPRegex\Tests\Support\RangeFixtureReadings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the later versions of a range find in a pattern the floor accepts,
 * decided once for the lint and the language server, in one order: the
 * lowest version that refuses it; else the lowest that reads it into
 * another tree; else, only when nothing else is found and the rule is on,
 * a change of meaning that keeps the tree.
 *
 * The ranges are those a --php-version constraint names, each point with
 * the PCRE2 it is judged with (PcreRule).
 */
final class RangeFindingsTest extends TestCase
{
    use PcreGates;
    use PcreRule;
    use RangeFixtureReadings;

    /**
     * Compiles on PHP 8.4 (preg_match() returns 1 on 8.4.27, PCRE2 10.49);
     * PHP 8.5 compiles without PCRE2_EXTRA_ALLOW_LOOKAROUND_BSK, and PCRE2
     * refuses "\K" in a lookbehind there.
     */
    private const KEEP_IN_LOOKBEHIND = '/(?<=a\Kb)c/';

    /**
     * Text before PCRE2 10.43, a quantifier from it: preg_match() of
     * "/^a{,3}$/" matches "aa" on 10.49.
     */
    private const QUANTIFIER_WITHOUT_MIN = '/a{,3}/';

    /**
     * pcre2test 10.34: no match in "abb"; 10.35: "abb" (preg_match() on
     * 10.49 finds "abb" too). PHP 7.4 bundles 10.33, PHP 8.0 10.35.
     */
    private const SELF_REFERENCE = '/^(a|ab|\1x)+b$/';

    private const SELF_REFERENCE_CHANGE = 'a group that holds a reference to itself may be backtracked into; before, PCRE2 made such a group atomic: /^(a|ab|\1x)+b$/ finds "abb" in "abb" from 10.35 and nothing before.';

    #[Test]
    public function test_range_findings_name_the_lowest_version_that_refuses(): void
    {
        self::assertEngineKeepInLookbehind();

        [$floor, $range] = self::range('>=8.1');

        $findings = self::findings($floor, $range, self::KEEP_IN_LOOKBEHIND);

        $this->assertInstanceOf(TargetVerdict::class, $findings->refusedBy);
        $this->assertSame(80500, $findings->refusedBy->target->phpVersionId);
        $this->assertFalse($findings->refusedBy->validation->isValid);
        $this->assertSame(self::parserAt($range, 80500)->validate(self::KEEP_IN_LOOKBEHIND)->error, $findings->refusedBy->validation->error);
        $this->assertSame('PHP 8.5 and later', $findings->refusedOn);
        $this->assertNull($findings->readsOtherwise);
        $this->assertNull($findings->silentChange);
        $error = $findings->refusedBy->validation->error;
        $this->assertIsString($error);
        $this->assertSame(['refusal' => 'On PHP 8.5 and later: '.$error, 'warning' => null], $findings->wording());
    }

    #[Test]
    public function test_range_findings_name_the_lowest_version_that_reads_another_tree(): void
    {
        self::assertEngineReadsQuantifierWithoutMin();

        [$floor, $range] = self::range('>=8.1');
        $expected = self::readsQuantifierOtherwiseFrom([80100, 80200, 80300, 80400, 80425, 80500, 80510]);
        $this->assertNotNull($expected, 'No point of the range reads "a{,3}" otherwise than the floor here.');

        $findings = self::findings($floor, $range, self::QUANTIFIER_WITHOUT_MIN);

        $this->assertNull($findings->refusedBy);
        $this->assertSame('', $findings->refusedOn);
        $this->assertInstanceOf(PcreTarget::class, $findings->readsOtherwise);
        $this->assertSame($expected, $findings->readsOtherwise->phpVersionId);
        $this->assertSame(self::judgedPcre($expected), $findings->readsOtherwise->pcreVersion);
        $this->assertNull($findings->silentChange);
        $this->assertSame(['refusal' => null, 'warning' => \sprintf('From PHP %s (PCRE2 %s) the pattern parses differently: the same text means something else there.', ProjectTarget::phpLabel($expected), self::judgedPcre($expected))], $findings->wording());
    }

    #[Test]
    public function test_range_findings_name_a_silent_change_of_meaning_when_nothing_else(): void
    {
        self::assertEngineBacktracksIntoSelfReference();

        [$floor, $range] = self::range('>=7.4 <8.1');

        $findings = self::findings($floor, $range, self::SELF_REFERENCE);

        $this->assertNull($findings->refusedBy);
        $this->assertSame('', $findings->refusedOn);
        $this->assertNull($findings->readsOtherwise);
        $this->assertInstanceOf(SilentMeaningChange::class, $findings->silentChange);
        $this->assertSame(80000, $findings->silentChange->target->phpVersionId);
        $this->assertSame(self::judgedPcre(80000), $findings->silentChange->target->pcreVersion);
        $this->assertSame(self::SELF_REFERENCE_CHANGE, $findings->silentChange->message);
        $this->assertSame('Wrap the group in an atomic group, "(?>(...))", to keep the older reading on every PHP.', $findings->silentChange->hint);
        $this->assertSame(['refusal' => null, 'warning' => 'From PHP 8.0 (PCRE2 '.self::judgedPcre(80000).') '.self::SELF_REFERENCE_CHANGE], $findings->wording());
    }

    /**
     * A later version that refuses the pattern hides what another reads
     * otherwise: the same quantifier behind no "\K" is read otherwise.
     */
    #[Test]
    public function test_range_findings_give_a_refusal_alone_over_another_tree(): void
    {
        self::assertEngineKeepInLookbehind();
        self::assertEngineReadsQuantifierWithoutMin();

        [$floor, $range] = self::range('>=8.1');
        $this->assertInstanceOf(PcreTarget::class, self::findings($floor, $range, '/(?<=ab)c{,3}/')->readsOtherwise, 'The quantifier is read otherwise without the refusal.');

        $findings = self::findings($floor, $range, '/(?<=a\Kb)c{,3}/');

        $this->assertInstanceOf(TargetVerdict::class, $findings->refusedBy);
        $this->assertSame(80500, $findings->refusedBy->target->phpVersionId);
        $this->assertSame('PHP 8.5 and later', $findings->refusedOn);
        $this->assertNull($findings->readsOtherwise);
        $this->assertNull($findings->silentChange);
        $error = $findings->refusedBy->validation->error;
        $this->assertIsString($error);
        $this->assertSame(['refusal' => 'On PHP 8.5 and later: '.$error, 'warning' => null], $findings->wording());
    }

    #[Test]
    public function test_range_findings_give_a_refusal_alone_over_a_silent_change(): void
    {
        self::assertEngineKeepInLookbehind();
        self::assertEngineBacktracksIntoSelfReference();

        [$floor, $range] = self::range('>=7.4');

        $findings = self::findings($floor, $range, '/(?<=a\Kb)^(a|ab|\1x)+b$/');

        $this->assertInstanceOf(TargetVerdict::class, $findings->refusedBy);
        $this->assertSame(80500, $findings->refusedBy->target->phpVersionId);
        $this->assertNull($findings->readsOtherwise);
        $this->assertNull($findings->silentChange);
    }

    #[Test]
    public function test_range_findings_give_another_tree_alone_over_a_silent_change(): void
    {
        self::assertEngineReadsQuantifierWithoutMin();
        self::assertEngineBacktracksIntoSelfReference();

        [$floor, $range] = self::range('>=7.4');
        $expected = self::readsQuantifierOtherwiseFrom([70400, 80000, 80100, 80200, 80300, 80400, 80425, 80500, 80510]);
        $this->assertNotNull($expected);

        $findings = self::findings($floor, $range, '/^(a|ab|\1x)+b{,3}$/');

        $this->assertNull($findings->refusedBy);
        $this->assertInstanceOf(PcreTarget::class, $findings->readsOtherwise);
        $this->assertSame($expected, $findings->readsOtherwise->phpVersionId);
        $this->assertNull($findings->silentChange);
    }

    /**
     * The rule that reports a change of meaning off: the trees are not
     * compared and no silent change is looked for; a refusal still is.
     */
    #[Test]
    public function test_range_findings_without_the_meaning_rule_give_refusals_only(): void
    {
        self::assertEngineReadsQuantifierWithoutMin();
        self::assertEngineKeepInLookbehind();
        self::assertEngineBacktracksIntoSelfReference();

        [$floor, $range] = self::range('>=8.1');
        $quantifier = self::findings($floor, $range, self::QUANTIFIER_WITHOUT_MIN, comparesTrees: false);
        $refused = self::findings($floor, $range, self::KEEP_IN_LOOKBEHIND, comparesTrees: false);
        [$oldFloor, $oldRange] = self::range('>=7.4 <8.1');
        $selfReference = self::findings($oldFloor, $oldRange, self::SELF_REFERENCE, comparesTrees: false);

        $this->assertNull($quantifier->refusedBy);
        $this->assertNull($quantifier->readsOtherwise);
        $this->assertNull($quantifier->silentChange);
        $this->assertNull($selfReference->readsOtherwise);
        $this->assertNull($selfReference->silentChange);
        $this->assertInstanceOf(TargetVerdict::class, $refused->refusedBy);
        $this->assertSame(80500, $refused->refusedBy->target->phpVersionId);
        $this->assertSame('PHP 8.5 and later', $refused->refusedOn);
    }

    /**
     * A range of one version, the floor alone, finds nothing.
     */
    #[Test]
    public function test_range_findings_without_a_later_version_find_nothing(): void
    {
        self::assertEngineKeepInLookbehind();
        self::assertEngineReadsQuantifierWithoutMin();
        self::assertEngineBacktracksIntoSelfReference();

        foreach (['8.1' => self::KEEP_IN_LOOKBEHIND, '8.2' => self::QUANTIFIER_WITHOUT_MIN, '7.4' => self::SELF_REFERENCE] as $php => $pattern) {
            $floor = RegexParser::create(['php_version' => (string) $php]);

            $findings = self::findings($floor, [], $pattern);

            $this->assertNull($findings->refusedBy, $pattern);
            $this->assertSame('', $findings->refusedOn, $pattern);
            $this->assertNull($findings->readsOtherwise, $pattern);
            $this->assertNull($findings->silentChange, $pattern);
            $this->assertSame(['refusal' => null, 'warning' => null], $findings->wording(), $pattern);
        }
    }

    /**
     * The flags a later version reads, among those the floor finds useless:
     * those one of the later versions that accept the pattern finds of use,
     * each asked alone here.
     *
     * A flag is read later where the engine of the floor is older than the
     * release that reads it and the engine of a later version is not: the
     * running PHP is judged with its own, which may be newer or older than
     * the one its series bundles.
     *
     * @param array{0: string, 1: string, 2?: string}|null $folded a subject PCRE2 matches with the flag and not without
     *                                                             it, the first release that does and the first after
     *                                                             it that no longer does; null when none reads the flag
     */
    #[Test]
    #[DataProvider('provideFlagsOverARange')]
    public function test_the_flags_read_later_are_those_each_later_version_reads_alone(string $pattern, ?array $folded): void
    {
        $without = (string) preg_replace('~i(?=[a-zA-Z]*$)~', '', $pattern);
        if (null !== $folded && PcreTarget::runtime()->pcreAtLeast($folded[1])) {
            $alike = isset($folded[2]) && PcreTarget::runtime()->pcreAtLeast($folded[2]);
            $this->assertSame([1, $alike ? 1 : 0], [preg_match($pattern, $folded[0]), preg_match($without, $folded[0])]);
        } elseif (null === $folded) {
            foreach (['1_', '_', '1', '11', '', "\n1", 'a', "\xC9"] as $subject) {
                $this->assertSame(@preg_match($without, $subject), @preg_match($pattern, $subject), $subject);
            }
        }

        $seen = [];
        $readLater = false;
        foreach (['>=7.4', '>=8.1', '~7.4.0 || ~8.4.0', '>=8.0 <8.4', '>=8.4'] as $constraint) {
            [$floor, $range] = self::range($constraint);
            $ast = $floor->validate($pattern)->ast;
            if (null === $ast) {
                continue;
            }

            $violations = (new PatternLinter($floor->target()))->analyze($ast);
            $useless = array_values(array_filter(array_column($violations, 'id'), static fn (string $id): bool => str_starts_with($id, 'regex.lint.flag.useless.')));
            $read = [];
            foreach ($range as $parser) {
                $later = $parser->validate($pattern)->ast;
                if (null !== $later) {
                    $read = [...$read, ...array_diff($useless, array_column((new PatternLinter($parser->target()))->analyze($later), 'id'))];
                }
            }

            $found = RangeFindings::flagsReadLater($violations, $floor, $range, $pattern);
            sort($found);
            $read = array_values(array_unique($read));
            sort($read);
            $this->assertSame($read, $found, $constraint);
            $seen = [...$seen, ...$found];
            if (null !== $folded && !$floor->target()->pcreAtLeast($folded[1])) {
                foreach ($range as $parser) {
                    $readLater = $readLater || $parser->target()->pcreAtLeast($folded[1]);
                }
            }
        }

        $this->assertSame($readLater ? ['regex.lint.flag.useless.i'] : [], array_values(array_unique($seen)));
    }

    /**
     * @return iterable<string, array{pattern: string, folded: array{0: string, 1: string, 2?: string}|null}>
     */
    public static function provideFlagsOverARange(): iterable
    {
        yield 'digits' => ['pattern' => '/^[0-9]{4}_/i', 'folded' => null];
        yield 'digits, with every flag useless' => ['pattern' => '/^[0-9]{4}_/imsxD', 'folded' => null];
        yield 'a reference' => ['pattern' => '/(\d)\1/i', 'folded' => null];
        yield 'a restricted class' => ['pattern' => '/(?r)[kK]/iu', 'folded' => null];
        yield 'a quantifier without a minimum' => ['pattern' => '/_{,3}$/iD', 'folded' => null];
        yield 'a \K some versions refuse' => ['pattern' => '/(?=_\K)_/im', 'folded' => null];
        // Each release that changes what i does to one of these.
        yield 'a byte past ASCII under (*UCP)' => ['pattern' => '/(*UCP)[0-9]\xE9/im', 'folded' => ["1\xC9", '10.35']];
        yield 'an octal byte past ASCII under (*UCP)' => ['pattern' => '/(*UCP)\351/i', 'folded' => ["\xC9", '10.35']];
        yield 'a raw byte past ASCII under (*UCP)' => ['pattern' => "/(*UCP)\xE9/i", 'folded' => ["\xC9", '10.35']];
        yield 'the capital letters' => ['pattern' => '/^\p{Lu}$/iu', 'folded' => ['a', '10.45']];
        yield 'a letter in its two cases, repeated' => ['pattern' => '/[aA]{2}/i', 'folded' => ['AA', '10.34', '10.40']];
    }

    /**
     * The flag stays in a pattern the JIT of a later version may misread,
     * though no letter of it has a case: the pattern compiles otherwise
     * without it. The rule reads its shape alone: that JIT reads these with
     * and without the flag alike.
     */
    #[Test]
    #[DataProvider('provideFlagsBesideACount')]
    public function test_a_flag_the_jit_of_a_later_version_may_read_is_read_later(string $pattern, string $subject, bool $misread): void
    {
        // Oracle: the JIT of 10.45 to 10.49 misreads the pattern that counts
        // two characters.
        foreach ([$pattern, str_replace('/iu', '/u', $pattern)] as $read) {
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($read), $subject), $read);
            if (self::runsTheJit()) {
                $release = PcreTarget::runtime();
                $this->assertSame(!$misread || !$release->pcreAtLeast('10.45') || $release->pcreAtLeast('10.50'), 1 === JitInAFreshProcess::matched($read, $subject), $read.' on PCRE2 '.\PCRE_VERSION);
            }
        }

        $floor = RegexParser::create(['pcre_version' => '10.44']);
        $later = RegexParser::create(['pcre_version' => '10.46']);
        $violations = (new PatternLinter($floor->target()))->analyze($floor->parse($pattern));
        $this->assertContains(UselessIFlagRule::ID, array_column($violations, 'id'));
        $this->assertSame($misread ? [UselessIFlagRule::ID] : [], RangeFindings::flagsReadLater($violations, $floor, [$later], $pattern));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, misread: bool}>
     */
    public static function provideFlagsBesideACount(): iterable
    {
        yield 'two digits after alternatives of two lengths, under u' => ['pattern' => '/(?:12|2)\d{2}/iu', 'subject' => '212', 'misread' => true];
        yield 'one digit after them' => ['pattern' => '/(?:12|2)\d/iu', 'subject' => '21', 'misread' => false];
    }

    /**
     * One linter is kept for each version of a range, whatever the number
     * of patterns asked, and let go with the other caches.
     */
    #[Test]
    public function test_the_linters_of_the_versions_are_kept_once_and_let_go_with_the_caches(): void
    {
        // i folds the byte under (*UCP) from PCRE2 10.35 on.
        $folds = PcreTarget::runtime()->pcreAtLeast('10.35') ? 1 : 0;
        $this->assertSame([$folds, 0], [preg_match('/(*UCP)[0-9]\xE9/i', "1\xC9"), preg_match('/(*UCP)[0-9]\xE9/', "1\xC9")]);

        [$floor, $range] = self::range('>=7.4');
        $kept = static function (): int {
            $linters = (new \ReflectionClass(RangeFindings::class))->getStaticPropertyValue('flagLinters');

            return $linters instanceof \WeakMap ? \count($linters) : 0;
        };
        $ask = static function (string $pattern) use ($floor, $range): array {
            $ast = $floor->validate($pattern)->ast;

            return null === $ast ? ['refused'] : RangeFindings::flagsReadLater((new PatternLinter($floor->target()))->analyze($ast), $floor, $range, $pattern);
        };

        StaticCaches::clear();
        $this->assertSame(0, $kept());
        $found = $ask('/(*UCP)[0-9]\xE9/i');
        $this->assertSame(['regex.lint.flag.useless.i'], $found);
        $once = $kept();
        $this->assertGreaterThan(0, $once);
        $this->assertLessThanOrEqual(\count($range), $once);
        $ask('/(*UCP)[1-9]\xE9/i');
        $this->assertSame($once, $kept(), 'A second pattern builds no linter.');

        StaticCaches::clear();
        $this->assertSame(0, $kept());
        $this->assertSame($found, $ask('/(*UCP)[0-9]\xE9/i'));
    }

    /**
     * What the rule of the i flag reads of the PHP and the PCRE2 judged
     * tells the versions that may answer otherwise from those that cannot:
     * a pattern of digits is asked of none of the later ones.
     *
     * @param list<int>   $changes the first version of each stretch that may answer otherwise than the one before
     * @param string|null $subject one the interpreter finds, and the JIT from $jitFrom on
     * @param string|null $jitFrom the first release whose JIT finds the subject
     */
    #[Test]
    #[DataProvider('provideWhatTheRuleReadsOfAVersion')]
    public function test_the_i_rule_reads_the_versions_where_something_it_reads_changes(string $pattern, array $changes, ?string $subject = null, ?string $jitFrom = null): void
    {
        $this->assertNotFalse(preg_match($pattern, ''));
        if (null !== $subject && null !== $jitFrom) {
            // Oracle: before that release the JIT finds nothing where the
            // interpreter finds the subject, as another repeat may once the
            // flag goes.
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject));
            if (self::runsTheJit()) {
                $this->assertSame(PcreTarget::runtime()->pcreAtLeast($jitFrom) ? 1 : 0, JitInAFreshProcess::matched($pattern, $subject), 'PCRE2 '.\PCRE_VERSION);
            }
        }

        [$floor, $range] = self::range('>=7.4');
        $found = [];
        $before = UselessIFlagRule::readsOf($floor->parse($pattern), $pattern, $floor->target());
        foreach ($range as $parser) {
            $reads = UselessIFlagRule::readsOf($parser->parse($pattern), $pattern, $parser->target());
            if ($reads !== $before) {
                $found[] = $parser->target()->phpVersionId;
            }
            $before = $reads;
        }

        $this->assertSame($changes, $found);

        // Without the JIT, everything above but the JIT oracle has run.
        if (null !== $jitFrom) {
            $this->requiresJit($pattern);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, changes: list<int>, subject?: string, jitFrom?: string}>
     */
    public static function provideWhatTheRuleReadsOfAVersion(): iterable
    {
        $tables = self::firstOfEachReading(static fn (PcreTarget $target): int => \count(array_filter(['10.34', '10.35', '10.39', '10.43', '10.45', '10.48'], $target->pcreAtLeast(...))));

        yield 'digits' => ['pattern' => '/^[0-9]{4}_/i', 'changes' => []];
        yield 'references' => ['pattern' => '/(1)\1\g{1}/i', 'changes' => []];
        yield 'an escaped control and an octal digit' => ['pattern' => '/\012\cA\n\77/i', 'changes' => []];
        yield 'a character past ASCII, whose case a Unicode table gives' => ['pattern' => '/é/iu', 'changes' => $tables];
        yield 'a code point' => ['pattern' => '/\x{E9}/iu', 'changes' => $tables];
        yield 'an octal byte' => ['pattern' => '/\351/i', 'changes' => $tables];
        yield 'a property' => ['pattern' => '/\p{Nd}/iu', 'changes' => self::firstOfEachReading(static fn (PcreTarget $target): bool => $target->pcreAtLeast('10.45'))];
        yield 'a letter in its two cases, repeated' => ['pattern' => '/[aA]{2}/i', 'changes' => self::firstOfEachReading(static fn (PcreTarget $target): bool => $target->pcreAtLeast('10.34') && !$target->pcreAtLeast('10.40'))];
        yield 'digits repeated after alternatives of two lengths' => ['pattern' => '/(?:19|1)\d+99/i', 'changes' => self::firstOfEachReading(static fn (PcreTarget $target): bool => $target->pcreAtLeast('10.43')), 'subject' => '1999', 'jitFrom' => '10.43'];
        yield 'digits under (*UCP)' => ['pattern' => '/(*UCP)\d/i', 'changes' => self::firstOfEachReading(static fn (PcreTarget $target): bool => $target->pcreAtLeast('10.35'))];
    }

    /**
     * The later versions of ">=7.4" whose PCRE2 the reading answers
     * otherwise for than for the version before.
     *
     * @param \Closure(PcreTarget): (int|bool) $reading
     *
     * @return list<int>
     */
    private static function firstOfEachReading(\Closure $reading): array
    {
        [$floor, $range] = self::range('>=7.4');
        $changes = [];
        $before = $reading($floor->target());
        foreach ($range as $parser) {
            $read = $reading($parser->target());
            if ($read !== $before) {
                $changes[] = $parser->target()->phpVersionId;
            }
            $before = $read;
        }

        return $changes;
    }

    /**
     * @param list<RegexParser> $range
     */
    private static function findings(RegexParser $floor, array $range, string $pattern, bool $comparesTrees = true): RangeFindings
    {
        return RangeFindings::of($floor, $range, $pattern, $floor->parse($pattern), $comparesTrees);
    }

    /**
     * The parser of the floor a --php-version constraint names, and those
     * of the later points, sharing its cache as lint's do.
     *
     * @return array{RegexParser, list<RegexParser>}
     */
    private static function range(string $constraint): array
    {
        $target = ProjectTarget::fromSources(['--php-version' => $constraint], [], null, []);
        $floor = RegexParser::create($target->regexOptions());

        return [$floor, $target->rangeParsers($floor)];
    }

    /**
     * @param list<RegexParser> $range
     */
    private static function parserAt(array $range, int $phpVersionId): RegexParser
    {
        foreach ($range as $parser) {
            if ($phpVersionId === $parser->target()->phpVersionId) {
                return $parser;
            }
        }

        self::fail(\sprintf('The range holds no point at %d.', $phpVersionId));
    }
}
