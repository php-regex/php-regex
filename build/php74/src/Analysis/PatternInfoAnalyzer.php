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

namespace PHPRegex\Parser\Analysis;

use PHPRegex\Parser\BsrConvention;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Parser\Hir\AlternationHir;
use PHPRegex\Parser\Hir\AssertionHir;
use PHPRegex\Parser\Hir\AssertionKind;
use PHPRegex\Parser\Hir\AtomicHir;
use PHPRegex\Parser\Hir\CaptureHir;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassHir;
use PHPRegex\Parser\Hir\ConcatHir;
use PHPRegex\Parser\Hir\EmptyHir;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Hir\RepetitionHir;
use PHPRegex\Parser\NewlineConvention;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\PatternParser;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * Reads, from the tree alone, the facts PCRE2 computes on a compiled pattern
 * (pcre2_pattern_info()) that PHP does not expose, plus the length and the
 * anchoring of what the pattern matches.
 *
 *     $info = (new PatternInfoAnalyzer())->analyze($parser->parse('/(?<y>\d{4})-\d\d/'));
 *     $info->names;          // ['y' => [1]]
 *     $info->minMatchLength; // 7
 *
 * The tree is read as written: a pattern the validator refuses gets an
 * answer, not an error. The longest lookbehind is the one PCRE2 measures at
 * the target, the running PHP's PCRE2 unless one is named, and a match of
 * every subject is told from the classes of that target.
 *
 * analyzePattern() reads a pattern rather than a tree, and answers only for
 * one the parser accepts at its target:
 *
 *     $info = PatternInfoAnalyzer::analyzePattern(RegexParser::create(), '/(?<y>\d{4})-\d\d/');
 */
final class PatternInfoAnalyzer
{
    private ?PcreTarget $target = null;
    /**
     * Rises when a sound bound narrows, or when a fact changes for the same
     * pattern: the same pattern may then get a tighter length range, a
     * proven anchor or a proven sure match it did not have, or another
     * longest lookbehind; or lose a sure match that was not one, as the
     * pattern "[[:<:]]*" did, which finds nothing in an empty subject.
     */
    public const ANALYSIS_VERSION = '5';

    /**
     * A path through the pattern that consumes nothing and asserts nothing.
     */
    private const PATH_FREE = 1;

    /**
     * A path that consumes nothing and asserts start anchors only: "^",
     * "\A", "\G".
     */
    private const PATH_START = 2;

    /**
     * A path that consumes nothing and asserts end anchors only: "$", "\z",
     * "\Z".
     */
    private const PATH_END = 4;

    /**
     * The bits of the three kinds, and the shift that marks a path as one
     * that may have consumed text: the engine does not give that text back
     * for a start anchor after it, through an atomic group or a possessive
     * repeat, and the fact does not read greed.
     */
    private const PATH_KINDS = self::PATH_FREE | self::PATH_START | self::PATH_END;
    private const PATH_EATEN_SHIFT = 3;

    public function __construct(?PcreTarget $target = null)
    {
        $this->target = $target;
    }

    /**
     * The facts of a pattern the parser accepts at its target, read at that
     * target: a pattern that parses can still be one PCRE refuses there, as
     * a \K in a lookbehind on PHP 8.5, and its facts would describe nothing
     * the engine runs.
     *
     * @param RegexParser $parser reads the pattern and judges it, its target the one the facts are read at
     * @param string      $regex  the pattern with its delimiters and flags
     *
     * @throws ExceptionInterface when the parser refuses the pattern at its target: the exception parse() throws, or a
     *                            SemanticErrorException carrying the validation error, its code and its hint
     */
    public static function analyzePattern(RegexParser $parser, string $regex): PatternInfo
    {
        $ast = $parser->parse($regex);

        $validation = $parser->validate($regex);
        if (!$validation->isValid) {
            [$pattern] = PatternParser::extractPatternAndFlags($regex, $parser->target());

            throw new SemanticErrorException((string) $validation->error, $validation->errorCode ?? ErrorCode::InternalUnexpectedState(), $validation->offset, $pattern, null, null, $validation->hint);
        }

        return (new self($parser->target()))->analyze($ast);
    }

