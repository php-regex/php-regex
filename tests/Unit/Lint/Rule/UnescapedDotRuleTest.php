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

namespace PHPRegex\Tests\Unit\Lint\Rule;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Linter\Rule\UnescapedDotRule;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A dot written for the character "." in a file name or a host: it matches
 * any character there.
 */
final class UnescapedDotRuleTest extends TestCase
{
    /**
     * @param string $slip a subject the pattern matches with another character for a dot
     */
    #[Test]
    #[DataProvider('provideNames')]
    public function test_a_dot_in_a_file_name_or_a_host_is_reported(string $pattern, string $slip, string $name, int $offset, string $escaped): void
    {
        $this->assertSame(1, preg_match($pattern, $slip), 'Oracle: the dot takes another character.');

        $violations = $this->violationsFor($pattern);

        $this->assertCount(1, $violations, $pattern);
        $this->assertSame(\sprintf('Unescaped dot in "%s" at offset %d matches any character.', $name, $offset), $violations[0]->message);
        $this->assertSame($offset, $violations[0]->offset);
        $this->assertSame(\sprintf('Write "%s" to match the dot itself.', $escaped), $violations[0]->hint);
    }

    /**
     * @return iterable<string, array{string, string, string, int, string}>
     */
    public static function provideNames(): iterable
    {
        yield 'an extension alone' => ['/.php$/', 'xphp', '.php', 0, '\.php'];
        yield 'an extension after a repeat' => ['~/ajax/.+.php$~', '/ajax/a-php', '.php', 8, '\.php'];
        yield 'an extension in capitals' => ['/(.JPG|\.png)$/', 'aJPG', '.JPG', 1, '\.JPG'];
        yield 'an extension under i' => ['/\w.Json$/i', 'aajson', '.Json', 2, '\.Json'];
        yield 'a file' => ['~/src/\w+/composer.json$~', '/src/a/composer-json', 'composer.json', 9, 'composer\.json'];
        yield 'a file, a digit and a dash in its name' => ['~/my-file2.txt~', '/my-file2_txt', 'my-file2.txt', 1, 'my-file2\.txt'];
        yield 'a file of three parts' => ['~^config/config.ini.php$~', 'config/config-ini-php', 'config.ini.php', 8, 'config\.ini\.php'];
        yield 'before a boundary' => ['/favicon.ico\b/', 'favicon-ico', 'favicon.ico', 0, 'favicon\.ico'];
        yield 'at the end of a branch' => ['/(foo.js|bar)/', 'foo-js', 'foo.js', 1, 'foo\.js'];
        yield 'two extensions in a group' => ['/^(.*).(tpl|php)$/', 'a-tpl', '.(tpl|php)', 5, '\.(tpl|php)'];
        yield 'two extensions in a group that captures nothing' => ['/a.(?:css|js)$/', 'a-js', 'a.(?:css|js)', 0, 'a\.(?:css|js)'];
        yield 'a host' => ['/^www.example.com$/', 'www-example-com', 'www.example.com', 1, 'www\.example\.com'];
        yield 'a host in an address' => ['~^https?://github.com/([^/]+)$~', 'http://github-com/a', 'github.com', 10, 'github\.com'];
        yield 'a host after an escaped dot' => ['~\.schema.org/~', '.schema_org/', 'schema.org', 2, 'schema\.org'];
        yield 'a host before a class' => ['~github.com[/:](\w+)~', 'github-com:a', 'github.com', 0, 'github\.com'];
        yield 'a host before any run' => ['/^www.example.org.*$/', 'www-example-org', 'www.example.org', 1, 'www\.example\.org'];
        yield 'a name on two lines under x' => ['/foo . php $/x', 'foo-php', 'foo.php', 0, 'foo\.php'];
    }

    #[Test]
    #[DataProvider('provideOtherDots')]
    public function test_a_dot_that_may_mean_any_character_is_not_reported(string $pattern): void
    {
        $this->assertSame([], $this->violationsFor($pattern));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOtherDots(): iterable
    {
        yield 'an escaped dot' => ['/composer\.json$/'];
        yield 'a dot in a class' => ['/composer[.]json$/'];
        yield 'a repeated dot' => ['/composer.?json$/'];
        yield 'any run' => ['/composer.*json$/'];
        yield 'a word that is no extension' => ['/^date.time$/'];
        yield 'an extension that is a word' => ['/^change.log$/'];
        yield 'more after the extension' => ['/^foo.php_file$/'];
        yield 'a query after the extension' => ['~^foo.php\?id=~'];
        yield 'a repeat in the extension' => ['/a.jpe?g$/'];
        yield 'a group with another word' => ['/a.(php|other)$/'];
        yield 'an empty branch in the group' => ['/a.(php|)$/'];
        yield 'a media type' => ['/^text.html$/'];
        yield 'a media type, its subtype alone' => ['~^application/ld.json$~'];
        yield 'a domain no label comes before' => ['/^\w+.com$/'];
        yield 'one letter before the domain' => ['/^e.com$/'];
        yield 'a longer word than the domain' => ['/^foo.common$/'];
        yield 'another part after the domain' => ['/^foo.com.tests$/'];
        yield 'a word joined to the domain' => ['/^foo.org-chart$/'];
        yield 'a word joined to the domain by an optional letter' => ['/^foo.comp?$/'];
        yield 'a word joined to the domain by a run of letters' => ['/^foo.net\w*$/'];
        yield 'a word joined to the domain by a class' => ['/^foo.com[a-z]+$/'];
    }

    /**
     * @return list<RuleViolation>
     */
    private function violationsFor(string $pattern): array
    {
        return array_values(array_filter(
            (new PatternLinter())->analyze(Regex::create()->parse($pattern)),
            static fn (RuleViolation $violation): bool => UnescapedDotRule::ID === $violation->id,
        ));
    }
}
