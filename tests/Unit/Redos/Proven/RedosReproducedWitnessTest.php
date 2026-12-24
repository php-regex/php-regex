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

use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Redos\Backtrack\BacktrackProver;
use PHPRegex\Redos\Backtrack\ProofResult;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The witness the analysis publishes is the attack a user pastes: run as
 * PHP runs it, with the start-up optimizations of the engine, it must cost
 * what the verdict says. PCRE2 rejects at once a subject without the code
 * unit every match requires, so the witness holds it where the attempt
 * still fails: in the run a loop before the pump reads, or in a copy of
 * the pump. A pump that goes round a bounded repeat read as unbounded
 * stops at its bound: the witness pumps inside one copy, or widens each
 * copy, until the engine gives up at PHP's default limits.
 */
final class RedosReproducedWitnessTest extends TestCase
{
    private const GIVEN = 'xx_XX.WITNESS';

    private const DEFAULT_LIMIT = '1000000';

    private const MAX_PUMPS = 64;

    /**
     * A search tied to its offset, by the A modifier here, makes one attempt,
     * where the call says: the text costs the call given the offset 1 its
     * class, and one from the start nothing.
     */
    #[Test]
    public function test_a_search_tied_to_its_offset_is_proven_on_a_text_for_that_offset(): void
    {
        $pattern = '/(?<=x)(?:a|a)*b/A';
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1));
        $this->assertGreaterThan(100 * PcreAttemptSteps::steps($counted, 'x'.str_repeat('a', 4), 1), PcreAttemptSteps::steps($counted, 'x'.str_repeat('a', 12), 1), 'Oracle: the steps double with each "a" from the offset 1.');
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, 'x'.str_repeat('a', 24), 100), 'Oracle: a call from the start ends at once.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'"');
        $this->assertSame(RedosComplexity::Exponential, $analysis->complexity);
        $this->assertStringStartsWith('x', (string) $analysis->witness?->build(1));
    }

    /**
     * Engine (PHP 8.4.29, PCRE2 10.50, the interpreter, PHP's default
     * limits): "/^-?(\d+\.?\d*|\.\d+)(:-?(\d+\.?\d*|\.\d+)){0,15}\z/" gives
     * up on "000", fifteen ":000" and a "!", where its copies of ":00"
     * read two ways each and never reach the limit; "/^(-?[a-z]+){1,7}\.json$/i"
     * on 32 "A" and "!n", where "-AA" ends each copy at its hyphen; the
     * third pattern on 40 spaces between its copies.
     */
    #[Test]
    #[DataProvider('provideCountsTheEngineGivesUpOn')]
    public function test_an_exponential_witness_gives_up_at_the_default_limits(string $pattern, string $attack): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $this->assertTrue(self::givesUpOn($interpreted, $attack), \sprintf('Oracle: %s gives up on %s.', $pattern, json_encode($attack)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness);
        $this->assertNotNull(self::givesUpAt($interpreted, $witness->prefix, $witness->pump, $witness->suffix), \sprintf('%s does not give up on its witness %s.', $pattern, $witness->render()));
    }

    /**
     * @return iterable<string, array{pattern: string, attack: string}>
     */
    public static function provideCountsTheEngineGivesUpOn(): iterable
    {
        yield 'copies that read two digits two ways' => ['pattern' => '/^-?(\d+\.?\d*|\.\d+)(:-?(\d+\.?\d*|\.\d+)){0,15}\z/', 'attack' => '000'.str_repeat(':000', 15).'!'];
        yield 'copies split at an optional hyphen' => ['pattern' => '/^(-?[a-z]+){1,7}\.json$/i', 'attack' => str_repeat('A', 32).'!n'];
        $spaces = str_repeat(' ', 40);
        yield 'spaces between three copies' => ['pattern' => '/^([a-z0-9\-*\s]+)((?:\s*\{[!\w\-,\s\*]+\}\s*|\s*\[[!\w\-,\s\*]+\]\s*|\s*\([!\w\-,\s\*]+\)\s*){0,3})(?:;\s*|$)/i', 'attack' => 'a'.$spaces.'{a}'.$spaces.'{a}'.$spaces.'{a}'.$spaces.'!'];
    }

    /**
     * Engine (PHP 8.4.29, PCRE2 10.50, the interpreter, steps counted
     * without auto-possession, start-up optimizations on): the first
     * pattern takes 852 then 45,892 steps on ".}{", 16 then 64 spaces and
     * a "!"; the second 178 then 2,218 on '<img src>="/', the spaces and a
     * "!". Without a "}", or a ">", PCRE2 rejects the subject at once.
     */
    #[Test]
    #[DataProvider('provideRunsBeforeTheRequiredCodeUnit')]
    public function test_a_polynomial_witness_holds_the_code_unit_pcre_requires(string $pattern, string $lead, string $pump, string $after): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $fewer = PcreAttemptSteps::steps($counted, $lead.str_repeat($pump, 16).$after);
        $more = PcreAttemptSteps::steps($counted, $lead.str_repeat($pump, 64).$after);
        $this->assertGreaterThan(8 * $fewer, $more, \sprintf('Oracle: %s grows on %s and pumps of %s.', $pattern, json_encode($lead), json_encode($pump)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Polynomial], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness);
        $fewer = PcreAttemptSteps::steps($counted, $witness->prefix.str_repeat($witness->pump, 16).$witness->suffix);
        $more = PcreAttemptSteps::steps($counted, $witness->prefix.str_repeat($witness->pump, 64).$witness->suffix);
        $this->assertGreaterThan(8 * $fewer, $more, \sprintf('%s takes %d then %d steps on its witness %s.', $pattern, $fewer, $more, $witness->render()));
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, pump: string, after: string}>
     */
    public static function provideRunsBeforeTheRequiredCodeUnit(): iterable
    {
        yield 'a brace the first run reads' => ['pattern' => '/(\.[^{]+)\s*\{\s*([^}]+)\s*}/m', 'lead' => '.}{', 'pump' => ' ', 'after' => '!'];
        yield 'an angle bracket a run between two literals reads' => ['pattern' => '#<img[^>]+src[^=]*=\"\/([^>]*?[^>]*)>#sim', 'lead' => '<img src>="/', 'pump' => ' ', 'after' => '!'];
        // The run reads whatever stands before the code unit, up to a line
        // break the dot does not cross, or a quote the class leaves out.
        yield 'a brace after a line break' => ['pattern' => '/{(field|fieldgroup)\s+(.*?)}/i', 'lead' => '{field', 'pump' => ' ', 'after' => "!\n}"];
        yield 'a brace after a line break and a character' => ['pattern' => '/\{\s*(.*?)\s*\}/', 'lead' => '{', 'pump' => ' ', 'after' => "!\n!}"];
        yield 'a parenthesis after a quote and a character' => ['pattern' => '/(\b)url\s*\(\s*[\'"]?([^\'"\)]*)[\'"]?\s*\)/i', 'lead' => 'url(', 'pump' => ' ', 'after' => '!"!)'];
        // PCRE2 looks for the code unit after the one the match starts with.
        yield 'a slash the match starts with' => ['pattern' => '~/\*\s*(.*?)\s*\*/~', 'lead' => '/*', 'pump' => ' ', 'after' => '!/'];
        yield 'a slash the match starts with, lazy by default' => ['pattern' => '~/\*(.*\[VARIABLE[0-9]*\].*)\*/~imsU', 'lead' => '/*', 'pump' => '[VARIABLE]', 'after' => '/'];
    }

    /**
     * A count whose copies each end at a dot reads its input in a bounded
     * number of ways, however long the run of digits a copy holds: the
     * pump the model finds, through the count read as unbounded, takes 78
     * steps on 16 copies and on 64 (the interpreter, without
     * auto-possession), and the engine never gives up. It is no
     * exponential proof.
     */
    #[Test]
    #[DataProvider('provideCountsWhoseCopiesEndApart')]
    public function test_a_count_whose_copies_end_apart_is_not_proven_exponential(string $pattern, string $pump, string $after): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $this->assertSame(PcreAttemptSteps::steps($counted, str_repeat($pump, 16).$after), PcreAttemptSteps::steps($counted, str_repeat($pump, 64).$after), 'Oracle: the steps do not grow with the copies.');
        $this->assertNull(self::givesUpAt(PcreInterpreter::pattern($pattern), '', $pump, $after), 'Oracle: the engine never gives up.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNotSame(RedosComplexity::Exponential, $analysis->complexity, $pattern.' is "'.$analysis->headline().'".');
        $this->assertNotSame(RedosSeverity::Critical, $analysis->severity);
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, after: string}>
     */
    public static function provideCountsWhoseCopiesEndApart(): iterable
    {
        yield 'digits ending at a dot' => ['pattern' => '/^(?:0*[0-9]?[0-9]\.){1,3}x/', 'pump' => '000.', 'after' => '!x'];
        yield 'an address of four numbers' => ['pattern' => '/^(?:(?:0*25[0-5]|0*2[0-4][0-9]|0*1[0-9][0-9]|0*[0-9]?[0-9])\.){3}(?:0*25[0-5]|0*2[0-4][0-9]|0*1[0-9][0-9]|0*[0-9]?[0-9])$|^(?:(?:0*25[0-5]|0*2[0-4][0-9]|0*1[0-9][0-9]|0*[0-9]?[0-9])\.){1,3}\*$/', 'pump' => '000.', 'after' => '!*'];
    }

    /**
     * A witness no failing subject can give the code unit PCRE2 requires,
     * as any ";" lets "[^;]+;" match, is published as the model built it,
     * however many repairs there are to try.
     */
    #[Test]
    #[DataProvider('provideWitnessesNoSubjectRepairs')]
    public function test_a_witness_no_subject_can_repair_is_published_as_the_model_built_it(string $pattern, string $lead, string $expected): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $this->assertSame(0, @preg_match($interpreted, $lead.str_repeat(' ', 64)), 'PCRE2 rejects the witness without the ";".');
        $this->assertSame(1, @preg_match($interpreted, $lead.str_repeat(' ', 64).';'), 'A ";" lets the pattern match.');
        $this->assertSame(1, @preg_match($interpreted, $lead.str_repeat(' ', 32).';'.str_repeat(' ', 32).'!'), 'Wherever it stands in the run.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof);
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity);
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness);
        $this->assertSame($expected, $analysis->witness->render());
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, expected: string}>
     */
    public static function provideWitnessesNoSubjectRepairs(): iterable
    {
        yield 'a short prefix' => ['pattern' => '/^color\s*:\s*[^;]+;/', 'lead' => 'color:', 'expected' => '"color:" . " " x n, n >= 4994'];
        $word = str_repeat('abcdefghij', 7);
        yield 'a prefix with more places than repairs tried' => ['pattern' => '/^'.$word.'\s*:\s*[^;]+;/', 'lead' => $word.':', 'expected' => '"'.$word.':" . " " x n, n >= 4929'];
    }

    /**
     * What stands before the loop takes the run from a few pumps on, or
     * refuses it: "(?:\d{4}-?)*+" leaves three digits at most to the loops
     * after it, and "(?!.{9})" ends the attempt on nine characters. The
     * engine reads the text once at most, and nothing is proven slow.
     */
    #[Test]
    #[DataProvider('provideLoopsTheEngineNeverRuns')]
    public function test_a_loop_the_engine_never_runs_on_a_long_text_is_not_proven_slow(string $pattern, string $lead, string $pump, string $after): void
    {
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1));
        $steps = [PcreAttemptSteps::steps($counted, $lead.str_repeat($pump, 16).$after), PcreAttemptSteps::steps($counted, $lead.str_repeat($pump, 32).$after)];
        $this->assertLessThanOrEqual(2 * $steps[0], $steps[1], \sprintf('Oracle: %d then %d steps on 16 then 32 pumps.', ...$steps));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNotSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'" with the witness '.($analysis->witness?->render() ?? 'none'));
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, pump: string, after: string}>
     */
    public static function provideLoopsTheEngineNeverRuns(): iterable
    {
        yield 'digits taken by fours' => ['pattern' => '/^(?:\d{4}-?)*+(?:\d+)+$/', 'lead' => '', 'pump' => '0', 'after' => '!'];
        yield 'hexadecimal digits taken by fours' => ['pattern' => '/^(?:[a-f\d]{4}:?)++(?:[a-f\d]+:?)*$/i', 'lead' => '0000', 'pump' => '0', 'after' => '!'];
        yield 'eight characters at most before an exponential loop' => ['pattern' => '/^(?!.{9})(?:\w+)*$/', 'lead' => '', 'pump' => '0', 'after' => '!'];
        yield 'four digits at most before two loops' => ['pattern' => '/^(?!\d{5})\d+\d*;/', 'lead' => '', 'pump' => '0', 'after' => '!;'];
        yield 'digits taken by fours, before a reference' => ['pattern' => '/^(["\'])(?:\d{4}-?)*+(?:\d+)+\1$/', 'lead' => '"', 'pump' => '0', 'after' => '!'];
        yield 'eight characters at most, before a reference' => ['pattern' => '/^(["\'])(?!.{9})\w*\w*\1$/', 'lead' => '"', 'pump' => '0', 'after' => '!'];
        yield 'a run an atomic group takes, between references' => ['pattern' => '/(a|)(?>(\1)+)((\w+)\1)*\b/', 'lead' => '', 'pump' => 'a', 'after' => '!'];
        // The attempt matches: "([bc]*)" reads the run once, whatever the
        // lookahead before it leaves.
        yield 'a run the attempt matches on' => ['pattern' => '/^(?=([bc][bc]){3})(([bc]*))*c/i', 'lead' => 'C', 'pump' => 'B', 'after' => 'c!'];
    }

    /**
     * A polynomial costs its degree on the witness: twice the pumps take
     * about two to the degree times as many steps. "^b+.+\w*c" costs the
     * square of the run on "bc" and "b" repeated, where "\w*" stops at the
     * "c", and its cube on "b" alone.
     */
    #[Test]
    #[DataProvider('provideDegrees')]
    public function test_a_polynomial_costs_its_degree_on_the_witness(string $pattern, int $degree, bool $isLowerBound): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, $degree, $isLowerBound], [$analysis->proof, $analysis->degree, $analysis->isLowerBound], $pattern.' is "'.$analysis->headline().'".');
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness);

        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1));
        $steps = [PcreAttemptSteps::steps($counted, $analysis->witness->build(32)), PcreAttemptSteps::steps($counted, $analysis->witness->build(64))];
        $this->assertGreaterThan(2 ** ($degree - 0.5), $steps[1] / $steps[0], \sprintf('Oracle: %s takes %d then %d steps on 32 then 64 pumps of %s.', $pattern, $steps[0], $steps[1], $analysis->witness->render()));
    }

    /**
     * @return iterable<string, array{pattern: string, degree: int, isLowerBound: bool}>
     */
    public static function provideDegrees(): iterable
    {
        yield 'three runs, on a text all of them read' => ['pattern' => '/^b+.+\w*c/s', 'degree' => 3, 'isLowerBound' => false];
        yield 'four runs, the third lazy' => ['pattern' => '/^c*[^a]*[^c]+?.+a/s', 'degree' => 3, 'isLowerBound' => true];
    }

    /**
     * A bounded repeat takes so many copies at most, and adds no degree to
     * the loop beside it: the attempt costs what it reads, twenty times
     * over.
     */
    #[Test]
    public function test_the_copies_of_a_bounded_repeat_add_no_degree(): void
    {
        $pattern = '/^(?:(?:.|b\w{1,20}?|[bc])(?:[bc])*?[^a]{1,20})[ab]c/D';
        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1));
        $steps = [PcreAttemptSteps::steps($counted, str_repeat('b', 128).'!c'), PcreAttemptSteps::steps($counted, str_repeat('b', 256).'!c')];
        $this->assertLessThan(2.5 * $steps[0], $steps[1], \sprintf('Oracle: %d then %d steps on 128 then 256 "b".', ...$steps));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNotSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'"');
    }

    /**
     * Without the pattern, the engine is asked nothing: the witness of the
     * model is kept, and a pump through a bounded repeat read as unbounded
     * is not proven.
     */
    #[Test]
    public function test_a_tree_proven_without_its_pattern_asks_the_engine_nothing(): void
    {
        $repaired = '#<img[^>]+src[^=]*=\"\/([^>]*?[^>]*)>#sim';
        $counted = PcreAttemptSteps::counted($repaired);
        $this->assertSame(1, PcreAttemptSteps::steps($counted, '<IMG'.str_repeat('!SRC="/', 64).'!src'), 'PCRE2 rejects the model\'s witness at once.');
        $bounded = '/^(?:a|a){1,40}$/';
        $this->assertTrue(self::givesUpOn($bounded, str_repeat('a', 40).'!'), 'PHP gives up on the bounded repeat.');

        $options = new RedosOptions();
        $prover = new BacktrackProver($options->maxStates, $options->maxSteps, $options->boundedRepeatCutoff);
        $parser = RegexParser::create(['cache' => null]);

        $result = $prover->prove($parser->parse($repaired))->result;
        $this->assertInstanceOf(ProofResult::class, $result);
        $this->assertSame(['<IMG', '!SRC="/', '!src'], [$result->prefix, $result->pump, $result->suffix]);

        $outcome = $prover->prove($parser->parse($bounded));
        $this->assertNull($outcome->result);
        $this->assertInstanceOf(ModelLimitException::class, $outcome->limit);
    }

    /**
     * Under tables of a locale the machine cannot set, the engine cannot
     * be asked under them: the witness of the model is published.
     */
    #[Test]
    public function test_a_witness_under_tables_the_machine_cannot_set_is_published_unasked(): void
    {
        $this->assertFalse(@setlocale(\LC_CTYPE, self::GIVEN), 'The machine cannot set the locale.');
        $table = '';
        for ($byte = 0; $byte < 256; $byte++) {
            $table .= \chr(Ascii::isAlpha(\chr($byte)) ? $byte ^ 0x20 : $byte);
        }
        CharacterTables::useTables(self::GIVEN, $table);

        $analysis = Regex::create(['cache' => null, 'locale' => self::GIVEN])->redos('/(?:j|J)+$/iu');

        $this->assertSame(RedosSeverity::Critical, $analysis->severity, $analysis->headline());
        $this->assertSame(RedosProof::Proven, $analysis->proof);
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness);
        $this->assertSame('"JJ" x n . "!"', $analysis->witness->render());
    }

    /**
     * The first count of pumps up to 64 on which preg_match() gives up at
     * PHP's default backtrack limit; null when none does. The ini value is
     * restored whatever happens.
     */
    private static function givesUpAt(string $pattern, string $prefix, string $pump, string $suffix): ?int
    {
        for ($pumps = 1; $pumps <= self::MAX_PUMPS; $pumps++) {
            if (self::givesUpOn($pattern, $prefix.str_repeat($pump, $pumps).$suffix)) {
                return $pumps;
            }
        }

        return null;
    }

    /**
     * Whether preg_match() gives up on the subject at PHP's default
     * backtrack limit. The ini value is restored whatever happens.
     */
    private static function givesUpOn(string $pattern, string $subject): bool
    {
        $previous = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', self::DEFAULT_LIMIT);

        try {
            return false === @preg_match($pattern, $subject) && \PREG_BACKTRACK_LIMIT_ERROR === preg_last_error();
        } finally {
            ini_set('pcre.backtrack_limit', false === $previous ? self::DEFAULT_LIMIT : $previous);
        }
    }
}
