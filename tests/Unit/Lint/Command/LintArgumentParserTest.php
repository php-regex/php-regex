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

namespace PHPRegex\Tests\Unit\Lint\Command;

use PHPRegex\Cli\Command\LintArgumentParser;
use PHPRegex\Linter\Config\LintArguments;
use PHPRegex\Linter\Formatter\OutputConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LintArgumentParserTest extends TestCase
{
    #[Test]
    public function test_parse_collects_flags_and_paths(): void
    {
        $parser = new LintArgumentParser();

        $result = $parser->parse([
            '--format', 'json',
            '--exclude', 'vendor',
            '--min-savings', '2',
            '--jobs', '3',
            '--no-redos',
            '--no-optimize',
            '--quiet',
            'src',
        ]);

        $this->assertNull($result->error);
        $this->assertFalse($result->help);
        $this->assertInstanceOf(LintArguments::class, $result->arguments);

        $arguments = $result->arguments;
        $this->assertSame(['src'], $arguments->paths);
        $this->assertSame(['vendor'], $arguments->exclude);
        $this->assertSame(2, $arguments->minSavings);
        $this->assertSame(3, $arguments->jobs);
        $this->assertSame('json', $arguments->format);
        // The verbosity alone says the run is quiet.
        $this->assertSame(OutputConfiguration::VERBOSITY_QUIET, $arguments->verbosity);
        $this->assertFalse(property_exists($arguments, 'quiet'));
        $this->assertFalse($arguments->checkRedos);
        $this->assertTrue($arguments->checkValidation);
        $this->assertFalse($arguments->checkOptimizations);
    }

    /**
     * "--" ends the options: what follows is a path, one that starts with
     * "-" included.
     */
    #[Test]
    public function test_parse_reads_every_argument_after_the_end_of_the_options_as_a_path(): void
    {
        $result = (new LintArgumentParser())->parse(['--jobs', '2', 'src', '--', '-weird.php', '--format=json', '--']);

        $this->assertNull($result->error);
        $this->assertInstanceOf(LintArguments::class, $result->arguments);
        $this->assertSame(['src', '-weird.php', '--format=json', '--'], $result->arguments->paths);
        $this->assertSame(2, $result->arguments->jobs);
        $this->assertSame('console', $result->arguments->format);
    }

    /**
     * --report-dynamic asks for each pattern argument built at run time,
     * one by one: a flag among the others, off unless given.
     */
    #[Test]
    public function test_parse_reads_the_report_of_the_arguments_built_at_run_time(): void
    {
        $parser = new LintArgumentParser();

        $result = $parser->parse(['--report-dynamic', '--format', 'json', 'src']);

        $this->assertNull($result->error);
        $this->assertInstanceOf(LintArguments::class, $result->arguments);
        $this->assertTrue($result->arguments->reportDynamic);
        $this->assertSame(['src'], $result->arguments->paths);
        $this->assertSame('json', $result->arguments->format);

        $default = $parser->parse(['--format', 'json', 'src']);
        $this->assertInstanceOf(LintArguments::class, $default->arguments);
        $this->assertFalse($default->arguments->reportDynamic);

        $overridden = $parser->parse(['--no-report-dynamic', 'src'], ['reportDynamic' => true]);
        $this->assertNull($overridden->error);
        $this->assertInstanceOf(LintArguments::class, $overridden->arguments);
        $this->assertFalse($overridden->arguments->reportDynamic);
    }

    /**
     * The help lists the reports and the options that override regex.json
     * for one run, as the guide's option table does, and the usage line
     * names each of them.
     */
    #[Test]
    public function test_the_options_list_the_reports_and_what_turns_them_off(): void
    {
        $options = [];
        foreach (LintArgumentParser::options()->options as $option) {
            $options[$option->name] = $option;
        }

        foreach (['--report-dynamic', '--no-report-dynamic', '--report-unmatched-ignores', '--no-report-unmatched-ignores'] as $name) {
            $this->assertArrayHasKey($name, $options);
            $this->assertFalse($options[$name]->hidden, $name);
            $this->assertNotSame('', $options[$name]->description, $name);
            $this->assertStringContainsString('['.$name.']', LintArgumentParser::options()->usage);
        }
    }

    /**
     * The usage line a mistyped option prints names every option the help
     * lists: --no-twig was missing from it.
     */
    #[Test]
    public function test_the_usage_line_names_every_option_the_help_lists(): void
    {
        $usage = LintArgumentParser::options()->usage;
        foreach (LintArgumentParser::options()->options as $option) {
            if (!$option->hidden) {
                $this->assertMatchesRegularExpression('/[\[|]'.preg_quote($option->name, '/').'[\]|= ]/', $usage, $option->name);
            }
        }
    }

    #[Test]
    public function test_parse_defaults_to_every_preset(): void
    {
        $parser = new LintArgumentParser();

        $result = $parser->parse(['src']);

        $this->assertNull($result->error);
        $this->assertInstanceOf(LintArguments::class, $result->arguments);
        $this->assertSame(['composer-pcre', 'nette-utils', 'spatie-regex', 'illuminate-support', 'phpunit', 'webmozart-assert', 'beberlei-assert', 'symfony-validator'], $result->arguments->interop);
        $this->assertSame([], $result->arguments->patternFunctions);
    }

    #[Test]
    public function test_parse_reads_interop_presets(): void
    {
        $parser = new LintArgumentParser();

        $result = $parser->parse(['--interop=composer-pcre,nette-utils', 'src']);

        $this->assertNull($result->error);
        $this->assertSame(['composer-pcre', 'nette-utils'], $result->arguments?->interop);

        $result = $parser->parse(['--interop', 'spatie-regex', 'src']);

        $this->assertNull($result->error);
        $this->assertSame(['spatie-regex'], $result->arguments?->interop);
    }

    #[Test]
    public function test_parse_disables_interop(): void
    {
        $parser = new LintArgumentParser();

        $this->assertSame([], $parser->parse(['--no-interop', 'src'])->arguments?->interop);
        $this->assertSame([], $parser->parse(['--interop=none', 'src'])->arguments?->interop);
    }

    /**
     * An unknown name is a usage error that names the preset it most likely
     * means: dropped, it would leave a list read as the native calls only.
     * laravel-str, renamed illuminate-support before any tag, is one.
     */
    #[Test]
    public function test_parse_refuses_an_unknown_interop_preset(): void
    {
        $parser = new LintArgumentParser();

        $result = $parser->parse(['--interop=nette-utils,laravel-str', 'src']);

        $this->assertNull($result->arguments);
        $this->assertSame('Unknown extraction preset "laravel-str" in --interop: did you mean "illuminate-support"?', $result->error);

        $result = $parser->parse(['--interop', 'acme', 'src']);

        $this->assertNull($result->arguments);
        $this->assertStringStartsWith('Unknown extraction preset "acme" in --interop: the presets are composer-pcre, ', (string) $result->error);
    }

    /**
     * A --pattern-function spec the lint cannot read is left out with a
     * warning, as an unknown preset is: an index that is no number, a "$"
     * naming nothing or no parameter PHP could declare.
     */
    #[Test]
    public function test_parse_warns_about_a_malformed_pattern_function(): void
    {
        $result = (new LintArgumentParser())->parse(['--pattern-function=x#1$', '--pattern-function', 'x#1$1a', '--pattern-function=x#a', '--pattern-function=App\grep#1$expression', 'src']);

        $this->assertNull($result->error);
        $this->assertSame(['App\grep#1$expression'], $result->arguments?->patternFunctions);
        $this->assertSame([
            'Malformed pattern function "x#1$", ignored.',
            'Malformed pattern function "x#1$1a", ignored.',
            'Malformed pattern function "x#a", ignored.',
        ], $result->warnings);
    }

    /**
     * An explicit list means exactly that list, a preset added later
     * included.
     */
    #[Test]
    public function test_parse_reads_exactly_the_presets_listed(): void
    {
        $parser = new LintArgumentParser();

        $this->assertSame(['phpunit', 'symfony-validator'], $parser->parse(['--interop=phpunit,symfony-validator', 'src'])->arguments?->interop);
        $this->assertSame(['webmozart-assert'], $parser->parse(['src'], ['interop' => ['webmozart-assert']])->arguments?->interop);
    }

    #[Test]
    public function test_parse_reports_missing_interop_value(): void
    {
        $parser = new LintArgumentParser();

        $result = $parser->parse(['--interop']);

        $this->assertSame('Missing value for --interop.', $result->error);
    }

    #[Test]
    public function test_parse_collects_repeated_pattern_functions(): void
    {
        $parser = new LintArgumentParser();

        $result = $parser->parse([
            '--pattern-function=App\\Str::matches#1',
            '--pattern-function', 'regex_check',
            'src',
        ]);

        $this->assertNull($result->error);
        $this->assertSame(['App\\Str::matches#1', 'regex_check'], $result->arguments?->patternFunctions);
    }

    #[Test]
    public function test_parse_reports_missing_pattern_function_value(): void
    {
        $parser = new LintArgumentParser();

        $result = $parser->parse(['--pattern-function']);

        $this->assertSame('Missing value for --pattern-function.', $result->error);
    }

    #[Test]
    public function test_parse_supports_help_flag(): void
    {
        $parser = new LintArgumentParser();

        $result = $parser->parse(['--help']);

        $this->assertTrue($result->help);
        $this->assertNotInstanceOf(LintArguments::class, $result->arguments);
    }

    #[Test]
    public function test_parse_reports_missing_format_value(): void
    {
        $parser = new LintArgumentParser();

        $result = $parser->parse(['--format']);

        $this->assertSame('Missing value for --format.', $result->error);
    }

    /**
     * --min-savings takes a whole number of characters, 0 or more, as
     * --jobs takes a whole number of workers: anything else is refused,
     * where it was read as 0, or as a negative saving.
     */
    #[Test]
    #[DataProvider('provideMinSavingsThatAreNoNonNegativeInteger')]
    public function test_parse_refuses_a_min_savings_that_is_no_non_negative_integer(string $value): void
    {
        $result = (new LintArgumentParser())->parse(['--min-savings='.$value]);

        $this->assertNotInstanceOf(LintArguments::class, $result->arguments);
        $this->assertSame('The --min-savings value must be a non-negative integer.', $result->error);
    }

    /**
     * @return iterable<string, array{value: string}>
     */
    public static function provideMinSavingsThatAreNoNonNegativeInteger(): iterable
    {
        yield 'a word' => ['value' => 'abc'];
        yield 'a negative number' => ['value' => '-5'];
        yield 'a decimal' => ['value' => '1.5'];
        yield 'no value' => ['value' => ''];
        yield 'a sign' => ['value' => '+5'];
        yield 'a space around it' => ['value' => ' 5'];
        yield 'past the integer range' => ['value' => '99999999999999999999'];
    }

    /**
     * --jobs takes a whole number of workers, 1 or more, written in digits
     * alone and read back as written, as the Symfony and Laravel commands
     * read it: "4abc" was 4 workers, "1e3" one, "+3" three.
     */
    #[Test]
    #[DataProvider('provideJobsThatAreNoPositiveInteger')]
    public function test_parse_refuses_a_jobs_that_is_no_positive_integer(string $value): void
    {
        $result = (new LintArgumentParser())->parse(['--jobs='.$value]);

        $this->assertNotInstanceOf(LintArguments::class, $result->arguments);
        $this->assertSame('The --jobs value must be a positive integer.', $result->error);
    }

    /**
     * @return iterable<string, array{value: string}>
     */
    public static function provideJobsThatAreNoPositiveInteger(): iterable
    {
        yield 'digits then letters' => ['value' => '4abc'];
        yield 'an exponent' => ['value' => '1e3'];
        yield 'a decimal' => ['value' => '2.7'];
        yield 'a sign' => ['value' => '+3'];
        yield 'a leading zero' => ['value' => '03'];
        yield 'past the integer range' => ['value' => '99999999999999999999'];
        yield 'zero' => ['value' => '0'];
        yield 'no value' => ['value' => ''];
    }

    #[Test]
    #[DataProvider('provideMinSavings')]
    public function test_parse_reads_a_min_savings_of_zero_or_more(string $value, int $expected): void
    {
        $result = (new LintArgumentParser())->parse(['--min-savings', $value]);

        $this->assertInstanceOf(LintArguments::class, $result->arguments);
        $this->assertSame($expected, $result->arguments->minSavings);
    }

    /**
     * @return iterable<string, array{value: string, expected: int}>
     */
    public static function provideMinSavings(): iterable
    {
        yield 'zero' => ['value' => '0', 'expected' => 0];
        yield 'a number' => ['value' => '10', 'expected' => 10];
    }

    #[Test]
    public function test_parse_reports_unknown_option(): void
    {
        $parser = new LintArgumentParser();

        $result = $parser->parse(['--unknown']);

        $this->assertSame('Unknown option: --unknown', $result->error);
    }

    /**
     * @param list<string> $args
     */
    #[Test]
    #[DataProvider('provideMissingBaselineValues')]
    public function test_parse_reports_a_missing_baseline_value(array $args, string $error): void
    {
        $result = (new LintArgumentParser())->parse($args);

        $this->assertSame($error, $result->error);
        $this->assertNotInstanceOf(LintArguments::class, $result->arguments);
    }

    /**
     * @return iterable<string, array{args: list<string>, error: string}>
     */
    public static function provideMissingBaselineValues(): iterable
    {
        yield '--generate-baseline as the last argument' => ['args' => ['src', '--generate-baseline'], 'error' => 'Missing value for --generate-baseline.'];
        yield '--generate-baseline followed by an option' => ['args' => ['--generate-baseline', '--quiet', 'src'], 'error' => 'Missing value for --generate-baseline.'];
        yield '--generate-baseline followed by an empty argument' => ['args' => ['--generate-baseline', '', 'src'], 'error' => 'Missing value for --generate-baseline.'];
        yield '--generate-baseline= with nothing after the sign' => ['args' => ['--generate-baseline=', 'src'], 'error' => 'Missing value for --generate-baseline.'];
        yield '--baseline as the last argument' => ['args' => ['src', '--baseline'], 'error' => 'Missing value for --baseline.'];
        yield '--baseline followed by an option' => ['args' => ['--baseline', '--quiet', 'src'], 'error' => 'Missing value for --baseline.'];
        yield '--baseline followed by an empty argument' => ['args' => ['--baseline', '', 'src'], 'error' => 'Missing value for --baseline.'];
        yield '--baseline= with nothing after the sign' => ['args' => ['--baseline=', 'src'], 'error' => 'Missing value for --baseline.'];
        // The report file too: refused before anything is scanned, not
        // once the report is printed.
        yield '--output followed by an empty argument' => ['args' => ['--output', '', 'src'], 'error' => 'Missing value for --output.'];
        yield '--output= with nothing after the sign' => ['args' => ['--output=', 'src'], 'error' => 'Missing value for --output.'];
    }

    /**
     * The value is the next argument, or what follows the sign: after the
     * sign it may start with a dash, and the paths around it are kept.
     *
     * @param list<string> $args
     */
    #[Test]
    #[DataProvider('provideBaselineValues')]
    public function test_parse_reads_the_baseline_values(array $args, ?string $baseline, ?string $generateBaseline): void
    {
        $result = (new LintArgumentParser())->parse($args);

        $this->assertNull($result->error);
        $this->assertSame($baseline, $result->arguments?->baseline);
        $this->assertSame($generateBaseline, $result->arguments?->generateBaseline);
        $this->assertSame(['src', 'lib'], $result->arguments?->paths);
    }

    /**
     * @return iterable<string, array{args: list<string>, baseline: string|null, generateBaseline: string|null}>
     */
    public static function provideBaselineValues(): iterable
    {
        yield 'separate arguments' => ['args' => ['src', '--baseline', 'known.json', '--generate-baseline', 'new.json', 'lib'], 'baseline' => 'known.json', 'generateBaseline' => 'new.json'];
        yield 'equals signs' => ['args' => ['src', '--baseline=known.json', '--generate-baseline=new.json', 'lib'], 'baseline' => 'known.json', 'generateBaseline' => 'new.json'];
        yield 'a value after the sign that starts with a dash' => ['args' => ['src', '--baseline=-known.json', '--generate-baseline=-new.json', 'lib'], 'baseline' => '-known.json', 'generateBaseline' => '-new.json'];
        yield 'neither option' => ['args' => ['src', 'lib'], 'baseline' => null, 'generateBaseline' => null];
    }

    #[Test]
    public function test_parse_tells_paths_given_from_configured_ones(): void
    {
        $parser = new LintArgumentParser();

        $configured = $parser->parse(['--format=json'], ['paths' => ['lib']]);
        $given = $parser->parse(['src', '--format', 'github'], ['paths' => ['lib']]);

        $this->assertFalse($configured->pathsGiven);
        $this->assertSame(['lib'], $configured->arguments?->paths);
        $this->assertSame('json', $configured->arguments->format);
        $this->assertTrue($given->pathsGiven);
        $this->assertSame(['src'], $given->arguments?->paths);
        $this->assertSame('github', $given->arguments->format);
    }

    /**
     * --baseline and --generate-baseline take their file after a space as
     * well as after "=", as the help's Options rows show.
     *
     * @param list<string> $args
     */
    #[Test]
    #[DataProvider('provideBaselineSpellings')]
    public function test_parse_reads_the_baseline_files_in_either_spelling(array $args): void
    {
        $result = (new LintArgumentParser())->parse($args);

        $this->assertNull($result->error);
        $this->assertSame('base.json', $result->arguments?->baseline);
        $this->assertSame('new.json', $result->arguments->generateBaseline);
        $this->assertSame(['src'], $result->arguments->paths);
    }

    /**
     * @return iterable<string, array{args: list<string>}>
     */
    public static function provideBaselineSpellings(): iterable
    {
        yield 'equals sign' => ['args' => ['--baseline=base.json', '--generate-baseline=new.json', 'src']];
        yield 'space' => ['args' => ['--baseline', 'base.json', '--generate-baseline', 'new.json', 'src']];
        yield 'space, after the path' => ['args' => ['src', '--generate-baseline', 'new.json', '--baseline', 'base.json']];
    }

    /**
     * The space form needs a file after it: nothing, or the next option,
     * is a missing value, as for --output. So is an empty "=" value.
     *
     * @param list<string> $args
     */
    #[Test]
    #[DataProvider('provideMissingBaselineFiles')]
    public function test_parse_reports_a_missing_baseline_file(array $args, string $error): void
    {
        $result = (new LintArgumentParser())->parse($args);

        $this->assertSame($error, $result->error);
        $this->assertNotInstanceOf(LintArguments::class, $result->arguments);
    }

    /**
     * @return iterable<string, array{args: list<string>, error: string}>
     */
    public static function provideMissingBaselineFiles(): iterable
    {
        yield '--baseline last' => ['args' => ['src', '--baseline'], 'error' => 'Missing value for --baseline.'];
        yield '--baseline before an option' => ['args' => ['--baseline', '--json', 'src'], 'error' => 'Missing value for --baseline.'];
        yield '--generate-baseline last' => ['args' => ['src', '--generate-baseline'], 'error' => 'Missing value for --generate-baseline.'];
        yield '--generate-baseline before an option' => ['args' => ['--generate-baseline', '-v', 'src'], 'error' => 'Missing value for --generate-baseline.'];
        yield '--baseline= with no file' => ['args' => ['src', '--baseline='], 'error' => 'Missing value for --baseline.'];
        yield '--generate-baseline= with no file' => ['args' => ['--generate-baseline=', 'src'], 'error' => 'Missing value for --generate-baseline.'];
    }
}
