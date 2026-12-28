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

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Transform\AssertedFirstCharacter;
use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Automata\Transform\JitMisreading;
use PHPRegex\Automata\Transform\NewlineSequencePossession;
use PHPRegex\Automata\Transform\RepeatedCasePair;
use PHPRegex\Automata\Transform\RunInAtomicGroup;
use PHPRegex\Automata\Transform\VaryingLookbehind;
use PHPRegex\Automata\Transform\ZeroRepeatReading;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Exception\RegexException;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\NodeWalker;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\Delimiters;
use PHPRegex\Parser\Syntax\PatternParser;
use PHPRegex\Parser\TraversalAction;

/**
 * Rewrites a pattern into a shorter or faster one that matches the same
 * strings, read with the parser it is given; the automata can confirm the
 * two are equivalent before the rewrite is offered, and a rewrite the
 * parser refuses where it accepts the pattern is never offered.
 */
final class Optimizer
{
    /**
     * The changes the option "simplify" makes, some of which other options
     * make too.
     */
    private const SIMPLIFICATIONS = [Rewriter::COVERED_MEMBER, Rewriter::CLASS_OF_ONE, Rewriter::GROUP_REMOVED, Rewriter::RUN_COUNTED, Rewriter::ALTERNATION_TO_CLASS, Rewriter::UNUSED_FLAG];

    private readonly RegexParser $parser;

    private readonly RewriteCheck $check;

    /**
     * @param RegexParser|null $parser Reads every pattern and judges every rewrite; null builds RegexParser::create()
     */
    public function __construct(?RegexParser $parser = null)
    {
        $this->parser = $parser ?? RegexParser::create();
        $this->check = new RewriteCheck(new LanguageSolver($this->parser));
    }

    /**
     * Optimize a regular expression for better performance.
     *
     * @param string                $regex       The regular expression to optimize
     * @param OptimizerOptions|null $options     What may be rewritten; null reads the defaults. A config
     *                                           array becomes one through OptimizerOptions::fromArray()
     * @param string                $unusedFlags the flags the caller found the pattern does not read,
     *                                           as the linter's useless-flag rules judge them: each "i",
     *                                           "m", "s", "x" or "D" given goes, and the pattern without
     *                                           them is rewritten and checked; any other flag stays, and so
     *                                           does an "i", unless $simplify is on, where the target's JIT
     *                                           may misread the pattern. The flags go on the caller's word: nothing checks that
     *                                           the pattern reads none, and the result is not proven
     *
     * @throws ParserException when the pattern does not parse: directly, on a delimiter or
     *                         modifier the reader refuses, or as one of its leaves
     *                         (SyntaxErrorException, NestingLimitException or
     *                         ResourceLimitException) while the tree is built
     * @throws RegexException  when the rewrite returns a tree that is not a pattern: a
     *                         safety net, and the parent of the two families above
     *
     * @return OptimizationResult Optimization results with changes applied
     */
    public function optimize(string $regex, ?OptimizerOptions $options = null, string $unusedFlags = ''): OptimizationResult
    {
        $options ??= new OptimizerOptions();
        $ast = $this->parser->parse($regex);
        $result = $this->optimizeOnce($regex, $ast, $options, $unusedFlags);
        if (!$options->simplify || !str_contains($ast->flags, 'i') || !\in_array(RewriteKind::UnusedFlag, $result->kinds, true)) {
            return $result;
        }

        // Without its "i", a pattern may lose more: "[^\p{L}]" is "\P{L}"
        // where no letter is read in both cases.
        $rewritten = $this->parser->parse($result->optimized);

        return str_contains($rewritten->flags, 'i') ? $result : self::followedBy($result, $this->optimizeOnce($result->optimized, $rewritten, $options));
    }

