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

namespace PHPRegex\Transpiler\Target\JavaScript;

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharLiteralType;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Node\VersionConditionNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\Target\AbstractTargetPrinter;
use PHPRegex\Transpiler\Target\ScriptNames;
use PHPRegex\Transpiler\Target\UnicodeProperties;
use PHPRegex\Transpiler\TranspileContext;

/**
 * Compiles PCRE AST nodes into JavaScript-compatible regex source.
 *
 * @internal
 */
final class JavaScriptPrinter extends AbstractTargetPrinter
{
    /**
     * What a class escapes under the v flag: the syntax characters, "/",
     * "-", and the reserved punctuators, every one a legal escape there.
     */
    public const CLASS_SET_META = [
        '\\' => true, ']' => true, '-' => true, '^' => true, '[' => true, '(' => true, ')' => true,
        '{' => true, '}' => true, '/' => true, '|' => true, '$' => true, '.' => true, '*' => true,
        '+' => true, '?' => true, '&' => true, '!' => true, '#' => true, '%' => true, ',' => true,
        ':' => true, ';' => true, '<' => true, '=' => true, '>' => true, '@' => true, '`' => true, '~' => true,
    ];

    private const META_CHARACTERS = [
        '\\' => true, '.' => true, '^' => true, '$' => true,
        '[' => true, ']' => true, '(' => true, ')' => true,
        '|' => true, '*' => true, '+' => true, '?' => true, '{' => true, '}' => true,
    ];

    private const CHAR_CLASS_META = [
        '\\' => true, ']' => true, '-' => true, '^' => true, '[' => true,
    ];

    private const BYTE_SPACES = '\t-\r ';

    /**
     * The one letter PCRE takes in a group name that is no identifier
     * character to JavaScript: U+2E2F VERTICAL TILDE, a pattern syntax
     * character.
     */
    private const NAME_REFUSED = [0x2E2F];

    private const SUPPORTED_CHAR_TYPES = ['d', 's', 'w', 'D', 'S', 'W'];

    private bool $inCharClass = false;

    private bool $commentWarningEmitted = false;

    /**
     * Whether the pattern reads UTF-8, by u or "(*UTF)", for the cases the
     * HTML pattern attribute spells out.
     */
    private bool $unicodeText = false;

    /**
     * Made for the first set read under "iu".
     */
    private ?CaseFolding $folding = null;

    /**
     * What splitCasesOf() says of each set, by the options in force and the
     * set as PCRE writes it.
     *
     * @var array<string, array<string, CharSet>>
     */
    private array $splitCases = [];

    /**
     * How many lookbehinds the printer stands in.
     */
    private int $lookbehinds = 0;

    /**
     * Whether a property stands in the pattern, which takes the u flag where
     * it is written as one.
     */
    private bool $holdsProperty = false;

    /**
     * @param bool $unicodeSets print for the v flag (the HTML pattern attribute): classes escape
     *                          what the v flag reserves, "\A" reads as "^", "\z" and "\Z" as "$",
     *                          and /i or "(?i)" is spelled out, each atom written with the
     *                          characters PCRE takes for it caselessly, as "[kK]"
     */
    public function __construct(
        TranspileContext $context,
        private readonly bool $allowLookbehind,
        private readonly string $delimiter,
        private readonly bool $unicodeSets = false,
    ) {
        parent::__construct($context);
    }

    #[\Override]
    public function visitRegex(RegexNode $node): string
    {
        $this->enterPattern($node);
        $this->holdsProperty = [] !== NodeFinder::findInstanceOf($node, UnicodePropNode::class);
        $pattern = $this->withLookaheads($node);
        if ($this->unicodeSets) {
            $this->unicodeText = $node->isUnicode();
        }

        $printed = $pattern->accept($this);
        $divergence = CaptureSemantics::firstDivergence($node);
        if (null !== $divergence) {
            $this->unsupported($divergence[0], $divergence[1]);
        }

        $this->warnOfAMissedStart($node);
        $this->warnOfALookbehindCutByTheJit($node);

        return $printed;
    }

    #[\Override]
    public function visitAlternation(AlternationNode $node): string
    {
        $alternatives = $node->alternatives;
        if ([] === $alternatives) {
            return '';
        }

        if ($this->inCharClass) {
            $result = $this->compileCharClassNode($alternatives[0], $alternatives[1] ?? null);
            for ($i = 1, $count = \count($alternatives); $i < $count; $i++) {
                $result .= $this->compileCharClassNode($alternatives[$i], $alternatives[$i + 1] ?? null);
            }

            return $result;
        }

        $result = $alternatives[0]->accept($this);
        for ($i = 1, $count = \count($alternatives); $i < $count; $i++) {
            $result .= '|'.$alternatives[$i]->accept($this);
        }

        return $result;
    }

    #[\Override]
    public function visitSequence(SequenceNode $node): string
    {
        $children = $node->children;
        if ([] === $children) {
            return '';
        }

        if ($this->inCharClass) {
            $result = $this->compileCharClassNode($children[0], $children[1] ?? null);
            for ($i = 1, $count = \count($children); $i < $count; $i++) {
                $result .= $this->compileCharClassNode($children[$i], $children[$i + 1] ?? null);
            }

            return $result;
        }

        return $this->printSequence($this->withWholeCharacters($children));
    }

