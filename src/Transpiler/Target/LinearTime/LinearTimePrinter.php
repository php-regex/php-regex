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

namespace PHPRegex\Transpiler\Target\LinearTime;

use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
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
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Text\Bytes;
use PHPRegex\Transpiler\Target\AbstractTargetPrinter;
use PHPRegex\Transpiler\Target\JavaScript\JavaScriptProperties;
use PHPRegex\Transpiler\Target\JavaScript\ScriptNames;
use PHPRegex\Transpiler\TranspileContext;

/**
 * Compiles PCRE AST nodes into the syntax Go's regexp package and Rust's
 * regex crate read, RE2's.
 *
 * Both engines match in a time linear in the subject: they have no
 * lookaround, no backreference, no recursion and nothing that commits. A
 * pattern holding one is refused, but for a possessive quantifier, an
 * atomic group or a "\R" that commits to nothing, printed plain. What is
 * left they match as PCRE does, the leftmost match a backtracking engine
 * finds first, with two places where neither can say what PCRE says and
 * the pattern is written with a warning: "$" without D and "\Z", which
 * also match before a newline that ends the subject, and "^" under m,
 * which does not match after one.
 *
 * Without u PCRE folds the case of the ASCII letters alone, where both
 * engines fold Unicode ("k" with the Kelvin sign): case is then spelled
 * out, "[aA]". Under u it is theirs, "(?i)".
 *
 * @internal
 */
final class LinearTimePrinter extends AbstractTargetPrinter
{
    private const META_CHARACTERS = [
        '\\' => true, '.' => true, '^' => true, '$' => true,
        '[' => true, ']' => true, '(' => true, ')' => true,
        '|' => true, '*' => true, '+' => true, '?' => true, '{' => true, '}' => true,
    ];

    /**
     * What a class reads otherwise than as itself: in Rust "[" opens a
     * class inside the class, and "&&", "--" and "~~" are its operations.
     */
    private const CHAR_CLASS_META = [
        '\\' => true, ']' => true, '[' => true, '^' => true, '-' => true, '&' => true, '~' => true,
    ];

    /**
     * The POSIX classes PCRE, Go and Rust name alike, and read alike in
     * ASCII.
     */
    private const POSIX_CLASSES = ['alnum', 'alpha', 'ascii', 'blank', 'cntrl', 'digit', 'graph', 'lower', 'print', 'punct', 'space', 'upper', 'word', 'xdigit'];

    /**
     * What "\h" matches under u.
     */
    private const HORIZONTAL_SPACE_RANGES = [[0x09, 0x09], [0x20, 0x20], [0xA0, 0xA0], [0x1680, 0x1680], [0x180E, 0x180E], [0x2000, 0x200A], [0x202F, 0x202F], [0x205F, 0x205F], [0x3000, 0x3000]];

    /**
     * What "\v" matches under u.
     */
    private const VERTICAL_SPACE_RANGES = [[0x0A, 0x0D], [0x85, 0x85], [0x2028, 0x2029]];

    private const NO_CHARACTER = '[^\x00-\x{10FFFF}]';

    /**
     * What "\s" matches under u.
     */
    private const SPACE_RANGES = [...self::HORIZONTAL_SPACE_RANGES, ...self::VERTICAL_SPACE_RANGES];

    /**
     * The bytes "\h" takes without u, each read as the character of its
     * value.
     */
    private const BYTE_HORIZONTAL_SPACE_RANGES = [[0x09, 0x09], [0x20, 0x20], [0xA0, 0xA0]];

    /**
     * The bytes "\v" takes without u.
     */
    private const BYTE_VERTICAL_SPACE_RANGES = [[0x0A, 0x0D], [0x85, 0x85]];

    private const NEVER_LOOKS_AROUND = ', which matches in linear time and never looks around.';

    private const GENERAL_CATEGORIES = '/^(?:C[cfnos]?|L[Clmotu]?|M[cen]?|N[dlo]?|P[cdefios]?|S[ckmo]?|Z[lps]?)$/';

    private bool $inCharClass = false;

    private RegexNode $regex;

    /**
     * What the pattern may do with its commitments printed plain, as
     * PlainCommitments::change() says it, false where it changes nothing,
     * null until one asks.
     *
     * @var array{NodeInterface|null, string}|false|null
     */
    private array|false|null $change = null;

    private string $source = '';

    /**
     * The flags the engine is given before the pattern.
     */
    private string $engineFlags = '';

    /**
     * Whether a match must take a character after the item the printer
     * stands at: a line start after the newline that ends the subject,
     * which the engines take and PCRE does not, then goes nowhere.
     */
    private bool $textFollows = false;

    /**
     * Whether the pattern may read lines anywhere, by its flag or by an
     * inline option.
     */
    private bool $mayReadLines = false;

    private bool $warnedOfAnEnd = false;

    private bool $warnedOfALineStart = false;

    /**
     * @var array<int, bool> whether each repeat printed is lazy where it stands, U swapping greedy and lazy in its scope alone, keyed by its object id
     */
    private array $lazyRepeats = [];

    /**
     * The release of Rust's regex crate the pattern is written for, null
     * for Go.
     */
    private readonly ?RustRegexRelease $release;

    /**
     * @var array<int, list<array{NodeInterface, int, int}>> where each node printed stands in what its parent wrote, and how long it is there, keyed by the parent's object id
     */
    private array $written = [];

    public function __construct(TranspileContext $context, private readonly LinearTimeEngine $engine)
    {
        parent::__construct($context);
        $this->release = LinearTimeEngine::Rust === $engine ? RustRegexRelease::of($context->options->rustRegexVersion) : null;
    }

    /**
     * The flags an engine is given for a pattern's own: "m" and "s" as
     * they are, and "i" under u alone, where PCRE folds Unicode as the
     * engines do. Without u case is spelled out by the printer.
     */
    public static function engineFlags(string $flags): string
    {
        return (str_contains($flags, 'i') && str_contains($flags, 'u') ? 'i' : '')
            .(str_contains($flags, 'm') ? 'm' : '')
            .(str_contains($flags, 's') ? 's' : '');
    }

