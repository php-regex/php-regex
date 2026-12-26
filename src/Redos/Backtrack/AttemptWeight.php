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

namespace PHPRegex\Redos\Backtrack;

use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ClassSetOperationNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Redos\ConfirmationOptions;

/**
 * What a step of the engine and a call to it cost for one pattern, read from
 * the pattern alone: the match limit counts neither.
 *
 * PCRE2 counts a step where it saves a frame to come back to, at an
 * alternative, a round of a loop, a capturing group. Between two of them it
 * walks items that count for nothing, "(?:)", "\B", "\1" of an empty group,
 * each item of a class, and at each it copies the captures the frame holds:
 * a thousand empty groups make a step fifty times as long. A run that a
 * possessive repeat or a lookahead reads is one step too, whatever its
 * length. Each call hashes the pattern, reads its options and copies its
 * captures out.
 *
 * The lengths below are those of PCRE2 10.39 to 10.50 in the interpreter, in
 * nanoseconds, where a step that reads one character lasts 16: the analysis
 * counts with them, and never looks at a clock.
 *
 * @phpstan-type Facts array{captures: int, longest: float, run: float, lookedAt: float, possessed: float, compared: float, scanned: float, rounds: bool, called: bool, tabled: bool, unicode: bool, groups: GroupIndex, namesakes: array<string, int>, text: float, counted: float, once: float, each: float, eachRun: float, eachRuns: int, onceRun: float, onceRuns: int, onceMost: float, onceRate: float, clusters: float, onceClusters: float, clustered: float, nested: float, nestedReads: float, grouped: float, onceNested: float, onceNestedReads: float, restartedReads: float, restarts: float, behind: float, onceBehind: float, ways: float}
 *
 * @internal
 */
final class AttemptWeight
{
    /**
     * What a step may walk before it counts for one more; what a character
     * takes in a reference, compared at once, and in a run PCRE2 may have
     * made possessive by itself, which few steps read whole.
     */
    private const WALK = 32.0;

    private const COMPARED = self::WALK / 1_024;

    private const RUN = self::WALK / 128;

    /**
     * What a frame takes to copy, for each capture it holds: 3.4 ns in the
     * PHP of the official Docker images (PCRE2 10.39 to 10.44), where
     * another build takes a tenth of that.
     */
    private const COPY = 3.0;

    /**
     * What the items take: a character, one of several bytes a repeat asks
     * for, compared a byte at a time, a group entered or left, a reference,
     * each other group its name may stand for, and each item of a class the
     * engine compares one by one.
     */
    private const CHARACTER = 2.0;

    private const WIDE_CHARACTER = 10.0;

    private const GROUP = 3.0;

    private const REFERENCE = 4.0;

    private const NAMESAKE = 0.4;

    /**
     * What a round of a repeat of a group with a bound takes to leave: PCRE2
     * writes "(?:a|b){1,3}" as "(?:a|b)(?:(?:a|b)(?:a|b)?)?", and a step out
     * of the last one goes through the end of each.
     */
    private const NESTED = 6.0;

    /**
     * How many of these rounds that part of them is all of which a step out
     * of one takes: 600 take half of it for each, a hundred a seventh.
     */
    private const DEEP_ROUNDS = 1_200;

    /**
     * What a character of a repeat of a fixed count takes more in a group of
     * its own, for its reads to be counted.
     */
    private const GROUPED = 16.0;

    /**
     * The groups that are neither a lookaround nor atomic.
     */
    private const READ_AS_WRITTEN = [GroupType::Capturing, GroupType::Named, GroupType::NonCapturing, GroupType::BranchReset, GroupType::InlineFlags];

    private const CLASS_ITEM = 0.9;

    /**
     * How many items "\h" is compared by in a class under u, and the
     * letters of a range past U+00FF without case, at most: four for each,
     * most of them within the range.
     */
    private const BLANKS = 7;

    private const CASES = 16;

    /**
     * The letters below U+0100 with another case past it under u, and how
     * many: k and the Kelvin sign, s and the long s, the micro sign and the
     * two mu, å and the angstrom sign, ß and its capital, ÿ and its own.
     */
    private const CASES_PAST_THE_TABLE = [0x4B => 1, 0x53 => 1, 0x6B => 1, 0x73 => 1, 0xB5 => 2, 0xC5 => 1, 0xDF => 1, 0xE5 => 1, 0xFF => 1];

    /**
     * What a character takes in a run one step reads, about twice what it
     * was measured at, since a walk counts for one more step where it lasts
     * two: a literal; a byte the engine looks up in a table; any other atom,
     * the dot, a property, whatever reads UTF-8, and one of a reference
     * without its case; one of "\X"; and one of a script run, whose script
     * is looked up again when the run ends.
     */
    private const LITERAL_RUN = 1.0;

    private const TABLED_RUN = 1.2;

    private const ATOM_RUN = 3.0;

    private const CLUSTER_RUN = 6.0;

    private const SCRIPT_RUN = 16.0;

    /**
     * The first bytes of the regional indicators, U+1F1E6 to U+1F1FF, and
     * the bytes of two, which "\X" reads as one flag where an even number of
     * them stands before: it counts these each time.
     */
    private const REGIONAL = "\xF0\x9F\x87";

    private const FLAG_BYTES = 8;

    /**
     * What a character takes under the JIT in a run it gives back: it counts
     * a step where it gets to a loop, and none for each character the loop
     * then tries again without. Twice that where a character is more than a
     * byte looked up in a table.
     */
    private const SCANNED = 1.0;

    /**
     * The most characters of a repeat whose run is walked through like
     * items: past them the subject bounds what it reads.
     */
    private const SHORT_RUN = 128;

    /**
     * The bytes of a short text, of which no repeat reads more, however many
     * it asks for.
     */
    private const SHORT_TEXT = 256;

    /**
     * How often an attempt gets to an item at most: once, once for each
     * character that a repeat before it gives back, or any number of times.
     */
    private const ONCE = 0;

    private const EACH_CHARACTER = 1;

    private const OFTEN = 2;

    /**
     * How many ways through the branches before an item leave what it takes
     * about the same: "(?:a|)" makes two.
     */
    private const FEW_WAYS = 4.0;

    /**
     * What one question may take at most, in steps of the analysis, where
     * fewer steps of the engine answer it as well (affordable()).
     */
    private const AFFORDED = 40_000;

