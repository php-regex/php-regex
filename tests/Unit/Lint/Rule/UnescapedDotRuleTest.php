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
use PHPRegex\Linter\Rule\LintRuleInterface;
use PHPRegex\Linter\Rule\LintRuleRegistry;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Linter\Rule\UnescapedDotRule;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * A dot written for the character "." in a file name or a host: it matches
 * any character there.
 */
final class UnescapedDotRuleTest extends TestCase
{
    use LinearTimeAssertions;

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
        // The extensions a group lists stay as they are written.
        $extensions = (string) strstr(substr($pattern, 1 + $offset, $violations[0]->end - $offset), '(');
        $this->assertSame(0, preg_match(substr_replace($pattern, $escaped.$extensions, 1 + $offset, $violations[0]->end - $offset), $slip), 'Oracle: what the hint writes compiles, and refuses the other character.');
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
        yield 'two extensions in a group' => ['pattern' => '/^(.*).(tpl|php)$/', 'slip' => 'a-tpl', 'name' => '.(tpl|php)', 'offset' => 5, 'escaped' => '\.'];
        yield 'more extensions than a message quotes' => ['pattern' => '/^(.*).(gif|jpg|jpeg|png|webp|svg|ico|bmp)$/', 'slip' => 'a-gif', 'name' => '.(gif|jpg|jpeg|png|webp|svg|ico…', 'offset' => 5, 'escaped' => '\.'];
        yield 'two extensions in a group that captures nothing' => ['pattern' => '/a.(?:css|js)$/', 'slip' => 'a-js', 'name' => 'a.(?:css|js)', 'offset' => 0, 'escaped' => 'a\.'];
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
        yield 'a file, a quoted text before its dot' => ['pattern' => '/\Qcomposer\E.json$/', 'slip' => 'composer-json', 'name' => 'composer.json', 'offset' => 2, 'escaped' => 'composer\E\.json'];
        yield 'a host, a quoted text on both sides of its dot' => ['pattern' => '/^\Qfoo\E.\Qcom\E$/', 'slip' => 'foo-com', 'name' => 'foo.com', 'offset' => 3, 'escaped' => 'foo\E\.\Qcom'];
        yield 'a host alone in its group' => ['pattern' => '/^(foo.com)$/', 'slip' => 'foo-com', 'name' => 'foo.com', 'offset' => 2, 'escaped' => 'foo\.com'];
        yield 'a host in a group before an optional port' => ['pattern' => '/^(?:foo.com)(?::\d+)?$/', 'slip' => 'foo-com:80', 'name' => 'foo.com', 'offset' => 4, 'escaped' => 'foo\.com'];
        yield 'a file in a group before a path' => ['pattern' => '~^(index.php|app)?/~', 'slip' => 'index-php/', 'name' => 'index.php', 'offset' => 2, 'escaped' => 'index\.php'];
        yield 'a host in a list' => ['pattern' => '/^(?:foo.com,)+$/', 'slip' => 'foo-com,', 'name' => 'foo.com', 'offset' => 4, 'escaped' => 'foo\.com'];
        yield 'a host a lookahead asks for' => ['pattern' => '/^(?=foo.com)\S+$/', 'slip' => 'foo-com', 'name' => 'foo.com', 'offset' => 4, 'escaped' => 'foo\.com'];
        yield 'a host in a definition, another one after it' => ['pattern' => '/(?(DEFINE)(?<h>foo.com)(?<w>\w))^(?&h)$/', 'slip' => 'foo-com', 'name' => 'foo.com', 'offset' => 15, 'escaped' => 'foo\.com'];
        yield 'a host in a group read no time where it stands' => ['pattern' => '/(?<h>foo.com){0}a?^(?&h)$/', 'slip' => 'foo-com', 'name' => 'foo.com', 'offset' => 5, 'escaped' => 'foo\.com'];
        yield 'a host in a loop' => ['pattern' => '/^(?:foo.com ?)+$/', 'slip' => 'foo-com', 'name' => 'foo.com', 'offset' => 4, 'escaped' => 'foo\.com'];
        yield 'a host in a group before the start of the match' => ['pattern' => '~(?:www.example.com)\K/~', 'slip' => 'www-example-com/', 'name' => 'www.example.com', 'offset' => 3, 'escaped' => 'www\.example\.com'];
        yield 'a host in a group before a callout' => ['pattern' => '~(?:www.example.com)(?C1)/~', 'slip' => 'www-example-com/', 'name' => 'www.example.com', 'offset' => 3, 'escaped' => 'www\.example\.com'];
        yield 'a host in a group before a verb' => ['pattern' => '~(?:www.example.com)(*PRUNE)/~', 'slip' => 'www-example-com/', 'name' => 'www.example.com', 'offset' => 3, 'escaped' => 'www\.example\.com'];
        yield 'a host in a group before a definition' => ['pattern' => '~(?:www.example.com)(?(DEFINE)(?<p>\d))~', 'slip' => 'www-example-com', 'name' => 'www.example.com', 'offset' => 3, 'escaped' => 'www\.example\.com'];
        yield 'a host in a group before a character of no word under u' => ['pattern' => '~(?:example.com)[^\w/]~u', 'slip' => 'example-com:', 'name' => 'example.com', 'offset' => 3, 'escaped' => 'example\.com'];
        yield 'a host in a group a call runs, a sign after it there' => ['pattern' => '~(?(DEFINE)(?<h>foo.com/))^(?&h)a$~', 'slip' => 'foo-com/a', 'name' => 'foo.com', 'offset' => 15, 'escaped' => 'foo\.com'];
        yield 'a host before a character of no word' => ['pattern' => '/example.com\W/', 'slip' => 'example-com/', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a host before anything but a letter or a digit' => ['pattern' => '/example.com[^a-zA-Z0-9]/', 'slip' => 'example-com/', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a host before anything but a small letter or a digit' => ['pattern' => '/example.com[^a-z0-9]/', 'slip' => 'example-com/', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a host before anything but a small letter or a digit under u' => ['pattern' => '/example.com[^\da-z]/u', 'slip' => 'example-com/', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a host before anything but a letter or a digit under iu' => ['pattern' => '/example.com[^\da-z]/iu', 'slip' => 'example-com/', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a file before anything but a small letter or a digit under u' => ['pattern' => '/(?:index.php)[^\da-z]/u', 'slip' => 'index-php/', 'name' => 'index.php', 'offset' => 3, 'escaped' => 'index\.php'];
        yield 'a host before all but a quote' => ['pattern' => '~"www.example.com[^"]*"~', 'slip' => '"www-example-com/a"', 'name' => 'www.example.com', 'offset' => 1, 'escaped' => 'www\.example\.com'];
        yield 'a host in a group before a script run of any character' => ['pattern' => '/example.com(*sr:.*)/u', 'slip' => 'example-com/a', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a file, in a branch beside a media type' => ['pattern' => '~^(?:image/png|package.json)$~', 'slip' => 'package-json', 'name' => 'package.json', 'offset' => 14, 'escaped' => 'package\.json'];
        yield 'a file two folders below the name of a media type' => ['pattern' => '~^application/config/settings.json$~', 'slip' => 'application/config/settings-json', 'name' => 'settings.json', 'offset' => 20, 'escaped' => 'settings\.json'];
        yield 'a file in a folder of a folder named as a media type' => ['pattern' => '~^image/(\d+)/data.json$~', 'slip' => 'image/12/data-json', 'name' => 'data.json', 'offset' => 13, 'escaped' => 'data\.json'];
        yield 'an extension after a group named as a media type' => ['pattern' => '~(?<image>[\w-]+).png$~', 'slip' => 'logo-png', 'name' => '.png', 'offset' => 16, 'escaped' => '\.png'];
        yield 'an extension after two words, one of them no media type' => ['pattern' => '~(image|logo).png$~', 'slip' => 'logo-png', 'name' => '.png', 'offset' => 12, 'escaped' => '\.png'];
        yield 'a host before a space, by the name of its class' => ['pattern' => '/example.com[[:space:]]/u', 'slip' => 'example-com ', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a host before a space or any sign' => ['pattern' => '/example.com[\s\W]/u', 'slip' => 'example-com/', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a host before all but the letters of a class' => ['pattern' => '/example.com[[:^alnum:]]/', 'slip' => 'example-com/', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a feed, whose word is a suffix of a media type too' => ['pattern' => '/^rss.xml$/', 'slip' => 'rss-xml', 'name' => 'rss.xml', 'offset' => 1, 'escaped' => 'rss\.xml'];
        yield 'a feed, one of two' => ['pattern' => '/^(rss|atom).xml$/', 'slip' => 'atom-xml', 'name' => '.xml', 'offset' => 11, 'escaped' => '\.xml'];
        yield 'a file two folders below the name of a media type, in a group' => ['pattern' => '~^application/(?:config/settings.json|routes)$~', 'slip' => 'application/config/settings-json', 'name' => 'settings.json', 'offset' => 23, 'escaped' => 'settings\.json'];
        yield 'a host before a sign it needs' => ['pattern' => '/foo.com[^a-z]+pany/', 'slip' => 'foo-com/pany', 'name' => 'foo.com', 'offset' => 0, 'escaped' => 'foo\.com'];
        yield 'a file whose name follows a word of another kind' => ['pattern' => '~^textures/\w+.json$~', 'slip' => 'textures/a-json', 'name' => '.json', 'offset' => 13, 'escaped' => '\.json'];
        yield 'a host before all but white space' => ['pattern' => '/example.com\S+/', 'slip' => 'example-com/a', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a host before any character' => ['pattern' => '/example.com[\s\S]*/', 'slip' => 'example-com/a', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a host before all but a letter under u' => ['pattern' => '/example.com\P{L}/u', 'slip' => 'example-com/', 'name' => 'example.com', 'offset' => 0, 'escaped' => 'example\.com'];
        yield 'a file in a group before the rest of its line' => ['pattern' => '/^(index.php)[^\n]*$/', 'slip' => 'index-php?a', 'name' => 'index.php', 'offset' => 2, 'escaped' => 'index\.php'];
        yield 'a file in a group before the rest of its line, by its escape' => ['pattern' => '/^(index.php)\N*$/', 'slip' => 'index-php?a', 'name' => 'index.php', 'offset' => 2, 'escaped' => 'index\.php'];
        yield 'a host in a group before a quote' => ['pattern' => '~(?:foo.com)["\']~', 'slip' => 'foo-com"', 'name' => 'foo.com', 'offset' => 3, 'escaped' => 'foo\.com'];
        yield 'a host in a group before a character of no word' => ['pattern' => '/(?:example.com|foo)(?:\W|$)/', 'slip' => 'example-com/', 'name' => 'example.com', 'offset' => 3, 'escaped' => 'example\.com'];
        yield 'a host before a group of signs' => ['pattern' => '~^example.com(?::\d+|/)~', 'slip' => 'example-com/', 'name' => 'example.com', 'offset' => 1, 'escaped' => 'example\.com'];
    }

    #[Test]
    #[DataProvider('provideOtherDots')]
    public function test_a_dot_that_may_mean_any_character_is_not_reported(string $pattern, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: what the pattern matches.');

        $this->assertSame([], $this->violationsFor($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideOtherDots(): iterable
    {
        yield 'an escaped dot' => ['pattern' => '/composer\.json$/', 'subject' => 'composer.json'];
        yield 'a dot in a class' => ['pattern' => '/composer[.]json$/', 'subject' => 'composer.json'];
        yield 'a repeated dot' => ['pattern' => '/composer.?json$/', 'subject' => 'composerjson'];
        yield 'any run' => ['pattern' => '/composer.*json$/', 'subject' => 'composer-lock.json'];
        yield 'a word that is no extension' => ['pattern' => '/^date.time$/', 'subject' => 'date time'];
        yield 'an extension that is a word' => ['pattern' => '/^change.log$/', 'subject' => 'change log'];
        yield 'more after the extension' => ['pattern' => '/^foo.php_file$/', 'subject' => 'foo_php_file'];
        yield 'a query after the extension' => ['pattern' => '~^foo.php\?id=~', 'subject' => 'foo.php?id=1'];
        yield 'a repeat in the extension' => ['pattern' => '/a.jpe?g$/', 'subject' => 'a.jpg'];
        yield 'a group with another word' => ['pattern' => '/a.(php|other)$/', 'subject' => 'a-other'];
        yield 'an empty branch in the group' => ['pattern' => '/a.(php|)$/', 'subject' => 'ab'];
        yield 'a media type' => ['pattern' => '/^text.html$/', 'subject' => 'text/html'];
        yield 'a media type, its subtype alone' => ['pattern' => '~^application/ld.json$~', 'subject' => 'application/ld+json'];
        yield 'a domain no label comes before' => ['pattern' => '/^\w+.com$/', 'subject' => 'welcom'];
        yield 'one letter before the domain' => ['pattern' => '/^e.com$/', 'subject' => 'e-com'];
        yield 'a longer word than the domain' => ['pattern' => '/^foo.common$/', 'subject' => 'foo common'];
        yield 'another part after the domain' => ['pattern' => '/^foo.com.tests$/', 'subject' => 'foo com tests'];
        yield 'a word joined to the domain' => ['pattern' => '/^foo.org-chart$/', 'subject' => 'foo org-chart'];
        yield 'a word joined to the domain by an optional letter' => ['pattern' => '/^foo.comp?$/', 'subject' => 'foo comp'];
        yield 'a word joined to the domain by a run of letters' => ['pattern' => '/^foo.net\w*$/', 'subject' => 'foo network'];
        yield 'a word joined to the domain by a class' => ['pattern' => '/^foo.com[a-z]+$/', 'subject' => 'foo company'];
        yield 'a word joined to the domain by an optional group' => ['pattern' => '/foo.com(pany)?$/', 'subject' => 'foo company'];
        yield 'a word joined to the domain by a group' => ['pattern' => '/inter.net(?:work)?/i', 'subject' => 'inter network'];
        yield 'a word joined to the domain by one of two groups' => ['pattern' => '/foo.com(ment|pany)/', 'subject' => 'foo comment'];
        yield 'a word joined to the domain by a run in a group' => ['pattern' => '/foo.com(?:\w+)/', 'subject' => 'foo company'];
        yield 'a word joined to the domain after an optional sign' => ['pattern' => '/foo.com-?pany/', 'subject' => 'foo com-pany'];
        yield 'a word joined to the domain by an empty branch' => ['pattern' => '/foo.com(?:|\/)pany/', 'subject' => 'foo company'];
        yield 'a word joined to the domain by a class of signs' => ['pattern' => '/foo.org[-_]chart/', 'subject' => 'foo org-chart'];
        yield 'a word joined to the domain a group ends on' => ['pattern' => '/(?:foo.com)pany/', 'subject' => 'foo company'];
        yield 'a word joined to the domain a branch ends on' => ['pattern' => '/(?:foo.com|bar)pany/', 'subject' => 'foo company'];
        yield 'a word joined to the domain two groups end on' => ['pattern' => '/((?:foo.com))?\/?pany/', 'subject' => 'foo company'];
        yield 'a word joined by a dash to the domain a group ends on' => ['pattern' => '/(?:foo.org)-chart/', 'subject' => 'foo org-chart'];
        yield 'a word joined to the domain by a text read again' => ['pattern' => '/(pany)foo.com\1/', 'subject' => 'panyfoo company'];
        yield 'a word joined to the domain past a quote it may do without' => ['pattern' => '/(["\']?)foo.com\1pany/', 'subject' => 'foo company'];
        yield 'a word joined to the file past a quote it may do without, by its name' => ['pattern' => '/(?<q>["\']?)(?:foo.js)\k<q>on/', 'subject' => 'foo json'];
        yield 'a word joined to the domain by a capital letter of any script' => ['pattern' => '/(?:foo.com)\p{Lu}/u', 'subject' => 'foo comPANY'];
        yield 'a word joined to the domain by a capital letter or a space' => ['pattern' => '/foo.com[A-Z ]/', 'subject' => 'foo comPANY'];
        yield 'a word joined to the domain by a letter of either case or a sign' => ['pattern' => '~foo.com(?i)[A-Z/]~', 'subject' => 'foo company'];
        yield 'a word joined to the domain by a class of all but signs' => ['pattern' => '/foo.com[^\W_]+/', 'subject' => 'foo company'];
        yield 'a word joined to the domain by a class of all but signs under u' => ['pattern' => '/foo.com[^\W_]+/u', 'subject' => 'foo company'];
        yield 'a word joined to the domain past what a lookahead reads' => ['pattern' => '/foo.com(?=.*y)pany/', 'subject' => 'foo company'];
        yield 'a word joined to the domain by a letter past ASCII' => ['pattern' => '/bonne.comédie/u', 'subject' => 'bonne comédie'];
        yield 'a word joined to the domain by the bytes of a letter' => ['pattern' => '/bonne.comédie/', 'subject' => 'bonne comédie'];
        yield 'a word joined to the domain by the code of a letter' => ['pattern' => '/bonne.com\x{e9}die/u', 'subject' => 'bonne comédie'];
        yield 'a word joined to the domain by the byte of a letter' => ['pattern' => '/bonne.com\xe9die/', 'subject' => "bonne com\xE9die"];
        yield 'a word joined to the domain by a range of letters past ASCII' => ['pattern' => '/bonne.com[à-ÿ]die/u', 'subject' => 'bonne comédie'];
        yield 'a word joined to the domain past a sign it may do without' => ['pattern' => '/inter.net\W?work/i', 'subject' => 'inter network'];
        yield 'a word joined to the domain past any signs' => ['pattern' => '/foo.com\W*pany/', 'subject' => 'foo company'];
        yield 'a word joined to the domain past any signs, by a negated class under u' => ['pattern' => '/foo.com[^\w]*pany/u', 'subject' => 'foo company'];
        yield 'a word joined to the domain past a character it may do without' => ['pattern' => '/foo.com.?pany/', 'subject' => 'foo company'];
        yield 'a word joined to the domain past all but a letter, which it may do without' => ['pattern' => '/foo.com[^a-z]?pany/', 'subject' => 'foo company'];
        yield 'a word joined to the domain past a character read no time' => ['pattern' => '/foo.com.{0}pany/', 'subject' => 'foo company'];
        yield 'a word joined to the domain past a script run' => ['pattern' => '/foo.com(*sr:\/?)pany/u', 'subject' => 'foo company'];
        yield 'a word joined to the domain by a class of a letter and all but letters' => ['pattern' => '/foo.com[\Wp]any/', 'subject' => 'foo company'];
        yield 'a word joined to the domain by a dash or a space' => ['pattern' => '/dot.com[- ]bubble/i', 'subject' => 'dot com-bubble'];
        yield 'a word joined to the domain by a capital letter' => ['pattern' => '/(?:foo.com)[A-Z]/', 'subject' => 'foo comPANY'];
        yield 'a word joined to the domain by a branch of a condition' => ['pattern' => '/(x)?(?:foo.com)(?(1)\/|pany)/', 'subject' => 'foo company'];
        yield 'a word joined to the domain by a letter of any script' => ['pattern' => '/(?:foo.com)\p{L}+/u', 'subject' => 'foo company'];
        yield 'a word joined to the domain where no word ends' => ['pattern' => '/(?:foo.com)\B/', 'subject' => 'foo company'];
        yield 'a word joined to the domain before it' => ['pattern' => '/(?<=foo.com)pany/', 'subject' => 'foo company'];
        yield 'a word joined to the domain in a condition' => ['pattern' => '/^(x)?(?(1)foo.com|bar)pany$/', 'subject' => 'xfoo company'];
        yield 'a word joined to the extension a group ends on' => ['pattern' => '/(?:foo.js)on/', 'subject' => 'foo json'];
        yield 'a word joined to the extensions a group ends on' => ['pattern' => '/(?:foo.(css|js))on/', 'subject' => 'foo json'];
        yield 'a dot that stands for the "?" of a tag' => ['pattern' => '/<.xml/', 'subject' => '<?xml'];
        yield 'a dot that stands for the "?" of an opening tag' => ['pattern' => '/<.php/', 'subject' => '<?php'];
        yield 'a dot that stands for a quote' => ['pattern' => '/src=.php/', 'subject' => 'src="php'];
        yield 'a media type, its type one of a group' => ['pattern' => '~^(?:text|application).(?:xml|json)$~', 'subject' => 'text/xml'];
        yield 'a media type, its type one of a group, and one subtype' => ['pattern' => '~^(text|application).json$~', 'subject' => 'text/json'];
        yield 'a media type, its subtype one of a group' => ['pattern' => '~^application/(?:ld|hal).json$~', 'subject' => 'application/ld+json'];
        yield 'a media type, its subtype any word' => ['pattern' => '~^application/[\w.-]+.json$~', 'subject' => 'application/ld+json'];
        yield 'a media type, its subtype of two words' => ['pattern' => '~^application/vnd\.api.json$~', 'subject' => 'application/vnd.api+json'];
        yield 'a media type, its subtype in a group' => ['pattern' => '~^application/(\w+).json$~', 'subject' => 'application/ld+json'];
        yield 'a media type after a boundary' => ['pattern' => '~\bapplication/[^/]+.json\b~', 'subject' => 'application/ld+json'];
        yield 'a suffix of a media type, one of a group' => ['pattern' => '~(?:ld|hal).json$~', 'subject' => 'application/ld+json'];
        yield 'a word joined to the domain past any signs, by the name of their class' => ['pattern' => '/foo.com[[:punct:]]*pany/u', 'subject' => 'foo company'];
        yield 'a media type, its subtype one branch of a group' => ['pattern' => '~^application/(?:geo.json|cbor)$~', 'subject' => 'application/geo+json'];
        yield 'a media type, its type one of a group, its subtype any word' => ['pattern' => '~^(?:application|text)/[\w.-]+.(?:json|xml)$~', 'subject' => 'application/ld+json'];
        yield 'a media type, its subtype a named class' => ['pattern' => '~^application/[[:alnum:].-]+.json$~', 'subject' => 'application/ld+json'];
        yield 'a media type from the start of the subject' => ['pattern' => '~\Aapplication/[\w.-]+.json\z~', 'subject' => 'application/ld+json'];
        yield 'a feed by its media type' => ['pattern' => '~^application/(?:rss|atom).xml$~', 'subject' => 'application/rss+xml'];
        yield 'a word joined to the domain past all but letters' => ['pattern' => '/inter.net[^a-z]*work/i', 'subject' => 'inter network'];
        yield 'a word joined to the domain past all but letters and digits' => ['pattern' => '/foo.com[^A-Za-z0-9]*pany/', 'subject' => 'foo company'];
        yield 'a word joined to the domain past all but letters, by their property' => ['pattern' => '/foo.com[^\p{L}\p{N}]*pany/u', 'subject' => 'foo company'];
        yield 'a word joined to the extension past all but letters' => ['pattern' => '/(?:foo.js)[^a-z0-9]*on/i', 'subject' => 'foo json'];
        yield 'a dot that stands for the "?" of an opening tag, in a group' => ['pattern' => '/^<(?:.php|%)/', 'subject' => '<?php'];
        yield 'a dot that stands for the "?" of a tag, in one of two branches' => ['pattern' => '/<(.php|.xml)/', 'subject' => '<?xml'];
        yield 'a dot that stands for the "?" of a tag, after an option' => ['pattern' => '/<(?i).xml/', 'subject' => '<?xml'];
        yield 'a dot that stands for the "?" of a tag, after an option in a group' => ['pattern' => '/<(?:(?i).xml|%)/', 'subject' => '<?xml'];
        yield 'a dot that stands for the "?" of a tag, after a lookbehind' => ['pattern' => '/(?<=<).xml/', 'subject' => '<?xml'];
        yield 'a media type, its dot for "+"' => ['pattern' => '~^application/geo.json$~', 'subject' => 'application/geo+json'];
        yield 'a suffix of a media type' => ['pattern' => '/hal.json$/', 'subject' => 'application/hal+json'];
        yield 'a media type and its subtypes' => ['pattern' => '/^image.(png|gif)$/', 'subject' => 'image/png'];
    }

    /**
     * What follows a name is read once, however many names or groups end
     * there.
     */
    #[Test]
    #[DataProvider('provideLongPatterns')]
    public function test_the_names_of_a_long_pattern_are_read_in_a_time_that_grows_with_it(string $name, string $end, string $after): void
    {
        $pattern = static fn (int $size): string => '~(?:'.str_repeat($name, $size).$end.')'.str_repeat($after, $size).'~';
        $this->assertTrue(EngineProbe::compiles($pattern(8)), 'Oracle: PCRE2 compiles the shape.');
        $tree = Regex::create(['cache' => null])->parse($pattern(2_048));
        $ids = array_merge(...array_map(static fn (LintRuleInterface $rule): array => $rule->getRuleIds(), (new LintRuleRegistry())->all()));
        $rules = array_fill_keys(array_diff($ids, [UnescapedDotRule::ID]), false);

        $this->assertLinearTime(static function () use ($tree, $rules): void {
            (new PatternLinter(rules: $rules))->analyze($tree);
        }, 512, $pattern(1));
    }

    #[Test]
    public function test_a_name_deep_in_loops_is_read_in_a_time_that_grows_with_them(): void
    {
        $pattern = static fn (int $depth): string => '~'.str_repeat('(?:', $depth).'/foo.com'.str_repeat('/?)+', $depth).'~';
        $this->assertTrue(EngineProbe::compiles($pattern(240)), 'Oracle: PCRE2 compiles the shape.');
        $this->assertCount(1, $this->violationsFor($pattern(8)));
        $ids = array_merge(...array_map(static fn (LintRuleInterface $rule): array => $rule->getRuleIds(), (new LintRuleRegistry())->all()));
        $rules = array_fill_keys(array_diff($ids, [UnescapedDotRule::ID]), false);
        $tree = Regex::create(['cache' => null, 'max_nesting_depth' => 1_000])->parse($pattern(240));

        $this->assertLinearTime(static function () use ($tree, $rules): void {
            (new PatternLinter(rules: $rules))->analyze($tree);
        }, 60, $pattern(1));
    }

    #[Test]
    public function test_a_name_deep_in_script_runs_is_read_in_a_time_that_grows_with_them(): void
    {
        $pattern = static fn (int $depth): string => '~'.str_repeat(str_repeat('(*sr:/?', $depth).'a'.str_repeat('/?foo.com)', $depth), 6).'~u';
        $this->assertTrue(EngineProbe::compiles($pattern(240)), 'Oracle: PCRE2 compiles the shape.');
        $ids = array_merge(...array_map(static fn (LintRuleInterface $rule): array => $rule->getRuleIds(), (new LintRuleRegistry())->all()));
        $rules = array_fill_keys(array_diff($ids, [UnescapedDotRule::ID]), false);
        $tree = Regex::create(['cache' => null, 'max_nesting_depth' => 1_000])->parse($pattern(240));

        $this->assertLinearTime(static function () use ($tree, $rules): void {
            (new PatternLinter(rules: $rules))->analyze($tree);
        }, 60, $pattern(1));
    }

    /**
     * What stands before a group is read once for all the names it opens on.
     */
    #[Test]
    #[TestWith(['', '(?i)', 17_000, '', 7_000])]
    #[TestWith(['(?:', '=|', 4_000, '=)', 4_000])]
    public function test_names_that_open_one_group_are_read_in_a_time_that_grows_with_them(string $start, string $repeated, int $times, string $end, int $names): void
    {
        $pattern = '/^'.$start.str_repeat($repeated, $times).$end.'(?:'.str_repeat('.js|', $names).'x)/';
        $this->assertTrue(EngineProbe::compiles($pattern), 'Oracle: PCRE2 compiles the shape.');
        $ids = array_merge(...array_map(static fn (LintRuleInterface $rule): array => $rule->getRuleIds(), (new LintRuleRegistry())->all()));
        $rules = array_fill_keys(array_diff($ids, [UnescapedDotRule::ID]), false);
        $tree = Regex::create(['cache' => null])->parse($pattern);

        $this->assertLinearTime(static function () use ($tree, $rules): void {
            (new PatternLinter(rules: $rules))->analyze($tree);
        }, intdiv($names, 4), '/^'.$start.$repeated.$end.'(?:.js|x)/');
    }

    /**
     * @return iterable<string, array{name: string, end: string, after: string}>
     */
    public static function provideLongPatterns(): iterable
    {
        yield 'branches, then signs' => ['name' => 'foo.com|', 'end' => 'bar', 'after' => '/?'];
        yield 'groups the pattern may do without' => ['name' => '(?:/foo.com)?', 'end' => '', 'after' => ''];
        yield 'names that follow options' => ['name' => '(?i)(?-i).php\b', 'end' => 'bar', 'after' => ''];
        yield 'names that open a group each' => ['name' => '(?:.php|%)', 'end' => 'bar', 'after' => ''];
        yield 'groups one after the other' => ['name' => '(?:foo.com)/?', 'end' => 'bar', 'after' => ''];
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