    #[\Override]
    public function visitRegex(RegexNode $node): string
    {
        $this->enterPattern($node);
        $this->regex = $node;
        $this->change = null;
        $this->source = $node->source ?? '';
        $this->engineFlags = self::engineFlags($node->flags);
        $this->mayReadLines = $this->multiline || str_contains($this->source, '(?');
        $this->lazyRepeats = [];
        $this->written = [];

        $printed = $this->printFromTheStart($node->pattern);
        $divergence = EmptyRepetition::firstDivergence($node, $this->engine, $this->lazyRepeats);
        if (null !== $divergence) {
            $this->unsupported($divergence[0], $divergence[1]);
        }

        $limit = $this->engine->repeatLimit();
        $repeat = null === $limit ? null : self::repeatPast($node->pattern, $limit, $limit);
        if (null !== $repeat) {
            $this->unsupported(\sprintf('%s repeats an item %d times at most, the counts of the repeats it stands in multiplied. Write the repeat as two, as "a{1000}a{500}" for "a{1500}".', $this->engine->label(), $limit), $repeat);
        }

        if (true === $this->release?->mayStartAMatchLate()) {
            // Whichever literal the crate looks for first decides: nothing
            // in the pattern tells, and no spelling keeps it from looking.
            $this->context->addLastNote('Before 1.13.1 the regex crate may report a match that starts too late: "(baa|a+)" finds "aa" in "xbaax", where PCRE finds "baa", and no spelling of a pattern avoids it. regex-automata 0.4.16 fixes it: run "cargo update -p regex-automata" (regex 1.10 or later), then name regex 1.13.1 or later as the version to write for, and this note goes.');
        }

        return $printed;
    }

    #[\Override]
    public function visitAlternation(AlternationNode $node): string
    {
        $alternatives = [];
        $written = [];
        $at = 0;
        foreach ($node->alternatives as $alternative) {
            $printed = $alternative->accept($this);
            $alternatives[] = $printed;
            $written[] = [$alternative, $at, \strlen($printed)];
            $at += \strlen($printed) + 1;
        }

        $this->written[spl_object_id($node)] = $written;

        return $this->inCharClass ? implode('', $alternatives) : $this->withoutASharedRepeat($node, implode('|', $alternatives));
    }

    #[\Override]
    public function visitSequence(SequenceNode $node): string
    {
        // Nothing follows the last item inside the sequence: once it is
        // read, what follows is what followed the sequence.
        $outer = $this->textFollows;
        $children = $this->withWholeCharacters($node->children);
        $after = $this->mayReadLines ? $this->textAfterEach($children) : [];
        $result = '';
        $written = [];
        for ($index = 0; $index < \count($children); $index++) {
            $child = $children[$index];
            $this->textFollows = $outer || ($after[$index] ?? false);
            // The assertion that tells a word start from a word end is read
            // with the "\b" before it.
            $edge = $this->wordEdge($child, $children[$index + 1] ?? null, $child);
            $printed = $edge ?? $child->accept($this);
            $written[] = [$child, \strlen($result), \strlen($printed)];
            $result .= $printed;
            $index += null === $edge ? 0 : 1;
        }

        $this->written[spl_object_id($node)] = $written;

        return $result;
    }

    #[\Override]
    public function visitGroup(GroupNode $node): string
    {
        // An option set inside a group ends with it.
        $scope = $this->scope();
        if (GroupType::InlineFlags === $node->type) {
            if (!$this->applyInlineFlags((string) $node->flags, 'imsxU')) {
                return $this->unsupported('The inline flags (?'.(string) $node->flags.') cannot be carried into '.$this->engine->label().'.', $node);
            }

            if (self::isBareOptionSetting($node)) {
                return '';
            }

            $child = $node->child->accept($this);
            $this->restoreScope($scope);
            $this->written[spl_object_id($node)] = [[$node->child, 3, \strlen($child)]];

            return '(?:'.$child.')';
        }

        if (GroupType::NonCapturing === $node->type && $node->child instanceof SequenceNode && 2 === \count($node->child->children)) {
            // "[[:<:]]" and "[[:>:]]", which the parser reads as PCRE2 does:
            // "(?:\b(?=\w))" and "(?:\b(?<=\w))".
            [$boundary, $look] = $node->child->children;
            if ($look instanceof QuantifierNode && null !== $this->writtenWordEdge($node)) {
                // A quantifier written after either repeats the lookaround
                // alone. One that may be zero lets the match skip it, and
                // the "\b" before it stays: the word boundary, which Go
                // and every Rust regex write. Repeated once or more, the
                // lookaround is asked once.
                if (0 === $look->bounds?->min && !$this->unicode) {
                    return $boundary->accept($this);
                }

                $look = $look->node;
            }

            $edge = $this->wordEdge($boundary, $look, $node);
            if (null !== $edge) {
                return $edge;
            }

            $this->refuseAWordEdgeAsWritten($node);
        }

        $this->refuseNonAtomic($node, $this->engine->label());

        $inert = $this->inert->isInertAtomic($node->getStartPosition());
        $refusal = match ($node->type) {
            GroupType::LookaheadPositive => 'Lookaheads are not supported in '.$this->engine->label().self::NEVER_LOOKS_AROUND.' Match what it looks for too, and read the group before it, as "(a)b" for "a(?=b)".',
            GroupType::LookaheadNegative => 'Lookaheads are not supported in '.$this->engine->label().self::NEVER_LOOKS_AROUND,
            GroupType::LookbehindPositive => 'Lookbehinds are not supported in '.$this->engine->label().self::NEVER_LOOKS_AROUND.' Match what it looks for too, and read the group after it, as "a(b)" for "(?<=a)b".',
            GroupType::LookbehindNegative => 'Lookbehinds are not supported in '.$this->engine->label().self::NEVER_LOOKS_AROUND,
            GroupType::BranchReset => 'Branch reset groups are not supported in '.$this->engine->label().'.'.self::INSTEAD_OF_A_BRANCH_RESET,
            GroupType::ScanSubstring => 'Substring scans are not supported in '.$this->engine->label().'.',
            default => null,
        };
        if (null !== $refusal) {
            return $this->unsupported($refusal, $node);
        }

        if (GroupType::Atomic === $node->type && !$inert) {
            $this->refuseWhereACommitmentDecides($node);
        }

        if (GroupType::Named === $node->type && !$this->engine->namesGroupsPastAscii() && 1 !== LibraryPcre::match('/^\w+$/D', (string) $node->name)) {
            return $this->unsupported($this->engine->label().' names a group with ASCII letters, digits and underscores alone: "'.(string) $node->name.'" cannot be carried.', $node);
        }

        $child = $node->child->accept($this);
        $this->restoreScope($scope);
        $opening = match ($node->type) {
            GroupType::Capturing => '(',
            GroupType::Named => '(?P<'.(string) $node->name.'>',
            default => '(?:',
        };
        $this->written[spl_object_id($node)] = [[$node->child, \strlen($opening), \strlen($child)]];

        return GroupType::Atomic === $node->type ? $this->withoutCommitment($opening.$child.')', 'the atomic group', $inert) : $opening.$child.')';
    }

