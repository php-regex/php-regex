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

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Exception\RegexException;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\RegexParser;

/**
 * How PCRE2's JIT reads the skips of a pattern, and the verbs beside them,
 * where its interpreter, which alone is given a drawn string, is known to
 * read them otherwise: the pattern written again, so that what the
 * interpreter answers for it tells what the JIT does.
 *
 * A "(*SKIP:NAME)" backtracked onto where a "(*MARK:NAME)" was met moves
 * the search to that mark in both. Where none was, the JIT passes over it,
 * and the interpreter starts the attempt again without the skips it ran so
 * far: an anchored pattern has no second attempt, and fails; another passes
 * over a skip whose mark was met, with the others. In a negative
 * lookaround, in the lookaround a condition asks and in a group a call
 * runs, the JIT ends that part alone, the mark met or not, as "(*PRUNE)"
 * does there. The condition "(?(R)" tells a call from the group itself.
 *
 * Under the "A" modifier, the JIT goes on from where a skip moves the
 * search, named or not, and the interpreter tries the first start alone.
 *
 * The two do not pass over the same starts where the characters past a
 * lookahead cannot match: a "(*SKIP)" or a "(*COMMIT)" the lookahead holds
 * moves or ends the search of the one that tries such a start alone, the
 * interpreter most often.
 *
 * A verb met in a group that runs in itself, past a call that ended, ends
 * the call it stands in for the JIT, and that other one for the
 * interpreter.
 *
 * @internal
 */
final class SkipsUnderTheJit
{
    /**
     * What a skip the JIT passes over is written as where the pattern calls
     * a group: nothing, and in a call the end of that call.
     */
    private const PASSED_OVER = '(?(R)(*PRUNE))';

    /**
     * What a skip the JIT passes over is written as where nothing is
     * called: a mark no skip names. PCRE2 compiles what stands around it as
     * it does around the skip: a repeat before nothing at all may keep what
     * it would have given back.
     */
    private const MARK = '(*MARK:%s)';

    /**
     * Where the interpreter stops with an error once it backtracks there:
     * it calls a group that does nothing but call itself. In a lookahead,
     * that adds no length to a lookbehind.
     */
    private const STOP = '(?:|(?=(?&%s)))';

    /**
     * The group a stop calls, past the end of the pattern: a quote left
     * open there ends first, and a comment.
     */
    private const GROUP_OF_A_STOP = '\E%s(?(DEFINE)(?<%s>(?&%2$s)))';

    /**
     * Has the interpreter try the starts it knows that no match begins at:
     * the JIT may try one, and meet a verb there.
     */
    private const EVERY_START = '(*NO_START_OPT)';

    /**
     * @param string|null $atStart    a pattern whose match at the first start of a string is a match of the JIT;
     *                                null where none is known
     * @param string|null $settled    the pattern where the interpreter stops, and gives no answer, once it comes
     *                                back to a verb the two may read otherwise: the answer it gives is the JIT's.
     *                                Null where it is not written, the next one being exact
     * @param string|null $pattern    the pattern as the JIT reads its verbs, or, where it is not exact, one that
     *                                matches every string the JIT matches; null where neither can be written
     * @param bool        $exact      whether it matches those strings alone
     * @param bool        $everyStart whether it is searched at every start, where the "A" modifier ties the pattern
     *                                to the first
     */
    private function __construct(
        public readonly ?string $atStart = null,
        public readonly ?string $settled = null,
        public readonly ?string $pattern = null,
        public readonly bool $exact = false,
        public readonly bool $everyStart = false,
    ) {}

