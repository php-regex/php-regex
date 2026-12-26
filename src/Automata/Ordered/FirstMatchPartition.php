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

namespace PHPRegex\Automata\Ordered;

use PHPRegex\Automata\Builder\NfaComposer;
use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\Exception\IncompatibleArgumentException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Model\Nfa;
use PHPRegex\Automata\Model\NfaState;
use PHPRegex\Automata\Model\NfaTransition;
use PHPRegex\Automata\Model\PackedNfa;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Solver\LazyDfa;
use PHPRegex\Automata\Solver\ProductSearch;
use PHPRegex\Automata\Unicode\CodePointHelper;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Parser\Hir\CharSet;

/**
 * The strings each candidate of an ordered list keeps when the first one
 * that matches takes the string, as a router takes a request or a firewall
 * an access rule: Eff(i) = L(i) \ (L(1) ∪ ... ∪ L(i - 1)).
 *
 * A candidate no single earlier one holds may still be held by several
 * together: "/a/[0-9]+" and "/a/[a-z]+" before "/a/[a-z0-9]+" leave it
 * nothing. The union is read over the earlier candidates that share a
 * string with it only, the others taking none of its strings, and the
 * difference walks the candidate's NFA against that union determinized
 * as it is reached.
 *
 * A candidate is the tuples of patterns it takes, one pattern per field:
 * the fields are joined by a separator past Unicode (NfaComposer), never
 * through the text of the patterns, and the tuples united. A candidate
 * given as null may take nothing (a route with a condition, a rule matched
 * on an IP): it shadows nothing and gets no cell. A candidate the solver
 * gives up on shadows nothing either, and the later ones it may take a
 * string of name it (FirstMatchCell::$notCompared), as one said reachable
 * names those that may take more than they do for certain. One that reads
 * a field as UTF-8 in a tuple and past ASCII as bytes in another is
 * compared with no other: the byte 0xE9 and "é" would be one character to
 * the NFA of both.
 */
final class FirstMatchPartition
{
    private const MAX_ASCII = 127;
    private const MAX_BYTE = 255;

    /**
     * @var array<string, Nfa|ComplexityException|SemanticErrorException> each pattern read once, the refusal kept as the NFA is
     */
    private array $nfas = [];

    /**
     * @var array<string, array<string, bool>> whether some string may match two patterns, by the one then the other
     */
    private array $meetings = [];

    private readonly LanguageSolver $solver;

    private readonly SolverOptions $options;

    /**
     * @param LanguageSolver|null $solver  reads the patterns, for the PHP and PCRE2 target of its parser; a default solver when null
     * @param SolverOptions|null  $options the limits of the search; the default ones when null
     */
    public function __construct(?LanguageSolver $solver = null, ?SolverOptions $options = null)
    {
        $this->solver = $solver ?? new LanguageSolver();
        $this->options = $options ?? new SolverOptions();
    }

