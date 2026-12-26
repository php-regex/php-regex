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

namespace PHPRegex\Tests\Documentation;

use PHPRegex\Parser\Printer\FormatRefusal;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PlainRegexAssert;
use PHPRegex\Tests\Support\PlaygroundDriver;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\TranspileOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type Format from PlaygroundDriver
 * @phpstan-import-type Redos from PlaygroundDriver
 * @phpstan-import-type Transpile from PlaygroundDriver
 * @phpstan-import-type Samples from PlaygroundDriver
 * @phpstan-import-type Checks from PlaygroundDriver
 * @phpstan-import-type Export from PlaygroundDriver
 *
 * The playground's tools: what the console does with a pattern, answered by
 * the driver for the tool tabs of the page's results panel — a layout, a
 * ReDoS verdict, a translation, sample subjects, a test to paste. Every
 * string the driver says matches or does not match went through
 * preg_match() in the driver first; every row here checks that against the
 * engine once more. Every row runs on the tree's driver over src/ and on the
 * bundled driver.
 */
#[Group('documentation')]
final class PlaygroundToolsTest extends TestCase
{
    use PcreGates;

    private const DATE = '/^(?<year>\d{4})-(?<month>\d{2})$/';
    private const CATASTROPHIC = '/^(a+)+$/';

    /**
     * The console's own answer for the pattern above at width 24,
     * captured on 2026-11-03: `bin/regex format <pattern> --width=24`.
     */
    private const DATE_LAID_OUT = "/\n    ^\n    (?<year>\\d{4})\n    -\n    (?<month>\\d{2})\n    $\n/x";

    private const SCRIPT = PlaygroundDriver::ROOT.'/docs/assets/js/playground.js';

    /**
     * @return iterable<string, array{driver: string, root: string}>
     */
    public static function provideDrivers(): iterable
    {
        yield from PlaygroundDriver::drivers();
    }

    // --- format --------------------------------------------------------------

    /**
     * The driver silences its own read of the request with "@": what "@"
     * silences is no notice of the engine's, and never reaches the page.
     */
    #[Test]
    public function test_a_diagnostic_the_driver_silences_itself_is_no_notice(): void
    {
        require_once PlaygroundDriver::TREE_DRIVER;
        $envelope = phpregex_playground_run(sys_get_temp_dir().'/phpregex-playground-no-such-request-'.bin2hex(random_bytes(4)).'.json');
        $this->assertSame(1, preg_match('/\A\x1e(.*)\x1e\z/s', $envelope, $m));
        $payload = json_decode($m[1], true, 512, \JSON_THROW_ON_ERROR);

        $this->assertIsArray($payload);
        $this->assertSame('The request is not a JSON object.', $payload['fatal']);
        $this->assertSame([], $payload['notices'], 'A warning the driver itself silenced is no notice.');
    }