    /**
     * What the JIT makes of the skips of the pattern, and of the verbs
     * beside them; null where it runs none the interpreter reads otherwise,
     * as in a pattern that opens with "(*NO_JIT)".
     */
    public static function of(string $regex, RegexParser $parser): ?self
    {
        if (1 !== LibraryPcre::match('/\(\*(?:SKIP|COMMIT|PRUNE|THEN)/', $regex)) {
            return null;
        }

        try {
            $tree = $parser->parse($regex);
        } catch (RegexException) {
            return new self();
        }

        $source = $tree->source ?? '';
        $verbs = [];
        $calls = [];
        $marks = [];
        // "(?(R)" asks for a group of that name where there is one.
        $groupNamedR = false;
        $lineEnd = '';
        // Whether a group a call runs may run in itself: whether a verb and
        // a call stand in groups, or a call runs the whole pattern.
        $verbCalled = $callCalled = $callsAll = false;
        foreach (self::places($tree->pattern) as [$node, $alone, $around, $called]) {
            if ($node instanceof SubroutineNode) {
                $calls[] = $node;
                $callCalled = $callCalled || $called;
                $callsAll = $callsAll || $node->callsWholePattern();
            } elseif ($node instanceof PcreVerbNode && 'NO_JIT' === $node->name) {
                // PCRE2 refuses it anywhere but where the pattern opens.
                return null;
            } elseif ($node instanceof PcreVerbNode && 'MARK' === $node->name) {
                $marks[$node->argument ?? ''] = true;
            } elseif ($node instanceof PcreVerbNode && \in_array($node->name, ['SKIP', 'COMMIT', 'PRUNE', 'THEN'], true)) {
                $verbs[] = [$node, $alone, $around];
                $verbCalled = $verbCalled || $called;
            } elseif ($node instanceof CommentNode && $node->isExtended && \strlen($source) === $node->endPosition) {
                $lineEnd = "\r\n";
            }
            $groupNamedR = $groupNamedR || ($node instanceof GroupNode && 'R' === $node->name);
        }

        $anchored = str_contains($tree->flags, 'A');
        $runsInItself = [] !== $verbs && ($callsAll || ($callCalled && $verbCalled));
        $apart = $runsInItself;
        $passedOver = $endedAlone = $marked = $moves = $everyStart = $then = false;
        foreach ($verbs as [$verb, $alone, $around]) {
            $then = $then || 'THEN' === $verb->name;
            $named = self::skipsToAName($verb);
            $apart = $apart || $named;
            if ($alone) {
                $endedAlone = $endedAlone || $named;

                continue;
            }

            $passedOver = $passedOver || $named;
            $marked = $marked || ($named && isset($marks[$verb->argument ?? '']));
            if ($named ? isset($marks[$verb->argument ?? '']) : \in_array($verb->name, ['SKIP', 'COMMIT'], true)) {
                // It moves the search, or ends it.
                $moves = true;
                $everyStart = $everyStart || ($anchored && 'SKIP' === $verb->name);
                $apart = $apart || $around || $everyStart;
            }
        }
        if (!$apart) {
            return null;
        }

        // An attempt that matches came back to no verb that ends it: it is
        // the same for both, but for a part that is ended alone, for the
        // calls of a group in itself, and for "(*THEN)", which the JIT
        // reads otherwise past some lookaheads.
        $atStart = $runsInItself || $endedAlone || $then ? null : $regex;
        if ($groupNamedR && $passedOver) {
            return new self($atStart);
        }

        $name = self::freeName($regex);
        $stop = \sprintf(self::STOP, $name);
        $group = [\strlen($source) => [\strlen($source), \sprintf(self::GROUP_OF_A_STOP, $lineEnd, $name)]];

        $exact = !$moves && !$then;
        $settled = null;
        if (!$exact || $runsInItself) {
            $stops = self::stops($verbs, $stop, $runsInItself, [] !== $calls && !$groupNamedR) + $group;
            [$end, $text] = $stops[0] ?? [0, ''];
            $settled = ClassesOfTheTarget::spliced($regex, $tree, [0 => [$end, self::EVERY_START.$text]] + $stops);
        }

        $read = self::asRead($verbs, [] === $calls ? \sprintf(self::MARK, $name) : self::PASSED_OVER);
        if ($runsInItself) {
            $read += self::holding($calls, $source, $stop) + $group;
        }
        $pattern = $then ? null : ClassesOfTheTarget::spliced($regex, $tree, $read);
        if (null !== $pattern && $everyStart) {
            [$body, $modifiers] = self::cut($pattern);
            $pattern = $body.str_replace('A', '', $modifiers);
        }

        return new self($atStart ?? ($marked ? null : $pattern), $settled, $pattern, null !== $pattern && $exact, $everyStart);
    }

