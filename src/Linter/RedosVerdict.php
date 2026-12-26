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

use PHPRegex\Linter\Extraction\PregFunctions;
use PHPRegex\Parser\Engine\IniFlag;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Redos\Confirmation;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\SearchCostCause;

/**
 * The words of a ReDoS verdict in a lint report: the analysis' headline
 * qualified by its severity and confidence, and the evidence lines, the
 * attack and what the engine did with it.
 *
 * The attack is the witness in its escaped form: a report never receives
 * the raw bytes of the input.
 *
 * @internal
 */
final class RedosVerdict
{
    /**
     * The issue of a search cost, beside the per-attempt regex.lint.redos.
     */
    public const SEARCH_ISSUE_ID = 'regex.lint.redos.search';

    /**
     * The issue of a per-attempt verdict.
     */
    public const ISSUE_ID = 'regex.lint.redos';

    /**
     * The lint rules that guess what the analysis proves: once it shows a
     * pattern linear, their warnings go.
     */
    public const HEURISTIC_ISSUE_IDS = [
        'regex.lint.quantifier.nested' => true,
        'regex.lint.dotstar.nested' => true,
        'regex.lint.overlap.charset' => true,
    ];

    /**
     * Whether the analysis shows one attempt linear: what the heuristic
     * rules guess of the pattern is wrong.
     */
    public static function provesLinear(?RedosAnalysis $analysis): bool
    {
        return null !== $analysis && RedosProof::Proven === $analysis->proof && RedosComplexity::Linear === $analysis->complexity;
    }

    /**
     * The rules map with the heuristic rules off. A rule that leaves a loop
     * to one of them then reports what it finds there: to drop the finding
     * of the heuristic rule alone would leave the pattern without either.
     *
     * @param array<string, bool> $rules
     *
     * @return array<string, bool>
     */
    public static function withoutHeuristics(array $rules): array
    {
        return array_fill_keys(array_keys(self::HEURISTIC_ISSUE_IDS), false) + $rules;
    }

    /**
     * Whether a verdict is reported: at or above the threshold, and in
     * confirmed mode only when the engine confirmed it, except a verdict the
     * engine could not replay, a proof reported as a confirmed one and a
     * heuristic verdict as a warning, and a polynomial verdict, which is
     * never replayed and is reported as it stands.
     */
    public static function reported(RedosAnalysis $analysis, RedosSeverity $threshold, RedosMode $mode): bool
    {
        if (!$analysis->exceedsThreshold($threshold)) {
            return false;
        }

        if (RedosMode::Confirmed !== $mode
            || self::standsConfirmed($analysis)
            || self::replaySkipped($analysis)) {
            return true;
        }

        return RedosComplexity::Polynomial === $analysis->complexity && null === $analysis->replayed;
    }

    /**
     * A reported verdict is an error when it stands confirmed at high
     * severity or above, a warning otherwise.
     */
    public static function isError(RedosAnalysis $analysis): bool
    {
        return self::standsConfirmed($analysis) && $analysis->exceedsThreshold(RedosSeverity::High);
    }

    /**
     * The headline, then the severity and confidence, and what qualifies
     * them: a budget the model ran out of, a confirmation by sampling, an
     * analysis error.
     */
    public static function message(RedosAnalysis $analysis): string
    {
        $details = [
            'severity: '.Ascii::upper($analysis->severity->value),
            'confidence: '.Ascii::upper($analysis->confidence->value),
        ];

        if (RedosProof::BudgetExceeded === $analysis->proof && RedosSeverity::Safe !== $analysis->severity) {
            $details[] = 'budget exceeded';
        }

        if ($analysis->isConfirmed() && null === $analysis->replayed) {
            $evidence = $analysis->confirmation?->evidence;
            $details[] = null !== $evidence ? 'confirmed, evidence: '.$evidence : 'confirmed';
            // A pattern holding "(*SKIP:NAME)" runs under the JIT even where
            // pcre.jit is off, and may cost nothing without it: said, as
            // every other pattern runs without it.
            if (null !== $analysis->confirmation?->jitSetting && IniFlag::isOn($analysis->confirmation->jitSetting)) {
                $details[] = 'JIT on';
            }
        }

        if (self::replaySkipped($analysis)) {
            // A runner that could not set the engine limits; the bundled one, only where ini_set() is disabled.
            $details[] = 'not replayed, evidence: '.Confirmation::LIMITS_UNAVAILABLE;
        }

        if (null !== $analysis->error) {
            $details[] = 'error: '.$analysis->error;
        }

        return \sprintf('%s. %s.', $analysis->headline(), Ascii::upperFirst(implode(', ', $details)));
    }

