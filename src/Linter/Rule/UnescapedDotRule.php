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
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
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
 * An extension that is an English word, as in "change.log", is left out, and
 * so is a media type, "text.html", whose dot may stand for "/".
 *
 * @internal
 */
final class UnescapedDotRule extends AbstractLintRule
{
    public const ID = 'regex.lint.literal.unescapedDot';

    private const EXTENSIONS = [
        'bmp', 'cjs', 'css', 'csv', 'docx', 'eot', 'exe', 'gif', 'gz', 'htm', 'html', 'ico', 'ini', 'jpeg', 'jpg',
        'js', 'json', 'jsx', 'latte', 'md', 'mjs', 'mp3', 'mp4', 'neon', 'ogv', 'pdf', 'phar', 'php', 'phpt',
        'phtml', 'png', 'pptx', 'rst', 'scss', 'sqlite', 'svg', 'tgz', 'tpl', 'ts', 'tsv', 'tsx', 'ttf', 'twig',
        'txt', 'vue', 'webm', 'webp', 'woff', 'woff2', 'xhtml', 'xlsx', 'xml', 'xsd', 'xsl', 'yaml', 'yml',
    ];

    /**
     * What stands before "json", "xml" or "html" in a media type, where a
     * dot may be written for "/" or "+".
     */
    private const MEDIA_TYPES = [
        'application', 'atom', 'audio', 'font', 'hal', 'image', 'ld', 'problem', 'rss', 'soap', 'svg', 'text', 'video', 'vnd', 'xhtml',
    ];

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

            // The labels and the dots between them, up to the last label.
            $name = '';
            $next = $first;
            while (null !== $label = self::label($items[$next] ?? null) ?? (($items[$next] ?? null) instanceof DotNode && !str_ends_with($name, '.') ? '.' : null)) {
                $name .= $label;
                $next++;
            }

            $index = $next - 1;
            $extensions = str_ends_with($name, '.') && self::listsExtensions($items[$next] ?? null) ? $items[$next++] : null;
            if (!self::namesAFile($name, $extensions, $items[$next] ?? null) && !self::namesAHost($name, $items[$next] ?? null, $context)) {
                continue;
            }

            $name .= null === $extensions ? '' : SourceQuote::of($extensions, $context);
            $issues[] = RuleViolation::at(
                self::ID,
                \sprintf('Unescaped dot in "%s"', $name),
                $items[$first]->getStartPosition(),
                ' matches any character.',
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
     * Whether the item is a group of extensions and nothing else: "(tpl|php)".
     */
    private static function listsExtensions(?NodeInterface $item): bool
    {
        if (!$item instanceof GroupNode || !$item->child instanceof AlternationNode || !\in_array($item->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named], true)) {
            return false;
        }

        foreach ($item->child->alternatives as $alternative) {
            $text = '';
            foreach ($alternative instanceof SequenceNode ? $alternative->children : [$alternative] as $character) {
                $text .= self::label($character) ?? '.';
            }

            if (!self::isExtension($text)) {
                return false;
            }
        }

        return true;
    }

    private static function namesAFile(string $name, ?NodeInterface $extensions, ?NodeInterface $next): bool
    {
        $ends = null === $next || ($next instanceof AssertionNode && 'b' === $next->value) || NodePredicates::isEndAnchorNode($next);
        $labels = explode('.', Ascii::lower($name));

        return $ends
            && (null !== $extensions || self::isExtension(end($labels)))
            && [] === array_intersect($labels, self::MEDIA_TYPES);
    }

    /**
     * A letter or a digit that may follow joins the last label: "foo.comp?"
     * names no host. What a repeated dot or a group reads does not.
     */
    private static function namesAHost(string $name, ?NodeInterface $next, LintContext $context): bool
    {
        if (1 !== LibraryPcre::match('/[A-Z0-9-]{2}\.(?:com|net|org)\z/i', $name)) {
            return false;
        }

        $atom = $next instanceof QuantifierNode ? $next->node : $next;
        if (!$atom instanceof LiteralNode && !$atom instanceof CharTypeNode && !$atom instanceof CharClassNode) {
            return true;
        }

        $read = $context->firstChars($atom);
        $joining = ByteCharSet::fromRange(0x30, 0x39)->union(ByteCharSet::fromRange(0x41, 0x5A))->union(ByteCharSet::fromRange(0x61, 0x7A));

        return !$read->isUnknown() && !$read->intersects($joining);
    }

    private static function isExtension(string $label): bool
    {
        return \in_array(Ascii::lower($label), self::EXTENSIONS, true);
    }
}
