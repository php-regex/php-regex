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

namespace PHPRegex\Parser\Engine;

use PHPRegex\Parser\Syntax\Delimiters;

/**
 * The one door a pattern the library was given goes through to the running
 * PCRE2 engine.
 *
 * The engine runs without its JIT, which crashes PHP on some pattern and
 * subject pairs (PCRE2 10.40 to 10.50): "(*NO_JIT)" leads the pattern, right
 * after its opening delimiter. A warning the pattern raises is captured, not
 * silenced, and reported for the pattern as the caller wrote it. Limits asked
 * for are set for the call and the ini is left as it was found. Where ini_set()
 * is disabled or refuses a limit, the call gets no answer, and
 * a pattern the verb finds no place in runs with the JIT as the caller left it.
 */
final class PcreEngine
{
    /**
     * White space PHP skips before the delimiter: led by it, a pattern is
     * a key of its own in PHP's cache of compiled patterns, so it is
     * compiled again rather than served as the JIT compiled it earlier.
     */
    private const FRESH_CACHE_KEY = "\v";

    /**
     * The white space that leads a pattern run with the JIT: a key of its
     * own in PHP's cache, compiled with the JIT on.
     */
    private const JIT_CACHE_KEY = "\f";

    private const LIMITS_NOT_SET = 'The PCRE limits could not be set: ';

    private const LIMITS_UNAVAILABLE = self::LIMITS_NOT_SET.'ini_set() is disabled';

    /**
     * Whether the engine runs the pattern with the JIT, as PHP does by
     * default, rather than without it.
     */
    private bool $jit = false;

    /**
     * The pattern run last, then what the engine runs for it, the bytes that
     * puts before what the caller wrote, and whether the JIT is turned off
     * for it. A pattern is mostly run on many subjects in a row: its
     * delimiters are read once for all of them.
     *
     * @var array{string, string, int, bool}|null
     */
    private ?array $last = null;

    /**
     * An engine that runs the pattern as written, with the JIT turned on
     * for the call, under the limits asked for, the ini left as it was
     * found. Where ini_set() refuses the JIT, it runs nothing: its answer
     * says the setting could not be made, as for a refused limit.
     *
     * @internal the ReDoS confirmation replays a pattern holding "(*SKIP:NAME)" under the JIT, and the ReDoS proof asks the JIT for the least length of its witness
     */
    public static function withJit(): self
    {
        $engine = new self();
        $engine->jit = true;

        return $engine;
    }

    /**
     * Whether the engine ran nothing because the limits asked for could not
     * be set, ini_set() disabled or refusing one, or the JIT it runs under:
     * the answer of no run, not of an engine error.
     *
     * @internal the ReDoS confirmation reports such a run as skipped
     */
    public static function limitsWereNotSet(PcreMatch $match): bool
    {
        return \PREG_INTERNAL_ERROR === $match->pcreError && 0 === strncmp((string) $match->error, self::LIMITS_NOT_SET, strlen(self::LIMITS_NOT_SET));
    }

    /**
     * The pattern as the engine runs it: "(*NO_JIT)" right after the opening
     * delimiter, the pattern moved to another delimiter when the verb holds
     * its own, to a bracket pair when its body holds every other one. The
     * pattern as it is when PHP refuses its delimiters, or when no delimiter
     * is left for it; the engine then turns the JIT off for the call.
     *
     * @internal the ReDoS confirmation and the replay of a mutated call read the pattern PCRE compiles; the redos
     *           command runs it where the JIT may write out of bounds
     */
    public function prepare(string $regex): string
    {
        return $this->withVerb($regex) ?? $regex;
    }

    /**
     * Why the running engine refuses the pattern, or null when it compiles
     * it. Nothing is matched: preg_grep() compiles the pattern before it
     * reads the array, and there is none to read. A match of the empty
     * subject would compile it too, and may take as long as any other.
     */
    public function compile(string $regex): ?PcreError
    {
        return $this->run($regex, static fn (string $prepared) => false === preg_grep($prepared, []) ? false : 0)['error'];
    }

