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

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Text\Utf8 as Utf8Text;

/**
 * Finds, in alternatives written for Rust's regex crate, the item every
 * one of them starts with that the crate reads once for all of them.
 *
 * Before regex 1.13.2 (regex-syntax 0.8.12) the crate, where each of the
 * alternatives is several items and they start with the same ones, takes
 * those out and keeps the alternatives for what is left: "ab*b|ab*c" is
 * read as "ab*(?:b|c)". When one of the items taken out matches in more
 * than one way, the alternatives are no longer tried in their order:
 * "abbc" is found in "abbc", where "ab*b" alone finds "abb". The first
 * such item is then written another way in the first alternative, which
 * the crate reads as another item and leaves where it is.
 *
 * The pattern is read as the crate reads it, to compare the items it
 * compares: characters that follow each other are one item, a set is its
 * characters and one character when it has no other, a group that does
 * not capture is what it holds, a count of exactly one is the item alone,
 * alternatives of single characters are a set, and alternatives inside
 * alternatives are theirs. The text is the one the printer writes, with
 * the options it writes: nothing else is expected in it.
 *
 * What a set is depends on its characters, never on how it is written:
 * a set of one character is that character, which joins the ones around
 * it. Items are therefore compared one character at a time, a run with
 * the sets and the characters that may stand for it. A character past
 * ASCII under "(?i)" is asked of the tables when it is read: one that
 * has no other case is a character as any other. Any other set read under
 * "(?i)" is asked when it is compared with an item written otherwise, and
 * only then, once and whole; one that may be a single character, as a
 * negated class may leave one, is either a set or a character among
 * alternatives.
 *
 * The tables are those of the running PCRE2, for the other cases of a
 * character under "(?i)". Those of the crate may be of another Unicode
 * version: a set read from them is taken for any set the crate may read
 * in its place (see RegexSyntaxItem), and an item is then written another
 * way where the crate may take none out. That costs characters; an item
 * left as it is where the crate takes it out would change the match.
 *
 * What a property holds is not asked of them at all. A script and its
 * extensions are one set in one Unicode and two in the next, the
 * characters no Unicode assigns are fewer in each, and the release the
 * pattern is written for only names the oldest crate that reads it: a
 * property, and a class that holds one, is the same as an item written
 * alike and may be the same as any character or set written otherwise,
 * under "(?i)" or not. The line and the paragraph separators alone are
 * the one character of their property in every Unicode.
 *
 * The crate's tables may be the later ones: a release that takes items
 * out reads Unicode 16 from 1.11, and PCRE2 from 10.45. For a character
 * past ASCII under "(?i)" the crate may then know a case the tables here
 * do not, which is a character they leave unassigned. With older tables
 * such a character is a set or a character, as the crate may read it,
 * and is taken for any set that holds it with characters the tables do
 * not know; one they do not know themselves may be a case of any other
 * past ASCII. An ASCII letter has, up to Unicode 16, the cases every
 * PCRE2 knows.
 *
 * @internal
 */
final class SharedRepeatPrefix
{
    /**
     * The POSIX classes, which the crate reads in ASCII.
     */
    private const POSIX_CLASSES = [
        'alnum' => [[0x30, 0x39], [0x41, 0x5A], [0x61, 0x7A]],
        'alpha' => [[0x41, 0x5A], [0x61, 0x7A]],
        'ascii' => [[0x00, 0x7F]],
        'blank' => [[0x09, 0x09], [0x20, 0x20]],
        'cntrl' => [[0x00, 0x1F], [0x7F, 0x7F]],
        'digit' => [[0x30, 0x39]],
        'graph' => [[0x21, 0x7E]],
        'lower' => [[0x61, 0x7A]],
        'print' => [[0x20, 0x7E]],
        'punct' => [[0x21, 0x2F], [0x3A, 0x40], [0x5B, 0x60], [0x7B, 0x7E]],
        'space' => [[0x09, 0x0D], [0x20, 0x20]],
        'upper' => [[0x41, 0x5A]],
        'word' => [[0x30, 0x39], [0x41, 0x5A], [0x5F, 0x5F], [0x61, 0x7A]],
        'xdigit' => [[0x30, 0x39], [0x41, 0x46], [0x61, 0x66]],
    ];

    /**
     * The properties of one character, which the crate keeps as it.
     */
    private const SINGLE_CHARACTERS = ['\p{Zl}' => 0x2028, '\p{Zp}' => 0x2029];

