---
description: "The formal guarantee of each PHPRegex analysis — parser, lint, optimizer, the ReDoS model, the automata solver — sound, complete or best-effort."
head_title: "What PHPRegex proves, and what it estimates"
---

# Safety and Correctness Contracts

This page documents the formal guarantees of each analysis feature: what language is modeled, and whether the results
are **sound** (no false negatives), **complete** (no false positives), or **best-effort**.

## Parser & Validation

**Parser**
- **Semantics:** Parses PCRE syntax into an AST. Intended to preserve byte offsets and structure.
- **Guarantee:** Best-effort PCRE compatibility. Syntax acceptance can be more permissive than PCRE in edge cases.
- **Fallbacks:** Use `Regex::validate()` (with runtime validation enabled) for stricter PCRE checks.

**Validator (`Regex::validate`)**
- **Semantics:** AST-based validation plus optional runtime PCRE compile check.
- **Guarantee:** Best-effort. With runtime validation enabled, PCRE compilation errors are surfaced.
- **Fallbacks:** If runtime validation is disabled, only structural checks run.

## Linting & Optimization

**Lint**
- **Semantics:** Heuristic diagnostics for readability, correctness, and maintainability.
- **Guarantee:** Best-effort; warnings may be conservative. Some rules skip unsupported constructs.
- **Fallbacks:** Unsupported nodes are ignored for that specific rule.

**Optimizer**
- **Semantics:** Applies semantic-preserving rewrites to simplify patterns.
- **Guarantee:** Sound for supported transformations; does not claim completeness. A rewrite holds under every
  `LC_CTYPE` locale: it introduces no `\w`, `\s` or POSIX class that reads the locale's tables without `u`, so
  `[a-zA-Z0-9_]` stays a class, and `[0-9]` becomes `\d`, the ten ASCII digits under every locale, only without
  `u` and `(*UCP)`. A rewrite compiles wherever the original does: one that PCRE refuses for the target, as a count
  above 65535 or a lookbehind branch of two lengths before PCRE2 10.43, is withdrawn, whatever the options say.
- **Fallbacks:** Unsafe rewrites are skipped when uncertainty is detected.

## ReDoS Analysis

**ReDoS Analyzer**
- **Semantics:** A prioritized NFA (nondeterministic finite automaton whose branches are tried in PCRE's
  left-to-right order) models PCRE's backtracking order; the analyzer computes the complexity class of one
  match attempt (linear, polynomial of degree k, exponential) and, for a vulnerable pattern, a witness
  string built as `prefix + pump repeated n times + suffix` — a concrete input that triggers the worst case.
- **Guarantee:** A `safe (proven)` verdict is **sound** for the model: it is given only when the model holds no
  exponential and no polynomial ambiguity, but one whose abandoned runs are proven short or read one at a time, so in one match attempt at one start position no input drives a
  backtracking engine that follows PCRE's order beyond a linear number of steps, on the pattern as analysed. PCRE's
  optimizations can only lower that cost. The second search `preg_match()` runs without `$matches` after an empty
  match is covered. A proven vulnerable verdict is **not complete**: it certifies the class of the model, and
  confirmed mode reports whether the running PCRE2 reproduces it (`replayed`).
- **Limits:** Per match attempt. An unanchored search retries the attempt at each start position, and the every-match
  functions (`preg_match_all`, `preg_replace`, `preg_split`) retry the same way, so a degree-k per-attempt verdict
  costs up to n^(k+1) steps over an unanchored search. When one attempt is proven linear, the search cost is looked for
  apart (below). Lookaround constraints are not evaluated (a lookaround may fail); a witness through one is
  checked on the running PCRE2 instead, on a few pumps: its attempt fails, and the lookarounds on its way to the loop
  hold. An exponential pump whose paths run through a lookaround, or through an
  atomic body kept as written, is proven only where the engine's attempt on its
  witness takes twice the steps a polynomial of the highest degree the pattern could have would take, on more pumps than
  the least length of its loops and what stands outside them read, and exhausts PHP's default limit. A loop past a
  lookaround, or past an atomic body kept as written, adds nothing to a proven degree, which is then a lower bound
  (`or more`). A witness may need a subject past PCRE2's cap on its search for a required code unit (5,000 code units
  anchored, 5,000,000 unanchored, 500,001 under the JIT) before its cost shows, and then says the least n of each,
  asked of the running PHP at that n and at one less, or why there is none: it is not known, or that engine was not
  asked; `{m,n}` above 16, and a bounded repeat whose copies can read the same
  input in two ways, are analysed as `{m,}`; an atomic body that is more than one run over one set, or than an
  alternation of one-character branches, is kept as written. Each abstraction is listed in `abstractions`. Verdicts are deterministic per analysis version and PCRE2 release.
- **Fallbacks:** Backreferences to a group that may read more than eight texts and conditions on one, conditions on
  anything else, recursion, subroutine calls, verbs, callouts, `\X`, non-atomic lookarounds, `\b` and `\B` under two different ASCII scopes in one pattern, bounded repeats whose body can match empty, a pattern over the analysis budget, an
  ambiguity the analysis cannot witness, and a witness crossing an over-approximated character class, or an atomic
  body the engine does not get past on it, are judged by the structural heuristics (best-effort), with `proof: heuristic` or `budget_exceeded`, unless an input
  slows the pattern before any path of the attempt gets past the first character of the construct. An
  invalid pattern is never proven safe: `proof: not_analyzed`, severity `unknown`.
