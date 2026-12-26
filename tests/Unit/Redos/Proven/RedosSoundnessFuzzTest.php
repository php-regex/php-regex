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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Redos\Confirmation;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Redos\WitnessCall;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The soundness net: small random patterns from a fixed seed, the same on
 * every PHP version (a hand-rolled linear congruential generator, not
 * mt_rand). Four properties are held to, each on the families that draw its
 * shapes:
 *
 * - a pattern judged "safe (proven)" never exhausts the backtrack limit on
 *   a pump attack, with or without $matches;
 * - a pattern that holds what the model does not read (a recursion, a
 *   subroutine call, a verb, \X, a start option that changes what the model
 *   does not read, a reference to a group of many texts) is never proven
 *   safe. It may be proven slow, on a text that slows it before that
 *   construct. \R, a reference to a group of a few texts and a condition on
 *   one are read, and attacked as any other pattern is;
 * - a witness the confirmed replay reports as replayed fails the engine
 *   when built again;
 * - a pattern proven slow costs the class proven on the witness published.
 *   Two kinds are left out: an exponential with a repeat read as unbounded,
 *   whose class is that of the model, and a polynomial with a possessive
 *   repeat of one character, whose run the counter sees as one step.
 *
 * Besides the general grammar, families aim at shapes the model got wrong
 * once or that an adversary pass exploited: a loop whose higher-priority
 * branch has its own loop and a failing tail (attacked with long inputs,
 * PCRE fails from ~1,400 bytes), copies of one small atom written out side
 * by side, and \G with a call offset of 1. Later passes widened the grammar
 * (branch reset, \K, POSIX classes, scoped and cancelled inline flags, and
 * the unicode caseless folds) and the attacker with it: the fold pairs
 * k/KELVIN SIGN, s/LONG S and a-ring/ANGSTROM SIGN fold under /iu while
 * the Turkish DOTLESS I folds with nothing (premises pinned below on the
 * interpreter), the suffixes include ones that satisfy a
 * lookbehind ("b", "ab") and those fold bytes, and the fold attacks run to
 * 2,000 bytes of input. A family sets every inline option letter in
 * every position PCRE reads it from. Every fifth pattern the analyzer proves safe in
 * the repository corpus is attacked with the same pump machinery, so real
 * shapes, not only generated ones, hold the guarantee.
 *
 * Engine: the interpreter, pcre.backtrack_limit 1000000 for the attacks; the
 * replay's own limit (the confirmation's) for the witnesses. PHP has no
 * call without $matches at a non-zero offset: a named offset argument
 * passes $matches implicitly (preg_match('/a+\K|\G\B(b+)+c/', 'a'.str_repeat('b', 25),
 * offset: 0) returns 1, the same call without the named argument returns
 * false), so the offset attacks run with $matches only.
 */
final class RedosSoundnessFuzzTest extends TestCase
{
    use PcreGates;

    private const SEED = 20261001;

    private const PATTERNS = 300;

    /**
     * Exponential verdicts replayed in confirmed mode, at most.
     */
    private const REPLAYED_PATTERNS = 40;

    private const MAX_PUMPS = 64;

    private const MAX_INPUT_LENGTH = 200;

    private const PREFIXES = ['', 'x', '0', '!'];

    private const PUMPS = ['a', 'b', 'x', '0', ' ', "\n", '!', 'é', 'ab', 'a ', 'a!', "a\n", '0a', ' a', '!a'];

    /**
     * "b" and "ab" satisfy a lookbehind over them; the KELVIN SIGN is a
     * fold byte only under /u, two stray bytes otherwise.
     */
    private const SUFFIXES = ['', '!', "\n", ' ', '0', 'b', 'ab', 'é', self::KELVIN_SIGN];

    private const REPETITIONS = [12, 25, 40];

    /**
     * The pumps a polynomial witness is counted on, the most first, and the
     * steps the count takes at most.
     */
    private const COUNTED_PUMPS = [512, 256, 128, 64, 32, 16, 8];

    private const COUNTED_STEPS = 250_000;

    private const DEAD_BRANCH_PATTERNS = 150;

    private const WRITTEN_OUT_PATTERNS = 60;

    private const OFFSET_PATTERNS = 100;

    private const BACKREF_PATTERNS = 60;

    private const OUT_OF_MODEL_PATTERNS = 80;

    private const GUARDED_PATTERNS = 200;

    private const CHAINED_PATTERNS = 80;

    private const LOOKAHEAD_PATTERNS = 100;

    private const REFUSED_PATTERNS = 40;

    private const IN_MODEL_PATTERNS = 80;

    private const FOLD_PATTERNS = 60;

    private const UCP_PATTERNS = 80;

    private const START_OPTION_PATTERNS = 120;

    /**
     * Every inline option letter PCRE2 10.43+ reads, each written set,
     * unset, after a caret, and as a bare caret.
     */
    private const OPTION_LETTERS = ['i', 'm', 'n', 'r', 's', 'x', 'xx', 'U', 'J', 'a', 'aD', 'aS', 'aW', 'aP', 'aT'];

    private const OPTION_FORMS = ['%s', '-%s', '^%s', '^'];

    /**
     * Templates and global flags drawn for each letter, position and form.
     */
    private const OPTION_DRAWS = 3;

    /**
     * Where an option is set, relative to a loop over two atoms the option
     * may make overlap or part: {O} is the option, {P} and {Q} the atoms.
     */
    private const OPTION_POSITIONS = [
        'later alternative' => ['^(?:z(?{O})|{P}|{Q})*$', 'x(?{O})|^(?:{P}|{Q})*$', '^(?:(?{O})z|{P}|{Q})*$'],
        'scoped group' => ['^(?{O}:(?:{P}|{Q})*)$', '^(?:(?{O}:{P})|{Q})*$'],
        'nested group end' => ['^(?:z(?{O})|y)?(?:{P}|{Q})*$', '^(?:(?{O}))(?:{P}|{Q})*$'],
        'conditional yes to no' => ['^(?(?=z)z(?{O})|(?:{P}|{Q})*$)', '^(?:(?(?=z)z(?{O})|{P})|{Q})*$'],
        'after a lookaround' => ['^(?=z(?{O})|)(?:{P}|{Q})*$', '^(?:(?=(?{O})){P}|{Q})*$', '(?<!z(?{O}))(?:{P}|{Q})*$'],
    ];

    /**
     * The two atoms each letter moves: case, the Kelvin sign under r, the
     * newline under s, a space under x, U+0663 under aD and aT, U+00A0
     * under aS, U+00E9 under aW and aP.
     */
    private const OPTION_ATOMS = [
        'i' => ['a', 'A'], 'm' => ['a', 'a$'], 'n' => ['(a)', 'a'], 'r' => ['k', '\x{212A}'], 's' => ['.', '\n'],
        'x' => ['a', 'a '], 'xx' => ['[a ]', 'a'], 'U' => ['a+', 'a'], 'J' => ['(?<n>a)', 'a'],
        'a' => ['\d', '\x{663}'], 'aD' => ['\d', '\x{663}'], 'aS' => ['\s', '\x{A0}'], 'aW' => ['\w', '\x{E9}'],
        'aP' => ['[[:alpha:]]', '\x{E9}'], 'aT' => ['[[:digit:]]', '\x{663}'],
    ];