    /**
     * @param list<FirstMatchCandidate|null> $candidates in the order they are tried; null for one that may take nothing
     *
     * @throws IncompatibleArgumentException When the tuples do not all hold the same number of fields
     *
     * @return array<int, FirstMatchCell> by the place of each candidate in the list, null ones left out
     */
    public function partition(array $candidates): array
    {
        $composer = new NfaComposer();
        $arity = null;
        /** @var array<int, array{Nfa|null, array<int, bool>|null, string|null}> $built */
        $built = [];
        foreach ($candidates as $index => $candidate) {
            if (null !== $candidate) {
                $built[$index] = $this->build($candidate->takes, $composer, $arity);
                foreach ($candidate->mayTake ?? [] as $tuple) {
                    $arity = self::arityOf($tuple, $arity);
                }
            }
        }

        $cells = [];
        foreach ($built as $index => $taken) {
            $given = $candidates[$index];
            \assert(null !== $given);
            [$kept, $unicode, $refused] = null === $given->keeps ? $taken : $this->build($given->keeps, $composer, $arity);
            if (null === $kept && null === $refused) {
                $cells[$index] = new FirstMatchCell($index, false, null);

                continue;
            }

            $rivals = self::those($given->rivals ?? array_keys($candidates), static fn (int $j): bool => $j < $index && isset($built[$j]));
            // All that is asked of the rivals field by field, for this
            // candidate, counts against the limits of one comparison.
            $search = new SharedStringSearch($this->options);
            $answers = [];
            if (null === $kept) {
                $cells[$index] = new FirstMatchCell($index, null, null, refused: $refused, notCompared: $this->mayTakeFrom($given, $candidates, $rivals, $search, $answers));

                continue;
            }

            $read = self::those($rivals, static fn (int $j): bool => null !== $built[$j][0]);
            // One that takes no string for certain may take some.
            $unreadRivals = self::those($rivals, static fn (int $j): bool => null === $built[$j][0] && (null !== $built[$j][2] || null !== $candidates[$j]?->mayTake));
            $notCompared = $this->mayTakeFrom($given, $candidates, $unreadRivals, $search, $answers);

            try {
                $cell = null === $unicode
                    ? $this->cellOfTwoEncodings($index, $given->keeps ?? $given->takes, $read, $composer, $notCompared)
                    : $this->cell($index, $kept, $unicode, $read, $built, $composer, $notCompared, $answers);
                $cells[$index] = true === $cell->reachable ? $this->withThoseThatMayTakeMore($cell, $given, $candidates, $read, $search) : $cell;
            } catch (ComplexityException $exception) {
                // The comparison answered for what each one takes for certain.
                $answers = array_filter($answers, static fn (bool $takes, int $j): bool => $takes || null === $candidates[$j]?->mayTake, \ARRAY_FILTER_USE_BOTH);
                $cells[$index] = new FirstMatchCell($index, null, null, refused: $exception->getMessage(), notCompared: $this->mayTakeFrom($given, $candidates, $rivals, $search, $answers));
            }
        }

        return $cells;
    }

    /**
     * The cell of a candidate said reachable past what the rivals take for
     * certain, naming those that may take more of its strings.
     *
     * @param list<FirstMatchCandidate|null> $candidates
     * @param list<int>                      $rivals     the places of the rivals the solver reads
     */
    private function withThoseThatMayTakeMore(FirstMatchCell $cell, FirstMatchCandidate $candidate, array $candidates, array $rivals, SharedStringSearch $search): FirstMatchCell
    {
        $mayTakeMore = self::those(array_values(array_diff($rivals, $cell->unread)), static fn (int $j): bool => null !== $candidates[$j]?->mayTake);
        if ([] === $mayTakeMore) {
            return $cell;
        }

        $answers = [];
        $named = [...$cell->notCompared, ...$this->mayTakeFrom($candidate, $candidates, $mayTakeMore, $search, $answers)];
        sort($named);

        return new FirstMatchCell($cell->index, $cell->reachable, $cell->example, $cell->takenBy, $cell->unread, notCompared: $named);
    }

    /**
     * The rivals that may take a string the candidate keeps, read on each
     * field alone: a field both are read on and share no string of keeps
     * two tuples apart, whatever the solver says of the others. Once the
     * budget of the search is spent, each one left is named unasked.
     *
     * @param list<FirstMatchCandidate|null> $candidates
     * @param list<int>                      $rivals     the places of the rivals in the list
     * @param array<int, bool>               $answers    whether each rival may, by its place: what is known, and what this call learns
     *
     * @return list<int>
     */
    private function mayTakeFrom(FirstMatchCandidate $candidate, array $candidates, array $rivals, SharedStringSearch $search, array &$answers): array
    {
        $spent = false;
        foreach ($rivals as $j) {
            try {
                $answers[$j] ??= $spent || $this->mayTakeAString($candidates[$j]->mayTake ?? $candidates[$j]->takes ?? [], $candidate->keeps ?? $candidate->takes, $search);
            } catch (ComplexityException) {
                $answers[$j] = $spent = true;
            }
        }

        return self::those($rivals, static fn (int $j): bool => $answers[$j]);
    }