- **A skip to a name no mark sets**, as in `/^(?:\w+\s?)+(*SKIP:n):/`, is judged as the JIT runs it, PHP's default: it
  ignores the skip, and the pattern is critical. Without the JIT the engine ends an anchored attempt there, in 5 steps
  whatever the length: the verdict is a false alarm where `pcre.jit` is off or PHP has no JIT.

**Search cost**
- **Semantics:** For a pattern whose one attempt is proven linear, a witness `prefix . run x n . breaker` read from the
  same automaton: every attempt started inside the run reads to its end without matching, then fails on the breaker,
  which holds the last code unit PCRE2 requires before any attempt, read as its compiler reads it: the one every
  alternative ends with included (`b` for `/a+b|cb/`). No attempt started before the breaker matches; those the
  breaker starts, and the one at the subject's end, come after them and may match (`"0" x n . "x"` for
  `/(?:\w+\.)?x/`, `"a" x n . "!b"` for `/a+b|b$/`, `" " x n . "!"` for `/\s*$/`). The prefix keeps the first
  attempt from matching the bare run (`"!"` for `/^\s+|\s+$/`). The unanchored search then costs about n²/2 steps in
  PCRE2's interpreter (`pcre.jit=0`, a build without JIT, `(*NO_JIT)`). It is reported as `search_cost`, the lint issue
  [`regex.lint.redos.search`](rules.md) and the PHPStan identifier
  [`regex.lint.redos.search`](../guides/phpstan.md), at severity `medium`, a warning.
- **Guarantee:** None in the other direction: `search_cost: null` means no witness was found, not that the search is
  linear. A reported witness holds on the model; confirmed mode, from a threshold of `medium` or lower, replays it
  without the JIT and counts the steps of attempts pinned at two offsets (`replayed`), under the backtrack and
  recursion limits of its `ConfirmationOptions`; `replayed` is `null` where those limits stop the count. Measured with PHP 8.4.26 and PCRE2 10.49:

  | pattern, subject | `pcre.jit=0` | `pcre.jit=1` |
  |---|---|---|
  | `/\s+$/`, `" " x n . "x"`, n = 10,000 / 20,000 | 497 / 1,992 ms | 0.0 ms; 1.9 ms at n = 800,000 |
  | `/^\s+\|\s+$/`, `"!" . " " x n . "!"`, n = 10,000 / 20,000 | 491 / 1,963 ms | 4.0 ms at n = 800,000 |
  | `/a+b/`, `"a" x n . "cb"`, n = 10,000 / 20,000 | 24 / 97 ms | 0.0 ms |
  | `/(?:ab)+c/`, 5,000 / 10,000 characters | 51 / 201 ms | 3.5 / 13.8 ms |
  | `/(?:a\|b)+c/`, 5,000 / 10,000 characters | 331 / 1,325 ms | 27.5 ms / `false`, JIT stack limit exhausted |
  | `/^\s+$/`, `" " x n . "x"`, n = 20,000 | 0.2 ms | 0.0 ms |

