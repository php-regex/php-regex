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

namespace PHPRegex\Parser\Cache;

use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CalloutNode;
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
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\QuantifierBounds;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Node\VersionConditionNode;

/**
 * Turns a tree into the string a cache stores, and back: data only, after
 * a checksum of it, read with unserialize() restricted to the classes a
 * tree is made of, so a stored value that is anything else, or that went
 * wrong since it was written, comes back as nothing.
 *
 * @internal
 */
final class AstSerializer
{
    /**
     * The classes a cached tree is made of, and the only ones unserialized.
     */
    public const NODE_CLASSES = [
        RegexNode::class,
        AlternationNode::class,
        AnchorNode::class,
        AssertionNode::class,
        BackrefNode::class,
        CalloutNode::class,
        CharClassNode::class,
        CharLiteralNode::class,
        CharTypeNode::class,
        ClassSetOperationNode::class,
        CommentNode::class,
        ConditionalNode::class,
        ControlCharNode::class,
        DefineNode::class,
        DotNode::class,
        ExtendedCharClassNode::class,
        GroupNode::class,
        KeepNode::class,
        LimitMatchNode::class,
        LiteralNode::class,
        PcreVerbNode::class,
        PosixClassNode::class,
        QuantifierNode::class,
        QuantifierBounds::class,
        RangeNode::class,
        ScriptRunNode::class,
        SequenceNode::class,
        SubroutineNode::class,
        UnicodePropNode::class,
        VersionConditionNode::class,
    ];

    /**
     * The length of the checksum a stored tree opens with: an xxh128 hash,
     * in hexadecimal.
     */
    private const CHECKSUM_LENGTH = 32;

    public static function serialize(RegexNode $ast): string
    {
        $payload = serialize($ast);

        return hash('md5', $payload).$payload;
    }

    public static function unserialize(string $data): ?RegexNode
    {
        // Data that went wrong on disk or in a pool mostly still reads as
        // serialized data, a tree missing a property or holding another
        // value, that every call would then fail on: what does not match
        // its checksum is a miss.
        $payload = (string) substr($data, self::CHECKSUM_LENGTH);
        if (\strlen($data) <= self::CHECKSUM_LENGTH || !hash_equals(hash('md5', $payload), substr($data, 0, self::CHECKSUM_LENGTH))) {
            return null;
        }

        // A class outside the list comes back incomplete, and a node property
        // refuses it: a tree someone altered is a miss, not a failure.
        try {
            $value = \PHPRegex\Parser\EnumCases::shared(@unserialize($payload, ['allowed_classes' => array_merge(self::NODE_CLASSES, \PHPRegex\Parser\EnumCases::CLASSES)]));
        } catch (\TypeError $exception) {
            return null;
        }

        return $value instanceof RegexNode ? $value : null;
    }
}
