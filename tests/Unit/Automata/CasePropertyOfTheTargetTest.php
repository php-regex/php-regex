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
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Up to PCRE2 10.44 a case property holds under i what it holds without it:
 * "[\p{Lu}]" does not match "a". Two languages are compared as the target
 * reads them, behind "(*NO_JIT)" too, whatever the running release.
 */
final class CasePropertyOfTheTargetTest extends TestCase
{
    #[Test]
    #[DataProvider('provideStartOptions')]
    public function test_a_case_property_is_compared_as_the_target_reads_it(string $startOptions): void
    {
        $upper = '/'.$startOptions.'^[\p{Lu}]$/iuD';
        $notUpper = '/'.$startOptions.'^[\P{Lu}]$/iuD';
        $newer = PcreTarget::runtime()->pcreAtLeast('10.45');
        $this->assertSame($newer ? 1 : 0, preg_match($upper, 'a'), 'Oracle: '.\PCRE_VERSION);
        $this->assertSame($newer ? 0 : 1, preg_match($notUpper, 'a'), 'Oracle: '.\PCRE_VERSION);

        foreach ([['8.3', '10.42', false], ['8.5', '10.44', false], ['8.4', '10.50', true]] as [$php, $pcre, $holdsSmall]) {
            $solver = new LanguageSolver(RegexParser::create(['php_version' => $php, 'pcre_version' => $pcre, 'cache' => null]));

            $this->assertSame($holdsSmall, $solver->subsetOf('/^[a-z]$/uD', $upper)->isSubset, $pcre);
            $this->assertSame($holdsSmall, $solver->intersection($notUpper, '/^[a-z]$/uD')->isEmpty, $pcre);
        }
    }

    /**
     * @return iterable<string, array{startOptions: string}>
     */
    public static function provideStartOptions(): iterable
    {
        yield 'no start option' => ['startOptions' => ''];
        yield 'the interpreter' => ['startOptions' => '(*NO_JIT)'];
        yield 'another start option' => ['startOptions' => '(*ANYCRLF)'];
    }
}