    /**
     * What preg_match() answers for the pattern and the subject, its flags
     * and its offset taken in preg_match()'s order, under the limits given
     * (the ini ones when null). The flags are preg_match()'s own, so the
     * capture shape follows them. The search starts at the offset as
     * preg_match() reads it: a byte offset in the whole subject, counted
     * from its end when negative, so "\b" and a lookbehind still see what
     * lies before it. An offset past the end of the subject is a null
     * verdict, as preg_match() returns false for it.
     *
     * @param int-mask<0, \PREG_OFFSET_CAPTURE, \PREG_UNMATCHED_AS_NULL> $flags
     */
    public function match(string $regex, string $subject, int $flags = 0, int $offset = 0, ?PcreLimits $limits = null): PcreMatch
    {
        $groups = [];
        $outcome = $this->run(
            $regex,
            static function (string $prepared) use ($subject, $offset, $flags, &$groups) {
                return preg_match($prepared, $subject, $groups, $flags, $offset);
            },
            $limits,
        );

        if (false === $outcome['result']) {
            return new PcreMatch(null, [], $outcome['error']->message ?? $outcome['lastErrorMessage'], $outcome['lastError']);
        }

        return new PcreMatch(1 === $outcome['result'], $groups);
    }

    /**
     * What preg_match() answers when called without $matches, as most code
     * calls it: PHP then retries an empty match at the same offset with
     * NOTEMPTY_ATSTART | ANCHORED, which match() does not do. It takes no
     * offset: preg_match() takes one only after $matches, and passing
     * $matches, even skipped by a named offset, is what match() does.
     */
    public function test(string $regex, string $subject, ?PcreLimits $limits = null): PcreMatch
    {
        $outcome = $this->run(
            $regex,
            static fn (string $prepared) => preg_match($prepared, $subject),
            $limits,
        );

        if (false === $outcome['result']) {
            return new PcreMatch(null, [], $outcome['error']->message ?? $outcome['lastErrorMessage'], $outcome['lastError']);
        }

        return new PcreMatch(1 === $outcome['result']);
    }

    /**
     * Every match of the whole pattern in the subject, in order; null when
     * the engine refuses the pattern or gives up.
     *
     * @internal the sample generator reads the matches a chunk holds
     *
     * @return list<string>|null
     */
    public function matchAll(string $regex, string $subject, ?PcreLimits $limits = null): ?array
    {
        $matches = [];
        $outcome = $this->run(
            $regex,
            static function (string $prepared) use ($subject, &$matches) {
                return preg_match_all($prepared, $subject, $matches);
            },
            $limits,
        );

        if (false === $outcome['result']) {
            return null;
        }

        return $matches[0];
    }

    /**
     * What a preg_*() call answers for the pattern and the subject, run as
     * every call of the engine runs, serialized so that two answers of the
     * same call compare as strings; null when the engine gives up or refuses
     * the pattern.
     *
     * preg_match() and preg_match_all() answer the count, or the matches
     * when the call passes $matches, shaped by the flags; preg_match() with
     * no matches, flags nor offset is called with the pattern and the
     * subject alone, as PHP then runs it otherwise; preg_replace() the
     * subject replaced; preg_replace_callback() what the callback receives
     * for each match and where that match stands; preg_split() the pieces.
     *
     * @internal the replay of a mutated call compares what the user's call answers for two patterns
     *
     * @param 'preg_match'|'preg_match_all'|'preg_replace'|'preg_replace_callback'|'preg_split'   $function
     * @param array{matches?: bool, flags?: int, offset?: int, limit?: int, replacement?: string} $arguments
     */
    public function answer(string $function, string $regex, string $subject, array $arguments = [], ?PcreLimits $limits = null): ?string
    {
        $flags = $arguments['flags'] ?? 0;
        $offset = $arguments['offset'] ?? 0;
        $limit = $arguments['limit'] ?? -1;
        $captures = (0 !== ($flags & \PREG_OFFSET_CAPTURE) ? \PREG_OFFSET_CAPTURE : 0) | (0 !== ($flags & \PREG_UNMATCHED_AS_NULL) ? \PREG_UNMATCHED_AS_NULL : 0);
        $answer = null;

        $this->run(
            $regex,
            static function (string $prepared) use ($function, $subject, $arguments, $captures, $flags, $offset, $limit, &$answer) {
                switch (true) {
                    case 'preg_match' === $function:
                    case 'preg_match_all' === $function:
                        // preg_match() given the pattern and the subject alone
                        // retries an empty match where one passing $matches
                        // does not (see test()): it is called as written. In
                        // set order, no match leaves no group to count either.
                        $matches = [];
                        switch (true) {
                            case true === ('preg_match_all' === $function):
                                $found = preg_match_all($prepared, $subject, $matches, $captures | ($flags & \PREG_SET_ORDER), $offset);
                                break;
                            case true === ([] === array_diff_key($arguments, ['matches' => false]) && !($arguments['matches'] ?? false)):
                                $found = preg_match($prepared, $subject);
                                break;
                            default:
                                $found = preg_match($prepared, $subject, $matches, $captures, $offset);
                                break;
                        }
                        $answer = false === $found ? null : serialize(($arguments['matches'] ?? false) ? $matches : $found);

                        break;
                    case 'preg_replace' === $function:
                        $replaced = preg_replace($prepared, $arguments['replacement'] ?? '', $subject, $limit);
                        $answer = null === $replaced ? null : serialize($replaced);

                        break;
                    case 'preg_replace_callback' === $function:
                        // The callback receives each match under the call's
                        // flags; where it stands moves what it replaces.
                        $answer = false === preg_match_all($prepared, $subject, $matches, \PREG_SET_ORDER | $captures)
                            || false === preg_match_all($prepared, $subject, $spans, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE)
                            ? null
                            : serialize(\array_slice(array_map(static fn (array $match, array $span): array => [$match, $span[0][1]], $matches, $spans), 0, $limit < 0 ? null : $limit));

                        break;
                    default:
                        $pieces = preg_split($prepared, $subject, $limit, (0 !== ($flags & \PREG_SPLIT_NO_EMPTY) ? \PREG_SPLIT_NO_EMPTY : 0) | (0 !== ($flags & \PREG_SPLIT_DELIM_CAPTURE) ? \PREG_SPLIT_DELIM_CAPTURE : 0));
                        $answer = false === $pieces ? null : serialize($pieces);
                }

                return null === $answer ? false : 0;
            },
            $limits,
        );

        return $answer;
    }

