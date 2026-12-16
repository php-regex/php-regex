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

namespace PHPRegex\Tests\Unit\Parser\Validation;

use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Validation\CompatibilityChecker;
use PHPRegex\Parser\Validation\PatternCompatibility;
use PHPRegex\Parser\Validation\TargetVerdict;
use PHPRegex\Parser\Validation\ValidationResult;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Tests\TestUtils\PhpErrorOffset;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * On which PHP and PCRE2 a pattern is valid: the validator, run at every
 * point of the matrix (the PHP versions a rule changes at, by the PCRE2
 * releases the library knows), never a second table. Validity is not
 * monotone: \K in a lookaround is refused from PHP 8.5 on.
 *
 * The verdict that judges the running engine (its PHP minor at its patch
 * point, its PCRE2 release or, past the newest the library knows, the
 * newest) is checked against preg_match() itself.
 */
final class CompatibilityCheckerTest extends TestCase
{
    use PcreGates;
    use PhpUnitForwardCompat;

    /**
     * The PHP versions a rule changes at: the 7.3 floor, the PCRE2 that
     * 7.4, 8.0 and 8.1 bundle, 8.2 (its PCRE2 10.40, the "n" modifier, a
     * NUL byte in a pattern), the PCRE2 that 8.3 and 8.4 bundle, "r" (8.4),
     * \C under "u" (8.4.25, 8.5.10), \K in a lookaround (8.5).
     */
    private const PHP_POINTS = [70300, 70400, 80000, 80100, 80200, 80300, 80400, 80425, 80500, 80510];

    /**
     * Every target is the base parser for it: its recursion depth holds at
     * each point, and its target is not one of them.
     */
    #[Test]
    public function test_every_target_is_the_base_parser_for_it(): void
    {
        $deep = '/'.str_repeat('(', 40).'a'.str_repeat(')', 40).'/';
        $base = RegexParser::create(['cache' => null, 'max_nesting_depth' => 10, 'php_version' => '8.2']);

        $this->assertTrue((new CompatibilityChecker())->check($deep)->isValidEverywhere());

        $verdicts = (new CompatibilityChecker($base))->check($deep)->verdicts();
        $this->assertEquals(array_map(static fn (TargetVerdict $verdict): PcreTarget => $verdict->target, (new CompatibilityChecker())->check($deep)->verdicts()), array_map(static fn (TargetVerdict $verdict): PcreTarget => $verdict->target, $verdicts));
        foreach ($verdicts as $verdict) {
            $this->assertSame(ErrorCode::NestingTooDeep, $verdict->validation->errorCode);
        }
    }

    #[Test]
    public function test_verdicts_run_every_php_point_then_every_pcre2_release(): void
    {
        $expected = [];
        foreach (self::PHP_POINTS as $php) {
            foreach (self::releases() as $release) {
                $expected[] = [$php, $release];
            }
        }

        $compatibility = (new CompatibilityChecker())->check('/a/');
        $verdicts = $compatibility->verdicts;

        $this->assertSame($verdicts, $compatibility->verdicts());
        $this->assertContainsOnlyInstancesOf(TargetVerdict::class, $verdicts);
        $this->assertSame($expected, array_map(
            static fn (TargetVerdict $verdict): array => [$verdict->target->phpVersionId, $verdict->target->pcreVersion],
            $verdicts,
        ));
    }

    #[Test]
    public function test_pcre2_axis_ends_at_the_newest_release_the_library_knows(): void
    {
        $verdicts = (new CompatibilityChecker())->check('/a/')->verdicts();
        $releases = array_values(array_unique(array_map(static fn (TargetVerdict $verdict): string => $verdict->target->pcreVersion, $verdicts)));

        $this->assertSame(self::releases(), $releases);
    }

    /**
     * @param \Closure(int, int): bool $valid     by PHP_VERSION_ID and PCRE2 minor release
     * @param string|null              $errorCode the code of every invalid verdict
     */
    #[Test]
    #[DataProvider('provideRows')]
    public function test_each_verdict_is_the_validator_answer_at_its_target(string $regex, \Closure $valid, ?string $errorCode): void
    {
        $compatibility = (new CompatibilityChecker())->check($regex);

        foreach ($compatibility->verdicts() as $verdict) {
            $target = $verdict->target;
            $label = \sprintf('PHP %d, PCRE2 %s', $target->phpVersionId, $target->pcreVersion);

            $this->assertInstanceOf(PcreTarget::class, $target);
            $this->assertInstanceOf(ValidationResult::class, $verdict->validation);
            $this->assertSame($valid($target->phpVersionId, self::minor($target->pcreVersion)), $verdict->validation->isValid, $label);
            if (!$verdict->validation->isValid) {
                $this->assertSame($errorCode, $verdict->validation->errorCode?->value, $label);
            }
            $this->assertEquals(self::validate($regex, $target), $verdict->validation, $label);
        }
    }

