CHANGELOG
=========

2.0
---

 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * With a target, a sample and a near miss of a class whose meaning a
   release changed hold characters the target's release and the running
   engine read alike, each drawn from both and checked against both:
   `/^[[:xdigit:]]+$/u` no longer gives the fullwidth `\u{FF10}` for PCRE2
   10.42 on a later engine, nor `\p{Lu}` under `i` a small letter for
   10.44. A class the library cannot read for the target, as `[[:^word:]x]`
   under `u`, or one in the lookaround a condition asks, as in
   `/(?(?=\w)a|b)/u`, throws `SampleGenerationException` (`GenerateNoMatch`).
 * `SampleGenerator` takes its seed when it is built, and the parser first:
   `setSeed()` and `resetSeed()` are gone, and the constructor is
   `(?RegexParser $parser = null, int $maxRepetition = 3, ?int $seed = null)`,
   where it took the parser last. Build one generator per seed.
 * `TestCaseGenerator` leaves a range by the character after its last one:
   the range of `/[a-é]/u` gave the byte `"\xC4"`, which is no character,
   and a deprecation of `ord()` on PHP 8.5.
 * The generators take their parser when they are built, as every service
   does: `new SampleGenerator(?RegexParser $parser = null, int
   $maxRepetition = 3, ?int $seed = null)`, whose `generate(string $regex)` reads and
   judges the pattern with it, and `new TestCaseGenerator(?RegexParser
   $parser = null)`, which draws with it the samples its heuristics miss.
   Both ask the running engine what a class holds; neither takes one.
 * A seeded `SampleGenerator` starts each `generate()` from its seed once,
   and each draw the engine refuses is followed by a new one: every retry
   drew the same sample again, and 27 seeds in 40 threw
   `SampleGenerationException` on `/(?>a|ab)c/`. The same seed still gives
   the same sample.
 * A sample, and every piece built on the way to it, stops at 1,048,576 bytes
   before it is concatenated: a chain of doubling backreferences throws
   `SampleGenerationException` instead of exhausting memory. A group fitted to
   substring scans can still join a piece of up to that size to its text for
   each scan that reads it, to check them.
 * Lookaheads in a row, each drawing what follows it again, stop at 128
   nested draws and 131,072 copied sequence entries: thousands of `(?=a)` no
   longer exhaust memory.
 * The repeats that add nothing to a sample, as a reference to a group that
   captured nothing, stop at 1,048,576 over the draws of one sample:
   `/()(?:\1{65535}){100}/` throws `SampleGenerationException` in about two
   seconds instead of returning `""` after thirteen. Repeats that add text are
   not counted.
 * `TestCaseGenerator` checks every case against the running engine and drops
   the ones it contradicts (`/foo|bar/` no longer lists `bar` as
   non-matching); a pattern the engine refuses has no case.
 * `TestCaseGenerator` builds no case longer than 1,048,576 bytes, the longest
   sample: `/^(?:a{65535}){6000}$/`, which the engine compiles, has no matching
   case instead of one of 393 MB that exhausted memory.
   A sequence joins each case once, when it ends: a child after a long start
   copied it again, 2.8 seconds for two thousand repeats after 983,025 bytes,
   15 milliseconds now.
 * `SampleGenerator::generate()` takes `int $minLength = 0` and `?int
   $maxLength = null`, the lengths the sample holds, counted in characters
   under `u` and in bytes otherwise. The length is the sample's: the match,
   and the text an assertion reads around it (`/a(?=b)/` asked for two gives
   `ab`). No other text is added to reach a length no match has: such a
   length throws `SampleGenerationException`, which names the lengths the
   matches hold as far as they are known, a reference counted as the group
   it repeats, and says when a sample holds more than its match. A negative
   length, a most below the fewest or a fewest past 1,048,576, the bytes of
   the longest sample drawn, throws it with the new code
   `regex.generate.invalidLength`, in a message that names the pattern and
   the one mistake.
 * `SampleGenerator::generateDistinct(string $regex, int $count, int
   $minLength = 0, ?int $maxLength = null)` gives samples no two alike, in
   the order drawn. A count of 0 gives none, and a negative one throws with
   the code `regex.generate.invalidCount`. The first sample is the one
   `generate()` gives, and a list that stalls draws wider: a class then
   gives any of the printable characters it holds, a letter either case
   under `i`, and an alternation each of its branches as often as the
   others. Where fewer were found than asked for, it throws with the code
   `regex.generate.tooFew` and says how many were found, which is not how
   many the pattern has: the search ends once 8,192 draws in a row bring
   nothing new, whatever the count, and sooner for long samples, once the
   draws in a row that brought nothing new held 524,288 bytes, or as many
   as the samples found hold where those hold more, eight times as many
   once a draw had something to choose: a list of ten samples of 50,000
   bytes of `/^a+$/`, which has one, is refused after eleven such draws,
   in a message that counts them, where it took 320.
 * `SampleGenerator::generateNearMiss(string $regex, int $minLength = 0, ?int
   $maxLength = null)` gives a string the pattern refuses, one edit away from
   a string it matches: a character removed, added or changed, or two
   neighbours swapped. The engine checks both strings, and no other string
   is given in place of a near miss: a pattern that matches every string
   tried, as `/.*/s`, or a length no edit of a sample holds, throws
   `SampleGenerationException` with the code `regex.generate.noNearMiss`.
   The edits most likely to be refused are tried first, on a sample drawn
   and on the shortest and the longest the pattern has: a character outside
   a class, a character type, a property or the dot of the pattern, so that
   a rule on what a text may hold, as `/^[^\x00]*$/` or `/^[\x20-\x7e]+$/`,
   has the character it refuses as its near miss; then the usual
   characters, and last a line break, the control characters and, without
   `u`, a high byte. Sixteen strings the engine gives up on end the search,
   in a message that counts them. The word a rule forbids comes first:
   where a negative lookahead writes a word, as `/^(?!.*admin)\w+$/`, the
   sample that holds the word is the near miss when the engine refuses it
   one edit away from a string it matches. Long strings end the search
   sooner, the samples edited holding 524,288 bytes in all, beside one of
   the length asked for, and the edits given to the engine 67,108,864,
   and under a most no draw is made without it.
 * `SampleGenerator::generateNearMisses(string $regex, int $count, int
   $minLength = 0, ?int $maxLength = null)` gives near misses no two alike,
   in the order drawn, with the contract of `generateDistinct()`. A list
   that stalls draws wider: the near misses found are passed over and every
   character is put in a sample, so that `/\d+/` asked for ten has them,
   and `/^a$/` its 255 of one byte.
 * `Faker\SampleProvider`, a provider for `fakerphp/faker` 1.17 or later,
   which the package suggests: `regexSample()` and `regexNearMiss()`, seeded
   by Faker and usable under `unique()`, a sample being drawn wider than
   `generate()` draws it so that two strings of one pattern differ.
 * A sample is one PCRE2's interpreter matches, and a near miss one it
   refuses: the JIT, which crashes PHP on some subjects, is never given a
   drawn one. The README lists where `preg_match()`, which runs the JIT by
   default, answers otherwise: a long sample that exhausts the stack of the
   JIT, and a recursion that may match nothing, for which the call given no
   `$matches` returns `false` from PCRE2 10.44.
 * A length is an integer up to the longest sample: a most past 1,048,576 is
   that bound, whatever the number, and a fewest past it is refused before
   the pattern is read. A sample of a length is drawn in time that follows
   the length, a million characters of `/^a*$/` in about a second where they
   took twelve, and a length with no sample is refused after a few draws,
   bounded by the bytes drawn in all: eight samples the engine gives up on
   end the search, and a draw far past the most is not given to the engine.
   The strings tried for one sample hold 524,288 bytes at most past the
   first two draws, and the two that follow a match of another length,
   the texts read against a lookahead included, and the message then says
   how many were tried; no clock is read. A long sample the engine gives up
   on in one way of sharing its length is still drawn in the other, where
   the two differ. Under `u`, a fewest whose characters take more bytes than
   the longest sample holds is refused with `regex.generate.invalidLength`
   before a draw where the pattern tells, as `/^é+$/u` asked for 600,000,
   and the sample that would pass the longest names the pattern and the
   lengths asked for.
 * A word boundary at an end of the match has the character it reads
   counted in the length, as the text of a lookahead is: `/^ {1,3}\b/`
   asked for two bytes gives a space and a letter, where it gave nothing.
   A sample the engine matches without that character is kept as drawn.
 * Under a most, the text a lookahead reads is drawn at its fewest first,
   so that `/x(?=(?:a{1,40}b){1,40}c)/` has its samples of two to eight
   characters; a recursion is drawn as deep as the length asked for, and
   `\X` under `u` takes the marks it needs. A length only a backreference
   reaches, or the text after an `(*ACCEPT)`, is not found, and the message
   says that none of that length was drawn.
 * Without `u`, a negated class that leaves out all of ASCII is drawn as a
   single high byte: `/^[^\x00-\x7f]$/` and `/^[^[:ascii:]]$/`, which had no
   sample, have one, and `/[^\x00-\x7f]/` gives one byte where it gave the
   two of `é`.
 * `TestCaseGenerator` puts one near miss, a matching case with one edit
   the engine refuses, first among the non-matching cases, ahead of the
   ones it gave before: `/\d{3}-\d{4}/` gives `000-0!000`, `00.000` and
   `00.00000` where it gave `00.000`, `00.00000` and `0000.000`.
 * A sample is found for patterns that had none: a class the usual
   characters all stand outside (`/[^\pL\pM\pN\pP\pS\pZ\n\r\t]/u`), a
   possessive repeat followed by what it would take (`/[^(]++[^)]++\)/`), a
   `\K` that moves the start of the match past its end, a lookbehind at the
   start of a group inside another lookbehind, word boundaries between drawn
   pieces, substring scans and a `(*ACCEPT)` in a called group.
 * `generate()` keeps what it read of its last pattern: the samples that
   follow of the same pattern take about 7 µs each where they took 19, about
   three times faster, and where they took 61 on a seeded generator, nine
   times faster, which built its random source again for every sample
   (medians over 717 patterns of open-source projects, PHP 8.4).
 * A sample asked for no length is searched in a time of the order of one
   asked for a most. Each string past the first two draws, and each draw
   given with text around it, is checked first where the sample starts,
   then at every start under a share of
   1,048,576 backtracking steps, which the engine gives up past: a pattern
   built by a fuzzer, of nested possessive repeats, a reference in the group
   it names and a condition, is refused in 0.25 s where it took 18.7 s, one
   draw of 480,944 bytes having been searched ten times. The first two draws
   are checked where they start under the caller's limits alone: the samples
   they give do not change, but for the long ones that match away from their
   start, below.
 * A sample or a near miss asked for a fewest and no most is searched under
   the same share of the backtrack limit: the pattern above asked for five
   characters or more is refused in 0.25 s where it took 50 s, and a near
   miss of it in 0.17 s where it took 37 s. A sample of a length every draw
   is refused at, given with text around it to the engine and searched long
   at every start, is refused as one the engine gave up on:
   `/^(?:a{16})*(?<=b)$/` asked for 320,000 bytes or more.
 * The search for a sample counts what the backtrack limit does not, the
   bytes a step reads. The starts past the first of the strings tried for
   one sample may read 1,073,741,824 bytes; past them a string is checked
   where the sample starts alone, and the refusal says for how many:
   `/a++c(*F)/` asked for 100,000 bytes or more is refused in a second,
   where it took 107. The first two draws are counted too:
   `/(?:a++a|(?<=a)a{40000})/`, which matches 40,001 `a` from the second,
   is refused for that length. A string past the first two draws is given,
   where it starts, the steps that would read 134,217,728 bytes, and one of
   them the caller's limits. All of this holds under a most too, where every string
   was checked under the caller's limits: `/a+[a-z]*+xz/` asked for 1,500
   bytes took 11 s, and takes 0.6, and
   `/^(?:\w|\w){1000}\w{60000}+(?=b)c/` asked for 2 to 61,500 bytes took
   77 s, and takes 16, one check under the default limit. Asked for
   hundreds of bytes or more, a few seeds give another sample than before,
   or are refused, where the engine needs more steps than these to match a
   string, or matches it away from the start of its sample.
 * A pattern that skips to a mark it does not set, and matches nothing, is
   refused in seconds at most: the engine starts an attempt again at each
   such `(*SKIP:NAME)`, counting each start alone, and
   `/(?:\w|\w){10}(*SKIP:n)c(*F)/` took 20 s, and more for each choice
   added; it takes 0.2, and fifteen choices take one second. The cases of
   `TestCaseGenerator` are checked under the same steps: those of fifteen
   choices, not given after ten seconds, take little more than one. A
   string that needs more steps is no case. The engine is asked whether it
   compiles such a pattern at the first start alone, which took more than
   five seconds for `/(?:|(?=)){16}(*SKIP:n)(*F)/`, before any string.
 * Repeats drawn inside repeats stop drawing their turns past 65,536 turns
   in one draw, and take their fewest: sixteen `+` nested gave no sample,
   after up to eleven seconds of a draw that passed the longest sample, and
   eighty `*` nested reached a million repeats that added nothing in twenty
   seconds. Both give a sample in a fraction of a second; a count the
   pattern sets is still taken.
 * A near miss searches each edit where it starts, under the caller's
   limits, then at its other starts, and counts the bytes those other
   starts may read: past 1,073,741,824 for one near miss, an edit is given
   up on, and the message says the search of the other starts of that many
   strings would read more than that, naming the engine's own limit only
   where the engine gave up. Asked for no length, the other starts are
   searched under a share of 1,048,576 backtracking steps, as a sample past
   its first two draws is: `/(a{1,300})\1{1,300}$/` took 78 seconds, and
   `/(?:a{1000}){1000}/` 162, where both are now refused in under a second;
   asked for 300,000 bytes, `/(?:a{300}){1000}/` is refused in 0.5 s where
   it took 29. A pattern `^` or `\A` anchors is searched where
   it starts alone, and keeps its long near misses.
 * A sample given with text before it is one `preg_match()` matches where
   the search may end before it: a pattern with `(*COMMIT)` or `(*SKIP)`, or
   the `A` modifier, is searched at every start, where only the start of the
   sample was tried, and `/(?:\b\w+(*SKIP)z)?\Bb/` gave `ab`, which nothing
   matches. Only a verb the pattern runs counts: one a comment or a quoted
   run spells, as `(?#(*COMMIT)`, does not.
 * The draws refused, given again with text around them, end the search
   once the strings tried held 524,288 bytes, past the first two draws', as
   the draws do: `/^[a-z]++c/` asked for 20,000 bytes or more tries 45
   strings, 900,064 bytes, where it tried 270, 5,400,634 bytes in all.
 * A sample is found for patterns that had none: a set after `$` or `\Z`
   gives the newline they hold before (`/a$[^a]/`, `/a\Z\W/`), and the
   character after a possessive repeat of a group of one set, or after a
   greedy one alone in an atomic group, lies outside the set
   (`/(?:\W)++\X\X/`, `/(?>\W+)\X\X/`).
 * The newline a set gives after `$` or `\Z` is the one the pattern sets
   with `(*CR)`, `(*CRLF)`, `(*ANYCRLF)`, `(*ANY)` or `(*NUL)`: `/(*CR)a$[^a]/`
   gives `a\r`.
 * Where every draw of `generate()` or `generateDistinct()` was refused
   before their bytes ended the search, thirty-two more are made wider, a
   set giving any of the printable characters it holds: `/^[^a]\B$/`, whose
   `[^a]` gave `b` at every draw, has a sample. The samples a seed gave
   stay the same, and so does the failure where the wider draws fail too.
 * A pattern that calls a group named `R` has samples: `/^(?<R>a|b)(?&R)$/`
   had none, the call read as one of the whole pattern.
 * The bytes the starts of the first two draws of a sample read are counted
   too, where every step reads a long run again: `/a+[a-z]*+xz/` asked for
   6,000 bytes is refused in 0.4 s, where it took 20, and four times as many
   bytes no longer take fifty times as long. The first start is checked under
   the caller's limits, as before, and the others under few steps first, then
   under four times more where they need them, up to 536,870,912 bytes for
   the starts of one draw. A seed gives the samples it gave: past those
   bytes, the first start undecided and the one the match was drawn at are
   tried under the caller's limits. A string that matches from another start
   alone, one that needs more steps, is refused. The bytes of the pattern
   are counted too, for each start asked alone.
 * The text of a draw without the character a word boundary reads past it is
   checked under the steps of the draw, and no longer under the caller's
   limits past the first two: `/a+[a-z]*+x\B/` asked for 3,000 to 3,010 bytes
   is refused in half the time.
 * A sample is matched, and a near miss refused, by PCRE2's JIT as well as
   by its interpreter where the two are known to read a skip, or a verb
   beside it, otherwise, and so are the cases of `TestCaseGenerator`:
   `/^(?:a(*SKIP:n)b|ac)/` had the near miss `ac`, which the JIT matches,
   passing over a skip whose mark was not met where the interpreter fails;
   `/a(*SKIP)b|c/A` had it too, the JIT going on from where the skip moves
   the search; `/(?:a(*:m)a(*SKIP:m)(*SKIP:n)b|aad)/` had the sample `aad`,
   which the JIT refuses; `/(?=(*COMMIT)a)(?:a)|c/` had the near miss `ba`,
   the JIT passing over the start where the verb is met; and
   `/^(b(?:(?1)(*SKIP)(?1)|b))/` had `bbbb`, a verb past a call of its own
   group ending another call for each. The JIT is still given no string: the
   interpreter is asked for the pattern as the JIT reads it. A string the
   JIT may answer otherwise is passed over, and the message says how many
   were where none is left.
 * The same holds for a lookbehind of several lengths, which PCRE2 takes from
   10.43: the JIT matches one as if the subject ended where it stands.
   `/(?<=\R)\n/` had the near miss `"\r\n"` and `/(?<=a{1,2}+)a/` the near miss
   `aa`, which the JIT matches, and `/(?<!b?+)b/` had the sample `b`, which it
   refuses. No string the two answer otherwise is given where the JIT runs. A
   seed gives these patterns other strings than it did, and none to a pattern
   that has no other; every other pattern keeps its own. A lookbehind of
   several lengths that holds a verb other than `(*FAIL)`, or that shares a
   captured group with the rest of the pattern, as `/(a|b)(?<=\1{1,2}+)c/`, is
   refused before a draw, with a message that says so, where it holds a
   possessive repeat, an atomic group, a lookaround, an anchor, a boundary, a
   `\R` or branches in a group: nothing tells what the JIT makes of it. So is
   a non-atomic one of several lengths, as `/^a(?<*a?)$/`, up to PCRE2 10.47:
   it had the near miss `aa`, which the JIT of those releases matches.
 * An empty string the interpreter matches on its second try, as with
   `/(?(?!(*SKIP:n)a|)b)/`, is no longer given as a near miss.
 * A condition that counts its group from where it stands, `(?(-1)...)` or
   `(?(+1)...)`, is drawn as PCRE2 reads it: the branch without the group
   was always taken, and `/^(a)(?(-1)b|c)$/` had no sample. It gives `ab`.
 * A group counted from where a condition, a reference or a call stands, in a
   later branch of `(?|...)`, is the one PCRE2 counts, which numbers the groups
   of each branch from the same one: `/^(?|(a)(b)|(c)(?(-1)x|y))$/` gave `ab`
   alone, and gives `cx` too; `/^(?|(?!)(a)(b)|(c)\g{-1})$/` had no sample, and
   gives `cc`.
 * An optional set that holds no character, as `[^\p{Any}]` or `[^\s\S]`,
   takes no turn, and neither does an optional item that needs one, or that
   needs `(*FAIL)` or `(?!)`, through its groups, its repeats, its calls and
   every branch of its alternations, where no `(*ACCEPT)` may end the match
   before: `/[^\p{Any}]*+x/u` gave `!x`, whose `!` stands outside the match
   and is read by nothing; it gives `x`. A condition is taken to match, and
   so is a set under `(?^)`, `(?r)` or `(?aD)`; one branch is not looked into
   where another may match: `/(?:\d[^\s\S]|b)?x/` may give `7!x`, whose match
   is `x`. Asked for three characters, `/[^\s\S]*x/` throws
   `SampleGenerationException`, as no match of it holds them.
 * A class that names each of `/`, `~`, `#`, `%`, `@` and `;`, as
   `[^\/~#%@;]`, gives a character it holds: it gave `!`, whether it held it
   or not, and `/^[^\/~#%@;!]$/` had no sample but by a wider draw.
 * A sequence is drawn in time that follows the items it holds where a length
   is asked: `a?` written 2,499 times took over ten times as long as it does,
   what the items after each one hold being added up again for each. The
   references are counted once for each group they repeat, so that `(a?)` and
   800 times `\1b?` take over fifty times less; a sequence of as many groups
   as references still takes the square of them. A seed gives the samples it
   gave.
 * A list of distinct samples that stalls once more after it draws wider draws
   near a length, one time in two, each length the pattern allows as often as
   the others: `a?` written a hundred times has 101 samples, of which 34 were
   found, and asked for at most five characters it gave one, the same at each
   draw. All are found. The lengths go 1,024 characters past the fewest at
   first, and twice as far each time eight of these draws in a row bring
   nothing new, so that `/^(?:foobar,)*$/` has 200 samples of at most 5,000
   characters; none is drawn so once the samples found hold 4,194,304 bytes. A
   list that was found keeps its samples, unless sixteen draws in a row had
   brought it nothing new. Where fewer were found than asked for, a long
   pattern ends the search sooner: `a?` written 2,499 times, asked for 5,000
   samples of at most five characters, is refused after 1,024 draws in a row
   that bring nothing new, where it took 8,192. Such a search may miss a
   string the pattern gives seldom: `/^(?:a|\d)(?:b|\d)$/` gives each of its
   hundred pairs of digits once in 400 draws, and behind a comment of 600
   bytes 21 lists in 300 of its 121 samples are refused, nearly all one short,
   where none was. Without the comment, or at most other seeds, all are found.
 * Where the target is another PCRE2 release than the one that runs, and the
   two read the pattern otherwise, no string is given, and the message says
   so: the running engine, which checks the strings, tells nothing of that
   release. PCRE2 reads `a{,3}` and `a{ 2 }` as text up to 10.42 and as a
   repeat from 10.43. For PHP 8.1, `/^a{,3}$/` was said to match nothing,
   `/a{,3}/` to match every string, and `/^(?(VERSION>=10.43)a|b)$/` gave
   `a`, which PCRE2 10.39 refuses.
 * A pattern the running engine does not compile gives no string:
   `SampleGenerationException` is thrown with the code `regex.pcre.runtime`.
   It gave a sample nothing had checked.
 * The cases of `TestCaseGenerator` are those of the target of its parser
   too, and a pattern the target reads as another one has none:
   `/^(?(VERSION>=10.43)a|b)$/` for PHP 8.3 (PCRE2 10.42) had `a` among the
   matching cases and `b` among the others. `a{ 2 }` for PHP 8.4 keeps its
   cases on every PHP, being a repeat there, which the tree holds unpadded.
 * A lookbehind that asks for nothing where a sample starts is given its text
   by one wider draw in two: a list of `/(?<=[ab]?)c/` holds `ac`, `bc` and
   `c`, where it held `c` alone, and `/(?s)(?<=.{0,2}+)x/`, which only
   matches after two characters or more, has a sample where it had none.