    private function withVerb(string $pattern): ?string
    {
        $prepared = NoJit::pattern($pattern);
        if ($prepared !== $pattern) {
            return $prepared;
        }

        $parts = NoJit::split($pattern);
        if (null === $parts) {
            return null;
        }

        [, $body, , $flags] = $parts;
        foreach (Delimiters::BRACKETS as $open => $close) {
            if (self::closesLast($body, $open, $close)) {
                return $open.NoJit::VERB.$body.$close.$flags;
            }
        }

        return null;
    }

    /**
     * Whether the body, between the brackets, leaves the closing one as the
     * one that closes the opening one: PHP counts the brackets no backslash
     * escapes.
     */
    private static function closesLast(string $body, string $open, string $close): bool
    {
        $depth = 1;
        $length = \strlen($body);
        for ($index = 0; $index < $length; ++$index) {
            $character = $body[$index];
            // The body PHP read never ends on a backslash it did not pair.
            if ('\\' === $character) {
                ++$index;

                continue;
            }

            if ($close === $character && 0 === --$depth) {
                return false;
            }

            if ($open === $character) {
                ++$depth;
            }
        }

        return 1 === $depth;
    }

    /**
     * Runs the call on the prepared pattern, with an error handler catching
     * the warning PHP raises for it, the limits set and the JIT turned off
     * when the verb found no place.
     *
     * Each setting is put back from the value ini_set() returned when it was
     * changed, so a disabled ini_get() changes nothing. Where ini_set() is
     * disabled or refuses a limit, a call under limits gets no answer and an error saying so;
     * where it refuses the JIT, so does every call of the engine that runs
     * under it. A pattern that needs the JIT off runs as it is, under the
     * caller's settings.
     *
     * @param \Closure(string): (int|false) $call
     *
     * @return array{result: int|false, error: PcreError|null, lastError: int, lastErrorMessage: string}
     */
    private function run(string $pattern, \Closure $call, ?PcreLimits $limits = null): array
    {
        // The pattern is the caller's: it never runs under the limits the
        // library raises for its own regexes.
        $left = LibraryPcre::leaveTheWindow();

        try {
            return $this->runUnderTheCallersLimits($pattern, $call, $limits);
        } finally {
            LibraryPcre::reenterTheWindow($left);
        }
    }

