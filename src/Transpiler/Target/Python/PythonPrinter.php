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

namespace PHPRegex\Transpiler\Target\Python;

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Hir\CharSet;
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
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\PropertyNameTables;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\Target\AbstractTargetPrinter;
use PHPRegex\Transpiler\Target\ScriptNames;
use PHPRegex\Transpiler\Target\UnicodeProperties;

/**
 * Compiles PCRE AST nodes into Python 're' compatible regex source.
 *
 * @internal
 */
final class PythonPrinter extends AbstractTargetPrinter
{
    private const META_CHARACTERS = [
        '\\' => true, '.' => true, '^' => true, '$' => true,
        '[' => true, ']' => true, '(' => true, ')' => true,
        '|' => true, '*' => true, '+' => true, '?' => true, '{' => true, '}' => true,
    ];

    /**
     * What a class escapes: its own syntax, and the characters Python
     * warns of doubled in a class ("&&", "||", "~~"), which a later re may
     * read as set operations.
     */
    private const CHAR_CLASS_META = [
        '\\' => true, ']' => true, '-' => true, '^' => true, '[' => true, '&' => true, '|' => true, '~' => true,
    ];

    private const SUPPORTED_CHAR_TYPES = ['d', 's', 'w', 'D', 'S', 'W'];

    /**
     * The most ranges written for a property: a script or a few together
     * take less, a kilobyte or so, and the letters over 600.
     */
    private const MAX_LISTED_RANGES = 100;

    /**
     * The letters PCRE takes in a group name that re.compile() refuses
     * there, as str.isidentifier() does: those NFKC turns into something
     * else, and U+2E2F VERTICAL TILDE, a pattern syntax character.
     */
    private const NAME_REFUSED = [0x037A, 0x2E2F, 0xFC5E, 0xFC5F, 0xFC60, 0xFC61, 0xFC62, 0xFC63, 0xFDFA, 0xFDFB, 0xFE70, 0xFE72, 0xFE74, 0xFE76, 0xFE78, 0xFE7A, 0xFE7C, 0xFE7E];

    /**
     * The letters re.compile() takes in a group name after another
     * character, never first.
     */
    private const NAME_REFUSED_FIRST = [0x0E33, 0x0EB3, 0xFF9E, 0xFF9F];

    private bool $inCharClass = false;

    private int $groupCount = 0;

    /**
     * How many lookbehinds the printer stands in.
     */
    private int $lookbehinds = 0;

    /**
     * How many groups had opened where the outermost lookbehind begins.
     */
    private int $groupsBeforeLookbehind = 0;

    private string $source = '';

    /**
     * @var array<int, true> the groups whose closing parenthesis has been printed
     */
    private array $closed = [];

    /**
     * @var array<string, int>
     */
    private array $names = [];

