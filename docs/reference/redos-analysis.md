---
description: "What a PHPRegex ReDoS verdict guarantees and where it stops: the witness, confirmed mode, the cost of a search, the heuristics, every result field."
head_title: "ReDoS analysis reference: guarantees and limits"
---
# ReDoS Analysis Reference

This page is the exact behaviour behind the verdicts the [ReDoS guide](../guides/redos.md) teaches you to read: what a proof covers and where it stops, how the attack is built and replayed, what the search of a pattern costs beyond one attempt, when the heuristics decide, and every field of the result. Start with the guide; come here when a verdict surprises you.

<div class="page-filter">
  <label class="visually-hidden" for="page-filter-input">Filter the ReDoS analysis reference</label>
  <input type="search" id="page-filter-input" data-unit="sections" data-unit-level="any" placeholder="Filter by section or verdict — e.g. guarantee, proven, heuristic" autocomplete="off" spellcheck="false">
  <span class="page-count"></span>
</div>
<p class="page-empty" role="status" hidden>Nothing matches that filter — try a shorter fragment, or press Escape to see the whole page again.</p>

## How ReDoS shows up in PHP

In PHP, a vulnerable pattern rarely hangs: it fails silently. Measured with PHP 8.4 and PCRE2 10.49, the default `pcre.backtrack_limit` of 1,000,000 and the JIT (PCRE2's just-in-time compiler, enabled by default since PHP 7.0 via `pcre.jit=1`) on:

- `/(a+)+$/`, `/(\w+\s?)+$/` and `/^(\d+)*$/` make `preg_match()` return `false` (<q>Backtrack limit exhausted</q>) on 19 characters followed by `!`, after about 2 ms. `/(a|aa)*$/` fails from 29 bytes, `/a*a*a*$/` from 1,412. Code that reads the result as a boolean lets through, or rejects, whatever it is given.
- A polynomial pattern is a CPU problem the limit does not see. `/a*a*$/` never trips it, but takes about 20 ms on 10,000 characters, 0.4 s on 50,000 and 6.5 s on 200,000.
- PCRE's optimizations defuse some ambiguity, never add any. `/(a+)+b/` rejects 5,000 `a`s at once, because the `b` every match needs is absent; with a `b` after a character the loop cannot take, as `a…a!b`, it fails from 21 bytes like `/(a+)+$/`.
- Lookaround bodies backtrack too: `/(?=(a+)+b)/` fails from 21 bytes on `a…acb`.
- Atomic groups and possessive quantifiers do not backtrack: `/^(?>a+)+$/` rejects 5,000 `a` and a `!` in a few hundredths of a millisecond.
- The functions that look for every match cost more than `preg_match()`: `/a*b|a/` takes no measurable time with `preg_match()` on 80,000 `a`, and about a second with `preg_match_all()`.
- `preg_match()` called without `$matches` does not stop at an empty match: it searches again for a non-empty one. `/a*|(b+)+$/` returns `1` on 25 `b` and a `!` when `$matches` is passed, and `false` (<q>Backtrack limit exhausted</q>) when it is not.

## What the verdict means

For every pattern inside the subset of PCRE it models, `RedosAnalyzer` builds an automaton - a machine that lists every way the pattern can be tried - of PCRE's backtracking, with the alternatives and quantifiers tried in PCRE's order, and computes the **complexity class** of one match attempt:

| complexity | what it means | severity |
|---|---|---|
| `linear` | no input makes an attempt backtrack beyond a linear number of steps | `safe` |
| `polynomial`, degree 2 | an input makes an attempt cost n² steps | `medium` |
| `polynomial`, degree 3 or more | n³ steps or more | `high` |
| `exponential` | 2ⁿ steps | `critical` |

`proof` says who decided:

| proof | meaning | severity |
|---|---|---|
| `proven` | the model proved the class | from the class, as above |
| `heuristic` | the pattern holds a construct outside the model, or an ambiguity no input drives: the structural heuristics decided | the heuristics' severity |
| `budget_exceeded` | the model ran out of its budget: the heuristics decided | the heuristics' severity |
| `not_analyzed` | no analysis ran: the mode was off, the pattern ignored, or the analysis failed | `safe` (off, ignored) or `unknown` (error) |

The command line, the lint reports, the MCP server and the PHPUnit assertions print the same headline, from `RedosAnalysis::headline()`; the tips of PHPStan and the playground say the same in their own words. It never says a bare "safe", and it is about one match attempt: `regex analyze` and `regex debug` add what [the search that retries it](#the-cost-of-an-unanchored-search) costs, as in `safe (proven) for one attempt, quadratic search`:

| headline | when |
|---|---|
| `safe (proven)` | proven linear |
| `Polynomial backtracking, degree 3 (proven)` | proven polynomial, with its degree |
| `Polynomial backtracking, degree 2 or more (proven)` | proven polynomial of that degree at least: the bound proven is higher, or none is |
| `Polynomial backtracking (proven)` | proven polynomial, degree not determined |
| `Exponential backtracking (proven)` | proven exponential |
| `Potential backtracking (heuristic)` | the heuristics found a risk, inside or over the budget |
| `no risk found (heuristic)` | the heuristics found nothing |
| `not analyzed` | the mode was off or the pattern was ignored |
| `not analyzed (budget exceeded)` | over the budget, and the heuristics found nothing |
| `not analyzed (analysis error)` | the analysis failed, or the pattern is invalid |

### The guarantee

`safe (proven)` says, plainly: no input can be matched in two different ways by the model, but by a loop the engine never backs out of far, or by two loops it never reads together, and no lookahead body is re-read at each step of a loop, so one match attempt stays proportional to the length of the input. Precisely: the model of the pattern holds no ambiguity, neither exponential nor polynomial, but in a loop every run abandoned inside of which is bounded, or between two loops read for one way out of the first at a time (see below), and no lookaround reads a run again at each step of a loop. So in one match attempt at one start position, no input drives a backtracking engine that follows PCRE's order beyond a linear number of steps, the work inside its lookarounds included, on the pattern as analysed. PCRE's optimizations can only lower that cost, and the proof reads one of them: PCRE2 moves a possessive or atomic repeat of every character to the end of the subject in one step and gives none of it back, so the loops before it read it at no cost. `/\A.+.*+x/s` is `safe (proven)` (0.10 then 0.41 ms on 8,000 then 32,000 `!` and `!x` without the JIT), where `/\A.+.*+x/`, whose `.*+` reads one character at a time again for each character `.+` gives back, is quadratic (2.7 then 43 ms on 2,000 then 8,000). That repeat is `.*` under `s`, whatever the newline convention, or `\p{Any}*`, both read one character at a time by the JIT before PCRE2 10.34, so the verdict stays polynomial for an earlier target; and a class of every character, as `[\s\S]*+` or `[\x00-\xff]*+`, from PCRE2 10.45 only, which compiles it to the same item: `/\A.+[\s\S]*+x/` is quadratic for PCRE2 10.44 (1.1 then 18 ms on 2,000 then 8,000 `!` and `!x`). `\N`, a group around the dot, `[\s\S]` under `/u` or `(*UCP)`, where `\s` and `\S` are Unicode properties, a class holding another property without `/u`, such as `[\p{L}\P{L}]*+`, and a property alone other than `\p{Any}`, such as `\P{Cs}*+` (`/\A.+\P{Cs}*+x/` takes 0.68 then 11 ms on 1,000 then 4,000 `!` and `!x`), are read one character at a time, and keep their degree; a bounded repeat keeps the verdict it had, read as unbounded.

A loop read in two ways that no suffix makes fail is linear all the same. In `/^(?:a|a)+./` the loop reads every `a`, the dot fails at the end, the loop gives one `a` back and the dot reads it: whatever character the loop can go on with, success is sure a character later. The engine never backs out of a part of the attempt that holds a success, so every run it abandons inside the loop is short, and the two ways around the loop cost nothing: 35 then 67 steps on 16 then 32 `a` and a `!` in the interpreter, the steps `/^(?:a|b)+./` takes. The analysis proves it so: from what follows each state of the loop, it reads the sets of states an abandoned run may stand at, character after character, and the pattern is `safe (proven)` when none of them keeps the run inside the loop for ever, and the ways into the loop times the ways the run reads it over its longest stretch and leaves it, every path counted along the whole attempt, through the loops before and after it, stay within 1,024, the margin of the paths one attempt tries at once (see below). `/^(?:a|aa)+./`, `/^(?:a|a)*./`, `/^(?:a|a)+.+/`, `/^(?:a|a)+.{3}/` and `/(*NOTEMPTY)^(?:a\K|a)+/` are proven linear that way. `/^(?:a|a)+$/` and `/^(?:a|a)+.$/` are exponential, a suffix failing after every way out of the loop, and `/^(?:a|a)+.{20}/` is not proven: its abandoned run is bounded, twenty characters, but read in some four million ways, and PHP exhausts its backtrack limit on 60 `a` and a newline. So is a loop reached by many empty routes: ten groups `(?:|)` before the `a` of `/^(?:(?:|)…a)+./` give 1,024 ways to it, and one attempt on one `a` and a newline takes 1,049,601 steps. The check is not made where the model may count a success the engine refuses: a lookaround on the way from the state to the success, unless it is the one every way on from the state crosses, which then fails before anything else is read or lets the success hold (`/(?:a|a(?!c))*/` is `safe (proven)`, `/(?:a(?=a)|a(?=a))*(?!a)/` is not), an atomic group or possessive repeat the model keeps with every way through it (one that reads nothing included: `/(*NOTEMPTY)^(?:a|a)+(?>\K|)/` commits to the empty match `\K` leaves, which the option refuses, and the interpreter doubles its steps with each `a`), a bounded repeat it reads as unbounded, `$` or `\Z` before a final newline; and it reads 64 sets of states at most, so `/^(?:a|a|bc)+.{6}/`, linear on the engine, is left to the heuristics. A run abandoned after the loop, in a loop of its own, is read as any other link, so `/^(?:a|a|ab)+(?:[ab]*c|a)/`, quadratic (160 then 454 steps on 6 then 12 `ab` and a `!`), is not proven linear. Such a pattern has no `upperBoundDegree`: the state with two paths back to itself is there. A loop whose success fails only at the end of the subject is set aside too, when whatever character follows each state of it leads to a sure success: each round reads that state, so the engine meets the end on the last character only, gives it back, and succeeds before it. `/\A(?:\n|\n)+^/m`, whose `^` holds after a newline only where something follows (37 then 69 steps on 16 then 32 newlines), `/\A(?:\n|\n)+(?:^$|[^\n])/mD` and `/\A\n*\n*^/m` are `safe (proven)` that way, where `/\A(?:\n|\n)+(?:^\z|[^\n])/m`, which a newline more cannot save, stays exponential. `/^(?:a|a)+[^x]{0,20}./s` is `safe (proven)` that way too, on the one round of the bounded repeat the analysis reads as the engine does: the dot reads whatever follows the loop, at once or after that round (22 then 38 steps on 8 then 16 `a`). `^` under `m` is read as PCRE2 reads it, at the start and after a newline something follows: `/^(?:a|a)+./m` and `/\A(?:\n|\n)+\n^/m` are `safe (proven)`, and `/\A(?:\n|\n)+\n^(?:\z|.)/m`, which takes 285 then 18,429 steps on 6 then 12 newlines, is exponential.

Two loops that read the same characters are linear too where the engine never reads the second one for two ways out of the first at once. In `/^.*'.*'/` the first `.*` can be left at any quote, and the second reads the rest of the line after it. But a run of the second that meets another quote matches there, so the engine abandons one long run only, the one after the last quote: 51, 99 and 195 steps on `"a" x n . "'" . "a" x n`, for 16, 32 and 64, and `/^.*'.*"/`, whose second loop goes on past the quotes, 138, 530 and 2,082 on as many `'`, a newline and a `"`. The analysis reads the sets of states an abandoned run may stand at, beside the states of the first loop that read the same characters. The pattern is `safe (proven)` when no later way out of the first loop gets to a loop while that run is still in the second one and both may fail. `/(.*)'(.*)'(.*)/i`, `/field_block:.*:.*:(.*)/` and `/<p>(.*?)<\/p>\s*<p>(.*?)<\/p>/` are proven linear that way, for one attempt. A third quote, `/^.*'.*'.*'/`, is not: two runs may be read together there, and the heuristics decide. Like the one before, the check is not made with a lookaround, a `$` without `D`, or an atomic group the model keeps with every way through it.

Any other ambiguity the analysis finds but cannot turn into a working attack is never called linear: the verdict falls back to the heuristics, and `abstractions` says why:

```bash
vendor/bin/regex analyze '/(\w*a\w+)+\b/'
```

```
  Status     : Potential backtracking (heuristic)
  Severity   : CRITICAL (score 10)
  Mode       : THEORETICAL
  Confidence : HIGH, judged by the shape of the pattern, not proven
  Model: ambiguity without witness at offset 1
```

A proven degree is one its witness - the attack input, built as described under
[The witness](#the-witness) below - reaches: the loops of the chain read the
word the witness pumps. In `/^[!a]*.*a*b$/` the three loops read `a`, so the
witness is `"a" x n . "\nb"`, cubic (2.7, 13.3 and 149 ms on 250, 500 and
1,000 `a` without the JIT), where `"!" x n . "\nb"` would be quadratic. In
`/^[!]*[!a]*a*b$/` the first link reads `!` alone and the second `a` alone:
no pump drives the three loops, so degree 3 has no witness, though
`"!" x n . "a" x n . "\nb"` is cubic. The first two loops both read `!`, and
`"!" x n . "\"b"` is quadratic: the verdict is
`Polynomial backtracking, degree 2 or more (proven)`, with that witness (see
[A lower bound](#a-lower-bound)). Where every
loop reads the words of all the links, the witness pumps them one after the
other: in `/^.*a.*b.*c$/` the first link reads `a` and the second `b`, and
`"aabb" x n . "\nc"` is cubic (3.9 then 30 ms on 50 then 100 pumps without
the JIT; PHP gives up at its default backtrack limit from 80 pumps).

The limits of the guarantee, each one deliberate:

- **One match attempt.** The verdict covers one match attempt, at one start position. When it fails, `preg_match()` tries again at the next start position the search allows: a search is *unanchored* as long as it can start later. A `^` or `\A` in one alternative only does not anchor it (`/^z|a+$/` matches at offset 1 of `"baaa"`), a `^` under `/m` also matches after a newline, and PCRE2 may skip positions it can rule out. `preg_match_all()`, `preg_replace()` and `preg_split()` look for every match. Those retries can multiply the cost of an attempt by the length of the subject: a degree-k per-attempt verdict costs up to n^(k+1) steps over an unanchored search. `/a*a*b/`, `polynomial` of degree 2 for one attempt, searches `"a" x n . "!b"` in 95, 730 and 5,745 ms for n = 1,000, 2,000 and 4,000 in PCRE2's interpreter, eight times as long each time the length doubles, and in 2.8 ms at 4,000 with the JIT. When one attempt is proven linear, the analysis looks for the run that makes the search quadratic: see [The cost of an unanchored search](#the-cost-of-an-unanchored-search). A pattern that matches inside the run is not reported there: `/a*b|a/` is `safe (proven)`, and the `preg_match_all()` figure above is that multiplication, reported at the calls that look for every match (see [The search of the functions that look for every match](#the-search-of-the-functions-that-look-for-every-match)). The second search `preg_match()` runs without `$matches` after an empty match is covered: for a pattern that can match empty, the analysis also models an attempt where an empty match at its start does not count, which is why `/a*|(b+)+$/` is exponential. `preg_match()` returns at the first match of its search, and that second search follows it: where a witness starts after a character the pattern looks behind, through a lookbehind, `\b` or `\B`, the attempt at each character before it must fail on the engine, for the first search as for the second. `/(?<=!)(?:|(?:a|a)*$)/` is exponential on `"!" . "a" x n . "!"`, and `/\B(?:a|a)*$/` on `"0" . "aa" x n . "!"`; `/(?:|(?<=!)(?:a|a)*$)/` and `/(?:\B(?:a|a)*$|b?)/`, which match empty at the start of any subject, are not. Measured without the JIT, `/a*a*$/`, quadratic per attempt, takes:

  - 12 ms on 500 `a` and a `b`,
  - 87 ms on 1,000 `a` and a `b`,
  - 659 ms on 2,000 `a` and a `b` - eight times as long each time the length doubles.
- **The paths an attempt tries at once are bounded.** An attempt that fails tries every path through the pattern, and the analysis counts them all: each empty route, each way one input is read, each route that dies at a check, as `\b` between two word characters, multiplied along the whole attempt, across its loops and into a lookaround's body, which runs once for each path through it. Paths that leave a loop at different times and meet at one position add up, as do the paths of loops read side by side. Past 1,024 at once on one input, the cost of a character is out of the model, and a pattern otherwise linear is left to the heuristics: ten groups `(?:b{0}|)` before an `x` and ten after it, then `\ba`, take 1,048,577 steps on `xa` with no loop at all, every route after the `x` dying at `\b`; ten copies `(?:a|[a])` before `x+` and ten groups after it, then a dot, 1,048,577 on ten `a`, an `x` and a newline, each part within the margin; `/^a+a{0,15}b+b{0,15}c+c{0,15}d+d{0,15}e+e{0,15}f/`, 9,437,177 on sixteen of each letter and a newline, each loop giving the next sixteen ways at once. The paths are counted stretch by stretch first, each loop entered by the ways of every stretch before it, added up; past the margin that way, the attempt is read whole on one input, in the order the engine tries its paths and up to a success it stops at, a bounded repeat whose copies read one input in two ways read as its copies. So a chain of loops no input enters twice stays `safe (proven)`: the pattern of semver.org, or `/^(?:0|[1-9]\d*)(?:\.(?:0|[1-9]\d*)){8}$/`, whose last loop the first count enters in 256 ways and one input in one. The copies of such a repeat are read in a pattern without lookaround only: two patterns of mpdf's Indic shaper, every repeat bounded, are `safe (proven)` that way. In a pattern without lookaround whose every repeat is bounded, by 16 at most unless the count is exact, where such a repeat read as a loop leaves an ambiguity without witness, the attempt is read on the copies alone, in the order the engine tries its paths: a success after the repeat was left early cuts every other way through the copies. The third pattern of the shaper, 83 steps on the costliest subject a search found and as many on sixty-four copies of it, is `safe (proven)` that way; `/^(?:a.?){0,10}(?:\d|\w){2,10}(?:(?:a|.)b?){1,16}\b/`, past 1,024 paths at once in that order too, keeps the heuristics' verdict, and PHP gives up on it on 29 characters. A reading that takes more than 16,384 steps is given up, and the attempt stays as the stretches count it.
- **The pattern as analysed.** A bounded repeat `{m,n}` whose `n` is above 16 is analysed as `{m,}`, and so is any bounded repeat whose copies can read the same input in two ways. An exact count `{n}` has no optional copy and is kept as written whatever `n`: `/(?:a{17})+b/` is proven linear, as `/(?:a{16})+b/` is. An atomic group or possessive quantifier whose body is more than one run over one set, than an alternation of one-character branches (read as one character of their union, `(?>a|\d)`), or than greedy unbounded repeats of such a run each taken at most once at least (`(?:a+)++`, read as the longest run it commits to), is kept as written: a body that splits a run into many copies, `(?:a+){30,}+`, tries every way to split it before it fails, atomic or not. An atomic group whose first alternative is a repeat allowed no round always matches through it and never tries the others: `(?>[^x]*|y)` is read as `(?>[^x]*)`, so `/^(?:a|a)+(?>[^x]*|y)(?:x|\z)/` is `safe (proven)` and `/^(?:a+)+(?>.*|y)\b/` exponential. PCRE2 makes a repeat of one character possessive when it finds what may follow it apart from that character, and it finds so of a few items that do read it: a part of an atomic group, or of a bounded possessive repeat of a group, that may match nothing, read as if the group could not be skipped, and a few pairs its tables name apart though they share a character, as `\h` and `\S` (U+00A0), or `\p{Pc}` and `\w` under `/u` (the underscore). Such a repeat never gives back what the pattern after it needs, and it is read possessive, as PCRE2 runs it, in each copy PCRE2 writes out of a repeated group, the comparisons counted as PCRE2 counts them: the 1,000th of the pattern, and each one after it, leaves its repeat as written, and so does an optional lookaround after the repeat, or a group, a condition, a definition, a script run or a call allowed no round, `{0}`: `/^ba*(?=b)?+a*c/` is quadratic (1.2, 4.2 then 16 ms on 2,000, 4,000 then 8,000 `a` and `!c` without the JIT), and is not `safe (proven)`. `/^(?:\n|\n)+\n*(?:y)?+[\s\S]/` exhausts the backtrack limit on 26 newlines, though it matches them without auto-possession, and is exponential, as `/^(?:1|1)+\d*(?:\s)?+\d/` is, which PHP gives up on with 18 `1`; `/^a*a*(?:b)?+a/` is quadratic. A repeat of any character right before `\z`, `.*` under `s`, moves to the end of the subject in one step, and is read so: `/^\w*.*\z(?<!a)/s` is `safe (proven)` and `/^a*a*.*\zx/s` of degree 2. PCRE2 reads a class of every character so from 10.45 on, and `/^\w*[\s\S]*\z(?<!a)/` is of degree 2 for a target before it. A repeat PCRE2 makes possessive so while it runs lazy, or in one copy of a group and not in another, or by a comparison the analysis does not read, as of a case property under `i` with an item it shares a character with, is outside the model, and so is a pattern whose comparisons read more than 50,000 items, as a run of 317 different optional characters does: the heuristics decide. `/\h+?\S/` finds nothing in `"\xA0\xA0"`, which it matches without auto-possession. A possessive run, or one alone in an atomic group, whose bound the analysis reads as unbounded is kept as written: read as the longest run, it would leave nothing to what follows, where the engine stops at the bound; `/x.{0,20}+\b(?:a|a)+$/` is exponential. Each repeat analysed as unbounded and each atomic body kept as written is listed in `abstractions` (`{3,20} at offset 1 analysed as {3,}`, `atomic group at offset 1 over-approximated`) and printed on a `Model:` line, so you can see what the proof is about; the two bodies read exactly, as `(?>a|\d)` and `(?:a+)++`, are not listed, as their model loses nothing. The class is the class of that model: a bounded repeat analysed as unbounded can be reported exponential where PCRE's cost stays polynomial, and confirmed mode then says the attack was not reproduced. The widening never makes a success sure: an ambiguous loop is set aside only when what follows it succeeds on a path that takes one round at most of such a repeat and goes through no such body, so `/^(?:a|a)+[^x]{0,20}(?:x|\z)/`, which PHP fails on with 20 `a` and 30 `b`, is not `safe (proven)`, where `/^(?:a|a)+[^x]*(?:x|\z)/` is. One body is read through all the same, the one the engine can fail neither in nor after: a way through it reads nothing and asks nothing, so it matches wherever the engine tries it, and whichever way the engine commits to, what follows succeeds without reading. `/^(?:a|a)+(?>y|)/`, `/^(?:a|a)+(?:bc)*+y?/` and `/^(?:a|a)+[^x]{0,20}(?>y|)/` are `safe (proven)`; `/^(?:a|a)+(?>y|)$/`, whose `$` may fail after the group, and `/^(?:a|a)+(?>bc|b)/`, whose group may fail, stay exponential, and so does `/(*NOTEMPTY)^(?:a|a)+(?>y|)\K/`, whose empty match the option refuses. Nothing is proven from a way through such a body the engine may not take: a loop after one adds nothing to a proven degree, a pump that crosses one proves nothing, and where the way to the loop goes through one, the engine is asked whether the attempt gets there. `/^b(?:ab?)*+(?:a|a)*c/`, whose possessive group reads the whole run (25, 45 then 85 steps on 20, 40 then 80 `a` and `!c`), is not exponential, and `/^(?>ab|a)(?:c|c)*$/`, whose group takes its second way, is. An ambiguity such a repeat leaves without witness, read as a loop that rejects nothing, is looked for again with the bounded repeats written out as their copies, up to 64: `/^(?:a|a)+[^x]{0,20}(?:x|\z)/` is then exponential, twenty-one characters that are not an `x` failing after every way out of the loop, and `/^a*a*[^x]{0,20}(?:x|\z)/` quadratic; past 64 copies, `[^x]{0,65}`, the heuristics decide. A pump whose outermost loop is such a repeat holds up to its bound only, whatever loop inside it or beside it the other path goes round: it is proven once PHP's PCRE2, run under its default limits, its attempt pinned to the start, gives up at the backtrack limit on the witness, on the pump with one of its characters written 2, 8 or 32 times, each copy then reading a longer run, or on a part of the pump inside one copy, pumped where the rest of the copy stands around it; the witness it gives up on is published. `/^(?:a|a){1,40}$/`, `/^(?:\d{1,3}\.?){1,30}$/` and `/^(?:a+){1,30}$/` are then exponential (proven), and so is `/^-?(\d+\.?\d*|\.\d+)(:-?(\d+\.?\d*|\.\d+)){0,15}\z/` on `"0" . ":000" x n . "!"`, whose copies of `":00"`, two ways each, never reach the limit. `/^(?:a|a){1,16}$/`, which never reaches it, keeps the heuristics' verdict, and so does `/^(?:0*[0-9]?[0-9]\.){1,3}x/`, reported exponential before: each copy ends at a dot and reads its digits in two ways at most (78 steps on 16 or 64 `000.` and `!x`, the interpreter without auto-possession). A loop of the pattern around such a repeat starts its count again at each round: `/(?:(?:a|aa){17})+b/` is proven exponential without asking the engine.
- **Lookarounds may fail.** The model does not evaluate what a lookahead or lookbehind requires: it counts every run through one as possibly failing, so that the engine may keep backtracking past it. A lookaround never turns a vulnerable pattern into `safe (proven)` (`/(a+)+(?=b)/` is exponential, and PHP fails on it from 20 bytes). A witness of a pattern holding a lookaround is asked of the running PCRE2 before it proves anything, on a few pumps, its attempt pinned where it starts and run under the backtrack and recursion limits PHP sets by default, or lower ones where the pattern holds many captures or its steps read much text, whatever the ini says. All that one analysis asks the engine draws on one budget, counted in steps, in captures copied and in text read, and never in time, about half a second of work and a second at most on the patterns measured: past it, the ambiguity stays without witness. Where the model leaves a success undecided, the attempt must fail there; where it decided that every way tried up to the loop fails, a later one may still match, once the cost is paid. When the way to the loop crosses a lookaround, the attempt must also match up to the end of two pumps, or past it, once the suffix is replaced with one the pattern accepts, so the lookarounds on the way hold: `/(?:(?<=a)(?:a|a)*$)?/`, whose attempt at the start skips the group and matches empty, is not exponential, and `/x(?:(?<=x)(?:a|a)*$)?/`, which reads the run before it settles on the `x`, is. Another way may read the run all the same, so the engine is also asked, on the witness itself, exponential or polynomial, whether the attempt gets to the loop where the run starts, or one or two pumps later: the pattern runs with a group there, read at each round of the loop, that ends the match. `/(?:(?<=!!)(?:\w|a)+$|a*)/m`, whose attempt reads the run with `a*` and never gets past its lookbehind (5 steps on 16 or 32 `aa` and a `!`, either call), is not exponential, and `/^(?:(?=b)a*a*x|a*)/`, whose lookahead asks for a `b` (0.01 ms on 16,000 `a`), is not polynomial, where `/^(?:(?=a)a*a*x|a*)/` (11 then 43 ms on 8,000 then 16,000 `a`) is. Where the attempt never gets to the loop on a suffix, the others the model found are tried, then each of them after what a lookahead asks to read: `/^(?:(?=a*x)a*a*b|a*)/` is polynomial on `"a" x n . "x"` (11 then 43 ms on 8,000 then 16,000 `a`), not on `"a" x n` (0.01 ms). An attempt PHP gives up on under its default limits never gets there: `/(?=a*a*a*a*a*a*(?:$|b))(?:a{10}|a{10})*$/`, whose attempt on two pumps of 20 `a` and a `!` fails in its lookahead without getting to the loop (2,443,520 steps, past the 1,000,000 PHP allows), is not proven exponential on that witness, but on `"a" . "aaaaaaaaaaaaaaaaaaaa" x n`, whose attempt gets there and fails at the end of the subject (259 then 16,387 steps on 3 then 6 pumps). A lookbehind at the start of the pattern leads the witness with what it asks for (`/(?<=\[)…/` gives `"[" . "**" x n . "\n"`). The witness of the retry `preg_match()` makes without `$matches` after an empty match is asked of that retry, pinned and refusing an empty match at its start: `/(?:[^b]|b(?!c)|a)*/`, whose attempt matches the whole of `"b" . "a" x n` (43 then 75 steps on 16 then 32 `a` and a `!`, either call), is not exponential. So is whether the retry gets to the loop: where the run starts with the retry, the group there reads the run before it ends the match, which the retry would refuse empty. `/(?:(?=a*$)(?:a|a)*$|)/`, whose retry fails at once on its lookahead (36 then 68 steps on 16 then 32 `aa` and a `!`, either call), is not exponential, and `/(?:|(?=a)(?:a|a)*$)/`, whose retry gets to the loop past the empty branch (258 then 16,386 steps without `$matches` on 6 then 12 `a` and a `!`), is. A lookaround that fails inside a loop that nothing after it can make fail only ends the loop earlier, where the success after it holds: a character after which a success whatever comes next is reached, past no lookaround, or past the one every way on from it crosses, which fails at once or lets the success hold, ends the attempt once the engine reads it. So `/(?:[^b]|b(?!c)|a)*/`, `/(?:\r(?!\n)|a|a)*/` and `/(?:a|a(?!c))*/` are `safe (proven)`, and `/(?:a|a(?!c))*$/`, whose `$` fails after the run (319 then 20,479 steps on 6 then 12 `a` and a `!`), is not. Where the engine matches on every suffix the model found, each is tried followed by what the body of a negative lookahead reads, which makes it fail: `/(?:[^b]|b(?!c)|a)*$/` is exponential on `"aa" x n . "bc"`. When no witness passes, a lookaround the attempt crosses before the loop, and never after it, is taken to hold, so that a success after it counts, and the witness is looked for again; when none passes still, the heuristics decide. So `/(?<![a-z-])background-color\s*:\s*[^;]+;?/i`, whose witness PHP matched at once, is not proven polynomial: past its lookbehind a success holds after each character of `[^;]+`, and it is `safe (proven)`. A loop the attempt reaches only past a lookaround adds nothing to a proven degree: the degree counts the loops the engine reads for sure, and the verdict then says `or more`. `/^ba*?a*(?!a)a*c/`, whose last loop never reads the run, is of degree 2 or more (134, 464 then 1,724 steps on 10, 20 then 40 `a` and `!c`). The body of an atomic lookaround is analysed as its own search, and its class joins the pattern's. An exponential pump whose two paths themselves run through a lookaround has no witness the model can vouch for: it builds one with the lookaround taken to hold wherever the pump goes, and counts the steps of its attempt in the interpreter, which must take twice the steps a polynomial of the highest degree the pattern could have would take, counted from the pumps that take 1,000 steps to a few more, past those that fill the least length of its loops and what stands outside them, and exhaust `pcre.backtrack_limit` on 64 pumps. Only then is it proven: `/^b(?:(?:(?!a)a)*a)*a*a*a*a*a*c/`, whose lookahead refuses each `a`, takes 3,023, 74,649 then 2,760,749 steps on 4, 8 then 16 `aa`, and is polynomial, of degree 6 or more. `/(?: [[:<:]]{1,2}a)*b/`, whose edge holds once or twice before each `a` (78 then 1,278 steps on 4 then 8 ` a` and a `!`), and `/(?:a|a(?!c))*$/` are exponential that way; `/(?:a(?=b)|a(?=c))*d/`, which the model reads as `(?:a|a)*d` but the engine stops after one `a` (6 steps whatever the run), keeps its ambiguity without witness, and the heuristics decide. Four such witnesses are asked at most in one search, and a pump through a lookaround inside the body of another, `/(?=(?:a(?=a)|a(?=a))*!)/`, stays with the heuristics.
- **The work inside a lookaround counts.** A lookahead's body runs again each time the attempt passes it. Inside a loop, or after one the attempt backtracks into, a body that reads a run re-reads it at every step: two linear parts can thus combine into a quadratic or cubic whole. `/^(?:(?=a+)a)+$/` is the example - there the proof is refused and the heuristics decide:

  - `/^(?:(?=a+)a)+$/` takes 1.1, 4.2, 16 and 74 ms on 2,000, 4,000, 8,000 and 16,000 `a` and a `!` without the JIT, about four times as long each time the length doubles, though the loop and the lookahead are each linear. PCRE2 counts a run of one class as one step, so the backtrack limit never stops it, and confirmed mode cannot replay it.
  - The analysis builds the pattern again with each lookahead read where it stands, as a branch tried first, and a loop that reads, on the same characters, into a loop of a lookahead's body refuses the proof: `abstractions` says `lookaround at offset 4 read again at each step of a loop`, and `upperBoundDegree` adds the body's loops to the attempt's (2 here).
  - A lookahead whose body reads other characters than the loop (`/^\w+(?=\s*$)/`), a bounded one (`(?=a)`, `(?=a{1,100})`), one outside any loop, and one after a possessive run keep their proof.
  - A lookbehind reads a bounded number of characters back, a fixed length or at most 255 when its length varies (`(?<=a{1,256})` does not compile), so its cost stays bounded, unless it holds a lookahead, which is read in place too. A lookahead that reads a run but stops at once (`(?=a+?)`, or `(?!a+)` where the loop reads `a`) loses its proof all the same: the analysis does not tell when a body stops.
  - A negative lookahead whose body fails all over the witness holds at each step, and its body reads the rest of the run each time: the product is proven, so `/^(?:(?!a+b)a)+$/` is `polynomial`, degree 2 (1.1, 4.1 and 17 ms on 2,000, 4,000 and 8,000 `a` and a `!` without the JIT), and so is the tempered token `/^(?:(?!.*foo).)*$/`.
  - A polynomial lookahead read again in a loop adds its degree to the loop's: where a negative lookahead's body fails all over the witness, the lookahead holds at each step and its body costs its own degree there, so `/^(?:(?!a*a*b)a)*$/`, whose body alone is quadratic, is proven of degree 3 (1.0, 7.3 and 51 ms on 200, 400 and 800 `a` and a `!` without the JIT).
  - A positive lookahead, a lookbehind, or a body that matches on the witness keeps the degree its own search proves, and where a loop reads it again the verdict says `or more`, unless the bound proven is that degree: `/^a*(?=a*a*c)x/` is `Polynomial backtracking, degree 2 or more (proven)`, and takes 6,579, 47,971 and 366,275 steps on 32, 64 and 128 `a` and an `x`, n³.
  - A verdict found inside a lookaround's body, or raised by its work in a loop, is asked of the running PCRE2 before it proves anything: its witness is the way the pattern takes to the lookaround, read forward, then the body's own, and the model reads neither whether the attempt gets there with the run ahead nor whether the body fails there. The steps of the attempt are counted on the witness, in the interpreter, with `(*NO_AUTO_POSSESS)`. For an exponential verdict, four pumps more at most must take eight times as many, as many pumps again nearly as many times more, and PHP must give up on 64 pumps; for a polynomial one, the steps must grow as a polynomial of that degree, and go on so on 2,000 bytes. PHP must pay that cost as it searches, from the start of the subject, and on a text longer than any length the pattern counts: `/ba{16}|(?<=b)(?:a|a)*c/`, whose attempts before the attack read all of it, and `/^(?=.{1,2048}$)https?:\/\/\w*\w*\/$/`, which refuses a longer subject at once, are left to the heuristics. The growth is asked there too, on two texts past those lengths, one twice as long as the other: what is read before a check of the length takes longer on a longer text, and is read once. `/^(?=(?:(.))*+)(?=.{1,1000}$)(?:a|[^b])+b/s` takes 11,005 steps on 5,000 `a` and 21,005 on 10,000, about twice as many, and is left to the heuristics; `/^\s*\s*(?=\S*$)\w{1,64}@\w{1,64}$/` takes 252,004 on 500 spaces and `!@`, and 1,004,004 on 1,000, four times as many, and is proven quadratic. Steps that double with each pump exceed any limit on both: PHP must give up on more steps than the counts of the pattern could take together on such a text. The witness is asked as the model built it, then with what the engine may need that the model leaves out: led by the word of a lookbehind at the start of the pattern, or by the first literal every match holds (the code unit PCRE2 requires, where there is one), or followed by that literal, alone or before what a negative lookaround of the pattern refuses, and, for a body's verdict, by what a negative lookaround inside the body refuses. The first witness the engine pays the cost on is published; where it pays it on none, the heuristics decide and `abstractions` lists `ambiguity without witness at offset N`. `/^(?<=b(?=(?:aa|a)+c))./`, whose lookbehind fails at the one offset `^` allows (3 steps on `"b" . "aaaa" x n . "!c"`, whatever n), and `/(?!(?:a|a)*$)x/`, whose witness holds no `x` (1 step), are not exponential, nor are `/!(?<!aa(?=a+a+a+\z))./` and `/(?:(?!.*b)a)*b/`, whose lookahead finds from every offset the `b` PCRE2 requires before it tries one, polynomial; `/(?=(?:a|a)+$)/` is exponential (1,024 then 262,144 steps on 4 then 8 `aa` and a `!`), and `/^(?=a*a*\z)\w+/s` polynomial (155, 563 then 2,147 steps on 16, 32 then 64 `a` and a `!`); `/(?<=b)(?!(?:a+)*\z)/` is exponential on `"b" . "a" x n . "!"`, and `/(?=(?:[^b]|b(?!c)|a)*?$)\w+/` on `"aa" x n . "bc"`. The witness of an exponential verdict of the pattern's own search that lacks that literal, or the word of such a lookbehind ahead of it, is asked the same way: `/(?:(?<=a)(?:\n|\n)*$|\n+$)/`, whose second branch reads the run too, is exponential on `"a" . "\n\n" x n . "!"`, which PHP gives up on from 9 pumps without the JIT, where `"\n\n" x n . "!"` takes 19 then 35 steps on 8 then 16 pumps; `/(?<=!)(?:[^b]|a){0,}b?x(?:y)?+(?!z)/u` is exponential on `"!" . "aa" x n . "xz"`.
- **Word boundaries and anchors are exact.** `\b` and `\B` are modelled from the word class of the characters around them, at every attempt start and inside lookarounds; `^`, `$`, `\A`, `\z`, `\Z`, `/m` and `/D` as PCRE reads them, `^` under `/m` included.
- **Inline options as PCRE reads them.** An option set inside one alternative also holds in the alternatives after it, up to the end of the group around it: in `/x(?s)|(?:.*\n.*\n)+x/` the dots of the second alternative cross newlines, and the pattern is exponential. `r` (caseless restrict) and the ASCII options `a`, `aD`, `aS`, `aW`, `aP` and `aT` are read per scope, like `i` and `s`, so `/^(?r)(?:k|\x{212A})*$/iu` is `safe (proven)` (the Kelvin sign no longer matches `k`) and `/^(?^i)(?:k|\x{212A})*$/ur` is exponential. `(?^)` clears `i`, `m`, `n`, `s`, `x`, `xx` and `r`, and keeps `U` and the ASCII options. Under `xx` a class skips its unescaped spaces and tabs, and a lone `x` takes `xx` off: `/^(?xx)(?:[a b]|\x20)*$/` is proven linear, `/^(?xx)(?x)(?:[ a]|\x20)*$/` exponential. `\b` and `\B` under `aW` read the ASCII `\w`.
- **The options a pattern opens with.** Each is read by what it changes. `(*UCP)`, without `/u`, makes `\w`, `\d`, `\s`, the POSIX classes, `\b` and caseless matching follow the Unicode properties of the bytes past ASCII, and every class is read under it: `/(*UCP)(?:\w|\xC9)+$/` is exponential (`É` is a word character there; PHP fails on 25 of them and a `!`), `/(*UCP)^(?:\W|\xC9)+$/` is `safe (proven)`, where `/^(?:\W|\xC9)+$/` is exponential. A newline convention, `(*CR)`, `(*NUL)`, `(*ANYCRLF)` or `(*ANY)`, changes what the dot and `\N` leave out, and they are read under it: `/(*CR)^(?:.|\r)+b/` is `safe (proven)`, `/(*CR)^(?:.|\n)+b/` exponential. Under `(*CRLF)` they take a carriage return unless a line feed follows it, at the end of the subject too, and a line feed even after a carriage return: `/(*CRLF)^(?:.|\r\n)+b/` is `safe (proven)`, `/(*CRLF)^(?:.|\r)+b/` and `/(*CRLF)^(?:\r.|\r\n)+b/` exponential. One in an atomic group or a possessive repeat would be kept with every way through it, even a run of it alone, and the search through it would go unread: such a pattern keeps the heuristics' verdict, as `/(*CRLF)a.*+[xy]/` does, whose search is quadratic (0.18 then 2.6 ms on 500 then 2,000 `a` without the JIT). `(*CASELESS_RESTRICT)` is `r`. `(*NOTEMPTY)` refuses a match `\K` leaves empty, since `\K` sets the start of the match where it stands, and is read where the pattern holds one: `/(*NOTEMPTY)^(?:a|a)+\K/` gives back every way through `(?:a|a)+` and is exponential (PHP exhausts its backtrack limit on 2,000 `a` without the JIT), where `/^(?:a|a)+\K/` is `safe (proven)`; when the attempt succeeds once the loop gives a character back to read after `\K`, as in `/(*NOTEMPTY)^(?:a|a)+\K.?/`, it is `safe (proven)`, as `/^(?:a|a)+./` is (see [The guarantee](#the-guarantee)). The others change no match one attempt makes, and the pattern keeps the verdict it has without them: `(*NO_JIT)`, `(*LIMIT_MATCH=…)`, `(*LIMIT_DEPTH=…)`, `(*LIMIT_HEAP=…)`, `(*NOTEMPTY)` where no `\K` stands and `(*NOTEMPTY_ATSTART)` (the analysis already models an attempt that refuses an empty match), `(*NO_AUTO_POSSESS)`, `(*NO_START_OPT)`, `(*NO_DOTSTAR_ANCHOR)`, `(*BSR_ANYCRLF)` and `(*BSR_UNICODE)`, `(*LF)`, `(*UTF)` under `/u`, and `(*TURKISH_CASING)` where nothing is caseless. `/(*NO_JIT)(?:a|ab)+c/` is `safe (proven)`, as `/(?:a|ab)+c/` is. A limit the pattern sets stops PCRE2 sooner, but the checks the proof asks of the engine run under PHP's default limits: `/(*LIMIT_MATCH=100)^(?:a|a){1,16}$/` gets the verdict of `/^(?:a|a){1,16}$/`. Two of them move where attempts start, and the two that refuse an empty match change which attempts of a search may end on one: see [The cost of an unanchored search](#the-cost-of-an-unanchored-search).
- **`\R` is exact.** It reads `\r\n` as one and never gives the `\n` back alone, so `/^(?:\R)+$/D` is `safe (proven)`, and `/^(?:\R|\n)+$/D` exponential (4.5, 72 and 1,150 ms on 16, 20 and 24 newlines and a `!` without the JIT). `(*BSR_ANYCRLF)` holds it to `\r\n`, `\r` and `\n`.
- **A reference to a group that reads a few texts is exact.** Such a group, a quote above all, is read as the alternation of its texts, in the order PCRE tries them, each with its own copy of what follows, where the reference reads that text: `/^(["'])(.*?)\1.*;$/` is read as `/^(?:"(.*?)".*;$|'(.*?)'.*;$)/` and proven of degree 2, with `"'" . "''" x n . "\n;"` (4.0 then 16 ms on 500 then 1,000 pumps without the JIT), and `/^(["'])(.*)\1$/` is `safe (proven)`. Under `i` the reference reads each letter in either case, and a reference to a group that did not match fails, as in PCRE. The group reads at most eight texts, and what follows several such groups is copied at most 32 times. A condition on such a group, `(?(1)…|…)`, is read as the branch it takes after each text, and as the other where the group was left out: `/^(\()?(.*?)(?(1)\))(?:::.+)?$/` is of degree 2. A reference is outside the model past these, inside the group it refers to, after a round of a loop that may leave the group out (`/^(?:(a)|b\1)+$/`), to a name two groups share, and where the group reads a letter in either case and the reference in one (`/^(?i)(a)(?-i)\1$/`).
- **One engine.** Character classes under `/u` and `/i` are computed by asking the running PCRE2, so `(\p{L}|\d)+$` is proven safe under `/u` and `(\w|é)+$` exponential (`é` is a word character there). Without `/u`, they are asked under the character tables of the target's locale (see [Which locale judges a pattern](../concepts/pcre.md#which-locale-judges-a-pattern)): `/^(?:\w|\xE9)+$/` is `safe (proven)` under `C` and exponential under `fr_FR.ISO8859-1`. Under another locale's tables the engine's paths may read the case of a byte apart: the interpreter compares a character matched alone by the small letters of the tables, where the JIT and a repeat take the byte and the other case the tables give it, and PCRE2 reads a class of a byte and that other case as the byte, caseless. Such a class or caseless byte is read as any character and listed in `abstractions`: under `el_GR.ISO8859-7`, `"/^(?:\xF2|\xD3)+$/i"`, whose final sigma the JIT alone matches on the capital `\xD3`, and under macOS's `tr_TR.ISO8859-9`, `/^(?:[Ii]|\xDD)+$/`, whose class the interpreter alone matches on `\xDD`, exhaust that path's backtrack limit on 20 `\xD3` or `\xDD` and a `!`, and are critical, where they were `safe (proven)`. Under `/u` the tables still give the case of an ASCII letter written alone, `i`, `[i]` or `[^i]`, as PCRE2 compares it, where a class of several characters has Unicode's: under glibc's `tr_TR.UTF-8`, which gives `i` and `I` no other case, `/(?:i|I)+$/iu` is `safe (proven)`, and `/(?:[^i]+I)+$/iu`, whose class takes `I` there, is exponential. Under `(*UCP)` without `/u` a class read caselessly is asked as the target's PCRE2 reads the case of a byte, Unicode's from 10.35 and the tables' before: `/(*UCP)^(?:\xE9|\xC9)+x/i` is critical (proven) from 10.35 and `safe (proven)` for PHP 7.4 with PCRE2 10.34, which runs it on 30 `\xE9` and a `!` within the backtrack limit. A class the analysis can only over-approximate is listed in `abstractions`, and then never yields `safe (proven)`. A verdict holds for one PHPRegex analysis version, one target, and the PHP and PCRE2 that ran it; the result carries the analysis version and the releases that ran. The probes for `r` and the ASCII options need PCRE2 10.43: a running PCRE2 older than that, judging a pattern for a newer target, cannot compile them, so each such class is read as any character and listed in `abstractions`. The pattern is then never `safe (proven)`, and usually gets a heuristic verdict: two CI rows on different PCRE2 releases can disagree on it. A property is asked as the running PCRE2 spells what the target means: running on PHP 8.1 for PHP 8.4, `/^(\p{sc=Grek}|a)+$/u` is read through `\p{Greek}` and proven safe, while `/^(\p{Greek}|\x{342})+$/u`, whose bare script name means the script extensions from PHP 8.2 and has no name on PHP 8.1, is read as any character: never `safe (proven)`, where PHP 8.4 exhausts its backtrack limit on 30 `\x{342}` and a `!`.

Outside the model, the heuristics decide and `proof` is `heuristic`, unless [a witness stops before the construct](#a-witness-before-what-the-model-does-not-read): backreferences to a group that may read more than a few texts, conditions but on a group of a few texts, recursion and subroutine calls, backtracking control verbs, what a start option changes and the model does not read (`(*UTF)` without `/u`, under which PHP hands PCRE2 a subject it does not check; under a newline convention other than LF, `$` but under `/D` alone, `\Z`, and `^` and `$` under `/m`; caseless matching under `(*TURKISH_CASING)`), callouts, `\X`, non-atomic lookarounds (`(?*…)`, `(*napla:…)`, `(?<*…)`, `(*naplb:…)`), `\b` and `\B` under two different ASCII scopes in one pattern (`(?aW:\b)…\b`), and a bounded repeat `{m,n}` (`n` above 1) whose body can match the empty string.

A proven vulnerable verdict certifies the class of the model. Its confidence is `high` only once the running PCRE has reproduced it (see [Confirmed mode](#confirmed-mode)); until then it is `medium`. A proven safe verdict has `high` confidence. `regex analyze` and `regex debug` print the level and what it rests on, `MEDIUM, the attack is proven but not replayed on PCRE`.

## The witness

Every proven vulnerable verdict carries a witness, the family of inputs that drives the worst case: a prefix, a pump repeated n times, and a suffix that makes the attempt fail, or, after a lazy loop, match once the cost is paid.

```bash
vendor/bin/regex analyze '/(a|aa)*$/'
```

```
  [3/4] ReDoS analysis
  Status     : Exponential backtracking (proven)
  Severity   : CRITICAL (score 10)
  Mode       : THEORETICAL
  Confidence : MEDIUM, the attack is proven but not replayed on PCRE (--redos-mode=confirmed replays it)
  Attack: "aaa" x n . "!"
  Hotspot:   0-7
```

Read `"aaa" x n . "!"` as PHP: `str_repeat("aaa", $n) . "!"`. Each part is a PHP double-quoted literal, with everything outside printable ASCII escaped (`\x00`, `\n`, `\t`, `\xFF` without `/u`, `\u{202E}` under `/u`), so it pastes into PHP and gives the same bytes; an empty prefix or suffix is left out. `RedosWitness` builds the raw input:

```php
use PHPRegex\Redos\RedosAnalyzer;

$analysis = (new RedosAnalyzer())->analyze('/(a+)+$/');

echo $analysis->headline(), "\n";        // Exponential backtracking (proven)
echo $analysis->witness->render(), "\n"; // "a" x n . "!"

var_dump(preg_match('/(a+)+$/', $analysis->witness->build(30))); // bool(false)
echo preg_last_error_msg(), "\n";                                 // Backtrack limit exhausted
```
{: data-run="library" }

`toArray()` gives the three parts, escaped and unquoted, with `call`, `min_repetitions` and `min_repetitions_under_jit`, as the JSON output carries them.

A text that matches can be as slow as one that fails. In `~^(.*?) *$~m` the lazy loop tries ` *$` at each space of a run, reads the rest of the run, fails, and reads one space more: on `" " x n . "!"` the pattern matches, after 157 steps for 16 spaces, 565 for 32 and 2,149 for 64. Only what is tried before the loop reads on has to fail. A greedy loop pays nothing there: `/^(.*) *$/s` reads the whole run at once and matches from its end.

A short witness can look harmless on the engine and still be the attack. PCRE2 looks for the last code unit every match needs (`;` in `/color\s*:\s*[^;]+;/`) before it tries the pattern, and gives up at once on a subject without it, but only on a subject shorter than a cap: in the interpreter, 5,000 code units for an anchored pattern and 5,000,000 for an unanchored one; under the JIT, which PHP runs by default, 500,001 for both (PCRE2 10.39 to 10.50). Past it the search is skipped and the cost is paid. Measured without the JIT, `/^color\s*:\s*[^;]+;/` on its witness `"color:" . " " x n` takes 0.00 ms at 4,996 bytes, 6.4 ms at 5,016 and 75 to 200 ms at 16,006; `/color\s*:\s*[^;]+;/` 0.16 ms at 4,999,006 bytes, and was stopped after 8 seconds at 5,000,106. The witness holds that code unit, and not a longer literal that would let the pattern match, after the start of its attempt, where PCRE2 looks for it, followed by a character that makes the attempt fail where the code unit would end the match, or after the shortest input that does, as `"!\n"` before the `}` of `/{(field|fieldgroup)\s+(.*?)}/i`, whose dot does not cross a line break: `/^(?:\n|\n)+x+(?>|y)$/` is exponential on `"\n\n" x n . "!x"`, `/(?<=!)(?:[^b]|a){1,}b?xy/` on `"!" . "aa" x n . "!y"` and `/(?:.|a){0,}b?x++y?+\Z/s` on `"aa" x n . "x!"`, which PHP gives up on from 9 or 10 pumps, where it fails at once on `"\n\n" x n . "!y"`, `"!" . "aa" x n` and `"aa" x n`. Where the code unit ends the match wherever it stands after the loop, the way into the loop reads it: for `/"(?:[^"]|""|\\.)*"/s` the witness starts with `"""`, the opening quote and a doubled one, and PHP gives up on 40 pumps after it, where it fails at once on the same pumps after `"`. When no slow subject can hold that code unit (any `;` lets `[^;]+;` match), the witness is still the attack: it needs a subject past the cap, which PHP's default `post_max_size` of 8M lets in. The verdict stays proven, and the witness says from which n on it is an attack: `"color:" . " " x n, n >= 4999994 (499995 under the JIT)` for `/color\s*:\s*[^;]+;/`, and `n >= 4994 (499995 under the JIT)` with the `^`. PCRE2 also stops at once on a subject shorter than the shortest match, in the interpreter and under the JIT alike: `/^(\s+)+;([a-z]{300})\2{7}/`, which needs 2,402 bytes, is an attack on `" " x n . "!;", n >= 2400`. `RedosWitness::$minRepetitions` and `$minRepetitionsUnderJit` hold these numbers, `min_repetitions` and `min_repetitions_under_jit` in JSON, and 0 where the first repetitions show the cost. A pattern that opens with `(*NO_JIT)`, which the JIT does not run, has the number of the interpreter in both.

A number is one PHP pays from at its default limits. The analysis says it only where the running PHP was asked at that very number, and on one repetition less, as it runs the pattern: in the interpreter for the first number, under the JIT for the second. The first text must stop the attempt at a backtrack limit, and the other end at once: a low limit where the cost grows as a power of the length, and the default one where the steps are multiplied with each repetition, or as many steps as the analysis may ask where each may read much of the text. A longer text may still be stopped before it costs, by the end of the JIT's stack, or by a check of its length: the number is asked at n and one below, and a pattern that counts its text modulo something, as `/^(?=(?:.{5})*$)[^b]*[^b]*b/s`, may end at once on most of the longer ones. `/^(?=.{8,64}$)(\w+\s?)*$/` has `"0" . " 00" x n . "!", n >= 17`: PHP pays for it from 17 repetitions, 53 characters, to 20, 62 of them, and ends at once on 21, which the check stops. Anything else is no number, `null` in PHP and in JSON, and the witness says why:

- **`not known`**: no run showed one. A loop over a group may hold room for each round, and reach `pcre.recursion_limit`, or under the JIT the end of its stack, before the cost shows: `preg_match()` returns `false` there too, but at once. `/^(?:a|[^b])+b/`, `"aa" x n, n >= 2500 (not known under the JIT)`, runs out of that stack on the 500,001 bytes the JIT tries it from, and `/(?:.|\s)*?;/s`, `n not known`, of that stack or past that limit on the lengths it needs. Both stay proven: a PHP that raises these limits pays for them. Or PHP cannot be asked within the questions an analysis may ask, less than half a second of steps for each engine: `/^(?:[^;]{40})+[^;]+;/` on `n` times 40 `!` has `n >= 125 (not known under the JIT)`, for its 12,501 rounds are too many to ask, on 500,040 bytes, whether the stack holds them all. Or the first repetitions show a cost that grows as a power of the length, whose steps are counted in the interpreter alone: `/^\w*\w*!/` has `"0" x n . "\"!"`, and the length it costs from under the JIT was not measured.
- **`the JIT was not asked`**: `pcre.jit` is off or PHP is built without the JIT, the analysis targets another PCRE2 release than the running one, or the pattern is one the JIT would not answer for as PHP runs it: one [the JIT of PCRE2 10.47 to 10.49 writes out of bounds on](../concepts/pcre.md#a-jit-bug-in-pcre2-1047-to-1049), or one that holds a lookaround that is not atomic (`(*napla:`). `/^<[\w-]+[^>]*>/` has `"<" . "-" x n, n >= 4999 (the JIT was not asked)` there. Where `ini_set()` is disabled, no run can be bounded and none is made: the witness says `n not known: PHP was not asked`, unless the pattern alone tells that PCRE2 tries its first repetitions.

In PHP, `RedosWitness::$noRepetitions` and `$noRepetitionsUnderJit` hold that reason, a `NoRepetitions`: `NotKnown` or `NotAsked`, and `null` beside a number. The text of a witness that costs from the first repetitions on without the JIT, as `"0" x n . "\"!"`, does not repeat it: it is read there, and in the `null` of `min_repetitions_under_jit`.

A pattern tied to the offset it is called at, by `\G` or the `A` modifier, starts its attempt there, not at the first byte: where a lookbehind or a `\b` reads the start of the witness, the attack is a call at the offset after what they read. `/(?<=a)(?:a|a)*c/A` matches nothing at the offset 0, and PHP gives up on it at the offset 1 of `"a" . "aa" x n . "!c"`.

The witness of the pattern's own search is asked of the engine before it is published, as PHP runs the search, with its start-up optimizations, in the interpreter: it must pay the cost of the class, as a verdict found inside a lookaround does (see [The guarantee](#the-guarantee)). Where the one the model built does not, its other suffixes are tried, then the code unit PCRE2 requires at each place of the prefix, of one copy of the pump read after the prefix, and of the suffix (the one the match starts with does not count, as the `/` of `/*` for `*/`), then the pumps a copy of a bounded repeat may hold (see below), and the first the engine pays the cost on is published. Where a check of the length stops these, the text is asked for with a line break after the pumps, which the dot of the check does not count, and without a suffix: `/^(?!.{20,})(\w+)+!/` is published on `"0" x n . "\n!", n >= 19`, the one length PHP pays for. `/(\.[^{]+)\s*\{\s*([^}]+)\s*}/m` is published on `".}!{" . " " x n`, the `}` read by the first run (837 then 45,829 steps on 16 then 64 spaces, the interpreter without auto-possession), where `".!{" . " " x n` is rejected at once, and `#<img[^>]+src[^=]*=\"\/([^>]*?[^>]*)>#sim` on `"<IMG!SRC>=\"/" . "!SRC=\"/" x n . "!src"`, the `>` in a copy of the pump. Where it pays it on none, the verdict claims no more than a text costs: one that takes n² steps, for an ambiguity of degree 3, proves `degree 2 or more`; sixty `a*` before a `b`, of degree 60, prove `degree 3 or more`, for the steps are counted up to 20,000 a text; one that lacks only the code unit PCRE2 requires is published with the n it costs from, as for `/^color\s*:\s*[^;]+;/` above; and where no text costs more than being read, as for `/^(?!.{9})(?:\w+)*$/`, which reads eight characters at most, nothing is proven and the heuristics decide. A question without an answer is not one of these. Where a loop reads the text in two ways and PHP could not be asked for enough steps to tell what that costs, for each of them reads much of the text, or the text starts with a run of a thousand characters, the verdict is the one of the pattern, with no known n, and `abstractions` lists `PHP not seen to give up on the witness`: `/^(?=(?:.{3})*$)([^;]*)+;/`, `"!" x n, n not known`, is exponential that way, and PHP gives up on 5,001 `!`. No lower degree is published there: a polynomial stands where no such loop does, or where the engine was seen to stop multiplying its steps, on the text of the loop and on the one published.

## Confirmed mode

ReDoS analysis defaults to **theoretical** mode: the verdict is read from the pattern, and the attack is never replayed. The engine still answers bounded questions on the way: the character sets under `/u` and `/i`, and, before a witness is published, short runs of it in the interpreter (a few dozen pumps, then 2,000 bytes, more where the pattern counts more characters, the lengths beside these where a check stops them, under PHP's default backtrack limit or a lower one) that check it pays the cost of its class or decide a lookaround, and the texts, of up to 5,000,000 bytes, the least n of the witness is asked on, without the JIT then under it (see [The witness](#the-witness) and [The guarantee](#the-guarantee)). `replayed` is `null` there: the attack was not replayed, which does not mean the engine was never called. **Confirmed** mode runs the patterns at or above the threshold on the running PCRE, without the JIT, a pattern holding `(*SKIP:NAME)` aside, which is replayed under the JIT as PHP runs it by default, whatever `pcre.jit` says (without it, and under 10,000 steps at most, when the pattern opens with `(*NO_JIT)`; on PCRE2 10.47 to 10.49 when the pattern holds a call that returns groups, on which [their JIT writes out of bounds](../concepts/pcre.md#a-jit-bug-in-pcre2-1047-to-1049), and on 10.48 and 10.49 when it holds a back reference repeated possessively with a count range whose two bounds differ, as `\1{2,}+`, on which [their JIT may write past its memory](rules/back-reference-range-the-jit-misreads.md); `{0,}+`, `{1,}+` and `{0,1}+` keep it on), and under the limits of `ConfirmationOptions` (backtrack limit 100,000 by default):

- an **exponential** witness is replayed: built with one pump, then two, up to 64, until `preg_match()` fails, then with the n it is known to cost from, where that is more and stands below 5,000 bytes: `/^(\w)*(\w)*(?:a|[^b])+(?>.{300})!/` reproduces on `"aa" x 150 . "\n!"`. A witness with no known n takes the least one the replay fails from, where PHP pays from it at its default limits. PCRE gives up at once on a subject that lacks a literal every match needs, so the replay tries several suffixes (the bare one, the shortest one the loop cannot take, and that one followed by each required literal) and publishes the one that reproduced. Each is then tried once more at 5,000 bytes or just past, where PCRE2 stops looking for the code unit an anchored pattern requires (`#^<iframe(?:"[^"]*"|'[^']*'|[^>])*>#i` reproduces only there: its witness holds no `>`). When none reproduced, each is replayed again with a literal every match ends with written ahead of the attack: an unanchored pattern is looked for that code unit up to 5,000,000 bytes, and a suffix holding it may let the attempt match (`/([\d\D]+)+!/` reproduces only as `"!" . "\"" x n`). That replay stops at 64 pumps: the literal holds the code unit, and a longer subject could only show a cost that grows as a power of its length. Only a failure on the backtrack limit counts as reproduced: a linear loop reaches the recursion limit too, so a replay that limit stops reports `replayed: false` and says which limit it was; the replay stops at a fixed amount of work, and then reports `replayed: false`;
- a **polynomial** verdict is not replayed: the backtrack counter does not measure polynomial work, and a timing would depend on the machine. It is still reported, with `replayed: null`;
- a **heuristic** verdict is run on inputs of growing length: a run of a character the culprit starts with, then one it cannot take, then the last code unit every match requires when the pattern has one (`:` in `/^(\d*)\1(?:\w+\s?)+:\1/`), which PCRE2 looks for before it tries the pattern. A risk that needs another input, a backreference repeating what a group read or two alternatives sharing a prefix, is not reproduced on it: confirmed mode drops it where theoretical mode warns. Each length runs `iterations` times and stops when their average passes `timeoutMs`; a call already running is never cut, the PCRE limits bound it.

When the running PHP cannot set the limits of the replay (`ini_set()` in
`disable_functions`, or a limit fixed by `php_admin_value`), or cannot turn
on the JIT a pattern holding `(*SKIP:NAME)` is replayed under (`pcre.jit`
fixed by `php_admin_flag`, or a PHP built without the JIT), nothing is replayed: the verdict keeps its severity and
its proof, `replayed` is `null`, and the confirmation's evidence reads
`engine limits unavailable`. A proven exponential pattern is still reported
at its severity, so it cannot slip under a threshold. A heuristic verdict
whose replay was skipped is reported by `regex lint` as a warning, its
message noting that it was not replayed and why. Where the limits of the short
runs made before a witness is published cannot be set either, the witness is
the model's own: `abstractions` lists `witness not run on the engine`, and
`min_repetitions` and `min_repetitions_under_jit` are `null`, but for the `0`
of a witness the pattern alone tells PCRE2 tries from the first repetitions.

```bash
vendor/bin/regex analyze '/(a+)+b/' --redos-mode=confirmed
```

```
  [3/5] ReDoS analysis
  Status     : Exponential backtracking (proven)
  Severity   : CRITICAL (score 10)
  Mode       : CONFIRMED
  Confidence : HIGH, the attack is proven and PCRE reproduced it
  Attack: "a" x n . "!b"
  Replayed on PCRE2 10.49: preg_match fails from length 18 (backtrack_limit 100000, JIT off).
  Hotspot:   0-5
```

The length counts the bytes of the replayed input, here 17 `a`, the `!` and the `b`. The suffix `!b` is what makes PCRE run the loop: without the `b` it would give up at once, and without the `!` the pattern would match.

The line names the call form the replay ran: `preg_match fails` when the
witness reproduces with `$matches`, and `preg_match() without $matches fails`
for the patterns that only blow up on PHP's second try — an empty first match
makes `preg_match()` retry the offset with `NOTEMPTY_ATSTART | ANCHORED` when
no `$matches` was passed. The analysis models both forms; a verdict is only
replayed the way it was proven. The witness says which, in
`RedosWitness::$call` (`WitnessCall::WithMatches` or `WitnessCall::WithoutMatches`,
`call` in JSON), and `ConfirmationRunner` replays it by that call, whether the
analyzer runs it or you pass one to `RedosAnalyzer`: `/(?:|(?:a|a)*$)/` gives
up on `"aa" x n . "!"` only without `$matches`.

When the replay never fails, the verdict stays and its confidence stays `medium`:

```bash
vendor/bin/regex analyze '/(?:.|\s)*?;/s' --redos-mode=confirmed
```

```
  Status     : Exponential backtracking (proven)
  Severity   : CRITICAL (score 10)
  Mode       : CONFIRMED
  Confidence : MEDIUM, the attack is proven but PCRE did not reproduce it
  Attack: "  " x n, n not known
  Not reproduced on PCRE2 10.50 (PCRE's optimisations defuse it).
```

Any subject that holds the `;` the pattern requires matches at the first one, and PCRE2 rejects a subject that holds none, as the witness, at once below the cap of an unanchored pattern, 5,000,000 bytes in the interpreter (see [The witness](#the-witness)), far longer than any input the replay builds. Past that cap the loop goes deeper than PHP's default limits let it on the lengths it was asked on, so the witness names no n. The verdict stays proven: a PHP that raises those limits pays for it.

In PHP:

```php
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;

$analysis = (new RedosAnalyzer())->analyze('/(a+)+b/', new RedosOptions(RedosMode::Confirmed));

echo $analysis->witness->render(), "\n";                      // "a" x n . "!b"
var_dump($analysis->replayed);                                // bool(true)
echo $analysis->confidence->value, "\n";               // high
echo $analysis->confirmation->samples[0]->inputLength, "\n"; // 18
echo $analysis->confirmation->samples[0]->pregError, "\n";   // Backtrack limit exhausted
```
{: data-run="library" }

Only a verdict the engine reproduced, or a proven one it could not replay because `ini_set()` is disabled or refuses a limit, at `high` or above, is an error: it makes `analyze`, `debug` and `lint` exit with 1. A theoretical verdict is a warning, whatever its severity, so no build turns red from a theoretical verdict, nor from one the engine ran without reproducing it (a `lint` run still fails on a pattern that does not compile, or on a lint rule of error severity).

## Severity and thresholds

Severities are ordered `safe` < `low` < `unknown` < `medium` < `high` < `critical` (`RedosSeverity::rank()`). A threshold is `low`, `medium`, `high` or `critical`; a pattern is reported at or above it. The default is `high` everywhere: the linter, Symfony, Laravel, PHPStan, Psalm and the language server.

A proven quadratic pattern (`/\d+\d+$/`, `/(\w+)(\w+)$/`) is `medium`: below the default thresholds. Lower the threshold to `medium` to see them.

## The cost of an unanchored search

The verdict is about one match attempt. An unanchored `preg_match()` may start a new attempt at each later position of the subject until one matches; PCRE2 skips the positions it can rule out. When the attempt is proven linear, the analysis also looks for a **search-cost witness**: a prefix, a run repeated n times, then a breaker, such that every attempt started inside the run reads to its end and then fails. The search then costs about n²/2 steps in PCRE2's interpreter, and `preg_match_all()`, `preg_replace()` and `preg_split()` retry the same way. The prefix, often empty, is there when the first attempt would match the bare run: the trim regex `/^\s+|\s+$/` matches `" " x n` at once, not `"!" . " " x n . "!"`. The breaker holds the last code unit PCRE2 requires (`>` for `/\s*=>/`, `b` for `/a+b|cb/`, where every alternative ends with it): PCRE2 gives up at once on a subject without it. The run is a word of a loop the attempt reads again and again, or the word an attempt reads from where it starts into such a loop and round it: `/a0[^x]++./` reads `a0` into `[^x]++`, which reads the rest of a run of `a0` (2.0 then 32 ms on 2,000 then 8,000 of them, `pcre.jit=0`), where no word of `[^x]++` alone makes a run, as only `a` starts an attempt. The run starts with a character the interpreter starts an attempt at: PCRE2 looks for the first code unit of a pattern before each attempt, in the one case it flags it in. Under `ru_RU.KOI8-R`, whose tables pair `\xFF` with `\xDF`, it looks for the `\xFF` of `/\xff+!/i` alone and starts no attempt on a run of `\xDF`, which the repeat reads all the same: the run of the witness is `\xFF`, 9, 34 then 133 ms on 5,000, 10,000 then 20,000 of them and `"!` with `pcre.jit=0`. The attempts the breaker starts, and the one at the subject's end, come last, after every attempt of the run has read to its end and failed: a pattern that matches only there is quadratic all the same, and `preg_match()` returns 1. `/(?:\w+\.)?x/` matches the `x` it requires, which every attacked subject holds: 1.2, 4.8 then 19 ms on 2,000, 4,000 then 8,000 `"0"` and an `"x"`. `/\s*$/` matches the empty string at the end: 131, 521 then 2,093 ms on 5,000, 10,000 then 20,000 spaces and a `"!"`, and `/(?:a+\d)?$/` 1.1, 4.1, 15.8 then 62 ms on 2,000 to 16,000 `"a"` alone (PHP 8.4.28, PCRE2 10.49, `pcre.jit=0`). The breaker of `/a+b|b$/` is `"!b"`: its second alternative matches the `b` once every attempt of the run has failed on the `"!"`. Measured with PHP 8.4.26 and PCRE2 10.49:

| pattern | attack | `pcre.jit=0` | `pcre.jit=1` |
|---|---|---|---|
| `/\s+$/` | `" " x n . "x"` | 123, 497, 1,992 ms for n = 5,000, 10,000, 20,000 | 1.9 ms for n = 800,000 |
| `/^\s+\|\s+$/` | `"!" . " " x n . "!"` | 491, 1,963 ms for n = 10,000, 20,000 | 4.0 ms for n = 800,000 |
| `/a+b/` | `"a" x n . "cb"` | 24, 97 ms for n = 10,000, 20,000 | 0.0 ms |
| `/(?:ab)+c/` | `"ab" x n . "dc"`, 5,000 and 10,000 characters | 51, 201 ms | 3.5, 13.8 ms |
| `/(?:a\|b)+c/` | `"ab" x n . "dc"`, 5,000 and 10,000 characters | 331, 1,325 ms | 27.5 ms, then `false` (<q>JIT stack limit exhausted</q>) |
| `/^\s+$/` | `" " x n . "x"` | 0.2 ms for n = 20,000 | 0.0 ms |

The cost is stated for the interpreter: `pcre.jit=0`, a PHP built without JIT, or a pattern that starts with `(*NO_JIT)`. The JIT may avoid it for some patterns, here every loop on one character, not for all. `pcre.backtrack_limit` does not stop it: the limit counts each attempt apart, so with the default limit `/\s+$/` spends two seconds on 20,000 spaces and returns `0` without an error; it trips only when one attempt exceeds it.

An attempt tied to the start of the search is immune when every alternative is: `^` without `m`, `\A`, `\G`, the `A` modifier, and a leading `.*` under `s` (PCRE2 anchors it on every release, and `\p{Any}*` from PCRE2 10.33; from 10.45 it anchors a leading class of every character too: without `/u` one that holds no Unicode property, such as `[\s\S]*` or `[\x00-\xff]*`, but not `[\p{L}\P{L}]*`, nor `[\s\S]*` under `(*UCP)`, where `\s` and `\S` are properties, and under `/u` one whose characters and ranges cover every code point, the surrogates included, such as `[\x00-\x{10FFFF}]*`, but not `[\s\S]*`, where `\s` and `\S` are Unicode properties, nor `[\x00-\x{D7FF}\x{E000}-\x{10FFFF}]*`, nor a negated class other than `[^\P{Any}]*`; a property alone other than `\p{Any}`, such as `\P{Cs}*`, is never anchored. Before 10.45 PCRE2 reads such a class one character at a time and tries the search at every position: `/[\s\S]*x!\d/` takes 36 then 575 ms on 1,000 then 4,000 `x!` on PCRE2 10.44 without the JIT, which stays linear, and its search is quadratic for that target), as are `^` under `m` and a leading `.*` without `s` when the run cannot hold a newline of the pattern's convention. An option the pattern opens with does not change that, but two: under `(*NO_DOTSTAR_ANCHOR)` PCRE2 ties a leading `.*` neither to the search start nor to line starts, and under `(*NO_START_OPT)` it still anchors one under `s` but starts one without `s` at every position, so `/(*NO_DOTSTAR_ANCHOR).*[xy]/s` and `/(*NO_START_OPT).*[xy]/` are quadratic. Under `(*CRLF)` a line starts after a carriage return and a line feed, never after a lone line feed, which the dot and `\N` take there: PCRE2 starts `/(*CRLF).*[xy]/` at the subject's start and after each `\r\n` only, and its search is linear (0.12 then 0.47 ms on 5,000 then 20,000 `!\n` without the JIT), where `/(*CRLF)a.*[xy]/` is quadratic as `/a.*[xy]/` is (1.4 then 22 ms on 500 then 2,000 `a`), and so is `/(*CRLF).*(?:\r\n.*)*[xy]/`, whose attempts read on past each newline (616 then 9,885 ms on 5,000 then 20,000 `!\r\n`). Two more decide which attempts may end on an empty match: under `(*NOTEMPTY)` none may, so `/(*NOTEMPTY)(?:a+\d)?/` tries `a+\d` at every position of `"a" x n` and is quadratic, where `/(?:a+\d)?/` matches the empty string at once; under `(*NOTEMPTY_ATSTART)` only the attempt at the search start may not, so `/(*NOTEMPTY_ATSTART)(?:^|a+b)/`, whose empty match holds at the subject's start alone, is quadratic, and `/(*NOTEMPTY_ATSTART)(?:a+\d)?/`, which matches the empty string at the next position, is not reported. A match `\K` leaves empty is empty too, since `\K` sets the start of the match where it stands: `/(*NOTEMPTY)a+\K/` gives back every `a+` at every position of `"a" x n` and is quadratic, where `/a+\K/` matches the empty string at the run's end at once, and under `(*NOTEMPTY_ATSTART)` that empty match stands past the search start, so `/(*NOTEMPTY_ATSTART)a+\K/` is not reported. A run that gives nothing back is read all the same: `/(*NOTEMPTY)a++\K/` and `/(*NOTEMPTY)(?>a+\K)/` read the rest of the run at every attempt before the refusal, and are quadratic too. An atomic group whose branches each hold one run, `\K` around it, and start with characters no other branch starts with, is read as those runs: `(?>a+\K)` is `(?>a+)\K`, and `/(?>a+|c)b/` is reported as `/(?>a+)b/` is. A possessive or atomic `.*` under `s`, or from PCRE2 10.45 a class PCRE2 reads as the same any character, jumps to the end of the subject in one step: a run read through it costs nothing, a run another loop reads still does (`/\s+$|x.*+y/s` is quadratic). Before 10.45 such a class is read one character at a time, and so is the dot by the JIT before 10.34: `/a[\s\S]*+x/` is a quadratic search for PCRE2 10.44 (1.2 then 18 ms on 2,000 then 8,000 `a` and an `x` without the JIT). A bounded repeat above 16, such as `\s{1,100}`, reads at most its bound per attempt: no run is read through it. A possessive one, such as `a{1,100}+`, leaves the run at its bound on the engine, where the model leaves it only before another character: kept whole, as an atomic group, it leaves a witness one of whose characters it reads not read exactly, so `/a+\d|a{1,300}+aa*/`, which matches a run of 302 `a` or more at once, is not reported, and `/a+b|c{1,300}+d/` is. A repeat PCRE2 makes possessive beside an item that reads one of its characters (see [The guarantee](#the-guarantee)) gives nothing back to that item: `/a*(?:b)?+a/` matches nowhere in `"a" x n . "!"` and is quadratic (16, 64 then 257 ms on 8,000, 16,000 then 32,000 `a` and a `!` with `pcre.jit=0`), where `/a*b?+a/` matches the run at once. `/\d*(?:\s)?+\d/` and `/\p{Pc}+\w/u` are quadratic searches the same way, the last 16, 54 then 224 ms on 4,000, 8,000 then 16,000 `_` and a `!`. A witness is looked for only when one attempt is proven linear: a worse per-attempt verdict already covers the search. When none is found, `search_cost` is `null`, which does not prove the search linear: the search proof reports a run through a lookaround, or through an atomic body it keeps with every way through it (one whose branches may start alike, as `(?>a+|ab)`), only once confirmed mode replayed it (`/(?=a*(?:b)?+a)(?:a+\d)?/`, whose lookahead fails at every position of a run of `a`, is reported so), never a run some attempt may match inside, and stops at the analysis budget.

The result is `RedosAnalysis::$searchCost`, a `RedosSearchCost` (`degree` 2, the `cause`, `SearchCostCause::UnanchoredSearch`, the `prefix`, the `run` and the `breaker`, `replayed`; `build($n)` gives the attack, `render()` writes it), and the `search_cost` key of the JSON output. The severity is that of a proven quadratic attempt, `medium`, below the default thresholds, and it is a warning, never an error:

- `regex lint --redos` reports it as `regex.lint.redos.search` from `--redos-threshold=medium` (or `checks.redos.threshold` set to `medium` in `regex.json`); `--disable-rule=regex.lint.redos.search`, or `"redos.search": false` in `checks.lint.rules`, turns it off. The per-attempt verdict keeps its own id, `regex.lint.redos`.
- `regex analyze` and `regex debug` print it whatever the threshold, in the words of `regex lint`: `vendor/bin/regex analyze '/\s+$/'` has the status `safe (proven) for one attempt, quadratic search` and the severity `SAFE (score 0) for one attempt, MEDIUM for the search`. That of the functions that look for every match below reads `quadratic search of every match`, and a search the analysis did not read `search not read`.
- PHPStan reports it as `regex.lint.redos.search`, with the message `Quadratic search (ReDoS): <pattern>`, from `threshold: medium`.
- The Psalm plugin reports it as `RegexRedosSearch`, with the same message, from `<redosThreshold>medium</redosThreshold>` (see [the Psalm guide](../guides/psalm.md#redos-findings)), at the `preg_*` calls, the loop of the functions that look for every match included.
- The `ValidRegex` constraint of the Symfony bundle and the `ValidRegex` rule of the Laravel package refuse a submitted pattern whose search is quadratic, this cost or that of the functions that look for every match below, from `redosThreshold: 'medium'`, as a `medium` risk.

`vendor/bin/regex lint app --redos --redos-threshold=medium -v` on `preg_match('/\s+$/', $subject);` prints the whole hint:

```
  app/Whitespace.php:3:12
      → /\s+$/
    WARN Quadratic search: one attempt is linear (proven); an unanchored search is quadratic in PCRE2's interpreter (pcre.jit=0, a build without JIT, or (*NO_JIT)); the JIT may avoid it for some patterns. Severity: MEDIUM.
         ↳ Attack: " " x n . "!". pcre.backtrack_limit does not stop it: the limit counts each attempt apart. preg_match_all(), preg_replace() and preg_split() retry the same way. Anchor the pattern when every match starts at a known place (^, \A, \G or the A modifier), or bound the length of the run.
```

In confirmed mode, when the threshold is `medium` or lower, the witness is replayed without the JIT: `replayed` says whether an attempt started further from the end of the run takes more steps. The JIT is not measured: some pattern and subject pairs crash PHP under it (PCRE2 10.40 to 10.50), so the analysis never runs your pattern with it; the table above is how it fared on these probes, not a verdict. The step counter sees nothing inside an atomic or possessive repeat of a single character set, such as `/a++b/`, so the replay runs your pattern with each character a repeat reads in a group of its own, `/(?:a)++b/`, which changes no match and which the counter sees at each character: `/a++b/`, `/(?>a+)b/`, `/(*NOTEMPTY)a++\K/` and `/(*NOTEMPTY)(?>a+\K)/` are replayed. A repeat PCRE2 makes possessive beside an item that reads one of its characters is written possessive around its group, `/a*(?:b)?+a/` replayed as `/(?:a)*+(?:b)?+a/`, since PCRE2 makes no repeat of a group possessive. The search on the witness must match nowhere before the breaker, as `/(?:\w+\.)?x/` and `/\s*$/` do; in a pattern holding `\K`, which may move an earlier attempt's match there, nowhere at all. A repeat of every character that PCRE2 moves to the end of the subject in one step, as `.*+` under `s`, stays as written, and a witness through it, which the model reads exactly, stays reported with `replayed: false`. A character `\Q` quotes takes its group outside the quote, `/\Qa\E++b/` replayed as `/\Q\E(?:\Qa\E)\E++b/`, and a pattern whose delimiter is the group's `?`, `:` or `)`, as `?a++b?`, or the `+` of a possessive repeat, is replayed under a delimiter its body does not hold. A witness that crosses a lookaround is reported only once that replay confirms it, and a pattern holding `\G`, which holds wherever the replay pins an attempt, is never confirmed that way. The replay counts on 256 run words, at two attempts pinned 64 and 128 of them in, so it stands for a run of any length only where the pattern counts no further than 64: a witness the model does not read exactly is not reported when a repeat counts past 64 (`a{200}`, the counts of nested repeats multiplied), when a lookaround must read more than 64 characters, when one goes round a loop of several characters, or when a lookbehind may read 64 characters or more, as it then reaches the subject's start from the first attempt the replay pins: `/(?<=^a{64})a*b|x/`, whose attempts read the run within 65 characters of the start alone, is not reported. An atomic body the model keeps with every way through it makes a witness inexact only when it reads one of the witness's characters: the run of `a` of `/a+b|c{1,300}+d/` is read exactly. `(?=a{200})` fails at both pinned attempts and holds on a longer run: `/a(?:a+\d|(?=a{200})a*)?/` finds one match in 16,000 `a`, in 0.02 ms, and is not reported; `/[a-z]+(?=\d{64})/` and `/[a-z]+(?=\d*x)/` are, `/[a-z]+(?=\d{65})/` is not. The replay counts under the `backtrackLimit` and `recursionLimit` of the `ConfirmationOptions` you pass, and leaves your settings as it found them: where those limits stop the count before it ends, or `ini_set()` is disabled, a witness the model reads exactly stays reported with `replayed: null`, and one that crosses a lookaround, which needs the replay, is not reported.

A witness the model does not read exactly, through a lookaround, an atomic body it keeps with every way through it or a bounded repeat it reads as unbounded, and that no replay confirms, leaves the search unread: `searchCost` stays `null`, `abstractions` lists `unanchored search not read exactly`, and `isProvenSafe()` is false, while `proof`, `severity` and the headline keep the verdict of the attempt. Where the model finds no witness for a pattern holding such a shape, it reads the search again: each lookaround's body in place, as a branch tried first that ends nowhere, no success counted behind a lookaround nor through such an atomic body, and one round of such a repeat each time a run enters it. A witness found so is not read exactly either. A search the model meets its limits on goes unread too, and so does one whose proof fails inside the library. The run words of the loops are tried first, 48 of the first eight of each loop and 48 of the rest, then those that alternate the classes a step of a loop reads, in one round and in two, 48 at most: `/aa|bb|[ab]+c/` is quadratic on a run of `ab`, where each attempt on `a` or on `b` alone matches at once (1.2 then 18 ms on 1,000 then 4,000 `ab`, `pcre.jit=0`). Where none is a witness, the runs are read over the attempts alive at each character, whatever their word: a run past the words tried, as `y` past forty-eight loops of one letter, `/a+|b+|…|X+|y[^!]+z/` (20 then 330 ms for `/a+|b+|c+|y[^!]+z/` on 2,000 then 8,000 `y`), or one that goes round several cycles of a loop in turn, as `aab` for `/aaa|bbb|abab|baba|[ab]+c/` (1.4 then 19 ms on 700 then 2,800 `aab`), `ayz` for `/axz|byz|(?:[ab][xy]z)+!/` (5.1 then 82 ms) and `abc` for `/aa|bcbc|(?:a|bc)+d/` (6.7 then 108 ms on 350 then 1,400 `abc`). That reading is bounded, 256 sets of attempts, 20,000 states among them and 512 ways on for a breaker, and a search past one of those bounds goes unread: `/aa|bcbc|(?:a|bc)+d|e[ef]{9}g/` does, whose window keeps 512 sets of attempts alive. `/(?! +)[^x]/` takes 1.1 then 16 ms on 2,000 then 8,000 spaces, `pcre.jit=0`; it, `/(?i:a)*+x!\d/`, `/(?:a{1,300}b)*!/`, `/[a-z]+(?=\d{65})/` and, in theoretical mode, `/[a-z]+(?=\d{64})/` go unread. Linear patterns pay for it: `/(?<=^a{64})a*b|x/`, and `/(?=a+)/` and `/a+(?=a|$)/`, whose first attempt matches, go unread too.

### The search of the functions that look for every match

`preg_match_all()`, `preg_replace()`, `preg_filter()`, `preg_replace_callback()`, `preg_replace_callback_array()` and `preg_split()` go on after each match. After an empty match PHP tries the same offset again with `PCRE2_NOTEMPTY_ATSTART | PCRE2_ANCHORED`, then moves one character on. A pattern that matches the empty string at each position of a run, and whose retry there reads to the end of the run, then costs those functions a number of steps quadratic in the run, where `preg_match()` stops at the first empty match. `/(?:a+\d)?/` is the type. Measured with PHP 8.4.28 and PCRE2 10.49 on `"a" x n`:

| call | `pcre.jit=0`, n = 2,000 / 4,000 / 8,000 / 16,000 | `pcre.jit=1` |
|---|---|---|
| `preg_match()` | 0.01 ms | 0.01 ms |
| `preg_match_all()` | 2.3, 8.6, 34, 131 ms | 1.8, 6.8, 27, 106 ms |
| `preg_replace()` | 2.2, 8.8, 35, 131 ms | 1.8, 6.8, 28, 109 ms |
| `preg_split()` | 2.3, 8.9, 33, 127 ms | 1.8, 7.1, 28, 106 ms |
| `preg_replace()` with a limit of 1 | 0.02 ms | 0.02 ms |

The JIT does not avoid it. PCRE2's JIT takes no `PCRE2_ANCHORED` at match time, so the retry always runs in the interpreter, and each call of the loop starts afresh. `preg_grep()` makes no retry, and `PREG_SPLIT_NO_EMPTY` does not change the matching. A limit argument bounds the loop. An offset argument only shortens the part of the subject the loop reads.

When the search of `preg_match()` has no witness, the analysis looks for this one. It is `RedosAnalysis::$everyMatchSearchCost`, a `RedosSearchCost`, and `every_match_search_cost` in the JSON output. The analysis reads the pattern as each retry runs it: every attempt refuses an empty match at its own start. The pattern must also match the empty string inside the run, so that `preg_match()` stops there.

Each search of the loop starts where the last match ended, so `\G`, the `A` modifier and a leading `.*` tie nothing there. `/\G(?:a+\d)?/` and `/(?:a+\d)?/A` are quadratic in `preg_match_all()`: 2.5, 9.5, 37, 144 ms and 2.3, 8.8, 35, 136 ms. They do tie each call to the offset it is given: where the first call fails, the loop ends before it reaches the run. `/\B(?:a+\d)?/A` and `/\G\B(?:a+\d)?/`, whose `\B` fails before a letter that starts the subject, find no match and are not reported, where `/\B(?:a+\d)?/`, whose search goes on, is. `^` without `m` and `\A` hold at the subject's start alone. Before every alternative of the pattern they protect: nothing matches past the start, and `/^(?:a+\d)?/` takes 0.02 ms on 16,000 `a`. Before one alternative among others, or after a loop, they do not: each call past the first starts where they fail, and searches the run with what is left of the pattern. `/a*\A/` is quadratic in `preg_match_all()`, 19, 77, 310, 1,240 ms, and so is `/^\s*|\s+$/` in `preg_replace()` on `"x" . " " x n . "x"`, 22, 82, 330, 1,320 ms, with `pcre.jit=0`. Where the pattern holds such an assertion, or `\b`, `\B` or `\G`, and the search from the subject's start gives no witness, the analysis reads the search of a call past the first, after one character of each kind the assertions tell apart, as it reads the search of `preg_match()`. The witness leads with that character: `"!" . " " x n . "!"` for `/^\s*|\s+$/`. It is read exactly where the first call ends on an empty match at the subject's start and PHP's retry there fails on the whole witness, or matches a word that ends with that character, every way it may succeed ending there: `/^.|\s+$/s` gives `"!" . " " x n . "!"`, 21 then 334 ms through `preg_match_all()` on 2,000 then 8,000 spaces, and `/^..|\s+$/s` leads with `"!!"`. Where the first call may end on matches of more than one length, as with `/^.{2,3}|\s+$/s`, the search of every match goes unread; any other witness stands on the replay, which follows the loop from the subject's start to the first call past that character and pins its attempts as for the search of `preg_match()`. `$cause` is then `SearchCostCause::UnanchoredSearch`, and the finding starts with `Quadratic search past the first match`. `/^\s*|x/` and `/\b\S+\b/`, whose later calls cost nothing, are not reported. `preg_match()` given an offset other than the literal `0`, as a loop that walks the subject through that argument does, makes such a call too, from wherever the caller puts it: the lint and the PHPStan rule read its search the same way, after one character of each kind, whatever the search from the subject's start finds. The finding starts with `Quadratic search from an offset`, and its attack names the offset past that character: `"!" . " " x n . "!", from offset 1` for `/^\s*|\s+$/`, 21 then 332 ms on 2,000 then 8,000 spaces with `pcre.jit=0`. `/^\s*|x/` and `/\G\s+$/` are not reported there. `preg_match_all()` given such an offset runs its loop from there: where the loop from the start costs nothing, its first call is read so, then its retries and short matches, led by the character: `/\G\B(?:a+\d)?/`, which ends at once from the start, takes 2.7 then 35 ms on 2,000 then 8,000 `a` after a `b` from offset 1, and is reported; `/\G(?!\A)(?:a+\d)?/`, read through its lookahead, in confirmed mode. The language server and the Psalm plugin report both calls. See [the limits of this search](correctness-contracts.md).

The patterns that stay linear are those whose retry does one of these:

- takes the rest of the run at once, as `/a*/` does;
- reads one character at most, as `/x?/`, `/(?=a)/`, `/\b/` and `/$/` do;
- reads a bounded run, as `/(?:a{1,50}\d)?/` does.

`regex lint` and PHPStan report it as the search cost, `regex.lint.redos.search`, PHPStan with the same message, `Quadratic search (ReDoS): <pattern>`. They report it at the calls that run such a loop, listed below, unless a literal limit bounds the call. The language server does the same.

A `preg_match()` call, and a pattern analysed with no call, keep the verdict of one search. The severity, the threshold, the switches and confirmed mode are those of the search cost above. In confirmed mode the step replay pins the retry, `(*NOTEMPTY_ATSTART)` with the `A` modifier, without the JIT. A witness the model does not read exactly, through a lookaround or an atomic body, is confirmed only once the replay has also followed the loop from the subject's start, its retries included, up to two of its calls, which the replay then pins in place of the attempts 64 and 128 run words in: the first 64 run words in or past it, the second 64 run words past the first or more, at the same place in a run word; every match on the way must end within 64 run words of where its call started. `/(?<!a)a+|(?:a+\d)?/`, whose retries inside the run each read the rest of it, is not reported: its first call matches the whole run behind the lookbehind, and `preg_match_all()` makes two matches. Behind a lookaround the model counts no empty match, as it keeps no lookaround's condition: the retry is then read with each lookaround taken to hold, and reported through that replay alone, as `/(?<=a)(?:a+\d)?/` is (2.3, 8.7, 34, 133 ms). A witness the model does not read exactly that no replay confirms, in theoretical mode, above the threshold of the replay, or refuted by it, leaves the search of every match unread: one attempt stays `safe (proven)`, but `isProvenSafe()` is false, and `abstractions` lists `search of every match not read exactly`. `/(?<!a)a+|(?:a+\d)?/`, linear, is so in both modes, and `/(?<=a)(?:a+\d)?/` in theoretical mode.

`vendor/bin/regex lint app --redos --redos-threshold=medium` on `$fields = preg_split('/(?:[^,]*,)?/', $line);` prints:

```
  app/Fields.php:3:22
      → /(?:[^,]*,)?/
    WARN Quadratic search after an empty match: one attempt is linear (proven), but preg_split() finds an empty match at
         each position of the run and, as PHP does after every empty match, tries that position again for a non-empty
         one, which reads to the end of the run; PHP runs that retry in PCRE2's interpreter, whatever pcre.jit.
         Severity: MEDIUM.
         ↳ Attack: "!" x n.
         ↳ pcre.backtrack_limit does not stop it: the limit counts each call apart.
         ↳ preg_match() and preg_grep() stop at the first match and make no such retry.
         ↳ Make every match read at least one character, or bound the length of the run; ^ or \A before every
           alternative stops it, \G and the A modifier do not.
```

The extractor reports a pattern that several calls read, as a constant or a variable, once, where its literal is written. Each of those calls that looks for every match gets the finding of its own loop, which names its function: `$p` read by `preg_match()`, then by `preg_match_all()` and `preg_split()`, gets two findings, and a function two of them call is named once. Through a variable, each call runs in its loop the value of the latest assignment before it, when that assignment runs first on every path to the call: a statement of the body, or of the block of braces the call stands in, as in `foreach ($lines as $line) { $p = '/(?:a+\d)?/'; preg_match_all($p, $line); }`. `/b/` given to `$p` after `preg_match_all($p, $s)` is not reported there. The head of `foreach (['/a/', '/b/'] as $p)` gives each value to a call in its body, and a composition joins what each variable holds where it is read. A list of patterns a variable holds, `$l = ['/a/', '/b/']; preg_replace($l, '', $s);`, gives each of its items the loop of `preg_replace()`, `preg_replace_callback()` or `preg_filter()`, as a list written at the call does, unless an item reads a variable. Where an assignment in a branch or a loop of its own may stand between, in a `switch` or in a block of the alternative syntax, the call names no loop.

A match that is short and not empty costs the same loop the same way when the attempt that finds it first tries a branch that reads to the end of the run. Each call of the loop starts where the last match ended, inside the run, and its attempt reads the rest of the run again before it settles on the next short match. `/a(?:a+\d)?/`, `/a*b|a/` and `/a\K(?:a+\d)?/` are the type. Measured with PHP 8.4.28 and PCRE2 10.49 on `"a" x n`, where `preg_match()` takes 0.01 ms:

| `preg_match_all()` | `pcre.jit=0`, n = 2,000 / 4,000 / 8,000 / 16,000 | `pcre.jit=1` |
|---|---|---|
| `/a(?:a+\d)?/` | 1.1, 4.1, 16, 63 ms | 0.7, 2.8, 11, 43 ms |
| `/a*b\|a/` | 1.2, 4.3, 17, 64 ms | 0.7, 2.8, 11, 43 ms |
| `/a\K(?:a+\d)?/` | 1.1, 4.3, 17, 64 ms | 1.1, 4.2, 16, 65 ms |

The analysis looks for this witness when the retry after an empty match gives none. It reads the first attempt of each call in the order PCRE2 tries its paths: a success ends the paths after it, which the attempt never tries, and the paths before it go on, so the match is the last success met. That match must read one character at least and 64 run words at most, and of the paths tried before it one must read to the end of the run, where they all fail. `/a{5}(?:a+\d)?/` settles on five characters, and `/a(?:a+\d|a{20})?/` on twenty-one, its `a{20}` tried after `a+\d` and before the group is left out: 0.2, 0.8, 3.2, 12 ms and 0.05, 0.2, 0.8, 3.0 ms through `preg_match_all()` on the runs of the table, with `pcre.jit=0`, a match of k run words dividing the cost by k. A bounded repeat above 16, which the proof of one attempt reads as unbounded, is written out as its copies, up to 64, where no short match is found otherwise: the engine ends the match at its bound, and `/a(?:a+\d|a{1,20})?/` settles on twenty-one characters too (0.06, 0.2, 0.8, 3.1 ms). A repeat above 64 stays unbounded where the engine leaves it at its bound: where an attempt went round such a repeat and no witness is found, the search of every match goes unread, as for `/a(?:a+\d|a{1,100})?/`, which settles on 101 characters (0.6 then 2.5 ms on 16,000 then 32,000 `a`). So does a search of every match the model meets its limits on. The first call starts the subject, each other one where a match ended. Where the first attempt of the first call fails inside the run, as `\B` does before the first `a` in `/\Ba(?:a+\d)?/` (1.1, 4.0, 16, 62 ms), its search goes on at the next character, unless the `A` modifier or `\G` ties it to its start. The witness is the same `RedosSearchCost`, with `$cause` set to `SearchCostCause::ShortMatch`, and the finding starts with `Quadratic search over short matches`. `\G` and the `A` modifier do not stop it either: `/\Ga(?:a+\d)?/` and `/a(?:a+\d)?/A` are quadratic in `preg_match_all()`. A match that `\K` leaves empty, as in `/a\K(?:a+\d)?/`, makes PHP retry where it ends; the retry refuses an empty match at its start only, and finds the next short match the same way. In confirmed mode the step replay pins the attempt itself, with the `A` modifier, without the JIT, and where the model does not read the witness exactly it follows the loop from the subject's start first, then pins two of the calls that loop makes, 64 run words apart or more: `/(?<!a)a+|a*b|a/`, whose attempts inside the run each read the rest of it before they match one character, is not reported, its first call matching the whole run behind the lookbehind; `/a(?>a+\d|a{1,20})?/`, whose calls start every 21 characters, is. Behind a lookaround the model counts no success, as it keeps no lookaround's condition: the short matches are then read with each lookaround taken to hold, which may not be the way the engine goes, and reported in confirmed mode alone, through that replay. `/(?<=a)a(?:a+\d)?/`, whose first call fails where the subject starts and matches at the next character, is reported so (1.2, 4.2, 17, 65 ms); `/(?<=a{5})a(?:a+\d)?|a+/`, whose attempts pinned inside the run each match short, makes one match, its first call reading the whole run with `a+`, and is not; `/(?<=a)aaa(?:a+\d)?/`, whose calls start every three characters from the second, is (0.4, 1.4, 5.5, 22 ms). Unconfirmed, such a witness leaves the search unread, as above: `/(?<=a)a(?:a+\d)?/`, `/(?<=a)aaa(?:a+\d)?/` and `/a(?>a+\d|a{1,20})?/` are no longer proven safe in theoretical mode, nor is the linear `/(?<=a{5})a(?:a+\d)?|a+/` in either mode, the price of a floor that proves no search the model does not read. The loop of a lazy `Strings::matchAll()` does not read its short matches behind a lookaround: where it finds no witness, its search goes unread, as for `/(?=a)a(?:a+\d)?/A` (18 then 67 ms on 8,000 then 16,000 `a`). Where the search of every match, read with each lookaround taken to hold, gives no witness, it is read again with each lookaround's body in place, as the search of `preg_match()` is: a lookaround that reads the rest of the run at each call, as in `/\G(?!a+b)a/` (1.1, 4.1, 16, 63 ms), is reported so in confirmed mode, and leaves the search of every match unread in theoretical mode, where `/\G(?!ab)a/` stays proven safe. The retry PHP makes after an empty match at the start of a call may be the attempt that settles on the short match: each call of `/a+b|a??/` ends on an empty match once `a+b` has read the rest of the run, and its retry reads the run again before `a??` takes one `a` (2.2, 8.3, 33, 127 ms). It is reported as short matches; `/a??|a+b/`, whose retry takes one `a` first, is not. Where none of the words tried is a witness, the loop is read over what its calls leave alive at each character, whatever the word: the paths of the attempts that matched or failed, and those of the attempt under way in the order PCRE2 tries them. A run found so may go round several cycles of a loop in turn, as `aab` does for `/[ab](?:aaa|bbb|abab|baba|[ab]+c)?/` (1.0 then 13 ms on 500 then 2,000 `aab`), or be read by some of the calls alone, as `ab` is by `/a(?:b.*c)?/`: the call that starts at each `b` finds no match there, goes on to the next `a`, and reads the rest of the run before it settles on that `a` (44 then 695 ms on 2,000 then 8,000 `ab`). `/<!--.*?-->|./s` on a run of `<!--` and `/\w+(?:\(.*\))?/` on a run of `a(` are quadratic the same way. That reading is bounded too, 1,024 states of the loop and 20,000 steps among them, and a loop past one of those bounds goes unread. Through a lookaround or an atomic group the model keeps with every way through it, a run found so stands on its replay: `/(?:a(?=1\w*z))?/` on a run of `a1`, and `/a++(?>[^b]++\w)?/`, each match of which is one `a`, found once `[^b]++` has read the rest of a run of `ac` (2.1 then 32 ms on 2,000 then 8,000 `ac`), are reported in confirmed mode and unread in theoretical mode. A linear pattern such as `/a++(?>bc|bd)?/` goes unread the same way.

The patterns that stay linear are those whose attempt:

- matches before it tries the long branch, as `/a(?:a+\d)??/` and `/a|a*b/` do;
- reads a bounded run in that branch, as `/a(?:a{1,3}\d)?/` does;
- matches the whole run, as `/a+\d?/` does;
- reads no further than the place where it fails, as `/\b\w(?:\w+\d)?/` does. Failing inside the run is not enough: on a run of `a `, `/\b\w(?:.+\d)?/` fails at each space, but its `.+` has read the rest of the run by then (43 then 697 ms on 2,000 then 8,000 `a `).

`vendor/bin/regex lint app --redos --redos-threshold=medium` on `$count = preg_match_all('/\s(?:\s*,)?/', $line);` prints:

```
  app/Fields.php:3:25
      → /\s(?:\s*,)?/
    WARN Quadratic search over short matches: one attempt is linear (proven), but preg_match_all() finds a short match
         at each position of the run, and each attempt reads to the end of the run before it settles on it; that is
         quadratic in PCRE2's interpreter (pcre.jit=0, a build without JIT, or (*NO_JIT)), and the JIT may avoid it for
         some patterns. Severity: MEDIUM.
         ↳ Attack: " " x n.
         ↳ pcre.backtrack_limit does not stop it: the limit counts each call apart.
         ↳ preg_match() and preg_grep() stop at the first match and read the run once.
         ↳ Bound the length of the run; ^ or \A before every alternative stops it, \G and the A modifier do not.
```

#### The calls that run the loop

The message names the function whose loop the call runs. Each wrapper is read as its current release's source calls the function:

| call | loop |
|---|---|
| `preg_match_all()`, `preg_replace()`, `preg_filter()`, `preg_replace_callback()`, `preg_replace_callback_array()`, `preg_split()`, and their `Safe\` drop-ins | the function itself |
| composer/pcre's `matchAll()`, `isMatchAll()` and their `StrictGroups` and `WithOffsets` forms | `preg_match_all()` |
| composer/pcre's `replace()`, `replaceCallback()` and `replaceCallbackStrictGroups()`, `replaceCallbackArray()`, `split()` and `splitWithOffsets()` | `preg_replace()`, `preg_replace_callback()`, `preg_replace_callback_array()`, `preg_split()` |
| nette/utils' `Strings::matchAll()`, unless `lazy` | `preg_match_all()` |
| nette/utils' `Strings::matchAll()` under `lazy: true` | its own, through `preg_match()` |
| nette/utils' `Strings::split()` | `preg_split()` |
| nette/utils' `Strings::replace()`, spatie/regex's `Regex::replace()`, Laravel's `Str::replaceMatches()` | `preg_replace()`, or `preg_replace_callback()` when the replacement is a closure |
| spatie/regex's `Regex::matchAll()`, Laravel's `Str::matchAll()` | `preg_match_all()` |
| `new RegexIterator()` and `new RecursiveRegexIterator()` in the `ALL_MATCHES`, `SPLIT` or `REPLACE` mode | `preg_match_all()`, `preg_split()`, `preg_replace()` |

The `preg_match()` forms of these libraries stop at the first match. Where an argument decides whether the call loops, only a value the call spells out counts: a `lazy` held in a variable, a `RegexIterator` mode held in a variable or left out (`MATCH`), and `GET_MATCH` leave the call unreported. A mode changed later with `setMode()` is not read. PHPStan reads the static methods, a `lazy` whose type is `true` or `false` included, not one that may be either, and not the constructors.

A lazy `Strings::matchAll()` returns a generator that calls `preg_match()` again where each match ended, one byte on after an empty one, and makes no retry there: a loop of its own, with a cost of its own. Each of its calls pays the run when the attempt reads to the end of the run before it settles on a match, short or empty. `/(?:a+\d)?/` costs it 1.2, 3.7 and 13 ms on 2,000, 4,000 and 8,000 `a` with `pcre.jit=1`, 1.7, 5.3 and 18 ms with `pcre.jit=0`; `/(?:a+\d)??/`, whose empty match comes before the run, costs it 0.5, 1.1 and 2.1 ms, though `preg_match_all()` pays PHP's retry after each one. The finding of such a call starts with `Quadratic search over short matches` and names the loop that calls `preg_match()`; `/(?:a+\d)??/` gets none there. A pattern holding `\K` may leave a match empty, after which the loop goes one byte on: its cost is reported once confirmed mode replays it, and goes unread otherwise, as for `/a\K(?:a+\d)?/` (0.3 then 2.5 ms on 1,000 then 4,000 `a`, `pcre.jit=0`). Under `u`, a run of characters of several bytes on which the loop ends on empty matches costs it nothing: the next call starts inside a character, PCRE2 refuses the offset, and the loop stops. The language server leaves a lazy call unreported.

## Outside the model: heuristics and budget

A pattern holding a construct the model does not cover is judged by the structural heuristics, unless [an attack stops before that construct](#a-witness-before-what-the-model-does-not-read), and says so:

```bash
vendor/bin/regex analyze '/(a+)\1+$/'
```

```
  Status     : Potential backtracking (heuristic)
  Severity   : MEDIUM (score 5)
  Mode       : THEORETICAL
  Confidence : LOW, judged by the shape of the pattern, not proven
```

A condition that asks whether a group is set, `(?(1)…)` or `(?(<name>)…)`, or whether a recursion runs, `(?(R)…)`, reads no character: the heuristics read it neither as a backreference nor as a subroutine call. `/((?(1)|b))+/`, which PCRE2 reads in 5 steps whatever the length of the subject, gets no backreference finding.

A backreference to a group of variable length, in a loop, is critical, unless the body of the loop reads its input one way: each alternation chooses its branch by the first character, read in the case the engine reads it, and each count is fixed. The PCRE2 manual's `/^(a|b\1)+$/` is then rated as any loop is, medium, and PCRE2 reads it in a number of steps that grows with the subject: 3,004, 6,004 and 12,004 on 1,000, 2,000 and 4,000 `a` and a `!`; so is `/^(a|b\1)+$/i`. Under `i`, `/^(a|A\1)+$/i` chooses between its branches at each letter, and stays critical.

A recursion into the whole pattern that the attempt tries first, before it reads a character, as in `/((?R)?a?)+/`, enters the pattern again where it started. PCRE2 stops the match there: `preg_match()` returns `false` on every subject the engine runs the pattern on, whatever its length, from PCRE2 10.39 to 10.50. Without the JIT, `preg_last_error()` is `PREG_INTERNAL_ERROR`, a recursion loop found at the 7th step on PCRE2 10.49; with it, `PREG_JIT_STACKLIMIT_ERROR`, once the JIT stack runs out, in about 0.01 ms at 1, 1,000 or 100,000 letters. Nothing after the recursion runs and nothing backtracks, so the verdict is `low`, with one finding that says so. A recursion after a step that reads a character (`/a(?R)?b/`), one tried last (`/(?R)??a/`), or one behind an anchor or a lookaround keeps the heuristics' verdict.

An atomic group, a possessive repeat, or a repeat whose body ends with `(*COMMIT)`, `(*PRUNE)` or `(*SKIP)` stops the backtracking only once its body has matched: until then PCRE backtracks inside it as anywhere. The heuristics leave alone the loops that end such a body, as in `/^(?:(?:a+)+(*COMMIT))+b/`, and read every other loop in it as they read any loop: `/(?>(a+)+b)/`, `/^(?:(?:a+)+b)++/` and `/^(?>(\w+\s?)+:)/`, which exhaust the backtrack limit on 20 `a` and a `!` before the last character, are critical. An item that may match nothing, as `\s?` there, keeps no two iterations of a loop apart; a loop that ends an iteration is kept apart from the next one by a first character it never takes: in Friedl's `/(?C1)\/\*[^*]*\*+([^\/*][^*]*\*+)*\//`, the run of stars never takes the `[^\/*]` that starts the next iteration. A verb stops nothing where PCRE ignores it: a `(*SKIP:NAME)` with no `(*MARK:NAME)` that PCRE finds going back from it, or a verb inside a lookaround or an atomic group, which acts there alone. A mark written before the skip is not found when it stands inside a lookaround or an atomic group, which PCRE never goes back into once they have matched, or on a branch the match may not take. `/^(?:\w+\s?(*SKIP:n))+:/`, `/^(?=(*MARK:n))(?:\w+\s?(*SKIP:n))+:/` and `/^(?:\w+\s?(?=(*COMMIT)))+:/` are critical, `/^(?:(*MARK:n)\w+\s?(*SKIP:n))+:/` is safe.

That verdict on a skip to a name no mark sets is the one of the JIT, which PHP runs by default and which ignores the skip, as the PCRE2 manual says: `/^(?:\w+\s?)+(*SKIP:n):/` takes 45, 765 then 12,285 steps on 4, 8 then 12 letters and `!:`. Without the JIT (`pcre.jit=0`, a PHP built without it, or `(*NO_JIT)`), the engine ends an anchored attempt at the skip, 5 steps whatever the length, and `critical` is a false alarm there. Confirmed mode lifts it for `(*NO_JIT)` alone: it replays any other such pattern under the JIT, and the lint message says `JIT on`.

The end of the pattern stops the backtracking the same way: once the loop that ends it has matched, nothing after it can fail, and the engine never goes back into it. The heuristics leave that loop alone when it needs at most one iteration, and so a loop followed only by items that always match, a repeat that may take no copy, a branch that matches empty, an option setting or a comment: `/^(\s*<!--.*?-->\s*)+/s`, `/^(?:\s*(?:fwd?|fw)\s*:\s*)+\d*/i` and `/x|^(?:\s*(?:fwd?|fw)\s*:\s*)+/i` are not critical, the second taking 27, 39 then 51 steps on 8, 12 then 16 `fw: ` and a `!` without the JIT, where `/^(?:\s*(?:fwd?|fw)\s*:\s*)+$/i` takes 305,833 steps on 8 pumps and is. A run inside the loop keeps the medium every unbounded run outside the model gets. A pattern that holds a reference, a condition or a call is read as before: a recursion into the whole pattern runs its end inside the call, where what follows the call may fail, so `/(?:a(?R)b|(?:\s*(?:fwd?|fw)\s*:\s*)+)/i` stays critical, and `/(?:([a-z]+)\1)+/` keeps its verdict.

A lookahead whose whole body is a capturing group, followed at once by a reference to that group, is read as an atomic group around the capture, the idiom that writes one in syntaxes that have none: the lookahead keeps the first way through its body, and the reference reads exactly what it captured. `/^(?:(?=(a+))\1)*b/` takes 10 steps on 8, 12 or 16 `a` then `!b` without the JIT and is safe, where `/^(?:(a+))*b/` is critical; the reference may be numbered, relative or named, `\k<r>` when no other group bears the name. A reference to another group, or one that does not follow the lookahead at once, is read as written: `/^(?:(?=(a+))(a*)\2)*b/` is critical.

Where the model does not decide, the heuristics read a count of more than 16, which the model would read as a loop, as a loop, and a count of variable length inside a loop as a nested loop: `/^(?:a|a){1,40}(*MARK:y)$/`, `/^(?:\d{1,3}\.?){1,30}(*MARK:y)$/` and `/^(?:(?1)){1,30}(a|a)$/` exhaust the backtrack limit on 24 characters and a `!`, and are critical. `/^(?:a|a){1,16}(*MARK:y)$/` never reaches the limit, and a dot after each run of `/^(?:\d{1,3}\.){1,30}(*MARK:y)$/` keeps the runs apart.

PHP's backtrack limit counts the steps of one attempt, and an unanchored search runs one attempt at each offset: a count that never reaches the limit in one attempt can still cost more than PHP lets one attempt cost. Each copy of a count whose copies read the same input in two ways doubles the steps of an attempt, the same at every offset: `(?:a|a){0,n}` takes 2^(n+1) steps without the JIT and 2^(n+2) - 3 with it. Measured on PCRE2 10.50, over 100 `a` then `!b`, `/(?:a|a){0,12}b/` runs 89 attempts of 16,381 steps with the JIT, 1.6 million in all, in 3.8 ms, where one attempt that reaches the default limit takes 2.3 ms; without the JIT, 51 ms, where the limit takes 12 ms. `/(?:a|a){0,11}b/` runs 90 attempts of 8,189 steps with the JIT, under the limit, in 1.9 ms (22 ms without it), and `/(?:a|a){0,16}b/` takes 60 ms with the JIT and 860 ms without. So, outside any loop, a count of 12 to 16 copies whose copies read the same input in two ways (read as `{m,}`, the heuristics find it high or critical) is medium where the search may start at more than one offset: `/(?:a|a){0,16}b/`, `/x(?:a|a){0,16}b/` and `/^(?:a|a){0,16}b/m` are medium. A count every attempt reaches only past an anchor at the start, `\A`, `\G`, or `^` where no `m` lets it match after a newline, met on every way to it, runs once and keeps the heuristics' verdict: `/^(?:a|a){1,16}$/` is safe, `/^y|(?:a|a){0,16}b/` is medium.

An alternation in a loop whose branches may start with the same character is critical, unless the loop, read alone before an end that never matches, is proven linear: `/^((?:a|ab)+)\1$/` reads `ab` one way, and is rated as any loop is, medium, while `/^((?:a|ab|b)+)\1$/` reads it two ways and stays critical. A loop holding an anchor, an assertion or a lookaround, or a reference or a call to a group outside it, is not put to that proof. The loops put to it share one budget of steps, the one the proof of the whole pattern has: past it, a loop keeps the finding. A branch whose first characters the heuristics cannot list, a backreference or a Unicode property, may start as any other branch does, in whichever order the branches are written: `/^([a-z])(?:a|\1)+$/` and `/^([a-z])(?:\1|a)+$/` are both critical, and so are `/^([!-\/])(?:[a-z]|\p{Ll})+\1$/u` and its branches swapped.

The heuristics read the characters PCRE reads, written as escapes or not, above ASCII too, under PCRE2's own tables, the ones PHP compiles with under the `C` locale. Under another locale's tables they read the same bytes a pattern writes and a negated class takes, and what those tables decide as they give it: the bytes of `\d`, `\s`, `\w` and the POSIX classes without `/u`, `[:lower:]` and `[:upper:]` taking every letter under `i` as the engine reads them, and the other case of a character under `i`, of an ASCII one written alone under `/u` too, `i`, `[i]`, `[i-i]` or `[^i]`, where a class of several characters, `[ij]` or `[i-j]`, has Unicode's cases, as PCRE2 reads them, and `k` and `s` keep theirs with the Kelvin sign and the long s: under glibc's `tr_TR.UTF-8`, `/^([m-y])(?:[ij]|I)+\1$/iu` is critical and `/^([m-y])(?:i|I)+\1$/iu` safe. So `"/^([m-y])\\w+\xE9+\\1$/"`, `"/^([m-y])[[:alpha:]]+\xE9+\\1$/"` and `"/^([m-y])\xC9+\xE9+\\1$/i"`, with raw bytes, are safe under `C` and medium under `fr_FR.ISO8859-1`, where `\xE9` is a word character and a letter and `\xC9` its capital, `"/^([m-y])\\W+\xE9+\\1$/"` is medium under `C` and safe there, and `/^([m-y])a+B+\1$/i` is safe under both. Without `/u` a character is a byte: a UTF-8 sequence spelled byte by byte beside an ASCII class, `/^((?:[a-z]|[\xC2-\xDF][\x80-\xBF])+)%?\1/`, starts apart from it and is medium, while `[^a]`, `\D`, `\W` and `\S` take every byte they do not name, and the dot every byte but the newlines of the convention in force unless `s` is set, so `/^((?:[^a]|é)+)\1$/` and `/^((?:.|é)+)\1$/` are critical. Under `(*ANY)` the next line, `\x85`, is a newline the dot does not take, whichever branch comes first: `/(*ANY)^((?:.|\x85)+)\1$/` and `/(*ANY)^((?:\x85|.)+)\1$/` are not critical, and both are under `s`. Under `/u` a character above ASCII is known by the byte it starts with, at the end of a repeat as at the start of the next: `/^((?:é+é)+)\1$/u` is critical, as `/^((?:a+a)+)\1$/` is. Under `i`, set by the modifier, an option setting or a group, a letter meets its other case, and where `(?-i)` turns `i` off again it does not: `/^((?:a|A)+)\1$/i` and `/^((?:a|(?-i:A))+)\1$/i` are critical, `/(?i)^((?-i)(?:a|A)+)\1$/` is not, and `[^a]` leaves `A` out. Under `iu` `k` meets the Kelvin sign and `s` the long s, unless `r` keeps ASCII apart, and a character above ASCII may meet one that starts with any byte; under `(*UCP)` a Latin-1 letter meets its other case, which PCRE2's own tables leave apart without it, from PCRE2 10.35 only: before that release `(*UCP)` leaves the case of a byte to the tables, so `/(*UCP)^((?:\xE9|\xC9)+)\1$/i` is critical, and medium for a target of PHP 7.4 with PCRE2 10.34. Where the engine's paths read the case of a byte apart, the heuristics take what either path takes, and a class PCRE2 reads as a byte whose case the interpreter reads otherwise is not known: `/^(?:[Ii]|\xDD)+$/` is critical under macOS's `tr_TR.ISO8859-9`. An option setting reads nothing: the items around it meet as if it were not there, so `/^((?i)a+)\1$/` is read as `/^(a+)\1$/i`. An item that may match empty, `x?`, `x*`, `x{0,3}` or `(?:|x)`, and a lookaround, which reads nothing, keep a loop apart only with what stands past them: the heuristics read on to the first item that always reads a character, and each item on the way must start or end apart from the loop. Past eight such items, nothing further keeps a loop apart, of the loops it meets further only the first is named, and past 1,024 such pairs in one sequence the loops further are taken to meet, so that a run of loops that may all match empty costs work that grows with its length, not with its square, and `/^([m-y])(?:ba+c?d?e?f?g?h?i?j?k?a+z)+\1$/` is high for the heuristics, as with fewer items between the two `a+` (the proof makes it critical). `/^(x?a+)\1$/` is read as `/^(a+)\1$/`, medium, and `/^(?:(?!x)a+)*$/` as `/^(?:a+)*$/`, critical, while `/^(xa+)\1$/`, `/^(a+[^a]a+)\1$/` and `/^(a+(*COMMIT))\1$/`, where the engine never goes back past the verb, are safe.

A subroutine call in a loop runs the group it calls at each iteration: the heuristics read that group as if it stood in place of the call, and so they read a call outside any loop, where nothing written around the group protects it: `/^(?:(?>x((?:a+)+))|y(?1)$)/`, whose nested loops the atomic group keeps safe where they are written, is critical where the call runs them. `/^(?:(?1))+(a|a)$/` and `/^(?:(?&w)\s?)+$(?(DEFINE)(?<w>[a-z]+))/`, which exhaust the backtrack limit on 24 letters and a `!`, are critical, while `/^(?:(?&w),)+$(?(DEFINE)(?<w>[a-z]+))/` keeps its runs apart. A call is read again wherever it runs, a call a DEFINE block reaches first included: `/(?(DEFINE)(?<wrap>(?&atom))(?<atom>a|a))^(?&wrap)+$/` is critical. A call met again while the group it calls is being read is a recursion, and is not read again. A branch that is a call starts as the group it calls: `/^(?:[a-z]|(?&c))+$(?(DEFINE)(?<c>[a-z0-9]))/` and `/^(a)(?:a|(?1))+$/` read a letter both ways and are critical, `/^(?:-|(?&c))+$(?(DEFINE)(?<c>[a-z0-9]))/` is not. A branch that recurses into the whole pattern is left out and the other branches are still compared: `/^x(?:a|a|(?R))+$/` is critical.

The model works within a budget counted in states and steps, never in time, so the same pattern gets the same verdict on every machine. Past it, the heuristics decide:

```bash
vendor/bin/regex analyze '/^(?:(?:\d{1,16}\.){1,16}\d{1,16})(?:,(?:\d{1,16}\.){1,16}\d{1,16}){1,16}$/'
```

```
  Status     : Potential backtracking (heuristic)
  Severity   : LOW (score 2)
  Mode       : THEORETICAL
  Confidence : LOW, judged by the shape of the pattern, not proven
  Note: analysis budget exceeded, the heuristics decided
```

`RedosOptions` sets the budget, beside the mode, the `threshold` a verdict is replayed from and the
`confirmation` limits of the replay. Pass it to `analyze()` or to `Regex::redos()` for one call, or to a
`RedosAnalyzer` you build yourself for every call that names none:

| option | default | role |
|---|---|---|
| `maxStates` | `2000` | character-reading states the pattern's automata may hold |
| `maxSteps` | `250_000` | states created, product pairs visited and character classes scanned, the memory of the search charged by size |
| `boundedRepeatCutoff` | `16` | largest bounded-repeat maximum unrolled; past it, `{m,n}` is analysed as `{m,}`, an exact count `{n}` kept |

```php
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosOptions;

$analyzer = new RedosAnalyzer(options: new RedosOptions(maxStates: 100, maxSteps: 5_000));
$analysis = $analyzer->analyze('/^(?:\d{1,16}|[a-f]{1,16})+$/');

echo $analysis->proof->value, "\n"; // budget_exceeded
echo $analysis->headline(), "\n";   // Potential backtracking (heuristic)
```
{: data-run="library" }

With the default budget, the same pattern is `Exponential backtracking (proven)`. The budget bounds the memory of the analysis as well as its work: a pattern built to exhaust it ends with `budget_exceeded`.

`Regex::redos()` uses the default budget. The configuration files have no key for it in 2.0.

## A lower bound

The model may find an ambiguity and no input that drives it, above another one that has its
witness. The one with a witness is then proven, and the verdict says "or more":

```php
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\RedosAnalyzer;

$analysis = (new RedosAnalyzer(RegexParser::create()))->analyze('/<html.*?>.*?<body.*?>/is');

$analysis->headline();     // Polynomial backtracking, degree 2 or more (proven)
$analysis->isLowerBound;   // true
$analysis->abstractions;   // ["ambiguity without witness at offset 5"]
```

So does a second ambiguity after the first one, on a word of its own: `/^a*a*bc*c*$/` costs n² on
the `a`, n² on the `c`, and n³ on both, `"a" x n . "b" . "c" x n . "!"` (5,062 then 36,122 steps for
20 then 40 of each). A witness repeats one text, so the verdict is `Polynomial backtracking, degree 2
or more (proven)`, on `"a" x n . "!b"`.

And so does a lookaround that a loop reads again at each of its steps, where the bound proven is
higher than the degree (`/^(?:(?!a+b)a)+$/`, bounded by n², is `degree 2`): `/^a*(?=a*a*c)x/` costs n³ on
`"a" x n . "x"`, is of `degree 2 or more`, and `abstractions` says `lookaround at offset 3 read again
at each step of a loop`.

What is proven is the cost of the published witness: n² steps, or more. Whether another
input costs n³, or 2ⁿ, stays open, so the severity is the higher of the proven one and the
one the heuristics give: an alert is never quieter for being proven. The engine is asked
first: a lower bound is published only where it pays that cost on the witness. Where it
does not, the heuristics decide. They do too where the steps were multiplied on every length
the engine was asked for, and a chain of loops could be why, or where it could not be asked
for enough of them: a bound would say less than is known. `/^b(?:(?:(?!a)a)*a)*a*a*a*a*a*c/` is `Potential backtracking (heuristic)`.
So is `/^[^;]*(?:\w(?=b)|.)*;/`: its loop reads a letter before a `b` in two ways, and the text
the engine was asked about has no `b`.

The JSON carries it as `lower_bound`.

## A witness before what the model does not read

A recursion, a verb or a backreference to a group of many texts is outside the model, but the
loops before it are not. The analysis reads such a construct as the end of the pattern once its
first character is read, and looks for an input on which no path of the attempt gets there: the
engine tries the same paths on it, whatever the construct does. A call is read one level deep, as
the group it runs.

```php
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\RedosAnalyzer;

$analysis = (new RedosAnalyzer(RegexParser::create()))->analyze('/\((([^()]*|(?R))*)\)/');

$analysis->headline();          // Exponential backtracking (proven)
$analysis->witness?->render();  // "(" . "!" x n . "()"
$analysis->abstractions;        // ["construct at offset 11 not read"]
```

PHP gives up on that input from 17 `!` without the JIT. What lies past the construct is not read
and may cost more, so a polynomial found this way is always a lower bound:
`/^<([a-z]+)\s*\s*>.*<\/\1>$/` is `Polynomial backtracking, degree 2 or more (proven)`. The engine
pays the cost on the witness first, as for any lower bound. No pattern is proven safe this way:
without such an input, the heuristics decide.

## A ceiling without a witness

A verdict says what an attack costs, from the input that mounts it. When the model finds an
ambiguity but no input to drive it, as in `/(.*)'(.*)'(.*)'/`, the verdict stays
`unknown` — and a ceiling may still be proven. `RedosAnalysis::$upperBoundDegree` is the
degree `d` of a bound `n^d` on the steps of one match attempt:

```php
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\RedosAnalyzer;

$analyzer = new RedosAnalyzer(RegexParser::create());

$analyzer->analyze("/(.*)'(.*)'(.*)'/")->upperBoundDegree; // 3: at most n^3, attack or not
$analyzer->analyze('/^a+b$/')->upperBoundDegree;           // 1
$analyzer->analyze('/(a+)+$/')->upperBoundDegree;          // null: no polynomial ceiling
```

The argument: when no state of the pattern's automaton has two distinct paths back to itself
on one word, two states of a strongly connected part are joined by at most one path on any
word (Weber and Seidl, 1991). A path then crosses at most `c` loops of the automaton, and an
attempt follows at most `n^c` partial paths, which bounds a backtracking matcher's search
tree. The automaton reads at least what the pattern reads, bounded repeats it treats as
unbounded included, so the bound holds for the pattern.

It is an upper bound, worded "at most": `/^(?:a|b)*c+d*$/` gets 3 though its attempts are
linear. It is `null` when such a state exists — witnessed or not — and when the pattern
leaves the model. Never below a proven degree, it gives a polynomial ceiling to
about a fifth of the patterns left `unknown` in real projects (see [On real code](#on-real-code)).

The JSON carries it as `upper_bound_degree`.

## Reading the result

Next to `severity`, `score`, `confidence`, `findings`, `hotspots`, `recommendations` and `confirmation`, `RedosAnalysis` carries:

| field | type | meaning |
|---|---|---|
| `complexity` | `RedosComplexity` | `linear`, `polynomial`, `exponential`, or `unknown` when nothing was proven |
| `degree` | `?int` | the degree of a polynomial verdict, 2 or more; `null` otherwise |
| `isLowerBound` | `bool` | whether the attempt costs the proven degree or more: the bound proven is higher, or none is, so a worse class is neither proven nor ruled out |
| `proof` | `RedosProof` | `proven`, `heuristic`, `budget_exceeded` or `not_analyzed` |
| `witness` | `?RedosWitness` | the attack of a proven vulnerable verdict |
| `replayed` | `?bool` | whether the witness made the running PCRE exhaust its backtrack limit; `null` when no replay was attempted |
| `abstractions` | `list<string>` | what the model analysed differently from the pattern as written |
| `target` | `PcreTarget` | the PHP version, the PCRE2 release and the locale the verdict was computed for |
| `pcreVersion` | `string` | the PCRE2 release that ran the analysis; the pattern is read for `target`, which may name another |
| `analysisVersion` | `string` | `RedosAnalyzer::ANALYSIS_VERSION`, raised when the model changes |
| `searchCost` | `?RedosSearchCost` | the witness of a quadratic unanchored search, looked for when one attempt is proven linear; `null` when none was found, never a proof of a linear search |

`severity` comes from the proof when there is one, from the structural heuristics otherwise (from the higher of the two for [a lower bound](#a-lower-bound)), and so do `findings` and `hotspots`: the heuristics speak only without a proof. A proof that one attempt is linear settles the verdict, so the result carries none of their output: no `findings`, `hotspots` or `recommendations`, and no `vulnerablePart`, `trigger`, `falsePositiveRisk`, `suggestedRewrite` or `culpritNode`. `/a+/` and `/^(?:a|ab)+c/`, which the heuristics alone call `medium` and `critical`, are `safe (proven)` with none of them, so `analyze` and `debug` print no hotspot, culprit or finding and generate no attack subject. A proven vulnerable verdict names the loop its attack pumps: `vulnerablePart`, the one hotspot and `culpritNode` are that repeat, the outermost one whose rounds read the pump in more than one way, or the first loop of a polynomial chain, and `recommendations` holds one advice for its class, to make it possessive or atomic. `findings`, `trigger`, `falsePositiveRisk` and `suggestedRewrite` stay empty. `/^(a+)+$/` names `(a+)+` at 1-6, the loop whose rounds split the run of `a`, where the heuristics name `a+`; on `/^\[([^]]+)\]: *(\S+(?: +(?:"(?:[^"]|\\.)*"|'(?:[^']|\\.)*'|\((?:[^()]|\\.)*\)))?)\s*\Z/m` the attack `"[\n]:! (" . "\n\\!" x n` pumps `(?:[^()]|\\.)*` at 61-75, the third of three alike loops, the one in parentheses. Making that loop possessive, or atomic, stops the attack. A heuristic verdict keeps the heuristics' output: it points at the loop at fault.

`isSafe()` keeps its meaning (`safe` or `low`); `isProvenSafe()` is true only for a proven linear attempt whose search has no quadratic witness. A witness of the search of `preg_match()`, or of that of every match, that the model does not read exactly, and that no replay confirms, leaves that search unread: `isSearchRead()`, or `isEveryMatchSearchRead()`, is then false and so is `isProvenSafe()`, and `abstractions` lists `unanchored search not read exactly`, or `search of every match not read exactly`, while `proof`, `severity` and the headline keep the verdict of the attempt (see [The cost of an unanchored search](#the-cost-of-an-unanchored-search) and [The search of the functions that look for every match](#the-search-of-the-functions-that-look-for-every-match)). `hasQuadraticSearch()` says whether `searchCost` or `everyMatchSearchCost` holds one; `severity` and `headline()` speak of one attempt:

```php
use PHPRegex\Redos\RedosAnalyzer;

$analyzer = new RedosAnalyzer();

$analyzer->analyze('/^[a-z0-9-]+$/')->isProvenSafe();    // true:  safe (proven)
$analyzer->analyze('/\s*$/')->headline();                // "safe (proven)": one attempt is linear
$analyzer->analyze('/\s*$/')->hasQuadraticSearch();      // true:  " " x n . "!"
$analyzer->analyze('/\s*$/')->isProvenSafe();            // false
$analyzer->analyze('/(\d)?(?(1)a|b)/')->isSafe();         // true:  no risk found (heuristic)
$analyzer->analyze('/(\d)?(?(1)a|b)/')->isProvenSafe();   // false
```

`isSearchRead()` and `isEveryMatchSearchRead()` say what a `null` cost means. `searchCost` is `null` when the search of `preg_match()` was looked at and no quadratic input found, and when that search was not read: `isSearchRead()` is true in the first case only. `isEveryMatchSearchRead()` says the same of `everyMatchSearchCost`, which is what the functions that look for every match add to that search, and nothing of the search itself: the search of every match is covered when both are true. It has a third case: where `searchCost` holds a witness the analysis stops there, every match paying that cost already, so `everyMatchSearchCost` is `null` and `isEveryMatchSearchRead()` true, as for `/a+b/`. Both are false when no attempt is proven linear, since the search is looked at only then. A search read is not a search proven linear, `/a+b/` is read and quadratic: `isProvenSafe()` is both searches read and `hasQuadraticSearch()` false. Where the loop of every match holds more than the analysis reads, or a run of it is found through a lookaround or an atomic group and not replayed, `isEveryMatchSearchRead()` is false (see [the limits of that search](correctness-contracts.md)).

```php
use PHPRegex\Redos\RedosAnalyzer;

$analyzer = new RedosAnalyzer();

$analyzer->analyze('/a+b/')->isSearchRead();                           // true:  read, and quadratic on "a" x n . "!b"
$analyzer->analyze('/a+b/')->everyMatchSearchCost;                     // null: the analysis stopped at that witness
$analyzer->analyze('/a+b/')->isEveryMatchSearchRead();                 // true:  nothing is left unread
$analyzer->analyze('/(?! +)[^x]/')->searchCost;                        // null, and quadratic on a run of spaces
$analyzer->analyze('/(?! +)[^x]/')->isSearchRead();                    // false: that null says nothing
$analyzer->analyze('/a(?:a+\d|a{1,100})?/')->isSearchRead();           // true
$analyzer->analyze('/a(?:a+\d|a{1,100})?/')->isEveryMatchSearchRead(); // false
$analyzer->analyze('/(a+)+b/')->isSearchRead();                        // false: no attempt proven linear
```

The JSON output (`vendor/bin/regex analyze --format=json`, `debug --format=json`, `lint --format=json`) carries the same fields in snake case (`target`, `analysis_version`, `search_cost`, `upper_bound_degree`), `$phpVersion` and `$pcreVersion` as `runtime`, keyed as the target is, and the witness as its three escaped parts; the [JSON output reference](json-output.md#redos-analysis-redos_analysis) lists every key:

```json
"complexity": "exponential",
"degree": null,
"proof": "proven",
"witness": {
    "prefix": "",
    "pump": "a",
    "suffix": "!",
    "call": "with_matches",
    "min_repetitions": 0,
    "min_repetitions_under_jit": 0
},
"replayed": true,
"abstractions": [],
"target": {
    "php": "8.4.26",
    "pcre": "10.49",
    "locale": "C"
},
"runtime": {
    "php": "8.4.26",
    "pcre": "10.49"
},
"analysis_version": "2",
"search_cost": null,
"upper_bound_degree": null,
"lower_bound": false
```

## On real code

On about 9,800 patterns of 27 PHP projects, the model proves the class of about 99 % of them; the heuristics decide for about 1 %, mostly patterns outside the model, some with an ambiguity the analysis could not witness, a few over the budget. Analysing a pattern takes about a millisecond at the median and about 35 ms at the 99th percentile, on PHP 8.4 without OPcache.

In confirmed mode, every proven exponential verdict of those patterns, about fifty, reproduces on PCRE2. Elsewhere a few may not, and are reported as not reproduced, through a bounded repeat analysed as unbounded or a loop that PCRE's optimizations defuse.

## Repairs with proofs

`RedosRepairer` rewrites a pattern open to catastrophic backtracking and keeps the rewrites
the model proves linear, each with what the automata prove about it:

```php
use PHPRegex\Optimizer\RedosRepairer;

$repairs = (new RedosRepairer())->repair('/^(a+)+$/');

$repairs[0]->pattern;       // '/^(a+)$/'
$repairs[0]->sameSubjects;  // true: it is proven to match the same subjects
$repairs[0]->sameMatches;   // true: every call writes the same $matches
$repairs[0]->isCertified(); // true: same subjects, proven linear
```

It tries a repeat of a repeat flattened, `(?:a+)+` to `a+`; the optimizer's own rewrite;
each greedy quantifier made possessive, then all of them. The rewrites of the quantifiers
under a hotspot of the analysis are tried first, and none is left out: `/^\s*(?:\w+\s*)*$/`
is repaired though the analysis names no hotspot in it. A rewrite proven to match other
subjects is dropped. `sameMatches` speaks of every call, the searches `preg_match_all()` goes
on with included, and is `null` where the match solver cannot judge. A rewrite that writes the
same `$matches` matches the same subjects, so the match solver certifies the possessive forms,
which the automata do not read: `/^(\w++\s?)+$/` for `/^(\w+\s?)+$/`. Such a repair comes before
one that writes others: `/href="([^"]++)*"/` keeps what `/href="([^"]+)*"/` writes, and
`/href="([^"]*)"/`, certified too, sets `$1` to `''` on `href=""`, where it was unset. A rewrite
neither can judge stays listed with `sameSubjects` set to `null`, after the certified ones, as
`/(?:x*+)*y/` for `/(?:x*)*y/`: linear for sure, the same subjects for you to check. With ReDoS
checks on, the PHPStan rule prints a certified repair in the tip of the error.

A rewrite
[the target's JIT may misread](../concepts/pcre.md#matches-the-jit-loses-at-a-repeat) is dropped too:
`/(?:19|1)(?:\d+)+99/` gets no repair for 10.42, as the JIT of 10.35 to 10.42 finds nothing in
`1999` with `/(?:19|1)\d+99/`, and gets that one for 10.43 and later.

`firstRepair()` returns the repair `repair()` offers first, or `null`. It stops at the first
rewrite certified that writes the same `$matches`, as none after it can come before it, so
the rewrites after it are not proven: the PHPStan rule asks for that one alone.

```php
use PHPRegex\Optimizer\RedosRepairer;

(new RedosRepairer())->firstRepair('/^(?:a+)+$/')?->pattern; // '/^a+$/'
```
