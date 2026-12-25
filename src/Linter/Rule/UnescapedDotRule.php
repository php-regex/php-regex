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

use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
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

            if (!self::namesAFile($items, $next, $extensions) && !self::namesAHost($name, $items, $next, $context)) {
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
                \sprintf('Write "%s" to match the dot itself.', str_replace('.', '\.', $name)),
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
     * @param list<NodeInterface>    $items
     * @param non-empty-list<string> $extensions what the name ends on
     */
    private static function namesAFile(array $items, int $next, array $extensions): bool
    {
        $after = $items[$next] ?? null;

        return [] === array_diff($extensions, self::EXTENSIONS)
            && (null === $after || ($after instanceof AssertionNode && 'b' === $after->value) || NodePredicates::isEndAnchorNode($after));
    }

    /**
     * @param list<NodeInterface> $items
     */
    private static function namesAHost(string $name, array $items, int $next, LintContext $context): bool
    {
        return 1 === LibraryPcre::match('/[A-Z0-9-]{2}\.(?:com|net|org)\z/i', $name) && !self::mayReadALetter($items, $next, $context);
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
     * Whether a letter or a digit may follow, which joins the last label:
     * "foo.com(pany)?" names no host. What a dot reads does not, nor what
     * follows an item that reads something else.
     *
     * @param list<NodeInterface> $items
     */
    private static function mayReadALetter(array $items, int $from, LintContext $context): bool
    {
        $letters = ByteCharSet::fromRange(0x30, 0x39)->union(ByteCharSet::fromRange(0x41, 0x5A))->union(ByteCharSet::fromRange(0x61, 0x7A));
        for ($index = $from, $count = \count($items); $index < $count; $index++) {
            $item = $items[$index];
            $atom = $item instanceof QuantifierNode ? $item->node : $item;
            if ($atom instanceof DotNode || $atom instanceof AnchorNode || $atom instanceof AssertionNode) {
                return $atom instanceof AssertionNode && 'B' === $atom->value;
            }

            $may = match (true) {
                $atom instanceof CommentNode => false,
                $atom instanceof GroupNode => (NodePredicates::isTransparentGroup($atom->type) || GroupType::LookaheadPositive === $atom->type) && self::mayReadALetter([$atom->child], 0, $context),
                $atom instanceof SequenceNode => self::mayReadALetter($atom->children, 0, $context),
                $atom instanceof AlternationNode => [] !== array_filter($atom->alternatives, static fn (NodeInterface $alternative): bool => self::mayReadALetter([$alternative], 0, $context)),
                default => $context->firstChars($atom)->intersects($letters),
            };
            if ($may) {
                return true;
            }

            if (!NodePredicates::canBeEmpty($item)) {
                return false;
            }
        }

        return false;
    }
}
