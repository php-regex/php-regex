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

namespace PHPRegex\Tests\Unit\Lint\Extraction;

use PhpParser\ParserFactory;
use PHPRegex\Linter\Extraction\InteropPresets;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Tests\Support\ExtractsWithBothStrategies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A ternary whose condition is the literal true or false, in any case,
 * qualified or not, in parentheses or not, takes one arm on every run:
 * that arm alone is read. Any other condition leaves both arms, each a
 * value the expression may take.
 *
 * PHP runs each file, its preg_match() printing the pattern it is given:
 * what it prints is what is read, or a part of it where the condition is
 * not read.
 */
final class LiteralConditionTernaryTest extends TestCase
{
    use ExtractsWithBothStrategies;

    /**
     * @return iterable<string, array{code: string, patterns: list<string>, exact: bool}>
     */
    public static function provideTernaries(): iterable
    {
        yield 'true, in a class constant' => [
            'code' => "final class C\n{\n    const RE = true ? '/then/' : '/else/';\n\n    public static function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s);\n    }\n}\n\nC::run('x');\n",
            'patterns' => ['/then/'],
            'exact' => true,
        ];
        yield 'false, in a constant of the file' => [
            'code' => "const RE = false ? '/then/' : '/else/';\n\npreg_match(RE, 'x');\n",
            'patterns' => ['/else/'],
            'exact' => true,
        ];
        yield 'TRUE qualified, in a namespace' => [
            'code' => "namespace App;\n\nconst RE = \\TRUE ? '/then/' : '/else/';\n\n\\preg_match(RE, 'x');\n",
            'patterns' => ['/then/'],
            'exact' => true,
        ];
        yield 'false in parentheses, assigned to a variable' => [
            'code' => "function run(string \$s): int\n{\n    \$re = (false) ? '/then/' : '/else/';\n\n    return preg_match(\$re, \$s);\n}\n\nrun('x');\n",
            'patterns' => ['/else/'],
            'exact' => true,
        ];
        yield 'a short ternary, its first operand a pattern' => [
            'code' => "const RE = '/first/' ?: '/second/';\n\npreg_match(RE, 'x');\n",
            'patterns' => ['/first/'],
            'exact' => true,
        ];
        yield 'a condition the file does not prove' => [
            'code' => "const RE = PHP_INT_SIZE > 4 ? '/then/' : '/else/';\n\npreg_match(RE, 'x');\n",
            'patterns' => ['/else/', '/then/'],
            'exact' => false,
        ];
        // "use const App\FLAG as true" gives an unqualified "true", in the
        // case it is imported in, to the constant.
        yield 'true imported as another constant' => [
            'code' => "namespace App;\n\nconst FLAG = false;\n\nuse const App\\FLAG as true;\n\nconst RE = true ? '/then/' : '/else/';\n\npreg_match(RE, 'x');\n",
            'patterns' => ['/else/', '/then/'],
            'exact' => false,
        ];
        yield 'false imported from a group' => [
            'code' => "namespace App;\n\nconst FLAG = true;\n\nuse const App\\{FLAG as false};\n\nconst RE = (false) ? '/then/' : '/else/';\n\npreg_match(RE, 'x');\n",
            'patterns' => ['/else/', '/then/'],
            'exact' => false,
        ];
        yield 'true written in another case than the import' => [
            'code' => "namespace App;\n\nconst FLAG = false;\n\nuse const App\\FLAG as true;\n\nconst RE = TRUE ? '/then/' : '/else/';\n\npreg_match(RE, 'x');\n",
            'patterns' => ['/then/'],
            'exact' => true,
        ];
        yield 'true qualified beside the import' => [
            'code' => "namespace App;\n\nconst FLAG = false;\n\nuse const App\\FLAG as true;\n\nconst RE = \\true ? '/then/' : '/else/';\n\npreg_match(RE, 'x');\n",
            'patterns' => ['/then/'],
            'exact' => true,
        ];
        yield 'true joined to another operand' => [
            'code' => "const RE = true && PHP_INT_SIZE > 4 ? '/then/' : '/else/';\n\npreg_match(RE, 'x');\n",
            'patterns' => ['/else/', '/then/'],
            'exact' => false,
        ];
    }