    /**
     * @throws ParserException when a rewrite the parser reads again does not parse
     * @throws RegexException  when the rewrite returns a tree that is not a pattern
     */
    private function optimizeOnce(string $regex, RegexNode $ast, OptimizerOptions $options, string $unusedFlags = ''): OptimizationResult
    {

        // PCRE2 reads the second alternative of a group repeated no time as
        // the item the pattern opens with, where nothing it reads comes
        // first: dropping that group, an item before it or a flag a dot
        // there reads moves where a match may start, "/(?:x|.*){0}a/"
        // finding nothing in "ba" where "/a/" finds "a". Such a repeat writes
        // its bound with zeros only, the last before its closing brace.
        if (self::closesABraceOnAZero($regex) && ZeroRepeatReading::movesTheStart($ast->pattern)) {
            return new OptimizationResult($regex, $regex, []);
        }

        // The pattern without the flags the caller found unread matches what
        // it matches: that one is rewritten, and checked against the rewrite
        // under the same flags, which the check needs to prove a pattern
        // that reads the text before where the search starts.
        $read = $this->withoutFlags($regex, $ast, $unusedFlags);
        if ($read !== $regex) {
            $rewrite = $this->optimize($read, $options);
            // The flag is named last, as the rewriter names the "s" and the
            // "m" it drops once it has rewritten the rest.
            $kinds = [...array_filter($rewrite->kinds, static fn (RewriteKind $kind): bool => RewriteKind::UnusedFlag !== $kind), RewriteKind::UnusedFlag];

            // The flags went on the caller's word, which no check read.
            return new OptimizationResult($regex, $rewrite->optimized, kinds: array_values($kinds), proven: false);
        }

        $optimizer = $this->rewriter($options, $options->possessive);
        $result = $this->rewrite($regex, $ast, $optimizer, $options, $options->possessive);

        // A refused rewrite takes with it the "s", the "m" or the "i"
        // nothing in the pattern reads: the flag goes on its own, the rest as written.
        // One that made no quantifier possessive is refused again without
        // the step, unless it was checked for the step alone.
        $made = \in_array(Rewriter::POSSESSIVE, $optimizer->changes(), true);
        if (null !== $result || (!$made && (!$options->possessive || $options->verifyWithAutomata))) {
            return $result ?? $this->withoutRefused($regex, $ast, $options, $optimizer);
        }

        // The check proves a possessive quantifier less often than the
        // other rewrites, none in a pattern that holds "\K" or a
        // reference: a rewrite it refuses with one is made again without
        // the possessive step, and the others ship on their own,
        // "/\d+y\K/s" losing its "s".
        $kept = $this->rewriter($options, false);
        $shipped = $this->rewrite($regex, $ast, $kept, $options, false) ?? $this->withoutRefused($regex, $ast, $options, $kept);

        return $this->possessiveOver($shipped, $options, $optimizer) ?? $shipped;
    }

    /**
     * The possessive quantifiers offered again over a rewrite that ships
     * without them, or null where the check refuses them there too, or
     * nothing is left to make possessive. The check compares two patterns
     * that hold a positive lookaround that captures as the match solver
     * builds them: a possessive quantifier written beside a class made of an
     * alternation is refused with it, "/(?=(x))x(?:a|b)+c/" into
     * "/(?=(x))x[ab]++c/".
     * Over what ships, nothing else stands between the two patterns the
     * check compares, and a rewrite that writes what the shipped one
     * writes, writes what the pattern does wherever the shipped one did.
     *
     * Nor does the check prove a group repeated from zero made possessive
     * after a repeated character that could give back, PCRE2 making that
     * character possessive before "(?:b)?+" as if the group could not be
     * skipped. A rewrite refused with such a group is made once more with
     * every group repeated from zero left greedy: "/[bc]*(?:aa)*c\d+x/",
     * offered "(?:aa)*+", becomes "/[bc]*(?:aa)*c\d++x/".
     *
     * @param Rewriter $refused the rewriter of the rewrite the check refused, which made the possessive
     *                          quantifiers the pattern as written was offered
     *
     * @throws RegexException when the rewrite returns a tree that is not a pattern
     */
    private function possessiveOver(OptimizationResult $shipped, OptimizerOptions $options, Rewriter $refused): ?OptimizationResult
    {
        $ast = $this->parser->parse($shipped->optimized);
        $result = null;

        // Over the pattern as written, the rewrite is the one just refused.
        if ($shipped->isChanged()) {
            $refused = $this->rewriter($options, $options->possessive);
            $result = $this->rewrite($shipped->optimized, $ast, $refused, $options, $options->possessive);
        }

        if (null === $result && $refused->madeSkippableGroup()) {
            $result = $this->rewrite($shipped->optimized, $ast, $this->rewriter($options, $options->possessive, false), $options, $options->possessive);
        }

        if (null === $result || !$result->isChanged()) {
            return null;
        }

        return self::followedBy($shipped, $result);
    }