    #[\Override]
    public function visitGroup(GroupNode $node): string
    {
        // An option set inside a group ends with it.
        $scope = $this->scope();
        if (GroupType::InlineFlags === $node->type && $this->carriesInlineFlags((string) $node->flags, $node)) {
            if (self::isBareOptionSetting($node)) {
                return '';
            }

            $child = $node->child->accept($this);
            $this->restoreScope($scope);

            return '(?:'.$child.')';
        }

        $this->refuseNonAtomic($node, 'JavaScript');
        $this->refuseAGroupName($node, 'JavaScript', self::NAME_REFUSED);
        $lookbehind = GroupType::LookbehindPositive === $node->type || GroupType::LookbehindNegative === $node->type;
        $this->lookbehinds += $lookbehind ? 1 : 0;
        $this->warnOfWhatHoldsInsideACharacter($node);
        $child = $node->child->accept($this);
        $this->lookbehinds -= $lookbehind ? 1 : 0;
        $this->restoreScope($scope);
        $name = $node->name ?? '';

        return match ($node->type) {
            GroupType::Capturing => '('.$child.')',
            GroupType::NonCapturing => '(?:'.$child.')',
            GroupType::Named => '(?<'.$name.'>'.$child.')',
            GroupType::LookaheadPositive => '(?='.$child.')',
            GroupType::LookaheadNegative => '(?!'.$child.')',
            GroupType::LookbehindPositive => $this->compileLookbehind('(?<=', $child, $node),
            GroupType::LookbehindNegative => $this->compileLookbehind('(?<!', $child, $node),
            GroupType::InlineFlags => $this->unsupported('The inline flags (?'.(string) $node->flags.') cannot be carried into JavaScript.'.(str_contains((string) $node->flags, 'i') ? ' Leave i out and write both cases where it holds, as "[aA]b" for "(?i:a)b".' : ''), $node),
            GroupType::Atomic => $this->inert->isInertAtomic($node->getStartPosition())
                ? $this->plainCommitment('(?:'.$child.')', 'the atomic group')
                : $this->unsupported('Atomic groups are not supported in JavaScript.'.$this->commitmentAdvice('"(?=(...))\1" for "(?>...)"'), $node),
            GroupType::BranchReset => $this->unsupported('Branch reset groups are not supported in JavaScript.'.self::INSTEAD_OF_A_BRANCH_RESET, $node),
            GroupType::ScanSubstring => $this->unsupported('Substring scans are not supported in JavaScript.', $node),
        };
    }

    #[\Override]
    public function visitQuantifier(QuantifierNode $node): string
    {
        $possessive = QuantifierType::Possessive === $node->type;
        if ($possessive && !$this->inert->isInertPossessive($node->getStartPosition())) {
            return $this->unsupported('Possessive quantifiers are not supported in JavaScript.'.$this->commitmentAdvice('"(?=(a+))\1" for "a++"'), $node);
        }

        $assertion = $this->repeatedAssertion($node);
        if (null !== $assertion) {
            return $assertion;
        }

        $nodeCompiled = $node->node->accept($this);

        if ($node->node instanceof SequenceNode || $node->node instanceof AlternationNode) {
            $nodeCompiled = '(?:'.$nodeCompiled.')';
        }

        if ($possessive) {
            // Nothing that follows takes back what it matched: greedy, and
            // greedy still under U, reads the same matches.
            return $this->plainCommitment($nodeCompiled.$this->normalizeQuantifier($node->quantifier), 'the possessive quantifier');
        }

        return $nodeCompiled.$this->normalizeQuantifier($node->quantifier).$this->lazySuffix($node);
    }

    #[\Override]
    public function visitLiteral(LiteralNode $node): string
    {
        if ('' === $node->value) {
            return '';
        }

        if ($node->isRaw) {
            return $node->value;
        }

        $this->refuseALoneByte($node);

        if ($this->spellsCase() && !$this->inCharClass) {
            return $this->caselessLiteral($node->value, $node);
        }

        if ($this->caseless && !$this->unicodeSets && !$this->unicode && self::holdsACasedCharacterAboveAscii($node->value)) {
            return $this->unsupported('Without u, PCRE matches a character above ASCII in its own case only under /i, where JavaScript matches its other cases too. Add u, or write the character itself without /i.', $node);
        }

        return $this->escapeString($node->value);
    }

    #[\Override]
    public function visitCharLiteral(CharLiteralNode $node): string
    {
        $codePoint = $node->codePoint;

        if (CharLiteralType::UnicodeNamed === $node->type) {
            if ($codePoint < 0) {
                return $this->unsupported('Unicode named character escape with unknown name cannot be converted.', $node);
            }

            if (1 !== LibraryPcre::match('/^\\\\N\\{[ \\t]*U\\+/', $node->originalRepresentation)) {
                return $this->unsupported('PCRE2 does not support \N{name}: write the character as \N{U+hhhh}.', $node);
            }

            $this->context->addWarning('Converted Unicode named character to code point escape.');
        }

        $this->refuseALoneByte($node);

        if (CharLiteralType::Octal === $node->type || CharLiteralType::OctalLegacy === $node->type) {
            $this->context->addWarning('Converted octal escape to hex/Unicode escape for JavaScript.');
        }

        if ($this->spellsCase() && !$this->inCharClass) {
            return $this->caselessCharacter($codePoint, $this->formatCodePoint($codePoint), $node);
        }

        return $this->formatCodePoint($codePoint);
    }

