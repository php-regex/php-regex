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

namespace PHPRegex\Tests\Unit\Generator;

use PHPRegex\Generator\AskedLength;
use PHPRegex\Generator\CharactersOfASet;
use PHPRegex\Generator\ClassesOfTheTarget;
use PHPRegex\Generator\DistinctStrings;
use PHPRegex\Generator\Draw;
use PHPRegex\Generator\EditCheck;
use PHPRegex\Generator\LengthPlan;
use PHPRegex\Generator\LookbehindsUnderTheJit;
use PHPRegex\Generator\NearMissEdits;
use PHPRegex\Generator\PatternUnderTheJit;
use PHPRegex\Generator\RefusedCharacters;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Generator\SampleSearch;
use PHPRegex\Generator\SamplesToEdit;
use PHPRegex\Generator\StartsPastTheFirst;
use PHPRegex\Generator\StepLimits;
use PHPRegex\Parser\Analysis\LookbehindLength;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Validation\CalloutChecks;
use PHPRegex\Parser\Validation\CompiledLength;
use PHPRegex\Parser\Validation\ConditionalChecks;
use PHPRegex\Parser\Validation\EscapeChecks;
use PHPRegex\Parser\Validation\LookbehindChecks;
use PHPRegex\Parser\Validation\ReferenceChecks;
use PHPRegex\Parser\Validation\VerbChecks;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PHP compiles the whole file of each class a call loads: in a process that
 * asks for one string, as a command or a data provider does, that is most
 * of what the string costs. What few patterns or calls need is loaded by
 * those alone.
 */
final class ColdStartTest extends TestCase
{
    /**
     * What one string of a plain pattern does without, by a call that
     * needs it: a name that call loads no more is one to take off the
     * list.
     */
    private const NEEDED_BY = [
        '$generator->generate("/[^a]/");' => [CharactersOfASet::class],
        '$generator->generate("/(?<=a)b/");' => [LookbehindChecks::class, LookbehindLength::class, StartsPastTheFirst::class, StepLimits::class],
        '$generator->generate("/a(*SKIP)b|c/");' => [PatternUnderTheJit::class, VerbChecks::class],
        '$generator->generate("/a+/", 3);' => [AskedLength::class, Draw::class, LengthPlan::class, SampleSearch::class],
        '$generator->generate("/\\\\x{41}/");' => [EscapeChecks::class],
        '$generator->generate("/(a)\\\\1/");' => [ReferenceChecks::class],
        '$generator->generate("/(?(?=a)ab|c)/");' => [ConditionalChecks::class],
        '$generator->generate("/(?C1)a/");' => [CalloutChecks::class],
        '$generator->generate("/(?:[é]){900}/u");' => [CompiledLength::class],
        '$generator->generateDistinct("/[ab]/", 2);' => [DistinctStrings::class],
        '$generator->generateNearMiss("/^a+$/");' => [EditCheck::class, NearMissEdits::class, RefusedCharacters::class, SamplesToEdit::class],
        '(new \PHPRegex\Generator\SampleGenerator(\PHPRegex\Parser\RegexParser::create(["pcre_version" => "10.36"])))->generate("/a+/");' => [ClassesOfTheTarget::class, ClassSetProvider::class],
    ];

    #[Test]
    #[DataProvider('plainPatterns')]
    public function test_one_string_of_a_plain_pattern_loads_none_of_what_few_need(string $pattern): void
    {
        $loaded = self::loadedBy(\sprintf('$generator->generate(%s);', var_export($pattern, true)));

        $this->assertContains(SampleGenerator::class, $loaded);
        $this->assertSame([], array_values(array_intersect(array_merge(...array_values(self::NEEDED_BY)), $loaded)));
        // Loaded for a lookbehind, where the engine takes several lengths and runs its JIT.
        $this->assertNotContains(LookbehindsUnderTheJit::class, $loaded);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function plainPatterns(): iterable
    {
        yield 'a literal' => ['pattern' => '/abc/'];
        yield 'classes, types and counts' => ['pattern' => '/[a-z]{3}-\d+/'];
        yield 'groups and branches, whatever the case' => ['pattern' => '/^(?:foo|(bar))+\w*$/i'];
        yield 'characters' => ['pattern' => '/[A-Za-z0-9_é]+@\w+\.com/u'];
        yield 'a named group' => ['pattern' => '/(?<year>\d{4})-(?<month>0[1-9]|1[0-2])/'];
        yield 'a lookahead and a comment' => ['pattern' => '/^(?=\w)(?#name)[a-z]{2,8}$/'];
    }

    /**
     * @param list<class-string> $classes
     */
    #[Test]
    #[DataProvider('calls')]
    public function test_the_call_that_needs_a_class_loads_it(string $call, array $classes): void
    {
        $this->assertSame([], array_values(array_diff($classes, self::loadedBy($call))));
    }

    /**
     * @return iterable<string, array{call: string, classes: list<class-string>}>
     */
    public static function calls(): iterable
    {
        foreach (self::NEEDED_BY as $call => $classes) {
            yield $call => ['call' => $call, 'classes' => $classes];
        }
    }

    /**
     * The classes of the library a PHP of its own holds after a call.
     *
     * @return list<string>
     */
    private static function loadedBy(string $call): array
    {
        $code = \sprintf(
            'require %s; $generator = new \PHPRegex\Generator\SampleGenerator(seed: 1); %s echo json_encode(array_values(array_filter(get_declared_classes(), static fn (string $class): bool => str_starts_with($class, "PHPRegex\\\\"))));',
            var_export(\dirname(__DIR__, 3).'/vendor/autoload.php', true),
            $call,
        );
        $process = proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-r', $code], ProcessPipes::descriptors(), $pipes);
        self::assertIsResource($process);
        [$output, $error] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output.$error);

        $loaded = json_decode($output, true);
        self::assertIsArray($loaded, $output.$error);

        return array_values(array_filter($loaded, \is_string(...)));
    }
}
