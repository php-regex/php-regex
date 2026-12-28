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

namespace PHPRegex\Linter;

use PHPRegex\Automata\Solver\DfaCacheInterface;
use PHPRegex\Linter\Exception\UnknownLintRuleException;
use PHPRegex\Linter\Rule\GroupIndex;
use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Linter\Rule\LintRuleInterface;
use PHPRegex\Linter\Rule\LintRuleRegistry;
use PHPRegex\Linter\Rule\PatternInfo;
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Linter\Rule\RuleId;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Linter\Rule\Support\CharClassSets;
use PHPRegex\Linter\Rule\Support\FlagScope;
use PHPRegex\Parser\AbstractNodeVisitor;
use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Analysis\GroupIndex as PcreGroups;
use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Node;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ClassSetOperationNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;

/**
 * Lints regex patterns for semantic issues like useless flags: analyze()
 * takes the tree of a pattern and returns the findings of the rules on it.
 *
 * @phpstan-import-type CapturingGroupInfo from GroupIndex
 *
 * @extends AbstractNodeVisitor<Node\NodeInterface>
 */
final class PatternLinter extends AbstractNodeVisitor
{
    /**
     * @var list<RuleViolation>
     */
    private array $issues = [];

    private string $flags = '';

    private string $delimiter = '';

    private ?string $patternValue = null;

    /**
     * The capturing groups numbered as PCRE numbers them, and the calls.
     */
    private PcreGroups $groups;

    /**
     * @var array<int, CapturingGroupInfo>
     */
    private array $capturingGroups = [];

    /**
     * @var array<string, array<int, CapturingGroupInfo>>
     */
    private array $capturingGroupsByName = [];

    private bool $skipUselessBackref = false;

    private CharSetAnalyzer $charSetAnalyzer;

    private bool $unicodeMode = false;

    private string $source = '';

    private PatternUse $use = PatternUse::Unknown;

    /**
     * Per-run context shared with the lint rules: immutable pattern facts
     * plus the mutable traversal cursor (parents, alternation branches,
     * active inline flags).
     */
    private LintContext $context;

    /**
     * @var list<LintRuleInterface<NodeInterface>>
     */
    private array $rules = [];

    /**
     * @var array<class-string<NodeInterface>, list<LintRuleInterface<NodeInterface>>>
     */
    private array $dispatchMap = [];

    /**
     * The rules a member of a class is handed to: those that do not read
     * the class.
     *
     * @var array<class-string<NodeInterface>, list<LintRuleInterface<NodeInterface>>>
     */
    private array $memberDispatchMap = [];

    /**
     * Where the rules' DFAs are kept: the process's cache when none is given.
     */
    private ?DfaCacheInterface $dfaCache = null;

    /**
     * The rules to turn on or off by id, short or in full.
     *
     * @var array<string, bool>
     */
    private array $enabledRules;

    /**
     * @param PcreTarget|null     $target the PHP, PCRE2 and locale the rules read the pattern for, as
     *                                    RegexParser::target() gives them; the running ones when null
     * @param array<string, bool> $rules  the rules to turn on or off by id, as regex.json's
     *                                    checks.lint.rules names them, without "regex.lint." or in
     *                                    full; the others keep their default
     *
     * @throws UnknownLintRuleException when the map names a rule the linter does not run
     */
    public function __construct(private readonly ?PcreTarget $target = null, array $rules = [])
    {
        $this->enabledRules = self::known($rules);
        $this->charSetAnalyzer = new CharSetAnalyzer();
        $this->groups = PcreGroups::empty();
        $this->useRules(new LintRuleRegistry());
        $this->context = $this->createContext();
    }

    /**
     * A linter running the rules of a registry other than the library's.
     *
     * @internal custom rule registries are not a public extension point
     *
     * @param array<string, bool> $rules
     */
    public static function withRegistry(LintRuleRegistry $registry, array $rules = []): self
    {
        $linter = new self();
        $linter->enabledRules = self::known($rules, $registry);
        $linter->useRules($registry);

        return $linter;
    }