    public function analyze(RegexNode $ast): PatternInfo
    {
        $groups = GroupIndex::of($ast->pattern);
        $numbering = $groups->numbering();
        $unicode = $ast->isUnicode();

        $names = [];
        foreach ($numbering->namedGroups as $name => $numbers) {
            sort($numbers);
            $names[$name] = $numbers;
        }
        ksort($names, \SORT_STRING);

        $facts = ['backreference' => 0, 'backslashC' => false, 'keep' => false, 'skip' => false, 'verb' => false, 'lookbehinds' => []];
        $this->collect($ast->pattern, $groups, $facts);

        [$minLength, $maxLength] = $ast->accept(new LengthRangeCalculator($unicode));
        if ($facts['keep']) {
            // "\K" moves where $matches[0] starts: it may hold nothing and, a
            // "\K" read inside a lookbehind starting it before the text the
            // match consumed, more than that text.
            $minLength = 0;
            if ([] !== $facts['lookbehinds']) {
                $maxLength = null;
            }
        }

        $maxLookbehind = $this->maxLookbehind($facts['lookbehinds'], $groups, $unicode);

        [$matchLimit, $depthLimit, $heapLimit, $newline, $bsr, $notEmpty] = self::startOptions($ast->source ?? '');

        $hir = (new HirTranslator($this->target))->translate($ast);
        $source = $ast->source ?? '';
        $groupBefore = static fn (int $position): bool => self::groupBefore($ast->pattern, $position, $source);

        // A "(*NOTEMPTY)" refuses the empty match the paths prove, as the
        // interpreter reads it; the JIT does not honour it, and a fact must
        // hold under both. A backtracking verb, wherever it stands, keeps
        // the engine from the empty path beside it: "(?:a(*COMMIT)b)?" on
        // "a" never tries the empty iteration. Under "A" the attempt is tied
        // to the offset: the scan does not reach the end of the subject for
        // an end anchor, and a start anchor holds at offset 0 only.
        $paths = $notEmpty || $facts['verb'] ? 0 : self::emptyPaths($hir, $unicode);
        $kinds = ($paths | $paths >> self::PATH_EATEN_SHIFT) & self::PATH_KINDS;
        $endReached = false === strpos($ast->flags, 'A') && 0 !== ($kinds & self::PATH_END);

        return new PatternInfo(
            $numbering->maxGroupNumber,
            $names,
            $facts['backreference'],
            $minLength,
            $maxLength,
            $maxLookbehind,
            $facts['backslashC'],
            $matchLimit,
            $depthLimit,
            $heapLimit,
            $newline,
            $bsr,
            // Under JIT, PHP's default, a (*SKIP) starts the next attempt
            // where it points even under "A" (/aa(*SKIP)b|a/A matches "aaa"
            // at 2): the modifier alone proves nothing then.
            (false !== strpos($ast->flags, 'A') && !$facts['skip']) || self::startsAnchored($hir, $groupBefore),
            !$hir->properties->accepts && self::endsAnchored($hir),
            0 !== ($kinds & (self::PATH_FREE | self::PATH_START)) || $endReached,
            0 !== ($kinds & self::PATH_FREE) || $endReached,
        );
    }

