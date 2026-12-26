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

namespace PHPRegex\Transpiler\Target;

use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Automata\Transform\NewlineSequencePossession;
use PHPRegex\Automata\Transform\ZeroRepeatReading;
use PHPRegex\Parser\AbstractNodeVisitor;
use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\Analysis\InertCommitments;
use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ClassSetOperationNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\Syntax\Delimiters;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\TranspileContext;

/**
 * What every target's compiler needs, whatever dialect it writes.
 *
 * The dialects differ in almost everything they emit, so only what they
 * genuinely share lives here: the context they compile against, how they
 * refuse a construct, the options in force where the printer stands (a
 * pattern's flags, then each "(?flags)" up to the end of its group), the
 * swap of greedy and lazy under /U, a repeated assertion read once, the
 * spaces PCRE reads under u, and the warning a set gets where PCRE takes a
 * byte for it and the target a character.
 *
 * @extends AbstractNodeVisitor<string>
 *
 * @internal
 */
abstract class AbstractTargetPrinter extends AbstractNodeVisitor
{
    /**
     * What "\s" matches under u, which PHP reads with UCP: "\h" and "\v"
     * together, the same characters in every PCRE2, written for a class.
     */
    protected const UNICODE_SPACES = '\t-\r \x85\xA0\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000';

    /**
     * What "\h" matches under u, written for a class.
     */
    protected const HORIZONTAL_SPACES = '\x09\x20\xA0\u1680\u180E\u2000-\u200A\u202F\u205F\u3000';

    /**
     * What "\v" matches under u, written for a class.
     */
    protected const VERTICAL_SPACES = '\x0A-\x0D\x85\u2028\u2029';

    /**
     * What "\h", "\v" and "\s" match under u, as ranges.
     */
    protected const HORIZONTAL_SPACE_RANGES = [[0x09, 0x09], [0x20, 0x20], [0xA0, 0xA0], [0x1680, 0x1680], [0x180E, 0x180E], [0x2000, 0x200A], [0x202F, 0x202F], [0x205F, 0x205F], [0x3000, 0x3000]];
    protected const VERTICAL_SPACE_RANGES = [[0x0A, 0x0D], [0x85, 0x85], [0x2028, 0x2029]];
    protected const SPACE_RANGES = [[0x09, 0x0D], [0x20, 0x20], [0x85, 0x85], [0xA0, 0xA0], [0x1680, 0x1680], [0x180E, 0x180E], [0x2000, 0x200A], [0x2028, 0x2029], [0x202F, 0x202F], [0x205F, 0x205F], [0x3000, 0x3000]];

    /**
     * What a refusal says to write instead of a construct the target lacks.
     */
    protected const INSTEAD_OF_A_KEEP = ' Capture what follows it and read the group, as "a(b)" for "a\Kb".';
    protected const INSTEAD_OF_THE_SEARCH_START = ' Where it opens the pattern, write the A flag instead, as "/a/A" for "/\Ga/".';
    protected const INSTEAD_OF_A_CONDITION = ' Write each case as an alternative, as "(?:(a)b|c)" for "(a)?(?(1)b|c)".';
    protected const INSTEAD_OF_A_CONDITION_ON_AN_ASSERTION = ' Write each case after the assertion or its opposite, as "(?:(?=a)ab|(?!a)c)" for "(?(?=a)ab|c)".';
    protected const INSTEAD_OF_A_DEFINITION = ' Write the pattern of each group it defines where the group is called, unless the group calls itself.';
    protected const INSTEAD_OF_A_BRANCH_RESET = ' Write "(?:(a)|(b))" for "(?|(a)|(b))", and read the group that matched.';

    /**
     * The bytes "\h" takes without u, written for a class: a target reading
     * the subject as Latin-1, one character per byte, takes the same.
     */
    private const BYTE_HORIZONTAL_SPACES = '\x09\x20\xA0';

    /**
     * The bytes "\v" takes without u, written for a class.
     */
    private const BYTE_VERTICAL_SPACES = '\x0A-\x0D\x85';

    /**
     * What a POSIX class takes under u, which PHP reads with UCP: each a
     * property, by its name, or the characters of a range. The others are
     * refused.
     */
    private const UNICODE_POSIX_CLASSES = [
        'alnum' => ['L', 'N'],
        'alpha' => ['L'],
        'ascii' => [[0x00, 0x7F]],
        'blank' => self::HORIZONTAL_SPACE_RANGES,
        'cntrl' => [[0x00, 0x1F], [0x7F, 0x9F]],
        'digit' => ['Nd'],
        'lower' => ['Ll'],
        'punct' => ['P', [0x24, 0x24], [0x2B, 0x2B], [0x3C, 0x3E], [0x5E, 0x5E], [0x60, 0x60], [0x7C, 0x7C], [0x7E, 0x7E]],
        'space' => self::SPACE_RANGES,
        'upper' => ['Lu'],
        'word' => ['L', 'N', [0x5F, 0x5F]],
    ];

    private const LOOKAROUNDS = [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative];

    /**
     * Why a group repeated no time PCRE2 reads to choose where a match
     * starts is refused: the targets skip it.
     */
    private const ZERO_REPEAT_MOVING_THE_START = 'A group repeated no time that holds, in an alternative after its first, a repeat from zero without bound, an anchor, an assertion or a positive lookahead cannot be carried into this target: PCRE2 reads that alternative as the item the pattern opens with, "/(?:x|.*){0}a/" finding nothing in "ba", where the target finds "a".';