    /**
     * A host may disable ini_set(): the check still answers, the engine
     * running with the JIT setting it has.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_the_check_answers_where_ini_set_is_disabled(string $driver, string $root): void
    {
        $payload = self::check($driver, $root.'/does-not-exist', '/(?<a>x)/', ['xz', 'q'], ['disable_functions=ini_set']);

        $this->assertNotNull($payload['checks'], (string) json_encode($payload));
        $this->assertSame(1, $payload['checks'][0]['matched']);
        $this->assertSame(0, $payload['checks'][1]['matched']);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_format_lays_out_at_the_width(string $driver, string $root): void
    {
        $payload = self::format($driver, $root, self::DATE, ['width' => 24]);

        $this->assertSame(3, $payload['protocol']);
        $this->assertNull($payload['error']);
        $this->assertNotNull($payload['format']);
        $this->assertSame(self::DATE_LAID_OUT, $payload['format']['pattern']);
        $this->assertTrue($payload['format']['changed']);
        $this->assertNull($payload['format']['refusal']);
        $this->assertIsFloat($payload['timing']['formatMs']);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_format_returns_a_fitting_pattern_unchanged(string $driver, string $root): void
    {
        $payload = self::format($driver, $root, '/a+/', ['width' => 80]);

        $this->assertNotNull($payload['format']);
        $this->assertSame('/a+/', $payload['format']['pattern']);
        $this->assertFalse($payload['format']['changed']);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_compact_writes_one_line(string $driver, string $root): void
    {
        $payload = self::format($driver, $root, self::DATE_LAID_OUT, ['compact' => true]);

        $this->assertNotNull($payload['format']);
        $this->assertSame(self::DATE, $payload['format']['pattern']);
        $this->assertTrue($payload['format']['changed']);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideLayoutPreservesTheLanguage(): iterable
    {
        yield 'the date' => ['pattern' => self::DATE, 'subjects' => ['2026-11', '1999-1', 'x']];
        yield 'e-mail addresses' => ['pattern' => '/[\w.+-]+@[\w-]+\.[\w.-]+/i', 'subjects' => ['Write to hello@php-regex.com or to noreply@example.org.', 'no address', '@']];
        yield 'catastrophic' => ['pattern' => self::CATASTROPHIC, 'subjects' => ['aaa', 'aab', '']];
        yield 'unicode' => ['pattern' => '/\p{Lu}\p{Ll}+/u', 'subjects' => ['Ünïcode Straße Ωmega', 'lower', '']];
        yield 'already x with a comment' => ['pattern' => "/ a # the letter\n b /x", 'subjects' => ['ab', 'a b', 'b']];
        yield 'a hash inside a class' => ['pattern' => '/[#]+x/', 'subjects' => ['##x', 'x', '#']];
        yield 'dollar end only' => ['pattern' => '/a$/D', 'subjects' => ["a\n", 'a', 'b']];
        yield 'a comment group' => ['pattern' => '/a(?#note)b/', 'subjects' => ['ab', 'a b']];
        yield 'a quoted run' => ['pattern' => '/\Q.*\E+x/', 'subjects' => ['.*x', 'ax', '.*.*x']];
    }

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideLayoutPreservesTheLanguage')]
    public function test_format_keeps_the_language(string $pattern, array $subjects): void
    {
        $bundle = PlaygroundDriver::extractBundle();
        $payload = self::format($bundle['driver'], $bundle['root'], $pattern, ['width' => 12]);

        $this->assertNull($payload['error'], (string) json_encode($payload));
        $this->assertNotNull($payload['format']);
        if (null !== $payload['format']['refusal']) {
            $this->assertSame($pattern, $payload['format']['pattern'], 'A refused pattern comes back as written.');

            return;
        }
        foreach ($subjects as $subject) {
            $before = preg_match_all($pattern, $subject, $expected, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);
            $after = preg_match_all($payload['format']['pattern'], $subject, $actual, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);
            $this->assertSame($before, $after, $pattern.' on '.json_encode($subject));
            $this->assertSame($expected, $actual, $pattern.' on '.json_encode($subject));
        }
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_format_reports_a_refusal_with_a_sentence(string $driver, string $root): void
    {
        // A quantifier spelled with spaces is a quantifier from PCRE2 10.43
        // on; under x the spaces would vanish and the pattern would change.
        $payload = self::format($driver, $root, '/a{ 1,2 }b/', ['width' => 4]);

        $this->assertNotNull($payload['format']);
        $this->assertSame('/a{ 1,2 }b/', $payload['format']['pattern']);
        $this->assertFalse($payload['format']['changed']);
        $this->assertNotNull($payload['format']['refusal']);
        $this->assertSame(FormatRefusal::SpacedQuantifier->value, $payload['format']['refusal']['code']);
        $this->assertNotSame('', $payload['format']['refusal']['message']);
    }

    #[Test]
    public function test_every_refusal_has_a_sentence(): void
    {
        $source = (string) file_get_contents(PlaygroundDriver::TREE_DRIVER);

        foreach (FormatRefusal::cases() as $case) {
            $this->assertStringContainsString("'".$case->value."' =>", $source, 'The driver has no sentence for the refusal '.$case->name.'.');
        }
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_format_refuses_an_unparsable_pattern_and_a_bad_width(string $driver, string $root): void
    {
        $broken = self::format($driver, $root, '/(a/', []);
        $this->assertNull($broken['format']);
        $this->assertNotNull($broken['error']);
        $this->assertSame('parse', $broken['error']['source']);
        $this->assertSame(2, $broken['error']['position']);

        $width = self::format($driver, $root, '/a/', ['width' => 0]);
        $this->assertNull($width['format']);
        $this->assertNotNull($width['error']);
        $this->assertSame('format', $width['error']['source']);
        $this->assertStringContainsString('width', $width['error']['message']);
    }

    // --- redos ---------------------------------------------------------------

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_redos_theoretical_carries_the_verdict_the_witness_and_the_attack(string $driver, string $root): void
    {
        $payload = self::redos($driver, $root, self::CATASTROPHIC);

        $this->assertSame(3, $payload['protocol']);
        $this->assertNull($payload['error']);
        $redos = $payload['redos'];
        $this->assertNotNull($redos);
        $this->assertSame('critical', $redos['severity']);
        $this->assertSame('exponential', $redos['complexity']);
        $this->assertSame('theoretical', $redos['mode']);
        $this->assertFalse($redos['confirmed']);
        $this->assertSame([[1, 6, 'critical', '(a+)+']], array_map(static fn (array $h): array => [$h['start'], $h['end'], $h['severity'], $h['pattern']], $redos['hotspots']));
        $this->assertSame(['prefix' => '', 'pump' => 'a', 'suffix' => '!', 'call' => 'with_matches', 'min_repetitions' => 0, 'min_repetitions_under_jit' => self::runsTheJit() ? 0 : null], $redos['witness']);
        $this->assertFalse($redos['linear']);
        $this->assertSame(str_repeat('a', 30).'!', $redos['attack'], 'The attack string is the witness built raw, never re-assembled from the escaped spelling.');
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_redos_confirmed_replays_under_the_library_caps(string $driver, string $root): void
    {
        $payload = self::redos($driver, $root, self::CATASTROPHIC, ['mode' => 'confirmed']);

        $redos = $payload['redos'];
        $this->assertNotNull($redos);
        $this->assertSame('confirmed', $redos['mode']);
        $this->assertTrue($redos['confirmed']);
        $this->assertNotNull($redos['confirmation']);
        $this->assertSame('backtrack_limit', $redos['confirmation']['evidence']);
        $this->assertSame(100_000, $redos['confirmation']['backtrack_limit']);
        $this->assertNull($redos['replay_error']);
        $this->assertSame(str_repeat('a', 16).'!', $redos['attack'], 'The attack string is the sample that tripped the limit, 17 bytes.');
    }

    /**
     * What the page writes beside the degree and the witness: whether the
     * attempt may cost more, and the least repetitions the attack costs
     * something from.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_redos_carries_what_the_degree_leaves_open_and_the_least_repetitions(string $driver, string $root): void
    {
        // On a run of each letter the steps grow as n^3, about eight times
        // as many on twice the runs: past the n^2 of a run of the first one.
        $steps = static fn (int $run): int => PcreAttemptSteps::steps('/(*NO_JIT)(*NO_AUTO_POSSESS)^a*a*bc*c*$/', str_repeat('a', $run).'b'.str_repeat('c', $run).'!');
        $this->assertGreaterThan(6 * $steps(20), $steps(40));
        $chain = self::redos($driver, $root, '/^a*a*bc*c*$/')['redos'];
        $this->assertNotNull($chain);
        $this->assertSame(2, $chain['degree']);
        $this->assertTrue($chain['lower_bound']);
        $this->assertSame(0, $chain['witness']['min_repetitions'] ?? null);

        // PCRE2 rejects 4,998 bytes at once, for the "b" they lack, and
        // gives up on 5,000.
        $this->assertSame(0, preg_match('/(*NO_JIT)^(?:a|[^b])+b/', str_repeat('aa', 2_499)));
        $this->assertFalse(preg_match('/(*NO_JIT)^(?:a|[^b])+b/', str_repeat('aa', 2_500)));
        $loop = self::redos($driver, $root, '/^(?:a|[^b])+b/')['redos'];
        $this->assertNotNull($loop);
        $this->assertFalse($loop['lower_bound']);
        $this->assertSame(2_500, $loop['witness']['min_repetitions'] ?? null);
    }

    /**
     * The page writes from which n the attack costs in the words of the
     * library: 2,500 pairs of "a" for a loop that never ends, and nothing
     * where the first ones cost, or where no attack is known.
     */
    #[Test]
    public function test_redos_says_from_which_n_the_attack_costs(): void
    {
        $this->assertSame(0, preg_match('/(*NO_JIT)^(?:a|[^b])+b/', str_repeat('aa', 2_499)));
        $this->assertFalse(@preg_match('/(*NO_JIT)^(?:a|[^b])+b/', str_repeat('aa', 2_500)));
        $this->assertFalse(@preg_match('/(*NO_JIT)(*NO_AUTO_POSSESS)'.substr(self::CATASTROPHIC, 1), str_repeat('a', 30).'!'));

        $said = static fn (string $pattern): ?string => self::redos(PlaygroundDriver::TREE_DRIVER, PlaygroundDriver::SRC, $pattern)['redos']['least'] ?? null;

        $this->assertStringStartsWith(', n >= 2500 ', (string) $said('/^(?:a|[^b])+b/'));
        $this->assertSame('', $said(self::CATASTROPHIC));
        $this->assertNull($said('/^\d+$/'));
    }

    /**
     * @return iterable<string, array{pattern: string, severity: string, linear: bool, witness: bool}>
     */
    public static function provideVerdicts(): iterable
    {
        yield 'digits' => ['pattern' => '/^\d+$/', 'severity' => 'safe', 'linear' => true, 'witness' => false];
        yield 'the date' => ['pattern' => '/^(?<year>\d{4})-(?<month>\d{2})-(?<day>\d{2})$/m', 'severity' => 'safe', 'linear' => true, 'witness' => false];
        yield 'e-mail: linear attempt, costly search' => ['pattern' => '/[\w.+-]+@[\w-]+\.[\w.-]+/i', 'severity' => 'safe', 'linear' => false, 'witness' => false];
        yield 'linear attempt, search not read' => ['pattern' => '/(?! +)[^x]/', 'severity' => 'safe', 'linear' => false, 'witness' => false];
        yield 'unicode' => ['pattern' => '/\p{Lu}\p{Ll}+/u', 'severity' => 'safe', 'linear' => true, 'witness' => false];
        yield 'catastrophic' => ['pattern' => self::CATASTROPHIC, 'severity' => 'critical', 'linear' => false, 'witness' => true];
    }

    #[Test]
    #[DataProvider('provideVerdicts')]
    public function test_redos_verdicts_on_the_try_row(string $pattern, string $severity, bool $linear, bool $witness): void
    {
        $bundle = PlaygroundDriver::extractBundle();
        $payload = self::redos($bundle['driver'], $bundle['root'], $pattern);

        $this->assertNotNull($payload['redos']);
        $this->assertSame($severity, $payload['redos']['severity']);
        $this->assertSame($linear, $payload['redos']['linear'], 'linear = a linear attempt and a search read and found linear, the regex-phpunit rule.');
        $this->assertSame($witness, null !== $payload['redos']['witness']);
        $this->assertSame($witness, null !== $payload['redos']['attack']);
    }