    /**
     * Whether a confirmed-mode verdict is reported as a reproduced one: the
     * engine reproduced it, or the analysis proved it and the engine could
     * not set the limits a replay needs. A proof the host cannot check
     * fails closed.
     */
    public static function standsConfirmed(RedosAnalysis $analysis): bool
    {
        return $analysis->isConfirmed()
            || (RedosProof::Proven === $analysis->proof && self::replaySkipped($analysis));
    }

    /**
     * Whether the verdict, proven or heuristic, is a confirmed-mode one
     * whose replay was skipped because the engine could not set its limits.
     */
    public static function replaySkipped(RedosAnalysis $analysis): bool
    {
        return RedosMode::Confirmed === $analysis->mode
            && null === $analysis->replayed
            && true === $analysis->confirmation?->wasSkipped();
    }

    /**
     * The attack, then the outcome of its replay when one was attempted.
     *
     * @return list<string>
     */
    public static function evidence(RedosAnalysis $analysis): array
    {
        $lines = [];

        if (null !== $analysis->witness) {
            $lines[] = 'Attack: '.$analysis->witness->render();
        }

        if (true === $analysis->replayed) {
            $lines[] = self::replayedLine($analysis);
        } elseif (false === $analysis->replayed) {
            $lines[] = self::notReproducedLine($analysis);
        }

        return $lines;
    }

    /**
     * The severity of a search cost: that of a proven quadratic attempt,
     * medium. The search cost is quadratic: it is looked for only when one
     * attempt is linear.
     */
    public static function searchSeverity(): RedosSeverity
    {
        return RedosSeverity::Medium;
    }

    /**
     * What a search cost means: one attempt is linear, the search that
     * retries it at each start position is not, in PCRE2's interpreter.
     */
    public static function searchMessage(RedosSearchCost $cost): string
    {
        return \sprintf(
            "Quadratic search: one attempt is linear (proven); an unanchored search is quadratic in PCRE2's interpreter (pcre.jit=0, a build without JIT, or (*NO_JIT)); the JIT may avoid it for some patterns. Severity: %s.",
            Ascii::upper(self::searchSeverity()->value),
        );
    }

    /**
     * The attack in its escaped form, what the replay found, why
     * pcre.backtrack_limit does not stop it, and how to remove it.
     *
     * @return list<string>
     */
    public static function searchEvidence(RedosSearchCost $cost, string $pcreVersion): array
    {
        $lines = [
            'Attack: '.$cost->render().'.',
            'pcre.backtrack_limit does not stop it: the limit counts each attempt apart.',
        ];

        if (true === $cost->replayed) {
            $lines[] = \sprintf('Replayed on PCRE2 %s without the JIT: an attempt started further from the end of the run takes more steps.', $pcreVersion);
        } elseif (false === $cost->replayed) {
            $lines[] = \sprintf('Not confirmed by the step replay on PCRE2 %s.', $pcreVersion);
        }

        $lines[] = 'preg_match_all(), preg_replace() and preg_split() retry the same way.';
        $lines[] = 'Anchor the pattern when every match starts at a known place (^, \A, \G or the A modifier), or bound the length of the run.';

        return $lines;
    }