    /**
     * Whether /i holds where the printer stands.
     */
    protected bool $caseless = false;

    /**
     * Whether /s holds where the printer stands: the dot takes "\n".
     */
    protected bool $dotAll = false;

    /**
     * Whether /m holds where the printer stands: "^" and "$" read lines.
     */
    protected bool $multiline = false;

    /**
     * Whether /U holds where the printer stands: greedy and lazy swap.
     */
    protected bool $ungreedy = false;

    /**
     * Whether /D is set: "$" reads the end of the subject alone.
     */
    protected bool $dollarEndOnly = false;

    /**
     * Whether the pattern has u, which PHP compiles with UCP: "\d", "\s",
     * "\w" and "\b" read Unicode.
     */
    protected bool $unicode = false;

    /**
     * The pattern's own flags.
     */
    protected string $patternFlags = '';

    /**
     * The possessive quantifiers and atomic groups of the pattern that
     * commit to nothing, by where they start: printed plain where the
     * target has neither.
     */
    protected InertCommitments $inert;

    /**
     * Whether an inline "(?xx)" holds where the printer stands: PCRE leaves
     * out the spaces and tabs of a class, which the tree no longer holds.
     */
    protected bool $extendedMore = false;

    /**
     * Whether the body PCRE reads, delimiters left out, is valid UTF-8: u
     * refuses one that is not.
     */
    private bool $bodyIsUtf8 = true;

    /**
     * The pattern under u with each byte above 0x7F of its body read as a
     * plain letter: what PCRE thinks of the rest once the characters are
     * written as UTF-8. A tree without its spelling reads as an empty body.
     */
    private string $asciiUnderU = '//u';

    /**
     * The body PCRE reads, delimiters left out.
     */
    private string $body = '';

    /**
     * The bytes above 0x7F the body writes, where the pattern has no u.
     */
    private WrittenBytes $bytes;

    /**
     * How the pattern, which has a class of bytes above 0x7F, takes the
     * characters of a subject whole; null where it does not, or has none.
     */
    private ?WholeCharacters $wholeCharacters = null;

    /**
     * Where the first "\B" or negative lookaround that may hold inside a
     * character stands, if any.
     */
    private ?int $heldInside = null;

    /**
     * Whether the pattern has its warning on a set that takes a byte, or
     * its note where it takes characters whole.
     */
    private bool $saidOfASet = false;

    /**
     * The tree being printed, whose groups a relative reference counts.
     */
    private ?NodeInterface $root = null;

    /**
     * The groups of the tree, numbered once a relative reference asks.
     */
    private ?GroupIndex $groupIndex = null;

    public function __construct(protected readonly TranspileContext $context)
    {
        $this->inert = new InertCommitments();
        $this->bytes = new WrittenBytes('');
    }

    #[\Override]
    public function visitExtendedCharClass(ExtendedCharClassNode $node): string
    {
        return $this->unsupported('Perl extended character classes "(?[...])" are not supported by this target.', $node);
    }

    #[\Override]
    public function visitClassSetOperation(ClassSetOperationNode $node): string
    {
        return $this->unsupported('Perl extended character classes "(?[...])" are not supported by this target.', $node);
    }

    /**
     * Whether the group is a bare "(?flags)", which sets its flags for what
     * follows it up to the end of the enclosing group, the alternatives
     * after it included. "(?i:)" holds the same empty child one byte longer.
     */
    public static function isBareOptionSetting(NodeInterface $node): bool
    {
        return $node instanceof GroupNode
            && GroupType::InlineFlags === $node->type
            && $node->getEndPosition() - $node->getStartPosition() === \strlen((string) $node->flags) + 3;
    }

    /**
     * The node as the pattern writes it.
     */
    protected function textOf(NodeInterface $node): string
    {
        return substr($this->body, $node->getStartPosition(), $node->getEndPosition() - $node->getStartPosition());
    }

    /**
     * Refuses a property of one case under i, by its short name.
     *
     * @throws TranspileException
     */
    protected function refuseACaseProperty(?string $property, string $target, NodeInterface $node): void
    {
        if ($this->caseless && \in_array($property, ['Lu', 'Ll', 'Lt'], true)) {
            $this->unsupported('A case property under /i cannot be carried into '.$target.': PCRE2 reads \p{Lu}, \p{Ll} and \p{Lt} as any cased letter from 10.45 and as themselves before.', $node);
        }
    }

    /**
     * Refuse a construct the target has no way to express.
     *
     * @throws TranspileException
     */
    protected function unsupported(string $message, NodeInterface $node): string
    {
        throw new TranspileException(
            $message,
            $node->getStartPosition(),
            $this->context->snippetSource(),
        );
    }

