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
use PHPRegex\Linter\Extraction\ExtractorInterface;
use PHPRegex\Linter\Extraction\InteropPresets;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\ExtractsWithBothStrategies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Both strategies must see the same patterns.
 *
 * Which one runs depends on whether nikic/php-parser is installed, so a gap
 * between them means installing an optional dependency changes what the lint
 * reports.
 */
final class ExtractionStrategyParityTest extends TestCase
{
    use ExtractsWithBothStrategies;

    /**
     * @var list<string>
     */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->files = [];
    }

    /**
     * @return iterable<string, array{string, array<int, string>, array<int, string>}|array{fixture: string, presets: array<int, string>, expected: array<int, string>}>
     */
    public static function provideFixtures(): iterable
    {
        yield 'composer/pcre wrappers' => [
            'interop_composer_pcre.php',
            [],
            ['/imported/', '/is-match/', '/aliased/', '/fully-qualified/', '/callback-a/', '/callback-b/'],
        ];

        yield 'a project class named like a wrapper' => [
            'interop_shadowed_class.php',
            [],
            [],
        ];

        yield 'nette/utils, pattern in second argument' => [
            'interop_nette_utils.php',
            ['nette-utils'],
            ['/second-argument/', '/replace-key/'],
        ];

        yield 'arrays of patterns' => [
            'array_of_patterns.php',
            [],
            ['/array-a/', '/array-b/', '/keys-a/', '/keys-b/'],
        ];

        yield 'namespaced drop-in functions' => [
            'namespaced_drop_in.php',
            [],
            ['/aliased-drop-in/', '/qualified-drop-in/'],
        ];

        yield 'native preg_* calls' => [
            'multiple_preg_functions.php',
            [],
            ['/test/', '/old/', '/\\s+/'],
        ];

        // The expected values are the same literals as the fixtures, so PHP
        // decodes them, not the test.
        yield 'nowdoc' => [
            'fixture' => 'parity_nowdoc.php',
            'presets' => [],
            'expected' => [<<<'RE'
                /nowdoc
                  (\d+) \. \\x \' $x " {$y} \u{41}

                /x
                RE, '/nowdoc-in-array/', '/after-nowdoc/'],
        ];

        yield 'heredoc_plain' => [
            'fixture' => 'parity_heredoc_plain.php',
            'presets' => [],
            'expected' => [<<<RE
                /heredoc
                  (\d+) \. \\x \" \$ \x41 \101 \u{42} \t {x} $) a$

                /x
                RE],
        ];

        yield 'heredoc_interpolated' => [
            'fixture' => 'parity_heredoc_interpolated.php',
            'presets' => [],
            'expected' => [],
        ];

        yield 'named_pattern_first' => [
            'fixture' => 'parity_named_pattern_first.php',
            'presets' => [],
            'expected' => ['/named-first/i'],
        ];

        yield 'named_pattern_second' => [
            'fixture' => 'parity_named_pattern_second.php',
            'presets' => [],
            'expected' => ['/named-second/', '/named-wrapper/', '/named-trailing-comma/'],
        ];

        yield 'nette_replace_string_form' => [
            'fixture' => 'parity_nette_replace_string_form.php',
            'presets' => ['nette-utils'],
            'expected' => ['/nette-string/'],
        ];

        yield 'spread_before_pattern' => [
            'fixture' => 'parity_spread_before_pattern.php',
            'presets' => ['nette-utils'],
            'expected' => ['/before-spread/'],
        ];

        yield 'binary_prefix' => [
            'fixture' => 'parity_binary_prefix.php',
            'presets' => [],
            'expected' => ['/binary-single/', '/binary-upper/', "/binary-\d\x41/", <<<'RE'
                /binary-nowdoc\d/
                RE, '/binary-in-array/'],
        ];

        // Nette's Strings::replace() reads the keys of an array whose first
        // key is a string when the replacement is no callable, and the
        // values otherwise (Strings.php, replace()). A replacement that is
        // not a literal is taken for a string.
        yield 'nette_replace_keys' => [
            'fixture' => 'parity_nette_replace_keys.php',
            'presets' => ['nette-utils'],
            'expected' => ['/keys-no-replacement/', '/keys-string-a/', '/keys-string-b/', '01', '/keys-unknown-replacement/', '/keys-property-of-new/', '/keys-coalesce-callable/', '/keys-ternary-callable/', '/keys-closure-called/', '/keys-property-of-this/', '/keys-unimported-closure/', '/keys-after-null/'],
        ];

        yield 'nette_replace_list' => [
            'fixture' => 'parity_nette_replace_list.php',
            'presets' => ['nette-utils'],
            'expected' => ['/list-a/', '/list-b/', '/list-int-key/', '/list-numeric-string-key/', '/list-array-syntax/', '/list-negative-key/', '/list-parenthesized-key/', '/list-parenthesized-negative-key/', '/list-bool-key/', '/list-false-key/', '/list-float-key/', '/list-plus-key/', '/list-negative-float-key/'],
        ];

        yield 'nette_replace_callback' => [
            'fixture' => 'parity_nette_replace_callback.php',
            'presets' => ['nette-utils'],
            'expected' => ['/callback-closure/', '/callback-arrow/', '/callback-static/', '/callback-first-class/', '/callback-array/', '/callback-invokable/', '/callback-parenthesized/', '/callback-array-syntax/', '/callback-this/', '/callback-object-cast/', '/callback-array-cast/', '/callback-clone/', '/callback-from-callable/', '/callback-imported-from-callable/', '/callback-static-first-class/', '/callback-attribute/', '/callback-named/'],
        ];

        yield 'escapes_and_newlines' => [
            'fixture' => 'parity_escapes_and_newlines.php',
            'presets' => [],
            'expected' => ["/upper-\X41\X4/", <<<RE
                /heredoc-upper-\X41/
                RE, "/trailing-newline/\n", <<<'RE'
                /heredoc-blank-line/

                RE, "/flags-then-newline/i\n"],
        ];

        // Each opener a closure, an attribute or an interpolation brings is
        // closed before the next key is read.
        yield 'array_openers' => [
            'fixture' => 'parity_array_openers.php',
            'presets' => [],
            'expected' => ['/attr-a/', '/attr-b/', '/real/'],
        ];

        // A pattern the file proves through a constant, a property or a
        // local variable is read once, at its literal.
        yield 'resolution' => [
            'fixture' => 'parity_resolution.php',
            'presets' => [],
            'expected' => ['/namespace-const/', '/self-constant/', '/abc+/i', '/list-a/', '/list-b/', '/property/', '/variable-a/', '/variable-b/'],
        ];

        yield 'presets and native APIs beyond preg_*' => [
            'fixture' => 'parity_presets.php',
            'presets' => ['phpunit', 'webmozart-assert', 'beberlei-assert', 'symfony-validator'],
            'expected' => ['/symfony-attribute/', '/phpunit-this/', '/phpunit-named/', '/phpunit-expectation/', '/webmozart/', '/beberlei/', '/symfony-new/', '/regex-iterator/', '/filter-var/', '/after-spread/'],
        ];
    }

    /**
     * @param array<int, string> $presets
     * @param array<int, string> $expected
     */
    #[Test]
    #[DataProvider('provideFixtures')]
    public function test_both_strategies_extract_the_same_patterns(string $fixture, array $presets, array $expected): void
    {
        if (!class_exists(ParserFactory::class)) {
            $this->markTestSkipped('nikic/php-parser is required to compare both strategies.');
        }

        $file = __DIR__.'/../../../Fixtures/Extractor/'.$fixture;
        $registry = PatternFunctionRegistry::create(['composer-pcre', ...$presets]);

        $fromTokens = $this->patterns(new TokenBasedExtractionStrategy([], $registry), $file);
        $fromAst = $this->patterns(new PhpParserExtractionStrategy([], $registry), $file);

        $this->assertSame($expected, $fromAst);
        $this->assertSame($fromAst, $fromTokens);
    }

    /**
     * @return iterable<string, array{fixture: string, expected: array<int, string>}>
     */
    public static function provideAliasedImports(): iterable
    {
        yield 'composer/pcre' => ['fixture' => 'interop_aliased_composer_pcre.php', 'expected' => ['/aliased-composer/']];
        yield 'nette/utils' => ['fixture' => 'interop_aliased_nette_utils.php', 'expected' => ['/aliased-nette/']];
        yield 'spatie/regex' => ['fixture' => 'interop_aliased_spatie_regex.php', 'expected' => ['/aliased-spatie/']];
        yield 'illuminate/support' => ['fixture' => 'interop_aliased_laravel_str.php', 'expected' => ['/aliased-laravel/']];
        yield 'group use split inside the namespace' => ['fixture' => 'interop_aliased_split_group_use.php', 'expected' => ['/split-composer/', '/split-laravel/']];
    }

    /**
     * @param array<int, string> $expected
     */
    #[Test]
    #[DataProvider('provideAliasedImports')]
    public function test_an_aliased_wrapper_import_opens_the_file(string $fixture, array $expected): void
    {
        $file = __DIR__.'/../../../Fixtures/Extractor/'.$fixture;
        $registry = PatternFunctionRegistry::create(InteropPresets::names());

        $this->assertSame($expected, $this->patterns(new TokenBasedExtractionStrategy([], $registry), $file));

        // Without nikic/php-parser the parser strategy has nothing to compare.
        if (class_exists(ParserFactory::class)) {
            $this->assertSame($expected, $this->patterns(new PhpParserExtractionStrategy([], $registry), $file));
        }
    }

    #[Test]
    public function test_fqcn_resolution_rejects_another_class_of_a_wrapper_namespace(): void
    {
        $file = __DIR__.'/../../../Fixtures/Extractor/interop_aliased_unrelated_class.php';
        $registry = PatternFunctionRegistry::create(InteropPresets::names());

        $this->assertSame([], $this->patterns(new TokenBasedExtractionStrategy([], $registry), $file));

        if (class_exists(ParserFactory::class)) {
            $this->assertSame([], $this->patterns(new PhpParserExtractionStrategy([], $registry), $file));
        }
    }

    /**
     * @return iterable<string, array{literal: string}>
     */
    public static function provideHeredocLiterals(): iterable
    {
        yield 'indented closing marker' => ['literal' => "<<<RE\n    /a/\n      b\n    RE"];
        yield 'whitespace-only line shorter than the indentation' => ['literal' => "<<<RE\n    /a/\n  \n\n    b\n    RE"];
        yield 'tab indentation' => ['literal' => "<<<RE\n\t\t/a/\n\t\t\tb\n\t\tRE"];
        yield 'escape decoded after the indentation is removed' => ['literal' => "<<<RE\n    /a\\n  b\\\\/\n    RE"];
        yield 'quote escape kept in a heredoc' => ['literal' => "<<<RE\n    /a\\\"b/\n    RE"];
        yield 'quoted heredoc label' => ['literal' => "<<<\"RE\"\n    /a\\x41/\n    RE"];
        yield 'nowdoc keeps every backslash' => ['literal' => "<<<'RE'\n    /a\\n\\\\\\'\$b/\n    RE"];
        yield 'CRLF line endings' => ['literal' => "<<<RE\r\n    /a/\r\n    b\r\n    RE"];
        yield 'concatenated with a flag' => ['literal' => "<<<'RE'\n    /a/\n    RE . 'i'"];
    }

    #[Test]
    #[DataProvider('provideHeredocLiterals')]
    public function test_both_strategies_decode_a_heredoc_as_php_does(string $literal): void
    {
        $value = $this->write("<?php\nreturn ".$literal.";\n");
        $expected = include $value;
        $this->assertIsString($expected);

        $file = $this->write("<?php\npreg_match(".$literal.", \$subject);\n");

        // PHP itself is the reference, so the tokenizer is checked even
        // without nikic/php-parser.
        $this->assertSame([$expected], $this->patterns(new TokenBasedExtractionStrategy(), $file));
        if (class_exists(ParserFactory::class)) {
            $this->assertSame([$expected], $this->patterns(new PhpParserExtractionStrategy(), $file));
        }
    }

    /**
     * @return iterable<string, array{fixture: string, spec: string, expected: array<int, string>}>
     */
    public static function provideAliasedDeclaredClasses(): iterable
    {
        yield 'namespaced class' => ['fixture' => 'custom_aliased_namespaced_class.php', 'spec' => 'App\\Support\\Re::m', 'expected' => ['/aliased-custom/']];
        yield 'global class' => ['fixture' => 'custom_aliased_global_class.php', 'spec' => 'Text::m', 'expected' => ['/aliased-global/']];
    }

    /**
     * @param array<int, string> $expected
     */
    #[Test]
    #[DataProvider('provideAliasedDeclaredClasses')]
    public function test_an_aliased_import_of_a_declared_class_opens_the_file(string $fixture, string $spec, array $expected): void
    {
        $file = __DIR__.'/../../../Fixtures/Extractor/'.$fixture;
        $registry = PatternFunctionRegistry::native()->withCustomFunctions([$spec]);

        $this->assertSame($expected, $this->patterns(new TokenBasedExtractionStrategy([], $registry), $file));

        if (class_exists(ParserFactory::class)) {
            $this->assertSame($expected, $this->patterns(new PhpParserExtractionStrategy([], $registry), $file));
        }
    }

    /**
     * "use Str;" in a class or enum body uses a trait, and imports nothing:
     * Str still names the class of the namespace, in a method and in a
     * closure alike.
     */
    #[Test]
    public function test_a_trait_use_in_a_class_body_is_no_import(): void
    {
        $file = __DIR__.'/../../../Fixtures/Extractor/parity_trait_use.php';
        $registry = PatternFunctionRegistry::native()->withCustomFunctions(['App\\Support\\Str::matches#1']);
        $expected = ['/in-method/', '/in-closure/', '/in-enum/'];

        $this->assertSame($expected, $this->patterns(new TokenBasedExtractionStrategy([], $registry), $file));

        if (class_exists(ParserFactory::class)) {
            $this->assertSame($expected, $this->patterns(new PhpParserExtractionStrategy([], $registry), $file));
        }
    }

    /**
     * @return iterable<string, array{literal: string}>
     */
    public static function provideHeredocsPhpRefuses(): iterable
    {
        yield 'line indented less than the closing marker' => ['literal' => "<<<RE\n    /a/\n  b\n    RE"];
        yield 'tabs and spaces mixed in the body' => ['literal' => "<<<RE\n    /a/\n  \t\n    RE"];
        yield 'tabs and spaces mixed in the closing marker' => ['literal' => "<<<RE\n \t/a/\n \tRE"];
    }

    #[Test]
    #[DataProvider('provideHeredocsPhpRefuses')]
    public function test_both_strategies_skip_a_heredoc_php_refuses(string $literal): void
    {
        $file = $this->write("<?php\npreg_match(".$literal.", \$subject);\n");

        $this->assertSame([], $this->patterns(new TokenBasedExtractionStrategy(), $file));
        if (class_exists(ParserFactory::class)) {
            // The parser refuses the file too, falls back to the tokenizer,
            // and marks the file: one fallback, no pattern.
            $occurrences = (new PhpParserExtractionStrategy())->extract([$file]);
            $this->assertCount(1, $occurrences);
            $this->assertNotNull($occurrences[0]->parserFallback);
            $this->assertSame('', $occurrences[0]->pattern);
        }
    }

    /**
     * A partial application of a pattern function is no call: neither
     * strategy reads its pattern, a placeholder for any argument, passed by
     * position or by name; the file's other calls are read.
     */
    #[Test]
    public function test_both_strategies_skip_a_partial_application(): void
    {
        $file = $this->write("<?php\npreg_match('/ok1/', \$s);\n"
            ."\$f = preg_replace(\"/(a/\", ?, ?);\n"
            ."\$g = preg_match(\"/(b/\", ?);\n"
            ."\$h = preg_match(subject: ?, pattern: \"/(c/\");\n"
            ."preg_replace('/ok2/', '', \$s);\n");

        $this->assertSame(['/ok1/', '/ok2/'], $this->patterns(new TokenBasedExtractionStrategy(), $file));
        if (class_exists(ParserFactory::class)) {
            $occurrences = array_filter((new PhpParserExtractionStrategy())->extract([$file]), static fn (PatternOccurrence $occurrence): bool => null === $occurrence->parserFallback);
            $this->assertSame(['/ok1/', '/ok2/'], array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences)));
        }
    }

    /**
     * @return iterable<string, array{fixture: string, presets: array<int, string>}>
     */
    public static function providePositionFixtures(): iterable
    {
        yield 'braces, interpolation, parentheses and every literal form' => [
            'fixture' => 'parity_positions.php',
            'presets' => ['nette-utils'],
        ];

        foreach (self::provideFixtures() as $name => $row) {
            yield $name => ['fixture' => $row['fixture'] ?? $row[0], 'presets' => $row['presets'] ?? $row[1]];
        }
    }

    /**
     * @param array<int, string> $presets
     */
    #[Test]
    #[DataProvider('providePositionFixtures')]
    #[RequiresMethod(ParserFactory::class, 'createForHostVersion')]
    public function test_both_strategies_place_occurrences_the_same_way(string $fixture, array $presets): void
    {
        $file = __DIR__.'/../../../Fixtures/Extractor/'.$fixture;
        $registry = PatternFunctionRegistry::create(['composer-pcre', ...$presets]);

        $fromAst = $this->positions(new PhpParserExtractionStrategy([], $registry), $file);

        $this->assertSame($fromAst, $this->positions(new TokenBasedExtractionStrategy([], $registry), $file));
    }

    /**
     * PHP 8.4 reads a member of a new object without parentheses: the
     * replacement is then that member, no callable.
     */
    #[Test]
    public function test_a_member_of_a_new_object_is_no_callable_replacement(): void
    {
        $file = $this->write(<<<'PHP'
            <?php
            use Nette\Utils\Strings;
            Strings::replace($s, ['/property/' => 'a'], new Suffix()->value);
            Strings::replace($s, ['/offset/' => 'a'], new Suffix()['value']);
            Strings::replace($s, ['/constant/' => 'a'], new Suffix()::VALUE);
            Strings::replace($s, ['/anonymous-class-property/' => 'a'], new class { public $p = 'x'; }->p);
            Strings::replace($s, ['/class-from-array/' => 'a'], new $classes['a']);
            PHP);
        $registry = PatternFunctionRegistry::create(['nette-utils']);

        $expected = ['/property/', '/offset/', '/constant/', '/anonymous-class-property/', 'a'];
        $this->assertSame($expected, $this->patterns(new TokenBasedExtractionStrategy([], $registry), $file));
        if (\PHP_VERSION_ID >= 80400 && class_exists(ParserFactory::class)) {
            $this->assertSame($expected, $this->patterns(new PhpParserExtractionStrategy([], $registry), $file));
        }
    }

    /**
     * A wrapper call nested in the subject of another is read once per call,
     * not once per enclosing call.
     */
    #[Test]
    public function test_deeply_nested_calls_are_read_in_linear_time(): void
    {
        $this->assertNestedCallsAreReadInLinearTime(960, static fn (int $depth): string => str_repeat('Strings::match(subject: ', $depth).'$s'.str_repeat(", pattern: '/n/')", $depth).';');
    }

    /**
     * The replacement of each call holds the next one: telling whether it is
     * a callable must not read it again for each call around it.
     */
    #[Test]
    public function test_nested_replace_calls_with_callable_replacements_are_read_in_linear_time(): void
    {
        // Two brackets a call, of the thousand that are read.
        $this->assertNestedCallsAreReadInLinearTime(480, static fn (int $depth): string => str_repeat("Strings::replace(\$s, ['/a/' => 'x'], function (\$m) { return ", $depth).'$m'.str_repeat('; });', $depth));
    }

    #[Test]
    public function test_both_strategies_label_occurrences_the_same_way(): void
    {
        if (!class_exists(ParserFactory::class)) {
            $this->markTestSkipped('nikic/php-parser is required to compare both strategies.');
        }

        $file = __DIR__.'/../../../Fixtures/Extractor/interop_composer_pcre.php';

        $fromTokens = $this->sources(new TokenBasedExtractionStrategy(), $file);
        $fromAst = $this->sources(new PhpParserExtractionStrategy(), $file);

        $this->assertSame([
            'Preg::match()',
            'Preg::isMatch()',
            'Regex::matchAll()',
            'Preg::split()',
            'Preg::replaceCallbackArray()',
            'Preg::replaceCallbackArray()',
        ], $fromAst);
        $this->assertSame($fromAst, $fromTokens);
    }

    /**
     * The fixture holds one pattern argument of each shape, the items of
     * an array literal, those of an array held in a variable and the keys
     * of a callback array included: both
     * strategies anchor the same arguments, at the same places, and give
     * each the same state. They return them beside the patterns extract()
     * returns, one per argument and no more.
     */
    #[Test]
    public function test_both_strategies_give_each_argument_of_the_states_fixture_its_state(): void
    {
        $code = file_get_contents(__DIR__.'/../../../Fixtures/Extractor/parity_states.php');
        $this->assertIsString($code);

        $this->assertSame([
            '/state-namespace-const/',
            '/state-enum-case/',
            '/state-class-const/',
            '/state-closure/',
            '/state-const-wide/',
            '/state-const-narrow/',
            '/state-property/',
            '/state-literal/',
            '/state-concat/',
            '/state-abc+/',
            '/^state-a{3}$/',
            '/state-variable/',
            // Composed at the call, as PHP 8.4 builds them: $part is 'abc',
            // sprintf('/state-%s-%d/', 'sprintf', 7) is "/state-sprintf-7/",
            // implode('|', ['/state-implode', 'joined/']) is
            // "/state-implode|joined/".
            '/state-abc-operand/',
            '/state-abc-interpolated/',
            '/state-sprintf-7/',
            '/state-implode|joined/',
            // The two items of $words: one named by its key, either of
            // them by a key the file does not spell.
            '/state-item-by-key/',
            '/state-item-other/',
            '/state-branch-a/',
            '/state-branch-b/',
            '/state-then/',
            '/state-else/',
            '/state-match-a/',
            '/state-match-b/',
            '/state-loop-value-a/',
            '/state-loop-value-b/',
            '/state-loop-key-a/',
            '/state-loop-key-b/',
            // '~^state' . DIRECTORY_SEPARATOR . '~' where the separator is
            // a slash, then where it is a backslash.
            '~^state/~',
            '~^state\\~',
            '/state-item/',
            '/state-key/',
            '/state-list-a/',
            '/state-list-b/',
            // At file level, under the rule FileLevelVariableTest holds.
            '/state-file-level/',
            '/state-loop-a/',
            '/state-loop-b/',
        ], $this->patternsReadByBoth($code));

        $expected = [
            // One pattern.
            ['state' => 'constant', 'expression' => "'/state-literal/'"],
            ['state' => 'constant', 'expression' => "'/state-' . 'concat/'"],
            ['state' => 'constant', 'expression' => 'NAMESPACED', 'at' => 'NAMESPACED, $subject)'],
            ['state' => 'constant', 'expression' => 'self::RE'],
            ['state' => 'constant', 'expression' => 'StateKind::Word->value'],
            ['state' => 'constant', 'expression' => "'/state-' . self::PART . '+/'"],
            ['state' => 'constant', 'expression' => '$this->property'],
            ['state' => 'constant', 'expression' => "'/^state-a{' . self::MAX . '}$/'"],
            ['state' => 'constant', 'expression' => '$once', 'at' => '$once, $subject)'],
            ['state' => 'constant', 'expression' => "'/state-' . \$part . '-operand/'"],
            ['state' => 'constant', 'expression' => '"/state-{$part}-interpolated/"'],
            ['state' => 'constant', 'expression' => "sprintf('/state-%s-%d/', 'sprintf', 7)"],
            ['state' => 'constant', 'expression' => "implode('|', ['/state-implode', 'joined/'])"],
            ['state' => 'constant', 'expression' => "\$words['word']"],
            ['state' => 'constant', 'expression' => 'self::CLOSED'],
            // One of several patterns.
            ['state' => 'finite_set', 'expression' => '$branches', 'at' => '$branches, $subject)'],
            ['state' => 'finite_set', 'expression' => "\$flag ? '/state-then/' : '/state-else/'"],
            ['state' => 'finite_set', 'expression' => "match (\$flag) { true => '/state-match-a/', false => '/state-match-b/' }"],
            ['state' => 'finite_set', 'expression' => '$looped', 'at' => '$looped, $subject)'],
            ['state' => 'finite_set', 'expression' => '$key', 'at' => '$key, $subject)'],
            ['state' => 'finite_set', 'expression' => '$words[$given]'],
            ['state' => 'finite_set', 'expression' => 'self::BRANCHING'],
            ['state' => 'finite_set', 'expression' => "'~^state' . \\DIRECTORY_SEPARATOR . '~'"],
            // A static pattern around preg_quote() texts.
            ['state' => 'quoted_shell', 'expression' => "'/^state-' . preg_quote(\$word, '/') . '$/'"],
            ['state' => 'quoted_shell', 'expression' => "'/^state-' . preg_quote(\$word) . '$/'"],
            // A static pattern around another part built at run time.
            ['state' => 'raw_shell', 'expression' => "'/^state-' . \$word . '$/'"],
            ['state' => 'raw_shell', 'expression' => "'/^state-' . 1.5 . '$/'"],
            ['state' => 'raw_shell', 'expression' => '"/^state-{$word}$/"'],
            // Nothing static.
            ['state' => 'opaque', 'expression' => '$given', 'at' => '$given, $subject)'],
            ['state' => 'opaque', 'expression' => '$this->build()'],
            ['state' => 'opaque', 'expression' => 'build_state()'],
            ['state' => 'opaque', 'expression' => '$other->pattern'],
            ['state' => 'opaque', 'expression' => "\$map['state']"],
            ['state' => 'opaque', 'expression' => "\$word . 'state' . \$word"],
            ['state' => 'opaque', 'expression' => "preg_quote(\$word) . '/state/'"],
            // An array literal: one argument per item, a key per pattern.
            ['state' => 'constant', 'expression' => "'/state-item/'"],
            ['state' => 'opaque', 'expression' => "\$given . '/item/'"],
            ['state' => 'raw_shell', 'expression' => "'/^state-item-' . \$word . '/'"],
            ['state' => 'constant', 'expression' => "'/state-key/'"],
            ['state' => 'quoted_shell', 'expression' => "'/^state-key-' . preg_quote(\$word, '/') . '/'"],
            // An array held in a variable: one argument per item, where
            // the call names it.
            ['state' => 'constant', 'expression' => '$list', 'at' => "\$list, '', \$subject)"],
            ['state' => 'constant', 'expression' => '$list', 'at' => "\$list, '', \$subject)"],
            // Outside any class. The two at file level are read under the
            // rule FileLevelVariableTest holds, and move with its rows.
            ['state' => 'constant', 'expression' => '$fileLevel', 'at' => '$fileLevel, $subject)'],
            ['state' => 'finite_set', 'expression' => '$each', 'at' => '$each, $subject)'],
            ['state' => 'opaque', 'expression' => '$captured', 'at' => '$captured, $subject)'],
        ];

        $this->assertArgumentsReadByBoth($expected, $code);

        // Every argument of the fixture ends in exactly one state.
        $counts = array_count_values($this->statesReadByBoth($code));
        ksort($counts);
        $this->assertSame(['constant' => 20, 'finite_set' => 9, 'opaque' => 9, 'quoted_shell' => 3, 'raw_shell' => 4], $counts);
        $this->assertSame(45, array_sum($counts));
    }

    private function write(string $content): string
    {
        $base = tempnam(sys_get_temp_dir(), 'regex-parity-');
        $this->assertIsString($base);
        unlink($base);
        $file = $base.'.php';
        file_put_contents($file, $content);
        $this->files[] = $file;

        return $file;
    }

    /**
     * Sixteen times the calls: a linear reading takes some twenty times as
     * long, and one that reads what each call holds again a hundred and more.
     *
     * @param \Closure(int): string $calls
     */
    private function assertNestedCallsAreReadInLinearTime(int $depth, \Closure $calls): void
    {
        $strategy = new TokenBasedExtractionStrategy([], PatternFunctionRegistry::create(['nette-utils']));
        $reading = function (int $depth) use ($strategy, $calls): \Closure {
            $file = $this->write("<?php\nuse Nette\\Utils\\Strings;\n".$calls($depth)."\n");

            return function () use ($strategy, $file, $depth): void {
                $this->assertCount($depth, $this->patterns($strategy, $file));
            };
        };
        [$small, $large] = CpuClock::leastInTurn([$reading(intdiv($depth, 16)), $reading($depth)]);

        $this->assertLessThan(64 * $small, $large, \sprintf('%.4fs for %d nested calls, %.4fs for %d.', $small, intdiv($depth, 16), $large, $depth));
    }

    /**
     * @return list<string>
     */
    private function patterns(ExtractorInterface $strategy, string $file): array
    {
        return array_values(array_map(
            static fn (PatternOccurrence $occurrence): string => $occurrence->pattern,
            $strategy->extract([$file]),
        ));
    }

    /**
     * @return list<array{string, int, int|null, int|null}>
     */
    private function positions(ExtractorInterface $strategy, string $file): array
    {
        return array_values(array_map(
            static fn (PatternOccurrence $occurrence): array => [$occurrence->pattern, $occurrence->line, $occurrence->column, $occurrence->fileOffset],
            $strategy->extract([$file]),
        ));
    }

    /**
     * @return list<string>
     */
    private function sources(ExtractorInterface $strategy, string $file): array
    {
        return array_values(array_map(
            static fn (PatternOccurrence $occurrence): string => $occurrence->source,
            $strategy->extract([$file]),
        ));
    }
}