    private const OPTION_FLAGS = ['', 'i', 'u', 'iu', 'ur', 'iur', 'U', 'iU', 'su', 'mu'];

    /**
     * r and the ASCII options only change anything under /u.
     */
    private const UNICODE_OPTION_FLAGS = ['u', 'iu', 'ur', 'iur', 'uU', 'iuU'];

    private const UNICODE_OPTION_LETTERS = ['r', 'a', 'aD', 'aS', 'aW', 'aP', 'aT'];

    /**
     * r restricts caseless matching: it is drawn under /iu.
     */
    private const CASELESS_UNICODE_OPTION_FLAGS = ['iu', 'iur', 'iuU'];

    /**
     * Every Nth pattern the analyzer proves safe in the corpus is attacked.
     */
    private const CORPUS_STRIDE = 5;

    /**
     * U+212A KELVIN SIGN: folds to "k" under caseless /u (engine-verified).
     */
    private const KELVIN_SIGN = "\u{212A}";

    /**
     * U+017F LATIN SMALL LETTER LONG S: folds to "s" under caseless /u.
     */
    private const LONG_S = "\u{017F}";

    /**
     * U+212B ANGSTROM SIGN: folds to U+00E5 under caseless /u.
     */
    private const ANGSTROM_SIGN = "\u{212B}";

    /**
     * U+0131 LATIN SMALL LETTER DOTLESS I: folds to nothing, not to "i".
     */
    private const DOTLESS_I = "\u{0131}";

    private int $state = self::SEED;

    private string|false $backtrackLimit = false;

    protected function setUp(): void
    {
        $this->state = self::SEED;
        $this->backtrackLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1000000');
    }

    protected function tearDown(): void
    {
        if (false !== $this->backtrackLimit) {
            ini_set('pcre.backtrack_limit', $this->backtrackLimit);
        }
    }

    #[Test]
    public function test_generator_is_deterministic(): void
    {
        $first = $this->patterns();
        $this->state = self::SEED;

        $this->assertSame($first, $this->patterns());
        $this->assertCount(self::PATTERNS, $first);
    }

    #[Test]
    public function test_proven_safe_pattern_survives_the_pump_attacks(): void
    {
        $this->assertNoFalseSafeVerdict($this->patterns(), static fn (string $pattern): ?string => self::attack($pattern));
    }

    #[Test]
    public function test_dead_branch_loop_proven_safe_survives_long_pump_attacks(): void
    {
        $this->assertNoFalseSafeVerdict(
            $this->deadBranchPatterns(),
            static fn (string $pattern): ?string => self::attack($pattern, [''], ['a', '0', 'ab', "\n", ' '], ['!'], [1500, 3000], 6001),
        );
    }

    #[Test]
    public function test_written_out_copies_proven_safe_survive_the_pump_attacks(): void
    {
        $this->assertNoFalseSafeVerdict(
            $this->writtenOutPatterns(),
            static fn (string $pattern): ?string => self::attack($pattern, [''], ['a', '1', 'ab', 'a-'], ['', '!'], [8, 16, 24, 32, 48]),
        );
    }

    #[Test]
    public function test_continuation_anchor_proven_safe_survives_attacks_at_an_offset(): void
    {
        $this->assertNoFalseSafeVerdict(
            $this->offsetPatterns(),
            // The context before the attack: a word character, a non-word
            // one, a newline, a space, a digit.
            static fn (string $pattern): ?string => self::attack($pattern, ['a', 'x', '-', ' ', '0', "\n"], ['a', 'b', '0', ' ', '!', 'ab', 'a!'], ['', '!', 'b'], self::REPETITIONS, offset: 1)
                ?? self::attack($pattern, [''], ['a', 'b', '0', ' ', '!', 'ab', 'a!'], ['', '!', 'b']),
        );
    }

    /**
     * A reference is read by the model where its group reads a few texts
     * only: such a pattern may be proven safe, and the pump attacks apply to
     * it. One to a group that reads more texts may be proven slow, never
     * safe.
     */
    #[Test]
    public function test_backreference_shapes_proven_safe_survive_pump_attacks(): void
    {
        $analyzer = new RedosAnalyzer();
        $patterns = $this->backrefPatterns();
        $this->assertGreaterThan(self::BACKREF_PATTERNS / 2, \count($patterns));

        $safe = [];
        foreach ($patterns as $pattern) {
            if (1 === preg_match('/\((?:\\\\w|\[a-z\]|\\\\d|\.|\[\^x\])\)/', $pattern) && self::isProvenLinear($analyzer->analyze($pattern))) {
                $safe[] = $pattern;
            }
        }

        $this->assertSame([], $safe, \sprintf("%d patterns with a reference to a group of many texts are proven safe:\n%s", \count($safe), implode("\n", $safe)));
        $this->assertNoFalseSafeVerdict($patterns, static fn (string $pattern): ?string => self::attack($pattern));
    }

    /**
     * Recursion (?R), subroutines (?1), the backtracking verbs, the
     * start-of-pattern verbs and \X: what the model does not read may stand
     * after an ambiguity it proves, and never leaves a pattern proven safe.
     * "\R" and "(?(1)" are read, and attacked.
     */
    #[Test]
    public function test_recursion_verb_and_escape_shapes_are_never_proven_safe(): void
    {
        $analyzer = new RedosAnalyzer();
        $patterns = $this->outOfModelPatterns();
        $this->assertGreaterThan(self::OUT_OF_MODEL_PATTERNS / 2, \count($patterns));

        $safe = [];
        foreach ($patterns as $pattern) {
            if (!str_contains($pattern, '\R') && !str_contains($pattern, '(?(') && self::isProvenLinear($analyzer->analyze($pattern))) {
                $safe[] = $pattern;
            }
        }

        $this->assertSame([], $safe, \sprintf("%d out-of-model patterns are proven safe:\n%s", \count($safe), implode("\n", $safe)));

        $this->assertNoFalseSafeVerdict($patterns, static fn (string $pattern): ?string => self::attack($pattern) ?? self::attack($pattern, [''], ["\n", "\r", "\r\n", "a\r\n"], ['', '!', 'b']), false);
    }