    /**
     * How much of a pattern, how many of its captures and how much of a
     * subject a call reads in the time of a step of the analysis.
     */
    private const CALL_PATTERN = 64;

    private const CALL_CAPTURES = 8;

    private const CALL_SUBJECT = 2_048;

    /**
     * How much of a pattern the JIT compiles in that time, and the most
     * rounds its stack holds two words for.
     */
    private const JIT_PATTERN = 32;

    private const JIT_ROUNDS = 12_288;

    /**
     * The bytes of a frame, without its captures and for each. The frames of
     * one run take together, at most, what as many as PHP allows by default
     * take without captures, 14 MB: PCRE2 doubles the block that holds them,
     * up to three times that while it copies it.
     */
    private const FRAME = 144;

    private const FRAME_CAPTURE = 16;

    private const FRAMES = WitnessCheck::RECURSION_LIMIT * self::FRAME;

    /**
     * Past this a weight says "too long" as well as it could: no budget
     * holds it.
     */
    private const MOST = 1.0e9;

    private ?AttemptBound $bound = null;

    private ?AttemptBound $wholeBound = null;

    /**
     * Whether the text holds regional indicators (on()).
     */
    private bool $readsFlags = false;

    /**
     * @param int                        $captures     how many groups a frame holds the place of
     * @param float                      $walk         the longest walk between two steps
     * @param float                      $lookedAt     what a character takes in a run a lookaround or an atomic group
     *                                                 reads at once, where the attempt gets there more than once
     * @param float                      $possessed    the same, for a possessive repeat
     * @param float                      $compared     the same, for what the engine reads at once however it is written:
     *                                                 a reference, "\X" under u, a script run
     * @param int                        $patternBytes the length of the pattern
     * @param int                        $reach        the most characters the counts of the pattern name, as far as an
     *                                                 attempt reads it (AttemptBound::readBy()), a loop read once and a
     *                                                 call as the group it names: "(?=.{1,2048}$)" reaches 2,048
     * @param bool                       $unicode      whether a character is more than a byte
     * @param int                        $checked      the same for what may stop an attempt on a longer text alone
     *                                                 (AttemptBound::checksOf()): nothing in "[a-z]{1,63}(\d+)+x"
     * @param float                      $scanned      what a character takes under the JIT in a run it gives back
     * @param float                      $run          the most characters of a run read at once
     * @param bool                       $goesOverRuns whether a round of a loop round a group, or a call, may leave a run it
     *                                                 read to the next one, which the JIT counts no step for
     * @param list<NodeInterface>        $before       what an attempt reads of the pattern, for bound()
     * @param list<NodeInterface>        $whole        all of it, for wholeBound()
     * @param float|null                 $onShort      the longest walk between two steps on a short text, where it is shorter
     * @param float                      $once         what the runs an attempt gets to once take, of the characters they are
     *                                                 to read at least
     * @param float                      $each         the same, for those it gets to once for each character of the text
     * @param float                      $eachRun      what a character takes in the rest of these, where it is read at once
     * @param int                        $eachRuns     how many of these are read at once
     * @param array{float, int, float}   $onceRuns     what a character takes in the runs an attempt gets to once, all of
     *                                                 them together, how many there are, and the most characters of one
     * @param array{float, float, float} $clusters     the most "\X" under u that a repeat reads, where the attempt gets
     *                                                 to it more than once, then once, and how many it gets to once
     * @param array{float, float, float} $nested       the most rounds PCRE2 writes one in the other of a repeat of a
     *                                                 group, each of which reads a character, and those of one of a
     *                                                 character where it stands in a group, for its reads to be counted;
     *                                                 then the most characters of one of a fixed count, each in a group
     * @param array{float, float, float} $onceNested   the same, for those of a character an attempt gets to once:
     *                                                 it leaves them once from each; then for one in a lookbehind of
     *                                                 several lengths, which starts again from each of them
     * @param array{float, float}        $behind       the most characters a lookbehind of several lengths starts from,
     *                                                 where the attempt gets there often, and what one takes: the JIT
     *                                                 reads those after each in one step
     * @param list<array{int, int, int}> $full         the characters on which every repeat of the pattern goes round once
     *                                                 more than it must, those of its lookarounds apart
     *                                                 (AttemptBound::lengthsForEveryRepeat())
     */
    public function __construct(
        private readonly int $captures = 0,
        private readonly float $walk = 0.0,
        private readonly float $lookedAt = 0.0,
        private readonly float $possessed = 0.0,
        private readonly float $compared = 0.0,
        private readonly int $patternBytes = 0,
        public readonly int $reach = 0,
        public readonly bool $unicode = false,
        public readonly int $checked = 0,
        private readonly float $scanned = 0.0,
        private readonly float $run = \INF,
        public readonly bool $goesOverRuns = true,
        private readonly array $before = [],
        private readonly array $whole = [],
        private readonly ?float $onShort = null,
        private readonly float $once = 0.0,
        private readonly float $each = 0.0,
        private readonly float $eachRun = 0.0,
        private readonly int $eachRuns = 1,
        private readonly array $onceRuns = [0.0, 0, 0.0],
        private readonly array $clusters = [0.0, 0.0, 0.0],
        private readonly array $nested = [0.0, 0.0, 0.0],
        private readonly array $onceNested = [0.0, 0.0, 0.0],
        private readonly array $behind = [0.0, 0.0],
        public readonly array $full = [[0, 0, 0]],
    ) {}

