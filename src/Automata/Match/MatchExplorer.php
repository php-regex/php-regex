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

namespace PHPRegex\Automata\Match;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\Support\WorkBudget;

/**
 * Runs two priority NFAs side by side on every subject at once, the way a
 * leftmost-first matcher runs one: threads in priority order, a new start at
 * each position until a match is found, the threads below a match cut. What
 * preg_match() would write is read off at each prefix; the first prefix
 * where the two differ, breadth first, is the shortest subject that tells
 * them apart.
 *
 * Positions are kept only as far as their equality goes: each one a label,
 * renumbered in order of appearance, so the configurations are finitely
 * many and the search ends.
 *
 * A lookahead or a lookbehind is answered where a thread asks for it (see
 * Answers). What stands before was read; what comes next is guessed both
 * ways, a configuration for each, dropped once the rest of the subject
 * breaks a promise it carries.
 *
 * @internal
 *
 * @phpstan-type Thread array{int, array<int, int>}
 * @phpstan-type Side array{t: list<Thread>, b: array<int, int>|null}
 * @phpstan-type Configuration array{started: bool, sides: array{Side, Side}, promises: string, labels: int}
 */
final class MatchExplorer
{
    /**
     * The states gone through, or the positions of groups copied, that cost
     * what asking a thread for the character it reads does.
     */
    private const PER_UNIT = 4;

    /**
     * The bytes written of a configuration that cost as much, whether it is
     * kept or was met already: a million units keep 64 MB at most.
     */
    private const BYTES_PER_UNIT = 64;

    private readonly WorkBudget $budget;

    /**
     * The states and the positions not counted as a unit yet.
     */
    private int $uncounted = 0;

    /**
     * @param int      $maxConfigurations the configurations the search may
     *                                    keep, and the ways it may guess the
     *                                    lookaheads at one position
     * @param int|null $maxTransitions    the work the search may do in all:
     *                                    the threads stepped, one per branch
     *                                    for a wide alternation, the states
     *                                    they go through, the groups they
     *                                    carry and the length of what is
     *                                    written of them, for less, and the
     *                                    states the bodies of the lookarounds
     *                                    go through; null for no bound
     * @param MatchRun $run               how the engine runs the patterns: from
     *                                    the start of the subject or past it, a
     *                                    search or the retry of an empty match
     */
    public function __construct(
        private readonly PriorityNfa $left,
        private readonly PriorityNfa $right,
        private readonly int $maxConfigurations,
        private readonly string $pattern,
        ?int $maxTransitions = null,
        private readonly MatchRun $run = MatchRun::Search,
    ) {
        $this->budget = new WorkBudget($maxTransitions, 'match exploration', \count($left->kinds) + \count($right->kinds), 0, 0);
    }

    /**
     * The shortest subject the run treats differently, or null when there is
     * none. A run past the start of the subject reads what stands before it
     * only where a condition looks behind: the subject is then the whole of
     * it, and otherwise what follows the start of the run, which any
     * character may stand before.
     *
     * @throws ComplexityException
     */
    public function counterExample(): ?string
    {
        // The same automaton runs alike everywhere: [0-9] and \d read alike.
        if ($this->left->fingerprint() === $this->right->fingerprint()) {
            return null;
        }

        // Some automata are built to be compared, not to be run.
        foreach ([$this->left, $this->right] as $nfa) {
            $refusal = $nfa->neverRun ?? (MatchRun::SearchPastSubjectStart === $this->run ? $nfa->neverRunFromAnOffset : null);
            if (null !== $refusal) {
                throw new ComplexityException(...$refusal);
            }
        }

        $sameShape = $this->left->hasTheShapeOf($this->right);
        $symbols = new Symbols([$this->left, $this->right], $this->budget);
        $conditions = new Conditions([$this->left, $this->right], $this->budget);
        $readsBefore = !$this->run->atSubjectStart() && [] !== $conditions->behind();

        // Thousands are kept: each as it is written, the text that tells it
        // from the others, and read back when its turn comes.
        /** @var \SplQueue<string> $queue */
        $queue = new \SplQueue();
        /** @var array<string, array{string, int}|null> $previous */
        $previous = [];
        $first = fn (Guesses $guesses): Answers => Answers::first($conditions, $readsBefore || $this->run->atSubjectStart(), $guesses);
        foreach ($this->configurations($symbols, 0, null, $first, !$readsBefore) as $written) {
            $previous[$written] = null;
            $queue->enqueue($written);
        }

        while (!$queue->isEmpty()) {
            $current = $queue->dequeue();
            $from = self::read($current);
            $promises = Promises::read($from['promises']);
            if ($from['started']) {
                $differ = $this->differ($from['sides'], $sameShape);
                if ($differ && $promises->areKept()) {
                    return $this->subject($current, $previous);
                }

                // Nothing left to run: both outcomes stay as they are.
                if (!$differ && $this->isOver($from['sides'][0]) && $this->isOver($from['sides'][1])) {
                    continue;
                }
            }

            foreach ($symbols->apart([...self::waiting($from['sides']), ...$promises->waiting($conditions)]) as $symbol) {
                $past = static fn (Guesses $guesses): Answers => Answers::past($conditions, $promises, $symbols, $symbol, $guesses);
                // A run that has not started starts here, or further on.
                foreach ($from['started'] ? [true] : [false, true] as $started) {
                    foreach ($this->configurations($symbols, $symbol, $from, $past, $started) as $written) {
                        if (\array_key_exists($written, $previous)) {
                            continue;
                        }

                        if (\count($previous) >= $this->maxConfigurations) {
                            throw $this->tooManyConfigurations();
                        }

                        $previous[$written] = [$current, $symbol];
                        $queue->enqueue($written);
                    }
                }
            }
        }

        return null;
    }