    /**
     * The rule of regex-phpunit's assertPatternIsLinear(): one attempt proven
     * linear and no quadratic unanchored search. preg_match() stops at the
     * first empty match of "/(?:a+\d)?/", whose cost is the one of the
     * functions that look for every match: linear. "/\s+$/" retries an
     * attempt that reads the rest of a run of spaces: not linear. Nor is
     * "/(?! +)[^x]/", whose search the analysis could not read: no witness
     * found is no search proven linear. The assertion itself says so here,
     * on each of the three.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_the_linear_verdict_is_the_one_of_the_assertion(string $driver, string $root): void
    {
        $this->assertSame(1, preg_match('/(?:a+\d)?/', str_repeat('a', 100).'!', $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame(['', 0], $matches[0]);

        $this->assertTrue(self::redos($driver, $root, '/(?:a+\d)?/')['redos']['linear'] ?? null);
        $this->assertFalse(self::redos($driver, $root, '/\s+$/')['redos']['linear'] ?? null);
        $this->assertFalse(self::redos($driver, $root, '/(?! +)[^x]/')['redos']['linear'] ?? null);

        $this->assertNull(self::linearAssertionFailure('/(?:a+\d)?/'));
        $this->assertStringContainsString('proven unsafe: quadratic unanchored search', (string) self::linearAssertionFailure('/\s+$/'));
        $this->assertStringContainsString('could not analyze: unanchored search not read exactly', (string) self::linearAssertionFailure('/(?! +)[^x]/'));
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_the_attack_string_exhausts_the_engine_without_jit(string $driver, string $root): void
    {
        $attack = self::redos($driver, $root, self::CATASTROPHIC)['redos']['attack'] ?? null;
        $this->assertIsString($attack);

        $matched = PlaygroundDriver::match($driver, $root, self::CATASTROPHIC, $attack, ['pcre.jit=0']);
        $this->assertNotNull($matched['matches']);
        $this->assertSame('Backtrack limit exhausted', $matched['matches']['error']);

        $short = PlaygroundDriver::match($driver, $root, self::CATASTROPHIC, str_repeat('a', 15).'!', ['pcre.jit=0']);
        $this->assertNotNull($short['matches']);
        $this->assertSame('No error', $short['matches']['error']);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_redos_on_an_unparsable_pattern_is_the_library_own_verdict(string $driver, string $root): void
    {
        $payload = self::redos($driver, $root, '/(a/');

        $this->assertNull($payload['error']);
        $this->assertNotNull($payload['redos']);
        $this->assertSame('unknown', $payload['redos']['severity']);
        $this->assertIsString($payload['redos']['error']);
        $this->assertSame([], $payload['redos']['hotspots']);
        $this->assertNull($payload['redos']['attack']);
    }

    // --- transpile -----------------------------------------------------------

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_transpile_to_each_target(string $driver, string $root): void
    {
        $js = self::transpile($driver, $root, '/^a$/m', 'js');
        $this->assertSame(3, $js['protocol']);
        $this->assertNull($js['refusal']);
        $this->assertNotNull($js['transpile']);
        $this->assertSame('javascript', $js['transpile']['dialect']);
        $this->assertSame('(?:^|(?<=\n)(?!$))a(?=\n|$)', $js['transpile']['pattern']);
        $this->assertSame('/(?:^|(?<=\n)(?!$))a(?=\n|$)/', $js['transpile']['literal']);
        $this->assertSame([], $js['transpile']['warnings']);
        $this->assertCount(1, $js['transpile']['notes']);
        $this->assertStringStartsWith('Applied /m', $js['transpile']['notes'][0]);

        $html = self::transpile($driver, $root, '/^[a-z]+$/i', 'html');
        $this->assertNotNull($html['transpile']);
        $this->assertSame('^[a-zA-Z]+$', $html['transpile']['pattern']);
        $this->assertSame('v', $html['transpile']['flags']);

        $python = self::transpile($driver, $root, '/(?>a+)b/', 'python', ['pythonVersion' => '3.11']);
        $this->assertNotNull($python['transpile']);
        $this->assertSame("r'(?a)(?>a+)b'", $python['transpile']['literal']);
        $this->assertStringContainsString('re.ASCII', (string) $python['transpile']['notes'][0]);

        $go = self::transpile($driver, $root, '/^a$/m', 'go');
        $this->assertNull($go['refusal']);
        $this->assertNotNull($go['transpile']);
        $this->assertSame('go', $go['transpile']['dialect']);
        $this->assertSame('`(?m)^a$`', $go['transpile']['literal']);
        $this->assertSame('regexp.MustCompile(`(?m)^a$`)', $go['transpile']['constructor']);
        $this->assertSame([], $go['transpile']['warnings']);

        // PCRE: preg_match('/^\d+$/', "12\n") is 1, under D it is 0, and
        // \d without u leaves U+0663 out.
        $rust = self::transpile($driver, $root, '/^\d+$/', 'rust');
        $this->assertNull($rust['refusal']);
        $this->assertNotNull($rust['transpile']);
        $this->assertSame('rust', $rust['transpile']['dialect']);
        $this->assertSame('r"^[0-9]+$"', $rust['transpile']['literal']);
        $this->assertSame('Regex::new(r"^[0-9]+$").unwrap()', $rust['transpile']['constructor']);
        $this->assertCount(1, $rust['transpile']['warnings']);
        $this->assertStringContainsString('Add D', $rust['transpile']['warnings'][0]);
        // No release named is regex 1.9, whose late start of a match is told.
        $this->assertCount(2, $rust['transpile']['notes']);
        $this->assertStringStartsWith('Wrote \d, \w, \s and \b for ASCII', $rust['transpile']['notes'][0]);
        $this->assertStringStartsWith('Before 1.13.1 the regex crate may report a match that starts too late', $rust['transpile']['notes'][1]);

        $newest = self::transpile($driver, $root, '/^\d+$/', 'rust', ['rustRegexVersion' => '1.13.2']);
        $this->assertNotNull($newest['transpile']);
        $this->assertSame('r"^[0-9]+$"', $newest['transpile']['literal']);
        $this->assertCount(1, $newest['transpile']['notes']);
        $this->assertStringStartsWith('Wrote \d, \w, \s and \b for ASCII', $newest['transpile']['notes'][0]);
    }

    /**
     * The release of the regex crate the page asks for decides what is
     * written around and what is carried, over the library in the tree
     * and over the bundle the page ships.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_transpile_writes_for_the_rust_regex_release_asked_for(string $driver, string $root): void
    {
        // Oracle: the first alternative gives its last "b" back, and "[[:<:]]" is the start of a word.
        $this->assertSame(1, preg_match('/ab*b|ab*c/', 'abbc', $match));
        $this->assertSame('abb', $match[0]);
        $this->assertSame([1, 0], [preg_match('/[[:<:]]a/', 'b a'), preg_match('/[[:<:]]a/', 'ba')]);

        foreach (['', '1.9', '1.13'] as $version) {
            $older = self::transpile($driver, $root, '/ab*b|ab*c/', 'rust', ['rustRegexVersion' => $version]);
            $this->assertNotNull($older['transpile'], $version);
            $this->assertSame('a(?:b+)?b|ab*c', $older['transpile']['pattern'], $version);
            $this->assertStringStartsWith('Wrote "b*" at offset 1 as "(?:b+)?"', $older['transpile']['notes'][0], $version);
        }

        $newest = self::transpile($driver, $root, '/ab*b|ab*c/', 'rust', ['rustRegexVersion' => '1.13.2']);
        $this->assertNotNull($newest['transpile']);
        $this->assertSame('ab*b|ab*c', $newest['transpile']['pattern']);
        $this->assertSame([], $newest['transpile']['notes']);

        $refused = self::transpile($driver, $root, '/[[:<:]]a/', 'rust', ['rustRegexVersion' => '1.9']);
        $this->assertNull($refused['transpile']);
        $this->assertSame(['message' => 'The start of a word is "\b{start}" in Rust regex from 1.10, and has no spelling before: write the pattern for regex 1.10 or later.'], $refused['refusal']);

        $carried = self::transpile($driver, $root, '/[[:<:]]a/', 'rust', ['rustRegexVersion' => '1.10']);
        $this->assertNotNull($carried['transpile']);
        $this->assertSame('(?-u:\b{start})a', $carried['transpile']['pattern']);

        // The release is Rust's: another dialect is written as without it.
        $python = self::transpile($driver, $root, '/ab*b|ab*c/', 'python', ['rustRegexVersion' => '1.9']);
        $this->assertNotNull($python['transpile']);
        $this->assertSame('ab*b|ab*c', $python['transpile']['pattern']);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_transpile_refuses_a_bad_rust_regex_version(string $driver, string $root): void
    {
        foreach (['latest', '1.8', '2.0', '1.09'] as $version) {
            $answer = self::transpile($driver, $root, '/a/', 'rust', ['rustRegexVersion' => $version]);

            $this->assertNull($answer['transpile'], $version);
            $this->assertNull($answer['refusal'], $version);
            $this->assertNotNull($answer['error'], $version);
            $this->assertSame('transpile', $answer['error']['source'], $version);
            $this->assertSame('"rustRegexVersion" must be a release of the regex crate from 1.9 on, as "1.10" or "1.13.2", "'.$version.'" given.', $answer['error']['message'], $version);
        }

        // Both releases travel in one request: the Python one is still read.
        $both = self::transpile($driver, $root, '/(?>a+)b/', 'python', ['pythonVersion' => '3.11', 'rustRegexVersion' => '1.13.2']);
        $this->assertNotNull($both['transpile']);
        $this->assertSame("r'(?a)(?>a+)b'", $both['transpile']['literal']);
    }

    /**
     * The Translate tab offers the releases of the regex crate beside
     * Rust, as it offers Python's beside Python: each one the transpiler
     * takes, the newest chosen, which shows the pattern with nothing
     * written around.
     */
    #[Test]
    public function test_the_translate_tab_offers_the_rust_regex_releases(): void
    {
        $script = (string) file_get_contents(self::SCRIPT);

        $this->assertSame(1, preg_match('/var RUST_REGEX_VERSIONS = \[([^\]]*)\];/', $script, $list), 'The script names the releases in one list.');
        $releases = array_map(static fn (string $release): string => trim($release, " '"), explode(',', $list[1]));
        $this->assertSame(['1.9', '1.10', '1.11', '1.12', '1.13', '1.13.2'], $releases);
        foreach ($releases as $release) {
            $this->assertSame($release, (new TranspileOptions(rustRegexVersion: $release))->rustRegexVersion);
        }

        $this->assertStringContainsString("transpile: { target: 'js', pythonVersion: '3.11', rustRegexVersion: '1.13.2' },", $script, 'The newest release is the one chosen.');
        $this->assertStringContainsString("request.rustRegexVersion = toolSettings.transpile.target === 'rust' ? toolSettings.transpile.rustRegexVersion : '';", $script, 'The release travels with a Rust request alone.');
        $this->assertStringContainsString("'pythonVersion', 'rustRegexVersion',", $script, 'Another release is another request.');
        $this->assertStringContainsString("rust: { label: 'Rust regex', setting: 'rustRegexVersion', versions: RUST_REGEX_VERSIONS, id: 'pg-transpile-rust' },", $script, 'The list stands beside Rust, labelled.');

        $worker = (string) file_get_contents(PlaygroundDriver::ROOT.'/docs/assets/js/run-worker.js');
        $this->assertStringContainsString('pythonVersion: message.pythonVersion, rustRegexVersion: message.rustRegexVersion', $worker, 'The worker hands the release to the driver.');
    }