    #[\Override]
    public function visitCharType(CharTypeNode $node): string
    {
        if (!$this->inCharClass) {
            $this->warnOfASetPastAscii($node);
        }

        if ('h' === $node->value || 'v' === $node->value) {
            $this->context->addNote('Converted \\'.$node->value.' ('.('h' === $node->value ? 'horizontal' : 'vertical').' whitespace) to character class.');
            $set = $this->spaceSet($node->value);

            return $this->inCharClass ? $set : '['.$set.']';
        }

        if ('R' === $node->value) {
            return $this->lookbehinds > 0 && !$this->inert->isInertAtomic($node->getStartPosition())
                ? $this->unsupported('\R in a lookbehind is not supported in JavaScript.'.$this->commitmentAdvice(''), $node)
                : $this->lineBreak($node);
        }

        if (!\in_array($node->value, self::SUPPORTED_CHAR_TYPES, true)) {
            return $this->unsupported('Unsupported character type in JavaScript: \\'.$node->value.'.', $node);
        }

        if (!$this->unicode) {
            // JavaScript's whitespace shorthand also includes Unicode spaces.
            if ('s' === $node->value) {
                return $this->inCharClass ? self::BYTE_SPACES : '['.self::BYTE_SPACES.']';
            }

            if ('S' === $node->value) {
                return '[^'.self::BYTE_SPACES.']';
            }

            return '\\'.$node->value;
        }

        if (!$this->inCharClass && 'w' === Ascii::lower($node->value)) {
            $this->checkCasesOf($node, '['.$this->unicodeSet('w').']');
        }

        // Under u PHP compiles with UCP: the types read Unicode, JavaScript's ASCII.
        return match ($node->value) {
            'd' => '\p{Nd}',
            'D' => '\P{Nd}',
            default => $this->inCharClass && Ascii::lower($node->value) === $node->value ? $this->unicodeSet($node->value) : '['.(Ascii::lower($node->value) === $node->value ? '' : '^').$this->unicodeSet(Ascii::lower($node->value)).']',
        };
    }

    #[\Override]
    public function visitDot(DotNode $node): string
    {
        $this->warnOfASetPastAscii($node);

        // The dot leaves out "\n" alone; JavaScript's also "\r", U+2028 and U+2029.
        if (!$this->dotAll) {
            return '[^\n]';
        }

        return $this->unicodeSets || !str_contains($this->patternFlags, 's') ? '[\s\S]' : '.';
    }

    #[\Override]
    public function visitAnchor(AnchorNode $node): string
    {
        // A field value holds no line break: "^" and "$" are its ends.
        if ($this->unicodeSets) {
            return $node->value;
        }

        if ('^' === $node->value) {
            if (!$this->multiline) {
                return '^';
            }

            // A line starts after "\n" alone, and not after one that ends the subject.
            if (!$this->allowLookbehind) {
                return $this->unsupported('Lookbehind is disabled for JavaScript targets: "^" under /m needs one to find the start of a line.', $node);
            }

            return '(?:^|(?<=\n)(?!$))';
        }

        if ($this->multiline) {
            return '(?=\n|$)';
        }

        // "$" also matches before a newline that ends the subject, but under /D.
        return $this->dollarEndOnly ? '$' : '(?=\n?$)';
    }

    #[\Override]
    public function visitAssertion(AssertionNode $node): string
    {
        $this->warnOfWhatHoldsInsideACharacter($node);

        if ('b' === $node->value || 'B' === $node->value) {
            return $this->unicode ? $this->unicodeWordBoundary('b' === $node->value, $node) : '\\'.$node->value;
        }

        // A field value holds no line break: "\Z" ends it as "\z" does.
        return match ($node->value) {
            'A' => '^',
            'z' => '$',
            'Z' => $this->unicodeSets ? '$' : '(?=\n?$)',
            default => $this->unsupported('\\'.$node->value.' is not supported in JavaScript.'.self::INSTEAD_OF_THE_SEARCH_START, $node),
        };
    }

    #[\Override]
    public function visitKeep(KeepNode $node): string
    {
        return $this->unsupported('\\K is not supported in JavaScript.'.self::INSTEAD_OF_A_KEEP, $node);
    }

    #[\Override]
    public function visitCharClass(CharClassNode $node): string
    {
        $written = $this->writtenByCharacters($node);
        if (null !== $written) {
            return $written;
        }

        $wasInCharClass = $this->inCharClass;
        $this->inCharClass = true;
        $this->warnOfASetPastAscii($node);

        try {
            $composed = $this->unicodeSets || $wasInCharClass ? null : $this->composeComplements($node);
            $body = $composed ?? $node->expression->accept($this);
            // PCRE folds the letters and the ranges of a class, as
            // JavaScript does.
            if (null !== NodeFinder::findFirst($node, fn (NodeInterface $inside): bool => $inside instanceof UnicodePropNode || ($this->unicode && ($inside instanceof PosixClassNode || $inside instanceof CharTypeNode)))) {
                $this->checkCasesOf($node);
            }

            if (null !== $composed) {
                return $composed;
            }

            return $this->spellsCase() && !$wasInCharClass ? $this->caselessClass($body, $node) : '['.($node->isNegated ? '^' : '').$body.']';
        } finally {
            $this->inCharClass = $wasInCharClass;
        }
    }