    /**
     * The longest branch of the lookbehinds PCRE2 measures (MAXLOOKBEHIND,
     * less the one character "\b", "\B" and "\A" look back at): those
     * outside any other lookbehind, and those it meets while measuring one.
     * It does not meet one past a "(*ACCEPT)" or a "(*FAIL)" that ends the
     * branch, in a DEFINE group from PCRE2 10.35, or in a lookahead before
     * 10.34; inside a lookahead it meets, it measures every lookbehind.
     * Before 10.34 the longest branch it measures for them counts, of a
     * group too.
     *
     * @param list<GroupNode> $outermost the lookbehinds outside any other
     */
    private function maxLookbehind(array $outermost, GroupIndex $groups, bool $unicode): int
    {
        $target = $this->target ?? PcreTarget::runtime();

        // The lookbehinds met while one is measured wait their turn: a
        // valid pattern gives each the same length wherever it is measured.
        $waiting = $outermost;
        $measure = new LookbehindLength($groups, $unicode, true, static function (GroupNode $lookaround) use (&$waiting): void {
            self::collectLookbehinds($lookaround, $waiting);
        }, null, null, $target->supports(PcreFeature::LookbehindInLookaheadMeasured()), $target->supports(PcreFeature::DefineSkippedInLookbehind()), true, !$target->supports(PcreFeature::LookbehindLengthOverflowRefused()));

        $max = 0;
        $measured = [];
        for ($next = 0; $next < \count($waiting); ++$next) {
            $lookbehind = $waiting[$next];
            $id = spl_object_id($lookbehind);
            if (isset($measured[$id])) {
                continue;
            }
            $measured[$id] = $lookbehind;

            foreach ($lookbehind->child instanceof AlternationNode ? $lookbehind->child->alternatives : [$lookbehind->child] as $branch) {
                // A branch the target refuses as too long counts for nothing.
                [$length, , $tooLong] = $measure->branch($branch);
                if (null === $tooLong) {
                    $max = max($max, $length[1] ?? 0);
                }
            }
        }

        // Before PCRE2 10.34 every branch measured counts, of a group in a
        // lookbehind or one it calls too.
        return $target->supports(PcreFeature::LongestLookbehindCountsItsBranchesOnly()) ? $max : max($max, $measure->longestBranch());
    }

    /**
     * Adds the lookbehind itself, or those a lookahead holds outside any
     * other lookbehind, wherever they stand in it.
     *
     * @param list<GroupNode> $into
     */
    private static function collectLookbehinds(NodeInterface $node, array &$into): void
    {
        if (self::isLookbehind($node)) {
            $into[] = $node;

            return;
        }

        foreach ($node->getChildren() as $child) {
            self::collectLookbehinds($child, $into);
        }
    }

    /**
     * @phpstan-assert-if-true GroupNode $node
     */
    private static function isLookbehind(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && (GroupType::LookbehindPositive() === $node->type || GroupType::LookbehindNegative() === $node->type);
    }

    /**
     * @param array{backreference: int, backslashC: bool, keep: bool, skip: bool, verb: bool, lookbehinds: list<GroupNode>} $facts
     */
    private function collect(NodeInterface $node, GroupIndex $groups, array &$facts, bool $inLookbehind = false): void
    {
        if ($node instanceof BackrefNode) {
            $facts['backreference'] = max($facts['backreference'], ...array_merge([0], $this->referencedNumbers($node, $groups)));
        } elseif ($node instanceof ConditionalNode && $node->condition instanceof SubroutineNode && 0 === strncmp($node->condition->reference, 'R&', strlen('R&'))) {
            // PCRE2 counts a named recursion condition as a reference to the
            // group, not a numbered one.
            $facts['backreference'] = max($facts['backreference'], ...array_merge([0], $groups->numbersNamed((string) substr($node->condition->reference, 2))));
        } elseif ($node instanceof CharTypeNode && 'C' === $node->value) {
            $facts['backslashC'] = true;
        } elseif ($node instanceof KeepNode) {
            $facts['keep'] = true;
        } elseif ($node instanceof PcreVerbNode && \in_array($node->name, ['COMMIT', 'PRUNE', 'SKIP', 'THEN'], true)) {
            $facts['verb'] = true;
            $facts['skip'] = $facts['skip'] || 'SKIP' === $node->name;
        } elseif (self::isLookbehind($node) && !$inLookbehind) {
            // A lookbehind inside another is measured, or not, with it.
            $facts['lookbehinds'][] = $node;
        }

        foreach ($node->getChildren() as $child) {
            $this->collect($child, $groups, $facts, $inLookbehind || self::isLookbehind($node));
        }
    }

    /**
     * The numbers of the groups a back reference, or a condition naming a
     * group, may point to; none for a reference that names no group.
     *
     * @return list<int>
     */
    private function referencedNumbers(BackrefNode $node, GroupIndex $groups): array
    {
        $numbers = [];
        foreach ($groups->groupsReferencedBy($node) as $group) {
            $numbers[] = (int) $groups->numberOf($group);
        }

        return $numbers;
    }

