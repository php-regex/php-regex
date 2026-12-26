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

use PHPRegex\Linter\Config\TargetConstraint;
use PHPRegex\Linter\Extraction\IgnoreMarker;
use PHPRegex\Linter\Extraction\QuotedTextFact;
use PHPRegex\Linter\Extraction\ReplacementFact;
use PHPRegex\Linter\Extraction\TargetMarker;
use PHPRegex\Linter\Parallel\PropertySerialization;

/**
 * Represents a regex pattern occurrence found in source code. One with an
 * $unread reason stands for a file the extractor could not read: it holds
 * no pattern, and the lint reports it as regex.lint.source.unreadable. One
 * with a $parserFallback reason stands for a file the PHP parser could not
 * read and the tokenizer read instead: it holds no pattern either, and the
 * lint only counts it. One with $ignores stands for a PHP file the run
 * read: it holds no pattern, and carries the inline markers of the file, so
 * that the lint reports those that silence nothing and knows which files a
 * baseline entry may name.
 *
 * $guard holds the versions the code holding the pattern runs on, as a
 * guard on PHP_VERSION_ID or a "@regex-target" marker says them: the
 * pattern, or the call around it, is judged for those of the project range
 * alone. $targets, on a file read, holds its "@regex-target" markers, for
 * the lint to report the malformed ones and those that keep no version.
 *
 * $argumentOffset and $argumentLength are set on a pattern whose literal
 * another file holds, read through one of its constants: where the
 * argument naming it stands in the file read, as a byte offset and a
 * length. $file, $line and $fileOffset place the literal, where the lint
 * reports the pattern; an editor showing the file read reports it at the
 * argument.
 *
 * $isIgnored is set on an occurrence whose line a marker naming no issue
 * silences: an analysis given it alone leaves it out. The lint, given the
 * markers of the file, analyses it and drops its issues itself.
 *
 * One with a $state stands for a pattern argument of a call, beside the
 * occurrences of the patterns the argument holds: it holds no pattern, and
 * says what is known of the argument before any text reaches it, as one of
 * the values of ArgumentState, where the argument starts, and, in
 * $expression, how the source writes it.
 *
 * One whose $state is READ or READ_UNSURE stands for a literal a call may
 * read through a name and that no occurrence of that call gives: the
 * default of a parameter, or a constant given with modifiers known at run
 * time only. $file, $line and $fileOffset place the literal; $pattern is
 * the pattern the call reads there, or, with READ_UNSURE, what the literal
 * spells, the empty string for a composition. Nothing is reported of it: a
 * rewrite of the literal is suggested only as each call reads it.
 *
 * One with a $call stands for what a call does around the pattern it
 * reads, a preg_quote() that leaves the delimiter for instance: it holds no
 * pattern either, and is placed where the code to change starts, which
 * $expression gives as the source writes it.
 *
 * $everyMatch names the preg function a call runs the pattern in when it
 * looks for every match: preg_match_all(), preg_replace(), preg_filter(),
 * preg_replace_callback(), preg_replace_callback_array() or preg_split(),
 * whose loop PHP retries after an empty match; null for a call that stops
 * at the first match, one a literal limit bounds, or a pattern read
 * without a call. A literal several calls read, through a variable or a
 * constant, is one occurrence, at its first call: $everyMatchElsewhere
 * names the preg functions of the other calls that look for every match,
 * each once, in the order of the calls, and everyMatchCalls() all of them.
 *
 * $use says what the call does with the pattern, match, replace or split,
 * as a lint rule may read it otherwise; unknown for a pattern read without
 * a call, or by a function whose use the library does not know. A literal
 * several calls read has the use of its first call.
 *
 * $variant is set on a pattern built of a constant of PHP whose value
 * depends on the system the code runs on, DIRECTORY_SEPARATOR, PHP_EOL or
 * PATH_SEPARATOR: the argument holds one pattern for each value, and each
 * says the one it stands for, 'DIRECTORY_SEPARATOR is "\"' for instance.
 *
 * An extractor of your own builds its occurrences with found(), and reads
 * $pattern, $file, $line, $column and $source; the other members are the
 * library's, and say @internal.
 */
final class PatternOccurrence
{
    use PropertySerialization;

    /**
     * The $state of a literal a call may read, its pattern known.
     *
     * @internal
     */
    public const READ = 'read';

    /**
     * The $state of a literal a call may read, with other text or other
     * modifiers known at run time only.
     *
     * @internal
     */
    public const READ_UNSURE = 'read_unsure';