    /**
     * @param string $pattern the pattern as the engine is given it, delimiters included
     */
    public static function of(RegexNode $regex, string $pattern): self
    {
        $facts = ['captures' => 0, 'longest' => 0.0, 'run' => 0.0, 'lookedAt' => 0.0, 'possessed' => 0.0, 'compared' => 0.0, 'scanned' => 0.0, 'rounds' => false, 'called' => false, 'tabled' => !$regex->isUnicode() && !str_contains($pattern, '(*UCP)'), 'unicode' => $regex->isUnicode(), 'groups' => GroupIndex::of($regex->pattern), 'namesakes' => [], 'text' => \INF, 'counted' => 0.0, 'once' => 0.0, 'each' => 0.0, 'eachRun' => 0.0, 'eachRuns' => 0, 'onceRun' => 0.0, 'onceRuns' => 0, 'onceMost' => 0.0, 'onceRate' => 0.0, 'clusters' => 0.0, 'onceClusters' => 0.0, 'clustered' => 0.0, 'nested' => 0.0, 'nestedReads' => 0.0, 'grouped' => 0.0, 'onceNested' => 0.0, 'onceNestedReads' => 0.0, 'restartedReads' => 0.0, 'restarts' => 0.0, 'behind' => 0.0, 'onceBehind' => 0.0, 'ways' => 1.0];
        $caseless = str_contains($regex->flags, 'i') || self::ignoresCase($regex->pattern);
        $walk = self::longestWalk($regex->pattern, $caseless, $facts);
        $onShort = null;
        if ($facts['counted'] > self::SHORT_TEXT) {
            $short = ['captures' => 0, 'longest' => 0.0, 'once' => 0.0, 'each' => 0.0, 'text' => (float) self::SHORT_TEXT] + $facts;
            $onShort = self::longestWalk($regex->pattern, $caseless, $short);
        }

        $read = [];
        $reach = $references = $group = 0.0;
        $before = AttemptBound::readBy($regex->pattern);
        foreach ($before as $node) {
            [$characters, $named, $most] = self::reach($node, $facts['groups'], $read);
            $reach += $characters;
            $references += $named;
            $group = max($group, $most);
        }

        $reach = min(self::MOST, $reach + $references * $group);
        $checked = 0.0;
        // A call may read a check written anywhere.
        foreach (AttemptBound::checksOf($facts['called'] ? [$regex->pattern] : $before) as $check) {
            [$characters, $named, $most] = self::reach($check, $facts['groups'], $read);
            $checked = max($checked, $characters + $named * $most);
        }

        return new self(
            $facts['captures'],
            $walk,
            max($facts['lookedAt'], $facts['called'] ? max($facts['eachRun'], $facts['onceRate']) : 0.0),
            $facts['possessed'],
            $facts['compared'],
            \strlen($pattern),
            (int) $reach,
            $regex->isUnicode(),
            (int) min($reach, $checked),
            $facts['scanned'],
            $facts['called'] ? max($facts['run'], $facts['onceMost']) : $facts['run'],
            $facts['called'] || ($facts['rounds'] && self::runs($regex->pattern)[2]),
            $before,
            [$regex->pattern],
            $onShort,
            $facts['once'],
            $facts['each'],
            $facts['eachRun'],
            $facts['eachRuns'],
            [$facts['onceRun'], $facts['onceRuns'], $facts['onceMost']],
            [$facts['called'] ? max($facts['clusters'], $facts['onceClusters']) : $facts['clusters'], $facts['onceClusters'], $facts['clustered']],
            $facts['called']
                ? [$facts['nested'] + $facts['onceNested'], max($facts['nestedReads'], $facts['onceNestedReads'], $facts['restartedReads']), $facts['grouped']]
                : [$facts['nested'], $facts['nestedReads'], $facts['grouped']],
            [$facts['onceNested'], $facts['onceNestedReads'], $facts['restartedReads']],
            [$facts['called'] ? max($facts['behind'], $facts['onceBehind']) : $facts['behind'], $facts['tabled'] ? self::SCANNED : 2 * self::SCANNED],
            AttemptBound::lengthsForEveryRepeat($regex->pattern),
        );
    }

    /**
     * The same on a text: one that holds regional indicators makes "\X"
     * count those before each pair, and a run of it take their square.
     */
    public function on(string $text): self
    {
        if (0.0 === max($this->clusters) || !str_contains($text, self::REGIONAL)) {
            return $this;
        }

        $weight = clone $this;
        $weight->readsFlags = true;

        return $weight;
    }

    /**
     * The most steps an attempt that is not slow takes.
     */
    public function bound(): AttemptBound
    {
        return $this->bound ??= [] === $this->before ? new AttemptBound() : AttemptBound::of($this->before);
    }

    /**
     * The same, with what follows the last loop: an attempt that gets there
     * takes the ways through it for each place the loops are left in,
     * "^a*a*\w{0,60}[ab]{0,20}(?!.)", and is not slow for that.
     */
    public function wholeBound(): AttemptBound
    {
        return $this->wholeBound ??= [] === $this->whole ? $this->bound() : AttemptBound::of($this->whole);
    }

    /**
     * How many times as long as one that reads a character a step of the
     * attempt may last, on a subject of so many bytes.
     *
     * @param bool $possesses whether a repeat may run possessive, in the pattern as PHP runs it: not
     *                        in one where each read is counted
     * @param bool $looks     whether a lookaround may read a run at once: not where each read is
     *                        counted
     * @param bool $underJit  whether the JIT makes the attempt
     */
    public function times(int $bytes, bool $possesses = true, bool $looks = true, bool $underJit = false): int
    {
        $read = max($bytes * $this->compared, min($bytes, $this->run) * max($possesses ? $this->possessed : 0.0, $looks ? $this->lookedAt : 0.0), $this->squared($bytes, $this->clusters[0]));
        [$behind, $rate] = $this->behind;
        $scanned = $underJit ? (int) floor(($bytes * $this->scanned + min($bytes, $behind) ** 2 / 2 * $rate) / self::WALK) : 0;

        $walk = $bytes <= self::SHORT_TEXT ? $this->onShort ?? $this->walk : $this->walk;
        // A repeat of a character leaves each of its rounds in turn, one
        // step out of two, and each takes less where they are few.
        $reads = min($bytes, $possesses ? 0.0 : $this->nested[1]);
        $walk += self::NESTED * min($bytes, $this->nested[0] + $reads * min(0.5, max(0.15, $reads / self::DEEP_ROUNDS)));
        $walk += $possesses ? 0.0 : self::GROUPED * min($bytes, $this->nested[2]);

        return 1 + $scanned + (int) min(self::MOST, floor($walk / self::WALK) + floor($read / self::WALK));
    }

    /**
     * What a call to the JIT costs besides that and its steps, in steps of
     * the analysis: the code it compiles, and the runs each round of a loop
     * may go over without a step counted, until the stack is full.
     */
    public function underJit(int $bytes): int
    {
        $rounds = $this->goesOverRuns ? min($bytes, self::JIT_ROUNDS) : 0;

        return intdiv($this->patternBytes, self::JIT_PATTERN) + (int) min(self::MOST, $rounds * $bytes * $this->scanned / self::WALK / Budget::ENGINE_STEPS);
    }

    /**
     * Whether a lookaround or an atomic group may read a run at once, where
     * the attempt gets there more than once: a step then lasts as long as
     * the subject is.
     */
    public function looksAtRuns(): bool
    {
        return $this->lookedAt > 0.0 || $this->eachRun > 0.0;
    }

