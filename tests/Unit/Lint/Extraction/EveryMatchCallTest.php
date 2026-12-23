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
use PHPRegex\Linter\Config\TargetConstraint;
use PHPRegex\Linter\Extraction\ExtractorInterface;
use PHPRegex\Linter\Extraction\InteropPresets;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\PregFunctions;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Linter\PatternUse;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The call a pattern runs in, as the cost of its search depends on it:
 * preg_match_all(), preg_replace(), preg_filter(), preg_replace_callback(),
 * preg_replace_callback_array() and preg_split() go on after each match, and
 * after an empty one PHP retries the same offset; preg_match() and
 * preg_grep() stop at the first match, and a literal limit stops the others
 * after that many. Each occurrence names the function whose loop it runs in,
 * or none, through both extraction strategies.
 *
 * The oracle runs that function: "(?:a+\d)?" matches the empty string at
 * each position of a run of "a", so the number of matches the call makes
 * grows with the run only where the call goes on.
 */
final class EveryMatchCallTest extends TestCase
{
    use TemporaryProject;

    private const PROBE = '/(?:a+\d)?/';

    /**
     * @param list<string> $presets
     */
    #[Test]
    #[DataProvider('provideCalls')]
    public function test_extraction_names_the_function_whose_loop_the_call_runs(string $call, string $function, ?int $limit, ?string $everyMatch, array $presets = []): void
    {
        $short = self::matchesMade($function, $limit, str_repeat('a', 1000));
        $long = self::matchesMade($function, $limit, str_repeat('a', 2000));
        $this->assertSame(null !== $everyMatch, $long > $short, \sprintf('Oracle: %s makes %d then %d matches.', $function, $short, $long));
        if (null !== $everyMatch) {
            $this->assertSame($function, $everyMatch);
        }

        $registry = [] === $presets ? PatternFunctionRegistry::native() : PatternFunctionRegistry::create($presets);
        $code = "<?php\n\$s = 'x';\n".$call."\n";
        $this->assertSame([['/p/', $everyMatch]], $this->readWith(new TokenBasedExtractionStrategy([], $registry), $code), 'The token strategy, on '.$call);
        if (class_exists(ParserFactory::class)) {
            $this->assertSame([['/p/', $everyMatch]], $this->readWith(new PhpParserExtractionStrategy([], $registry), $code), 'The parser strategy, on '.$call);
        }
    }