    /**
     * @param \Closure(int, int): bool $valid
     */
    #[Test]
    #[DataProvider('provideRows')]
    public function test_invalid_verdicts_and_valid_everywhere_follow_the_verdicts(string $regex, \Closure $valid, ?string $errorCode): void
    {
        $compatibility = (new CompatibilityChecker())->check($regex);

        $invalid = array_values(array_filter(
            $compatibility->verdicts(),
            static fn (TargetVerdict $verdict): bool => !$verdict->validation->isValid,
        ));

        $this->assertEquals($invalid, $compatibility->invalidVerdicts());
        foreach ($compatibility->invalidVerdicts() as $verdict) {
            $this->assertSame($errorCode, $verdict->validation->errorCode?->value);
        }
        $this->assertSame([] === $invalid, $compatibility->isValidEverywhere());

        $everywhere = true;
        foreach (self::PHP_POINTS as $php) {
            foreach (self::releases() as $release) {
                $everywhere = $everywhere && $valid($php, self::minor($release));
            }
        }
        $this->assertSame($everywhere, $compatibility->isValidEverywhere());
    }

    /**
     * Each row grounded in preg_match() on PHP 8.4.26 / PCRE2 10.49 where
     * that engine is the judge, and in PHP's sources elsewhere: "r" needs PHP
     * 8.4 built on PCRE2 10.43; PHP 8.5 compiles without
     * PCRE2_EXTRA_ALLOW_LOOKAROUND_BSK (pcre2test 10.49 without it: error
     * 199); "{,3}" repeats from PCRE2 10.43 (pcre2test 10.49: error 109,
     * quantifier does not follow a repeatable item).
     *
     * @return iterable<string, array{regex: string, valid: \Closure(int, int): bool, errorCode: string|null}>
     */
    public static function provideRows(): iterable
    {
        yield 'n modifier, valid from PHP 8.2' => [
            'regex' => '/(a)/n',
            'valid' => static fn (int $php, int $pcre): bool => $php >= 80200,
            'errorCode' => 'regex.flag.unknown',
        ];
        // PCRE2 10.39, which PHP 8.1 bundles, knows a script by its exact
        // name only (preg_match() on PHP 8.1.34 / PCRE2 10.39: unknown
        // property name at offset 9). PHP 7.3 and 7.4 read the escape they
        // refuse as the text "p{greek}" (php:7.3-cli and php:7.4-cli:
        // preg_match('/\p{greek}/u', 'p{greek}') is 1); PHP 8.0 refuses it.
        yield 'a script in lower case, from PCRE2 10.40' => [
            'regex' => '/\\p{greek}/u',
            'valid' => static fn (int $php, int $pcre): bool => $pcre >= 40 || $php < 80000,
            'errorCode' => 'regex.unicode.propertyInvalid',
        ];
        yield 'valid everywhere' => [
            'regex' => '/[a-z]+\d*/i',
            'valid' => static fn (int $php, int $pcre): bool => true,
            'errorCode' => null,
        ];
        yield 'open repeat count that matches text before 10.43, still valid' => [
            'regex' => '/a{,3}/',
            'valid' => static fn (int $php, int $pcre): bool => true,
            'errorCode' => null,
        ];
        yield 'r modifier: PHP 8.4 with PCRE2 10.43' => [
            'regex' => '/a/r',
            'valid' => static fn (int $php, int $pcre): bool => $php >= 80400 && $pcre >= 43,
            'errorCode' => 'regex.flag.unknown',
        ];
        yield '\K in a lookbehind, refused from PHP 8.5' => [
            'regex' => '/(?<=a\Kb)c/',
            'valid' => static fn (int $php, int $pcre): bool => $php < 80500,
            'errorCode' => 'regex.keep.inLookaround',
        ];
        yield '\K in a lookahead, refused from PHP 8.5' => [
            'regex' => '/(?=a\K)a/',
            'valid' => static fn (int $php, int $pcre): bool => $php < 80500,
            'errorCode' => 'regex.keep.inLookaround',
        ];
        // The library refuses \C under "u" on every PHP: a PHP that compiles
        // it can crash matching it. The 8.4.25 and 8.5.10 gates move where
        // the error is reported (see the offset test below).
        yield '\C under u in a lookbehind' => [
            'regex' => '/(?<=\C)a/u',
            'valid' => static fn (int $php, int $pcre): bool => false,
            'errorCode' => 'regex.escape.singleByteInUtf',
        ];
        yield '{,3} with nothing to repeat, from PCRE2 10.43' => [
            'regex' => '/{,3}/',
            'valid' => static fn (int $php, int $pcre): bool => $pcre < 43,
            'errorCode' => 'regex.quantifier.nothingToRepeat',
        ];
        // PCRE2 looks "R2" up as a name first: a group named R2 makes it a
        // test of that group, before or after it (preg_match() on 8.4.26
        // matches "ab" with /(?<R2>a)(?(R2)b|c)/); with no such name it asks
        // about a recursion into group 2, which must exist.
        yield 'condition R2 on a group named R2' => [
            'regex' => '/(?<R2>a)(?(R2)b|c)/',
            'valid' => static fn (int $php, int $pcre): bool => true,
            'errorCode' => null,
        ];
        yield 'condition R2 on a group named R2 after it' => [
            'regex' => '/(?(R2)b|c)(?<R2>a)/',
            'valid' => static fn (int $php, int $pcre): bool => true,
            'errorCode' => null,
        ];
        yield 'condition R2 with no group named R2 nor numbered 2' => [
            'regex' => '/(?<R02>a)(?(R2)b|c)/',
            'valid' => static fn (int $php, int $pcre): bool => false,
            'errorCode' => 'regex.subroutine.recursion',
        ];
        yield 'no closing delimiter, never thrown' => [
            'regex' => '/abc',
            'valid' => static fn (int $php, int $pcre): bool => false,
            'errorCode' => 'regex.delimiter.unclosed',
        ];
        yield 'alphanumeric delimiter, never thrown' => [
            'regex' => 'abc',
            'valid' => static fn (int $php, int $pcre): bool => false,
            'errorCode' => 'regex.delimiter.invalid',
        ];
    }