    /**
     * Read the options the pattern sets for its whole length.
     *
     * @throws TranspileException when PCRE2 reads a group repeated no time
     *                            the target skips
     */
    protected function enterPattern(RegexNode $node): void
    {
        $this->patternFlags = $node->flags;
        $this->caseless = str_contains($node->flags, 'i');
        $this->dotAll = str_contains($node->flags, 's');
        $this->multiline = str_contains($node->flags, 'm');
        $this->ungreedy = str_contains($node->flags, 'U');
        $this->dollarEndOnly = str_contains($node->flags, 'D');
        $this->unicode = str_contains($node->flags, 'u');
        $this->bodyIsUtf8 = mb_check_encoding($node->source ?? $this->context->sourcePattern, 'UTF-8');
        $body = $this->body = $node->source ?? '';
        $this->asciiUnderU = $node->delimiter.(LibraryPcre::replace('/[\x80-\xFF]/', 'x', $body) ?? $body).Delimiters::closing($node->delimiter).$node->flags.'u';
        $this->root = $node->pattern;
        $this->groupIndex = null;
        $this->inert = InertCommitments::of($node, $this->context->pcre);
        $this->bytes = new WrittenBytes($body);
        $read = !$this->unicode && null !== NodeFinder::findFirst($node->pattern, static fn (NodeInterface $inside): bool => $inside instanceof CharClassNode && null !== WrittenBytes::firstIn($inside))
            ? WholeCharacters::takenBy($node, $this->context->pcre)
            : null;
        $this->wholeCharacters = true === $read?->taken ? $read : null;
        $this->heldInside = null !== NodeFinder::findFirst($node->pattern, static fn (NodeInterface $inside): bool => $inside instanceof AssertionNode ? 'B' === $inside->value : $inside instanceof GroupNode && (GroupType::LookaheadNegative === $inside->type || GroupType::LookbehindNegative === $inside->type))
            ? InsideACharacter::firstHeld($node, $this->context->pcre, $this->answersOnly())
            : null;

        // PCRE2 reads the second alternative of a group repeated no time as
        // the item the pattern opens with, where the target skips the group.
        $repeat = ZeroRepeatReading::repeatMovingTheStart($node->pattern);
        if (null !== $repeat) {
            $this->unsupported(self::ZERO_REPEAT_MOVING_THE_START, $repeat);
        }

        $this->warnOfARepeatMadePossessive($node);
    }

    /**
     * Warn of a match PCRE2 misses by the characters it looks for before it
     * runs the pattern: "/(?=a)b?A/i" finds nothing in "a", where JavaScript
     * and Python find it. Such a pattern is not refused, most subjects being
     * read alike. "(*NO_START_OPT)", which has PCRE2 find the match, is for
     * the pattern PHP runs: no target takes a verb.
     *
     * Called once the pattern is printed: one the target refuses for its
     * lookarounds is not walked.
     */
    protected function warnOfAMissedStart(RegexNode $node): void
    {
        $missed = MissedStart::of($node, $this->context->pcre);
        if (null === $missed) {
            return;
        }

        [$item, $character, $read] = $missed;
        $written = $this->textOf($item);
        $required = null === $character ? null : ($character > 0x20 && $character < 0x7F ? \chr($character) : \sprintf('\x%02X', $character));
        $this->context->addLastWarning(match (true) {
            $item instanceof QuantifierNode => \sprintf('PCRE2 10.34 to 10.39 looks for the "%s" of "%s" at offset %d in that case alone, and this target reads either: it finds a match PCRE2 may miss, one that holds the other case. PCRE2 finds it too in a pattern that opens with "(*NO_START_OPT)", or that repeats "(?:%s)".', $required, $written, $item->startPosition, $this->textOf($item->node)),
            null === $required => \sprintf('PCRE2 starts a match only at a character it reads in "%s" at offset %d, and this target starts one anywhere: it finds a match PCRE2 may miss, one that starts at another character. PCRE2 finds it too in a pattern that opens with "(*NO_START_OPT)".', $written, $item->startPosition),
            default => \sprintf('PCRE2 starts a match only at the character "%s" at offset %d asserts, and looks past it for the "%s" the pattern requires, and this target does neither: it finds a match PCRE2 may miss, one where a single character is both. PCRE2 finds it too in a pattern that opens with "(*NO_START_OPT)".', $written, $item->startPosition, $required),
        }.($read ? '' : ' Whether the pattern has such a match was not read: its sets hold too many ranges of characters together.'));
    }

    /**
     * Warn of a lookbehind the JIT of PCRE2, which PHP runs a pattern with
     * unless "pcre.jit" is off, reads as if nothing followed it.
     */
    protected function warnOfALookbehindCutByTheJit(RegexNode $node): void
    {
        $cut = LookbehindUnderTheJit::firstCut($node, $this->context->pcre);
        if (null === $cut) {
            return;
        }

        [$lookbehind, $item] = $cut;
        $this->context->addLastWarning(\sprintf('In the lookbehind "%s" at offset %d the JIT of PCRE2 10.43 and later reads "%s" at offset %d as if the subject ended with the text behind, and this target reads on: the two may differ. PCRE2 reads on too in a pattern that opens with "(*NO_JIT)".', $this->textOf($lookbehind), $lookbehind->startPosition, $this->textOf($item), $item->getStartPosition()));
    }

    /**
     * The tree to print for an engine without possessive quantifiers or
     * atomic groups: those that keep something from what follows them are
     * written with lookaheads, and those left in place are inert, for
     * plainCommitment(), or have no such form.
     */
    protected function withLookaheads(RegexNode $node): NodeInterface
    {
        [$pattern, $written] = LookaheadCommitments::rewrite($node, $this->inert, $this->context->pcre);
        foreach ($written as $what) {
            $this->context->addNote('Wrote '.$what.' in another form, which still gives back nothing it matched.');
        }

        return $pattern;
    }

