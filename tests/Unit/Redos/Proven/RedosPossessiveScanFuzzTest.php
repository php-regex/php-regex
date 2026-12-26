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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\PnfaBuilder;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The repeats the library lists as made possessive, held to the engine on
 * random patterns: each one listed is written with an explicit "+", and the
 * pattern run under "(*NO_AUTO_POSSESS)". It then matches what the pattern
 * as written matches with auto-possession, on every short subject, or the
 * list names a repeat too many or misses one.
 *
 * The patterns come from a fixed seed, the same on every PHP version: a
 * linear congruential generator, not mt_rand(). A pattern the running PCRE2
 * refuses, or whose repeats the library does not tell, is left out, and
 * each family counts what it compared: conditions, repeated or not, and
 * options set in a branch are among its shapes, not left to chance.
 *
 * Both sides run in the interpreter, "(*NO_JIT)".
 */
final class RedosPossessiveScanFuzzTest extends TestCase
{
    private const SEED = 20261225;

    /**
     * The alphabet of the subjects: the two letters the patterns read, one
     * in its other case, and what "\h" and "\R" read.
     */
    private const ALPHABET = ['a', 'b', 'A', "\n"];

    private const LONGER_SUBJECTS = ['aaaaa', 'aaaab', 'AaAaA', 'aabaa', 'baaaa', 'ababa', 'baaba', "aa\naa", "\n\n\n\n\n", '  a  ', 'aa aa', 'bbbaaa', 'baaaaaa'];

    /**
     * What a repeat may be compared with past a part it reads apart: the
     * shapes that make a repeat possessive beside one of its characters.
     */
    private const SKIPPED = ['(?:b)?+', '(?:A)?+', '(?:B)?+', '(?>|b)', '(?:\h)?+', '(?i:b)?+', '(?>(?:b|c)*)', '(?:.)?+', '(?:[bb])?+'];

    private const REPEATED = ['a*', 'a+', 'a?', 'a{0,2}', 'a{2,}', 'A*', '[ab]+', '[aa]*', '[aA]*', '[^b]*', '[^bb]+', 'b*', '\R*', '\w+', 'a*?'];

    private const REPEATS = ['+', '*', '?', '{1}', '{2}', '{1,}', '{1,2}', '{0,2}', '{0}', '++', '?+', '{1,2}+', '{2}+', '+?'];

    private const OPTIONS = ['(?i)', '(?i)', '(?-i)', '(?s)', '(?U)', '(?^)', '(?x)'];

    private int $state = self::SEED;

    /**
     * @param int $least the patterns at least with a repeat made possessive beside what it reads
     */
    #[Test]
    #[DataProvider('provideFamilies')]
    public function test_the_repeats_listed_as_possessive_are_those_the_engine_makes_so(string $family, int $patterns, int $least): void
    {
        $this->state = self::SEED;
        $parser = RegexParser::create(['cache' => null]);
        $subjects = self::subjects();
        $listed = 0;
        $wrong = [];
        for ($count = 0; $count < $patterns; $count++) {
            $body = $this->body($family);
            $flags = $this->pick(['', '', 'i', 's']);
            // An oracle that compiles nothing says nothing: the engine reads
            // each pattern compared.
            if (false === @preg_match('/'.$body.'/'.$flags, '')) {
                continue;
            }

            try {
                $possessive = self::writtenPossessive($parser, $body, $flags);
            } catch (ModelLimitException) {
                continue;
            }

            $listed += $possessive === $body ? 0 : 1;
            foreach ($subjects as $subject) {
                $engine = @preg_match('/(*NO_JIT)'.$body.'/'.$flags, $subject, $match);
                $library = @preg_match('/(*NO_JIT)(*NO_AUTO_POSSESS)'.$possessive.'/'.$flags, $subject, $read);
                if ($engine !== $library || $match !== $read) {
                    $wrong[] = \sprintf('/%s/%s read as /%s/ on %s: the engine finds %s, the library %s', $body, $flags, $possessive, json_encode($subject), json_encode($match), false === $library ? 'an error' : json_encode($read));

                    break;
                }
            }
        }

        $this->assertSame([], \array_slice($wrong, 0, 10), \sprintf('%d patterns of %d are not read as the engine reads them.', \count($wrong), $patterns));
        $this->assertGreaterThanOrEqual($least, $listed, 'The family holds repeats made possessive.');
    }

    /**
     * @return iterable<string, array{family: string, patterns: int, least: int}>
     */
    public static function provideFamilies(): iterable
    {
        yield 'groups and alternations' => ['family' => 'group', 'patterns' => 500, 'least' => 50];
        yield 'conditions, their branches and what follows them' => ['family' => 'condition', 'patterns' => 500, 'least' => 50];
        yield 'conditions repeated' => ['family' => 'repeated condition', 'patterns' => 500, 'least' => 50];
        yield 'options set in a branch' => ['family' => 'option', 'patterns' => 700, 'least' => 50];
        yield 'what PCRE2 skips, or calls' => ['family' => 'skipped', 'patterns' => 500, 'least' => 50];
    }