    /**
     * The limits, the newline convention and the "\R" convention the
     * options the pattern opens with set, the last setting of each winning,
     * and whether one of them refuses the empty match ("(*NOTEMPTY)",
     * "(*NOTEMPTY_ATSTART)").
     *
     * @return array{int|null, int|null, int|null, NewlineConvention|null, BsrConvention|null, bool}
     */
    private static function startOptions(string $source): array
    {
        [$match, $depth, $heap, $newline, $bsr, $notEmpty] = [null, null, null, null, null, false];
        foreach (StartOptions::items($source) as $option) {
            [$name, $value] = explode('=', $option, 2) + [1 => ''];
            switch (true) {
                case 'LIMIT_MATCH' === $name:
                    $match = (int) $value;
                    break;
                case 'LIMIT_DEPTH' === $name:
                case 'LIMIT_RECURSION' === $name:
                    $depth = (int) $value;
                    break;
                case 'LIMIT_HEAP' === $name:
                    $heap = (int) $value;
                    break;
                case 'BSR_ANYCRLF' === $name:
                case 'BSR_UNICODE' === $name:
                    $bsr = BsrConvention::from(substr($name, 4));
                    break;
                case 'NOTEMPTY' === $name:
                case 'NOTEMPTY_ATSTART' === $name:
                    $notEmpty = true;
                    break;
                default:
                    $newline = NewlineConvention::tryFrom($name) ?? $newline;
                    break;
            }
        }

        return [$match, $depth, $heap, $newline, $bsr, $notEmpty];
    }

    /**
     * The kinds of path through the node that consume nothing and assert
     * nothing the engine could refuse, as PATH_* bits, each shifted by
     * PATH_EATEN_SHIFT when the node may consume text; 0 when no path is
     * proven. A free path proves the match from any offset; one asserting
     * start anchors only holds at offset 0; one asserting end anchors only
     * holds wherever the search starts, as the scan reaches the end of the
     * subject. A path with both kinds proves nothing: "/^$/" fails on "a".
     * "\K" asserts nothing. A word boundary, a lookaround, a back
     * reference, a conditional, a subroutine call, a verb and a callout are
     * not read: "\b" fails on "", "(?=a)" fails on "", "\1" fails on an
     * unset group, "(*FAIL)" always fails.
     */
    private static function emptyPaths(Hir $hir, bool $unicode): int
    {
        switch (true) {
            case true === $hir instanceof EmptyHir:
                $paths = self::PATH_FREE;
                break;
            case true === $hir instanceof AssertionHir:
                switch (true) {
                    case $hir->kind === AssertionKind::SubjectStart():
                    case $hir->kind === AssertionKind::LineStart():
                    case $hir->kind === AssertionKind::MatchStart():
                        $paths = self::PATH_START;
                        break;
                    case $hir->kind === AssertionKind::SubjectEnd():
                    case $hir->kind === AssertionKind::EndOrFinalNewline():
                    case $hir->kind === AssertionKind::LineEnd():
                        $paths = self::PATH_END;
                        break;
                    case $hir->kind === AssertionKind::ResetMatchStart():
                        $paths = self::PATH_FREE;
                        break;
                    case $hir->kind === AssertionKind::WordBoundary():
                    case $hir->kind === AssertionKind::NotWordBoundary():
                        $paths = 0;
                        break;
                    default:
                        throw new \UnhandledMatchError('Unhandled match case of type '.\get_class($hir->kind));
                }
                break;
            case true === $hir instanceof RepetitionHir:
                $paths = self::repeatedPaths($hir, $unicode);
                break;
            case true === $hir instanceof CaptureHir:
            case true === $hir instanceof AtomicHir:
                $paths = self::emptyPaths($hir->body, $unicode);
                break;
                // PCRE2 tries every branch at every position: one proven is enough.
            case true === $hir instanceof AlternationHir:
                $paths = array_reduce($hir->branches, static fn (int $paths, Hir $branch): int => $paths | self::emptyPaths($branch, $unicode), 0);
                break;
            case true === $hir instanceof ConcatHir:
                $paths = self::concatPaths($hir, $unicode);
                break;
            default:
                $paths = 0;
                break;
        }

        // What may have consumed text is not given back for a start anchor
        // after it: an atomic group or a possessive repeat of an "a", then
        // "^", fails on "a".
        return 0 === $hir->properties->maxLength ? $paths : ($paths | $paths >> self::PATH_EATEN_SHIFT) << self::PATH_EATEN_SHIFT;
    }