    /**
     * What the search cost of the functions that look for every match
     * means at a call of one of them: one attempt is linear, and the search
     * of preg_match() stops at the first match. After an empty match, the
     * loop of the call retries each position of the run, in PCRE2's
     * interpreter whatever the JIT setting, as the JIT takes no
     * PCRE2_ANCHORED at match time. After a short one, the loop starts a
     * call where it ends, whose attempt reads to the end of the run before
     * it settles on the next.
     */
    public static function everyMatchMessage(string $function, RedosSearchCost $cost): string
    {
        // A call given an offset names that offset; its first call searches
        // from there.
        $called = match ($function) {
            PregFunctions::OFFSET_CALL => 'preg_match() given an offset',
            PregFunctions::OFFSET_LOOP => 'preg_match_all() given an offset',
            default => $function.'()',
        };
        if (PregFunctions::OFFSET_CALL === $function || (PregFunctions::OFFSET_LOOP === $function && SearchCostCause::UnanchoredSearch === $cost->cause)) {
            return \sprintf(
                "Quadratic search from an offset: one attempt is linear (proven), and the search from the subject's start stops at its first match, but %s past the subject's start searches from there, where \"^\" and \"\\A\" no longer hold, \"^\" under m holds after a newline alone and \"\\b\" at the edge of a word, with what is left of the pattern, each of its attempts reading to the end of the run; that is quadratic in PCRE2's interpreter (pcre.jit=0, a build without JIT, or (*NO_JIT)), and the JIT may avoid it for some patterns. Severity: %s.",
                $called,
                Ascii::upper(self::searchSeverity()->value),
            );
        }

        // A loop that calls preg_match() itself makes no retry: its cost
        // is the one of the attempts that read the run before they settle
        // on a match, short or empty.
        if (PregFunctions::MATCH_LOOP === $function) {
            return \sprintf(
                "Quadratic search over short matches: one attempt is linear (proven), but the loop that calls preg_match() again where each match ends finds a short or an empty match at each position of the run, and each attempt reads to the end of the run before it settles on it; that is quadratic in PCRE2's interpreter (pcre.jit=0, a build without JIT, or (*NO_JIT)), and the JIT may avoid it for some patterns. Severity: %s.",
                Ascii::upper(self::searchSeverity()->value),
            );
        }

        if (SearchCostCause::ShortMatch === $cost->cause) {
            return \sprintf(
                "Quadratic search over short matches: one attempt is linear (proven), but %s finds a short match at each position of the run, and each attempt reads to the end of the run before it settles on it; that is quadratic in PCRE2's interpreter (pcre.jit=0, a build without JIT, or (*NO_JIT)), and the JIT may avoid it for some patterns. Severity: %s.",
                $called,
                Ascii::upper(self::searchSeverity()->value),
            );
        }

        // A call past the first searches the run where an assertion that
        // held for the first one no longer does.
        if (SearchCostCause::UnanchoredSearch === $cost->cause) {
            return \sprintf(
                "Quadratic search past the first match: one attempt is linear (proven), and preg_match() stops at its first match, but %s starts its next calls where the last match ended, where \"^\" and \"\\A\" no longer hold, \"^\" under m holds after a newline alone and \"\\b\" at the edge of a word, and one of them searches the run with what is left of the pattern, each of its attempts reading to the end of the run; that is quadratic in PCRE2's interpreter (pcre.jit=0, a build without JIT, or (*NO_JIT)), and the JIT may avoid it for some patterns. Severity: %s.",
                $called,
                Ascii::upper(self::searchSeverity()->value),
            );
        }

        return \sprintf(
            "Quadratic search after an empty match: one attempt is linear (proven), but %s finds an empty match at each position of the run and, as PHP does after every empty match, tries that position again for a non-empty one, which reads to the end of the run; PHP runs that retry in PCRE2's interpreter, whatever pcre.jit. Severity: %s.",
            $called,
            Ascii::upper(self::searchSeverity()->value),
        );
    }

    /**
     * The attack, why pcre.backtrack_limit does not stop it, what the
     * replay of the retry or of the attempt found, and how to remove it.
     *
     * The search of preg_match() given an offset (PregFunctions::OFFSET_CALL),
     * and the loop of preg_match_all() given one (OFFSET_LOOP), name the
     * offset past the attack's first character.
     *
     * @return list<string>
     */
    public static function everyMatchEvidence(RedosSearchCost $cost, string $pcreVersion, ?string $function = null): array
    {
        $fromOffset = PregFunctions::OFFSET_CALL === $function || PregFunctions::OFFSET_LOOP === $function;
        $attack = $fromOffset
            ? [
                \sprintf('Attack: %s, from offset %d.', $cost->render(), self::firstCharacterLength($cost)),
                'A call at a later offset is as slow with as much text before the run.',
            ]
            : ['Attack: '.$cost->render().'.'];
        if (SearchCostCause::UnanchoredSearch === $cost->cause) {
            return [
                ...$attack,
                'pcre.backtrack_limit does not stop it: the limit counts each attempt apart.',
                ...match ($cost->replayed) {
                    true => [\sprintf('Replayed on PCRE2 %s without the JIT: an attempt of that call started further from the end of the run takes more steps.', $pcreVersion)],
                    false => [\sprintf('Not confirmed by the step replay on PCRE2 %s.', $pcreVersion)],
                    null => [],
                },
                match (true) {
                    PregFunctions::OFFSET_LOOP === $function => 'The first call from that offset reads the rest of the run at each of its attempts.',
                    $fromOffset => 'The search from the subject\'s start stops at the first match, before the run.',
                    default => 'preg_match() and preg_grep() stop at the first match, before the run.',
                },
                'Bound the length of the run; an alternative tied to the subject\'s start does not protect the others past it.',
            ];
        }

        $lines = [
            ...$attack,
            'pcre.backtrack_limit does not stop it: the limit counts each call apart.',
        ];

        if (true === $cost->replayed) {
            $lines[] = \sprintf('Replayed on PCRE2 %s without the JIT: the %s at a position further from the end of the run takes more steps.', $pcreVersion, SearchCostCause::ShortMatch === $cost->cause ? 'attempt' : 'retry');
        } elseif (false === $cost->replayed) {
            $lines[] = \sprintf('Not confirmed by the step replay on PCRE2 %s.', $pcreVersion);
        }

        if (SearchCostCause::ShortMatch === $cost->cause) {
            $lines[] = 'preg_match() and preg_grep() stop at the first match and read the run once.';
            $lines[] = 'Bound the length of the run; ^ or \A before every alternative stops it, \G and the A modifier do not.';

            return $lines;
        }

        $lines[] = 'preg_match() and preg_grep() stop at the first match and make no such retry.';
        $lines[] = 'Make every match read at least one character, or bound the length of the run; ^ or \A before every alternative stops it, \G and the A modifier do not.';

        return $lines;
    }