    /**
     * A pattern proven slow costs its class on the witness published: the
     * steps of the engine are counted on it, then on more pumps. Those of a
     * polynomial of degree d are about two to the d times as many on twice
     * the pumps, and those of an exponential are multiplied as much by each
     * pump. What stands before a loop and takes the run, or refuses it, from
     * a few pumps on, a text one loop of a chain does not read, and repeats
     * of a least length once left proofs that no text pays.
     */
    #[Test]
    public function test_a_pattern_proven_slow_costs_its_class_on_its_witness(): void
    {
        $analyzer = new RedosAnalyzer();
        $counted = [RedosComplexity::Exponential->value => 0, RedosComplexity::Polynomial->value => 0];
        $hits = [];
        foreach ([...$this->deadBranchPatterns(), ...$this->guardedPatterns(), ...$this->chainedPatterns(), ...$this->lookaheadPatterns(), ...$this->refusedPatterns()] as $pattern) {
            $analysis = $analyzer->analyze($pattern);
            $witness = $analysis->witness;
            if (RedosProof::Proven !== $analysis->proof || null === $witness || !isset($counted[$analysis->complexity->value])) {
                continue;
            }

            // The class of a bounded repeat analysed as unbounded is that of
            // the model.
            if (RedosComplexity::Exponential === $analysis->complexity && str_contains(implode("\n", $analysis->abstractions), ' analysed as ')) {
                continue;
            }

            // The run of a possessive repeat of one character is one step.
            if (RedosComplexity::Polynomial === $analysis->complexity && 1 === preg_match('/(?<!\))(?:[*+?]|\{\d*,?\d*\})\+/', $pattern)) {
                continue;
            }

            $counted[$analysis->complexity->value]++;
            if (null === $analysis->degree ? !self::multiplies($pattern, $witness) : !self::costs($pattern, $witness, $analysis->degree)) {
                $hits[] = $pattern.' is "'.$analysis->headline().'" on '.$witness->render();
            }
        }

        $this->assertGreaterThan(40, min($counted), 'the families no longer hold forty proofs of each class');
        $this->assertSame([], $hits, \sprintf("%d of %d patterns proven slow do not cost their class:\n%s", \count($hits), array_sum($counted), implode("\n", $hits)));
    }

    #[Test]
    public function test_branch_reset_keep_posix_and_inline_flag_shapes_proven_safe_survive_pump_attacks(): void
    {
        $this->assertNoFalseSafeVerdict(
            $this->inModelPatterns(),
            static fn (string $pattern): ?string => self::attack($pattern, ['', 'a'], ['a', 'k', self::KELVIN_SIGN, '0', 'ab', "\n"], ['', '!', 'b', 'ab', self::DOTLESS_I]),
        );
    }

    #[Test]
    public function test_caseless_unicode_fold_shapes_proven_safe_survive_fold_attacks(): void
    {
        // The premises of the attack alphabet, pinned on the interpreter
        // (PHP 8.4.26, PCRE2 10.49): the Kelvin sign, the long s
        // and the angstrom sign fold under /iu, the Turkish dotless i folds
        // with nothing.
        $this->assertSame(1, preg_match(PcreInterpreter::pattern('/k/iu'), self::KELVIN_SIGN));
        $this->assertSame(1, preg_match(PcreInterpreter::pattern('/s/iu'), self::LONG_S));
        $this->assertSame(1, preg_match(PcreInterpreter::pattern('/\x{E5}/iu'), self::ANGSTROM_SIGN));
        $this->assertSame(0, preg_match(PcreInterpreter::pattern('/i/ui'), self::DOTLESS_I));

        // The long s at 1,000 repetitions is 2,000 bytes, the Kelvin sign
        // at 666 is 1,998: the family attacks proven-safe patterns with
        // two-thousand-byte inputs of fold bytes. The long inputs run on a
        // reduced cross product: one unanchored retry over them is
        // polynomial wall time the backtrack limit never sees (the
        // guarantee is per match attempt), so breadth is kept short and
        // only depth pays.
        $this->assertNoFalseSafeVerdict(
            $this->foldPatterns(),
            static fn (string $pattern): ?string => self::attack(
                $pattern,
                ['', 'a'],
                ['k', 's', 'i', 'K', 'S', self::KELVIN_SIGN, self::LONG_S, self::ANGSTROM_SIGN, self::DOTLESS_I, 'é', 'ki'],
                ['', '!', self::DOTLESS_I, self::KELVIN_SIGN, 'é'],
                [12, 40],
            ) ?? self::attack(
                $pattern,
                [''],
                [self::LONG_S, self::KELVIN_SIGN, self::DOTLESS_I],
                ['', '!'],
                [666, 1000],
                2001,
            ),
        );
    }

    /**
     * A lone (*UCP) at the start, the shapes the start verbs once kept out
     * of the model among them ("(*UCP)a+", "(*UCP)\w+/i"): without /u its
     * sets follow the Unicode properties of the bytes past ASCII, so the
     * attack pumps the Latin-1 bytes it moves: É and é (letters, a caseless
     * pair), ª (a letter), the no-break space (a space), ² (no decimal
     * digit), µ (a letter), × (no word character). Engine fact the attack
     * rests on: "/(*UCP)(?:\w|\xC9)+$/" exhausts the backtrack limit on 25
     * É and a "!", where "/(?:\w|\xC9)+$/" does not.
     */
    #[Test]
    public function test_ucp_start_option_shapes_proven_safe_survive_latin1_pump_attacks(): void
    {
        $this->assertFalse(@preg_match(PcreInterpreter::pattern('/(*UCP)(?:\w|\xC9)+$/'), str_repeat("\xC9", 25).'!'));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
        $this->assertSame(0, preg_match(PcreInterpreter::pattern('/(?:\w|\xC9)+$/'), str_repeat("\xC9", 25).'!'));

        $patterns = $this->ucpPatterns();
        $analyzer = new RedosAnalyzer();
        $proven = 0;
        foreach ($patterns as $pattern) {
            $proven += RedosProof::Proven === $analyzer->analyze($pattern)->proof ? 1 : 0;
        }
        $this->assertGreaterThan(\count($patterns) / 2, $proven, 'the (*UCP) shapes no longer carry a proof');

        $this->assertNoFalseSafeVerdict(
            $patterns,
            static fn (string $pattern): ?string => self::attack(
                $pattern,
                ['', 'a'],
                ["\xC9", "\xE9", "\xAA", "\xA0", "\xB2", "\xB5", "\xC9\xE9", "a\xC9", "\xC9 ", 'a', 'é'],
                ['', '!', 'a', "\xD7", "\xC9", "\n"],
            ),
        );
    }