    #[Test]
    public function test_backslash_c_under_u_is_reported_where_each_php_reports_it(): void
    {
        // PHP 8.4.25 and 8.5.10 refuse \C under "u" as they read it, at its
        // end (preg_match() on 8.4.26: offset 6). Earlier ones compile it but
        // refuse it in a lookbehind, at the lookbehind (pcre2test 10.49 under
        // utf: error 136 at offset 0).
        $offsets = [];
        foreach ((new CompatibilityChecker())->check('/(?<=\C)a/u')->verdicts() as $verdict) {
            $offsets[$verdict->target->phpVersionId][] = $verdict->validation->offset;
        }

        $count = \count(self::releases());
        $this->assertSame([
            70300 => array_fill(0, $count, 0),
            70400 => array_fill(0, $count, 0),
            80000 => array_fill(0, $count, 0),
            80100 => array_fill(0, $count, 0),
            80200 => array_fill(0, $count, 0),
            80300 => array_fill(0, $count, 0),
            80400 => array_fill(0, $count, 0),
            80425 => array_fill(0, $count, 6),
            80500 => array_fill(0, $count, 0),
            80510 => array_fill(0, $count, 6),
        ], $offsets);
    }

    /**
     * @param \Closure(int, int): bool $valid
     */
    #[Test]
    #[DataProvider('provideRows')]
    public function test_running_engine_verdict_agrees_with_preg_match(string $regex, \Closure $valid, ?string $errorCode): void
    {
        // PHP 8.4 spells "r" only where its engine reads it, PCRE2 10.43:
        // on an older one the engine refuses the pattern, and the row is
        // replayed where 10.43 runs.
        if ('/a/r' === $regex && \PHP_VERSION_ID >= 80400) {
            $this->requiresPcre2('10.43', $regex);
        }

        $verdict = self::runningEngineVerdict((new CompatibilityChecker())->check($regex));

        $compiles = false !== @preg_match($regex, '');
        $this->assertSame($compiles, $verdict->validation->isValid, \sprintf('PHP %s with PCRE2 %s', \PHP_VERSION, \PCRE_VERSION));

        if (!$verdict->validation->isValid) {
            $this->assertSame($errorCode, $verdict->validation->errorCode?->value);
        }

        $offset = PhpErrorOffset::of($regex);
        if (null !== $offset) {
            $this->assertSame($offset, $verdict->validation->offset);
        }
    }

