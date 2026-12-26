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

namespace PHPRegex\Linter\Rule;

use PHPRegex\Linter\Rule\Support\CharClassSets;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\QuantifierMath;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Text\Ascii;

/**
 * Detects an unescaped dot in a file name or a host, "composer.json$" or
 * "www.example.com", where it was written for the character ".".
 *
 * Nothing in a pattern says what a dot was meant for, so two shapes are
 * reported and no other: letters, digits, "_" and "-" joined by dots that
 * end on a known file extension, last in their sequence but for an end
 * anchor or a boundary; and such labels that end on "com", "org" or "net".
 * A media type is left out, "text.html", whose dot may stand for "/".
 *
 * @internal
 */
final class UnescapedDotRule extends AbstractLintRule
{
    public const ID = 'regex.lint.literal.unescapedDot';

    /**
     * Extensions of the files a web project holds, short of those that also
     * end a name of two words, where the dot may stand for any separator:
     * "change.log", "my.sql", "file.lock".
     */
    private const EXTENSIONS = [
        'bmp', 'cjs', 'css', 'csv', 'docx', 'eot', 'exe', 'gif', 'gz', 'htm', 'html', 'ico', 'ini', 'jpeg', 'jpg',
        'js', 'json', 'jsx', 'latte', 'md', 'mjs', 'mp3', 'mp4', 'neon', 'ogv', 'pdf', 'phar', 'php', 'phpt',
        'phtml', 'png', 'pptx', 'rst', 'scss', 'sqlite', 'svg', 'tgz', 'tpl', 'ts', 'tsv', 'tsx', 'ttf', 'twig',
        'txt', 'vue', 'webm', 'webp', 'woff', 'woff2', 'xhtml', 'xlsx', 'xml', 'xsd', 'xsl', 'yaml', 'yml',
    ];

    /**
     * The media types that end on one of EXTENSIONS, "text/html".
     */
    private const MEDIA_TYPES = [
        'application' => ['json', 'pdf', 'xml'],
        'audio' => ['mp3', 'mp4', 'webm'],
        'font' => ['ttf', 'woff', 'woff2'],
        'image' => ['bmp', 'gif', 'jpeg', 'jpg', 'png', 'svg', 'webp'],
        'text' => ['css', 'csv', 'html', 'xml'],
        'video' => ['mp4', 'webm'],
    ];

    /**
     * What stands before "+json" or "+xml" in a media type: "ld+json". Those
     * that name a file of their own as well, "rss.xml", need their type.
     */
    private const MEDIA_SUFFIXES = ['hal', 'ld', 'problem', 'soap', 'svg', 'xhtml'];

    /**
     * How many bytes before a name may write the start of its media type.
     */
    private const MEDIA_TYPE_REACH = 64;

    /**
     * Whether a label may go on after each node a name was found to end.
     *
     * @var \WeakMap<NodeInterface, bool>|null
     */
    private ?\WeakMap $goesOn = null;

    /**
     * Whether a label may be read from each item on, for each sequence a
     * name was found in or before.
     *
     * @var \WeakMap<SequenceNode, array<int, bool|null>>|null
     */
    private ?\WeakMap $labels = null;

    /**
     * Whether each item a name opens follows a sign.
     *
     * @var \WeakMap<NodeInterface, bool>|null
     */
    private ?\WeakMap $afterASign = null;

    public function begin(LintContext $context): void
    {
        $this->goesOn = $this->labels = $this->afterASign = null;
    }

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [SequenceNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof SequenceNode) {
            return [];
        }