    private const ESCAPED_CHARACTERS = ['t' => 0x09, 'n' => 0x0A, 'f' => 0x0C, 'r' => 0x0D];

    private int $at = 0;

    /**
     * Whether "(?i)", "(?s)", "(?m)" and "(?u)" are in force where the
     * reader stands.
     */
    private bool $fold;

    private bool $dotAll;

    private bool $lines;

    private bool $unicode = true;

    /**
     * The characters past ASCII the pattern names and their other cases,
     * once the tables are asked for them.
     */
    private ?string $cases = null;

    /**
     * The first item taken out of alternatives that matches in more than
     * one way.
     */
    private ?RegexSyntaxItem $lifted = null;

    private function __construct(
        private readonly string $pattern,
        string $flags,
        private readonly bool $laterCases
    ) {
        $this->fold = str_contains($flags, 'i');
        $this->dotAll = str_contains($flags, 's');
        $this->lines = str_contains($flags, 'm');
    }

    /**
     * The alternatives with the item written another way, or null when
     * the crate takes none out that matches in more than one way.
     *
     * @param string $alternatives the alternatives as the printer wrote them, "ab*b|ab*c"
     * @param string $flags        the flags the pattern is given, of "i", "m" and "s"
     * @param bool   $laterCases   whether the tables of the crate may be of a later Unicode than those of the
     *                             running PCRE2, and know cases these do not
     *
     * @return array{string, int, int, int}|null the alternatives rewritten, where the item started in them, its
     *                                           length there and the length of what replaces it
     */
    public static function rewrite(string $alternatives, string $flags, bool $laterCases): ?array
    {
        $lifted = self::firstTakenOut($alternatives, $flags, $laterCases);
        if (null === $lifted) {
            return null;
        }

        [$from, $length, $written] = $lifted->writtenAnotherWay($alternatives);
        // Alternatives with their last one again are other alternatives, and
        // the same set of characters: where the crate may read them as that
        // set, it takes them out still, and they get the alternative that
        // never matches. An item left to be taken out would hide, too, the
        // one the alternatives around it start with.
        $never = $lifted->writtenAnotherWay($alternatives, true)[2];
        if ($never !== $written) {
            $again = substr_replace($alternatives, $written, $from, $length);
            $written = $from === self::firstTakenOut($again, $flags, $laterCases)?->writtenAnotherWay($again)[0] ? $never : $written;
        }

        return [substr_replace($alternatives, $written, $from, $length), $from, $length, \strlen($written)];
    }

    /**
     * The first item the crate takes out of alternatives that matches in
     * more than one way, null when it takes out none.
     */
    private static function firstTakenOut(string $alternatives, string $flags, bool $laterCases): ?RegexSyntaxItem
    {
        $reader = new self($alternatives, $flags, $laterCases);
        $reader->alternatives();

        return $reader->lifted;
    }

    /**
     * @return list<RegexSyntaxItem>
     */
    private function alternatives(): array
    {
        $from = $this->at;
        $branches = [];
        do {
            $lastFrom = $this->at;
            $branches[] = $this->sequence();
        } while ($this->take('|'));

        return $this->alternate($branches, $from, $this->at, $lastFrom);
    }