- **Limits:**
  - **The JIT** is neither modelled nor measured: it stayed linear on every loop over one character probed and was
    quadratic, or gave up, on loops over a longer word, and the analysis never runs a pattern under it (some pattern
    and subject pairs crash PHP there, PCRE2 10.40 to 10.50).
  - **`pcre.backtrack_limit`** is counted per attempt and does not stop the cost: at the default limit `/\s+$/` takes
    123, 497 and 1,992 ms on 5,000, 10,000 and 20,000 spaces and an `x`, and returns `0` without an error.
  - **A lookaround on the run** is reported only once confirmed mode replays it. A witness the model does not read
    exactly, through a lookaround, an atomic body it keeps with every way through it or a bounded repeat it reads as
    unbounded, that no replay confirms leaves the search unread: `abstractions` lists
    `unanchored search not read exactly`, and `isProvenSafe()` is false. Where it finds no witness for a pattern
    holding such a shape, the model reads the search again with each lookaround's body in place, no success counted
    behind a lookaround nor through such an atomic body, and one round of such a repeat each time a run enters it.
    `/(?! +)[^x]/` (1.1 then 16 ms on 2,000 then 8,000 spaces) goes unread, and so do linear patterns such as
    `/(?=a+)/`.
  - **Run words** are tried in order: the first eight of the shortest cycle through each loop, those that mix classes
    where `\b` or a line start looks at the character before an attempt, the rest of each cycle's, the words an
    attempt reads from where it starts into each cycle and round it, then those that alternate the classes a step of
    a cycle reads where an item an attempt may reach tells them apart: `/a0[^x]++./` reads `a0` into `[^x]++` (2.0
    then 32 ms on 2,000 then 8,000 `a0`), `/a|b|c|d|e|f|g|h|[a-p]+q/` is quadratic on a run of `i`, the ninth class
    its loop reads (1.3 then 18 ms on 2,000 then 8,000 `i`), and `/aa|bb|[ab]+c/` on a run of `ab`, where each attempt
    on `a` or on `b` alone matches at once (1.2 then 18 ms on 1,000 then 4,000 `ab`). At most 48 words are tried of
    the first eight of each cycle and of those that mix classes, 48 of the rest, and 48 of those read into each
    cycle. The words that alternate classes are 48 at most too: a round of the first class of each step, then one of
    the second, and so on, one class repeated being left to the cycle's words, then two of those rounds in turn.
  - **The runs no word tried gives** are read once the words give no witness, over the attempts alive at each
    character: the search starts one at each character, a character one of them succeeds before ends it, and the
    sets of attempts alive are finite. A run is a word that leads such a set back to itself while an attempt started
    in it reaches an item the word leads back to itself too; each family of them gives one run, after the shortest
    prefix that leads to its set. So are read the words past those 48, as the run of `y` past forty-eight loops of
    one letter, `/a+|b+|…|X+|y[^!]+z/` (20 then 330 ms for `/a+|b+|c+|y[^!]+z/` on 2,000 then 8,000 `y`), or the run
    of `u` in a loop of fifty-seven classes, `/0|1|…|t|[0-9A-Za-z]+!/` (4.2 then 48 ms on 3,000 then 12,000 `u`),
    and the runs that go round several cycles of a loop in turn: `aab` for `/aaa|bbb|abab|baba|[ab]+c/` (1.4 then
    19 ms on 700 then 2,800 `aab`), `ayz` for `/axz|byz|(?:[ab][xy]z)+!/` (5.1 then 82 ms) and `abc` for
    `/aa|bcbc|(?:a|bc)+d/` (6.7 then 108 ms on 350 then 1,400 `abc`). The breaker of such a run is read over every
    way on from the attempts it leaves alive, however long: ten loops that each stop at a letter of their own need
    the ten letters. Where no breaker ends them, one of those attempts succeeds whatever follows, and the run costs
    nothing: `/<page([^>]*)>/` needs a `>` PCRE2 looks for before it starts an attempt, and its first attempt
    matches up to the first one. Three numbers bound the reading: 256 sets of attempts, 20,000 states walked among
    them, 512 ways on for a breaker. Past any of them the search goes unread, as beside `e[ef]{9}g`, whose window
    keeps 512 sets of attempts alive. Behind a lookaround the runs read so are no more exact than a run word, and
    stand on the replay alone. The loop of every match is read the same way, over what its calls leave alive
    (see below).
  - **`\G`** never is: a pattern holding `\G` is not confirmed by that pinned replay, because `\G` holds wherever an
    attempt is pinned.
  - **No witness** is found for a pattern some attempt may match inside the run; a run read through a bounded repeat
    above the unrolling cutoff (`\s{1,100}`, read as unbounded by the model, at most its bound per attempt on the
    engine); and a start verb such as `(*NO_DOTSTAR_ANCHOR)` (the per-attempt verdict is then heuristic). A search
    proof over the shared budget leaves the search unread.
  - **Atomic repeats**: the engine's step counter sees nothing inside an atomic or possessive repeat of a single
    character set (`/a++b/`), so the replay runs the pattern with each such character in a group of its own
    (`/(?:a)++b/`), which changes no match and which the counter sees, as it sees a repeat of a longer word
    (`/(?:ab)++c/`, `/(?>a+b)+c/`). A repeat of every character that PCRE2 moves to the end of the subject in one step
    (`.*+` under `s`) gets no group, and is written possessive where PCRE2 makes it so (`.*` right before `\z`): a witness through such a repeat, read exactly by the model, is reported with
    `replayed: false`. A character `\Q` quotes takes its group outside the quote (`/\Qa\E++b/` replayed as
    `/\Q\E(?:\Qa\E)\E++b/`), and a pattern whose delimiter is the group's `?`, `:` or `)`, or the `+` of a
    possessive repeat, moves to a delimiter its body does not hold (`?a++b?` replayed between `\x01`), as the engine does for `(*NO_JIT)`.
  - **Errors**: a library failure inside the search proof leaves `search_cost` null, the per-attempt verdict as
    proven and the search unread; any other error is a bug, and the analysis reports it as an error.

**Search cost of the functions that look for every match**
- **Semantics:** For a pattern whose one attempt is proven linear and whose `search_cost` is null, a witness of the
  same form, read as PHP's retry after an empty match runs: every attempt inside the run refuses an empty match at its
  own start (`PCRE2_NOTEMPTY_ATSTART`), reads to the end of the run without matching, then fails; and the pattern
  matches the empty string inside the run, where `preg_match()` stops. `preg_match_all()`, `preg_replace()`,
  `preg_filter()`, `preg_replace_callback()`, `preg_replace_callback_array()` and `preg_split()` go on after each
  match and, after an empty one, retry the same offset with `PCRE2_NOTEMPTY_ATSTART | PCRE2_ANCHORED`
  (`ext/pcre/php_pcre.c`, since PHP 5.6.13), then move one character on: about n² steps. Each search of the loop
  starts where the last match ended, so `\G`, the `A` modifier and a leading `.*` tie nothing; `^` without `m` and
  `\A` do where one leads every alternative of the pattern, nothing matching past the subject's start then. It is
  reported as `every_match_search_cost`, and as the lint issue `regex.lint.redos.search` and the
  PHPStan identifier `regex.lint.redos.search` at the calls that run the loop of one of those functions, wrappers and `RegexIterator` modes included, that no literal limit bounds, at severity
  `medium`, a warning. Measured with PHP 8.4.28 and PCRE2 10.49, `/(?:a+\d)?/` on `"a" x n`, n = 2,000 / 4,000 /
  8,000 / 16,000: `preg_match_all()` 2.3 / 8.6 / 34 / 131 ms with `pcre.jit=0`, 1.8 / 6.8 / 27 / 106 ms with
  `pcre.jit=1`; `preg_match()` 0.01 ms.