    /**
     * A linter keeping the DFAs its rules' questions build in the cache
     * given, for a run that judges many patterns, and reading those
     * questions as the PHP and PCRE2 judged read them.
     *
     * @internal the DFA cache and the target of a run are the analysis service's business
     *
     * @param array<string, bool> $rules
     */
    public static function withDfaCache(DfaCacheInterface $dfaCache, ?PcreTarget $target = null, array $rules = []): self
    {
        $linter = new self($target, $rules);
        $linter->dfaCache = $dfaCache;

        return $linter;
    }

    /**
     * The findings of the rules on a pattern, read from the root of its
     * tree, as RegexParser::parse() gives it: the rules read the groups and
     * the flags of the whole pattern. $use says what the call holding the
     * pattern does with it, which a rule may read: two alternatives
     * anchored on one side each, "^<|>$", are a slip where the pattern
     * tests a subject, and strip both ends where it replaces.
     *
     * @return list<RuleViolation>
     */
    public function analyze(RegexNode $ast, PatternUse $use = PatternUse::Unknown): array
    {
        $this->use = $use;
        $ast->accept($this);

        return $this->issues;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitRegex(RegexNode $node): NodeInterface
    {
        $this->flags = $node->flags;
        $this->delimiter = $node->delimiter;
        $this->unicodeMode = $node->isUnicode();
        $this->source = $node->source ?? '';
        $this->charSetAnalyzer = CharSetAnalyzer::forRegex($node);
        $this->issues = [];
        $this->capturingGroups = [];
        $this->capturingGroupsByName = [];
        $this->skipUselessBackref = false;

        $this->patternValue = $node->pattern->accept(PatternPrinter::asWritten());

        $this->groups = PcreGroups::of($node->pattern);
        $this->collectCapturingGroupInfo($node->pattern);

        $this->context = $this->createContext($node->pattern);
        foreach ($this->rules as $rule) {
            $rule->begin($this->context);
        }

        $this->dispatch($node);
        $node->pattern->accept($this);

        foreach ($this->rules as $rule) {
            $this->append($rule->finish($this->context));
        }

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitLiteral(LiteralNode $node): NodeInterface
    {
        $this->dispatch($node);

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitComment(CommentNode $node): NodeInterface
    {
        $this->dispatch($node);

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitExtendedCharClass(ExtendedCharClassNode $node): NodeInterface
    {
        $this->dispatch($node);
        $node->expression->accept($this);

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitClassSetOperation(ClassSetOperationNode $node): NodeInterface
    {
        $this->dispatch($node);
        $node->left?->accept($this);
        $node->right->accept($this);

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitCharClass(CharClassNode $node): NodeInterface
    {
        $this->dispatch($node);
        foreach (CharClassSets::membersThatCount(CharClassSets::collectParts($node->expression), $this->context->pattern->unicodeMode) as $member) {
            $this->dispatchMember($member);
        }

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitDot(DotNode $node): NodeInterface
    {
        $this->dispatch($node);

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitAnchor(AnchorNode $node): NodeInterface
    {
        $this->dispatch($node);

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitAlternation(AlternationNode $node): NodeInterface
    {
        $this->dispatch($node);

        $this->context->pushParent($node);
        $altKey = $this->alternationKey($node);
        foreach ($node->alternatives as $index => $alt) {
            $this->context->pushAlternationBranch($altKey, $index);
            $alt->accept($this);
            $this->context->popAlternationBranch();
        }
        $this->context->popParent();

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitSequence(SequenceNode $node): NodeInterface
    {
        $this->dispatch($node);

        // A standalone (?s) changes the flags for the rest of the sequence
        // and for the alternatives after it; the group, conditional, DEFINE
        // or script run holding them restores the flags at its end.
        $this->context->pushParent($node);
        foreach ($node->children as $child) {
            $child->accept($this);
        }
        $this->context->popParent();

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitScriptRun(ScriptRunNode $node): NodeInterface
    {
        $this->dispatch($node);
        $this->visitScope($node, $this->context->activeFlags());

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitGroup(GroupNode $node): NodeInterface
    {
        $this->dispatch($node);
        $this->visitScope($node, FlagScope::flagsInside($node, $this->context->activeFlags()));

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitBackref(BackrefNode $node): NodeInterface
    {
        $this->dispatch($node);

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitSubroutine(SubroutineNode $node): NodeInterface
    {
        $this->dispatch($node);

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitQuantifier(QuantifierNode $node): NodeInterface
    {
        $this->dispatch($node);

        $this->context->pushParent($node);
        $node->node->accept($this);
        $this->context->popParent();

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitCharLiteral(CharLiteralNode $node): NodeInterface
    {
        $this->dispatch($node);

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitUnicodeProp(UnicodePropNode $node): NodeInterface
    {
        $this->dispatch($node);

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitCharType(CharTypeNode $node): NodeInterface
    {
        $this->dispatch($node);

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitConditional(ConditionalNode $node): NodeInterface
    {
        $this->dispatch($node);
        $this->visitScope($node, $this->context->activeFlags());

        return $node;
    }

    /**
     * @internal the walk analyze() runs
     */
    #[\Override]
    public function visitDefine(DefineNode $node): NodeInterface
    {
        $this->dispatch($node);
        $this->visitScope($node, $this->context->activeFlags());

        return $node;
    }

    /**
     * The rules map, each identifier of which a rules map may name or a
     * rule of the registry reports, short or in full.
     *
     * @param array<string, bool> $rules
     *
     * @throws UnknownLintRuleException
     *
     * @return array<string, bool>
     */
    private static function known(array $rules, ?LintRuleRegistry $registry = null): array
    {
        $reported = [];
        foreach ($registry?->all() ?? [] as $rule) {
            array_push($reported, ...$rule->getRuleIds());
        }

        foreach (array_keys($rules) as $id) {
            $id = (string) $id;
            if (!RuleCatalog::isConfigurable($id) && !\in_array(RuleId::full($id), $reported, true)) {
                throw new UnknownLintRuleException($id, RuleCatalog::suggestion($id));
            }
        }

        return $rules;
    }

    /**
     * Visit the children of a group, a conditional, a DEFINE or a script
     * run, the first reading $inside: a standalone "(?s)" among them holds
     * for the ones after it, up to the end of the node, where the flags
     * before it come back. A standalone "(?s)" itself sets them after it.
     */
    private function visitScope(GroupNode|ConditionalNode|DefineNode|ScriptRunNode $node, string $inside): void
    {
        $before = $this->context->activeFlags();
        $this->context->setActiveFlags($inside);
        $this->context->pushParent($node);
        foreach ($node->getChildren() as $child) {
            $child->accept($this);
        }
        $this->context->popParent();
        $this->context->setActiveFlags(FlagScope::flagsAfter($node, $before));
    }

    private function createContext(?NodeInterface $root = null): LintContext
    {
        $numbering = $this->groups->numbering();

        return new LintContext(
            new PatternInfo(
                $this->flags,
                $this->delimiter,
                $this->patternValue ?? '',
                $this->unicodeMode,
                $this->source,
                $this->use,
                $root,
            ),
            new GroupIndex(
                $numbering->maxGroupNumber,
                array_fill_keys(array_keys($numbering->namedGroups), true),
                $this->capturingGroups,
                $this->capturingGroupsByName,
                $this->skipUselessBackref,
                $this->groups->subroutineTargets(),
                $this->groups->recursesWhole(),
                $this->groups,
            ),
            $this->charSetAnalyzer,
            $this->isRuleEnabled(...),
            $this->dfaCache,
            $this->target,
        );
    }

    /**
     * Run every registered rule subscribed to this node's class.
     */
    private function dispatch(NodeInterface $node): void
    {
        foreach ($this->dispatchMap[$node::class] ?? [] as $rule) {
            $this->append($rule->check($node, $this->context));
        }
    }

    /**
     * Run the rules subscribed to a member of a class, or to an end of the
     * range it is, save those subscribed to the class as well: they read
     * its members themselves.
     */
    private function dispatchMember(NodeInterface $member): void
    {
        foreach ($this->memberDispatchMap[$member::class] ?? [] as $rule) {
            $this->append($rule->check($member, $this->context));
        }

        foreach ($member->getChildren() as $end) {
            $this->dispatchMember($end);
        }
    }

    /**
     * Keep the findings of the rules the configuration turns on: a rule
     * that reports under several identifiers runs when one of them is on.
     *
     * @param list<RuleViolation> $issues
     */
    private function append(array $issues): void
    {
        foreach ($issues as $issue) {
            if ($this->isRuleEnabled($issue->id)) {
                $this->issues[] = $issue;
            }
        }
    }

    /**
     * Whether the configuration turns the rule on.
     */
    private function isRuleEnabled(string $ruleId): bool
    {
        return RuleCatalog::enables($this->enabledRules, $ruleId);
    }

    /**
     * Each capturing group with where it stands: the branch it takes of
     * each alternation around it, and whether it always captures nothing.
     *
     * @param array<string, int> $alternation
     */
    private function collectCapturingGroupInfo(NodeInterface $node, array $alternation = []): void
    {
        if ($this->skipUselessBackref) {
            return;
        }

        if ($node instanceof GroupNode) {
            if (GroupType::BranchReset === $node->type) {
                $this->skipUselessBackref = true;

                return;
            }

            if (GroupType::Capturing === $node->type || GroupType::Named === $node->type) {
                $info = [
                    'node' => $node,
                    'start' => $node->getStartPosition(),
                    'end' => $node->getEndPosition(),
                    'alternation' => $alternation,
                    'alwaysEmpty' => $this->nodeIsAlwaysEmpty($node->child),
                ];

                // Every capturing group of the tree has its number.
                $number = $this->groups->numberOf($node);
                if (null !== $number) {
                    $this->capturingGroups[$number] = $info;
                }

                if (GroupType::Named === $node->type && null !== $node->name) {
                    $this->capturingGroupsByName[$node->name][] = $info;
                }
            }
        }

        if ($node instanceof AlternationNode) {
            $key = $this->alternationKey($node);
            foreach ($node->alternatives as $index => $alt) {
                $nextAlternation = $alternation;
                $nextAlternation[$key] = $index;
                $this->collectCapturingGroupInfo($alt, $nextAlternation);
            }

            return;
        }

        foreach ($node->getChildren() as $child) {
            $this->collectCapturingGroupInfo($child, $alternation);
        }
    }

    private function nodeIsAlwaysEmpty(NodeInterface $node): bool
    {
        [$min, $max] = $node->accept(new LengthRangeCalculator());

        return 0 === $min && 0 === $max;
    }

    private function alternationKey(AlternationNode $node): string
    {
        return (string) spl_object_id($node);
    }

    private function useRules(LintRuleRegistry $registry): void
    {
        // A rule whose every identifier is off would only find what
        // append() drops: it is not run. No rule leaves anything in the
        // context for another one to read.
        $this->rules = array_values(array_filter(
            $registry->all(),
            fn (LintRuleInterface $rule): bool => [] !== array_filter($rule->getRuleIds(), $this->isRuleEnabled(...)),
        ));
        $this->dispatchMap = $this->memberDispatchMap = [];
        foreach ($this->rules as $rule) {
            $nodeTypes = $rule->getNodeTypes();
            foreach ($nodeTypes as $nodeType) {
                $this->dispatchMap[$nodeType][] = $rule;
                if (!\in_array(CharClassNode::class, $nodeTypes, true)) {
                    $this->memberDispatchMap[$nodeType][] = $rule;
                }
            }
        }
    }
}