    #[Test]
    public function test_check_reads_no_target_from_the_running_engine(): void
    {
        // The same matrix whatever runs the check: two checkers agree.
        $this->assertEquals((new CompatibilityChecker())->check('/a/r'), (new CompatibilityChecker())->check('/a/r'));
    }

    /**
     * The PCRE2 release a pattern needs on a PHP: the oldest verdict of that
     * PHP from which every later release accepts the pattern, and none when
     * the newest refuses it. The verdict just before it says why an older
     * release does not.
     *
     * Each row is what preg_match() answers on the engines PHP ships
     * (7.3.33 with PCRE2 10.32, 7.4.33 and 8.0.30 with 10.35, 8.1.34 with
     * 10.39, 8.2.36 with 10.40, 8.3.37 with 10.42, 8.4.28 and 8.5.13 with
     * 10.44) and on PHP 8.4.28 with PCRE2 10.49; the running one is asked
     * again here, where the row judges it.
     *
     * @param int         $point       the PHP of the matrix that judges $phpVersion
     * @param string|null $since       the PCRE2 release of the verdict; null when the newest release refuses
     * @param string|null $refusedWith the error code of the verdict just before it; null when there is none
     */
    #[Test]
    #[DataProvider('provideOldestReleases')]
    public function test_valid_since_is_the_oldest_release_every_later_one_accepts(string $regex, string $phpVersion, int $point, ?string $since, ?string $refusedWith): void
    {
        $compatibility = (new CompatibilityChecker())->check($regex);
        $row = array_values(array_filter(
            $compatibility->verdicts(),
            static fn (TargetVerdict $verdict): bool => $point === $verdict->target->phpVersionId,
        ));
        $this->assertSame(self::releases(), array_map(static fn (TargetVerdict $verdict): string => $verdict->target->pcreVersion, $row));

        $verdict = $compatibility->validSince($phpVersion);

        $this->assertSame($since, $verdict?->target->pcreVersion, $regex.' on PHP '.$phpVersion);
        if (null === $verdict) {
            $this->assertFalse($row[\count($row) - 1]->validation->isValid, 'The newest release refuses the pattern.');
            $this->assertNull($refusedWith);
        } else {
            $index = array_search($verdict, $row, true);
            $this->assertIsInt($index, 'The verdict is one of those the matrix lists for that PHP.');
            foreach (\array_slice($row, $index) as $later) {
                $this->assertTrue($later->validation->isValid, 'PCRE2 '.$later->target->pcreVersion.' accepts the pattern.');
            }
            $before = $row[$index - 1] ?? null;
            $this->assertSame($refusedWith, $before?->validation->errorCode?->value, 'The verdict just before says why.');
        }

        // Oracle: the running engine, where this row judges its PHP. It
        // accepts the pattern from the release named on, and refuses it
        // where the newest release the library knows does.
        if (self::runningPoint() === $point) {
            $running = self::minor(PcreTarget::runtime()->pcreVersion);
            $compiles = false !== @preg_match($regex, '');
            if (null !== $since && $running >= self::minor($since)) {
                $this->assertTrue($compiles, \sprintf('PHP %s with PCRE2 %s refuses %s.', \PHP_VERSION, \PCRE_VERSION, $regex));
            }
            if (null === $since && $running >= self::minor(self::releases()[\count(self::releases()) - 1])) {
                $this->assertFalse($compiles, \sprintf('PHP %s with PCRE2 %s compiles %s.', \PHP_VERSION, \PCRE_VERSION, $regex));
            }
            // No release named is not "refused everywhere": a release
            // older than the last one that refuses may accept the pattern.
            foreach ($row as $own) {
                if (null === $since && $own->validation->isValid && self::minor($own->target->pcreVersion) === $running) {
                    $this->assertTrue($compiles, \sprintf('PHP %s with PCRE2 %s refuses %s.', \PHP_VERSION, \PCRE_VERSION, $regex));
                }
            }
        }
    }