    #[\Override]
    public function visitRange(RangeNode $node): string
    {
        return $node->start->accept($this).'-'.$node->end->accept($this);
    }

    #[\Override]
    public function visitBackref(BackrefNode $node): string
    {
        if ($this->spellsCase()) {
            return $this->unsupported('A backreference under /i cannot be carried into the HTML pattern attribute: it would match its group\'s text in one case only.', $node);
        }

        return $this->normalizeBackreference($this->absoluteReference($node), $node->getStartPosition());
    }

    #[\Override]
    public function visitControlChar(ControlCharNode $node): string
    {
        // JavaScript takes a letter after "\c"; "\c?" is DEL, "\c\" is 0x1C.
        return Ascii::isAlpha($node->char) ? '\\c'.$node->char : $this->formatCodePoint($node->codePoint);
    }

    #[\Override]
    public function visitScriptRun(ScriptRunNode $node): string
    {
        return $this->unsupported('Script run annotations are not supported in JavaScript.', $node);
    }

    #[\Override]
    public function visitVersionCondition(VersionConditionNode $node): string
    {
        return $this->unsupported('Version conditions are not supported in JavaScript.', $node);
    }

    #[\Override]
    public function visitUnicodeProp(UnicodePropNode $node): string
    {
        $written = $this->inCharClass ? null : $this->writtenByCharacters($node);
        if (null !== $written) {
            return $written;
        }

        // A class that holds a property has had the warning already.
        $this->warnOfASetPastAscii($node);

        $prop = $node->hasBraces ? trim($node->prop, '{}') : $node->prop;
        $isNegated = str_starts_with($prop, '^');
        $prop = ltrim($prop, '^');

        if ('' === $prop) {
            return $this->unsupported('Empty Unicode property is not supported in JavaScript.', $node);
        }

        $this->context->requireFlag('u', 'Added /u for Unicode property escapes.');
        $prop = $this->javaScriptProperty($prop, $node);
        if (!$this->unicodeSets) {
            $this->refuseACaseProperty($prop, 'JavaScript', $node);
        }

        if (!$this->inCharClass) {
            $this->checkCasesOf($node);
        }

        $printed = $isNegated ? '\\P{'.$prop.'}' : '\\p{'.$prop.'}';

        return $this->spellsCase() && !$this->inCharClass ? $this->caselessAtom($printed, $this->textOf($node), $node) : $printed;
    }

    #[\Override]
    public function visitPosixClass(PosixClassNode $node): string
    {
        $set = $this->posixSet($node);

        // Only the v flag reads a class inside a class: composeComplements()
        // takes "[:^alpha:]" out of the class without it.
        return str_starts_with($node->class, '^') ? '[^'.$set.']' : $set;
    }

    #[\Override]
    public function visitComment(CommentNode $node): string
    {
        // A comment matches nothing, under /x, an inline (?x) or written
        // "(?#...)": the tree already holds what it stood between.
        if (!$this->commentWarningEmitted) {
            $this->commentWarningEmitted = true;
            $this->context->addNote('Dropped comments during transpilation.');
        }

        return '';
    }

    #[\Override]
    public function visitConditional(ConditionalNode $node): string
    {
        return $this->unsupported('Conditional subpatterns are not supported in JavaScript.'.($node->condition instanceof GroupNode ? self::INSTEAD_OF_A_CONDITION_ON_AN_ASSERTION : self::INSTEAD_OF_A_CONDITION), $node);
    }

    #[\Override]
    public function visitSubroutine(SubroutineNode $node): string
    {
        return $this->refuseACall($node, 'JavaScript');
    }

    #[\Override]
    public function visitPcreVerb(PcreVerbNode $node): string
    {
        return $this->unsupported('PCRE verbs are not supported in JavaScript.', $node);
    }

    #[\Override]
    public function visitDefine(DefineNode $node): string
    {
        return $this->unsupported('DEFINE subpatterns are not supported in JavaScript.'.self::INSTEAD_OF_A_DEFINITION, $node);
    }

    #[\Override]
    public function visitLimitMatch(LimitMatchNode $node): string
    {
        return $this->unsupported('LIMIT_MATCH is not supported in JavaScript.', $node);
    }

    #[\Override]
    public function visitCallout(CalloutNode $node): string
    {
        return $this->unsupported('Callouts are not supported in JavaScript.', $node);
    }

    /**
     * The pattern attribute, printed for the v flag, accepts a value or not.
     */
    #[\Override]
    protected function answersOnly(): bool
    {
        return $this->unicodeSets;
    }

    /**
     * JavaScript does without a flag; under u and v it reads whole
     * characters.
     */
    #[\Override]
    protected function readsUtf16Units(): bool
    {
        return !$this->unicodeSets && ($this->isWrittenByCharacters() || !$this->holdsProperty);
    }

    private function compileLookbehind(string $prefix, string $child, GroupNode $node): string
    {
        if (!$this->allowLookbehind) {
            return $this->unsupported('Lookbehind is disabled for JavaScript targets.', $node);
        }

        return $prefix.$child.')';
    }

