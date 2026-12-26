CHANGELOG
=========

2.0
---

 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * `RedosAnalyzer::ANALYSIS_VERSION`, `analysis_version` in the JSON, is
   `'2'`: verdicts changed since 2.0.0-RC1, whose reports hold `1`.
   `/(?:(?=a)+a)*b/` was `safe (proven)` there, and is `Exponential
   backtracking (proven)`.
 * A pattern is proven slow on a text the engine pays that cost on, and on
   no other. `/^(?!.{9})(?:\w+)*$/`, which reads eight characters at most,
   was `Exponential backtracking (proven)` on `"0" x n . "!"`, a text that
   costs it nothing, and is left to the heuristics.
 * Where PHP could not be asked for enough steps to tell what a loop with two
   ways through a text costs, the verdict stays the one of the pattern:
   `/^(?=(?:.{3})*$)([^;]*)+;/`, which PHP gives up on from 5,001 `!`, is
   `Exponential backtracking (proven)` on `"!" x n, n not known`, and
   `abstractions` says `PHP not seen to give up on the witness`. It never
   becomes a polynomial for that.
 * A check of the length that stops the texts of 32 and 64 repetitions no
   longer hides an attack: `/^(?=.{1,64}@)(?:[a-z0-9]+-?)+@\w+$/` and
   `/^(?=.{8,64}$)(\w+\s?)*$/`, which PHP gives up on within the 64
   characters, are `Exponential backtracking (proven)`.
 * A line break after the repetitions is asked about too where a check of the
   length stops the text, for its dot does not count one: `/^(?!.{20,})(\w+)+!/`
   is `Exponential backtracking (proven)` on `"0" x n . "\n!", n >= 19`.
 * Confirmed mode replays an attack on the length it is known to cost from
   too, past the first 64 repetitions:
   `/^(\w)*(\w)*(?:a|[^b])+(?>.{300})!/` is reproduced on 302 bytes.
 * An exponential attack is proven on what PHP answers at the backtrack
   limit it sets by default, or at a lower one where as many steps may last
   too long and they were seen to multiply past every check of the length:
   on the text it is published with where that needs a length, or on one of
   the next lengths. PHP ends on
   `/^(?=\X{1,2000}$)(?:\r\n|[^;])+;/` and on
   `/^(?:a|[^b])+(?:(?<=.{255})(*COMMIT))?b/s`, which are left to the
   heuristics, and gives up on `/^(?:b|(?=.{40}))(?:a*b*c*)*!/`, which is
   `Exponential backtracking (proven)`.
 * The degree of a polynomial is the one its text costs: `/^b+.+\w*c/s` was
   `degree 3 (proven)` on `"bc" . "b" x n`, which takes n^2 steps, and is on
   `"b" x n, n >= 5000 (500001 under the JIT)`, which takes n^3. Where no
   such text is found, the verdict claims the degree of the one found:
   `degree 2 or more`. Sixty `a*` before a `b` were `degree 60` and are
   `degree 3 or more`, the steps of a text being counted up to 20,000.
 * A loop the engine may never get to adds nothing to a proof.
   `/^ba*?a*(?!a)a*c/`, quadratic, was of degree 3 and is of `degree 2 or
   more`; `/^b(?:ab?)*+(?:a|a)*c/`, linear, was `Exponential backtracking
   (proven)` and is left to the heuristics.
 * An exponential pump through a lookaround, or through an atomic group kept
   with every way through it, is proven where the engine takes more steps
   than any polynomial the pattern could cost.
   `/^b(?:(?:(?!a)a)*a)*a*a*a*a*a*c/` was `Exponential backtracking
   (proven)`, and is polynomial, `degree 6 or more`.
 * `/^ba*(?=b)?+a*c/`, quadratic, was `safe (proven)` and is `Polynomial
   backtracking, degree 2 (proven)`: PCRE2 leaves `a*` as written before a
   lookaround it may skip.
 * `/(?:ab(?:(?:ab)*c)?)+/`, quadratic, was `safe (proven)` and is
   `Polynomial backtracking, degree 2 or more (proven)`: a loop of several
   characters is read again wherever the loop around it gives it up.
 * A possessive run of 64 characters or less before a loop is read as
   written where reading it without its bound finds no text that costs.
   `/x.{0,20}+\b(?:a|a)+$/` is shown slow on
   `"x0000000000000000000!" . "aa" x n . "!"`, where its former text,
   `"x!" . "aa" x n . "!"`, cost nothing.
 * A witness that costs nothing on a short subject says from which n on it
   does: `/<[\w-]+[^>]*>/` has
   `"<" . "-" x n, n >= 4999999 (500000 under the JIT)`, where it had
   `"<" . "-" x n`, for PCRE2 looks for the `>` first on a shorter subject.
   A subject shorter than the shortest match costs nothing either:
   `/^(\s+)+;([a-z]{300})\2{7}/` has `" " x n . "!;", n >= 2400`.
   `RedosWitness::$minRepetitions` and `$minRepetitionsUnderJit`,
   `min_repetitions` and `min_repetitions_under_jit` in the JSON, hold these
   numbers, and 0 for a witness that costs from the first repetitions on.
 * A number is one PHP pays from at its default limits: the running engine is
   asked at that number and at one less, the interpreter for the first number
   and the JIT for the second. Where there is none, the witness says why, and
   `$noRepetitions` and `$noRepetitionsUnderJit`, a `NoRepetitions`, hold it:
   `NotKnown` where no run showed one, or `NotAsked`. `/^(?:a|[^b])+b/` has
   `"aa" x n, n >= 2500 (not known under the JIT)`, for the JIT reaches the
   end of its stack on the lengths it is asked on, `/(?:.|\s)*?;/s` has
   `"  " x n, n not known`, and `/^<[\w-]+[^>]*>/` has `"<" . "-" x n,
   n >= 4999 (the JIT was not asked)` where `pcre.jit` is off. A cost that
   grows as a power of the length from the first repetitions on is counted
   without the JIT alone: `/^\w*\w*!/` has 0 for the first number, and none
   for the second.
 * A confirmed analysis gives a witness with no known number the least one its
   replay fails from, where PHP pays from it at its own default limits.
 * `bin/regex redos` and `bin/regex debug` build the input of such a pattern
   from that number on, where it held 1,000 `-` and cost nothing, up to
   64 KiB: past it, `regex redos` says the length the attack needs and runs
   its default input, and `regex debug` shows none. The attack of the
   playground holds that many too, or is left out where its subject cannot.
 * An attack is proven where PHP pays for it in the search it makes from the
   start of the subject, or from the offset of the call for a pattern tied to
   it by `\G` or the `A` modifier, and past the lengths the pattern counts,
   through its calls too: `/ba{16}|(?<=b)(?:a|a)*c/` and
   `/^(?=.{1,2048}$)https?:\/\/\w*\w*\/$/` are left to the heuristics.
 * A cost is seen to grow past those lengths: on a text twice as long, a
   quadratic attempt takes four times as many steps, and one that reads the
   text once, then stops at a check of its length, twice as many.
   `/^(?=(?:(.))*+)(?=.{1,1000}$)(?:a|[^b])+b/s` is left to the heuristics,
   and `/^\s*\s*(?=\S*$)\w{1,64}@\w{1,64}$/` is `degree 2 (proven)`.
 * A repeat of any character right before `\z` is read in one step, as PCRE2
   runs it: `/^\w*.*\z(?<!a)/s` was `degree 2 (proven)` and is `safe
   (proven)`. A class of every character, `[\s\S]`, is from PCRE2 10.45 of
   the target.
 * `/^(?:(?!a+b)a)+$/` is `degree 2 (proven)`, no longer `degree 2 or more`:
   the bound proven is that degree.
 * What the analysis asks the engine is bounded in captures copied and in
   text read, not in steps alone: `/^(?:a|a)*c/` with a thousand groups
   after it is left to the heuristics rather than run for seconds, and so is
   a pattern whose references name one of hundreds of groups. The
   recursion limit of a replay is lowered for a pattern with many captures,
   from 10,000 to 4,306 for 200 of them, and is 100,000 at most.
 * Where `ini_set()` is disabled, `abstractions` says `witness not run on the
   engine`, and the witness `n not known: PHP was not asked`, unless it costs
   from the first repetitions on.
 * A replay its recursion limit stops says so: `/^(?:a|[^b])+b/`, which PHP
   gives up on at 5,000 `a`, was `Not reproduced (PCRE's optimisations defuse
   it)`. It confirms nothing, since a linear loop goes as deep, and
   `ConfirmationOptions::$recursionLimit` lets it go further, up to
   100,000.
 * A long row of groups read again, `(a)(a)...\g{1}\g{2}...`, is analysed in
   about the time and the memory of the same row without references.
 * A pattern of thousands of lookarounds, `/(?:(?=(?!))){5000}/`, is analysed
   in about half a second, where it took several, and so is one that writes
   tens of wide classes under `u` beside a `\b`.
 * The witness of `/"(?:[^"]|""|\\.)*"/s` holds the second `"` PCRE2 looks
   for, in a doubled quote: `"""` then `\\\` repeated, which PHP gives up on.
   It was `"` then the same, which PCRE2 rejects at once.
 * The cost of an attempt that matches in the end is proven too:
   `~^(.*?) *$~m` was `Potential backtracking (heuristic)`, and is
   `Polynomial backtracking, degree 2 (proven)` on `" " x n . "!"`, which it
   matches after n^2 steps.
 * An ambiguity without an input that drives it no longer hides one that has
   its own: `/<html.*?>.*?<body.*?>/is` was `Potential backtracking
   (heuristic)`, with no attack, and is `Polynomial backtracking, degree 2 or
   more (proven)`. `RedosAnalysis::$isLowerBound`, `lower_bound` in the JSON,
   says that a worse class was neither proven nor ruled out.
 * Two ambiguities on two words, one after the other, multiply their costs:
   `/^a*a*bc*c*$/`, which takes n^3 steps on `"a" x n . "b" . "c" x n . "!"`,
   was `degree 2 (proven)` and is `degree 2 or more (proven)`.
 * So does a loop that gets to a lookahead from each of its steps:
   `/^a*(?=a*a*c)x/`, which takes n^3 steps on `"a" x n . "x"`, was
   `degree 2 (proven)` and is `degree 2 or more (proven)`.
 * A pattern that holds a construct the model does not read, a recursion for
   one, is proven slow where an input slows it before that construct:
   `/\((([^()]*|(?R))*)\)/` was `Potential backtracking (heuristic)`, and is
   `Exponential backtracking (proven)` on `"(" . "!" x n . "()"`. No such
   pattern is proven safe.
 * A backreference to a group that reads eight texts at most, a quote above
   all, is part of the proof: `/^(["'])(.*?)\1.*;$/` is `Polynomial
   backtracking, degree 2 (proven)`, and `/^(["'])(.*)\1$/` is `safe
   (proven)`. Both were `Potential backtracking (heuristic)`.
 * So is a condition on such a group: `/^(\()?(.*?)(?(1)\))(?:::.+)?$/` was
   `Potential backtracking (heuristic)`, and is `Polynomial backtracking,
   degree 2 (proven)`.
 * `\R` is part of the proof, `\r\n` read as one: `/\R{2,}/u` is `safe
   (proven)`, and `/^(?:\R|\n)+$/D` is `Exponential backtracking (proven)`.
   Both were `Potential backtracking (heuristic)`.
 * Two loops that read the same characters are proven linear where the engine
   never reads the second one for two ways out of the first at once:
   `/(.*)'(.*)'(.*)/i` is `safe (proven)`, and was `Potential backtracking
   (heuristic)`.
 * `(?&R)` calls the group named `R`, not the whole pattern:
   `/(?&R)(?(DEFINE)(?<R>a))/` is no longer reported as a recursion PCRE
   stops at its first step.
 * The search of every match is read past the run words, whatever word
   repeats: over what the calls of the loop leave alive at each character,
   in the order PCRE2 tries their paths. `/a(?:b.*c)?/`,
   `/\w+(?:\(.*\))?/` and `/<!--.*?-->|./s` (695, 697 and 337 ms through
   `preg_match_all()` on 16,000 bytes of `ab`, `a(` and `<!--`,
   `pcre.jit=0`), whose calls find no match at some characters of the run
   and go on to the next, and `/[ab](?:aaa|bbb|abab|baba|[ab]+c)?/` (13 ms
   on 2,000 `aab`), whose run goes round several cycles of a loop in turn,
   were proven safe and are reported. A run found through a lookaround or
   an atomic body, as `a1` for `/(?:a(?=1\w*z))?/`, is reported once
   confirmed mode replays it, and leaves the search unread otherwise. So
   does a loop past 1,024 states, or 20,000 steps among them. Where the
   first attempt of a call fails, the replay of short matches follows that
   call to its match. The loop of a lazy `Strings::matchAll()` is read for a
   pattern holding `\K` too: `/a\K(?:a+\d)?/` (2.5 ms on 4,000 `a`,
   `pcre.jit=0`), which was proven safe there without being read, is
   reported once replayed. So is `/\Ga+(?:[ax](?:ax)+c)?|a\K/` through
   `preg_match_all()` (24 ms on 4,000 bytes of `ax`, `pcre.jit=0`), proven
   safe before: past the empty match `\K` leaves, a new call starts one
   character on, where `\G` holds.
 * The characters two branches share are those the target's release reads:
   `/^(?:\w|\x{301})+$/u` is safe on PCRE2 10.42, where `\w` holds no mark,
   and `/^(?:\p{Lu}|(?-i:a))+$/iu` on 10.44, where `\p{Lu}` under `i` holds
   the capitals alone, whichever release runs the analysis.
 * A proven ReDoS names the loop its attack pumps: `$vulnerablePart`, the
   one hotspot and `$culpritNode` are the repeat whose rounds read the pump
   in more than one way, the outermost one, or the first loop of a
   polynomial chain, which the proof now keeps the place of. They came from
   the structural heuristics, which named the first loop of the shape, or
   nothing: on
   `/^\[([^]]+)\]: *(\S+(?: +(?:"(?:[^"]|\\.)*"|'(?:[^']|\\.)*'|\((?:[^()]|\\.)*\)))?)\s*\Z/m`
   the attack `"[\n]:! (" . "\n\\!" x n` pumps `(?:[^()]|\\.)*` at 61-75,
   where `[^"]|\\.` at 31-39 was named; `/^(a+)+$/` names `(a+)+`, not
   `a+`; `/^(crop)(-[\d]{1,3}-[\d]{1,3}(?:-[\d]{1,3}(?:\.\d+)?)?)*$/`,
   where nothing was named, its outer loop. The heuristics run only without
   a proof: a proven verdict carries none of their findings, and its
   `$recommendations` hold one advice, to make that loop possessive or
   atomic, in place of their generic lines.
 * An exponential ambiguity whose pump runs through a lookaround is
   proven where the engine pays its cost: the model, which does not decide
   the lookaround, builds the witness with it taken to hold, and the
   search `preg_match()` runs on that witness in the interpreter must
   grow as an exponential does. Such an ambiguity had no witness, and the
   heuristics decided: `/(?: [[:<:]]{1,2}a)*b/` (78 then 1,278 steps on 4
   then 8 ` a` and a `!`), `/(?:(?=a)+a)*b/`, `/(?:a|a(?!c))*$/` and
   `/(?:(?<=a)a|a)*d/` are critical (proven), their witness replayed in
   confirmed mode, the loop the attack pumps named. Where the engine stays
   flat on the witness, as on `/(?:a(?=b)|a(?=c))*d/` (6 steps whatever
   the run), nothing changes: the ambiguity stays without witness and the
   heuristics decide. Four witnesses are asked at most in one search, and
   a pump through a lookaround inside the body of another stays with the
   heuristics.
 * `RedosAnalysis::isSearchRead()` and `isEveryMatchSearchRead()` say
   whether the analysis read the search of `preg_match()`, and what the
   functions that look for every match add to it: a `null` `$searchCost`, or
   `$everyMatchSearchCost`, says that no quadratic input was found only
   where the method is true. `/(?! +)[^x]/`, quadratic on a run of spaces,
   has a `null` `$searchCost` and a search that was not read. Both are false
   when no attempt is proven linear, the search being looked at only then,
   and `isProvenSafe()` is both of them with no quadratic search, as it was.
   Where `$searchCost` holds a witness the analysis stops there, every
   match paying that cost already: `$everyMatchSearchCost` is `null` and
   `isEveryMatchSearchRead()` true, as for `/a+b/`.
 * A repeat of assertions reads no character. The proof reads a count of
   them as its copies written one after the other, each optional copy one
   more way on at the same place, and a lookaround repeated without bound
   as PCRE2 runs it, at most once past its minimum, `(?=a)+` as
   `(?=a){1,2}`: `/(\b(?=\w){2} +)*a/` and `/([[:<:]]{2} +)*a/`, whose
   lookahead wants a word character where ` +` reads a space, and
   `/(?:\b(?<=\w){2,3})+?/` and `/(?:[[:>:]]{2,3})+?/`, which PCRE2 runs
   through 16,000 bytes in under a millisecond, are safe (proven), where
   they were critical. `/(?:(?=a)+a)*b/` and `/(?:(?=a){2,}a)*b/`, two
   ways through each iteration (94 then 1,534 steps on 4 then 8 `a` and a
   `!`), were safe (proven) and are critical; so are `/(?:(?=a)?a)*b/`,
   `/(?:(?=a){1,2}a)*b/` and `/(?:(?:(?=a)|(?=\w))a)*b/`, which the
   heuristics called safe or low: they read a variable count of
   assertions, or two branches that read nothing, in a loop as ways
   through that nothing around keeps apart. A count of a loop of them,
   `/(?:(?:(?=a)+){2}a)*b/`, stays with the heuristics.
 * The proof reads the lookahead of `[[:<:]]` and `[[:>:]]` as the word
   character it is, `\w` under the options in force, where it read no
   character: `/(?: | )*[[:<:]]/` is exponential (proven), as
   `/(?: | )*\b(?=\w)/` is, where its ambiguity had no witness.
 * The JSON of a `RedosAnalysis` names the engine that ran it `runtime`,
   `{"php": "8.4.26", "pcre": "10.49"}`, keyed as its `target` is. The PHP
   properties keep their names, `$phpVersion` and `$pcreVersion`.
 * `RedosWitness::$call`, a `WitnessCall` (`WithMatches`, `WithoutMatches`),
   is the call of `preg_match()` a witness gives up in, `call` in its JSON
   and in `toArray()`, and `ConfirmationRunner` replays a witness by it.
   The runner replayed every witness with `$matches`: `/(?:|(?:a|a)*$)/`,
   which gives up on `"aa" x n . "!"` only without them, was `replayed`
   true from the analyzer's own replay and false once the same
   `ConfirmationRunner` was passed to `RedosAnalyzer`.
 * A witness of the retry `preg_match()` makes without `$matches` after an
   empty match is asked of that retry when the pattern holds a lookaround:
   the engine runs the attempt pinned and refusing an empty match at its
   start, where the witness stood unasked. `/(?:[^b]|b(?!c)|a)*/` and
   `/(?:\r(?!\n)|a|a)*/`, whose one attempt matches the whole of
   `"b" . "a" x n` (43 then 75 steps on 16 then 32 `a` and a `!`, either
   call), and `/(?:|(?=b)(?:a|a)*$)/`, whose retry stops at the lookahead,
   are no longer exponential (proven). Where the engine matches on every
   suffix the model found, each is tried again followed by what the body of
   a negative lookahead reads: `/(?:[^b]|b(?!c)|a)*$/` stays exponential,
   its witness `"aa" x n . "bc"` (447 then 28,671 steps on 6 then 12 `a`),
   where it gave `"aa" x n . "b"`, on which the engine matches.
 * A lookaround that fails inside a loop that nothing after it can make
   fail only ends the loop earlier, where the success after it holds: a
   character after which a success whatever comes next is reached, past no
   lookaround, or past the one every way on from it crosses, which fails at
   once or lets the success hold, now ends the attempt once read, as such
   a character past no lookaround at all did. `/(?:[^b]|b(?!c)|a)*/`,
   `/(?:\r(?!\n)|a|a)*/`, `/(?:a|a(?!c))*/` (36 then 68 steps on 16 then
   32 `a` and a `!`) and `/(?:[^b]|b(?=a)|a)*/`, which the heuristics gave
   a critical score, are safe (proven), as are `/(?<=\$)(\w+)+/i` and
   `/(?<![a-z-])background-color\s*:\s*[^;]+;?/i`. The same loops before
   an item that fails after the run keep their verdict:
   `/(?:[^b]|b(?=a)|a)*x/` stays exponential (575 then 36,863 steps on 6
   then 12 `a` and a `!`), and `/(?:a|a(?!c))*$/` (319 then 20,479) is left
   to the heuristics. `/\w(?:\w+ |a(?![^b])|c+){2,}(?:b|)/` and
   `/^(?:c.?|\n|[^\n]+(?= ))+/`, whose witness the engine ran through in
   linear time (11, 17 then 29 steps on 6, 12 then 24 `c` for the first),
   are no longer exponential (proven).
 * `preg_match()` returns at the first match of its search, and the retry
   it makes without `$matches` after an empty match follows that match: a
   witness whose attempt, or retry, starts after a character the pattern
   looks behind, through a lookbehind, `\b` or `\B`, holds where the
   attempt at each character before it fails, which the engine is now
   asked. `/(?:|(?<=!)(?:a|a)*$)/`, `/(?:|\B(?:a|a)*$)/` and
   `/(?:\B(?:a|a)*$|b?)/`, which match empty at the start of any subject
   (3 or 4 steps on their witness, whatever n), are no longer exponential
   (proven), nor is `/(?:\B\w+\w+!|.)/`, which matches the first
   character of its witness, polynomial; `/(?<=!)(?:|(?:a|a)*$)/` and
   `/\B(?:|(?:a|a)*$)/`, whose first match is the empty one after the `!`
   or the `0`, stay exponential (258 then 16,386 steps without `$matches`
   on 6 then 12 `a`), and so does `/\B(?:a|a)*$/`, whose attempt at the
   `0` fails.
 * A witness holds the code unit PCRE2 requires last, which it looks for
   before it tries an attempt: after the start of the attempt, where PCRE2
   looks, and followed by a character that makes the attempt fail where
   the code unit would end the match. It held the literal a match may end
   with, or a longer one, and none where the lead held it or where the
   loop reads it: `/^(?:\n|\n)+x+(?>|y)$/` was exponential on
   `"\n\n" x n . "!y"`, `/(?<=!)(?:[^b]|a){1,}b?xy/` on
   `"!" . "aa" x n` and `/(?:.|a){0,}b?x++y?+\Z/s` on `"aa" x n`, which
   PHP rejects at once; they are now exponential on `"\n\n" x n . "!x"`,
   `"!" . "aa" x n . "!y"` and `"aa" x n . "x!"`, which it gives up on from
   9 or 10 pumps. In confirmed mode, a witness replayed with a literal
   written ahead of the attack stops at 64 pumps, where it went on to
   5,000 bytes: past 64 pumps, a cost that grows as the square of the run
   was reported as a replay.
 * `RedosAnalysis::$target` is the `PcreTarget` the verdict was computed
   for: the PHP version, the PCRE2 release and the locale of the analyzer's
   parser. `$pcreVersion` and `$phpVersion` stay the engine that ran the
   analysis, which the target need not be: under one running engine,
   `/^(?:a{,3}b?)+$/` is exponential for PHP 8.4 and linear for PHP 8.2.
   In JSON the analysis carries it as `target`, `{"php": "8.4", "pcre":
   "10.44", "locale": "C"}`, before `runtime`.
 * The paths one attempt tries at once are counted more exactly where they
   meet. Counted stretch by stretch, a loop is entered by the ways of every
   stretch before it, added up whether or not one input brings them
   together: a chain of loops each reached both from the loop before it and
   around that loop doubles the sum at each loop. Past 1,024 that way, the
   attempt is now read whole on one input, its loops included, in the order
   the engine tries its paths and up to a success it stops at: nothing after
   that success is tried, but at the attempt start, where a success that
   reads nothing may be refused. The pattern of semver.org (189 then 717
   steps on sixteen then sixty-four `0a0.` of a prerelease and a `!`) and
   `/^(?:0|[1-9]\d*)(?:\.(?:0|[1-9]\d*)){8}$/`, nine numbers joined by dots,
   are safe (proven), where they got the heuristics' verdict. A bounded
   repeat whose copies read one input in two ways, read as a loop that holds
   more paths at each round, is then read as its copies in a pattern without
   lookaround: two patterns of an Indic shaper, every repeat bounded (67
   and 68 steps on the text of four copies of the repeat, as many on eight),
   are safe (proven) again. In a pattern without lookaround whose every
   repeat is bounded, by 16 at most unless the count is exact, where such a
   repeat read as a loop leaves an ambiguity without witness, the
   attempt is read on the copies alone, in the order the engine tries its
   paths, a success after the repeat was left early cutting every other way
   through them: the third pattern of the shaper (83 steps on the costliest
   subject a search found, as many on sixty-four copies of it) is safe
   (proven). Ten groups `(?:b{0}|)` before an `x` and ten
   after it, then `\ba`, and
   `/^a+a{0,15}b+b{0,15}c+c{0,15}d+d{0,15}e+e{0,15}f/` keep the heuristics'
   verdict, and so does a pattern whose reading takes more than 16,384 steps.
   An exponential or polynomial verdict stands.
 * A loop whose success fails only at the end of the subject is set aside
   when every character that may follow it leads to a sure success: the
   engine reads the loop's last character at the end only, gives it back
   and succeeds before it. `/\A(?:\n|\n)+^/m`, `/\A(?:\n|\n)+(?:^|x)/m`,
   `/\A(?:\n|\n)+(?:^$|[^\n])/mD` and `/\A\n*\n*^/m`, linear on the engine,
   are safe (proven) where they got the heuristics' verdict since `^` under
   m holds after a newline only where something follows, and
   `/\A(?:\n|\n)+(?:^\z|[^\n])/m` stays exponential. A pattern whose
   exponential ambiguity was left without witness for that reason may now
   be proven polynomial: `/^\w+[bj]+(?:c|k)+?\w{0,14}[dl]+\w{0,14}[e]+.{0,2}f+\w{0,6}(?:g|g)+./s`,
   quadratic on the engine, is.
 * The proof of one attempt reads a possessive or atomic repeat of every
   character with no upper bound as PCRE2 runs it, moved to the end of the subject in one step
   and giving nothing back: the loops before it read it at no cost.
   `/\A.+.*+x/s` (0.10 then 0.41 ms on 8,000 then 32,000 `!` and `!x` with
   `pcre.jit=0`), `/(*CRLF)\A.+.*+x/s`, `/\A.+(?>.*)x/s`,
   `/\A(?:a|.*+b)*c/s` and `/\A.+(?!.*+x)y/s` are safe (proven) where they
   were polynomial, and so are `/\A.+[\s\S]*+x/` and `/\A.+[\x00-\xff]*+x/`
   for PCRE2 10.45 and later, which compiles such a class to the dot under
   s; `/\A[ab]+[ab]+(?:b+!|.*+)x/s` is cubic on `b`, its witness, no longer
   on `a`. The dot without s, `\N`, `[\s\S]` under u and a group around
   the dot are read one character at a time, and keep their degree:
   `/\A.+.*+x/` is quadratic (2.7 then 43 ms on 2,000 then 8,000), and so
   is a class of every character for PCRE2 10.44 and earlier
   (`/\A.+[\s\S]*+x/`, 1.1 then 18 ms), and the dot under s and `\p{Any}`
   for 10.33 and earlier, whose JIT reads them one character at a time. A
   bounded repeat keeps the verdict it had. The search cost follows the
   same releases: `/a[\s\S]*+x/`, proven safe for every target, is a
   quadratic search for PCRE2 10.44 (1.2 then 18 ms on 2,000 then 8,000
   `a` and an `x` with `pcre.jit=0`), and `/a.*+x/s` for 10.33 and earlier
   (0.68 then 10.7 ms with the JIT of PHP 7.4.5).
 * The search cost ties a leading repeat of every character to the search
   start on the releases that compile it to PCRE2's any-character item,
   which it anchors: the dot under s on every release, `\p{Any}` from
   10.33, a class of every character from 10.45. Before, PCRE2 reads it one
   character at a time and tries the search at every position:
   `/[\s\S]*x!\d/`, safe (proven) for every target, takes 36 then 575 ms
   on 1,000 then 4,000 `x!` on PCRE2 10.44 with `pcre.jit=0`, and is a
   quadratic search for 10.44 and earlier, as `/\p{Any}*x!\d/` is for
   10.32 (16 then 266 ms). Some runs of every character are that item on
   no release, and were read anchored, or moved in one step, on every one:
   a property alone other than `\p{Any}` (`\P{Cs}*`), a class holding one
   without u (`[\p{L}\P{L}]*`, `[\x00-\xff\p{L}]*`), a class holding
   `\d`, `\s`, `\w` or a POSIX class other than `[:ascii:]` and
   `[:blank:]` under `(*UCP)` (`[\s\S]*`, 39 then 630 ms on PCRE2 10.49),
   a negated class under u other than `[^\P{Any}]` (`[^\p{Cs}]*`), and,
   under u and i, a class whose ranges leave out a character that no other
   case of theirs fills, though a property beside them matches it
   (`[\x{0}-\x{4DFF}\x{4E01}-\x{10FFFF}\p{L}]*`, 7 then 114 ms on 500 then
   2,000 `x!` on PCRE2 10.49; ranges that leave out U+0100 and hold U+0101
   are that item). Their searches are quadratic, and the loop before a
   possessive repeat of them gives back one character at a time:
   `/\A.+\P{Cs}*+x/` is quadratic (0.68 then 11 ms on 1,000 then 4,000 `!`
   and `!x`).
 * A repeat of a refused property before another refused property of its
   kind is read as the PCRE2 release judged compares them: up to 10.49 two
   that differ are apart and the repeat is possessive, `/\P{L}+\P{N}/u`
   finding nothing in `!!`; from 10.50 they share a character and the
   repeat gives back, as `/\P{Lu}+\P{Ll}/u` does on `a1`. The release is
   the target's, or the running one's.
 * A repeat of one character PCRE2 makes possessive before an atomic
   group, or a bounded possessive repeat of a group, whose body may match
   nothing, as if the group could not be skipped, is read possessive: it
   never gives back what the pattern after the group needs. `/a*(?:b)?+a/`
   was safe (proven), while its search is quadratic (16, 64 then 257 ms on
   8,000, 16,000 then 32,000 `a` and a `!` without the JIT); its search cost
   is reported, and confirmed mode replays it as `/(?:a)*+(?:b)?+a/`.
   `/^(?:\n|\n)+\n*(?:y)?+[\s\S]/` and `/^(?:\n|\n)+\n*(?>(?:y|z)*)[\s\S]/`,
   which PHP gives up on with 26 newlines though both match them without
   auto-possession, were safe (proven) and are exponential. Each repeat is
   compared with what follows it as PCRE2 compares it, in each copy of a
   repeated group, a class or a type beside another, and the pairs PCRE2's
   tables name apart though they share a character, as `\h` and `\S`, or
   `\p{Pc}` and `\w` under `/u`; the comparisons are counted as PCRE2 counts
   them, the 1,000th leaving its repeat as written. `/\d*(?:\s)?+\d/`,
   `/a*(?:(?:b)?+)a/` and `/\p{Pc}+\w/u` were safe (proven), and their
   searches are quadratic (16, 54 then 224 ms on 4,000, 8,000 then 16,000
   `_` and a `!` for the last); `/^(?:1|1)+\d*(?:\s)?+\d/` is exponential. A
   repeat PCRE2 makes possessive so while it runs lazy, or in one copy and
   not in another, or by a comparison the analysis does not read, is outside
   the model, and so is a pattern whose comparisons read more than 50,000
   items: `/\h+?\S/`, which finds nothing in `"\xA0\xA0"`, keeps the
   heuristics' verdict.
 * A repeat before a group, a condition, a definition or a script run
   allowed no round is read as PCRE2 leaves it, as written, and so is one
   of a class that holds one character twice, which PCRE2 keeps as a class:
   `/^(?:a+(?1){0}(?:c)?+a)+$|(b)/` and `/^(?:[aa]+(?:\h)?+a)+$/`, which PHP
   gives up on with 27 `a` and a `!`, were `safe (proven)` and are
   exponential. So is `/^(?:bba|bba)+(?:ba?)(?:ba?)(?:c)?+a/`, on 18 `bba`:
   two groups written alike are no copies of each other where PCRE2 makes
   the repeat of one alone possessive.
 * A class of a letter and its other case, `[aA]`, is the one character
   PCRE2 makes of it: `/^(?:[aA]+(?:\h)?+a)+$/`, which takes 4 steps
   whatever the length, was `Exponential backtracking (proven)` and is
   `safe (proven)`.
 * A possessive run whose bound is read as unbounded, alone or in an atomic
   group, is kept with every way through it: read as the longest run, it
   left nothing to what follows, where the engine stops at the bound.
   `/x.{0,20}+\b(?:a|a)+$/` and `/x(?>.{0,20})\b(?:a|a)+$/` were safe
   (proven), while PHP exhausts its backtrack limit on an `x`, twenty `!`,
   thirty `a` and a `!`; they are exponential.
 * An atomic group whose first alternative is a repeat allowed no round is
   read as that alternative: it always matches, and the group never tries
   the others. `(?>[^x]*|y)` is read as `(?>[^x]*)`, where the body was kept
   with every way through it and no success was taken as sure after it:
   `/^(?:a|a)+(?>[^x]*|y)(?:x|\z)/` is safe (proven) and
   `/^(?:a+)+(?>.*|y)\b/` exponential, where both got the heuristics'
   verdict. Patterns proven exponential or polynomial only through the
   other alternatives may be proven linear or of a lower degree, as the
   engine runs them: `/^(?>.*|x)(?:a|a)*?$/i` is linear.
 * An ambiguity left without witness where a bounded repeat past the cutoff
   was read as unbounded is looked for again with the bounded repeats
   written out as their copies, up to 64: read as a loop, such a repeat
   accepts whatever follows. `/^(?:a|a)+[^x]{0,20}(?:x|\z)/`, which PHP
   fails on with 20 `a` and 30 `b`, is exponential (proven) and
   `/^a*a*[^x]{0,20}(?:x|\z)/` quadratic, where both got the heuristics'
   verdict.
 * `RedosOptions` says how a pattern is analysed, in one object: `$mode`,
   `$threshold` (the severity a verdict is replayed from in confirmed mode),
   `$confirmation` (the limits of the replay) and the budget of the proof.
   `RedosAnalyzer::analyze($regex, ?RedosOptions $options = null)` takes it
   where it took a threshold, a mode and the confirmation options; the
   constructor of the analyzer takes no threshold, and its `$options` are
   those of every call that names none.
 * `RedosAnalysis::isProvenSafe()` holds for a proven linear attempt whose
   search has no quadratic witness, and `hasQuadraticSearch()` says whether
   `$searchCost` or `$everyMatchSearchCost` holds one. `/\s*$/`, whose search
   takes 2 s on 20,000 spaces and `!` with `pcre.jit=0`, keeps the severity
   and the headline of its linear attempt, `safe (proven)`, and is no longer
   proven safe. Nor is a pattern whose search of every match has a witness
   the model does not read exactly, through a lookaround, an atomic body or
   a bounded repeat it reads as unbounded, that no replay confirms: that
   search goes unread, `$abstractions` lists
   `search of every match not read exactly`, and the verdict of the attempt
   stands. `/(?<=a)a(?:a+\d)?/`, `/(?<=a)aaa(?:a+\d)?/` and
   `/a(?>a+\d|a{1,20})?/` (65, 22 and 3.1 ms through `preg_match_all()` on
   16,000 `a`, `pcre.jit=0`) were proven safe in theoretical mode; so are no
   longer linear patterns such as `/(?<=a{5})a(?:a+\d)?|a+/`, in either
   mode. The search of `preg_match()` goes unread the same way, and
   `$abstractions` then lists `unanchored search not read exactly`: where
   the model finds no witness for a pattern holding such a shape, it reads
   that search again with each lookaround's body in place, no success
   counted behind a lookaround nor through such an atomic body, and one
   round of such a repeat each time a run enters it; so does a search the
   model meets its limits on, or whose proof fails inside the library. The
   run words tried go on to the words a loop gives past its first eight:
   `/a|b|c|d|e|f|g|h|[a-p]+q/` (18 ms on 8,000 `i`, `pcre.jit=0`) was
   proven safe and is reported. They go on to the word an attempt reads
   from where it starts into a loop: `/a0[^x]++./` and `/foo\w+\d/` (32
   and 970 ms on 8,000 `a0` and `foo`, `pcre.jit=0`), and the search of
   every match of `/a0(?:[^x]+y)?/`, were proven safe and are reported.
   They go on to the words that alternate the classes a step of a loop
   reads, in one round and in two: `/aa|bb|[ab]+c/` and `/aa|(?:[ab]a)+c/`
   (18 and 152 ms on 4,000 `ab` and `ba`, `pcre.jit=0`) were proven safe
   and are reported. Where no word tried is a witness, the runs are read
   over the attempts alive at each character, whatever their word: a run
   that goes round several cycles of a loop in turn, or that lies past the
   48 words tried of each kind. `/aaa|bbb|abab|baba|[ab]+c/`,
   `/axz|byz|(?:[ab][xy]z)+!/` and `/aa|bcbc|(?:a|bc)+d/` (19, 82 and
   108 ms on 2,800 `aab`, 2,800 `ayz` and 1,400 `abc`, `pcre.jit=0`) were
   proven safe and are reported; forty-eight loops of one letter before
   `y[^!]+z` went unread and are reported too. The breaker of such a run is
   read over every way on from the attempts it leaves alive, and a run no
   breaker ends costs nothing. The reading stops at 256 sets of attempts,
   20,000 states among them and 512 ways on for a breaker, past which the
   search goes unread, as beside `e[ef]{9}g`. An attempt of the search of
   every match that went through an atomic body kept with every way through
   it, then matched or read on, proves nothing where no witness is
   confirmed, as the engine keeps the first way through:
   `/a++(?>[^b]++\w)?/`, whose every match is one `a` found once the rest
   of a run of `ac` is read (2.1 then 32 ms through `preg_match_all()` on
   2,000 then 8,000 `ac`, `pcre.jit=0`), was proven safe, and its search of
   every match goes unread in theoretical mode, as does that of the linear
   `/a++(?>bc|bd)?/` in both. Read again in place, a lookaround's `\B`
   looks at the character before each attempt: `/(?=\Ba*!)\w/` (16 ms on
   8,000 `a`) was proven safe.
   `/(?! +)[^x]/`, `/(?i:a)*+x!\d/` and
   `/(?:a{1,300}b)*!/` (16, 32 and 162 ms on 8,000 spaces, 2,000 `a` and
   `x!`, and 4,000 `ab` and `a!`, `pcre.jit=0`) were proven safe; so are no
   longer linear patterns such as `/(?=a+)/` and `/a+(?=a|$)/`. The search
   of every match goes unread where an attempt went round a repeat above 64
   and no witness is found, and where the model meets its limits:
   `/a(?:a+\d|a{1,100})?/` (2.5 ms through `preg_match_all()` on 32,000
   `a`, `pcre.jit=0`) was proven safe. So does the search of a lazy
   `Strings::matchAll()` with no witness behind a lookaround, whose short
   matches it does not read: `/(?=a)a(?:a+\d)?/A` (67 ms on 16,000 `a`)
   was proven safe for that loop.
 * The confirmed mode counts the reads of a possessive or atomic run where
   the pattern's delimiter is `?`, `:` or `)`, or where `\Q` quotes the
   repeated character: the replay moves such a pattern to a delimiter its
   body does not hold, and puts a quoted character's group outside the
   quote, `\Q\E(?:\Qa\E)\E++`. `?a++b?`, `:a++b:` and `/\Qa\E++b/`
   are replayed (`replayed: true`), where they stayed unconfirmed.
 * `RedosAnalysis::$everyMatchSearchCost` also holds the cost of short
   matches. When each call of the loop of every match ends on a short match
   that is not empty, found after the paths its attempt tries first read to
   the end of the run, the loop pays the run at each match: `/a(?:a+\d)?/`,
   `/a*b|a/` and `/a\K(?:a+\d)?/` take 63 to 64 ms through `preg_match_all()`
   on 16,000 `a` with `pcre.jit=0`, 43 to 65 ms with `pcre.jit=1`, and
   0.01 ms through `preg_match()`. `RedosSearchCost::$cause` says so,
   and confirmed mode replays the attempt pinned inside the run.
 * The cost of short matches reads three more shapes, each measured through
   `preg_match_all()` on 16,000 `a` with `pcre.jit=0`. A match of up to 64
   run words, where it stopped at four: `/a{5}(?:a+\d)?/` (12.4 ms). The
   last success an attempt meets in the order PCRE2 tries its paths, where
   it took the first and gave up when a path tried before it matched
   later: `/a(?:a+\d|a{20})?/` settles on twenty-one characters, its
   `a{20}` tried after `a+\d` and before the group is left out (3.0 ms). A
   first call whose first attempt fails inside the run, the search going on
   at the next character: `/\Ba(?:a+\d)?/` (62 ms), not under the `A`
   modifier nor `\G`, which tie the call to its start. Confirmed mode
   replays each, a match now short within 64 run words of the pinned
   attempt.
 * The cost of short matches reads a short match a bounded repeat above 16
   ends, with that repeat written out as its copies, up to 64:
   `/a(?:a+\d|a{1,20})?/` settles on twenty-one characters (3.1 ms on
   16,000 `a`, `pcre.jit=0`).
 * The cost of short matches reads a short match behind a lookaround,
   whose condition the model does not keep, with each lookaround taken to
   hold, and reports it in confirmed mode once the replay confirms it:
   `/(?<=a)a(?:a+\d)?/` (65 ms on 16,000 `a`, `pcre.jit=0`).
   `/(?<=a{5})a(?:a+\d)?|a+/`, whose attempts pinned inside the run each
   match short, is not reported, its first call reading the whole run with
   `a+`. The retry after an empty match behind a lookaround is read the
   same way, before the short matches: `/(?<=a)(?:a+\d)?/` (133 ms on
   16,000 `a`, `pcre.jit=0`).
 * Confirmed mode follows the loop of every match from the subject's start
   before it confirms a witness the model does not read exactly, through a
   lookaround or an atomic body: the attempts it pins inside the run may be
   ones the loop never makes. `/(?<!a)a+|a*b|a/` and `/(?<!a)a+|(?:a+\d)?/`,
   whose first call matches the whole run behind the lookbehind, are no
   longer reported, at `preg_match_all()` nor at a lazy
   `Strings::matchAll()`. The replay then pins two of the calls the loop
   makes, 64 run words apart or more at the same place in a run word, where
   it pinned the attempts 64 and 128 run words in: the calls of
   `/(?<=a)aaa(?:a+\d)?/`, every three characters from the second, and of
   `/a(?>a+\d|a{1,20})?/`, every 21, passed over them, and both are now
   reported (22 and 3.1 ms through `preg_match_all()` on 16,000 `a`,
   `pcre.jit=0`).
 * The cost of short matches is also read for a loop that looks for every
   match with `preg_match()` itself, called again where each match ended
   and one byte on after an empty one, with no retry there, as the
   generator nette/utils' `Strings::matchAll()` returns under `lazy` does:
   a call may then end on an empty match, once its attempt has read to the
   end of the run. `/(?:a+\d)?/` costs that loop 1.2, 3.7 and 13 ms on
   2,000, 4,000 and 8,000 `a` with `pcre.jit=1`; `/(?:a+\d)??/`, which
   costs `preg_match_all()` its retries, costs it 0.5, 1.1 and 2.1 ms.
   Confirmed mode replays the attempt pinned inside the run and the calls
   the loop makes after it, past one run word: on a run of `ab`,
   `/b(?:ab)*|(?:(?:ab)+\d)?/` reads the run before each empty match on an
   `a`, but the call one byte on matches from the `b` to the end of the
   run. The linter and the PHPStan extension ask for it at the calls that
   run such a loop; `RedosAnalyzer::analyze()` keeps the cost of the
   functions that look for every match.
 * The search of every match reads three shapes it proved safe though
   quadratic, each measured with `pcre.jit=0`. A call past the first, which
   starts where `^` without `m` and `\A` fail, `^` under `m` holds after a
   newline alone and `\b` at the edge of a word, is read as a search of its
   own, its witness led by the character it starts after:
   `/^\s*|\s+$/` through `preg_replace()` (1,320 ms on 16,000 spaces between
   two `x`), `/^\s*|\s*$/`, `/a*\A/`, `/\s*^/m` and `/b*\b/` are reported
   with `$cause` `UnanchoredSearch` and the message `Quadratic search past
   the first match`. The retry after an empty match that reads the run,
   then matches short, is read as short matches: `/a+b|a??/` (127 ms
   through `preg_match_all()` on 16,000 `a`), `/|a+b|a/` and
   `/a+b|(?:)|aa/`; confirmed mode replays that retry too. What a
   lookaround's body reads at each call is read, with each body in place,
   where the search of every match gives no witness otherwise: such a
   witness stands on the replay alone, so `/\G(?!a+b)a/` (63 ms),
   `/(?=a+)a/A` and `/|(?!a*b)/` are reported in confirmed mode and no
   longer proven safe in theoretical mode. Linear patterns pay for it:
   `/(?! +)[^x]/A`, whose lookahead ends each call on a run of spaces, is
   no longer proven safe either. `/(?:a+\d)?|a/` is now reported for the
   functions that look for every match, as for a lazy
   `Strings::matchAll()`.
 * `RedosAnalyzer::analyzeFromOffset()` (internal) reads the search of
   `preg_match()` given an offset past the subject's start, as a loop that
   walks the subject through that argument runs it: the search from there,
   after one character of each kind, whatever the search from the start
   finds. Its cost is `$everyMatchSearchCost`, `$cause` `UnanchoredSearch`,
   the witness led by that character: `/^\s*|\s+$/` from offset 1 takes 21
   then 332 ms on 2,000 then 8,000 spaces with `pcre.jit=0`, `/a*\A/`,
   `/b*\b/` and `/\s*^/m` as much. `SearchCostReplayer::replaysLaterCall()`
   takes the offset to replay that one call. With `$everyMatch`, it reads
   the loop of `preg_match_all()` given such an offset: its first call so,
   then the retry after an empty match and the short matches from there,
   as `findEveryMatch()` reads them from the start; `/\G\B(?:a+\d)?/`,
   which ends at once from the start, takes 35 ms on 8,000 `a` after a `b`
   from offset 1, with `pcre.jit=0`. A pattern that reads nothing before
   an attempt's start, no `^`, `\A`, `\b`, `\B` nor lookbehind, runs that
   loop from the offset as from the start: `/(?:a+\d)?/`, whose loop from
   offset 1 was proven safe, is reported with the cost of the loop from
   the start, its witness led by a character the offset is past. What a
   lookaround's body reads at each call from the offset is read with each
   body in place, its witness standing on the replay alone:
   `/\G(?!\A)(?!a+b)a/`, which fails at once from the start and was proven
   safe from offset 1 (1.1 then 16 ms on 2,000 then 8,000 `a` after a `!`,
   with `pcre.jit=0`), goes unread in theoretical mode and is reported in
   confirmed mode. `callsFromTheStart()` takes the offset the loop starts
   at.
 * A call past the first is read exactly where the first call matches a
   word of one character to eight, every way it may succeed ending after
   that word: the next call starts there, and the witness leads with the
   word. `/^.|\s+$/s`, which went unread in theoretical mode, is reported
   through `preg_match_all()` (21 then 334 ms on `"!"`, 2,000 then 8,000
   spaces and `"!"`, with `pcre.jit=0`), and so are `/^..|\s+$/s`,
   `/\A.|\s+$/s` and `/^.|\s+$/su`. Where the first call may end on
   matches of more than one length, as with `/^.{2,3}|\s+$/s`, or where the
   pattern holds `\K`, after which that match may be empty, the search of
   every match still goes unread, never proven safe.
 * The search cost lets the attempts after the run match: the search tries
   those the breaker starts, and the one at the subject's end, once every
   attempt of the run has read to its end and failed. `/\s*$/` (131, 521
   then 2,093 ms on 5,000, 10,000 then 20,000 spaces and `!`),
   `/(?:a+\d)?$/` (1.1, 4.1, 15.8 then 62 ms on 2,000 to 16,000 `a`),
   `/(?:a\n)*(?:a{2}|b|\z)/m` (20, 79 then 321 ms on `a\n` 1,000, 2,000
   then 4,000 times and `!`), `/(?:\w+\.)?x/` (1.2, 4.8 then 19 ms on
   2,000, 4,000 then 8,000 `0` and `x`) and `/(.*)(?:ab)+|b/` (177, 728
   then 2,856 ms on 5,000, 10,000 then 20,000 `!` and `b`), with
   `pcre.jit=0`, were proven safe with no search cost, and are reported,
   though `preg_match()` returns 1 on the attack. The breaker of
   `/a+b|b$/` is `"!b"`, no longer `"!b!"`. The replay of confirmed mode
   accepts a match that starts in the breaker or at the subject's end, but
   in a pattern holding `\K`.
 * An atomic group whose branches each hold one run of one character set,
   or one character, with nothing but `\K` around it, and start with
   characters no other branch starts with, is read as those runs, each an
   atomic group of its own: `(?>a+\K)` as `(?>a+)\K`, `(?>a+|c)` as
   `(?:(?>a+)|c)`. It is no longer listed among the abstractions, and the
   theoretical mode reports the search cost of `/(*NOTEMPTY)(?>a+\K)/`,
   `/(*NOTEMPTY)(?>(?>a+)\K)/`, `/(*NOTEMPTY)(?>a+\K|b)/` and `/(?>a+|c)b/`
   (1.1, 4.1 then 16 ms on 2,000, 4,000 then 8,000 `a` with `pcre.jit=0`),
   which confirmed mode alone reported. `/^(?:a|a)+(?>a+|b)a/` is proven
   exponential. A body whose branches may start alike, as `(?>a+|ab)`,
   is kept with every way through it as before.
 * The heuristics read a byte under `(*UCP)` without u as the target's
   PCRE2 does: a Latin-1 letter meets its other case from 10.35 only, and
   before it has the tables' case, none above ASCII under C.
   `/(*UCP)^((?:\xE9|\xC9)+)\1$/i`, which PCRE2 10.34 reads in 20 and 28
   steps on 8 and 12 `\xE9` then `!`, is medium for PHP 7.4 with PCRE2
   10.34, where it was critical, and stays critical from 10.35.
 * The heuristics and the proof read a byte under `(*UCP)` without u as
   the target's PCRE2 does: a Latin-1 letter meets its other case from
   10.35 only, and before it has the tables' case, none above ASCII under
   C. `/(*UCP)^((?:\xE9|\xC9)+)\1$/i`, which PCRE2 10.34 reads in 20 and
   28 steps on 8 and 12 `\xE9` then `!`, is medium for PHP 7.4 with PCRE2
   10.34, where it was critical, and stays critical from 10.35;
   `/(*UCP)^(?:\xE9|\xC9)+x/i`, which 10.34 runs on 30 `\xE9` and `!`
   within the backtrack limit, is safe (proven) for that target, where it
   was critical (proven). The last code unit PCRE2 requires, which the
   search cost reads, takes the tables' case there too.
 * Where the tables give the case, PCRE2 looks for the byte 0xFF it
   requires last in its own case, whatever other case they give it: under
   `ru_RU.KOI8-R`, which pairs it with 0xDF, `/a+\xff/i` and `/a[\xff\xdf]/`
   find no match in `a\xdf`, with and without the JIT, in PCRE2 10.49,
   where `(*NO_START_OPT)` finds it; `fr_FR.ISO8859-15` pairs it with 0xBE
   alike. The search cost of `/\xdf+!\xff/i` under that locale was a run of
   `\xdf` with no breaker, on which the engine tries no attempt; its
   breaker now holds `\xff`, and confirmed mode replays it
   (`replayed: true`).
 * The search cost reads the first code unit PCRE2's compiler sets as it
   reads the last one it requires: the interpreter starts an attempt only
   where the subject holds it, in the one case it looks for, the attempt
   the `A` modifier pins included. Under `ru_RU.KOI8-R`, `/\xff+!/i` and
   `/[\xff\xdf]+!/` were reported with a run of `\xdf`, on which
   `pcre.jit=0` starts no attempt (0.0 ms on 20,000 of them, where the JIT
   finds a match in `\xdf!` that the interpreter misses), and confirmed
   mode said `replayed: false`. The run is now `\xff`, which both try (9,
   34 then 133 ms on 5,000, 10,000 then 20,000 with `pcre.jit=0`), and
   confirmed mode replays it; so are the short matches of
   `/\xff(?:\xff+\d)?/i` through `preg_match_all()`. A run word at whose
   first character no attempt starts is passed over, and `(*NO_START_OPT)`
   keeps the run as it was.
 * No search cost is reported through a possessive bounded repeat the
   proof reads as unbounded, one whose maximum is above the cutoff: the
   model leaves such a run only before a character it does not read, where
   the engine also leaves it at its bound, and may match from there.
   `/a+\d|a{1,300}+aa*/`, `/a+\d|(?>a{1,300})aa*/` and
   `/(?:a+\d|a{1,17}+aa*)?/` were reported quadratic, the first two
   replayed on the 256 run words of the replay, though each matches a run
   of 302 `a` or more at once (0.02 ms on 16,000 through
   `preg_match_all()`). A witness that holds no character of such a
   repeat, as the one of `/a+b|c{1,300}+d/`, stays.
 * In confirmed mode a witness the model does not read exactly, through a
   lookaround or an atomic body it keeps whole and that reads one of the
   witness's characters, is replayed only where the
   pattern counts within the reach of the replay: 64, a quarter of the 256
   run words it counts on. A repeat that counts past it (`a{200}`, the
   counts of nested repeats multiplied), a lookaround that must read more
   than 64 characters and one that goes round a loop of several characters
   tell the two attempts the replay pins from those of a longer run.
   `/a+\d|(?=a{300})a+/`, `/(?:a+\d|(?=a{200})a+)?/`,
   `/a(?:a+\d|(?<=a{200})a*)?/` and `/a(?:a+\d|(?=(?:a{5})*\z)a*)?/` were
   reported with `replayed: true`, though each function is linear on a
   longer run: one to 200 matches in 16,000 `a`, in 0.02 to 1.5 ms. They
   are no longer reported; `/[a-z]+(?=\d{64})/` and `/[a-z]+(?=\d*x)/`
   still are, and `/[a-z]+(?=\d{65})/`, one count past that reach, is not.
   A lookbehind that may read 64 characters or more is out of that reach
   too: it reaches the subject's start from the attempt the replay pins 64
   run words into a run of one character. `/(?<=^a{64})a*b|x/` and
   `/(?<!a{64}a|b)a*b|x/`, whose attempts read the run within 65
   characters of the start alone, were reported with `replayed: true`,
   though `preg_match()` takes 0.7 and 1.8 ms on 16,000 `a`, four times
   that on 64,000; they are no longer reported, nor are their costs of
   every match.
 * The cost of the retry after an empty match is no longer reported where
   the loop never reaches the run. Under the `A` modifier, and behind
   `\G`, a call tries the offset it is given alone, and the loop ends where
   the first one fails: `/\B(?:a+\d)?/A` and `/\G\B(?:a+\d)?/` were
   reported with the witness `"0" . "a" x n` (`replayed: true`), in which
   `preg_match_all()` finds no match, `\B` failing before the `0` that
   starts the subject. The witness of a pattern tied so must start with an
   empty match where the subject starts, as the one of `/(?:\Ba+\d)?/A`
   does; `/\B(?:a+\d)?/`, whose search goes on, keeps its cost.
 * Without u, under another locale's tables, the proof reads a byte whose
   case the engine's paths read apart as any character, listed in
   `abstractions`, and the heuristics read what either path takes: a
   class of a byte and its other case, which PCRE2 reads as the byte,
   caseless, is not known where the interpreter reads the case of the
   byte otherwise. Under `el_GR.ISO8859-7` `/^(?:\xF2|\xD3)+$/i`, whose
   final sigma the JIT alone matches on `\xD3`, and under macOS's
   `tr_TR.ISO8859-9` `/^(?:\xFD|I)+$/i` and `/^(?:[Ii]|\xDD)+$/`, which
   exhaust the backtrack limit on 20 units and `!` on the JIT or the
   interpreter, are critical, where they were safe (proven).
 * Under u, the proof reads an ASCII letter written alone, `i`, `\x69`,
   `[i]`, `[i-i]` or `[^i]`, with the case the tables of the target's
   locale give it, as PCRE2 compares it, where it read Unicode's: a class
   of several characters still reads Unicode's cases. Under glibc's tr_TR.UTF-8,
   whose tables give `i` and `I` no other case and where `/^I$/iu` does
   not match `i`, `/(?:i|I)+$/iu` and `/(?:i+I)+$/iu`, which were
   critical, and `/i+I+$/iu`, which was medium, are safe (proven), and
   `/(?:[^i]+I)+$/iu`, whose class takes `I` there, is critical, where it
   was safe (proven): one attempt takes 19, 35 then 67 steps on 8, 16
   then 32 `i` and `!` for `/(?:i|I)+$/iu` (1,023 then 262,143 on 8 then
   16 under C), and 89 then 4,181 on 8 then 16 `I` and `!` for
   `/(?:[^i]+I)+$/iu` (2 under C). `k` and `s`, which Unicode pairs with
   the Kelvin sign and the long s, keep both cases. Nothing changes under
   C.
 * Under u, the heuristics read a member of a class of several
   characters, `[ij]`, `[ii]` or `[i-j]`, with Unicode's cases, as PCRE2
   does, where they read the tables of the target's locale, and `k` and
   `s` written alone with Unicode's too, the Kelvin sign and the long s
   among them; a letter written alone, `[i-i]` included, keeps the case
   the tables give it. Under glibc's tr_TR.UTF-8, whose tables give `i`
   and `I` no other case, `/^(x)(?:[ij]|I)+\1$/iu`, on which one attempt
   takes 1,024 steps on `x`, 8 `I` and `!`, and more than ten times as
   many on 16, was safe and is critical, and `/^(x)[ij]+I+\1$/iu` and
   `/^(x)i+[IJ]+\1$/iu`, which take 32, 124 then 500 and 38, 138 then 530
   steps on 8, 16 then 32 letters, were safe and are medium. Nothing
   changes under C.
 * One attempt is safe (proven) only when it tries 1,024 paths at once at
   most, every path counted along the whole attempt: each epsilon route,
   where a list of states held each one twice at most; each route that
   dies at a check, as `\b` between two word characters, which the engine
   walks as it walks one that goes on; each way one input is read,
   multiplied across the loops and lookarounds of the attempt rather than
   counted stretch by stretch; the paths that leave a loop at different
   times and meet at one position, or enter one at different times and go
   on in it together; the loops read side by side; and a lookaround's body,
   once for each path through its mark. Thirteen groups `(?:b{0}|)` after
   `^…a+` before a dot (2,097,153 steps on one `a` and a newline), ten
   before an `x` and ten after it, then `\ba` (1,048,577 steps on `xa`,
   with no loop at all), ten copies `(?:a|[a])` before `x+` and ten groups
   after it (1,048,577 steps on ten `a`, an `x` and a newline),
   `/^a+a{0,15}b+b{0,15}c+c{0,15}d+d{0,15}e+e{0,15}f/` (9,437,177 steps on
   sixteen of each letter and a newline), and forty alternatives `a+` each
   followed by five groups (1,280,001 steps on a thousand `a`) were safe
   (proven), and get the heuristics' verdict. An exponential or polynomial
   verdict stands.
 * Counting those paths on one input reads each set of states once, however
   many steps meet it again, and keeps what a step tries by the classes
   that lead to it rather than class by class. The verdicts are the same,
   and the analysis takes about a third of the instructions it took on
   twenty-six loops each followed by `.{0,15}` (1.61 billion, now 491
   million), and on groups `(?:b{0}|)` and `(?:b{0}|\K)` around loops and in
   lookaheads, which run it out of budget (2.40 billion, now 723 million).
 * Under `m`, `^` holds after a newline only where a character follows,
   never at the end of the subject: `preg_match()` gives 0 for `/\n^/m` on
   `"a\n"`. The model counted a success there, and proved linear a loop
   that fails every way through it: `/\A(?:\n|\n)+(?:^\z|[^\n])/m` and
   `/(?:\n|\n)+?(?:^\z|.)/mu` are exponential, no longer safe (proven),
   and PHP exhausts its backtrack limit on 18 newlines without the JIT, 20
   with it. A loop whose `^` holds only once it gives a newline back, as
   in `/\A(?:\n|\n)+^/m`, is linear, and so is `/^(?:a|a)+./m`: both are
   safe (proven).
 * A loop is no longer set aside on a success the analysis widens. A
   bounded repeat read as unbounded, and an atomic body kept with every way
   through it, made the continuation after an ambiguous loop look sure to
   succeed where the engine fails: `/^(?:a|a)+[^x]{0,20}(?:x|\z)/` was safe
   (proven) while PHP exhausts its backtrack limit on 20 `a` and 30 `b`, and
   so were `/^(?:a|a)+(?:[^x]|[^x]){0,3}(?:x|\z)/`, `/^(?:a+)+(?>.*|y)\b/`
   and `/^a*a*[^x]{0,20}(?:x|\z)/`, quadratic. A success now sets a loop
   aside only on a path that takes one round at most of such a repeat and
   goes through no such body: `/^(?:a|a)+[^x]*(?:x|\z)/`,
   `/^(?:a|a)+.{0,20}/` and `/^(?:a|a)+(?>[^x]*)(?:x|\z)/` stay safe
   (proven).
 * A success behind an atomic group or a possessive repeat the engine can
   fail neither in nor after sets a loop aside: one way through the body
   reads nothing and asks nothing, and after every way out of it the
   pattern succeeds without reading. `/^(?:a|a)+(?>y|)/`,
   `/^(?:a|a)+(?:bc)*+y?/` and `/^a+a+(?>b*b?)(?:x|)/`, left to the
   heuristics since no success was read through such a body, are safe
   (proven); `/^(?:a|a)+(?>y|)$/`, `/^(?:a|a)+(?>bc|b)/` and
   `/(*NOTEMPTY)^(?:a|a)+(?>y|)\K/` stay exponential. A loop is also set
   aside where only the end of the subject right after it fails, on the
   paths the analysis reads as the engine does: `/^(?:a|a)+[^x]{0,20}./s`
   is safe (proven), as `/^(?:a|a)+[^x]*./s` was.
 * `RedosAnalysis::$everyMatchSearchCost`, and `every_match_search_cost` in
   its JSON: the search cost of the functions that look for every match.
   After an empty match PHP tries the same offset again with
   `PCRE2_NOTEMPTY_ATSTART | PCRE2_ANCHORED`, in PCRE2's interpreter whatever
   `pcre.jit`, so a pattern that matches the empty string at each position
   of a run and whose retry reads to its end, as `/(?:a+\d)?/`, `/(?:a+b)?/`
   or `/\G(?:a+\d)?/`, costs `preg_match_all()` and its kin n² there, while
   `preg_match()` stops at once: 2.3, 8.6, 34 and 131 ms on 2,000 to 16,000
   `a` with `pcre.jit=0`. Looked for only when one attempt is proven linear
   and `$searchCost` is null, which keeps its meaning; confirmed mode replays
   the retry. Severity `medium`, hidden at the default `high` threshold.
 * The search cost reads the options that refuse an empty match. Under
   `(*NOTEMPTY)` no attempt ends on the empty string, so
   `/(*NOTEMPTY)(?:a+\d)?/`, which tries `a+\d` at every position of a run
   of `a`, is reported quadratic, where `/(?:a+\d)?/` matches the empty
   string at once. Under `(*NOTEMPTY_ATSTART)` only the attempt at the
   search start refuses it: `/(*NOTEMPTY_ATSTART)(?:^|a+b)/`, whose empty
   match holds at the subject's start alone, is quadratic, while
   `/(*NOTEMPTY_ATSTART)(?:a+\d)?/`, which matches the empty string at the
   next position, is not reported. A match `\K` leaves empty is empty too:
   `\K` sets the start of the match where it stands, so `/(*NOTEMPTY)a+\K/`
   and `/(*NOTEMPTY)a+\Kb?/`, which give back every `a+` at every position
   of a run of `a`, are reported quadratic, where `/a+\K/` matches the
   empty string at the run's end at once. Under `(*NOTEMPTY_ATSTART)` that
   empty match stands past the search start: `/(*NOTEMPTY_ATSTART)a+\K/`
   is not reported.
 * One attempt reads that refusal too. `/(*NOTEMPTY)^(?:a|a)+\K/` and
   `/(*NOTEMPTY)(?:a|a)+\K/`, which give back every way through
   `(?:a|a)+` before they fail, are exponential, no longer safe (proven):
   PHP exhausts its backtrack limit on 2,000 `a` in the interpreter, where
   `/^(?:a|a)+\K/` matches the empty string at once. When the attempt
   succeeds once the loop gives a character back to read after `\K`, as
   `/(*NOTEMPTY)^(?:a|a)+\K.?/` does, it is safe (proven), as
   `/^(?:a|a)+./` is.
 * A loop read in two ways that no suffix makes fail is proven linear. In
   `/^(?:a|a)+./` the dot reads whatever character the loop can go on with,
   once the loop gives it back: the engine abandons no run inside the loop
   longer than a character, and the attempt takes the steps `/^(?:a|b)+./`
   takes, 35 then 67 on 16 then 32 `a` and a `!` in the interpreter.
   `/^(?:a|aa)+./`, `/^(?:a|a)*./`, `/(*NOTEMPTY)^(?:a|a)+\K.?/` and
   `/(*NOTEMPTY)^(?:a\K|a)+/`, critical by the heuristics, are safe
   (proven). `/^(?:a|a)+$/` and `/^(?:a|a)+.$/`, which a suffix makes fail
   after every way out of the loop, stay exponential, and
   `/^(?:a|a|ab)+(?:[ab]*c|a)/`, which reads `[ab]*` again from each
   position of the loop before it fails, quadratic, is not proven linear.
   The run abandoned inside the loop is held to the margin of an acyclic
   stretch, 1,024 ways, each way into the loop counted with each way the
   run reads it and leaves it, every path counted along the whole attempt,
   through the loops before and after it (eight groups
   `(?:b{0}|)` before `(?:a|a)+` and ten after the loop take 525,313
   steps on one `a` and a newline): `/^(?:a|a)+.{20}/`, whose
   dots succeed only twenty characters back, is not proven either (PHP
   exhausts its backtrack limit on 60 `a` and a newline), nor is a loop ten
   groups `(?:|)` lead into (1,049,601 steps on one `a` and a newline). A
   `^` under m is read as PCRE2 reads it, never after a newline that ends
   the subject: `/^(?:a|a)+./m` and `/\A(?:\n|\n)+\n^/m` are safe
   (proven), and `/\A(?:\n|\n)+\n^(?:\z|.)/m`, which takes 285 then
   18,429 steps on 6 then 12 newlines, is exponential. An atomic group or
   a possessive repeat that reads nothing, kept with every way through it,
   keeps the loop out of the proof: `/(*NOTEMPTY)^(?:a|a)+(?>\K|)/`
   commits to the empty match `\K` leaves, which the option refuses, and
   doubles its steps with each `a` in the interpreter.
 * The step replay of confirmed mode counts the characters a possessive or
   atomic repeat of one character set reads, which PCRE2's step counter
   does not see: it runs the pattern with each such character in a group of
   its own, as `(?:a)++`, which changes no match. `/a++b/` and `/(?>a+)b/`
   are replayed, no longer `replayed: false`, and so are
   `/(*NOTEMPTY)a++\K/` and `/(*NOTEMPTY)(?:a++\K)/`, which read the rest
   of the run at every attempt and give nothing back: 1.0, 4.0 then 15.9 ms
   on 2,000, 4,000 then 8,000 `a` in the interpreter. A witness through an
   atomic body the model keeps with every way through it,
   `/(*NOTEMPTY)(?>a+\K)/` or `/(?>a+|c)b/`, is now reported in confirmed
   mode. A repeat of a set of every character that PCRE2 may read as its
   any character, and move to the end of the subject in one step, stays as
   written: `/(?>.*+|a+)b/s`, whose atomic group commits to `.*+` at once,
   is not reported.
 * The options a pattern opens with are read by what each changes, and no
   longer keep every pattern but one opening with `(*UCP)` alone out of the
   proof. Those that change no match one attempt makes keep the verdict of
   the bare pattern: `(*NO_JIT)`, the limits, `(*NOTEMPTY)`,
   `(*NOTEMPTY_ATSTART)`, `(*NO_AUTO_POSSESS)`, `(*NO_START_OPT)`,
   `(*NO_DOTSTAR_ANCHOR)`, `(*BSR_ANYCRLF)`, `(*BSR_UNICODE)`, `(*LF)` and
   `(*UTF)` under u. `/(*NO_JIT)(?:a|ab)+c/`, `/(*LIMIT_MATCH=100)(?:a|ab)+c/`
   and `/(*CR)(?:a|ab)+c/`, critical by the heuristics, are safe (proven), as
   `/(?:a|ab)+c/` is, and so is `/(*UCP)\w+|b/`, an option before a
   top-level alternation. A limit the pattern sets does not reach the checks
   the proof asks of the engine, which run under PHP's default limits. Under
   a newline convention the dot and `\N` are read as PCRE2 reads them:
   `/(*CR)^(?:.|\r)+b/` is safe (proven), `/(*CR)^(?:.|\n)+b/` exponential.
   Under `(*CRLF)` they take a carriage return unless a line feed follows
   it, at the end of the subject too, and a line feed even after a carriage
   return: `/(*CRLF)^(?:.|\r\n)+b/` is safe (proven), and
   `/(*CRLF)^(?:.|\r)+b/` and `/(*CRLF)^(?:\r.|\r\n)+b/` are exponential
   (PHP exhausts its backtrack limit on 18 rounds of the second's witness,
   with the JIT and without). The search cost reads them too:
   `/(*CRLF)a.*[xy]/` is quadratic as `/a.*[xy]/` is, and `/(*CRLF).*[xy]/`,
   which PCRE2 starts after each `\r\n` only, is not. One in an atomic
   group or a possessive repeat is kept out of the proof, its search
   unread there: `/(*CRLF)a.*+[xy]/` keeps the heuristics' verdict.
   `(*CASELESS_RESTRICT)` is read as r. Kept out of the proof: `(*UTF)`
   without u, under which PHP hands PCRE2 a subject it does not check; under
   a convention other than LF, an anchor that reads a newline; and caseless
   matching under `(*TURKISH_CASING)`. The search cost
   reads a leading `.*` after an option as PCRE2 does: `/(*UCP).*[xy]/s`,
   anchored, is no longer reported quadratic, while
   `/(*NO_DOTSTAR_ANCHOR).*[xy]/s` and `/(*NO_START_OPT).*[xy]/` are. The
   heuristics read a limit before a recursion as reading nothing:
   `/(*LIMIT_MATCH=1000000)(?R)?a/` is reported as the recursion loop PCRE
   stops at.
 * An atomic group or a possessive repeat over greedy unbounded repeats of
   one run, each taken at most once at least, is read as the longest run it
   commits to: `/^(?:a+)++$/` is proven linear where its body was kept with
   every way through it, and a ReDoS repair now offers the possessive on the
   outer loop, `/^(?:a+)++$/` for `/^(?:a+)+$/`. A body that splits a run
   into many copies, `(?:a+){30,}+`, is kept as written: PCRE tries every
   way to split it before it fails.
 * A pump that goes round bounded repeats analysed as unbounded alone is
   proven once PHP's PCRE2, under its default limits, gives up at the
   backtrack limit on the witness, its attempt pinned to the start:
   `/^(?:a|a){1,40}$/` and `/^(?:\d{1,3}\.?){1,30}$/`, safe and low by the
   heuristics, are exponential (proven), critical. A bound the engine never
   reaches the limit within, `/^(?:a|a){1,16}$/`, keeps the heuristics'
   verdict.
 * The heuristics read the body of an atomic group, of a possessive repeat
   and of a repeat ending with `(*COMMIT)`, `(*PRUNE)` or `(*SKIP)` as PCRE
   runs it: the engine backtracks inside it until it has matched, so only
   the loops that end the body are left alone. `/(?>(a+)+b)/`,
   `/^(?:(?:a+)+b)++/`, `/^(*atomic:(?:a+)+b)/` and
   `/^(?:(?:a+)+b(*COMMIT))+/`, which were safe, are critical, and so is
   `/^(?>(\w+\s?)+:)/`: an item that may match nothing keeps no two
   iterations of a loop apart.
 * A `(*SKIP:NAME)` with no `(*MARK:NAME)` PCRE finds going back from it,
   which PCRE ignores, and a verb inside a lookaround or an atomic group,
   which acts there alone, no longer stop the loop around them in the
   heuristics: `/(?:\w+\s?(*SKIP:n))+:/` and
   `/^(?:\w+\s?(?=(*COMMIT)))+:/`, which were safe, are critical. A mark
   written before the skip inside a lookaround or an atomic group, or on a
   branch the match may not take, is not found: `/^(?=(*MARK:n))(?:\w+\s?(*SKIP:n))+:/`,
   which was safe, is critical.
 * The heuristics read a subroutine call in a loop as the group it calls,
   as PCRE runs it at each iteration: `/^(?:(?1))+(a|a)$/` and
   `/^(?:(?&w)\s?)+$(?(DEFINE)(?<w>[a-z]+))/`, which were medium, are
   critical. Each call is read through once from each place it runs from,
   and a call met again while its group is read, a recursion, is left
   there: `/(?(DEFINE)(?<wrap>(?&atom))(?<atom>a|a))^(?&wrap)+$/`, whose
   DEFINE block reaches the call of `atom` first, was medium and is
   critical. A branch that is a call starts as the group it calls:
   `/^(?:[a-z]|(?&c))+$(?(DEFINE)(?<c>[a-z0-9]))/` and `/^(a)(?:a|(?1))+$/`,
   which were medium, are critical, and a branch that recurses into the
   whole pattern is left out while the others are still compared:
   `/^x(?:a|a|(?R))+$/`, which was medium, is critical. A call outside any loop is read so too:
   `/^(?:(?>x((?:a+)+))|y(?1)$)/`, which was low, is critical where the call
   runs the nested loops the atomic group kept safe.
 * The heuristics read a branch whose first characters they cannot list, a
   backreference or a Unicode property, as one that may start as any other
   branch, whichever comes first: `/^(a)(?:a|\1)+$/` and
   `/^(["'])(?:[a-z]|\p{Ll})+\1$/u`, which were medium while their branches
   swapped were critical, are critical.
 * The heuristics read a character written as an escape, `\xC2`, `\x{C2}`,
   `\302`, `\o{302}`, `\N{U+C2}` or `\cA`, and a class of them, as the
   characters PCRE reads, above ASCII too, under PCRE2's own tables (under
   another locale's, as those tables say): a UTF-8 sequence spelled
   byte by byte beside an ASCII class,
   `/^((?:[a-z]|[\xC2-\xDF][\x80-\xBF])+)%?\1/` and WordPress's `SHOW
   TABLES LIKE` pattern, which were critical, are medium: PCRE reads the
   first in 20, 28 and 36 steps on 8, 12 and 16 units. Above ASCII a negated
   class, `\D`, `\W` and `\S` take every byte they do not name, the dot
   every byte but the newlines of the convention in force unless s is set,
   `\h` the no-break space and `\v` and `\R` the next line:
   `/^((?:[^a]|é)+)\1$/` and `/^((?:.|é)+)\1$/`, which were medium, are
   critical. Under `(*ANY)` the next line is a newline the dot does not
   take, whichever branch comes first: `/(*ANY)^((?:.|\x85)+)\1$/` and
   `/(*ANY)^((?:\x85|.)+)\1$/` are medium, and critical under s.
   Under u a character above ASCII ends a repeat as it starts the next
   one: `/^((?:é+é)+)\1$/u`, which was medium, is critical, as
   `/^((?:a+a)+)\1$/` is.
 * Under another locale's tables than PCRE2's own, where they read nothing
   above ASCII, the heuristics read the bytes above ASCII a pattern writes
   and those a negated class takes, as under C. Under fr_FR.ISO8859-1,
   `"/^(x)[^a]+\xC3+\\1$/"` with a raw `\xC3`, `'/^(x)[^a]+é+\1$/u'`,
   `"/^(x)\\w+\xE9+\\1$/"` and `"/^(x)\xC9+\xE9+\\1$/i"`, where the
   Latin-1 tables put `\xE9` in `\w` and pair it with `\xC9`, were safe
   and are medium: PCRE takes 31, 123 and 499 steps on `x` then 8, 16 and
   32 times the byte or the letter.
 * Under another locale's tables than PCRE2's own, the heuristics read the
   other case of a character under i as those tables give it, of an ASCII
   one under u or (*UCP) too, where they left it unknown: the finding on
   two loops that meet that way is no longer of low confidence, and
   `/^(x)a+B+\1$/i`, `"/^(x)\xC9+\xEA+\\1$/i"` and `/^(x)[^a]+A+\1$/i`,
   which were medium under fr_FR.ISO8859-1, are safe, as under C: PCRE
   takes 3 steps on `x` then 8, 16 or 32 times the letter. A case stays
   unknown where the tables of either side of PCRE2 10.43 hold it
   otherwise, µ and ÿ under a UTF-8 locale on macOS, and where the
   interpreter matches a character alone otherwise than a class of it
   does, `i` and `I` under tr_TR.ISO8859-9 on macOS.
 * Under another locale's tables than PCRE2's own, the heuristics read the
   bytes of `\d`, `\s` and `\w` without UCP as those tables give them,
   `(*UTF)` alone included, where they left them unknown: the finding on
   two loops that meet that way is no longer of low confidence, and
   `"/^(x)\\W+\xE9+\\1$/"`, `"/^(x)\\s+\xA0+\\1$/"` and
   `"/^(x)\\d+\xB2+\\1$/"`, with raw bytes, which were medium under
   fr_FR.ISO8859-1, are safe: PCRE takes 3 steps on `x` then 8, 16 or 32
   times the byte. Two loops bounded below 1,000 that meet are low there
   as under C: `"/^(x)\\w{1,999}\xE9{1,999}\\1$/"`, which was safe, is
   low, where PCRE takes 31, 123 and 499 steps. Under `(*UTF)` a code
   point above ASCII the tables name is read by the byte it starts with,
   and taken where any of the engine's paths takes it: the JIT takes é in
   `\w+` under fr_FR.ISO8859-1, the interpreter does not.
 * The heuristics read the POSIX classes without UCP as the tables of the
   target's locale fill them, where they left them unknown, and under i
   read `[:lower:]` and `[:upper:]` as every letter, as the engine does.
   `"/^(x)[[:alpha:]]+\xE9+\\1$/"`, with a raw `\xE9`, which was medium
   with low confidence under C and fr_FR.ISO8859-1 alike, is safe under
   C, where PCRE takes 3 steps on `x` then 8, 16 or 32 times the byte, and
   medium with medium confidence under fr_FR.ISO8859-1, where the Latin-1
   tables put `\xE9` in `[:alpha:]` and PCRE takes 32, 124 and 500 steps;
   `"/^(x)[[:^alpha:]]+\xE9+\\1$/"` is the other way round.
 * The heuristics compare first and last characters in the case the engine
   reads them: under i, set by the modifier, an option setting or a group,
   a letter meets its other case, and where `(?-i)` turns i off again it
   does not. `/^((?:a|A)+)\1$/i`, `/(?i)^((?:a|A)+)\1$/` and
   `/^((?:a|(?-i:A))+)\1$/i`, which were medium, are critical, as PCRE goes
   exponential on them (1 024 and 16 384 steps on 8 and 12 letters then
   `!`), and `/^((?:[^a]|A)+)\1$/i`, which was critical, is medium: `[^a]`
   leaves `A` out under i. Under iu `k` meets the Kelvin sign and `s` the
   long s, unless r keeps ASCII apart (`/^((?:k|\x{212A})+)\1$/iur`, which
   was critical, is medium), and under (*UCP) a Latin-1 letter meets its
   other case. A backreference in a loop whose branches start apart in
   either case reads one way under i too: `/^(a|b\1)+$/i`, which was
   critical, is medium, where PCRE reads it in 3 004 and 6 004 steps on 1 000
   and 2 000 `a`.
 * An item that reads nothing, an option setting above all, no longer
   keeps a loop apart from what stands before or after it, nor two loops
   apart: the heuristics read the pattern as its twin without the item.
   `/^((?i)a+)\1$/`, `/(?i)^((?-i)(?:a|A)+)\1$/`, `/^(x|(?i)a+)\1$/`,
   `/^((?:a|A)+(?i))\1$/` and `/^(a+(?i)A+)\1$/`, which were safe, are
   medium, as `/^(a+)\1$/i`, `/^((?:a|A)+)\1$/` and `/^(a+[aA]+)\1$/` are,
   and PCRE takes the same steps on each and on its twin. The finding of
   two loops that meet so names them with the items between them, as
   written: `a+(?i)A+`, not `a+A+`.
 * An item that may match empty, an optional one, a run or a count that may
   be empty, an alternation with an empty branch or a group of those, and a
   lookaround, which reads nothing, no longer keep a loop apart on their
   own: the heuristics read past them to the first item that always reads
   a character, and the loop stays apart only where each item on the way
   starts or ends apart from it. `/^((?:x)?(?:a|A)+)\1$/`, `/^(x?a+)\1$/`,
   `/^(a+x?)\1$/`, `/^((?!x)a+)\1$/` and `/^(a+x?a+)\1$/`, which were safe,
   are medium, as their twins without the item are, and PCRE takes the same
   steps on each and on its twin, 31 and 69 on 8 and 12 `a` then `!` for
   `/^(a+x?a+)\1$/`. `/^[a-z](?:[a-z0-9_](?!__))*[a-z0-9]+$/`, which was
   safe and which PCRE reads in 171 and 595 steps on 16 and 32 letters then
   `!`, is medium, and `/^(?:(?!x)a+)*$/`, which was medium, is critical, as
   `/^(?:a+)*$/` is. An item that always reads a character the loop does not
   still keeps it apart, `/^(xa+)\1$/` and `/^(a+[^a]a+)\1$/` stay safe, and
   so does a verb that cuts backtracking: `/^(a+(*COMMIT))\1$/`, which was
   medium, is safe, PCRE giving up in 5 steps whatever the length. Read past
   such items, a loop whose runs a later item always ends is apart:
   `/^((?:\w+(?=,),)+)\1$/`, which was critical, is medium, as
   `/^((?:\w+,)+)\1$/` is. Past eight such items, nothing further keeps a
   loop apart, of the loops it meets further only the first is named, and
   past 1,024 such pairs in one sequence the loops further are taken to
   meet, so that a run of loops that may all match empty costs work and
   findings that grow with its length, not with its square: in
   `/^([m-y])(?:ba+c?d?e?f?g?h?i?j?k?a+z)+\1$/` the two `a+` still meet, and
   the pattern is high for the heuristics, as with fewer items between them
   (the proof makes it critical).
 * Without a proof of the whole pattern, a loop whose branches start alike
   is critical only where the loop, read alone before an end that never
   matches, is not proven linear: `/^((?:a|ab)+)\1$/`, `/^((?:ab|abc)+)\1$/`
   and `/^((?:a|Ab)+)\1$/i`, which were critical, are medium, where PCRE
   takes 36 and 52 steps on 8 and 12 `ab` then `!`; `/^((?:a|a)+)\1$/`,
   `/^((?:a|ab|b)+)\1$/`, `/^((?:a|aa)+)\1$/` and `/^((?:\w|\d)+)\1$/`, which
   PCRE reads exponentially, stay critical. A loop holding an anchor, an
   assertion or a lookaround, a reference or a call to a group outside it,
   or in a pattern that sets options inline, keeps the finding. The loops
   put to that proof share one budget of steps, the one the proof of the
   whole pattern has: past it, a loop keeps the finding, and a pattern of
   many such loops no longer costs a budget for each.
 * The heuristics read a loop that ends the body of another against the
   first characters of the next iteration: Friedl's unrolled C comment,
   `/(?C1)\/\*[^*]*\*+([^\/*][^*]*\*+)*\//`, which was critical, is safe
   again, its run of stars never taking the `[^\/*]` that starts the next
   iteration.
 * Where the proof does not decide, the heuristics read a count of more than
   16 as a loop, as the proof does, and a count of variable length inside a
   loop as a nested loop: `/^(?:a|a){1,40}(*MARK:y)$/`, which was safe,
   `/^(?:\d{1,3}\.?){1,30}(*MARK:y)$/` and `/^(?:(?1)){1,30}(a|a)$/`, which
   were low, are critical.
 * In confirmed mode, a heuristic verdict runs on inputs that end with the
   code unit every match requires, which PCRE2 looks for before it tries
   the pattern: `/^(\d*)\1(?:\w+\s?)+:\1/`, critical in theoretical mode, was
   rejected at once on inputs without its `:`, never confirmed and dropped.
   An input holds no more bytes than its length, the code unit left out
   where a character and the one that fails the match do not fit before
   it, and each sample gives the length of the input it ran on.
 * In confirmed mode, a heuristic verdict on a pattern holding `(*SKIP:NAME)`
   is replayed under the JIT, as PHP runs the pattern by default, and its
   confirmation reports `jit_setting: true`, as for `/(?:a|a)+(*SKIP:x)$/`.
   Where `ini_set()` refuses `pcre.jit`, nothing is run and the
   confirmation's evidence is `engine limits unavailable`.
 * A backreference to a group of variable length in a loop is no longer
   critical when the body of the loop reads its input one way, each
   alternation choosing its branch by the first character and each count
   fixed: `/^(a|b\1)+$/`, the PCRE2 manual's example, which PCRE2 reads in
   linear steps, is medium as any loop is. Where the options in force make
   the branches start alike, as `i` does in `/^(a|A\1)+$/i`, the loop stays
   critical.
 * The heuristics read a body repeated `{0}` as PCRE runs it: never where it
   stands. One holding no group gives no hotspot, as `x+x+` in
   `/(?:x+x+){0}^(?:a+)+$/` gave two, which a repair then tried first; the
   groups one holds run only through a call, and are read on their own, as
   those of a `DEFINE` block are.
 * The search-cost witness builds only the sixteen pairs of alphabet classes it
   keeps, and charges their choice to the analysis budget: a run whose class
   six hundred later letters split no longer builds every ordered pair of the
   classes, 105 MB, before keeping sixteen.
 * The search-cost replay counts under the backtrack and recursion limits of
   the `ConfirmationOptions` given, not up to ten million steps under the
   process's recursion limit; where they stop the count, or `ini_set()` is
   disabled or refuses one, an exact witness is reported with `replayed: null`.
 * Where `ini_set()` refuses a PCRE limit (fixed by `php_admin_value`), the
   confirmation and the replay of a proof are skipped, their evidence
   `engine limits unavailable`, as where `ini_set()` is disabled: the refusal
   no longer counts as a run that did not reproduce.
 * Under `U`, `(?U)` or `(?U:…)`, an optional recursion such as `(?R)?` is
   lazy and tried last: it no longer reads as an immediate recursion loop
   that hides the backtracking after it, `/(?R)?(a+)+$/U` is reported as
   the exponential pattern PCRE cannot finish.
 * An ignored pattern written with modifiers, `/(a+)+b/i`, skips that
   pattern only: the same body under the same modifiers, in any order and
   between any delimiters. Any other entry still skips its body under any
   modifiers.
 * `IgnoreList` is internal: the analyzer and the lint read
   `redos_ignored_patterns` with it, and the list is configured as an
   array of patterns.
 * A proof of a linear attempt counts the work inside its lookaheads: a loop
   that reads, on the same characters, into a loop of a lookahead's body (as
   in `/^(?:(?=a+)a)+$/`, quadratic) refuses the proof, and `abstractions`
   lists `lookaround at offset N read again at each step of a loop`.
 * The structural heuristics read a lookaround as running on its own, and
   report a lookaround holding an unbounded repeat inside a loop.
 * A `RedosAnalysis` that proves one attempt linear carries no `findings`,
   `hotspots` or `recommendations`, and its `vulnerablePart`, `trigger`,
   `falsePositiveRisk`, `suggestedRewrite` and `culpritNode` are `null`: the
   structural heuristics no longer run once the proof settles the verdict.
 * `RedosAnalysis::jsonSerialize()` carries `upper_bound_degree`, the
   `$upperBoundDegree` it left out.
 * The structural heuristics measure a capture with the parser's
   `LengthRangeCalculator`: `(\cA)` is one character, as `(\x01)` is, `\R`
   one or two, a lookaround none. A script run can match nothing only when
   its body can, and a `DEFINE` block is analysed outside the loops around it.
 * A Unicode class is read as the union of its members, each member read
   from the engine once per process, a negated one as the rest of the
   alphabet and every general category from one read: the analysis of a
   pattern holding Unicode classes reads far fewer sets, each with the JIT.
 * `RedosAnalysis::$searchCost`, a `RedosSearchCost`: the witness (prefix,
   run, breaker) of a quadratic unanchored search when one attempt is proven
   linear (`search_cost` in JSON).
 * A witness through a lookaround is checked on the running PCRE2 before it
   proves a class: its attempt must fail, and reach the loop through the
   lookarounds on its way, matching up to the end of two pumps or past it
   on a suffix the pattern accepts; a lookbehind at the start leads the
   witness. `/(?:(?<=a)(?:a|a)*$)?/` and `/(?:(?<=x)a+a+!)?/`, whose
   attempt at the start skips the group and matches empty (4 steps,
   whatever the run), are no longer exponential and polynomial (proven);
   `/x(?:(?<=x)(?:a|a)*$)?/`, which reads the run before it settles on
   the `x` (258 then 16,386 steps on 3 then 6 `aa` and a `!`), stays
   exponential. The engine runs these checks under the backtrack and
   recursion limits PHP sets by default, whatever the ini says: under a
   limit of 2, `/(?<=!)(?:a|a)*$/`, whose attempt after the `!` takes 13
   steps to match two pumps, was left to the heuristics, and a higher one
   let a check run past 1,000,000 steps. Another way may read the run all
   the same: an exponential witness is also asked whether its attempt
   gets to the loop where the run starts, the pattern run with a group
   there that ends the match.
   `/(?:(?<=!!)(?:\w|a)+$|a*)/m`, whose attempt reads the run with `a*`
   (5 steps on 16 or 32 `aa` and a `!`), is no longer exponential
   (proven). An attempt PHP gives up on under its default limits never
   gets there: `/(?=a*a*a*a*a*a*(?:$|b))(?:a{10}|a{10})*$/`, whose
   attempt on two pumps of 20 `a` and a `!` fails in its lookahead
   without getting to the loop (2,443,520 steps), is no longer
   exponential (proven) on that witness, but on
   `"a" . "aaaaaaaaaaaaaaaaaaaa" x n` (259 then 16,387 steps on 3 then
   6 pumps). The retry after an
   empty match is asked as that retry, the group reading the run before
   it ends the match where the run starts with the retry, which refuses
   an empty one there: `/(?:(?=a*$)(?:a|a)*$|)/`, whose retry fails at
   once on its lookahead (36 then 68 steps on 16 then 32 `aa` and a `!`,
   either call), is no longer exponential (proven), and
   `/(?:|(?=a)(?:a|a)*$)/`, whose retry gets to the loop past the empty
   branch (258 then 16,386 steps without `$matches` on 6 then 12 `a` and
   a `!`), stays exponential. A verdict found
   inside a lookaround's body, or raised by its work in a loop, is
   asked of the engine on its witness, as
   `preg_match()` runs the pattern, and the steps of the attempt are
   counted: for an exponential one, four pumps more at most take eight
   times as many, as many pumps again nearly as many times more, and PHP
   gives up on 64 pumps; for a polynomial one, they grow as a polynomial
   of its degree. `/^(?<=b(?=(?:aa|a)+c))./` and `/(?!(?:a|a)*$)x/`, which PHP
   fails on at once (3 and 1 steps, whatever the run), are no longer
   exponential (proven), nor are `/!(?<!aa(?=a+a+a+\z))./` and
   `/(?:(?!.*b)a)*b/`, whose lookahead finds the `b` PCRE2 requires
   first, polynomial; `/(?=(?:a|a)+$)/` stays exponential. A witness the
   engine does not pay the cost on as the model built it is asked again
   led by the word of a lookbehind at the start of the pattern, or by the
   first literal every match holds, or followed by that literal, alone or
   before what a negative lookaround refuses, or, in a body, by what a
   negative lookaround of the body refuses; so is the witness of an
   exponential verdict of the pattern's own search that lacks that
   literal or that word. `/(?:(?<=a)(?:\n|\n)*$|\n+$)/`, on whose witness
   `"\n\n" x n . "!"` PHP never gives up, is exponential on
   `"a" . "\n\n" x n . "!"`, which it gives up on from 9 pumps without
   the JIT, and
   `/(?<=!)(?:[^b]|a){0,}b?x(?:y)?+(?!z)/u` on `"!" . "aa" x n . "xz"`.
 * An exponential witness of a pattern that quotes with `\Q` is asked
   whether its attempt gets to the loop too, the group that ends the match
   there written between two quotes; the engine was not asked, and the
   witness stood. `/(?:(?=\Qb\E)(?:a|a)+$|a*)/` was exponential (proven)
   on `"aa" x n . "!"`, whose lookahead asks for a `b` the run does not
   hold (5 steps on 16 or 32 `aa` and a `!`): it is left to the
   heuristics, as `/(?:(?=b)(?:a|a)+$|a*)/` was.
   `/(?:(?=\Qa\E)(?:a|a)+$|a*)/` stays exponential (258 then 16,386 steps
   on 3 then 6 `aa` and a `!`).
 * A polynomial witness through a lookaround is asked whether its attempt
   gets to the loop where its run starts, as an exponential one is.
   `/^(?:(?=b)a*a*x|a*)/` and `/x(?:(?<=\!)a*a*x|a*)/`, whose lookaround
   never holds on the run (0.01 ms on 16,000 `a`), were polynomial
   (proven) and are left to the heuristics; `/^(?:(?=a)a*a*x|a*)/` stays
   polynomial (11 then 43 ms on 8,000 then 16,000 `a`). The group that
   ends the match is now read at each round of the loop, since a witness
   may start its run inside a loop the attempt entered before:
   `/^(?:(?=a)a{2,}a{2,}x|a*)/` stays polynomial on `"a" . "aa" x n`. A
   lookbehind may also hold one or two pumps later. Where the attempt
   never gets to the loop on a suffix, the others are tried, then each of
   them after what a lookahead asks to read: `/^(?:(?=a*x)(?:a|a)*b|a*)/`
   and `/^(?:(?![ab]*$)(?:a|a)*b|a*)/`, left to the heuristics, are
   exponential on `"aa" x n . "x"` and `"aa" x n . "!"` (260 then 16,388,
   266 then 16,400 steps on 3 then 6 pumps), and
   `/^(?:(?=a*x)a*a*b|a*)/`, polynomial on `"a" x n`, which the engine
   reads in 0.01 ms, is so on `"a" x n . "x"`.
 * The confirmed replay tries each witness once more at 5,000 bytes or just
   past, where PCRE2 stops looking for the code unit an anchored pattern
   requires.
 * `ConfirmationOptions` throws `InvalidRegexOptionException` for a value
   below its floor, as `RedosOptions` does, where it clamped it.
 * The confirmed replay of a pattern that opens with `(*NO_JIT)` and holds
   `(*SKIP:NAME)` runs without the JIT, as PHP runs the pattern, and its
   confirmation reports `jit_setting: false`: it said `true`. A replay of
   such a skip without the JIT is given 10,000 steps at most, which the
   confirmation reports: the engine starts an attempt again at each skip
   that finds no mark and counts each start alone, and
   `/(*NO_JIT)(?:a|a)+(*SKIP:x)$/` took 40 seconds to give up.
 * The confirmed replay of a pattern holding `(*SKIP:NAME)` runs without
   the JIT when the running PCRE2 is 10.47 to 10.49 and the pattern holds a
   call that returns groups, as `(?R(1))`: the JIT of those releases writes
   out of bounds on a possessive group such a call returns (advisory
   GHSA-xp6h-2mfg-88g9, fixed in 10.50). Its confirmation reports the JIT
   off. So does it when the running PCRE2 is 10.48 or 10.49 and the pattern
   holds a back reference repeated possessively with a count range, as
   `\1{2,}+`, on which the JIT of those releases may write past its memory
   (advisory GHSA-q9x7-hgmq-fm6m, fixed in 10.50).
 * A polynomial chain whose links read different words is proven on the
   word that reads them all, one link's word after the other: each loop of
   `/^.*a.*b.*c$/` reads `"ab"`, and the attack `"aabb" x n . "\nc"` is
   cubic (3.9 then 30 ms on 50 then 100 pumps without the JIT). Such a
   chain had no witness for its degree, and the heuristics called it
   medium: `/^.*?a.*?b.*?c$/` and `/^\d*1\d*2\d*3/` are now polynomial of
   degree 3 (proven), `/^.*a.*b.*c.*d$/` of degree 4, all high. A chain no
   one word drives, as `/^[!]*[!a]*a*b$/`, cubic, claims the degree of the
   word that drives a part of it: `degree 2 or more`.
 * The confirmed replay of a heuristic verdict runs its culprit on a
   printable byte the culprit reads: one of a set whose lowest byte is a
   control character, `\s` or `\W`, was run on `"a"`, which such a set
   leaves out, and `/^(\s+)+\1$/` was never confirmed. Both sets now give
   the space; the run still ends with a printable byte outside the set.
   A set of control characters alone, as `\R`, gives its lowest byte, so
   `/^(\R+)+\1$/` is confirmed on newlines.
 * The heuristics read a verb that cuts backtracking right after a loop
   that needs at most one iteration, `(*COMMIT)`, `(*PRUNE)`, `(*SKIP)` or
   a `(*SKIP:NAME)` that finds its mark, as one ending its body: the engine
   passes it once the loop has matched and never goes back into the loop.
   `/^(?:a|a)*(*COMMIT):/` was critical and is safe, the run of
   `/(?:\w+\s?)+(*SKIP)(*FAIL)|:/` medium, as any run outside the model;
   the steps do not grow with the run. A loop that needs more iterations,
   `{30,}`, stays critical.
 * The heuristics rate medium a count of 12 to 16 copies that read the
   same input in two ways, outside any loop, where the search may start at
   more than one offset: PHP's backtrack limit counts the steps of one
   attempt, each copy doubles them, and the search runs one attempt at
   each offset. `/(?:a|a){0,16}b/` was safe and takes 860 ms on 100 bytes
   without the JIT; `/(?:a|a){0,12}b/` passes the 1,000,000 steps of the
   default limit over 100 bytes with the JIT, `/(?:a|a){0,11}b/` does not
   and stays safe. A count every attempt reaches only past `\A`, `\G`, or
   `^` without `m`, as in `/^(?:a|a){1,16}$/`, keeps its verdict; so does
   one past a `^` inside a group that turns `m` off, as in
   `/(?-m:^(?:a|a){0,16}b)/m`.
 * The heuristics read a lookahead whose whole body is a capturing group,
   followed at once by a reference to that group, as the atomic group it
   emulates: `/^(?:(?=(a+))\1)*b/` was critical and is safe, the engine
   taking 10 steps whatever the run. A reference to another group stays
   as it was. The findings show the lookahead and its reference as
   written, a span over adjacent loops too: `/^(?:(?=(a+))\1)*a+$/` names
   `(?:(?=(a+))\1)*a+`.
 * The heuristics leave alone a loop with nothing after it that can fail,
   one that ends the pattern or is followed only by items that always
   match, as they leave one that ends an atomic group: once it has
   matched, the engine never goes back into it.
   `/^(\s*<!--.*?-->\s*)+/s`, `/^(?:\s*(?:fwd?|fw)\s*:\s*)+\d*/i` and
   `/^packages:((\n\s+.+)+)/m` were critical; the engine takes 27, 39 then
   51 steps on 8, 12 then 16 pumps of the second and a `!`. A `$` after the
   loop keeps it critical, and a pattern that holds a reference, a
   condition or a call is read as before.
 * The witness published with a proven verdict of the pattern's own search
   is one the engine pays the cost on, asked of the interpreter as PHP runs
   the search: where the one the model built is not, its other suffixes are
   tried, then the code unit PCRE2 requires at each place of the prefix,
   of one copy of the pump and of the suffix, then the pumps a copy of a
   bounded repeat may hold. `/(\.[^{]+)\s*\{\s*([^}]+)\s*}/m` is published
   on `".}!{" . " " x n` (837 then 45,829 steps on 16 then 64 spaces),
   where `".!{" . " " x n` was, which PCRE2 rejects at once without the
   `}`; `#<img[^>]+src[^=]*=\"\/([^>]*?[^>]*)>#sim` on
   `"<IMG!SRC>=\"/" . "!SRC=\"/" x n . "!src"`. Where the engine pays the
   cost on none, the verdict claims the highest degree a text costs, `or
   more`, a text that lacks only the code unit PCRE2 requires is published
   with the n it costs from, and without either the heuristics decide.
 * A pump whose outermost loop is a bounded repeat read as unbounded,
   whatever loop inside it or beside it the other path goes round, is
   proven only where PHP's PCRE2 gives up at its default limits, on the
   witness, on the pump with one of its characters written 2, 8 or 32
   times, or on a part of the pump inside one copy; the witness it gives
   up on is published. `/^(-?[a-z]+){1,7}\.json$/i` is exponential on
   `"-" . "A" x 32` pumped then `"!n"`, which PHP gives up on from 36
   bytes, where `"-AA" x n . "!.json"` was never reproduced, and
   `/^-?(\d+\.?\d*|\.\d+)(:-?(\d+\.?\d*|\.\d+)){0,15}\z/` on
   `"0" . ":000" x n . "!"`. `/^(?:0*[0-9]?[0-9]\.){1,3}x/` was proven
   exponential and is left to the heuristics: each copy ends at a dot, and
   the engine takes 78 steps on 16 or 64 `000.` and `!x`.
 * A wide class no longer takes seconds: `/^(?:[…]?[…]?[…]?)+x/iu`, each
   class 200 letters of its own, 1,222 bytes in all, is analysed in 0.06 s
   where it took 4.9 s, and `/^[…]+$/u`, of 8,000 letters, in 0.08 s where
   it took 2 s, with the same verdicts.
 * Under `u` the classes PCRE2 reads by the tables of the locale are judged
   for the locale of the target: `/^(?:[[:ascii:]]|é)+$/u` and
   `/^(?:(?aW)\w|é)+$/u` are exponential under `fr_FR.ISO8859-1`, where `é`
   is one of the class, and were proven safe.
 * A witness holds the character PCRE2 looks for first wherever a short
   attack can hold it, and so costs what it says: the shortest input on
   which the attempt still fails with that character after it is looked for,
   where one character alone was tried, and the character a match starts with
   no longer counts for the one it needs later. `/\{\s*(.*?)\s*\}/` was
   published on `"{" . " " x n`, which PCRE2 rejects at once, and is on
   `"{" . " " x n . "!\n!}"`; `~/\*\s*(.*?)\s*\*/~` was on
   `"/*" . " " x n`, which holds no `/` past its first, and is on
   `"/*" . " " x n . "!\n!*/"`.