    #[\Override]
    public function visitQuantifier(QuantifierNode $node): string
    {
        $possessive = QuantifierType::Possessive === $node->type;
        $this->lazyRepeats[spl_object_id($node)] = !$possessive && '' !== $this->lazySuffix($node);
        $inert = $possessive && $this->inert->isInertPossessive($node->getStartPosition());
        if ($possessive && !$inert) {
            $this->refuseWhereACommitmentDecides($node);
        }

        $assertion = $this->repeatedAssertion($node);
        if (null !== $assertion) {
            return $assertion;
        }

        $repeated = $node->node->accept($this);
        $grouped = $node->node instanceof SequenceNode || $node->node instanceof AlternationNode;
        $this->written[spl_object_id($node)] = [[$node->node, $grouped ? 3 : 0, \strlen($repeated)]];
        if ($grouped) {
            $repeated = '(?:'.$repeated.')';
        }

        $repeated .= $this->writtenQuantifier($node);
        if ($possessive) {
            // Greedy, and greedy still under U.
            return $this->withoutCommitment($repeated, 'the possessive quantifier', $inert);
        }

        return $repeated.$this->lazySuffix($node);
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
            return $this->escape($node->value);
        }

        if ($this->caseless && !$this->unicode) {
            return $this->spelledLiteral($node->value);
        }

        return $this->caseScoped($this->escape($node->value), $this->caseless);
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

