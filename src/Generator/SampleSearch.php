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

namespace PHPRegex\Generator;

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Parser\Engine\PcreMatch;

/**
 * The draws of one sample whose first draw is not the answer: draw after
 * draw until the engine matches one that holds the length asked for, then
 * the refused ones with text around them.
 *
 * @internal
 */
final class SampleSearch
{
    /**
     * How many draws a sample takes at least, each way of sharing a
     * length once, and how many at most. Between the two, the draws end
     * once the strings tried held the bytes a search may hold in vain: a
     * length every draw is refused at costs a few long draws, not
     * thirty-two. Once the engine gave up on a draw, the second is owed
     * only where the two ways share the length differently, as between
     * two parts that can each take it: where one part alone takes it,
     * the next draw is of the same shape and as long, given up on too,
     * and is made only while those bytes are not spent. Where a draw
     * gave a match of another length, as many again are owed, each way
     * once more with the length that draw was off by taken into account.
     */
    private const MIN_DRAWS = 2;

    private const MAX_DRAWS = 32;

    /**
     * Whether the bytes of the strings tried ended the draws, not their
     * count.
     */
    public bool $endedByBytes = false;

    /**
     * @var array<array-key, true> the texts the engine refused, as keys
     */
    private array $refused = [];

    /**
     * @param array{0: int, 1: int|null}|null                       $length the fewest and most characters the sample
     *                                                                      holds; null where no length is asked for
     * @param \Closure(array{0: int, 1: int|null}|null, bool): Draw $draw   one draw of the length given, what is to
     *                                                                      spare going to the first part that can take
     *                                                                      it, not to the last, where the second
     *                                                                      argument is true
     */
    public function __construct(
        private readonly PreparedPattern $pattern,
        private readonly SampleCheck $check,
        private readonly ?array $length,
        private readonly \Closure $draw,
    ) {}

    /**
     * What found() gives, a first draw having been made with no length
     * asked, which the engine did not match.
     *
     * @throws SampleGenerationException when a sample could not be built, or the engine gave up checking the draws
     */
    public function foundPast(string $first, PcreMatch $answer): ?string
    {
        if (false === $answer->matched) {
            $this->refused[$first] = true;
        } elseif ($this->check->gaveUpEnough($answer)) {
            throw $this->check->gaveUpOn();
        }

        return $this->found(1);
    }

    /**
     * A sample the engine matches, checked by the pattern as it spells it,
     * which holds the length asked for; null where no draw gave one, each
     * refused by the engine or of another length.
     *
     * @param int $made how many draws were made
     *
     * @throws SampleGenerationException when a sample could not be built, or the engine gave up checking the draws
     */
    public function found(int $made = 0): ?string
    {
        // A length is shared in two ways, in turn: what is to spare goes
        // to the last part that can take it, then to the first. Each way
        // keeps what its last draw held too many or too few, as the text
        // an assertion reads around the match, which no part of the
        // pattern counts: every second pair of draws is asked the length
        // with that taken off.
        $shifts = [0, 0];
        // A condition with one valid branch in two misses once in 2^32
        // calls. Long draws are fewer: past the first of each way, they
        // end once the strings tried held the bytes a search may hold in
        // vain. Where the engine gave up on a string that long, the
        // other way is owed its draw only if it shares the length
        // otherwise: the same shape as long is given up on too. A draw
        // that gave a match of another length says what the next of its
        // way is to be asked: that pair is owed too, the bytes of the
        // first saying nothing against it. The draws past those owed, and
        // the draws given with text around them, are each checked under a
        // share of the backtrack limit, and the bytes the starts of a string
        // may read are counted, whatever length is asked.
        $owed = self::MIN_DRAWS;
        $waysDiffer = false;
        for ($attempt = $made; $attempt < self::MAX_DRAWS && (($attempt < $owed && (0 === $this->check->gaveUp || $waysDiffer)) || !$this->check->spent()); $attempt++) {
            $steps = $attempt < $owed && (0 === $this->check->gaveUp || $waysDiffer) ? null : SampleCheck::MAX_STEPS;
            $way = $attempt % 2;
            $shifted = 1 === intdiv($attempt, 2) % 2;
            $shift = $shifted ? $shifts[$way] : 0;
            $draw = ($this->draw)(
                null === $this->length ? null : [max(0, $this->length[0] + $shift), null === $this->length[1] ? null : max(0, $this->length[1] + $shift)],
                1 === $way,
            );
            $waysDiffer = $draw->waysDiffer;
            // The character a word boundary reads past an end of the match
            // is no part of a sample the engine matches without it, as one
            // an empty branch matches: the same answer as with no length.
            if (null !== $this->length && null !== $draw->bare && AskedLength::isHeldBy($draw->bare, $this->length, $this->pattern->unicode)
                && true === $this->check->sample($draw->bare, 0, null, $draw->bareStart)->matched) {
                return $draw->bare;
            }

            if (null !== $this->length && null !== $this->length[1] && ($held = AskedLength::heldBy($draw->text, $this->pattern->unicode)) > 2 * $this->length[1]) {
                // More than twice the most: not the answer whatever the
                // engine says of it, and past what the text of an
                // assertion explains. It is not checked, a check costing
                // what the pattern makes of its length, and the next draws
                // of its way are asked the fewest. It counts as tried.
                $this->check->tried($draw->text);
                if (!$shifted) {
                    $shifts[$way] = $this->length[1] - $held;
                    $owed = 2 * self::MIN_DRAWS;
                }

                continue;
            }

            $match = $this->check->sample($draw->text, 0, $steps, $draw->start);

            // Verified, or a pattern this PCRE runtime cannot compile: what
            // we have. A limit or an error it met checks nothing: another try.
            if (true === $match->matched || !$this->pattern->compiles) {
                if (null === $this->length || AskedLength::isHeldBy($draw->text, $this->length, $this->pattern->unicode)) {
                    return $draw->text;
                }

                // A match of another length: the lengths of its parts hang
                // on one another, and another draw may share them better.
                if (!$shifted) {
                    $held = AskedLength::heldBy($draw->text, $this->pattern->unicode);
                    $shifts[$way] = $held < $this->length[0] ? $this->length[0] - $held : ($this->length[1] ?? $held) - $held;
                    $owed = 2 * self::MIN_DRAWS;
                }

                continue;
            }

            if (false === $match->matched) {
                $this->refused[$draw->text] = true;
            } elseif ($this->check->gaveUpEnough($match)) {
                // A sample that matches is found quickly: the samples the
                // engine gives no answer for are costly misses, and eight
                // end it.
                break;
            }
        }

        // Fewer draws than a sample may take: the bytes of the strings
        // tried ended them, where the engine did not give up.
        $this->endedByBytes = $attempt < self::MAX_DRAWS;

        return $this->withTextAround() ?? (0 === $this->check->gaveUp ? null : throw $this->check->gaveUpOn());
    }