    /**
     * @return iterable<string, array{call: string, function: string, limit: int|null, everyMatch: string|null, presets?: list<string>}>
     */
    public static function provideCalls(): iterable
    {
        yield 'preg_match' => ['call' => "preg_match('/p/', \$s, \$m);", 'function' => 'preg_match', 'limit' => null, 'everyMatch' => null];
        yield 'preg_match without matches' => ['call' => "preg_match('/p/', \$s);", 'function' => 'preg_match', 'limit' => null, 'everyMatch' => null];
        yield 'preg_grep' => ['call' => "preg_grep('/p/', [\$s]);", 'function' => 'preg_grep', 'limit' => null, 'everyMatch' => null];
        yield 'preg_match_all' => ['call' => "preg_match_all('/p/', \$s);", 'function' => 'preg_match_all', 'limit' => null, 'everyMatch' => 'preg_match_all'];
        yield 'preg_match_all with an offset of zero' => ['call' => "preg_match_all('/p/', \$s, \$m, 0, 0);", 'function' => 'preg_match_all', 'limit' => null, 'everyMatch' => 'preg_match_all'];
        yield 'preg_replace' => ['call' => "preg_replace('/p/', '', \$s);", 'function' => 'preg_replace', 'limit' => null, 'everyMatch' => 'preg_replace'];
        yield 'preg_replace with no limit' => ['call' => "preg_replace('/p/', '', \$s, -1);", 'function' => 'preg_replace', 'limit' => -1, 'everyMatch' => 'preg_replace'];
        yield 'preg_replace with a limit' => ['call' => "preg_replace('/p/', '', \$s, 1);", 'function' => 'preg_replace', 'limit' => 1, 'everyMatch' => null];
        yield 'preg_replace with a limit of zero' => ['call' => "preg_replace('/p/', '', \$s, 0);", 'function' => 'preg_replace', 'limit' => 0, 'everyMatch' => null];
        yield 'preg_replace with a named limit' => ['call' => "preg_replace('/p/', '', limit: 2, subject: \$s);", 'function' => 'preg_replace', 'limit' => 2, 'everyMatch' => null];
        yield 'preg_replace with a limit it cannot read' => ['call' => "preg_replace('/p/', '', \$s, \$n);", 'function' => 'preg_replace', 'limit' => null, 'everyMatch' => 'preg_replace'];
        yield 'preg_replace with a limit it computes' => ['call' => "preg_replace('/p/', '', \$s, 1 + \$n);", 'function' => 'preg_replace', 'limit' => null, 'everyMatch' => 'preg_replace'];
        yield 'preg_replace with a limit under signs and parentheses' => ['call' => "preg_replace('/p/', '', \$s, (- -1));", 'function' => 'preg_replace', 'limit' => 1, 'everyMatch' => null];
        yield 'preg_replace with a limit in parentheses under a sign' => ['call' => "preg_replace('/p/', '', \$s, +(1));", 'function' => 'preg_replace', 'limit' => 1, 'everyMatch' => null];
        yield 'preg_replace with no limit in parentheses under a sign' => ['call' => "preg_replace('/p/', '', \$s, -(1));", 'function' => 'preg_replace', 'limit' => -1, 'everyMatch' => 'preg_replace'];
        yield 'preg_replace with its arguments spread' => ['call' => "preg_replace('/p/', ...\$rest);", 'function' => 'preg_replace', 'limit' => null, 'everyMatch' => 'preg_replace'];
        yield 'preg_filter' => ['call' => "preg_filter('/p/', '', \$s);", 'function' => 'preg_filter', 'limit' => null, 'everyMatch' => 'preg_filter'];
        yield 'preg_replace_callback' => ['call' => "preg_replace_callback('/p/', static fn (\$m) => '', \$s);", 'function' => 'preg_replace_callback', 'limit' => null, 'everyMatch' => 'preg_replace_callback'];
        yield 'preg_replace_callback with a limit' => ['call' => "preg_replace_callback('/p/', static fn (\$m) => '', \$s, 3);", 'function' => 'preg_replace_callback', 'limit' => 3, 'everyMatch' => null];
        yield 'preg_replace_callback_array' => ['call' => "preg_replace_callback_array(['/p/' => static fn (\$m) => ''], \$s);", 'function' => 'preg_replace_callback_array', 'limit' => null, 'everyMatch' => 'preg_replace_callback_array'];
        yield 'preg_replace_callback_array with a limit' => ['call' => "preg_replace_callback_array(['/p/' => static fn (\$m) => ''], \$s, 1);", 'function' => 'preg_replace_callback_array', 'limit' => 1, 'everyMatch' => null];
        yield 'preg_split' => ['call' => "preg_split('/p/', \$s);", 'function' => 'preg_split', 'limit' => null, 'everyMatch' => 'preg_split'];
        yield 'preg_split with a limit of zero' => ['call' => "preg_split('/p/', \$s, 0);", 'function' => 'preg_split', 'limit' => 0, 'everyMatch' => 'preg_split'];
        yield 'preg_split with no limit and a flag' => ['call' => "preg_split('/p/', \$s, -1, PREG_SPLIT_NO_EMPTY);", 'function' => 'preg_split', 'limit' => -1, 'everyMatch' => 'preg_split'];
        yield 'preg_split with a limit' => ['call' => "preg_split('/p/', \$s, 2);", 'function' => 'preg_split', 'limit' => 2, 'everyMatch' => null];
        yield 'preg_split with a negative limit' => ['call' => "preg_split('/p/', \$s, -2);", 'function' => 'preg_split', 'limit' => -2, 'everyMatch' => null];
        yield 'preg_split with a negative limit in parentheses under a sign' => ['call' => "preg_split('/p/', \$s, -( /* two */ (2)));", 'function' => 'preg_split', 'limit' => -2, 'everyMatch' => null];
        yield 'Safe drop-in' => ['call' => "\\Safe\\preg_match_all('/p/', \$s);", 'function' => 'preg_match_all', 'limit' => null, 'everyMatch' => 'preg_match_all'];
        yield 'composer/pcre matchAll' => ['call' => "\\Composer\\Pcre\\Preg::matchAll('/p/', \$s);", 'function' => 'preg_match_all', 'limit' => null, 'everyMatch' => 'preg_match_all', 'presets' => [InteropPresets::COMPOSER_PCRE]];
        yield 'composer/pcre isMatchAll' => ['call' => "\\Composer\\Pcre\\Preg::isMatchAll('/p/', \$s);", 'function' => 'preg_match_all', 'limit' => null, 'everyMatch' => 'preg_match_all', 'presets' => [InteropPresets::COMPOSER_PCRE]];
        yield 'composer/pcre match' => ['call' => "\\Composer\\Pcre\\Preg::match('/p/', \$s);", 'function' => 'preg_match', 'limit' => null, 'everyMatch' => null, 'presets' => [InteropPresets::COMPOSER_PCRE]];
        yield 'composer/pcre grep' => ['call' => "\\Composer\\Pcre\\Preg::grep('/p/', [\$s]);", 'function' => 'preg_grep', 'limit' => null, 'everyMatch' => null, 'presets' => [InteropPresets::COMPOSER_PCRE]];
        yield 'composer/pcre replace' => ['call' => "\\Composer\\Pcre\\Preg::replace('/p/', '', \$s);", 'function' => 'preg_replace', 'limit' => null, 'everyMatch' => 'preg_replace', 'presets' => [InteropPresets::COMPOSER_PCRE]];
        yield 'composer/pcre replace with a limit' => ['call' => "\\Composer\\Pcre\\Preg::replace('/p/', '', \$s, 1);", 'function' => 'preg_replace', 'limit' => 1, 'everyMatch' => null, 'presets' => [InteropPresets::COMPOSER_PCRE]];
        yield 'composer/pcre replaceCallback' => ['call' => "\\Composer\\Pcre\\Regex::replaceCallback('/p/', static fn (\$m) => '', \$s);", 'function' => 'preg_replace_callback', 'limit' => null, 'everyMatch' => 'preg_replace_callback', 'presets' => [InteropPresets::COMPOSER_PCRE]];
        yield 'composer/pcre replaceCallbackArray' => ['call' => "\\Composer\\Pcre\\Preg::replaceCallbackArray(['/p/' => static fn (\$m) => ''], \$s);", 'function' => 'preg_replace_callback_array', 'limit' => null, 'everyMatch' => 'preg_replace_callback_array', 'presets' => [InteropPresets::COMPOSER_PCRE]];
        yield 'composer/pcre split' => ['call' => "\\Composer\\Pcre\\Preg::split('/p/', \$s);", 'function' => 'preg_split', 'limit' => null, 'everyMatch' => 'preg_split', 'presets' => [InteropPresets::COMPOSER_PCRE]];
        yield 'composer/pcre split with a limit' => ['call' => "\\Composer\\Pcre\\Preg::splitWithOffsets('/p/', \$s, 2);", 'function' => 'preg_split', 'limit' => 2, 'everyMatch' => null, 'presets' => [InteropPresets::COMPOSER_PCRE]];

        // nette/utils 4.1, src/Utils/Strings.php: matchAll() calls
        // preg_match_all() unless lazy, where its generator calls
        // preg_match() from the end of each match, with no retry, a loop of
        // its own, which goes on after each empty match as well; split()
        // calls preg_split() and replace() preg_replace(), or
        // preg_replace_callback() for a callable, each with its $limit.
        yield 'nette/utils matchAll' => ['call' => "\\Nette\\Utils\\Strings::matchAll(\$s, '/p/');", 'function' => 'preg_match_all', 'limit' => null, 'everyMatch' => 'preg_match_all', 'presets' => [InteropPresets::NETTE_UTILS]];
        yield 'nette/utils matchAll not lazy' => ['call' => "\\Nette\\Utils\\Strings::matchAll(\$s, '/p/', lazy: false);", 'function' => 'preg_match_all', 'limit' => null, 'everyMatch' => 'preg_match_all', 'presets' => [InteropPresets::NETTE_UTILS]];
        yield 'nette/utils matchAll lazy' => ['call' => "\\Nette\\Utils\\Strings::matchAll(\$s, '/p/', lazy: true);", 'function' => PregFunctions::MATCH_LOOP, 'limit' => null, 'everyMatch' => PregFunctions::MATCH_LOOP, 'presets' => [InteropPresets::NETTE_UTILS]];
        yield 'nette/utils matchAll lazy by position' => ['call' => "\\Nette\\Utils\\Strings::matchAll(\$s, '/p/', false, 0, false, false, false, TRUE);", 'function' => PregFunctions::MATCH_LOOP, 'limit' => null, 'everyMatch' => PregFunctions::MATCH_LOOP, 'presets' => [InteropPresets::NETTE_UTILS]];
        yield 'nette/utils split' => ['call' => "\\Nette\\Utils\\Strings::split(\$s, '/p/');", 'function' => 'preg_split', 'limit' => null, 'everyMatch' => 'preg_split', 'presets' => [InteropPresets::NETTE_UTILS]];
        yield 'nette/utils split with no limit' => ['call' => "\\Nette\\Utils\\Strings::split(\$s, '/p/', limit: -1);", 'function' => 'preg_split', 'limit' => -1, 'everyMatch' => 'preg_split', 'presets' => [InteropPresets::NETTE_UTILS]];
        yield 'nette/utils split with a limit' => ['call' => "\\Nette\\Utils\\Strings::split(\$s, '/p/', false, false, 2);", 'function' => 'preg_split', 'limit' => 2, 'everyMatch' => null, 'presets' => [InteropPresets::NETTE_UTILS]];
        yield 'nette/utils replace' => ['call' => "\\Nette\\Utils\\Strings::replace(\$s, '/p/');", 'function' => 'preg_replace', 'limit' => null, 'everyMatch' => 'preg_replace', 'presets' => [InteropPresets::NETTE_UTILS]];
        yield 'nette/utils replace of a map' => ['call' => "\\Nette\\Utils\\Strings::replace(\$s, ['/p/' => '']);", 'function' => 'preg_replace', 'limit' => null, 'everyMatch' => 'preg_replace', 'presets' => [InteropPresets::NETTE_UTILS]];
        yield 'nette/utils replace with a limit' => ['call' => "\\Nette\\Utils\\Strings::replace(\$s, '/p/', '', 1);", 'function' => 'preg_replace', 'limit' => 1, 'everyMatch' => null, 'presets' => [InteropPresets::NETTE_UTILS]];
        yield 'nette/utils replace with a callback' => ['call' => "\\Nette\\Utils\\Strings::replace(\$s, '/p/', static fn (\$m) => '');", 'function' => 'preg_replace_callback', 'limit' => null, 'everyMatch' => 'preg_replace_callback', 'presets' => [InteropPresets::NETTE_UTILS]];
        yield 'nette/utils replace with a callback and a limit' => ['call' => "\\Nette\\Utils\\Strings::replace(\$s, '/p/', static fn (\$m) => '', limit: 2);", 'function' => 'preg_replace_callback', 'limit' => 2, 'everyMatch' => null, 'presets' => [InteropPresets::NETTE_UTILS]];
        yield 'nette/utils match' => ['call' => "\\Nette\\Utils\\Strings::match(\$s, '/p/');", 'function' => 'preg_match', 'limit' => null, 'everyMatch' => null, 'presets' => [InteropPresets::NETTE_UTILS]];

        // spatie/regex 3.1, src/Regex.php, MatchAllResult.php and
        // ReplaceResult.php: matchAll() calls preg_match_all(), replace()
        // preg_replace(), or preg_replace_callback() for a callable that is
        // no string, with its $limit.
        yield 'spatie/regex matchAll' => ['call' => "\\Spatie\\Regex\\Regex::matchAll('/p/', \$s);", 'function' => 'preg_match_all', 'limit' => null, 'everyMatch' => 'preg_match_all', 'presets' => [InteropPresets::SPATIE_REGEX]];
        yield 'spatie/regex replace' => ['call' => "\\Spatie\\Regex\\Regex::replace('/p/', '', \$s);", 'function' => 'preg_replace', 'limit' => null, 'everyMatch' => 'preg_replace', 'presets' => [InteropPresets::SPATIE_REGEX]];
        yield 'spatie/regex replace with a limit' => ['call' => "\\Spatie\\Regex\\Regex::replace('/p/', '', \$s, 1);", 'function' => 'preg_replace', 'limit' => 1, 'everyMatch' => null, 'presets' => [InteropPresets::SPATIE_REGEX]];
        yield 'spatie/regex replace with a callback' => ['call' => "\\Spatie\\Regex\\Regex::replace('/p/', function (\$m) { return ''; }, \$s);", 'function' => 'preg_replace_callback', 'limit' => null, 'everyMatch' => 'preg_replace_callback', 'presets' => [InteropPresets::SPATIE_REGEX]];
        yield 'spatie/regex replace with Closure::fromCallable()' => ['call' => "\\Spatie\\Regex\\Regex::replace('/p/', \\Closure::fromCallable('strval'), \$s);", 'function' => 'preg_replace_callback', 'limit' => null, 'everyMatch' => 'preg_replace_callback', 'presets' => [InteropPresets::SPATIE_REGEX]];
        yield 'spatie/regex replace with a callable string' => ['call' => "\\Spatie\\Regex\\Regex::replace('/p/', 'strval', \$s);", 'function' => 'preg_replace', 'limit' => null, 'everyMatch' => 'preg_replace', 'presets' => [InteropPresets::SPATIE_REGEX]];
        yield 'spatie/regex match' => ['call' => "\\Spatie\\Regex\\Regex::match('/p/', \$s);", 'function' => 'preg_match', 'limit' => null, 'everyMatch' => null, 'presets' => [InteropPresets::SPATIE_REGEX]];

        // laravel/framework 13.44, src/Illuminate/Support/Str.php:
        // matchAll() calls preg_match_all(), replaceMatches() preg_replace(),
        // or preg_replace_callback() for a Closure, with its $limit.
        yield 'illuminate/support matchAll' => ['call' => "\\Illuminate\\Support\\Str::matchAll('/p/', \$s);", 'function' => 'preg_match_all', 'limit' => null, 'everyMatch' => 'preg_match_all', 'presets' => [InteropPresets::ILLUMINATE_SUPPORT]];
        yield 'illuminate/support replaceMatches' => ['call' => "\\Illuminate\\Support\\Str::replaceMatches('/p/', '', \$s);", 'function' => 'preg_replace', 'limit' => null, 'everyMatch' => 'preg_replace', 'presets' => [InteropPresets::ILLUMINATE_SUPPORT]];
        yield 'illuminate/support replaceMatches with a limit' => ['call' => "\\Illuminate\\Support\\Str::replaceMatches('/p/', '', \$s, 1);", 'function' => 'preg_replace', 'limit' => 1, 'everyMatch' => null, 'presets' => [InteropPresets::ILLUMINATE_SUPPORT]];
        yield 'illuminate/support replaceMatches with a named limit' => ['call' => "\\Illuminate\\Support\\Str::replaceMatches('/p/', '', \$s, limit: 1);", 'function' => 'preg_replace', 'limit' => 1, 'everyMatch' => null, 'presets' => [InteropPresets::ILLUMINATE_SUPPORT]];
        yield 'illuminate/support replaceMatches with a callback' => ['call' => "\\Illuminate\\Support\\Str::replaceMatches('/p/', static fn (array \$m): string => '', \$s);", 'function' => 'preg_replace_callback', 'limit' => null, 'everyMatch' => 'preg_replace_callback', 'presets' => [InteropPresets::ILLUMINATE_SUPPORT]];
        yield 'illuminate/support replaceMatches with a first-class callable' => ['call' => "\\Illuminate\\Support\\Str::replaceMatches(replace: \$this->replace(...), pattern: '/p/', subject: \$s);", 'function' => 'preg_replace_callback', 'limit' => null, 'everyMatch' => 'preg_replace_callback', 'presets' => [InteropPresets::ILLUMINATE_SUPPORT]];
        yield 'illuminate/support replaceMatches with a closure in parentheses' => ['call' => "\\Illuminate\\Support\\Str::replaceMatches('/p/', (function (array \$m): string { return ''; }), \$s);", 'function' => 'preg_replace_callback', 'limit' => null, 'everyMatch' => 'preg_replace_callback', 'presets' => [InteropPresets::ILLUMINATE_SUPPORT]];
        yield 'illuminate/support isMatch' => ['call' => "\\Illuminate\\Support\\Str::isMatch('/p/', \$s);", 'function' => 'preg_match', 'limit' => null, 'everyMatch' => null, 'presets' => [InteropPresets::ILLUMINATE_SUPPORT]];
        yield 'illuminate/support match' => ['call' => "\\Illuminate\\Support\\Str::match('/p/', \$s);", 'function' => 'preg_match', 'limit' => null, 'everyMatch' => null, 'presets' => [InteropPresets::ILLUMINATE_SUPPORT]];
    }

