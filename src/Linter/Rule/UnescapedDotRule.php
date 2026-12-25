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

use PHPRegex\Linter\Rule\Support\LanguageQuestions;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\QuantifierMath;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CalloutNode;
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
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\SequenceNode;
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
     * What stands before "+json" or "+xml" in a media type: "ld+json".
     */
    private const MEDIA_SUFFIXES = ['atom', 'hal', 'ld', 'problem', 'rss', 'soap', 'svg', 'xhtml'];

    private const LETTERS_AND_DIGITS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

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
     * Whether each part, or each group a reference names, may read a
     * character of a label first.
     *
     * @var \WeakMap<NodeInterface, bool>|null
     */
    private ?\WeakMap $read = null;

    public function begin(LintContext $context): void
    {
        $this->goesOn = $this->labels = $this->read = null;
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
            while (($items[$first] ?? null) instanceof DotNode && self::followsASign($items[$first - 1] ?? null, $context)) {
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

            $extensions = str_ends_with($name, '.') ? self::extensionsIn($items[$next] ?? null) : [];
            $list = [] === $extensions ? null : $items[$next++];
            if ([] === $extensions) {
                $extensions = [Ascii::lower(substr((string) strrchr($name, '.'), 1))];
            }

            if (!$this->namesAFile($node, $next, $extensions, $context) && !$this->namesAHost($name, $node, $next, $context)) {
                continue;
            }

            if (self::namesAMediaType($name, $extensions, $items[$first]->getStartPosition(), $context)) {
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
     * Whether the item before a dot is another one, or reads nothing but a
     * sign another sign may follow: the dot stands for the "?" of "<?xml",
     * the quote of "href='", a "/" of "https://".
     */
    private static function followsASign(?NodeInterface $before, LintContext $context): bool
    {
        if (null === $before || $before instanceof DotNode) {
            return null !== $before;
        }

        $read = $context->lastChars($before);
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
     * The extensions a group lists, "(tpl|php)", none when it holds
     * anything else.
     *
     * @return list<string>
     */
    private static function extensionsIn(?NodeInterface $item): array
    {
        if (!$item instanceof GroupNode || !$item->child instanceof AlternationNode || !\in_array($item->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named], true)) {
            return [];
        }

        $extensions = [];
        foreach ($item->child->alternatives as $alternative) {
            $text = '';
            foreach ($alternative instanceof SequenceNode ? $alternative->children : [$alternative] as $character) {
                $text .= self::label($character) ?? '.';
            }

            $extensions[] = Ascii::lower($text);
        }

        return [] === array_diff($extensions, self::EXTENSIONS) ? $extensions : [];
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
    private static function namesAMediaType(string $name, array $extensions, int $offset, LintContext $context): bool
    {
        $labels = explode('.', Ascii::lower($name));
        if ([] !== array_intersect($extensions, self::MEDIA_TYPES[$labels[0]] ?? [])) {
            return true;
        }

        $before = substr($context->pattern->source, max(0, $offset - \strlen('application\/')), min($offset, \strlen('application\/')));

        return [] !== array_intersect($extensions, ['json', 'xml'])
            && (\in_array($labels[\count($labels) - 2], self::MEDIA_SUFFIXES, true) || 1 === LibraryPcre::match('~(?:application|image)\\\\?/\z~i', $before));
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
     * follows the sequence decides. A sequence is read once, from its end.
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
        $atom = $item instanceof QuantifierNode ? $item->node : $item;
        if ($atom instanceof DotNode || $atom instanceof AnchorNode || $atom instanceof AssertionNode) {
            return $atom instanceof AssertionNode && 'B' === $atom->value;
        }

        $starts = match (true) {
            $atom instanceof CommentNode, $atom instanceof KeepNode, $atom instanceof CalloutNode, $atom instanceof PcreVerbNode, $atom instanceof DefineNode, self::isADefinition($item) => false,
            $atom instanceof GroupNode => (NodePredicates::isTransparentGroup($atom->type) || GroupType::LookaheadPositive === $atom->type) && true === $this->startsWithALabel($atom->child, $context),
            $atom instanceof SequenceNode => true === $this->labelFrom($atom, 0, $context),
            $atom instanceof AlternationNode => $this->oneStartsWithALabel($atom->alternatives, $context),
            $atom instanceof ConditionalNode => $this->oneStartsWithALabel([$atom->yes, $atom->no], $context),
            $atom instanceof BackrefNode => $this->oneMayReadALabel($context->groups->pcre?->groupsReferencedBy($atom) ?: [$atom], $context),
            default => $this->oneMayReadALabel([$atom], $context),
        };

        return $starts ?: (NodePredicates::canBeEmpty($item) ? null : false);
    }

    /**
     * @param array<NodeInterface> $branches
     */
    private function oneStartsWithALabel(array $branches, LintContext $context): bool
    {
        foreach ($branches as $branch) {
            if (true === $this->startsWithALabel($branch, $context)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What one of the parts reads first, the groups a reference names: each
     * is read once, whatever the number of references to it.
     *
     * @param array<NodeInterface> $parts
     */
    private function oneMayReadALabel(array $parts, LintContext $context): bool
    {
        $this->read ??= new \WeakMap();
        foreach ($parts as $part) {
            if ($this->read[$part] ??= self::mayReadALabel($part instanceof GroupNode ? $part->child : $part, $context)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the first character the part reads may be a small letter or a
     * digit, or is always a character of a label: "[A-Z]", "[-_]". "\W" and
     * "[^a-z0-9]" read any sign.
     */
    private static function mayReadALabel(NodeInterface $part, LintContext $context): bool
    {
        $first = $context->firstChars($part);
        if ($first->isUnknown()) {
            return !LanguageQuestions::isOneCharacter($part, true) || LanguageQuestions::mayMatchOneOf(self::LETTERS_AND_DIGITS, LanguageQuestions::text($part, $context), $context);
        }

        $small = ByteCharSet::fromRange(0x30, 0x39)->union(ByteCharSet::fromRange(0x61, 0x7A));
        $others = $small->union(ByteCharSet::fromRange(0x41, 0x5A))->union(ByteCharSet::fromChar('-'))->union(ByteCharSet::fromChar('_'))->complement(0xFF);

        return $first->intersects($small) || (!$first->isEmpty() && !$first->intersects($others));
    }
}
