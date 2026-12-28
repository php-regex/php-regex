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

namespace PHPRegex\Linter\Rule\Support;

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Match\MatchRun;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Solver\DfaCacheInterface;
use PHPRegex\Automata\Solver\InMemoryDfaCache;
use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\DelimitedPattern;
use PHPRegex\Parser\Engine\NoJit;
use PHPRegex\Parser\Exception\RegexException;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\ParserOptions;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\Delimiters;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Bytes;

/**
 * The questions lint rules put to the automata, about patterns built from
 * the text of the one being linted: the same start options and flags, the
 * inline flags in force spelled out. The work is capped below
 * the solver's own defaults, so that a lint run stays quick; past the cap,
 * or outside the regular subset, there is no answer and the rule stays
 * silent. A rule passes the run's DFA cache (LintContext::$dfas): a pattern
 * repeats its atoms, and a project repeats its patterns.
 *
 * @internal
 */
final class LanguageQuestions
{
    /**
     * The inline flags whose state is spelled out: i, m and s change what
     * matches, x how the text reads.
     */
    private const INLINE_FLAGS = 'imsx';

    /**
     * Caseless matching restricted to one script, spelled out besides the
     * others in a pattern that uses it.
     */
    private const CASELESS_RESTRICT = 'r';

    /**
     * Delimiters hardly any pattern is written with, for a text that holds
     * all the usual ones.
     */
    private const RARE_DELIMITERS = "\"&'`\x02\x03\x04\x05\x06\x07\x08\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    /**
     * The parsers the solver reads the questions with, one per PHP and
     * PCRE2 judged, until the library's caches are cleared.
     *
     * @var array<string, RegexParser>
     */
    private static array $parsers = [];

    /**
     * The DFAs kept for every run of the process that brings no cache of
     * its own; bounded, and emptied with the library's other caches.
     */
    private static ?InMemoryDfaCache $dfas = null;

    /**
     * What the option settings written in each pattern a question was asked
     * about say, kept as long as its tree is: a rule asks for it at each
     * node it checks, and reading them walks the whole pattern.
     *
     * @var \WeakMap<NodeInterface, array{bool, bool}>|null
     */
    private static ?\WeakMap $optionSettings = null;

    private function __construct() {}

    /**
     * The process's DFA cache, shared by the lint rules and the optimizer's
     * checks of a run that brings none.
     */
    public static function dfas(): DfaCacheInterface
    {
        return self::$dfas ??= new InMemoryDfaCache();
    }

    /**
     * The options every question runs under: a few hundred states at most.
     */
    public static function options(): SolverOptions
    {
        return new SolverOptions(maxNfaStates: 200, maxDfaStates: 200, maxTransitionsProcessed: 20_000);
    }

    /**
     * The inline flags the questions about the linted pattern spell out:
     * i, m, s and x, and r in a pattern that uses it anywhere (a parser for
     * a PCRE2 older than 10.43 refuses the letter). Null when the pattern
     * sets an option the flags spelled do not carry, whose questions
     * would then be asked under the wrong one: the ASCII options ("(?a)",
     * "(?aD)", ...), and "(?xx)", which they would spell as "x".
     *
     * @param NodeInterface $node the node the rule checks, the root when no
     *                            parent holds it
     */
    public static function spelledFlags(LintContext $context, NodeInterface $node): ?string
    {
        [$carried, $restricted] = self::patternOptionSettings($context->parents()[0] ?? $node);
        if (!$carried) {
            return null;
        }

        return self::INLINE_FLAGS.($restricted || str_contains($context->pattern->flags, self::CASELESS_RESTRICT) ? self::CASELESS_RESTRICT : '');
    }

