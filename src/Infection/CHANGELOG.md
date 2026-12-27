CHANGELOG
=========

The mutants a release produces are part of what it promises: a patch
release keeps every mutator's operators and their order, so a suite's
mutation score moves only with the code under test. New operators, new
mutators and deliberate changes to what is dropped come in a minor release,
listed here. A fix in the shared analysis that corrects a wrong verdict may
ship in a patch, listed here as a behavioural fix. The text of a kill string
may change in any release; Infection's identifier of a mutant does not
include it.

2.0
---

 * First release: six Infection mutators for the regex literals of
   `preg_*()` calls — `RegexQuantifier`, `RegexAnchor`, `RegexCharClass`,
   `RegexAlternation`, `RegexFlag` and `RegexEscape`.
 * The automata no longer prove a mutant alike where PCRE2 runs a
   possessive otherwise than written, and such a mutant is produced: a
   character repeated before a possessive or atomic group that may match
   nothing, which PCRE2 makes possessive (`/a+(?:b)?+a/` finds nothing in
   `aa`, where `/a+(?:b)?a/` finds it); a possessive repeat of a group that
   captures, for a target before PCRE2 10.44, whose JIT keeps the group
   from an earlier start; and, without `u`, a possessive proven on a byte
   past ASCII against a class the tables of the locale decide.
 * A mutant the automata prove behaves as the original for the call is not
   produced: whether a match exists for `preg_match()` with a pattern and a
   subject alone and for `preg_grep()`, the matches in every run for every
   other call.
 * A mutant proven alike is produced where PCRE2's JIT, which PHP runs by
   default, may read it apart from the original: `/(aa|(a)){2,}/` for
   `/(aa|(a)){2,}+/`, of which the JIT up to PCRE2 10.50 finds the mutant
   alone in `aa`, was left out, though a test on `aa` kills it.
 * The automata judge a mutant of a pattern that holds a lookaround, `\b`,
   `\B`, `^` or `$` under `m`, an atomic group or a possessive quantifier
   for a call that reads the matches: `/(?=\d)\w*x/` for `/(?=\d)\w+x/` is
   not produced, as both match alike, and `/\bfo*/` for `/\bfo+/` carries
   the shortest subject that kills it, `f`.
 * Each produced mutant carries the subject that kills it when one is
   found, checked against the running engine for the call as written, as
   `(?#kill: "…")` before the closing delimiter — `(?(DEFINE)kill: "…")`
   under the `#` delimiter.
 * Mutants the engine refuses, mutants whose backtracking the ReDoS
   analysis proves exponential where the original's is not, and mutants alike another one already
   produced are left out.
 * The replay does not run a call on a subject longer than 120 bytes, the most
   a hint holds once written: it was run on both patterns and then written
   into no hint. A shorter subject whose escapes pass 120 bytes is still run.
