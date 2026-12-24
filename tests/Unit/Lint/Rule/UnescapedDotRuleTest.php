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
        $this->assertNotNull($violations[0]->end);
        $this->assertSame(0, preg_match(substr_replace($pattern, $escaped, 1 + $offset, $violations[0]->end - $offset), $slip), 'Oracle: what the hint writes compiles, and refuses the other character.');
    }

    /**
     * @return iterable<string, array{pattern: string, slip: string, name: string, offset: int, escaped: string}>
     */
    public static function provideNames(): iterable
    {
        yield 'an extension alone' => ['pattern' => '/.php$/', 'slip' => 'xphp', 'name' => '.php', 'offset' => 0, 'escaped' => '\.php'];
        yield 'an extension after a repeat' => ['pattern' => '~/ajax/.+.php$~', 'slip' => '/ajax/a-php', 'name' => '.php', 'offset' => 8, 'escaped' => '\.php'];
        yield 'an extension in capitals' => ['pattern' => '/(.JPG|\.png)$/', 'slip' => 'aJPG', 'name' => '.JPG', 'offset' => 1, 'escaped' => '\.JPG'];
        yield 'an extension under i' => ['pattern' => '/\w.Json$/i', 'slip' => 'aajson', 'name' => '.Json', 'offset' => 2, 'escaped' => '\.Json'];
        yield 'a file' => ['pattern' => '~/src/\w+/composer.json$~', 'slip' => '/src/a/composer-json', 'name' => 'composer.json', 'offset' => 9, 'escaped' => 'composer\.json'];
        yield 'a file, a digit and a dash in its name' => ['pattern' => '~/my-file2.txt~', 'slip' => '/my-file2_txt', 'name' => 'my-file2.txt', 'offset' => 1, 'escaped' => 'my-file2\.txt'];
        yield 'a file of three parts' => ['pattern' => '~^config/config.ini.php$~', 'slip' => 'config/config-ini-php', 'name' => 'config.ini.php', 'offset' => 8, 'escaped' => 'config\.ini\.php'];
        yield 'before a boundary' => ['pattern' => '/favicon.ico\b/', 'slip' => 'favicon-ico', 'name' => 'favicon.ico', 'offset' => 0, 'escaped' => 'favicon\.ico'];
        yield 'at the end of a branch' => ['pattern' => '/(foo.js|bar)/', 'slip' => 'foo-js', 'name' => 'foo.js', 'offset' => 1, 'escaped' => 'foo\.js'];
        yield 'two extensions in a group' => ['pattern' => '/^(.*).(tpl|php)$/', 'slip' => 'a-tpl', 'name' => '.(tpl|php)', 'offset' => 5, 'escaped' => '\.(tpl|php)'];
        yield 'two extensions in a group that captures nothing' => ['pattern' => '/a.(?:css|js)$/', 'slip' => 'a-js', 'name' => 'a.(?:css|js)', 'offset' => 0, 'escaped' => 'a\.(?:css|js)'];
        yield 'a host' => ['pattern' => '/^www.example.com$/', 'slip' => 'www-example-com', 'name' => 'www.example.com', 'offset' => 1, 'escaped' => 'www\.example\.com'];
        yield 'a host in an address' => ['pattern' => '~^https?://github.com/([^/]+)$~', 'slip' => 'http://github-com/a', 'name' => 'github.com', 'offset' => 10, 'escaped' => 'github\.com'];
        yield 'a host after an escaped dot' => ['pattern' => '~\.schema.org/~', 'slip' => '.schema_org/', 'name' => 'schema.org', 'offset' => 2, 'escaped' => 'schema\.org'];
        yield 'a host before a class' => ['pattern' => '~github.com[/:](\w+)~', 'slip' => 'github-com:a', 'name' => 'github.com', 'offset' => 0, 'escaped' => 'github\.com'];
        yield 'a host before any run' => ['pattern' => '/^www.example.org.*$/', 'slip' => 'www-example-org', 'name' => 'www.example.org', 'offset' => 1, 'escaped' => 'www\.example\.org'];
        yield 'a name on two lines under x' => ['pattern' => '/foo . php $/x', 'slip' => 'foo-php', 'name' => 'foo.php', 'offset' => 0, 'escaped' => 'foo\.php'];
        yield 'a file, the name of a media type' => ['pattern' => '/^image.php$/', 'slip' => 'image-php', 'name' => 'image.php', 'offset' => 1, 'escaped' => 'image\.php'];
        yield 'a script, the name of a media type' => ['pattern' => '/^application.js$/', 'slip' => 'application-js', 'name' => 'application.js', 'offset' => 1, 'escaped' => 'application\.js'];
        yield 'a setting, the name of a media type' => ['pattern' => '/application.ini$/', 'slip' => 'application-ini', 'name' => 'application.ini', 'offset' => 0, 'escaped' => 'application\.ini'];
        yield 'a page after a sign and any character' => ['pattern' => '/href=.index.php/', 'slip' => 'href="index-php', 'name' => 'index.php', 'offset' => 6, 'escaped' => 'index\.php'];
        yield 'a host after two dots for "//"' => ['pattern' => '~^https?:..www.example.com~', 'slip' => 'https://www-example.com', 'name' => 'www.example.com', 'offset' => 10, 'escaped' => 'www\.example\.com'];
        yield 'a host before an optional path' => ['pattern' => '~example.com(?:/.*)?$~', 'slip' => 'example-com', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a host before a group of signs' => ['pattern' => '~^example.com(?::\d+|/)~', 'slip' => 'example-com/', 'name' => 'example.com', 'offset' => 1, 'escaped' => 'example\.com'];
    }

    #[Test]
    #[DataProvider('provideOtherDots')]
    public function test_a_dot_that_may_mean_any_character_is_not_reported(string $pattern): void
    {
        $this->assertNotFalse(preg_match($pattern, ''), 'Oracle: the pattern compiles.');

        $this->assertSame([], $this->violationsFor($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideOtherDots(): iterable
    {
        yield 'an escaped dot' => ['pattern' => '/composer\.json$/'];
        yield 'a dot in a class' => ['pattern' => '/composer[.]json$/'];
        yield 'a repeated dot' => ['pattern' => '/composer.?json$/'];
        yield 'any run' => ['pattern' => '/composer.*json$/'];
        yield 'a word that is no extension' => ['pattern' => '/^date.time$/'];
        yield 'an extension that is a word' => ['pattern' => '/^change.log$/'];
        yield 'more after the extension' => ['pattern' => '/^foo.php_file$/'];
        yield 'a query after the extension' => ['pattern' => '~^foo.php\?id=~'];
        yield 'a repeat in the extension' => ['pattern' => '/a.jpe?g$/'];
        yield 'a group with another word' => ['pattern' => '/a.(php|other)$/'];
        yield 'an empty branch in the group' => ['pattern' => '/a.(php|)$/'];
        yield 'a media type' => ['pattern' => '/^text.html$/'];
        yield 'a media type, its subtype alone' => ['pattern' => '~^application/ld.json$~'];
        yield 'a domain no label comes before' => ['pattern' => '/^\w+.com$/'];
        yield 'one letter before the domain' => ['pattern' => '/^e.com$/'];
        yield 'a longer word than the domain' => ['pattern' => '/^foo.common$/'];
        yield 'another part after the domain' => ['pattern' => '/^foo.com.tests$/'];
        yield 'a word joined to the domain' => ['pattern' => '/^foo.org-chart$/'];
        yield 'a word joined to the domain by an optional letter' => ['pattern' => '/^foo.comp?$/'];
        yield 'a word joined to the domain by a run of letters' => ['pattern' => '/^foo.net\w*$/'];
        yield 'a word joined to the domain by a class' => ['pattern' => '/^foo.com[a-z]+$/'];
        yield 'a word joined to the domain by an optional group' => ['pattern' => '/foo.com(pany)?$/'];
        yield 'a word joined to the domain by a group' => ['pattern' => '/inter.net(?:work)?/i'];
        yield 'a word joined to the domain by one of two groups' => ['pattern' => '/foo.com(ment|pany)/'];
        yield 'a word joined to the domain by a run in a group' => ['pattern' => '/foo.com(?:\w+)/'];
        yield 'a word joined to the domain after an optional sign' => ['pattern' => '/foo.com-?pany/'];
        yield 'a word joined to the domain by an empty branch' => ['pattern' => '/foo.com(?:|\/)pany/'];
        yield 'a dot that stands for the "?" of a tag' => ['pattern' => '/<.xml/'];
        yield 'a dot that stands for the "?" of an opening tag' => ['pattern' => '/<.php/'];
        yield 'a dot that stands for a quote' => ['pattern' => '/src=.php/'];
        yield 'a media type, its dot for "+"' => ['pattern' => '~^application/geo.json$~'];
        yield 'a suffix of a media type' => ['pattern' => '/hal.json$/'];
        yield 'a media type and its subtypes' => ['pattern' => '/^image.(png|gif)$/'];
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