    /**
     * A pattern made of the body, read under the flags given, with the
     * linted pattern's start options and modifiers; $spelled comes from
     * spelledFlags(). The group spells "r" out wherever the modifier would
     * set it, so the modifier, which the automata do not read, is left off.
     * The delimiter is one the text does not hold: "(?-i:" or "(*:0)" would
     * end a pattern written between two "-" or two "*".
     */
    public static function pattern(LintContext $context, string $body, string $flags, string $spelled): string
    {
        $pattern = $context->pattern;
        $text = StartOptions::of($pattern->source).self::scoped($body, $flags, $spelled);

        return (string) new DelimitedPattern(
            $text,
            str_replace(self::CASELESS_RESTRICT, '', $pattern->flags),
            self::delimiterOutside($text),
        );
    }

    /**
     * A delimiter the text does not hold: a class may list every sign, and
     * a control character is left then. Where the text holds them all, the
     * parentheses, which PHP counts in pairs, those of a class too: one
     * without its other half leaves a text PHP refuses, and no answer.
     */
    public static function delimiterOutside(string $text): string
    {
        $rare = strpbrk(count_chars($text, 4), self::RARE_DELIMITERS);

        return NoJit::delimiterOutside($text) ?? (false === $rare ? '(' : $rare[0]);
    }

    /**
     * The body in a group that sets every inline flag of $spelled the way
     * $flags has it, whatever the flags around the group: "(?i-msx:...)".
     */
    public static function scoped(string $body, string $flags, string $spelled): string
    {
        $on = '';
        $off = '';
        foreach (Bytes::split($spelled) as $flag) {
            if (str_contains($flags, $flag)) {
                $on .= $flag;
            } else {
                $off .= $flag;
            }
        }

        return '(?'.$on.('' === $off ? '' : '-'.$off).':'.$body.')';
    }

    /**
     * Whether the node is an atom that reads exactly one character, whose
     * set the automata can then be asked about: a literal of one character
     * (one byte without UTF mode), an escape, a class, a dot, a property or
     * a type such as "\d" ("\R" and "\X" read more than one).
     */
    public static function isOneCharacter(NodeInterface $node, bool $unicode): bool
    {
        if ($node instanceof LiteralNode) {
            return 1 === ($unicode ? mb_strlen($node->value, 'UTF-8') : \strlen($node->value));
        }

        if ($node instanceof CharTypeNode) {
            return !\in_array($node->value, ['R', 'X', 'C'], true);
        }

        return $node instanceof CharLiteralNode
            || $node instanceof CharClassNode
            || $node instanceof DotNode
            || $node instanceof UnicodePropNode;
    }

    /**
     * The node as the linted pattern writes it.
     */
    public static function text(NodeInterface $node, LintContext $context): string
    {
        $start = $node->getStartPosition();
        $length = $node->getEndPosition() - $start;

        return $start >= 0 && $length > 0 ? substr($context->pattern->source, $start, $length) : '';
    }

    /**
     * Whether the release judged compiles the pattern, which the PCRE2 that
     * runs may read otherwise.
     */
    public static function isValid(string $pattern, ?PcreTarget $target): bool
    {
        return self::parser($target)->validate($pattern)->isValid;
    }

    /**
     * Whether every string the left pattern matches whole, the right one
     * matches whole; null when the automata cannot say.
     */
    public static function isSubset(string $left, string $right, ?DfaCacheInterface $dfas = null, ?PcreTarget $target = null): ?bool
    {
        return self::ask(static fn (LanguageSolver $solver): bool => $solver->subsetOf($left, $right, self::options())->isSubset, $dfas, $target);
    }

    /**
     * Whether no string matches both patterns whole; null when the
     * automata cannot say.
     */
    public static function areDisjoint(string $left, string $right, ?DfaCacheInterface $dfas = null, ?PcreTarget $target = null): ?bool
    {
        return self::ask(static fn (LanguageSolver $solver): bool => $solver->intersection($left, $right, self::options())->isEmpty, $dfas, $target);
    }

    /**
     * Whether the pattern matches no string whole; null when the automata
     * cannot say.
     */
    public static function matchesNothing(string $pattern, ?DfaCacheInterface $dfas = null, ?PcreTarget $target = null): ?bool
    {
        // The search for a common string walks the alphabet's ranges, where
        // the language's own emptiness check reads every code point.
        return self::ask(static fn (LanguageSolver $solver): bool => $solver->intersection($pattern, $pattern, self::options())->isEmpty, $dfas, $target);
    }