    /**
     * What to write for a commitment that no lookahead alone holds, or why
     * nothing is written for one in a lookbehind.
     */
    private function commitmentAdvice(string $form): string
    {
        return $this->lookbehinds > 0
            ? ' In a lookbehind PCRE2 matches one differently with its JIT and without it: write the lengths out, as "(?<=aa|a)" for "(?<=a{1,2}+)".'
            : ' Write '.$form.', where \1 names the group this adds: the groups after it move by one.';
    }

    /**
     * Whether /i is spelled out, each atom written with its cases: in the
     * HTML pattern attribute, which takes no flag.
     */
    private function spellsCase(): bool
    {
        return $this->unicodeSets && $this->caseless;
    }

    /**
     * Applies an inline "(?flags)" the target can carry, and says whether it
     * can. JavaScript carries "m" and "s", which the printer applies to "^",
     * "$" and the dot, "x", which the parser has applied, and "U", swapping
     * greedy and lazy; "i" only where it changes nothing. The HTML
     * attribute also takes "i" spelled out. Under JavaScript any other
     * letter is left to the group's refusal.
     */
    private function carriesInlineFlags(string $flags, GroupNode $node): bool
    {
        $caseless = $this->caseless;
        if (!$this->applyInlineFlags($flags, 'imsxU')) {
            if (!$this->unicodeSets) {
                return false;
            }

            throw new TranspileException('The HTML pattern attribute cannot carry the inline flags (?'.$flags.').', $node->getStartPosition(), $this->context->snippetSource());
        }

        return $this->unicodeSets || $caseless === $this->caseless;
    }

    /**
     * What "\s" or "\w" matches under u, written for a class: "\w" takes
     * the combining marks and the connector punctuation from PCRE2 10.43,
     * as the PCRE2 the pattern is read for says.
     */
    private function unicodeSet(string $type): string
    {
        if ('s' === $type) {
            return self::UNICODE_SPACES;
        }

        return $this->context->wordTakesMarks() ? '\p{L}\p{N}_\p{Mn}\p{Pc}' : '\p{L}\p{N}_';
    }

    /**
     * A class, or a property, written by the characters classOfBytes() says
     * it takes; null where it says nothing of it.
     *
     * @throws TranspileException where JavaScript would fold a letter PCRE takes in one case
     */
    private function writtenByCharacters(CharClassNode|UnicodePropNode $node): ?string
    {
        $set = $this->classOfBytes($node);
        if (null === $set) {
            return null;
        }

        if ($this->caseless && !$this->unicodeSets) {
            foreach (range(0x41, 0x5A) as $letter) {
                if ($set->contains($letter) !== $set->contains($letter + 0x20)) {
                    return $this->unsupported('Under /i JavaScript folds the case of what "'.$this->textOf($node).'" holds, where PCRE does not: leave out i, and write both cases where they matter.', $node);
                }
            }
        }

        // The v flag reads a character of two units as one; without a flag
        // each unit is read on its own, and the class takes both.
        return '['.$this->classSet($this->unicodeSets ? $set : $set->intersect(CharSet::range(0x00, 0xFFFF))).']';
    }

    /**
     * What a POSIX class names, "^" left out, written for a class. Under
     * "iu" "[:lower:]" keeps its case in every release of PCRE2, unlike
     * "\p{Ll}": what JavaScript folds of it is checkCasesOf()'s to say.
     */
    private function posixSet(PosixClassNode $node): string
    {
        $this->context->addNote('Converted [:'.$node->class.':] to character class.');
        $set = '';
        foreach ($this->posixMembers($node, 'JavaScript') as $member) {
            $set .= \is_string($member) ? '\p{'.$member.'}' : $this->classSet(CharSet::fromRanges([$member]));
        }

        return $set;
    }

    /**
     * "\b" or "\B" under u, a word character read as PCRE reads it with UCP:
     * the boundary looks behind, which a target without lookbehind lacks.
     */
    private function unicodeWordBoundary(bool $boundary, AssertionNode $node): string
    {
        if (!$this->allowLookbehind) {
            return $this->unsupported('Lookbehind is disabled for JavaScript targets: \\'.$node->value.' under u needs one to read a Unicode word boundary.', $node);
        }

        $word = '['.$this->unicodeSet('w').']';
        $this->checkCasesOf($node, $word);

        return $boundary
            ? '(?:(?<='.$word.')(?!'.$word.')|(?<!'.$word.')(?='.$word.'))'
            : '(?:(?<='.$word.')(?='.$word.')|(?<!'.$word.')(?!'.$word.'))';
    }

    /**
     * A class holding "\S", a negated POSIX class, or "\W" under u, whose
     * set JavaScript only writes as a negated class of its own, or null for
     * any other class.
     */
    private function composeComplements(CharClassNode $node): ?string
    {
        $members = $node->expression instanceof AlternationNode ? $node->expression->alternatives : [$node->expression];
        $kept = [];
        $complements = [];
        foreach ($members as $member) {
            if ($member instanceof PosixClassNode && str_starts_with($member->class, '^')) {
                $complements[] = $this->posixSet($member);
            } elseif ($member instanceof CharTypeNode && \in_array($member->value, $this->unicode ? ['S', 'W'] : ['S'], true)) {
                $complements[] = $this->unicode ? $this->unicodeSet(Ascii::lower($member->value)) : self::BYTE_SPACES;
            } else {
                $kept[] = $member;
            }
        }

        if ([] === $complements) {
            return null;
        }

        $written = '';
        foreach ($kept as $index => $member) {
            $written .= $this->compileCharClassNode($member, $kept[$index + 1] ?? null);
        }

        return self::composedClass($written, $complements, $node->isNegated);
    }