        $issues = [];
        $items = $node->children;
        for ($index = 0, $count = \count($items); $index < $count; $index++) {
            if (!$items[$index] instanceof DotNode) {
                continue;
            }

            $first = $index;
            while (null !== self::label($items[$first - 1] ?? null)) {
                $first--;
            }

            // The dot of "<.xml" is no dot of the name: the name starts after it.
            while (($items[$first] ?? null) instanceof DotNode && $this->followsASign($node, $first, $context)) {
                $first++;
            }

            // The labels and the dots between them, up to the last label.
            $name = '';
            $next = $first;
            while (null !== $label = self::label($items[$next] ?? null) ?? (($items[$next] ?? null) instanceof DotNode && !str_ends_with($name, '.') ? '.' : null)) {
                $name .= $label;
                $next++;
            }

            $index = $next - 1;
            if (!str_contains($name, '.')) {
                continue;
            }

            $extensions = str_ends_with($name, '.') ? self::wordsIn($items[$next] ?? null) : [];
            $extensions = [] === array_diff($extensions, self::EXTENSIONS) ? $extensions : [];
            $list = [] === $extensions ? null : $items[$next++];
            if ([] === $extensions) {
                $extensions = [Ascii::lower(substr((string) strrchr($name, '.'), 1))];
            }

            if (!$this->namesAFile($node, $next, $extensions, $context) && !$this->namesAHost($name, $node, $next, $context)) {
                continue;
            }

            if (self::namesAMediaType($name, $extensions, $node, $first, $context)) {
                continue;
            }

            $issues[] = RuleViolation::at(
                self::ID,
                \sprintf('Unescaped dot in "%s"', $name.(null === $list ? '' : SourceQuote::of($list, $context))),
                $items[$first]->getStartPosition(),
                ' matches any character.',
                // The list, which a long one is quoted a part of, stays as it is.
                \sprintf('Write "%s" to match the dot itself.', self::escaped($name, \array_slice($items, $first, $next - $first - (null === $list ? 0 : 1)), $context)),
                end: $items[$next - 1]->getEndPosition(),
            );
        }

