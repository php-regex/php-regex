---
description: "The facts PatternInfo reads from a pattern — capture counts, names, limits, anchors, match lengths — and the PHP and PCRE2 versions it is valid on."
head_title: "The facts PCRE2 computes on a pattern"
---

# Pattern Info and Compatibility

PCRE2 computes a handful of facts on every compiled pattern, through
`pcre2_pattern_info()`: how many groups it captures, their names, the highest
group a back reference names, the limits the pattern asks for. PHP exposes
none of them. `Regex::info()` reads them from the pattern alone, with the
length and the anchoring of what the pattern matches and whether it is sure
to match, and
`Regex::compatibility()` says on which PHP versions and PCRE2 releases the
pattern is valid at all.

<div class="page-filter">
  <label class="visually-hidden" for="page-filter-input">Filter the pattern info reference</label>
  <input type="search" id="page-filter-input" data-unit="sections" data-unit-level="any" placeholder="Filter by field — e.g. delimiters, flags, captures" autocomplete="off" spellcheck="false">
  <span class="page-count"></span>
</div>
<p class="page-empty" role="status" hidden>Nothing matches that filter — try a shorter fragment, or press Escape to see the whole page again.</p>

```php
use PHPRegex\Toolkit\Regex;

$info = Regex::create()->info('/^(?<year>\d{4})-(?<month>\d\d)$/D');

$info->captureCount;   // 2
$info->names;          // ['month' => [2], 'year' => [1]]
$info->minMatchLength; // 7
$info->maxMatchLength; // 7
$info->anchoredStart;  // true
$info->anchoredEnd;    // true
```

A static analysis extension needs only `php-regex/regex-parser` (PHP 8.1+ with
`ext-mbstring`): the analyzer and its result live there. Until the 2.0.0 tag
publishes the split packages, install through the monorepo — see the
[Quick Start](../quick-start.md). It reads a tree the parser built:

```php
use PHPRegex\Parser\Analysis\PatternInfoAnalyzer;
use PHPRegex\Parser\RegexParser;

$regex = RegexParser::create()->parse('/(*LIMIT_MATCH=100)(*LIMIT_MATCH=50)(*CRLF)a\R/');
$info = (new PatternInfoAnalyzer())->analyze($regex);

$info->matchLimit; // 50: the last setting wins
$info->newline;    // NewlineConvention::CrLf
$info->bsr;        // null: the pattern does not say what \R matches
```

`PatternInfoAnalyzer` reads the tree as written, and does not validate it: a
pattern the validator refuses still gets an answer. `Regex::info()` validates
first, at the facade's target, and throws what `validate()` refuses: the
exception `parse()` throws, or a `SemanticErrorException` carrying the
validation error and its code. On PHP 8.5, which refuses `\K` in a
lookaround, `Regex::create(['php_version' => '8.5'])->info('/(?<=a\Kb)c/')`
throws a `SemanticErrorException` whose code is `regex.keep.inLookaround`.

The same rule needs only the parser: `PatternInfoAnalyzer::analyzePattern()`
takes a `RegexParser` and a pattern, reads the facts at the parser's target,
and throws what `Regex::info()` throws.

```php
use PHPRegex\Parser\Analysis\PatternInfoAnalyzer;
use PHPRegex\Parser\RegexParser;

$info = PatternInfoAnalyzer::analyzePattern(RegexParser::create(), '/^(?<year>\d{4})-(?<month>\d\d)$/D');

$info->names; // ['month' => [2], 'year' => [1]]
```

Which lookbehinds PCRE2 measures depends on its release, and so does
`maxLookbehind`: `PatternInfoAnalyzer` reads it for the target it is given,
the running PHP's PCRE2 when none is, and `Regex::info()` gives it the
facade's target. `alwaysMatches` reads the classes of that target too:
`/^[\p{Lu}\P{L&}]*$/iu` matches any valid subject from 10.45 on, and not `a`
before. The other facts of one tree are the same for every target, and the
tree is the one of the target the parser was given: `/a{,3}/` is the text
`a{,3}` before 10.43, five characters long, and up to three `a` from then on.