    /**
     * @param \Closure(string): (int|false) $call
     *
     * @return array{result: int|false, error: PcreError|null, lastError: int, lastErrorMessage: string}
     */
    private function runUnderTheCallersLimits(string $pattern, \Closure $call, ?PcreLimits $limits): array
    {
        $canSet = \function_exists('ini_set');
        if (null !== $limits && !$canSet) {
            // Reached only where ini_set() is disabled; the tests run that case in a child PHP process.
            return [
                'result' => false,
                'error' => null,
                'lastError' => \PREG_INTERNAL_ERROR,
                'lastErrorMessage' => self::LIMITS_UNAVAILABLE,
            ];
        }

        if (null === $this->last || $pattern !== $this->last[0]) {
            $prepared = $this->jit ? null : $this->withVerb($pattern);
            $shift = null === $prepared ? 0 : \strlen(NoJit::VERB);
            $jitOff = !$this->jit && $canSet && null === $prepared && null !== NoJit::split($pattern);
            $this->last = [$pattern, (function () use ($prepared, $jitOff, $pattern) {
                switch (true) {
                    case true === (null !== $prepared):
                        return $prepared;
                    case true === $jitOff:
                        return self::FRESH_CACHE_KEY.$pattern;
                    case true === $this->jit:
                        return self::JIT_CACHE_KEY.$pattern;
                    default:
                        return $pattern;
                }
            })(), $shift, $jitOff];
        }
        [, $runnable, $shift, $jitOff] = $this->last;

        $settings = [];
        if (null !== $limits) {
            $settings['pcre.backtrack_limit'] = (string) $limits->backtrackLimit;
            $settings['pcre.recursion_limit'] = (string) $limits->recursionLimit;
        }
        if ($jitOff || ($this->jit && $canSet)) {
            $settings['pcre.jit'] = $jitOff ? '0' : '1';
        }

        $saved = [];
        $warning = null;

        try {
            foreach ($settings as $key => $value) {
                $previous = ini_set($key, $value);
                if (false !== $previous) {
                    $saved[$key] = $previous;
                } elseif ('pcre.jit' === $key ? $this->jit : null !== $limits) {
                    // A refused limit may leave a higher inherited budget,
                    // and a refused JIT the run of the engine without it.
                    // Return inside the try so earlier changes are restored.
                    return [
                        'result' => false,
                        'error' => null,
                        'lastError' => \PREG_INTERNAL_ERROR,
                        'lastErrorMessage' => self::LIMITS_NOT_SET.'ini_set() refused '.$key,
                    ];
                }
            }

            set_error_handler(static function (int $errno, string $message) use (&$warning): bool {
                $warning ??= $message;

                return true;
            });

            try {
                $result = $call($runnable);
                $lastError = preg_last_error();
                $lastErrorMessage = preg_last_error_msg();
            } finally {
                restore_error_handler();
            }
        } finally {
            self::restore($saved);
        }

        return [
            'result' => $result,
            'error' => false === $result && null !== $warning ? self::error($warning, $shift) : null,
            'lastError' => $lastError,
            'lastErrorMessage' => $lastErrorMessage,
        ];
    }

    /**
     * Puts each setting back as the caller had it, without a warning about
     * a value PHP reads loosely reaching any error handler: PHP already gave
     * it when the caller set that value.
     *
     * @param array<string, string> $saved
     */
    private static function restore(array $saved): void
    {
        if ([] === $saved) {
            return;
        }

        set_error_handler(static fn (): bool => true, \E_WARNING);

        try {
            foreach ($saved as $key => $value) {
                ini_set($key, $value);
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The warning as PHP words it for the pattern as written: no function
     * name, nor the link to the manual PHP writes after it where
     * "docref_root" is set, no "Compilation failed: ", the offset counted
     * without the verb.
     * The warning is read under the library's own limits, so a caller's
     * tiny limit does not blank it.
     */
    private static function error(string $warning, int $shift): PcreError
    {
        $message = (string) LibraryPcre::replace('/^\w+\(\)(?: \[<a [^\]]*\])?:\s*/', '', $warning);
        $compilation = (string) LibraryPcre::replace('/^Compilation failed:\s*/', '', $message);
        if ($compilation === $message || 1 !== LibraryPcre::match('/ at offset (\d+)$/', $compilation, $matches)) {
            return new PcreError($compilation);
        }

        $offset = max(0, (int) $matches[1] - $shift);

        return new PcreError(substr($compilation, 0, -\strlen($matches[0])).' at offset '.$offset, $offset);
    }
}
