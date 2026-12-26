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

use PHPRegex\Parser\Engine\IniFlag;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Exception\RegexException;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * A pattern the JIT and PCRE2's interpreter, which alone is given a drawn
 * string, may read otherwise: at a skip or a verb beside it, and at a
 * lookbehind that matches texts of several lengths.
 *
 * @internal
 */
final class PatternUnderTheJit
{
    /**
     * @param SkipsUnderTheJit|null       $skips       null where both read each verb alike
     * @param LookbehindsUnderTheJit|null $lookbehinds null where both read each lookbehind alike
     */
    private function __construct(
        private readonly RegexParser $parser,
        private readonly ?SkipsUnderTheJit $skips,
        private readonly ?LookbehindsUnderTheJit $lookbehinds,
    ) {}

    /**
     * Null where both read the pattern alike.
     */
    public static function of(string $regex, RegexParser $parser, PcreEngine $engine): ?self
    {
        $skips = 1 === LibraryPcre::match('/\(\*(?:SKIP|COMMIT|PRUNE|THEN)/', $regex);
        $lookbehinds = 1 === LibraryPcre::match('/\(\?<[=!*]|\(\*[a-z]/', $regex) && PcreTarget::runtime()->supports(PcreFeature::VariableLengthLookbehind);
        if (!$skips && !$lookbehinds) {
            return null;
        }

        $tree = self::parsed($regex, $parser);
        if (null === $tree) {
            return new self($parser, SkipsUnderTheJit::untold(), null);
        }

        $skips = $skips ? SkipsUnderTheJit::of($regex, $tree) : null;
        $lookbehinds = $lookbehinds && !\in_array('NO_JIT', StartOptions::items((string) $tree->source), true)
            ? LookbehindsUnderTheJit::of($tree, $engine)
            : null;

        return null === $skips && null === $lookbehinds ? null : new self($parser, $skips, $lookbehinds);
    }

    /**
     * Whether what the JIT makes of the lookbehinds is told; it is not
     * where one shares a captured group with the rest of the pattern.
     */
    public function lookbehindsAreTold(): bool
    {
        return null === $this->lookbehinds || $this->lookbehinds->areTold() || !self::jitIsOn();
    }

    /**
     * What on() costs for the text, counted in bytes read.
     */
    public function reads(string $text): int
    {
        return $this->lookbehinds?->reads($text) ?? 0;
    }

    /**
     * How the JIT reads the pattern on the text; null where both read it
     * alike there.
     */
    public function on(string $text): ?SkipsUnderTheJit
    {
        if (null === $this->lookbehinds || !self::jitIsOn()) {
            return $this->skips;
        }

        $read = $this->lookbehinds->on($text);
        if (null !== $read && null === $this->skips) {
            return SkipsUnderTheJit::none($read);
        }

        $tree = null === $read ? null : self::parsed($read, $this->parser);

        return null === $read || null === $tree ? SkipsUnderTheJit::untold() : SkipsUnderTheJit::of($read, $tree);
    }

    /**
     * Whether preg_match() runs the JIT. It is taken to where the setting
     * cannot be read: it is on by default.
     */
    private static function jitIsOn(): bool
    {
        return !\function_exists('ini_get') || IniFlag::isOn((string) \ini_get('pcre.jit'));
    }

    private static function parsed(string $regex, RegexParser $parser): ?RegexNode
    {
        try {
            return $parser->parse($regex);
        } catch (RegexException) {
            return null;
        }
    }
}