- **Semantics, short matches:** Or a witness on which the first attempt of each call of the loop, read in the order
  PCRE2 tries its paths, first tries paths that read to the end of the run and fail there, then settles on a match of
  one character at least and 64 run words at most, the last success it meets in that order: the search of `preg_match()` stops at that short match, and each
  call of the loop starts where the last match ended, inside the run. `RedosSearchCost::$cause` is `ShortMatch`, and the
  lint message starts with `Quadratic search over short matches`. A match `\K` leaves empty makes PHP retry where it
  ends, refusing an empty match at its start only: that retry ends on the next short match the same way. Measured with
  PHP 8.4.28 and PCRE2 10.49 on `"a" x n`, n = 2,000 / 4,000 / 8,000 / 16,000, `preg_match_all()` with
  `pcre.jit=0`: `/a(?:a+\d)?/` 1.1 / 4.1 / 16 / 63 ms, `/a*b|a/` 1.2 / 4.3 / 17 / 64 ms, `/a\K(?:a+\d)?/` 1.1 / 4.3
  / 17 / 64 ms; with `pcre.jit=1` 0.7 / 2.8 / 11 / 43 ms, 0.7 / 2.8 / 11 / 43 ms and 1.1 / 4.2 / 16 / 65 ms.
- **Guarantee:** None in the other direction, as for `search_cost`. Confirmed mode replays the retry pinned at two
  offsets, `(*NOTEMPTY_ATSTART)` with the `A` modifier, without the JIT (`replayed`); for short matches, the attempt
  pinned at two offsets, which must match within 64 run words; for the loop of a lazy `Strings::matchAll()`, also
  the calls that loop makes next, past one run word, each of which must match within 64 run words of where it
  starts. A witness the model does not read exactly, through a lookaround or an atomic body, is replayed through
  the loop itself first, followed from the subject's start, PHP's retry after an empty match included (one byte
  on, with no retry, for the lazy `Strings::matchAll()`), and pinned at two of its own calls in place of the two
  offsets: the first 64 run words into the run or past it, the second 64 run words past the first or more, at the
  same place in a run word, 192 run words into the run at most. Every match on the way must end within 64 run
  words of where its call started, and the attempt at the first call must take one more step at least than the
  one at the second per run word between them. `/(?<!a)a+|a*b|a/`, whose first call matches the whole run behind
  its lookbehind, is not reported, though each attempt pinned at an offset reads the rest of the run before it
  matches one character; `/a(?>a+\d|a{1,20})?/`, whose calls start every 21 characters, is (3.1 ms through
  `preg_match_all()` on 16,000 `a`, `pcre.jit=0`). Such a witness that no replay confirms, in theoretical mode,
  above the threshold of the replay, or where the replay refutes it or fails, leaves the search of every match
  unread, and no proof of safety stands on it: one attempt stays `safe (proven)`, but `abstractions` lists
  `search of every match not read exactly` and `isProvenSafe()` is false. `/(?<=a)a(?:a+\d)?/`,
  `/(?<=a)aaa(?:a+\d)?/` and `/a(?>a+\d|a{1,20})?/` are so in theoretical mode. Linear patterns pay for it:
  `/(?<=a{5})a(?:a+\d)?|a+/`, which makes one match on a run of `a`, is unread in both modes, and so is one
  pattern of the repository's corpus of real-world patterns, `/[A-Z]([A-Z](?![a-z]))*/`, whose lookahead the
  model takes to hold where the engine fails it.