    /**
     * Alternatives as the crate builds them: those of an alternative are
     * taken up, single characters and sets become one set, and the items
     * every alternative of several starts with are taken out.
     *
     * What the crate takes out depends on what it reads where a set may be
     * one character, or be another set for its tables only: a run of
     * characters is one item, an alternative of one item has nothing taken
     * out, and two items are shared when they are the same. Alternatives it
     * may so read in two ways are kept as they are, one item; the first of
     * them is written so that every crate reads it in one way where an item
     * written otherwise is compared with it, and where its alternatives
     * are taken up by those around it.
     *
     * @param list<list<RegexSyntaxItem>> $branches
     *
     * @return list<RegexSyntaxItem>
     */
    private function alternate(array $branches, int $from, int $to, int $lastFrom): array
    {
        $flat = [];
        $takenUp = null;
        foreach ($branches as $branch) {
            if (1 === \count($branch) && RegexSyntaxItem::ALTERNATIVES === $branch[0]->kind) {
                array_push($flat, ...$branch[0]->bodies);
                // With their start taken out they are the items of one alternative, not alternatives to take up.
                $takenUp ??= $branch[0]->twoWays ? $branch[0] : null;
            } else {
                $flat[] = $branch;
            }
        }

        if (1 === \count($flat)) {
            return $flat[0];
        }

        $set = self::oneSet($flat, $from, $to, $lastFrom);
        if (null !== $set) {
            return $set;
        }

        [$shared, $readTwoWays, $perhaps] = self::sharedStart($flat);
        $prefix = [] === $shared ? [] : \array_slice($flat[0], 0, $shared[0]);
        // Alternatives the crate may read in two ways are written so that it
        // reads them in one: where what is shared ends on them, with which
        // it may take out an item that follows, and where their own are
        // taken up, which are one alternative with their start taken out,
        // and may start as the others do.
        $this->lifted ??= RegexSyntaxItem::firstOfManyWays($prefix) ?? $readTwoWays ?? $takenUp;
        $twoWays = null !== $takenUp || null !== $readTwoWays || $perhaps || ([] !== $shared && self::mayJoinARun($flat, $shared));
        if ([] === $shared) {
            return [RegexSyntaxItem::alternatives($flat, $from, $to, $lastFrom, false, $twoWays)];
        }

        $suffixes = [];
        foreach ($flat as $index => $branch) {
            $suffixes[] = \array_slice($branch, $shared[$index]);
        }

        $rest = $this->alternate($suffixes, $from, $to, $lastFrom);

        return $twoWays ? [RegexSyntaxItem::alternatives($flat, $from, $to, $lastFrom, false, true)] : self::joined($prefix, $rest);
    }

    /**
     * The items every alternative of several starts with, which the crate
     * takes out: for each alternative, how many of its items they are, and
     * nothing when the alternatives share none.
     *
     * The items are compared one character at a time, a run and a set that
     * may be its first character sharing that character, and what is
     * shared ends where a run ends in every alternative: the crate takes a
     * run for another when they are the same to their end.
     *
     * Alternatives the crate may read in two ways are compared with no item
     * written otherwise that may be the same as they are, or as what they
     * start with: what is shared ends on them for sure, and they are told
     * when no alternative ends it before.
     *
     * @param list<list<RegexSyntaxItem>> $branches
     *
     * @return array{list<int>, ?RegexSyntaxItem, bool} the items shared, the alternatives read in two ways they end
     *                                                  on, and whether two of the items shared are the same for
     *                                                  one crate only
     */
    private static function sharedStart(array $branches): array
    {
        $units = [];
        foreach ($branches as $branch) {
            // An alternative of one item is one to every crate, which then takes nothing out.
            if (\count($branch) < 2) {
                return [[], null, false];
            }

            $units[] = array_merge(...array_map(static fn (RegexSyntaxItem $item): array => $item->units(), $branch));
        }

        $shared = \count($units[0]);
        $readTwoWays = null;
        $perhapsFrom = \PHP_INT_MAX;
        foreach ($units as $branch) {
            $common = 0;
            $met = null;
            while ($common < $shared && isset($branch[$common])) {
                $met = $units[0][$common]->readTwoWaysWith($branch[$common]);
                if (null !== $met || !$branch[$common]->equals($units[0][$common])) {
                    break;
                }

                if (!$branch[$common]->isSurelyThe($units[0][$common])) {
                    $perhapsFrom = min($perhapsFrom, $common);
                }

                $common++;
            }

            // An alternative that shares fewer items for sure ends what is shared before them.
            $readTwoWays = $common < $shared ? $met : $readTwoWays;
            $shared = $common;
        }

        for (; $shared > 0; $shared--) {
            $held = [];
            foreach ($branches as $branch) {
                $items = 0;
                for ($characters = 0; $characters < $shared; $items++) {
                    $characters += \count($branch[$items]->units());
                }

                $held[] = $characters === $shared ? $items : null;
            }

            if (!\in_array(null, $held, true)) {
                return [$held, $readTwoWays, $perhapsFrom < $shared];
            }
        }

        return [[], $readTwoWays, false];
    }

