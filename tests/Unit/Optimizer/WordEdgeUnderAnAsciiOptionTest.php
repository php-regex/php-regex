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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\EngineProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under "(?aW)" PCRE2 keeps the "\b" of "[[:<:]]" and "[[:>:]]" to ASCII and
 * looks at a word character of Unicode: "\b(?=\w)" and "\b(?<=\w)" look at one
 * of ASCII there.
 */
final class WordEdgeUnderAnAsciiOptionTest extends TestCase
{
    /**
     * @param string $written what the optimizer writes
     * @param string $modern  what the Modernizer writes
     * @param string $spelled the pattern with its edges spelled with "\w"
     * @param int    $found   what $spelled finds in the subject, where the others find one match
     */
    #[Test]
    #[DataProvider('provideEdges')]
    public function test_an_edge_is_not_spelled_with_a_word_character_of_ascii(string $pattern, string $written, string $modern, string $spelled, string $subject, int $found): void
    {
        if (PcreTarget::runtime()->supports(PcreFeature::AsciiOptions)) {
            $this->assertSame([1, 1, 1, $found], [preg_match($pattern, $subject), preg_match($written, $subject), preg_match($modern, $subject), preg_match($spelled, $subject)]);
            $this->assertSame([0, 0, 0], [preg_match($pattern, '- -'), preg_match($written, '- -'), preg_match($modern, '- -')]);
        }
        $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::AsciiOptions), EngineProbe::compiles($pattern));

        $parser = RegexParser::create(['cache' => null, 'pcre_version' => '10.50']);
        foreach ([true, false] as $isChecked) {
            $this->assertSame($written, (new Optimizer($parser))->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $isChecked))->optimized);
        }
        $this->assertSame($modern, $parser->parse($pattern)->accept(new Modernizer($parser->target()))->accept(new PatternPrinter()));
    }

    /**
     * @return iterable<string, array{pattern: string, written: string, modern: string, spelled: string, subject: string, found: int}>
     */
    public static function provideEdges(): iterable
    {
        yield 'the end of a word' => ['pattern' => '/(?aW)(?:é)[[:>:]]/u', 'written' => '/(?aW)é[[:>:]]/u', 'modern' => '/(?aW)(?:é)[[:>:]]/u', 'spelled' => '/(?aW)é\b(?<=\w)/u', 'subject' => 'éa', 'found' => 0];
        yield 'the end of a word, under every option of ASCII' => ['pattern' => '/(?a)(?:é)[[:>:]]/u', 'written' => '/(?a)é[[:>:]]/u', 'modern' => '/(?a)(?:é)[[:>:]]/u', 'spelled' => '/(?a)é\b(?<=\w)/u', 'subject' => 'éa', 'found' => 0];
        yield 'the end of a word, under the properties of Unicode' => ['pattern' => '/(*UTF)(*UCP)(?aW)(?:é)[[:>:]]/', 'written' => '/(*UTF)(*UCP)(?aW)é[[:>:]]/', 'modern' => '/(*UTF)(*UCP)(?aW)(?:é)[[:>:]]/', 'spelled' => '/(*UTF)(*UCP)(?aW)é\b(?<=\w)/', 'subject' => 'éa', 'found' => 0];
        yield 'the end of a word, in a group that takes the option off after it' => ['pattern' => '/(?aW:é[[:>:]])(?:a)/u', 'written' => '/(?aW:é[[:>:]])a/u', 'modern' => '/(?aW:é[[:>:]])(?:a)/u', 'spelled' => '/(?aW:é\b(?<=\w))a/u', 'subject' => 'éa', 'found' => 0];
        yield 'the end of a word, laid out' => ['pattern' => '/(?aW) (?:é) [[:>:]]/xu', 'written' => '/(?aW) é [[:>:]]/xu', 'modern' => '/(?aW) (?:é) [[:>:]]/xu', 'spelled' => '/(?aW) é \b(?<=\w)/xu', 'subject' => 'éa', 'found' => 0];
        yield 'the end of a word, beside a flag nothing reads and an idle backslash' => ['pattern' => '/(?aW)é[[:>:]]a\%/su', 'written' => '/(?aW)é[[:>:]]a%/u', 'modern' => '/(?aW)é[[:>:]]a\%/su', 'spelled' => '/(?aW)é\b(?<=\w)a%/u', 'subject' => 'éa%', 'found' => 0];
        // A lookahead of a type the option keeps to ASCII holds the pattern back.
        yield 'the start of a word' => ['pattern' => '/(?aW)[[:<:]](?:é)/u', 'written' => '/(?aW)[[:<:]](?:é)/u', 'modern' => '/(?aW)[[:<:]](?:é)/u', 'spelled' => '/(?aW)\b(?=\w)é/u', 'subject' => 'aé', 'found' => 0];
        yield 'the end of a word, where digits alone are kept to ASCII' => ['pattern' => '/(?aD)(?:é)[[:>:]]/u', 'written' => '/(?aD)é[[:>:]]/u', 'modern' => '/(?aD)é\b(?<=\w)/u', 'spelled' => '/(?aD)é\b(?<=\w)/u', 'subject' => 'é a', 'found' => 1];
    }
}