    /**
     * Two rewrites made one after the other, as one. It is proven as far as
     * both are: a flag dropped where the rest of the rewrite was refused went
     * without the check, and a step that left the pattern as written has
     * nothing to prove.
     */
    private static function followedBy(OptimizationResult $first, OptimizationResult $second): OptimizationResult
    {
        $kinds = $first->kinds;
        foreach ($second->kinds as $kind) {
            if (!\in_array($kind, $kinds, true)) {
                $kinds[] = $kind;
            }
        }

        return new OptimizationResult(
            $first->original,
            $second->optimized,
            kinds: $kinds,
            proven: ($first->proven || !$first->isChanged()) && ($second->proven || !$second->isChanged()) && ($first->proven || $second->proven),
        );
    }

    /**
     * What is left of a rewrite the check refused: the one made without the
     * simplifications where it held some, "x*+[^\w][^\w][^\w][^\w][^\w]*?ab"
     * becoming "x*+[^\w]{4}[^\w]*?ab" where "x*+\W{4,}?ab" is not proven,
     * and in any case the pattern without the flags and the backslashes it
     * needs none of.
     */
    private function withoutRefused(string $regex, RegexNode $ast, OptimizerOptions $options, Rewriter $refused): OptimizationResult
    {
        if ($options->simplify && [] !== array_intersect($refused->changes(), self::SIMPLIFICATIONS)) {
            $plain = new OptimizerOptions(
                $options->digits,
                $options->ranges,
                $options->canonicalizeCharClasses,
                $options->possessive,
                $options->factorize,
                $options->minQuantifierCount,
                $options->verifyWithAutomata,
                false,
            );
            $result = $this->rewrite($regex, $ast, $this->rewriter($plain, false), $plain, false);
            if (null !== $result && $result->isChanged()) {
                return self::followedBy($result, $this->withoutUselessFlags($result->optimized, $this->parser->parse($result->optimized), $options));
            }
        }

        return $this->withoutUselessFlags($regex, $ast, $options);
    }

    /**
     * The pattern without the "s", the "m" and the "i" nothing in it reads,
     * and the backslashes no one needs, the rest as written: no bracket and
     * no repeat moves, and PCRE2 finds the same matches with or without
     * them, though it compiles a character otherwise under "i": the check
     * has nothing to prove. It refuses every rewrite of a pattern that holds a possessive
     * quantifier where a call runs, "/(\[(?:[^\]\[]+|(?R))*+\])/m" keeping
     * an "m" no anchor reads, and the rewrite of "/a+(?:b)?+a/m" whole, for
     * the group it takes out.
     */
    private function withoutUselessFlags(string $regex, RegexNode $ast, OptimizerOptions $options): OptimizationResult
    {
        $flags = (new FlagRewrites())->removeUselessFlags($ast->flags, $ast->pattern, $options->simplify);
        if ($flags === $ast->flags) {
            return $this->respelled($regex, $ast, $options);
        }

        // A body the library spells with the delimiter, a named group
        // "(?<n>" under ">", does not read back: the pattern stays whole.
        try {
            $written = $this->written($regex, $ast, new RegexNode($ast->pattern, $flags, $ast->delimiter, $ast->startPosition, $ast->endPosition), $options->simplify);
        } catch (ParserException) {
            return new OptimizationResult($regex, $regex, []);
        }

        return new OptimizationResult($regex, $written, kinds: [RewriteKind::UnusedFlag]);
    }

    /**
     * The pattern without the backslashes no one needs, "\%" being "%", or
     * as written: under x, where the author laid it out, beside a run quoted
     * by "\Q", or where the option is off. It reads as the same tree, so
     * that the check has nothing to prove.
     */
    private function respelled(string $regex, RegexNode $ast, OptimizerOptions $options): OptimizationResult
    {
        $written = $options->simplify && self::mayHoldIdleBackslashes($ast) ? $this->keepLayout($regex, $ast, $ast, false) : null;
        if (null === $written || \strlen($written) >= \strlen($regex) || !$this->parser->validate($regex)->isValid || !$this->parser->validate($written)->isValid) {
            return new OptimizationResult($regex, $regex, []);
        }

        return new OptimizationResult($regex, $written, kinds: [RewriteKind::Respelled]);
    }

    /**
     * Whether a backslash of the pattern may go with nothing else: under x
     * the author laid the pattern out, and "\Q" quotes what follows it.
     */
    private static function mayHoldIdleBackslashes(RegexNode $ast): bool
    {
        return !str_contains($ast->flags, 'x') && str_contains($ast->source ?? '', '\\') && !str_contains($ast->source ?? '', '\Q');
    }

