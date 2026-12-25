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

namespace PHPRegex\Tests\Functional\Lint;

use PHPRegex\LanguageServer\Document\PatternDeclarations;
use PHPRegex\LanguageServer\Document\RegexFinder;
use PHPRegex\LanguageServer\Document\RegexOccurrence;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\ProjectConstants;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternExtractor;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A project and its libraries may mark thousands of functions and of
 * methods: a generated file, one helper for each module. The lint and the
 * editor read the calls all the same, in a time that follows the number of
 * the names and of the files.
 */
final class ManyMarkedNamesTest extends TestCase
{
    use TemporaryProject;

    private const MARK = '#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] ';

    /**
     * No name starts with another one: none is looked for by a shorter one.
     *
     * @param string $file     the file that marks them
     * @param string $opens    what it holds before them
     * @param string $declares what declares one, "%05d" standing for its number
     * @param string $closes   what it holds after them
     * @param string $calls    a call of one of them
     */
    #[Test]
    #[DataProvider('provideDeclarations')]
    public function test_thousands_of_marked_names_do_not_stop_the_lint(string $file, string $opens, string $declares, string $closes, string $calls): void
    {
        $caller = "<?php\npreg_match('/a/', 'x');\n".$calls."('/b/');\n";
        $source = "<?php\n".$opens.implode("\n", array_map(static fn (int $i): string => \sprintf($declares, $i), range(1, 4000))).$closes."\n";
        $this->assertNotSame([], token_get_all($source, \TOKEN_PARSE));
        $project = $this->makeProject(['app/caller.php' => $caller, 'vendor/.keep' => '', $file => $source]);

        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
            $occurrences = (new PatternExtractor($strategy))->extract([$project.'/app'], ['vendor'], vendorPaths: [$project.'/vendor']);

            $this->assertSame(['/a/', '/b/'], array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences)), $name);
        }

        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($project, ['app'], ['vendor']);
        $declarations->scanLibraries($project.'/vendor');
        $this->assertSame(['/a/', '/b/'], array_map(static fn (RegexOccurrence $occurrence): string => $occurrence->pattern, (new RegexFinder())->find($caller, declarations: $declarations)), 'the editor');
    }

    /**
     * @return iterable<string, array{file: string, opens: string, declares: string, closes: string, calls: string}>
     */
    public static function provideDeclarations(): iterable
    {
        $function = 'function is_valid_%05d_expression('.self::MARK.'$p) {}';
        $class = 'final class Valid%05dExpression { public static function check('.self::MARK.'$p) {} }';

        foreach (['the project' => 'app/declares.php', 'a library' => 'vendor/fix/declares.php'] as $whose => $file) {
            yield 'global functions of '.$whose => ['file' => $file, 'opens' => '', 'declares' => $function, 'closes' => '', 'calls' => 'is_valid_00007_expression'];
            yield 'functions of a namespace of '.$whose => ['file' => $file, 'opens' => "namespace Acme;\n", 'declares' => $function, 'closes' => '', 'calls' => '\\Acme\\is_valid_00007_expression'];
            yield 'functions under a condition of '.$whose => ['file' => $file, 'opens' => "namespace Acme;\nif (\\PHP_VERSION_ID >= 80100) {\n", 'declares' => $function, 'closes' => "\n}", 'calls' => '\\Acme\\is_valid_00007_expression'];
            yield 'methods of '.$whose => ['file' => $file, 'opens' => "namespace Acme;\n", 'declares' => $class, 'closes' => '', 'calls' => '\\Acme\\Valid00007Expression::check'];
        }
    }

    /**
     * What the files mark is made into the names looked for once, not again
     * for each file: sixteen times the files take some sixteen times as
     * long, where they took some seventy.
     *
     * @param string $project what each file of the project holds, "%05d" standing for its number
     * @param string $library what each file of its library holds
     */
    #[Test]
    #[DataProvider('provideFiles')]
    public function test_the_time_follows_the_number_of_the_files_that_mark_a_name(string $project, string $library): void
    {
        $extractions = [];
        foreach (['few' => 60, 'many' => 960] as $size => $count) {
            $files = ['app/caller.php' => "<?php\npreg_match('/a/', 'x');\n", 'vendor/.keep' => ''];
            for ($i = 0; $i < $count; $i++) {
                $files['app/f'.$i.'.php'] = "<?php\n".\sprintf($project, $i)."\n";
                $files['vendor/fix/f'.$i.'.php'] = "<?php\n".\sprintf($library, $i)."\n";
            }
            $directory = $this->makeProject($files);
            $extractions[$size] = static fn (): array => (new PatternExtractor(new TokenBasedExtractionStrategy()))->extract([$directory.'/app'], ['vendor'], vendorPaths: [$directory.'/vendor']);
            $this->assertSame(['/a/'], array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $extractions[$size]())), $size);
        }

        $seconds = CpuClock::leastInTurn(array_map(static fn (\Closure $extract): \Closure => static function () use ($extract): void {
            $extract();
        }, $extractions));

        $this->assertGreaterThan(0.0003, $seconds['few']);
        $this->assertLessThan(40 * $seconds['few'], $seconds['many'], \sprintf('%.5f s, then %.5f s for sixteen times the files', $seconds['few'], $seconds['many']));
    }

    /**
     * @return iterable<string, array{project: string, library: string}>
     */
    public static function provideFiles(): iterable
    {
        $function = 'function grep('.self::MARK.'$p) {}';
        $other = "namespace G%05d;\nfunction other(\$p) {}";

        yield 'a function under a condition, of one short name' => ['project' => "namespace N%05d;\nif (!\\function_exists(__NAMESPACE__.'\\grep')) {\n    ".$function."\n}", 'library' => $other];
        yield 'a function of a library, of one short name' => ['project' => $other, 'library' => "namespace N%05d;\n".$function];
        yield 'a method of a library, its class of one short name' => ['project' => $other, 'library' => "namespace N%05d;\nfinal class Rule { public static function check(".self::MARK.'$p) {} }'];
        yield 'a function of a library, of a name of its own' => ['project' => $other, 'library' => "namespace Acme;\nfunction grep_%05d(".self::MARK.'$p) {}'];
    }

    /**
     * The classes a project declares where they are missing, one in each
     * file as plugins are written, are put together once.
     */
    #[Test]
    public function test_the_time_follows_the_number_of_the_classes_under_a_condition(): void
    {
        $works = [];
        foreach (['few' => 1000, 'many' => 16000] as $size => $count) {
            $contributions = array_map(static fn (int $i): array => ProjectConstants::scan("<?php\nif (!class_exists('K".$i."')) {\n    class K".$i." { const RE = '/a/'; }\n}\n", 'k'.$i.'.php'), range(1, $count));
            $this->assertTrue(ProjectConstants::of($contributions)->declares('k'.$count, 'RE'), $size);
            $works[$size] = static function () use ($contributions): void {
                ProjectConstants::of($contributions);
            };
        }

        $seconds = CpuClock::leastInTurn($works);

        $this->assertGreaterThan(0.0003, $seconds['few']);
        $this->assertLessThan(64 * $seconds['few'], $seconds['many'], \sprintf('%.5f s, then %.5f s for sixteen times the classes', $seconds['few'], $seconds['many']));
    }
}
