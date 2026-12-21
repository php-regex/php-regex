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

use PHPRegex\Linter\LintSeverity;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * Detects a pattern the JIT of the target's PCRE2 does not compile: a
 * non-atomic assertion, "(*napla:...)", "(?*...)", "(*naplb:...)" or
 * "(?<*...)", or a substring scan, that holds a verb the JIT refuses there,
 * anywhere inside it. PHP then warns each time it compiles the pattern, and
 * runs it in the interpreter. From 10.45 the JIT refuses "(*ACCEPT)" alone,
 * and PHP warns "JIT compilation failed: feature is not supported by the
 * JIT compiler". From 10.35 through 10.44 it refuses "(*COMMIT)",
 * "(*PRUNE)", "(*SKIP)" and a named "(*THEN:NAME)" as well, as a failed
 * allocation, and PHP turns its JIT off for every pattern compiled after
 * it. 10.34 compiles no non-atomic assertion. A pattern that turns the JIT
 * off with "(*NO_JIT)" is left alone; one finding is given for an
 * assertion and those inside it.
 *
 * @internal
 */
final class JitUnsupportedRule extends AbstractLintRule
{
    public const ID = 'regex.lint.compat.jitUnsupported';

    /**
     * The verbs the JIT of 10.35 to 10.44 refuses in a non-atomic
     * assertion besides "(*ACCEPT)"; "(*THEN)" only with a name.
     */
    private const CUT_VERBS = ['COMMIT' => true, 'PRUNE' => true, 'SKIP' => true];

    /**
     * Whether the pattern starts with "(*NO_JIT)", read at its first
     * assertion: null until then.
     */
    private ?bool $jitTurnedOff = null;

    public function begin(LintContext $context): void
    {
        $this->jitTurnedOff = null;
    }

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [GroupNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        $kind = $node instanceof GroupNode ? self::kind($node) : null;
        if (!$node instanceof GroupNode || null === $kind) {
            return [];
        }

        // The finding of the outermost assertion covers those inside it.
        foreach ($context->parents() as $parent) {
            if ($parent instanceof GroupNode && null !== self::kind($parent)) {
                return [];
            }
        }

        if ($this->jitTurnedOff ??= \in_array('NO_JIT', StartOptions::items($context->pattern->source), true)) {
            return [];
        }

        $target = $context->target;
        $label = \sprintf('%s "%s"', $kind, SourceQuote::of($node, $context));
        $hint = 'Start the pattern with "(*NO_JIT)": the interpreter runs it as it does now, without the warning.';

        if (!$target->supports(PcreFeature::JitCompilesNonAtomicAssertions)) {
            return [RuleViolation::at(
                self::ID,
                $label,
                $node->getStartPosition(),
                \sprintf(': the JIT of PCRE2 %s does not compile a non-atomic assertion, so PHP warns %s.', $target->pcreVersion, self::outcome($target)),
                $hint,
                LintSeverity::Warning,
                $node->getEndPosition(),
            )];
        }

        $verb = self::firstVerbRefused($node, $target);
        if (null === $verb) {
            return [];
        }

        return [RuleViolation::at(
            self::ID,
            \sprintf('%s holds "%s"', $label, SourceQuote::of($verb, $context)),
            $verb->getStartPosition(),
            \sprintf(': the JIT of PCRE2 %s does not compile it, so PHP warns %s.', $target->pcreVersion, self::outcome($target)),
            $hint,
            LintSeverity::Warning,
            $verb->getEndPosition(),
        )];
    }

    /**
     * What the group is called, when the JIT reads it as a non-atomic
     * assertion: null for any other group.
     */
    private static function kind(GroupNode $group): ?string
    {
        return match (true) {
            GroupType::ScanSubstring === $group->type => 'Substring scan',
            '*' === $group->flags && GroupType::LookaheadPositive === $group->type => 'Non-atomic lookahead',
            '*' === $group->flags && GroupType::LookbehindPositive === $group->type => 'Non-atomic lookbehind',
            default => null,
        };
    }

    private static function firstVerbRefused(GroupNode $group, PcreTarget $target): ?PcreVerbNode
    {
        $cutVerbsRefused = !$target->supports(PcreFeature::JitCompilesCutVerbsInNonAtomicAssertions);
        foreach (NodeFinder::findInstanceOf($group, PcreVerbNode::class) as $verb) {
            if ('ACCEPT' === $verb->name
                // "(*THEN:)", its name empty, is a "(*THEN)" to the JIT.
                || ($cutVerbsRefused && (isset(self::CUT_VERBS[$verb->name]) || ('THEN' === $verb->name && '' !== ($verb->argument ?? ''))))
            ) {
                return $verb;
            }
        }

        return null;
    }

    /**
     * What PHP says, and does, as the JIT refuses the pattern: 10.45 names
     * the refusal; before it, a failed allocation turns PHP's JIT off.
     */
    private static function outcome(PcreTarget $target): string
    {
        return $target->supports(PcreFeature::JitCompilesCutVerbsInNonAtomicAssertions)
            ? '"JIT compilation failed: feature is not supported by the JIT compiler" each time it compiles the pattern, and runs it without the JIT'
            : '"Allocation of JIT memory failed" when it compiles the pattern, runs it without the JIT, and turns the JIT off for every pattern compiled after it in the process';
    }
}