    /**
     * Whether the text holds a character above ASCII that has another case.
     */
    private static function holdsACasedCharacterAboveAscii(string $text): bool
    {
        foreach (mb_str_split($text, 1, 'UTF-8') as $character) {
            if (\strlen($character) > 1 && (mb_strtolower($character, 'UTF-8') !== $character || mb_strtoupper($character, 'UTF-8') !== $character)) {
                return true;
            }
        }

        return false;
    }

    private function escapeString(string $value): string
    {
        $meta = $this->inCharClass ? ($this->unicodeSets ? self::CLASS_SET_META : self::CHAR_CLASS_META) : self::META_CHARACTERS;
        $needsEscape = false;

        $len = \strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $char = $value[$i];
            $ord = \ord($char);
            if (
                $char === $this->delimiter
                || isset($meta[$char])
                || $ord < 32
                || 127 === $ord
            ) {
                $needsEscape = true;

                break;
            }
        }

        if (!$needsEscape) {
            return $value;
        }

        $result = '';
        for ($i = 0; $i < $len; $i++) {
            $char = $value[$i];
            $ord = \ord($char);
            if ($char === $this->delimiter || isset($meta[$char])) {
                $result .= '\\'.$char;
            } elseif ($ord < 32 || 127 === $ord) {
                $result .= match ($ord) {
                    8 => $this->inCharClass ? '\\b' : '\\x08',
                    9 => '\\t',
                    10 => '\\n',
                    13 => '\\r',
                    12 => '\\f',
                    27 => '\\x1B',
                    default => '\\x'.Ascii::upper(str_pad(dechex($ord), 2, '0', \STR_PAD_LEFT)),
                };
            } else {
                $result .= $char;
            }
        }