    /**
     * "\R", which is an atomic group: "\r\n" first, which it keeps, then one
     * vertical space. Printed plain unless a "\n" may follow it.
     */
    protected function lineBreak(CharTypeNode $node): string
    {
        $spaces = '['.$this->spaceSet('v').']';
        if ($this->inert->isInertAtomic($node->getStartPosition())) {
            return $this->plainCommitment('(?:\r\n|'.$spaces.')', '\R');
        }

        $this->context->addNote('Wrote \R in another form, which still keeps "\r\n" whole.');

        return '(?:\r\n|(?!\r\n)'.$spaces.')';
    }

    /**
     * The pattern printed, "\A" before it under the A flag.
     */
    protected function printFromTheStart(NodeInterface $pattern): string
    {
        $printed = $pattern->accept($this);
        if (!str_contains($this->patternFlags, 'A')) {
            return $printed;
        }

        $this->context->addNote('Wrote /A as "\A" before the pattern. The two agree on one search from the start of the subject: A holds a search from an offset, and each further one of preg_match_all(), preg_replace() or preg_split(), to the place it starts at, where "\A" matches nothing.');

        return '\A'.($pattern instanceof AlternationNode ? '(?:'.$printed.')' : $printed);
    }

    protected function plainCommitment(string $printed, string $what): string
    {
        $this->context->addNote('Printed '.$what.' without its commitment: nothing that follows it can take back what it matched.');

        return $printed;
    }

    /**
     * The options in force, to be restored where a group ends.
     *
     * @return array{bool, bool, bool, bool, bool}
     */
    protected function scope(): array
    {
        return [$this->caseless, $this->dotAll, $this->multiline, $this->ungreedy, $this->extendedMore];
    }

    /**
     * @param array{bool, bool, bool, bool, bool} $scope
     */
    protected function restoreScope(array $scope): void
    {
        [$this->caseless, $this->dotAll, $this->multiline, $this->ungreedy, $this->extendedMore] = $scope;
    }

    /**
     * Apply an inline "(?flags)" and say whether the target carries every
     * letter it holds: a leading "^" unsets i, m, s and x, then the letters
     * before "-" are set and those after it unset. "x" is applied by the
     * parser, so a target that takes it has nothing left to do; "xx" only
     * goes through where the target says so, and a letter the target does
     * not list never does. "xx" holds until "x" is set without it or unset.
     *
     * @param string $carried the letters the target can carry
     */
    protected function applyInlineFlags(string $flags, string $carried, bool $doubleExtended = false): bool
    {
        if ('' !== trim($flags, '^-'.$carried) || (!$doubleExtended && str_contains($flags, 'xx'))) {
            return false;
        }

        if (str_starts_with($flags, '^')) {
            $this->caseless = $this->dotAll = $this->multiline = $this->extendedMore = false;
        }

        [$set, $unset] = explode('-', ltrim($flags, '^').'-', 3);
        $this->extendedMore = (str_contains($set, 'xx') || ($this->extendedMore && !str_contains($set, 'x'))) && !str_contains($unset, 'x');
        $this->caseless = (str_contains($set, 'i') || $this->caseless) && !str_contains($unset, 'i');
        $this->dotAll = (str_contains($set, 's') || $this->dotAll) && !str_contains($unset, 's');
        $this->multiline = (str_contains($set, 'm') || $this->multiline) && !str_contains($unset, 'm');
        $this->ungreedy = (str_contains($set, 'U') || $this->ungreedy) && !str_contains($unset, 'U');

        return true;
    }

    /**
     * A sequence's items one after the other. A numbered backreference
     * followed by a digit, as "\\1" before a "2" a dropped comment left
     * after it, is closed in a group: "\\12" would name group 12.
     *
     * @param list<NodeInterface> $children
     */
    protected function printSequence(array $children): string
    {
        $result = '';
        $reference = null;
        foreach ($children as $child) {
            $printed = $child->accept($this);
            if ('' === $printed) {
                continue;
            }

            if (null !== $reference && Ascii::isDigit($printed[0])) {
                $result = substr($result, 0, $reference).'(?:'.substr($result, $reference).')';
            }

            $reference = $child instanceof BackrefNode && 1 === LibraryPcre::match('/\\\\\d+$/', $printed) ? \strlen($result) : null;
            $result .= $printed;
        }

        return $result;
    }

    /**
     * The lazy mark of a quantifier: /U and "(?U)" swap greedy and lazy.
     */
    protected function lazySuffix(QuantifierNode $node): string
    {
        return (QuantifierType::Lazy === $node->type) !== $this->ungreedy ? '?' : '';
    }

    /**
     * A repeated assertion, or null for any other repeated item. PCRE reads
     * an assertion repeated as one that holds once, and one that may be
     * left out ("?", "*", "{0,n}") as none at all, but for the groups it
     * captures: those are refused, as the targets either reject a repeated
     * assertion or leave its groups unset.
     *
     * @throws TranspileException
     */
    protected function repeatedAssertion(QuantifierNode $node): ?string
    {
        $assertion = $node->node;
        $bounds = $node->bounds;
        if (!$assertion instanceof GroupNode || !\in_array($assertion->type, self::LOOKAROUNDS, true) || null === $bounds) {
            return null;
        }

        if ($bounds->min > 0) {
            return $assertion->accept($this);
        }

        if (self::holdsCapture($assertion->child)) {
            return $this->unsupported('A capturing group in an assertion that may be left out cannot be carried into this target: PCRE sets it whenever the assertion holds.', $node);
        }

        return '';
    }

