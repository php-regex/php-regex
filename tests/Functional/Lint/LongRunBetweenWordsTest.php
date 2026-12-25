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

use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternExtractor;
use PHPRegex\Linter\PatternOccurrence;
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
