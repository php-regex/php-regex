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

/**
 * The search for one sample: draw after draw until the engine matches one
 * that holds the length asked for, then the refused ones with text around
 * them. The first draw is the sample nearly always where no length is
 * asked.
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
     * Whether the draws ended before the most a sample may take.
     */
    private bool $endedEarly = false;

    /**
     * @var array<array-key, true> the texts the engine refused, as keys
     */
    private array $refused = [];

    /**
     * @param AskedLength|null                       $length the length asked of the sample; null where none is
     * @param \Closure(AskedLength|null, bool): Draw $draw   one draw of the length given, what is to spare going to
     *                                                       the first part that can take it, not to the last, where
     *                                                       the second argument is true
     */
    public function __construct(
        private readonly PreparedPattern $pattern,
        private readonly SampleCheck $check,
        private readonly ?AskedLength $length,
        private readonly \Closure $draw,
    ) {}

    /**
     * A sample the engine matches, checked by the pattern as it spells it,
     * which holds the length asked for; null where no draw gave one, each
     * refused by the engine or of another length.
     *
     * @throws SampleGenerationException when a sample could not be built, or the engine gave up checking the draws
     */
    public function found(): ?string
    {
        // A length is shared in two ways, in turn: what is to spare goes
        // to the last part that can take it, then to the first. Each way
        // keeps what its last draw held too many or too few, as the text
        // an assertion reads around the match, which no part of the
        // pattern counts: every second pair of draws is asked the length
        // with that taken off.
        $shifts = [0, 0];
        $owed = self::MIN_DRAWS;
        $waysDiffer = false;
        for ($attempt = 0; $attempt < self::MAX_DRAWS; $attempt++) {
            // A condition with one valid branch in two misses once in 2^32
            // calls. Long draws are fewer: past those owed, they end once
            // the strings tried held the bytes a search may hold in vain.
            // The draws past those owed, and the draws given with text
            // around them, are each checked under a share of the backtrack
            // limit, and the bytes the starts of a string may read are
            // counted, whatever length is asked.
            $isOwed = $attempt < $owed && ($waysDiffer || !$this->check->gaveUp());
            if (!$isOwed && $this->check->isSpent()) {
                break;
            }

            $steps = $isOwed ? null : SampleCheck::MAX_STEPS;
            $way = $attempt % 2;
            $isShifted = 1 === intdiv($attempt, 2) % 2;
            $draw = ($this->draw)($isShifted ? $this->length?->shifted($shifts[$way]) : $this->length, 1 === $way);
            $waysDiffer = $draw->waysDiffer;
            // The character a word boundary reads past an end of the match
            // is no part of a sample the engine matches without it, as one
            // an empty branch matches: the same answer as with no length.
            if (null !== $draw->bare && true === $this->length?->isHeldBy($draw->bare)
                && true === $this->check->answer($draw->bare, 0, $steps, $draw->bareStart)->matched) {
                return $draw->bare;
            }

            $held = $this->length?->heldBy($draw->text) ?? 0;
            if (null !== $this->length?->most && $held > 2 * $this->length->most) {
                // More than twice the most: not the answer whatever the
                // engine says of it, and past what the text of an
                // assertion explains. It is not checked, a check costing
                // what the pattern makes of its length.
                $this->check->countAsTried($draw->text);
            } else {
                $match = $this->check->answer($draw->text, 0, $steps, $draw->start);
                if (false === $match->matched) {
                    $this->refused[$draw->text] = true;

                    continue;
                }
                if (null === $match->matched) {
                    // A limit or an error the engine met checks nothing. A
                    // sample that matches is found quickly: those the engine
                    // gives no answer for are costly misses, and end it.
                    if ($this->check->gaveUpEnough()) {
                        break;
                    }

                    continue;
                }
                if (null === $this->length || $this->length->allows($held)) {
                    return $draw->text;
                }
            }

            // Of another length: the lengths of its parts hang on one
            // another, and another draw may share them better. What it held
            // says what the next of its way is to be asked: that pair is
            // owed too, the bytes of the first saying nothing against it.
            if (!$isShifted) {
                $shifts[$way] = ($held < $this->length->fewest ? $this->length->fewest : $this->length->most ?? $held) - $held;
                $owed = 2 * self::MIN_DRAWS;
            }
        }

        $this->endedEarly = $attempt < self::MAX_DRAWS;

        return $this->withTextAround() ?? ($this->check->gaveUp() ? throw $this->check->failure() : null);
    }

    /**
     * Whether wider draws may find what these did not: every draw a sample
     * may take was made, and the bytes of none ended the search.
     */
    public function mayDrawWider(): bool
    {
        return !$this->endedEarly;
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
        if (null === $this->length || null === $plan) {
            return new SampleGenerationException(\sprintf('No sample matching %s was found: the pattern may match nothing, or its assertions ask for more than the samples give.%s', (string) $this->pattern->regex, $this->check->leftOutInWords()));
        }

        return new SampleGenerationException(\sprintf(
            'No sample matching %s and holding %s was found: %s%s.%s%s',
            (string) $this->pattern->regex,
            $this->length->inWords(),
            AskedLength::ofMatches($this->pattern, $plan),
            $this->pattern->readsAround() ? '' : ', and none of that length was drawn',
            $this->endedEarly ? $this->check->triedInWords() : '',
            $this->check->leftOutInWords(),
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
                    if (self::MIN_DRAWS <= $index && $this->check->isSpent()) {
                        $this->endedEarly = true;

                        return null;
                    }
                    // One that does not hold the length is not the answer:
                    // the engine is not asked.
                    $padded = $before.$refused.$after;
                    if (false !== $this->length?->isHeldBy($padded)
                        && true === $this->check->answer($padded, \strlen($before), SampleCheck::MAX_STEPS)->matched) {
                        return $padded;
                    }
                }
            }
        }

        return null;
    }
}