    /**
     * Refuse a non-atomic assertion, "(*napla:...)" or "(?*...)": the
     * targets' assertions are atomic.
     *
     * @throws TranspileException
     */
    protected function refuseNonAtomic(GroupNode $node, string $target): void
    {
        if ('*' === $node->flags && \in_array($node->type, self::LOOKAROUNDS, true)) {
            $this->unsupported('Non-atomic assertions are not supported in '.$target.'.', $node);
        }
    }

    /**
     * A relative reference written with the number of the group it stands
     * for: PCRE counts the groups opened before the reference, "-1" the
     * last of them and "+1" the next one. "\g{-1}" or "\g-1" after one
     * group is "\g{1}", a condition's "-1" is "1"; any other reference is
     * returned as written.
     */
    protected function absoluteReference(BackrefNode $node): string
    {
        if (1 !== LibraryPcre::match('/^(\\\\g\{?+)?([+-])(\d++)\}?$/', $node->ref, $matches)) {
            return $node->ref;
        }

        $next = $this->groupIndex()?->nextNumberAt($node) ?? 0;
        // The parser refuses a reference past the groups, and "-0": a
        // number below 1 would be refused by the target's spelling.
        $number = '-' === $matches[2] ? $next - (int) $matches[3] : $next + (int) $matches[3] - 1;

        return '' === $matches[1] ? (string) $number : '\\g{'.$number.'}';
    }

    /**
     * The groups of the tree being printed, as PCRE numbers them.
     */
    protected function groupIndex(): ?GroupIndex
    {
        return null === $this->root ? null : $this->groupIndex ??= GroupIndex::of($this->root);
    }

    /**
     * Refuse a group name the target cannot take: under u PCRE names a
     * group with any letter or decimal digit, where the target takes an
     * identifier, which leaves some of those letters out.
     *
     * @param list<int> $nowhere code points the target takes nowhere in a name
     * @param list<int> $first   code points it takes in a name, but not first
     *
     * @throws TranspileException
     */
    protected function refuseAGroupName(GroupNode $node, string $target, array $nowhere, array $first = []): void
    {
        if (null === $node->name || 1 !== LibraryPcre::match('/[^\x00-\x7F]/', $node->name)) {
            return;
        }

        foreach (mb_str_split($node->name, 1, 'UTF-8') as $at => $character) {
            $codePoint = mb_ord($character, 'UTF-8');
            $starts = 0 === $at && \in_array($codePoint, $first, true);
            if ($starts || \in_array($codePoint, $nowhere, true)) {
                $this->unsupported(\sprintf('%s names a group with an identifier, which "%s" is not: U+%04X cannot %s one.', $target, $node->name, $codePoint, $starts ? 'start' : 'stand in'), $node);
            }
        }
    }

    /**
     * A class with members that are the complement of a set, as "\S" under
     * u in "[\S\d]", where the target has no class operation to write one:
     * "[\S\d]" is "(?:[\d]|[^spaces])", "[^\S\d]" is the characters in
     * every complemented set and none of the others, "(?:(?![\d])[spaces])".
     *
     * @param string                 $members     the other members, as the target writes them in a class
     * @param non-empty-list<string> $complements the sets the complemented members leave out, as written in a class
     */
    protected static function composedClass(string $members, array $complements, bool $negated): string
    {
        if (!$negated) {
            $parts = '' === $members ? [] : ['['.$members.']'];
            foreach ($complements as $complement) {
                $parts[] = '[^'.$complement.']';
            }

            return '(?:'.implode('|', $parts).')';
        }

        $last = array_pop($complements);
        $class = '' === $members ? '' : '(?!['.$members.'])';
        foreach ($complements as $complement) {
            $class .= '(?=['.$complement.'])';
        }

        return '(?:'.$class.'['.$last.'])';
    }

    /**
     * Without u PCRE reads bytes, where the targets read characters: a
     * multibyte character written whole stays that character, the PHP
     * string holding it as UTF-8 text. A byte above 0x7F on its own, as an
     * escape or as invalid UTF-8, has no equivalent there.
     *
     * @throws TranspileException
     */
    protected function refuseALoneByte(LiteralNode|CharLiteralNode $node): void
    {
        $lone = $node instanceof LiteralNode ? !mb_check_encoding($node->value, 'UTF-8') : $node->codePoint > 0x7F && !$this->bytes->isCharacter($node);
        if ($lone && !$this->unicode) {
            $this->refuseByte($node);
        }
    }

    /**
     * The items of a sequence, the bytes written one by one that make a
     * character read as that character.
     *
     * @param array<int, NodeInterface> $items
     *
     * @return list<NodeInterface>
     */
    protected function withWholeCharacters(array $items): array
    {
        return $this->unicode ? array_values($items) : $this->bytes->asCharacters($items, $this->caseless);
    }

    /**
     * How many characters the target reads for the node, at least and at
     * most, null where nothing bounds them.
     *
     * @return array{int, int|null}
     */
    protected function lengthInCharacters(NodeInterface $node): array
    {
        return ($this->unicode ? $node : $this->bytes->inCharacters($node))->accept(new LengthRangeCalculator(true));
    }

