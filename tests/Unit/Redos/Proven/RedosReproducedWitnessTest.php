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

use PHPRegex\Cli\Command\RedosArguments;
use PHPRegex\Cli\Command\RedosInput;
use PHPRegex\Linter\RedosFinding;
use PHPRegex\Linter\RedosVerdict;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Redos\Backtrack\BacktrackProver;
use PHPRegex\Redos\Backtrack\ProofResult;
use PHPRegex\Redos\Backtrack\WitnessReplayer;
use PHPRegex\Redos\ConfirmationOptions;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\NoRepetitions;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The witness the analysis publishes is the attack a user pastes: run as
 * PHP runs it, with the start-up optimizations of the engine, it must cost
 * what the verdict says. A pump that goes round a bounded repeat read as
 * unbounded stops at its bound: the witness pumps inside one copy, or widens
 * each copy, until the engine gives up at PHP's default limits.
 *
 * PCRE2 looks for the last code unit a match needs, after the one the match
 * starts with, before it tries the pattern: it tries nothing on a subject
 * without it. So the witness holds it where the attempt still fails: in the
 * run a loop before the pump reads, in a copy of the pump, or, where that
 * character ends the match wherever it stands after the loop, on the way
 * into the loop: a doubled quote for a quoted string.
 *
 * It looks on a subject under 5,000 code units, 5,000,000 where the match may
 * start anywhere: "/<[\w-]+[^>]*>/" costs nothing on "<" . "-" x n until
 * then, and no text that holds the ">" is slow. The witness says from which n
 * on it is an attack.
 */