    /**
     * @return iterable<string, array{regex: string, phpVersion: string, point: int, since: string|null, refusedWith: string|null}>
     */
    public static function provideOldestReleases(): iterable
    {
        // PCRE2 10.32 knows no "(*pla:": (*VERB) not recognized, on PHP 7.3.33.
        foreach (['7.3' => 70300, '7.4' => 70400, '8.1' => 80100, '8.4' => 80400, '8.5' => 80500] as $php => $point) {
            yield 'an alphabetic lookahead, from PCRE2 10.33, on PHP '.$php => ['regex' => '/(*pla:a)a/', 'phpVersion' => (string) $php, 'point' => $point, 'since' => '10.33', 'refusedWith' => 'regex.verb.invalid'];
        }
        yield 'a non-atomic lookahead by name, from PCRE2 10.34' => ['regex' => '/(*napla:a)a/', 'phpVersion' => '8.4', 'point' => 80400, 'since' => '10.34', 'refusedWith' => 'regex.verb.invalid'];

        // PHP 7.3 and 7.4 read the escape PCRE2 refuses as its text: valid
        // on every release. From 8.0 the name needs PCRE2 10.45, which
        // reads its spaces and its "^": 10.44 answers "unknown property".
        yield 'a property with spaces and a caret, read as text on PHP 7.4' => ['regex' => '/\\p{ ^L }/u', 'phpVersion' => '7.4', 'point' => 70400, 'since' => '10.32', 'refusedWith' => null];
        foreach (['8.0' => 80000, '8.3' => 80300, '8.4' => 80400, '8.4.25' => 80425, '8.5' => 80500] as $php => $point) {
            yield 'a property with spaces and a caret, from PCRE2 10.45, on PHP '.$php => ['regex' => '/\\p{ ^L }/u', 'phpVersion' => (string) $php, 'point' => $point, 'since' => '10.45', 'refusedWith' => 'regex.unicode.propertyInvalid'];
        }

        // PCRE2 10.39 knows a script by its exact name only.
        yield 'a script in lower case, from PCRE2 10.40, on PHP 8.1' => ['regex' => '/\\p{greek}/u', 'phpVersion' => '8.1', 'point' => 80100, 'since' => '10.40', 'refusedWith' => 'regex.unicode.propertyInvalid'];

        // PHP 8.5 refuses \K in a lookaround whatever its PCRE2.
        yield '\K in a lookahead, on PHP 8.4' => ['regex' => '/(?=a\\K)a/', 'phpVersion' => '8.4', 'point' => 80400, 'since' => '10.32', 'refusedWith' => null];
        yield '\K in a lookahead, on PHP 8.4.25' => ['regex' => '/(?=a\\K)a/', 'phpVersion' => '8.4.25', 'point' => 80425, 'since' => '10.32', 'refusedWith' => null];
        yield '\K in a lookahead, refused on PHP 8.5' => ['regex' => '/(?=a\\K)a/', 'phpVersion' => '8.5', 'point' => 80500, 'since' => null, 'refusedWith' => null];
        yield '\K in a lookahead, refused on PHP 8.5.10' => ['regex' => '/(?=a\\K)a/', 'phpVersion' => '8.5.10', 'point' => 80510, 'since' => null, 'refusedWith' => null];

        // PHP reads "r" from 8.4, where PCRE2 10.43 or later runs it.
        yield 'the r modifier, no PHP 8.3 reads it' => ['regex' => '/a/r', 'phpVersion' => '8.3', 'point' => 80300, 'since' => null, 'refusedWith' => null];
        yield 'the r modifier, from PCRE2 10.43 on PHP 8.4' => ['regex' => '/a/r', 'phpVersion' => '8.4', 'point' => 80400, 'since' => '10.43', 'refusedWith' => 'regex.flag.unknown'];
        yield 'the n modifier, no PHP 8.1 reads it' => ['regex' => '/(a)/n', 'phpVersion' => '8.1', 'point' => 80100, 'since' => null, 'refusedWith' => null];
        yield 'the n modifier, on PHP 8.2' => ['regex' => '/(a)/n', 'phpVersion' => '8.2', 'point' => 80200, 'since' => '10.32', 'refusedWith' => null];

        // Valid up to PCRE2 10.42, which reads "{,3}" as text, and refused
        // from 10.43, which finds nothing to repeat: the newest refuses.
        yield 'an open count with nothing to repeat, refused by the newest' => ['regex' => '/{,3}/', 'phpVersion' => '8.4', 'point' => 80400, 'since' => null, 'refusedWith' => null];
        yield 'an open count with nothing to repeat, on the patch point' => ['regex' => '/{,3}/', 'phpVersion' => '8.4.25', 'point' => 80425, 'since' => null, 'refusedWith' => null];

        // A bare "\x" is the NUL character up to PCRE2 10.44, the release
        // PHP 8.4 bundles, and an escape short of its digits from 10.45:
        // no release is named though the PHP of the row, as shipped,
        // compiles the pattern. PHP 7.4 reads it as before on every release.
        yield 'a bare \x, accepted up to PCRE2 10.44 and refused from 10.45, on PHP 8.4' => ['regex' => '/\\x/', 'phpVersion' => '8.4', 'point' => 80400, 'since' => null, 'refusedWith' => null];
        yield 'a bare \x, accepted up to PCRE2 10.44 and refused from 10.45, on the patch point' => ['regex' => '/\\x/', 'phpVersion' => '8.4.25', 'point' => 80425, 'since' => null, 'refusedWith' => null];
        yield 'a bare \x, on PHP 8.1' => ['regex' => '/\\x/', 'phpVersion' => '8.1', 'point' => 80100, 'since' => null, 'refusedWith' => null];
        yield 'a bare \x, read as before on PHP 7.4' => ['regex' => '/\\x/', 'phpVersion' => '7.4', 'point' => 70400, 'since' => '10.32', 'refusedWith' => null];

        // Valid on every release: the oldest verdict of that PHP.
        yield 'valid everywhere, on PHP 7.3' => ['regex' => '/[a-z]+\\d*/i', 'phpVersion' => '7.3', 'point' => 70300, 'since' => '10.32', 'refusedWith' => null];
        yield 'valid everywhere, on PHP 8.4.25' => ['regex' => '/[a-z]+\\d*/i', 'phpVersion' => '8.4.25', 'point' => 80425, 'since' => '10.32', 'refusedWith' => null];
        yield 'valid everywhere, on PHP 8.5.10' => ['regex' => '/[a-z]+\\d*/i', 'phpVersion' => '8.5.10', 'point' => 80510, 'since' => '10.32', 'refusedWith' => null];
        yield 'refused everywhere' => ['regex' => '/abc', 'phpVersion' => '8.4', 'point' => 80400, 'since' => null, 'refusedWith' => null];
    }