        return $result;
    }

    private function compileCharClassNode(NodeInterface $node, ?NodeInterface $next): string
    {
        if ($node instanceof LiteralNode && '[' === $node->value) {
            // The v flag reads a bare "[" in a class as a nested class.
            return $this->unicodeSets || $this->shouldEscapeCharClassOpen($next) ? '\\[' : '[';
        }

        if ($node instanceof RangeNode) {
            $start = $node->start;
            // Under the v flag the bracket is escaped as anywhere in a class.
            $startCompiled = $start instanceof LiteralNode && '[' === $start->value && !$this->unicodeSets
                ? '['
                : $start->accept($this);

            return $startCompiled.'-'.$node->end->accept($this);
        }

        return $node->accept($this);
    }

    private function shouldEscapeCharClassOpen(?NodeInterface $next): bool
    {
        if (!$next instanceof LiteralNode) {
            return false;
        }

        return \in_array($next->value, [':', '.', '='], true);
    }

    private function formatCodePoint(int $codePoint): string
    {
        if ($codePoint <= 0xFF) {
            return '\\x'.Ascii::upper(str_pad(dechex($codePoint), 2, '0', \STR_PAD_LEFT));
        }

        if ($codePoint <= 0xFFFF) {
            return '\\u'.Ascii::upper(str_pad(dechex($codePoint), 4, '0', \STR_PAD_LEFT));
        }

        $this->context->requireFlag('u', 'Added /u for Unicode code point escapes.');

        return '\\u{'.Ascii::upper(dechex($codePoint)).'}';
    }

    private function normalizeBackreference(string $ref, int $position): string
    {
        if (
            LibraryPcre::match('/^\\\\g([+-]\\d+)$/', $ref, $matches)
            || LibraryPcre::match('/^\\\\g\\{([+-]\\d+)\\}$/', $ref, $matches)
        ) {
            throw new TranspileException(
                'Relative backreferences are not supported in JavaScript: '.$matches[0].'.',
                $position,
                $this->context->snippetSource(),
            );
        }

        // "\g{01}" names group 1, where JavaScript reads "\01" as an octal escape.
        if (LibraryPcre::match('/^\\\\g\\{?0*+([0-9]+)\\}?$/', $ref, $matches)) {
            return '\\'.$matches[1];
        }

        // The parser has read the name: a letter of any script is one.
        if (LibraryPcre::match('/^\\\\k\\{([^}]++)\\}$/', $ref, $matches)
            || LibraryPcre::match("/^\\\\k'([^']++)'$/", $ref, $matches)
        ) {
            return '\\k<'.$matches[1].'>';
        }

        if (LibraryPcre::match('/^\\\\k<[^>]++>$/', $ref)) {
            return $ref;
        }

        if (LibraryPcre::match('/^\\\\[1-9]\\d*$/', $ref)) {
            return $ref;
        }

        throw new TranspileException(
            'Unsupported backreference syntax for JavaScript: '.$ref.'.',
            $position,
            $this->context->snippetSource(),
        );
    }

    /**
     * A property as JavaScript names it. PCRE2 reads a bare script name as
     * its Script_Extensions (its Script before 10.40), "sc:" as its Script, and a name loosely;
     * JavaScript wants "Script_Extensions=Han" or "Script=Han", spelled as
     * Unicode does. Common and Inherited are their Script either way in
     * PCRE2. A general category or a binary property takes its JavaScript
     * spelling; PCRE's own properties, as "Xan", have none.
     */
    private function javaScriptProperty(string $prop, UnicodePropNode $node): string
    {
        $separator = strcspn($prop, ':=');
        if ($separator === \strlen($prop)) {
            $property = UnicodeProperties::unicodeName($prop);
            if ('Bidi_Mirrored' === $property) {
                return $this->unsupported('PCRE2 reads \p{Bidi_Mirrored} as the characters that have a mirror image, and JavaScript as all that are mirrored, "∑" among them: write the characters to match.', $node);
            }

            if (null !== $property) {
                return $property;
            }

            $script = ScriptNames::unicodeName($prop);

            return null === $script ? $this->unsupported('Unsupported Unicode property in JavaScript: '.$prop.'.', $node) : self::scriptProperty($script, !$this->context->scriptsAlone());
        }

        $name = ScriptNames::looseKey(substr($prop, 0, $separator));
        $value = substr($prop, $separator + 1);
        $extensions = \in_array($name, ['scx', 'scriptextensions'], true);
        if (!$extensions && !\in_array($name, ['sc', 'script'], true)) {
            // PCRE2 also reads "bc:" and "bidiclass:", and nothing else.
            return $this->unsupported(\in_array($name, ['bc', 'bidiclass'], true) ? 'Bidi_Class properties are not supported in JavaScript.' : 'Unsupported Unicode property in JavaScript: '.$prop.'.', $node);
        }

        $script = ScriptNames::unicodeName($value);
        if (null === $script) {
            return $this->unsupported('The script '.$value.' has no JavaScript name.', $node);
        }

        return self::scriptProperty($script, $extensions);
    }

    private static function scriptProperty(string $script, bool $extensions): string
    {
        return ($extensions && !\in_array($script, ['Common', 'Inherited'], true) ? 'Script_Extensions=' : 'Script=').$script;
    }

    /**
     * A caseless literal, each character that PCRE takes in more than one
     * case written as a class of them: "ab" under /i is "[aA][bB]". Without
     * /u only an ASCII letter has a pair.
     */
    private function caselessLiteral(string $value, LiteralNode $node): string
    {
        $codePoints = Utf8::decode($value, $this->unicodeText) ?? [];
        $result = '';
        $run = '';
        $spelled = false;
        foreach ($codePoints as $codePoint) {
            $character = Utf8::character($codePoint, $this->unicodeText);
            $partners = $this->unicodeText || $codePoint < 0x80 ? $this->partners($codePoint, $node) : CharSet::empty();
            if ($partners->isEmpty()) {
                $run .= $character;

                continue;
            }

            $result .= ('' === $run ? '' : $this->escapeString($run)).'['.$this->classCharacter($codePoint, $character).$this->classSet($partners).']';
            $run = '';
            $spelled = true;
        }

        if (!$spelled) {
            return $this->escapeString($value);
        }

        $this->noteCaselessSpelled();

        return $result.('' === $run ? '' : $this->escapeString($run));
    }

    private function caselessCharacter(int $codePoint, string $printed, NodeInterface $node): string
    {
        $partners = $this->partners($codePoint, $node);
        if ($partners->isEmpty()) {
            return $printed;
        }

        $this->noteCaselessSpelled();

        return '['.$printed.$this->classSet($partners).']';
    }

    /**
     * The characters PCRE takes for the code point under /i besides itself.
     */
    private function partners(int $codePoint, NodeInterface $node): CharSet
    {
        return $this->caselessSets(\sprintf('\\x{%X}', $codePoint), $node)[1]->subtract(CharSet::single($codePoint));
    }

    /**
     * A caseless property, "\p{Lu}": what PCRE takes under /i and not
     * without it joins it in a class, and what it no longer takes is
     * subtracted. Since PCRE2 10.45 "\p{Lu}" under /i takes every cased
     * letter, "\P{Lu}" none. "\d", "\s", "\w" and the like never change
     * under /i and are printed as they are.
     */
    private function caselessAtom(string $printed, string $atom, NodeInterface $node): string
    {
        [$sensitive, $caseless] = $this->caselessSets($atom, $node);
        if ($caseless->key() === $sensitive->key()) {
            return $printed;
        }

        $this->noteCaselessSpelled();

        $added = $caseless->subtract($sensitive);

        return $this->subtracted($added->isEmpty() ? $printed : '['.$printed.$this->classSet($added).']', $sensitive->subtract($caseless));
    }

    /**
     * A caseless class: what PCRE takes under /i and not without it joins
     * the class, or, for a negated class, what it no longer takes joins the
     * characters it excludes. "[a-z]" under /i is "[a-zA-Z]", "[^a-z]" is
     * "[^a-zA-Z]". A class that also loses characters, as "[\P{Lu}k]" does
     * since PCRE2 10.45, has them subtracted, a v class operation.
     */
    private function caselessClass(string $body, CharClassNode $node): string
    {
        $negation = $node->isNegated ? '^' : '';
        [$sensitive, $caseless] = $this->caselessSets($this->textOf($node), $node);
        if ($caseless->key() === $sensitive->key()) {
            return '['.$negation.$body.']';
        }

        $this->noteCaselessSpelled();
        $added = $caseless->subtract($sensitive);
        $removed = $sensitive->subtract($caseless);
        if (!$node->isNegated) {
            return $this->subtracted('['.$body.$this->classSet($added).']', $removed);
        }

        if ($added->isEmpty()) {
            return '[^'.$body.$this->classSet($removed).']';
        }

        return $this->subtracted('[[^'.$body.']'.$this->classSet($added).']', $removed);
    }

    /**
     * A class with the characters of the set taken out, "[A--[B]]".
     */
    private function subtracted(string $class, CharSet $removed): string
    {
        return $removed->isEmpty() ? $class : '['.$class.'--['.$this->classSet($removed).']]';
    }

    /**
     * What the atom matches without /i and with it, as the PCRE2 the
     * pattern is read for says.
     *
     * @return array{CharSet, CharSet}
     */
    private function caselessSets(string $atom, NodeInterface $node): array
    {
        $sensitive = $this->charactersOf($atom, '', $this->unicodeText, $this->unicode);
        $caseless = $this->charactersOf($atom, 'i', $this->unicodeText, $this->unicode);

        return null === $sensitive || null === $caseless ? $this->cannotTell($atom, $node) : [$sensitive, $caseless];
    }

    /**
     * @throws TranspileException
     */
    private function cannotTell(string $atom, NodeInterface $node): never
    {
        throw new TranspileException('PCRE cannot tell which characters '.$atom.' matches under /i.', $node->getStartPosition(), $this->context->snippetSource());
    }

    /**
     * The characters of a set, written inside a class: ranges joined by
     * "-", a letter, a digit or "_" as itself, any other as an escape, so a
     * Kelvin sign reads "\u212A".
     */
    private function classSet(CharSet $set): string
    {
        $written = '';
        foreach ($set->ranges as [$from, $to]) {
            $written .= $this->classCharacter($from);
            if ($to > $from) {
                $written .= ($to > $from + 1 ? '-' : '').$this->classCharacter($to);
            }
        }

        return $written;
    }

    /**
     * One character inside a class: past ASCII as the given text, where
     * there is one.
     */
    private function classCharacter(int $codePoint, ?string $asWritten = null): string
    {
        if ($codePoint < 0x80 && ('_' === \chr($codePoint) || Ascii::isAlnum(\chr($codePoint)))) {
            return \chr($codePoint);
        }

        return $codePoint > 0x7F && null !== $asWritten ? $asWritten : $this->formatCodePoint($codePoint);
    }

    private function noteCaselessSpelled(): void
    {
        $this->context->addNote('Spelled /i out: each letter is written with every case it matches, as [aA].');
    }

    /**
     * The characters JavaScript would add to a set, or take out of it, under
     * "iu": read once for each set the pattern writes, however often it
     * writes it.
     */
    private function splitCasesOf(string $atom, NodeInterface $node): CharSet
    {
        $options = $this->extendedMore ? 'ixx' : 'i';
        if (!isset($this->splitCases[$options][$atom])) {
            // The characters the table itself lacks: those of the running
            // engine, whatever release the pattern is read for.
            $this->folding ??= new CaseFolding(ClassSetProvider::query('\p{Cn}', true, '') ?? CharSet::empty());
            $this->splitCases[$options][$atom] = $this->folding->splitBy($this->charactersOf($atom, $options, true) ?? $this->cannotTell($atom, $node));
        }

        return $this->splitCases[$options][$atom];
    }

    /**
     * Refuses a set that holds one case of an ASCII letter and leaves out
     * another, and warns of one that does so past ASCII: under "iu"
     * JavaScript folds what a property holds, "\p{Uppercase}" taking "a",
     * where PCRE folds a letter and a range alone.
     *
     * @param string|null $set the set as PCRE writes it, where that is not
     *                         what the node writes
     *
     * @throws TranspileException
     */
    private function checkCasesOf(NodeInterface $node, ?string $set = null): void
    {
        if (!$this->caseless || $this->unicodeSets) {
            return;
        }

        $written = $this->textOf($node);
        $split = $this->splitCasesOf($set ?? $written, $node);
        if (!$split->intersect(CharSet::fromRanges([[0x41, 0x5A], [0x61, 0x7A]]))->isEmpty()) {
            $this->unsupported('Under /i and u JavaScript folds the case of what "'.$written.'" holds, where PCRE does not: leave out i, and write both cases where they matter.', $node);
        }

        // Without u the set has its warning past ASCII already.
        if (!$this->unicode || $split->isEmpty()) {
            return;
        }

        $characters = [];
        foreach ($split->ranges as [$from, $to]) {
            array_push($characters, ...range($from, $to));
        }

        $named = array_map(static fn (int $character): string => \sprintf('U+%04X', $character), \array_slice($characters, 0, 4));
        if (\count($characters) > 4) {
            $named[] = (\count($characters) - 4).' more';
        }

        $this->context->addWarning('Under /i and u JavaScript folds the case of what "'.$written.'" holds, where PCRE does not: the two may differ on a subject that holds one of '.implode(', ', \array_slice($named, 0, -1)).' and '.implode('', \array_slice($named, -1)).'.');
    }
}
