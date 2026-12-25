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

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;

/**
 * What the running engine is asked for a string given for a pattern: the
 * pattern as the target reads it, as it is written where the engine reads
 * that otherwise, and each of them as the JIT reads it. A string is a match
 * where all of them match it, and is refused where all refuse it.
 *
 * @internal
 */
final class CheckedPattern
{
    /**
     * @param RegexNode                $tree        what strings are drawn from: each class the target reads otherwise than
     *                                              the running engine is written as the characters both put in it
     * @param string                   $regex       the pattern as the running engine reads what the target means
     * @param string|null              $asWritten   the pattern as given, where a class or a property of it was written
     *                                              for the target
     * @param list<PatternUnderTheJit> $underTheJit how the JIT reads each of the two; none where the interpreter reads it
     *                                              alike
     */
    private function __construct(
        public readonly RegexNode $tree,
        public readonly string $regex,
        public readonly ?string $asWritten,
        public readonly array $underTheJit,
    ) {}

    /**
     * @throws SampleGenerationException when the running engine does not compile the pattern, or reads it otherwise than
     *                                   the target in a way it cannot be asked for: nothing tells what it matches
     */
    public static function of(RegexNode $tree, string $regex, RegexParser $parser, PcreEngine $engine): self
    {
        $target = $parser->target();
        $running = PcreTarget::runtime()->pcreVersion;
        [$drawn, $checked, $asWritten] = $target->pcreVersion === $running ? [$tree, $regex, null] : ClassesOfTheTarget::spelled($tree, $regex, $parser, $engine);
        // The engine compiles a pattern by matching the empty string, under
        // the caller's limits: under the "A" modifier, which changes nothing
        // of what compiles, a "(*SKIP:NAME)" starts no attempt again there.
        if (null !== $engine->compile($checked.'A')) {
            // The code validate() gives a pattern PHP refuses to compile.
            throw null === $asWritten
                ? new SampleGenerationException(\sprintf('No sample matching %s can be drawn: PCRE2 %s, which runs, does not compile it, and nothing else tells what it matches.', $regex, $running), null, ErrorCode::PcreRuntime)
                : ClassesOfTheTarget::tooLong($regex, $target);
        }

        $underTheJit = [];
        foreach (null === $asWritten ? [$checked] : [$checked, $asWritten] as $read) {
            $readByTheJit = PatternUnderTheJit::of($read, $parser, $engine);
            if (null !== $readByTheJit) {
                $underTheJit[] = $readByTheJit;
            }
        }

        return new self($drawn, $checked, $asWritten, $underTheJit);
    }

    /**
     * Whether what the JIT makes of each lookbehind is told.
     */
    public function lookbehindsAreTold(): bool
    {
        foreach ($this->underTheJit as $underTheJit) {
            if (!$underTheJit->lookbehindsAreTold()) {
                return false;
            }
        }

        return true;
    }
}