    /**
     * The characters PCRE2 takes for an atom, as the release the pattern is
     * read for reads it; null where the running one cannot tell. Under UTF
     * by PCRE2's own tables, not by those of the locale, which compare a
     * letter of ASCII alone under "i" and decide "[:ascii:]": the target
     * gives the letter both cases, by its own flag or as written, "[iI]" for
     * html and "(?-i:[Ii])" for Python, and "[:ascii:]" is ASCII there.
     *
     * @param string    $options   the options in force at the atom, as an inline group writes them
     * @param bool      $utf       whether the pattern reads UTF-8
     * @param bool|null $underFlag whether it does by u, which PHP compiles with UCP; as $utf when null
     */
    protected function charactersOf(string $atom, string $options, bool $utf, ?bool $underFlag = null): ?CharSet
    {
        $pcre = $this->context->pcre;
        $atom = ClassSetProvider::spelledFor($atom, $pcre);

        return null === $atom ? null : ClassSetProvider::query($atom, $utf, $options, '', $underFlag ?? $utf, $utf ? CharacterTables::BUILT_IN : $pcre?->locale, null, $pcre);
    }

    /**
     * What a class with bytes above 0x7F in it takes, in characters, for the
     * target to write: null where it holds no such byte, or u is on.
     *
     * Without u it takes one byte of a character, and the class has an
     * equivalent where it takes none of them, "[^\x80-\xFF]", and where it
     * takes them all and the whole pattern takes characters to their end.
     *
     * So does a property, alone or in a class, in a pattern that has such a
     * class and takes characters whole: without u it reads a byte as the
     * Latin-1 character of its value, and "\p{Nd}" takes the ten digits of
     * ASCII where the target, which reads characters, takes those of every
     * script.
     *
     * @throws TranspileException where the class has none
     */
    protected function classOfBytes(CharClassNode|UnicodePropNode $node): ?CharSet
    {
        if ($this->unicode) {
            return null;
        }

        $byte = $node instanceof CharClassNode ? WrittenBytes::firstIn($node) : null;
        if (null === $byte && (null === $this->wholeCharacters || [] === NodeFinder::findInstanceOf($node, UnicodePropNode::class))) {
            return null;
        }

        $written = $this->textOf($node);
        $set = $this->charactersOf($written, ($this->caseless ? 'i' : '').($this->extendedMore ? 'xx' : ''), false);
        if (null === $set) {
            return null;
        }

        $byte ??= $node;
        $bytes = CharSet::range(0x80, 0xFF);
        if ($set->intersect($bytes)->isEmpty()) {
            $this->context->addNote('Wrote "'.$written.'" by the characters it takes, all of them in ASCII.');

            return $set;
        }

        if (!$bytes->subtract($set)->isEmpty()) {
            if ($this->bytes->startsACharacter($byte)) {
                $this->unsupported('A multibyte character in a class has no equivalent in this target, which reads characters, not bytes: without the u flag PCRE reads each of its bytes as a member of its own. '.$this->utf8Advice(), $byte);
            }

            $this->refuseByte($byte);
        }

        if (null === $this->wholeCharacters) {
            $this->unsupported('A byte above 0x7F has no equivalent in this target, which reads characters, not bytes: without the u flag "'.$written.'" takes one byte of a character, and the match may stop inside it. '.$this->rangeAdvice(), $byte);
        }

        $this->saidOfASet = true;
        $this->context->addNote('Wrote "'.$written.'" with every character past ASCII for its bytes above 0x7F: '.$this->agreementOnUtf8());

        return $set->union(CharSet::range(0x80, 0x10FFFF));
    }

    /**
     * What "\h" or "\v" matches, written for a class: the characters PCRE
     * reads under u, the bytes it takes without u, as "\s" is written.
     */
    protected function spaceSet(string $type): string
    {
        if ('h' === $type) {
            return $this->unicode ? self::HORIZONTAL_SPACES : self::BYTE_HORIZONTAL_SPACES;
        }

        return $this->unicode ? self::VERTICAL_SPACES : self::BYTE_VERTICAL_SPACES;
    }

    /**
     * What "[:alnum:]" or "[:^alnum:]" names, for the target to write: each
     * a property, by its name, or the characters of a range.
     *
     * @throws TranspileException where no target says it
     *
     * @return list<string|array{int, int}>
     */
    protected function posixMembers(PosixClassNode $node, string $target): array
    {
        $name = ltrim($node->class, '^');
        if ($this->unicode && ('graph' === $name || 'print' === $name)) {
            // They leave out U+061C, U+180E and U+2066 to U+2069.
            $this->unsupported('Under u no property holds what PCRE reads [:'.$node->class.':] as, for '.$target.' to name: write the characters to match, as [!-~] for those of ASCII.', $node);
        }

        if ($this->unicode && 'xdigit' === $name) {
            $this->unsupported('Under u [:'.$node->class.':] takes the fullwidth digits and letters from PCRE2 10.43, and not before: write [0-9A-Fa-f], or the ranges to match.', $node);
        }

        $members = $this->unicode ? self::UNICODE_POSIX_CLASSES[$name] ?? [] : CharacterTables::builtIn()->bytesOf($name);
        if ([] === $members) {
            $this->unsupported('The POSIX class [:'.$node->class.':] is not supported in '.$target.'.', $node);
        }

        return 'word' === $name && $this->unicode && $this->context->wordTakesMarks() ? [...$members, 'Mn', 'Pc'] : $members;
    }