    /**
     * The match limit to ask an attempt on so many bytes under: the one
     * given, or a lower one where each step may last so long that a
     * question would take most of what the analysis asks the engine.
     */
    public function affordable(int $limit, int $bytes, bool $underJit = false, bool $possesses = true, bool $looks = true): int
    {
        $times = $this->times($bytes, $possesses, $looks, $underJit);
        $isAfforded = fn (int $steps): bool => $steps * $times + $this->apart($bytes, $steps, $looks) <= self::AFFORDED * Budget::ENGINE_STEPS;
        if ($isAfforded($limit)) {
            return $limit;
        }

        // The runs read apart weigh on some of the steps alone, so what the
        // steps take together only grows with their number.
        for ($least = 1, $most = $limit; $most - $least > 1;) {
            $middle = intdiv($least + $most, 2);
            $isAfforded($middle) ? $least = $middle : $most = $middle;
        }

        return $least;
    }

    /**
     * What a call costs besides its steps, in steps of the analysis, on a
     * subject of so many bytes.
     *
     * @param int  $attempts how many attempts it makes at most
     * @param int  $steps    how many steps each may take
     * @param bool $looks    whether a run may be read at once: not where each read is counted
     */
    public function call(int $bytes, int $attempts = 1, int $steps = 1, bool $looks = true): int
    {
        return intdiv($this->patternBytes, self::CALL_PATTERN) + intdiv($this->captures, self::CALL_CAPTURES) + intdiv($bytes, self::CALL_SUBJECT) + (int) min(self::MOST, $attempts * $this->apart($bytes, $steps, $looks) / Budget::ENGINE_STEPS);
    }

    /**
     * The recursion limit an attempt runs under: the one PHP sets by
     * default, or as many frames as may be held at once, where each holds
     * many captures. PCRE2 counts how deep an attempt goes, so the same
     * one stops at the same place on every machine; what it cost past it is
     * not known.
     */
    public function recursionLimit(int $most = WitnessCheck::RECURSION_LIMIT): int
    {
        return max(1, min($most, intdiv(self::FRAMES, self::FRAME + self::FRAME_CAPTURE * $this->captures)));
    }

    /**
     * The options of a replay, whose recursion limit leaves its frames the
     * memory of those of an attempt of the proof: 10,000 of a pattern with a
     * thousand groups take 160 MB. The same options where theirs does.
     */
    public function replayed(ConfirmationOptions $options): ConfirmationOptions
    {
        $limit = $this->recursionLimit($options->recursionLimit);

        return $limit === $options->recursionLimit ? $options : new ConfirmationOptions(
            $options->minInputLength,
            $options->maxInputLength,
            $options->steps,
            $options->iterations,
            $options->timeoutMs,
            $options->backtrackLimit,
            $limit,
            $options->previewLength,
        );
    }

    /**
     * What a repeat of so many "\X" takes on a text of regional indicators:
     * each counts those before it.
     */
    private function squared(int $bytes, float $repeated): float
    {
        return $this->readsFlags ? $bytes * min($bytes / self::FLAG_BYTES, $repeated) * self::ATOM_RUN : 0.0;
    }

    /**
     * What the runs an attempt gets to once take, and those it gets to once
     * for each character at most, in steps that read one character. One step
     * reads a run at most.
     */
    private function apart(int $bytes, int $steps, bool $looks): float
    {
        [$run, $runs, $most] = $this->onceRuns;
        $once = $this->once + min(1.0, $steps / max(1, $runs)) * min($bytes, $most) * $run + min($steps, $this->clusters[2]) * $this->squared($bytes, $this->clusters[1]);
        $rounds = min($bytes, $looks ? $this->onceNested[0] : max($this->onceNested[0], $this->onceNested[1]));
        $behind = min($bytes, $looks ? 0.0 : $this->onceNested[2]);
        $once += self::NESTED * ($rounds * min($steps, $rounds / 2) + $behind / 2 * min($steps, $behind ** 2 / 2));
        $each = min($bytes, $steps) * $this->each + ($looks ? min($bytes * (float) $this->eachRuns, $steps) * min($bytes, $this->run) * $this->eachRun : 0.0);

        return min(self::MOST, ($once + $each) / self::WALK);
    }

