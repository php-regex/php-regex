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

namespace PHPRegex\Tests\Unit\Lsp\Document;

use PHPRegex\LanguageServer\Document\PatternVersions;
use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\Config\TargetConstraint;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The versions each pattern of a document is judged for, by the constraint
 * of a guard or of a "@regex-target" marker.
 */
final class PatternVersionsTest extends TestCase
{
    /**
     * The versions a "@regex-target" marker keeps are judged with the
     * server's options, its locale included, by one Regex per version kept,
     * whichever marker asks for it.
     */
    #[Test]
    public function test_a_marker_keeps_the_options_of_the_server_and_one_regex_per_version(): void
    {
        $regex = Regex::create(['cache' => null, 'max_nesting_depth' => 64, 'locale' => 'C']);
        $target = ProjectTarget::fromSources(['composer.json' => '8.2'], [], null, [], ['regex.json' => 'C']);
        $versions = new PatternVersions($regex->withTarget($target->target()), $target->judgedRange($regex->parser()));

        $narrowed = $versions->regexFor(TargetConstraint::phpFrom(80205, null));
        $this->assertInstanceOf(Regex::class, $narrowed);
        $this->assertSame(80205, $narrowed->target()->phpVersionId);
        $this->assertSame('C', $narrowed->target()->locale);
        $this->assertSame(64, (new \ReflectionProperty($narrowed->parser(), 'maxNestingDepth'))->getValue($narrowed->parser()));
        $this->assertSame($narrowed, $versions->regexFor(TargetConstraint::phpFrom(80205, 80250)));
    }

    /**
     * A pattern nothing constrains is judged for every version of the
     * range, one a guard covers for those the guard keeps, and one no
     * version of the range runs for none.
     */
    #[Test]
    public function test_a_guard_keeps_the_versions_it_covers(): void
    {
        $regex = Regex::create(['cache' => null]);
        $target = ProjectTarget::fromSources(['composer.json' => '>=8.2 <8.5'], [], null, [], []);
        $server = $regex->withTarget($target->target());
        $versions = new PatternVersions($server, $target->judgedRange($regex->parser()));

        $this->assertTrue($versions->areSeveral());
        $this->assertSame($server, $versions->regexFor(null));
        $this->assertSame([803, 804], self::minorsOf($versions->rangeFor(null)));

        $guard = TargetConstraint::phpFrom(80300, null);
        $this->assertSame(80300, $versions->regexFor($guard)?->target()->phpVersionId);
        $this->assertSame([804], self::minorsOf($versions->rangeFor($guard)));

        $this->assertNull($versions->regexFor(TargetConstraint::phpFrom(80500, null)));
        $this->assertSame([], $versions->rangeFor(TargetConstraint::phpFrom(80500, null)));
    }

    /**
     * Without a range, every pattern is judged by the server's Regex, a
     * marker around it or not.
     */
    #[Test]
    public function test_one_version_is_judged_whatever_the_marker_keeps(): void
    {
        $regex = Regex::create(['cache' => null]);
        $versions = new PatternVersions($regex, null);

        $this->assertFalse($versions->areSeveral());
        $this->assertSame($regex, $versions->regexFor(null));
        $this->assertSame($regex, $versions->regexFor(TargetConstraint::phpFrom(80500, null)));
        $this->assertSame([], $versions->rangeFor(TargetConstraint::phpFrom(80500, null)));
    }

    /**
     * @param list<RegexParser> $parsers
     *
     * @return list<int> the minor each parser reads for, as 804, once each
     */
    private static function minorsOf(array $parsers): array
    {
        return array_values(array_unique(array_map(static fn (RegexParser $parser): int => intdiv($parser->target()->phpVersionId, 100), $parsers)));
    }
}
