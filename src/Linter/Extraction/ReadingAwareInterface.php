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

namespace PHPRegex\Linter\Extraction;

use PHPRegex\Linter\PatternOccurrence;

/**
 * An extractor that can say, besides the patterns and the arguments, which
 * literals a call may read through a name and that no occurrence gives: the
 * call adds modifiers known at run time only, its function is known at run
 * time only, it joins the literal to more text, or it reads the default of a
 * parameter. The lint run asks for them: a rewrite of such a literal would
 * change a pattern the run does not see.
 *
 * @internal
 */
interface ReadingAwareInterface extends ArgumentAwareInterface
{
    /**
     * What extractWithArguments() returns, in the same order, and one
     * PatternOccurrence::read() for each of those literals and each way it
     * is read.
     *
     * @param array<string> $files List of PHP file paths to analyze
     *
     * @return list<PatternOccurrence>
     */
    public function extractWithReadings(array $files): array;
}