    /**
     * The failure of a search no draw of which gave a sample: each was
     * refused by the engine, or held another length than the one asked
     * for. A search the bytes of its strings ended says how many were
     * tried, and one that left out the other starts of some says so.
     *
     * @param LengthPlan|null $plan what tells the length the matches hold, where the failure names the length asked for;
     *                              null where it names none
     */
    public function noneFound(?LengthPlan $plan): SampleGenerationException
    {
        $unsearched = 0 === $this->check->startsUnsearched ? '' : \sprintf(' The other starts of %d of the strings tried were not searched, as they may read more than %d bytes.', $this->check->startsUnsearched, SampleCheck::MAX_SEARCHED_BYTES);
        if ($this->check->refusedByTheJit > 0) {
            $unsearched .= \sprintf(' The JIT refuses, or may refuse, %d of the strings, which the interpreter matches.', $this->check->refusedByTheJit);
        }
        if (null === $this->length || null === $plan) {
            return new SampleGenerationException(\sprintf('No sample matching %s was found: the pattern may match nothing, or its assertions ask for more than the samples give.%s', (string) $this->pattern->regex, $unsearched));
        }

        return new SampleGenerationException(\sprintf(
            'No sample matching %s and holding %s was found: %s%s.%s%s',
            (string) $this->pattern->regex,
            AskedLength::inWords($this->length, $this->pattern->unicode),
            AskedLength::ofMatches($this->pattern, $plan),
            $this->pattern->readsAround() ? '' : ', and none of that length was drawn',
            $this->endedByBytes ? \sprintf(' The search ended once %d strings were tried, %d bytes in all.', $this->check->triedStrings, $this->check->triedBytes) : '',
            $unsearched,
        ));
    }

    /**
     * The first of the refused draws the engine matches with text around
     * it: an assertion on what surrounds the match, as "\b" or "(?!^)",
     * may hold there. A draw the engine gave up on is not tried again:
     * with text around it, it gives up again.
     *
     * Where no most is asked, each is checked under a share of the
     * backtrack limit, past where the sample starts: nine checks of a
     * draw the engine searches long at every start would cost nine
     * times what that draw did. Past the first two draws, the bytes of
     * the strings tried end them, as they end the draws.
     *
     * @throws SampleGenerationException when the engine gave up on as many checks as a sample may take
     */
    private function withTextAround(): ?string
    {
        foreach (array_keys($this->refused) as $index => $refused) {
            $refused = (string) $refused;
            foreach (['a', ' ', "\n"] as $padding) {
                foreach ([[$padding, ''], ['', $padding], [$padding, $padding]] as [$before, $after]) {
                    // A string that would pass the longest is not tried,
                    // and those after it are.
                    if (\strlen($before.$after) > SampleCheck::MAX_SAMPLE_LENGTH - \strlen($refused)) {
                        continue;
                    }
                    if (self::MIN_DRAWS <= $index && $this->check->spent()) {
                        $this->endedByBytes = true;

                        return null;
                    }
                    // One that does not hold the length is not the answer:
                    // the engine is not asked.
                    $padded = $before.$refused.$after;
                    if ((null === $this->length || AskedLength::isHeldBy($padded, $this->length, $this->pattern->unicode))
                        && true === $this->check->sample($padded, \strlen($before), SampleCheck::MAX_STEPS)->matched) {
                        return $padded;
                    }
                }
            }
        }

        return null;
    }
}