    /**
     * Whether the crate may read, in one of the alternatives, one run of
     * characters where items are told apart here: the whole alternative,
     * which is then one item, or the last item taken out with the one
     * after it. Such items are each a character, a set that may be one or
     * alternatives that may be one set.
     *
     * @param list<list<RegexSyntaxItem>> $branches
     * @param list<int>                   $shared   how many items of each alternative are taken out
     */
    private static function mayJoinARun(array $branches, array $shared): bool
    {
        foreach ($branches as $index => $branch) {
            // Two characters that follow each other are one item here: one of two such items is a set that may be one.
            if (self::mayBeARun(\array_slice($branch, $shared[$index] - 1, 2), 2) || self::mayBeARun($branch, 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the items, so many at the least, may each be one character
     * to the crate. The tables are asked when none of them is plainly
     * another item, and only then.
     *
     * @param list<RegexSyntaxItem> $items
     */
    private static function mayBeARun(array $items, int $atLeast): bool
    {
        foreach ($items as $item) {
            if (RegexSyntaxItem::CHARACTERS !== $item->kind && !$item->perhapsOne) {
                return false;
            }
        }

        foreach ($items as $item) {
            if (!$item->mayBeOneCharacter()) {
                return false;
            }
        }

        return \count($items) >= $atLeast;
    }

    /**
     * Alternatives that are each one character, or each one set, as the
     * set the crate makes of them; null for any other, a character and a
     * set being left apart as the crate leaves them.
     *
     * A letter past ASCII under "(?i)" is a set here and may be a character
     * to the crate: alternatives that hold one are kept as alternatives
     * the crate may read as one set.
     *
     * @param list<list<RegexSyntaxItem>> $branches
     *
     * @return list<RegexSyntaxItem>|null
     */
    private static function oneSet(array $branches, int $from, int $to, int $lastFrom): ?array
    {
        $items = [];
        $kinds = [];
        $either = false;
        foreach ($branches as $branch) {
            $item = 1 === \count($branch) && 1 === \count($branch[0]->units()) ? $branch[0] : null;
            if (null === $item || !\in_array($item->kind, [RegexSyntaxItem::CHARACTERS, RegexSyntaxItem::SET], true)) {
                return null;
            }

            $items[] = $item;
            $kinds[$item->kind] = true;
            $either = $either || $item->perhapsOne;
        }

        if ($either) {
            return [RegexSyntaxItem::alternatives($branches, $from, $to, $lastFrom, true)];
        }

        if (\count($kinds) > 1) {
            return null;
        }

        $union = CharSet::empty();
        foreach ($items as $item) {
            $named = $item->exactCharacters();
            if (null === $named) {
                return [RegexSyntaxItem::union($items)];
            }

            $union = $union->union($named);
        }

        return self::ofSet('', $union);
    }

    /**
     * @return list<RegexSyntaxItem>
     */
    private function sequence(): array
    {
        $items = [];
        while (!\in_array($this->peek(), ['', '|', ')'], true)) {
            $from = $this->at;
            $items = self::joined($items, $this->repeated($this->atom(), $from));
        }

        return $items;
    }

    /**
     * Items after others, as the crate keeps them: characters that follow
     * characters are one run.
     *
     * @param list<RegexSyntaxItem> $items
     * @param list<RegexSyntaxItem> $more
     *
     * @return list<RegexSyntaxItem>
     */
    private static function joined(array $items, array $more): array
    {
        foreach ($more as $item) {
            $last = [] === $items ? null : $items[\count($items) - 1];
            if (null !== $last && RegexSyntaxItem::CHARACTERS === $last->kind && RegexSyntaxItem::CHARACTERS === $item->kind) {
                $items[\count($items) - 1] = RegexSyntaxItem::characters($last->characters.$item->characters);
            } else {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * What a quantifier makes of the item before it, as the crate does: an
     * item that only matches empty is repeated once at most, one repeated
     * no time is nothing and one repeated exactly once is itself.
     *
     * @param list<RegexSyntaxItem> $body
     *
     * @return list<RegexSyntaxItem>
     */
    private function repeated(array $body, int $from): array
    {
        $bodyEnd = $this->at;
        if (1 !== LibraryPcre::match('/\G(?:([*+?])|\{(\d+)(,(\d*))?\})(\??)/', $this->pattern, $quantifier, \PREG_UNMATCHED_AS_NULL, $this->at)) {
            return $body;
        }

        $this->at += \strlen((string) $quantifier[0]);
        [$min, $max] = match ($quantifier[1]) {
            '*' => [0, null],
            '+' => [1, null],
            '?' => [0, 1],
            default => [(int) $quantifier[2], null === $quantifier[3] ? (int) $quantifier[2] : ('' === $quantifier[4] ? null : (int) $quantifier[4])],
        };
        if (RegexSyntaxItem::matchOnlyEmpty($body)) {
            $min = min($min, 1);
            $max = min($max ?? 1, 1);
        }

        if (0 === $max) {
            return [];
        }

        return 1 === $min && 1 === $max ? $body : [RegexSyntaxItem::repeat($body, $min, $max, '?' === $quantifier[5], $from, $bodyEnd, $this->at)];
    }

    /**
     * @return list<RegexSyntaxItem>
     */
    private function atom(): array
    {
        $from = $this->at;
        $character = $this->peek();
        if ('(' === $character) {
            return $this->group();
        }

        if ('[' === $character) {
            [$set, $perhapsOne, $laterCases] = $this->bracketed();

            return $this->ofReadSet(substr($this->pattern, $from, $this->at - $from), $set, $perhapsOne, $laterCases);
        }

        if ('\\' === $character) {
            return $this->escaped();
        }

        $codePoint = $this->next();
        if ('.' === $character) {
            return self::ofSet('', $this->dotAll ? CharSet::universe(true) : CharSet::universe(true)->subtract(CharSet::single(0x0A)));
        }

        if ('^' === $character || '$' === $character) {
            return [RegexSyntaxItem::assertion(($this->lines ? 'line ' : '').('^' === $character ? 'start' : 'end'))];
        }

        return $this->character($codePoint);
    }

    /**
     * A group: one that captures is an item of its own, any other is the
     * items it holds, read under the options it sets.
     *
     * @return list<RegexSyntaxItem>
     */
    private function group(): array
    {
        $from = $this->at++;
        $options = [$this->fold, $this->dotAll, $this->lines, $this->unicode];
        $captures = '?' !== $this->peek();
        if (!$captures && 'P' === $this->peek(1)) {
            $captures = true;
            $this->at = $this->after('>');
        } elseif (!$captures) {
            $set = true;
            for ($this->at++; !\in_array($flag = $this->peek(), ['', ':'], true); $this->at++) {
                $set = '-' === $flag ? false : $set;
                $this->fold = 'i' === $flag ? $set : $this->fold;
                $this->dotAll = 's' === $flag ? $set : $this->dotAll;
                $this->lines = 'm' === $flag ? $set : $this->lines;
                $this->unicode = 'u' === $flag ? $set : $this->unicode;
            }

            $this->at++;
        }

        $body = $this->alternatives();
        $this->take(')');
        [$this->fold, $this->dotAll, $this->lines, $this->unicode] = $options;

        return $captures ? [RegexSyntaxItem::capture($body, $from)] : $body;
    }

    /**
     * @return list<RegexSyntaxItem>
     */
    private function escaped(): array
    {
        $from = $this->at;
        $escape = $this->peek(1);
        if ('p' === $escape || 'P' === $escape) {
            $set = $this->property();

            return $this->ofReadSet(substr($this->pattern, $from, $this->at - $from), $set, false, $this->fold && $this->laterCases && $set instanceof \Closure);
        }

        if (\in_array($escape, ['A', 'z', 'b', 'B'], true)) {
            $this->at += 2;
            $edge = 'b' === $escape && 1 === LibraryPcre::match('/\G\{(?:start|end)\}/', $this->pattern, $half, 0, $this->at) ? (string) $half[0] : '';
            $this->at += \strlen($edge);

            return [RegexSyntaxItem::assertion(match ($escape) {
                'A' => 'start',
                'z' => 'end',
                default => ($this->unicode ? '' : 'ASCII ').$escape.$edge,
            })];
        }

        return $this->character($this->codePoint());
    }

    /**
     * A character: under "(?i)" a letter is the set of its cases, between
     * the letter alone and the cases the tables give it. An ASCII letter
     * has another case; past ASCII the tables tell, and a character that
     * has no other case is that character, as without "(?i)".
     *
     * Where the crate's tables may be the later ones, it may give a
     * character past ASCII a case the tables here do not know: the
     * character is then a set as well, of the cases they know at the most
     * and of the ones they do not.
     *
     * @return list<RegexSyntaxItem>
     */
    private function character(int $codePoint): array
    {
        $character = Utf8::character($codePoint, true);
        $letter = ($codePoint | 0x20) >= 0x61 && ($codePoint | 0x20) <= 0x7A;
        if (!$this->fold || ($codePoint < 0x80 && !$letter)) {
            return [RegexSyntaxItem::characters($character)];
        }

        $alone = $codePoint >= 0x80 && $this->hasOneCase($codePoint);
        $laterCases = $codePoint >= 0x80 && $this->laterCases;
        if ($alone && !$laterCases) {
            return [RegexSyntaxItem::characters($character)];
        }

        // An older Unicode may give a letter past ASCII no other case: every one gives an ASCII letter its own.
        return [RegexSyntaxItem::set('(?i:'.$character.')', static function () use ($codePoint, $alone, $laterCases): ?array {
            $named = CharSet::single($codePoint);
            $cases = $alone ? $named : ClassSetProvider::query(\sprintf('[\x{%X}]', $codePoint), true, 'i');

            return null === $cases ? null : [$named, $laterCases ? self::withTheCasesOfTheUnknown($named, $cases) : $cases];
        }, $codePoint >= 0x80, $laterCases)];
    }

    /**
     * The most a set may be under "(?i)" to a crate whose tables are the
     * later ones, but for the characters the tables here leave unassigned:
     * the cases they give its characters and, when it holds one they do
     * not know, every character past ASCII, since the crate may know that
     * one as a case of any of them.
     *
     * @param CharSet $set   the characters before their other cases are added
     * @param CharSet $cases the same with the cases the tables give
     */
    private static function withTheCasesOfTheUnknown(CharSet $set, CharSet $cases): CharSet
    {
        return RegexSyntaxItem::holdsACharacter($set, false) ? $cases->union(CharSet::range(0x80, 0x10FFFF)) : $cases;
    }

    /**
     * Whether the tables give a character past ASCII no other case.
     *
     * A letter mostly has its other case near it, and is told from the
     * characters around it. For the others the tables are asked once, for
     * all the characters the pattern names: they and their other cases
     * are where the character is then looked for, and one found there is
     * the character alone.
     */
    private function hasOneCase(int $codePoint): bool
    {
        // The line and the paragraph separators, which a property stands for without naming them, have no case.
        if (\in_array($codePoint, self::SINGLE_CHARACTERS, true)) {
            return true;
        }

        $folded = \sprintf('/(?i:\x{%X})/u', $codePoint);
        $near = '';
        foreach (CharSet::range($codePoint - 0x80, $codePoint + 0x80)->intersect(CharSet::universe(true))->ranges as [$low, $high]) {
            $near .= Utf8::encode(range($low, $high), true);
        }

        return 1 === LibraryPcre::matchAll($folded, $near) && 1 === LibraryPcre::matchAll($folded, $this->cases ??= self::casesOf($this->pattern));
    }

    /**
     * The characters past ASCII a pattern names, as themselves or by their
     * number, with every other case the tables give them. Each is asked
     * as one character, which the answer kept for it serves, whatever
     * asked first.
     */
    private static function casesOf(string $pattern): string
    {
        LibraryPcre::matchAll('/[^\x00-\x7F]|\\\\x(?:\{([0-9A-Fa-f]{1,6})\}|([0-9A-Fa-f]{2}))/u', $pattern, $named, \PREG_SET_ORDER);
        $codePoints = [];
        foreach (\is_array($named) ? $named : [] as $character) {
            $number = ($character[1] ?? '').($character[2] ?? '');
            $codePoint = '' === $number ? (Utf8::decode($character[0], true) ?? [0])[0] : (int) hexdec($number);
            $codePoints[] = [$codePoint, $codePoint];
        }

        $named = CharSet::fromRanges($codePoints)->intersect(CharSet::universe(true))->subtract(CharSet::range(0x00, 0x7F));
        $folded = $named->isEmpty() ? null : self::folded($named);
        $cases = '';
        foreach ($folded->ranges ?? [] as [$low, $high]) {
            $cases .= Utf8::encode(range($low, $high), true);
        }

        return $cases;
    }

    /**
     * Whether a set is known and holds one character.
     */
    private static function isOne(?CharSet $set): bool
    {
        return null !== $set && 1 === \count($set->ranges) && $set->ranges[0][0] === $set->ranges[0][1];
    }

    /**
     * The code point of the character at the reader, written as itself,
     * after a backslash or by its number, "\x41" or "\x{1F600}".
     */
    private function codePoint(): int
    {
        if (!$this->take('\\')) {
            return $this->next();
        }

        if (1 === LibraryPcre::match('/\Gx(?:\{([0-9A-Fa-f]+)\}|([0-9A-Fa-f]{2}))/', $this->pattern, $number, \PREG_UNMATCHED_AS_NULL, $this->at)) {
            $this->at += \strlen((string) $number[0]);

            return (int) hexdec($number[1] ?? (string) $number[2]);
        }

        $escaped = self::ESCAPED_CHARACTERS[$this->peek()] ?? null;
        if (null === $escaped) {
            return $this->next();
        }

        $this->at++;

        return $escaped;
    }

    /**
     * The code point of the character at the reader, which moves past it.
     */
    private function next(): int
    {
        $width = Utf8Text::width($this->pattern, $this->at);
        $this->at += $width;

        return (Utf8::decode(substr($this->pattern, $this->at - $width, $width), true) ?? [])[0] ?? 0;
    }

    /**
     * A class in brackets: its characters when it names them all, and what
     * asks the tables for the other cases of them when it is read under
     * "(?i)", as the fewest and the most the crate may read. The tables
     * are asked when the class is compared with an item written otherwise,
     * and only then. A class that holds a property is the crate's to tell,
     * as the property is: the tables are not asked for it.
     *
     * A class that is not its characters alone holds several when it is
     * not negated and names two, or a property; and, negated, when it
     * names all its characters and leaves two ASCII ones that are no
     * letters, which no table gives another case. Any other may be one
     * character.
     *
     * Under "(?i)" a class that holds a character past ASCII may have, for
     * a crate whose tables are the later ones, cases the tables here do
     * not know.
     *
     * @return array{CharSet|(\Closure(): (array{CharSet, CharSet}|null))|null, bool, bool} the class, null when the crate alone tells
     *                                                                                      it, whether it may be one character, and
     *                                                                                      whether the crate may know later cases
     *                                                                                      for it
     */
    private function bracketed(): array
    {
        $this->at++;
        $negated = $this->take('^');
        $named = CharSet::empty();
        $ranges = [];
        $asked = [];
        $property = false;
        $untold = false;
        while (!\in_array($this->peek(), ['', ']'], true)) {
            if ('[' === $this->peek() && ':' === $this->peek(1)) {
                $from = $this->at + 2;
                $this->at = $this->after(':]');
                $name = substr($this->pattern, $from, $this->at - $from - 2);
                $class = CharSet::fromRanges(self::POSIX_CLASSES[ltrim($name, '^')] ?? []);
                $named = $named->union(str_starts_with($name, '^') ? CharSet::universe(true)->subtract($class) : $class);

                continue;
            }

            $escaped = '\\' === $this->peek() && \in_array($this->peek(1), ['p', 'P'], true);
            if (!$escaped && '[' !== $this->peek()) {
                $low = $this->codePoint();
                $ranges[] = [$low, '-' === $this->peek() && ']' !== $this->peek(1) && $this->take('-') ? $this->codePoint() : $low];

                continue;
            }

            $inside = $escaped ? $this->property() : $this->bracketed()[0];
            if ($inside instanceof CharSet) {
                $named = $named->union($inside);

                continue;
            }

            // A property, or a class that holds one or is read under "(?i)".
            $property = $property || $escaped;
            $untold = $untold || null === $inside;
            $asked = null === $inside ? $asked : [...$asked, $inside];
        }

        $this->take(']');
        $named = $named->union(CharSet::fromRanges($ranges));
        $universe = CharSet::universe(true);
        $read = $untold || [] !== $asked;
        // Under "(?i)" the engine tells the other cases, before the class
        // is negated: but for one character, read as a character is.
        $fold = $this->fold && ($negated || $read || !self::isOne($named));
        if (!$read && !$fold) {
            return [$negated ? $universe->subtract($named) : $named->intersect($universe), false, false];
        }

        // The ASCII characters that are no letters have no other case.
        $left = $universe->subtract($named)->intersect(CharSet::fromRanges([[0x00, 0x40], [0x5B, 0x60], [0x7B, 0x7F]]));
        $several = $negated ? !$read && !$left->isEmpty() && !self::isOne($left) : $property || !($named->isEmpty() || self::isOne($named));
        $laterCases = $fold && $this->laterCases && ($read || !$named->subtract(CharSet::range(0x00, 0x7F))->isEmpty());
        if ($untold) {
            // What a property holds is the crate's to tell: so is the class.
            return [null, !$several, $laterCases];
        }

        return [static function () use ($named, $asked, $negated, $fold, $laterCases, $universe): ?array {
            $set = [$named, $named];
            foreach ($asked as $ask) {
                $more = $ask();
                $set = null === $set || null === $more ? null : [$set[0]->union($more[0]), $set[1]->union($more[1])];
            }

            // The other cases are added before the class is negated: the
            // crate may know fewer of them, and none at the least.
            $most = $fold && null !== $set ? self::folded($set[1]) : $set[1] ?? null;
            if (null === $set || null === $most) {
                return null;
            }

            $most = $laterCases ? self::withTheCasesOfTheUnknown($set[1], $most) : $most;

            return $negated ? [$universe->subtract($most), $universe->subtract($set[0])] : [$set[0]->intersect($universe), $most->intersect($universe)];
        }, !$several, $laterCases];
    }

    /**
     * A property, "\p{L}" or "\P{sc=Greek}": what it holds is read from
     * the tables of the crate, which the tables here do not tell, under
     * "(?i)" or not. They are not asked: a script and its extensions are
     * one set in one Unicode and two in another, and the characters none
     * assigns are fewer in each.
     *
     * The line and the paragraph separators are each the one character of
     * their property in every Unicode: such a property is that character,
     * and its complement every other one.
     *
     * @return CharSet|(\Closure(): array{CharSet, CharSet})|null null for a property the crate alone tells
     */
    private function property(): CharSet|\Closure|null
    {
        $from = $this->at;
        $this->at = $this->after('}');
        $written = substr($this->pattern, $from, $this->at - $from);
        $single = self::SINGLE_CHARACTERS['\p'.substr($written, 2)] ?? null;
        if (null === $single) {
            return null;
        }

        $others = CharSet::universe(true)->subtract(CharSet::single($single));

        return 'P' === $written[1] ? static fn (): array => [$others, $others] : CharSet::single($single);
    }

    /**
     * A set with the other cases of its characters, as PCRE2 folds them.
     *
     * A set that holds a character past ASCII is asked as a class under
     * "xx" with a space, which the engine leaves out of it: the answer
     * then comes from the class read whole, in one pass over the code
     * points whatever it lists, where each range past ASCII of a class
     * asked as it is costs a pass of its own.
     */
    private static function folded(CharSet $set): ?CharSet
    {
        $class = '';
        foreach ($set->ranges as [$low, $high]) {
            $class .= \sprintf('\x{%X}-\x{%X}', $low, $high);
        }

        $whole = !$set->subtract(CharSet::range(0x00, 0x7F))->isEmpty();

        return ClassSetProvider::query($whole ? '[ '.$class.']' : '['.$class.']', true, $whole ? 'ixx' : 'i');
    }

    /**
     * A set read from the pattern, under the case rule in force: one
     * character under "(?i)" is read as a character is.
     *
     * @param CharSet|(\Closure(): (array{CharSet, CharSet}|null))|null $set        null for a set the crate alone tells
     * @param bool                                                      $perhapsOne whether the set, read from the tables, may be one character
     * @param bool                                                      $laterCases whether the crate may know later cases for the set
     *
     * @return list<RegexSyntaxItem>
     */
    private function ofReadSet(string $written, CharSet|\Closure|null $set, bool $perhapsOne = false, bool $laterCases = false): array
    {
        if ($this->fold && $set instanceof CharSet && self::isOne($set)) {
            return $this->character($set->ranges[0][0]);
        }

        return self::ofSet(($this->fold ? '(?i)' : '').$written, $set, $perhapsOne, $laterCases);
    }

    /**
     * A set as the crate keeps it: one character is that character.
     *
     * @param CharSet|(\Closure(): (array{CharSet, CharSet}|null))|null $set        null for a set the crate alone tells
     * @param bool                                                      $perhapsOne whether the set, read from the tables, may be one character
     * @param bool                                                      $laterCases whether the crate may know later cases for the set
     *
     * @return list<RegexSyntaxItem>
     */
    private static function ofSet(string $written, CharSet|\Closure|null $set, bool $perhapsOne = false, bool $laterCases = false): array
    {
        if ($set instanceof CharSet && self::isOne($set)) {
            return [RegexSyntaxItem::characters(Utf8::character($set->ranges[0][0], true))];
        }

        return [RegexSyntaxItem::set($written, $set, $perhapsOne, $laterCases)];
    }

    /**
     * Where the text ends that closes what the reader stands in, the end
     * of the pattern when nothing does.
     */
    private function after(string $closing): int
    {
        $at = strpos($this->pattern, $closing, $this->at);

        return false === $at ? \strlen($this->pattern) : $at + \strlen($closing);
    }

    private function peek(int $ahead = 0): string
    {
        return $this->pattern[$this->at + $ahead] ?? '';
    }

    private function take(string $character): bool
    {
        if ($character !== $this->peek()) {
            return false;
        }

        $this->at++;

        return true;
    }
}
