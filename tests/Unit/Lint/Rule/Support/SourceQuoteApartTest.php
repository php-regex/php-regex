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

namespace PHPRegex\Tests\Unit\Lint\Rule\Support;

use PHPRegex\Linter\Rule\GroupIndex;
use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Linter\Rule\PatternInfo;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two branches that read alike for the columns a quote holds are quoted
 * from a little before where they part: the context kept before that place
 * never hides it, and an escape is never cut.
 */
final class SourceQuoteApartTest extends TestCase
{
    /**
     * @param array{string, string} $quotes
     */
    #[Test]
    #[DataProvider('provideBranchesThatPartLate')]
    public function test_two_branches_are_quoted_from_where_they_part(string $body, array $quotes): void
    {
        $this->assertNotFalse(@preg_match('/'.$body.'/', ''), 'Oracle: PCRE2 compiles '.json_encode($body).'.');

        $tree = Regex::create(['cache' => null])->parse('/'.$body.'/');
        $this->assertInstanceOf(SequenceNode::class, $tree->pattern);
        $group = $tree->pattern->children[1];
        $this->assertInstanceOf(GroupNode::class, $group);
        $alternation = $group->child;
        $this->assertInstanceOf(AlternationNode::class, $alternation);

        $context = new LintContext(
            new PatternInfo($tree->flags, $tree->delimiter, $body, false, $body),
            new GroupIndex(0, [], [], [], false),
            new CharSetAnalyzer($tree->flags),
        );

        $this->assertSame($quotes, SourceQuote::apart($alternation->alternatives[0], $alternation->alternatives[1], $context));
    }

    /**
     * @return iterable<string, array{body: string, quotes: array{string, string}}>
     */
    public static function provideBranchesThatPartLate(): iterable
    {
        $name = 'abcdefghijklmnopqrstuvwxyzabcd';
        $run = str_repeat('a', 30);

        // The escape before the place is wider than the context kept: it
        // is left out, not cut, and the quotes start where they part.
        yield 'after a reference wider than the context kept' => [
            'body' => \sprintf('(?<%1$s>x)?(?:%2$s\k<%1$s>a|%2$s\k<%1$s>a?)', $name, $run),
            'quotes' => ['…a', '…a?'],
        ];
        // A narrow escape before the place is kept whole.
        yield 'after a reference narrower than the context kept' => [
            'body' => \sprintf('(?<n>x)?(?:%1$s\k<n>a|%1$s\k<n>a?)', $run),
            'quotes' => ['…aa\k<n>a', '…aa\k<n>a?'],
        ];
    }
}