    /**
     * A repeat allowed zero times is free; one that runs at least once
     * joins the body's paths as many times as it must run, until the join
     * settles: "(^.*$){2}" eats the subject once and its second start
     * anchor fails.
     */
    private static function repeatedPaths(RepetitionHir $hir, bool $unicode): int
    {
        if (0 === $hir->min) {
            return self::PATH_FREE;
        }

        $body = self::emptyPaths($hir->body, $unicode);
        $paths = $body;
        for ($run = 1; $run < $hir->min; ++$run) {
            $next = self::joinPaths($paths, $body);
            if ($next === $paths) {
                break;
            }
            $paths = $next;
        }

        return $paths;
    }

    private static function concatPaths(ConcatHir $hir, bool $unicode): int
    {
        $partPaths = array_map(static fn (Hir $part): int => self::emptyPaths($part, $unicode), $hir->parts);

        if (self::isFullClassBetweenAnchors($hir->parts, $partPaths, $unicode)) {
            // The one path: the start anchor, then the end anchor, prove
            // nothing joined, and the repeat eats the subject, so a start
            // anchor after it fails.
            return self::PATH_START << self::PATH_EATEN_SHIFT;
        }

        $paths = self::PATH_FREE;
        foreach ($partPaths as $partPath) {
            $paths = self::joinPaths($paths, $partPath);
        }

        return $paths;
    }

    /**
     * The paths through one part then the next, pair by pair: a free path
     * takes the kind of the other, two paths of one kind keep it, a start
     * then an end prove nothing, and a start anchor after a path that may
     * have consumed text is not reached. A pair that consumed stays so.
     */
    private static function joinPaths(int $before, int $after): int
    {
        $joined = 0;
        foreach ([self::PATH_FREE, self::PATH_START, self::PATH_END] as $first) {
            foreach ([0, self::PATH_EATEN_SHIFT] as $firstShift) {
                if (0 === ($before & $first << $firstShift)) {
                    continue;
                }

                foreach ([self::PATH_FREE, self::PATH_START, self::PATH_END] as $second) {
                    foreach ([0, self::PATH_EATEN_SHIFT] as $secondShift) {
                        if (0 === ($after & $second << $secondShift) || (0 !== $firstShift && self::PATH_START === $second)) {
                            continue;
                        }

                        switch (true) {
                            case self::PATH_FREE === $first:
                                $kind = $second;
                                break;
                            case self::PATH_FREE === $second:
                            case $first === $second:
                                $kind = $first;
                                break;
                            default:
                                $kind = 0;
                                break;
                        }
                        $joined |= $kind << max($firstShift, $secondShift);
                    }
                }
            }
        }

        return $joined;
    }

    /**
     * A start anchor, then any number of any character of the mode, then an
     * end anchor, the idiom "/^(.*)$/s" or "/^[\s\S]*$/": the repeat
     * reaches the end of the subject, where the end anchor holds. A start
     * path only: "^" fails at an offset past 0, and under "m" on "ab" from
     * offset 1.
     *
     * @param list<Hir> $parts
     * @param list<int> $partPaths the paths of each part, read once
     */
    private static function isFullClassBetweenAnchors(array $parts, array $partPaths, bool $unicode): bool
    {
        if (3 !== \count($parts) || self::PATH_START !== $partPaths[0] || self::PATH_END !== $partPaths[2]) {
            return false;
        }

        $body = self::ungrouped($parts[1]);

        return $body instanceof RepetitionHir && 0 === $body->min && null === $body->max && self::isUniverse(self::ungrouped($body->body), $unicode);
    }

    private static function ungrouped(Hir $hir): Hir
    {
        while ($hir instanceof CaptureHir || $hir instanceof AtomicHir) {
            $hir = $hir->body;
        }

        return $hir;
    }