- **Limits:**
  - **The JIT** does not avoid the cost of the retry: PCRE2's JIT takes no `PCRE2_ANCHORED` at match time, so the
    retry always runs in the interpreter. It may avoid the cost of short matches for some patterns.
  - **Short matches** are looked for on the run words first, with no prefix. The first call, at the subject's start,
    may fail there inside the run and match at a later character, as `/\Ba(?:a+\d)?/` does; any other call must
    match where it starts.
    Their run words are those of the search of `preg_match()`: `/a0(?:[^x]+y)?/` reads `a0` into the loop of its
    group, and the run word of `/a{65}(?:a+\d)?/` is its sixty-five characters. One a bounded repeat above 16 ends
    is read with that repeat written out as its copies, up to 64: `/a(?:a+\d|a{1,20})?/` settles on twenty-one
    characters (3.1 ms through `preg_match_all()` on 16,000 `a`, `pcre.jit=0`). A repeat above 64 stays unbounded
    where the engine leaves it at its bound: where an attempt went round such a repeat and no witness is found, the
    search of every match goes unread, as for `/a(?:a+\d|a{1,100})?/`, which settles on 101 characters (0.6 then
    2.5 ms on 16,000 then 32,000 `a`). So does a search of every match the model meets its limits on. One behind a
    lookaround, whose condition the model does not keep, is read with each lookaround taken to hold, and reported
    only once confirmed mode replays it, through the loop from the subject's start:
    `/(?<=a)a(?:a+\d)?/` (65 ms) is; `/(?<=a{5})a(?:a+\d)?|a+/`, whose attempts pinned inside the run each match
    short, is not, its first call reading the whole run with `a+` (one match, 0.01 ms); `/(?<=a)aaa(?:a+\d)?/`,
    whose calls start three characters apart from the second, is (22 ms). The retry after an empty match behind a
    lookaround is read so too, before the short matches: `/(?<=a)(?:a+\d)?/` is reported (133 ms). A lazy
    `Strings::matchAll()` does not read its short matches behind a lookaround: where it finds no witness, its
    search goes unread, as for `/(?=a)a(?:a+\d)?/A` (18 then 67 ms on 8,000 then 16,000 `a`).
  - **The runs of that loop no word tried gives** are read once the words give no witness, over what its calls leave
    alive at each character: the paths of every attempt that matched or failed there, none of which may succeed
    later, and those of the attempt under way, in the order PCRE2 tries them. A run is a word that leads that state
    back to itself, on which a call ends, while an attempt started in it reaches a place the word leads back to
    itself too. So are read a run that goes round several cycles of a loop in turn, `aab` for
    `/[ab](?:aaa|bbb|abab|baba|[ab]+c)?/` (1.0 then 13 ms through `preg_match_all()` on 500 then 2,000 `aab`), one
    that some calls alone read, `ab` for `/a(?:b.*c)?/` (44 then 695 ms on 2,000 then 8,000 `ab`), whose call on each
    `b` finds no match there and goes on to the next `a`, `<!--` for `/<!--.*?-->|./s` (21 then 337 ms on 1,000 then
    4,000), and one past the forty-eight words tried, `ad` for `/a(?:b{1,64}c)*(?:d[^y]*z)?/` (40 then 650 ms on
    2,000 then 8,000). The matches of such a run may read more than 64 of its words, which the replay, on 256 of
    them, does not see end: `/a(?:a+\d|a{1,64})?/` settles on 65 characters and is reported, `replayed` false in
    confirmed mode (1.1 then 4.0 ms on 16,000 then 32,000 `a`). Where the model reads the pattern as the engine does
    and no run is left without a witness, the loop is linear. Two numbers bound the reading, 1,024 states of the
    loop and 20,000 steps walked among them: past either the search of every match goes unread, as that of
    the linear `/x|x+y|e[ef]{8}g/`, whose window keeps that many attempts alive.
  - **A run of that loop read through a lookaround or an atomic body** stands on its replay. The body is read in
    place, and a success past a lookaround, through an atomic body the model keeps with every way through it, or past
    one round of a repeat above 64 may hold or not; a lookaround alone gives one answer at one place, whichever
    attempt asks. `/(?:a(?=1\w*z))?/` on `a1` (80 then 1,284 ms on 2,000 then 8,000) and `/a++(?>[^b]++\w)?/`, each
    match of which is one `a`, found once the rest of a run of `ac` is read (2.1 then 32 ms), are reported in
    confirmed mode and leave the search of every match unread in theoretical mode; `/(?:\w*+)?c*+(?<!.b)/A` on `cb`
    (6.7 then 98 ms), whose replay does not confirm it, is unread in both. Linear patterns pay for it, fewer than
    one proven pattern in two thousand among 22,000 of public PHP code: `/(\sORDER\s+BY\s(?:[^)](?!LIMIT))*)/is`
    and `/ {4}|.*+\n\K {4}/A` are unread, and so is `/a++(?>bc|bd)?/`.
  - **A call that starts past the place where an assertion holds** is read as a search of its own, from the run
    words and the runs no word tried gives (see the search of `preg_match()`), where the pattern holds an assertion
    that looks at the place or the character before an attempt: `^`, `\A`, `\b`, `\B` or `\G`. The call is read
    after one character of each kind such an assertion tells apart, a newline, a word character and any other, and
    that character leads the witness: the second call of `/^\s*|\s+$/` starts after a character where `^` fails,
    and searches the run with `\s+$` alone. The witness is read exactly where the first call ends
    on an empty match at the subject's start, before that character, and PHP's retry there fails on the whole
    witness, so that the second call starts right after it; a lazy `Strings::matchAll()`, which makes no retry,
    goes one byte on, and under `u` the character must be one byte. It is read exactly too where the first call
    matches a word of one character or more, up to eight, that ends with that character, and every way the call
    may succeed ends after that word, so that no order of branches decides where it ends: the witness then starts
    with that word. `/^.|\s+$/` under `s` takes 21 / 334 ms through `preg_match_all()` on `"!" . " " x n . "!"`,
    n = 2,000 / 8,000, and `/^..|\s+$/` under `s` 21 / 332 ms with `"!!"` first. Where the call may end on matches
    of more than one length, as `/^.{2,3}|\s+$/` and `/^(?:.|..)|\s+$/` under `s` may, the theoretical mode leaves
    the search of every match unread, never proven safe, and so it does for a pattern that holds `\K`, after which
    the match the first call reports may be empty: `/^.\K|\s+$/` under `s` reports an empty match after the `!`,
    and PHP retries there. Any other such witness stands on the replay:
    confirmed mode follows the loop from the subject's start, PHP's retry included, to the first call that starts
    past that character's place, which must find no match before the breaker, and replays its attempts at a
    quarter and half-way through the run, as for `search_cost`. The cost is reported with `cause`
    `UnanchoredSearch`, and the lint message starts with `Quadratic search past the first match`. Measured with
    PHP 8.4.28 and PCRE2 10.49, n = 2,000 / 4,000 / 8,000 / 16,000, `pcre.jit=0`: `/^\s*|\s+$/` through
    `preg_replace()` on `"x" . " " x n . "x"` takes 22 / 82 / 330 / 1,320 ms, `\s+$` reading the rest of the run at
    every offset, where `preg_match()` takes 0.01 ms; so do `/^\s*|\s*$/` (20 / 83 / 330 / 1,330 ms), `/a*\A/` on
    `"b" . "a" x n . "b"` (20 / 79 / 310 / 1,240 ms), `/\s*^/m` on `"x\n" . " " x n . "x"` (21 / 87 / 350 /
    1,360 ms) and `/b*\b/` on `"\n" . "b" x n . "1"` (25 / 98 / 390 / 1,580 ms); with `pcre.jit=1` each takes
    0.3 ms at most. Each is reported. `/^\s*|x/` and `/\b\S+\b/`, whose later calls cost nothing, are not.
  - **`preg_match()` given an offset** other than the literal `0` makes such a call, from the offset the caller
    gives, whatever the search from the subject's start finds, as a loop that walks the subject through that
    argument does: `while (preg_match($p, $s, $m, PREG_OFFSET_CAPTURE, $offset))`. The lint (both extraction
    strategies) and the PHPStan rule, where the offset's type may hold anything but `0`, read that search after
    one character of each kind the assertions tell apart, as for a later call; the witness leads with the
    character and the offset is past it. A witness read through no lookaround is exact, any other stands on the
    replay, which runs that one call and pins its attempts as for `search_cost`. The finding starts with
    `Quadratic search from an offset`, and its attack names the offset: `"!" . " " x n . "!", from offset 1` for
    `/^\s*|\s+$/`; a call at offset 5 is as slow with five characters before the run. Measured as above, n = 2,000 / 8,000: `/^\s*|\s+$/` from offset 1 takes 21 / 332 ms, `/a*\A/`
    20 / 309 ms, `/b*\b/` 26 / 404 ms and `/\s*^/m` 21 / 341 ms; each is reported. `/^\s*|x/`, `/\G\s+$/` and
    `/^\s+$/` cost nothing more from an offset and are not. A search tied to the offset (`\G`, the `A` modifier,
    `^` before every alternative) tries one attempt. `preg_match_all()` given such an offset runs its loop from
    there: where the loop from the subject's start has a cost, that cost is reported for the call, as before;
    otherwise its first call is read as above, then the retry after an empty match and the short matches are read
    as from the start, the loop's first call led by the character. `/\G\B(?:a+\d)?/`, whose `\B` fails before a
    letter that starts the subject, ends at once from the start and takes 2.7 / 35 ms from offset 1 of
    `"b" . "a" x n`; it is reported, its message naming `preg_match_all() given an offset`. Through a lookaround
    the loop is read again with each lookaround taken to hold, and the witness stands on the replay alone, which
    follows the loop from the offset: `/\G(?!\A)(?:a+\d)?/` (2.3 / 34 ms) is reported in confirmed mode and left
    unread in theoretical mode. The language server and the Psalm plugin report both calls as the lint does. Not
    read: an offset passed through `...`, the offset arguments of wrapper libraries, and the later calls of the
    loop from an offset past its first (read from the subject's start only).
  - **What a lookaround's body reads at each call** is counted for the search of every match: where the search,
    read with each lookaround taken to hold, gives no witness, it is read again with each lookaround's body in
    place, no success counted behind a lookaround, as for the search of `preg_match()`. A witness so read stands on
    the replay alone, followed through the loop from the subject's start, so that it is reported in confirmed
    mode only and leaves the search of every match unread in theoretical mode: `/\G(?!a+b)a/` through
    `preg_match_all()` on `"a" x n`, measured the same way, takes 1.1 / 4.1 / 16 / 63 ms, `/(?=a+)a/A` 1.1 / 4.2 /
    16 / 63 ms and `/|(?!a*b)/` 1.2 / 4.4 / 17 / 65 ms, where `preg_match()` takes 0.01 ms; with `pcre.jit=1`,
    0.7 / 2.7 / 11 / 43 ms, 0.7 / 2.7 / 11 / 43 ms and 1.1 / 4.2 / 17 / 64 ms. Each is reported in confirmed mode,
    as short matches or the retry after an empty match. `/\G(?!ab)a/` and `/(?<=a)a/`, whose lookarounds read a
    character or two, stay proven safe.
  - **A retry that reads the run, then matches short** is read as short matches: the retry PHP makes after an
    empty match at a call's start is the attempt that settles on the short match. Each call of `/a+b|a??/` ends on
    an empty match once `a+b` has read the rest of the run, and its retry reads it again before `a??` takes one
    `a`: 2.2 / 8.3 / 33 / 127 ms through `preg_match_all()` on `"a" x n`, measured the same way, 1.8 / 7.1 / 27 /
    107 ms with `pcre.jit=1`, and 0.02 ms for `preg_match()`. It is reported, and so are `/|a+b|a/` and
    `/a+b|(?:)|aa/`; `/a??|a+b/`, whose retry takes one `a` before `a+b` is tried, is not. The replay of short
    matches runs that retry too where the pinned attempt matches empty.
  - **A call whose loop an argument decides** is reported only when the call spells out a value that makes it loop:
    a `RegexIterator` mode in a variable, or changed later with `setMode()`, is not read. A lazy `Strings::matchAll()`
    of nette/utils loops through `preg_match()` from the end of each match, one byte on after an empty one, with no
    retry: a loop of its own, priced as the cost of short matches where each of its attempts reads to the end of
    the run before it settles on a match, short or empty (`/(?:a+\d)?/`: 1.2 / 3.7 / 13 ms on n = 2,000 / 4,000 /
    8,000, PHP 8.4.28, PCRE2 10.49, `pcre.jit=1`), and never as the cost of PHP's retry, which it does not make
    (`/(?:a+\d)??/`). A pattern holding `\K` is read both ways that loop may go on, from the end of a match or one
    byte past it: a cost found so stands on its replay, and `/a\K(?:a+\d)?/` (0.3 then 2.5 ms on 1,000 then 4,000 `a`,
    `pcre.jit=0`) is reported in confirmed mode and leaves the search of every match unread in theoretical mode. A
    run on which the loop would stop inside a character under `u` costs it nothing. The language server leaves the
    call unreported.
  - **A pattern several calls read**, through a constant or a variable, is reported once, where its literal is
    written, with one finding for each function of those calls that looks for every match. Through a variable, a call
    runs in its loop the value of the latest assignment before it when that one runs first on every path to the call:
    a statement of the body, or of the block of braces the call stands in, that no later assignment reaches through a
    loop the block holds. `$p = '/a/'; preg_match_all($p, $s); $p = '/b/';` is no finding for `/b/`. The head of a
    `foreach` over literals gives each of them to a call in its body the body does not write it in first, and a
    composition joins what each variable holds where it is read. A list of patterns a variable is assigned gives each
    of its items to the `preg_replace()`, `preg_replace_callback()` or `preg_filter()` that reads it, unless an item
    reads a variable. Where an assignment in a branch or a loop of its own may stand between, in a `switch` or in a
    block of the alternative syntax, the call names no loop.
  - The other limits of the search cost hold, but for `\G`, which the pinned replay of the retry confirms, as each
    call of the loop starts at that offset.

## Automata Solver

**Compare / Equivalence / Subset / Intersection**
- **Semantics:** The solver builds its NFA from the pattern's normalized form, where every character set — classes,
  `\w\s\d`, dot, POSIX classes, `\p{...}` properties, extended classes and case-insensitive folds — has already been
  asked from the PCRE2 that runs in the PHP process, then determinizes and compares languages using
  breadth-first search (BFS) over the product automaton (the state machine built by combining the two
  automata so that every shared or diverging path can be walked). Counter-examples are shortest strings
  in the modeled language.
- **Guarantee:** **Sound and complete** for the supported regular subset, **relative to the running PCRE2**: what a
  class, property or fold matches is what that engine matches, never a table the library maintains. Verdicts are
  deterministic for one PCRE2 release, and every result carries it in `pcreVersion`. Without `/u` the alphabet is the
  256 bytes; with `/u` it is the code points `U+0000`-`U+10FFFF` minus the surrogate block `U+D800`-`U+DFFF`, which
  no valid subject contains. POSIX classes (`[[:alpha:]]`, negated included), Unicode properties (`\p{L}`, `\P{L}`,
  scripts such as `\p{Greek}`), Perl extended classes (`(?[ \p{L} - [aeiou] ])`) with their set operations, and `\C`
  are answered, asked of the engine like every other atom.
- **Limitations:** Case-insensitive matching folds single code points, as the engine folds them: under `/iu`, `k`
  matches the Kelvin sign U+212A, `s` the long s U+017F and `å` the angstrom sign U+212B, while the Turkish dotless
  `i` stays apart, as in PCRE. Folds that produce several code points (the Turkish `İ`, the `DŽ` digraph) are not
  modeled. The flags `i`, `s`, `u`, `D`, `m` and `r` are read, and `x`, `U`, `n`, `J`, `S` and `X` change nothing a
  language says. Every newline convention, `(*CR)` or `(*CRLF)` among them, moves `$`, `\Z` and the anchors under
  `/m` as the engine does. `A` is refused, and so are a dot or `\N` under `(*CRLF)` inside a lookaround, a search under `(*CRLF)`,
  `(*ANYCRLF)` or `(*ANY)` that may find a match only from between a `\r` and a `\n`, and `(*NOTEMPTY)` and
  `(*NOTEMPTY_ATSTART)`, which refuse an empty match without the JIT and which PHP's JIT ignores.
  `matchEquivalent()` reads the same flags, refuses the same start options, the newline conventions where `$` or `\Z` reads them, and a dot or
  `\N` under `(*CRLF)`, which reads a `\r` alone but not one before a `\n`. A search that writes a `\r` or a `\n`
  as a character of its own, in a class too, and that no `^` nor `.*` leads, tries every start, the one between a `\r` and a `\n`
  too, with the JIT and without: the solvers read it as written. One that writes neither, read as bytes, that matches
  one character or none and whose classes each hold both or neither, goes past that start with the JIT and without:
  `equivalent()` and the other questions about languages read it so. A rewrite under these three conventions is
  proven only where both spellings are surely searched from the same starts.
- **Lookarounds and anchors:** Lookaheads and lookbehinds, positive and negative, are read, and so are `\b` and `\B`,
  as the lookarounds they stand for. `^`, `$`, `\A`, `\z` and `\Z` are read wherever they stand, under `/m` too:
  `/(?:^|,)a/` and `/^\d+$/m` are answered. A lookaround inside a lookaround, an anchor or word boundary inside a
  lookaround, and a non-atomic lookaround (`(?*...)`, `(*napla:...)`) are refused. `matchEquivalent()` reads all
  three, and atomic groups outside a lookbehind, and refuses a positive lookaround that captures a group in two patterns it
  does not build alike.
- **Fallbacks:** None — there is no approximation. A construct outside the subset raises `ComplexityException` with
  one message per reason (backreferences, subroutines, callouts and control verbs, conditionals, nested lookarounds,
  anchors inside a lookaround, non-atomic lookarounds, atomic groups, `\K` and `\G`, unsafe possessives, the flag `A`,
  a newline convention other than `\n`, `(*NOTEMPTY)` and `(*NOTEMPTY_ATSTART)`, a surrogate code point named under
  `/u`, which PCRE refuses to compile); the list is in
  [the logic solver reference](logic-solver.md#what-the-solver-refuses). Atomic groups and possessive quantifiers commit to
  what they first matched and never retry — ordered behaviour the solver cannot read as a pure language
  (`/^a*+a$/` matches nothing at all), so all but `matchEquivalent()` refuse them — except a possessive quantifier nothing that follows can
  take back from: the first characters of everything after it, through the followers that may be skipped, share none
  with its atom (`a++` before `(?:ab)?` stays refused — PCRE rejects `aaab` there — while `b++` before `c?d` holds).
  Symfony's `[^/]++` route requirements keep being analyzed.

**Match modes**
- **FULL:** Models the exact match language `L(P)` — the set of all strings that pattern P matches in full
  (as if the pattern is wrapped in `\A(?:P)\z`). A `^` or `$` at the edge of the pattern is redundant
  under FULL because the whole string is already constrained.
- **PARTIAL:** Models search semantics `Σ* L(P) Σ*` (where `Σ*` means <q>any string</q> — the alphabet is every
  possible character). If a pattern is start-anchored (`\A`, or `^` without `/m`) the
  leading `Σ*` is removed; if it is end-anchored (`\z`, or `$` without `/m`) the trailing `Σ*` is removed, `$` still
  letting a final newline follow. Under `/m`, `^` and `$` do not anchor the search: they also hold at the line breaks
  inside the subject, so `/^a/m` finds the `a` of `"x\na"`.
- **Anchors in PARTIAL:** An anchor reads where it stands. `^` and `\A` hold at the start of the subject, `\z` at its
  end, `$` and `\Z` at the end or before a final newline, as PCRE's do without `/D`. Under `/m`, `^` also holds after
  a newline that more follows, and `$` before any newline. So `/a\Ab/` matches nothing, and `/(?:^|,)a/` finds an `a`
  at the start or after a comma. `\G` and `\K` are refused in any position.

## Symfony Bridge Analyzers

**Routes (`regex:routes`)**
- **Semantics:** Analyzes compiled Symfony route regexes with automata comparisons, pairing the routes in declaration order as the router's first match does: shadowed when an earlier route covers a later one, an overlap when they share some paths only. The trailing slashes of a request are read as the application's `symfony/routing` reads them: a route with no variable takes its path with any number of them before 6.4.51, 7.4.24 and 8.1.12, and on 8.0, and with one at most since, and a route tried with a regex takes the path the router's optional slash ends when the value of the variable it ends on ends on the slash or is empty, and, since 7.4.26, 8.1.14 and 8.2.1, every path ending on two slashes its regex matches with that slash, the variable left out or not. Before those releases, from 6.4.51, 7.4.24 and 8.1.12, a route that takes `/` and reads `//` for its slash, its last variable left out, passes on to the routes after it every path made only of slashes that it reads with that variable left out, and takes as is one it reads with a value of that variable alone: where a value of that variable may end on the slash or be empty, a path it passes on is read as one the route may keep, and never as one it takes from a later route.
- **Guarantee:** Sound for supported regex subset and route conditions considered in analysis.
- **Fallbacks:** A route whose path regex carries unsupported flags is reported and skipped. A host requirement the analysis cannot read, under unsupported flags among others, is reported. Two hosts the analysis cannot compare, one it cannot read or two the solver gives up on, leave the pair to its paths, the finding noting the hosts were not evaluated: where the paths would make the later route shadowed, the pair is an overlap, as no verdict calls a route unreachable on a host the analysis did not read, unless the earlier route names no host and so takes every one. `--reachability` gives a route on such a host no verdict, and reads it as taking no request for certain: a later route it may take one from is not compared with it. The pairs of routes left without a verdict are counted in a warning that names the first five, and so are the routes `--reachability` did not compare with an earlier one, or with a later one the router may try first, and those an earlier one may take more requests from than the analysis reads, its last variable ending on the slash or empty, unless the framework's matcher serves the route a request or one earlier route alone shadows it. Route conditions are treated as unknown. Two routes the router may try in either order are skipped: hosts that part on letter case alone, and, before `symfony/routing` 6.4.51, 7.4.24 and 8.1.12 and on 8.0, distinct hosts whose shared end holds a variable next to other characters in its label or one that may match a dot.

**Security Access Control (`regex:security`)**
- **Semantics:** Models access_control as search semantics (`Σ* L Σ*`) to match `preg_match` behavior, a path and a host as written, the host under `i`, the path under `s` where the application's `symfony/http-foundation` compiles it so (6.4.46, 7.4.19 and 8.1.7 on, never 8.0) and under `D` where it compiles it so (6.4.53, 7.4.26, 8.1.14 and 8.2.1 on), as Symfony matches them (`{...}sD`, `{...}s` or `{...}`, `{...}i`). A path is read on the subjects that start with `/`, as every request path does since `symfony/http-foundation` 6.4.29, and on every subject where an older release is installed.
- **Guarantee:** Sound for supported regex subset and listed rule constraints.
- **Fallbacks:** `allow_if`, IP constraints, and request matchers are reported in notes and excluded from automata checks. Two rules whose paths the solver gives up on have no verdict, unless the texts the two paths start with show that they share none: a warning counts such pairs and names the first five, those of an open rule before a restricted one first. Nor have two rules one of which has a path or a host whose matches the target's PCRE2 may miss, one a lookahead opens before 10.45, or one under `(*CRLF)`, `(*ANYCRLF)` or `(*ANY)` a match of which may start between a `\r` and the `\n` after it, unless the two patterns describe no request in common, or the other rule takes every request that one describes. A host the analysis cannot read, or one the solver gives up on, leaves the paths to decide, and the finding notes that the hosts were not evaluated. A rule whose path no request matches is reported as one that never applies, and compared with no other; one the solver gives up on is, too, when the texts its path starts with show it. The summary passes only when every file was read and every rule was compared.

**Firewall ReDoS (`regex:security`)**
- **Semantics:** Runs the ReDoS analyzer on firewall patterns.
- **Guarantee:** The analyzer's (see above); reports above-threshold findings with their verdict and attack.
- **Fallbacks:** `request_matcher` firewalls are skipped with a reason.
