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

namespace PHPRegex\Optimizer;

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Exception\RegexException;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\Delimiters;
use PHPRegex\Parser\Syntax\WordEdge;
use PHPRegex\Parser\Text\Utf8;

/**
 * A rewritten tree written into the text of the tree it was rewritten from:
 * the subtrees the rewrite kept are the original's own objects, so only the
 * others are printed again, each over the span of what it replaces. The
 * newlines, indents and comments of a pattern under /x stay as the author
 * laid them out, and what the author wrote without a backslash gets none.
 *
 * @internal
 */
final class LayoutSplicer
{
    /**
     * Prints the nodes of the pattern spliced, opened on it.
     */
    private PatternPrinter $printer;

    /**
     * Whether a part the rewrite kept loses the backslashes it needs none
     * of.
     */
    private bool $shortens = false;

    /**
     * Whether a bracket of the delimiter that a part leaves alone is escaped.
     */
    private bool $balances = false;

    /**
     * Whether white space and "#" comments read as nothing: "x".
     */
    private bool $isExtended = false;

    /**
     * The source of the pattern spliced.
     */
    private ?string $source = null;

    public function __construct(private readonly RegexParser $parser)
    {
        $this->printer = PatternPrinter::shortened();
    }

    /**
     * The rewrite as the original's text with the changed parts replaced,
     * or null when there is no text to write into or the text does not read
     * back as the rewrite.
     *
     * @param bool $shorten whether the parts the rewrite kept are written
     *                      without the backslashes they need none of
     */
    public function splice(RegexNode $original, RegexNode $rewritten, bool $shorten = false): ?string
    {
        if (null === $original->source) {
            return null;
        }

        $this->shortens = $shorten;
        $this->balances = false;
        $spliced = $this->spliced($original, $original->source, $rewritten);
        if (null !== $spliced || $original->delimiter === Delimiters::closing($original->delimiter)) {
            return $spliced;
        }

        // PHP counts the brackets of the delimiter in the text: "[{|}~]" holds
        // a pair, and "[{-~]" one alone, to be escaped.
        $this->balances = true;

        return $this->spliced($original, $original->source, $rewritten);
    }

    /**
     * The whole of the rewrite printed, each part it kept in the author's
     * spelling or a shorter one, or null when that does not read back as the
     * rewrite.
     */
    public function printed(RegexNode $original, RegexNode $rewritten): ?string
    {
        $pattern = new RegexNode($rewritten->pattern, $rewritten->flags, $original->delimiter, $rewritten->startPosition, $rewritten->endPosition, $original->source);

        return $this->readAs(self::withWholeCharacters($pattern->accept(PatternPrinter::shortened()), $original->source ?? ''), $rewritten);
    }