    /**
     * @param bool $skippableGroups whether the rewriter may make a group repeated from zero possessive
     */
    private function rewriter(OptimizerOptions $options, bool $possessive, bool $skippableGroups = true): Rewriter
    {
        return new Rewriter(
            optimizeDigits: $options->digits,
            ranges: $options->ranges,
            canonicalizeCharClasses: $options->canonicalizeCharClasses,
            possessive: $possessive,
            factorize: $options->factorize,
            minQuantifierCount: $options->minQuantifierCount,
            skippableGroups: $skippableGroups,
            simplify: $options->simplify,
            target: $this->parser->target(),
        );
    }

    /**
     * The rewrite of the pattern the rewriter makes, or null when PCRE or
     * the check of the result refuses it.
     *
     * @param bool $possessive whether the rewriter may make a quantifier possessive
     *
     * @throws RegexException when the rewrite returns a tree that is not a pattern
     */
    private function rewrite(string $regex, RegexNode $ast, Rewriter $optimizer, OptimizerOptions $options, bool $possessive): ?OptimizationResult
    {
        $optimizedAst = $ast->accept($optimizer);

        // A safety net: the optimizing visitor returns a tree for a tree.
        if (!$optimizedAst instanceof RegexNode) {
            throw new RegexException('Optimizer returned an unexpected AST root.', ErrorCode::InternalUnexpectedState);
        }

        if ($optimizedAst === $ast) {
            return $this->respelled($regex, $ast, $options);
        }

        // A delimiter that is also regex syntax cannot be written as that
        // syntax: PHP ends the pattern at it, and escaped it is a literal.
        // A rewrite that writes it there, "[abcd]" into "[a-d]" under "-",
        // or "a{0,1}" into "a?" under "?", is no rewrite.
        try {
            $optimizedPattern = $this->written($regex, $ast, $optimizedAst, $options->simplify);
        } catch (ParserException) {
            return null;
        }

        // The tree was built again, its literals joined, and reads the same.
        if ($optimizedPattern === $regex) {
            return $this->respelled($regex, $ast, $options);
        }

        // A rewrite PCRE refuses where it compiles the original is no
        // rewrite, whatever the options say: the automata read what a
        // pattern matches, never whether PCRE compiles it, and prove
        // "(?<=abc|abde)" factorized for a release that refuses a
        // lookbehind branch of two lengths.
        // Nor is one of a pattern PCRE refuses: it has no matches to keep.
        if (!$this->parser->validate($regex)->isValid) {
            return new OptimizationResult($regex, $regex, []);
        }

        // Nor is one of a pattern whose calls run a part that repeats
        // something some number of times, or that calls itself whole: PCRE2
        // compiles it by how the whole of it is written, and its JIT then
        // misses matches its interpreter finds, which the automata read.
        // "/(?:x){0}(a+b)c(?1)d/" finds "abcabd" in "abcabcabd" with the
        // JIT, "/(a+b)c(?1)d/" nothing, the zero repeat standing outside the
        // group the call runs. A pattern that calls itself whole is read so
        // up to PCRE2 10.49 alone.
        if ([] !== AutoPossession::repeatingPartsACallRuns($ast->pattern, $this->parser->target())) {
            return null;
        }

        // Nor is one of a pattern where a "(*COMMIT)" runs before the first
        // character read: which character PCRE2 starts its search on, and
        // how the pattern is written decides it, shows there.
        // "/(*COMMIT)a/" finds the "a" of "ba", where "/(*COMMIT)x{0}a/"
        // finds nothing, and "/(*COMMIT)[aA]/" where "/(*COMMIT)(?:a|A)/"
        // does not.
        if (AssertedFirstCharacter::startShows($ast)) {
            return null;
        }

        if (!$this->parser->validate($optimizedPattern)->isValid) {
            return null;
        }

        // Nor is one the JIT of the target may lose a match of, which the
        // automata read as the pattern: from PCRE2 10.35 to 10.42
        // "/(?:19|1)(?:\d)+99/" finds "1999", and "/(?:19|1)\d+99/" nothing.
        if (JitMisreading::mayLoseAMatch($ast, fn (): RegexNode => $this->parser->parse($optimizedPattern), $this->parser->target())) {
            return null;
        }

        // Whether the automata checked the rewrite that ships.
        $proven = false;
        if ($this->mayIntroduceAtomicity($regex, $optimizedPattern, $possessive) || (!$options->verifyWithAutomata && $this->movesAutoPossession($ast, $optimizedPattern))) {
            // A rewrite that adds a possessive quantifier or an atomic group
            // ships only when the solver verifies it: the solver refuses the
            // possessive forms it cannot prove safe, and an unverified one can
            // change the language PCRE matches. This gate runs on its own, not
            // only under verifyWithAutomata, because the rewrite rules that
            // possessify are on by default. So does one that changes the
            // brackets PCRE2 reads to make a repeat possessive, which the
            // next branch checks when the options ask for every check.
            if (!$this->verifyOptimizedPatternWithAutomata($regex, $optimizedPattern)) {
                return null;
            }
            $proven = true;
        } elseif ($options->verifyWithAutomata) {
            // Only a proven rewrite ships: one the automata disprove, or
            // cannot prove, leaves the pattern as written.
            if (!$this->verifyOptimizedPatternWithAutomata($regex, $optimizedPattern)) {
                return null;
            }
            $proven = true;
        } elseif ($this->mayMissAnAssertedCharacter($regex, $ast, $optimizedPattern) || $this->mayMissACase($ast, $optimizedPattern)) {
            // The automata refuse such a pattern, or such a rewrite, where
            // they check it; unchecked, the pattern stays as written too.
            return null;
        }

        // A member of a class or a literal the rewrite built again is
        // written without the backslash it does not need: "[^\)]" becomes
        // "[^)]" with nothing else to name.
        $appliedChanges = $optimizer->changes();
        if ([] === $appliedChanges) {
            $appliedChanges = [Rewriter::RESPELLED];
        }

        return new OptimizationResult($regex, $optimizedPattern, kinds: array_map(RewriteKind::named(...), $appliedChanges), proven: $proven);
    }

