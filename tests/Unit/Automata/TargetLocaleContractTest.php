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

namespace PHPRegex\Tests\Unit\Automata;

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A target that names no locale is read under C's tables: PHP compiles with
 * PCRE2's own tables from its start, under "C" or "C.UTF-8", until a program
 * calls setlocale(). A program that does names its locale in the target,
 * which is then read under that locale's tables.
 */
final class TargetLocaleContractTest extends TestCase
{
    use InstalledLocales;

    private const LATIN1 = 'fr_FR.ISO8859-1';

    /**
     * Run apart: a fresh PHP has called no setlocale(), so its default
     * target is the one a program that names no locale gets.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_a_target_that_names_no_locale_reads_the_c_tables(): void
    {
        $this->assertSame(0, preg_match('/\w/', "\xE9"), 'Oracle: PHP starts with no byte past ASCII in \w.');
        $this->assertSame(0, preg_match('/[a-zA-Z0-9_]/', "\xE9"));
        $this->assertSame(1, preg_match('/\w/', '_'));

        $parser = RegexParser::create(['cache' => null]);
        $result = (new LanguageSolver($parser))->matchEquivalent('/\w/', '/[a-zA-Z0-9_]/');

        $this->assertSame('C', $parser->target()->locale);
        $this->assertSame('C', $result->target->locale);
        $this->assertTrue($result->isEquivalent);
    }

    #[Test]
    public function test_a_target_that_names_a_latin1_locale_reads_its_tables(): void
    {
        $this->requiresLocale(self::LATIN1, '/\w/ on "\xE9"');

        $found = new \ArrayObject();
        CharacterTables::under(self::LATIN1, static function () use ($found): void {
            $found['word'] = preg_match('/\w/', "\xE9");
            $found['class'] = preg_match('/[a-zA-Z0-9_]/', "\xE9");
        });
        $this->assertSame(['word' => 1, 'class' => 0], $found->getArrayCopy(), 'Oracle: under a Latin-1 locale, \w holds "\xE9".');

        $result = (new LanguageSolver(RegexParser::create(['cache' => null, 'locale' => self::LATIN1])))->matchEquivalent('/\w/', '/[a-zA-Z0-9_]/');

        $this->assertSame(self::LATIN1, $result->target->locale);
        $this->assertFalse($result->isEquivalent);
    }
}