    /**
     * The same question on the PHP that runs the suite, answered by its
     * engine: preg_match() compiles the pattern from the release named on,
     * refuses it on the release just before, and refuses it too where the
     * newest release the library knows does.
     *
     * @param \Closure(int, int): bool $valid
     */
    #[Test]
    #[DataProvider('provideRows')]
    public function test_valid_since_on_the_running_php_agrees_with_preg_match(string $regex, \Closure $valid, ?string $errorCode): void
    {
        $releases = self::releases();
        $point = self::runningPoint();
        $expected = null;
        foreach ($releases as $release) {
            if (!$valid($point, self::minor($release))) {
                $expected = null;
            } elseif (null === $expected) {
                $expected = $release;
            }
        }

        $compatibility = (new CompatibilityChecker())->check($regex);
        $verdict = $compatibility->validSince(\PHP_VERSION_ID);
        $this->assertSame($verdict, $compatibility->validSince((string) \PHP_VERSION_ID), 'A PHP_VERSION_ID reads the same as an integer and as its digits.');

        $this->assertSame([$expected, null === $expected ? null : $point], [$verdict?->target->pcreVersion, $verdict?->target->phpVersionId]);

        $running = self::minor(PcreTarget::runtime()->pcreVersion);
        $compiles = false !== @preg_match($regex, '');
        $label = \sprintf('PHP %s with PCRE2 %s', \PHP_VERSION, \PCRE_VERSION);
        if (null === $expected) {
            if ($running >= self::minor($releases[\count($releases) - 1])) {
                $this->assertFalse($compiles, $label);
            }
        } elseif ($running >= self::minor($expected)) {
            $this->assertTrue($compiles, $label);
        } elseif ($running === self::minor($expected) - 1) {
            $this->assertFalse($compiles, $label);
        }
    }

    /**
     * A PHP version is read as the "php_version" option reads it, a
     * version or a PHP_VERSION_ID, and judged at the highest PHP of the
     * matrix at or below it: a rule changes at each of them, and at none
     * between two. A PHP older than the oldest is judged at the oldest, a
     * newer one than the newest at the newest. "/a/" is valid at every
     * point, and its verdict names the PHP that judged.
     */
    #[Test]
    #[DataProvider('providePhpVersions')]
    public function test_valid_since_judges_a_php_at_the_highest_point_at_or_below_it(int|string $phpVersion, int $point): void
    {
        $this->assertContains($point, PcreTarget::phpVersionBoundaries());
        $this->assertSame(1, preg_match('/a/', 'a'));

        $verdict = (new CompatibilityChecker())->check('/a/')->validSince($phpVersion);

        $this->assertInstanceOf(TargetVerdict::class, $verdict);
        $this->assertSame([$point, '10.32'], [$verdict->target->phpVersionId, $verdict->target->pcreVersion]);
    }