    /**
     * The rewritten tree as a pattern: the text of $regex with the flags of
     * the rewrite where its body reads as the original's, the rewrite
     * written into that text otherwise, or printed where it cannot be.
     *
     * @param bool $simplify whether the text loses the backslashes no one needs with a flag that goes
     */
    private function written(string $regex, RegexNode $ast, RegexNode $optimizedAst, bool $simplify): string
    {
        $pretty = str_contains($ast->flags, 'x');
        // Both sides are normalized so that a pattern only counts as optimized
        // when its structure changed, not when it merely spells an escape
        // differently.
        $originalCompiled = $ast->accept($pretty ? PatternPrinter::pretty() : PatternPrinter::normalized());
        $optimizedCompiled = $optimizedAst->accept($pretty ? PatternPrinter::pretty() : PatternPrinter::normalized());

        [$originalPattern] = PatternParser::extractPatternAndFlags($originalCompiled, $this->parser->target());
        [$optimizedPatternPart] = PatternParser::extractPatternAndFlags($optimizedCompiled, $this->parser->target());

        if ($originalPattern === $optimizedPatternPart) {
            [$pattern, , $delimiter] = PatternParser::extractPatternAndFlags($regex, $this->parser->target());
            $closingDelimiter = Delimiters::closing($delimiter);
            $asWritten = $delimiter.$pattern.$closingDelimiter.$optimizedAst->flags;
            // A flag that goes takes the backslashes no one needs with it.
            $shorter = $simplify && $optimizedAst->flags !== $ast->flags && self::mayHoldIdleBackslashes($ast) ? $this->keepLayout($regex, $ast, $optimizedAst, false) : null;

            return null !== $shorter && \strlen($shorter) < \strlen($asWritten) && $this->parser->validate($shorter)->isValid ? $shorter : $asWritten;
        }

        return $this->keepLayout($regex, $ast, $optimizedAst, $pretty) ?? $optimizedCompiled;
    }

    /**
     * The rewrite written into the text of $regex, with the whitespace PHP
     * skips before its delimiter and after its modifiers, or null when the
     * tree has no text to write into. Laid out under x, a part the rewrite
     * left alone stays as it is; on one line, it loses the backslashes it
     * needs none of.
     */
    private function keepLayout(string $regex, RegexNode $ast, RegexNode $optimizedAst, bool $laidOut): ?string
    {
        if (null === $ast->source) {
            return null;
        }

        // The pattern starts at its delimiter, past whitespace only: the
        // first place it is found is the one.
        $written = $ast->delimiter.$ast->source.Delimiters::closing($ast->delimiter).$ast->flags;
        $at = strpos($regex, $written);
        if (false === $at) {
            return null;
        }

        $splicer = new LayoutSplicer($this->parser);
        $spliced = $splicer->splice($ast, $optimizedAst, !$laidOut) ?? ($laidOut ? null : $splicer->printed($ast, $optimizedAst));

        return null === $spliced ? null : substr($regex, 0, $at).$spliced.substr($regex, $at + \strlen($written));
    }