    /**
     * Warn of a set the printer writes, a dot, a type, a property or a
     * class with its members, that reaches past ASCII without u, where
     * PCRE takes one byte for a set and the target one character. The two
     * agree while the set stays in ASCII, and differ on a subject holding a
     * character outside it once the set reaches there: in PCRE, which
     * takes a byte above 0x7F for the dot, a negated class, "\D", "\W" and
     * "\S", and for "\h" and "\v", or in the target, which reads the
     * character where PCRE reads a byte as Latin-1 for a property. Such a
     * set is not refused, most patterns holding one and most subjects
     * being ASCII: the first one written is named, once per pattern.
     */
    protected function warnOfASetPastAscii(NodeInterface $node): void
    {
        if ($this->unicode || $this->saidOfASet) {
            return;
        }

        $written = $this->textOf($node);
        // The bytes above 0x7F the set takes for the release and the locale
        // of the target, under the "xx" in force: a set that cannot be asked
        // about is taken to reach them.
        if ([] === NodeFinder::findInstanceOf($node, UnicodePropNode::class) && true === $this->charactersOf('(?=[\x80-\xFF])'.$written, $this->extendedMore ? 'xx' : '', false)?->isEmpty()) {
            return;
        }

        $this->saidOfASet = true;
        if (null !== $this->wholeCharacters) {
            $this->context->addNote(\sprintf('Read "%s" at offset %d by characters, each of which the pattern takes whole: %s', $written, $node->getStartPosition(), $this->agreementOnUtf8()));

            return;
        }

        $this->context->addLastWarning(\sprintf('Without the u flag "%s" at offset %d takes one byte in PCRE and one character in this target, so the two differ on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. %s', $written, $node->getStartPosition(), $this->utf8Advice()));
    }

    /**
     * Warn of a "\B" or a negative lookaround that PCRE, which reads bytes
     * without u, may find inside a character: the first of them, unless a
     * set written before it has the warning on what lies past ASCII, which
     * gives the same advice. Called before a group is printed, it comes
     * before the sets inside.
     */
    protected function warnOfWhatHoldsInsideACharacter(AssertionNode|GroupNode $node): void
    {
        if ($this->saidOfASet || $node->startPosition !== $this->heldInside) {
            return;
        }

        $this->saidOfASet = true;
        $this->context->addLastWarning(\sprintf('Without the u flag "%s" at offset %d also holds between two bytes of a character in PCRE, where this target %s, so the two %s on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. %s', $this->textOf($node), $node->startPosition, $this->readsUtf16Units() ? 'stands inside one past U+FFFF alone' : 'never stands', $this->answersOnly() ? 'may differ' : 'differ', $this->utf8Advice()));
    }

    /**
     * Whether the target says whether there is a match, and not where.
     */
    protected function answersOnly(): bool
    {
        return false;
    }

    /**
     * Whether the target reads a character past U+FFFF as two units, and may
     * stand between them, in a pattern without u.
     */
    protected function readsUtf16Units(): bool
    {
        return false;
    }

    /**
     * Whether the pattern, without u, is written for a target that reads
     * characters, a property of it by the characters PCRE takes.
     */
    protected function isWrittenByCharacters(): bool
    {
        return null !== $this->wholeCharacters;
    }

    /**
     * Drop the whitespace /x allows inside a quantifier: "{1, 3}" is "{1,3}"
     * to every target, and none of them read /x the way PCRE does. "{,3}",
     * which PCRE2 reads as "{0,3}" from 10.43, is written so.
     */
    protected function normalizeQuantifier(string $quantifier): string
    {
        $quantifier = LibraryPcre::replace('/\s+/', '', $quantifier) ?? $quantifier;

        return str_starts_with($quantifier, '{,') ? '{0,'.substr($quantifier, 2) : $quantifier;
    }

    protected static function holdsCapture(NodeInterface $node): bool
    {
        return null !== NodeFinder::findFirst($node, static fn (NodeInterface $inside): bool => $inside instanceof GroupNode && (GroupType::Capturing === $inside->type || GroupType::Named === $inside->type));
    }

    /**
     * Refuses a call to a group, which no target has. Nothing says a call to
     * the whole pattern.
     *
     * @throws TranspileException
     */
    protected function refuseACall(SubroutineNode $node, string $target): string
    {
        $instead = \in_array($node->reference, ['R', '0'], true) ? '' : ' Write the pattern of the group in place of the call, as "(a|b)(?:a|b)" for "(a|b)(?1)", unless the group calls itself.';

        return $this->unsupported('Subroutine calls are not supported in '.$target.'.'.$instead, $node);
    }

    /**
     * Add u, where the engine compiles the pattern with it and the target
     * carries it there. A body that is not valid UTF-8 needs each raw byte
     * written as its character first, and either may hold something else u
     * refuses, such as "\C".
     */
    protected function utf8Advice(): string
    {
        $engine = new PcreEngine();
        $restCompiles = null === $engine->compile($this->asciiUnderU);

        if (!$this->bodyIsUtf8) {
            return $restCompiles
                ? 'The u flag refuses a pattern that is not valid UTF-8: write the character as UTF-8, then add u.'
                : 'The u flag refuses a pattern that is not valid UTF-8, and more of this one: write the character as UTF-8 and rewrite what PCRE refuses under u, then add u.';
        }

        if (null !== $engine->compile($this->context->sourcePattern.'u')) {
            return 'Add u, after rewriting what PCRE refuses under it: the pattern as written does not compile with u.';
        }

        // PCRE takes u: the target may still refuse what u changes, as
        // Python does a word character, which UCP widens.
        $refusal = $this->context->refusalUnderU();

        return null === $refusal ? 'Add u.' : 'Adding u does not carry the pattern either: '.$refusal;
    }