    /**
     * @internal the library builds its occurrences; an extractor of your own calls found()
     */
    public function __construct(
        public readonly string $pattern,
        public readonly string $file,
        public readonly int $line,
        public readonly string $source,
        /**
         * @internal
         */
        public readonly ?string $displayPattern = null,
        /**
         * @internal
         */
        public readonly ?string $location = null,
        /**
         * @internal
         */
        public readonly bool $isIgnored = false,
        public readonly ?int $column = null,
        /**
         * @internal
         */
        public readonly ?int $fileOffset = null,
        /**
         * @internal
         */
        public readonly ?string $unread = null,
        /**
         * @internal
         */
        public readonly ?string $parserFallback = null,
        /**
         * @internal
         *
         * @var list<IgnoreMarker>|null
         */
        public readonly ?array $ignores = null,
        /**
         * @internal
         */
        public readonly ?TargetConstraint $guard = null,
        /**
         * @internal
         *
         * @var list<TargetMarker>
         */
        public readonly array $targets = [],
        /**
         * @internal
         */
        public readonly ?int $argumentOffset = null,
        /**
         * @internal
         */
        public readonly ?int $argumentLength = null,
        /**
         * @internal
         */
        public readonly ?string $state = null,
        /**
         * @internal
         */
        public readonly ?string $expression = null,
        /**
         * @internal
         */
        public readonly ?string $variant = null,
        /**
         * @internal
         */
        public readonly ?string $everyMatch = null,
        /**
         * @internal
         *
         * @var list<string>
         */
        public readonly array $everyMatchElsewhere = [],
        /**
         * @internal
         */
        public readonly PatternUse $use = PatternUse::Unknown,
        /**
         * @internal
         */
        public readonly QuotedTextFact|ReplacementFact|null $call = null,
    ) {}

    /**
     * A pattern an extractor found: the pattern as the call gives it,
     * delimiters and modifiers included, the file and the line it stands
     * on, the column of the literal that holds it (its opening quote,
     * counted in bytes from 1) when the extractor knows it, and the call
     * that holds it, "preg_match()" for instance ("php" when null). The
     * run reads the inline markers of the file itself: a "@regex-ignore"
     * on the line applies as it does to the patterns the library finds.
     */
    public static function found(string $pattern, string $file, int $line, ?int $column = null, ?string $source = null): self
    {
        return new self($pattern, $file, $line, $source ?? 'php', column: $column);
    }

    /**
     * A PHP file the run read, and its inline markers.
     *
     * @internal
     *
     * @param list<IgnoreMarker> $ignores
     * @param list<TargetMarker> $targets
     */
    public static function scanned(string $file, array $ignores, array $targets = []): self
    {
        return new self('', $file, 1, 'php', ignores: $ignores, targets: $targets);
    }

    /**
     * A pattern argument of a call, and what is known of it: its state, one
     * of the values of ArgumentState, the line, the column and the byte
     * offset of its first token, the parentheses around the whole of it
     * left out, the call that reads it, and the argument as the source
     * writes it from that token to its last.
     *
     * @internal
     */
    public static function argument(string $state, string $file, int $line, ?int $column, ?int $fileOffset, string $source, string $expression): self
    {
        return new self('', $file, $line, $source, column: $column, fileOffset: $fileOffset, state: $state, expression: $expression);
    }

    /**
     * A literal a call may read through a name and that no occurrence of
     * the call gives.
     *
     * @internal
     *
     * @param string $pattern the pattern the call reads, or what the literal spells
     * @param bool   $sure    whether $pattern is what the call reads
     */
    public static function read(string $pattern, bool $sure, string $file, int $line, int $fileOffset, string $source): self
    {
        return new self($pattern, $file, $line, $source, fileOffset: $fileOffset, state: $sure ? self::READ : self::READ_UNSURE);
    }

    /**
     * Whether the occurrence stands for a literal a call may read, which
     * is neither a pattern to analyse nor an argument to tell the state of.
     *
     * @internal
     */
    public function isReading(): bool
    {
        return self::READ === $this->state || self::READ_UNSURE === $this->state;
    }

    /**
     * What a call does around the pattern it reads, placed where the code
     * to change starts and written there as $expression. $source names the
     * call.
     *
     * @internal
     */
    public static function aroundPattern(QuotedTextFact|ReplacementFact $call, string $file, int $line, ?int $column, ?int $fileOffset, string $source, string $expression): self
    {
        return new self('', $file, $line, $source, column: $column, fileOffset: $fileOffset, expression: $expression, call: $call);
    }