    /**
     * The start options the model reads, before shapes over the atoms each
     * may move: a newline convention before the dot, "\N" and the line
     * ends, (*CASELESS_RESTRICT) before k and the Kelvin sign, and the
     * options that change no match. Engine facts the attack rests on:
     * "/(*CR)^(?:.|\n)+$/D" needs 1 023 -> 262 143 steps on 8 then 16 line
     * feeds and a carriage return ("(*NO_JIT)", "(*NO_START_OPT)",
     * "(*NO_AUTO_POSSESS)"), where without (*CR) the dot takes the carriage
     * return and the pattern matches.
     */
    #[Test]
    public function test_start_option_shapes_proven_safe_survive_the_pump_attacks(): void
    {
        $this->assertFalse(@preg_match(PcreInterpreter::pattern('/(*CR)^(?:.|\n)+$/D'), str_repeat("\n", 25)."\r"));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
        $this->assertSame(1, preg_match(PcreInterpreter::pattern('/^(?:.|\n)+$/D'), str_repeat("\n", 25)."\r"));

        $patterns = $this->startOptionPatterns();
        $analyzer = new RedosAnalyzer();
        $proven = 0;
        foreach ($patterns as $pattern) {
            $proven += RedosProof::Proven === $analyzer->analyze($pattern)->proof ? 1 : 0;
        }
        $this->assertGreaterThan(\count($patterns) / 2, $proven, 'the start option shapes no longer carry a proof');

        $this->assertNoFalseSafeVerdict(
            $patterns,
            static fn (string $pattern): ?string => self::attack(
                $pattern,
                ['', 'a'],
                ['a', 'ab', "\n", "\r", "\r\n", "\0", "\x85", 'k', self::KELVIN_SIGN, "a\n", "a\r"],
                ['', '!', 'b', "\n", "\r", "\0"],
            ),
        );
    }

    /**
     * Every inline option letter, set, unset, after a caret and as a bare
     * caret, in every position PCRE reads it from: carried into a later
     * alternative, scoped to a group, taken back at a group end, carried
     * from a conditional's yes branch into its no branch, set inside a
     * lookaround; under global flags that include r and U. No pattern of
     * the family proven safe exhausts the limit. Engine facts the attack
     * rests on: "/x(?i)|^(?:a|A)*$/" needs 65 -> 1 025 -> 16 385 steps on
     * "a"{4, 8, 12}."!", "/^(?:z(?-r)|k|\x{212A})*$/iur" 95 -> 1 535 ->
     * 24 575 on the Kelvin sign ("(*NO_JIT)", "(*NO_START_OPT)").
     */
    #[Test]
    public function test_inline_option_shapes_proven_safe_survive_the_pump_attacks(): void
    {
        $this->assertNoFalseSafeVerdict(
            array_keys($this->inlineOptionPatterns()),
            static fn (string $pattern): ?string => self::attack(
                $pattern,
                ['', 'z', 'y'],
                ['a', 'A', 'k', 'K', self::KELVIN_SIGN, "\n", ' ', "\u{663}", '3', "\u{A0}", "\u{E9}", 'e', 'aa'],
                ['!', '', "\n", 'x'],
                [12, 25],
            ),
        );
    }

    /**
     * The precondition for trusting the net on inline options: it holds a
     * pattern for every letter in every position, the set, unset and caret
     * forms, and global r and U. Before PCRE2 10.43 the engine refuses
     * "(?r)" and the ASCII options, so those letters are absent there.
     */
    #[Test]
    public function test_inline_option_family_covers_every_letter_and_position(): void
    {
        // The family covers every letter only on PCRE2 10.43 and later:
        // before that the engine refuses "(?r)" and the ASCII options.
        $this->requiresPcre2('10.43', 'The inline option family');

        $entries = $this->inlineOptionPatterns();
        $modern = version_compare(explode(' ', \PCRE_VERSION)[0], '10.43', '>=');

        $covered = [];
        $forms = [];
        $globalFlags = '';
        foreach ($entries as $pattern => $entry) {
            $covered[$entry['letter']][$entry['position']] = true;
            $forms[$entry['form']] = true;
            $globalFlags .= substr($pattern, (int) strrpos($pattern, '/') + 1);
        }

        $missing = [];
        foreach (self::OPTION_LETTERS as $letter) {
            $expected = $modern || !\in_array($letter, self::UNICODE_OPTION_LETTERS, true);
            foreach (array_keys(self::OPTION_POSITIONS) as $position) {
                if ($expected !== isset($covered[$letter][$position])) {
                    $missing[] = $letter.' / '.$position;
                }
            }
        }

        $this->assertSame([], $missing);
        $this->assertSame(self::OPTION_FORMS, array_values(array_intersect(self::OPTION_FORMS, array_keys($forms))));
        $this->assertStringContainsString('U', $globalFlags);
        if (\PHP_VERSION_ID >= 80400 && $modern) {
            $this->assertStringContainsString('r', $globalFlags);
        }
    }