    private function spliced(RegexNode $original, string $source, RegexNode $rewritten): ?string
    {
        $this->printer->open($original);
        $this->source = $source;
        $this->isExtended = str_contains($original->flags, 'x');
        $edits = [];
        $this->diff($original->pattern, $rewritten->pattern, $edits);
        usort($edits, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $body = '';
        $written = 0;
        foreach ($edits as [$start, $end, $text]) {
            // A repeat may end past the "\E" of its last character, "\Qab\E{1}":
            // written over, it would leave the quote open. Where nothing opens
            // one, "\\E" ends none.
            if (str_contains($source, '\\Q') && !$this->closesItsQuotes(substr($source, $start, $end - $start))) {
                return null;
            }

            $body .= substr($source, $written, $start - $written).$text;
            $written = $end;
        }
        $body .= substr($source, $written);
        $spliced = fn (string $body): ?string => $this->readAs(self::withWholeCharacters($original->delimiter.$body.Delimiters::closing($original->delimiter).$rewritten->flags, $source), $rewritten);

        // The end of a quote nothing opened says nothing: "\Eab" is "ab". It
        // stays where the pattern reads otherwise without it, "\1\E2".
        if ($this->shortens && str_contains($body, '\\E') && !str_contains($source, '\\Q')) {
            return $spliced((string) LibraryPcre::replace('/\\\\E|(\\\\.)/s', '$1', $body)) ?? $spliced($body);
        }

        return $spliced($body);
    }

    /**
     * Whether each quote a part of the source opens ends in it, and each it
     * ends starts there. "\\Entity" holds none, a backslash and a letter, nor
     * does a comment, "(?# App\Entity)" or "# App\Entity" under x.
     */
    private function closesItsQuotes(string $part): bool
    {
        if (!str_contains($part, '\\Q') && !str_contains($part, '\\E')) {
            return true;
        }

        $item = '[^\\\\#(]++|\\\\Q(?:[^\\\\]++|\\\\(?!E))*+\\\\E|\\\\[^QE]|\#'.($this->isExtended ? '[^\n]*+' : '');

        // Past a "(?#" that no ")" closes, three characters of a class, no
        // other is closed either: the text is read once more, not at each.
        return 1 === LibraryPcre::match('~\A(?:'.$item.'|\(\?\#[^)]*+\)|\((?!\?\#))*+(?:\((?:'.$item.'|\()*+)?+\z~s', $part);
    }

    /**
     * The text with no character of the author's cut in two: without u, "é"
     * is two bytes, and where only the second is written as the author did,
     * "\xC3" stands before a byte that is no text alone. The characters of
     * such a run are written whole, and a byte that is part of none as it
     * was. Null where one stays in two, a space under x between its bytes.
     */
    private static function withWholeCharacters(string $text, string $source): ?string
    {
        if (mb_check_encoding($text, 'UTF-8') || !mb_check_encoding($source, 'UTF-8')) {
            return $text;
        }

        $text = (string) LibraryPcre::replaceCallback('/(?:[\x80-\xFF]++|\\\\x[89A-F][0-9A-F])++/', static function (array $run): string {
            if (mb_check_encoding($run[0], 'UTF-8')) {
                return $run[0];
            }

            LibraryPcre::matchAll('/[\x80-\xFF]|\\\\x../', $run[0], $matches);
            $spelled = $matches[0];
            $bytes = implode('', array_map(static fn (string $byte): string => 1 === \strlen($byte) ? $byte : \chr((int) hexdec(substr($byte, 2))), $spelled));

            $written = '';
            for ($at = 0, $length = \strlen($bytes); $at < $length; $at += $width) {
                $width = Utf8::width($bytes, $at);
                $character = substr($bytes, $at, $width);
                if (1 === $width || !mb_check_encoding($character, 'UTF-8')) {
                    [$width, $character] = [1, $spelled[$at]];
                }

                $written .= $character;
            }

            return $written;
        }, $text);

        return mb_check_encoding($text, 'UTF-8') ? $text : null;
    }

    /**
     * The text when it reads as the rewrite, null otherwise.
     */
    private function readAs(?string $text, RegexNode $rewritten): ?string
    {
        if (null === $text) {
            return null;
        }

        try {
            $read = self::canonical($this->parser->parse($text));
            $expected = self::canonical($rewritten);

            // The rewrite is read back from its own print as well: a literal
            // it joined, "\[" and "\]" into "[]", prints "\[\]" where the two
            // the text keeps print "\[]", and the parser reads both as the
            // same.
            return $read === $expected || $read === self::canonical($this->parser->parse($expected)) ? $text : null;
        } catch (RegexException) {
            return null;
        }
    }

    /**
     * Collects the edits that turn the text of $before into $after: into the
     * children when both nodes are the same shell, over the whole node
     * otherwise. A node is gone into or printed, never both, so that a
     * pattern takes time linear in its length however deep it nests.
     *
     * @param list<array{int, int, string}> $edits
     */
    private function diff(NodeInterface $before, NodeInterface $after, array &$edits): void
    {
        if ($before === $after) {
            $this->keep($before, $edits);

            return;
        }

        $sameShell = match (true) {
            // A sequence whose items the rewrite joined into one is that item.
            $before instanceof SequenceNode => $this->diffList($before->children, $after instanceof SequenceNode ? $after->children : [$after], true, $edits),
            $before instanceof AlternationNode && $after instanceof AlternationNode => $this->diffList($before->alternatives, $after->alternatives, false, $edits),
            // "[[:<:]]" in place of the group around it is written whole: the
            // tree holds it as a group, and the pattern writes none.
            $before instanceof GroupNode && $after instanceof GroupNode => $before->type === $after->type
                && WordEdge::isGroup($before, $this->source) === WordEdge::isGroup($after, $this->source)
                && $before->name === $after->name
                && $before->flags === $after->flags
                && $before->usePythonSyntax === $after->usePythonSyntax
                && $this->diffPairs([[$before->child, $after->child]], $edits),
            $before instanceof QuantifierNode && $after instanceof QuantifierNode => $before->quantifier === $after->quantifier
                && $before->type === $after->type
                && $this->diffPairs([[$before->node, $after->node]], $edits),
            $before instanceof ConditionalNode && $after instanceof ConditionalNode => $this->diffPairs(
                [[$before->condition, $after->condition], [$before->yes, $after->yes], [$before->no, $after->no]],
                $edits,
            ),
            default => false,
        };
        if ($sameShell) {
            return;
        }

        $text = $this->printer->part($after, $this->balances);
        if ($text === $this->printer->part($before, $this->balances)) {
            $this->keep($before, $edits);

            return;
        }

        $edits[] = [$before->getStartPosition(), $before->getEndPosition(), $text];
    }

    /**
     * Leaves a node the rewrite kept as it is written, but for the
     * backslashes it needs none of where the rewrite is to drop them.
     *
     * @param list<array{int, int, string}> $edits
     */
    private function keep(NodeInterface $node, array &$edits): void
    {
        if (!$this->shortens) {
            return;
        }

        $text = $this->printer->part($node, $this->balances);
        if (\strlen($text) < $node->getEndPosition() - $node->getStartPosition()) {
            $edits[] = [$node->getStartPosition(), $node->getEndPosition(), $text];
        }
    }

    /**
     * Pairs two lists on the nodes the rewrite kept, and rewrites the runs
     * between them. False, with no edit collected, when a run is new where
     * the text has nothing to mark its place.
     *
     * @param array<NodeInterface>          $before
     * @param array<NodeInterface>          $after
     * @param bool                          $sequence whether the nodes follow each other, or are the branches of an alternation
     * @param list<array{int, int, string}> $edits
     */
    private function diffList(array $before, array $after, bool $sequence, array &$edits): bool
    {
        $before = $sequence ? self::items($before) : array_values($before);
        $after = $sequence ? self::items($after) : array_values($after);
        $countBefore = \count($before);
        $countAfter = \count($after);
        if (!$sequence && $countAfter < $countBefore) {
            $after = $this->branchesKept($before, $after);
        }
        // Reverse positions let nextKept discard passed occurrences once,
        // including when the same object appears more than once in a list.
        $positions = [];
        for ($index = $countBefore - 1; $index >= 0; $index--) {
            $positions[spl_object_id($before[$index])][] = $index;
        }

        $runs = [];
        $i = 0;
        $j = 0;
        while ($i < $countBefore || $j < $countAfter) {
            [$nextI, $nextJ] = self::nextKept($positions, $countBefore, $after, $i, $j);
            if ($nextI === $i && $nextJ > $j) {
                return false;
            }

            $runs[] = [\array_slice($before, $i, $nextI - $i), \array_slice($after, $j, $nextJ - $j), $before[$nextI] ?? null];
            $i = $nextI + 1;
            $j = $nextJ + 1;
        }

        $last = null;
        foreach ($runs as [$runBefore, $runAfter, $kept]) {
            if ([] !== $runBefore && [] === $runAfter && !$sequence) {
                $edits[] = self::branchesGone($last, $runBefore, $kept);
            } elseif ([] !== $runBefore) {
                $this->diffRun($runBefore, $runAfter, $sequence, $edits);
            }
            if (null !== $kept) {
                $this->keep($kept, $edits);
            }
            $last = $kept;
        }

        return true;
    }

    /**
     * The branches of a rewrite that left some out, each it wrote again as
     * it was, "ab" for "a" then "b", being the one that stood there.
     *
     * @param list<NodeInterface> $before
     * @param list<NodeInterface> $after
     *
     * @return list<NodeInterface>
     */
    private function branchesKept(array $before, array $after): array
    {
        $write = fn (NodeInterface $branch): string => trim($this->printer->part($branch, $this->balances));
        $stood = [];
        $written = [];
        foreach (array_reverse($before) as $branch) {
            $stood[spl_object_id($branch)] = true;
            $written['~'.$write($branch)] = $branch;
        }

        return array_map(static fn (NodeInterface $branch): NodeInterface => isset($stood[spl_object_id($branch)]) ? $branch : $written['~'.$write($branch)] ?? $branch, $after);
    }

    /**
     * The edit that takes branches out, each with a "|": up to the branch
     * after them, or from the one before where they are the last.
     *
     * @param non-empty-list<NodeInterface> $gone
     *
     * @return array{int, int, string}
     */
    private static function branchesGone(?NodeInterface $before, array $gone, ?NodeInterface $after): array
    {
        [$start, $end] = self::spanOf($gone);
        if (null !== $after) {
            return [$start, self::spanOf([$after])[0], ''];
        }

        return [null === $before ? $start : self::spanOf([$before])[1], $end, ''];
    }

    /**
     * Where the first of the branches starts and the last one ends: a
     * sequence goes from a "|" to the next, with the space x skips.
     *
     * @param list<NodeInterface> $branches one at least
     *
     * @return array{int, int}
     */
    private static function spanOf(array $branches): array
    {
        $first = $branches[0];
        $last = $branches[\count($branches) - 1];
        if ($first instanceof SequenceNode && [] !== $first->children) {
            $first = $first->children[array_key_first($first->children)];
        }
        if ($last instanceof SequenceNode && [] !== $last->children) {
            $last = $last->children[array_key_last($last->children)];
        }

        return [$first->getStartPosition(), $last->getEndPosition()];
    }

    /**
     * The items of a sequence, those of a sequence it holds among them:
     * without u, "é+" is one of two bytes, the second repeated, which the
     * rewrite takes apart.
     *
     * @param array<NodeInterface> $nodes
     *
     * @return list<NodeInterface>
     */
    private static function items(array $nodes): array
    {
        $items = [];
        foreach ($nodes as $node) {
            array_push($items, ...$node instanceof SequenceNode ? self::items($node->children) : [$node]);
        }

        return $items;
    }

    /**
     * Rewrites a run: node by node when the rewrite holds as many, as one
     * span otherwise. A rewrite joins literals, "a" and "b" into "ab": the
     * characters the run had at its start and at its end are kept where they
     * stand, with the layout between them, and only the others are written.
     *
     * @param non-empty-list<NodeInterface> $before
     * @param list<NodeInterface>           $after
     * @param list<array{int, int, string}> $edits
     */
    private function diffRun(array $before, array $after, bool $sequence, array &$edits): void
    {
        $first = 0;
        $last = \count($before) - 1;
        if ($sequence) {
            [$fromStart, $fromEnd, $after] = self::literalsKept($before, $after);
            for (; $first < $fromStart; $first++) {
                $this->keep($before[$first], $edits);
            }
            for (; $fromEnd > 0; $fromEnd--, $last--) {
                $this->keep($before[$last], $edits);
            }
            $after = self::characters($after);
        }

        $changed = \array_slice($before, $first, $last - $first + 1);
        if (!$sequence && [] !== $after) {
            $this->diffBranches($before, $after, $edits);

            return;
        }

        if (\count($changed) === \count($after)) {
            foreach ($changed as $i => $node) {
                $this->diff($node, $after[$i], $edits);
            }

            return;
        }

        $start = $first > 0 ? $before[$first - 1]->getEndPosition() : $before[0]->getStartPosition();
        $end = $start;
        if ([] !== $changed) {
            $start = $changed[0]->getStartPosition();
            $end = $changed[\count($changed) - 1]->getEndPosition();
        }
        $edits[] = [$start, $end, [] === $after ? '' : $this->printer->part(new SequenceNode($after, $start, $end), $this->balances)];
    }

    /**
     * Rewrites a run of branches: each group that gave its branches is one
     * edit, "(?:a|b)" being "a|b" where it stood, and so are the branches the
     * rewrite joined, "a" and "b" into "[ab]".
     *
     * @param non-empty-list<NodeInterface> $before
     * @param non-empty-list<NodeInterface> $after
     * @param list<array{int, int, string}> $edits
     */
    private function diffBranches(array $before, array $after, array &$edits): void
    {
        $next = 0;
        foreach (self::branchesPaired($before, $after) as ['branches' => $branches, 'count' => $count]) {
            $given = \array_slice($after, $next, $count);
            $next += $count;
            if (1 === $count && 1 === \count($branches)) {
                $this->diff($branches[0], $given[0], $edits);

                continue;
            }

            [$start, $end] = self::spanOf($branches);
            $text = $this->printer->part(new AlternationNode($given, $start, $end), $this->balances);
            // A space the branches open on is a character in "(?-x: ab|cd)".
            $opens = self::characters(self::items([$given[0]]))[0] ?? null;
            $edits[] = [$start, $end, $this->isExtended && !($opens instanceof LiteralNode && '' === ltrim($opens->value)) ? ltrim($text, " \t\n\v\f\r") : $text];
        }
    }

    /**
     * The branches of a run by what each became, in order, with how many
     * branches of the rewrite that is. The rewrite holds most of them as they
     * were, those of a group in its place. What stands between two of these
     * became what the rewrite has between them, and goes with the one before
     * where one side is empty.
     *
     * @param non-empty-list<NodeInterface> $before
     * @param non-empty-list<NodeInterface> $after
     *
     * @return list<array{branches: list<NodeInterface>, count: int}>
     */
    private static function branchesPaired(array $before, array $after): array
    {
        $texts = array_map(self::written(...), $after);
        $places = [];
        foreach (array_reverse($texts, true) as $place => $text) {
            $places[$text][] = $place;
        }

        $parts = $between = $seen = [];
        $next = 0;
        foreach ($before as $branch) {
            $held = [];
            self::addBranchesHeld($branch, $held);
            $written = [];
            foreach (array_map(self::written(...), $held) as $text) {
                // The rewrite writes a branch once.
                if (!isset($seen[$text])) {
                    $seen[$text] = true;
                    $written[] = $text;
                }
            }

            $first = $written[0] ?? '';
            while ([] !== ($places[$first] ?? []) && end($places[$first]) < $next) {
                array_pop($places[$first]);
            }

            $count = \count($written);
            $place = [] === ($places[$first] ?? []) ? null : end($places[$first]);
            if (null === $place || 0 === $count || \array_slice($texts, $place, $count) !== $written) {
                $between[] = [$branch, $count, \count($held) === \count(array_filter($held, self::isOneCharacter(...)))];

                continue;
            }

            array_push($parts, ...self::partsBetween($between, $place - $next));
            $parts[] = ['branches' => [$branch], 'count' => $count];
            $between = [];
            $next = $place + $count;
        }

        $paired = [];
        $last = null;
        foreach ([...$parts, ...self::partsBetween($between, \count($after) - $next)] as $part) {
            if (null !== $last && ([] === $part['branches'] || 0 === $part['count'] || [] === $last['branches'] || 0 === $last['count'])) {
                $part = ['branches' => [...$last['branches'], ...$part['branches']], 'count' => $last['count'] + $part['count']];
            } elseif (null !== $last) {
                $paired[] = $last;
            }
            $last = $part;
        }

        return null === $last ? [] : [...$paired, $last];
    }

    /**
     * The parts of a run the rewrite made something else of: a group gave
     * the branches it holds, or characters next to each other became one
     * class, whichever makes as many as the rewrite has, or each branch gave
     * one; where none does, they are one part.
     *
     * @param list<array{NodeInterface, int, bool}> $branches each with how many branches it holds, and whether these are
     *                                                        characters
     * @param int                                   $count    how many branches they became
     *
     * @return list<array{branches: list<NodeInterface>, count: int}>
     */
    private static function partsBetween(array $branches, int $count): array
    {
        $each = $joined = $single = [];
        $characters = [];
        foreach ($branches as $index => [$branch, $holds, $isCharacter]) {
            $each[] = ['branches' => [$branch], 'count' => $holds];
            $single[] = ['branches' => [$branch], 'count' => 1];
            if (!$isCharacter) {
                $joined[] = ['branches' => [$branch], 'count' => $holds];

                continue;
            }

            $characters[] = $branch;
            if (!($branches[$index + 1][2] ?? false)) {
                $joined[] = ['branches' => $characters, 'count' => 1];
                $characters = [];
            }
        }

        foreach ([$each, $joined, $single] as $parts) {
            if (array_sum(array_column($parts, 'count')) === $count) {
                return $parts;
            }
        }

        return [['branches' => array_column($branches, 0), 'count' => $count]];
    }

    /**
     * The branches a branch gives once its brackets go: those of a group it
     * holds alone, or itself.
     *
     * @param list<NodeInterface> $held
     */
    private static function addBranchesHeld(NodeInterface $branch, array &$held): void
    {
        if ($branch instanceof QuantifierNode && '{1}' === $branch->quantifier) {
            self::addBranchesHeld($branch->node, $held);
        } elseif ($branch instanceof GroupNode && GroupType::NonCapturing === $branch->type) {
            self::addBranchesHeld($branch->child, $held);
        } elseif ($branch instanceof AlternationNode) {
            foreach ($branch->alternatives as $alternative) {
                self::addBranchesHeld($alternative, $held);
            }
        } else {
            $held[] = $branch;
        }
    }

    /**
     * What tells a branch from another: its characters, and the items a
     * rewrite left alone. A sequence built again of the items it had is as it
     * was, and so is "ab" for "a" then "b".
     */
    private static function written(NodeInterface $branch): string
    {
        return implode('', array_map(
            static fn (NodeInterface $item): string => $item instanceof LiteralNode && !$item->isRaw ? $item->value : "\0".spl_object_id($item)."\0",
            self::characters(self::items([$branch])),
        ));
    }

    private static function isOneCharacter(NodeInterface $node): bool
    {
        return $node instanceof CharLiteralNode || $node instanceof CharTypeNode || $node instanceof CharClassNode || $node instanceof UnicodePropNode
            || ($node instanceof LiteralNode && '' !== $node->value && \strlen($node->value) === Utf8::width($node->value, 0));
    }

    /**
     * How many literals of $before stand at the start of $after, how many
     * others at its end, and what $after holds between them.
     *
     * @param list<NodeInterface> $before
     * @param list<NodeInterface> $after
     *
     * @return array{int, int, list<NodeInterface>}
     */
    private static function literalsKept(array $before, array $after): array
    {
        $countBefore = \count($before);
        $first = 0;
        $last = \count($after) - 1;
        $from = 0;
        $atStart = 0;
        for (; $atStart < $countBefore && $first <= $last; $atStart++) {
            [$literal, $node] = [$before[$atStart], $after[$first]];
            if (!self::holdsCharacters($literal) || !self::holdsCharacters($node) || !str_starts_with(substr($node->value, $from, \strlen($literal->value)), $literal->value)) {
                break;
            }

            $from += \strlen($literal->value);
            if ($from === \strlen($node->value)) {
                $first++;
                $from = 0;
            }
        }

        $atEnd = 0;
        $cut = 0;
        for (; $atEnd < $countBefore - $atStart && $first <= $last; $atEnd++) {
            [$literal, $node] = [$before[$countBefore - 1 - $atEnd], $after[$last]];
            if (!self::holdsCharacters($literal) || !self::holdsCharacters($node)) {
                break;
            }

            $length = \strlen($literal->value);
            $left = \strlen($node->value) - $cut - ($first === $last ? $from : 0);
            if ($length > $left || substr($node->value, -$cut - $length, $length) !== $literal->value) {
                break;
            }

            $cut += $length;
            if ($length === $left) {
                $last--;
                $cut = 0;
                $from = $first > $last ? 0 : $from;
            }
        }

        $between = \array_slice($after, $first, $last - $first + 1);
        foreach ([[0, $from, 0], [$last - $first, 0, $cut]] as [$index, $start, $end]) {
            $node = $between[$index] ?? null;
            if ($node instanceof LiteralNode && $start + $end > 0) {
                $between[$index] = new LiteralNode(substr($node->value, $start, \strlen($node->value) - $start - $end), $node->startPosition, $node->endPosition);
            }
        }

        return [$atStart, $atEnd, array_values($between)];
    }

    /**
     * @phpstan-assert-if-true LiteralNode $node
     */
    private static function holdsCharacters(NodeInterface $node): bool
    {
        return $node instanceof LiteralNode && !$node->isRaw && '' !== $node->value;
    }

    /**
     * The nodes with each literal taken apart into its characters, a byte
     * that is no UTF-8 being one.
     *
     * @param list<NodeInterface> $nodes
     *
     * @return list<NodeInterface>
     */
    private static function characters(array $nodes): array
    {
        $characters = [];
        foreach ($nodes as $node) {
            if (!$node instanceof LiteralNode || $node->isRaw) {
                $characters[] = $node;

                continue;
            }

            for ($at = 0, $length = \strlen($node->value); $at < $length; $at += \strlen($character)) {
                $character = substr($node->value, $at, Utf8::width($node->value, $at));
                if (!mb_check_encoding($character, 'UTF-8')) {
                    $character = $node->value[$at];
                }
                $characters[] = new LiteralNode($character, $node->startPosition, $node->endPosition);
            }
        }

        return $characters;
    }

    /**
     * @param list<array{NodeInterface, NodeInterface}> $pairs
     * @param list<array{int, int, string}>             $edits
     */
    private function diffPairs(array $pairs, array &$edits): bool
    {
        foreach ($pairs as [$before, $after]) {
            $this->diff($before, $after, $edits);
        }

        return true;
    }

    /**
     * Where the next node of $after that the rewrite kept from $before
     * stands in both lists, or both ends when there is none.
     *
     * @param array<int, list<int>> $positions Original positions, in descending order per identity
     * @param list<NodeInterface>   $after
     *
     * @return array{int, int}
     */
    private static function nextKept(array &$positions, int $countBefore, array $after, int $i, int $j): array
    {
        for ($countAfter = \count($after); $j < $countAfter; $j++) {
            $id = spl_object_id($after[$j]);
            if (!isset($positions[$id])) {
                continue;
            }

            while ([] !== $positions[$id] && end($positions[$id]) < $i) {
                array_pop($positions[$id]);
            }
            if ([] !== $positions[$id]) {
                return [end($positions[$id]), $j];
            }
        }

        return [$countBefore, \count($after)];
    }

    /**
     * The form two trees compare in, whatever their spelling or layout.
     */
    private static function canonical(RegexNode $node): string
    {
        return $node->accept(PatternPrinter::normalized());
    }
}
