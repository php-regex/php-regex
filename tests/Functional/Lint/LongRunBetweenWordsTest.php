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

use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\LintRequest;
use PHPRegex\Linter\LintService;
use PHPRegex\Linter\PatternExtractor;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Linter\Source\PatternSourceCollection;
use PHPRegex\Linter\Source\PhpFilePatternSource;
use PHPRegex\Linter\Source\TwigTemplatePatternSource;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PHP passes over any number of comments between two words, and a comment
 * holds any number of blanks. The searches that read a source before it is
 * tokenized pass over them too, each once: one that tried the ways to share
 * them out reached the backtrack limit at the sixteenth comment, and the
 * lint of the whole project ended there.
 */
final class LongRunBetweenWordsTest extends TestCase
{
    use TemporaryProject;

    /**
     * @param string $before the source up to the run
     * @param string $repeat what the run repeats
     * @param string $after  the source after it
     * @param string $read   the pattern the source holds there
     */
    #[Test]
    #[DataProvider('provideSources')]
    public function test_a_run_of_comments_or_blanks_is_passed_over(string $before, string $repeat, string $after, string $read): void
    {
        $this->assertFalse(@preg_match($read, 'x'));

        foreach ([16, 1600] as $times) {
            $source = $before.str_repeat($repeat, $times).$after;
            // PHP reads the source, and throws for one it refuses.
            $this->assertNotSame([], token_get_all($source, \TOKEN_PARSE));
            $project = $this->makeProject(['app/one.php' => "<?php\n\\preg_match('/one/', 'x');\n", 'app/run.php' => $source]);

            foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
                $occurrences = (new PatternExtractor($strategy))->extract([$project.'/app']);

                $this->assertSame(['/one/', $read], array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, array_values($occurrences)), $times.' times, '.$name);
            }
        }
    }

    /**
     * A class a library marks a method of is looked for in the project's
     * files, by the words that declare one.
     */
    #[Test]
    #[DataProvider('provideComments')]
    public function test_a_run_of_comments_before_the_name_of_a_class_is_passed_over(string $comment, string $read): void
    {
        $this->assertFalse(@preg_match($read, 'x'));

        foreach ([16, 1600] as $times) {
            $source = "<?php\nnamespace App;\n// The steps of the class\n".str_repeat($comment, $times)."\nText::grep('".$read."');\n";
            $declares = "<?php\nnamespace App;\nfinal class ".str_repeat($comment, $times)."\nText { public static function grep(string \$a) {} }\n";
            // PHP reads both sources, and throws for one it refuses.
            $this->assertNotSame([], token_get_all($source, \TOKEN_PARSE));
            $this->assertNotSame([], token_get_all($declares, \TOKEN_PARSE));
            $marks = "<?php\nnamespace App;\nfinal class Text { public static function grep(#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] string \$a) {} }\n";

            foreach (['a call alone' => [[], [$read]], 'a class of the project' => [['app/Text.php' => $declares], []]] as $what => [$files, $patterns]) {
                $project = $this->makeProject(['app/run.php' => $source, 'vendor/fix/Text.php' => $marks] + $files);
                foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
                    $occurrences = (new PatternExtractor($strategy))->extract([$project.'/app'], vendorPaths: [$project.'/vendor']);

                    $this->assertSame($patterns, array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, array_values($occurrences)), $what.', '.$times.' times, '.$name);
                }
            }
        }
    }

    /**
     * @return iterable<string, array{comment: string, read: string}>
     */
    public static function provideComments(): iterable
    {
        yield 'a comment between "/*" and "*/"' => ['comment' => ' /* a step */', 'read' => '/run(/'];
        yield 'a comment up to the end of the line' => ['comment' => "// a step\n", 'read' => '/run(/'];
    }

    /**
     * A word a search starts from comes back in the run it passes over: the
     * run is read once however often it does. Sixteen times the run takes
     * some sixteen times as long, where reading what is left of it at each
     * word took over two hundred.
     *
     * @param string $before  the source up to the run
     * @param string $repeat  what the run repeats, the word in it
     * @param string $after   the source after it
     * @param string $library what the library of the project declares
     * @param string $read    the pattern the source holds after the run
     */
    #[Test]
    #[DataProvider('provideWordsThatComeBack')]
    public function test_a_run_that_repeats_the_word_before_it_is_read_once(string $before, string $repeat, string $after, string $library, string $read): void
    {
        $this->assertFalse(@preg_match($read, 'x'));

        $extractions = [];
        foreach (['once' => 1000, 'sixteen times' => 16000] as $size => $times) {
            $source = $before.str_repeat($repeat, $times).$after;
            // PHP reads the source, and throws for one it refuses.
            $this->assertNotSame([], token_get_all($source, \TOKEN_PARSE));
            $project = $this->makeProject(['app/run.php' => $source, 'vendor/fix/declares.php' => "<?php\nnamespace App;\n".$library."\n"]);
            $extractions[$size] = static fn (): array => (new PatternExtractor(new TokenBasedExtractionStrategy()))->extract([$project.'/app'], vendorPaths: [$project.'/vendor']);
            $this->assertSame([$read], array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, array_values($extractions[$size]())), $size);
        }

        $seconds = CpuClock::leastInTurn(array_map(static fn (\Closure $extract): \Closure => static function () use ($extract): void {
            $extract();
        }, $extractions));

        $this->assertGreaterThan(0.0003, $seconds['once']);
        $this->assertLessThan(64 * $seconds['once'], $seconds['sixteen times'], sprintf('%.5f s, then %.5f s for sixteen times the run', $seconds['once'], $seconds['sixteen times']));
    }

    /**
     * @return iterable<string, array{before: string, repeat: string, after: string, library: string, read: string}>
     */
    public static function provideWordsThatComeBack(): iterable
    {
        $mark = '#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] string $a';
        $calls = "\n\\preg_match('/run(/', 'x');\n";
        $line = str_repeat('.', 80)."\n";

        yield '"function", for one of PHP\'s' => ['before' => "<?php\nnamespace App;\n", 'repeat' => "// the function\n", 'after' => $calls, 'library' => '', 'read' => '/run(/'];
        yield '"function", for one a library marks' => ['before' => "<?php\nnamespace App;\n", 'repeat' => "// the function\n", 'after' => $calls, 'library' => 'function grep('.$mark.') {}', 'read' => '/run(/'];
        yield '"function" and the name of one a library marks' => ['before' => "<?php\nnamespace App;\n", 'repeat' => "// the function grep\n", 'after' => $calls, 'library' => 'function grep('.$mark.') {}', 'read' => '/run(/'];
        yield '"class", for one a library marks' => ['before' => "<?php\nnamespace App;\n", 'repeat' => "# the class\n", 'after' => $calls, 'library' => 'final class Text { public static function grep('.$mark.') {} }', 'read' => '/run(/'];
        yield 'the name of a class of patterns' => ['before' => "<?php\nuse Nette\\Utils\\{Strings\n", 'repeat' => "// Strings\n", 'after' => "};\nnew \\Symfony\\Component\\Validator\\Constraints\\Regex('/run(/');\n", 'library' => '', 'read' => '/run(/'];
        yield 'an ignore marker' => ['before' => "<?php\n/*\n", 'repeat' => ' * @regex-ignore-next-line a '.$line, 'after' => ' */ $a = 1;'.$calls, 'library' => '', 'read' => '/run(/'];
        // The column of a marker is counted from the start of its line, which
        // is not looked for again from each marker of the line.
        foreach (['an ignore marker' => '@regex-ignore-next-line a ', 'a target marker' => '@regex-target-next-line >=8.1 '] as $marker => $text) {
            yield $marker.' after another on its line' => ['before' => "<?php\n", 'repeat' => '/* '.$text.trim($line).' */', 'after' => ' $a = 1;'.$calls, 'library' => '', 'read' => '/run(/'];
            yield $marker.', lines ended by a carriage return' => ['before' => "<?php\n/*\r", 'repeat' => ' * '.$text.trim($line)."\r", 'after' => ' */ $a = 1;'.$calls, 'library' => '', 'read' => '/run(/'];
        }
        yield 'a target marker' => ['before' => "<?php\n/*\n", 'repeat' => ' * @regex-target-next-line >=8.1 '.$line, 'after' => ' */ $a = 1;'.$calls, 'library' => '', 'read' => '/run(/'];
    }

    /**
     * Nor does it grow with the square of the run where PCRE2 runs without
     * its JIT. PHP keeps a regex as it compiled it: a PHP of its own
     * measures.
     *
     * @param string $work what is measured, a closure given how many times the run repeats
     */
    #[Test]
    #[DataProvider('provideWorksWithoutTheJit')]
    public function test_a_run_is_read_once_without_the_jit(string $work): void
    {
        $code = 'require $argv[1]; "1" === ini_get("pcre.jit") && exit(2); $work = '.$work.'; $works = [];'
            .' foreach ([4000, 64000] as $times) { $works[] = $work($times); }'
            .' echo implode(" ", PHPRegex\\Tests\\Support\\CpuClock::leastInTurn($works));';
        $process = proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-d', 'memory_limit=512M', '-d', 'pcre.jit=0', '-r', $code, '--', \dirname(__DIR__, 3).'/vendor/autoload.php'], ProcessPipes::descriptors(), $pipes);
        $this->assertIsResource($process);
        [$output, $errors] = ProcessPipes::drain($pipes);
        array_map(fclose(...), $pipes);
        $this->assertSame(0, proc_close($process), $output.$errors);
        $seconds = array_map(floatval(...), explode(' ', $output));
        $this->assertCount(2, $seconds, $output.$errors);
        [$once, $sixteen] = $seconds;

        $this->assertGreaterThan(0.0003, $once);
        $this->assertLessThan(64 * $once, $sixteen, sprintf('%.5f s, then %.5f s for sixteen times the run', $once, $sixteen));
    }

    /**
     * @return iterable<string, array{work: string}>
     */
    public static function provideWorksWithoutTheJit(): iterable
    {
        yield 'the names a file declares' => ['work' => 'static function (int $times): Closure {'
            .' $source = "<?php\n/*\n".str_repeat("function a(\n", 2 * $times)."*/\n";'
            .' return static function () use ($source): void { PHPRegex\Linter\Extraction\PatternAttributeScanner::mayDeclare($source, ["grep" => true]) && exit(1); }; }'];
        yield 'the blanks before a bound of a target marker' => ['work' => 'static function (int $times): Closure {'
            .' $text = "php>=8.4".str_repeat(" ", 4 * $times)."<8.6 || >=9.0";'
            .' return static function () use ($text): void { [[80400, 80600], [90000, null]] === PHPRegex\Linter\Config\TargetConstraint::fromMarker($text)?->php || exit(1); }; }'];
    }

    /**
     * Whether a marker silences a pattern is told from its line, not from
     * each of the markers of the file.
     */
    #[Test]
    public function test_a_marker_on_each_line_is_looked_up_by_the_line(): void
    {
        $extractions = [];
        foreach (['few' => 500, 'many' => 8000] as $size => $lines) {
            $project = $this->makeProject(['app/run.php' => "<?php\n".str_repeat("preg_match('/a/', \$s); // @regex-ignore\npreg_match('/b/', \$s);\n", $lines)]);
            $extractions[$size] = static fn (): array => (new PatternExtractor(new TokenBasedExtractionStrategy()))->extract([$project.'/app']);
            $silenced = array_count_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern.($occurrence->isIgnored ? ' silenced' : ''), $extractions[$size]()));
            $this->assertSame(['/a/ silenced' => $lines, '/b/' => $lines], $silenced, $size);
        }

        $seconds = CpuClock::leastInTurn(array_map(static fn (\Closure $extract): \Closure => static function () use ($extract): void {
            $extract();
        }, $extractions));

        $this->assertGreaterThan(0.0003, $seconds['few']);
        $this->assertLessThan(64 * $seconds['few'], $seconds['many'], sprintf('%.5f s, then %.5f s for sixteen times the lines', $seconds['few'], $seconds['many']));
    }

    /**
     * Nor is an issue compared with each of them, in the whole lint: five
     * markers for each pattern, the first of which silences its issue.
     */
    #[Test]
    #[DataProvider('provideInvalidPatterns')]
    public function test_an_issue_is_silenced_by_the_markers_of_its_line(string $pattern): void
    {
        $this->assertFalse(@preg_match($pattern, 'aa'));

        $lints = [];
        foreach (['few' => 250, 'many' => 4000] as $size => $patterns) {
            $call = "preg_match('".$pattern."', \$s);";
            $silenced = $call." // @regex-ignore\n".str_repeat("// @regex-ignore-next-line\n\n", 4);
            $project = $this->makeProject(['app/run.php' => "<?php\n".str_repeat($silenced, $patterns).$call."\n"]);
            $request = new LintRequest([$project.'/app'], [], 1, checkOptimizations: false, reportUnmatchedIgnores: false);
            $lints[$size] = static function () use ($request): LintReport {
                $extractor = new PatternExtractor(new TokenBasedExtractionStrategy());
                $service = new LintService(new AnalysisService(RegexParser::create()), new PatternSourceCollection([new PhpFilePatternSource($extractor)]));

                return $service->analyze($service->collectPatterns($request), $request);
            };
            $this->assertSame([9 * $patterns + 2], array_map(
                static fn (LintIssue $issue): int => $issue->line,
                array_merge(...array_column($lints[$size]()->results, 'issues')),
            ), $size);
        }

        $seconds = CpuClock::leastInTurn(array_map(static fn (\Closure $lint): \Closure => static function () use ($lint): void {
            $lint();
        }, $lints));

        $this->assertGreaterThan(0.0003, $seconds['few']);
        $this->assertLessThan(40 * $seconds['few'], $seconds['many'], sprintf('%.5f s, then %.5f s for sixteen times the lines', $seconds['few'], $seconds['many']));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideInvalidPatterns(): iterable
    {
        yield 'the bounds of a repeat out of order' => ['pattern' => '/a{2,1}/'];
    }

    /**
     * The comments of a Twig template on one line are read the same.
     */
    #[Test]
    public function test_a_line_of_twig_comments_is_read_once(): void
    {
        $reads = [];
        foreach (['once' => 1000, 'sixteen times' => 16000] as $size => $times) {
            $template = '<p>'.str_repeat('{# @regex-ignore-next-line a '.str_repeat('.', 80).' #}', $times)."</p>\n";
            $markers = TwigTemplatePatternSource::read($template, 'page.html.twig')[0]->ignores ?? [];
            $this->assertCount($times, $markers, $size);
            $this->assertSame([1, (int) strrpos($template, '@') + 1], [$markers[$times - 1]->line, $markers[$times - 1]->column], $size);
            $reads[$size] = static function () use ($template): void {
                TwigTemplatePatternSource::read($template, 'page.html.twig');
            };
        }

        $seconds = CpuClock::leastInTurn($reads);

        $this->assertGreaterThan(0.0003, $seconds['once']);
        $this->assertLessThan(64 * $seconds['once'], $seconds['sixteen times'], sprintf('%.5f s, then %.5f s for sixteen times the comments', $seconds['once'], $seconds['sixteen times']));
    }

    /**
     * @return iterable<string, array{before: string, repeat: string, after: string, read: string}>
     */
    public static function provideSources(): iterable
    {
        $comments = ['block comments' => "/* step */\n", 'line comments' => "// step\n", 'comments of both kinds' => "/* step */ # step\n"];
        $calls = "\n\\preg_match('/run(/', 'x');\n";

        foreach ($comments as $kind => $comment) {
            yield $kind.' after "function"' => ['before' => "<?php\n// The steps of the function\n", 'repeat' => $comment, 'after' => $calls, 'read' => '/run(/'];
            yield $kind.' after "function" and a name PHP has' => ['before' => "<?php\n// The steps of the function preg_match\n", 'repeat' => $comment, 'after' => $calls, 'read' => '/run(/'];
            yield $kind.' after "function define"' => ['before' => "<?php\n// The steps of the function define\n", 'repeat' => $comment, 'after' => $calls, 'read' => '/run(/'];
            yield $kind.' after the name of a class of patterns' => ['before' => "<?php\n// Composer\\Pcre, and its class Preg\n", 'repeat' => $comment, 'after' => "\n\\Nette\\Utils\\Strings::match('x', '/run(/'); // as\n", 'read' => '/run(/'];
        }

        // A line of 1,600 blanks in a comment, and a word that a marker begins.
        yield 'blanks before a word that is no ignore marker' => ['before' => "<?php\n/*\n", 'repeat' => ' ', 'after' => 'see @regex-ignored */'.$calls, 'read' => '/run(/'];
        yield 'blanks before a word that is no target marker' => ['before' => "<?php\n/*\n", 'repeat' => "\t", 'after' => 'see @regex-targets */'.$calls, 'read' => '/run(/'];
    }
}