```php
use PHPRegex\Parser\PcreTarget;

$regex = RegexParser::create(['php_version' => '8.0', 'pcre_version' => '10.33'])->parse('/(?<=(?=(?<=abcd)))/');

(new PatternInfoAnalyzer(new PcreTarget(80000, '10.33')))->analyze($regex)->maxLookbehind; // 0
(new PatternInfoAnalyzer(new PcreTarget(80000, '10.34')))->analyze($regex)->maxLookbehind; // 4
```

The lookbehinds of one pattern are measured over 10,000 branches at most. No
pattern PCRE2 compiles gets that far, as it gives up past 2,001 branches
measured, and `analyzePattern()` refuses such a pattern with
`regex.lookbehind.tooComplex`. `analyze()` reads the tree without judging it:
on one of these patterns, the lookbehinds past that point count for nothing in
`maxLookbehind`.

## The facts

`PatternInfo` is a read-only value; its constructor is internal. Its facts fall
into two groups.

**Exact facts** equal what PCRE2 reports for the same pattern. A difference is
a bug, fixed in a patch release.

| property | type | meaning |
|---|---|---|
| `captureCount` | `int` | The number of capturing groups, as PCRE2 numbers them: the branches of a branch reset `(?\|...)` share their numbers, so `(?\|(a)\|(b)(c))` has 3; under `n` only named groups capture |
| `names` | `array<string, list<int>>` | Each group name, sorted, with the group numbers it names, ascending. A name is given to several groups under `J` or `(?J)`: `(?J)(?<n>a)\|(?<n>b)` gives `['n' => [1, 2]]` |
| `maxBackreference` | `int` | The highest group number a back reference, a named back reference or a condition can name, `0` for none: `\1`, `\g{-1}`, `\k<n>`, `(?P=n)`, `(?(2)...)`, `(?(<n>)...)`. A name shared by several groups counts its highest. A recursion or a subroutine call is not a reference: `(?1)(a)` gives `0`. As in PCRE2, a named recursion condition `(?(R&n)...)` counts and a numbered one `(?(R1)...)` does not, unless a group is named `R1`: the condition then tests that group and counts it, `(a)(?<R1>x)?(?(R1)b\|c)` gives `2` |
| `usesBackslashC` | `bool` | Whether the pattern holds `\C`, the escape that matches one byte even in UTF mode |
| `matchLimit` | `?int` | The `(*LIMIT_MATCH=n)` the pattern asks for, `null` when it asks for none |
| `depthLimit` | `?int` | The `(*LIMIT_DEPTH=n)` it asks for, `(*LIMIT_RECURSION=n)` being the older name of the same setting |
| `heapLimit` | `?int` | The `(*LIMIT_HEAP=n)` it asks for |
| `newline` | `?NewlineConvention` | The newline convention a leading `(*CR)`, `(*LF)`, `(*CRLF)`, `(*ANY)`, `(*ANYCRLF)` or `(*NUL)` sets, `null` when the pattern sets none |
| `bsr` | `?BsrConvention` | What `\R` matches, as a leading `(*BSR_ANYCRLF)` or `(*BSR_UNICODE)` sets it, `null` when the pattern does not say |

When a pattern sets a limit, a newline or a `\R` convention more than once,
the last setting wins, as in PCRE2: `(*LIMIT_MATCH=100)(*LIMIT_MATCH=50)`
asks for 50, and `(*CR)(*LF)` sets `LF`.

The limits are requests. PHP passes `pcre.backtrack_limit` to PCRE2 as its
match limit and `pcre.recursion_limit` as its depth limit, and PCRE2 lets a
pattern lower a limit the caller set, never raise it: with
`pcre.backtrack_limit` at 100, `(*LIMIT_MATCH=1000000)` still stops at 100.

`NewlineConvention` and `BsrConvention` are string-backed enums in
`PHPRegex\Parser`; their values are the names of the options (`CRLF`,
`ANYCRLF`, `UNICODE`). A minor release may add a case.

**Sound bounds** hold for every match, but may be looser than the truth. A
minor release may narrow them, with `PatternInfoAnalyzer::ANALYSIS_VERSION`
raised: a pattern may then get a tighter length range, or a proven anchor it
did not have.