        return $issues;
    }

    private static function label(?NodeInterface $item): ?string
    {
        return $item instanceof LiteralNode && 1 === LibraryPcre::match('/\A[A-Za-z0-9_-]+\z/', $item->value) ? $item->value : null;
    }

    /**
     * Whether what stands before the item at the index is another dot, or
     * reads nothing but a sign another sign may follow: the dot stands for
     * the "?" of "<?xml", the quote of "href='", a "/" of "https://". An
     * option reads nothing, "<(?i).xml", and what a group opens on follows
     * what stands before the group, "<(?:.php|%)": that is asked once,
     * however many names the group opens on.
     */
    private function followsASign(SequenceNode $sequence, int $index, LintContext $context, ?int $depth = null): bool
    {
        while (($before = $sequence->children[$index - 1] ?? null) instanceof GroupNode && GroupType::InlineFlags === $before->type) {
            $index--;
        }

        if (null !== $before) {
            $before = $before instanceof GroupNode && GroupType::LookbehindPositive === $before->type ? $before->child : $before;

            return $before instanceof DotNode || self::readsASign($context->lastChars($before));
        }

        $parents = $context->parents();
        $depth ??= \count($parents);
        $opened = $sequence;
        while (!($parent = $parents[--$depth] ?? null) instanceof SequenceNode) {
            if (null === $parent) {
                return false;
            }

            $opened = $parent;
        }

        $this->afterASign ??= new \WeakMap();

        return $this->afterASign[$opened] ??= $this->followsASign($parent, (int) $context->positionIn($parent, $opened), $context, $depth);
    }

    private static function readsASign(ByteCharSet $read): bool
    {
        if ($read->isUnknown() || $read->isEmpty()) {
            return false;
        }

        foreach ($read->ranges() as [$start, $end]) {
            foreach (range($start, $end) as $character) {
                if (!str_contains('<=:"\'', \chr($character))) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The words a group lists, "(tpl|php)", none when it holds anything
     * else.
     *
     * @return list<string>
     */
    private static function wordsIn(?NodeInterface $item): array
    {
        if (!$item instanceof GroupNode || !$item->child instanceof AlternationNode || !\in_array($item->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named], true)) {
            return [];
        }

        $words = [];
        foreach ($item->child->alternatives as $alternative) {
            $word = '';
            foreach ($alternative instanceof SequenceNode ? $alternative->children : [$alternative] as $character) {
                $label = self::label($character);
                if (null === $label) {
                    return [];
                }

                $word .= $label;
            }

            $words[] = Ascii::lower($word);
        }

        return $words;
    }

    /**
     * @param non-empty-list<string> $extensions what the name ends on
     */
    private function namesAFile(SequenceNode $sequence, int $next, array $extensions, LintContext $context): bool
    {
        if ([] !== array_diff($extensions, self::EXTENSIONS)) {
            return false;
        }

        $after = $sequence->children[$next] ?? null;

        return null === $after
            ? !$this->mayGoOnAfter($sequence, $context)
            : ($after instanceof AssertionNode && 'b' === $after->value) || NodePredicates::isEndAnchorNode($after);
    }

    private function namesAHost(string $name, SequenceNode $sequence, int $next, LintContext $context): bool
    {
        return 1 === LibraryPcre::match('/[A-Z0-9-]{2}\.(?:com|net|org)\z/i', $name)
            && !($this->labelFrom($sequence, $next, $context) ?? $this->mayGoOnAfter($sequence, $context));
    }

    /**
     * Whether the name may be a media type, with a dot for its "/" or its
     * "+": "text.html", "application/ld.json", "hal.json".
     *
     * @param non-empty-list<string> $extensions what the name ends on
     */
    private static function namesAMediaType(string $name, array $extensions, SequenceNode $sequence, int $first, LintContext $context): bool
    {
        // The words of "(?:text|application).xml" and "(?:ld|hal).json" too.
        $labels = explode('.', Ascii::lower($name));
        $listed = '' === $labels[0] ? self::wordsIn($sequence->children[$first - 1] ?? null) : [];
        [$types, $suffixes] = array_map(
            static fn (string $label): array => '' === $label ? $listed : [$label],
            [$labels[0], $labels[\count($labels) - 2]],
        );

        $subtypes = array_intersect_key(self::MEDIA_TYPES, array_flip($types));
        if (\count($subtypes) === \count($types) && [] !== array_intersect($extensions, array_merge(...array_values($subtypes)))) {
            return true;
        }

        if ([] === array_intersect($extensions, ['json', 'xml'])) {
            return false;
        }

        if ([] !== $suffixes && [] === array_diff($suffixes, self::MEDIA_SUFFIXES)) {
            return true;
        }

        // The type, its "/" and one part up to the name: "application/[\w.-]+".
        $before = self::writtenBefore($sequence, $sequence->children[$first]->getStartPosition(), $context);

        return 1 === LibraryPcre::match(
            '~(?:(?<![\w./-])|(?<=\\\\[Ab]))(?:application|image)(?:(?:\|\w++)*+\))?\\\\?/(?:\[(?:\[:\^?\w++:\]|[^\]\\\\]|\\\\.)++\]|\([^()/]++\)|\\\\?[^/()\[\]])*+\z~i',
            $before,
            // What the cut leaves out may go on with the word it starts in.
            offset: \strlen($before) > self::MEDIA_TYPE_REACH ? 1 : 0,
        );
    }

    /**
     * What is written on the way to the offset, the other branches of the
     * groups it stands in left out: "application/" before the name in
     * "application/(?:cbor|geo.json)". It is cut one byte past
     * MEDIA_TYPE_REACH.
     */
    private static function writtenBefore(SequenceNode $sequence, int $offset, LintContext $context): string
    {
        $written = '';
        $parents = $context->parents();
        for ($depth = \count($parents), $node = $sequence; null !== $node; $node = $parents[--$depth] ?? null) {
            $missing = 1 + self::MEDIA_TYPE_REACH - \strlen($written);
            if ($node instanceof SequenceNode && $missing > 0) {
                $start = max($node->getStartPosition(), $offset - $missing);
                $written = substr($context->pattern->source, $start, $offset - $start).$written;
            }

            $offset = $node->getStartPosition();
        }

        return $written;
    }

    /**
     * The name to write in place of the one found, a "\" before each of its
     * dots: as the pattern writes it where a "\Q...\E" starts or ends in it.
     *
     * @param list<NodeInterface> $items what the name is made of
     */
    private static function escaped(string $name, array $items, LintContext $context): string
    {
        $start = $items[0]->getStartPosition();
        $written = substr($context->pattern->source, $start, $items[\count($items) - 1]->getEndPosition() - $start);
        if (!str_contains($written, '\Q') && !str_contains($written, '\E')) {
            return str_replace('.', '\.', $name);
        }

        foreach (array_reverse($items) as $item) {
            if ($item instanceof DotNode) {
                $written = substr_replace($written, '\\', $item->getStartPosition() - $start, 0);
            }
        }

        return $written;
    }

    /**
     * Whether a label may go on after the end of the node, in what follows
     * it in the sequences around it: "(?:foo.com|bar)pany". The text a
     * lookahead reads is read again from its start by what follows it, and
     * nothing follows a definition, where a call runs it.
     */
    private function mayGoOnAfter(NodeInterface $node, LintContext $context): bool
    {
        $this->goesOn ??= new \WeakMap();
        $parents = $context->parents();
        $ended = [];
        $goesOn = null;
        for ($depth = \count($parents) - 1; null === $goesOn; $depth--) {
            $ended[] = $node;
            $parent = $parents[$depth] ?? null;
            $goesOn = $this->goesOn[$node] ?? match (true) {
                null === $parent, self::isADefinition($parent), self::isADefinition($parents[$depth - 1] ?? null) => false,
                $parent instanceof GroupNode => \in_array($parent->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative], true) ? false : null,
                $parent instanceof SequenceNode => $this->labelFrom($parent, 1 + (int) $context->positionIn($parent, $node), $context),
                default => null,
            };
            $node = $parent ?? $node;
        }

        foreach ($ended as $each) {
            $this->goesOn[$each] = $goesOn;
        }

        return $goesOn;
    }

    /**
     * "(?(DEFINE)(?<host>...))" and "(?<host>...){0}".
     */
    private static function isADefinition(?NodeInterface $node): bool
    {
        return $node instanceof DefineNode || ($node instanceof QuantifierNode && 0 === QuantifierMath::parseRange($node)[1]);
    }

    /**
     * Whether a character of a label may be read next, from the item of the
     * sequence on, which joins the last label: "foo.com(pany)?" names no
     * host. What a dot reads does not, nor what follows an item that reads
     * something else; null where the items may all read nothing, and what
     * follows the sequence decides. Each sequence is read once, from its end,
     * and an answer holds under any flags: a letter is one in either case.
     */
    private function labelFrom(SequenceNode $sequence, int $index, LintContext $context): ?bool
    {
        $labels = $this->labels ??= new \WeakMap();
        if (!isset($labels[$sequence])) {
            $from = [];
            $next = null;
            foreach (array_reverse($sequence->children, true) as $position => $item) {
                $from[$position] = $next = $this->startsWithALabel($item, $context) ?? $next;
            }

            $labels[$sequence] = $from;
        }

        return $labels[$sequence][$index] ?? null;
    }

    /**
     * Whether the item may read a character of a label first, null where it
     * reads none and may read nothing.
     */
    private function startsWithALabel(NodeInterface $item, LintContext $context): ?bool
    {
        if ($item instanceof QuantifierNode) {
            [$min, $max] = QuantifierMath::parseRange($item);
            $starts = 0 === $max ? null : $this->startsWithALabel($item->node, $context);

            // ".*" goes on to another part of the text, where ".?" and "\W*"
            // leave the name to what follows.
            return false === $starts && 0 === $min && (1 === $max || self::readsAnySign($item->node, $context) || !self::readsAllBut($item->node, $context)) ? null : $starts;
        }

        return match (true) {
            $item instanceof AssertionNode => 'B' === $item->value,
            $item instanceof AnchorNode, self::readsAnySign($item, $context), self::readsAllBut($item, $context) => false,
            $item instanceof ScriptRunNode && null !== $item->content => $this->startsWithALabel($item->content, $context),
            $item instanceof SequenceNode => $this->labelFrom($item, 0, $context),
            $item instanceof AlternationNode => $this->oneStartsWithALabel($item->alternatives, $context),
            $item instanceof ConditionalNode => $this->oneStartsWithALabel([$item->yes, $item->no], $context),
            $item instanceof GroupNode && NodePredicates::isTransparentGroup($item->type) => $this->startsWithALabel($item->child, $context),
            // What a lookahead reads is read again by what follows it.
            $item instanceof GroupNode && GroupType::LookaheadPositive === $item->type => $this->startsWithALabel($item->child, $context) ?: null,
            $item instanceof GroupNode, $item instanceof CommentNode, $item instanceof KeepNode, $item instanceof CalloutNode, $item instanceof PcreVerbNode, $item instanceof DefineNode => null,
            $item instanceof LiteralNode && '' === $item->value => null,
            default => self::mayReadALabel($item, $context),
        };
    }

    /**
     * @param array<NodeInterface> $branches
     */
    private function oneStartsWithALabel(array $branches, LintContext $context): ?bool
    {
        $starts = false;
        foreach ($branches as $branch) {
            $one = $this->startsWithALabel($branch, $context);
            if (true === $one) {
                return true;
            }

            $starts = null === $one ? null : $starts;
        }

        return $starts;
    }

    /**
     * Whether the item reads signs, whichever they are, and no letter: "\W",
     * "[^\w]", "[^a-z]", "[[:punct:]]", which under u the byte sets cannot
     * tell.
     */
    private static function readsAnySign(NodeInterface $item, LintContext $context): bool
    {
        if (!$item instanceof CharClassNode) {
            return $item instanceof PosixClassNode
                ? \in_array($item->class, ['blank', 'cntrl', 'punct', 'space', '^alnum', '^word'], true)
                : $item instanceof CharTypeNode && 'W' === $item->value;
        }

        $parts = CharClassSets::collectParts($item->expression);
        if ($item->isNegated) {
            return [] !== array_filter($parts, static fn (NodeInterface $part): bool => match (true) {
                $part instanceof CharTypeNode => 'w' === $part->value,
                $part instanceof PosixClassNode => \in_array($part->class, ['alnum', 'alpha', 'word'], true),
                $part instanceof UnicodePropNode => 'l' === CharClassSets::propertyName($part),
                $part instanceof RangeNode => \in_array([self::label($part->start), self::label($part->end)], [['a', 'z'], ['A', 'Z']], true),
                default => false,
            });
        }

        $others = array_filter($parts, static fn (NodeInterface $part): bool => !self::readsAnySign($part, $context));

        return \count($others) < \count($parts) && [] === array_filter($others, static fn (NodeInterface $part): bool => self::mayReadALabel($part, $context));
    }

    /**
     * Whether the item reads any character but a few, as the dot does:
     * "[^\"]", "\S", "[\s\S]". What it was written for is not the end of a
     * name, though it may read one. "[^\W_]" reads a few characters only.
     */
    private static function readsAllBut(NodeInterface $item, LintContext $context): bool
    {
        if ($item instanceof CharClassNode) {
            $parts = CharClassSets::collectParts($item->expression);

            return $item->isNegated
                ? [] === array_filter($parts, static fn (NodeInterface $part): bool => self::readsAllBut($part, $context))
                : CharClassSets::readsAnyCharacter($parts, $context->pattern->unicodeMode);
        }

        return match (true) {
            $item instanceof DotNode => true,
            $item instanceof CharTypeNode => \in_array($item->value, ['C', 'D', 'H', 'N', 'S', 'V', 'W', 'X'], true),
            $item instanceof UnicodePropNode => str_starts_with(CharClassSets::propertyName($item), '^'),
            $item instanceof PosixClassNode => str_starts_with($item->class, '^'),
            default => false,
        };
    }

    /**
     * Whether the first character the item reads may be one of a label. One
     * past ASCII may be a letter, and so may what the rule cannot tell: a
     * property, a reference, a call.
     */
    private static function mayReadALabel(NodeInterface $item, LintContext $context): bool
    {
        $first = $context->firstChars($item);
        $label = ByteCharSet::fromRange(0x30, 0x39)->union(ByteCharSet::fromRange(0x41, 0x5A))->union(ByteCharSet::fromRange(0x61, 0x7A))
            ->union(ByteCharSet::fromChar('-'))->union(ByteCharSet::fromChar('_'))->union(ByteCharSet::fromBytes(0x80, 0xFF));

        return $first->isUnknown() || $first->isEmpty() || $first->intersects($label);
    }
}
