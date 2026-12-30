CHANGELOG
=========

2.0
---

 * The solver refuses `\X` with a message that names it, `An extended
   grapheme cluster, "\X", ends where the Unicode segmentation rules say,
   which the automata solver does not read.`, where it named backreferences,
   subroutines, callouts and control verbs.
 * The solver refuses a class whose characters it cannot tell for the PCRE2 of
   the target with `Which characters this class matches is not known for the
   PCRE2 of the target, so the automata solver does not read it.`, where it
   named backreferences, subroutines, callouts and control verbs;
   `matchEquivalent()` still names those. For a target of 10.45 and later, it
   refuses so a class the interpreter may take any byte for:
   `intersection('/(*NO_JIT)^[\x{100}\x{3F4}-\x{520}]b$/iu', '/^ab$/u')` gave
   `ab`, which PCRE2 10.50 does not find.
 * The solver refuses `\C` under UTF, which the validator refuses first but
   a tree read without validation, as the `graph` command reads one, still
   holds, with `Under UTF, "\C" matches one code unit, which can split a
   character, and the automata solver does not read it.`, where it named
   backreferences, subroutines, callouts and control verbs.
 * `SolverOptions::__construct()` no longer takes `$strategy`, typed with
   the internal `SolverStrategy`, as the 2.0 development snapshots did: the
   internal `withStrategy()` sets it.
 * `DeterminizationAlgorithm::SubsetIndexed` is `subset_indexed`, in
   snake_case as every value of the JSON documents, where 1.x said
   `subset-indexed`; `DeterminizationAlgorithm::tryFromName()` reads either
   spelling, in any case.
 * `DfaCacheInterface::get()` and `set()` are `load()` and `write()`, the
   words of the parser's `CacheInterface`.
 * `ComplexityException::isLimitReached()` tells a budget that ran out from a
   pattern outside what the automata read, and `$phase` (`?string`) and
   `$limit` (`?int`) are the `phase` and `limit` of `$diagnostic`, typed.
 * `ComplexityException::getDiagnostic()` is the readonly `$diagnostic`,
   shaped `array{phase?: string, limit?: int, states?: int, transitions?: int,
   alphabet?: int, consumed?: int}`, and `getPattern()` is
   `RegexException::$pattern`.
   The budgets of a `Language` name theirs: `enumeration`, 50,000 for the
   memory of `strings()` and `nonMembers()` and 1,000,000 for their steps
   between two strings, where they named none; so does the alignment of
   `rewritesAlikeInPlace()`, `rewrite alignment`, 65,536 cells.
 * `IntersectionResult`, `SubsetResult`, `EquivalenceResult` and
   `MatchEquivalenceResult` carry `$target`, the `PcreTarget` the patterns
   were read for: the PHP version, the PCRE2 release and the locale of the
   solver's parser. `$pcreVersion` stays the engine that ran the solver,
   which the target need not be.
 * `IntersectionResult`, `SubsetResult`, `EquivalenceResult` and
   `MatchEquivalenceResult` implement `JsonSerializable`: `json_encode()` of
   a result writes it under the verdict keys of `regex compare
   --format=json`, `{equivalent, counterexample, left_only_example,
   right_only_example, target}`, `{subset, counterexample, target}`,
   `{disjoint, example, target}` and, for a match equivalence, `{equivalent,
   counterexample, target}`, with the target as `PcreTarget::toArray()` names
   it, where it dumped the public properties (`isEquivalent`,
   `leftOnlyExample`, `pcreVersion`, …). An example is written as found:
   one that holds bytes that are not UTF-8 needs
   `JSON_INVALID_UTF8_SUBSTITUTE`.
 * A DFA cache no longer forces the eager search: `intersection()`,
   `subsetOf()` and `equivalent()` run the lazy search first with a cache as
   without one, and fall back to the eager one past its limits, which reads
   and fills the cache. `intersection('/^(a|b)*a(a|b){15}$/', '/^b+$/')`
   is empty at once either way, where a solver given a cache ran the DFA of
   the left pattern past the 10,000-state limit and threw a
   `ComplexityException`. Beside the cache, the solver keeps the NFA of
   each pattern the lazy search read, 50,000 states in all at most, emptied
   by `clearCaches()` with the DFAs: two hundred routes compared with one
   another take about half the work they took.
 * `LanguageSolver` refuses a pattern PCRE2 refuses to compile, in every
   method: the pattern is judged first, for the target of the solver's
   parser, and one `validate()` refuses throws a `SemanticErrorException`
   carrying the validation error, its code, its offset and its hint, as
   `Regex::info()` does. The solver read the tree and answered:
   `intersection('/a{2,1}/', '/a/')` was empty and
   `acceptsPrefix('/^a{2,1}$/', 'a')` false, while `preg_match()` returns
   false for both. A surrogate named under `u`, refused with a
   `ComplexityException`, is refused with the validation error too.
   `TrivialMatchClassifier` names no string function for such a pattern,
   where `/^\N{U+41}/` was `str_starts_with($s, 'A')`, and
   `FirstMatchPartition` refuses the candidate that holds one, its
   `FirstMatchCell::$refused` the validation error.
 * Under `(?aW)`, or `(?a)`, with `u` or `(*UCP)`, `[[:<:]]` and `[[:>:]]`
   look at a word character of Unicode, as PCRE2 reads them: the language
   of `/(?aW)a[[:<:]]é/u` holds `aé`, where it was empty.
 * Without u, the sets of a pattern are read as the target's PCRE2 reads
   them: under `(*UCP)` a byte read caselessly has the tables' case before
   10.35, `/(*UCP)\xC9/i` matching `\xC9` alone for PHP 7.4 with PCRE2
   10.34; and under another locale's tables a class or a caseless byte
   the engine's paths read apart, the interpreter comparing a character
   alone by the small letters of the tables, is refused with a
   `ComplexityException`, where the answer held for one path alone. Under
   macOS's `tr_TR.ISO8859-9`, `intersection('/^\xFD$/i', '/^I$/')` was
   empty, though the JIT matches `I` with `/\xFD/i`.
 * Under u, an ASCII letter written alone, `i`, `\x69`, `[i]`, `[i-i]` or
   `[^i]`, is read caselessly with the case the tables of the target's
   locale give it, as PCRE2 compares it, where it was read with Unicode's;
   a class of several characters, `[ij]`, `[ii]` or `[i-j]`, still reads
   Unicode's cases. Under glibc's
   tr_TR.UTF-8, whose tables give `i` and `I` no other case,
   `equivalent('/^I$/iu', '/^[iI]$/u')` held, though `/^I$/iu` does not
   match `i` there: `/^I$/iu` is now `/^I$/u`, and `/^[^i]$/iu` takes `I`.
   `k` and `s`, which Unicode pairs with the Kelvin sign and the long s,
   keep both cases. Nothing changes under C.
 * Under `(*TURKISH_CASING)`, `i` and `I` written alone and read
   caselessly are paired with the capital dotted I and the small dotless
   i, as PCRE2 10.45 and later pair them, where they were paired with each
   other: `equivalent('/(*TURKISH_CASING)^I$/iu', '/^[Ii]$/u')` held,
   though the engine matches `I` and `ı` and not `i`, and
   `/(*TURKISH_CASING)^I$/iu` is now `/^[Iı]$/u`. Where `(?r)` turns the
   verb off, they read the tables of the target's locale again. Run on a
   PCRE2 older than 10.45, which refuses the verb, the solver reads no
   such letter and throws a `ComplexityException`, where it answered.
 * `Language` gains a boolean algebra: `union()`, `intersect()`, `minus()`,
   `complement()`, `isSubsetOf()` and `shortestExample()`, the least of the
   shortest strings. A language read as UTF-8 and one read as bytes are
   refused together (`Exception\IncompatibleArgumentException`, an
   `InvalidArgumentException`); a product past 100,000
   pairs of states is refused with the `product` phase.
 * `Ordered\FirstMatchPartition` reads a first-match list, routes or
   `access_control` rules, all at once: each candidate keeps the strings no
   earlier candidate takes, `Eff(i) = L(i) \ (L(1) ∪ ... ∪ L(i - 1))`, with
   the least shortest string it keeps, the earlier ones that take some of
   its strings and whether only several of them together take them all. A
   candidate is a set of tuples of patterns (a method, a scheme, a host, a
   path), joined by a separator past Unicode, never through their text.
   `partition()` takes a list of `Ordered\FirstMatchCandidate`, each with
   the tuples it takes, those it keeps and its rivals, or null for one that
   may take nothing. A `FirstMatchCell` holds the `$example` it keeps, and
   `$reachable` is null when the solver gave up on the candidate.
   `$notCompared` lists the earlier candidates it was not compared with, the
   solver having given up on one of the two, that may take some of its
   strings: a true `$reachable` does not count them. A candidate that may
   take more than it does for certain says so in `$mayTake`, read there in
   place of the tuples it takes; a later one said reachable names it too
   when it may take one of its strings so. All those questions count against the
   limits of one comparison, the pairs of states each starts from included:
   once they spend it, the candidates left are named unasked. Two patterns
   that start from more pairs than one comparison keeps are not told apart,
   and the other questions are still asked.
   A candidate that reads a field as UTF-8 in one tuple and past ASCII as
   bytes in another is compared with no other, and listed in `$unread`.
   Its `$example` has the fewest characters of the strings of all its
   tuples, a byte counting for one. The least shortest string of a candidate
   is read from its states alone, not from their pairs: one of four hundred
   letters that may be missing has its answer, where it was refused.
 * The solver chooses how `intersection()`, `subsetOf()` and `equivalent()`
   search: `SolverStrategy::Lazy`, the default, walks the
   product of the NFAs as it is reached, the right side of an inclusion
   determinized one reached state at a time; `SolverStrategy::Eager` walks
   the product of the minimized DFAs, as before. Both give the same witness,
   the least of the shortest. `(a|b)*a(a|b){15}` meets `b+` in under a
   millisecond, where its DFA ran past the 10,000-state limit. The lazy
   search stops at the depth of the shortest witness, keeps its pairs under
   `maxDfaStates` as it reaches them, and past either limit leaves the answer
   to the eager search: 2,000 branches `a|a|…`, four million pairs of NFA
   states, are answered from their three-state DFA. For a pattern read as
   UTF-8 beside one read as bytes, the search stays eager.
   `SolverStrategy` is `@internal`, and so is `SolverOptions::withStrategy()`,
   which sets it: the constructor of `SolverOptions` does not take it.
 * A determinized state holds one target per class of its automaton's
   alphabet, the ranges held once by an alphabet every state shares:
   `^[\p{L}\p{N}]{3,64}$/u ⊆ ^\w{3,64}$/u` takes 22 ms and 1.4 MB, where it
   took 377 ms and 44 MB, and the work budget charges one unit per class
   written. Witnesses are unchanged.
 * Wide classes are read once each, not letter by letter:
   `^[…]+$/iu ⊆ ^[…]+$/iu`, of 50 letters in 200, takes 25 ms where it took
   1.7 s, and a class of 8,000 letters without `i` against itself, 80 ms
   where it took 2.1 s.
 * An atomic group or `\R` that commits to nothing reads as its body:
   `^(?>\d+)-x$` is equivalent to `^\d+-x$`, and `^a\Rb$` is answered. A
   commitment that keeps a match a follower needs, `^(?>a|ab)c$`, stays
   refused, and so does one a lookbehind ends with that a character may
   take further, `(?<=\R)`.
 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * The key a DFA is cached under holds the limits of the parser: two
   solvers whose parsers hold other limits keep their DFAs apart in one
   cache.
 * `TrivialMatchClassifier` takes a parser and a DFA cache, and builds its
   solver from the parser: the patterns and the proofs are read for one
   target. `LanguageSolver::acceptsPrefix()` takes `$regex` and `$prefix`,
   `TrivialMatch::phpExpression()` takes `$subjectCode`, and the methods of
   `LanguageSolver` that read a pattern say they throw `LexerException` or
   `ParserException` on one that does not lex or parse. `Model\Dfa::$alphabet`
   is `@internal`.
 * `equivalent()`, `intersection()` and `subsetOf()` compare a pattern read
   as UTF-8 with one read as bytes, `(*UTF)` or `u` on one side only, on the
   valid UTF-8 strings: the one read as bytes reads each character as its
   bytes. `/(*UTF)\Aé\z/` and `/\Aé\z/` are equivalent, where they were told
   apart on `Ã©`, which neither matches; `/(*UTF).*(?:^\/admin\/users).*/` is
   a subset of `/.*(?:^\/admin).*/`. A string that is not valid UTF-8 is not
   compared.
 * `matchEquivalent()` reads a call of a group, `(?1)`, `(?-1)`, `(?+1)`,
   `(?&n)`, `(?P>n)` or `\g<n>`, as the body of the group run where the
   call stands: the engine backtracks into it, the groups inside it are
   given back the values they held before it, and it keeps the options the
   group was written under. `/(a|ab)(?1)c/` and `/(a|ab)(?:a|ab)c/` are
   proven to write the same `$matches`. A call that may run its own group
   again, `(?R)` included, and a call that returns groups, `(?1(2))`, stay
   refused, with a message of their own.
 * `matchEquivalent()` refuses a pattern that holds a possessive quantifier
   inside a group a call runs, a group a DEFINE holds included, or anywhere
   in a pattern that calls itself whole, and `runsOfEveryCall()` names no
   run for it: PCRE2's JIT, which PHP runs by default, misses matches of
   such a pattern that its interpreter finds, and the match solver reads
   the interpreter. With the JIT, `/(a++)c(?1)d/` finds no match in
   `acacad` from PCRE2 10.34 to 10.49, where `/(a+)c(?1)d/` and the
   interpreter match `acad`. `/(a+b?)c(?1)d/` and `/(a++b?)c(?1)d/` are
   refused too, though no subject was found on which they differ.
 * `matchEquivalent()` proves a pattern whose calls run a group that
   repeats something some number of times, or a pattern that calls itself
   whole, alike to no other spelling, and `runsOfEveryCall()` names no run
   for it: PCRE2 makes such a repeat possessive by how the whole pattern
   is written, and its JIT then misses matches. `/((?:a)+b)c(?1)d/` and
   `/(a+b)c(?1)d/` were proven alike, yet with the JIT the second finds
   nothing in `abcabcabd` where the first finds `abcabd`, from PCRE2 10.39
   to 10.49; so were `/([0-9]+b)c(?1)d/` and `/(\d+b)c(?1)d/`, and
   `/x(?R)a|(?:a)*/` and `/x(?R)a|a*/`, which the interpreter too reads
   apart from PCRE2 10.44. What stands outside the group counts too:
   `/(?:x){0}(a+b)c(?1)d/` finds `abcabd` there as well, and
   `/a+?a+?(a*b)(?:b)?c\g<1>d/` nothing in `aabcaaaabcabd` where
   `/(?:a)+?a+?(a*b)(?:b)?c\g<1>d/` finds `aaaabcabd`. Such a pattern is
   still proven alike to itself, and one whose calls run groups that
   repeat nothing is read as before: `/(?:a)+b(?1)(c)/` and
   `/a+b(?1)(c)/` are proven alike.
 * `matchEquivalent()` runs a group a `(?(DEFINE)...)` holds where a call
   of it stands, under the options in force where the DEFINE stands, not
   where the call does: `/(?&n)c(?(DEFINE)(?<n>a|ab))/` and
   `/(?:a|ab)c(?(DEFINE)(?<n>a|ab))/` are proven to write the same
   `$matches`, and `/(?i:(?(DEFINE)(?<n>a)))(?&n)/` is told apart from
   `/(?i:(?(DEFINE)(?<n>a)))a/` on `A`. Such a group takes its number and
   its name, as a group repeated no time does: `/(?(DEFINE)(?<n>x))(a)/`
   and `/(?(DEFINE)(?<m>x))(a)/`, proven to write the same `$matches`, are
   told apart on `a`.
 * `matchEquivalent()` proves two patterns that differ only in possessive
   quantifiers outside every group a call runs, where a call may run its
   own group again, by reading through every call: a call that runs its
   group again leads back to where the group starts, and the end of the
   group to every place a call of it returns to, however deep the calls
   run. Where nothing that may follow a possessive quantifier starts as its
   body does, it gives nothing back: `/a+b(x(?1)?y)/` and
   `/a++b(x(?1)?y)/` are proven to write the same `$matches`. Only
   quantifiers over one character are read so: a possessive quantifier
   over a group, capturing or not, keeps a frame of the JIT for each run of
   the call around it, and `/x(?R)?(?:ab)++c/` runs out of the JIT stack
   some 3,000 calls deep where `/x(?R)?(?:ab)+c/` matches.
 * `matchEquivalent()` runs the lookarounds of a pattern: what stands behind
   a position was read with the subject, and what comes after it is answered
   both ways, each answer kept or dropped by the rest of the subject.
   `/(?!a)b/` and `/b/`, `/^(?=.*\d)\w+$/` and `/^\w*\d\w*$/`, `/(?<=b|ab)c/`
   and `/(?<=b)c/` are proven to write the same `$matches`, and `/(?=a)b/`
   and `/c/` are told apart on `c`. An end anchor is one of them, wherever it
   stands: `/a$\n/` and `/a\n\z/`, which were refused, are proven alike, and
   `/(?:a$)*\n/` and `/\n/` are told apart on `"a\n"`.
   Two patterns that hold a positive lookaround that captures a group are compared
   only where one automaton is built for both, the body of the lookaround
   included, and are refused otherwise, with a message that says so.
 * `matchEquivalent()` reads `\b`, `\B`, and `^` and `$` under `m`:
   `/\bfoo\b/` and `/(?<!\w)foo(?!\w)/` are proven to write the same
   `$matches`, as `/^a$/m` and `/(?<![^\n])a(?![^\n])/`, and `/\bfoo/` and
   `/foo/` are told apart on `0foo`. A `^` under `m` does not hold after the
   newline that ends the subject. `\G` and `\K` are refused, with a message
   of their own.
 * `matchEquivalent()` runs the subject that tells two patterns apart on the
   engine before it returns it, when the target is the running engine, and
   throws a `ComplexityException` where the engine does not confirm it, as
   when it stops: from each start of its search it gets a million steps, or
   its even share of a hundred million on a subject past a hundred bytes.
 * `runsOfEveryCall()` names the search from past the start of the subject
   for two patterns that hold a lookbehind, `\b`, `\B` or `^` under `m`,
   which it named no run for: the match solver reads the text before the
   search with them.
 * `matchEquivalent()` runs atomic groups, and reads a possessive quantifier
   as the atomic group around its repeat: the first way the body matches is
   kept, and no other is tried. `/(?>a+)b/` and `/a+b/`, `/(?>a|ab)c/` and
   `/ac/`, `/^\w+\s++$/` and `/^\w+\s+$/` are proven to write the same
   `$matches`, and `/a++a/` and `/a+a/` are told apart on `aa`, where all
   four pairs were refused. A possessive quantifier that gives nothing back
   is built as the greedy one, beside a lookaround too: `/(?=(x))xa+b/` and
   `/(?=(x))xa++b/`, `/(*napla:xa+)x/` and `/(*napla:xa++)x/` are proven. An
   atomic group in a lookbehind, or a possessive quantifier that may reach
   the end of one, stays refused, as the JIT and the interpreter read it
   apart: `/(?<=xa{1,3}+)a/` finds the `a` at offset 4 of `xaaaa` without the
   JIT and the one at offset 2 with it.
 * `matchEquivalent()` reads `\R`, which keeps the `\n` of a `\r\n`:
   `/\R\w/` and `/(?:\r\n|[\n\x0B\f\r\x85])\w/` are proven to write the
   same `$matches`, and with `\s` for `\w` they are told apart on `"\r\n"`.
   `equivalent()` reads it beside a class the tables of a locale decide, as
   `\w`, where it asked for the locale. In a lookbehind it is refused by its
   name, and a repeat PCRE2 makes possessive beside it, `/.*\R/` or
   `/\R+\N/`, in the words of `equivalent()`.
 * For a target before PCRE2 10.44, a pattern with one character repeated
   without an upper bound in an atomic group, or in a group repeated by
   `{1}+`, `{1,2}+` or `{2,}+`, is refused, and reads like no other: the JIT
   of 10.35 to 10.42 may go on through a branch the group never tried, or
   miss a match. `/(?>b+|)b/` finds `b` in `bb` with that JIT and nothing
   without it, and was said to read like `/(?>(?:b)+|)b/`, which finds
   nothing with either; `/(?>a+?)b/` finds nothing in `aab` with it, and
   `ab` without. The groups that JIT reads right are read: `/(?>a+)b/`,
   `/(?>(?:b)+|)b/`.
 * For a target of PCRE2 10.34 to 10.39, a class of the two cases of a letter
   of one byte but `k` and `s`, repeated twice or more, is refused, and
   reads like no other: those releases look for the letter in the case
   written first alone, and `/[aA]{2}/`, proven alike to `/(?:a|A){2}/`,
   finds nothing in `AA`.
 * For a target before PCRE2 10.34, a lookahead that opens a pattern on a
   letter past ASCII, under `iu`, is refused where its other case starts with
   another byte: the compiler takes the first byte of the case written, and
   `/(?=ÿ)./iu` finds nothing in `Ÿ`.
 * `readAlike()`, `runsOfEveryCall()` and `rewritesAlikeInPlace()` say no
   longer that a pattern where a group repeated no time moves where a match
   may start reads like another: `/(?:x|^){0}a/` finds nothing in `ba`,
   where `/(?:(?:x|^)){0}a/` finds `a`.
 * `matchEquivalent()` counts as work the states the threads of a search go
   through and the positions of groups they carry, four of either as one
   thread, and what it writes of each configuration, kept as text, those it
   met already too:
   comparing two patterns of 2 KB, of 300 groups and as many alternatives,
   took more than a gigabyte before it gave up, and takes less than a
   hundred megabytes.
 * For a target before PCRE2 10.46, a lookbehind with a branch of more than
   one length after a first one of one length is refused, and reads like no
   other: without the JIT, `/(?<=x|b{1,2})b/` finds nothing in `bb` on 10.43
   and 10.44, where `/(?<=(?:x|b{1,2}))b/`, said to read like it, finds the
   second `b`. 10.45 is not checked. `intersection()` and `subsetOf()` refuse
   it too where they would answer that no string is shared or that every one
   is: a negative one finds more, as `/(?<!x|b{1,2})b$/` finds `b` in `bb`.
 * For a target before PCRE2 10.35, a lookbehind PCRE2 compiles with no
   length is refused by the solvers, and reads like no other: before 10.34
   one inside a lookahead of another, as `/(?<=(?=(?<=b)a)a)c/` finds nothing
   in `bac`, and on 10.34 one after a `DEFINE`, as
   `/(?(DEFINE)(?<n>a))(?<=b)c/` finds nothing in `bc`.
 * Under `u`, `matchEquivalentIn()` refuses, for a search from an offset, a
   lookbehind that reads before where it starts, through another or a word
   boundary: without the JIT `/(?<=\Ba)c/u` finds nothing in `bac` from
   offset 2, where it finds the `c` from the start.
 * For a target before PCRE2 10.34, which ignores a possessive `{1}+` on a
   group, `matchEquivalent()` refuses one that may give back:
   `/(?:a|ab){1}+c/` finds `abc` there.
 * From PCRE2 10.43 a lookbehind may hold a branch of more than one length.
   With one, the JIT takes the subject as ending where the lookbehind
   stands, for all its branches: `/(?<=(?:\b|xy))a/` finds nothing in `a`
   with the JIT and the `a` without it, where `/(?<=\b|xy)a/` finds it either
   way. `readAlike()` said that the two match alike. `matchEquivalent()` now
   refuses such a lookbehind when it holds `\b`, `\B`, an end anchor, `^`
   under `m` or a lookahead, or is not atomic, `(*naplb:...)`, and
   `readAlike()` says that two patterns match alike only where both hold it
   at the same places.
 * PCRE2 makes a character repeated before an atomic group, or a
   possessive repeat of a group, that may match nothing possessive, as if
   the group could not be skipped: `/a+(?:b)?+a/` finds nothing in `aa`,
   with and without the JIT, from PCRE2 10.34 to 10.49, where `/a+(?:b)?a/`
   finds `aa`. The two were proven to write the same `$matches`, and
   `/^a+(?:b)?+a$/` to match the strings of `/^a+(?:b)?a$/`.
   `matchEquivalent()` now proves such a repeat only where its possessive
   spelling gives nothing back, `/a+(?:b)?+c/` and `/a+(?:b)?c/` alike, and
   `equivalent()`, `intersection()` and `subsetOf()` refuse it. Two
   patterns whose brackets tell such a group apart no longer read alike:
   `/(?:a)+(?:b)?+a/` and `/a+b?+a/` match `aa`, where `/a+(?:b)?+a/` does
   not. The optimizer no longer rewrites `/a+(?:b|c)?+a/` into
   `/a+[bc]?+a/`, which matches `aa`.
 * PCRE2 compiles a counted group once per round, so that the repeat that
   ends one round is read against the atomic group that opens the next:
   `/(?:(?>(?:b)?)a+){2}/` finds nothing in `aa`, where `/(?:(?>b?)a+){2}/`
   finds it, with and without the JIT, from PCRE2 10.39 to 10.49.
   `equivalent()` called the two equivalent; it now refuses a counted group
   that holds a repeated character and such a group, in whatever order, as
   `intersection()` and `subsetOf()` do, and `matchEquivalent()` reads the
   repeat as written only where its possessive spelling gives nothing
   back. A group repeated with `+`, `*` or `{1,}` is compiled once, and
   read as before.
 * `matchEquivalent()` refuses a possessive repeat of a group that holds a
   capturing group for a target before PCRE2 10.44: the JIT of 10.32 to
   10.42 leaves the group set from an earlier start of the match, and
   `/a(a)*+b/` writes `a` to group 1 on `aacab`, where `/a(a)*b/` leaves it
   unset. The target answers it as
   `PcreFeature::PossessiveRepeatGroupsClearedEachStart`.
 * Where a pattern sets no first character of its own, PCRE2 may take the
   one a lookahead it opens on asserts, then looks for the character the
   pattern requires from past it, and misses a match that holds the two as
   one, with and without the JIT: before PCRE2 10.45, `/(?=a)b?a/` finds
   nothing in `a` and `/(?=b)^b/m` nothing in `"a\nb"`, and in every release
   up to 10.49 `/(?=a)b?A/i` and `/(?=a?a)b?(?i:A)/` find nothing in `a`.
   The solvers read every start and said they match. The engine finds
   fewer matches than such a pattern says, never more: `intersection()`
   still answers that two patterns have no string in common, and
   `subsetOf()` that the pattern's strings are all another's; they refuse
   any other answer, as `equivalent()`, `language()`, `compile()`,
   `acceptsPrefix()`, `nfa()` and `matchEquivalent()` refuse the pattern,
   the first kind for a target before 10.45, the second for any.
   `readAlike()`, `rewritesAlikeInPlace()` and `runsOfEveryCall()` read it
   like no other pattern: `/(?:)(?=a)b?a/`, whose empty group keeps the
   compiler from looking for the `a`, finds the match before 10.45. In
   every release PCRE2 also gives the character the case of the first
   alternative of the lookahead that starts with it: `/(?=A|[Aa])/` finds
   nothing in `a`, and is refused for any target, where `/(?=[Aa]|A)/`,
   which finds it, is read. The lookahead is found
   wider than PCRE2 finds it, a class counting only where it holds one
   character or a letter and its other case, and so an extended class:
   `/(?=(?[\x61]))b?(?i:A)/` finds nothing in `a` from 10.45 to 10.49, as
   `/(?=[a])b?(?i:A)/` does, and a negated class that leaves one, as
   `/(?=[^\x00-\x60\x62-\xFF])b?[Aa]/`. For the same character before 10.45 it is
   found where the compiler takes it, in a lookahead every alternative of
   the pattern opens on, past an option setting, a comment, a callout,
   `\b`, `\B`, a negative lookahead, a lookbehind, a verb with a name, a
   `DEFINE`, a version condition of one branch or an item repeated no time:
   `/(*COMMIT:c)(?=a)b?a/` is refused, and `/^(?=a)b?a/`,
   `/(?=a|b)x?a/` and `/(?=a)b?a|xa/` are read. The
   character required is any one every match holds as a literal, outside
   what may match nothing and in every alternative of a group, so
   `/(?=a)[ab]/` and `/(?=a)b?(?:a|b)/` are read, and a pattern that holds
   `(*ACCEPT)` requires none, as `/(?=a)b?A(*ACCEPT)/i`; and a pattern that reads a character
   first, past `^` but under `m` and groups of nothing else, as
   `/(?=A)a/i` or `/^(?=(?>a+)-)a+-$/`, is read as before. The target
   answers it as
   `PcreFeature::AssertedFirstCharacterCheckedAgainstRequired`.
 * The solvers refuse the same answers, for any target, where the lookahead
   opens on a group repeated no time whose second alternative starts with a
   character, and a match may start with another: PCRE2 passes over the
   first alternative alone and looks for the character the second starts
   with, so `/(?=(?:x|y){0})a?/` finds nothing in `a` in any release, and
   they said it matches. `/(?=(?:x|a){0}a)b?/`, whose matches all start with
   the `a` it looks for, is read. A DEFINE group, a reference, or a letter
   of three cases under `i` with `u` or `(*UCP)`, as `k` and `s` are,
   repeated from zero right after the character a pattern reads first takes
   it back: `/(?=(?:x|y){0})a(?(DEFINE)x)?/`, `/(?=(?:x|y){0})a\1?(b)?/` and
   `/(?=(?:x|y){0})ak?/iu` find nothing in `a` without the JIT, where
   `/(?=(?:x|y){0})a/` finds it.
 * Under `u` the solvers take two characters past ASCII that start with the
   same byte for one there, as PCRE2 does: `/(?=(?:x|é){0}|(?:x|è){0})a?/u`
   finds nothing in `a`, and is refused. PCRE2 takes no letter past ASCII
   read in either case, and `/(?=(?:x|é){0})a?/iu` is read. So is a pattern
   whose option setting holds for every alternative of the lookahead, as
   `/(?i)(?=ab|a)\w+/`.
 * A lookahead past a dot, a type or a property repeated from zero sets no
   character PCRE2 looks for, and the solvers answer: `/^(?=.*x)b?X/i` was
   refused.
 * Reading what character a lookahead asserts takes time linear in the
   pattern: one of 4,000 alternatives under `i` took about two seconds, and
   takes a few hundredths of one.
 * Without `u`, PCRE2 looks for the first byte of a match, and for the last
   one a match must hold, in either case below 0xFF only: under
   ru_RU.KOI8-R, whose tables pair 0xFF with 0xDF, `/\xFF/i` finds nothing
   in `"\xDF"` without the JIT, and `/a\xFF/i` nothing in `"a\xDF"` with
   it. The solvers read both cases, and answered `/\xFF/i` and `/\xFF/`
   apart on `"\xDF"`, which neither finds without the JIT. For a
   target whose tables give 0xFF another case, as ru_RU.KOI8-R and
   fr_FR.ISO8859-15 do, a pattern that reads 0xFF and that case as one
   character is now one whose matches may be missed: `intersection()`
   still answers that two patterns have no string in common, and
   `subsetOf()` that its strings are all another's, and `equivalent()`,
   `language()`, `compile()`, `acceptsPrefix()`, `nfa()` and
   `matchEquivalent()` refuse it. PCRE2 compiles `[\xFF\xDF]` as 0xFF
   looked for alone there, and `[\xDF\xFF]`, the same set, as 0xDF looked
   for in either case: `/a[\xFF\xDF]/` finds nothing in `"a\xDF"` where
   `/a[\xDF\xFF]/` finds it, and `rewritesAlikeInPlace()` and
   `runsOfEveryCall()` held them alike. For such a target `readAlike()`,
   `rewritesAlikeInPlace()` and `runsOfEveryCall()` prove nothing of a
   pattern that names the byte 0xFF, and the pattern is kept as written.
 * `equivalent()` and `subsetOf()` try the least string of a pattern first:
   where the other one does not match it, it is the least that tells them
   apart, and no DFA is built. Matched whole, `/[ab]*a[ab]{25}/` and
   `/[ab]*b[ab]{25}/` differ on 26 `a` and on `b` before 25 `a`, where their
   DFA passed the 10,000-state limit and the comparison was refused, and
   `/(a|b)*a(a|b){12}/` and `/(a|b)*b(a|b){12}/` are told apart in 8 MB, where
   the comparison took 230 MB to give up.
 * Without `u`, under a target that names no locale but C,
   `matchEquivalent()`, `equivalent()`, `intersection()` and `subsetOf()`
   refuse a possessive quantifier, or an atomic group, proven on a byte past
   ASCII against `\w`, `\s`, their negations, a POSIX class, or a class
   under `i` that holds some of the letters and the bytes past ASCII but not
   all: PHP hands PCRE2 the tables of the locale a program sets, and under
   en_IE.ISO8859-1 `/c\xE9++b?\w/` finds nothing in `c\xE9\xE9`, where
   `/c\xE9+b?\w/` finds it whole. `[^.]++\.` under `i`, as a route host
   compiles, is still read. A target that names its locale is read under
   its tables.
 * PCRE2 makes a dot or `\N` repeated some number of times possessive
   before `\R`, and `\R` repeated before a dot or `\N`, lazy ones too, as
   if `\R` took no character the dot takes, under every newline convention
   but `(*ANY)`: `/^.*\R\z/` finds nothing in `"a\r"`, `/^(.*)\R\z/` and
   `/^.*(\R)\z/` neither, and `/^\R?.\z/` nothing in `"\r"`, with and
   without the JIT, from PCRE2 10.39 to 10.49, where `/^[^\n]*\R\z/`,
   `/^(?:.)*\R\z/` and `/^(?:\R)?.\z/` find them. `/^.*\R\z/` and
   `/^[^\n]*\R\z/` were proven to match the same strings, and `/x.*\R/`
   and `/x[^\n]*\R/` to read alike. It makes `\R` repeated before `\s`
   possessive too, under every convention: `/^\R+\s\z/` finds nothing in
   `"\r\r"`, where `/^(?:\R)+\s\z/` finds it, and the optimizer rewrote
   `/(?:\R)+\s/` to `/\R+\s/`; under `u` it does so only for an ASCII
   option, `(?aS)`, and such a pattern is refused there too. `equivalent()`, `intersection()`, `subsetOf()`, `language()` and
   `compile()` now refuse a pattern that holds such a repeat, with the
   other one right after it, past the end of the groups it stands in, into
   the groups that follow, or past what may match nothing; `readAlike()`,
   `rewritesAlikeInPlace()` and `runsOfEveryCall()` read it like no other
   pattern. `readAlike()` reads two patterns apart where one may end with
   such a repeat, start with a dot or `\s` or match nothing, and they write
   that end apart: spliced between `\R?` and a dot, `[0-9]*` finds `"\r"`
   and `\d*` nothing, as PCRE2 reads past the second alone. `/.[0-9]/` and
   `/.\d/` still read alike, and so do `(?:a?)` and `a?`: a group that
   does not repeat reads as its body there. A repeat counted once, `.{2}\R`, one a
   character follows first, `.*a\R`, and a dot under `s`, which takes every
   character, `/^.*\R\z/s`, are read as before. An `(?s)` set in a branch of
   a conditional, in a `DEFINE` group or in a script run ends with it, as
   it does in PCRE2: the dot of `/^(a)?(?(1)(?s)x|y).*\R\z/` is a plain one.
 * Without `u`, PCRE2 makes a repeat of the byte 0xFF possessive before
   `\w`, and a repeat of `\w` possessive before that byte, lazy ones too,
   as if 0xFF were no word character, whatever the tables say: under
   fr_FR.ISO8859-1, where `\w` takes 0xFF, `/\xFF+\w/` finds nothing in
   `\xFF\xFF` and `/\w+\xFF/` nothing in `a\xFF\xFF`, with and without the
   JIT, in PCRE2 10.49, where `/\xFF+[\w]/`, `/(?:\xFF)+\w/` and
   `/[\w]+\xFF/` find them. `/\xFF+\w/` and `/\xFF+[\w]/` were proven to
   write the same `$matches`, and to match the same strings, and
   `/(?:\xFF)+\w/` to read like `/\xFF+\w/`. `matchEquivalent()`,
   `equivalent()`, `intersection()`, `subsetOf()`, `language()` and
   `compile()` now refuse a pattern with such a repeat, of the byte, of a
   class that names it, or of U+0178, which folds to it under UTF, with
   `\w` outside a class, or that byte, anywhere after it or anywhere in a
   group counted twice or more around it, whose next round PCRE2 compiles
   after it: under fr_FR.ISO8859-1 `/(?:\w\xFF+){2}/` finds nothing in
   `a\xFF\xFF\xFF`, where `/(?:\w(?:\xFF)+){2}/` finds it. Such a
   pattern no longer reads like another, unless the target names a locale
   whose tables leave 0xFF out of `\w`. A target that names no locale but
   C may run under any, and is refused too. `readAlike()`, which reads two
   patterns as text spliced into a larger one, no longer reads alike a
   pattern that holds `\w` outside a class, or that byte, under the same
   targets: the text around it may hold the other. `/[\w]+/` and `/\w+/`
   read alike, yet under fr_FR.ISO8859-1 `/(?P<a>[\w]+)(?P<b>\xFF)/`, as a
   router splices two requirements, finds `a\xFF\xFF` where
   `/(?P<a>\w+)(?P<b>\xFF)/` finds nothing. PCRE2 likewise makes a repeat
   of `\h` or `\v` possessive before `\S`, and a repeat of `\S` before
   `\h`, `\v` or `\R`, lazy ones too, as if they shared no character, yet
   `\S` takes 0x85 and 0xA0, which C's tables leave out of `\s`, and under
   `(*UTF)` without UCP the characters of `\h` and `\v` past 0xFF:
   `/^\v+\S\z/` finds nothing in `\x85\x85` and `/^\S+\h\z/` nothing in
   `a\xA0`, with and without the JIT, from PCRE2 10.39 to 10.49, where
   `/^(?:\v)+\S\z/` and `/^[\S]+\h\z/` find them. `/^\v+\S\z/` and
   `/^(?:\v)+\S\z/` were proven to write the same `$matches`, and the
   optimizer rewrote the second to the first. Such a pattern is refused,
   and reads like no other, as one with 0xFF is, unless the target names a
   locale whose tables hold the byte in `\s`; `u` and `(*UCP)` are read,
   but under `(?aS)` or `(?a)`, and so is `\R` repeated before `\S`.
   `readAlike()` no longer reads alike, under the same targets, a pattern
   that may start with `\S`, `\h`, `\v` or `\R` outside a class, or end
   with a repeat of `\S`, `\h` or `\v`: `/(?P<a>[\S]+)(?P<b>\h)/` finds
   `a\xA0` where `/(?P<a>\S+)(?P<b>\h)/` finds nothing.
 * A repeat of a Unicode property before another one PCRE2 holds apart,
   though the two share a character, is refused, and such a pattern no
   longer reads like another: PCRE2 makes the repeat possessive, `\w`, `\s`
   and `\D` being properties under `u`. `/^\w+\p{Pc}$/u` finds nothing in
   `a_`, with and without the JIT, from PCRE2 10.35 to 10.50, and was proven
   to write the `$matches` of `/^\w+[\p{Pc}]$/u`, which finds it. So are
   `\s` beside `\p{Cf}`, `\p{Xan}` beside `\P{L&}` and, for a target of
   these releases, `\w` beside a mark or a connector written out from
   10.43, two different scripts from 10.40, `\p{Xan}` beside `\P{Lu}`,
   `\P{Ll}` or `\P{Lt}` under `i` from 10.45, and two refused properties of
   one kind, `\P{L}+\P{N}`, before 10.50. A property beside its own refusal,
   `\p{Greek}+\P{Greek}`, is read. The pattern is read a little wider than
   PCRE2 reads it: `/^\w+a?\p{Pc}$/u` and `/^\p{Hebrew}+\p{Thai}$/u`, which
   the engine runs as written, are refused too, and the page on the logic
   solver lists the others. `readAlike()` no longer reads alike two patterns
   that write otherwise an end where such an item stands, `[\w]+` and `\w+`
   under `u`, but for a start where `\S` may be read too, `\w?\S` and
   `[\w]?\S`.
 * What follows each repeat of a pattern is read once for all of them where
   a group that may be skipped decides which ones PCRE2 makes possessive:
   a long run of optional items beside such a group, `(?:b)?+a?a?a?…`, took
   the square of its length to translate.
 * `matchEquivalent()` no longer proves `/(?:a$)*\n/` to write the
   `$matches` of `/\n/`, where `preg_match()` takes `a\n` at 0 for the one
   and `\n` at 1 for the other, and the optimizer no longer offers such a
   rewrite.
 * `equivalent()`, `intersection()`, `subsetOf()`, `language()` and
   `compile()` read `^` and `$` under `m`, and `$` and `\Z`, under `(*CR)`,
   `(*NUL)`, `(*CRLF)`, `(*ANYCRLF)` and `(*ANY)` as PCRE2 does, where they
   were refused: a line ends at `\r` under the first, at NUL under the
   second, at `\r\n` and at neither character alone under the third, and
   under the last two at a `\r`, a `\n` or both together, under `(*ANY)`
   at the vertical tab, the form feed and NEL too, and at U+2028 and U+2029
   under `/u`. `^` then holds between a `\r` and a `\n`:
   `/(*ANYCRLF)\r^\n/m` matches `"\r\n"`, where `/(*CRLF)\r^\n/m` matches
   nothing, and `/(*CRLF)a$/` matches `"a\r\n"` and not `"a\r"`.
 * A search under `(*CRLF)`, `(*ANYCRLF)` or `(*ANY)` that may find a match
   only from between a `\r` and the `\n` after it is refused: PCRE2 skips
   that start where the pattern writes neither, and after its first try
   where a `^` under `m` or a `.*` leads it, which the JIT does not always
   do. `/(*CRLF)(?<=\s)\s/` was read as finding `"\n"` in `"\r\n"`, where
   `preg_match()` finds nothing; the whole string is still read. A pattern
   that spells no `\r` nor `\n`, read as bytes, that matches one character
   or none, and whose classes each hold both or neither, goes past that
   start with the JIT and without, from PCRE2 10.39 to 10.49, and is read
   so: `/(*CRLF)(?<=\s)\s/` and `/(*ANYCRLF)\s\z/` as finding nothing in
   `"\r\n"`, `/(*ANYCRLF)^$/m` as finding no empty line in `"x\r\n"`. With
   two characters the JIT looks for the second, and `/(*ANYCRLF)\sa/`,
   which finds `"\na"` in `"\r\na"` with it and nothing without, stays
   refused.
   `matchEquivalent()` refuses a pattern under `(*ANYCRLF)` or `(*ANY)` that
   may match empty or start with a `\n`: `/(*ANYCRLF)\sa/` was proven to
   write the `$matches` of `/(*ANYCRLF)\sa|[^\s\S]\n/`, where without the
   JIT the one finds nothing in `"\r\na"` and the other `"\na"`. A pattern
   that writes a `\r` or a `\n` as a character of its own, in a class too
   (one of its characters or either end of a range, `[\r\n]`, `[^a\n]`,
   and not `[^\n]`, which PCRE2 reads as one character negated), and that
   no `^` nor `.*` leads, is searched from every start, with the JIT and
   without, and is read as written: `compile()` reads `/(*ANYCRLF)\na/`
   and `/(*ANYCRLF)[\r\n]a/` as finding a match in `"\r\na"`, and
   `matchEquivalent()` proves `/(*ANYCRLF)\sa|[^\s\S]\n/` writes the
   `$matches` of `/\sa/`. `matchEquivalent()` reads a pattern under
   `(*CRLF)` that holds no dot nor `\N`, where it refused every one.
   `readAlike()` and the check of a rewrite hold two spellings alike only
   where both are surely searched from the same starts:
   `/(*ANYCRLF)\n{0}\s\z/` was rewritten to `/(*ANYCRLF)\s\z/`, where the
   first finds the `\n` of `"\r\n"` and the second nothing, and
   `/(*ANYCRLF)(?:.)*\n/` to `/(*ANYCRLF).*\n/`, which finds nothing there.
   The optimizer keeps such a pattern as written, and one of two characters
   or more that spells neither and may start with a `\n`, whose starts the
   JIT chooses: the JIT of PCRE2 10.49 finds `"\n1a"` in `"\r\n1a"` with
   `/(*ANYCRLF)\s\da/` and nothing with `/(*ANYCRLF)\s[0-9]a/`.
 * `equivalent()`, `intersection()`, `subsetOf()`, `language()` and
   `compile()` read a dot and `\N` under `(*CRLF)` as PCRE2 does: each
   takes a `\r` and a `\n` alone, and not the `\r` a `\n` follows.
   `/(*CRLF)a.\n/` was read as matching `"a\r\n"`, where `preg_match()`
   finds nothing. Such a dot inside a lookaround is refused. A dot there
   reads like no class of every character, and unlike the dot under `s`:
   `readAlike()` and the check of a rewrite held `/(*CRLF)a./` and
   `/(*CRLF)a./s` to run alike, where the first finds nothing in `"a\r\n"`
   and the second finds `"a\r"`.
 * `matchEquivalent()` refuses a newline convention other than `\n`, such as
   `(*CR)`, where `$` or `\Z` reads it, as `equivalent()` does:
   `/(*CR)a$/` was proven to write the `$matches` of `/a$/`, where
   `preg_match()` finds nothing in `a\n` with the one and `a` with the other.
   The lint no longer calls the lazy marker of `/(*CR)a\r*?(?:$|b)/` useless.
   The last convention the options name holds: `/(*CR)(*LF)a$/` is read.
 * `equivalent()`, `intersection()` and `subsetOf()` refuse a newline
   convention other than `\n` under an inline `(?m)` as under `/m`:
   `/(*CR)(?m)^a/` was proven equivalent to `/(?m)^a/`, where `preg_match()`
   finds `a` in `\ra` with the one and nothing with the other. `compare` no
   longer passes them.
 * `equivalent()`, `intersection()`, `subsetOf()` and `matchEquivalent()`
   refuse `(*NOTEMPTY)` and `(*NOTEMPTY_ATSTART)`, which refuse an empty
   match without the JIT and which PHP's JIT ignores: `/(*NO_JIT)(*NOTEMPTY)a?/`
   was proven alike `/a?/`, where `preg_match()` finds no match in `b` with
   the one and `""` with the other.
 * `matchEquivalent()` counts the groups of a body repeated no time, `{0}`:
   `/(?<x>a){0}b/` was proven to write the `$matches` of `/b/`, where
   `preg_match_all()` writes an empty group `x` for the one and none for the
   other. A group it cannot number there, inside a `(*scs:...)`, is refused.
 * `equivalent()` and `matchEquivalent()` refuse an anchor, an assertion or a
   lookaround in a group repeated no time, which PCRE2 still reads to choose
   where it tries a match: `/(?:x|(?=a)){0}\w/` was proven alike `/\w/`, where
   `preg_match()` finds no match in `\tb` with the one and `b` with the other.
   `matchEquivalent()` refuses a verb, a callout or a conditional there too, as
   it does anywhere else. The optimizer and the Infection judge no longer take
   such a pair as proven. Both solvers, in every method, refuse a dot repeated
   from zero without bound in an alternative after the first of such a
   group: PCRE2 passes over the first alternative alone and reads the second
   as what the pattern opens with, a dot repeated there making every match
   start at the start of the subject or of a line, so `/(?:x|.*){0}a/` finds
   nothing in `ba` from PCRE2 10.39 to 10.49, with the JIT and without, where
   `compile()` read it as `/a/`. A class that leaves out no character but the
   newlines counts as a dot, `[\s\S]*` and `[^\n]*`; `/(?:x|a*){0}a/` and
   `/(?:x|.+){0}a/` are still read.
 * The lookaround bodies of a pattern share one allowance: their states count
   together against `maxNfaStates` and `maxDfaStates`, and their work against
   one `maxTransitionsProcessed` budget, whose diagnostic names the
   `lookaround bodies` phase. A lookaround repeated by a quantifier is compiled
   once: `/(?:(?=a{99})){100}a{99}/` no longer builds a hundred automata.
 * The product of a pattern's automaton with its lookarounds reads each state
   on the classes of the alphabet, the characters that belong to the same
   sets, where it read every range, and counts each move against a
   `maxTransitionsProcessed` budget of its own, whose diagnostic names the
   `lookaround product` phase. Twelve lookaheads of Unicode classes,
   `/^(?=.*\p{Lu})(?=.*\p{Ll})(?=.*\p{N})...{12,}$/u`, are refused for
   `maxNfaStates` in 0.3 s where they took 39 s, none of it counted, and a
   password rule of six lookaheads is answered in 20 ms where it took 470 ms.
   A pattern whose determinization ran out of budget on the ranges the
   product had cut its transitions into can now be answered.
 * The determinization reads the moves of a state once for each class of the
   alphabet, the ranges every set of the automaton holds alike, where it read
   them once for each range, and the minimization splits its groups on one
   range of each such class. The automata are the same; the password rule
   `/^(?=.*\p{Lu})(?=.*\p{Ll})(?=.*\p{N})(?=.*\p{P}).{8,}$/u` compiles in
   0.3 s where it took 1.4 s, and with `.{12,}` or `.{16,}`, which ran out of
   the default budget, it is answered.
 * `Language::countOfLength()` and `size()` multiply once for each state a
   move leads to, however many ranges spell its characters, and leave out the
   states no string is accepted from: `size()` of `/[ab]{0,100}/` answers its
   31 digits in some 60 ms where it took 4.7 s, and the counts stay exact.
   `countOfLength()` of a negative length is `"0"`.
 * `rewritesAlikeInPlace()` fills at most 65,536 cells, across all the sites
   of the two patterns, when it pairs their parts by those both keep, and
   throws a `ComplexityException` past them: the optimizer keeps a pattern of
   six thousand optional parts behind a lookbehind as written instead of
   reaching a peak of nearly 1 GB to prove its rewrite.
 * `matchEquivalent()` counts at every state it adds against `maxNfaStates`,
   and counts building its alphabet against `maxTransitionsProcessed`: a
   literal of fifteen thousand distinct characters under `u` is refused in
   under a second instead of being compared for more than a minute, and one of
   a thousand reaches the default work budget.
 * `Language::strings()` and `nonMembers()` bound the search for each next
   string, a million steps and 50,000 remembered states for one length, and
   throw a `ComplexityException` past either: the second string of
   `/^(?:b|a{400})$/` took 6 seconds to find, `a{2000}` more than two
   minutes, and every state it remembered stayed in memory as long as the
   language did.
 * `matchEquivalent()` visits each state once past an end anchor:
   `/$(?:|)(?:|)…/` with thirty empty alternations answers at once instead
   of walking 2^30 paths.
 * `TrivialMatchClassifier::classify()` stops at 5,000 bytes, as
   `matchedLiteral()` does, while it combines the strings of a sequence: a
   pattern of twenty nested `(?:…){4}` around `a`, 4^20 bytes spelled out, no
   longer exhausts memory, and the answer is `null`.
 * `(?-r)` and `(?^)` lift the restriction `(*CASELESS_RESTRICT)` sets, which
   the solver read as in force all through the pattern:
   `/(*CASELESS_RESTRICT)^(?-r:k)$/iu` matches the Kelvin sign, U+212A, and
   was said to match what `/(*CASELESS_RESTRICT)^k$/iu` does.
 * The solver reads `.`, the types, the properties and the POSIX classes under
   `i` with `r`: `/^\w\w*$/iur` and `/^\w+$/iur` were not compared, as `\w`
   holds `k` and `s`. `r` parts letters that are written, and these write none.
 * A class that holds `\D`, `\S`, `\W` or a negated POSIX class kept to ASCII
   beside another member, `[\Wk]` under `(?ia)`, is not known for a target the
   running PCRE2 reads otherwise than: up to 10.44 it may leave out what is past
   U+00FF, and an intersection with U+0660 was said to be empty for 10.50. Nor
   is `[:^ascii:]` beside another POSIX class: `[[:^ascii:][:ascii:]]` leaves
   out all of it there. Nor, without the properties of Unicode, is a negated
   type beside a property in a class of all but them:
   `/(*UTF)^[^\S\p{Nd}]$/` matches U+3000 up to 10.44 and not from 10.45 on.
 * `rewritesAlikeInPlace()` and `matchEquivalent()` read each node of a
   pattern and each set of characters once to tell whether two patterns are
   built alike, however many nodes hold the set and however deep the node
   is: a set was written out again for each `\w` of the pattern, some 0.6 MB
   each time under `u`, and a group again at each level around it.
 * `matchEquivalent()` throws a `ComplexityException` where it would prove two
   patterns alike and the JIT of the target may read them apart, one being no
   other spelling of the other: `/aaaa(?:[\pL])?/` and `/aaaa[\pL]?/`, of which
   the JIT finds the first alone in `aaaa` up to PCRE2 10.50, and
   `/(?:19|1)(?:\d)+99/` and `/(?:19|1)\d+99/` for PCRE2 10.35 to 10.42 on
   `1999`, were called equivalent. A counter-example is still given, and so
   is a proof for a property in no class, as of `/aaaa(?:\pL)?/` and
   `/aaaa\pL?/`, which the JIT reads alike.
