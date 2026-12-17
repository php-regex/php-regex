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

namespace PHPRegex\Tests\Integration\Bridge\Laravel;

use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\Attributes\WithConfig;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\Newlines;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * "regex:explain" prints the explanation, as `regex explain` does; the
 * verdict of the ReDoS analysis is what `regex analyze` prints. Text a
 * pattern brings is never read as markup, in the console or in HTML.
 */
final class ExplainCommandOutputTest extends LaravelTestCase
{
    /**
     * @param list<string> $fragments the encoded text the pattern brings into the output
     */
    #[Test]
    #[DataProvider('provideHtmlPatterns')]
    public function test_html_output_encodes_pattern_derived_text(string $pattern, int $status, array $fragments): void
    {
        $this->assertSame(0 === $status, EngineProbe::compiles($pattern));

        foreach ([false, true] as $decorated) {
            $output = new BufferedOutput(decorated: $decorated);
            $this->assertSame($status, Artisan::call('regex:explain', ['pattern' => $pattern, '--format' => 'html'], $output));
            $html = $output->fetch();

            $this->assertStringNotContainsString('<img', $html);
            $this->assertStringNotContainsString("\e[", $html);
            foreach ($fragments as $fragment) {
                $this->assertStringContainsString($fragment, $html);
            }
            $this->assertSame(0 === $status, str_starts_with($html, '<div class="regex-explain">'), $html);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, status: int, fragments: list<string>}>
     */
    public static function provideHtmlPatterns(): iterable
    {
        yield 'a literal' => ['pattern' => '#<img src=x onerror=alert`1`>&"#', 'status' => 0, 'fragments' => ['&#039;&lt;&#039;', '&#039;&gt;&#039;', '&#039;&amp;&#039;', '&#039;&quot;&#039;']];
        yield 'a character class' => ['pattern' => '#<img>[<>]#', 'status' => 0, 'fragments' => ['any character in [ &#039;&lt;&#039;, &#039;&gt;&#039; ]']];
        // The failure is HTML too: its caret snippet quotes the tag.
        yield 'an invalid pattern' => ['pattern' => '#<img src=x onerror=alert`1`>[#', 'status' => 1, 'fragments' => ['FAIL Invalid pattern: Unclosed character class', 'Line 1: &lt;img src=x onerror=alert`1`&gt;[']];
    }

    /**
     * Artisan::call() buffers one stream: the warning or the error a later
     * PHP brings stays out of the fragment, as it stays out of a document.
     * Over PHP 8.1 and later, /a{,2}/ parses differently from PHP 8.4 on (a
     * warning, exit 0) and PHP 8.5 refuses \K in a lookbehind (an error,
     * exit 1): verdicts of the range, whatever engine runs the suite.
     */
    #[Test]
    #[WithConfig('php-regex.php_version', '>=8.1')]
    public function test_html_output_is_the_fragment_alone_on_one_stream(): void
    {
        foreach (['/a{,2}/' => 0, '/(?<=a\Kb)c/' => 1] as $pattern => $status) {
            $this->assertSame($status, Artisan::call('regex:explain', ['pattern' => $pattern, '--format' => 'html']));
            $html = Artisan::output();

            $this->assertStringStartsWith('<div class="regex-explain">', $html);
            $this->assertStringEndsWith("</div>\n", $html);
            $this->assertStringNotContainsString('Warning: ', $html);
            $this->assertStringNotContainsString('Error: ', $html);
        }
    }

    #[Test]
    public function test_explain_prints_the_pattern_literally(): void
    {
        Artisan::call('regex:explain', ['pattern' => '#(<error>x</error>)a+#']);
        $output = Newlines::lf(Artisan::output());

        $this->assertStringContainsString("[1/2] Pattern\n", $output);
        $this->assertStringContainsString('#(<error>x</error>)a+#', $output);
    }

    /**
     * A pattern a ReDoS attack drives is explained, and the verdict is left
     * to `regex analyze`, which names it, its severity and its attack (see
     * RedosVerdictConsoleTest and RedosWitnessSurfaceTest).
     */
    #[Test]
    #[DataProvider('provideVulnerablePatterns')]
    public function test_explain_prints_the_explanation_without_the_redos_verdict(string $pattern): void
    {
        $this->assertNotSame('safe', (new RedosAnalyzer())->analyze($pattern)->severity->value);

        $this->assertSame(0, Artisan::call('regex:explain', ['pattern' => $pattern]));
        $output = Newlines::lf(Artisan::output());

        $this->assertStringContainsString("[2/2] Explanation\n", $output);
        $this->assertStringContainsString('one or more times', $output);
        $this->assertStringNotContainsString('backtracking', $output);
        $this->assertStringNotContainsString('Severity', $output);
        $this->assertStringNotContainsString('Attack', $output);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideVulnerablePatterns(): iterable
    {
        // a…a! fails at n=19 (PCRE2 10.49, JIT on and off).
        yield 'proven exponential' => ['pattern' => '/(a+)+$/'];
        // Out of the model (backreference): the heuristics judge it.
        yield 'heuristic' => ['pattern' => '/(a+)+\1$/'];
        yield 'escape control character' => ['pattern' => '/(\x1b+)+$/'];
    }

    /**
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        self::configOf($app)->set('php-regex.cache.directory', null);
        self::configOf($app)->set('php-regex.cache.store', null);
        self::configOf($app)->set('php-regex.runtime_pcre_validation', false);
    }
}