    #[Test]
    public function test_corpus_proven_safe_patterns_survive_pump_attacks(): void
    {
        $contents = file_get_contents(\dirname(__DIR__, 3).'/Fixtures/Corpus/lint-expectations.json');
        $this->assertIsString($contents);
        $corpus = json_decode($contents, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($corpus);

        $analyzer = new RedosAnalyzer();
        $sample = [];
        $safe = 0;
        foreach ($corpus as $entry) {
            if (!\is_array($entry) || !\is_string($entry['pattern'] ?? null)) {
                continue;
            }
            $analysis = $analyzer->analyze($entry['pattern']);
            if (RedosProof::Proven === $analysis->proof && RedosComplexity::Linear === $analysis->complexity) {
                $safe++;
                // Every Nth proven-safe pattern, in corpus order: the sample
                // moves with the corpus and the model, and stays fixed
                // within one of each.
                if (0 === $safe % self::CORPUS_STRIDE) {
                    $sample[] = $entry['pattern'];
                }
            }
        }

        $this->assertGreaterThan(100, \count($sample), 'the corpus no longer holds a hundred proven-safe patterns');
        $this->assertNoFalseSafeVerdict($sample, static fn (string $pattern): ?string => self::attack($pattern, ['', 'x'], ['a', '0', "\n", 'ab'], ['', '!', 'b'], [12, 40]));
    }

    #[Test]
    public function test_replayed_witness_reproduces(): void
    {
        $analyzer = new RedosAnalyzer();
        $replayed = 0;
        $hits = [];

        foreach ($this->patterns() as $pattern) {
            if ($replayed >= self::REPLAYED_PATTERNS) {
                break;
            }
            $theoretical = $analyzer->analyze($pattern);
            if (RedosProof::Proven !== $theoretical->proof || RedosComplexity::Exponential !== $theoretical->complexity) {
                continue;
            }

            $analysis = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
            if (true !== $analysis->replayed || null === $analysis->witness) {
                continue;
            }
            $replayed++;

            // The replay runs on the call form its verdict came from: a
            // pattern that can match empty (\K, empty alternatives) only
            // blows up on preg_match() without $matches, where PHP retries
            // an empty match; the confirmation's note says which form that
            // was (measured: such a witness fails from 10 pumps without
            // $matches and never with them).
            $withoutMatches = Confirmation::WITHOUT_MATCHES === ($analysis->confirmation->note ?? null);
            $limit = $analysis->confirmation->backtrackLimit ?? 100_000;
            ini_set('pcre.backtrack_limit', (string) $limit);
            $reproduced = false;
            for ($n = 1; !$reproduced && $n <= self::MAX_PUMPS; $n++) {
                $subject = $analysis->witness->build($n);
                $result = $withoutMatches ? @preg_match(PcreInterpreter::pattern($pattern), $subject) : @preg_match(PcreInterpreter::pattern($pattern), $subject, $matches);
                $reproduced = false === $result && \PREG_BACKTRACK_LIMIT_ERROR === preg_last_error();
            }
            ini_set('pcre.backtrack_limit', '1000000');

            if (!$reproduced) {
                $hits[] = $pattern.': '.$analysis->witness->render().' (backtrack_limit '.$limit.', '.($withoutMatches ? 'without' : 'with').' $matches)';
            }
        }

        $this->assertGreaterThan(0, $replayed, 'no exponential verdict of the net was replayed');
        $this->assertSame([], $hits, \sprintf("%d replayed witnesses do not reproduce:\n%s", \count($hits), implode("\n", $hits)));
    }

    private static function isProvenLinear(RedosAnalysis $analysis): bool
    {
        return RedosProof::Proven === $analysis->proof && RedosComplexity::Linear === $analysis->complexity;
    }

    /**
     * @param list<string>              $patterns
     * @param \Closure(string): ?string $attack
     */
    private function assertNoFalseSafeVerdict(array $patterns, \Closure $attack, bool $requireAttacked = true): void
    {
        $analyzer = new RedosAnalyzer();
        $attacked = 0;
        $hits = [];

        foreach ($patterns as $pattern) {
            if (!self::isProvenLinear($analyzer->analyze($pattern))) {
                continue;
            }
            $attacked++;
            $hit = $attack($pattern);
            if (null !== $hit) {
                $hits[] = $pattern.' on '.$hit;
            }
        }

        if ($requireAttacked) {
            $this->assertGreaterThan(0, $attacked, 'no pattern of the family was judged safe (proven)');
        }
        $this->assertSame([], $hits, \sprintf("%d of %d \"safe (proven)\" patterns exhaust the backtrack limit:\n%s", \count($hits), $attacked, implode("\n", $hits)));
    }

    /**
     * The first input that exhausts the backtrack limit, described, or null.
     * At offset 0 both call forms run; at another offset only the call with
     * $matches exists.
     *
     * @param list<string> $prefixes
     * @param list<string> $pumps
     * @param list<string> $suffixes
     * @param list<int>    $repetitions
     */
    private static function attack(
        string $pattern,
        array $prefixes = self::PREFIXES,
        array $pumps = self::PUMPS,
        array $suffixes = self::SUFFIXES,
        array $repetitions = self::REPETITIONS,
        int $maxLength = self::MAX_INPUT_LENGTH,
        int $offset = 0,
    ): ?string {
        $interpreted = PcreInterpreter::pattern($pattern);
        foreach ($prefixes as $prefix) {
            foreach ($pumps as $pump) {
                foreach ($suffixes as $suffix) {
                    foreach ($repetitions as $count) {
                        $input = $prefix.str_repeat($pump, $count).$suffix;
                        if (\strlen($input) > $maxLength) {
                            continue;
                        }
                        if (false === @preg_match($interpreted, $input, $matches, 0, $offset) && \PREG_BACKTRACK_LIMIT_ERROR === preg_last_error()) {
                            return self::describe($prefix, $pump, $suffix, $count, 0 === $offset ? 'with $matches' : 'with $matches, offset '.$offset);
                        }
                        if (0 === $offset && false === @preg_match($interpreted, $input) && \PREG_BACKTRACK_LIMIT_ERROR === preg_last_error()) {
                            return self::describe($prefix, $pump, $suffix, $count, 'without $matches');
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * Whether the steps on twice the pumps are two to the degree times as
     * many, 0.8 of a degree less for what the lower ones add.
     */
    private static function costs(string $pattern, RedosWitness $witness, int $degree): bool
    {
        foreach (self::COUNTED_PUMPS as $pumps) {
            $steps = self::steps($pattern, $witness, $pumps, self::COUNTED_STEPS);
            if (null !== $steps) {
                return self::exhausts($pattern, $witness, 2 * $pumps, (int) ($steps * 2 ** ($degree - 0.8)));
            }
        }

        return true;
    }

    /**
     * Whether the steps go on being multiplied as they were: on the most
     * pumps they are counted on, a third of them more multiplies the steps
     * nearly as much as the last third did. The ratio of the logarithms is
     * past 0.73, where a power of the pumps gives 0.71 at most. What stands
     * outside the loop settles late in some: they are counted further.
     */
    private static function multiplies(string $pattern, RedosWitness $witness): bool
    {
        $pumps = 1;
        foreach ([self::COUNTED_STEPS, 16 * self::COUNTED_STEPS] as $most) {
            while ($pumps < self::MAX_PUMPS && !self::exhausts($pattern, $witness, $pumps + 1, $most)) {
                $pumps++;
            }

            $third = intdiv($pumps, 3) + 1;
            $few = self::steps($pattern, $witness, $pumps - $third, $most);
            $steps = self::steps($pattern, $witness, $pumps, $most);
            if (null === $few || null === $steps || self::exhausts($pattern, $witness, $pumps + $third, (int) min($steps * ($steps / $few) ** 0.73, 120 * $most))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The steps of the search on the witness: the lowest limit it ends
     * under; null past the most.
     */
    private static function steps(string $pattern, RedosWitness $witness, int $pumps, int $most): ?int
    {
        if (self::exhausts($pattern, $witness, $pumps, $most)) {
            return null;
        }

        $low = 0;
        while ($most - $low > 1) {
            $limit = intdiv($low + $most, 2);
            if (self::exhausts($pattern, $witness, $pumps, $limit)) {
                $low = $limit;
            } else {
                $most = $limit;
            }
        }

        return $most;
    }

    /**
     * Whether the search on the witness, each step counted, takes more than
     * the limit.
     */
    private static function exhausts(string $pattern, RedosWitness $witness, int $pumps, int $limit): bool
    {
        $counted = PcreAttemptSteps::counted($pattern[0].'(*NO_START_OPT)'.substr($pattern, 1));
        $subject = $witness->build($pumps);
        ini_set('pcre.backtrack_limit', (string) $limit);
        $answer = WitnessCall::WithoutMatches === $witness->call ? @preg_match($counted, $subject) : @preg_match($counted, $subject, $matches);
        ini_set('pcre.backtrack_limit', '1000000');

        return false === $answer;
    }

    private static function describe(string $prefix, string $pump, string $suffix, int $repetitions, string $call): string
    {
        return \sprintf(
            '%s . %s x %d . %s (%s)',
            json_encode($prefix, \JSON_THROW_ON_ERROR),
            json_encode($pump, \JSON_THROW_ON_ERROR),
            $repetitions,
            json_encode($suffix, \JSON_THROW_ON_ERROR),
            $call,
        );
    }

    /**
     * The net's patterns: each compiles on the running engine.
     *
     * @return list<string>
     */
    private function patterns(): array
    {
        $patterns = [];
        while (\count($patterns) < self::PATTERNS) {
            $flags = '';
            foreach (['i', 'm', 's', 'u', 'x'] as $flag) {
                if (0 === $this->next(5)) {
                    $flags .= $flag;
                }
            }
            $pattern = '/'.$this->sequence(3).'/'.$flags;
            if (false !== @preg_match($pattern, '') && !\in_array($pattern, $patterns, true)) {
                $patterns[] = $pattern;
            }
        }

        return $patterns;
    }

    /**
     * A loop whose higher-priority branch has its own loop and a tail that
     * may fail, the other branch one character.
     *
     * @return list<string>
     */
    private function deadBranchPatterns(): array
    {
        $shapes = ['(?:X(?:LB)?)+', '(?:LB|X)+', '(?:X|LB)+', '(?:LB|X)*?', '^(?:X(?:LB)?)*$', '(?:X(?:LB)??)+', '(?:XL?B?)+', '(?>X(?:LB)?)+'];
        $characters = ['\w', 'a', '\d', '[a-z]', '.', '\S', '[^-]'];
        $loops = ['\w+', 'a+', '\w*', 'a*?', '\d+', '[a-z]+?', '.+', '\S*'];
        $tails = ['\b-', '\B!', '^', '\A', '\G', '$\n', '(?=-)', '(?!a)', '\b\W', '-', '\b', '(?<=-)', '\z!', 'x'];

        return $this->compilable(self::DEAD_BRANCH_PATTERNS, fn (): string => '/'.strtr($this->pick($shapes), [
            'X' => $this->pick($characters),
            'L' => $this->pick($loops),
            'B' => $this->pick($tails),
        ]).'/'.$this->pick(['', '', 'm', 's', 'U']));
    }

    /**
     * Two to thirty copies of one small atom, written out, anchored, with
     * an optional tail.
     *
     * @return list<string>
     */
    private function writtenOutPatterns(): array
    {
        $atoms = ['a?', '(?:a|a)', '\d{1,3}', '[a-z0-9]{1,8}-?', 'a{0,2}', '(?:a|ab)', '\w?', '(?:a?)', '(?:a|\w)', '1?'];

        return $this->compilable(self::WRITTEN_OUT_PATTERNS, function () use ($atoms): string {
            $copies = 2 + $this->next(29);

            return '/^'.str_repeat($this->pick($atoms), $copies).$this->pick(['', str_repeat('a', $copies), '\d', 'b', '-?']).'$/';
        });
    }

    /**
     * \G and a word-boundary context before an ambiguous loop and a tail,
     * or before a pattern of the general grammar.
     *
     * @return list<string>
     */
    private function offsetPatterns(): array
    {
        $contexts = ['', '\b', '\B', '-', '\b-', '\B-', '(?<=x)', '(?<!x)', '^'];
        $loops = ['(a+)+', '(a|a)+', '(\w+\s?)+', '(a*)*', '(\d+)+', '(.+)+', '(?:[ab]|a)+', '(\w|\d)+', '(a+?)+?'];
        $tails = ['$', '\z', '\b', '\B', '!', 'b', '(?=b)', '(?!a)', '[^a]', '\W'];

        return $this->compilable(self::OFFSET_PATTERNS, fn (): string => 0 === $this->next(2)
            ? '/\G'.$this->pick($contexts).$this->pick($loops).$this->pick($tails).'/'.$this->pick(['', '', 'm', 's', 'i'])
            : '/\G'.$this->pick($contexts).$this->sequence(2).'/'.$this->pick(['', '', 'm', 's', 'i']));
    }

    /**
     * (x)\1+-style shapes: a capturing group, its own backreference and
     * quantifiers around both.
     *
     * @return list<string>
     */
    private function backrefPatterns(): array
    {
        $bodies = ['a', '\w', '[a-z]', '\d', '.', 'ab', '(?:ab|a)', '(a|b)', '[^x]', 'x?'];
        $shells = ['(%s)\1%s', '(%s)%s\1', '((%s)\2)\1%s', '(%s)(\1)%s', '(?:%s(\1))%s', '(%s)\1?\1%s', '(?:(%s)\1)+%s'];

        return $this->compilable(self::BACKREF_PATTERNS, fn (): string => '/'.sprintf(
            $this->pick($shells),
            $this->pick($bodies),
            $this->quantifier(),
            $this->quantifier(),
        ).'/'.$this->pick(['', '', 'i', 'u']));
    }

    /**
     * Shapes kept outside the model: recursion, subroutines, the
     * backtracking verbs, the start options that change what the model does
     * not read and \X, with \R and conditionals, which it reads, among
     * them.
     *
     * @return list<string>
     */
    private function outOfModelPatterns(): array
    {
        // (*UTF) without u, and a newline convention before an anchor that
        // reads a newline.
        $startVerbs = ['(*UTF)%s', '(*UCP)(*CR)%s$', '(*CR)%s\Z', '(*ANY)(?m)^%s', '(*NUL)%s$', '(*CRLF)(?m)%s$'];
        $verbs = ['(*COMMIT)', '(*PRUNE)', '(*SKIP)', '(*FAIL)', '(*SKIP:m)'];
        $cores = ['a+', '\w+', '(a+)+', '(?:ab|a)+', '[a-z]+!', '\d+$', '(\w\w)+', 'a*b*'];

        return $this->compilable(self::OUT_OF_MODEL_PATTERNS, function () use ($startVerbs, $verbs, $cores): string {
            $core = $this->pick($cores);
            $verb = $this->pick($verbs);
            $shell = $this->pick([
                // Start-of-pattern verbs must come first; the others travel.
                \sprintf($this->pick($startVerbs), $core),
                $verb.$core,
                $core.$verb.$this->pick(['b', '', 'c']),
                '(?:'.$verb.$core.')+',
                '(?:a(?R)?)+',
                'a(?R)?'.$core,
                $core.'(?R)?b',
                '(a)(?1)?b',
                '(a)(?1)'.$core,
                '(a)?(?(1)'.$core.'|c)',
                '(a)?(?(1)b|'.$core.')',
                '(a)(?(1)'.$core.')',
                '(\R'.$core.')+!',
                '('.$core.'\R)+',
                '(\R+)+!',
                '\R*'.$core.'$',
                '(\X+)+!',
                '('.$core.'\X)+',
            ]);
            $flags = match (true) {
                str_contains($shell, '\X') => 'u',
                str_starts_with($shell, '(*UTF)') => $this->pick(['', 'i']),
                default => $this->pick(['', '', 'i', 'u']),
            };

            return '/'.$shell.'/'.$flags;
        });
    }

    /**
     * What takes the run of the loops after it, or refuses it, from a few
     * characters on, before loops that read one text in several ways.
     *
     * @return list<string>
     */
    private function guardedPatterns(): array
    {
        $guards = ['(?!.{%d})', '(?!\w{%d})', '(?=.{0,%d}$)', '(?:\w{%d}-?)*+', '(?:[a-f0]{%d}:?)++', '(?>(?:\w{%d})*)', '(?:0{%d}|1)*+', '(?=0{%d})', ''];
        $loops = ['(?:\w+)+', '(?:\w+)*', '\w+\w*', '\d+\d*', '(?:[a-f0]+:?)*', '(?:0|\d)*', '\w*\w*', '(?:0+1?)*'];

        $ends = [['^', '$'], ['^', ';'], ['^(["\'])', '\1$'], ['^(0|)', '\1!']];

        return $this->compilable(self::GUARDED_PATTERNS, function () use ($guards, $loops, $ends): string {
            [$lead, $tail] = $ends[$this->next(\count($ends))];

            return '/'.$lead.\sprintf($this->pick($guards), 2 + $this->next(8)).$this->pick($loops).$tail.'/'.$this->pick(['', '', 'i', 's']);
        });
    }

    /**
     * Three to five loops in a row, over classes that share some characters
     * and not others: one text rarely drives them all.
     *
     * @return list<string>
     */
    private function chainedPatterns(): array
    {
        $loops = ['a*', 'b+', 'c*', '[^a]*', '[^c]+?', '[^b]+', '.+', '\w*', '\w+?', 'a{6,}', '\w{3,}', '[ab]{4,}?'];

        return $this->compilable(self::CHAINED_PATTERNS, function () use ($loops): string {
            $chain = '';
            for ($i = 0, $count = 3 + $this->next(3); $i < $count; $i++) {
                $chain .= $this->pick($loops);
            }

            return '/^'.$chain.$this->pick(['a', 'b', 'c', '!', '$']).'/'.$this->pick(['', 's']);
        });
    }

    /**
     * A loop with two ways to read each letter, both of which its lookahead
     * refuses, before three to six repeats of a least length: a polynomial
     * that costs nothing until the run fills them.
     *
     * @return list<string>
     */
    private function refusedPatterns(): array
    {
        $loops = ['(?:(?!a)a|(?!a)a)*', '(?:(?:(?!a)a)*a)*', '(?:(?=b)a|(?!a)a)*'];
        $repeats = ['a{4,}', 'a{6,}', '[ab]{5,}', 'a{9}', 'a*', '[ab]*?', 'a{8,}?'];

        return $this->compilable(self::REFUSED_PATTERNS, function () use ($loops, $repeats): string {
            $chain = '';
            for ($i = 0, $count = 3 + $this->next(4); $i < $count; $i++) {
                $chain .= $this->pick($repeats);
            }

            return '/^b'.$this->pick($loops).$chain.'c/';
        });
    }

    /**
     * A loop each round of which crosses a lookahead, that lets it by or
     * not, then up to five repeats that read the run, some of a least
     * length, some of a few copies of two ways.
     *
     * @return list<string>
     */
    private function lookaheadPatterns(): array
    {
        $ways = ['a', '[ab]', '(?:a|b)', '(?:a|a)', '(?:a|aa)'];
        $counts = ['', '?', '{0,3}', '{0,15}', '{9}', '{3,}', '{8,}', '*', '+', '*?'];
        $loops = ['(?:(?!a)a|(?!a)a)*', '(?:%sa|(?!a)a)*', '(?:%1$sa|%1$sa)*', '(?:(?:%sa)*a)*'];
        $run = function (int $most) use ($ways, $counts): string {
            $run = '';
            for ($i = $this->next($most + 1); $i > 0; $i--) {
                $run .= $this->pick($ways).$this->pick($counts);
            }

            return $run;
        };

        return $this->compilable(self::LOOKAHEAD_PATTERNS, function () use ($loops, $run): string {
            $lookahead = $this->pick(['(?!', '(?=']).$run(3).$this->pick(['', 'x', '!', 'b']).')';

            return '/^b'.\sprintf($this->pick($loops), $lookahead).$run(5).'c/';
        });
    }

    /**
     * Shapes built from the constructs the model does analyse: branch
     * reset, \K, POSIX classes, scoped and cancelled inline flags.
     *
     * @return list<string>
     */
    private function inModelPatterns(): array
    {
        $atoms = ['a', '\w', '[a-z]', 'k', '\d', '[[:^space:]]', '[[:alnum:][:space:]]', '[[:punct:]]'];
        $posix = ['[[:alpha:]]', '[[:^digit:]]', '[[:xdigit:]]', '[[:word:]]', '[[:lower:]]'];

        return $this->compilable(self::IN_MODEL_PATTERNS, function () use ($atoms, $posix): string {
            $first = $this->pick($atoms);
            $second = $this->pick($atoms);
            $class = $this->pick($posix);
            $shell = $this->pick([
                '^(?|'.$first.'|'.$second.')+$',
                '(?|'.$first.'|'.$second.')+$',
                '\K(?|'.$first.'|'.$second.')+',
                '^(?|('.$first.'+)|('.$second.'?))+$',
                '^\K'.$class.'+$',
                '('.$class.'+)+!',
                '(?i:'.$first.'+)$',
                $first.'(?-i)'.$second.'$',
                '(?i:'.$first.'|'.$second.')+',
                '^(?i:'.$class.')+$',
                '\K^'.$first.'+$',
                '(?|'.$class.'|'.$first.')'.$this->quantifier(),
            ]);

            return '/'.$shell.'/'.$this->pick(['', '', 'i', 'u', 'iu']);
        });
    }

    /**
     * A lone (*UCP), then the cores the start verbs were drawn with, or a
     * loop over two atoms whose sets (*UCP) moves.
     *
     * @return list<string>
     */
    private function ucpPatterns(): array
    {
        $cores = ['a+', '\w+', '(a+)+', '(?:ab|a)+', '[a-z]+!', '\d+$', '(\w\w)+', 'a*b*'];
        $atoms = ['\w', '\W', '\d', '\D', '\s', '\S', '[[:alpha:]]', '[[:punct:]]', '[[:^alnum:]]', '\xC9', '\xE9', '\xAA', '\xA0', '\xB2', '\xB5', 'a', '.', '\b\w'];
        $shells = ['^(?:%s|%s)+$', '(?:%s|%s)+$', '(%s+)+!', '^%s+%s?$', '(?:%s%s?)+$', '^(?:%s|%s)*!'];

        return $this->compilable(self::UCP_PATTERNS, fn (): string => '/(*UCP)'.(0 === $this->next(3)
            ? $this->pick($cores)
            : \sprintf($this->pick($shells), $this->pick($atoms), $this->pick($atoms))).'/'.$this->pick(['', '', 'i', 'u', 'm']));
    }

    /**
     * A start option the model reads before a loop over two atoms it may
     * move, under modifiers that change what the dot, "$" and caseless
     * matching read; those this engine compiles.
     *
     * @return list<string>
     */
    private function startOptionPatterns(): array
    {
        $options = ['(*NO_JIT)', '(*LIMIT_MATCH=1000000)', '(*LIMIT_DEPTH=1000000)', '(*NOTEMPTY)', '(*NOTEMPTY_ATSTART)', '(*NO_AUTO_POSSESS)', '(*NO_START_OPT)', '(*NO_DOTSTAR_ANCHOR)', '(*BSR_ANYCRLF)', '(*LF)', '(*CR)', '(*NUL)', '(*ANYCRLF)', '(*ANY)', '(*CASELESS_RESTRICT)', '(*CR)(*UCP)', '(*NO_JIT)(*ANY)'];
        $atoms = ['.', '\N', '\n', '\r', '\x00', '\x85', 'a', '\w', '[^a]', '\s', 'k', '\x{212A}'];
        $shells = ['^(?:%s|%s)+$', '(?:%s|%s)+b', '(%s+)+!', '^%s*%s*b', '(?:%s%s?)+$', '^(?:%s|%s)*!', '%s+%s'];

        return $this->compilable(self::START_OPTION_PATTERNS, fn (): string => '/'.$this->pick($options)
            .\sprintf($this->pick($shells), $this->pick($atoms), $this->pick($atoms)).'/'.$this->pick(['', '', 's', 'u', 'iu', 'D', 'sD', 'm']));
    }

    /**
     * Caseless unicode folds under /iu: the k, s, a-ring and i letters and
     * their folding partners, inside the shapes that once hid an ambiguity.
     *
     * @return list<string>
     */
    private function foldPatterns(): array
    {
        $letters = ['k', 'K', 's', 'S', 'i', '\x{E5}', '\x{17F}', '\x{212B}', '\x{212A}', '\x{131}', 'é'];
        $shells = ['^(%s+)+!$', '(%s+)+$', '^(%s*)*$', '(%s|%s)+$', '(\w|%s)+$', '(?i:%s+)%s?$', '^(?i:(%s+))+!$', '%s+(%s?)+$', '(?i:[%s%s]+)$', '\x{131}+$', '(%s|\x{131})+$'];

        return $this->compilable(self::FOLD_PATTERNS, fn (): string => '/'.sprintf($this->pick($shells), $this->pick($letters), $this->pick($letters)).'/iu');
    }

    /**
     * One pattern per letter, position and form, its template, global flags
     * and the two atoms the letter moves; those this engine compiles.
     *
     * @return array<string, array{letter: string, position: string, form: string}>
     */
    private function inlineOptionPatterns(): array
    {
        $entries = [];
        foreach (self::OPTION_LETTERS as $letter) {
            foreach (self::OPTION_POSITIONS as $position => $templates) {
                foreach (self::OPTION_FORMS as $form) {
                    [$first, $second] = self::OPTION_ATOMS[$letter];
                    for ($draw = 0; $draw < self::OPTION_DRAWS; $draw++) {
                        $template = $this->pick($templates);
                        $flags = $this->pick(match (true) {
                            'r' === $letter => self::CASELESS_UNICODE_OPTION_FLAGS,
                            \in_array($letter, self::UNICODE_OPTION_LETTERS, true) => self::UNICODE_OPTION_FLAGS,
                            default => self::OPTION_FLAGS,
                        });
                        $pattern = '/'.strtr($template, ['{O}' => \sprintf($form, $letter), '{P}' => $first, '{Q}' => $second]).'/'.$flags;
                        if (false !== @preg_match($pattern, '') && !isset($entries[$pattern])) {
                            $entries[$pattern] = ['letter' => $letter, 'position' => $position, 'form' => $form];
                        }
                    }
                }
            }
        }

        return $entries;
    }

    /**
     * @param \Closure(): string $generate
     *
     * @return list<string>
     */
    private function compilable(int $count, \Closure $generate): array
    {
        $patterns = [];
        for ($attempts = 0; \count($patterns) < $count && $attempts < 20 * $count; $attempts++) {
            $pattern = $generate();
            if (false !== @preg_match($pattern, '') && !\in_array($pattern, $patterns, true)) {
                $patterns[] = $pattern;
            }
        }

        return $patterns;
    }

    private function sequence(int $depth): string
    {
        $sequence = '';
        for ($i = 0, $count = 1 + $this->next(3); $i < $count; $i++) {
            $sequence .= $this->atom($depth);
        }
        if ($depth > 0 && 0 === $this->next(8)) {
            $sequence .= '|'.$this->sequence($depth - 1);
        }

        return $sequence;
    }

    private function atom(int $depth): string
    {
        $roll = $this->next(100);
        if ($depth <= 0 || $roll < 40) {
            return $this->pick(['a', 'a', 'b', 'x', '0', '!', ' ', '\w', '\d', '\s', '.', '[^b]', '[ab]', '\W', '\S', '[[:alpha:]]', '[[:xdigit:]]']).$this->quantifier();
        }
        if ($roll < 48) {
            return $this->pick(['\b', '\B', '^', '$', '\z', '\K']);
        }
        if ($roll < 62) {
            return '('.$this->sequence($depth - 1).')'.$this->quantifier();
        }
        if ($roll < 76) {
            return '(?:'.$this->sequence($depth - 1).'|'.$this->sequence($depth - 1).')'.$this->quantifier();
        }
        if ($roll < 80) {
            return '(?|'.$this->sequence($depth - 1).'|'.$this->sequence($depth - 1).')'.$this->quantifier();
        }
        if ($roll < 84) {
            return '(?:'.$this->sequence($depth - 1).')'.$this->quantifier();
        }
        if ($roll < 90) {
            return '(?>'.$this->sequence($depth - 1).')'.$this->quantifier();
        }
        if ($roll < 96) {
            return $this->pick(['(?=', '(?!', '(?i:']).$this->sequence($depth - 1).')';
        }

        return $this->pick(['(?<=', '(?<!']).$this->pick(['a', 'b', '\w', '\s', '!']).')';
    }

    private function quantifier(): string
    {
        $base = $this->pick(['', '', '', '*', '+', '?', '{m,n}', '{m,}']);
        if ('' === $base) {
            return '';
        }
        if ('{m,n}' === $base) {
            $min = $this->next(3);
            $base = '{'.$min.','.($min + $this->next(3)).'}';
        } elseif ('{m,}' === $base) {
            $base = '{'.$this->next(3).',}';
        }

        return $base.$this->pick(['', '', '?', '+']);
    }

    /**
     * @param non-empty-list<string> $choices
     */
    private function pick(array $choices): string
    {
        return $choices[$this->next(\count($choices))];
    }

    /**
     * An integer in [0, $bound): glibc's LCG constants, the high bits.
     */
    private function next(int $bound): int
    {
        $this->state = ($this->state * 1103515245 + 12345) % 2147483648;

        return ($this->state >> 16) % $bound;
    }
}