    /**
     * @param list<string> $patterns the patterns read, sorted
     */
    #[Test]
    #[DataProvider('provideTernaries')]
    public function test_a_ternary_on_a_literal_condition_takes_one_arm(string $code, array $patterns, bool $exact): void
    {
        $given = self::givenByPhp($code);
        if ($exact) {
            $this->assertSame($patterns, $given, 'PHP gives the call these patterns.');
        } else {
            $this->assertSame([], array_values(array_diff($given, $patterns)), 'PHP gives the call none but these patterns.');
            $this->assertNotSame($patterns, $given);
        }

        $read = $this->patternsReadByBoth("<?php\n\n".$code);
        sort($read, \SORT_STRING);
        $this->assertSame($patterns, $read);
    }

    /**
     * @return iterable<string, array{code: string, prints: string|null, patterns: list<string>}>
     */
    public static function provideRelativeConditions(): iterable
    {
        yield 'true' => ['code' => "const RE = namespace\\true ? '/then/' : '/else/';\n", 'prints' => '/then/', 'patterns' => ['/then/']];
        yield 'FALSE, in parentheses' => ['code' => "const RE = (NAMESPACE\\FALSE) ? '/then/' : '/else/';\n", 'prints' => '/else/', 'patterns' => ['/else/']];
        // The constant App\true, which nothing declares.
        yield 'true, in a namespace' => ['code' => "namespace App;\n\nconst RE = namespace\\true ? '/then/' : '/else/';\n", 'prints' => null, 'patterns' => ['/else/', '/then/']];
    }

    /**
     * "namespace\true" is the literal out of any namespace, and a constant
     * of the namespace in one.
     *
     * @param string|null  $prints   the value PHP gives the constant, null when it throws
     * @param list<string> $patterns the patterns read, sorted
     */
    #[Test]
    #[DataProvider('provideRelativeConditions')]
    public function test_a_relative_condition_is_the_literal_out_of_any_namespace(string $code, ?string $prints, array $patterns): void
    {
        [$status, $out, $err] = self::runPhp($code.'echo RE;');
        if (null === $prints) {
            $this->assertNotSame(0, $status);
            $this->assertStringContainsString('Undefined constant "App\\true"', $err);
        } else {
            $this->assertSame([0, $prints, ''], [$status, $out, $err]);
        }

        $read = $this->patternsReadByBoth("<?php\n\n".$code."\npreg_match(RE, 'x');\n");
        sort($read, \SORT_STRING);
        $this->assertSame($patterns, $read);
    }

    /**
     * @return iterable<string, array{code: string, patterns: list<string>}>
     */
    public static function provideImportedKeywords(): iterable
    {
        yield 'false as the pattern' => ['code' => "const RE = '/re/';\n\nuse const App\\RE as false;\n\npreg_match(false, 'x');\n", 'patterns' => ['/re/']];
        yield 'true as a key' => ['code' => "const K = 0;\n\nuse const App\\K as true;\n\nconst L = ['/zero/', '/one/'];\n\npreg_match(L[true], 'x');\n", 'patterns' => ['/zero/']];
        yield 'null as a key' => ['code' => "const K = 1;\n\nuse const App\\K as null;\n\nconst L = ['' => '/empty/', 1 => '/one/'];\n\npreg_match(L[null], 'x');\n", 'patterns' => ['/one/']];
        yield 'true in a condition' => ['code' => "const RE = '/re/';\n\nuse const App\\RE as true;\n\nfunction f(string \$re): void\n{\n    \$p = '/re/';\n    if (\$p === true) {\n        preg_match(\$p, \$re);\n    }\n}\n\nf('x');\n", 'patterns' => ['/re/']];
        yield 'false in a condition' => ['code' => "const RE = '/re/';\n\nuse const App\\RE as false;\n\nfunction f(string \$re): void\n{\n    \$p = '/re/';\n    if (\$p === false) {\n        preg_match(\$p, \$re);\n    }\n}\n\nf('x');\n", 'patterns' => ['/re/']];
        yield 'null in a condition' => ['code' => "const RE = '/re/';\n\nuse const App\\RE as null;\n\nfunction f(string \$re): void\n{\n    \$p = '/re/';\n    if (\$p === null) {\n        preg_match(\$p, \$re);\n    }\n}\n\nf('x');\n", 'patterns' => ['/re/']];
        yield 'NULL in a condition, null imported' => ['code' => "const RE = '/re/';\n\nuse const App\\RE as null;\n\nfunction f(string \$re): void\n{\n    \$p = '/re/';\n    if (\$p === NULL) {\n        preg_match(\$p, \$re);\n    }\n}\n\nf('x');\n", 'patterns' => []];
        yield 'null in a condition, under another name' => ['code' => "use const null as none;\n\nfunction f(string \$re): void\n{\n    \$p = '/re/';\n    if (\$p === none) {\n        preg_match(\$p, \$re);\n    }\n}\n\nf('x');\n", 'patterns' => []];
        yield 'NULL as a key, null imported' => ['code' => "const K = 1;\n\nuse const App\\K as null;\n\nconst L = ['' => '/empty/', 1 => '/one/'];\n\npreg_match(L[NULL], 'x');\n", 'patterns' => ['/empty/']];
    }