    #[\Override]
    public function visitRegex(RegexNode $node): string
    {
        $this->enterPattern($node);
        $this->source = $node->source ?? '';

        $printed = $this->printFromTheStart($this->atomic() ? $node->pattern : $this->withLookaheads($node));
        $this->warnOfAMissedStart($node);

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
            $result = $alternatives[0]->accept($this);
            for ($i = 1, $count = \count($alternatives); $i < $count; $i++) {
                $result .= $alternatives[$i]->accept($this);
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
        return $this->printSequence($this->withWholeCharacters($node->children));
    }

    #[\Override]
    public function visitGroup(GroupNode $node): string
    {
        // An option set inside a group ends with it.
        $scope = $this->scope();
        if (GroupType::InlineFlags === $node->type) {
            if (!$this->applyInlineFlags((string) $node->flags, 'imsxU', true)) {
                return $this->unsupported('The inline flags (?'.(string) $node->flags.') cannot be carried into Python re.', $node);
            }

            if (self::isBareOptionSetting($node)) {
                return '';
            }

            $child = $node->child->accept($this);
            $this->restoreScope($scope);

            return '(?:'.$child.')';
        }

        $this->refuseNonAtomic($node, 'Python re');
        $this->refuseAGroupName($node, 'Python re', self::NAME_REFUSED, self::NAME_REFUSED_FIRST);
        $inert = !$this->atomic() && $this->inert->isInertAtomic($node->getStartPosition());
        if (GroupType::Atomic === $node->type && !$this->atomic() && !$inert) {
            return $this->unsupported('Atomic groups are not supported in Python re before 3.11.'.$this->commitmentAdvice('"(?=(...))\1" for "(?>...)"'), $node);
        }

        $number = null;
        if (GroupType::Capturing === $node->type || GroupType::Named === $node->type) {
            $number = ++$this->groupCount;
            if (null !== $node->name) {
                // Two groups share a name only under (?J), which is refused.
                $this->names[$node->name] = $number;
            }
        }

        $lookbehind = GroupType::LookbehindPositive === $node->type || GroupType::LookbehindNegative === $node->type;
        if ($lookbehind && 0 === $this->lookbehinds) {
            $this->groupsBeforeLookbehind = $this->groupCount;
        }

        $this->lookbehinds += $lookbehind ? 1 : 0;

        try {
            // The body first, whose own refusals say more than its length.
            if ($lookbehind && $node->child instanceof AlternationNode) {
                $split = $this->splitLookbehind($node, $node->child, $scope);
                $this->refuseAVariableLookbehind($node);
                $this->warnOfWhatHoldsInsideACharacter($node);

                return $split;
            }

            $child = $node->child->accept($this);
            if ($lookbehind) {
                $this->refuseAVariableLookbehind($node);
            }
        } finally {
            $this->lookbehinds -= $lookbehind ? 1 : 0;
        }

        $this->restoreScope($scope);
        $this->warnOfWhatHoldsInsideACharacter($node);
        if (null !== $number) {
            $this->closed[$number] = true;
        }

        $name = $node->name ?? '';

        return match ($node->type) {
            GroupType::Capturing => '('.$child.')',
            GroupType::Named => '(?P<'.$name.'>'.$child.')',
            GroupType::LookaheadPositive => '(?='.$child.')',
            GroupType::LookaheadNegative => '(?!'.$child.')',
            GroupType::LookbehindPositive => '(?<='.$child.')',
            GroupType::LookbehindNegative => '(?<!'.$child.')',
            GroupType::Atomic => $inert ? $this->plainCommitment('(?:'.$child.')', 'the atomic group') : '(?>'.$child.')',
            GroupType::BranchReset => $this->unsupported('Branch reset groups are not supported in Python re.'.self::INSTEAD_OF_A_BRANCH_RESET, $node),
            GroupType::ScanSubstring => $this->unsupported('Substring scans are not supported in Python re.', $node),
            default => '(?:'.$child.')',
        };
    }

    #[\Override]
    public function visitQuantifier(QuantifierNode $node): string
    {
        $possessive = QuantifierType::Possessive === $node->type;
        if ($possessive && !$this->atomic() && !$this->inert->isInertPossessive($node->getStartPosition())) {
            return $this->unsupported('Possessive quantifiers are not supported in Python re before 3.11.'.$this->commitmentAdvice('"(?=(a+))\1" for "a++"'), $node);
        }

        $assertion = $this->repeatedAssertion($node);
        if (null !== $assertion) {
            return $assertion;
        }

        $nodeCompiled = $node->node->accept($this);

        if ($node->node instanceof SequenceNode || $node->node instanceof AlternationNode) {
            $nodeCompiled = '(?:'.$nodeCompiled.')';
        }

        $repeated = $nodeCompiled.$this->normalizeQuantifier($node->quantifier);
        if (!$possessive) {
            return $repeated.$this->lazySuffix($node);
        }

        if (!$this->atomic()) {
            return $this->plainCommitment($repeated, 'the possessive quantifier');
        }

        // /U leaves a possessive quantifier alone. It is the atomic group
        // around the greedy repetition to PCRE, and is written so where
        // Python's own goes wrong: before 3.11.5 one inside another runs
        // past its end, and from 3.11 to 3.12.7 and in 3.13.0 one over a
        // group loses what an earlier repetition captured ("(?:(a)|b)*+c"
        // on "abc" gives group 1 the span (1, 1)). In every version it
        // never goes back into a copy to reach the least it repeats:
        // "(?:a|ab){2}+" finds nothing in "aba".
        $goesBack = ($node->bounds->min ?? 0) > 1 && ($node->node instanceof GroupNode || $node->node instanceof ConditionalNode);
        $native = version_compare((string) $this->context->options->pythonVersion, '3.11.5', '>=') && !$goesBack && !self::holdsCapture($node->node);

        return $native ? $repeated.'+' : '(?>'.$repeated.')';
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
        if ($this->inCharClass) {
            return $this->escapeString($node->value);
        }

        if (!$this->caseless || !$this->unicode || 1 !== LibraryPcre::match('/[Iiİı]/u', $node->value)) {
            return $this->caseScoped($this->escapeString($node->value));
        }

        $written = '';
        $run = '';
        foreach (mb_str_split($node->value, 1, 'UTF-8') as $character) {
            if (!\in_array($character, ['I', 'i', 'İ', 'ı'], true)) {
                $run .= $character;

                continue;
            }

            $written .= ('' === $run ? '' : $this->caseScoped($this->escapeString($run))).$this->foldedLikePcre($this->escapeString($character), \sprintf('\x{%X}', mb_ord($character, 'UTF-8')), $node);
            $run = '';
        }

        return $written.('' === $run ? '' : $this->caseScoped($this->escapeString($run)));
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

        if ($this->inCharClass) {
            return $this->formatCodePoint($codePoint);
        }

        return $this->foldedLikePcre($this->formatCodePoint($codePoint), \sprintf('\x{%X}', $codePoint), $node);
    }

    #[\Override]
    public function visitCharType(CharTypeNode $node): string
    {
        if (!$this->inCharClass) {
            $this->warnOfASetPastAscii($node);
        }

        if ('h' === $node->value || 'v' === $node->value) {
            $this->context->addNote('Converted \\'.$node->value.' to character class.');
            $set = $this->spaceSet($node->value);

            return $this->inCharClass ? $set : '['.$set.']';
        }

        if ('R' === $node->value) {
            return $this->lineBreak($node);
        }

        if (!\in_array($node->value, self::SUPPORTED_CHAR_TYPES, true)) {
            return $this->unsupported('Unsupported character type in Python: \\'.$node->value.'.', $node);
        }

        // Under u PHP compiles with UCP: "\d" is Python's, "\s" is written
        // out, and Python has no way to write "\w" as UCP reads it.
        if ($this->unicode && ('s' === $node->value || 'S' === $node->value)) {
            return $this->inCharClass && 's' === $node->value ? self::UNICODE_SPACES : '['.('S' === $node->value ? '^' : '').self::UNICODE_SPACES.']';
        }

        if ($this->unicode && ('w' === $node->value || 'W' === $node->value)) {
            return $this->refuseUnicodeWord($node->value, $node);
        }

        return '\\'.$node->value;
    }

    #[\Override]
    public function visitDot(DotNode $node): string
    {
        $this->warnOfASetPastAscii($node);

        $dotAllFlag = str_contains($this->patternFlags, 's');
        if ($this->dotAll) {
            return $dotAllFlag ? '.' : '[\s\S]';
        }

        return $dotAllFlag ? '[^\n]' : '.';
    }

    #[\Override]
    public function visitAnchor(AnchorNode $node): string
    {
        // Under m a line starts after "\n", but not after one that ends the subject.
        if ('^' === $node->value) {
            return $this->multiline ? '(?:^|(?<=\n)(?!\Z))' : '^';
        }

        if ($this->multiline) {
            return '(?=\n|\Z)';
        }

        // Python's "$" is PCRE's: the end, or before a newline that ends the subject.
        return $this->dollarEndOnly ? '\Z' : '$';
    }

    #[\Override]
    public function visitAssertion(AssertionNode $node): string
    {
        $this->warnOfWhatHoldsInsideACharacter($node);

        // Python's "\Z" is PCRE's "\z"; before 3.14 its "\B" fails on the empty subject.
        return match ($node->value) {
            'A' => '\A',
            'z' => '\Z',
            'Z' => '(?=\n?\Z)',
            'b' => $this->unicode ? $this->refuseUnicodeWord($node->value, $node) : '\b',
            'B' => $this->unicode ? $this->refuseUnicodeWord($node->value, $node) : '(?:\B|\A\Z)',
            default => $this->unsupported('\\'.$node->value.' is not supported in Python re.'.self::INSTEAD_OF_THE_SEARCH_START, $node),
        };
    }

    #[\Override]
    public function visitKeep(KeepNode $node): string
    {
        return $this->unsupported('\\K is not supported in Python re.'.self::INSTEAD_OF_A_KEEP, $node);
    }

    #[\Override]
    public function visitCharClass(CharClassNode $node): string
    {
        $set = $this->classOfBytes($node);
        if (null !== $set) {
            return $this->classOf($set);
        }

        $members = $node->expression instanceof AlternationNode ? $node->expression->alternatives : [$node->expression];
        $properties = array_values(array_filter($members, static fn (NodeInterface $member): bool => $member instanceof UnicodePropNode));
        if ([] !== $properties) {
            foreach ($members as $member) {
                if ($member instanceof PosixClassNode) {
                    // Refused where no target says it.
                    $this->posixMembers($member, 'Python re');
                }
            }

            return $this->listedByPcre($node, $properties);
        }

        $wasInCharClass = $this->inCharClass;
        $this->inCharClass = true;
        $this->warnOfASetPastAscii($node);

        try {
            $written = '';
            $complements = [];
            foreach ($members as $member) {
                if ($member instanceof PosixClassNode && str_starts_with($member->class, '^')) {
                    $complements[] = $member->accept($this);
                } elseif ($this->unicode && $member instanceof CharTypeNode && 'S' === $member->value) {
                    $complements[] = self::UNICODE_SPACES;
                } else {
                    $written .= $member->accept($this);
                }
            }

            $class = [] === $complements
                ? '['.($node->isNegated ? '^' : '').$written.']'
                : self::composedClass($written, $complements, $node->isNegated);

            return $wasInCharClass ? $class : $this->foldedLikePcre($class, substr($this->source, $node->getStartPosition(), $node->getEndPosition() - $node->getStartPosition()), $node);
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
        if ($this->lookbehinds > 0) {
            return $this->unsupported('A backreference inside a lookbehind cannot be carried into Python re, which needs a lookbehind of a fixed length.', $node);
        }

        if ($this->caseless && $this->unicode) {
            return $this->unsupported('A backreference under /i and u cannot be carried into Python re: it matches "I", "i", "İ" and "ı" with one another, where PCRE pairs "I" with "i" alone.', $node);
        }

        $reference = $this->normalizeBackreference($this->absoluteReference($node), $node->getStartPosition());

        return $this->caseScoped($reference);
    }

    #[\Override]
    public function visitControlChar(ControlCharNode $node): string
    {
        return $this->formatCodePoint($node->codePoint);
    }

    #[\Override]
    public function visitScriptRun(ScriptRunNode $node): string
    {
        return $this->unsupported('Script runs are not supported in Python re.', $node);
    }

    #[\Override]
    public function visitVersionCondition(VersionConditionNode $node): string
    {
        return $this->unsupported('Version conditions are not supported in Python re.', $node);
    }

    #[\Override]
    public function visitUnicodeProp(UnicodePropNode $node): string
    {
        $set = $this->classOfBytes($node);

        return null === $set ? $this->listedByPcre($node, [$node]) : $this->classOf($set);
    }

    #[\Override]
    public function visitPosixClass(PosixClassNode $node): string
    {
        $members = $this->posixMembers($node, 'Python re');
        if (['Nd'] === $members) {
            $release = explode(' ', \PCRE_VERSION)[0];
            $unicode = PropertyNameTables::RELEASES[$release] ?? null;
            $this->context->addNote('Wrote [:digit:] as "\d", the digits of the Unicode Python has: PCRE2 '.$release.' reads those of '.(null === $unicode ? 'its own' : 'Unicode '.$unicode).'.');

            return '\d';
        }

        $ranges = array_values(array_filter($members, \is_array(...)));
        if (\count($ranges) !== \count($members)) {
            return $this->unsupported('Under u PCRE reads [:'.$node->class.':] with the Unicode properties, which Python re does not name: write the characters to match, or leave out u where they are ASCII.', $node);
        }

        $this->context->addNote('Converted [:'.$node->class.':] to character class.');

        return $this->rangesOf(CharSet::fromRanges($ranges));
    }

    #[\Override]
    public function visitComment(CommentNode $node): string
    {
        // A comment of /x or "(?x)" ends at the line's end and may hold a ")".
        $this->context->addNote('Dropped comments during transpilation.');

        return '';
    }

    #[\Override]
    public function visitConditional(ConditionalNode $node): string
    {
        $condition = $node->condition;
        if ($condition instanceof SubroutineNode) {
            return $this->unsupported('A condition on recursion cannot be carried into Python re, which tests whether a group has matched alone.', $node);
        }

        if ($condition instanceof GroupNode) {
            return $this->unsupported('A condition on an assertion cannot be carried into Python re, which tests whether a group has matched alone.'.self::INSTEAD_OF_A_CONDITION_ON_AN_ASSERTION, $node);
        }

        if (!$condition instanceof BackrefNode) {
            // A version condition, which visitVersionCondition() refuses.
            return $condition->accept($this);
        }

        $test = $this->conditionTest($condition, $node);

        // An option set in the first branch holds in the second, as in any
        // alternation, and ends with the condition.
        $scope = $this->scope();
        $yes = $node->yes->accept($this);
        $no = $node->no->accept($this);
        $this->restoreScope($scope);

        // A branch holds no alternative of its own, PCRE refusing a third,
        // and each construct is printed as an atom.
        return '(?('.$test.')'.$yes.('' === $no ? '' : '|'.$no).')';
    }

    #[\Override]
    public function visitSubroutine(SubroutineNode $node): string
    {
        return $this->refuseACall($node, 'Python re');
    }

    #[\Override]
    public function visitPcreVerb(PcreVerbNode $node): string
    {
        return $this->unsupported('PCRE verbs are not supported in Python re.', $node);
    }

    #[\Override]
    public function visitDefine(DefineNode $node): string
    {
        return $this->unsupported('DEFINE subpatterns are not supported in Python re.'.self::INSTEAD_OF_A_DEFINITION, $node);
    }

    #[\Override]
    public function visitLimitMatch(LimitMatchNode $node): string
    {
        return $this->unsupported('LIMIT_MATCH is not supported in Python re.', $node);
    }

    #[\Override]
    public function visitCallout(CalloutNode $node): string
    {
        return $this->unsupported('Callouts are not supported in Python re.', $node);
    }

    /**
     * Whether the Python the pattern runs on has atomic groups and
     * possessive quantifiers, which re takes from 3.11.
     */
    private function atomic(): bool
    {
        $version = $this->context->options->pythonVersion;

        return null !== $version && version_compare($version, '3.11', '>=');
    }

    /**
     * What to do about a commitment that no lookahead alone holds: a
     * lookbehind, which has one length in Python, takes no reference.
     */
    private function commitmentAdvice(string $form): string
    {
        // The option has another name in each command and tool.
        return ' Ask for Python 3.11 where the pattern runs there'
            .($this->lookbehinds > 0 ? '.' : ', or write '.$form.', where \1 names the group this adds: the groups after it move by one.');
    }

    private function escapeString(string $value): string
    {
        $meta = $this->inCharClass ? self::CHAR_CLASS_META : self::META_CHARACTERS;
        $needsEscape = false;

        $len = \strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $char = $value[$i];
            $ord = \ord($char);
            if (isset($meta[$char]) || $ord < 32 || 127 === $ord) {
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
            if (isset($meta[$char])) {
                $result .= '\\'.$char;
            } elseif ($ord < 32 || 127 === $ord) {
                $result .= match ($ord) {
                    9 => '\\t',
                    10 => '\\n',
                    13 => '\\r',
                    12 => '\\f',
                    default => '\\x'.Ascii::upper(str_pad(dechex($ord), 2, '0', \STR_PAD_LEFT)),
                };
            } else {
                $result .= $char;
            }
        }

        return $result;
    }

    /**
     * The group a condition tests, as re writes it: by name where the
     * group has opened before, re knowing no name before its group, and by
     * number otherwise, a relative number counted as PCRE does. In a
     * lookbehind re reads a group closed before the lookbehind alone.
     */
    private function conditionTest(BackrefNode $condition, ConditionalNode $node): string
    {
        $ref = $this->absoluteReference($condition);
        if (isset($this->names[$ref]) && 0 === $this->lookbehinds) {
            return $ref;
        }

        // The parser has found the group: a number, or a name, which no
        // digit starts.
        $number = 1 === LibraryPcre::match('/^\d++$/', $ref) ? (int) $ref : $this->names[$ref] ?? $this->groupIndex()?->numbersNamed($ref)[0] ?? 0;
        if ($this->lookbehinds > 0 && (!isset($this->closed[$number]) || $number > $this->groupsBeforeLookbehind)) {
            return $this->unsupported('A condition inside a lookbehind on a group that has not closed before the lookbehind cannot be carried into Python re.', $node);
        }

        return (string) $number;
    }

    /**
     * The atom with the case rule in force where it stands, when that rule
     * is not the pattern's: "(?i:b)" under "(?i)", "(?-i:b)" under "(?-i)".
     */
    private function caseScoped(string $atom): string
    {
        if ($this->caseless === str_contains($this->patternFlags, 'i')) {
            return $atom;
        }

        return ($this->caseless ? '(?i:' : '(?-i:').$atom.')';
    }

    /**
     * A caseless atom as PCRE reads it under u. Python's IGNORECASE matches
     * "I", "i", "İ" (U+0130) and "ı" (U+0131) with one another, where PCRE
     * pairs "I" with "i" and leaves the other two alone: an atom whose
     * characters include one of them, in either case, is written with the
     * characters PCRE takes for it, read case-sensitively.
     *
     * @param string $printed the atom as Python writes it
     * @param string $atom    the atom as PCRE writes it, read as the PCRE2 the pattern is read for does
     *
     * @throws TranspileException
     */
    private function foldedLikePcre(string $printed, string $atom, NodeInterface $node): string
    {
        if (!$this->caseless || !$this->unicode) {
            return $this->caseScoped($printed);
        }

        $spaces = $this->extendedMore ? 'xx' : '';
        $sensitive = $this->charactersOf($atom, $spaces, true);
        $caseless = $this->charactersOf($atom, 'i'.$spaces, true);
        if (null === $sensitive || null === $caseless) {
            return $this->unsupported('PCRE cannot tell which characters '.$atom.' matches under /i.', $node);
        }

        // "I" and "i" fold together in PCRE: "i" in either set stands for both.
        $dottedI = CharSet::fromRanges([[0x69, 0x69], [0x130, 0x131]]);
        if ($sensitive->intersect($dottedI)->isEmpty() && $caseless->intersect($dottedI)->isEmpty()) {
            return $this->caseScoped($printed);
        }

        return $this->classOf($caseless);
    }

    /**
     * The characters of a set as a class, which holds both cases already
     * under i.
     */
    private function classOf(CharSet $set): string
    {
        $complement = CharSet::universe(true)->subtract($set);
        $class = match (true) {
            $set->isEmpty() => '(?!)',
            $complement->isEmpty() => '[\s\S]',
            \count($complement->ranges) < \count($set->ranges) => '[^'.$this->rangesOf($complement).']',
            default => '['.$this->rangesOf($set).']',
        };

        return str_contains($this->patternFlags, 'i') ? '(?-i:'.$class.')' : $class;
    }

    /**
     * An atom that holds properties, which re does not name, by the
     * characters it takes in the release the pattern is read for, with the
     * Unicode tables of the running PCRE2.
     *
     * @param non-empty-list<UnicodePropNode> $properties
     */
    private function listedByPcre(NodeInterface $node, array $properties): string
    {
        $atom = substr($this->source, $node->getStartPosition(), $node->getEndPosition() - $node->getStartPosition());
        $release = explode(' ', \PCRE_VERSION)[0];
        foreach ($properties as $property) {
            $name = ltrim(trim($property->prop, '{}'), '^');
            $category = UnicodeProperties::unicodeName($name);
            $this->refuseACaseProperty($category, 'Python re', $property);

            // A bare script name takes the characters the script is used
            // with from 10.40, and the script alone before.
            if (null === $category && null !== ScriptNames::unicodeName($name) && $this->context->scriptsAlone() === PcreTarget::runtime()->supports(PcreFeature::LoosePropertyNames)) {
                return $this->unsupported('Python re names no property, and PCRE2 '.$release.', which lists the characters here, reads "'.substr($this->source, $property->startPosition, $property->endPosition - $property->startPosition).'" otherwise than the release the pattern is read for: write the characters to match.', $property);
            }
        }

        $set = $this->charactersOf($atom, ($this->caseless ? 'i' : '').($this->extendedMore ? 'xx' : ''), $this->unicode);
        if (null === $set) {
            return $this->unsupported('Python re names no property, and PCRE2 '.$release.' cannot tell which characters "'.$atom.'" takes.', $node);
        }

        if (!$this->unicode && !$set->intersect(CharSet::fromRanges([[0x80, 0xFF]]))->isEmpty()) {
            return $this->unsupported('Without u PCRE takes bytes above 0x7F for "'.$atom.'", where Python re reads characters. '.$this->utf8Advice(), $node);
        }

        $ranges = min(\count($set->ranges), \count(CharSet::universe(true)->subtract($set)->ranges));
        if ($ranges > self::MAX_LISTED_RANGES) {
            return $this->unsupported('Python re names no property, and "'.$atom.'" is '.$ranges.' ranges of characters, where '.self::MAX_LISTED_RANGES.' at most are written out: write the characters to match.', $node);
        }

        $unicode = PropertyNameTables::RELEASES[$release] ?? null;
        $by = null === $unicode ? '' : ', by Unicode '.$unicode;
        $read = $this->context->pcre->pcreVersion ?? $release;
        $this->context->addNote('Wrote "'.$atom.'" as the characters PCRE2 '.$read.' takes for it'.($read === $release ? $by : ', by the tables of PCRE2 '.$release.$by).': Python re names no property.');

        return $this->classOf($set);
    }

    /**
     * The characters of a set, written inside a class: ranges joined by
     * "-", a letter, a digit or "_" as itself, anything else as an escape.
     */
    private function rangesOf(CharSet $set): string
    {
        $written = '';
        foreach ($set->ranges as [$from, $to]) {
            $written .= $this->classCharacter($from).($to > $from + 1 ? '-' : '').($to > $from ? $this->classCharacter($to) : '');
        }

        return $written;
    }

    private function classCharacter(int $codePoint): string
    {
        return $codePoint < 0x80 && ('_' === \chr($codePoint) || Ascii::isAlnum(\chr($codePoint))) ? \chr($codePoint) : $this->formatCodePoint($codePoint);
    }

    /**
     * A lookbehind over alternatives of different lengths, which PCRE takes
     * and Python does not, as one lookbehind per alternative.
     *
     * @param array{bool, bool, bool, bool, bool} $scope
     */
    private function splitLookbehind(GroupNode $node, AlternationNode $alternation, array $scope): string
    {
        $positive = GroupType::LookbehindPositive === $node->type;
        $written = [];
        foreach ($alternation->alternatives as $alternative) {
            $written[] = ($positive ? '(?<=' : '(?<!').$alternative->accept($this).')';
        }

        $this->restoreScope($scope);

        return $positive ? '(?:'.implode('|', $written).')' : implode('', $written);
    }

    /**
     * Python re compiles a lookbehind of one length only, each branch of a
     * top-level alternation on its own once split: "(?<=a{1,3})" is refused
     * by re.compile(), which PCRE2 from 10.43 reads. It measures it in the
     * characters it reads, without u too: there "é" is one, written by its
     * bytes or not, where PCRE counts two bytes, and "(?<=(?:ab|é))" is
     * refused.
     *
     * @throws TranspileException
     */
    private function refuseAVariableLookbehind(GroupNode $node): void
    {
        $branches = $node->child instanceof AlternationNode ? $node->child->alternatives : [$node->child];
        foreach ($branches as $branch) {
            [$min, $max] = $this->lengthInCharacters($branch);
            if ($min !== $max) {
                $this->unsupported(\sprintf('Python re needs a lookbehind of one length: this branch is %d to %s characters long.', $min, null === $max ? 'any number of' : (string) $max), \count($branches) > 1 ? $branch : $node);
            }
        }
    }

    /**
     * @throws TranspileException
     */
    private function refuseUnicodeWord(string $type, NodeInterface $node): string
    {
        return $this->unsupported('Python re reads \\'.$type.' otherwise than PCRE under u, which reads a word character with UCP: combining marks and connector punctuation are word characters to PCRE alone.', $node);
    }

    private function formatCodePoint(int $codePoint): string
    {
        if ($codePoint <= 0xFF) {
            return '\\x'.Ascii::upper(str_pad(dechex($codePoint), 2, '0', \STR_PAD_LEFT));
        }
        if ($codePoint <= 0xFFFF) {
            return '\\u'.Ascii::upper(str_pad(dechex($codePoint), 4, '0', \STR_PAD_LEFT));
        }

        return '\\U'.Ascii::upper(str_pad(dechex($codePoint), 8, '0', \STR_PAD_LEFT));
    }

    /**
     * Python refuses a reference to a group still open or not yet opened,
     * which PCRE reads as one to an earlier repetition's capture.
     */
    private function normalizeBackreference(string $ref, int $position): string
    {
        if (LibraryPcre::match('/^\\\\g?\{?([1-9]\\d*)\}?$/', $ref, $matches)) {
            $number = (int) $matches[1];
            // Three digits are an octal escape to re, which numbers no
            // reference past 99 otherwise.
            if ($number > 99) {
                throw new TranspileException('Python re has no spelling for a reference to the group '.$number.': it reads "\\'.$number.'" as an octal escape, and numbers a reference up to 99 alone.', $position, $this->context->snippetSource());
            }
            $reference = '\\'.$matches[1];
        } elseif (LibraryPcre::match('/^\\\\k(?:<([^>]++)>|\{([^}]++)\}|\'([^\']++)\')$/', $ref, $found)) {
            // The parser has read the name: a letter of any script is one.
            $matches = [1 => $found[1].($found[2] ?? '').($found[3] ?? '')];
            $number = $this->names[$matches[1]] ?? 0;
            $reference = '(?P='.$matches[1].')';
        } else {
            throw new TranspileException('Unsupported backreference syntax for Python: '.$ref.'.', $position, $this->context->snippetSource());
        }

        if (!isset($this->closed[$number])) {
            throw new TranspileException('A backreference to a group that has not closed before it cannot be carried into Python re.', $position, $this->context->snippetSource());
        }

        return $reference;
    }
}
