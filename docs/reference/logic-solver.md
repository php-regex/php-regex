---
description: "Compare two patterns as languages — intersection, subset, equivalence, prefix — answered on a DFA built from the pattern, with the engine's own character sets."
head_title: "Logic solver: equivalence, subset, samples"
---

# Regex Logic & Automata Solver

{% include install.html package="php-regex/regex-automata" %}

The `vendor/bin/regex` commands on this page come from the CLI (`composer require --dev php-regex/regex-cli`), while the PHP API lives in `php-regex/regex-automata`, PHP 8.1+ with `ext-mbstring`.

## The Concept

PHPRegex can transform a regex into a deterministic finite automaton (DFA). That means a pattern becomes a **set of strings**, and comparisons become precise set operations instead of guesswork.

Verified example (intersection):

```bash
vendor/bin/regex compare '/edit/' '/[a-z]+/'
```

```
  [2/2] Comparison
      FAIL Conflict detected!
      Example : "edit"
```

## Use Case 1: Route Conflict Detection (The <q>Intersection</q> Problem)

Route A is `/order/\d+` and Route B is `/order/[a-z0-9]+`. They look different, but can they match the same string?

Command:

```bash
vendor/bin/regex compare '/order\/\d+/' '/order\/[a-z0-9]+/'
```

Result:

```
  [2/2] Comparison
      FAIL Conflict detected!
      Example : "order/0"
```

Interpretation: conflict detected on input `order/0`.

**Intersection** asks <q>is there a string that matches BOTH patterns?</q> If the answer is yes, your routes can shadow each other.

## Use Case 2: Security Audits (The <q>Subset</q> Problem)

A security policy allows `[a-zA-Z0-9]+`. A developer writes `\w+`, which includes `_` and might be forbidden.

Command:

```bash
vendor/bin/regex compare '/\w+/' '/[a-zA-Z0-9]+/' --method=subset
```

Result:

```
  [2/2] Comparison
      FAIL Pattern 1 allows strings that Pattern 2 forbids.
      Counterexample : "_"
```

Interpretation: FAIL. Counterexample: `_`.

**Subset** asks <q>does pattern 1 allow ONLY what pattern 2 allows?</q> If not, the counter-example shows the exact violation.

## Use Case 3: Safe Refactoring (The <q>Equivalence</q> Problem)

You want to simplify `[0-9]` to `\d` and prove it is safe.

Command:

```bash
vendor/bin/regex compare '/[0-9]+/' '/\d+/' --method=equivalence
```

Result:

```
  [2/2] Comparison
      PASS Patterns are mathematically equivalent.
```