| property | type | meaning |
|---|---|---|
| `minMatchLength` | `int` | The fewest characters `$matches[0]` holds: code points in UTF mode (`u` or `(*UTF)`), bytes otherwise |
| `maxMatchLength` | `?int` | The most characters `$matches[0]` holds, in the same unit; `null` when unbounded, or not proven bounded |
| `maxLookbehind` | `int` | The longest branch of the lookbehinds PCRE2 measures at the target, in the same unit, `0` for none |
| `anchoredStart` | `bool` | `true` when proven: every match attempt is tied to where the search starts |
| `anchoredEnd` | `bool` | `true` when proven: every successful match ends at the end of the subject |
| `alwaysMatches` | `bool` | `true` when proven: `preg_match()` never returns `0`, whatever the subject, when the search starts at offset 0 |
| `alwaysMatchesFromAnyOffset` | `bool` | `true` when proven: `preg_match()` never returns `0`, whatever the subject and the offset within it |

The unit follows the mode: `/é{2}/u` has a length of 2, and `/é{2}/` of 3,
as without `u` the `é` is two bytes and `{2}` repeats the second.

A length past `PHP_INT_MAX`, which the parser takes and PCRE refuses as too
large, as in `/(?:(?:(?:(?:a{65535}){65535}){65535}){65535}){65535}/`, gives a
`minMatchLength` of `PHP_INT_MAX` and a `maxMatchLength` of `null`.

`$info->minMatchLength === 0` says the pattern is not proven to need a
character: it may match the empty string. Any other value is proven.

The lengths describe `$matches[0]`, not the subject. When the pattern holds
`\K`, `$matches[0]` starts where the last `\K` stood, so `minMatchLength` is
`0` and `maxMatchLength` stays the longest text the match consumes. A `\K`
inside a lookbehind starts `$matches[0]` before that text:
`preg_match('/(?<=a\Kb)c/', 'abc', $m)` gives `$m[0] === 'bc'`, so a pattern
holding both `\K` and a lookbehind has a `maxMatchLength` of `null`.

`anchoredStart` has PCRE2's meaning: the `A` modifier, or each top-level
alternative whose first item is `\A`, `\G`, or `^` outside multiline mode,
looking inside groups and inside repeats that run at least once. As in PCRE2,
an option setting such as `(?i)`, a comment, a `(?(DEFINE)...)` group and the
options a pattern opens with are not items, while every other group is one,
even an empty one: `/(?i)\Aa/` is anchored, `/(?:)\Aa/`, `/()\Aa/`,
`/(?i:)\Aa/` and `/(?:(?i))\Aa/` are not. A `\b` or a lookaround before the
anchor is an item too. It says where every attempt starts, not that there is
one match: `preg_match_all()` finds two matches of `/\Ga/` and of `/a/A` in
`aab`, each starting where the previous one ended. `\K` does not change it:
`/\Aa\Kb/` is anchored, though
`$matches[0]` starts at the `b`.

A `(*SKIP)` breaks the `A` modifier under the JIT, which PHP uses by default
(`pcre.jit=1`): when the attempt fails past it, the next attempt starts where
the `(*SKIP)` stood, `A` notwithstanding. `preg_match('/aa(*SKIP)b|a/A',
'aaa', $m, PREG_OFFSET_CAPTURE)` matches the `a` at offset 2, where the
interpreter (`pcre.jit=0`) finds no match. A caller sees what the engine does,
so when `A` alone anchors the pattern and it holds a `(*SKIP)` of any form,
`(*SKIP:name)` included, wherever it stands, `anchoredStart` is `false`. An
anchor on every alternative still holds: `/\Aaa(*SKIP)b|\Aa/A`, `^` outside
multiline mode and `\G` stay anchored, and `(*PRUNE)`, `(*COMMIT)` and
`(*THEN)` do not move the start.