    /**
     * Whether the rewrite may have added an atomic group or a possessive
     * quantifier, read from both ASTs: one more than the original holds,
     * or, when the rewrite may possessify, any at all, as a rewrite that
     * drops "a{0}+" and makes "b+" possessive holds as many as before.
     */
    private function mayIntroduceAtomicity(string $original, string $optimized, bool $possessive): bool
    {
        $markers = $this->atomicityMarkers($optimized);

        return $markers > $this->atomicityMarkers($original) || ($possessive && $markers > 0);
    }

    /**
     * Whether the rewrite may change which repeats PCRE2 makes possessive:
     * PCRE2 makes a character repeated before a possessive or atomic group
     * that may match nothing possessive, as if the group could not be
     * skipped, and the brackets decide which. "/a+(?:b)?+a/" finds nothing
     * in "aa", where "/a+b?+a/" finds it. Without "u", it makes a repeat of
     * the byte 0xFF possessive before "\w", and one of "\w" before that
     * byte, as if 0xFF were no word character: where the tables may hold it
     * in "\w", a rewrite of a pattern that holds such a repeat, or that
     * makes one, is checked. So is one of a pattern that holds, or comes to
     * hold, a repeat of "\h" or "\v" before "\S", or of "\S" before "\h",
     * "\v" or "\R", which PCRE2 makes possessive as if they shared no
     * character, where "\S" may take one of theirs: under C's tables
     * "/^\v+\S\z/", which the optimizer wrote for "/^(?:\v)+\S\z/", finds
     * nothing in "\x85\x85", where the pattern finds it. And so is one of a
     * pattern that holds, or comes to hold, a repeat of a property before
     * another one PCRE2 holds apart though the two share a character:
     * "/^\w+\p{Pc}$/u" finds nothing in "a_", "/^(?:\w)+\p{Pc}$/u" finds it.
     * So is one of a pattern that holds, or comes to hold, what the release
     * judged misreads: before PCRE2 10.44 a run in an atomic group, for
     * "/(?>(?:a|b)+c|)b/" finds nothing in "abc" and "/(?>[ab]+c|)b/" may
     * find "b" (see RunInAtomicGroup), and a lookbehind branch 10.43 and
     * 10.44 misread (see VaryingLookbehind).
     */
    private function movesAutoPossession(RegexNode $original, string $optimized): bool
    {
        try {
            $rewritten = $this->parser->parse($optimized);
        } catch (RegexException) {
            return true;
        }

        $target = $this->parser->target();
        if (null !== AutoPossession::repeatMadePossessiveBesideLastByte($original, $target) || null !== AutoPossession::repeatMadePossessiveBesideLastByte($rewritten, $target)
            || null !== AutoPossession::repeatMadePossessiveBesideNonSpace($original, $target) || null !== AutoPossession::repeatMadePossessiveBesideNonSpace($rewritten, $target)
            || null !== AutoPossession::repeatMadePossessiveBesideProperty($original, $target) || null !== AutoPossession::repeatMadePossessiveBesideProperty($rewritten, $target)
            || null !== NewlineSequencePossession::repeat($original) || null !== NewlineSequencePossession::repeat($rewritten)) {
            return true;
        }

        $runsMisread = !$target->supports(PcreFeature::AtomicGroupLeftOnceABranchMatched);
        foreach ([$original, $rewritten] as $regex) {
            if (null !== VaryingLookbehind::misread($regex, $target) || ($runsMisread && null !== RunInAtomicGroup::misread($regex->pattern, $regex->flags))) {
                return true;
            }
        }

        return (null !== AutoPossession::repeatBeforeSkippableGroup($original->pattern) || null !== AutoPossession::repeatBeforeSkippableGroup($rewritten->pattern))
            && AutoPossession::shape($original->pattern, false) !== AutoPossession::shape($rewritten->pattern, false);
    }