    /**
     * Whether an option set inside the pattern has an item read either case.
     */
    private static function ignoresCase(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode && str_contains((string) $node->flags, 'i')) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::ignoresCase($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the longest walk between two steps takes, with the captures copied
     * at each. A call walks into a group written elsewhere, whose own walk is
     * among those read, and may read what no step was charged for.
     *
     * @param Facts $facts
     *
     * @param-out Facts $facts
     */
    private static function longestWalk(NodeInterface $pattern, bool $caseless, array &$facts): float
    {
        [$head, $tail] = self::walk($pattern, $caseless, self::ONCE, false, $facts);
        $walk = max($facts['longest'], $head, $tail);

        return min(self::MOST, ($facts['called'] ? 2.0 * ($walk + $facts['once'] + $facts['each']) : $walk) + self::COPY * $facts['captures']);
    }

    /**
     * What the walk through the node takes, up to its first step and from
     * its last one, the same where it makes none, and whether it makes one;
     * the longest between two steps inside it is noted.
     *
     * @param self::ONCE|self::EACH_CHARACTER|self::OFTEN $reached how often the attempt may get to the node
     * @param bool                                        $kept    whether a run read there is read at once,
     *                                                             nothing given back
     * @param Facts                                       $facts
     *
     * @param-out Facts $facts
     *
     * @return array{float, float, bool}
     */
    private static function walk(NodeInterface $node, bool $caseless, int $reached, bool $kept, array &$facts): array
    {
        if ($node instanceof SequenceNode) {
            $walked = [0.0, 0.0, false];
            $before = $facts['ways'];
            foreach ($node->children as $child) {
                $walked = self::then($walked, self::walk($child, $caseless, $reached, $kept, $facts), $facts);
                $ways = self::ways($child);
                if ($ways > 1.0) {
                    $reached = self::ONCE === $reached && self::isOneRun($child) ? self::EACH_CHARACTER : self::OFTEN;
                    $facts['ways'] = min(self::MOST, $facts['ways'] * $ways);
                }
            }

            $facts['ways'] = $before;

            return $walked;
        }

        if ($node instanceof AlternationNode) {
            $tail = 0.0;
            foreach ($node->alternatives as $branch) {
                [$head, $left] = self::walk($branch, $caseless, $reached, $kept, $facts);
                $facts['longest'] = max($facts['longest'], self::GROUP + $head);
                $tail = max($tail, self::GROUP + $left);
            }

            return [self::GROUP, $tail, true];
        }

        if ($node instanceof QuantifierNode) {
            return self::walkRepeat($node, $caseless, $reached, $kept, $facts);
        }

        if ($node instanceof GroupNode) {
            $looks = !\in_array($node->type, self::READ_AS_WRITTEN, true);
            $restarts = $facts['restarts'];
            // A lookbehind of several lengths starts again from each.
            $spread = \in_array($node->type, [GroupType::LookbehindPositive, GroupType::LookbehindNegative], true) ? self::spread($node->child) : 0.0;
            if ($spread > 0.0 && $facts['ways'] <= self::FEW_WAYS) {
                $facts['restarts'] = 1.0;
                $facts['onceBehind'] = max($facts['onceBehind'], $spread);
            } elseif ($spread > 0.0) {
                $facts['behind'] = max($facts['behind'], $spread);
            }

            // One the attempt enters once reads at most one run it gives
            // nothing of back.
            [$head, $tail, $steps] = self::walk($node->child, $caseless, $reached, $kept || ($looks && self::ONCE !== $reached), $facts);
            $facts['restarts'] = $restarts;
            if (GroupType::Capturing === $node->type || GroupType::Named === $node->type) {
                $facts['captures']++;
                $facts['longest'] = max($facts['longest'], self::GROUP + $head);

                return [self::GROUP, self::GROUP + $tail, true];
            }

            if ($looks) {
                $facts['longest'] = max($facts['longest'], self::GROUP + $head, $tail);

                return [self::GROUP, self::GROUP, true];
            }

            return [self::GROUP + $head, self::GROUP + $tail, $steps];
        }

        if ($node instanceof ConditionalNode) {
            $walked = self::walk($node->condition, $caseless, $reached, $kept, $facts);
            [$head, $tail, $steps] = self::walk($node->yes, $caseless, $reached, $kept, $facts);
            [$otherHead, $otherTail, $otherSteps] = self::walk($node->no, $caseless, $reached, $kept, $facts);
            $facts['longest'] = max($facts['longest'], $head, $tail, $otherHead, $otherTail);

            return self::then($walked, [self::GROUP + max($head, $otherHead), self::GROUP + max($tail, $otherTail), $steps && $otherSteps], $facts);
        }

        if ($node instanceof ScriptRunNode && null !== $node->content) {
            [$head, $tail] = self::walk($node->content, $caseless, $reached, $kept || $node->isAtomic, $facts);
            $facts['longest'] = max($facts['longest'], self::GROUP + $head, $tail);
            $facts['compared'] = max($facts['compared'], self::SCRIPT_RUN);

            return [self::GROUP, self::GROUP, true];
        }

        if ($node instanceof DefineNode) {
            self::walk($node->content, $caseless, self::OFTEN, $kept, $facts);

            return [self::GROUP, self::GROUP, false];
        }

        if ($node instanceof SubroutineNode) {
            $facts['called'] = true;

            return [self::GROUP, self::GROUP, true];
        }

        if ($node instanceof BackrefNode) {
            $facts['compared'] = max($facts['compared'], $caseless && self::ONCE !== $reached ? self::ATOM_RUN : self::COMPARED);
            if ($caseless && self::ONCE === $reached) {
                self::readOnce(self::ATOM_RUN, \INF, $facts);
            }
        } elseif ($facts['unicode'] && self::isCluster($node)) {
            $facts['compared'] = max($facts['compared'], self::ATOM_RUN);
        }

        $cost = self::item($node, $caseless, $facts['unicode'], $facts['tabled']);
        if ($node instanceof BackrefNode) {
            $cost = min(self::MOST, $cost + self::NAMESAKE * self::namesakes($node, $facts['groups'], $facts['namesakes']));
        }

        return [$cost, $cost, false];
    }

    /**
     * The walk through a repeat: its least rounds, which no step parts, then
     * a step for each other of a group. One of a single character reads its
     * run at once, and gives it back a step at a time where it may. What an
     * attempt does not get to often makes none of its steps longer.
     *
     * @param self::ONCE|self::EACH_CHARACTER|self::OFTEN $reached
     * @param Facts                                       $facts
     *
     * @param-out Facts $facts
     *
     * @return array{float, float, bool}
     */
    private static function walkRepeat(QuantifierNode $node, bool $caseless, int $reached, bool $kept, array &$facts): array
    {
        $least = $node->bounds->min ?? 0;
        $most = $node->bounds?->max;
        $atom = $node->node;
        $isPossessive = QuantifierType::Possessive === $node->type;
        $facts['rounds'] = $facts['rounds'] || (1 !== $most && !self::isSingle($atom));
        if (self::isSingle($atom)) {
            $nested = match (true) {
                $facts['restarts'] > 0.0 => 'restartedReads',
                $facts['ways'] > self::FEW_WAYS => 'nestedReads',
                default => 'onceNestedReads',
            };
            $facts[$nested] = max($facts[$nested], null === $most || $isPossessive ? 0.0 : ($most - $least) * max(1.0, $facts['restarts']));
            [$item] = self::walk($atom, $caseless, $reached, $kept, $facts);
            $item = max($item, match (true) {
                self::isCluster($atom) => self::CLUSTER_RUN,
                $atom instanceof DotNode => self::ATOM_RUN,
                default => $facts['unicode'] && (LastCodeUnit::literalCharacter($atom, true) ?? 0) > 0x7F ? self::WIDE_CHARACTER : 0.0,
            });
            $isShort = null !== $most && $most <= self::SHORT_RUN;
            if ($most !== $least && !$isShort && !$isPossessive) {
                $facts['scanned'] = max($facts['scanned'], $facts['tabled'] ? self::SCANNED : 2 * self::SCANNED);
            }

            if ($facts['unicode'] && self::isCluster($atom)) {
                $facts[self::ONCE === $reached ? 'onceClusters' : 'clusters'] = max($facts[self::ONCE === $reached ? 'onceClusters' : 'clusters'], (float) ($most ?? \INF));
                $facts['clustered'] += self::ONCE === $reached ? 1.0 : 0.0;
            }

            if ($most !== $least && !$isShort) {
                $run = match (true) {
                    self::WIDE_CHARACTER === $item => self::WIDE_CHARACTER,
                    $atom instanceof LiteralNode => self::LITERAL_RUN,
                    $facts['tabled'] && self::isTabled($atom) => self::TABLED_RUN,
                    self::isCluster($atom), $atom instanceof DotNode => $item,
                    default => self::ATOM_RUN + max(0.0, $item - self::CHARACTER),
                };
                if (self::ONCE === $reached || $facts['ways'] <= self::FEW_WAYS) {
                    self::readOnce($run * $facts['ways'], (float) ($most ?? \INF), $facts);
                } elseif (self::EACH_CHARACTER === $reached && ($isPossessive || $kept)) {
                    $facts['run'] = max($facts['run'], (float) ($most ?? \INF));
                    $facts['eachRun'] = max($facts['eachRun'], $run);
                    $facts['eachRuns']++;
                } else {
                    $facts['run'] = max($facts['run'], (float) ($most ?? \INF));
                    $facts['lookedAt'] = $kept ? max($facts['lookedAt'], $run) : $facts['lookedAt'];
                    $facts['possessed'] = max($facts['possessed'], $isPossessive || $kept ? $run : self::RUN);
                }
            }

            // One that may read nothing still compares a character with each
            // item of its class to know it.
            $read = $isShort && ($isPossessive || $kept) ? $most : $least;
            $facts['counted'] = max($facts['counted'], (float) $read);
            $cost = min(self::MOST, self::GROUP + (0 === $read && 0 !== $most ? max(0.0, $item - self::CHARACTER) : min($read, $facts['text']) * $item));
            if (self::OFTEN !== $reached) {
                $facts[self::ONCE === $reached ? 'once' : 'each'] += $cost;
                $cost = self::GROUP;
            } elseif ($facts['ways'] > self::FEW_WAYS) {
                $facts['grouped'] = max($facts['grouped'], (float) $least);
            }

            return [$cost, $cost, false];
        }

        $again = $most !== $least || $least > 1 ? self::OFTEN : $reached;
        $beside = $facts['nested'];
        $facts['nested'] = 0.0;
        $ways = $facts['ways'];
        $facts['ways'] = self::OFTEN === $again ? self::MOST : $ways;
        $restarts = $facts['restarts'];
        $facts['restarts'] = min(self::MOST, $restarts * max(1, $most ?? 1));
        [$head, $tail, $steps] = self::walk($atom, $caseless, $again, $kept || $isPossessive, $facts);
        $facts['ways'] = $ways;
        $facts['restarts'] = $restarts;
        $facts['longest'] = max($facts['longest'], $tail + $head);
        $rounds = (float) $least;
        if (self::holdsACharacter($atom)) {
            $facts['counted'] = max($facts['counted'], $rounds);
            $rounds = min($rounds, $facts['text']);
            if (self::OFTEN !== $reached && !$steps) {
                $facts[self::ONCE === $reached ? 'once' : 'each'] += $rounds * $head;
                $rounds = 1.0;
            }
        }

        $walked = match (true) {
            0 === $least => [0.0, 0.0, false],
            $steps => [$head, $tail, true],
            default => [min(self::MOST, $rounds * $head), min(self::MOST, $rounds * $tail), false],
        };
        $nested = null === $most ? 0.0 : (float) ($most - $least);
        if ($facts['ways'] <= self::FEW_WAYS && 0.0 === $facts['restarts'] && self::holdsACharacter($atom)) {
            $facts['onceNested'] = max($facts['onceNested'], $nested);
        } elseif (self::readsText($atom)) {
            $facts['nested'] += $nested;
        } else {
            $tail = min(self::MOST, $tail + self::NESTED * $nested);
        }

        $facts['nested'] = max($facts['nested'], $beside);
        if ($most !== $least) {
            $walked = self::then($walked, [self::GROUP, self::GROUP + $tail, true], $facts);
        }

        return $isPossessive ? self::then($walked, [self::GROUP, self::GROUP, true], $facts) : $walked;
    }

    /**
     * Notes a run the attempt gets to once, and what a character takes in
     * it: one step reads it, whatever the text is long.
     *
     * @param Facts $facts
     *
     * @param-out Facts $facts
     */
    private static function readOnce(float $run, float $most, array &$facts): void
    {
        $facts['onceRun'] += $run;
        $facts['onceRuns']++;
        $facts['onceMost'] = max($facts['onceMost'], $most);
        $facts['onceRate'] = max($facts['onceRate'], $run);
    }

    /**
     * @param array{float, float, bool} $first
     * @param array{float, float, bool} $next
     * @param Facts                     $facts
     *
     * @param-out Facts $facts
     *
     * @return array{float, float, bool}
     */
    private static function then(array $first, array $next, array &$facts): array
    {
        $between = min(self::MOST, $first[1] + $next[0]);
        $facts['longest'] = max($facts['longest'], $between);

        return [$first[2] ? $first[0] : $between, $next[2] ? $next[1] : $between, $first[2] || $next[2]];
    }

    /**
     * How many ways the engine may try the item at most, and so get to what
     * follows it: one for each branch, any number for a repeat of more than
     * one count or a call, and one alone for a lookaround or an atomic
     * group, which nothing goes back into.
     */
    private static function ways(NodeInterface $node): float
    {
        if ($node instanceof SubroutineNode || ($node instanceof QuantifierNode && QuantifierType::Possessive !== $node->type && (null === $node->bounds || $node->bounds->min !== $node->bounds->max))) {
            return self::MOST;
        }

        if ($node instanceof QuantifierNode) {
            return min(self::MOST, self::ways($node->node) ** max(1, min(self::SHORT_RUN, $node->bounds->min ?? 1)));
        }

        if ($node instanceof GroupNode && !\in_array($node->type, self::READ_AS_WRITTEN, true)) {
            return 1.0;
        }

        $ways = array_map(self::ways(...), $node->getChildren());

        return min(self::MOST, $node instanceof AlternationNode || $node instanceof ConditionalNode ? max(2.0, array_sum($ways)) : array_product($ways));
    }

    /**
     * Whether the item, known to come back, is the repeat of one character,
     * in a group or not: it is tried once for each it gives back.
     */
    private static function isOneRun(NodeInterface $node): bool
    {
        while ($node instanceof GroupNode) {
            $node = $node->child;
        }

        return $node instanceof QuantifierNode && self::isSingle($node->node);
    }

    private static function isSingle(NodeInterface $node): bool
    {
        return ($node instanceof LiteralNode && \strlen($node->value) < 5) || $node instanceof CharLiteralNode || $node instanceof ControlCharNode || $node instanceof DotNode
            || $node instanceof CharTypeNode || $node instanceof CharClassNode || $node instanceof ExtendedCharClassNode || $node instanceof UnicodePropNode || $node instanceof BackrefNode;
    }

    /**
     * Whether the node is a group of one item that reads a character at
     * least: its rounds are no more than those of the text.
     */
    private static function holdsACharacter(NodeInterface $node): bool
    {
        $item = $node instanceof GroupNode ? $node->child : null;

        return null !== $item && self::isSingle($item) && !$item instanceof BackrefNode && !($item instanceof LiteralNode && '' === $item->value);
    }

    /**
     * How many more characters than others the repeats in the node may read:
     * those a lookbehind starts from, but one.
     */
    private static function spread(NodeInterface $node): float
    {
        $inside = array_map(self::spread(...), $node->getChildren());
        if ($node instanceof AlternationNode) {
            return max([0.0, ...$inside]);
        }

        $most = $node instanceof QuantifierNode ? $node->bounds->max ?? self::SHORT_TEXT : 1;

        return min(self::MOST, $most * array_sum($inside) + ($node instanceof QuantifierNode ? $most - ($node->bounds->min ?? 0) : 0.0));
    }

    /**
     * Whether every way through the node reads a character at least.
     */
    private static function readsText(NodeInterface $node): bool
    {
        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $branch) {
                if (!self::readsText($branch)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                if (self::readsText($child)) {
                    return true;
                }
            }

            return false;
        }

        return match (true) {
            $node instanceof GroupNode => \in_array($node->type, self::READ_AS_WRITTEN, true) && self::readsText($node->child),
            $node instanceof QuantifierNode => ($node->bounds->min ?? 0) > 0 && self::readsText($node->node),
            $node instanceof BackrefNode, $node instanceof LiteralNode && '' === $node->value => false,
            default => $node instanceof LiteralNode || self::isSingle($node),
        };
    }