    /**
     * The places that pass: the list itself where all do, so that the cells
     * of a collection nothing is read of hold no copy of it.
     *
     * @param list<int>           $places
     * @param \Closure(int): bool $pass
     *
     * @return list<int>
     */
    private static function those(array $places, \Closure $pass): array
    {
        $passing = array_filter($places, $pass);

        return \count($passing) === \count($places) ? $places : array_values($passing);
    }

    /**
     * @param list<list<string>> $taken
     * @param list<list<string>> $kept
     *
     * @throws ComplexityException When the budget of the search is spent
     */
    private function mayTakeAString(array $taken, array $kept, SharedStringSearch $search): bool
    {
        foreach ($taken as $left) {
            foreach ($kept as $right) {
                if ($this->mayShareAString($left, $right, $search)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     *
     * @throws ComplexityException When the budget of the search is spent
     */
    private function mayShareAString(array $left, array $right, SharedStringSearch $search): bool
    {
        foreach ($left as $field => $pattern) {
            if (isset($right[$field]) && !($this->meetings[$pattern][$right[$field]] ??= $this->mayMeet($pattern, $right[$field], $search))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether some string may match both patterns: false when none does, or
     * when PCRE2 refuses one of them, which then matches nothing. Two that
     * start from more pairs of states than one comparison keeps may.
     *
     * @throws ComplexityException When the budget of the search is spent
     */
    private function mayMeet(string $left, string $right, SharedStringSearch $search): bool
    {
        try {
            $leftNfa = $this->nfa($left);
            $rightNfa = $this->nfa($right);
        } catch (SemanticErrorException) {
            return false;
        } catch (ComplexityException) {
            return true;
        }

        try {
            return ($leftNfa->maxCodePoint > self::MAX_BYTE) !== ($rightNfa->maxCodePoint > self::MAX_BYTE) || $search->shares($leftNfa, $rightNfa);
        } catch (ComplexityException $refusal) {
            return $search->isSpent() ? throw $refusal : true;
        }
    }

    /**
     * The NFA of the tuples, the fields joined and the tuples united, with
     * whether each field reads UTF-8, or why the solver gave up on it: a
     * pattern outside what it reads, or one PCRE2 refuses to compile, which
     * takes no string. Read past ASCII as bytes in one tuple and as UTF-8
     * in another, a field reads neither, and null stands for them all.
     *
     * @param list<list<string>> $tuples
     *
     * @throws IncompatibleArgumentException
     *
     * @return array{Nfa|null, array<int, bool>|null, string|null}
     */
    private function build(array $tuples, NfaComposer $composer, ?int &$arity): array
    {
        $nfas = [];
        $unicode = [];
        $pastAscii = [];
        foreach ($tuples as $tuple) {
            $arity = self::arityOf($tuple, $arity);
            $joined = null;
            foreach (array_values($tuple) as $field => $pattern) {
                try {
                    $nfa = $this->nfa($pattern);
                } catch (ComplexityException|SemanticErrorException $exception) {
                    return [null, [], $exception->getMessage()];
                }

                $utf8 = $nfa->maxCodePoint > self::MAX_BYTE;
                $unicode[$field] = ($unicode[$field] ?? false) || $utf8;
                if (!$utf8 && \count($tuples) > 1) {
                    $pastAscii[$field] = ($pastAscii[$field] ?? false) || self::readsPastAscii($nfa);
                }

                $joined = null === $joined ? $nfa : $composer->concat($joined, $nfa);
            }

            \assert(null !== $joined);
            $nfas[] = $joined;
        }

        $inTwoEncodings = [] !== array_filter($pastAscii, static fn (bool $past, int $field): bool => $past && $unicode[$field], \ARRAY_FILTER_USE_BOTH);

        return [[] === $nfas ? null : $composer->union(...$nfas), $inTwoEncodings ? null : $unicode, null];
    }

    /**
     * The number of fields of every tuple, this one's included.
     *
     * @param list<string> $tuple
     *
     * @throws IncompatibleArgumentException
     */
    private static function arityOf(array $tuple, ?int $arity): int
    {
        $arity ??= \count($tuple);
        if (\count($tuple) !== $arity || 0 === $arity) {
            throw new IncompatibleArgumentException(\sprintf('Every tuple must hold the same number of fields, at least one: %d expected, %d given.', $arity, \count($tuple)));
        }

        return $arity;
    }

    private static function readsPastAscii(Nfa $nfa): bool
    {
        foreach ($nfa->states as $state) {
            foreach ($state->transitions as $transition) {
                foreach ($transition->charSet->ranges as [$_, $last]) {
                    if ($last > self::MAX_ASCII) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The cell of a candidate that reads a field in two encodings: every
     * rival is left unread, and each tuple is read alone. Their strings are
     * put in order as those of one tuple are, by the number of characters,
     * then by the first that differs, a byte being a character: "é" before
     * three bytes, and of "é" and the byte 0xE9, which have one number, the
     * byte. One string says that the candidate keeps it, whatever the solver
     * gives up on in another tuple. The smaller tuples are read first, so
     * that one that spends the budget leaves them their answer.
     *
     * @param list<list<string>> $tuples
     * @param list<int>          $rivals
     * @param list<int>          $notCompared
     *
     * @throws ComplexityException when a limit is reached and no tuple gives a string
     */
    private function cellOfTwoEncodings(int $index, array $tuples, array $rivals, NfaComposer $composer, array $notCompared): FirstMatchCell
    {
        $arity = $least = $refusal = null;
        $example = $read = [];
        foreach ($tuples as $tuple) {
            [$alone, $unicode] = $this->build([$tuple], $composer, $arity);
            \assert(null !== $alone && null !== $unicode);
            $read[] = ['states' => \count($alone->states), 'tuple' => $tuple, 'nfa' => $alone, 'unicode' => $unicode];
        }
        usort($read, static fn (array $left, array $right): int => [$left['states'], $left['tuple']] <=> [$right['states'], $right['tuple']]);

        // One budget for them all, however many they are.
        $search = new ProductSearch($this->options);
        foreach ($read as ['nfa' => $alone, 'unicode' => $unicode]) {
            try {
                $string = $this->leastShortest($alone, $search);
            } catch (ComplexityException $exception) {
                $refusal ??= $exception;

                continue;
            }

            if (null === $string || (null !== $least && $least < $string)) {
                continue;
            }

            $spelled = self::spell($string, $unicode);
            if ($string !== $least || \strlen(implode('', $spelled)) < \strlen(implode('', $example))) {
                [$least, $example] = [$string, $spelled];
            }
        }

        if (null === $least && null !== $refusal) {
            throw $refusal;
        }

        return null === $least ? new FirstMatchCell($index, false, null) : new FirstMatchCell($index, true, $example, [], $rivals, notCompared: $notCompared);
    }

    /**
     * The least of the shortest strings an NFA matches, as code points and
     * separators: the string shared with an NFA of one state that takes them
     * all, so that no more pairs are read than the first has states.
     *
     * @throws ComplexityException
     *
     * @return list<int>|null
     */
    private function leastShortest(Nfa $nfa, ProductSearch $search): ?array
    {
        $any = new Nfa(0, [new NfaState(0, [new NfaTransition(CharSet::range($nfa->minCodePoint, $nfa->maxCodePoint), 0)], [], true)], $nfa->minCodePoint, $nfa->maxCodePoint);
        [$left, $right] = PackedNfa::packPair($nfa, $any);
        $classes = $search->intersection($left, $right);

        return null === $classes ? null : self::codePoints($classes, $left);
    }

    /**
     * @param array<int, bool>                                                $unicode
     * @param list<int>                                                       $rivals
     * @param array<int, array{Nfa|null, array<int, bool>|null, string|null}> $built
     * @param list<int>                                                       $notCompared the rivals the solver gave up on that may take a string of the candidate
     * @param array<int, bool>                                                $answers     whether each rival compared may take a string of the candidate, by its place:
     *                                                                                     true for the one a limit is reached on
     *
     * @throws ComplexityException
     */
    private function cell(int $index, Nfa $candidate, array $unicode, array $rivals, array $built, NfaComposer $composer, array $notCompared, array &$answers): FirstMatchCell
    {
        $takenBy = [];
        $unread = [];
        $earlier = [];
        foreach ($rivals as $j) {
            [$other, $otherUnicode] = $built[$j];
            \assert(null !== $other);
            if ($otherUnicode !== $unicode) {
                $unread[] = $j;

                continue;
            }

            [$left, $right] = PackedNfa::packPair($other, $candidate);
            $answers[$j] = true;
            $shared = (new ProductSearch($this->options))->intersection($left, $right);
            $answers[$j] = null !== $shared;
            if (null !== $shared) {
                $takenBy[$j] = self::spell(self::codePoints($shared, $left), $unicode);
                $earlier[$j] = $other;
            }
        }

        if ([] === $earlier) {
            $example = $this->leastShortest($candidate, new ProductSearch($this->options));

            return new FirstMatchCell($index, null !== $example, null === $example ? null : self::spell($example, $unicode), [], $unread, notCompared: $notCompared);
        }

        [$left, $right] = PackedNfa::packPair($candidate, 1 === \count($earlier) ? array_values($earlier)[0] : $composer->union(...array_values($earlier)));
        $kept = (new ProductSearch($this->options))->difference($left, new LazyDfa($right, $this->options->maxDfaStates));
        if (null !== $kept) {
            return new FirstMatchCell($index, true, self::spell(self::codePoints($kept, $left), $unicode), $takenBy, $unread, notCompared: $notCompared);
        }

        // Kept nothing: by one earlier candidate alone, or only by several.
        $shadowedBy = null;
        foreach ($earlier as $j => $other) {
            [$left, $right] = PackedNfa::packPair($candidate, $other);
            if (null === (new ProductSearch($this->options))->difference($left, new LazyDfa($right, $this->options->maxDfaStates))) {
                $shadowedBy = $j;

                break;
            }
        }

        return new FirstMatchCell($index, false, null, $takenBy, $unread, shadowedBy: $shadowedBy, notCompared: $notCompared);
    }

    /**
     * @throws ComplexityException
     * @throws SemanticErrorException
     */
    private function nfa(string $pattern): Nfa
    {
        if (!isset($this->nfas[$pattern])) {
            try {
                $this->nfas[$pattern] = $this->solver->nfa($pattern, $this->options);
            } catch (ComplexityException|SemanticErrorException $exception) {
                $this->nfas[$pattern] = $exception;
            }
        }

        $nfa = $this->nfas[$pattern];
        if (!$nfa instanceof Nfa) {
            throw $nfa;
        }

        return $nfa;
    }

    /**
     * @param list<int> $classes
     *
     * @return list<int>
     */
    private static function codePoints(array $classes, PackedNfa $nfa): array
    {
        return array_map(static fn (int $class): int => $nfa->alphabet->representative[$class], $classes);
    }

    /**
     * The parts of a string of code points, cut at each separator: a byte for
     * a field read as bytes, else the UTF-8 of a code point.
     *
     * @param list<int>        $codePoints
     * @param array<int, bool> $unicode
     *
     * @return list<string>
     */
    private static function spell(array $codePoints, array $unicode): array
    {
        $parts = [];
        $part = '';
        foreach ($codePoints as $codePoint) {
            if ($codePoint >= NfaComposer::SEPARATOR) {
                $parts[] = $part;
                $part = '';

                continue;
            }

            $part .= ($unicode[\count($parts)] ?? false) ? (CodePointHelper::toString($codePoint) ?? '') : \chr($codePoint);
        }

        $parts[] = $part;

        return $parts;
    }
}