        return $this->character($codePoint);
    }

    #[\Override]
    public function visitControlChar(ControlCharNode $node): string
    {
        return $this->character($node->codePoint);
    }

    #[\Override]
    public function visitCharType(CharTypeNode $node): string
    {
        if (!$this->inCharClass) {
            $this->warnOfASetPastAscii($node);
        }

        $type = $node->value;
        if ('h' === $type || 'v' === $type) {
            $this->context->addNote('Converted \\'.$type.' to character class.');
            $set = self::rangesOf($this->spaces($type));

            return $this->inCharClass ? $set : '['.$set.']';
        }

        if ('R' === $type) {
            // "\R" tries "\r\n" first and keeps it: unless a "\n" may
            // follow, the alternation in that order reads the same matches.
            // PCRE refuses it in a class.
            $inert = $this->inert->isInertAtomic($node->getStartPosition());
            if (!$inert) {
                $this->refuseWhereACommitmentDecides($node);
            }

            return $this->withoutCommitment('(?:\r\n|['.self::rangesOf($this->spaces('v')).'])', '\R', $inert);
        }

        if (!\in_array($type, ['d', 'D', 's', 'S', 'w', 'W'], true)) {
            return $this->unsupported('Unsupported character type in '.$this->engine->label().': \\'.$type.'.', $node);
        }

        return $this->unicode ? $this->unicodeType($type, $node) : $this->asciiType($type);
    }

    #[\Override]
    public function visitDot(DotNode $node): string
    {
        $this->warnOfASetPastAscii($node);

        return $this->scoped('.', 's', $this->dotAll);
    }

    #[\Override]
    public function visitAnchor(AnchorNode $node): string
    {
        if ('^' === $node->value) {
            if ($this->multiline && !$this->textFollows) {
                $this->warnOfALineStart($node);
            }

            return $this->scoped('^', 'm', $this->multiline);
        }

        // Under m the engines' "$" is PCRE's, before each "\n" and at the
        // end; without it theirs is the end alone, PCRE's under D.
        if (!$this->multiline && !$this->dollarEndOnly) {
            $this->warnOfAnEnd($node, 'Without the D flag "$"', 'Add D, which leaves "$" the end alone, and the two agree.');
        }

        return $this->scoped('$', 'm', $this->multiline);
    }

    #[\Override]
    public function visitAssertion(AssertionNode $node): string
    {
        switch ($node->value) {
            case 'A':
                return '\A';
            case 'z':
                return '\z';
            case 'Z':
                $this->warnOfAnEnd($node, '"\Z"', 'Write "\z", the end alone, and the two agree.');

                return '\z';
            case 'b':
            case 'B':
                if ($this->unicode) {
                    return $this->unsupported($this->engine->label().' reads \\'.$node->value.' otherwise than PCRE under u, which reads a word character with UCP, and has no lookaround to write it with: without u, both read it in ASCII.', $node);
                }

                if ($this->engine->readsTypesInAscii()) {
                    return '\\'.$node->value;
                }

                $this->noteAsciiTypes();

                return '(?-u:\\'.$node->value.')';
            default:
                return $this->unsupported('\\'.$node->value.' is not supported in '.$this->engine->label().'.'.self::INSTEAD_OF_THE_SEARCH_START, $node);
        }
    }

    #[\Override]
    public function visitKeep(KeepNode $node): string
    {
        return $this->unsupported('\\K is not supported in '.$this->engine->label().'.'.self::INSTEAD_OF_A_KEEP, $node);
    }

    #[\Override]
    public function visitCharClass(CharClassNode $node): string
    {
        $set = $this->classOfBytes($node);
        if (null !== $set) {
            if ($this->caseless) {
                $this->noteCaseSpelled();
            }

            return $set->isEmpty() ? self::NO_CHARACTER : '['.self::rangesOf($set->ranges).']';
        }

        $wasInCharClass = $this->inCharClass;
        $this->inCharClass = true;
        $this->warnOfASetPastAscii($node);

        try {
            if ($this->caseless && !$this->unicode) {
                return $this->spelledClass($node);
            }

            $members = $node->expression instanceof AlternationNode ? $node->expression->alternatives : [$node->expression];
            $alone = 1 === \count($members) && $members[0] instanceof UnicodePropNode ? $this->named($members[0]) : ['', true];
            $assigned = $this->assignedBesides($alone[0]);
            if (null !== $assigned && !$alone[1]) {
                // Go's "\p{C}" or "\p{Cn}" alone in a class: the class that
                // leaves the other categories out, or holds them.
                return $this->caseScoped('['.($node->isNegated ? '' : '^').$assigned.']', false);
            }

            $written = '';
            $folded = '';
            $unfolded = '';
            foreach ($members as $member) {
                // PCRE folds the case of a character and of a range, never
                // of "\w", of a property or of a POSIX class, which the
                // engines fold too.
                $printed = $member->accept($this);
                $written .= $printed;
                if ($this->unicode && self::holdsLettersOfOneCase($member)) {
                    $unfolded .= $printed;
                } else {
                    $folded .= $printed;
                }
            }

            $negation = $node->isNegated ? '^' : '';
            if ('' === $unfolded) {
                return $this->caseScoped('['.$negation.$written.']', $this->caseless);
            }

            if (!$this->caseless || '' === $folded || !$this->foldsCase($node)) {
                return $this->caseScoped('['.$negation.$written.']', false);
            }

            if ($node->isNegated) {
                return $this->unsupported('A negated class that holds a letter under /i beside "\w" or a property cannot be carried into '.$this->engine->label().', which folds the case of the whole class where PCRE folds the letter alone.', $node);
            }

            return '(?:'.$this->caseScoped('['.$folded.']', true).'|'.$this->caseScoped('['.$unfolded.']', false).')';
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
        return $this->unsupported('Backreferences are not supported in '.$this->engine->label().', which matches in linear time and keeps no text to match again. Write an alternative for each text the group may match, as "aa|bb" for "([ab])\1".', $node);
    }

    #[\Override]
    public function visitScriptRun(ScriptRunNode $node): string
    {
        return $this->unsupported('Script runs are not supported in '.$this->engine->label().'.', $node);
    }

    #[\Override]
    public function visitVersionCondition(VersionConditionNode $node): string
    {
        return $this->unsupported('Version conditions are not supported in '.$this->engine->label().'.', $node);
    }

    #[\Override]
    public function visitUnicodeProp(UnicodePropNode $node): string
    {
        // A class that holds a property has had the warning already.
        $this->warnOfASetPastAscii($node);

        [$name, $negated] = $this->named($node);
        if ($this->caseless && \in_array($name, ['Lu', 'Ll', 'Lt'], true)) {
            $this->refuseACaseProperty($node);
        }

        if ('LC' === $name && LinearTimeEngine::Go === $this->engine) {
            // Go names no cased letter: it is one of three categories.
            if ($this->inCharClass) {
                return $negated ? $this->unsupported('Go regexp has no class inside a class to write "\P{L&}" with.', $node) : '\p{Lu}\p{Ll}\p{Lt}';
            }

            return $this->caseScoped('['.($negated ? '^' : '').'\p{Lu}\p{Ll}\p{Lt}]', false);
        }

        $assigned = $this->assignedBesides($name);
        if (null !== $assigned && !$this->inCharClass) {
            return $this->caseScoped('['.($negated ? '' : '^').$assigned.']', false);
        }

        if (null !== $assigned) {
            // A class that holds the property and nothing else is written by
            // visitCharClass(), which negates it.
            return $negated ? $assigned : $this->unsupported('Go regexp has no class inside a class to write "\p{'.$name.'}" with beside other items: it names no unassigned character before 1.25, and its \p{C} holds them from 1.25 alone. Alone, the property is written by the categories it leaves out.', $node);
        }

        $printed = ($negated ? '\P{' : '\p{').$name.'}';

        return $this->inCharClass ? $printed : $this->caseScoped($printed, false);
    }

    #[\Override]
    public function visitPosixClass(PosixClassNode $node): string
    {
        $name = ltrim($node->class, '^');
        if (!\in_array($name, self::POSIX_CLASSES, true)) {
            return $this->unsupported('The POSIX class [:'.$node->class.':] is not supported in '.$this->engine->label().'.', $node);
        }

        return $this->unicode ? $this->unicodePosixClass($node) : '[:'.$node->class.':]';
    }

    #[\Override]
    public function visitComment(CommentNode $node): string
    {
        $this->context->addNote('Dropped comments during transpilation.');

        return '';
    }

    #[\Override]
    public function visitConditional(ConditionalNode $node): string
    {
        return $this->unsupported('Conditional subpatterns are not supported in '.$this->engine->label().'.'.self::INSTEAD_OF_A_CONDITION, $node);
    }

    #[\Override]
    public function visitSubroutine(SubroutineNode $node): string
    {
        return $this->refuseACall($node, $this->engine->label());
    }

    #[\Override]
    public function visitPcreVerb(PcreVerbNode $node): string
    {
        return $this->unsupported('PCRE verbs are not supported in '.$this->engine->label().'.', $node);
    }

    #[\Override]
    public function visitDefine(DefineNode $node): string
    {
        return $this->unsupported('DEFINE subpatterns are not supported in '.$this->engine->label().'.'.self::INSTEAD_OF_A_DEFINITION, $node);
    }

    #[\Override]
    public function visitLimitMatch(LimitMatchNode $node): string
    {
        return $this->unsupported('LIMIT_MATCH is not supported in '.$this->engine->label().'.', $node);
    }

    #[\Override]
    public function visitCallout(CalloutNode $node): string
    {
        return $this->unsupported('Callouts are not supported in '.$this->engine->label().'.', $node);
    }

    private function refuseACaseProperty(NodeInterface $node): void
    {
        $this->unsupported('A case property under /i cannot be carried into '.$this->engine->label().': PCRE2 reads \\p{Lu}, \\p{Ll} and \\p{Lt} as any cased letter from 10.45 and as themselves before.', $node);
    }

    private function withoutCommitment(string $printed, string $what, bool $inert): string
    {
        if ($inert) {
            return $this->plainCommitment($printed, $what);
        }

        $this->context->addNote('Printed '.$what.' without its commitment: the pattern finds the same match without it.');

        return $printed;
    }

    /**
     * Refuses the pattern where it may find another match with all its
     * commitments printed plain, asked at the first one that is not inert.
     */
    private function refuseWhereACommitmentDecides(NodeInterface $node): void
    {
        $this->change ??= PlainCommitments::change($this->regex, $this->inert) ?? false;
        if (false === $this->change) {
            return;
        }

        [$commitment, $what] = $this->change;
        $commitment ??= $node;
        $refused = match (true) {
            $commitment instanceof QuantifierNode => 'Possessive quantifiers are',
            $commitment instanceof GroupNode => 'Atomic groups are',
            default => '\R is',
        };
        $this->unsupported($refused.' not supported in '.$this->engine->label().', which never commits to what it matched: plain, '.$what, $commitment);
    }

    /**
     * Alternatives for a release of Rust's regex crate that reads an item
     * all of them start with once for all: the first such item that matches
     * in more than one way is written another way in the first of them,
     * with a note that names it. Alternatives the crate may read in two
     * ways, on which it depends what it takes out, are written first so
     * that it reads them in one: an item is written another way in its
     * turn until the crate takes none out.
     *
     * The pattern runs on the release it is written for and on the later
     * ones: of those that read so, up to 1.13.1, the ones from 1.11 read
     * Unicode 16, which PCRE2 reads from 10.45. The tables of an older
     * PCRE2 do not know every case such a crate knows.
     */
    private function withoutASharedRepeat(AlternationNode $node, string $alternatives): string
    {
        if (true !== $this->release?->liftsASharedRepeat()) {
            return $alternatives;
        }

        $laterCases = !PcreTarget::runtime()->supports(PcreFeature::UnicodeSixteenTables);
        $moved = [];
        // Each item written another way is one the alternatives held: there are fewer than they have characters.
        for ($left = \strlen($alternatives); $left > 0 && null !== ($rewrite = SharedRepeatPrefix::rewrite($alternatives, $this->engineFlags, $laterCases)); $left--) {
            [$alternatives, $from, $length, $writtenLength] = $rewrite;
            // Where the item stood before the ones written another way so far: inside one of them, it is that one.
            [$start, $end] = [$from, $from + $length];
            foreach (array_reverse($moved) as [$at, $before, $after]) {
                $start = $start >= $at + $after ? $start - $after + $before : min($start, $at);
                $end = $end >= $at + $after ? $end - $after + $before : ($end > $at ? $at + $before : $end);
            }

            $moved[] = [$from, $length, $writtenLength];
            $item = $this->writtenAt($node, $start, $end - $start);
            $this->context->addNote(\sprintf(
                'Wrote "%s" at offset %d as "%s": every alternative starts with it, and before 1.13.2 the regex crate then reads it once for all of them, which may change the match found. For regex 1.13.2 or later it is written as it is.',
                substr($this->source, $item->getStartPosition(), $item->getEndPosition() - $item->getStartPosition()),
                $item->getStartPosition(),
                substr($alternatives, $from, $writtenLength),
            ));
        }

        if ([] !== $moved) {
            // What stands in the alternatives has moved.
            unset($this->written[spl_object_id($node)]);
        }

        return $alternatives;
    }

    /**
     * The innermost node whose text holds the part of what $node wrote
     * that starts at $from and is $length long.
     */
    private function writtenAt(NodeInterface $node, int $from, int $length): NodeInterface
    {
        foreach ($this->written[spl_object_id($node)] ?? [] as [$child, $at, $size]) {
            if ($at <= $from && $from + $length <= $at + $size) {
                return $this->writtenAt($child, $from - $at, $length);
            }
        }

        return $node;
    }

    /**
     * The start or the end of a word, "\b(?=\w)" or "\b(?<=\w)", as Rust
     * regex writes it from 1.10: "\b{start}" or "\b{end}", read in ASCII
     * as PCRE reads "\b" and "\w" without u. Null for anything else, for
     * Go, which has neither, and under u, where "\b" is refused.
     *
     * @param NodeInterface $where the node a refusal points at
     */
    private function wordEdge(NodeInterface $boundary, ?NodeInterface $look, NodeInterface $where): ?string
    {
        if (null === $this->release || $this->unicode || !$boundary instanceof AssertionNode || 'b' !== $boundary->value
            || !$look instanceof GroupNode || null !== $look->flags || !$look->child instanceof CharTypeNode || 'w' !== $look->child->value) {
            return null;
        }

        $edge = match ($look->type) {
            GroupType::LookaheadPositive => 'start',
            GroupType::LookbehindPositive => 'end',
            default => null,
        };
        if (null !== $edge && !$this->release->readsWordStartAndEnd()) {
            return $this->unsupported(\sprintf('The %1$s of a word is "\b{%1$s}" in Rust regex from 1.10, and has no spelling before: write the pattern for regex 1.10 or later.', $edge), $where);
        }

        if (null !== $edge) {
            $this->noteAsciiTypes();
        }

        return null === $edge ? null : '(?-u:\b{'.$edge.'})';
    }

    /**
     * Refuses "[[:<:]]" or "[[:>:]]" that wordEdge() did not write, for Go
     * or under u, as what the pattern holds and where it holds it: the
     * "\b" and the lookaround the parser reads it as are not in the
     * pattern, and a refusal of either would name what nobody wrote, one
     * character late. Those two written by hand are left to their own
     * refusals.
     */
    private function refuseAWordEdgeAsWritten(GroupNode $node): void
    {
        $written = $this->writtenWordEdge($node);
        if (null === $written) {
            return;
        }

        $edge = '[[:<:]]' === $written ? 'start' : 'end';
        if (LinearTimeEngine::Go === $this->engine) {
            $this->unsupported('Go regexp has no '.$edge.' of a word, "'.$written.'", and no lookaround to write it with.', $node);
        }

        $this->unsupported('Rust regex reads the '.$edge.' of a word, "'.$written.'", otherwise than PCRE under u, which reads a word character with UCP: without u, both read it in ASCII.', $node);
    }

    /**
     * "[[:<:]]" or "[[:>:]]" where the pattern writes the group, alone or
     * before the quantifier that repeats its lookaround; null for a group
     * the pattern wrote otherwise.
     */
    private function writtenWordEdge(GroupNode $node): ?string
    {
        $written = substr($this->source, $node->getStartPosition(), 7);

        return '[[:<:]]' === $written || '[[:>:]]' === $written ? $written : null;
    }

    /**
     * For each item of a sequence, whether those after it take a character
     * in every match.
     *
     * @param list<NodeInterface> $children
     *
     * @return array<int, bool>
     */
    private function textAfterEach(array $children): array
    {
        $after = [];
        $follows = false;
        for ($index = \count($children) - 1; $index >= 0; $index--) {
            $after[$index] = $follows;
            if (!$follows) {
                $follows = $children[$index]->accept(new LengthRangeCalculator($this->unicode))[0] > 0;
            }
        }

        return $after;
    }

    /**
     * The first counted repeat that takes an item past the limit, as Go
     * reads it: a count "{n}", "{n,m}" or "{n,}" leaves the repeats inside
     * it the limit divided by its highest count, its lowest when it has no
     * bound. "?", "*" and "+" count for nothing, and a repeat of no time
     * leaves what it holds the whole limit again.
     *
     * @param int $whole the limit of a repeat that stands in no other
     */
    private static function repeatPast(NodeInterface $node, int $limit, int $whole): ?QuantifierNode
    {
        if ($node instanceof QuantifierNode && null !== $node->bounds && str_starts_with($node->quantifier, '{')) {
            $count = $node->bounds->max ?? $node->bounds->min;
            if ($count > $limit) {
                return $node;
            }

            $limit = match (true) {
                0 === $node->bounds->max => $whole,
                $count > 0 => intdiv($limit, $count),
                default => $limit,
            };
        }

        foreach ($node->getChildren() as $child) {
            $found = self::repeatPast($child, $limit, $whole);
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }

    /**
     * An atom under the option the engine must read it with, where that is
     * not the pattern's own: "(?i:b)" in a pattern without i, "(?-s:.)" in
     * one with s.
     */
    private function scoped(string $atom, string $flag, bool $wanted): string
    {
        if ($wanted === str_contains($this->engineFlags, $flag)) {
            return $atom;
        }

        return '(?'.($wanted ? '' : '-').$flag.':'.$atom.')';
    }

    private function caseScoped(string $atom, bool $caseless): string
    {
        return $this->scoped($atom, 'i', $caseless && $this->unicode);
    }

    /**
     * A caseless literal without u, each ASCII letter written with both
     * its cases: "ab" is "[aA][bB]". PCRE gives no other byte a second
     * case, where the engines fold "k" with the Kelvin sign and "s" with
     * the long s under "(?i)".
     */
    private function spelledLiteral(string $value): string
    {
        $written = '';
        $run = '';
        foreach (Bytes::split($value) as $byte) {
            if (!Ascii::isAlpha($byte)) {
                $run .= $byte;

                continue;
            }

            $written .= ('' === $run ? '' : $this->escape($run)).'['.$byte.($byte ^ ' ').']';
            $run = '';
            $this->noteCaseSpelled();
        }

        return $written.('' === $run ? '' : $this->escape($run));
    }

    /**
     * A caseless class without u, written with the characters PCRE takes
     * for it, as the running PCRE says: "[a-f]" is "[A-Fa-f]". A class
     * that takes every byte above ASCII, as a negated one does, is
     * written by the ASCII characters it leaves out. The class is read
     * without "xx": PHP reads the modifier x given twice as x once, and
     * the inline "(?xx)" is refused before a class is.
     */
    private function spelledClass(CharClassNode $node): string
    {
        $text = substr($this->source, $node->getStartPosition(), $node->getEndPosition() - $node->getStartPosition());
        if (self::holds($node, UnicodePropNode::class)) {
            return $this->unsupported('A class that holds a property under /i without u cannot be carried into '.$this->engine->label().': add u.', $node);
        }

        $set = ClassSetProvider::query($text, false, 'i', '', false);
        if (null === $set) {
            return $this->unsupported('PCRE cannot tell which characters '.$text.' matches under /i.', $node);
        }

        $this->noteCaseSpelled();
        $ascii = CharSet::range(0x00, 0x7F);
        $high = CharSet::range(0x80, 0xFF);
        if ($high->subtract($set)->isEmpty()) {
            $left = $ascii->subtract($set);

            return $left->isEmpty() ? '(?s:.)' : '[^'.self::rangesOf($left->ranges).']';
        }

        return $set->isEmpty() ? self::NO_CHARACTER : '['.self::rangesOf($set->ranges).']';
    }

    /**
     * Whether a member of a class is a set with letters whose other case
     * PCRE leaves out where the set does.
     */
    private static function holdsLettersOfOneCase(NodeInterface $member): bool
    {
        return $member instanceof UnicodePropNode
            || ($member instanceof CharTypeNode && \in_array($member->value, ['w', 'W'], true))
            || ($member instanceof PosixClassNode && !\in_array(ltrim($member->class, '^'), ['blank', 'cntrl', 'digit', 'punct', 'space'], true));
    }

    /**
     * Whether PCRE takes more characters for the class under /i than
     * without it. A class it cannot be asked about is taken to.
     */
    private function foldsCase(CharClassNode $node): bool
    {
        $text = substr($this->source, $node->getStartPosition(), $node->getEndPosition() - $node->getStartPosition());
        $sensitive = ClassSetProvider::query($text, true, '', '', true);
        $caseless = ClassSetProvider::query($text, true, 'i', '', true);

        return null === $sensitive || null === $caseless || $sensitive->key() !== $caseless->key();
    }

    /**
     * A character written by its code point, outside a class with the
     * case rule in force where it stands.
     */
    private function character(int $codePoint): string
    {
        $printed = self::codePoint($codePoint);
        if ($this->inCharClass) {
            return $printed;
        }

        if ($this->caseless && !$this->unicode) {
            if ($codePoint > 0x7F || !Ascii::isAlpha(\chr($codePoint))) {
                return $printed;
            }

            $this->noteCaseSpelled();

            return '['.$printed.self::codePoint($codePoint ^ 0x20).']';
        }

        return $this->caseScoped($printed, $this->caseless);
    }

    /**
     * "\d", "\s" or "\w", or its complement, as PCRE reads it without u:
     * in ASCII, the vertical tab a space. Go's "\d" and "\w" are those;
     * its "\s" leaves the vertical tab out, and Rust's three read Unicode.
     * The POSIX classes of both read ASCII, and "[:space:]" takes the
     * vertical tab.
     */
    private function asciiType(string $type): string
    {
        $lower = Ascii::lower($type);
        $negated = $lower !== $type;
        if ('s' !== $lower && $this->engine->readsTypesInAscii()) {
            return '\\'.$type;
        }

        if ('s' === $lower && $this->engine->readsTypesInAscii()) {
            $this->context->addNote('Wrote \\'.$type.' as a POSIX class: PCRE takes the vertical tab for a space, which Go\'s \s leaves out.');
        } else {
            $this->noteAsciiTypes();
        }

        if ('d' === $lower && !$negated) {
            return $this->inCharClass ? '0-9' : '[0-9]';
        }

        $class = '[:'.($negated ? '^' : '').['d' => 'digit', 's' => 'space', 'w' => 'word'][$lower].':]';

        return $this->inCharClass ? $class : '['.$class.']';
    }

    /**
     * "\d", "\s" or "\w", or its complement, as PCRE reads it under u,
     * which PHP compiles with UCP: the decimal digits, the spaces "\h" and
     * "\v" take, and the letters, the numbers and the underscore, with the
     * combining marks and the connector punctuation from PCRE2 10.43, as
     * the running PCRE says.
     */
    private function unicodeType(string $type, CharTypeNode $node): string
    {
        $lower = Ascii::lower($type);
        $negated = $lower !== $type;
        if ('d' === $lower) {
            return $negated ? '\P{Nd}' : '\p{Nd}';
        }

        if ('s' === $lower) {
            $spaces = CharSet::fromRanges(self::SPACE_RANGES);
            if (!$this->inCharClass) {
                return '['.($negated ? '^' : '').self::rangesOf($spaces->ranges).']';
            }

            return self::rangesOf(($negated ? CharSet::universe(true)->subtract($spaces) : $spaces)->ranges);
        }

        $word = $this->unicodeWord();
        if (!$this->inCharClass) {
            return $this->caseScoped('['.($negated ? '^' : '').$word.']', false);
        }

        if (!$negated) {
            return $word;
        }

        return $this->engine->nestsClasses() ? '[^'.$word.']' : $this->unsupported('Go regexp has no class inside a class to write "\W" under u with.', $node);
    }

    /**
     * What "\w" matches under u, written for a class.
     */
    private function unicodeWord(): string
    {
        return $this->context->wordTakesMarks ? '\p{L}\p{N}_\p{Mn}\p{Pc}' : '\p{L}\p{N}_';
    }

    /**
     * A POSIX class as PCRE reads it under u, which PHP compiles with UCP,
     * where both engines read it in ASCII.
     */
    private function unicodePosixClass(PosixClassNode $node): string
    {
        $this->refuseAPosixClassOfNoProperty($node, $this->engine->label());
        $this->context->addNote('Wrote [:'.$node->class.':] with the characters PCRE reads it as under u: '.$this->engine->label().' reads it in ASCII.');
        $name = ltrim($node->class, '^');
        $negated = $name !== $node->class;
        $ranges = match ($name) {
            'ascii' => [[0x00, 0x7F]],
            'blank' => self::HORIZONTAL_SPACE_RANGES,
            'cntrl' => [[0x00, 0x1F], [0x7F, 0x9F]],
            'space' => self::SPACE_RANGES,
            default => null,
        };
        if (null !== $ranges) {
            $set = CharSet::fromRanges($ranges);

            return self::rangesOf(($negated ? CharSet::universe(true)->subtract($set) : $set)->ranges);
        }

        $property = ['alpha' => 'L', 'digit' => 'Nd', 'lower' => 'Ll', 'upper' => 'Lu'][$name] ?? null;
        if (null !== $property) {
            if ($this->caseless && \in_array($name, ['lower', 'upper'], true)) {
                $this->refuseACaseProperty($node);
            }

            return ($negated ? '\P{' : '\p{').$property.'}';
        }

        $members = match ($name) {
            'alnum' => '\p{L}\p{N}',
            'punct' => '\p{P}'.self::rangesOf([[0x24, 0x24], [0x2B, 0x2B], [0x3C, 0x3E], [0x5E, 0x5E], [0x60, 0x60], [0x7C, 0x7C], [0x7E, 0x7E]]),
            default => $this->unicodeWord(),
        };
        if (!$negated) {
            return $members;
        }

        return $this->engine->nestsClasses() ? '[^'.$members.']' : $this->unsupported('Go regexp has no class inside a class to write "[:'.$node->class.':]" under u with.', $node);
    }

    /**
     * What "\h" or "\v" matches: the characters PCRE reads under u, the
     * bytes it takes without u.
     *
     * @return list<array{int, int}>
     */
    private function spaces(string $type): array
    {
        if ('h' === $type) {
            return $this->unicode ? self::HORIZONTAL_SPACE_RANGES : self::BYTE_HORIZONTAL_SPACE_RANGES;
        }

        return $this->unicode ? self::VERTICAL_SPACE_RANGES : self::BYTE_VERTICAL_SPACE_RANGES;
    }

    /**
     * The property of a node as the engine names it, and whether the node
     * negates it, as "\P{L}" and "\p{^L}" do.
     *
     * @return array{string, bool}
     */
    private function named(UnicodePropNode $node): array
    {
        $prop = $node->hasBraces ? trim($node->prop, '{}') : $node->prop;
        $negated = str_starts_with($prop, '^');
        $prop = ltrim($prop, '^');
        if ('' === $prop) {
            $this->unsupported('Empty Unicode property is not supported in '.$this->engine->label().'.', $node);
        }

        return [$this->property($prop, $node), $negated];
    }

    /**
     * The categories Go writes PCRE's "\p{C}" or "\p{Cn}" by, as the items
     * of a class; null for another property, and for Rust, which reads
     * both as PCRE does.
     *
     * Go names no unassigned character before 1.25, and its "\p{C}" holds
     * them from 1.25 and not before: neither name is written. PCRE's
     * "\p{C}" is every character none of the six other categories takes,
     * and its "\p{Cn}" every character neither they nor the controls, the
     * formats, the private use and the surrogates take, each of which
     * every Go names alike.
     */
    private function assignedBesides(string $name): ?string
    {
        if (LinearTimeEngine::Go !== $this->engine || !\in_array($name, ['C', 'Cn'], true)) {
            return null;
        }

        return '\p{L}\p{M}\p{N}\p{P}\p{S}\p{Z}'.('Cn' === $name ? '\p{Cc}\p{Cf}\p{Co}\p{Cs}' : '');
    }

    /**
     * A property as the engine names it. PCRE2 reads a bare script name as
     * its Script_Extensions (its Script before 10.40) and "sc:" as its
     * Script, and a name loosely. Go knows the general categories by
     * their short names and the scripts, never the extensions; Rust knows
     * both, "\p{scx=Greek}". Common and Inherited are their Script either
     * way in PCRE2.
     */
    private function property(string $prop, UnicodePropNode $node): string
    {
        $separator = strcspn($prop, ':=');
        if ($separator === \strlen($prop)) {
            $category = JavaScriptProperties::javaScriptName($prop);
            if (null !== $category) {
                // Rust's text holds no surrogate, and it names none. Go's "C"
                // and "Cn" are written by assignedBesides().
                if (1 !== LibraryPcre::match(self::GENERAL_CATEGORIES, $category) || (LinearTimeEngine::Rust === $this->engine && 'Cs' === $category)) {
                    return $this->unsupported('Unsupported Unicode property in '.$this->engine->label().': '.$prop.'.', $node);
                }

                return $category;
            }

            $script = ScriptNames::javaScriptName($prop);
            if (null === $script) {
                return $this->unsupported('Unsupported Unicode property in '.$this->engine->label().': '.$prop.'.', $node);
            }

            return $this->script($script, !$this->context->scriptsAlone, $node);
        }

        $name = ScriptNames::looseKey(substr($prop, 0, $separator));
        $extensions = \in_array($name, ['scx', 'scriptextensions'], true);
        if (!$extensions && !\in_array($name, ['sc', 'script'], true)) {
            return $this->unsupported('Unsupported Unicode property in '.$this->engine->label().': '.$prop.'.', $node);
        }

        $script = ScriptNames::javaScriptName(substr($prop, $separator + 1));
        if (null === $script) {
            return $this->unsupported('The script '.substr($prop, $separator + 1).' has no name in '.$this->engine->label().'.', $node);
        }

        return $this->script($script, $extensions, $node);
    }

    /**
     * A script as the engine names it. Neither names Unknown, the script of
     * the characters no script takes: both refuse to compile it.
     */
    private function script(string $script, bool $extensions, UnicodePropNode $node): string
    {
        if ('Unknown' === $script) {
            return $this->unsupported('The script Unknown has no name in '.$this->engine->label().'.', $node);
        }

        // Rust regex reads Unicode 15 up to 1.10 and Unicode 16 from 1.11.
        // Go reads Unicode 15 from 1.21 to 1.26, and its releases 1.25 and
        // 1.26 refuse, in any spelling, a name that holds an underscore and
        // SignWriting, the one name with a capital letter past its first.
        $added = ScriptNames::addedIn($script);
        $refusal = match (true) {
            null !== $this->release && 17 === $added => 'The script '.$script.' came with Unicode 17, which no released Rust regex knows.',
            null !== $this->release && 16 === $added && !$this->release->readsUnicode16() => 'The script '.$script.' came with Unicode 16, which Rust regex reads from 1.11: write the pattern for regex 1.11 or later.',
            null === $this->release && null !== $added => \sprintf('The script %s came with Unicode %d, which Go 1.21 to 1.26 do not know: they read Unicode 15.', $script, $added),
            null === $this->release && str_contains($script, '_') => 'Go 1.25 and 1.26 refuse the script '.$script.', as every script whose name holds an underscore, however it is written.',
            null === $this->release && 'SignWriting' === $script => 'Go 1.25 and 1.26 refuse the script SignWriting, however it is written, as they do every script whose name holds an underscore.',
            default => null,
        };
        if (null !== $refusal) {
            return $this->unsupported($refusal, $node);
        }

        if (!$extensions || \in_array($script, ['Common', 'Inherited'], true)) {
            return LinearTimeEngine::Go === $this->engine ? $script : 'sc='.$script;
        }

        if (LinearTimeEngine::Go === $this->engine) {
            return $this->unsupported('Go regexp knows the script of a character, never its script extensions, which PCRE2 reads for a bare script name from 10.40: write \p{sc:'.$script.'} for the script alone.', $node);
        }

        return 'scx='.$script;
    }

    private function warnOfAnEnd(NodeInterface $node, string $what, string $advice): void
    {
        if ($this->warnedOfAnEnd) {
            return;
        }

        $this->warnedOfAnEnd = true;
        $this->context->addLastWarning(\sprintf('%s at offset %d also matches before a newline that ends the subject, where %s reads the end alone and has no lookahead to say more: the two differ on a subject that ends with a newline. %s', $what, $node->getStartPosition(), $this->engine->label(), $advice));
    }

    private function warnOfALineStart(NodeInterface $node): void
    {
        if ($this->warnedOfALineStart) {
            return;
        }

        $this->warnedOfALineStart = true;
        $this->context->addLastWarning(\sprintf('Under m "^" at offset %d does not match after a newline that ends the subject, where %s reads a line start there: the two differ on a subject that ends with a newline.', $node->getStartPosition(), $this->engine->label()));
    }

    private function noteCaseSpelled(): void
    {
        $this->context->addNote('Spelled /i out: each letter is written with every case it matches, as [aA]. Without u PCRE folds the ASCII letters alone, where '.$this->engine->label().' folds Unicode; under u both do, and "(?i)" is written.');
    }

    private function noteAsciiTypes(): void
    {
        $this->context->addNote('Wrote \d, \w, \s and \b for ASCII: without u PCRE reads them in ASCII, where '.$this->engine->label().' reads Unicode.');
    }

    private function escape(string $value): string
    {
        $meta = $this->inCharClass ? self::CHAR_CLASS_META : self::META_CHARACTERS;
        $result = '';
        foreach (Bytes::split($value) as $byte) {
            $ord = \ord($byte);
            if (isset($meta[$byte])) {
                $result .= '\\'.$byte;
            } elseif ($ord < 0x20 || 0x7F === $ord) {
                $result .= self::codePoint($ord);
            } else {
                $result .= $byte;
            }
        }

        return $result;
    }

    /**
     * The quantifier without its lazy mark. A count is written from its
     * bounds: Go reads one with a leading zero, "{01}", as text.
     */
    private function writtenQuantifier(QuantifierNode $node): string
    {
        $bounds = $node->bounds;
        if (null === $bounds || !str_starts_with($node->quantifier, '{')) {
            return $this->normalizeQuantifier($node->quantifier);
        }

        return '{'.$bounds->min.($bounds->min === $bounds->max ? '' : ','.($bounds->max ?? '')).'}';
    }

    /**
     * The ranges of a set, written inside a class: joined by "-", a letter
     * or a digit as itself, anything else as an escape.
     *
     * @param list<array{int, int}> $ranges
     */
    private static function rangesOf(array $ranges): string
    {
        $written = '';
        foreach ($ranges as [$from, $to]) {
            $written .= self::classCharacter($from).($to > $from + 1 ? '-' : '').($to > $from ? self::classCharacter($to) : '');
        }

        return $written;
    }

    private static function classCharacter(int $codePoint): string
    {
        if ($codePoint < 0x20 || $codePoint > 0x7E) {
            return self::codePoint($codePoint);
        }

        return (isset(self::CHAR_CLASS_META[\chr($codePoint)]) ? '\\' : '').\chr($codePoint);
    }

    private static function codePoint(int $codePoint): string
    {
        return match (true) {
            0x09 === $codePoint => '\t',
            0x0A === $codePoint => '\n',
            0x0C === $codePoint => '\f',
            0x0D === $codePoint => '\r',
            $codePoint <= 0xFF => '\x'.Ascii::upper(str_pad(dechex($codePoint), 2, '0', \STR_PAD_LEFT)),
            default => '\x{'.Ascii::upper(dechex($codePoint)).'}',
        };
    }

    /**
     * @param class-string<NodeInterface> $class
     */
    private static function holds(NodeInterface $node, string $class): bool
    {
        if ($node instanceof $class) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::holds($child, $class)) {
                return true;
            }
        }

        return false;
    }
}