final class RedosReproducedWitnessTest extends TestCase
{
    use PcreGates;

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
        $this->assertSame(self::rendered($expected), $analysis->witness->render());
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, expected: string}>
     */
    public static function provideWitnessesNoSubjectRepairs(): iterable
    {
        yield 'a short prefix' => ['pattern' => '/^color\s*:\s*[^;]+;/', 'lead' => 'color:', 'expected' => '"color:" . " " x n, n >= 4994 (499995 under the JIT)'];
        $word = str_repeat('abcdefghij', 7);
        yield 'a prefix with more places than repairs tried' => ['pattern' => '/^'.$word.'\s*:\s*[^;]+;/', 'lead' => $word.':', 'expected' => '"'.$word.':" . " " x n, n >= 4929 (499930 under the JIT)'];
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
        // lookahead before it leaves, and whatever follows the run.
        yield 'a run the attempt matches on' => ['pattern' => '/^(?=([bc][bc]){3})(([bc]*))*(?:c|\z|[^bc])/i', 'lead' => 'C', 'pump' => 'B', 'after' => 'c!'];
    }

    /**
     * A polynomial costs its degree on the witness: twice the pumps take
     * about two to the degree times as many steps. "^b+.+\w*c" costs the
     * square of the run on "bc" and "b" repeated, where "\w*" stops at the
     * "c", and its cube on "b" alone, once PCRE2 looks for no "c" first.
     */
    #[Test]
    #[DataProvider('provideDegrees')]
    public function test_a_polynomial_costs_its_degree_on_the_witness(string $pattern, string $pump, int $degree, bool $isLowerBound): void
    {
        $unoptimized = '/(*NO_START_OPT)'.substr($pattern, 1);
        $this->assertEqualsWithDelta($degree, PcreAttemptSteps::degree($unoptimized, '', $pump, ''), 0.3, 'Oracle: '.$pattern.' costs that power of the run.');
        $this->assertEqualsWithDelta(2, PcreAttemptSteps::degree('/(*NO_START_OPT)^b+.+\w*c/s', 'bc', 'b', ''), 0.3, 'Oracle: a "c" ahead of the run stops one loop of the first row.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, $degree, $isLowerBound], [$analysis->proof, $analysis->degree, $analysis->isLowerBound], $pattern.' is "'.$analysis->headline().'".');
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness);

        $counted = PcreAttemptSteps::counted('/(*NO_START_OPT)'.substr($pattern, 1));
        $steps = [PcreAttemptSteps::steps($counted, $analysis->witness->build(32)), PcreAttemptSteps::steps($counted, $analysis->witness->build(64))];
        $this->assertGreaterThan(2 ** ($degree - 0.5), $steps[1] / $steps[0], \sprintf('Oracle: %s takes %d then %d steps on 32 then 64 pumps of %s.', $pattern, $steps[0], $steps[1], $analysis->witness->render()));
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, degree: int, isLowerBound: bool}>
     */
    public static function provideDegrees(): iterable
    {
        yield 'three runs, on a text all of them read' => ['pattern' => '/^b+.+\w*c/s', 'pump' => 'b', 'degree' => 3, 'isLowerBound' => false];
        yield 'four runs, the third lazy' => ['pattern' => '/^c*[^a]*[^c]+?.+a/s', 'pump' => '!', 'degree' => 3, 'isLowerBound' => true];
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
     * PCRE2 tries nothing on a text without the character the match ends
     * with, and matches at one that stands alone after the loop: a doubled
     * one on the way into the loop is read as a pair, and lets every way of
     * the run fail.
     */
    #[Test]
    #[DataProvider('provideLoopsThatReadTheCharacterInPairs')]
    public function test_the_way_into_the_loop_reads_the_required_character(string $pattern, string $prefix, string $pump, string $idle): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $this->assertTrue(self::givesUpOn($interpreted, $prefix.str_repeat($pump, 40)), 'Oracle: PHP gives up on '.$pattern.' after the doubled character.');
        $this->assertSame(0, preg_match($interpreted, $idle.str_repeat($pump, 40)), 'Oracle: it fails at once after the first one alone.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $message = $pattern.' is "'.$analysis->headline().'"';

        $this->assertSame(RedosProof::Proven, $analysis->proof, $message);
        $this->assertSame(RedosComplexity::Exponential, $analysis->complexity, $message);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $message);
        $message .= ' on '.$witness->render();
        $this->assertSame($prefix, $witness->prefix, $message);

        // PHP gives up on the witness at its default limits, and fails at
        // once on the same run after the first character alone.
        $gaveUp = @preg_match(PcreInterpreter::pattern($pattern), $witness->build(40));
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], [$gaveUp, preg_last_error()], 'Oracle: '.$message);
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $idle.str_repeat($witness->pump, 40)), 'Oracle: '.$message);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, pump: string, idle: string}>
     */
    public static function provideLoopsThatReadTheCharacterInPairs(): iterable
    {
        yield 'a quoted string, quotes doubled' => ['pattern' => '/"(?:[^"]|""|\\\\.)*"/s', 'prefix' => '"""', 'pump' => '\\\\\\', 'idle' => '"'];
        yield 'letters' => ['pattern' => '/a(?:[^b]|bb|c)*b/', 'prefix' => 'abb', 'pump' => 'c', 'idle' => 'a'];
        yield 'letters of either case' => ['pattern' => '/a(?:[^b]|bb|c)*b/i', 'prefix' => 'ABB', 'pump' => 'C', 'idle' => 'a'];
    }

    #[Test]
    #[DataProvider('provideTextsPastTheCap')]
    public function test_a_text_without_the_last_code_unit_says_from_when_it_costs(string $pattern, string $rendered, int $minRepetitions, ?int $minRepetitionsUnderJit): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);

        $counted = PcreAttemptSteps::counted($pattern);
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, $witness->build($minRepetitions - 1), 1_000), 'Oracle: '.$pattern.' stops at once, one repetition short.');
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $witness->build($minRepetitions), 1_000), 'Oracle: '.$pattern.' is tried from there on.');
        if (self::runsTheJit()) {
            if (null === $minRepetitionsUnderJit) {
                $this->assertSame(0, preg_match($pattern, $witness->build(250_000)), 'Oracle: the JIT stops at once on 500,000 bytes.');
                $this->assertFalse(@preg_match($pattern, $witness->build(250_001)));
                $this->assertSame(\PREG_JIT_STACKLIMIT_ERROR, preg_last_error(), 'Oracle: it tries '.$pattern.' from there on, and has no room for it.');
            } else {
                $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($pattern, $witness->build($minRepetitionsUnderJit - 1), 300), 'Oracle: the JIT stops at once on '.$pattern.', one repetition short.');
                $this->assertFalse(PcreAttemptSteps::searchUnderLimit($pattern, $witness->build($minRepetitionsUnderJit), 300), 'Oracle: it tries '.$pattern.' from there on.');
            }
        }

        $rendered = self::rendered($rendered);
        $minRepetitionsUnderJit = self::runsTheJit() ? $minRepetitionsUnderJit : null;
        $this->assertSame($rendered, $witness->render());
        $this->assertSame([$minRepetitions, $minRepetitionsUnderJit], [$witness->minRepetitions, $witness->minRepetitionsUnderJit]);
        $this->assertSame([$minRepetitions, $minRepetitionsUnderJit], [$witness->toArray()['min_repetitions'], $witness->toArray()['min_repetitions_under_jit']]);
        $this->assertSame('Attack: '.str_replace('<', '\x3C', $rendered), RedosFinding::details($analysis, null)[1]);
        $this->assertFalse($analysis->isSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, rendered: string, minRepetitions: int, minRepetitionsUnderJit: int|null}>
     */
    public static function provideTextsPastTheCap(): iterable
    {
        yield 'a tag, anywhere' => ['pattern' => '/<[\w-]+[^>]*>/', 'rendered' => '"<" . "-" x n, n >= 4999999 (500000 under the JIT)', 'minRepetitions' => 4_999_999, 'minRepetitionsUnderJit' => 500_000];
        yield 'a rule, with a text after the spaces' => ['pattern' => '/@media[\s]+([^\{]*)\{/i', 'rendered' => '"@MEDIA" . " " x n . "!@media", n >= 4999987 (499988 under the JIT)', 'minRepetitions' => 4_999_987, 'minRepetitionsUnderJit' => 499_988];
        yield 'a tag, at the start' => ['pattern' => '/^<[\w-]+[^>]*>/', 'rendered' => '"<" . "-" x n, n >= 4999 (500000 under the JIT)', 'minRepetitions' => 4_999, 'minRepetitionsUnderJit' => 500_000];
        yield 'an exponential loop, at the start' => ['pattern' => '/^(?:a|[^b])+b/', 'rendered' => '"aa" x n, n >= 2500 (not known under the JIT)', 'minRepetitions' => 2_500, 'minRepetitionsUnderJit' => null];
        // The attempt starts after the "0": it counts the length from there.
        yield 'a match that looks at the character before it' => ['pattern' => '/\b\n[^x]+(a*)x/i', 'rendered' => '"0\n" . "A" x n, n >= 4999999 (500000 under the JIT)', 'minRepetitions' => 4_999_999, 'minRepetitionsUnderJit' => 500_000];
    }

    /**
     * The input the command line builds costs what the verdict says: it
     * holds the pumps from which the text does. One of 5,000,000 bytes is no
     * input to run nor to read: the command says how long the attack is, and
     * "debug" shows it above.
     */
    #[Test]
    public function test_the_input_built_for_a_pattern_costs_what_its_witness_does(): void
    {
        $searched = '/<[\w-]+[^>]*>/';
        $attack = '<'.str_repeat('-', 4_999_999);
        $counted = PcreAttemptSteps::counted($searched);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $attack, 1_000), 'Oracle: '.$searched.' is tried on it.');
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, substr($attack, 0, -1), 1_000), 'Oracle: '.$searched.' stops at once on a byte less.');

        $input = RedosInput::from(new RedosArguments($searched), Regex::create());
        $this->assertInstanceOf(RedosInput::class, $input, $searched);
        $this->assertSame('default', $input->source);
        $this->assertSame('The attack needs an input of 5000000 bytes, too long to run here; using default.', $input->note);
        $this->assertNull(RedosInput::forAnalysis((new RedosAnalyzer())->analyze($searched), ''), $searched);

        foreach (['/^<[\w-]+[^>]*>/' => 5_000, '/^(?:a|[^b])+b/' => 5_000] as $pattern => $bytes) {
            $input = RedosInput::from(new RedosArguments($pattern), Regex::create());
            $this->assertInstanceOf(RedosInput::class, $input, $pattern);
            $this->assertSame('auto', $input->source);
            $this->assertSame($bytes, \strlen($input->subject), $pattern);
            $counted = PcreAttemptSteps::counted($pattern);
            $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $input->subject, 1_000), 'Oracle: '.$pattern.' is tried on it.');
            $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, substr($input->subject, 0, -1), 1_000), 'Oracle: '.$pattern.' stops at once on a byte less.');

            $shown = RedosInput::forAnalysis((new RedosAnalyzer())->analyze($pattern), '');
            $this->assertSame($input->subject, $shown, $pattern);
        }
    }

    /**
     * Two frames for each of 5,000 letters go past the recursion limit a
     * replay sets, a tenth of PHP's, before they reach its backtrack limit:
     * the replay says so, and confirms nothing. Under a limit that lets the
     * backtracks be counted, it confirms.
     */
    #[Test]
    public function test_a_replay_the_recursion_limit_stops_confirms_nothing(): void
    {
        $pattern = '/^(?:a|[^b])+b/';
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 4_999)), 'Oracle: it stops at once on a byte less.');
        $this->assertFalse(@preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 5_000)));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), 'Oracle: PHP gives up at its default limits.');

        $analysis = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));

        $this->assertFalse($analysis->replayed);
        $this->assertSame(RedosSeverity::Critical, $analysis->severity);
        $sample = $analysis->confirmation?->samples[0];
        $this->assertSame([5_000, \PREG_RECURSION_LIMIT_ERROR], [$sample?->inputLength, $sample?->pregErrorCode]);
        $this->assertSame(['Attack: '.self::rendered('"aa" x n, n >= 2500 (not known under the JIT)'), 'Not reproduced on PCRE2 '.$analysis->pcreVersion.': the replay stops at its recursion_limit 10000 first, at length 5000.'], RedosVerdict::evidence($analysis));

        $deeper = new ConfirmationOptions(recursionLimit: 100_000);
        $analysis = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low, $deeper));
        $this->assertTrue($analysis->replayed);
        $this->assertSame(['Attack: '.self::rendered('"aa" x n, n >= 2500 (not known under the JIT)'), 'Replayed on PCRE2 '.$analysis->pcreVersion.': preg_match fails from length 5000 (backtrack_limit 100000, JIT off).'], RedosVerdict::evidence($analysis));

        // A text the replay finds past the cap says from which n it costs.
        [$confirmation, $reproduced] = (new WitnessReplayer())->replay($pattern, [new RedosWitness('', 'aaa', '', false, minRepetitions: NoRepetitions::NotKnown, minRepetitionsUnderJit: NoRepetitions::NotAsked)], $deeper, false);
        $this->assertTrue($confirmation->confirmed);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $confirmation->samples[0]->pregErrorCode);
        $this->assertSame([0, \PREG_BACKTRACK_LIMIT_ERROR], [preg_match(PcreInterpreter::pattern($pattern), str_repeat('aaa', 1_666)), false === @preg_match(PcreInterpreter::pattern($pattern), str_repeat('aaa', 1_667)) ? preg_last_error() : null], 'Oracle: at its default limits too.');
        $this->assertSame([1_667, null], [$reproduced?->minRepetitions, $reproduced?->minRepetitionsUnderJit], 'The JIT was not asked.');
        $this->assertSame([null, NoRepetitions::NotAsked], [$reproduced?->noRepetitions, $reproduced?->noRepetitionsUnderJit]);
        // One the proof gave its numbers to keeps them.
        [, $reproduced] = (new WitnessReplayer())->replay($pattern, [new RedosWitness('', 'aa', '', false, minRepetitions: 2_500, minRepetitionsUnderJit: 250_001)], $deeper, false);
        $this->assertSame([2_500, 250_001], [$reproduced?->minRepetitions, $reproduced?->minRepetitionsUnderJit]);
    }

    /**
     * A check of three hundred characters stops the attempt on fewer, and
     * the recursion limit of a replay on the five thousand it goes on to:
     * the witness says from which length it costs, and that one is replayed.
     */
    #[Test]
    public function test_a_witness_is_replayed_on_the_length_it_costs_from(): void
    {
        $pattern = '/^(\w)*(\w)*(?:a|[^b])+(?>.{300})!/';
        $ends = [];
        $previous = [ini_get('pcre.backtrack_limit'), ini_get('pcre.recursion_limit')];

        try {
            ini_set('pcre.backtrack_limit', '100000');
            ini_set('pcre.recursion_limit', '10000');
            foreach ([64, 149, 150, 2_499] as $times) {
                $ends[$times] = [@preg_match(PcreInterpreter::pattern($pattern), str_repeat('aa', $times)."\n!"), preg_last_error()];
            }
        } finally {
            ini_set('pcre.backtrack_limit', (string) $previous[0]);
            ini_set('pcre.recursion_limit', (string) $previous[1]);
        }

        $this->assertSame([64 => [0, \PREG_NO_ERROR], 149 => [0, \PREG_NO_ERROR], 150 => [false, \PREG_BACKTRACK_LIMIT_ERROR], 2_499 => [false, \PREG_RECURSION_LIMIT_ERROR]], $ends, 'Oracle: what PHP answers under the limits of a replay.');

        $analysis = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));

        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(150, $analysis->witness?->minRepetitions);
        $this->assertTrue($analysis->replayed);
        $sample = $analysis->confirmation?->samples[0];
        $this->assertSame([302, \PREG_BACKTRACK_LIMIT_ERROR], [$sample?->inputLength, $sample?->pregErrorCode]);
    }

    /**
     * A linear loop goes as deep as an exponential one: the recursion limit
     * stops both, and tells nothing of the cost.
     */
    #[Test]
    public function test_the_recursion_limit_alone_does_not_confirm_a_linear_loop(): void
    {
        $pattern = '/^(?:a|b)+c/';
        foreach ([5_000, 20_000] as $length) {
            $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', $length)), 'Oracle: PHP answers under its default limits.');
        }

        [$confirmation, $reproduced] = (new WitnessReplayer())->replay($pattern, [new RedosWitness('', 'a', '', false)], new ConfirmationOptions(), false);

        $this->assertFalse($confirmation->confirmed);
        $this->assertNull($reproduced);
        $this->assertNull($confirmation->evidence);
        $this->assertSame([5_000, \PREG_RECURSION_LIMIT_ERROR], [$confirmation->samples[0]->inputLength, $confirmation->samples[0]->pregErrorCode]);
    }

    /**
     * The match starts where the search does, after a character it looks at:
     * the text costs a search from the offset 1, and one from the start
     * nothing, however long it is.
     */
    #[Test]
    public function test_a_text_for_a_search_from_an_offset_names_no_least_length(): void
    {
        $pattern = '/\G\b<(a|a)*b/';
        $witness = (new RedosAnalyzer())->analyze($pattern)->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness);

        $counted = PcreAttemptSteps::counted($pattern);
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, $witness->build(2_500_000), 1_000), 'Oracle: a search from the start ends at once.');
        $this->assertGreaterThan(1_000, PcreAttemptSteps::steps($counted, $witness->build(10), 1), 'Oracle: one from the offset 1 does not.');

        $this->assertSame('"0\x3C" . "aa" x n . "!b"', str_replace('<', '\x3C', $witness->render()));
        $this->assertSame(0, $witness->minRepetitions);
    }

    /**
     * The steps grow from the first few repetitions on, where a text PCRE2
     * looks for its last character in takes one step until the cap: eight
     * repetitions cost twice as much as four, and sixteen three times as
     * much again, or more.
     */
    #[Test]
    #[DataProvider('provideTextsThatCostAtOnce')]
    public function test_any_other_text_costs_from_the_first_repetitions(string $pattern, string $lead, string $pump, string $after): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        [$four, $eight, $sixteen] = array_map(static fn (int $pumps): int => PcreAttemptSteps::steps($counted, $lead.str_repeat($pump, $pumps).$after), [4, 8, 16]);
        $this->assertGreaterThan(2 * $four, $eight, 'Oracle: '.$pattern.' reads the text from four repetitions on.');
        $this->assertGreaterThan(3 * $eight, $sixteen, \sprintf('Oracle: %d, %d then %d steps on 4, 8 then 16 repetitions.', $four, $eight, $sixteen));

        $witness = (new RedosAnalyzer())->analyze($pattern)->witness;

        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        [$four, $eight, $sixteen] = array_map(static fn (int $pumps): int => PcreAttemptSteps::steps($counted, $witness->build($pumps)), [4, 8, 16]);
        $this->assertGreaterThan(2 * $four, $eight, 'Oracle: '.$pattern.' reads '.$witness->render().' from four repetitions on.');
        $this->assertGreaterThan(3 * $eight, $sixteen, \sprintf('Oracle: %d, %d then %d steps on %s.', $four, $eight, $sixteen, $witness->render()));
        $this->assertSame(0, $witness->minRepetitions, $pattern);
        $this->assertStringNotContainsString(', n >=', $witness->render());
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, pump: string, after: string}>
     */
    public static function provideTextsThatCostAtOnce(): iterable
    {
        yield 'no code unit required' => ['pattern' => '/(a+)+$/', 'lead' => '', 'pump' => 'a', 'after' => '!'];
        yield 'the code unit in the text' => ['pattern' => '/^a*a*b/', 'lead' => '', 'pump' => 'a', 'after' => '!b'];
        yield 'an attempt that matches in the end' => ['pattern' => '/<img ([^>]+?)[\/ ]*>/', 'lead' => '<img ', 'pump' => '/', 'after' => '!>'];
    }

    /**
     * What the witness reads as here: the JIT is not asked where none runs.
     */
    private static function rendered(string $underJit): string
    {
        return self::runsTheJit() ? $underJit : (string) preg_replace('/ \((?:\d+|not known) under the JIT\)$/', ' (the JIT was not asked)', $underJit);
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