    /**
     * Warn of a repeat PCRE2 makes possessive where the target runs it as
     * written. PCRE2 makes a character repeated before an atomic group, or
     * a possessive repeat of a group, that may match nothing possessive,
     * as if the group could not be skipped: "/a+(?:b)?+a/" finds nothing
     * in "aa", where JavaScript finds it with "a+(?:b)?a" and Python with
     * "a+(?:b)?+a". Such a pattern is not refused, most subjects leaving
     * the repeat nothing to give back: the first such repeat is named,
     * once per pattern. A repeat with nothing to give back runs alike
     * either way, and is not named: "/a+(?:b)?+c/", where nothing after
     * "a+" may start with an "a". PCRE2 leaves a repeat that runs lazy as
     * written: under "U" the repeats written lazy are the greedy ones, and
     * where an inline option names "U" either may be.
     *
     * PCRE2 also makes ".*" possessive before "\R", and "\R?" before a dot
     * or "\s", lazy ones too, though both take "\r": see
     * NewlineSequencePossession. And it makes a repeat possessive, lazy or
     * not, before a property it holds apart from it though the two share a
     * character: "/^\w+\p{Pc}$/u" finds nothing in "a_", where JavaScript
     * finds it. The first such repeat is named too, as one PCRE2 may make
     * possessive, since the pattern is read wider there than PCRE2 reads it
     * (see AutoPossession::repeatBesideProperty()).
     */
    private function warnOfARepeatMadePossessive(RegexNode $node): void
    {
        $beside = AutoPossession::repeatBesideProperty($node, $this->context->pcre);
        if (null !== $beside) {
            [$repeat, $property] = $beside;
            $this->context->addLastWarning(\sprintf(
                'PCRE2 may make "%s" at offset %d possessive before "%s" at offset %d, as if the two shared no character, and this target does not: the two engines differ on a subject where the repeat must give such a character back.',
                $this->textOf($repeat),
                $repeat->getStartPosition(),
                $this->textOf($property),
                $property->getStartPosition(),
            ));
        }

        $namesUngreedy = null !== NodeFinder::findFirst($node->pattern, static fn (NodeInterface $inside): bool => $inside instanceof GroupNode && str_contains((string) $inside->flags, 'U'));
        $greedy = $namesUngreedy
            ? [QuantifierType::Greedy, QuantifierType::Lazy]
            : [$this->ungreedy ? QuantifierType::Lazy : QuantifierType::Greedy];
        $read = AutoPossession::repeatBesideSkippableGroup($node, $greedy);
        if (null === $read) {
            $repeat = NewlineSequencePossession::repeat($node);
            if (null !== $repeat) {
                $this->context->addLastWarning(\sprintf(
                    'PCRE2 makes "%s" at offset %d possessive before %s, as if the two shared no character, and this target does not: the two differ on a subject where the repeat must give a character back. Write "(?:%s)%s", which PCRE2 runs as written.',
                    $this->textOf($repeat),
                    $repeat->startPosition,
                    $repeat->node instanceof CharTypeNode && 'R' === $repeat->node->value ? 'a dot, "\N" or "\s"' : '"\R"',
                    $this->textOf($repeat->node),
                    substr($this->body, $repeat->node->getEndPosition(), $repeat->endPosition - $repeat->node->getEndPosition()),
                ));
            }

            return;
        }

        [$repeat, $group] = $read;
        $this->context->addLastWarning(\sprintf(
            'PCRE2 makes "%s" at offset %d possessive before "%s" at offset %d, as if that group could not be skipped, and this target does not: the two differ on a subject where the repeat must give back to what follows the group.',
            $this->textOf($repeat),
            $repeat->getStartPosition(),
            $this->textOf($group),
            $group->getStartPosition(),
        ));
    }

    /**
     * @throws TranspileException
     */
    private function refuseByte(NodeInterface $node): void
    {
        $this->unsupported('A byte above 0x7F has no equivalent in this target, which reads characters, not bytes: without the u flag PCRE matches that byte alone. '.($node instanceof RangeNode ? $this->rangeAdvice() : $this->utf8Advice()), $node);
    }

    /**
     * What a pattern that takes characters whole finds as the target does:
     * all of it, unless a further search may match nothing inside one.
     */
    private function agreementOnUtf8(): string
    {
        return true === $this->wholeCharacters?->foundInside
            ? 'the two agree on one search from the start of a subject that is valid UTF-8. The pattern may match nothing, and preg_match_all(), preg_replace() and preg_split() then go on by one byte, which may stop inside a character, where this target goes on past it'.($this->readsUtf16Units() ? ', or to the middle of one past U+FFFF.' : '.')
            : 'the two agree on a subject that is valid UTF-8.';
    }

    /**
     * What to write for a range of bytes, which u alone turns into the
     * characters of the same values.
     */
    private function rangeAdvice(): string
    {
        $advice = $this->utf8Advice();

        return 'Add u.' === $advice
            ? 'Add u, and write the characters to match: \x80-\xFF names U+0080 to U+00FF there, and \x{80}-\x{10FFFF} every character past ASCII.'
            : $advice;
    }
}