    /**
     * Whether the engine looks a byte up in a table for the atom, where
     * neither u nor "(*UCP)" is set: a type, or a class without a property.
     */
    private static function isTabled(NodeInterface $node): bool
    {
        if ($node instanceof CharClassNode) {
            return !self::holdsProperty($node->expression);
        }

        return $node instanceof CharTypeNode && !self::readsSeveral($node);
    }

    private static function isCluster(NodeInterface $node): bool
    {
        return $node instanceof CharTypeNode && 'X' === $node->value;
    }

    /**
     * Whether the engine reads the item as one, of a character or more.
     */
    private static function readsSeveral(NodeInterface $node): bool
    {
        return $node instanceof CharTypeNode && \in_array($node->value, ['R', 'X'], true);
    }

    /**
     * Whether the node holds a run, whether something in it may fail after
     * one, and whether a round of a loop may then leave that run to the
     * next: in a branch, "(?:a+x|a)+", or in a lookaround. A call may do
     * all of it.
     *
     * @return array{bool, bool, bool}
     */
    private static function runs(NodeInterface $node): array
    {
        if ($node instanceof SubroutineNode) {
            return [true, true, true];
        }

        $holds = $node instanceof QuantifierNode && null !== $node->bounds && null === $node->bounds->max;
        $isBranched = $node instanceof AlternationNode || $node instanceof ConditionalNode;
        $before = $fails = $leaves = false;
        foreach ($node instanceof CharClassNode || $node instanceof ExtendedCharClassNode ? [] : $node->getChildren() as $child) {
            [$held, $failed, $left] = self::runs($child);
            $fails = $fails || $failed || ($before && !$isBranched);
            $leaves = $leaves || $left || ($failed && $isBranched);
            $before = $before || $held;
        }

        $looks = $node instanceof GroupNode && \in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);