    /**
     * @return iterable<string, array{phpVersion: int|string, point: int}>
     */
    public static function providePhpVersions(): iterable
    {
        yield 'a minor is its first release' => ['phpVersion' => '8.4', 'point' => 80400];
        yield 'the last patch before a point' => ['phpVersion' => '8.4.24', 'point' => 80400];
        yield 'a patch that is a point' => ['phpVersion' => '8.4.25', 'point' => 80425];
        yield 'a patch past a point' => ['phpVersion' => '8.4.30', 'point' => 80425];
        yield 'the next minor' => ['phpVersion' => '8.5', 'point' => 80500];
        yield 'the last patch before the point of 8.5' => ['phpVersion' => '8.5.9', 'point' => 80500];
        yield 'the last point' => ['phpVersion' => '8.5.10', 'point' => 80510];
        yield 'a minor past the last point' => ['phpVersion' => '8.6', 'point' => 80510];
        yield 'a major past the last point' => ['phpVersion' => '9.0', 'point' => 80510];
        yield 'the oldest point' => ['phpVersion' => '7.3', 'point' => 70300];
        yield 'a PHP older than the oldest point' => ['phpVersion' => '7.2', 'point' => 70300];
        yield 'the oldest PHP the option takes' => ['phpVersion' => '7.0', 'point' => 70300];
        yield 'a PHP_VERSION_ID in digits' => ['phpVersion' => '80200', 'point' => 80200];
        yield 'spaces around the version' => ['phpVersion' => ' 8.3 ', 'point' => 80300];
        yield 'the running PHP by name' => ['phpVersion' => 'runtime', 'point' => self::runningPoint()];
        yield 'the running PHP by its PHP_VERSION_ID' => ['phpVersion' => \PHP_VERSION_ID, 'point' => self::runningPoint()];
        yield 'a PHP_VERSION_ID that is a point' => ['phpVersion' => 80400, 'point' => 80400];
        yield 'a PHP_VERSION_ID past a point' => ['phpVersion' => 80430, 'point' => 80425];
        yield 'the last PHP_VERSION_ID before a point' => ['phpVersion' => 80509, 'point' => 80500];
        yield 'the oldest PHP_VERSION_ID the option takes' => ['phpVersion' => 70000, 'point' => 70300];
        yield 'the newest PHP_VERSION_ID the option takes' => ['phpVersion' => 99999, 'point' => 80510];
    }

    #[Test]
    #[DataProvider('provideWhatNamesNoPhpVersion')]
    public function test_valid_since_refuses_what_names_no_php_version(int|string $phpVersion): void
    {
        $compatibility = (new CompatibilityChecker())->check('/a/');

        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"php_version"');

        $compatibility->validSince($phpVersion);
    }

    /**
     * @return iterable<string, array{phpVersion: int|string}>
     */
    public static function provideWhatNamesNoPhpVersion(): iterable
    {
        yield 'nothing' => ['phpVersion' => ''];
        yield 'a word' => ['phpVersion' => 'latest'];
        yield 'a major alone' => ['phpVersion' => '8'];
        yield 'a major and a minor run together' => ['phpVersion' => '84'];
        yield 'a minor that is no number' => ['phpVersion' => '8.x'];
        yield 'four parts' => ['phpVersion' => '8.4.1.2'];
        yield 'a minor of three digits' => ['phpVersion' => '8.100'];
        yield 'a sign' => ['phpVersion' => '-8.4'];
        yield 'a release candidate' => ['phpVersion' => '8.5.0RC1'];
        yield 'the PHP_VERSION of a release candidate' => ['phpVersion' => '8.5.13RC1'];
        yield 'the PHP_VERSION of a distribution build' => ['phpVersion' => '8.1.2-1ubuntu2.14'];
        yield 'a PHP past 9.99' => ['phpVersion' => '10.0'];
        yield 'a PHP before 7.0' => ['phpVersion' => '5.6'];
        yield 'zero' => ['phpVersion' => 0];
        yield 'a negative PHP_VERSION_ID' => ['phpVersion' => -80400];
        yield 'a major alone, as a number' => ['phpVersion' => 8];
        yield 'a major and a minor run together, as a number' => ['phpVersion' => 84];
        yield 'the PHP_VERSION_ID of PHP 5.6' => ['phpVersion' => 50600];
        yield 'the last PHP_VERSION_ID before PHP 7.0' => ['phpVersion' => 69999];
        yield 'the PHP_VERSION_ID of PHP 10.0' => ['phpVersion' => 100000];
        yield 'the largest integer' => ['phpVersion' => \PHP_INT_MAX];
    }