`anchoredEnd` is true when each top-level alternative ends with `\z`, or with
`$` under `D` outside multiline mode: `/a$/D` is anchored at the end, `/a$/`
is not, as its `$` also matches before a final newline. The end item is the
last item of the alternative, not under a quantifier that allows zero, not
inside an assertion. A reachable `(*ACCEPT)` ends a match anywhere, so
`/a(*ACCEPT)b\z/` is not anchored at the end.

### A pattern sure to match

`alwaysMatches` is true when proven: a path through the pattern consumes
nothing and asserts nothing the engine could refuse, so `preg_match()` returns
`1` on every subject, never `0`. A static analysis tool then types
`preg_match()` as `1|false` instead of `0|1|false`, and `preg_match_all()` as
`int<1, max>|false`. The facts speak of `0` only: `false` stays with the
caller, for an invalid UTF-8 subject under `u`, a match limit or the JIT
stack.

```php
$info = Regex::create()->info('/(.*)/');
$info->alwaysMatches;              // true
$info->alwaysMatchesFromAnyOffset; // true

$info = Regex::create()->info('/^(.*)$/');
$info->alwaysMatches;              // false: preg_match('/^(.*)$/', "a\nb") returns 0
```

The two patterns differ by their anchors. `/(.*)/` matches an empty text
anywhere. `/^(.*)$/` needs the `.*` to reach the `$`, and `.` does not read a
newline without `s`: on `"a\nb"` the engine returns `0`. The fact is proven or
withheld, never guessed: a pattern that matches every subject by a route the
analyzer does not read is reported `false`, which stays sound.

The proven paths are: an empty pattern or group, a repeat allowed zero times
(`a*`, `a{0}`, `(?<n>a)?`), an alternative that is one of these (`/^$|a*/`,
`/(?|a|)/`), `\K`, and a `(?(DEFINE)...)` group; through a capturing, atomic
or branch reset group, and through a repeat that runs at least once
(`(a*)+`). Along the path, start anchors (`^`, `\A`, `\G`) or end anchors
(`$`, `\z`, `\Z`) are allowed, but not both: `/^a*/` and `/a*$/` are proven,
`/^a*$/` is not, as it fails on `"ab"`. The idiom `/^(.*)$/s`, a start
anchor, a repeat of every character of the mode (`.` under `s`, `[\s\S]`,
`\C` without `u`) and an end anchor, is proven too. A start anchor after
something that may have consumed text is not reached: an atomic group or a
possessive repeat does not give the text back (`/(?>a|)^/` and `/a?+^/` fail
on `"a"`), the idiom eats the subject (`/(^.*$){2}/s` fails on `"a"`), and
the fact does not read greed, so `/a*^/` is reported `false` though the
engine backtracks. A word boundary, a lookaround, a back reference, a
conditional, a subroutine call, a callout and a backtracking verb stop the
proof: `/(?=a)/` and `/\ba*/` fail on `""`, `/(a)?\1/` fails on an unset
group, `/(*FAIL)/` always fails; `/(?!a)/` matches every subject and is
reported `false`. A `(*COMMIT)`, `(*PRUNE)`, `(*SKIP)` or `(*THEN)` anywhere
in the pattern withholds both facts: the engine never tries the empty path
beside it, `/(?:a(*COMMIT)b)?/` fails on `"a"` and `/(*COMMIT)a|/` on `""`.

`alwaysMatchesFromAnyOffset` is true when the path asserts no start anchor:
`preg_match($p, $s, $m, 0, $n)` with `$n <= strlen($s)` never returns `0`
either. `/(.*)/` and `/(.*)$/` are proven from any offset, as the scan reaches
the end of the subject where `$` holds; `/^(.*)/` and `/^(.*)$/s` are not, as
`^` fails at offset 1 on `"ab"`, and so does `^` under `m` at every offset
past 0 on `"ab"`. `\G` is read as a start anchor, though it holds at the
offset: `/\Ga*/` is proven at offset 0 only. Past the end of the subject the
engine returns `false`, outside the facts.

Under the `A` modifier the attempt is tied to the offset, so the scan does not
reach the end of the subject: `/a*$/A` returns `0` on `"ab"` and is not
proven, where `/a*/A` and `/^a*/A` are. A pattern opening with `(*NOTEMPTY)` or
`(*NOTEMPTY_ATSTART)` refuses the empty match the paths prove, and is never
proven: the interpreter (`pcre.jit=0`) and `pcre2test` return `0` on `""`, where
the JIT, PHP's default, ignores both options and returns `1`; a fact must hold
under both.