    /**
     * An imported keyword is its constant wherever a value is read, not
     * only in a condition.
     *
     * @param list<string> $patterns
     */
    #[Test]
    #[DataProvider('provideImportedKeywords')]
    public function test_an_imported_keyword_is_read_as_its_constant(string $code, array $patterns): void
    {
        $code = "namespace App;\n\n".$code;
        $this->assertSame($patterns, self::givenByPhp($code));
        $this->assertSame($patterns, $this->patternsReadByBoth("<?php\n\n".$code));
    }

    /**
     * @return iterable<string, array{code: string, given: array<int|string, mixed>, read: list<array{string, string|null, string|null}>}>
     */
    public static function provideKeywordsGivenToAWrapper(): iterable
    {
        $imports = 'namespace App { use Nette\Utils\Strings; use const App\FLAG as %s; const FLAG = %s; %s }';
        yield 'true, imported' => ['code' => \sprintf($imports, 'true', '0', 'Strings::match(\'s\', \'/a/\', utf8: true);'), 'given' => ['s', '/a/', 'utf8' => 0], 'read' => [['', null, 'opaque']]];
        yield 'false, imported' => ['code' => \sprintf($imports, 'false', '1', 'Strings::match(\'s\', \'/a/\', utf8: (false));'), 'given' => ['s', '/a/', 'utf8' => 1], 'read' => [['', null, 'opaque']]];
        yield 'true in another case than the import' => ['code' => \sprintf($imports, 'true', '0', 'Strings::match(\'s\', \'/a/\', utf8: TRUE);'), 'given' => ['s', '/a/', 'utf8' => true], 'read' => [['/a/u', null, null], ['', null, 'constant']]];
        yield 'true, relative' => ['code' => 'namespace { use Nette\Utils\Strings; Strings::match(\'s\', \'/a/\', utf8: namespace\true); }', 'given' => ['s', '/a/', 'utf8' => true], 'read' => [['/a/u', null, null], ['', null, 'constant']]];
        yield 'true for the loop, imported' => ['code' => \sprintf($imports, 'true', '0', 'Strings::matchAll(\'s\', \'/a/\', lazy: true);'), 'given' => ['s', '/a/', 'lazy' => 0], 'read' => [['/a/', null, null], ['', null, 'constant']]];
        yield 'true for the loop, relative' => ['code' => 'namespace { use Nette\Utils\Strings; Strings::matchAll(\'s\', \'/a/\', lazy: namespace\true); }', 'given' => ['s', '/a/', 'lazy' => true], 'read' => [['/a/', 'preg_match loop', null], ['', null, 'constant']]];
        yield 'true as the first key, imported' => ['code' => \sprintf($imports, 'true', '\'/k/\'', 'Strings::replace(\'s\', [true => \'/a/\', \'/b/\' => \'c\']);'), 'given' => ['s', ['/k/' => '/a/', '/b/' => 'c']], 'read' => [['/k/', 'preg_replace', null], ['', null, 'constant'], ['/b/', 'preg_replace', null], ['', null, 'constant']]];
        yield 'true as the first key, relative' => ['code' => 'namespace { use Nette\Utils\Strings; Strings::replace(\'s\', [namespace\true => \'/a/\', \'/b/\' => \'/c/\']); }', 'given' => ['s', [1 => '/a/', '/b/' => '/c/']], 'read' => [['/a/', 'preg_replace', null], ['', null, 'constant'], ['/c/', 'preg_replace', null], ['', null, 'constant']]];
        yield 'a sign over an integer in parentheses as the first key' => ['code' => 'namespace { use Nette\Utils\Strings; Strings::replace(\'s\', [-(1) => \'/a/\', \'/b/\' => \'/c/\']); }', 'given' => ['s', [-1 => '/a/', '/b/' => '/c/']], 'read' => [['/a/', 'preg_replace', null], ['', null, 'constant'], ['/c/', 'preg_replace', null], ['', null, 'constant']]];
        yield 'a sign in parentheses over an integer in parentheses as the first key' => ['code' => 'namespace { use Nette\Utils\Strings; Strings::replace(\'s\', [(-(1)) => \'/a/\', \'/b/\' => \'/c/\']); }', 'given' => ['s', [-1 => '/a/', '/b/' => '/c/']], 'read' => [['/a/', 'preg_replace', null], ['', null, 'constant'], ['/c/', 'preg_replace', null], ['', null, 'constant']]];
        yield 'a sign over a float in parentheses as the first key' => ['code' => 'namespace { use Nette\Utils\Strings; Strings::replace(\'s\', [-(1.0) => \'/a/\', \'/b/\' => \'/c/\']); }', 'given' => ['s', [-1 => '/a/', '/b/' => '/c/']], 'read' => [['/a/', 'preg_replace', null], ['', null, 'constant'], ['/c/', 'preg_replace', null], ['', null, 'constant']]];
        yield 'a sign over a numeric string as the first key' => ['code' => 'namespace { use Nette\Utils\Strings; Strings::replace(\'s\', [-\'1\' => \'/a/\', \'/b/\' => \'/c/\']); }', 'given' => ['s', [-1 => '/a/', '/b/' => '/c/']], 'read' => [['/a/', 'preg_replace', null], ['', null, 'constant'], ['/c/', 'preg_replace', null], ['', null, 'constant']]];
        yield 'a sign over a true that is a constant, as the first key' => ['code' => \sprintf($imports, 'true', '2', 'Strings::replace(\'s\', [-true => \'/a/\', \'/b/\' => \'/c/\']);'), 'given' => ['s', [-2 => '/a/', '/b/' => '/c/']], 'read' => [['', null, 'opaque'], ['/b/', 'preg_replace', null], ['', null, 'constant']]];
    }

