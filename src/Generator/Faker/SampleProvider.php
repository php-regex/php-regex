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

namespace PHPRegex\Generator\Faker;

use Faker\Generator;
use Faker\Provider\Base;
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\RegexParser;

/**
 * A Faker provider of the strings a pattern matches, and of the near misses
 * it refuses, each checked by PCRE2's interpreter, the running one:
 *
 *     $faker->addProvider(new SampleProvider($faker));
 *     $faker->regexSample('/^[A-Z]{3}-\d{4}$/');   // "QKD-0482"
 *     $faker->regexNearMiss('/^[A-Z]{3}-\d{4}$/'); // "QKD-048"
 *
 * Each string takes one number of Faker's random source and is drawn from
 * it: a seeded Faker repeats its strings, and what it draws after one does
 * not depend on the pattern. The formatters work under unique(): a class
 * gives any of the printable characters it holds, and a letter either case
 * under "i", so two strings of one pattern differ where it lets them. A
 * pattern is read once while its strings are asked for in a row.
 *
 * It needs fakerphp/faker, which the package suggests and does not require.
 */
final class SampleProvider extends Base
{
    private SampleGenerator $samples;

    /**
     * @param RegexParser|null $parser Reads and judges every pattern; one for the running PHP when null
     */
    public function __construct(Generator $generator, ?RegexParser $parser = null)
    {
        parent::__construct($generator);

        $this->samples = new SampleGenerator($parser);
    }

    /**
     * A string the pattern matches, which holds the length asked for,
     * counted as the pattern counts it: in characters under "u", in bytes
     * otherwise. The length is the string's: the match, and the text an
     * assertion reads around it.
     *
     * @param string   $regex     The delimited pattern
     * @param int      $minLength The fewest characters the string holds, 1,048,576 at most
     * @param int|null $maxLength The most characters it holds; any number when null
     *
     * @throws ParserException           when the pattern does not parse
     * @throws LimitException            when the pattern passes a limit of the parser
     * @throws SampleGenerationException as SampleGenerator::generate() throws it
     */
    public function regexSample(string $regex, int $minLength = 0, ?int $maxLength = null): string
    {
        return $this->seeded(true)->generate($regex, $minLength, $maxLength);
    }

    /**
     * A string the pattern refuses, one edit away from a string it matches,
     * which holds the length asked for. A pattern with no such string
     * throws: no other string is given in its place.
     *
     * @param string   $regex     The delimited pattern
     * @param int      $minLength The fewest characters the string holds, 1,048,576 at most
     * @param int|null $maxLength The most characters it holds; any number when null
     *
     * @throws ParserException           when the pattern does not parse
     * @throws LimitException            when the pattern passes a limit of the parser
     * @throws SampleGenerationException as SampleGenerator::generateNearMiss() throws it
     */
    public function regexNearMiss(string $regex, int $minLength = 0, ?int $maxLength = null): string
    {
        return $this->seeded()->generateNearMiss($regex, $minLength, $maxLength);
    }

    /**
     * The generator of the next string, seeded with one number of Faker's
     * random source; it keeps what the last one read of its pattern. A
     * sample is drawn wider than SampleGenerator::generate() draws it: a
     * class gives any of the printable characters it holds, a letter
     * either case under "i", so that the strings of one pattern differ as
     * unique() needs them to.
     */
    private function seeded(bool $wider = false): SampleGenerator
    {
        return $this->samples = $this->samples->seededWith(self::numberBetween(), $wider);
    }
}