## Mapping to `pcre2_pattern_info()`

The names are PHPRegex's own because some of PCRE2's would mislead: its
`MINLENGTH` is a lower bound on the subject's length, not on the match's.
This table maps each fact to the PCRE2 item and to the line `pcre2test` prints
under `/I`, and says where the two differ.

| `PatternInfo` | `PCRE2_INFO_*` | `pcre2test /I` line | difference |
|---|---|---|---|
| `captureCount` | `CAPTURECOUNT` | `Capture group count` | none |
| `names` | `NAMETABLE`, `NAMECOUNT`, `NAMEENTRYSIZE` | `Named capture groups` | an array keyed by name instead of PCRE2's packed table, each name's numbers ascending: PCRE2 lists a duplicate name's numbers in the order it met them, `b 2` then `b 1` for `(?J)(?\|(x)(?<b>y)\|(?<b>z))`, given here as `['b' => [1, 2]]` |
| `maxBackreference` | `BACKREFMAX` | `Max back reference` | none |
| `usesBackslashC` | `HASBACKSLASHC` | `Contains \C` | none |
| `matchLimit` | `MATCHLIMIT` | `Match limit` | `null` where PCRE2 answers `PCRE2_ERROR_UNSET` |
| `depthLimit` | `DEPTHLIMIT` (`RECURSIONLIMIT`, its older name) | `Depth limit` | `null` where PCRE2 answers `PCRE2_ERROR_UNSET` |
| `heapLimit` | `HEAPLIMIT` | `Heap limit` | `null` where PCRE2 answers `PCRE2_ERROR_UNSET` |
| `newline` | `NEWLINE` | `Forced newline is ...` | `null` when the pattern sets none, where PCRE2 answers the default of the build |
| `bsr` | `BSR` | `\R matches ...` | `null` when the pattern does not say, where PCRE2 answers the default of the build |
| `minMatchLength` | `MINLENGTH` | `Subject length lower bound` | `MINLENGTH` bounds the subject: `(?=a)b?` gives 1 there, as the lookahead needs an `a`, and `0` here, as `$matches[0]` may be empty. `MATCHEMPTY` (`May match empty string`) is close to `minMatchLength === 0` |
| `maxMatchLength` | none | none | PCRE2 does not compute it |
| `maxLookbehind` | `MAXLOOKBEHIND` | `Max lookbehind` | PCRE2 also counts the character `\b`, `\B` and `\A` look back at: `\bx` gives 1 there and `0` here. A group repeated zero times inside a lookbehind is read as PCRE2 10.43 and later read it, whatever the target: `(?<=(?:a\|bc){0})x` gives `0`. As PCRE2, it leaves out a lookbehind that PCRE2 never measures, inside a lookbehind: after a `(*ACCEPT)` or a `(*FAIL)` that ends its branch, `(?<=(*ACCEPT)(?<=abcd))` giving `0`; in a DEFINE group from 10.35, `(?<=(?(DEFINE)(?<=abcd)))` giving `0`; in a lookahead before 10.34, `(?<=(?=(?<=abcd)))` giving `0` on 10.33 and `4` from 10.34. Before 10.34 PCRE2 reports the longest branch it measured for a lookbehind, of a group in it or of a group it calls too, and so does `maxLookbehind` for such a target: `(?<=(?:abc\|xyz){0}d)` gives `3` on 10.33 and `1` from 10.34. For a DEFINE group in a lookbehind, or one that opens with a group, on 10.32 to 10.34, see [the known differences](../concepts/pcre.md#known-differences) |
| `anchoredStart` | `ALLOPTIONS` holding `PCRE2_ANCHORED` | `Overall options: anchored` | PCRE2 also anchors a pattern starting with `.*` under `s`, and drops an item repeated zero times before the anchor; neither is modelled: `/.*a/s` and `/(?:a){0}\Ab/` are anchored there and not here. PCRE2 reports `A` with a `(*SKIP)` as anchored, which the JIT does not honour (above); `false` here. A `true` here is always anchored in PCRE2 |
| `anchoredEnd` | none | none | PCRE2 does not infer it; `PCRE2_ENDANCHORED` is a compile option, not a fact |
| `alwaysMatches`, `alwaysMatchesFromAnyOffset` | none | none | PCRE2 does not infer them; `MATCHEMPTY` (`May match empty string`) says the pattern may match an empty text, not that it always matches: `/(?=a)/` may match empty and fails on `""` |

The first code unit, the starting code units and the last required code unit
(`FIRSTCODEUNIT`, `FIRSTBITMAP`, `LASTCODEUNIT`) are not offered: PCRE2's
answers change between releases. `RequiredLiteralAnalyzer` lists the literals
every match holds (see [Prefilters](prefilters.md)). The sizes (`SIZE`,
`FRAMESIZE`, `JITSIZE`) and the options (`ALLOPTIONS`, `ARGOPTIONS`) depend on
the build or on the compile call, not on the pattern.

## Compatibility: where a pattern is valid

`Regex::compatibility()` runs the validator on the pattern at every PHP
version a rule of the library changes at, each with every PCRE2 release from
10.40 to the newest the library knows a change in. The target of the facade
does not matter. A Unicode property name in `\p{...}` or `\P{...}` is judged
at each point by the names of that point's PCRE2 release, which the library
holds for every release from 10.40; the running engine is asked only at the
point that is that engine.

```php
use PHPRegex\Toolkit\Regex;

$compatibility = Regex::create()->compatibility('/(?<=a\Kb)c/');

$compatibility->isValidEverywhere();      // false
count($compatibility->verdicts());        // 190
count($compatibility->invalidVerdicts()); // 38

$verdict = $compatibility->invalidVerdicts()[0];
$verdict->target->phpVersionId;           // 80500
$verdict->target->pcreVersion;            // '10.32'
$verdict->validation->errorCode;          // ErrorCode::KeepInLookaround
$verdict->validation->offset;             // 10
```

`PHPRegex\Parser\Validation\CompatibilityChecker::check()` gives the same
answer from `php-regex/regex-parser` alone. Each point is judged under the
locale, nesting depth and limits of the facade: `compatibility()` hands its
parser to the checker, `new CompatibilityChecker($parser)`, which judges each
point with `$parser->withTarget()`. Without a parser the checker reads the
defaults, under the runtime's locale. Where a verdict follows the locale, as
the size of a class of two bytes that are each other's case does, the matrix
follows it too:

```php
use PHPRegex\Toolkit\Regex;

// é and É are one caseless character under Latin-1 from PCRE2 10.34, a class under C.
$pattern = '/(?:[\xe9\xc9]){8000}/';

$latin1 = Regex::create(['locale' => 'fr_FR.ISO8859-1'])->compatibility($pattern);
$latin1->isValidEverywhere();               // false: PCRE2 10.32 and 10.33 find it too large
$latin1->verdicts()[2]->target->pcreVersion; // '10.34', on PHP 7.3
$latin1->verdicts()[2]->validation->isValid; // true

$c = Regex::create(['locale' => 'C'])->compatibility($pattern);
count($c->invalidVerdicts()) === count($c->verdicts()); // true: too large at every point
```

`verdicts()` holds one `TargetVerdict` per point of the matrix, ordered by PHP
version, then by PCRE2 release. Each carries its `PcreTarget` and the
`ValidationResult` the validator gave there, with its error code and offset.
`invalidVerdicts()` keeps the ones that refuse the pattern, in the same order.

Today the matrix is 190 points: PHP 7.3, 7.4, 8.0, 8.1, 8.2, 8.3, 8.4,
8.4.25, 8.5 and 8.5.10, each with PCRE2 10.32 to 10.50. Below 10.39 a release
is judged with the 10.39 rules but for the changes the library names (see
[What changed in which release](../concepts/pcre.md#what-changed-in-which-release)). Every PHP is paired with every release,
because PHP may be built against the PCRE2 of the system instead of the one it
bundles. A PCRE2 newer than every release the library knows is judged with
the rules of the newest one it knows.

**The matrix widens.** Each PHP version or PCRE2 release whose rules the
library learns adds points, so a minor release may change the number of
verdicts, and `isValidEverywhere()` may turn false for a pattern a new point
refuses. Do not count on 190.

**Validity is not monotone.** `\K` in a lookaround is valid up to PHP 8.4 and
refused from PHP 8.5, which compiles without
`PCRE2_EXTRA_ALLOW_LOOKAROUND_BSK`: the 34 invalid verdicts above are PHP 8.5
and 8.5.10, with every release. Along the PCRE2 axis, `/{,3}/` is valid up to
10.42, where `{,3}` is literal text, and refused from 10.43, where it is a
quantifier with nothing to repeat. That is why the result offers no "lowest
version" for the pattern as a whole: read the verdicts, or ask
`validSince()` about one PHP version.

`validSince()` takes a PHP version and gives the PCRE2 release the pattern
needs there: the oldest verdict of that PHP from which every later release
of the matrix accepts the pattern. The verdict just before it in
`verdicts()`, when it judges the same PHP, says why an older release does
not. It is `null` when the newest release refuses the pattern: where every
release does, as for `\K` in a lookaround on PHP 8.5, and where an older one
accepts what a later one refuses, as for `/{,3}/` and for `/\x/`, which
PCRE2 10.44 accepts on PHP 8.4 and 10.45 refuses. The verdicts tell which:

```php
use PHPRegex\Toolkit\Regex;

$regex = Regex::create();

$compatibility = $regex->compatibility('/(*pla:a)b/');
$since = $compatibility->validSince('8.1');
$since?->target->pcreVersion;     // '10.33'

$verdicts = $compatibility->verdicts();
$before = $verdicts[array_search($since, $verdicts, true) - 1];
$before->target->pcreVersion;     // '10.32', on PHP 8.1 too
$before->validation->errorCode;   // ErrorCode::VerbInvalid
$before->validation->offset;      // 5

$compatibility->validSince(\PHP_VERSION_ID); // on the PHP that runs this line

$regex->compatibility('/\p{ ^L }/u')->validSince('8.4')?->target->pcreVersion;  // '10.45'
$regex->compatibility('/\p{ ^L }/u')->validSince('7.4')?->target->pcreVersion;  // '10.32'
$regex->compatibility('/a/r')->validSince('8.4')?->target->pcreVersion;         // '10.43'
$regex->compatibility('/a/r')->validSince('8.3');                               // null: PHP 8.3 has no r flag
$regex->compatibility('/{,3}/')->validSince('8.4');                             // null: refused from 10.43
$regex->compatibility('/\x/')->validSince('8.4');                               // null: refused from 10.45
$regex->compatibility('/(?<=a\Kb)c/')->validSince('8.4')?->target->pcreVersion; // '10.32': every release accepts it
$regex->compatibility('/(?<=a\Kb)c/')->validSince('8.5');                       // null: refused on PHP 8.5
```

The version is read as the `php_version` option reads it, a
`PHP_VERSION_ID`, `'8.4'` or `'8.4.25'`, and judged at the highest PHP of
the matrix at or below it: `'8.4'` at PHP 8.4.0, `'8.4.30'` at PHP 8.4.25. A
PHP older than the oldest of the matrix is judged at the oldest, and one
newer than the newest at the newest. What the option refuses throws
`InvalidRegexOptionException`, and it refuses `\PHP_VERSION` on a build that
adds to it, `8.5.13RC1` or `8.1.2-1ubuntu2.14`: pass `\PHP_VERSION_ID` for
the PHP that runs the code. The answer names a release of the
matrix: `'10.32'`, its oldest, says every release the library judges accepts
the pattern on that PHP, and a release the library learns may turn an answer
`null`.

The library refuses `\C` under `u` at every point. PHP 8.4.25 and later 8.4
releases, and 8.5.10 and later, compile `u` patterns with
`PCRE2_NEVER_BACKSLASH_C`, the others compile `\C` there, but an engine that
compiles it can crash while matching, so `/a\Cb/u` gets 190 invalid verdicts.

PHP 8.2.35 and later 8.2 releases bundle PCRE2 10.40 with the fixes PCRE2
keeps for that release. One of them changes which error a pattern too large
to compile is refused with when it is wrong elsewhere too, and where the size
is reported: `validate()` gives that error for a target of PHP 8.2.35 or
later with PCRE2 10.40. No pattern changes verdict there, so 8.2.35 is not a
point of the matrix. PCRE2 gives that fix to every distributor of 10.39 to
10.47, and a build names no fix it carries: for the build that runs, its
PHP patch release included, the library compiles a pattern that tells the
two apart, once per process, and judges any other target by its release, a
target of PHP 8.2.34 on PHP 8.2.35 included.

A pattern is never a reason for `compatibility()` to throw. A pattern no
target can read, a missing delimiter included, gets a verdict refusing it at
every point: `/abc` gets 190 verdicts with the code `regex.delimiter.unclosed`
and no offset.

The lint command judges a project's patterns over the PHP versions its
`composer.json` allows in the same way: see
[Several PHP versions](../guides/cli.md#several-php-versions).

### Between two PHP versions

`PHPRegex\Parser\Validation\RangeDiff` asks one question of a pattern: does it
change between the PHP a project runs on and a later one? `between()` takes two
`PHP_VERSION_ID`s and judges the first, then every PHP version a verdict may
change at up to the second, each with the PCRE2 its sources bundle:

```php
use PHPRegex\Parser\Validation\RangeDiff;

$verdict = RangeDiff::between(80200, 80510)->diff('/a{,3}/');

$verdict->from->validation->isValid;   // true: text on PHP 8.2
$verdict->refusedBy();                 // null: no later PHP refuses it
$verdict->readsOtherwise?->phpVersionId; // 80400: a quantifier from PCRE2 10.43

RangeDiff::between(80200, 80510)->diff('/(?<=a\Kb)c/')->refusedBy()?->target->phpVersionId; // 80500
```

`refusedBy()` is the lowest later target that refuses a pattern the first one
accepts; `readsOtherwise` the lowest that accepts it but reads it into another
tree, compared when every target accepts it. The trees are compared, not the
matches: a change of meaning that keeps the same tree, such as `(a|ab){1}+c`
between PCRE2 10.33 and 10.34, is not seen.

A range that reaches below PCRE2 10.39 says how it is judged: `judgedWith`
maps each older release to the release whose rules judge it, and `notice()`
says it in the words the lint prints:

```php
RangeDiff::between(70300, 80400)->diff('/a/')->notice();
// 'PCRE2 10.32, 10.33 and 10.35 are judged with the PCRE2 10.39 rules, the oldest this library knows in full.'
```

`between()` takes a third argument, the parser whose options every target
keeps: each target is that parser for it (`RegexParser::withTarget()`), under
its locale and limits, `RangeDiff::between(80200, 80510, $parser)`. Without
one the range reads the defaults, under the runtime's locale.

The lint range and the Rector rules ask their questions through it.

## How the facts are checked

Unit tests cover each fact on its true, false and `null` cases. The exact
facts and the sound bounds are also checked against PCRE2 itself:
`tests/Fixtures/PatternInfo/pcre2test.out` holds what `pcre2test` prints under
`/I` for every pattern of `patterns.txt`, over a hundred, compiled as PHP 8.4
compiles them (`u` is `utf,ucp`, and every pattern allows `\K` in a
lookaround). The test asserts that:

- every exact fact equals PCRE2's: capture count, names, max back reference,
  `\C`, the three limits, the newline and the `\R` conventions;
- a proven `anchoredStart` is one PCRE2 reports as anchored;
- a `minMatchLength` above 0 is one where PCRE2 does not say "May match empty
  string";
- `maxLookbehind` never exceeds PCRE2's.

The fixture was written by PCRE2 10.49; the
[Maintainers Guide](../maintainers.md#pattern-info-next-to-pcre2test)
says how to regenerate it. The compatibility verdicts are checked against
`preg_match()` wherever the running engine is a point of the matrix.