    /**
     * Whether PCRE2 may look for a character a lookahead asserts in the
     * wrong place in the pattern, or in its rewrite, each as it is written:
     * an item repeated zero times is part of it. "/(?=a)x{0}A/i" finds
     * nothing in "a", where "/(?=a)A/i" finds it, and "/(?=a|A)x{0}A/" finds
     * "A", where "/(?=[aA])x{0}A/" finds nothing. Where neither is misread,
     * both find what they say. A lookahead is spelled "(?=", "(?*" or as a
     * verb.
     */
    private function mayMissAnAssertedCharacter(string $regex, RegexNode $ast, string $optimized): bool
    {
        if (!str_contains($regex, '(?=') && !str_contains($regex, '(?*') && !str_contains($regex, '(*')) {
            return false;
        }

        $target = $this->parser->target();

        return null !== AssertedFirstCharacter::lookahead($ast, $target)
            || null !== AssertedFirstCharacter::lookahead($this->parser->parse($optimized), $target);
    }

    /**
     * Whether the rewrite repeats a class of the two cases of a letter,
     * "[aA]{2}", which the target's PCRE2 may look for in one case, where
     * the pattern repeats none.
     */
    private function mayMissACase(RegexNode $ast, string $optimized): bool
    {
        $target = $this->parser->target();

        return !$target->supports(PcreFeature::RepeatedCasePairSoughtInEitherCase)
            && null === RepeatedCasePair::misread($ast, $target)
            && null !== RepeatedCasePair::misread($this->parser->parse($optimized), $target);
    }

    private function atomicityMarkers(string $pattern): int
    {
        try {
            $ast = $this->parser->parse($pattern);
        } catch (RegexException) {
            return \PHP_INT_MAX;
        }

        $markers = 0;
        NodeWalker::walk(
            $ast,
            /**
             * @param list<NodeInterface> $ancestors
             */
            static function (NodeInterface $node, array $ancestors) use (&$markers): ?TraversalAction {
                if ($node instanceof GroupNode && GroupType::Atomic === $node->type) {
                    $markers++;
                }
                if ($node instanceof QuantifierNode && QuantifierType::Possessive === $node->type) {
                    $markers++;
                }

                return null;
            },
        );

        return $markers;
    }

    /**
     * @return bool true when proven, false when disproven or unproven, a
     *              rewrite the parser refuses included: its error would
     *              name a pattern the caller never wrote
     */
    private function verifyOptimizedPatternWithAutomata(string $original, string $optimized): bool
    {
        try {
            return $this->check->verify($original, $optimized);
        } catch (ExceptionInterface) {
            return false;
        }
    }

    /**
     * The pattern as written without the flags given that set a mode a
     * pattern may leave unread, "i", "m", "s", "x" or "D": "u", "n" or "U"
     * change how the pattern itself is read. An "i" stays where the JIT of
     * the target may misread the pattern, as PCRE2 compiles a character
     * otherwise under it, one without a case included, unless no letter reads
     * it and the pattern is simplified: withoutUselessFlags() takes it out.
     */
    private function withoutFlags(string $regex, RegexNode $ast, string $unusedFlags): string
    {
        $flags = $ast->flags;
        if (str_contains($unusedFlags, 'i') && JitMisreading::mayMisread($ast->pattern, $flags, $ast->source, $this->parser->target())) {
            $unusedFlags = str_replace('i', '', $unusedFlags);
        }

        for ($i = 0, $count = \strlen($unusedFlags); $i < $count; $i++) {
            if (str_contains('imsxD', $unusedFlags[$i])) {
                $flags = str_replace($unusedFlags[$i], '', $flags);
            }
        }

        if ($flags === $ast->flags) {
            return $regex;
        }

        [$pattern, , $delimiter] = PatternParser::extractPatternAndFlags($regex, $this->parser->target());

        return $delimiter.$pattern.Delimiters::closing($delimiter).$flags;
    }

    /**
     * Whether a closing brace follows a zero, white space between: the only
     * way a repeat of no copies, "{0}", "{00}" or "{ 0 }", ends.
     */
    private static function closesABraceOnAZero(string $regex): bool
    {
        $brace = -1;
        while (false !== $brace = strpos($regex, '}', $brace + 1)) {
            $before = $brace - 1;
            while ($before >= 0 && str_contains(" \t\n\x0B\f\r", $regex[$before])) {
                $before--;
            }
            if ($before >= 0 && '0' === $regex[$before]) {
                return true;
            }
        }

        return false;
    }
}