    /**
     * Whether the occurrence holds a pattern, or stands for a file whose
     * patterns nobody read: neither a file read, a pattern argument, a
     * literal a call may read nor a fact of a call holds one.
     *
     * @internal
     */
    public function holdsPattern(): bool
    {
        return null === $this->parserFallback && null === $this->ignores && null === $this->state && null === $this->call;
    }

    /**
     * Whether the lint judges the occurrence, for the versions a guard or a
     * marker keeps: a pattern, or what a call does around one.
     *
     * @internal
     */
    public function isJudged(): bool
    {
        return $this->holdsPattern() || null !== $this->call;
    }

    /**
     * The same occurrence, its line silenced whole by a marker naming no
     * issue.
     *
     * @internal
     */
    public function ignoredWhole(): self
    {
        return new self($this->pattern, $this->file, $this->line, $this->source, $this->displayPattern, $this->location, true, $this->column, $this->fileOffset, $this->unread, $this->parserFallback, $this->ignores, $this->guard, $this->targets, $this->argumentOffset, $this->argumentLength, $this->state, $this->expression, $this->variant, $this->everyMatch, $this->everyMatchElsewhere, $this->use, $this->call);
    }

    /**
     * The same occurrence, judged for the versions a guard or a marker
     * keeps.
     *
     * @internal
     */
    public function guardedBy(?TargetConstraint $guard): self
    {
        return null === $guard ? $this : new self($this->pattern, $this->file, $this->line, $this->source, $this->displayPattern, $this->location, $this->isIgnored, $this->column, $this->fileOffset, $this->unread, $this->parserFallback, $this->ignores, $this->guard?->intersect($guard) ?? $guard, $this->targets, $this->argumentOffset, $this->argumentLength, $this->state, $this->expression, $this->variant, $this->everyMatch, $this->everyMatchElsewhere, $this->use, $this->call);
    }

    /**
     * The same occurrence, analysed whatever a marker says: the lint drops
     * its issues itself.
     *
     * @internal
     */
    public function analysed(): self
    {
        return new self($this->pattern, $this->file, $this->line, $this->source, $this->displayPattern, $this->location, false, $this->column, $this->fileOffset, $this->unread, $this->parserFallback, $this->ignores, $this->guard, $this->targets, $this->argumentOffset, $this->argumentLength, $this->state, $this->expression, $this->variant, $this->everyMatch, $this->everyMatchElsewhere, $this->use, $this->call);
    }

    /**
     * The preg functions whose loop over every match runs the pattern, at
     * its own call and at the other calls that read its literal, each once,
     * in the order of the calls.
     *
     * @internal
     *
     * @return list<string>
     */
    public function everyMatchCalls(): array
    {
        return array_values(array_unique(null === $this->everyMatch ? $this->everyMatchElsewhere : [$this->everyMatch, ...$this->everyMatchElsewhere]));
    }

    /**
     * The same occurrence, with the preg functions of the other calls that
     * read its literal and look for every match.
     *
     * @internal
     *
     * @param list<string> $functions
     */
    public function withEveryMatchElsewhere(array $functions): self
    {
        return new self($this->pattern, $this->file, $this->line, $this->source, $this->displayPattern, $this->location, $this->isIgnored, $this->column, $this->fileOffset, $this->unread, $this->parserFallback, $this->ignores, $this->guard, $this->targets, $this->argumentOffset, $this->argumentLength, $this->state, $this->expression, $this->variant, $this->everyMatch, $functions, $this->use, $this->call);
    }

    /**
     * The same occurrence, with what the calls that read its literal do
     * with it, as one use.
     *
     * @internal
     */
    public function withUse(PatternUse $use): self
    {
        return $use === $this->use ? $this : new self($this->pattern, $this->file, $this->line, $this->source, $this->displayPattern, $this->location, $this->isIgnored, $this->column, $this->fileOffset, $this->unread, $this->parserFallback, $this->ignores, $this->guard, $this->targets, $this->argumentOffset, $this->argumentLength, $this->state, $this->expression, $this->variant, $this->everyMatch, $this->everyMatchElsewhere, $use, $this->call);
    }

    /**
     * A file the extractor could not read, and why.
     *
     * @internal
     */
    public static function unread(string $file, string $reason): self
    {
        return new self('', $file, 1, 'php', unread: $reason);
    }

    /**
     * A file the tokenizer read because the PHP parser could not, and why.
     *
     * @internal
     */
    public static function parserFallback(string $file, string $reason): self
    {
        return new self('', $file, 1, 'php', parserFallback: $reason);
    }
}