    /**
     * Every later release must accept the pattern, not only the newest: a
     * release that refuses it between two that accept it starts the count
     * again. No engine reads such a pattern in the matrix of today, so the
     * verdicts are put together by hand, from the two answers of
     * preg_match().
     */
    #[Test]
    public function test_valid_since_starts_after_the_last_release_that_refuses(): void
    {
        $unclosed = self::unclosedGroup();
        $this->assertSame(0, preg_match('/a/', ''));
        $this->assertFalse(@preg_match($unclosed, ''));
        $accepted = RegexParser::create(['cache' => null])->validate('/a/');
        $refused = RegexParser::create(['cache' => null])->validate($unclosed);
        $this->assertSame([true, false], [$accepted->isValid, $refused->isValid]);

        $verdicts = [
            new TargetVerdict(new PcreTarget(80300, '10.42', 'C'), $accepted),
            new TargetVerdict(new PcreTarget(80300, '10.43', 'C'), $accepted),
            new TargetVerdict(new PcreTarget(80400, '10.42', 'C'), $accepted),
            new TargetVerdict(new PcreTarget(80400, '10.43', 'C'), $refused),
            new TargetVerdict(new PcreTarget(80400, '10.44', 'C'), $accepted),
            new TargetVerdict(new PcreTarget(80400, '10.45', 'C'), $accepted),
            new TargetVerdict(new PcreTarget(80500, '10.42', 'C'), $accepted),
            new TargetVerdict(new PcreTarget(80500, '10.43', 'C'), $refused),
        ];
        $compatibility = new PatternCompatibility($verdicts);

        $this->assertSame($verdicts[0], $compatibility->validSince('8.3'));
        $this->assertSame($verdicts[4], $compatibility->validSince('8.4'));
        $this->assertSame($verdicts[4], $compatibility->validSince('8.4.30'));
        $this->assertSame($verdicts[4], $compatibility->validSince(80430));
        $this->assertNull($compatibility->validSince(90000), 'A PHP newer than the newest of the matrix is judged there.');
        $this->assertNull($compatibility->validSince('8.5'));
        $this->assertSame($verdicts[0], $compatibility->validSince('7.4'), 'A PHP older than the oldest of the matrix is judged there.');
        $this->assertNull((new PatternCompatibility([]))->validSince('8.4'), 'No verdict, no release.');
    }

    /**
     * The verdict whose target judges the running engine: the highest PHP
     * point at or below the running PHP, with the running PCRE2 release,
     * clamped to the releases the library knows (an older one is judged
     * with the 10.39 rules, a newer one with the newest).
     */
    private static function runningEngineVerdict(PatternCompatibility $compatibility): TargetVerdict
    {
        $php = self::runningPoint();
        $releases = self::releases();
        $running = self::minor(PcreTarget::runtime()->pcreVersion);
        $release = '10.'.max(self::minor($releases[0]), min($running, self::minor($releases[\count($releases) - 1])));

        foreach ($compatibility->verdicts() as $verdict) {
            if ($php === $verdict->target->phpVersionId && $release === $verdict->target->pcreVersion) {
                return $verdict;
            }
        }

        self::fail(\sprintf('No verdict for PHP %d with PCRE2 %s.', $php, $release));
    }

    /**
     * A pattern every engine refuses, behind a return type: the static
     * analysis reads no literal it would refuse too.
     */
    private static function unclosedGroup(): string
    {
        return '/(a/';
    }

    /**
     * The PHP of the matrix that judges the running one: the highest point
     * at or below it, the lowest below them all.
     */
    private static function runningPoint(): int
    {
        return max([self::PHP_POINTS[0], ...array_filter(self::PHP_POINTS, static fn (int $point): bool => $point <= \PHP_VERSION_ID)]);
    }

    /**
     * 10.32, the oldest PHP bundles, up to the newest release a
     * PcreFeature names.
     *
     * @return list<string>
     */
    private static function releases(): array
    {
        $newest = 32;
        foreach (PcreFeature::cases() as $feature) {
            $newest = max($newest, self::minor($feature->release()));
        }

        return array_map(static fn (int $minor): string => '10.'.$minor, range(32, $newest));
    }

    private static function minor(string $release): int
    {
        return (int) explode('.', $release)[1];
    }

    private static function validate(string $regex, PcreTarget $target): ValidationResult
    {
        return RegexParser::create(['php_version' => $target->phpVersionId, 'pcre_version' => $target->pcreVersion])->validate($regex);
    }
}