    /**
     * Whether the linted pattern and the same pattern with the bytes from
     * $start to $end replaced write the same $matches in every call: a
     * search from offset 0 or from further on, where a start anchor does not
     * hold, and the retry preg_match_all() makes after an empty match. Null
     * when the automata cannot say. What the JIT may misread of either is
     * the rule's to ask (LintContext::jitMayMisread()): it decides what may
     * be written, not what the pattern says.
     */
    public static function matchTheSameFromAnyOffset(LintContext $context, int $start, int $end, string $replacement): ?bool
    {
        $pattern = $context->pattern;
        $wrap = static fn (string $body): string => $pattern->delimiter.$body.Delimiters::closing($pattern->delimiter).$pattern->flags;
        $written = $wrap($pattern->source);
        $edited = $wrap(substr($pattern->source, 0, $start).$replacement.substr($pattern->source, $end));

        return self::ask(static function (LanguageSolver $solver) use ($written, $edited): ?bool {
            // Most edits change what a search from offset 0 finds, the first
            // run of every call: the others are listed only for one that
            // does not.
            if (!$solver->matchEquivalentIn(MatchRun::Search, $written, $edited, self::options())->isEquivalent) {
                return false;
            }

            $runs = $solver->runsOfEveryCall($written, $edited);
            foreach (\array_slice($runs ?? [], 1) as $run) {
                if (!$solver->matchEquivalentIn($run, $written, $edited, self::options())->isEquivalent) {
                    return false;
                }
            }

            return null === $runs ? null : true;
        }, $context->dfas, $context->target);
    }

    /**
     * Whether the flags spelled out carry every option the inline flag
     * groups of the pattern set, and whether one of them names "r", read
     * once for the tree the root holds.
     *
     * @return array{bool, bool}
     */
    private static function patternOptionSettings(NodeInterface $root): array
    {
        self::$optionSettings ??= new \WeakMap();
        if (isset(self::$optionSettings[$root])) {
            return self::$optionSettings[$root];
        }

        $carried = true;
        $restricted = false;
        foreach (self::optionSettings($root) as $setting) {
            $carried = $carried && !str_contains($setting, 'a') && !str_contains(explode('-', $setting, 2)[0], 'xx');
            $restricted = $restricted || str_contains($setting, self::CASELESS_RESTRICT);
        }

        return self::$optionSettings[$root] = [$carried, $restricted];
    }

    /**
     * The option settings of the inline flag groups under the node, as
     * written: "i-s", "^x", "aD".
     *
     * @return iterable<int, string>
     */
    private static function optionSettings(NodeInterface $node): iterable
    {
        if ($node instanceof GroupNode && GroupType::InlineFlags === $node->type && null !== $node->flags) {
            yield $node->flags;
        }

        foreach ($node->getChildren() as $child) {
            yield from self::optionSettings($child);
        }
    }

    /**
     * The parser that reads a question as the release judged reads it:
     * "a{,2}" repeats from PCRE2 10.43 and is text before.
     */
    private static function parser(?PcreTarget $target): RegexParser
    {
        $target ??= PcreTarget::runtime();
        $key = $target->cacheKey();
        if (!isset(self::$parsers[$key])) {
            StaticCaches::register(self::class, static function (): void {
                self::$parsers = [];
            });
            self::$parsers[$key] = RegexParser::fromOptions(new ParserOptions(target: $target));
        }

        return self::$parsers[$key];
    }

    /**
     * @param \Closure(LanguageSolver): ?bool $question
     */
    private static function ask(\Closure $question, ?DfaCacheInterface $dfas, ?PcreTarget $target): ?bool
    {
        try {
            return $question(new LanguageSolver(self::parser($target), $dfas));
        } catch (RegexException) {
            // Outside the regular subset, past the cap, or a pattern the
            // parser refuses: no answer.
            return null;
        }
    }
}