    /**
     * The Translate tab offers every dialect the transpiler writes, each
     * once and in the order of the cases, under the name the transpile
     * commands print after "Dialect:".
     */
    #[Test]
    public function test_the_translate_tab_offers_every_dialect_under_its_console_name(): void
    {
        $offered = [];
        foreach (self::offeredDialects() as $value => $label) {
            $dialect = Dialect::fromName($value);
            $this->assertSame($dialect->label(), $label, 'The tab names '.$value.' as the transpile commands do.');
            $offered[] = $dialect;
        }

        $this->assertSame(Dialect::cases(), $offered);
    }

    /**
     * Every dialect the tab offers is one the driver translates to, over
     * the library in the tree and over the bundle the page ships.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_the_driver_translates_to_every_dialect_the_tab_offers(string $driver, string $root): void
    {
        foreach (array_keys(self::offeredDialects()) as $value) {
            $answer = self::transpile($driver, $root, '/a+/', $value);

            $this->assertNull($answer['refusal'], $value.' is refused: '.($answer['refusal']['message'] ?? ''));
            $this->assertNotNull($answer['transpile']);
            $this->assertSame(Dialect::fromName($value)->value, $answer['transpile']['dialect']);
        }
    }

    /**
     * Under PHP 8.0 the worker names the engine to judge for under "target":
     * the dialect travels under its own key, so the two never collide.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_transpile_keeps_its_dialect_beside_an_engine_target(string $driver, string $root): void
    {
        $this->assertSame(2, preg_match_all('/^a$/m', "a\na\n"));

        $answer = PlaygroundDriver::tool($driver, $root, 'transpile', '/^a$/m', ['dialect' => 'js'], ['php' => '8.0.30', 'pcre' => '10.35']);

        $this->assertNull($answer['refusal']);
        $this->assertIsArray($answer['transpile']);
        $this->assertSame('/(?:^|(?<=\n)(?!$))a(?=\n|$)/', $answer['transpile']['literal']);
        $this->assertSame('javascript', $answer['transpile']['dialect']);
    }

    /**
     * @return iterable<string, array{pattern: string, dialect: string, fields: array<string, string>, message: string}>
     */
    public static function provideRefusals(): iterable
    {
        yield 'a recursion to JavaScript' => ['pattern' => '/a(?R)?b/', 'dialect' => 'js', 'fields' => [], 'message' => 'Subroutine calls are not supported in JavaScript.'];
        yield 'a verb to JavaScript' => ['pattern' => '/a(*SKIP)b/', 'dialect' => 'js', 'fields' => [], 'message' => 'PCRE verbs are not supported in JavaScript.'];
        yield 'a grapheme to JavaScript' => ['pattern' => '/(?<=a)b\X/', 'dialect' => 'js', 'fields' => [], 'message' => 'Unsupported character type in JavaScript: \X.'];
        yield 'a verb to Python 3.10' => ['pattern' => '/a(*SKIP)b/', 'dialect' => 'python', 'fields' => ['pythonVersion' => '3.10'], 'message' => 'PCRE verbs are not supported in Python re.'];
        yield 'a negative lookbehind to Go' => ['pattern' => '/(?<!a)b/', 'dialect' => 'go', 'fields' => [], 'message' => 'Lookbehinds are not supported in Go regexp, which matches in linear time and never looks around.'];
        yield 'a negative lookahead to Rust' => ['pattern' => '/a(?!b)/', 'dialect' => 'rust', 'fields' => [], 'message' => 'Lookaheads are not supported in Rust regex, which matches in linear time and never looks around.'];
        yield 'an unknown dialect' => ['pattern' => '/a/', 'dialect' => 'ruby', 'fields' => [], 'message' => 'Unknown transpile dialect: ruby. Expected one of: javascript, js, html_pattern, html-pattern, html, python, py, go, golang, rust, rs.'];
    }

