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

namespace PHPRegex\Toolkit\Console;

use PHPRegex\Linter\Formatter\AnsiMarkup;
use PHPRegex\Linter\Formatter\CommandLayout;

/**
 * What a command needs to know of the console it writes to: whether its
 * standard output takes colours, and its error output, each on its own (a
 * terminal beside a redirected file), whether it is verbose, and whether
 * the screen keeps its banner and steps (the binary's --no-visuals leaves
 * them out). Every front end writes the text as it is given: the colours
 * are ANSI codes already, so the binary and the Symfony and Laravel
 * consoles print the same bytes.
 *
 * @internal
 */
final class ConsoleContext
{
    /**
     * Whether the error output takes colours.
     */
    public readonly bool $errorsDecorated;

    /**
     * @param bool|null $errorsDecorated whether the error output takes colours; null, as the standard output does
     */
    public function __construct(
        public readonly bool $decorated,
        public readonly bool $verbose = false,
        public readonly bool $visuals = true,
        ?bool $errorsDecorated = null,
    ) {
        $this->errorsDecorated = $errorsDecorated ?? $decorated;
    }

    /**
     * The markup of a line written to the error output: an error, a
     * warning, a notice.
     */
    public function errorMarkup(): AnsiMarkup
    {
        return new AnsiMarkup($this->errorsDecorated);
    }

    public function layout(): CommandLayout
    {
        return new CommandLayout(new AnsiMarkup($this->decorated), $this->visuals);
    }

    /**
     * The layout without banner, steps or patterns, for a run whose answer
     * is a document of another kind (HTML) or that failed before it.
     */
    public function bareLayout(): CommandLayout
    {
        return new CommandLayout(new AnsiMarkup($this->decorated), false);
    }
}