    /**
     * A negative offset counts from the end of the subject: the search
     * reads the last bytes alone, as many as the offset says whatever the
     * subject holds, and is no search from past the start. The oracle: an
     * "a" two bytes from the end is found from -3, not from -2.
     */
    #[Test]
    #[DataProvider('provideNegativeOffsetCalls')]
    public function test_extraction_reads_a_negative_offset_as_no_search_from_past_the_start(string $call, ?string $everyMatch): void
    {
        $subject = str_repeat('a', 1000).'xy';
        $this->assertSame([0, 1], [preg_match('/a/', $subject, $matches, 0, -2), preg_match('/a/', $subject, $matches, 0, -3)], 'Oracle: the search reads the last bytes alone.');

        $code = "<?php\n\$s = 'x';\n".$call."\n";
        $this->assertSame([['/p/', $everyMatch]], $this->readWith(new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()), $code), 'The token strategy, on '.$call);
        if (class_exists(ParserFactory::class)) {
            $this->assertSame([['/p/', $everyMatch]], $this->readWith(new PhpParserExtractionStrategy([], PatternFunctionRegistry::native()), $code), 'The parser strategy, on '.$call);
        }
    }

    /**
     * @return iterable<string, array{call: string, everyMatch: string|null}>
     */
    public static function provideNegativeOffsetCalls(): iterable
    {
        yield 'a negative offset' => ['call' => "preg_match('/p/', \$s, \$m, 0, -1);", 'everyMatch' => null];
        yield 'a named negative offset' => ['call' => "preg_match('/p/', \$s, offset: -5);", 'everyMatch' => null];
        yield 'preg_match_all with a negative offset' => ['call' => "preg_match_all('/p/', \$s, \$m, 0, -1);", 'everyMatch' => 'preg_match_all'];
        yield 'a negative offset in parentheses under a sign' => ['call' => "preg_match('/p/', \$s, \$m, 0, -(1));", 'everyMatch' => null];
        yield 'a named negative offset in nested parentheses' => ['call' => "preg_match('/p/', \$s, offset: (-( (5) )));", 'everyMatch' => null];
        yield 'preg_match_all with a negative offset in parentheses under a sign' => ['call' => "preg_match_all('/p/', \$s, offset: -(1));", 'everyMatch' => 'preg_match_all'];
    }

    /**
     * preg_match() given an offset other than zero searches from past the
     * subject's start, where "^" fails: the occurrence names that search,
     * an offset the call does not spell out included, and preg_match_all()
     * the loop it runs from there. The oracle: "^" matches from offset 0
     * and not from the offset the call gives, 1 for one it does not spell
     * out.
     */
    #[Test]
    #[DataProvider('provideOffsetCalls')]
    public function test_extraction_names_the_search_of_preg_match_given_an_offset(string $call, ?int $offset, ?string $everyMatch): void
    {
        $this->assertSame(0 === $offset ? 1 : 0, preg_match('/^/', 'xxxx', $matches, 0, $offset ?? 1), 'Oracle: '.$call);

        $code = "<?php\n\$s = 'x';\n".$call."\n";
        $this->assertSame([['/p/', $everyMatch]], $this->readWith(new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()), $code), 'The token strategy, on '.$call);
        if (class_exists(ParserFactory::class)) {
            $this->assertSame([['/p/', $everyMatch]], $this->readWith(new PhpParserExtractionStrategy([], PatternFunctionRegistry::native()), $code), 'The parser strategy, on '.$call);
        }
    }

    /**
     * @return iterable<string, array{call: string, offset: int|null, everyMatch: string|null}>
     */
    public static function provideOffsetCalls(): iterable
    {
        yield 'no offset' => ['call' => "preg_match('/p/', \$s, \$m, 0);", 'offset' => 0, 'everyMatch' => null];
        yield 'an offset of zero' => ['call' => "preg_match('/p/', \$s, \$m, 0, 0);", 'offset' => 0, 'everyMatch' => null];
        yield 'a named offset of zero' => ['call' => "preg_match('/p/', \$s, offset: 0);", 'offset' => 0, 'everyMatch' => null];
        yield 'an offset of zero in parentheses' => ['call' => "preg_match('/p/', \$s, \$m, 0, (0));", 'offset' => 0, 'everyMatch' => null];
        yield 'a named offset of zero in parentheses under a sign' => ['call' => "preg_match('/p/', \$s, offset: -(0));", 'offset' => 0, 'everyMatch' => null];
        yield 'preg_match_all with an offset of zero in parentheses under a sign' => ['call' => "preg_match_all('/p/', \$s, \$m, 0, -(0));", 'offset' => 0, 'everyMatch' => 'preg_match_all'];
        yield 'an offset of one in parentheses under a sign' => ['call' => "preg_match('/p/', \$s, \$m, 0, +(1));", 'offset' => 1, 'everyMatch' => PregFunctions::OFFSET_CALL];
        yield 'an offset of one' => ['call' => "preg_match('/p/', \$s, \$m, 0, 1);", 'offset' => 1, 'everyMatch' => PregFunctions::OFFSET_CALL];
        yield 'a named offset' => ['call' => "preg_match('/p/', \$s, offset: 2);", 'offset' => 2, 'everyMatch' => PregFunctions::OFFSET_CALL];
        yield 'an offset in a variable' => ['call' => "preg_match('/p/', \$s, \$m, PREG_OFFSET_CAPTURE, \$offset);", 'offset' => null, 'everyMatch' => PregFunctions::OFFSET_CALL];
        yield 'an offset it computes' => ['call' => "preg_match('/p/', \$s, \$m, 0, \$m[0][1] + 1);", 'offset' => null, 'everyMatch' => PregFunctions::OFFSET_CALL];
        yield 'preg_match_all with no offset' => ['call' => "preg_match_all('/p/', \$s, \$m);", 'offset' => 0, 'everyMatch' => 'preg_match_all'];
        yield 'preg_match_all with an offset of zero' => ['call' => "preg_match_all('/p/', \$s, \$m, 0, 0);", 'offset' => 0, 'everyMatch' => 'preg_match_all'];
        yield 'preg_match_all with an offset' => ['call' => "preg_match_all('/p/', \$s, \$m, 0, 3);", 'offset' => 3, 'everyMatch' => PregFunctions::OFFSET_LOOP];
        yield 'preg_match_all with an offset in a variable' => ['call' => "preg_match_all('/p/', \$s, \$m, 0, \$offset);", 'offset' => null, 'everyMatch' => PregFunctions::OFFSET_LOOP];
        yield 'preg_match_all with a named offset' => ['call' => "preg_match_all('/p/', \$s, offset: 1);", 'offset' => 1, 'everyMatch' => PregFunctions::OFFSET_LOOP];
        yield 'a named offset after a spread' => ['call' => "preg_match('/p/', \$s, ...\$rest, offset: 1);", 'offset' => 1, 'everyMatch' => PregFunctions::OFFSET_CALL];
        yield 'a named offset of zero after a spread' => ['call' => "preg_match('/p/', ...\$rest, offset: 0);", 'offset' => 0, 'everyMatch' => null];
        yield 'a spread that may hold the offset' => ['call' => "preg_match('/p/', \$s, ...\$rest);", 'offset' => null, 'everyMatch' => PregFunctions::OFFSET_CALL];
        yield 'preg_match_all with a spread that may hold the offset' => ['call' => "preg_match_all('/p/', \$s, ...\$rest);", 'offset' => null, 'everyMatch' => PregFunctions::OFFSET_LOOP];
        yield 'preg_match_all with a named offset after a spread' => ['call' => "preg_match_all('/p/', \$s, ...\$rest, offset: 2);", 'offset' => 2, 'everyMatch' => PregFunctions::OFFSET_LOOP];
    }

    /**
     * RegexIterator::accept() runs the loop of preg_match_all() under
     * ALL_MATCHES, of preg_split() under SPLIT and of preg_replace() under
     * REPLACE, each without a limit (ext/spl/spl_iterators.c); MATCH, the
     * default, and GET_MATCH stop at the first match. The mode is read from
     * the constructor, written as a constant of the class or an integer.
     *
     * The oracle runs the iterator in that mode: on a longer run it makes
     * more matches only where it loops, and then as many as the function
     * named.
     *
     * @param int<0, 4> $mode
     */
    #[Test]
    #[DataProvider('provideIterators')]
    public function test_extraction_names_the_loop_of_a_regex_iterator_mode(string $call, string $class, int $mode, ?string $everyMatch): void
    {
        $short = self::iteratorMatches($class, $mode, str_repeat('a', 1000));
        $long = self::iteratorMatches($class, $mode, str_repeat('a', 2000));
        $this->assertSame(null !== $everyMatch, $long > $short, \sprintf('Oracle: %s in mode %d makes %d then %d matches.', $class, $mode, $short, $long));
        if (null !== $everyMatch) {
            $this->assertSame(self::matchesMade($everyMatch, null, str_repeat('a', 2000)), $long, 'Oracle: the mode loops as '.$everyMatch.'() does.');
        }

        $code = "<?php\n\$s = 'x';\n\$it = new \\RecursiveArrayIterator([\$s]);\n".$call."\n";
        $this->assertSame([['/p/', $everyMatch]], $this->readWith(new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()), $code), 'The token strategy, on '.$call);
        if (class_exists(ParserFactory::class)) {
            $this->assertSame([['/p/', $everyMatch]], $this->readWith(new PhpParserExtractionStrategy([], PatternFunctionRegistry::native()), $code), 'The parser strategy, on '.$call);
        }
    }

    /**
     * @return iterable<string, array{call: string, class: string, mode: int<0, 4>, everyMatch: string|null}>
     */
    public static function provideIterators(): iterable
    {
        yield 'MATCH by default' => ['call' => "new RegexIterator(\$it, '/p/');", 'class' => \RegexIterator::class, 'mode' => \RegexIterator::MATCH, 'everyMatch' => null];
        yield 'MATCH' => ['call' => "new RegexIterator(\$it, '/p/', RegexIterator::MATCH);", 'class' => \RegexIterator::class, 'mode' => \RegexIterator::MATCH, 'everyMatch' => null];
        yield 'GET_MATCH' => ['call' => "new RegexIterator(\$it, '/p/', RegexIterator::GET_MATCH);", 'class' => \RegexIterator::class, 'mode' => \RegexIterator::GET_MATCH, 'everyMatch' => null];
        yield 'ALL_MATCHES' => ['call' => "new RegexIterator(\$it, '/p/', RegexIterator::ALL_MATCHES);", 'class' => \RegexIterator::class, 'mode' => \RegexIterator::ALL_MATCHES, 'everyMatch' => 'preg_match_all'];
        yield 'SPLIT, fully qualified' => ['call' => "new \\RegexIterator(\$it, '/p/', \\RegexIterator::SPLIT);", 'class' => \RegexIterator::class, 'mode' => \RegexIterator::SPLIT, 'everyMatch' => 'preg_split'];
        yield 'REPLACE' => ['call' => "new RegexIterator(\$it, '/p/', RegexIterator::REPLACE);", 'class' => \RegexIterator::class, 'mode' => \RegexIterator::REPLACE, 'everyMatch' => 'preg_replace'];
        yield 'ALL_MATCHES as an integer' => ['call' => "new RegexIterator(\$it, '/p/', 2);", 'class' => \RegexIterator::class, 'mode' => 2, 'everyMatch' => 'preg_match_all'];
        yield 'ALL_MATCHES by name, in parentheses' => ['call' => "new RegexIterator(\$it, '/p/', mode: (RegexIterator::ALL_MATCHES));", 'class' => \RegexIterator::class, 'mode' => \RegexIterator::ALL_MATCHES, 'everyMatch' => 'preg_match_all'];
        yield 'a mode the subclass inherits' => ['call' => "new RegexIterator(\$it, '/p/', RecursiveRegexIterator::SPLIT);", 'class' => \RegexIterator::class, 'mode' => \RegexIterator::SPLIT, 'everyMatch' => 'preg_split'];
        yield 'RecursiveRegexIterator ALL_MATCHES' => ['call' => "new RecursiveRegexIterator(\$it, '/p/', RecursiveRegexIterator::ALL_MATCHES);", 'class' => \RecursiveRegexIterator::class, 'mode' => \RecursiveRegexIterator::ALL_MATCHES, 'everyMatch' => 'preg_match_all'];
        yield 'RecursiveRegexIterator GET_MATCH' => ['call' => "new RecursiveRegexIterator(\$it, '/p/', RecursiveRegexIterator::GET_MATCH);", 'class' => \RecursiveRegexIterator::class, 'mode' => \RecursiveRegexIterator::GET_MATCH, 'everyMatch' => null];
    }

    /**
     * An argument that decides whether the call loops, and that the call
     * does not spell out, leaves it as one that stops at the first match:
     * only a call sure to loop names its loop.
     *
     * @param list<string> $presets
     */
    #[Test]
    #[DataProvider('provideUndecidedCalls')]
    public function test_extraction_names_no_loop_an_unread_argument_decides(string $call, array $presets = []): void
    {
        $registry = [] === $presets ? PatternFunctionRegistry::native() : PatternFunctionRegistry::create($presets);
        $code = "<?php\n".$call."\n";
        $this->assertSame([['/p/', null]], $this->readWith(new TokenBasedExtractionStrategy([], $registry), $code), 'The token strategy, on '.$call);
        if (class_exists(ParserFactory::class)) {
            $this->assertSame([['/p/', null]], $this->readWith(new PhpParserExtractionStrategy([], $registry), $code), 'The parser strategy, on '.$call);
        }
    }

    /**
     * @return iterable<string, array{call: string, presets?: list<string>}>
     */
    public static function provideUndecidedCalls(): iterable
    {
        yield 'a mode in a variable' => ['call' => "new RegexIterator(\$it, '/p/', \$mode);"];
        yield 'a mode a spread may hold' => ['call' => "new RegexIterator(\$it, '/p/', ...\$rest);"];
        yield 'a mode computed' => ['call' => "new RegexIterator(\$it, '/p/', RegexIterator::ALL_MATCHES | 0);"];
        yield 'a constant of another class' => ['call' => "new RegexIterator(\$it, '/p/', Modes::ALL_MATCHES);"];
        yield 'a constant of an object' => ['call' => "new RegexIterator(\$it, '/p/', \$it::ALL_MATCHES);"];
        yield 'a namespace\'s class of the same name' => ['call' => "namespace App;\nnew \\RegexIterator(\$it, '/p/', RegexIterator::ALL_MATCHES);"];
        yield 'a constant RegexIterator does not declare' => ['call' => "new RegexIterator(\$it, '/p/', RegexIterator::EVERY_MATCH);"];
        yield 'lazy in a variable' => ['call' => "\\Nette\\Utils\\Strings::matchAll(\$s, '/p/', lazy: \$lazy);", 'presets' => [InteropPresets::NETTE_UTILS]];
    }

    /**
     * A literal several calls read, through a variable or a constant, is
     * reported once, where it is written, at its first call: the functions
     * of the other calls that look for every match come with it, each
     * once, in the order of the calls, so that each such call gets the
     * cost of its loop. A call a literal limit bounds, or one that stops at
     * the first match, adds none.
     *
     * @param list<string> $loops     the functions whose loop the oracle runs
     * @param list<string> $elsewhere
     */
    #[Test]
    #[DataProvider('provideLiteralsSeveralCallsRead')]
    public function test_extraction_names_every_loop_a_literal_runs_in(string $code, array $loops, ?string $everyMatch, array $elsewhere): void
    {
        foreach ($loops as $function) {
            $this->assertGreaterThan(self::matchesMade($function, null, str_repeat('a', 1000)), self::matchesMade($function, null, str_repeat('a', 2000)), 'Oracle: '.$function.' stops early.');
        }
        $this->assertSame(1, self::matchesMade('preg_match', null, str_repeat('a', 2000)), 'Oracle: preg_match() goes on.');
        $this->assertSame(1, self::matchesMade('preg_replace', 1, str_repeat('a', 2000)), 'Oracle: the limit does not bound preg_replace().');

        $code = "<?php\n\$s = 'x';\n".$code."\n";
        $expected = [['/p/', $everyMatch, $elsewhere]];
        $this->assertSame($expected, $this->readLoopsWith(new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()), $code), 'The token strategy.');
        if (class_exists(ParserFactory::class)) {
            $this->assertSame($expected, $this->readLoopsWith(new PhpParserExtractionStrategy([], PatternFunctionRegistry::native()), $code), 'The parser strategy.');
        }
    }

    /**
     * @return iterable<string, array{code: string, loops: list<string>, everyMatch: string|null, elsewhere: list<string>}>
     */
    public static function provideLiteralsSeveralCallsRead(): iterable
    {
        yield 'a variable preg_match() reads first' => ['code' => "function f(\$s) {\n\$p = '/p/';\npreg_match(\$p, \$s);\npreg_match_all(\$p, \$s);\n}", 'loops' => ['preg_match_all'], 'everyMatch' => null, 'elsewhere' => ['preg_match_all']];
        yield 'a variable three loops read' => ['code' => "function f(\$s) {\n\$p = '/p/';\npreg_match_all(\$p, \$s);\npreg_replace(\$p, '', \$s);\npreg_split(\$p, \$s);\n}", 'loops' => ['preg_match_all', 'preg_replace', 'preg_split'], 'everyMatch' => 'preg_match_all', 'elsewhere' => ['preg_replace', 'preg_split']];
        yield 'a variable the same loop reads twice' => ['code' => "function f(\$s) {\n\$p = '/p/';\npreg_match_all(\$p, \$s);\npreg_match_all(\$p, \$s, \$m);\n}", 'loops' => ['preg_match_all'], 'everyMatch' => 'preg_match_all', 'elsewhere' => []];
        yield 'a variable a bounded call reads after preg_match()' => ['code' => "function f(\$s) {\n\$p = '/p/';\npreg_match(\$p, \$s);\npreg_replace(\$p, '', \$s, 1);\n}", 'loops' => [], 'everyMatch' => null, 'elsewhere' => []];
        yield 'a constant preg_match() reads first' => ['code' => "const P = '/p/';\nfunction f(\$s) { preg_match(P, \$s); return preg_split(P, \$s); }", 'loops' => ['preg_split'], 'everyMatch' => null, 'elsewhere' => ['preg_split']];
        yield 'a class constant preg_match() reads first' => ['code' => "class K { const Q = '/p/'; function g(\$s) { preg_match(self::Q, \$s); return preg_replace_callback(self::Q, static fn (\$m) => '', \$s); } }", 'loops' => ['preg_replace_callback'], 'everyMatch' => null, 'elsewhere' => ['preg_replace_callback']];
        yield 'a variable a list reads after preg_match()' => ['code' => "function f(\$s) {\n\$p = '/p/';\npreg_match(\$p, \$s);\npreg_replace([\$p], '', \$s);\n}", 'loops' => ['preg_replace'], 'everyMatch' => null, 'elsewhere' => ['preg_replace']];
    }

    /**
     * A call reads, through a variable, the value of the latest assignment
     * before it in straight-line code: the loop over every match of the
     * call is that literal's alone. Where an assignment in a branch or a
     * loop may stand between, the call names no loop: it is no literal's
     * more than another's.
     *
     * @param list<string>                                   $loops    the functions whose loop the oracle runs
     * @param list<array{string, string|null, list<string>}> $expected
     */
    #[Test]
    #[DataProvider('provideAssignmentsACallReads')]
    public function test_extraction_names_the_loop_of_the_assignment_a_call_reads(string $code, array $loops, array $expected): void
    {
        foreach ($loops as $function) {
            $this->assertGreaterThan(self::matchesMade($function, null, str_repeat('a', 1000)), self::matchesMade($function, null, str_repeat('a', 2000)), 'Oracle: '.$function.' stops early.');
        }
        $this->assertSame(1, self::matchesMade('preg_match', null, str_repeat('a', 2000)), 'Oracle: preg_match() goes on.');

        $code = "<?php\n\$s = 'x';\n".$code."\n";
        $this->assertSame($expected, $this->readLoopsWith(new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()), $code), 'The token strategy.');
        if (class_exists(ParserFactory::class)) {
            $this->assertSame($expected, $this->readLoopsWith(new PhpParserExtractionStrategy([], PatternFunctionRegistry::native()), $code), 'The parser strategy.');
        }
    }

    /**
     * @return iterable<string, array{code: string, loops: list<string>, expected: list<array{string, string|null, list<string>}>}>
     */
    public static function provideAssignmentsACallReads(): iterable
    {
        yield 'a variable given another literal after the loop that reads it' => [
            'code' => "function f(\$s) { \$p = '/p/'; preg_match_all(\$p, \$s); \$p = '/q/'; preg_match(\$p, \$s); }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', 'preg_match_all', []], ['/q/', null, []]],
        ];
        yield 'a variable each loop reads with its own literal' => [
            'code' => "function f(\$s) { \$p = '/p/'; preg_match_all(\$p, \$s); \$p = '/q/'; preg_split(\$p, \$s); }",
            'loops' => ['preg_match_all', 'preg_split'],
            'expected' => [['/p/', 'preg_match_all', []], ['/q/', null, ['preg_split']]],
        ];
        yield 'a variable given its literal once, read by two loops' => [
            'code' => "function f(\$s) { \$p = '/p/'; preg_match_all(\$p, \$s); preg_split(\$p, \$s); }",
            'loops' => ['preg_match_all', 'preg_split'],
            'expected' => [['/p/', 'preg_match_all', ['preg_split']]],
        ];
        yield 'a variable a branch may give another literal' => [
            'code' => "function f(\$s, \$c) { \$p = '/p/'; if (\$c) { \$p = '/q/'; } preg_match_all(\$p, \$s); }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, []], ['/q/', null, []]],
        ];
        yield 'a variable each branch gives a literal' => [
            'code' => "function f(\$s, \$c) { if (\$c) { \$p = '/p/'; } else { \$p = '/q/'; } preg_match_all(\$p, \$s); }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, []], ['/q/', null, []]],
        ];
        yield 'a variable a later turn of the loop gives another literal' => [
            'code' => "function f(\$s, \$l) { \$p = '/p/'; foreach (\$l as \$x) { preg_match_all(\$p, \$s); \$p = '/q/'; } }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, []], ['/q/', null, []]],
        ];
        yield 'a variable read through another one' => [
            'code' => "function f(\$s) { \$q = '/p/'; \$p = \$q; preg_match(\$p, \$s); preg_match_all(\$p, \$s); }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, ['preg_match_all']]],
        ];
        yield 'a variable read through another one given another literal later' => [
            'code' => "function f(\$s) { \$q = '/p/'; \$p = \$q; preg_match_all(\$p, \$s); \$q = '/q/'; preg_match(\$q, \$s); }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', 'preg_match_all', []], ['/q/', null, []]],
        ];
        yield 'a platform constant a loop reads through a variable' => [
            'code' => 'function f($s) { $eol = PHP_EOL; return preg_split($eol, $s); }',
            'loops' => ['preg_split'],
            'expected' => [["\n", 'preg_split', []], ["\r\n", 'preg_split', []]],
        ];
        // The head of a foreach over literals assigns the variable before
        // the body at each turn: each value runs in the loop.
        yield 'a variable the head of a foreach gives each literal' => [
            'code' => "function f(\$s) { foreach (['/p/', '/q/'] as \$p) { preg_match_all(\$p, \$s); } }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', 'preg_match_all', []], ['/q/', 'preg_match_all', []]],
        ];
        yield 'a variable the body of a foreach gives another literal before the read' => [
            'code' => "function f(\$s) { foreach (['/p/'] as \$p) { \$p = '/q/'; preg_match_all(\$p, \$s); } }",
            'loops' => ['preg_match_all'],
            'expected' => [],
        ];
        yield 'a variable the head of a foreach gives, read after the loop' => [
            'code' => "function f(\$s) { foreach (['/p/'] as \$p) { } preg_match_all(\$p, \$s); }",
            'loops' => ['preg_match_all'],
            'expected' => [],
        ];
        // An assignment before the read in the block that holds it runs
        // before the read, whatever loop or branch holds the block.
        yield 'an assignment in a loop body before the read' => [
            'code' => "function f(\$s, \$l) { foreach (\$l as \$x) { \$p = '/p/'; preg_match_all(\$p, \$s); } }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', 'preg_match_all', []]],
        ];
        yield 'an assignment in an if body before the read' => [
            'code' => "function f(\$s, \$c) { if (\$c) { \$p = '/p/'; preg_match_all(\$p, \$s); } }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', 'preg_match_all', []]],
        ];
        yield 'an assignment in a loop body before a read in a branch of it' => [
            'code' => "function f(\$s, \$l, \$c) { foreach (\$l as \$x) { \$p = '/p/'; if (\$c) { preg_match_all(\$p, \$s); } } }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', 'preg_match_all', []]],
        ];
        yield 'an assignment in a loop body the body replaces after the read' => [
            'code' => "function f(\$s, \$l) { foreach (\$l as \$x) { \$p = '/p/'; preg_match_all(\$p, \$s); \$p = '/q/'; } }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', 'preg_match_all', []], ['/q/', null, []]],
        ];
        yield 'an assignment in a loop body, another behind a condition before the read' => [
            'code' => "function f(\$s, \$l, \$c) { foreach (\$l as \$x) { \$p = '/p/'; \$c && \$p = '/q/'; preg_match_all(\$p, \$s); } }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, []], ['/q/', null, []]],
        ];
        yield 'an assignment in a loop body, another in a nested branch before the read' => [
            'code' => "function f(\$s, \$l, \$c) { foreach (\$l as \$x) { \$p = '/p/'; if (\$c) { \$p = '/q/'; } preg_match_all(\$p, \$s); } }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, []], ['/q/', null, []]],
        ];
        yield 'an assignment in a loop body, read after the loop' => [
            'code' => "function f(\$s, \$l) { foreach (\$l as \$x) { \$p = '/p/'; } preg_match_all(\$p, \$s); }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, []]],
        ];
        yield 'an assignment in a loop body, read in a loop inside it that writes after the read' => [
            'code' => "function f(\$s, \$l, \$c) { foreach (\$l as \$x) { \$p = '/p/'; while (\$c) { preg_match_all(\$p, \$s); \$p = '/q/'; } } }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, []], ['/q/', null, []]],
        ];
        yield 'an assignment in a loop body, comments around its braces' => [
            'code' => "function f(\$s, \$l) { foreach (\$l as \$x) // :\n # :\n { \$p = '/p/'; preg_match_all(\$p, \$s); /* } */ // }\n # }\n } }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', 'preg_match_all', []]],
        ];
        yield 'an assignment in a for loop of the alternative syntax with an empty head' => [
            'code' => "function f(\$s) { for (;;) /* { */ : \$p = '/p/'; preg_match_all(\$p, \$s); endfor; }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, []]],
        ];
        yield 'an assignment as the unbraced body that ends the file' => [
            'code' => "\$q = '/q/';\npreg_match(\$q, \$s);\nif (\$s) \$p = '/p/';",
            'loops' => [],
            'expected' => [['/q/', null, []]],
        ];
        // A case of a switch may be entered past the assignment, and a
        // block of the alternative syntax is not told apart by both
        // readings: neither says.
        yield 'an assignment in a case before the read' => [
            'code' => "function f(\$s, \$c) { switch (\$c) { case 1: \$p = '/p/'; preg_match_all(\$p, \$s); } }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, []]],
        ];
        yield 'an assignment in a block of the alternative syntax before the read' => [
            'code' => "function f(\$s, \$c) { if (\$c): \$p = '/p/'; preg_match_all(\$p, \$s); endif; }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, []]],
        ];
        yield 'a variable a goto may come back to' => [
            'code' => "function f(\$s) { \$p = '/p/'; a: preg_match_all(\$p, \$s); goto a; }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, []]],
        ];
        yield 'a parameter' => [
            'code' => 'function f($p, $s) { preg_match_all($p, $s); }',
            'loops' => ['preg_match_all'],
            'expected' => [],
        ];
        yield 'a variable read before its assignment' => [
            'code' => "function f(\$s) { preg_match_all(\$p, \$s); \$p = '/p/'; }",
            'loops' => ['preg_match_all'],
            'expected' => [],
        ];
        // A composition reads each variable it joins where it stands, as
        // the latest assignment before it gives it.
        yield 'a variable composed with another one' => [
            'code' => "function f(\$s) { \$x = 'p'; \$p = '/'.\$x.'/'; preg_match(\$p, \$s); preg_match_all(\$p, \$s); }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, ['preg_match_all']]],
        ];
        yield 'a composition in the argument of a variable given another value later' => [
            'code' => "function f(\$s) { \$x = 'p'; preg_match_all('/'.\$x.'/', \$s); \$x = 'q'; }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', 'preg_match_all', []]],
        ];
        yield 'a variable choosing between another one and a literal' => [
            'code' => "function f(\$s, \$c) { \$q = '/p/'; \$p = \$c ? \$q : '/r/'; preg_match_all(\$p, \$s); }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', 'preg_match_all', []], ['/r/', 'preg_match_all', []]],
        ];
        yield 'a variable choosing between another one a branch may change and a literal' => [
            'code' => "function f(\$s, \$c) { \$q = '/p/'; if (\$c) { \$q = '/q/'; } \$p = \$c ? \$q : '/r/'; preg_match_all(\$p, \$s); }",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', null, []], ['/q/', null, []], ['/r/', null, []]],
        ];
        yield 'a variable holding a list of another one' => [
            'code' => "function f(\$s) { \$x = '/p/'; \$l = [\$x]; preg_match(\$x, \$s); preg_replace(\$l, '', \$s); }",
            'loops' => ['preg_replace'],
            'expected' => [['/p/', null, []]],
        ];
        // At the file level the second assignment replaces the first
        // before the second call, and nothing runs between the two: that
        // call reads it, without the loop of the first.
        yield 'a variable of the file level given another literal after the loop that reads it' => [
            'code' => "\$p = '/p/';\npreg_match_all(\$p, \$s);\n\$p = '/q/';\npreg_match(\$p, \$s);",
            'loops' => ['preg_match_all'],
            'expected' => [['/p/', 'preg_match_all', []], ['/q/', null, []]],
        ];
    }

    /**
     * Each pattern of a list runs in the loop of the call.
     */
    #[Test]
    public function test_extraction_names_the_loop_of_each_pattern_of_a_list(): void
    {
        $this->assertGreaterThan(self::matchesMade('preg_replace', null, str_repeat('a', 1000)), self::matchesMade('preg_replace', null, str_repeat('a', 2000)), 'Oracle: preg_replace() stops early.');

        $code = "<?php\n\$s = 'x';\npreg_replace(['/p/', '/q/'], '', \$s);\n";
        $expected = [['/p/', 'preg_replace'], ['/q/', 'preg_replace']];
        $this->assertSame($expected, $this->readWith(new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()), $code));
        if (class_exists(ParserFactory::class)) {
            $this->assertSame($expected, $this->readWith(new PhpParserExtractionStrategy([], PatternFunctionRegistry::native()), $code));
        }
    }

    /**
     * An occurrence a custom extractor builds names no call: its search
     * keeps the verdict of preg_match().
     */
    #[Test]
    public function test_an_occurrence_found_by_a_custom_extractor_names_no_loop(): void
    {
        $this->assertNull(PatternOccurrence::found('/p/', 'file.php', 1)->everyMatch);
    }

    /**
     * The copies of an occurrence keep the call it runs in.
     */
    #[Test]
    public function test_the_copies_of_an_occurrence_keep_its_loop(): void
    {
        $occurrence = new PatternOccurrence('/p/', 'file.php', 1, 'preg_split()', everyMatch: 'preg_split', everyMatchElsewhere: ['preg_replace']);

        $this->assertSame('preg_split', $occurrence->ignoredWhole()->everyMatch);
        $this->assertSame('preg_split', $occurrence->analysed()->everyMatch);
        $this->assertSame(['preg_replace'], $occurrence->ignoredWhole()->everyMatchElsewhere);
        $this->assertSame(['preg_replace'], $occurrence->analysed()->everyMatchElsewhere);
        $this->assertSame(['preg_replace'], $occurrence->guardedBy(TargetConstraint::phpFrom(80200, null))->everyMatchElsewhere);
        $this->assertSame(['preg_split', 'preg_replace'], $occurrence->everyMatchCalls());
        $this->assertSame(['preg_replace'], (new PatternOccurrence('/p/', 'file.php', 1, 'preg_match()', everyMatchElsewhere: ['preg_replace']))->everyMatchCalls());
        $this->assertSame([], PatternOccurrence::found('/p/', 'file.php', 1)->everyMatchCalls());
    }

    /**
     * The copies of an occurrence keep what its call does with the pattern.
     */
    #[Test]
    public function test_the_copies_of_an_occurrence_keep_its_use(): void
    {
        $occurrence = new PatternOccurrence('/p/', 'file.php', 1, 'preg_split()', everyMatch: 'preg_split', use: PatternUse::Split);

        $this->assertSame(PatternUse::Split, $occurrence->ignoredWhole()->use);
        $this->assertSame(PatternUse::Split, $occurrence->analysed()->use);
        $this->assertSame(PatternUse::Split, $occurrence->guardedBy(TargetConstraint::phpFrom(80200, null))->use);
        $this->assertSame(PatternUse::Split, $occurrence->withEveryMatchElsewhere(['preg_replace'])->use);
        $this->assertSame(PatternUse::Unknown, PatternOccurrence::found('/p/', 'file.php', 1)->use);
    }

    /**
     * Each strategy names what the call does with the pattern.
     */
    #[Test]
    public function test_extraction_names_what_the_call_does_with_the_pattern(): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the same pattern tests, strips and
        // cuts the subject.
        $this->assertSame(1, preg_match('/^<|>$/', '<a>'));
        $this->assertSame('a', preg_replace('/^<|>$/', '', '<a>'));
        $this->assertSame(['', 'a', ''], preg_split('/^<|>$/', '<a>'));

        $code = "<?php\n\$s = 'x';\npreg_match('/m/', \$s);\npreg_replace('/r/', '', \$s);\npreg_split('/s/', \$s, 2);\n";
        $expected = [['/m/', PatternUse::Match], ['/r/', PatternUse::Replace], ['/s/', PatternUse::Split]];
        $this->assertSame($expected, $this->usesWith(new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()), $code));
        if (class_exists(ParserFactory::class)) {
            $this->assertSame($expected, $this->usesWith(new PhpParserExtractionStrategy([], PatternFunctionRegistry::native()), $code));
        }
    }

    /**
     * A literal two calls read is reported once, with the use a rule reads
     * most of: one call that tests a subject with it makes it a test,
     * whichever comes first, and one only replaced or split stays so.
     */
    #[Test]
    #[DataProvider('provideCallsSharingALiteral')]
    public function test_a_literal_two_calls_read_takes_the_use_that_tests(string $first, string $second, PatternUse $use): void
    {
        $code = "<?php\nconst P = '/^a|b\$/';\n\$s = 'x';\n".$first."\n".$second."\n";
        $expected = [['/^a|b$/', $use]];
        $this->assertSame($expected, $this->usesWith(new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()), $code));
        if (class_exists(ParserFactory::class)) {
            $this->assertSame($expected, $this->usesWith(new PhpParserExtractionStrategy([], PatternFunctionRegistry::native()), $code));
        }
    }

    /**
     * @return iterable<string, array{first: string, second: string, use: PatternUse}>
     */
    public static function provideCallsSharingALiteral(): iterable
    {
        yield 'a replacement, then a test' => ['first' => "preg_replace(P, '', \$s);", 'second' => 'preg_match(P, $s);', 'use' => PatternUse::Match];
        yield 'a test, then a replacement' => ['first' => 'preg_match(P, $s);', 'second' => "preg_replace(P, '', \$s);", 'use' => PatternUse::Match];
        yield 'a split, then a test' => ['first' => 'preg_split(P, $s);', 'second' => 'preg_match_all(P, $s);', 'use' => PatternUse::Match];
        yield 'a replacement, then a split' => ['first' => "preg_replace(P, '', \$s);", 'second' => 'preg_split(P, $s);', 'use' => PatternUse::Replace];
        yield 'two replacements' => ['first' => "preg_replace(P, '', \$s);", 'second' => "preg_filter(P, '', \$s);", 'use' => PatternUse::Replace];
    }

    /**
     * How many matches the function makes with the probe on the subject,
     * under the limit when one is given: the oracle of the loop.
     */
    private static function matchesMade(string $function, ?int $limit, string $subject): int
    {
        $count = 0;
        $replace = static fn (array $matches): string => '';
        $made = match ($function) {
            'preg_match' => preg_match(self::PROBE, $subject),
            'preg_grep' => preg_grep(self::PROBE, [$subject]),
            'preg_match_all' => preg_match_all(self::PROBE, $subject),
            'preg_replace' => null === preg_replace(self::PROBE, '', $subject, $limit ?? -1, $count) ? false : $count,
            'preg_filter' => null === preg_filter(self::PROBE, '', $subject, $limit ?? -1, $count) ? false : $count,
            'preg_replace_callback' => null === preg_replace_callback(self::PROBE, $replace, $subject, $limit ?? -1, $count) ? false : $count,
            'preg_replace_callback_array' => null === preg_replace_callback_array([self::PROBE => $replace], $subject, $limit ?? -1, $count) ? false : $count,
            'preg_split' => preg_split(self::PROBE, $subject, $limit ?? -1),
            PregFunctions::MATCH_LOOP => self::matchLoop($subject),
            default => false,
        };
        // The pieces of preg_split() are one more than its matches.
        if (\is_array($made)) {
            $made = \count($made) - ('preg_split' === $function ? 1 : 0);
        }
        self::assertIsInt($made, 'Oracle: '.$function.' failed.');

        return $made;
    }

    /**
     * How many matches the loop of nette/utils' Strings::matchAll() makes
     * under lazy with the probe on the subject, as its generator runs it
     * (nette/utils 4.1, src/Utils/Strings.php): preg_match() from the end
     * of each match, one byte on after an empty one.
     */
    private static function matchLoop(string $subject): int
    {
        $offset = 0;
        $counter = 0;
        $m = [];
        while ($offset <= \strlen($subject) - ($counter ? 1 : 0) && preg_match(self::PROBE, $subject, $m, \PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $m[0][1] + max(1, \strlen($m[0][0]));
            $counter++;
        }

        return $counter;
    }

    /**
     * How many matches the iterator makes with the probe on the subject in
     * the mode: those of the match array, the pieces past the first, the
     * replacements, or one for a mode that stops at the first match.
     *
     * @param int<0, 4> $mode
     */
    private static function iteratorMatches(string $class, int $mode, string $subject): int
    {
        $iterator = \RecursiveRegexIterator::class === $class
            ? new \RecursiveRegexIterator(new \RecursiveArrayIterator([$subject]), self::PROBE, $mode)
            : new \RegexIterator(new \ArrayIterator([$subject]), self::PROBE, $mode);
        $iterator->replacement = '#';
        $current = null;
        foreach ($iterator as $value) {
            $current = $value;
        }

        return match ($mode) {
            \RegexIterator::ALL_MATCHES => \is_array($current) && isset($current[0]) && \is_array($current[0]) ? \count($current[0]) : 0,
            \RegexIterator::SPLIT => \is_array($current) ? \count($current) - 1 : 0,
            \RegexIterator::REPLACE => \is_string($current) ? substr_count($current, '#') : 0,
            default => null === $current ? 0 : 1,
        };
    }

    /**
     * The pattern, the loop of its call and those of the other calls of
     * each occurrence the strategy reads.
     *
     * @return list<array{string, string|null, list<string>}>
     */
    private function readLoopsWith(ExtractorInterface $strategy, string $code): array
    {
        $directory = $this->makeProject(['subject.php' => $code]);
        $read = [];
        foreach ($strategy->extract([$directory.'/subject.php']) as $occurrence) {
            $this->assertNull($occurrence->parserFallback, 'The parser refused the file: '.($occurrence->parserFallback ?? ''));
            $read[] = [$occurrence->pattern, $occurrence->everyMatch, $occurrence->everyMatchElsewhere];
        }

        return $read;
    }

    /**
     * The pattern and the use of each occurrence the strategy reads, in
     * the order of the patterns.
     *
     * @return list<array{string, PatternUse}>
     */
    private function usesWith(ExtractorInterface $strategy, string $code): array
    {
        $directory = $this->makeProject(['subject.php' => $code]);
        $read = [];
        foreach ($strategy->extract([$directory.'/subject.php']) as $occurrence) {
            $this->assertNull($occurrence->parserFallback, 'The parser refused the file: '.($occurrence->parserFallback ?? ''));
            $read[] = [$occurrence->pattern, $occurrence->use];
        }
        usort($read, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $read;
    }

    /**
     * The pattern and the loop of each occurrence the strategy reads.
     *
     * @return list<array{string, string|null}>
     */
    private function readWith(ExtractorInterface $strategy, string $code): array
    {
        $directory = $this->makeProject(['subject.php' => $code]);
        $read = [];
        foreach ($strategy->extract([$directory.'/subject.php']) as $occurrence) {
            $this->assertNull($occurrence->parserFallback, 'The parser refused the file: '.($occurrence->parserFallback ?? ''));
            $read[] = [$occurrence->pattern, $occurrence->everyMatch];
        }

        return $read;
    }
}