        return [$holds || $before, $fails, $leaves || ($looks && $before)];
    }

    private static function holdsProperty(NodeInterface $node): bool
    {
        if ($node instanceof UnicodePropNode) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::holdsProperty($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What an item that makes no step takes.
     */
    private static function item(NodeInterface $node, bool $caseless, bool $unicode, bool $tabled): float
    {
        return match (true) {
            $node instanceof CommentNode => 0.0,
            $node instanceof LiteralNode => 1.0 + \strlen($node->value) / ($caseless ? 1 : 4),
            $node instanceof BackrefNode => self::REFERENCE,
            $node instanceof CharClassNode => self::CHARACTER + self::CLASS_ITEM * self::classItems($node->expression, $caseless, $unicode, $tabled),
            $node instanceof ExtendedCharClassNode => self::CHARACTER + 2 * self::CLASS_ITEM * self::classItems($node->expression, $caseless, $unicode, $tabled),
            default => self::CHARACTER,
        };
    }

    /**
     * How many items of a class the engine may compare one by one: its
     * properties, a type or a POSIX class read as one under u and under
     * "(*UCP)", and the characters past the 256 its table holds, under u,
     * with their other cases. The table holds what a class reads below
     * U+0100 whatever the pattern writes: "[\d\xE9]" compares nothing.
     */
    private static function classItems(NodeInterface $node, bool $caseless, bool $unicode, bool $tabled): int
    {
        if ($node instanceof UnicodePropNode) {
            return 1;
        }

        if ($node instanceof CharTypeNode || $node instanceof PosixClassNode) {
            return $tabled ? 0 : (\in_array($node instanceof CharTypeNode ? $node->value : '', ['h', 'H'], true) ? self::BLANKS : 1);
        }

        $character = $node instanceof RangeNode ? null : LastCodeUnit::literalCharacter($node, $unicode);
        [$from, $to] = $node instanceof RangeNode
            ? [LastCodeUnit::literalCharacter($node->start, $unicode), LastCodeUnit::literalCharacter($node->end, $unicode)]
            : [$character, $character];
        if (null !== $from && null !== $to) {
            return $unicode ? self::pastTheTable($from, $to, $caseless) : 0;
        }

        $items = $node instanceof ClassSetOperationNode ? 1 : 0;
        foreach ($node->getChildren() as $child) {
            $items += self::classItems($child, $caseless, $unicode, $tabled);
        }

        return $items;
    }

    /**
     * How many items the characters of a range under u are compared by, past
     * the 256 the table holds: one, and without case those of its letters,
     * the few below U+0100 with a case past it among them.
     */
    private static function pastTheTable(int $from, int $to, bool $caseless): int
    {
        if (!$caseless) {
            return $to > 0xFF ? 1 : 0;
        }

        $items = $to > 0xFF ? min(self::CASES, 4 * ($to - max($from, 0x100) + 1)) : 0;
        foreach (self::CASES_PAST_THE_TABLE as $letter => $cases) {
            $items += $from <= $letter && $letter <= $to ? $cases : 0;
        }

        return $items;
    }

    /**
     * How many groups a reference looks at besides the first one: the
     * numbers of those that bear its name, tried in turn until one is set. A
     * number stands for one place, whichever branch of a branch reset fills
     * it. They are counted once for a name, however many references read it.
     *
     * @param array<string, int> $counted
     *
     * @param-out array<string, int> $counted
     */
    private static function namesakes(BackrefNode $node, GroupIndex $index, array &$counted): int
    {
        $groups = $index->groupsReferencedBy($node);
        if (!isset($groups[1])) {
            return 0;
        }

        return $counted[GroupReader::targetOf($node, $groups[0], $index)] ??= \count(self::numbersOf($groups, $index)) - 1;
    }

    /**
     * The numbers of the groups, each once.
     *
     * @param list<GroupNode> $groups
     *
     * @return array<int, true>
     */
    private static function numbersOf(array $groups, GroupIndex $index): array
    {
        $numbers = [];
        foreach ($groups as $group) {
            $numbers[$index->numberOf($group) ?? 0] = true;
        }

        return $numbers;
    }

    /**
     * The most characters the counts of the node name, a loop read once, a
     * call or a reference as the group it names; how many of those stand
     * there besides inside the group they name, or name none, as "(?R)"
     * does; and the most a group of it reads, which is what each of these
     * may stand for.
     *
     * @param array<int|string, array{float, float, float}|null> $read what each group read so far
     *                                                                 reaches, null for one being read
     *
     * @param-out array<int|string, array{float, float, float}|null> $read
     *
     * @return array{float, float, float}
     */
    private static function reach(NodeInterface $node, GroupIndex $groups, array &$read): array
    {
        if ($node instanceof QuantifierNode) {
            [$characters, $references, $group] = self::reach($node->node, $groups, $read);
            $times = $node->bounds->max ?? max(1, $node->bounds->min ?? 0);

            return [min(self::MOST, $characters * $times), min(self::MOST, $references * $times), $group];
        }

        if ($node instanceof SubroutineNode) {
            return self::reachOfGroups($groups->groupsCalledBy($node), $groups, $read);
        }

        if ($node instanceof BackrefNode) {
            return self::reachOfReference($node, $groups, $read);
        }

        if ($node instanceof LiteralNode) {
            return [(float) \strlen($node->value), 0.0, 0.0];
        }

        $children = $node->getChildren();
        if ([] === $children || $node instanceof CharClassNode || $node instanceof ExtendedCharClassNode) {
            // "\R" and "\X" read "\r\n" as one.
            return [self::readsSeveral($node) ? 2.0 : 1.0, 0.0, 0.0];
        }

        $key = $node instanceof GroupNode ? spl_object_id($node) : null;
        if (null !== $key) {
            if (isset($read[$key])) {
                return $read[$key];
            }

            $read[$key] = null;
        }

        $characters = 0.0;
        $references = 0.0;
        $most = 0.0;
        foreach ($children as $child) {
            [$reached, $named, $group] = self::reach($child, $groups, $read);
            $most = max($most, $group);
            if ($node instanceof AlternationNode) {
                $characters = max($characters, $reached);
                $references = max($references, $named);
            } else {
                $characters = min(self::MOST, $characters + $reached);
                $references = min(self::MOST, $references + $named);
            }
        }

        if (null === $key) {
            return [$characters, $references, $most];
        }

        return $read[$key] = [$characters, $references, max($most, $characters)];
    }

    /**
     * What a reference reaches. A name stands for the numbers of the groups
     * that bear it, and a number for every group a branch reset gives it,
     * named or not: "(?|(?<n>x)|(a{9}))\k<n>" reads nine letters twice. The
     * groups of a name, or of a number, are read once, however many
     * references name them.
     *
     * @param array<int|string, array{float, float, float}|null> $read
     *
     * @param-out array<int|string, array{float, float, float}|null> $read
     *
     * @return array{float, float, float}
     */
    private static function reachOfReference(BackrefNode $node, GroupIndex $groups, array &$read): array
    {
        $named = $groups->groupsReferencedBy($node);
        $target = [] === $named ? null : GroupReader::targetOf($node, $named[0], $groups);
        if (null !== $target && isset($read[$target])) {
            return $read[$target];
        }

        $most = null === $target ? self::reachOfGroups([], $groups, $read) : [0.0, 0.0, 0.0];
        foreach (array_keys(self::numbersOf($named, $groups)) as $number) {
            $most = self::most($most, $read['number '.$number] ??= self::reachOfGroups($groups->groupsReferencedBy(new BackrefNode('\\'.$number, 0, 0)), $groups, $read));
        }

        return null === $target ? $most : $read[$target] = $most;
    }

    /**
     * @param array{float, float, float} $reached
     * @param array{float, float, float} $other
     *
     * @return array{float, float, float}
     */
    private static function most(array $reached, array $other): array
    {
        return [max($reached[0], $other[0]), max($reached[1], $other[1]), max($reached[2], $other[2])];
    }

    /**
     * What the groups a call or a number names reach, the most of them: one
     * read for the first time is read here, and one being read stands for
     * the most a group reads.
     *
     * @param list<GroupNode>                                    $named
     * @param array<int|string, array{float, float, float}|null> $read
     *
     * @param-out array<int|string, array{float, float, float}|null> $read
     *
     * @return array{float, float, float}
     */
    private static function reachOfGroups(array $named, GroupIndex $groups, array &$read): array
    {
        if ([] === $named) {
            return [0.0, 1.0, 0.0];
        }

        $most = [0.0, 0.0, 0.0];
        foreach ($named as $group) {
            $id = spl_object_id($group);
            $most = self::most($most, \array_key_exists($id, $read) && null === $read[$id] ? [0.0, 1.0, 0.0] : self::reach($group, $groups, $read));
        }

        return $most;
    }
}