**Equivalence** asks <q>do these patterns accept the exact same set of strings?</q> `regex compare` judges whole strings (`MatchMode::Full`); the playground of [php-regex.com](https://php-regex.com/) compares two patterns the way `preg_match()` searches (`MatchMode::Partial`). A pair can therefore be equivalent for one and different for the other: `/^\d+$/` and `/\d+/` match the same whole strings, yet `"a1"` holds a match of the second alone.

A pattern may match no whole string at all: `/a(?=b)/` needs a `b` past the end of the string. It is then a subset of any other pattern, and equivalent to any other that matches none. That is enough for the check to pass, and a note says so, or says that it is not known, where a limit was reached first:

```bash
vendor/bin/regex compare '/a(?=b)/' '/c(?=d)/' --method=equivalence
```

```
  [2/2] Comparison
      PASS Patterns are mathematically equivalent.
      Note : Neither pattern matches a subject as a whole, which is enough for the check to pass.
```

## Use Case 4: Rewrites that Keep $matches (The <q>Match Equivalence</q> Problem)

Two patterns match the same strings, yet one replaces the other only if
`preg_match()` writes the same `$matches` for them. PCRE takes the first alternative that
leads to a match, not the longest: on `ab`, `/a|ab/` matches `a` and `/ab|a/` matches `ab`.

```php
use PHPRegex\Automata\LanguageSolver;

$solver = new LanguageSolver();

$solver->equivalent('/(a|ab)/', '/(ab|a)/')->isEquivalent;          // true: same strings
$result = $solver->matchEquivalent('/(a|ab)/', '/(ab|a)/');
$result->isEquivalent;                                               // false
$result->counterExample;                                             // "ab": $1 is "a", then "ab"

$solver->matchEquivalent('/a|ab/', '/a(?:b)??/')->isEquivalent;      // true
```

**Match equivalence** asks "does `preg_match()` give the same answer,
the same match and the same groups for every subject?" The solver runs both patterns side
by side the way a leftmost-first matcher runs one, its threads in the order PCRE tries
its paths, a new start at each position until a match is found. It keeps positions only
as far as their equality goes, so the search over every subject ends, and the first
subject on which the two differ is the shortest.

A condition on the text around a position runs with the match. What stands before the position
was read already. What comes after it is not known yet: the solver goes on with both answers, and
the rest of the subject keeps the right one. Lookarounds, `\b`, `\B`, the anchors, with `m` or
without, and atomic groups are read this way:

```php
use PHPRegex\Automata\LanguageSolver;

$solver = new LanguageSolver();

$solver->matchEquivalent('/(?!a)b/', '/b/')->isEquivalent;                       // true
$solver->matchEquivalent('/^(?=.*\d)\w+$/', '/^\w*\d\w*$/')->isEquivalent;        // true
$solver->matchEquivalent('/\bfoo\b/', '/(?<!\w)foo(?!\w)/')->isEquivalent;      // true
$solver->matchEquivalent('/^a$/m', '/(?<![^\n])a(?![^\n])/')->isEquivalent;     // true
$solver->matchEquivalent('/(?>a+)b/', '/a+b/')->isEquivalent;                   // true
$solver->matchEquivalent('/\bfoo/', '/foo/')->counterExample;                    // "0foo"
$solver->matchEquivalent('/(?=a)b/', '/c/')->counterExample;                     // "c"
```

When the target is the PHP and the PCRE2 the solver runs on, both patterns are run on the
counter-example before it is returned. Where the engine does not confirm it, a `ComplexityException`
says so. The engine may find no difference, or give up: from each place the search may start it gets a
million steps, the default of `pcre.backtrack_limit`, or its even share of a hundred million on a
subject past a hundred bytes, whatever the host sets. A hundred million steps take some three seconds,
and more where a step reads a run of characters or a class of many properties. Where the host disables
`ini_set()` or locks the limits, its own hold instead.

The solver reads the fragment where that run picks the match PCRE's backtracking picks. It refuses,
each with its reason: backreferences, conditionals and control verbs; a call that may run
its own group again (`(?R)`, `/(a(?1)?b)/`), and a call that returns groups (`(?1(2))`);
two patterns that hold a positive lookaround that captures a group and are not built alike (see below);
the lookbehinds and the atomic groups that PCRE2's JIT and its interpreter run apart (see below);
a loop over a body that can match empty, which PCRE stops after an empty
iteration; `\G`, which holds where the search starts, and `\K`, which moves the start of the match;
a newline convention other than `\n` where `$` or `\Z` reads it, and a dot or
`\N` under `(*CRLF)`, which reads a `\r` alone but not one before a `\n`; under
`(*CRLF)`, `(*ANYCRLF)` and `(*ANY)`, a pattern that may match empty or start with a `\n`
and that writes neither a `\r` nor a `\n`, or that a `^` or a `.*` leads, as a search
may skip the start between a `\r` and the `\n` after it (without the JIT,
`/(*ANYCRLF)\sa/` finds no match in `"\r\na"`, and `/(*ANYCRLF)\sa|[^\s\S]\n/`, whose
dead branch writes a `\n`, finds `"\na"`: the second is read); `(*NOTEMPTY)` and
`(*NOTEMPTY_ATSTART)`, as `equivalent()` refuses them; an anchor, an assertion or a lookaround in a group
repeated no time, which PCRE2 still reads to choose where it tries a match (`/(?:x|(?=a)){0}\w/`
finds no match in `"\tb"`, where `/\w/` finds `b`), and so a dot repeated from zero without
bound in an alternative after the first of such a group: PCRE2 passes over the first alternative
alone and reads the second as what the pattern opens with, a dot repeated there making every
match start at the start of the subject or of a line (`/(?:x|.*){0}a/` finds no match in `"ba"`,
with the JIT and without), and a class that leaves out no character but the newlines counts as
a dot (`[\s\S]*`, `[^\n]*`); and two patterns of which one
reads UTF-8 and the other bytes. Groups count by number and by name: `/(?<n>a)/` and `/(a)/`
write different `$matches`, and so do `/(?<n>a){0}b/` and `/b/`, as a group repeated no time
still takes its number, and `/(?(DEFINE)(?<n>x))a/` and `/a/`, as a group a DEFINE holds does.

Four more refusals follow from what the engine does on its own. PCRE2 makes a character
repeated before an atomic group, or a possessive repeat of a group, that may match nothing
possessive, as if the group could not be skipped: `/a+(?:b)?+a/` finds nothing in `aa`,
with and without the JIT, from PCRE2 10.34 to 10.50, where `/a+(?:b)?a/` finds `aa`. Such
a repeat is read as written only where its possessive spelling gives nothing back, `*+`
over a group included: `/a+(?:b)?+c/` is read, `/a+(?:b)?+a/` and `/a+(?:b)*+a/` are
refused. A repeat written as a group, `/(?:a)+(?:b)?+a/`, and a letter repeated
possessively, `/a+b?+a/`, are not made possessive, and two patterns whose brackets tell
such a group apart never read alike. `equivalent()`, `intersection()` and `subsetOf()`
refuse a character repeated before such a group. A counted group is compiled once per
round, so the repeat that ends a round stands before the group that opens the next:
`/(?:(?>(?:b)?)a+){2}/` finds nothing in `aa` and is refused, where `/(?:(?>(?:b)?)a+)+/`,
compiled once, is read. For a target before PCRE2 10.44, a
possessive repeat of a group that holds a capturing group is refused: the JIT of 10.32 to
10.42 leaves the group set from an earlier start of the match, and `/a(a)*+b/` writes `a` to
group 1 on `aacab`, where `/a(a)*b/` leaves it unset. Without `u`, PHP hands
PCRE2 the tables of the locale a program sets, so under a target that names no locale but
C a possessive quantifier proven on a byte past ASCII against `\w`, `\s`, their negations,
a POSIX class, or a class under `i` that holds some of the letters and the bytes past ASCII
but not all, is refused: under en_IE.ISO8859-1 `\w` takes `\xE9`, and `/c\xE9++b?\w/` finds
nothing in `c\xE9\xE9`, where `/c\xE9+b?\w/` finds it whole. So is an atomic group, or a
possessive quantifier that may give back, in a pattern that holds such a class or a word boundary
and names or takes a byte past ASCII, `/(?>\w+)\xE9/`. `[^.]++\.` under `i`, as a route
host compiles, is read, and so is `\R`, `/\R\w/`: it keeps the `\n` of a `\r\n` under every table. A target that names its locale is read under its tables.

Without `u`, PCRE2 also makes a repeat of the byte 0xFF possessive before `\w`, and a
repeat of `\w` possessive before that byte, lazy ones too, as if 0xFF were no word
character, whatever the tables say. Under fr_FR.ISO8859-1, where `\w` takes 0xFF,
`/\xFF+\w/` finds nothing in `\xFF\xFF` and `/\w+\xFF/` nothing in `a\xFF\xFF`, with and
without the JIT, in PCRE2 10.49, where `/(?:\xFF)+\w/`, `/\xFF+[\w]/` and `/[\w]+\xFF/`
find them: a repeat written as a group and a class are read as written. A group counted
twice or more is compiled once per round, so that a repeat at the end of one round stands
before the start of the next: `/(?:\w\xFF+){2}/` finds nothing in `a\xFF\xFF\xFF`, where
`/(?:\w(?:\xFF)+){2}/` finds it. Both solvers refuse a pattern with such a repeat, of the
byte written out or as an escape, of a class that names it, or of U+0178, which folds to it
under UTF, with `\w` outside a class, or that byte, anywhere after it or anywhere in a group
counted twice or more around it, and such a pattern never reads alike with another, unless
the target names a locale whose tables leave 0xFF out of `\w`, as el_GR.ISO8859-7 does. A
target that names no locale but C may run under any, and is refused too. `u` reads `\w`
from the Unicode properties, and is read.

PCRE2 likewise makes a repeat of `\h` or `\v` possessive before `\S`, and a repeat of `\S`
possessive before `\h`, `\v` or `\R`, lazy ones too, as if they shared no character. Yet
where `\s` reads the character tables, `\S` takes each byte they leave out of `\s`: C's
leave out 0x85, which `\v` and `\R` take, and 0xA0, which `\h` takes. `/^\v+\S\z/` finds
nothing in `\x85\x85` and `/^\S+\h\z/` nothing in `a\xA0`, with and without the JIT, from
PCRE2 10.39 to 10.50, where `/^(?:\v)+\S\z/` and `/^[\S]+\h\z/` find them. Under `(*UTF)`
without UCP, `\S` takes the characters of `\h` and `\v` past 0xFF too, whatever the tables:
`/(*UTF)^\S+\h\z/` finds nothing in `"a\u{1680}"`. Both solvers refuse a pattern with such a
repeat, the other one outside a class where PCRE2 may read it from the repeat, a counted
group's next round included, and such a pattern never reads alike with another, unless the
target names a locale whose tables hold the byte in `\s`, as macOS's fr_FR.UTF-8 holds
0xA0. `u` and `(*UCP)` read `\s` from the Unicode properties, which take every character of
`\h` and `\v`, and are read, unless `(?aS)` or `(?a)` gives `\s` back to the tables; so are
`\R` repeated before `\S`, a class, `[\S]+\h`, and a repeat written as a group,
`(?:\S)+\h`. Spliced into a larger pattern, as a router splices a requirement, a pattern
that may start with `\S`, `\h`, `\v` or `\R` outside a class, or end with a repeat of `\S`,
`\h` or `\v`, reads like no other: `[\S]+` and `\S+` run alike, yet
`/(?P<a>[\S]+)(?P<b>\h)/` finds `a\xA0` where `/(?P<a>\S+)(?P<b>\h)/` finds nothing. A
letter, a digit or a punctuation mark in front, which `\S` always takes, stops the engine:
`[0-9]?\v` and `\d?\v` still read alike.

PCRE2 looks two Unicode properties up in a table to tell whether they share a character,
`\w`, `\s` and `\D` being properties under `u` or `(*UCP)`, and the table holds some pairs
apart that do share one. A repeat of the first is then possessive before the second:
`/^\w+\p{Pc}$/u` finds nothing in `a_`, with and without the JIT, from PCRE2 10.35 to 10.50,
where `/^(?:\w)+\p{Pc}$/u` and `/^\w+[\p{Pc}]$/u` find it. Measured over every pair of about
280 items, on eight releases from 10.39 to 10.50, these are the ones, whichever of the two is
repeated:

- `\w` or `\p{Xwd}` with `\p{Pc}`, and from PCRE2 10.43, where `\w` takes the marks and the
  connectors, with `\p{M}`, `\p{Mn}`, and a nonspacing mark or a connector other than `_`
  written out, alone in a class too: `/^\w+\x{301}$/u` finds nothing in `"a\u{301}"`;
- `\s`, `\p{Xsp}` or `\p{Xps}` with `\p{Cf}`: both take U+180E;
- `\p{Xan}` with `\P{L&}`: both take a digit; under `i`, from PCRE2 10.45, `\P{Lu}`, `\P{Ll}`
  and `\P{Lt}` are read as `\P{L&}`;
- two different scripts, from PCRE2 10.40, one of them at least read with its script
  extensions, as a bare name is: both take U+3001 in `\p{Han}+\p{Hiragana}`. So is a script
  with `\P{sc:…}` of the same one, `\p{Greek}+\P{sc:Greek}`;
- before PCRE2 10.50, two refused properties of one kind that differ, `\P{L}` with `\P{N}`,
  `\D` with `\P{Lu}`, `\P{Greek}` with `\P{Latin}`: `/^\P{L}+\P{N}$/` finds nothing in `!!`.

Both solvers refuse a pattern with such a repeat, and it never reads alike with another, for a
target of the releases each pair names: `/^\w+\p{M}$/u` is read for PCRE2 10.42, and
`/^\p{Han}+\p{Hiragana}$/u` for 10.39. A class that holds a property, `\w+[\p{M}]`, a repeat
written as a group, `(?:\w)+\p{M}`, and one counted once, `\w{2}\p{M}`, are read. So are the
pairs PCRE2 reads as written: `\w+a`, `\w+\p{L}`, `\p{L}+\p{Lu}`, a property with its own
refusal, `\p{Greek}+\P{Greek}`, and two binary properties or two Bidi classes,
`\p{Alphabetic}+\p{Lowercase}`.

The solvers read these pairs a little wider than the engine, and refuse some patterns it runs
as written:

- PCRE2 makes a repeat possessive where every item that may follow is held apart from it, and
  the solvers refuse it where one is: `/^\w+a?\p{Pc}$/u`;
- two different scripts are refused whether or not a character is in both:
  `/^\p{Hebrew}+\p{Thai}$/u`;
- an option that keeps `\w` to ASCII is not read, `/^(?aW)\w+\p{Pc}$/u`, and one that ignores
  case counts wherever it stands, `/^\p{Xan}+\P{Lu}(?i)a?$/u`;
- under `(*UCP)` without `u`, the pairs that share no character below U+0100 are refused too,
  `/(*UCP)^\s+\p{Cf}$/`;
- so are a mark whose other case is a letter, `/^\w+\x{345}$/iu`, and one written in
  parentheses in an extended class, `/^\w+(?[(\x{301})])$/u`.

Spliced into a larger pattern, two patterns of which one may start with such an item, or end
with a repeat of one, read alike only where they write that end alike: `[\w]+` and `\w+` do
not. One start is spared: where `\S` may be read there too, PCRE2 finds that it takes the marks
and the connectors, and makes no repeat of them possessive, so that `\w?\S` and `[\w]?\S` read
alike.

Where a pattern sets no first character of its own, PCRE2 may take the one a lookahead
it opens on asserts: the compiler takes `a` from `(?=a)`, and the start-up study the one
every match starts with, from `(?=a?a)` too. It then tries a match only where that character
stands, and looks for the character the pattern requires from past it. Where the two are
one character, a match that holds it once is missed, with and without the JIT: before
PCRE2 10.45, the releases PHP 7.3 to 8.5 bundle, `/(?=a)b?a/` finds nothing in `a` and
`/(?=b)^b/m` nothing in `"a\nb"`. PCRE2 10.45 leaves the asserted character out where the
required one is the same, but not where it is the same letter in the other case:
`/(?=a)b?A/i` and `/(?=a?a)b?(?i:A)/` find nothing in `a` up to 10.50. The engine then finds
fewer matches than the pattern says, never more, so the solvers answer what no missed match
changes: two patterns with no string in common, a pattern whose strings another holds all.
They refuse the rest, the first kind for a target before 10.45, the second for any:
`equivalent()`, a string in common, a string the pattern alone matches, a pattern that holds
it, `language()`, `compile()`, `acceptsPrefix()` and `matchEquivalent()`. Such a pattern
reads like no other there: `/(?:)(?=a)b?a/`, whose empty group keeps the compiler from
looking for the `a`, finds the match. PCRE2 also gives the character the case of the first
alternative of the lookahead that starts with it, from 10.34 where the next is a class of its
two cases: `/(?=A|[Aa])/` finds nothing in `a`, and is refused for any target. They find the lookahead wider than PCRE2
does: where a match may start past what may match nothing, but for a dot, a type or a property
repeated from zero, any of its first characters, a
class counting only where it holds one character or a letter and its other case, and so an
extended class: `/(?=(?[\x61]))b?(?i:A)/` finds nothing in `a` from 10.45 to 10.50, as
`/(?=[a])b?(?i:A)/` does. A negated class counts by the characters of ASCII it leaves:
`/(?=[^\x00-\x60\x62-\xFF])b?[Aa]/`, which leaves `a` alone, is refused. Of a group repeated no
time that the lookahead opens on, PCRE2 passes over the first alternative alone, and in every
release takes the character the second starts with: `/(?=(?:x|y){0})a?/` finds nothing in `a`, and is refused for any target. Where
every match starts with the character PCRE2 looks for, both are read: `/(?=[Aa]|A)/` and
`/(?=(?:x|a){0}a)b?/`. Under `u` PCRE2 looks for the first byte alone of a character past
ASCII, and `é` and `è` start with the same one: `/(?=(?:x|é){0}è)b?/u` is read, and
`/(?=(?:x|é){0}|(?:x|è){0})a?/u`, which finds nothing in `a`, is refused. From PCRE2 10.34 a
letter past ASCII read in either case sets no character, and `/(?=(?:x|é){0})a?/iu` is read.
Before it, the first byte of the letter as written is looked for: that pattern is refused, and
so is `/(?=ÿ)./iu`, which finds nothing in `Ÿ`; `/(?=é)./iu` is read, `É` starting with the
byte `é` starts with. For the same character before 10.45 they find it where the compiler takes it: in a lookahead every
alternative of the pattern opens on, groups included, whose alternatives all open on that
character, past an option setting, a comment, a callout, `\b`, `\B`, a negative lookahead, a
lookbehind, a verb with a name, a `DEFINE`, a version condition of one branch, or an item
repeated no time. `/(*COMMIT:c)(?=a)b?a/` and `/(?=(?!b)a)b?a/` are refused; `/^(?=a)b?a/`,
`/(?=a|b)x?a/`, `/(?=b?a)b?a/` and `/(?=a)b?a|xa/` are read. The character required is any one
every match holds as a literal, outside what may match nothing and in every alternative of a
group: `/(?=a)[ab]/`, `/(?=a)b?a?c/` and `/(?=a)b?(?:a|b)/` are read, and a pattern that holds
`(*ACCEPT)` requires none, as `/(?=a)b?A(*ACCEPT)/i`. A pattern of one alternative that reads a
character first, past `^` (but under `m`), `$`, lookarounds and groups of nothing else, as
`/(?=A)a/i` or `/^(?=(?>a+)-)a+-$/`, sets that one, and is read, unless what follows it takes
it back: a `DEFINE`, a reference, or a letter of three cases under `i` with `u` or `(*UCP)`, as
`k`, `s` and `σ` are, repeated from zero right after it. `/(?=(?:x|y){0})a(?(DEFINE)x)?/`,
`/(?=(?:x|y){0})a\1?(b)?/` and `/(?=(?:x|y){0})ak?/iu` find nothing in `a` without the JIT, and
are refused; `/(?=(?:x|y){0})ab?k?/iu` finds it, and is read. `(*NO_START_OPT)` turns the
search off, and the pattern is read.

Without `u`, PCRE2 looks for the first byte of a match, and for the last byte a match must
hold, in either case below 0xFF only: it looks for the byte 0xFF in its own case, whatever
other case the tables of the locale give it. Under ru_RU.KOI8-R, whose tables pair 0xFF
with 0xDF, `/\xFF/i` finds nothing in `"\xDF"` without the JIT and finds it with the JIT,
and `/a\xFF/i` finds nothing in `"a\xDF"` with either; fr_FR.ISO8859-15 pairs 0xFF with
0xBE. The engine again finds fewer matches than the pattern says, so for a target whose
tables give 0xFF another case, a pattern that reads 0xFF and that case as one character,
under `i` or as the class `[\xFF\xDF]`, is answered as above: `intersection()` still
answers that two patterns have no string in common, and `subsetOf()` that its strings are
all another's, and `equivalent()`, `language()`, `compile()`, `acceptsPrefix()` and
`matchEquivalent()` refuse it. Where 0xFF stands is not read: `/a\xFFb/i`, which looks for
`a` and `b`, is refused too. A class that holds a third byte, `[\xFF\xDFa]`, is read.
PCRE2 compiles a class of a byte and its other case, in that order, as the byte read
caselessly: `[\xFF\xDF]` looks for 0xFF alone, and `[\xDF\xFF]`, the same set, for 0xDF
in either case, so `/a[\xFF\xDF]/` finds nothing in `"a\xDF"` where `/a[\xDF\xFF]/` finds
it. For such a target `readAlike()`, `rewritesAlikeInPlace()` and `runsOfEveryCall()`
prove nothing of a pattern that names the byte 0xFF, however it is written, and the
pattern is kept as written.

A positive lookaround that captures a group is read, and never run: the group holds text the match does
not read. Two patterns that hold one write the same `$matches` when the solver builds one
automaton for both, the lookaround and its body included: `/(?=(x))[0-9]/` and `/(?=(x))\d/`, or
`/(?<=(x))a{2}/` and `/(?<=(x))aa/`. Two patterns it builds other automata for are not compared,
as `/(?=(a|ab))ab/` and `/(?=(ab|a))ab/`: `Lookarounds that capture a group write text the match
does not read, which the match solver does not follow: it compares two patterns that hold one
only where it builds the same automaton for both.` What a negative lookaround captures is taken
back, and such a pattern is run.

An atomic group takes the first way its body matches, and no other: `/(?>a|ab)c/` and `/ac/` write
the same `$matches`, and `/(?>a|ab)c/` and `/(?:a|ab)c/` differ on `abc`. A possessive quantifier
is an atomic group around its repeat: `/a++a/` matches nothing, and is told apart from `/a+a/` on
`aa`. One that gives nothing back writes what the greedy one writes, and the two are built alike,
whatever else the pattern holds: `/a+(x(?1)?y)/` and `/a++(x(?1)?y)/`, or, from PCRE2 10.41 on,
`/(?=(x))xa+b/` and `/(?=(x))xa++b/`, a shape the JIT of an earlier release may misread (see below).

PCRE2's JIT, which PHP runs by default, and its interpreter find other matches of some patterns,
and the solver refuses them:

- an atomic group in a lookbehind, `\R` read as one, or a possessive quantifier that may reach the end of one:
  `/(?<=xa{1,3}+)a/` finds the `a` at offset 4 of `xaaaa` without the JIT and the one at offset 2
  with it;
- a lookbehind with a branch of more than one length, which PCRE2 takes from 10.43 on, that holds
  `\b`, `\B`, an end anchor, `^` under `m` or a lookahead, or that is not atomic: the JIT takes the
  subject as ending where the lookbehind stands. `/(?<=(?:\b|xy))a/` finds the `a` of `a` without
  the JIT and nothing with it. `/(?<=\b|xy)a/`, whose branches have one length each, finds it
  either way, and is read;
- in `matchEquivalent()`, two patterns the solver would prove alike, one of a shape the JIT of the target may misread and the
  other no mere spelling of it, as `[\p{L}]` is of `[\pL]`: `/(?:19|1)(?:\d)+99/` finds `1999` with the JIT of 10.35 to 10.42 and
  `/(?:19|1)\d+99/` nothing. A counter-example is still given: for a release that is not the running
  one it is what the interpreter tells apart, and the JIT of that release may read both alike, as that
  of 10.42 finds nothing in `1999` with `/(?:19|1)9+99/` nor with `/(?:19|1)9{2,}99/`. See
  [Matches the JIT loses at a repeat](../concepts/pcre.md#matches-the-jit-loses-at-a-repeat);
- for a PCRE2 before 10.44, one character repeated without an upper bound, `b*`, `b++` or `b{2,}`, in
  an atomic group or in a group repeated by `{1}+`, `{1,2}+` or `{2,}+`: the JIT may go on through a
  branch the group never tried, or miss a match. `/(?>b+|)b/` finds `b` in `bb` with the JIT and
  nothing without it, and `/(?>a+?)b/` finds `ab` in `aab` without the JIT and nothing with it. Read
  are a repeat with an upper bound, one written as a group, `/(?>(?:b)+|)b/`, one in a group repeated
  by `*+`, `++` or `?+`, and, without `U`, a group that no repeat around it runs twice, with nothing before it
  but anchors, boundaries, lookarounds and comments, whose last branch, the only one with such a
  repeat, is made of characters and of such repeats, possessive and from zero or one, the last of
  which may be greedy with characters alone after it: `/(?>a+)b/`, `/(?>|b*+a.+)b/`;
- for PCRE2 10.34 to 10.39, a class of the two cases of a letter of one byte but `k` and `s`, repeated twice or more: the letter is
  looked for in the case written first alone, with the JIT and without. `/[aA]{2}/` finds nothing in
  `AA`, where `/[aA][aA]/` and `/(?:[aA]){2}/` find it;
- for PCRE2 10.43 to 10.45, a lookbehind with a branch of more than one length after a first one of one
  length: without the JIT, `/(?<=x|b{1,2})b/` finds nothing in `bb` on 10.43 and 10.44, where
  `/(?<=b{1,2}|x)b/` and `/(?<=(?:x|b{1,2}))b/` find the second `b`. 10.46 reads the three alike; 10.45
  is not checked;
- before PCRE2 10.35, a lookbehind compiled with no length, which reads from where it stands: before
  10.34 one inside a lookahead of another, `/(?<=(?=(?<=b)a)a)c/`, which finds nothing in `bac`, and on
  10.34 one after a DEFINE group, `/(?(DEFINE)(?<n>a))(?<=b)c/`, which finds nothing in `bc`;
- under `u`, for a search from an offset, a lookbehind that reads before where it starts, through
  another or a word boundary: without the JIT the search looks back no further than the longest
  lookbehind is long, and `/(?<=\Ba)c/u` finds nothing in `bac` from offset 2, where it finds the `c`
  from offset 0. A search from the start of the subject is read.

The automata solvers refuse the lookbehinds of 10.43 to 10.45 and those compiled with no length for
such a target as well, whatever the question. They refuse the atomic groups of before 10.44 and the repeated
classes of 10.34 to 10.39 too, but for an empty intersection and a subset of which the pattern is the
left side, which hold whatever the engine misses. `readAlike()` and `rewritesAlikeInPlace()` prove
nothing of a pattern that holds one of these four, nor, for any target, of one where a group repeated
no time holds, in an alternative after its first, an anchor or another item that moves where a match
may start: `/(?:(?:x|^)){0}a/` finds `a` in `ba`, `/(?:x|^){0}a/` nothing. Before PCRE2 10.34 a possessive `{1}+` on a group is ignored, as `{1}` is, and a
group that may give back is refused with it: `/(?:a|ab){1}+c/` finds `abc` there, and nothing from
10.34.

Any other call of a group, `(?1)`, `(?-1)`, `(?+1)`, `(?&n)`, `(?P>n)` or `\g<n>`, runs the
body of the group where the call stands, as PCRE2 runs it from 10.30 on, older than any
release PHP bundles: the engine backtracks into the call (`/(a|ab)(?1)c/` matches `aabc`),
the groups inside it are given back the values they held before it, and the body keeps the
options the group was written under (`/(a)(?i)(?1)/` finds nothing in `aA`). A group a
`(?(DEFINE)...)` holds runs only there, under the options in force where the DEFINE stands:
`/(?i:(?(DEFINE)(?<n>a)))(?&n)/` finds `A`.

A pattern that holds a possessive quantifier inside a group a call runs, a group a DEFINE
holds included, or anywhere in a pattern that calls itself whole, is refused, whatever
follows the quantifier: PCRE2's JIT, which PHP runs by default, misses matches of such a
pattern that its interpreter finds, and the match solver reads the interpreter. With
`pcre.jit=1`, `/(a++)c(?1)d/` finds no match in `acacad`, where `/(a+)c(?1)d/` and the
interpreter match `acad` (PCRE2 10.34 to 10.50), `/(a*+)c(?1)d/` none in `ccd`, and
`/(xa++)c(?1)?d/` none in `xacxacd` (10.39 to 10.50): an attempt that ran the call fails,
and no later start finds the match. `/(a+b?)c(?1)d/` and `/(a++b?)c(?1)d/` are refused as
well, though no subject was found on which they differ. A possessive quantifier outside every
group a call runs is read as before: `/a+;(x)(?1)/` and `/a++;(x)(?1)/` write the same
`$matches`.

A pattern whose calls run a part that repeats something some number of times, a group a
DEFINE holds included, or a pattern that calls itself whole and repeats something, is proven
alike to no other spelling: PCRE2 makes such a repeat possessive by how the whole pattern is
written, and its JIT then misses matches its interpreter finds. With `pcre.jit=1`,
`/(a+b)c(?1)d/` finds nothing in `abcabcabd`, where `/((?:a)+b)c(?1)d/` finds `abcabd`, and
so does `/(?:x){0}(a+b)c(?1)d/`, which adds no more than a group repeated no time before the
group the call runs (PCRE2 10.39 to 10.50). Such a pattern is proven alike to itself, and one
whose calls run parts that repeat nothing, or only a fixed count of times, is read as before:
`/(?:a)+b(?1)(c)/` and `/a+b(?1)(c)/` write the same `$matches`.

A call that may run its own group again has no finite automaton, yet two patterns that differ
only in possessive quantifiers over one character, outside every group a call runs, are still
compared: every call is read through, a call that runs its group again leading back to where
the group starts and the end of the group to every place a call of it returns to, however
deep the calls run. A possessive quantifier that nothing following it there may start like
gives nothing back, so `/a+b(x(?1)?y)/` and `/a++b(x(?1)?y)/` write the same `$matches`. A
possessive quantifier over a group, capturing or not, in a group that calls itself is refused
on two counts: it keeps a frame of the JIT for each run of the call around it, and
`/x(?R)?(?:ab)++c/` runs out of the JIT stack some 3,000 calls deep where
`/x(?R)?(?:ab)+c/` matches.

Neither question answers the other. The same `$matches` on every subject is the same
answer on every subject, so the two patterns find a match in the same subjects; it is not
the same set of whole strings, which is what `equivalent()` compares by default.
`/a|ab/` and `/a/` write the same `$matches` everywhere, as `ab` is never reached, yet
`equivalent()` says they differ, and they do once spliced into `/^(?:…)$/`. The other
way, `equivalent()` calls `/a$/` and `/a\z/` equivalent, as both match the whole string
`a` only, while `preg_match()` finds `a` in `"a\n"` with the first and nothing with the
second.

The optimizer, with `verify_with_automata` on as it is by default, and the lint's suggestions put a rewrite to
`matchEquivalent()`: a rewrite it proves is offered, one it disproves is not. The check
works within a budget of its own (1,000 configurations, 200,000 units of work), and one that
runs out proves nothing. Where the match solver does not read a pattern, or gives up,
only a rewrite that reads as the pattern does is offered (the same normal form, as `[0-9]`
and `\d`), or one whose changed parts are each proven alone. Where the JIT of the target
may misread the rewrite, both are offered only as another spelling, which PCRE2 compiles
to the same code: `/(?:19|1)[0-9]+99/` stays for PCRE2 10.35 to 10.42. The strings two patterns
match prove no `$matches`. `/a(?!b)/` and `/a/` match the same strings whole, yet on `"ab"`
only the second matches. Two patterns read alike only when their `(?(DEFINE)...)` groups are written alike:
the normal form leaves out what a DEFINE holds, which only a subroutine call runs. Under
`(*CRLF)`, `(*ANYCRLF)` or `(*ANY)` the starts a search tries hang on what a pattern
spells, a `\r` or a `\n` above all (see [Lookarounds](#lookarounds)): a rewrite is
offered only where both spellings are surely searched from the same starts.
`/(*ANYCRLF)\n{0}\s\z/` writes a `\n` and finds the `\n` of `"\r\n"`, where
`/(*ANYCRLF)\s\z/` finds nothing, and `/(*ANYCRLF)(?:.)*\n/` finds it where
`/(*ANYCRLF).*\n/`, searched line by line, does not: both are kept as written. So is a
pattern of two characters or more that spells neither and may start with a `\n`, whose
starts the JIT chooses by the characters it looks for: the JIT of PCRE2 10.49 finds
`"\n1a"` in `"\r\n1a"` with `/(*ANYCRLF)\s\da/` and nothing with `/(*ANYCRLF)\s[0-9]a/`.

A changed part is proven alone when the rest of both patterns is the same and the part,
made of characters, classes, alternatives and repetitions only, matches the strings the
other matches, none of which begins another. From any position such a part ends in one
place at most, the same on both sides, whatever the pattern around it does before or after
it: `/x\K(?:_|%)/` becomes `/x\K[_%]/`, `/((?:_|%)b)\1/` becomes `/([_%]b)\1/`, and
`/(?<=(\}|;))a/` becomes `/(?<=([};]))a/`. The strings the part matches
must not begin one another: `/(?:a|ab)/` and `/a/` write the same `$matches`, yet
`/(?<=x)(?:a|ab)c/` finds `"abc"` in `"xabc"` and `/(?<=x)ac/` nothing, as the `c`
backtracks into the alternation. An alternation that only lost the later copies of a
branch, `\b(?:ab|cd|ab)` into `\b(?:ab|cd)`, is read branch by branch: a later copy is only
tried where an earlier one ended and what follows failed. Two runs of parts of other
counts are paired by the parts both keep: `/(?<!x)-----.*-----/i` and
`/(?<!x)-{5}.*-{5}/i` differ in each run of dashes, and each is proven alone. A part
holding a group, an anchor, a lookaround, a backreference, `\K` or a verb, a part inside a
lookbehind that matches strings of more than one length (what a lookbehind may hold
differs by release), and a pattern holding a subroutine call, a verb or a callout are not
proven alone. The branches at the top of a lookbehind are read together instead: the
lookbehind holds where some string one of them matches ends, whatever their order, so
`/(?<![\xC2-\xDF]|[\xE0-\xEF]|[\xE0-\xEF][\x80-\xBF])/` becomes
`/(?<![\xC2-\xDF\xE0-\xEF]|[\xE0-\xEF][\x80-\xBF])/` when no group stands in them and each
branch matches strings of one length on both sides, which every release accepts there.
The alternatives of a group inside the lookbehind, `(?<=(?:a|bc|d))`, are not its
branches: releases before PCRE2 10.43 refuse them for their two lengths. The condition of a
conditional, `(?(?='|").)`, is not read either.

A rewrite must hold in every call the pattern may go to, not only in `preg_match()` from
offset 0. From an offset, `^` and `\A` never hold: `/^[\s\S]|a/` and `/^[\s\S]|b/` write
the same `$matches` from offset 0, yet `preg_match_all()` finds two matches in `"xa"` with
the first and one with the second. After an empty match, `preg_match_all()`,
`preg_replace()` and `preg_split()` try again where it stands, refusing an empty match:
`/a??/` and `/(?:)/` write the same `$matches`, yet `preg_replace()` gives `---` and `-a-`
on `"a"`. So a pattern with `^` or `\A` is checked again from past the start of the
subject, and one that may match empty in that retry as well, all by the match solver,
which alone models them. So is a pattern that reads the text before where the search starts,
with a lookbehind, `\b`, `\B` or `^` under `m`: the check then reads that text too. A pattern
that moves the start of its match (`\K`) is proven by no such check, and its rewrite is offered
only when it reads as the pattern does (the same normal form, as `[0-9]` and `\d`, or a flag
dropped that changes nothing), or when each part it changed is proven alone.
The same holds for a route requirement, which the router splices into a larger pattern:
`a|ab` and `ab|a` write the same `$matches` anchored at both ends, yet before a `b?` they
capture other text.

## Use Case 5: Live Input Validation (The <q>Prefix</q> Problem)

A form field checks a date as it is typed. `preg_match()` says `0` for `2026`
and for `202a` alike: neither is a whole date, and nothing tells the user which one can
still become one.

```php
use PHPRegex\Automata\LanguageSolver;

$solver = new LanguageSolver();

$solver->acceptsPrefix('/^\d{4}-\d{2}-\d{2}$/', '2026');    // true: "2026-10-03" completes it
$solver->acceptsPrefix('/^\d{4}-\d{2}-\d{2}$/', '202a');    // false: nothing does
$solver->acceptsPrefix('/^\d{4}-\d{2}-\d{2}$/', '2026-10-031'); // false: one digit too many
```

**Prefix** asks "does some string starting with this input belong to
the language?" The solver reads the input on the pattern's DFA, then asks whether an
accepting state can still be reached. In UTF mode an input that ends in the middle of a
character is viable when one way to finish the character is.

## The Guarantee: One Engine, One Truth

Every character set the solver matches is asked from the PCRE2 that runs in your
PHP — through the normalized form (HIR) the pattern is compiled to first.
Classes and ranges, `\w`, `\s`, `\d`, the dot, POSIX classes, `\p{...}`
properties, Perl extended classes `(?[ ... ])` and case-insensitive folding all
come from that one engine, never from tables the library maintains by hand.

The consequences:

- **Constructs the old conversion refused outright are now answered**: POSIX
  classes (`[[:alpha:]]`, also negated `[[:^digit:]]`), Unicode properties
  (`\p{L}`, `\P{L}`, scripts like `\p{Greek}`), extended classes
  (`(?[ \p{L} - [aeiou] ])`) and the class-set operations inside them, and the
  `\C` <q>one byte</q> escape.
- **Verdicts are engine-relative. A `(*UTF)` start verb sets the alphabet without Unicode properties: `(*UTF)\w` stays ASCII, as the engine reads it.** What `[[:alpha:]]` means under `/u` is what
  your PCRE2 says it means, and a pattern analyzed on one machine can only be
  compared with a pattern analyzed on the same engine. Every result says which
  engine answered, in `pcreVersion`.
- **Without `/u` the alphabet is bytes** (`0x00`-`0xFF`); **with `/u` it is
  code points** `U+0000`-`U+10FFFF` minus the surrogate block `U+D800`-`U+DFFF`
  — real subjects never contain the surrogates, so no set the solver builds
  does either. Counter-example strings above byte `0x7F` are raw bytes, as the
  engine reads them. (When the code-point alphabet arrived, the sets' shape
  changed once; the pinned verdicts did not.)
- **A pattern read as UTF-8 and one read as bytes**, `(*UTF)` or `/u` on one
  side only, are compared on the valid UTF-8 strings: the one read as bytes
  reads each character as its bytes. `/(*UTF)\Aé\z/` and `/\Aé\z/` are
  equivalent, `/(*UTF)\A.\z/` and `/\A.\z/` differ on `"\u{80}"`, one
  character and two bytes. A string that is not valid UTF-8 is not compared:
  under `/u`, `preg_match()` returns `false` on it; under `(*UTF)` alone PHP
  does not check it, and PCRE2 reads it as if it were valid, with no defined
  answer (`/(*UTF)\A.\z/` matches `"\xFF"`, which `/\A.\z/u` refuses).

The same engine-relative question, asked at the CLI:

```bash
vendor/bin/regex compare '/[[:alpha:]]/u' '/[a-zA-Z]/u'
```

```
  [2/2] Comparison
      FAIL Conflict detected!
      Example : "A"
```

That only proves the languages meet — `A` is a letter either way. The interesting
answer is the difference, which the API hands you: on a PCRE2 built with UCP
support, `[[:alpha:]]` under `/u` is wider than the ASCII letters, and the
solver's counter-example names a character only the POSIX side matches (`ª`,
for one). On an engine where it is not, the two patterns come out equivalent.
The solver follows the engine in both cases; it never guesses.

## PHP API

`PHPRegex\Automata\LanguageSolver` is the one entry point. Each method takes two patterns (with delimiters and
flags) and optional `SolverOptions`, and returns a result object that carries the shortest string proving the answer:

```php
use PHPRegex\Automata\LanguageSolver;

$solver = new LanguageSolver();

$intersection = $solver->intersection('/order\/\d+/', '/order\/[a-z0-9]+/');
$intersection->isEmpty;             // false
$intersection->example;             // "order/0"

$subset = $solver->subsetOf('/\w+/', '/[a-zA-Z0-9]+/');
$subset->isSubset;                  // false
$subset->counterExample;            // "_"

$equivalence = $solver->equivalent('/[0-9]+/', '/\d+/');
$equivalence->isEquivalent;         // true
$equivalence->leftOnlyExample;      // null: no string only the left pattern matches
$equivalence->rightOnlyExample;     // null: no string only the right pattern matches

$solver->acceptsPrefix('/^ab$/', 'a'); // true: some string starting with "a" matches

$match = $solver->matchEquivalent('/a|ab/', '/ab|a/');
$match->isEquivalent;               // false: same strings, other matches
$match->counterExample;             // "ab"

$dfa = $solver->compile('/[a-z]+/'); // the pattern's DFA (PHPRegex\Automata\Model\Dfa)
```

| method                                        | result               | answer            | witness                                  |
|-----------------------------------------------|----------------------|-------------------|------------------------------------------|
| `intersection($left, $right, $options = null)` | `IntersectionResult` | `isEmpty`         | `example`: a string both match           |
| `subsetOf($left, $right, $options = null)`     | `SubsetResult`       | `isSubset`        | `counterExample`: only the left matches  |
| `equivalent($left, $right, $options = null)`   | `EquivalenceResult`  | `isEquivalent`    | `leftOnlyExample`, `rightOnlyExample`    |
| `matchEquivalent($left, $right, $options = null)` | `MatchEquivalenceResult` | `isEquivalent` | `counterExample`: the shortest subject with other `$matches` |
| `acceptsPrefix($regex, $prefix, $options = null)` | `bool`          | whether some string starting with `$prefix` matches | — |
| `compile($regex, $options = null)`           | `Dfa`                | the pattern's DFA | stored in the DFA cache when one is set  |

Each of the four result objects also carries `pcreVersion`, the PCRE2 release
that ran the solver (`"10.49"` on the engine this page's examples ran
on). Two results with different stamps describe two engines' languages; compare
them only knowing that. Each carries `target` too, the `PcreTarget` the
patterns were read for: the PHP version, the PCRE2 release and the locale of
the solver's parser, which decide what a pattern means (`a{,2}` repeats from
PCRE2 10.43 and is text before) and which the running engine need not be.

The constructor takes the parser that reads the patterns, so they are read for its PHP and PCRE2 target, and a DFA cache
that keeps compiled patterns between questions: the DFAs `compile()`, `language()`, `acceptsPrefix()` and the eager
search build, and beside them the NFAs the lazy search reads (see [Search Strategies](#search-strategies)):

```php
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Solver\InMemoryDfaCache;
use PHPRegex\Parser\RegexParser;

$solver = new LanguageSolver(RegexParser::create(['pcre_version' => '10.42']), new InMemoryDfaCache());
```

`InMemoryDfaCache` keeps 1000 automata and drops the older half when full, as the library's other caches do, and
`clearCaches()` empties it with them. It also holds 150,000 transitions in all at most, some tens of MB: the oldest
automata go first, and one larger than that alone is not kept. Any `DfaCacheInterface` (a PSR-backed one, say) can take its place.

A pattern outside the regular subset (backreferences, recursion, ...) throws a `ComplexityException`
instead of returning an answer that would be wrong. The next section lists every reason.

A pattern is judged before it is read, for the target of the solver's parser. One PCRE2 refuses to compile
matches nothing an answer could describe, so every method throws for it what `validate()` says: the exception
`parse()` throws when the pattern does not parse, else a `SemanticErrorException` carrying the validation
error, its code, its offset and its hint, as `Regex::info()` does.

```php
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Parser\Exception\SemanticErrorException;

try {
    (new LanguageSolver())->intersection('/a{2,1}/', '/a/');
} catch (SemanticErrorException $e) {
    echo $e->getMessage(), PHP_EOL; // Invalid quantifier range "{2,1}": min > max.
}
```
{: data-run="library" }

The public classes of `PHPRegex\Automata` are `LanguageSolver`, `Options\SolverOptions`, `Options\MatchMode`,
`Determinization\DeterminizationAlgorithm`, `Minimization\MinimizationAlgorithm`, the four result classes in
`Solver\`, `Model\Dfa` and the `Model\DfaState` it hands out, `Solver\DfaCacheInterface`, `Solver\InMemoryDfaCache`, `TrivialMatchClassifier` with the `TrivialMatch` and `TrivialMatchKind` it returns, and `Language`. Every other class of the namespace is
`@internal` and may change in any release.

`TrivialMatchClassifier::matchedLiteral()` is a question built on `equivalent()` in full-match
mode: the one non-empty string a pattern matches, proven, or `null`. A pattern made of
literals, groups, one-member classes and fixed repetitions names its candidate, and the
solver checks the pattern against that string quoted byte by byte; a `ComplexityException`
on the way answers `null`. See [Prefilters](prefilters.md#string-functions-in-disguise).

```php
use PHPRegex\Automata\TrivialMatchClassifier;

(new TrivialMatchClassifier())->matchedLiteral('/(?:foo)/'); // 'foo'
(new TrivialMatchClassifier())->matchedLiteral('/fo?/');     // null
```

## The Language of a Pattern

`language()` hands out what the automaton of a pattern knows once built, under the match
mode of the options: whether its language is finite, how many strings of each length it
holds, each of them in order, and the strings it rejects.

```php
use PHPRegex\Automata\LanguageSolver;

$solver = new LanguageSolver();

$plates = $solver->language('/^[A-Z]{2}\d{4}$/');
$plates->isFinite();          // true
$plates->size();              // "6760000"
$plates->minLength();         // 6

$solver->language('/^[a-z]+$/')->countOfLength(20); // "19928148895209409152340197376"

iterator_to_array($solver->language('/^[ab]{2}$/')->strings(), false); // ['aa', 'ab', 'ba', 'bb']
```

Counts are exact decimal strings, however large, with no extension needed. `strings()` and
`nonMembers()` are generators: shortest first, then in code point order; they end when
the strings run out, `nonMembers()` at once for `/[\s\S]*/`, and an infinite set never
does, so take what you need. The search for the next string is bounded: past a million
steps, or 50,000 remembered states for one length, the generator throws a
`ComplexityException`. `/^(?:b|a{400})$/` hands out `b`, then throws rather than walk
every length up to 400. Each string `nonMembers()` hands out is
proven outside the language by the automaton: test fixtures with positives and negatives
both certain. Under the default full match mode a string belongs when the whole of it
matches; ask for `MatchMode::Partial` to read the subjects `preg_match()` accepts, a final
newline after `$` included. These answers are about the language of the pattern, the one its
interpreter reads. The matches [the JIT loses at a repeat](../concepts/pcre.md#matches-the-jit-loses-at-a-repeat)
are asked by `matchEquivalent()` alone; the few shapes where the JIT reads another language, as an
atomic group with an unbounded repeat before PCRE2 10.44, are refused here too, and listed under
[What the Solver Refuses](#what-the-solver-refuses).

## Lookarounds

Lookarounds keep a language regular, and the solver reads them: a password rule
`^(?=.*\d)(?=.*[a-z]).{8,}$` is a language like any other.

```php
use PHPRegex\Automata\LanguageSolver;

$solver = new LanguageSolver();

$solver->subsetOf('/^(?=.*\d)(?=.*[a-z]).{8,}$/', '/^.{8,}$/')->isSubset;     // true
$solver->equivalent('/^a(?!b)./', '/^a[^b\n]/')->isEquivalent;              // true
$solver->equivalent('/a(?=b)c/', '/[^\s\S]/')->isEquivalent;               // true: never matches
```

A lookahead is a promise about what follows: crossing it starts a run of its body's
automaton on the characters still to come, kept once that run accepts — broken, for a
negative lookahead. A lookbehind asks about what came before: the automaton of "anything,
then its body" runs from the start of the subject, and the lookbehind reads where it
stands. The product of the pattern's automaton with the pending promises and those runs is
an automaton of its own, determinized as any other (Berglund, van der Merwe and van
Litsenborgh, <q>Regular Expressions with Lookahead</q>, 2021).

A word boundary is two lookarounds in disguise, and reads as them: `\b` holds between a
word character and something else, `(?<=\w)(?!\w)|(?<!\w)(?=\w)`, `\B` where it does not.
Word characters are the engine's: `é` is one under `/u`, two bytes that are not without it.

Anchors away from the edges of the pattern read the same way. `\A` holds with nothing
before, `(?<![\s\S])`; `\z` with nothing after, `(?![\s\S])`; `$` and `\Z` before at
most a newline that ends the subject. Under `/m`, `^` holds at the start or after a newline
that more follows, and `$` before any newline or at the end. So `/a\Ab/` matches nothing,
`/(?:^|,)a/` finds an `a` at the start or after a comma, and `/^\d+$/m` checks one line
among many. Anchors at the edges, `\A` leading every alternative of a search or `\z`
closing it, still cost nothing.

The newline is the one the pattern's options set, the last of them holding: `\r` under
`(*CR)`, NUL under `(*NUL)`, and `\n` by default. Under `(*CRLF)` a line ends at `\r\n`
and at neither character alone: `^` holds after the two, `$` before them, and `\Z` before a
final `"\r\n"`, so `/(*CRLF)a$/` matches `"a\r\n"` and neither `"a\r"` nor `"a\n"`, and
`/(*CRLF)\r^\n/m` matches nothing. Under `(*ANYCRLF)` a `\r` and a `\n`
each end a line, and `\r\n` ends one too; under `(*ANY)` so do the vertical tab, the form
feed and NEL (`\x85`, U+0085 under `/u`), and under `/u` the line and paragraph separators
U+2028 and U+2029. So under the last two `^` holds between a `\r` and a `\n`, and `$`
before the `\n`: `/(*ANYCRLF)\r^\n/m` matches `"\r\n"`, and `\Z` holds before a final
`"\r\n"`, `"\r"` or `"\n"`. A search under these two, or under `(*CRLF)`, may skip a match
that starts between a `\r` and the `\n` after it, where the pattern writes neither, or after
its first try where a `^` under `/m` or a `.*` leads it, which the JIT does not always do.
It skips no other start, so the solver reads the search both ways, every start and every
start but those, and answers where both read alike: `/(*ANYCRLF)\r^\n/m` and
`/(*ANYCRLF)b?$/m` are read. Where they differ, it answers when what the pattern writes
says which starts the engine tries, with the JIT and without. A pattern
that writes a `\r` or a `\n` as a character of its own (`\n`, `\x0a`, `\cJ`, or in a
class as one of its characters or either end of a range: `[\r\n]`, `[^a\n]`, `[\n-\x0c]`),
in a branch no subject takes too, is searched from every start, with the JIT and
without, unless each of its alternatives starts with `^` or `.*`: it is read as written.
`/(*ANYCRLF)\na/` finds `"\na"` in `"\r\na"`, and so do `/(*ANYCRLF)[\r\n]a/` and
`/(*ANYCRLF)\sa|[^\s\S]\n/`, where `/(*ANYCRLF)\sa/` finds nothing without the JIT. A class
that leaves one character out, `[^\n]`, is that character negated to PCRE2, and writes
none: neither does a range that only holds them, `[\x00-\x20]`. A pattern that spells
neither anywhere, read as bytes, that matches one character or none, and whose classes
each hold both or neither, is searched from every start but that one, and read so: the
engine looks for a start by the characters a match may start with, tries the `\r` and
goes past the `\n`. `/(*ANYCRLF)\s\z/` finds nothing in `"\r\n"`, and `/(*ANYCRLF)^$/m`
no empty line in `"x\r\n"`, whose only one stands between the `\r` and the `\n`. Any other
search is refused: with two characters the JIT looks for the second, and `/(*ANYCRLF)\sa/`
finds `"\na"` in `"\r\na"` with it and nothing without; a class that holds one of the two
alone leaves the `\r` untried, and `/(*ANYCRLF)[\x00-\x0c]\z/` finds the `\n`; and under
`/u` a character is more than one code unit. A match of the whole
string starts at its start, and is read whatever the pattern.

Under `(*CRLF)` the newline is two characters, which no set of one character says: the dot
and `\N` take a `\r` and a `\n`, each alone, and not the `\r` a `\n` follows. The solver
reads each as the set with a lookahead before it, `(?!\r\n)`: `/(*CRLF)a.\n/` matches
`"a\n\n"` and finds nothing in `"a\r\n"`. So a dot there reads like no class, and unlike
the dot under `/s`, which takes every character.
Inside a lookaround such a dot would be a lookahead inside another, and is refused.

A lookaround inside a lookaround, an anchor or word boundary inside one, and the non-atomic
`(*napla:...)` are refused. The product can grow large; the usual NFA and DFA budgets bound it,
and the [work budget](#safety-limits--work-budget) counts its moves.

## What the Solver Refuses

One taxonomy, one exception (`ComplexityException`), one message per reason,
for a pattern the engine compiles: one it refuses is refused before any of
these, with [the validation error](#php-api).
The messages below are the texts the library prints; `getMessage()` returns them
verbatim:

| the pattern holds …                       | the message begins … |
|-------------------------------------------|----------------------|
| a backreference, subroutine call, callout or control verb | `Backreferences, subroutines, callouts and control verbs carry match state the automata solver cannot read as a pure language.` |
| an extended grapheme cluster, `\X`         | `An extended grapheme cluster, "\X", ends where the Unicode segmentation rules say, which the automata solver does not read.` |
| `\C` under UTF, in a tree read without validation, as `graph` reads one | `Under UTF, "\C" matches one code unit, which can split a character, and the automata solver does not read it.` |
| a class whose characters the library cannot tell for the PCRE2 of the target: behind `(*NO_JIT)`, one the interpreter of 10.45 and later may misread, `[\x{100}\x{3F4}-\x{520}]` under `iu` | `Which characters this class matches is not known for the PCRE2 of the target, so the automata solver does not read it.` |
| a conditional group                        | `Conditional groups branch on match state the automata solver cannot read as a pure language.` |
| a lookaround inside a lookaround           | `A lookaround inside a lookaround is beyond what the automata solver reads.` |
| an anchor inside a lookaround              | `An anchor inside a lookaround is beyond what the automata solver reads.` |
| a non-atomic lookaround, `(*napla:...)`    | `A non-atomic lookaround, (*napla:...) or its kind, backtracks into its body, which the automata solver does not read.` |
| an atomic group (and `\R`, which keeps the `\n` of a `\r\n`) the solver cannot prove inert | `Atomic groups commit to their first match and never retry, which is ordered behaviour the solver cannot read as a pure language.` |
| `\K` or `\G`                               | `\K and \G read where a match starts or stood before, which the automata solver cannot read as a pure language.` |
| a possessive quantifier the solver cannot prove inert | `Possessive quantifiers never give back what they matched, which is ordered behaviour the solver cannot read as a pure language.` |
| a character repeated before an atomic group or a possessive repeat of a group that may match nothing, `a+(?:b)?+a` | `PCRE2 makes a character repeated before a possessive or atomic group that may match nothing possessive, as if the group could not be skipped, which the automata solver does not read.` |
| without `u`, under a target that names no locale but C, a commitment proven on a byte past ASCII against `\w`, `\s`, a POSIX class or a class under `i` that folds apart | `Without "u", PHP hands PCRE2 the character tables of the locale a program sets: a possessive quantifier or an atomic group proven on a byte past ASCII beside a class holds under the tables of C alone, and the target names no other locale.` |
| without `u`, unless the target names a locale whose tables leave 0xFF out of `\w`, a repeat of the byte 0xFF with `\w` after it, or of `\w` with that byte after it, `\xFF+\w` | `Without "u", PCRE2 makes a repeat of the byte 0xFF possessive before "\w", and one of "\w" before that byte, as if 0xFF were no word character, which the tables of a locale may make it: the automata solver does not read that, and the target names no locale whose tables leave 0xFF out of "\w".` |
| a repeat of `\h` or `\v` with `\S` after it, or of `\S` with `\h`, `\v` or `\R` after it, where `\S` may take one of their characters: without `u` or `(*UCP)`, or under `(?aS)`, unless the target names a locale whose tables hold the byte in `\s`; `\v+\S`, `\S+\h` | `PCRE2 makes a repeat of "\h" or "\v" possessive before "\S", and one of "\S" before "\h", "\v" or "\R", as if they shared no character, yet "\S" takes 0x85 and 0xA0 where the character tables leave them out of "\s", as those of C do, and under UTF, without UCP or under "(?aS)", the characters of "\h" and "\v" past 0xFF, which the automata solver does not read.` |
| a repeat of a Unicode property, `\w`, `\s` and `\D` under `u` or `(*UCP)` included, with another after it that PCRE2 holds apart though they share a character: `\w+\p{Pc}`, `\w+\p{M}`, `\s+\p{Cf}`, `\p{Xan}+\P{L&}`, `\p{Han}+\p{Hiragana}`, and before PCRE2 10.50 `\P{L}+\P{N}` | `PCRE2 makes a repeat of a Unicode property possessive before another one, "\w", "\s" and "\D" being properties under "u", where it looks the two up in a table that holds some apart though they share a character: "\w" and "\p{Pc}", a mark or a connector, "\s" and "\p{Cf}", two scripts, two refused properties before PCRE2 10.50. The automata solver does not read that; a class around one of them, "[\p{Pc}]", has PCRE2 read the repeat as written.` |
| a dot, `s` not in force, or `\N` repeated some number of times with `\R` right after it, or `\R` repeated with such a dot or `\N` right after it, under any newline convention but `(*ANY)`, or with `\s` right after it, under any: `.*\R`, `(.+)\R`, `\R?.`, `\R+\s` | `PCRE2 makes a repeat of the dot or "\N" possessive before "\R", and one of "\R" before a dot, "\N" or "\s", as if "\R" took no character they take, which the automata solver does not read.` |
| an anchor, an assertion or a lookaround in a group repeated no time, <code>(?:x&#124;(?=a)){0}</code> | `An anchor, an assertion or a lookaround in a group repeated no time still moves where PCRE2 tries a match, which the automata solver does not read.` |
| a dot, or a class that leaves out no character but the newlines, repeated from zero without bound in an alternative after the first of a group repeated no time, <code>(?:x&#124;.*){0}</code>, which PCRE2 reads as the item the pattern opens with | <code>A dot repeated from zero without bound in an alternative after the first of a group repeated no time still moves where PCRE2 tries a match, "/(?:x&#124;.*){0}a/" finding nothing in "ba", which the automata solver does not read.</code> |
| a surrogate code point the pattern names under `/u` | `PCRE refuses any pattern that names a surrogate code point, which the automata solver cannot read as a pure language.` |
| under `(*CRLF)`, a dot without `/s` or `\N` inside a lookaround | `Under (*CRLF) the dot reads a "\r" alone but not one before a "\n", which the automata solver does not read inside a lookaround.` |
| a search under `(*CRLF)`, `(*ANYCRLF)` or `(*ANY)` that may find a match only from between a `\r` and a `\n` | `A search under (*CRLF), (*ANYCRLF) or (*ANY) may skip a match that starts between "\r" and "\n", which the solvers do not read.` |
| a lookahead opening the pattern on a character the pattern requires again, for a target before PCRE2 10.45, or in the other case, for any target: `(?=a)b?a`, `(?=a)b?A` under `i`; one opening on a group repeated no time whose second alternative starts with a character, where a match may start with another, for any target: <code>(?=(?:x&#124;y){0})a?</code>; one opening on a letter past ASCII under `iu` whose other case starts with another byte, for a target before 10.34: `(?=ÿ).`; an empty intersection, and a subset of which it is the left side, are still answered | `PCRE2 looks for the character a lookahead opening the pattern asserts, then for the one the pattern requires past it, and misses a match where the two are one character: the same before PCRE2 10.45, "/(?=a)b?a/" finding nothing in "a", or one in the other case, "/(?=a)b?A/i" nothing in "a"; it takes the case of the first alternative of the lookahead that starts with the character, "/(?=A|[Aa])/" finding nothing in "a"; it takes the character from the second alternative of a group repeated no time the lookahead opens on, "/(?=(?:x|y){0})a?/" finding nothing in "a"; and before 10.34 it takes the first byte of a letter past ASCII read in either case as it is written, "/(?=ÿ)./iu" finding nothing in "Ÿ", which the automata solver does not read.` |
| without `u`, for a target whose tables give the byte 0xFF another case, as ru_RU.KOI8-R and fr_FR.ISO8859-15 do, 0xFF and that case read as one character: `\xFF` under `i`, `[\xFF\xDF]`; an empty intersection, and a subset of which it is the left side, are still answered | `Without "u", PCRE2 looks for the byte 0xFF in its own case alone where a match starts with it or must hold it, though the tables of the target's locale give it another case: "/\xFF/i" finds no "\xDF" under ru_RU.KOI8-R without the JIT, and "/a\xFF/i" none in "a\xDF" with it, which the solvers do not read.` |
| for a target before PCRE2 10.44, one character repeated without an upper bound in an atomic group, or in one repeated by `{1}+`, `{1,2}+` or `{2,}+`: <code>(?>b+&#124;)b</code>; an empty intersection, and a subset of which it is the left side, are still answered | <code>Before PCRE2 10.44 the JIT may go on through a branch an atomic group never tried, or miss a match, where a character repeated without an upper bound stands in the group, or in one repeated possessively at least once: "/(?>b+&#124;)b/" finds "b" in "bb", which the solvers do not read.</code> |
| for a target of PCRE2 10.34 to 10.39, a class of the two cases of a letter of one byte but `k` and `s`, repeated twice or more: `[aA]{2}`; an empty intersection, and a subset of which it is the left side, are still answered | `PCRE2 10.34 to 10.39 may look for the letter of a class of its two cases, repeated twice or more, in the case written first alone: "/[aA]{2}/" finds nothing in "AA", which the solvers do not read.` |
| for a target of PCRE2 10.43 to 10.45, a lookbehind with a branch of more than one length after a first one of one length: <code>(?<=x&#124;b{1,2})</code> | <code>Before PCRE2 10.46, without the JIT, a lookbehind branch of more than one length may read nothing after a first branch of one length: "/(?<=x&#124;b{1,2})b/" finds nothing in "bb", which the solvers do not read.</code> |
| for a target before PCRE2 10.35, a lookbehind compiled with no length: `(?<=(?=(?<=b)a)a)` before 10.34, one after a `(?(DEFINE)...)` on 10.34 | `Before PCRE2 10.35 a lookbehind may be compiled with no length, and reads from where it stands: before 10.34 one inside a lookahead of another, "/(?<=(?=(?<=b)a)a)c/" finding nothing in "bac", on 10.34 one after a DEFINE group, "/(?(DEFINE)(?<n>a))(?<=b)c/" finding nothing in "bc", which the solvers do not read.` |
| `(*NOTEMPTY)` or `(*NOTEMPTY_ATSTART)`, which PHP's JIT ignores | `(*NOTEMPTY) and (*NOTEMPTY_ATSTART) refuse an empty match without the JIT and are ignored with it, which the automata solver does not read.` |
| the flag `A`                               | `Unsupported regex flags for automata: A.` (the pattern's own flags, in order) |

Two refinements inside those rules:

- **Anchors.** `^`, `$`, `\A`, `\z` and `\Z` are read wherever they stand,
  under `/m` too; see [Lookarounds](#lookarounds). Inside a
  lookaround they stay refused, with the message above.
- **Possessive quantifiers and atomic groups are refused — except when nothing
  that follows can take the characters back.** `/^a*+a$/` matches nothing at
  all, an ordered fact no pure language can say, so it is refused; but `a++`
  before `c?d` holds, because everything after it starts with characters its
  atom cannot match. The rule reads the first characters of everything that
  follows — the rest of the sequence, through followers that may be skipped,
  and past the sequence's own end through what follows the capture, the
  alternation branch or the repetition body it sits in, the loop's own first
  characters included — case- and flag-aware, so Symfony's `[^/]++` route
  requirements keep being analyzed. A flat chain of
  possessives (`/x*+ab*+/`) is refused: the second possessive sits beyond the
  next part, which is exactly what the rule cannot see across. So is a
  possessive whose atom may match one iteration more than one way, as
  `(?:ab?)++`, `(?:a{2,3})++` or `(?:a(?:bc|b))++`: it gives back nothing
  inside an iteration either, where the greedy spelling would give a `b` back
  to a follower `b`. The atom is a class, a literal, a sequence of them, or an
  unbounded greedy run of one class (`(?:a+)++`); a lazy run stops at its
  first character, and `(?:a+?){2}+` is refused.

  An atomic group reads as its body when there is nothing it would keep that
  a follower needs back: a body that matches one fixed way (`(?>ab)`), a
  greedy run the rule above proves (`/^(?>\d+)-x$/`), or fixed branches of
  which none tried first may match the start of a later one, and a later one
  that may match the start of an earlier one stops where nothing that follows
  starts: `/(?>ab|a)c/` holds, `/(?>a|ab)c/` is refused. `\R` is the atomic
  group `(?>\r\n|\v)` to PCRE under the default `(*BSR_UNICODE)`, and
  `(?>\r\n|[\r\n])` under `(*BSR_ANYCRLF)`: either way it holds unless a
  `\n` may follow it.

  PCRE2 also makes a dot or `\N` repeated some number of times possessive
  before `\R`, and `\R` repeated before a dot, `\N` or `\s`, as if the two
  shared no character. Yet the dot leaves out the newline of the convention
  only, and `\R` takes every newline: `/^.*\R\z/` finds no match in `"a\r"`,
  where `/^[^\n]*\R\z/` and `/^(?:.)*\R\z/` find it, and `/^\R?.\z/` none in
  `"\r"`, with the JIT and without. `\s` takes `\r`, `\n`, `\v` and `\f`
  under every convention: `/^\R+\s\z/` finds nothing in `"\r\r"`, where
  `/^(?:\R)+\s\z/` finds it. PCRE2 reads what comes right after the repeat,
  past the end of the groups it stands in and into the groups that follow,
  so `/^(.*)\R\z/` and `/^.*(\R)\z/` lose the match too. Such a pattern is
  refused, and reads like no other: taking the group off `(?:.)*` or
  `(?:\R)+` there is no rewrite. A repeat counted once (`.{2}\R`), one a
  character follows first (`.*a\R`), a dot under `s` (`/^.*\R\z/s` finds
  `"a\r"`), and a dot or `\N` under `(*ANY)`, whose dot takes no newline of
  `\R`, are read as written. `\R` repeated
  before `\s` is refused under `u` too, where PCRE2 reads `\s` as a property
  and leaves the repeat as written but for an ASCII option, `(?aS)`. A part
  spliced into a larger pattern meets what stands around it: one that may
  end with such a repeat, start with a dot or `\s`, or match nothing reads
  alike another only where both write that end the same, as `.[0-9]` and
  `.\d` do, or `(?:a?)` and `a?`, a group that does not repeat reading as
  its body; between `\R?` and a dot, `[0-9]*` finds `"\r"` and `\d*`
  nothing, and after `\R?`, `[\s]x` finds `"\rx"` and `\sx` nothing.

  A lookbehind branch that matches more than one length, as `\R` does,
  compiles from PCRE2 10.43 on when its length is bounded, up to a limit PCRE2
  sets when it is built, 255 characters by default: there, `/(?<=a{1,255})x/`
  compiles, `/(?<=a{1,256})x/` and `/(?<=a+)x/` do not. Before 10.43,
  `/(?<=\R)/` is a compile error, where `/(?<=a|bc)x/`, each branch of one
  length, compiles. Its body must end where the lookbehind stands, and PCRE2's
  interpreter lets a commitment run past that place and fail there, where its
  JIT reads the subject as ending at it: `/(?<=\R)/` does not hold between
  `\r` and `\n` under `pcre.jit=0`. A commitment a lookbehind ends with is
  read as if any character followed it, so `(?<=\R)` and `(?<=a{1,2}+)` are
  refused and `(?<=\Rx)` holds.

An atom the engine itself refuses to define (the character-set query PCRE
rejects) is a refusal too, never an approximation: under the first message,
and for a class under the one that says its characters are not known. This
solver answers languages, it does not read anything <q>as any character</q>.
Naming a surrogate code point under `/u` — a literal `\x{D800}`, a class
member, or the endpoint of a range — is refused before the taxonomy: PCRE
refuses to compile the pattern at all, so there is no language to read, and
the solver throws the validation error, `Code point "\x{D800}" is a surrogate,
which is not allowed in Unicode mode.` A range that straddles the block with
both endpoints outside it (`[\x{D7FF}-\x{E000}]`) is legal, and its set keeps
the two real ends with the hole out.

On the command line a refusal prints `FAIL Comparison not supported:` and
its message, `FAIL Comparison not supported: Backreferences, subroutines,
callouts and control verbs carry match state the automata solver cannot read
as a pure language.` for `/(a)\1/`, and the command exits with code 1. A
pattern the engine refuses prints its validation error instead, with the place
it points at: `FAIL Invalid pattern 1: Invalid quantifier range "{2,1}": min > max.`

## How it Works (Under the Hood)

PHPRegex follows a formal pipeline:

1. The pattern's normalized form (HIR) — where every character set is already
   the engine's — becomes an NFA (Thompson construction)
2. The product of the two automata is searched breadth first for a string
   both take (`intersection()`), or the left one takes and the right one does
   not (`subsetOf()`, and each side of `equivalent()`)

The breadth-first search guarantees the **shortest possible counter-example**
when one exists, and of those the least.

## Search Strategies

`intersection()`, `subsetOf()` and `equivalent()` search one of two products:

- **lazy** (default): the product of the NFAs, built as it is reached. An
  intersection pairs the states of both NFAs and determinizes neither; an
  inclusion pairs the left NFA with the right one determinized one reached
  state at a time. The search stops at the depth of the shortest witness:
  `/a|(?:b{11})+/` meets `/a|(?:b{13})+/` at `a`, without the 143 pairs the
  two `b` loops lead to.
- **eager**: both patterns are determinized and minimized, and the product
  of the two DFAs is searched.

Neither wins everywhere. `/(a|b)*a(a|b){15}/` meets `/b+/` in a handful of
pairs, where its DFA passes the 10,000-state limit; 2,000 branches `a|a|…`
start four million pairs of NFA states, where their DFA holds three states.
The lazy search keeps its pairs under `maxDfaStates`, each counted as it is
reached, and charges each move to `maxTransitionsProcessed`; past either
limit it gives up and leaves the answer to the eager search, which reads the
patterns under its own limits: the answer is the eager one's, and so is a
refusal. For a pattern read as UTF-8 beside one read as bytes, the search is
the eager one.

A difference starts with the least string of the left pattern, which needs no
DFA: where the right pattern does not match it, no string of the left one
comes before it, and it is the answer. Matched whole, `/[ab]*a[ab]{25}/` and
`/[ab]*b[ab]{25}/`, whose DFA passes the 10,000-state limit, differ on 26 `a`
and on `b` before 25 `a`. Two patterns that share their least string are
searched as above, and refused past the limits:
`/[ab]*a[ab]{25}/` and `/(?:a|b)*a[ab]{25}/` are.

A DFA cache does not choose the search: the lazy one runs first with a cache
as without one, and the eager one, when it runs, reads its DFAs from the cache
and compiles into it. Beside the cache, the solver keeps the NFA of each
pattern the lazy search read, bounded as the DFAs are and emptied with them,
so that a route compared with every other route is built once.

The strategy is the solver's own choice: `Options\SolverStrategy`,
`SolverOptions::withStrategy()` and `strategy()` are `@internal`, and a minor
release may change them. So are `withStatesRead()` and `statesRead()`, which
bound a comparison further for the MCP server.

## Determinization Strategies

PHPRegex determinizes NFAs using a selectable strategy:

- **subset**: classic powerset construction.
- **subset_indexed** (default): pre-indexes the moves by classes of the alphabet, the ranges that every set of
  the automaton holds alike, and reads each class once for each state rather than each range.

The indexed strategy typically runs faster at the cost of a slightly higher memory footprint.

### Selecting a Strategy

CLI:

```bash
vendor/bin/regex compare '/foo/' '/bar/' --determinizer=subset_indexed
```

Symfony bundle:

```yaml
# config/packages/php_regex.yaml
php_regex:
  automata:
    determinization_algorithm: subset_indexed
```

You can also set it programmatically:

```php
use PHPRegex\Automata\Determinization\DeterminizationAlgorithm;
use PHPRegex\Automata\Options\SolverOptions;

$options = new SolverOptions(
    determinizationAlgorithm: DeterminizationAlgorithm::SubsetIndexed,
);
```

## Minimization Strategies and Complexity

PHPRegex minimizes DFAs before comparison to shrink the product graph and keep searches fast.

- **Hopcroft worklist** (default): `O(|Σ_eff| · n log n)`
- **Moore partition refinement**: `O(|Σ_eff| · n^2)`

**Effective alphabet (`Σ_eff`)** means only the symbols that actually appear as DFA transitions are iterated.
This avoids scanning a full Unicode range and keeps minimization proportional to real symbols. For byte-mode
DFAs, `Σ_eff` is at most 256 symbols and often much smaller; under `/u` it counts the code-point ranges the
patterns actually use, not the whole `U+0000`-`U+10FFFF` span.

### Selecting a Strategy

CLI:

```bash
vendor/bin/regex compare '/foo/' '/bar/' --minimizer=moore
```

Symfony bundle:

```yaml
# config/packages/php_regex.yaml
php_regex:
  automata:
    minimization_algorithm: hopcroft
```

You can also override it per command:

```bash
bin/console regex:compare '/foo/' '/bar/' --minimizer=moore
```

## Performance

Asking the engine for a character set costs one scan per distinct atom, and the
answers are cached per process: the same `\w` under `/u` is asked once, whatever
the number of patterns. Measured over the project's corpus of about 1,700
real-world patterns:

- 715 distinct atoms scanned once per process, 1.77 s one-time — about 18 % of
  a cold corpus-wide comparison pass;
- after that one-time cost, the migrated solver runs at parity cold (0.91x the
  pre-migration time) and faster warm (0.80x), while answering 56 corpus
  patterns the old conversion refused.

On the Optimizer side, the solver that verifies rewrites keeps a DFA cache, so
a repeated `optimize()` of the same pattern answers from the cache instead of
rebuilding both automata — measured at roughly two orders of magnitude on the
second run of the corpus' equivalence questions; a single pass is unchanged.

## Safety Limits & Work Budget

Large patterns can cause determinization or minimization to grow quickly, and
`matchEquivalent()` steps one thread per branch of a wide alternation at every
character. You can enforce a hard work budget using
`SolverOptions::maxTransitionsProcessed`: it counts the transitions of the
determinization and the minimization, the pairs of states a comparison of two
automata visits, one unit per range of the alphabet for each pair, and the
threads the match solver steps, four states they go through, four positions of
groups they carry, or 64 bytes of what it writes of them, counting as one thread more.
The determinization counts each transition it writes, one per range of the
alphabet for every state: a Unicode class such as `\pL` splits the alphabet
into hundreds of ranges, so a pattern with a few hundred states reaches the
budget, and the memory its table would take stays bounded. The moves are read
once for each class of those ranges, and the minimization splits its groups on
one range of each: four lookaheads of Unicode classes before `.{16,}`, some two
hundred states over two thousand ranges, fit the default budget. Before it steps a
thread, the match solver also counts the ranges of the classes it splits its
alphabet with, and each class it tests every range against: a literal of a
thousand distinct characters under `u` reaches the default budget there, in
milliseconds, and its `phase` is `match exploration`. Each step then counts,
for every symbol of that alphabet, one unit and one more for each class of the
active threads it tests the symbol against. Its automaton stops at
`maxNfaStates`, counted at every state it adds, one per character of a
literal included.

```php
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Exception\ComplexityException;

$solver = new LanguageSolver();
$options = new SolverOptions(maxTransitionsProcessed: 200000);

try {
    $solver->subsetOf('/[a-z]+/', '/[a-z0-9]+/', $options);
} catch (ComplexityException $exception) {
    $diagnostic = $exception->diagnostic;
    // ['phase' => 'determinize'|'minimize'|'comparison'|'lookaround bodies'|'lookaround product'|'match exploration', 'states' => ..., 'transitions' => ..., 'alphabet' => ..., 'consumed' => ..., 'limit' => ...]
}
```

When the budget is exceeded, a `ComplexityException` is thrown with a diagnostic payload:

- `phase`: `determinize`, `minimize`, `comparison`, `lookaround bodies`,
  `lookaround product` or `match exploration`
- `states`: number of DFA states seen so far; in `comparison`, the pairs of
  states visited; in `lookaround product`, the states of the product built so
  far; in `match exploration`, the states of the two match automata together
- `transitions`: NFA/DFA transition count at the time of failure
- `alphabet`: effective alphabet size; in `lookaround product`, the classes
  the alphabet is split into, 0 until it is
- `consumed`: work units consumed
- `limit`: configured budget

A state cap reached (`maxNfaStates`, `maxDfaStates`, the match solver's
configurations) carries a `phase` and the `limit` too, and so do the budgets
of a `Language` (`product`, 100,000 pairs of states; `enumeration`, the
50,000 lengths and states `strings()` and `nonMembers()` remember and the
million steps they take between two strings). A construct the automata do not
read (a backreference, a lookaround the solver refuses) carries no `limit`:
the diagnostic tells <q>too costly to answer</q> from <q>outside what the solver
reads</q>. The exception says it typed: `isLimitReached()` is true when a budget
ran out, and `$phase` (`?string`) and `$limit` (`?int`) are the diagnostic's
`phase` and `limit`, null when it names none.

```php
use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Options\SolverOptions;

try {
    (new LanguageSolver())->equivalent('/^(a|b)*a(a|b){6}$/', '/^[ab]*a[ab]{6}$/', new SolverOptions(maxDfaStates: 20));
} catch (ComplexityException $exception) {
    var_dump($exception->isLimitReached()); // bool(true)
    var_dump($exception->phase);            // string(15) "determinization"
    var_dump($exception->limit);            // int(20)
}
```
{: data-run="library" }

The bodies of a pattern's lookarounds are compiled to automata of their own,
and they share one allowance between them rather than one each: a single
budget of `maxTransitionsProcessed` counts, for all of them together, every
body built, its NFA states, the work of its determinization and minimization,
and the transitions its DFA keeps; the NFA and DFA states of all bodies count
against `maxNfaStates` and `maxDfaStates` together. A budget that answers
`/(?=a{10})/` and `/(?=b{10})/` one at a time can refuse
`/(?=a{10})(?=b{10})/`, and the diagnostic then names the `lookaround bodies`
phase. A lookaround repeated by a quantifier, `(?:(?=a{99})){100}`, is one
body compiled once, not a hundred.

The product of the pattern's automaton with those bodies then has a budget of
`maxTransitionsProcessed` of its own, and its diagnostic names the
`lookaround product` phase. It first splits the alphabet into classes, the
characters that belong to the same sets of the pattern and of the bodies: one
unit for each stretch of the alphabet a set covers, and one for each stretch
kept. Then every move is one unit: a step that reads nothing, or a transition
read on one class, whether it leads to a state or breaks a promise. A Unicode
class cuts the alphabet into hundreds of stretches but only two classes, so
the product reads each state on a few classes: twelve lookaheads of Unicode
classes, `/^(?=.*\p{Lu})(?=.*\p{Ll})(?=.*\p{N})...{12,}$/u`, reach
`maxNfaStates` after some 34,000 units of the product, fewer than the 82,000
their twelve bodies count.

Use this to surface safe failure messages in CI or tooling.

## Limitations

- Supports the **regular subset** of PCRE only — no
  backreferences, no recursion, no atomic or possessive construct the follower
  rule cannot prove inert. Every refusal names its reason; see
  [What the Solver Refuses](#what-the-solver-refuses).
- The pattern flags `i`, `s`, `u`, `D`, `m` and `r` are read; `x`, `U`, `n`, `J`, `S` and `X`
  change nothing a language says. `A` is refused, and so is a dot or `\N` under `(*CRLF)`
  inside a lookaround, and a search under `(*CRLF)`, `(*ANYCRLF)` or `(*ANY)` that may find a match only from
  between a `\r` and a `\n`, and so are `(*NOTEMPTY)` and `(*NOTEMPTY_ATSTART)`. Every
  newline convention moves the anchors as the engine does.
- In partial match mode, a search, `$` and `\Z` also match before a newline that ends
  the subject, as PCRE's do without `/D`: `/^ab$/` matches `"ab\n"`, `/^ab\z/` does not.
  A full match covers the whole subject, so there `$` is the end of the subject.
  Inline flags (`(?i:...)`) are applied where they hold, inline `r` and the ASCII
  options (`(?aD)`, `(?aW)`, …) included; `(?^)` clears `r` and keeps the ASCII
  options, as PCRE does. Under Unicode properties `(?aW)` keeps the `\b` of `[[:<:]]` and
  `[[:>:]]` to ASCII and not their look, which PCRE2 reads as `\p{Xwd}`:
  `/(?aW)a[[:<:]]é/u` matches `aé`.
- Case-insensitive matching folds single code points, as the engine folds
  them. A fold that produces several code points (the Turkish `İ`, the `DŽ`
  digraph) is outside the model: under `/iu`, `k` still matches the Kelvin sign
  U+212A and `s` the long s U+017F, while the dotless `ı` stays apart.
- Under `/u` the sets cover the code points minus the surrogates
  `U+D800`-`U+DFFF`; without `/u` the alphabet is the 256 bytes, and a
  multi-byte subject is read byte by byte, as the engine does without `/u`.
- Partial matching is modeled as **Σ\* L Σ\***; an anchor reads where it stands.
- A language holds every string a pattern matches however long the engine
  takes to find it: the match limits, `(*LIMIT_MATCH=…)`, `(*LIMIT_DEPTH=…)`,
  `(*LIMIT_HEAP=…)`, `pcre.backtrack_limit` and `pcre.recursion_limit`, are
  not read. Where the engine runs out of one, `preg_match()` returns `false`
  and `preg_last_error()` names the limit, neither a match nor its absence:
  without the JIT, `/(*LIMIT_MATCH=10)(?:a|b)*c/` gives up on `"abab…abc"`,
  and the solver answers it equivalent to `/(?:a|b)*c/`.