    /**
     * @param array<string, string> $fields
     */
    #[Test]
    #[DataProvider('provideRefusals')]
    public function test_transpile_reports_a_refusal_verbatim(string $pattern, string $dialect, array $fields, string $message): void
    {
        $this->assertSame([], preg_grep($pattern, []), 'Oracle: PCRE2 reads '.$pattern.'.');

        $bundle = PlaygroundDriver::extractBundle();
        $payload = self::transpile($bundle['driver'], $bundle['root'], $pattern, $dialect, $fields);

        $this->assertNull($payload['error']);
        $this->assertNull($payload['transpile']);
        $this->assertSame(['message' => $message], $payload['refusal']);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_transpile_refuses_an_unparsable_pattern_and_a_bad_python_version(string $driver, string $root): void
    {
        $broken = self::transpile($driver, $root, '/(a/', 'js');
        $this->assertNull($broken['transpile']);
        $this->assertNotNull($broken['error']);
        $this->assertSame('parse', $broken['error']['source']);

        $version = self::transpile($driver, $root, '/a/', 'python', ['pythonVersion' => 'latest']);
        $this->assertNull($version['transpile']);
        $this->assertNotNull($version['error']);
        $this->assertSame('transpile', $version['error']['source']);
        $this->assertStringContainsString('pythonVersion', $version['error']['message']);
    }

    // --- samples -------------------------------------------------------------

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideTryRow(): iterable
    {
        yield 'the date' => ['pattern' => '/^(?<year>\d{4})-(?<month>\d{2})-(?<day>\d{2})$/m'];
        yield 'e-mail' => ['pattern' => '/[\w.+-]+@[\w-]+\.[\w.-]+/i'];
        yield 'catastrophic' => ['pattern' => self::CATASTROPHIC];
        yield 'unicode' => ['pattern' => '/\p{Lu}\p{Ll}+/u'];
    }

    #[Test]
    #[DataProvider('provideTryRow')]
    public function test_samples_are_checked_by_the_engine(string $pattern): void
    {
        $bundle = PlaygroundDriver::extractBundle();
        $payload = self::samples($bundle['driver'], $bundle['root'], $pattern);

        $this->assertSame(3, $payload['protocol']);
        $this->assertNull($payload['error']);
        $samples = $payload['samples'];
        $this->assertNotNull($samples);
        $this->assertNotSame([], $samples['matching']);
        $this->assertNotSame([], $samples['nonMatching']);
        $this->assertLessThanOrEqual(3, \count($samples['matching']));
        $this->assertLessThanOrEqual(3, \count($samples['nonMatching']));
        $this->assertSame($samples['matching'], array_values(array_unique($samples['matching'])));
        $this->assertIsInt($samples['seed']);
        $this->assertSame(0, $samples['dropped'], 'Both generators check their strings against the engine already.');
        ini_set('pcre.jit', '0');

        try {
            foreach ($samples['matching'] as $sample) {
                $this->assertSame(1, preg_match($pattern, $sample), json_encode($sample).' was said to match.');
            }
            foreach ($samples['nonMatching'] as $sample) {
                $this->assertSame(0, preg_match($pattern, $sample), json_encode($sample).' was said not to match.');
                $this->assertSame(0, preg_match('/[\x00-\x08\x0B-\x1F]/', $sample), 'A control byte makes no chip.');
            }
        } finally {
            ini_restore('pcre.jit');
        }
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_samples_and_the_attack_are_text_the_page_can_carry(string $driver, string $root): void
    {
        // A byte-mode pattern draws bytes; a page carrying UTF-16 text could
        // not send them back as they are, so none becomes a chip.
        $samples = self::samples($driver, $root, '/[\x80-\xff]+x/')['samples'];
        $this->assertNotNull($samples);
        foreach (array_merge($samples['matching'], $samples['nonMatching']) as $sample) {
            $this->assertTrue(mb_check_encoding($sample, 'UTF-8'), bin2hex($sample).' is not text.');
        }
        foreach ($samples['matching'] as $sample) {
            $this->assertSame(1, preg_match('/[\x80-\xff]+x/', $sample), 'A kept sample is one the engine matches, as a valid UTF-8 sequence of bytes above 0x7F can be.');
        }

        $attack = self::redos($driver, $root, '/^([\x80-\xff]+)+$/')['redos']['attack'] ?? null;
        $this->assertTrue(null === $attack || mb_check_encoding($attack, 'UTF-8'), 'An attack string of raw bytes is withheld, never substituted.');
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_samples_longer_than_a_subject_can_be_are_not_kept(string $driver, string $root): void
    {
        // A quantifier may draw a string longer than the subject cap: such a
        // sample would be cut before the match tab, the check and the export
        // could read it, so it is not a chip.
        $payload = self::samples($driver, $root, '/a{20000}/');
        $this->assertNotNull($payload['samples'], (string) json_encode($payload));
        foreach (array_merge($payload['samples']['matching'], $payload['samples']['nonMatching']) as $sample) {
            $this->assertLessThanOrEqual(10000, \strlen($sample), 'A sample is a subject the other tools can take as it is.');
        }
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_samples_are_stable_for_a_pattern(string $driver, string $root): void
    {
        $first = self::samples($driver, $root, self::DATE);
        $second = self::samples($driver, $root, self::DATE);

        $this->assertSame($first['samples'], $second['samples']);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_samples_for_a_pattern_that_matches_nothing(string $driver, string $root): void
    {
        $payload = self::samples($driver, $root, '/(?!)/');

        $this->assertNull($payload['error']);
        $this->assertNotNull($payload['samples']);
        $this->assertSame([], $payload['samples']['matching']);
        $this->assertSame([''], $payload['samples']['nonMatching'], 'The empty string is a chip; the NUL byte is not.');
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_samples_refuse_an_unparsable_pattern(string $driver, string $root): void
    {
        $payload = self::samples($driver, $root, '/(a/');

        $this->assertNull($payload['samples']);
        $this->assertNotNull($payload['error']);
        $this->assertSame('parse', $payload['error']['source']);
    }

    // --- check ---------------------------------------------------------------

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_check_is_the_engine_alone_without_jit(string $driver, string $root): void
    {
        $payload = self::check($driver, $root.'/does-not-exist', '/(?<a>x)(y)?(z)/', ['xz', 'q', str_repeat('a', 30)]);

        $this->assertSame(3, $payload['protocol']);
        $this->assertSame(\PHP_VERSION, $payload['engine']['php']);
        $this->assertCount(3, $payload['checks']);
        $this->assertSame(['matched' => 1, 'error' => null, 'groups' => ['0' => ['xz', 0], 'a' => ['x', 0], '1' => ['x', 0], '2' => null, '3' => ['z', 1]]], $payload['checks'][0]);
        $this->assertSame(['matched' => 0, 'error' => null, 'groups' => null], $payload['checks'][1]);

        $hostile = self::check($driver, $root.'/does-not-exist', self::CATASTROPHIC, [str_repeat('a', 30).'!'], ['pcre.jit=1']);
        $this->assertSame(['matched' => null, 'error' => 'Backtrack limit exhausted', 'groups' => null], $hostile['checks'][0], 'The check runs the engine without its JIT whatever the ini says: the exported test will.');

        $broken = self::check($driver, $root.'/does-not-exist', '/(/', ['a']);
        $this->assertNull($broken['checks'][0]['matched']);
        $this->assertStringStartsWith('Compilation failed', (string) $broken['checks'][0]['error']);
    }

    /**
     * The mark a match leaves is a string under "MARK", no group: the check
     * leaves it out of the groups rather than answer a group that did not
     * take part. Beside a group named MARK, PHP 8.5 writes the group's pair
     * under the name too, and the check keeps that pair.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_check_leaves_the_mark_out_of_the_groups(string $driver, string $root): void
    {
        $this->assertSame(1, preg_match('/(a)(*MARK:z)b/', 'ab', $engine, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL));
        $this->assertSame([0 => ['ab', 0], 1 => ['a', 0], 'MARK' => 'z'], $engine);

        $payload = self::check($driver, $root.'/does-not-exist', '/(a)(*MARK:z)b/', ['ab']);
        $this->assertSame([], $payload['notices'], 'A mark is no pair, and PHP 8.5 warns on reading one as a pair.');
        $this->assertSame(['matched' => 1, 'error' => null, 'groups' => ['0' => ['ab', 0], '1' => ['a', 0]]], $payload['checks'][0]);

        $this->assertSame(1, preg_match('/(?<MARK>a)(*MARK:z)b/', 'ab', $named, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL));
        $this->assertSame('z', $named['MARK']);
        $this->assertSame(['a', 0], $named[1]);

        $beside = self::check($driver, $root.'/does-not-exist', '/(?<MARK>a)(*MARK:z)b/', ['ab']);
        $this->assertSame([], $beside['notices']);
        $groups = $beside['checks'][0]['groups'];
        $this->assertIsArray($groups);
        $this->assertSame(['a', 0], $groups['1']);
        $this->assertSame([], array_diff_key($groups, ['0' => true, '1' => true, 'MARK' => true]));
        $this->assertContains(array_intersect_key($groups, ['MARK' => true]), [[], ['MARK' => ['a', 0]]], 'Under the name, nothing, or the group\'s own pair.');
    }

    // --- export --------------------------------------------------------------

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_asserts_what_the_engine_answered(string $driver, string $root): void
    {
        $payload = self::export($driver, $root, '/(?<alpha>a+)(b+)?(?<gamma>c)/', ['aac', 'xyz']);

        $this->assertSame(3, $payload['protocol']);
        $this->assertNull($payload['error']);
        $export = $payload['export'];
        $this->assertNotNull($export);
        $this->assertSame(3, $export['assertions'], 'One per subject, plus the compile assertion.');
        $this->assertSame(0, $export['refused']);
        $this->assertIsBool($export['linear']);
        $method = $export['method'];
        $this->assertStringContainsString("'alpha' => ['aa', 0]", $method, 'A named group is asserted by name.');
        $this->assertStringContainsString('2 => false', $method, 'A group that did not participate is asserted as false.');
        $this->assertStringContainsString("'gamma' => ['c', 2]", $method);
        $this->assertStringNotContainsString('0 =>', $method, 'Group 0 is the match itself.');
        $this->assertStringContainsString("'subject' => 'xyz', 'matches' => false", $method);
        $this->assertStringContainsString('assertPatternDoesNotMatch', $method);
        $this->assertStringContainsString('assertPatternCompiles', $method);
        $this->assertStringContainsString('#[DataProvider(', $method);
        $this->assertStringContainsString('use PHPRegex\PHPUnit\RegexAssertions;', $export['class']);
        $this->assertStringContainsString('final class PatternTest extends TestCase', $export['class']);
        $this->assertStringContainsString($method, $export['class'], 'The class wraps the very same body.');
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_asserts_linear_only_when_proven(string $driver, string $root): void
    {
        $this->assertStringNotContainsString('assertPatternIsLinear', self::export($driver, $root, self::CATASTROPHIC, ['aaa'])['export']['method'] ?? '');
        $this->assertStringNotContainsString('assertPatternIsLinear', self::export($driver, $root, '/[\w.+-]+@[\w-]+\.[\w.-]+/i', ['a@b.c'])['export']['method'] ?? '', 'A linear attempt with a costly search is not "linear" to regex-phpunit.');
        $this->assertStringContainsString('assertPatternIsLinear', self::export($driver, $root, '/^\d+$/', ['42'])['export']['method'] ?? '');
    }

    /**
     * The test the page writes is one that passes: it asserts linear time
     * exactly where assertPatternIsLinear() holds, and never on a search
     * the analysis could not read, as the one of "/(?! +)[^x]/" is.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_asserts_linear_only_where_the_assertion_passes(string $driver, string $root): void
    {
        $unread = self::export($driver, $root, '/(?! +)[^x]/', [' y'])['export'];
        $this->assertNotNull($unread);
        $this->assertFalse($unread['linear']);
        $this->assertStringNotContainsString('assertPatternIsLinear', $unread['method']);
        $this->assertStringContainsString('could not analyze: unanchored search not read exactly', (string) self::linearAssertionFailure('/(?! +)[^x]/'));

        foreach ([self::CATASTROPHIC => 'aaa', '/[\w.+-]+@[\w-]+\.[\w.-]+/i' => 'a@b.c', '/^\d+$/' => '42', '/(?:a+\d)?/' => 'a1', '/\s+$/' => 'a '] as $pattern => $subject) {
            $export = self::export($driver, $root, $pattern, [$subject])['export'];
            $this->assertNotNull($export);
            $passes = null === self::linearAssertionFailure($pattern);
            $this->assertSame($passes, $export['linear'], $pattern);
            $this->assertSame($passes, str_contains($export['method'], 'self::assertPatternIsLinear(self::PATTERN);'), $pattern);
        }
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    #[RequiresPhp('>= 8.2.0')]
    public function test_export_under_n_asserts_by_name_only(string $driver, string $root): void
    {
        $method = self::export($driver, $root, '/(?<a>x)(y)?(z)/n', ['xz'])['export']['method'] ?? '';

        $this->assertStringContainsString("'a' => ['x', 0]", $method);
        $this->assertStringNotContainsString('1 =>', $method, 'Under n, the number is the renumbered name: asserted by name alone.');
        $this->assertStringNotContainsString('2 =>', $method);
        $this->assertStringNotContainsString('3 =>', $method, 'Under n, an unnamed group does not capture.');
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_under_j_asserts_duplicates_by_number(string $driver, string $root): void
    {
        $method = self::export($driver, $root, '/(?J)(?<n>a)|(?<n>b)/', ['b'])['export']['method'] ?? '';

        $this->assertStringNotContainsString("'n' =>", $method, 'A name owning two numbers is never asserted by name.');
        $this->assertStringContainsString('1 => false', $method);
        $this->assertStringContainsString("2 => ['b', 0]", $method);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_comments_a_subject_the_engine_refuses(string $driver, string $root): void
    {
        // The refused subject holds a line break and a PHP close tag: raw,
        // either would end the comment it is written in.
        $refused = str_repeat('a', 30)."!\n?> and more";
        $payload = self::export($driver, $root, self::CATASTROPHIC, ['aaa', $refused]);

        $export = $payload['export'];
        $this->assertNotNull($export);
        $this->assertSame(1, $export['refused']);
        $this->assertSame(2, $export['assertions']);
        $this->assertStringContainsString("// '".str_repeat('a', 30)."!\\n?\\> and more': the engine answered \"Backtrack limit exhausted\"; nothing to assert", $export['method']);
        $this->assertStringNotContainsString("\n?>", $export['class']);

        // The class still parses: php -l on what the page would copy.
        $file = tempnam(sys_get_temp_dir(), 'phpregex-export-').'.php';
        file_put_contents($file, $export['class']);

        try {
            exec(escapeshellarg(\PHP_BINARY).' -d auto_prepend_file= -l '.escapeshellarg($file).' 2>&1', $lines, $exit);
            $this->assertSame(0, $exit, implode("\n", $lines));
        } finally {
            unlink($file);
        }
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_spells_a_capture_that_is_not_text_as_bytes(string $driver, string $root): void
    {
        // Without u, a group may take part of a character: the engine
        // captures the byte, the page carries text, so the export spells
        // the bytes in ASCII, and the pasted test asserts what preg_match()
        // writes rather than a replacement character.
        $method = self::export($driver, $root, '/(.)/', ["\u{e9}"])['export']['method'] ?? '';

        $this->assertStringContainsString('1 => ["\\xC3", 0]', $method);
        $this->assertStringNotContainsString("\u{FFFD}", $method);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_spells_the_bytes_of_a_capture_handed_over(string $driver, string $root): void
    {
        // The check that matched on the engine the page shows went through
        // JSON: the capture carries its bytes beside its text, and the
        // export reads them.
        $checks = self::check($driver, $root, '/(.)/', ["\u{e9}"])['checks'];
        $this->assertNotNull($checks);
        $method = self::export($driver, $root, '/(.)/', ["\u{e9}"], ['checks' => $checks])['export']['method'] ?? '';

        $this->assertStringContainsString('1 => ["\\xC3", 0]', $method);
        $this->assertStringNotContainsString("\u{FFFD}", $method);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_names_the_engine_whose_answers_it_asserts(string $driver, string $root): void
    {
        // Judged for an older engine, whose checks the page hands over: the
        // header names that engine, not the one that wrote the file.
        $checks = [['matched' => 1, 'error' => null, 'groups' => ['0' => ['ab', 0], '1' => ['b', 1]]]];
        $payload = self::export($driver, $root, '/a(b)/', ['ab'], ['checks' => $checks], ['php' => '8.0.30', 'pcre' => '10.35']);

        $this->assertStringContainsString('from the answers of PHP 8.0.30 and PCRE2 10.35.', $payload['export']['class'] ?? '');
    }

    /**
     * The header's date is today's, unless the request names one: the
     * sample the home stores is written once and compared ever after.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_prints_the_date_it_is_given(string $driver, string $root): void
    {
        $given = self::export($driver, $root, '/a/', ['a'], ['date' => '2026-01-02']);
        $this->assertStringContainsString(' on 2026-01-02 from the answers of', $given['export']['class'] ?? '');

        // The day may turn while the driver runs: either side of it holds.
        $before = date('Y-m-d');
        $today = self::export($driver, $root, '/a/', ['a']);
        $after = date('Y-m-d');
        $this->assertMatchesRegularExpression('/ on ('.$before.'|'.$after.') from the answers of/', $today['export']['class'] ?? '');

        foreach (['yesterday', '2026-1-2', 20260102, '2026-01-02 ', '2026-13-45'] as $date) {
            $refused = self::export($driver, $root, '/a/', ['a'], ['date' => $date]);
            $this->assertNull($refused['export'], var_export($date, true));
            $this->assertSame('export', $refused['error']['source'] ?? null);
            $this->assertStringContainsString('date', (string) ($refused['error']['message'] ?? ''));
            $this->assertSame($today['protocol'], $refused['protocol']);
        }
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_takes_the_checks_of_another_engine(string $driver, string $root): void
    {
        // The page may hand the engine's answers over (the 8.0 instance
        // matched, the 8.4 one writes): the export then runs no match of
        // its own and asserts what it was given.
        $checks = [['matched' => 1, 'error' => null, 'groups' => ['0' => ['ab', 0], '1' => ['b', 1]]]];
        $payload = self::export($driver, $root, '/a(b)/', ['ab'], ['checks' => $checks]);

        $this->assertStringContainsString("1 => ['b', 1]", $payload['export']['method'] ?? '');
    }

    /**
     * A browser's JSON round-trip may list a group's number before its name:
     * the expectation goes by group number and names the group once.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_names_a_group_once_whatever_the_order_of_its_keys(string $driver, string $root): void
    {
        $checks = [['matched' => 1, 'error' => null, 'groups' => ['0' => ['2026', 0], '1' => ['2026', 0], 'date' => ['2026', 0]]]];
        $payload = self::export($driver, $root, '/(?<date>\d{4})/', ['2026'], ['checks' => $checks]);

        $method = $payload['export']['method'] ?? '';
        $this->assertStringContainsString("'date' => ['2026', 0]", $method);
        $this->assertStringNotContainsString('1 =>', $method, 'The number is the name\'s, never written twice.');
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_refuses_an_unparsable_pattern_a_truncated_subject_and_too_many(string $driver, string $root): void
    {
        $broken = self::export($driver, $root, '/(a/', ['a']);
        $this->assertNull($broken['export']);
        $this->assertSame('parse', $broken['error']['source'] ?? null);

        $long = self::export($driver, $root, '/a/', [str_repeat('a', 10001)]);
        $this->assertNull($long['export']);
        $this->assertSame('export', $long['error']['source'] ?? null);
        $this->assertStringContainsString('10000', (string) ($long['error']['message'] ?? ''));

        $many = self::export($driver, $root, '/a/', array_fill(0, 51, 'a'));
        $this->assertNull($many['export']);
        $this->assertSame('export', $many['error']['source'] ?? null);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_export_escapes_through_var_export(string $driver, string $root): void
    {
        $subject = "it's \\ a \"quote\"\nand a \x00 byte";
        $payload = self::export($driver, $root, '/it/', [$subject]);

        $method = $payload['export']['method'] ?? '';
        $this->assertStringContainsString(var_export($subject, true), $method);
    }

    /**
     * The proof the export is true: the class the driver writes runs under
     * this repository's PHPUnit, with regex-phpunit autoloaded, and passes.
     */
    #[Test]
    public function test_the_exported_class_passes_under_phpunit(): void
    {
        $bundle = PlaygroundDriver::extractBundle();
        $subjects = ['2026-11-02 and 1999-12-31', 'not a date', "it's \"quoted\"\n", str_repeat('a', 30).'!'];
        $payload = self::export($bundle['driver'], $bundle['root'], '/(?<year>\d{4})-(\d{2})-(?<day>\d{2})(x)?/', $subjects);
        $this->assertNotNull($payload['export'], (string) json_encode($payload['error']));

        $run = self::runExported($payload['export']['class']);
        $this->assertGreaterThanOrEqual(5, $run['tests'], 'Four subject rows plus the compile test.');
    }

    /**
     * A provider without a row is not a generator: PHPUnit would call it and
     * get nothing of an iterable. The export then has no provider and no
     * data-driven test, the compile test alone.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideSubjectsAssertingNothing')]
    public function test_an_export_asserting_no_subject_keeps_the_compile_test_alone(array $subjects): void
    {
        $bundle = PlaygroundDriver::extractBundle();
        $payload = self::export($bundle['driver'], $bundle['root'], self::CATASTROPHIC, $subjects);
        $this->assertNotNull($payload['export'], (string) json_encode($payload['error']));

        $method = $payload['export']['method'];
        $this->assertStringNotContainsString('providePatternSubjects', $method);
        $this->assertStringNotContainsString('DataProvider', $method);
        $this->assertStringContainsString('test_the_pattern_compiles', $method);
        foreach ($subjects as $subject) {
            $this->assertStringContainsString(var_export($subject, true), $method, 'A refused subject is still named, as a comment.');
        }

        $run = self::runExported($payload['export']['class']);
        $this->assertSame(1, $run['tests']);
    }

    /**
     * @return iterable<string, array{subjects: list<string>}>
     */
    public static function provideSubjectsAssertingNothing(): iterable
    {
        yield 'no subject' => ['subjects' => []];
        yield 'every subject refused' => ['subjects' => [str_repeat('a', 40).'!']];
    }

    // --- every op --------------------------------------------------------------

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_every_tool_refuses_a_pattern_over_the_cap(string $driver, string $root): void
    {
        $regex = '/'.str_repeat('a', 2000).'/';

        foreach ([
            ['op' => 'format', 'regex' => $regex],
            ['op' => 'transpile', 'regex' => $regex, 'dialect' => 'js'],
            ['op' => 'samples', 'regex' => $regex],
            ['op' => 'export', 'regex' => $regex, 'subjects' => ['a']],
            ['op' => 'diagram', 'regex' => $regex],
            ['op' => 'compare', 'left' => $regex, 'right' => '/a/'],
            ['op' => 'compare', 'left' => '/a/', 'right' => $regex],
        ] as $input) {
            $payload = PlaygroundDriver::ask($driver, $root, $input);
            $this->assertArrayNotHasKey('fatal', $payload, $input['op']);
            $error = $payload['error'];
            $this->assertIsArray($error, $input['op']);
            $this->assertIsString($error['message']);
            // The pattern's cap, and not the code's (20 000 bytes).
            $this->assertMatchesRegularExpression('/2000(?!0)/', (string) $error['message'], $input['op']);
        }
        // extract judges no pattern: a code over its own cap is refused by its sentence.
        $code = PlaygroundDriver::ask($driver, $root, ['op' => 'extract', 'code' => "<?php preg_match('/".str_repeat('a', 20000)."/', \$x);"]);
        $this->assertArrayNotHasKey('fatal', $code);
        $this->assertNull($code['extract']);
        $codeError = $code['error'];
        $this->assertIsArray($codeError);
        $this->assertSame('The pasted code is over 20000 bytes.', $codeError['message'] ?? null);
        $redos = PlaygroundDriver::ask($driver, $root, ['op' => 'redos', 'regex' => $regex]);
        $this->assertArrayNotHasKey('fatal', $redos);
        $verdict = $redos['redos'];
        $this->assertIsArray($verdict);
        $this->assertSame('unknown', $verdict['severity'], 'The library judges a pattern over its cap with its own verdict.');

        $check = PlaygroundDriver::ask($driver, $root.'/does-not-exist', ['op' => 'check', 'regex' => $regex, 'subjects' => ['a']]);
        $this->assertSame([], $check['checks'], 'The engine is not asked for a pattern past the cap.');
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_every_tool_answers_in_the_envelope_with_protocol_three(string $driver, string $root): void
    {
        foreach ([
            ['op' => 'format', 'regex' => self::DATE, 'width' => 24],
            ['op' => 'format', 'regex' => '/(/'],
            ['op' => 'redos', 'regex' => self::CATASTROPHIC],
            ['op' => 'redos', 'regex' => '/(/', 'mode' => 'confirmed'],
            ['op' => 'transpile', 'regex' => '/a/', 'dialect' => 'js'],
            ['op' => 'transpile', 'regex' => '/a/'],
            ['op' => 'samples', 'regex' => '/a/'],
            ['op' => 'check', 'regex' => '/a/', 'subjects' => ['a']],
            ['op' => 'check', 'regex' => '/a/'],
            ['op' => 'export', 'regex' => '/a/', 'subjects' => ['a']],
            ['op' => 'export', 'regex' => '/a/', 'subjects' => 'a'],
            ['op' => 'extract', 'code' => "preg_match('/a/', \$x);"],
            ['op' => 'extract', 'code' => 'No pattern in this sentence.'],
            ['op' => 'diagram', 'regex' => '/a/'],
            ['op' => 'diagram', 'regex' => '/(/'],
            ['op' => 'compare', 'left' => '/a/', 'right' => '/a/'],
            ['op' => 'compare', 'left' => '/a/', 'right' => '/(/'],
            ['op' => 'compare', 'left' => '/(a)\1/', 'right' => '/aa/'],
        ] as $input) {
            $run = PlaygroundDriver::run($driver, $root, $input);
            $label = json_encode($input, \JSON_THROW_ON_ERROR);
            $this->assertSame(0, $run['exit'], $label.': '.$run['stderr']);
            $this->assertSame('', $run['stderr'], $label);
            $this->assertMatchesRegularExpression('/\A\x1e\{.*\}\x1e\z/s', $run['stdout'], $label);
            $payload = PlaygroundDriver::payload($run);
            $this->assertSame(3, $payload['protocol'], $label);
            $this->assertArrayNotHasKey('fatal', $payload, $label);
            $this->assertSame([], $payload['notices'], $label.': the library raised a notice on this engine.');
        }
    }

    /**
     * The exported class run under this repository's PHPUnit, with
     * regex-phpunit autoloaded: it must pass.
     *
     * @return array{tests: int}
     */
    private static function runExported(string $class): array
    {
        $dir = sys_get_temp_dir().'/phpregex-playground-export-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $file = $dir.'/PatternTest.php';
        file_put_contents($file, $class);

        try {
            $command = [
                \PHP_BINARY, '-d', 'auto_prepend_file=',
                PlaygroundDriver::ROOT.'/tools/phpunit/vendor/bin/phpunit',
                '--no-configuration', '--do-not-cache-result', '--no-output', '--log-junit', $dir.'/junit.xml',
                '--bootstrap', PlaygroundDriver::ROOT.'/vendor/autoload.php',
                $file,
            ];
            $process = proc_open($command, ProcessPipes::descriptors(), $pipes, $dir);
            self::assertIsResource($process);
            [$stdout, $stderr] = ProcessPipes::drain($pipes);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            $junit = (string) @file_get_contents($dir.'/junit.xml');
            self::assertSame(0, $exit, "The exported test failed.\n".$stdout.$stderr."\n".$junit."\n".$class);
            self::assertSame(1, preg_match('/<testsuite [^>]*\btests="(\d+)"/', $junit, $tests), $junit);
            self::assertSame(1, preg_match('/<testsuite [^>]*\bfailures="(\d+)"/', $junit, $failures));
            self::assertSame(1, preg_match('/<testsuite [^>]*\berrors="(\d+)"/', $junit, $errors));
            self::assertSame('0', $failures[1]);
            self::assertSame('0', $errors[1]);

            return ['tests' => (int) $tests[1]];
        } finally {
            foreach (glob($dir.'/*') ?: [] as $leftover) {
                unlink($leftover);
            }
            rmdir($dir);
        }
    }

    // --- helpers -------------------------------------------------------------

    /**
     * @param array<string, mixed> $fields
     *
     * @return Format
     */
    private static function format(string $driver, string $root, string $regex, array $fields): array
    {
        /** @var Format $answer */
        $answer = PlaygroundDriver::tool($driver, $root, 'format', $regex, $fields);

        return $answer;
    }

    /**
     * What regex-phpunit's assertPatternIsLinear() says against a pattern,
     * asked of the assertion itself: null where it passes.
     */
    private static function linearAssertionFailure(string $pattern): ?string
    {
        try {
            PlainRegexAssert::assertPatternIsLinear($pattern);
        } catch (ExpectationFailedException $failure) {
            return $failure->getMessage();
        }

        return null;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return Redos
     */
    private static function redos(string $driver, string $root, string $regex, array $fields = []): array
    {
        /** @var Redos $answer */
        $answer = PlaygroundDriver::tool($driver, $root, 'redos', $regex, $fields);

        return $answer;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return Transpile
     */
    private static function transpile(string $driver, string $root, string $regex, string $dialect, array $fields = []): array
    {
        /** @var Transpile $answer */
        $answer = PlaygroundDriver::tool($driver, $root, 'transpile', $regex, ['dialect' => $dialect] + $fields);

        return $answer;
    }

    /**
     * The dialects of the Translate tab's list, as the script ships them:
     * the value the page sends the driver → the name the list shows.
     *
     * @return array<string, string>
     */
    private static function offeredDialects(): array
    {
        $script = (string) file_get_contents(self::SCRIPT);
        self::assertSame(1, preg_match('/var TARGET_LABELS = \{([^}]*)\};/', $script, $object), 'The script names its dialects in one object.');
        self::assertNotFalse(preg_match_all("/(\\w+): '([^']*)'/", $object[1], $entries, \PREG_SET_ORDER));
        $labels = [];
        foreach ($entries as $entry) {
            $labels[$entry[1]] = $entry[2];
        }
        self::assertNotSame([], $labels);

        return $labels;
    }

    /**
     * @return Samples
     */
    private static function samples(string $driver, string $root, string $regex): array
    {
        /** @var Samples $answer */
        $answer = PlaygroundDriver::tool($driver, $root, 'samples', $regex);

        return $answer;
    }

    /**
     * @param list<string> $subjects
     * @param list<string> $ini
     *
     * @return Checks
     */
    private static function check(string $driver, string $root, string $regex, array $subjects, array $ini = []): array
    {
        /** @var Checks $answer */
        $answer = PlaygroundDriver::tool($driver, $root, 'check', $regex, ['subjects' => $subjects], null, $ini);

        return $answer;
    }

    /**
     * @param list<string>                          $subjects
     * @param array<string, mixed>                  $fields
     * @param array{php: string, pcre: string}|null $target
     *
     * @return Export
     */
    private static function export(string $driver, string $root, string $regex, array $subjects, array $fields = [], ?array $target = null): array
    {
        /** @var Export $answer */
        $answer = PlaygroundDriver::tool($driver, $root, 'export', $regex, ['subjects' => $subjects] + $fields, $target);

        return $answer;
    }
}