    /**
     * Where both runs stand one character on, or at their first position:
     * a configuration for each way to guess what comes next, as written() it.
     *
     * @param Configuration|null         $from    where both stood before the character
     * @param \Closure(Guesses): Answers $answers what holds at the position, by the guesses
     * @param bool                       $started whether the run has started
     *
     * @throws ComplexityException
     *
     * @return iterable<string>
     */
    private function configurations(Symbols $symbols, int $symbol, ?array $from, \Closure $answers, bool $started): iterable
    {
        $fresh = $from['labels'] ?? 0;
        $starts = $started && !($from['started'] ?? false);
        $guesses = new Guesses();
        for ($tried = 0; null !== $guesses; $tried++) {
            if ($tried >= $this->maxConfigurations) {
                throw $this->tooManyConfigurations();
            }

            $here = $answers($guesses);
            $sides = [];
            foreach ([$this->left, $this->right] as $side => $nfa) {
                $sides[] = $started && !$here->isBroken()
                    ? $this->step($nfa, $side, $from['sides'][$side] ?? ['t' => [], 'b' => null], $symbols, $symbol, $fresh, $here, $starts)
                    : ['t' => [], 'b' => null];
            }
            // Asked first: the lookbehinds no thread asked for may guess too.
            $promises = $here->promises();
            $guesses = $guesses->next();

            if (null !== $promises) {
                $written = self::written($sides, $promises->written(), $started, $fresh);
                $this->budget->consume(intdiv(\strlen($written), self::BYTES_PER_UNIT));

                yield $written;
            }
        }
    }

    private function tooManyConfigurations(): ComplexityException
    {
        return new ComplexityException(\sprintf('The match solver explored more than %d configurations for these patterns.', $this->maxConfigurations), 0, $this->pattern, diagnostic: ['phase' => 'match exploration', 'limit' => $this->maxConfigurations]);
    }

    /**
     * The states the threads wait at, by automaton.
     *
     * @param array{Side, Side} $sides
     *
     * @return iterable<array{int, int}>
     */
    private static function waiting(array $sides): iterable
    {
        foreach ($sides as $side => $stands) {
            foreach ($stands['t'] as [$state]) {
                yield [$side, $state];
            }
        }
    }