    /**
     * A pattern body: a group a condition may test, then the shape of the
     * family around repeats that stand before what they may skip.
     */
    private function body(string $family): string
    {
        $head = $this->pick(['^(b)?', '^(b)?', '^(a)?', '^(?:(a)|b)', '^(b)?c?', '(b)?']);
        $shape = match ($family) {
            'condition' => $this->condition(2),
            'repeated condition' => $this->condition(1).$this->pick(self::REPEATS),
            'option' => $this->scoped(),
            'skipped' => $this->pick(self::REPEATED).$this->unread().$this->pick(self::SKIPPED).$this->pick(['a', 'A', 'b']),
            default => $this->group(2),
        };

        return $head.$this->pick(['', '', $this->repeat()]).$shape.$this->pick(['', $this->repeat(), $this->pick(self::SKIPPED)]).$this->pick(['a', 'a', 'b', '', '$', 'A']);
    }

    /**
     * A repeat of one character, what it may skip, and what it may read.
     */
    private function repeat(): string
    {
        return $this->pick(self::REPEATED).$this->pick([...self::SKIPPED, '', '']).$this->pick(['a', 'a', 'b', '', 'A', '\R', '.']);
    }

    private function group(int $depth): string
    {
        $branches = [];
        for ($count = $this->number(3); $count >= 0; $count--) {
            $branches[] = 0 === $depth ? $this->repeat() : $this->pick([$this->repeat(), $this->repeat().$this->pick(['a', 'b']), $this->group($depth - 1), '']);
        }

        return $this->pick(['(?:', '(?:', '(', '(?>', '(?|', '(?i:']).implode('|', $branches).')'.$this->pick(['', '', ...self::REPEATS]);
    }

    private function condition(int $depth): string
    {
        $branch = fn (): string => $this->pick(['', $this->pick(self::OPTIONS)]).$this->pick([$this->repeat(), $this->repeat(), $this->repeat().$this->repeat(), 'z', '', 0 === $depth ? 'b' : $this->condition($depth - 1), 0 === $depth ? 'c' : $this->group($depth - 1)]);

        return '(?('.$this->pick(['1', '1', '1', '?=a', '?!b', '?=(?i)A']).')'.$branch().$this->pick(['', '|', '|']).')';
    }

    /**
     * An option set in a branch, a group or an assertion, then a repeat that
     * stands inside its scope or past it.
     */
    private function scoped(): string
    {
        $option = $this->pick(self::OPTIONS);
        $set = $this->pick(['z', 'b', '']);
        $run = $this->repeat();

        return $this->pick([
            '(?(1)'.$option.$set.'|'.$run.')',
            '(?(1)'.$set.$option.'|'.$run.')',
            '(?(1)'.$run.'|'.$option.$set.')'.$this->repeat(),
            '(?(1)'.$option.'(?(1)'.$set.'|'.$run.')|'.$this->repeat().')',
            '(?:'.$option.$set.'|'.$run.')',
            '(?:'.$option.$set.'|'.$run.')'.$this->pick(self::REPEATS).$this->repeat(),
            '(?|'.$option.'(z)|'.$run.')',
            '(?(DEFINE)'.$option.$set.')'.$run,
            '(?(?=a)'.$option.$set.'|'.$run.')',
            '(?='.$option.$this->pick(['a', 'b', '']).')'.$run,
            '(?>'.$option.$set.'|'.$run.')',
        ]);
    }

    /**
     * What stands between a repeat and what it may skip: nothing PCRE2
     * writes, or something it does not compare.
     */
    private function unread(): string
    {
        return $this->pick([
            '(?(1)b){0}', '(?1){0}', '(?(DEFINE)b){0}', '(*sr:b){0}', '\1{0}', '(?:b){0}', 'b{0}', '(?=b){0}', '[bc]{0}',
            '(?(DEFINE)b)', '(?(DEFINE)b)+', '(?C1)', '(?#c)', '(?i)', '(?:)', '()', '(?=)', '\b', '(?:b)*', '(?:b?)*', '(?>b)*', '(?>b)*+',
        ]);
    }

    /**
     * The body with each repeat the library lists written possessive: "a*?"
     * is greedy under U, and its possessive form "a*+".
     *
     * @throws ModelLimitException
     */
    private static function writtenPossessive(RegexParser $parser, string $body, string $flags): string
    {
        $pnfa = (new PnfaBuilder($parser->parse('/'.$body.'/'.$flags), new Budget(2_500_000, 50_000), 16, endsAtTheUnread: true))->build()[0];
        $ends = $pnfa->madePossessive;
        rsort($ends);
        foreach ($ends as $end) {
            $body = substr($body, 0, str_ends_with(substr($body, 0, $end), '*?') ? $end - 1 : $end).'+'.substr($body, $end);
        }

        return $body;
    }

    /**
     * Every subject of the alphabet up to four characters, and a few longer.
     *
     * @return list<string>
     */
    private static function subjects(): array
    {
        $subjects = $last = [''];
        for ($length = 1; $length <= 4; $length++) {
            $next = [];
            foreach ($last as $subject) {
                foreach (self::ALPHABET as $character) {
                    $next[] = $subject.$character;
                }
            }

            $subjects = [...$subjects, ...$next];
            $last = $next;
        }

        return [...$subjects, ...self::LONGER_SUBJECTS];
    }

    /**
     * @param non-empty-list<string> $choices
     */
    private function pick(array $choices): string
    {
        return $choices[$this->number(\count($choices))];
    }

    /**
     * A number from 0 to one less than the bound, from the high bits of the
     * generator: its low bits repeat in short cycles.
     */
    private function number(int $bound): int
    {
        $this->state = ($this->state * 1_103_515_245 + 12_345) % 2_147_483_648;

        return ($this->state >> 12) % $bound;
    }
}
