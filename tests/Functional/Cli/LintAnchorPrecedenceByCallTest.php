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

use PHPRegex\Cli\Command\HelpCommand;
use PHPRegex\Cli\Command\LintArgumentParser;
use PHPRegex\Cli\Command\LintCommand;
use PHPRegex\Cli\Command\LintOutputRenderer;
use PHPRegex\Cli\GlobalOptions;
use PHPRegex\Cli\Input;
use PHPRegex\Linter\Config\LintConfigLoader;
use PHPRegex\Linter\Config\LintDefaultsBuilder;
use PHPRegex\Linter\Config\LintExtractorFactory;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPRegex\Tests\TestUtils\OutputFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "regex lint" and two alternatives anchored on one side each, as "^<|>$":
 * a call that matches reads it as two patterns, one at the start and one
 * at the end, while a call that replaces or splits strips or cuts at
 * either end, as meant. The finding speaks where the pattern is used to
 * match, or where the call is unknown, and stays quiet where it replaces
 * or splits. An alternative anchored on neither side is reported in every
 * call.
 */
final class LintAnchorPrecedenceByCallTest extends TestCase
{
    use TemporaryProject;

    private const ID = 'regex.lint.anchor.alternationPrecedence';

    private const PATTERN = '/^<|>$/';

    /**
     * @param list<string> $options
     */
    #[Test]
    #[DataProvider('provideCallsThatMatch')]
    public function test_a_call_that_matches_is_reported(string $call, array $options = []): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: a subject opening with "<" alone,
        // or closing with ">" alone, matches.
        $this->assertSame(1, preg_match(self::PATTERN, '<abc'));
        $this->assertSame(1, preg_match(self::PATTERN, 'abc>'));
        $this->assertSame(['<x'], preg_grep(self::PATTERN, ['<x', 'x']));

        $issues = $this->lint($call, $options);

        $this->assertCount(1, $issues, $call);
        $this->assertSame('An anchor holds for its own alternative only: "^<" matches whatever follows it, and ">$" whatever precedes it.', $issues[0]['message'] ?? null);
    }

    /**
     * @return iterable<string, array{call: string, options?: list<string>}>
     */
    public static function provideCallsThatMatch(): iterable
    {
        yield 'preg_match' => ['call' => "preg_match('/^<|>\$/', \$s);"];
        yield 'preg_match_all' => ['call' => "preg_match_all('/^<|>\$/', \$s);"];
        yield 'preg_grep' => ['call' => "preg_grep('/^<|>\$/', [\$s]);"];
        yield 'a wrapper that matches' => ['call' => "\\Composer\\Pcre\\Preg::isMatch('/^<|>\$/', \$s);"];
        yield 'a regex iterator' => ['call' => "new \\RegexIterator(\$it, '/^<|>\$/');"];
        yield 'a constant read by preg_match' => ['call' => "const P = '/^<|>\$/';\npreg_match(P, \$s);"];
        // A function of the project's, named on the command line: what it
        // does with the pattern is unknown.
        yield 'a function of unknown use' => ['call' => "strip('/^<|>\$/', \$s);", 'options' => ['--pattern-function=strip']];
    }

    #[Test]
    #[DataProvider('provideCallsThatReplaceOrSplit')]
    public function test_a_call_that_replaces_or_splits_is_not_reported(string $call): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the call strips, or cuts at, the
        // "<" opening the subject and the ">" closing it.
        $this->assertSame('a', preg_replace(self::PATTERN, '', '<a>'));
        $this->assertSame('a', preg_replace_callback(self::PATTERN, static fn (): string => '', '<a>'));
        $this->assertSame(['a'], preg_filter(self::PATTERN, '', ['<a>']));
        $this->assertSame(['', 'a', ''], preg_split(self::PATTERN, '<a>'));

        $this->assertSame([], $this->lint($call), $call);
    }

    /**
     * @return iterable<string, array{call: string}>
     */
    public static function provideCallsThatReplaceOrSplit(): iterable
    {
        yield 'preg_replace' => ['call' => "preg_replace('/^<|>\$/', '', \$s);"];
        yield 'preg_replace with a limit' => ['call' => "preg_replace('/^<|>\$/', '', \$s, 1);"];
        yield 'preg_replace_callback' => ['call' => "preg_replace_callback('/^<|>\$/', static fn (): string => '', \$s);"];
        yield 'preg_replace_callback_array' => ['call' => "preg_replace_callback_array(['/^<|>\$/' => static fn (): string => ''], \$s);"];
        yield 'preg_filter' => ['call' => "preg_filter('/^<|>\$/', '', \$s);"];
        yield 'preg_split' => ['call' => "preg_split('/^<|>\$/', \$s);"];
        yield 'preg_split with a limit' => ['call' => "preg_split('/^<|>\$/', \$s, 2);"];
        yield 'a wrapper that replaces' => ['call' => "\\Composer\\Pcre\\Preg::replace('/^<|>\$/', '', \$s);"];
        yield 'a variable read by preg_replace' => ['call' => "\$p = '/^<|>\$/';\npreg_replace(\$p, '', \$s);"];
        yield 'a regex iterator that replaces' => ['call' => "new \\RegexIterator(\$it, '/^<|>\$/', \\RegexIterator::REPLACE);"];
    }

    /**
     * An alternative anchored on neither side matches anywhere, whatever
     * the call: the finding stays.
     */
    #[Test]
    public function test_a_bare_alternative_is_reported_in_a_call_that_replaces(): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: "b" is replaced inside the subject.
        $this->assertSame('xx', preg_replace('/^a|b/', '', 'xbx'));

        $issues = $this->lint("preg_replace('/^a|b/', '', \$s);");

        $this->assertCount(1, $issues);
        $this->assertSame('An anchor holds for its own alternative only: "b" matches anywhere in the subject.', $issues[0]['message'] ?? null);
    }

    /**
     * @param list<string> $options
     *
     * @return list<array<mixed>>
     */
    private function lint(string $call, array $options = []): array
    {
        $this->enterProject(['src/a.php' => "<?php\n\n\$s = 'x';\n".$call."\n"]);

        $command = new LintCommand(
            new HelpCommand(),
            new LintConfigLoader(),
            new LintDefaultsBuilder(),
            new LintArgumentParser(),
            new LintExtractorFactory(),
            new LintOutputRenderer(),
        );
        $input = new Input('lint', ['src', '--format=json', '--jobs=1', '--no-redos', '--no-optimize', ...$options], new GlobalOptions(false, false, false, true, null, null), []);

        ob_start();

        try {
            $command->run($input, OutputFactory::create());
        } finally {
            $stdout = (string) ob_get_clean();
        }

        $payload = json_decode($stdout, true);
        $this->assertIsArray($payload, 'stdout is not JSON: '.$stdout);
        $this->assertIsArray($payload['results'] ?? null, $stdout);
        $this->assertIsArray($payload['stats'] ?? null, $stdout);
        $this->assertSame(1, $payload['stats']['arguments_constant'] ?? null, 'The pattern argument is read: '.$stdout);

        $issues = [];
        foreach ($payload['results'] as $result) {
            $this->assertIsArray($result);
            foreach ((array) ($result['issues'] ?? []) as $issue) {
                $this->assertIsArray($issue);
                if (self::ID === ($issue['issue_id'] ?? null)) {
                    $issues[] = $issue;
                }
            }
        }

        return $issues;
    }
}