    /**
     * @param array{Side, Side} $sides
     */
    private function differ(array $sides, bool $sameShape): bool
    {
        [$left, $right] = [$sides[0]['b'], $sides[1]['b']];
        if (!$sameShape) {
            return null !== $left || null !== $right;
        }

        if (null === $left || null === $right) {
            return $left !== $right;
        }

        for ($slot = 0, $slots = 2 * $this->left->groupCount + 2; $slot < $slots; $slot++) {
            if (($left[$slot] ?? null) !== ($right[$slot] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether what the run writes no longer moves: no thread is left, and no
     * match may start further on.
     *
     * @param Side $side
     */
    private function isOver(array $side): bool
    {
        return [] === $side['t'] && (null !== $side['b'] || $this->run->isRetry());
    }

    /**
     * Reads one character: label 0 is the position before it, $fresh the
     * one after.
     *
     * @param Side $from
     * @param bool $starts whether the run starts here
     *
     * @return Side
     */
    private function step(PriorityNfa $nfa, int $side, array $from, Symbols $symbols, int $symbol, int $fresh, Answers $here, bool $starts): array
    {
        $this->budget->consume(\count($from['t']) + 1);

        $threads = [];
        $visited = [];
        foreach ($from['t'] as [$state, $registers]) {
            if ($symbols->reads($side, $state, $symbol)) {
                $this->add($nfa, $side, $threads, $visited, $nfa->next[$state], $registers, $fresh, $here);
            }
        }

        // Until a match is found, a match may start at the next position too,
        // after every start tried before it; a retry is anchored where it
        // stands.
        if ($starts || (null === $from['b'] && !$this->run->isRetry())) {
            $this->add($nfa, $side, $threads, $visited, $nfa->start, [0 => $fresh], $fresh, $here);
        }

        $stands = $this->cut($nfa, $threads, $from['b'], $fresh);
        $this->charge(\count($visited) + \count($stands['b'] ?? [0, 0]) - 2);

        return $stands;
    }

    /**
     * Counts states gone through, those a thread then waits at too, or
     * positions of groups copied, before the configuration that holds them
     * is written: the search may have met it already, and never step from
     * it again. Where the match starts and ends is no group's.
     */
    private function charge(int $work): void
    {
        $this->uncounted += $work;
        $this->budget->consume(intdiv($this->uncounted, self::PER_UNIT));
        $this->uncounted %= self::PER_UNIT;
    }

    /**
     * Follows what reads nothing from a state, in priority order, and lists
     * the threads that wait on the subject. The first path to a state wins:
     * what a thread does from there hangs on the state and the position
     * alone.
     *
     * @param list<Thread>     $threads
     * @param array<int, true> $visited
     * @param array<int, int>  $registers
     */
    private function add(PriorityNfa $nfa, int $side, array &$threads, array &$visited, int $state, array $registers, int $label, Answers $here): void
    {
        $shared = true;
        while (!isset($visited[$state])) {
            $visited[$state] = true;

            switch ($nfa->kinds[$state]) {
                case PriorityNfa::CHAR:
                case PriorityNfa::MATCH:
                    $this->charge(\count($registers) - 1);
                    $threads[] = [$state, $registers];

                    return;
                case PriorityNfa::SPLIT:
                    foreach ($nfa->targets[$state] as $target) {
                        $this->add($nfa, $side, $threads, $visited, $target, $registers, $label, $here);
                    }

                    return;
                case PriorityNfa::COMMIT:
                    $state = $here->taken($side, $state);

                    continue 2;
                case PriorityNfa::COMMIT_END:
                    break;
                case PriorityNfa::TAG:
                    // The first one written copies what the path to here shares.
                    if ($shared) {
                        $this->charge(\count($registers) - 1);
                        $shared = false;
                    }
                    $registers[$nfa->slots[$state]] = $label;

                    break;
                case PriorityNfa::START:
                    if (!$here->atSubjectStart) {
                        return;
                    }

                    break;
                default:
                    if (!$here->passes($side, $state)) {
                        return;
                    }
            }

            $state = $nfa->next[$state];
        }
    }

    /**
     * A thread that reached the end of the pattern is the match, for now;
     * the threads PCRE would have tried after it are gone. A retry refuses
     * an empty match: that thread fails, and the next one is tried.
     *
     * @param list<Thread>         $reached
     * @param array<int, int>|null $best
     *
     * @return Side
     */
    private function cut(PriorityNfa $nfa, array $reached, ?array $best, int $label): array
    {
        $threads = [];
        foreach ($reached as [$state, $registers]) {
            if (PriorityNfa::MATCH !== $nfa->kinds[$state]) {
                $threads[] = [$state, $registers];

                continue;
            }

            if ($this->run->isRetry() && $label === ($registers[0] ?? null)) {
                continue;
            }

            $registers[1] = $label;

            return ['t' => $threads, 'b' => $registers];
        }

        return ['t' => $threads, 'b' => $best];
    }

    /**
     * The same string for the same configuration, its labels renumbered in
     * order of appearance, the current position first, so that two runs that
     * differ only in where they are meet.
     *
     * @param array{Side, Side} $sides
     */
    private static function written(array $sides, string $promises, bool $started, int $position): string
    {
        $labels = [$position => 0];
        $relabel = static function (int $label) use (&$labels): int {
            return $labels[$label] ??= \count($labels);
        };

        foreach ($sides as $side => ['t' => $threads, 'b' => $best]) {
            foreach ($threads as $index => [$state, $registers]) {
                ksort($registers);
                $sides[$side]['t'][$index] = [$state, array_map($relabel, $registers)];
            }

            if (null !== $best) {
                ksort($best);
                $sides[$side]['b'] = array_map($relabel, $best);
            }
        }

        return json_encode(['started' => $started, 'sides' => $sides, 'promises' => $promises, 'labels' => \count($labels)], \JSON_THROW_ON_ERROR);
    }

    /**
     * What written() wrote.
     *
     * @return Configuration
     */
    private static function read(string $written): array
    {
        /** @var Configuration $configuration */
        $configuration = json_decode($written, true, flags: \JSON_THROW_ON_ERROR);

        return $configuration;
    }

    /**
     * The characters read up to a configuration.
     *
     * @param array<string, array{string, int}|null> $previous
     */
    private function subject(string $key, array $previous): string
    {
        $subject = '';
        while (null !== $previous[$key]) {
            [$key, $symbol] = $previous[$key];
            $subject = ($this->left->unicode ? mb_chr($symbol, 'UTF-8') : \chr($symbol)).$subject;
        }

        return $subject;
    }
}