    /**
     * A wrapper told by an argument how to read its pattern is told by the
     * constant, where the keyword is imported: what is read is each pattern,
     * the loop it runs in, and the state of each argument. The first key of
     * a list tells the patterns from the replacements: PHP stores an int
     * for a number under its sign and its parentheses.
     *
     * @param array<int|string, mixed>                      $given what PHP gives the wrapper
     * @param list<array{string, string|null, string|null}> $read
     */
    #[Test]
    #[DataProvider('provideKeywordsGivenToAWrapper')]
    public function test_an_imported_keyword_given_to_a_wrapper_is_its_constant(string $code, array $given, array $read): void
    {
        $wrapper = 'namespace Nette\Utils { class Strings { public static function __callStatic(string $name, array $given): void { echo serialize($given); } } } ';
        $this->assertSame([0, serialize($given), ''], self::runPhp($wrapper.$code));

        $registry = PatternFunctionRegistry::native()->withPresets([InteropPresets::NETTE_UTILS]);
        $file = $this->makeProject(['subject.php' => '<?php '.$code]).'/subject.php';
        foreach ([PhpParserExtractionStrategy::class, TokenBasedExtractionStrategy::class] as $strategy) {
            if (PhpParserExtractionStrategy::class === $strategy && !class_exists(ParserFactory::class)) {
                continue;
            }

            $this->assertSame($read, array_map(
                static fn (PatternOccurrence $occurrence): array => [$occurrence->pattern, $occurrence->everyMatch, $occurrence->state],
                (new $strategy([], $registry))->extractWithArguments([$file]),
            ), $strategy);
        }
    }

    /**
     * The patterns PHP gives preg_match() running the code, with a
     * function of the namespace standing for it, sorted.
     *
     * @return list<string>
     */
    private static function givenByPhp(string $code): array
    {
        $printer = "function preg_match(string \$pattern, string \$subject): int { echo \$pattern, \"\\n\"; return 0; }\n";
        $oracle = str_starts_with($code, 'namespace App;')
            ? str_replace(['namespace App;', '\\preg_match('], ['namespace App; '.$printer, 'preg_match('], $code)
            : 'namespace Oracle; '.$printer.$code;
        [$status, $out, $err] = self::runPhp($oracle);
        self::assertSame(0, $status, $err);

        $given = array_values(array_filter(explode("\n", $out), static fn (string $line): bool => '' !== $line));
        sort($given, \SORT_STRING);

        return $given;
    }

    /**
     * The status, the output and the errors of PHP running the code.
     *
     * @return array{int, string, string}
     */
    private static function runPhp(string $code): array
    {
        $process = \proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);

        return [\proc_close($process), $out, $err];
    }
}