    /**
     * Whether the node is a class of every character the mode has: the
     * bytes without "u", the code points but the surrogates with it.
     */
    private static function isUniverse(Hir $hir, bool $unicode): bool
    {
        return $hir instanceof ClassHir && $hir->set->key() === CharSet::universe($unicode)->key();
    }

    /**
     * Whether every path through the node starts with "\A", "\G" or a "^"
     * outside multiline mode, read as PCRE2 reads its first item. An option
     * setting such as "(?i)", a comment, a "(?(DEFINE)...)" group and the
     * options a pattern opens with are not items. Any other group is one,
     * even an empty one: "(?:)\Aa", "()\Aa", "(?i:)\Aa" and "(?:(?i))\Aa"
     * are not anchored. So is "\b" or a lookahead before the anchor.
     *
     * @param \Closure(int): bool $groupBefore whether a group stands before the item at that offset
     */
    private static function startsAnchored(Hir $hir, \Closure $groupBefore): bool
    {
        switch (true) {
            case true === $hir instanceof AssertionHir:
                return (AssertionKind::SubjectStart() === $hir->kind || AssertionKind::MatchStart() === $hir->kind)
                    && !$groupBefore($hir->startPosition);
            case true === $hir instanceof ConcatHir:
                return self::startsAnchored($hir->parts[0], $groupBefore);
            case true === $hir instanceof AlternationHir:
                return self::allAnchored($hir->branches, static fn (Hir $branch): bool => self::startsAnchored($branch, $groupBefore));
            case true === $hir instanceof CaptureHir:
            case true === $hir instanceof AtomicHir:
                return self::startsAnchored($hir->body, $groupBefore);
            case true === $hir instanceof RepetitionHir:
                return $hir->min > 0 && self::startsAnchored($hir->body, $groupBefore);
            default:
                return false;
        }
    }

    /**
     * Whether a group stands before the node at the offset, in the sequence
     * holding it or in one around it. The tree read as items drops a group
     * that holds none, while PCRE2 counts it: an anchor found first in the
     * items is not first when such a group precedes it. An option setting
     * is not a group there.
     */
    private static function groupBefore(NodeInterface $node, int $position, string $source): bool
    {
        foreach ($node->getChildren() as $child) {
            if ($node instanceof SequenceNode && $child->getEndPosition() <= $position) {
                if ($child instanceof GroupNode && !self::isOptionSetting($child, $source)) {
                    return true;
                }

                continue;
            }

            if ($child->getStartPosition() <= $position && $position < $child->getEndPosition()) {
                return self::groupBefore($child, $position, $source);
            }
        }

        return false;
    }

    /**
     * "(?i)" and its kind: options set for the rest of the group, not a
     * group of their own.
     */
    private static function isOptionSetting(GroupNode $node, string $source): bool
    {
        return GroupType::InlineFlags() === $node->type
            && ')' === ($source[$node->getStartPosition() + 2 + \strlen((string) $node->flags)] ?? '');
    }

    /**
     * Whether every path through the node ends with "\z", or "$" under "D"
     * outside multiline mode.
     */
    private static function endsAnchored(Hir $hir): bool
    {
        switch (true) {
            case true === $hir instanceof AssertionHir:
                return AssertionKind::SubjectEnd() === $hir->kind;
            case true === $hir instanceof ConcatHir:
                return self::endsAnchored($hir->parts[\count($hir->parts) - 1]);
            case true === $hir instanceof AlternationHir:
                return self::allAnchored($hir->branches, \Closure::fromCallable([self::class, 'endsAnchored']));
            case true === $hir instanceof CaptureHir:
            case true === $hir instanceof AtomicHir:
                return self::endsAnchored($hir->body);
            case true === $hir instanceof RepetitionHir:
                return $hir->min > 0 && self::endsAnchored($hir->body);
            default:
                return false;
        }
    }

    /**
     * @param list<Hir>           $branches
     * @param \Closure(Hir): bool $anchored
     */
    private static function allAnchored(array $branches, \Closure $anchored): bool
    {
        foreach ($branches as $branch) {
            if (!$anchored($branch)) {
                return false;
            }
        }

        return [] !== $branches;
    }
}
