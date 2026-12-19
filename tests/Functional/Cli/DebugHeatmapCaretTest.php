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

namespace PHPRegex\Tests\Functional\Cli;

use PHPRegex\Cli\Command\DebugCommand;
use PHPRegex\Cli\GlobalOptions;
use PHPRegex\Cli\Input;
use PHPRegex\Redos\Hotspot;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\TestUtils\OutputFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The caret line of "regex debug" marks the primary hotspot on the pattern
 * line it follows; printed after the verdict and the limits, it marked
 * nothing.
 */
final class DebugHeatmapCaretTest extends TestCase
{
    /**
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideRuns')]
    public function test_debug_caret_sits_under_the_hotspot_it_marks(string $pattern, RedosMode $mode, array $arguments): void
    {
        $hotspot = (new RedosAnalyzer())->analyze($pattern, new RedosOptions($mode))->primaryHotspot();
        $this->assertInstanceOf(Hotspot::class, $hotspot);
        $marked = substr($pattern, 1 + $hotspot->start, max(1, $hotspot->end - $hotspot->start));

        $lines = explode("\n", $this->runDebug([$pattern, ...$arguments]));
        $buffer = implode("\n", $lines);

        $carets = array_keys(array_filter($lines, static fn (string $line): bool => 1 === preg_match('/^ *\^+$/', $line)));
        $this->assertCount(1, $carets, $buffer);

        $patternLine = $lines[$carets[0] - 1] ?? '';
        $this->assertMatchesRegularExpression('/^\s*(?:Pattern|Heatmap):\s+'.preg_quote($pattern, '/').'$/', $patternLine, $buffer);

        $caret = $lines[$carets[0]];
        $column = strspn($caret, ' ');
        $this->assertSame($marked, substr($patternLine, $column, \strlen($caret) - $column), $buffer);
    }

    /**
     * @return iterable<string, array{pattern: string, mode: RedosMode, arguments: list<string>}>
     */
    public static function provideRuns(): iterable
    {
        // a…a! fails at 19 pumps, JIT on and off (PCRE2 10.49).
        yield 'theoretical' => ['pattern' => '/(a+)+$/', 'mode' => RedosMode::Theoretical, 'arguments' => ['--redos-mode=theoretical']];
        yield 'confirmed, after the limits block' => ['pattern' => '/(a+)+$/', 'mode' => RedosMode::Confirmed, 'arguments' => ['--redos-mode=confirmed']];
    }

    /**
     * A control on the pattern line is spelled as the pattern is shown, and
     * the caret sits under the hotspot as it is spelled; an invalid pattern
     * is spelled too.
     */
    #[Test]
    public function test_debug_caret_sits_under_the_hotspot_as_it_is_spelled(): void
    {
        $pattern = "/x(\e|\e)+$/";
        $this->assertTrue(EngineProbe::compiles($pattern), 'Oracle: PCRE2 compiles '.json_encode($pattern).'.');
        $hotspot = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Theoretical))->primaryHotspot();
        $this->assertInstanceOf(Hotspot::class, $hotspot);
        $this->assertSame("(\e|\e)+", substr($pattern, 1 + $hotspot->start, $hotspot->end - $hotspot->start));

        $lines = explode("\n", $this->runDebug([$pattern, '--redos-mode=theoretical']));
        $buffer = implode("\n", $lines);
        $this->assertSame(0, preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $buffer), bin2hex($buffer));

        $carets = array_keys(array_filter($lines, static fn (string $line): bool => 1 === preg_match('/^ *\^+$/', $line)));
        $this->assertCount(1, $carets, $buffer);
        $patternLine = $lines[$carets[0] - 1] ?? '';
        $this->assertMatchesRegularExpression('/^\s*Pattern:\s+'.preg_quote('/x(\x1B|\x1B)+$/', '/').'$/', $patternLine, $buffer);

        $caret = $lines[$carets[0]];
        $column = strspn($caret, ' ');
        $this->assertSame('(\x1B|\x1B)+', substr($patternLine, $column, \strlen($caret) - $column), $buffer);

        $invalid = $this->runDebug(["/a\e[2Jb/"]);
        $this->assertSame(0, preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $invalid), bin2hex($invalid));
        $this->assertMatchesRegularExpression('/^\s*Pattern:\s+'.preg_quote('/a\x1B[2Jb/', '/').'$/m', $invalid);

        // With no closing delimiter, the message quotes the pattern.
        $unclosed = $this->runDebug(["/a\e[2Jb"]);
        $this->assertSame(0, preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $unclosed), bin2hex($unclosed));
        $this->assertStringContainsString('e.g. #a\x1B[2Jb#.', $unclosed);
    }

    /**
     * The caret is placed in the columns the terminal shows: a character of
     * several bytes takes one column, a wide one two, before the hotspot as
     * in it.
     */
    #[Test]
    #[DataProvider('providePatternsOfMultibyteCharacters')]
    public function test_debug_caret_sits_under_the_hotspot_in_columns(string $pattern): void
    {
        $this->assertTrue(EngineProbe::compiles($pattern), 'Oracle: PCRE2 compiles '.json_encode($pattern).'.');
        $hotspot = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Theoretical))->primaryHotspot();
        $this->assertInstanceOf(Hotspot::class, $hotspot);
        $marked = substr($pattern, 1 + $hotspot->start, max(1, $hotspot->end - $hotspot->start));

        $lines = explode("\n", $this->runDebug([$pattern, '--redos-mode=theoretical']));
        $buffer = implode("\n", $lines);
        $carets = array_keys(array_filter($lines, static fn (string $line): bool => 1 === preg_match('/^ *\^+$/', $line)));
        $this->assertCount(1, $carets, $buffer);
        $patternLine = $lines[$carets[0] - 1] ?? '';
        $at = strpos($patternLine, $pattern);
        $this->assertNotFalse($at, $buffer);

        $caret = $lines[$carets[0]];
        $this->assertSame(mb_strwidth(substr($patternLine, 0, $at + 1 + $hotspot->start), 'UTF-8'), strspn($caret, ' '), $buffer);
        $this->assertSame(max(1, mb_strwidth($marked, 'UTF-8')), substr_count($caret, '^'), $buffer);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsOfMultibyteCharacters(): iterable
    {
        yield 'a letter of two bytes before the hotspot' => ['pattern' => '/é(a+)+$/u'];
        yield 'a wide character before the hotspot' => ['pattern' => '/中(a+)+$/u'];
        yield 'a letter of two bytes in the hotspot' => ['pattern' => '/x(é+)+$/u'];
    }

    /**
     * @param list<string> $arguments
     */
    private function runDebug(array $arguments): string
    {
        $input = new Input('debug', $arguments, new GlobalOptions(false, false, false, true, null, null), []);

        $level = ob_get_level();
        ob_start();

        try {
            (new DebugCommand())->run($input, OutputFactory::create());
        } finally {
            $buffer = (string) ob_get_clean();
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return $buffer;
    }
}