    /**
     * What each verb is written as where the interpreter is to stop once it
     * comes back to one the JIT may read otherwise: "(*PRUNE)" ends the
     * attempt in both, and each verb the part it stands in, where that is
     * ended alone.
     *
     * @param list<array{PcreVerbNode, bool, bool}> $verbs
     *
     * @return array<int, array{int, string}> what to write from where to where in the pattern
     */
    private static function stops(array $verbs, string $stop, bool $runsInItself, bool $called): array
    {
        $texts = [];
        foreach ($verbs as [$verb, $alone]) {
            $text = match (true) {
                $runsInItself || 'THEN' === $verb->name => $stop,
                $alone || 'PRUNE' === $verb->name => '(*PRUNE)',
                $called => '(?(R)(*PRUNE)|'.$stop.')',
                default => $stop,
            };
            $texts[$verb->startPosition] = [$verb->endPosition, $text];
        }

        return $texts;
    }

    /**
     * What each verb is written as where the pattern is to match every
     * string the JIT matches. One that moves the search or ends it ends the
     * attempt: the pattern keeps the matches it had, and more, at every
     * start the search may go to. One the JIT may pass over is passed over.
     *
     * @param list<array{PcreVerbNode, bool, bool}> $verbs
     *
     * @return array<int, array{int, string}> what to write from where to where in the pattern
     */
    private static function asRead(array $verbs, string $passedOver): array
    {
        $texts = [];
        foreach ($verbs as [$verb, $alone]) {
            $texts[$verb->startPosition] = [$verb->endPosition, !$alone && self::skipsToAName($verb) ? $passedOver : '(*PRUNE)'];
        }

        return $texts;
    }

    /**
     * What the calls of a group that may run in itself are written as: they
     * hold what they matched, so that a verb met past one ends the call it
     * stands in, and the interpreter stops where one would give some back.
     *
     * @param list<SubroutineNode> $calls
     *
     * @return array<int, array{int, string}> what to write from where to where in the pattern
     */
    private static function holding(array $calls, string $source, string $stop): array
    {
        $texts = [];
        foreach ($calls as $call) {
            $written = substr($source, $call->startPosition, $call->endPosition - $call->startPosition);
            $texts[$call->startPosition] = [$call->endPosition, '(?:(?>'.$written.')'.$stop.')'];
        }

        return $texts;
    }

    /**
     * A name no group of the pattern has.
     */
    private static function freeName(string $regex): string
    {
        $number = 0;
        while (str_contains($regex, 'stop'.$number)) {
            $number++;
        }

        return 'stop'.$number;
    }

    /**
     * A delimited pattern cut past its closing delimiter: PHP allows
     * letters, spaces and line ends after it.
     *
     * @return array{0: string, 1: string}
     */
    private static function cut(string $regex): array
    {
        $closesAt = \strlen(rtrim($regex, "a..zA..Z \r\n"));

        return [substr($regex, 0, $closesAt), substr($regex, $closesAt)];
    }

    /**
     * Whether the verb is a "(*SKIP:NAME)": PCRE2 reads "(*SKIP:)", whose
     * name is empty, as "(*SKIP)".
     */
    private static function skipsToAName(PcreVerbNode $verb): bool
    {
        return 'SKIP' === $verb->name && !\in_array($verb->argument, [null, ''], true);
    }

    /**
     * The nodes of a tree, each with whether it stands in a part the JIT
     * ends alone, "(?(DEFINE)" among them, which calls alone run; in a
     * lookaround; and in a group a call may run.
     *
     * @return \Generator<int, array{NodeInterface, bool, bool, bool}>
     */
    private static function places(NodeInterface $tree): \Generator
    {
        $left = [[$tree, false, false, false]];
        while (null !== $place = array_pop($left)) {
            yield $place;

            [$node, $alone, $around, $called] = $place;
            $type = $node instanceof GroupNode ? $node->type : null;
            $alone = $alone || $node instanceof DefineNode || GroupType::LookaheadNegative === $type || GroupType::LookbehindNegative === $type;
            $around = $around || GroupType::LookaheadPositive === $type || GroupType::LookbehindPositive === $type || GroupType::ScanSubstring === $type;
            $called = $called || GroupType::Capturing === $type || GroupType::Named === $type;
            foreach ($node->getChildren() as $child) {
                $left[] = [$child, $alone || ($node instanceof ConditionalNode && $child === $node->condition), $around, $called];
            }
        }
    }
}
