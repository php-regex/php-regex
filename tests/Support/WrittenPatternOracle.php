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

namespace PHPRegex\Tests\Support;

/**
 * The oracle of a translation whose syntax PCRE reads as well: what
 * preg_match() finds with the source, it finds with the pattern written,
 * read under the flags of the source.
 */
trait WrittenPatternOracle
{
    /**
     * What preg_match() finds in the subject, null for no match.
     */
    private function pcreMatch(string $pattern, string $subject): ?string
    {
        $found = preg_match($pattern, $subject, $matches);
        $this->assertNotFalse($found, 'Oracle: PCRE does not compile '.$pattern.'.');

        return 1 === $found ? $matches[0] : null;
    }

    /**
     * @param list<string> $subjects
     */
    private function assertPcreReadsTheWrittenPatternAlike(string $source, string $written, array $subjects): void
    {
        $delimiter = current(array_filter(['/', '#', '~', '%', '!', '@', ';'], static fn (string $delimiter): bool => !str_contains($written, $delimiter)));
        $this->assertIsString($delimiter, 'No delimiter is left for '.$written.'.');
        $flags = substr($source, (int) strrpos($source, $source[0]) + 1);

        foreach ($subjects as $subject) {
            $this->assertSame($this->pcreMatch($source, $subject), $this->pcreMatch($delimiter.$written.$delimiter.$flags, $subject), \sprintf('Oracle: %s written %s, on %s.', $source, $written, json_encode($subject)));
        }
    }
}