    /**
     * The bytes of the attack's first character: one, or under u those its
     * UTF-8 lead byte announces.
     */
    private static function firstCharacterLength(RedosSearchCost $cost): int
    {
        $lead = \ord($cost->prefix[0] ?? "\0");

        return match (true) {
            !$cost->unicode || $lead < 0xC0 => 1,
            $lead < 0xE0 => 2,
            $lead < 0xF0 => 3,
            default => 4,
        };
    }

    /**
     * "Not reproduced on PCRE2 10.49", and why: PCRE2 gives up at once on
     * the attack, or the replay stopped at its recursion limit before it
     * could count the backtracks.
     */
    private static function notReproducedLine(RedosAnalysis $analysis): string
    {
        $confirmation = $analysis->confirmation;
        foreach ($confirmation->samples ?? [] as $sample) {
            if (\PREG_RECURSION_LIMIT_ERROR === $sample->pregErrorCode) {
                return \sprintf('Not reproduced on PCRE2 %s: the replay stops at its recursion_limit %s first, at length %d.', $analysis->pcreVersion, $confirmation->recursionLimit ?? 'default', $sample->inputLength);
            }
        }

        return \sprintf("Not reproduced on PCRE2 %s (PCRE's optimisations defuse it).", $analysis->pcreVersion);
    }

    /**
     * "Replayed on PCRE2 10.49: preg_match fails from length 17
     * (backtrack_limit 100000, JIT off)", or "preg_match() without $matches
     * fails" when the replay ran that call: the length is the byte length of
     * the build that failed, and the limit is the one that build actually
     * hit (the backtrack limit, the recursion limit or the JIT stack), with
     * the JIT setting the confirmation reports.
     */
    private static function replayedLine(RedosAnalysis $analysis): string
    {
        $confirmation = $analysis->confirmation;
        $failure = null;

        foreach ($confirmation->samples ?? [] as $sample) {
            if (\in_array($sample->pregErrorCode, [\PREG_BACKTRACK_LIMIT_ERROR, \PREG_RECURSION_LIMIT_ERROR, \PREG_JIT_STACKLIMIT_ERROR], true)) {
                $failure = $sample;

                break;
            }
        }

        $settings = [];
        $limit = match ($failure?->pregErrorCode) {
            \PREG_RECURSION_LIMIT_ERROR => null !== $confirmation?->recursionLimit ? 'recursion_limit '.$confirmation->recursionLimit : null,
            \PREG_JIT_STACKLIMIT_ERROR => 'JIT stack limit',
            default => null !== $confirmation?->backtrackLimit ? 'backtrack_limit '.$confirmation->backtrackLimit : null,
        };
        if (null !== $limit) {
            $settings[] = $limit;
        }

        if (null !== $confirmation?->jitSetting) {
            $settings[] = '0' === $confirmation->jitSetting ? 'JIT off' : 'JIT on';
        }

        return \sprintf(
            'Replayed on PCRE2 %s: %s fails%s%s.',
            $analysis->pcreVersion,
            Confirmation::WITHOUT_MATCHES === $confirmation?->note ? Confirmation::WITHOUT_MATCHES : 'preg_match',
            null !== $failure ? ' from length '.$failure->inputLength : '',
            [] !== $settings ? ' ('.implode(', ', $settings).')' : '',
        );
    }
}
