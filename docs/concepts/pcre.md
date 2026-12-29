---
description: "How PCRE2 relates to PHP and other engines: syntax by PCRE2 release, target versioning, a known JIT crash, and the engine comparison matrix."
head_title: "PCRE2 against other regex engines"
---
# PCRE vs Other Engines

**PCRE** (Perl Compatible Regular Expressions) is the regex engine used by PHP's `preg_*` functions. Understanding PCRE helps you write better patterns and avoid compatibility issues.

<div class="page-filter">
  <label class="visually-hidden" for="page-filter-input">Filter the PCRE concepts page</label>
  <input type="search" id="page-filter-input" data-unit="sections" data-unit-level="any" placeholder="Filter by section or engine — e.g. lookbehind, unicode, RE2" autocomplete="off" spellcheck="false">
  <span class="page-count"></span>
</div>
<p class="page-empty" role="status" hidden>Nothing matches that filter — try a shorter fragment, or press Escape to see the whole page again.</p>

## What is PCRE?

PCRE is a regular expression engine that:

- Powers PHP's `preg_match()`, `preg_replace()`, etc.
- Is based on Perl's regex syntax
- Supports advanced features like lookarounds, recursion, and Unicode
- Uses backtracking for pattern matching

## PCRE in PHP

The `preg_*` family - what each function returns, with examples - is tabulated in the [Regex in PHP guide](../guides/regex-in-php.md#php-regex-functions).

### PCRE Version in PHP

```php
// Check your PCRE version
echo PCRE_VERSION, PHP_EOL; // e.g. 10.42 2022-12-11
```

Some syntax depends on that release. PHP 7.3 bundles PCRE2 10.32, the first
PHP on PCRE2; PHP 7.4 bundles 10.33 (10.34 from 7.4.6, 10.35 from 7.4.12), PHP
8.0 bundles 10.35, PHP 8.1 bundles 10.39 (8.1.0 bundled 10.37), PHP 8.2 and 8.3
bundle 10.40 and 10.42; PHP 8.4 bundles 10.44, which reads PCRE2 10.43's
additions:

| Syntax | Example | Needs |
|---|---|---|
| Alphabetic names of the assertions and of the atomic group | `(*pla:a)`, `(*positive_lookbehind:a)`, `(*atomic:a)` | PCRE2 10.33, PHP 7.4 |
| A brace opening no quantifier, holding a number past 65535, read as text | `a{65536` | PCRE2 10.37, PHP 8.1 |
| A property name spelled loosely: another case, spaces, hyphens or underscores dropped | `\p{greek}`, `\p{Old Italic}`, `\p{lu}` | PCRE2 10.40, PHP 8.2 |
| Script and script extension tables, four-letter script codes | `\p{sc:Greek}`, `\p{scx:Greek}`, `\p{Grek}` | PCRE2 10.40, PHP 8.2 |
| Bidi classes and binary properties | `\p{bc=L}`, `\p{Bidi_Control}`, `\p{Alphabetic}` | PCRE2 10.40, PHP 8.2 |
| Variable-length lookbehind | `(?<=ab?)` | PCRE2 10.43, PHP 8.4 |
| Caseless restrict option | `(?r)` | PCRE2 10.43, PHP 8.4 |
| ASCII options: `a` alone, or with one of `D`, `S`, `W`, `P`, `T` | `(?aD)` | PCRE2 10.43, PHP 8.4 |
| Spaces inside braced escapes and references | `\x{ 41 }`, `\g{ 1 }`, `\k{ name }` | PCRE2 10.43, PHP 8.4 |
| Open minimum and spaces in a repeat count (literal text before) | `a{,2}`, `a{ 2 }` | PCRE2 10.43, PHP 8.4 |
| Unicode 15 script names | `\p{Kawi}`, `\p{Nag_Mundari}` | PCRE2 10.43, PHP 8.4 |
| Unicode 16 script names, and the binary properties PCRE2 10.45 added | `\p{Garay}`, `\p{IDS_Unary_Operator}` | PCRE2 10.45, bundled by no PHP release yet |
| Unicode 17 script names | `\p{Sidetic}`, `\p{Tolong_Siki}` | PCRE2 10.48, bundled by no PHP release yet |
| `^` after spaces in a property | `\p{ ^Lu}` | PCRE2 10.45, bundled by no PHP release yet |
| Casing settings at the start of the pattern | `(*CASELESS_RESTRICT)`, `(*TURKISH_CASING)` | PCRE2 10.45, bundled by no PHP release yet |
| `\k` read as the letter inside a class | `[\k]` | PCRE2 10.45, bundled by no PHP release yet |
| Substring scan assertions | `(*scan_substring:(1)abc)`, `(*scs:(1,<name>)abc)` | PCRE2 10.45, bundled by no PHP release yet |
| Perl extended classes | `(?[ \p{L} - [aeiou] ])`, `(?[ \d & ![3] ])` | PCRE2 10.45, bundled by no PHP release yet |
| Calls that return capture groups | `(?1(2,<name>))`, `(?R(1))`, `(?&name('id'))` | PCRE2 10.47, bundled by no PHP release yet |
| `\K` inside a lookaround | `(?=a\K)` | allowed up to PHP 8.4; PHP 8.5 compiles without `PCRE2_EXTRA_ALLOW_LOOKAROUND_BSK` and refuses it |

#### A JIT bug in PCRE2 10.47 to 10.49

The JIT of PCRE2 10.47 to 10.49 writes out of bounds when a capturing group
repeated possessively without an upper bound holds a call that returns that
same group: `/(a(?R(1)))*+b/`, `(?1(2))` inside group 2 repeated with `++`,
`/(?<n>a(?R(<n>)))*+b/`. It gives the group a frame of the wrong size. The
interpreter is safe, and PCRE2 10.50 fixes the JIT (advisory
GHSA-xp6h-2mfg-88g9). PHP bundles none of these releases; a PHP linked to
the system's PCRE2, as Homebrew builds it, runs them. Measured on PHP 8.4
linked to 10.49, `pcre.jit=1`, each pattern on a subject it reaches the call
on (`"aaab"`, `"aak"`):

| shape | result |
|---|---|
| the group repeated with `*+`, `++`, `{0,}+` or `{1,}+`, the call anywhere in it, in a nested group or a lookahead too | the process dies (SIGBUS, SIGSEGV, or an abort on a huge allocation) |
| the group repeated with `{2,}+`, the shape of the fix's regression test | no crash seen, reported all the same |
| the group repeated with `?+` or `{0,5}+`, inside `(?>...)`, under a greedy repeat, or inside a non-capturing group the repeat is on | no crash |
| the call returning another group than the possessive one around it | no crash |

What this library does about it:

- The ReDoS confirmation and the `redos` command run a pattern holding any
  call that returns groups without the JIT when the running PCRE2 is 10.47
  to 10.49, whatever its shape. The `redos` command turns `pcre.jit` off for
  the run as well, and refuses the pattern where `ini_set()` is disabled and
  `(*NO_JIT)` finds no delimiter to move the pattern to. They do the same,
  on 10.48 and 10.49, with a back reference repeated possessively with a
  count range whose two bounds differ, as `\1{2,}+`, on which the JIT of
  those releases may write past its memory; `{0,}+`, `{1,}+` and `{0,1}+`,
  which PCRE2 reads as `*+`, `++` and `?+`, keep it on (advisory
  GHSA-q9x7-hgmq-fm6m, fixed in 10.50; see
  [`regex.lint.compat.jitBackrefRange`](../reference/rules/back-reference-range-the-jit-misreads.md)).
- The lint reports each shape that crashes as an error,
  [`regex.lint.compat.jitCrash`](../reference/rules/pattern-the-jit-crashes-on.md),
  when the project's target runs PCRE2 10.47 to 10.49: it reads the pattern,
  and needs no engine of those releases.
- A pattern the JIT does not compile, such as `(*ACCEPT)` in a non-atomic
  assertion, is a warning,
  [`regex.lint.compat.jitUnsupported`](../reference/rules/pattern-the-jit-does-not-compile.md):
  PHP warns at each compile and runs the interpreter, and on PCRE2 10.44 and
  earlier it turns its JIT off for the patterns compiled after it.

To keep your own code off it: drop the possessive quantifier, or the
argument that names the group around the call; or lead the pattern with
`(*NO_JIT)`; or link PCRE2 10.50.

#### PHP 8.1 and PCRE2 10.39

PCRE2 10.39 looks a property up by one exact name, as its table spells it:
`\p{Greek}`, `\p{Old_Italic}`, `\p{Lu}`, `\p{L&}`, `\p{Xan}`. Any other
spelling is an unknown property there, and a braced name of 31 characters or
more is a malformed `\p`. From 10.40, a bare script name also means another
set: `\p{Han}` holds the characters whose script extensions name Han, where
10.39 held those whose script is Han, so the ideographic comma U+3001 is
`\p{Han}` on PHP 8.2 and not on PHP 8.1. Patterns judged for PHP 8.1 read
both rules: the validator refuses what 10.39 refuses, and the automata read a
script name as the script. Other answers the automata take from the running
engine, such as the characters of a property, follow that engine's Unicode
version. Where a release changed what a class means, they follow the target
whatever engine runs: under `i`, `\p{Lu}`, `\p{Ll}` and `\p{Lt}` hold every
cased letter from 10.45 and their own letters before it, so
`/^(?:\p{Lu}|(?-i:a))+$/iu` is safe on PHP 8.4 (10.44); under UCP, `\w`,
`[[:word:]]` and `\p{Xwd}` hold the non-spacing marks and the connector
punctuation (`\u{301}`, `\u{203F}`) from 10.43 only, and `[[:xdigit:]]` the
fullwidth hex digits, so `/^(?:\w|\x{301})+$/u` is safe on PHP 8.3 (10.42).
So do the samples and near misses of `generate()`: each is drawn from the
characters the target and the running engine both put in such a class, and
checked against both, so `/^[[:xdigit:]]+$/u` never gives `\u{FF10}` for
10.42. A class the library cannot read for the target, as `[[:^word:]x]` under
`u` for 10.42 on a later engine, or one in the lookaround a condition asks, as
in `/(?(?=\w)a|b)/u`, gives no sample.

The characters of a property are asked of the running engine as it spells
what the target means. Running on PHP 8.1 for a later target, `\p{sc=Grek}`,
`\p{Script=greek}` and `\p{lu}` are read as `\p{Greek}` and `\p{Lu}`; a bare
script name such as `\p{Greek}`, which means its script extensions there,
`\p{scx:Grek}`, a Bidi class and a binary property have no name on 10.39, and
neither has a name a later release added on an older engine (`\p{Sunuwar}`
before 10.45). Such a property is a set the analyses do not know: the ReDoS
proof reads it as any character, which never yields `safe (proven)`, the
automata leave the question unanswered, and `generate()` gives no sample.

PHP 8.1.0 bundled PCRE2 10.37, which lacks five Unicode 14 scripts 10.39 knows
(`Cypro_Minoan`, `Old_Uyghur`, `Tangsa`, `Toto`, `Vithkuqi`): it is judged as
10.39, and so is any older release, but for the script names it knows, so
`'pcre_version' => '10.37'` refuses `\p{Toto}`. PCRE2 10.40 also fixed matching
bugs: from 10.34 to 10.39, `/[Aa]{2}/` does not match `aa`. The solvers refuse that one for such a
target, the optimizer does not write it, with `verifyWithAutomata` or without, and the transpiler
warns of it.

#### PHP 7.3 to 8.0, and PCRE1

The library judges PHP 7.3 and later, the PHP versions on PCRE2. It knows the
rules of PCRE2 10.39 and later in full; a PHP that bundles an older release,
10.32 for 7.3, 10.33 for 7.4 and 10.35 for 8.0, is judged for that release
with the 10.39 rules, but for the older changes the library names, each a row of
the table below: among them the alphabetic assertion names, script runs and
group names past ASCII from 10.33, a repeated `(*ACCEPT)` and the non-atomic
lookarounds from 10.34, `(?*` and `(?<*` from 10.35, `a{65536` and
`\214748364` read as text from 10.37. The lint says so in a note:

```text
Note: PCRE2 10.32 is judged with the PCRE2 10.39 rules, the oldest this library knows in full.
```

A PHP series is judged with the release its x.y.0 bundled, but for 8.1,
judged with the 10.39 of 8.1.1 onwards: PHP 7.4.6 moved to 10.34 and 7.4.12
to 10.35, and a 7.4 target is still judged as 10.33. The script names each
release knows are modelled: 10.32 has no `Unknown`, 10.34 added the Unicode
12.1 scripts, 10.35 the Unicode 13 ones, 10.39 the Unicode 14 ones, so
`\p{Vithkuqi}` is refused for PHP 8.0 and is the text `p{Vithkuqi}` for PHP
7.3 and 7.4 without `X`. So are the letters and decimal digits a group name
holds under UTF, those of each release's Unicode tables, from Unicode 11 for
10.33 to Unicode 17 for 10.48: `(?<aࡰ>x)/u`, whose `ࡰ` Unicode 14 added, is
refused up to 10.38. So are the other cases a caseless class, or a class of
a character and its other case, compiles to when the library decides
whether a pattern is too large, from Unicode 11 for 10.32:
`[\x{1C89}\x{1C8A}]` under `u` is one caseless character from 10.45, two
before. Which characters a `\p{...}` holds is not: the
Unicode data of an old release is a blind spot below 10.39. Neither are the
matching bugs of an old release, such as a
`(?(DEFINE)...)` inside a lookbehind before 10.35, which some releases refuse
and others read with the wrong length, or a match missed past a lookahead
before 10.45: `/(?=x)a?x/` does not match `"x"` on 10.42 and 10.44, with the
JIT or not, which 10.45 fixed (the first and last code units read past a
lookahead). The library reads a pattern as the release defines it, so
`generate()` gives `"x"` for a 10.44 target too.

PHP 7.3 and 7.4 compile every pattern with `PCRE2_EXTRA_BAD_ESCAPE_IS_LITERAL`,
unless it has the `X` modifier: an escape PCRE2 refuses as it reads it is the
character after the backslash, and what follows is read again as pattern text.
`\y` is `y`, `\U` is `U`, `\x{zz}` is the text `x{zz}`, `\p{Bogus}` the text
`p{Bogus}`, `\214748364` the digits `214748364`, `\g{-1}` with no group open
the text `g{-1}`, `\g{+65535}` after a group, past the 65535 groups PCRE2
numbers, `g`, then `{` repeated by the `+`, then the text `65535}`, and `\o{8}`
is `o` repeated eight times, as the braces read again make a count. PHP 8.0 compiles without the option and ignores `X`, so it
refuses all of them. A `\x` with no hex digit is NUL up to PCRE2 10.44 and
refused from 10.45: PHP 7.3 and 7.4 linked against 10.45 or later read it as
the letter `x`, so `/[\x-a]/` is a range out of order there, and refuse it
under `X`. The library judges a 7.3 or 7.4 target the same way, and
reads the escape as that character in the tree it builds:

```php
$regex = Regex::create(['php_version' => '7.4']);
$regex->validate('/\y/')->isValid;   // true: the letter "y"
$regex->validate('/\y/X')->isValid;  // false: "X" turns the option off
Regex::create(['php_version' => '8.0'])->validate('/\y/')->isValid; // false
```

What PCRE2 refuses after it has read the escape stays refused: a reference to
a group that does not exist (`\8`, `\g{9}`, `\k<x>`), a property in a class
(`[\p{Bogus}]`), a class escape before a hyphen (`[\d-z]`), a count past 65535
that the braces read again make (`\x{110000}` under `u`). PCRE2 10.32, PHP 7.3,
also reads an escape a class refuses once read as its letter: `[\B]`, `[\N]`,
`[\k]` and the `\d` of `[a-\d]`; 10.33 refuses them, the option set or not.
Over a range of PHP versions, `regex lint` reports such a pattern where PHP 8.0
refuses it, with a tip: write the character without the backslash, or `\\`
for a backslash before it.

PHP 7.2 and earlier ship PCRE1, a different engine that reads some patterns
otherwise; `regex lint` never judges for them as if they ran PCRE2. A
`composer.json` whose `require.php` also allows PHP 7.3 or later,
`^7.1|^8.0` for instance, is judged from the lowest such PHP, with a note
that the versions below 7.3 are not judged, even under a
`config.platform.php` below 7.3, which only pins the PHP Composer resolves
the dependencies for. A version below 7.3 named
outright (`--php-version`, `phpVersion`, a bridge setting), or a
`composer.json` that allows no PHP of 7.3 or later, is refused (see
[Target PHP and PCRE2](../guides/cli.md#target-php-and-pcre2)).

### Which PHP and which PCRE2 judge a pattern

A pattern is judged for one PHP version and one PCRE2 release, the *target*,
which need not be the engine that runs the analysis: PHPStan under PHP 8.4 may
analyse a project that runs on 8.2. The target is named once, when the `Regex`
instance is created, and every step reads it: tokenizing, parsing, validation,
error offsets and the cache key.

| options | target |
|---|---|
| none | the running PHP and the PCRE2 it links (`PCRE_VERSION`) |
| `php_version` | that PHP with the PCRE2 its sources bundle: 10.32 for 7.3, 10.33 for 7.4, 10.35 for 8.0, 10.39 for 8.1, 10.40 for 8.2, 10.42 for 8.3, 10.44 for 8.4 and 8.5 |
| `pcre_version` | the running PHP with that PCRE2 release |
| both | that PHP with that PCRE2 release |

The PCRE2 PHP links is not always the one it bundles: the PHP 8.4 packages of
Ubuntu 24.04, for one, link PCRE2 10.42 and refuse what 10.43 added. Name both
to judge for such a PHP:

```php
$regex = Regex::create(['php_version' => '8.4', 'pcre_version' => '10.42']);
$regex->validate('/(?aD)x/')->isValid; // false: "(?aD)" is PCRE2 10.43 syntax
$regex->target();                       // PcreTarget: PHP 80400, PCRE2 10.42
```

A release older than 10.39 is judged with the 10.39 rules, a release newer than
the library knows with the newest rules it has. The command line takes the same
pair as `--php-version` and `--pcre-version` (see [the CLI guide](../guides/cli.md)).

`regex lint`, the language server, the Symfony and Laravel bridges, the PHPStan
extension and the Psalm plugin give every version they judge its PCRE2 in one
order ([the CLI guide](../guides/cli.md#target-php-and-pcre2) says it whole):
a release pinned by their own setting, `regex.json`, or `composer.json`'s
`config.platform.lib-pcre`, used as is, older or newer than the one that PHP
bundles; else the running PCRE2 when the version judged is the running PHP's
minor version; else the PCRE2 that PHP bundles. `Regex::create()` keeps the
table above: a `php_version` alone, the running one included, gets the PCRE2
its sources bundle.

The PHPStan extension (see [the PHPStan guide](../guides/phpstan.md)) judges
for PHPStan's own `phpVersion`, with the PCRE2 that order gives it. PHPStan takes the PHP running it unless `phpVersion` is
configured; when it is a range, the lowest version, the one least likely to
know recent syntax.
Its parameters name another target:

```neon
parameters:
    phpRegex:
        phpVersion: runtime   # the PHP running PHPStan and the PCRE2 it links
        pcreVersion: '10.42'  # or: PHPStan's PHP version with this PCRE2 release
```

### Which locale judges a pattern

PHP hands PCRE2 the character tables of the `LC_CTYPE` locale a call of
`setlocale()` named: PCRE2's own under `C`, PHP's default, and those the C
library gives under any other locale. They decide the other case of each
byte without UTF, the other case of each ASCII letter, and the bytes `\d`,
`\s`, `\w` and the POSIX classes hold without UCP. A few compiled sizes
follow them: under `fr_FR.ISO8859-15`, `[\xa6\xa8]` (Š and š) compiles to one
caseless character from PCRE2 10.34, and `/[\x00-\xfe]/i` to a match of any
character from 10.45, as Ÿ brings ÿ in. Under `C`, both are a class of 33
units.

The `locale` option names the locale the patterns run under. Without it, the
target takes the runtime's (`setlocale(LC_CTYPE, 0)`), read as `C` where PHP
still compiles with PCRE2's own tables, as it does from its start under
`C.UTF-8`. A program that names `C.UTF-8` to `setlocale()` has PHP compile
with the tables the C library gives it, which on macOS hold the bytes past
ASCII as Latin-1 letters (`/\w/` matches `"\xE9"`): the runtime's locale is
then `C.UTF-8`, and a target of `C` still reads PCRE2's own tables:

```php
$regex = Regex::create(['php_version' => '8.4', 'locale' => 'tr_TR.UTF-8']);
$regex->target()->locale; // 'tr_TR.UTF-8'
```

A target that names no locale is read under `C`'s tables: `\w` holds
`[a-zA-Z0-9_]` and no byte past ASCII, so `LanguageSolver::matchEquivalent()`
reads `/\w/` and `/[a-zA-Z0-9_]/` alike. A program that calls `setlocale()`
names its locale in the target (`locale`, `--locale` or `regex.json`): under
`fr_FR.ISO8859-1` the two part ways on `"\xE9"`. Where a proof under `C` would
make a rewrite safe that another locale breaks, the solvers keep to the safe
side and refuse it: a possessive quantifier proven on a byte past ASCII, and a
repeat of the byte 0xFF beside `\w` (see the
[logic solver](../reference/logic-solver.md)).

The tables are read from the engine itself, once per process: the library
sets `LC_CTYPE` to the locale for the time of the read and sets it back after.
Where PHP started under `C.UTF-8` with its own tables, and the C library reads
that locale past ASCII (macOS does), setting the name back would change the
tables PHP compiles with: `C` is set back there instead, which keeps them.
The tables are the analysing machine's: two C libraries may give one name
different tables, so judge on a machine like the one the patterns run on.
Under a UTF-8 locale, the C library of macOS gives a byte the capital of the
character of that code point, which may be past 255 (ÿ, U+0178): PCRE2 before
10.43 kept its low byte (`[\xff\x78]` is then one caseless character), 10.43
and later the byte itself. The library reads that capital from Unicode, for
the releases on the other side of 10.43 than the running one. A
locale the machine cannot set is refused with an
`InvalidRegexOptionException` that names it.

The automata the lint rules ask, and the ReDoS proof, read a class without
`u` for the same tables: each set is asked of the engine with `LC_CTYPE` set
to the target's locale for the time of the scan. Under `fr_FR.ISO8859-1`,
`\w` holds `\xE9`, so `/(?=\w)\xE9/` is no impossible lookahead there, as
`preg_match()` matches `"\xE9"` under that locale and not under `C`, where the
rule reports it; and `/^(?:\w|\xE9)+$/`, `safe (proven)` under `C`, is
exponential there, as PHP exhausts the backtrack limit on 30 `"\xE9"` and a
`"!"` under that locale.

Under `u` the tables still give the case of an ASCII letter written alone,
`i`, `\x69`, `[i]`, `[i-i]` or `[^i]`, which PCRE2 compares by them, where a
class of several characters, `[ij]`, `[ii]` or `[i-j]`, and a back-reference
read Unicode's cases; the automata, the ReDoS proof and its heuristics read it
so. Under glibc's `tr_TR.UTF-8`, whose tables give `i`
and `I` no other case, `/^I$/iu` does not match `i`: there
`LanguageSolver::equivalent('/^I$/iu', '/^I$/u')` holds, `/(?:i|I)+$/iu` is
`safe (proven)` where it is exponential under `C`, and `/(?:[^i]+I)+$/iu`,
whose class takes `I`, is exponential where it is `safe (proven)` under `C`.
`k` and `s`, which Unicode pairs with the Kelvin sign and the long s, keep
both cases whatever the tables say, and macOS's `tr_TR.UTF-8` pairs `i` with
`I`.

Under `(*TURKISH_CASING)`, which PCRE2 reads from 10.45, `i` and `I` read
caselessly under `u` pair with `İ` and `ı` whatever the tables say, and no
longer with each other, written alone or in a class; where `(?r)` turns the
verb off, they read the tables again. The automata read them so:
`LanguageSolver::equivalent('/(*TURKISH_CASING)^I$/iu', '/^[I\x{131}]$/u')`
holds. Run on an older PCRE2, which refuses the verb, the solver does not
answer, and a target before 10.45 refuses the pattern. The ReDoS proof leaves
such a pattern to its heuristics, and the lint rules that compare bytes, where
`İ` and `ı` start with one byte, say nothing of it.

A set is the characters the class matches, each alone, not those a search
for it finds: `/(*UTF)\w/` finds no `é` in `"é"` under `fr_FR.ISO8859-1`, as
PCRE2's start-up study leaves out its first byte, while `/(*UTF)^\w$/` and
`/(*UTF)[\w]/` match it. The library reads `é` as a word character there, so
`/(*UTF)^\w$/` and `/(*UTF)^\x{e9}$/` share a match.

What the engine is asked about a witness is asked under the target's locale
too, whatever the locale of the analysing process: the replay of a ReDoS
witness in confirmed mode, the attempt a lookaround leaves undecided, and the
replay of a search cost. So `/^(?:\xE9|\xC9)+$/i` replays under
`fr_FR.ISO8859-1`, where `\xC9` is the capital of `\xE9`, and
`/^(?=[[:alpha:]])(?:\w|\xE9)+$/` is proven exponential there. The overlap of
two branches, `regex.lint.overlap.charset`, reads them under its tables:
`(?:\w|\xE9)+` overlaps there and not under `C`. So do, without `u`, the
rules that compare two runs, or a loop with what follows it
(`regex.lint.quantifier.nested`, `regex.lint.quantifier.concatenation`):
every byte as the tables give it, the other case of an ASCII letter included,
unless the pattern reads a character caselessly where the engine's paths read
some case otherwise, as macOS's `tr_TR.ISO8859-9` reads `i`, `I` and `\xDD`.
Under glibc's `tr_TR.ISO-8859-9`, which pairs `i` with `\xDD` and `I` with
`\xFD`, `/(?:i|I)+$/i`, `/(?:i+I)+$/i` and, from PCRE2 10.41 on, `/i+I+$/i`
are reported under `C` alone, and, from 10.41 on too, `/i+\xDD+$/i` under that
locale alone.
A word boundary after an end anchor, `regex.lint.anchor.impossible.end`, reads
the word characters of the tables without `u` nor `(*UCP)`: `/\xDD$\B\n/`
never matches there, `\xDD` being a word character, and is reported. The last
code unit PCRE2 requires before an attempt has the other case the tables give
it, or under `(*UCP)` the one Unicode gives it: `/a+\xe9/i` looks for `\xE9` or
`\xC9` there, for `\xE9` alone under `C`.

The command line takes `--locale`, `regex.json` takes `locale`, and every
bridge has a `locale` setting beside its PHP and PCRE2 ones. The runtime
services of the Symfony bundle and the Laravel package judge under the locale
of the running PHP, as they judge for the running PHP.

The test suite runs on every supported PHP with the PCRE2 its php-src
bundles (8.2 with 10.40, 8.3 with 10.42, 8.4 and 8.5 with 10.44), with the
10.42 Ubuntu 24.04 ships, and with the latest release, so the answers taken
from the running engine are checked against each of them.

Whether a Unicode property or script name exists is read from the names of
the release judged, not from the running engine: the library holds the names
each PCRE2 release from 10.40 to 10.50 lists, read from the sources of each
release, and reads a name as that release does (case, spaces, `\t` to `\r`,
hyphens and underscores dropped, `bc:`, `sc:` and `scx:` with their long
names, `sc:` and `scx:` taking a script only), so PHP 8.1 judging for PHP
8.4 accepts `\p{greek}` and `\p{Alphabetic}`, which its own PCRE2 10.39
refuses. For PCRE2 10.39 and older, the library's table of the exact names
10.39 knows decides; only when the target is the running engine is that
engine asked.

A few answers still come from the running engine, because PCRE2 exposes no
other way to get them: the samples `generate()` checks (beside the classes
a release changed, read as above), the ReDoS
confirmation run, and `runtime_pcre_validation`, which compiles with the
running PHP and is refused with a target that is not that engine.

#### Verdicts that depend on the running PHP

Case folding is not read from PCRE2, but for the size of a pattern and for
`regex.lint.flag.useless.i`, which the other cases of the target's Unicode
tables decide. Where another verdict needs a character's other case under
`iu`, it asks the running PHP's mbstring, whose Unicode tables ship with the
PHP release, not with the target's PCRE2:

- `regex.lint.flag.useless.i`, besides the target's tables: a character
  mbstring gives another case keeps the flag, though the tables give it none,
  but in a class that holds every other case the tables and the caseless
  sets give its characters;
- `regex.lint.alternation.overlap`: two branches compared caseless under `u`;
- the ReDoS search-cost witness (`search_cost`): the other case a class may
  read under `iu`;
- the floor of the compiled size behind <q>Regular expression is too large</q>,
  for a class whose length is not known for sure: a class of two case
  variants counts as one caseless character.

PHP and PCRE2 update their Unicode data on their own schedules, so for a
character a recent Unicode version added, two machines may disagree on one of
these verdicts. The JSON outputs name the running PHP and PCRE2 in their
`runtime`: in a ReDoS verdict and in the lint report. A
`\N{name}` is read with ICU when intl is loaded, but PCRE2 refuses
`\N{name}` (only `\N{U+hhhh}` compiles), so that only shapes the message of a
pattern the engine refuses.

Error offsets follow the same rule. PCRE2 10.47 reports most syntax errors past
the character at fault rather than on it (`/+/` at offset 1 rather than 0,
`\y` at 2 rather than 1), and 10.45 moved a few (an unknown POSIX class is
reported past its end, a property name such as `\p{L!}` past its first
character no name can hold). `ValidationResult::$offset` is the offset the
target's PCRE2 reports. When a pattern holds several errors, it is the offset of the
one PCRE meets first, reading left to right: `[z-a](?#` is refused on its
range, not on the comment left open.

One judgement is stricter than some PHP releases on purpose: `\C` in UTF-8
mode. With the `u` flag, PHP 8.4.25 and 8.5.10 refuse it ("using \C is
incompatible with the 'u' modifier"); under a leading `(*UTF)` or `(*UTF8)`,
PHP 8.4.29, 8.5.14 and 8.6.1 do (<q>using \C is incompatible with UTF-8 mode</q>,
[GH-25452](https://github.com/php/php-src/issues/25452)). Earlier releases
compile it, but matching it can crash PHP
([GH-21134](https://github.com/php/php-src/issues/21134)). It is reported for
every target, at the `\C`. In a lookbehind, which every release refuses in
UTF-8 mode, it is reported at the lookbehind, where PCRE measures it, unless
the `u` flag makes the target's PHP refuse it anywhere.

The library reads patterns with PCRE itself, under limits of its own: a low
`pcre.backtrack_limit` in your configuration changes neither how a pattern is
read nor its verdict (see [PCRE settings](#pcre-settings)).

### Known differences

Where the library still departs from what the target's PCRE2 reports:

- **Patterns too large to compile.** PCRE2 refuses a pattern whose compiled
  form passes 64 KiB, <q>regular expression is too large</q>, as its first pass
  counts it: the library counts each item as the first pass of the targeted
  release does, from 10.32 to 10.50, the other cases of a caseless item
  from the Unicode tables of that release, under the case rules in force
  where it is written (`r`, `(?r)`, `(*CASELESS_RESTRICT)`,
  `(*TURKISH_CASING)`), and those of a byte from the character tables of
  the locale (see [Which locale judges a pattern](#which-locale-judges-a-pattern)):
  `/(?:[à-ž]x){1214}/iu` is refused on every release, `/(?:[à-ž]x){1213}/iu`
  compiles. From 10.45 an extended class sets in its map the characters
  below 256 each of its properties matches, read from the Unicode tables of
  that release, which decide whether it is a match of any character, which
  a count repeats as a type, or a class: under `u`, `(?[ [^5] | \d ]){2}`
  is the first, `(?[ [^a] | !\D ]){2}` the second. A few lengths it does
  not know for sure: from 10.45, a class that holds every character past
  255 and a property, whose characters below 256 may complete its map, as
  `[[:^ascii:][:^blank:][:space:]]` under `u`, alone or as an operand of
  an extended class; under `u`, a type `\d`, `\s` or `\w` in a pattern that
  sets an ASCII option inline (`(?a)`, `(?aD)`), which may read it as ASCII
  where it stands (`/(?:(?a)\d|b)(?:c){8200}/u` is reported at its end,
  PCRE2 at offset 0); up to PCRE2
  10.34, a lookbehind after a DEFINE
  group that opens on a group inside a lookbehind, and on 10.34 one after
  the second DEFINE group of a pattern that opens on a group, which these
  releases may leave without the length to move back. Such an item is
  counted at the least it may compile to, so a pattern PCRE2 refuses for it
  may be reported valid, never the reverse. From 10.48, PCRE2 reports the
  error at offset 0 when an item or a branch passes the limit, and at the
  end of the pattern when only the check made where a group ends finds it;
  when a group of
  several branches holding one of these items is measured before the limit
  is passed, the library reports the end of the pattern, as up to 10.46.
  PCRE2 stops reading a pattern where it passes the limit, and an error
  written after that point, as a reference to a group the pattern does not
  have, is never reached; where one of these items comes first, the library
  may find the limit passed later than PCRE2 does, and report such an error
  in its place.
- **Where a conditional of more than two branches is refused.** On a
  condition that is no group number, PCRE2 reports the offset left by the
  last item of the branch before the conditional that kept one, a call or
  a reference, and 0 where none did: on an assertion or a version on every
  release, on a name or on `R` from 10.47 (before, on the name). The
  library reports where the conditional opens, or on the name before 10.47:
  `/x(?(?=a)a|b|c)/` at 1, PCRE2 at 0; `/(a)xx(?1)xx(?(R)a|b|c)/` at 11,
  10.49 at 8. The verdict and the error code are the same.
- **A delimiter byte past 127 on macOS and the BSDs.** PHP judges the
  delimiter, and skips the white space before it, with the C library's
  `isalnum()` and `isspace()` under the process's `LC_CTYPE`, not with
  PCRE2's tables. Under a UTF-8 locale a BSD C library calls `0xFF` a
  letter and `0xA0` a space, so PHP refuses `"\xFF\xFFa\xFF\xFF"` and
  reads `"\xA0/a/"`; the library reads both as the C locale and glibc's
  UTF-8 locales do.
- **A property name under a locale that is not C, on PCRE2 10.40 to 10.44.**
  These releases drop the characters of a name the C library's `isspace()`
  calls white space, read under the running `LC_CTYPE`: a locale that calls
  a byte past 127 a space may make them read a name the library, which
  judges names by the tables of the release, refuses.
- **A DEFINE group in a lookbehind, or one that opens with a group, on
  PCRE2 10.32 to 10.34** (PHP 7.3 and 7.4). These releases step over one item too many of their
  internal form of the pattern after `(?(DEFINE)`, both when they measure a
  lookbehind and when they look for the lookbehinds to measure. The library
  follows the item skipped, but not what comes of it where that item opens
  a group or a lookaround: the `)` of that group then closes the DEFINE
  group, and the `)` of the DEFINE group closes what holds it, so that what
  follows in a lookbehind goes unmeasured. `(?<=(?(DEFINE)(a))b+)`,
  `(?<=x(?(DEFINE)(a))b+)c` and `(?<=(?:(?(DEFINE)(a)))b+)` compile there and
  are refused here, as 10.35 refuses them, and `(?<=(?<=(?(DEFINE)(a))d+)b)`
  is refused at offset 0 there and at 4 here. On 10.34 the search for the
  lookbehinds to measure also stops at the end of such a DEFINE group,
  inside a lookbehind or not: `(?(DEFINE)(a))(?<=b+)` and
  `(?<=(?(DEFINE)(a))b)(?<=c+)` compile on 10.34, refused at 14 and 20 on
  10.32, 10.33 and here. A lookbehind that opens a DEFINE group is never
  measured: `(?(DEFINE)(?<=b+))` compiles on 10.32 to 10.34, and on 10.34 so
  does `(?<=(?=(?(DEFINE)(?<=b+))))`, both refused here at the inner
  lookbehind, as from 10.35. Where the item skipped carries words of data,
  as a call, a reference by name, a property, a verb with a name or a
  callout, those releases read the words left as characters:
  `(?<=(?(DEFINE)\p{L}a{65535}))` and `(?<=(?(DEFINE)(?1)a{65534}))(x)` are
  too long there and compile here. For `maxLookbehind` too, a DEFINE group
  inside a lookbehind on those releases is measured as the library reads
  it, not as they do, and `pcre2test` 10.32 to 10.34 give
  `(?<=(?(DEFINE)(?<=abcd)))` a <q>Max lookbehind</q> of 6, the library 4.
  Reproducing this would mean replaying that internal form of the pattern;
  PCRE2 10.35 fixed it.

## What changed in which release

The rules that differ between releases each name the behaviour that changed,
and a target has it from the release it arrived in on
(`PcreTarget::supports(PcreFeature::ScanSubstring)`). A row marked *(internal)*
says only where or how PCRE2 reports an error, for a pattern refused before and
after: that case is `@internal`, and a minor release may merge or remove it.

| behaviour | from | what changed |
|---|---|---|
| `AlphabeticAssertionNames` | 10.33 | The assertions and the atomic group take alphabetic names: "(\*pla:", "(\*positive_lookahead:", "(\*nla:", "(\*plb:", "(\*nlb:", "(\*atomic:" and their long forms. |
| `ScriptRuns` | 10.33 | Script runs: "(\*script_run:", "(\*sr:", "(\*atomic_script_run:" and "(\*asr:". |
| `NonAsciiGroupNames` | 10.33 | Under UTF a group name may hold letters and decimal digits of any script, as "(?<nämed>a)". |
| `BadEscapeInClassStaysRefused` | 10.33 | Under PCRE2_EXTRA_BAD_ESCAPE_IS_LITERAL, as PHP 7.3 and 7.4 compile, an escape a class refuses once it has read it, as "[\B]", "[\N]" or the "\d" of "[a-\d]", stays refused, where it was read as its letter. |
| `NamesReadWhole` | 10.33 | A name is read whole before it is judged: a verb name holds letters, digits and underscores, not letters only, and a name too long is refused where it ends, not at the character past the limit. |
| `AnyPropertyMatchesAnyCharacter` | 10.33 | "\p{Any}" compiles to a match of any character, one unit, where it was a property of three. |
| `QuantifiedAccept` | 10.34 | "(\*ACCEPT)" may be repeated, as "(\*ACCEPT)??". |
| `PossessiveRepeatOnceIsAtomic` | 10.34 | A possessive "{1}+" on a group or a subroutine call makes it atomic, where it was ignored as "{1}" is. |
| `NonAtomicAssertionNames` | 10.34 | The non-atomic lookarounds: "(\*napla:", "(\*naplb:" and their long forms. |
| `LookbehindInLookaheadMeasured` | 10.34 | A lookbehind inside a lookahead met while a lookbehind is measured is measured too, where the lookahead was skipped whole. |
| `LookbehindLengthOverflowRefused` | 10.34 | A lookbehind branch whose length passes what a 32-bit integer holds is too long, where its length wrapped around. |
| `LongestLookbehindCountsItsBranchesOnly` | 10.34 | The longest lookbehind reported is the longest branch of a lookbehind, where it was the longest branch measured for one, of a group or a called group too. |
| `CasePairClassIsACaselessCharacter` | 10.34 | A class of a character and its other case, as "[aA]", compiles to that character matched caselessly, where it was a class. |
| `AssertedFirstByteSharedByBothCases` | 10.34 | A lookahead opening the pattern on a letter past ASCII read in either case has its first byte looked for only where the two cases share it: "/(?=ÿ)./iu" finds "Ÿ", where before the byte of the case written was looked for. |
| `JitMovesAnyCharacterRunInOneStep` | 10.34 | The JIT moves a possessive or atomic repeat of any character with no upper bound, the dot under "s" or "\p{Any}", to the end of the subject in one step, as the interpreter does, where it read the run one character at a time. |
| `NonAtomicAssertionShortSyntax` | 10.35 | "(?\*" and "(?<\*" spell the non-atomic lookarounds. |
| `GroupHoldingItsOwnReferenceBacktracks` | 10.35 | A group that holds a reference to itself may be backtracked into, where it was atomic. |
| `RepeatedAssertionKeepsItsCount` | 10.35 | A repeated assertion runs as many times as its count asks, where it ran once. |
| `UcpFoldsPastAsciiWithoutUtf` | 10.35 | Under "(\*UCP)" without UTF, caseless matching folds the characters past ASCII by their Unicode properties. |
| `DefineSkippedInLookbehind` | 10.35 | A "(?(DEFINE)...)" group in a lookbehind adds nothing to its length, where it was measured as a group with its first item skipped. |
| `JitGoesOnThroughABranchNotTried` | 10.35 | The JIT may go on through a branch an atomic group never tried, where a character is repeated without an upper bound in the group: "/(?>b+&#124;b)b/" finds "bb" in "bbb", where up to 10.34 it found nothing, as the interpreter does. From 10.44 it finds nothing again (AtomicGroupLeftOnceABranchMatched). |
| `LargeOpenCountIsText` | 10.37 | A count past 65535 in a brace that opens no quantifier, as "a{65536", is text instead of a count too big. |
| `OverflowingBackslashNumberIsOctal` | 10.37 | A backslash and digits past 214748363, as "\214748364", is an octal escape and text instead of a number too big. |
| `JitTriesARepeatPastAShortRun` | 10.41 | The JIT tries a repeat such as "\w+" again after a run of one character that the character written after it does not follow, where 10.35 to 10.40 refused every later try of a greedy "+" after another repeated character, as "-?" or "c{3}": "/-?\w+a/" finds "ba" in "b ba". The 10.39 of PHP 8.1.25 and the 10.40 of PHP 8.2.12, and of their later releases, hold the correction, and are judged by their number. |
| `LoosePropertyNames` | 10.40 | "\p{...}" names are matched loosely ("\p{greek}", "\p{Old Italic}") and take "sc:", "scx:", four-letter script codes, Bidi classes and binary properties; a bare script name means its script extensions. |
| `RepeatedCasePairSoughtInEitherCase` | 10.40 | A class of the two cases of a letter repeated twice or more has the letter looked for in either case: "/[Aa]{2}/" finds "aa", where 10.34 to 10.39 find nothing in it. |
| `JitReadsAllButALetterOfThreeCases` | 10.40 | The JIT reads a class of all but one letter of three cases right: "/[^s]b/iu" finds "一b", where up to 10.39 "[^s]", "[^µ]" and "[^σ]" took no character of three or four bytes. "[^sS]" was read right. |
| `OpenAndPaddedRepeatCounts` | 10.43 | "{,2}" and a count padded with spaces, as "{ 2 }", repeat instead of matching as text. |
| `PaddedBracedEscapes` | 10.43 | Spaces are allowed inside braced escapes and references, as "\x{ 41 }" or "\g{ 1 }". |
| `VariableLengthLookbehind` | 10.43 | A lookbehind branch may match a range of lengths, up to 255 characters. |
| `CaselessRestrictModifier` | 10.43 | The "r" modifier and "(?r)": caseless matching restricted to one script. |
| `AsciiOptions` | 10.43 | "(?a)" and its "D", "S", "W", "P", "T" variants: ASCII-only classes. |
| `UcpWordTakesMarksAndConnectors` | 10.43 | Under UCP "\w" matches a non-spacing mark (\p{Mn}) and a connector punctuation (\p{Pc}) too, as "\u{301}". |
| `UcpHexDigitTakesFullwidthForms` | 10.43 | Under UCP "[[:xdigit:]]" matches the fullwidth hex digits too, as "\u{FF10}" and "\u{FF21}". |
| `JitReadsPrintingClassesBesideAnother` | 10.43 | Under UCP the JIT reads [:print:] and [:graph:] beside another class as the interpreter does: "/[[:print:]\s]/u" matches a newline, where up to 10.42 it found none. |
| `CasePastOneByteLeftOutOfTheTables` | 10.43 | The tables of a locale leave out a case past one byte, where they held the low byte of it: under a UTF-8 locale of macOS "ÿ" is its own other case, not "x", the low byte of U+0178. |
| `CallCapturesGivenBack` | 10.43 | After a subroutine call the interpreter gives the groups inside the called one their earlier values back, as the JIT does: "(?(DEFINE)(?<p>(\d)))(?&p)" leaves group 2 unset. |
| `JitTriesARepeatFromAnEarlierPlace` | 10.43 | The JIT tries a repeat of one character again where a later try starts it earlier than the last one did, where 10.35 to 10.42 took it to fail there: "/(?:19\|1)\d+99/" finds "1999". |
| `StudyPassesOverLookaheadBeforeCharacter` | 10.43 | The start-up study passes over a lookahead that stands before an item that always reads a character: "/a?(?=a)[Aa]/" finds "a" in "a", where before it finds nothing, and "/(?=(?=\w)a)b?[Aa]/" no longer does. |
| `LongGroupNames` | 10.44 | A group name may be 128 code units long, not 32. |
| `PossessiveRepeatGroupsClearedEachStart` | 10.44 | The JIT clears the groups of a possessive repeat at each start of the match, where 10.32 to 10.42 left one set from an earlier start: "/a(a)*+b/" leaves group 1 unset on "aacab". Judged from 10.44, the first release PHP bundles with it. |
| `AtomicGroupLeftOnceABranchMatched` | 10.44 | The JIT leaves an atomic group once a branch of it matched, whatever character is repeated without an upper bound in it, where 10.35 to 10.42 may go on through a later branch, or miss a match: "/(?>b*+..+&#124;)b/" finds nothing in "bbaa", and "/(?>a+?)b/" finds "ab" in "aab". |
| `LookbehindBranchReadAfterOneOfOneLength` | 10.46 | Without the JIT, a lookbehind branch of more than one length after a first one of one length is read as the JIT reads it: "/(?<=x&#124;b{1,2})b/" finds the second "b" of "bb", where 10.43 and 10.44 found nothing. |
| `ScanSubstring` | 10.45 | "(\*scan_substring:(1)...)", or "(\*scs:": a match read inside a capture. |
| `ExtendedCharClass` | 10.45 | Perl extended character classes, "(?[ ... ])". |
| `CasingSettingVerbs` | 10.45 | "(\*CASELESS_RESTRICT)" and "(\*TURKISH_CASING)". |
| `HugeBackreferenceNumberIsReference` | 10.45 | "\8" or "\9" followed by eight digits or more is a reference, not a digit and text. |
| `NumberTooBigPastWholeNumber` | 10.45 | A number past its limit, 65535 or the 1000 of the major of a version condition, is reported past the whole number. *(internal)* |
| `LimitValueErrorOnFaultingCharacter` | 10.45 | An error in a "(\*LIMIT_x=" value is reported on the faulty character. *(internal)* |
| `PosixItemErrorPastItsEnd` | 10.45 | An unknown POSIX class or collating element is reported past its end. *(internal)* |
| `MalformedPropertyName` | 10.45 | A character no property name holds makes "\p{...}" malformed at that character. *(internal)* |
| `RangeFromTypeReadToItsEnd` | 10.45 | A range from a type, a POSIX class or a property is read to its end before it is refused. *(internal)* |
| `EmptyQuoteSkippedAfterClassEscape` | 10.45 | "[\w\E-a]": the empty quote is skipped, and the hyphen makes a range. |
| `SpacedHyphenAfterClassEscapeMakesRange` | 10.45 | Under "(?xx)", a space between a class escape and a hyphen no longer keeps the hyphen a member: "[\d -z]" is the range "\d-z", which is refused. |
| `ClassBackslashKIsLetter` | 10.45 | "\k" in a class is the letter k, not an invalid escape. |
| `HexEscapeNeedsDigits` | 10.45 | "\x" with no hexadecimal digit is an error, not a NUL. |
| `EmptyQuoteOpeningClassIsUnclosed` | 10.45 | "[\E" or "[\Q\E" at the end of the pattern is a class left open, not a trailing backslash. *(internal)* |
| `ClassEscapeEndingRangeRefusedAsEscape` | 10.45 | An escape a class refuses, as "\N" or "\z", ending a range is refused as that escape, not as an invalid range. *(internal)* |
| `NamedCharacterBraceRefusedInClass` | 10.45 | "\N{" in a class is refused as a character name whatever follows the brace, where a count after "\N" was read as one. *(internal)* |
| `ClassesCompiledFromMergedRanges` | 10.45 | A class compiles from its ranges sorted and merged: the other cases a caseless class adds past the map are added once, "[\p{Any}]" or a class of every byte compiles to a match of any character and "\P{Any}" to a class of none, where each member added its own. |
| `CaselessReferenceHoldsItsCaseRules` | 10.45 | A caseless back reference compiles to one unit more, which holds its case rules. |
| `CaselessCasePropertiesMatchCasedLetters` | 10.45 | Under i, "\p{Lu}", "\p{Ll}" and "\p{Lt}" match every cased letter, as "\p{Lc}" does, where they matched as written. |
| `AssertedFirstCharacterCheckedAgainstRequired` | 10.45 | The character a lookahead opening the pattern asserts is not looked for first where the pattern requires a character of the same value: "/(?=a)b?a/" finds "a" in "a", where 10.32 to 10.44 found nothing. |
| `StudyReadsClassOfNoCharacterPastAscii` | 10.45 | Under UTF a negated class that leaves no character past ASCII compiles to the bytes it takes, which the start-up study reads: "/(?=[^\x00-\x60b-\x{10FFFF}])b?[Aa]/u" finds nothing in "a", where before it finds "a". Seen in 10.46, not in 10.44; 10.45 rewrote how a class is compiled. |
| `NegatedAsciiClassHeldBesideAMember` | 10.45 | Under UTF a negated type or POSIX class kept to ASCII holds what it does alone beside another member of a class: "/(?aS)[\Sk]/iu" matches "\u{100}", which 10.44 left out. Seen in 10.46, not in 10.44; 10.45 rewrote how a class is compiled. |
| `WideClassMayTakeEveryByte` | 10.45 | The interpreter takes every character below U+0100, or none, for a class that writes no such character and whose characters, other cases included, stand in six places or more, the first of them opening at U+0100 and holding U+0101: "/(*NO_JIT)x[\x{100}\x{3F4}-\x{520}]/iu" matches "xb". Read right beside "\h", "\v" or "\p{Any}"; where a match may open with the class, what PCRE2 looks for first may hide it. Seen in 10.45 to 10.50, not in 10.42 nor 10.44; 10.45 rewrote how a class is compiled. |
| `UnicodeSixteenTables` | 10.45 | The Unicode tables are those of Unicode 16: a character it added has its properties and its cases, and "/\x{A7CB}/iu" finds "ɤ", which 10.44 does not. |
| `AnyAddsNothingBesideAProperty` | 10.45 | Without UTF, "\p{Any}" adds nothing to a class of properties alone: "[\p{L}\p{Any}]" does not match "1", as it did up to 10.44, where "[\p{L}a\p{Any}]" still does. |
| `VersionConditionWholeNumbers` | 10.47 | The minor of "(?(VERSION>=10.xx)" is read whole, not as two digits. |
| `CallsReturnCaptureGroups` | 10.47 | A call may return capture groups, as "(?1(2,<name>))". |
| `GroupListErrors` | 10.47 | A list of groups that opens no "(", or holds an item that is no number or name, is refused as such, where it was a missing ")" at the end of the pattern and a reference to no group elsewhere. *(internal)* |
| `GReferenceNumberReadBeforeClosing` | 10.47 | An unclosed "\g<3" or "\g{3" is refused after the number, not at "\g". *(internal)* |
| `NamedCodePointReadBeforeModeCheck` | 10.47 | "\N{U+...}" without UTF is read to its brace before it is refused. *(internal)* |
| `CalloutConditionErrorAtItemStart` | 10.47 | An error in a callout condition is reported at the start of the item. *(internal)* |
| `ErrorOffsetPastTheFault` | 10.47 | Most syntax errors are reported past the faulty character rather than on it. *(internal)* |
| `AlphaNameAtPatternEndIsUnclosed` | 10.47 | An alphabetic name the pattern ends in, as "(\*pla", is a missing ")", not an unknown assertion. *(internal)* |
| `VersionConditionLeftOpenIsVersionError` | 10.47 | A character after the major of "(?(VERSION=10z)" is a version error, not a condition left open. *(internal)* |
| `BranchCountErrorOffTheConditionName` | 10.47 | A conditional on a name that holds more than two branches is not reported on that name. *(internal)* |
| `SurrogateRefusedBeforeBrace` | 10.47 | Under UTF a surrogate written in braces, "\x{d800" or "\o{154000", is refused before the closing brace is looked for. *(internal)* |
| `TooLargeAtPatternStart` | 10.47 | A pattern too large to compile is reported at offset 0, not at its end. *(internal)* |
| `ScanSubstringListsEachGroupOnce` | 10.47 | A substring scan compiles each group it lists once, and a name several groups bear only while one of them is not listed before it, where each item listed compiled. |
| `UnclosedBraceAtPatternEnd` | 10.48 | A braced escape left open at the end of the pattern is reported at the end, not past it. *(internal)* |
| `ExtendedClassBesideLookbehindCompiles` | 10.48 | A pattern that holds a lookbehind compiles an operator of an extended class outside it, and a lookbehind an extended class that nests a class or a parenthesis, where both failed. |
| `TooLargeAtGroupEndReportedAtPatternEnd` | 10.48 | A pattern found too large only where a group or the pattern ends is reported at the end of the pattern again. *(internal)* |
| `PossessiveReferenceRepeatedInPlace` | 10.48 | A possessive count on a back reference compiles to a possessive repeat, where it wrapped the reference in an atomic group. |
| `JitReadsANonAtomicLookbehindEnteredAgain` | 10.48 | The JIT enters a non-atomic lookbehind again with another length as the interpreter does: "/^a(?<*a?)$/" refuses "aa", where the JIT of 10.44 matched it. |
| `JitSizesAGroupACallReturns` | 10.50 | The JIT sizes the frame of a possessive capturing group a call inside it returns, where 10.47 to 10.49 write past it (advisory GHSA-xp6h-2mfg-88g9). |
| `RefusedPropertiesOfOneKindShareACharacter` | 10.50 | Two refused properties of one kind that differ, as "\P{L}" and "\P{N}", share a character when a repeat of the first is compared with the second: "/\P{L}+\P{N}/u" finds "!!", where up to 10.49 the repeat was made possessive and found nothing. |
| `ReturnedGroupsCountedWhereSet` | 10.50 | The interpreter counts a group a call returns only where it is set, as the JIT does: "/(*NO_JIT)(?&r(2))(x)?(?(DEFINE)(?<r>(a)))/" writes ["a"] on "a", where 10.47 to 10.49 write [0 => "a", 1 => "", "r" => "", 2 => ""]. |
| `JitCompilesNonAtomicAssertions` | 10.35 | The JIT compiles a non-atomic assertion, which 10.34 left to the interpreter, PHP warning that the JIT failed to allocate memory. |
| `JitCompilesCutVerbsInNonAtomicAssertions` | 10.45 | The JIT compiles "(\*COMMIT)", "(\*PRUNE)", "(\*SKIP)" and a named "(\*THEN:NAME)" inside a non-atomic assertion, and names a feature it does not support as such; 10.35 to 10.44 refused them as a failed allocation, on which PHP turns its JIT off. |
| `RepeatEndingAPatternThatCallsItselfKeptAsWritten` | 10.50 | A repeat at the end of a pattern that calls itself whole is left as written, not made possessive: "/x(?R)a\|a*/" finds "xaa", where up to 10.49 it found the empty string. |
| `JitTriesARepeatAVerbGaveUp` | 10.50 | The JIT tries a repeat of one character again after "(\*PRUNE)", "(\*SKIP)" or "(\*THEN)" gave up a run of it, where it could take the next try to fail there: "/\w*a(\*PRUNE)a\|./" finds nothing in "a1a". 10.32 to 10.49 were seen to find "1", and the change log of PCRE2 dates the correction to 10.50. |
| `JitGoesBackIntoACountedCapture` | 10.50 | The JIT goes back into the first copies of a capture counted possessively from two or more, without an upper bound, to take another alternative there: "/(aa\|a){2,}+/" finds "aa" in "aa". 10.32 to 10.49 were seen to find nothing, and the change log of PCRE2 dates the correction to 10.50. It leaves out a capture that holds another, "\K", a mark, or a call that returns a group or runs one of the two: "/(aa\|(a)){2,}+/" and "/(aa\|a\K){2,}+/" find nothing in "aa" on 10.50 either. |
| `JitKeepsACountPastItsAlternative` | 10.45 | Where the JIT looks for the first characters of a match, the count of an item it cannot read stays for the alternative it reads next, or for what follows an item the match may skip: "/(?:ab\|b)\w{2}/u" finds nothing in "baa", where up to 10.44 it finds it. 10.50 finds it again: its change log dates the count of the alternatives to it, and a part of what follows an item the match may skip to 10.48. |
| `JitForgetsTheCountOfASkippedClass` | 10.48 | Where the JIT looks for the first characters of a match, the count of a class the match may skip is not kept for what it reads next: "/abcd[ef]{0,2}\|wxyz/" finds "wxyz", where 10.45 to 10.47 find nothing. A build of one of these may hold the correction, as that of 10.46 in Debian 13 does. |
| `JitSizesAPossessiveReferenceRange` | 10.50 | The JIT keeps room for the count of a back reference repeated possessively with a count range, as "\1{2,}+", where 10.48 and 10.49 may leave it out and write past their memory (advisory GHSA-q9x7-hgmq-fm6m). |

## A known JIT crash

PCRE2's JIT compiler, which PHP uses by default (`pcre.jit=1`), crashes the
process on this pattern and subject, found while testing sample generation:

```php
preg_match('/(?|(\*)(*napla:(.+))|()(?=\S_(\2?)))+_/', '*a_'); // SIGSEGV
```

Every part is needed: a repeated branch reset, a non-atomic lookahead
capturing group 2 in one branch, and in the other a lookahead where group 2
refers to itself (`(\2?)`). The machine code the JIT generates for the
reference `\2` reads the capture's text from an address that is no longer
valid. The interpreter answers <q>no match</q> without trouble.

| where | result |
|---|---|
| pcre2test 10.40, 10.42, 10.45, 10.47, 10.49 and the development branch of 2026-09-29, built with `--enable-jit` | crash (every release tried) |
| PHP 8.2 and 8.5 with PCRE2 10.42, PHP 8.4 with PCRE2 10.49 and 10.50 (arm64), PHP 8.4 with its bundled 10.44 (x86_64) | segmentation fault |
| any of them with `pcre.jit=0`, or `(*NO_JIT)` leading the pattern | no match, no crash |

What this library does about it:

- Every pattern the library is given and runs goes through
  `PHPRegex\Parser\Engine\PcreEngine`, which runs it with the interpreter: it
  puts `(*NO_JIT)` at the start of the pattern. The two are meant to answer
  alike, and are known not to in a few places, which
  [the reference lists](../reference/api.md#where-the-jit-answers-otherwise).
  At a `(*SKIP:NAME)` whose mark no `(*MARK:NAME)` set, which the JIT ignores
  as the PCRE2 manual says, the interpreter ends an anchored match, and
  `/^(?:a(*SKIP:n)b|ac)/` matches `ac` under the JIT alone. From PCRE2 10.43,
  the JIT matches a lookbehind of several lengths as if the subject ended
  where it stands, and `/(?<=a{1,2}+)a/` matches `aa` under it alone. The
  generators ask the interpreter for the pattern as the JIT reads its skips
  and its lookbehinds too, and give no such string. The interpreter runs
  `generate()` and its samples, runtime validation, the ReDoS confirmation
  (`--redos-mode=confirmed`), the PHPStan extension and the bridges.
- The ReDoS confirmation replays a pattern holding `(*SKIP:NAME)` under the
  JIT, as PHP runs it by default, unless it opens with `(*NO_JIT)`, and its
  confirmation says so (`jit_setting: true`). Where `pcre.jit` cannot be turned on for the call
  (fixed by `php_admin_flag`), nothing is replayed, as where a limit cannot
  be set.
- The ReDoS analysis asks the JIT, where `pcre.jit` is on, from how many
  repetitions the attack of a proven verdict costs under it
  (`min_repetitions_under_jit`). It asks nothing of a pattern that holds a
  non-atomic lookaround, as this one does.
- The `redos` command's benchmark runs the JIT too, unless `--jit 0` says
  otherwise: it measures what production sees.
- None of them runs the JIT of PCRE2 10.47 to 10.49 on a pattern holding a
  call that returns groups, on which [that JIT writes out of
  bounds](#a-jit-bug-in-pcre2-1047-to-1049).

Code that runs untrusted patterns against generated subjects is exposed the
same way; `pcre.jit=0` or a leading `(*NO_JIT)` avoids it, at the cost of
the JIT's speed.

## Matches the JIT loses at a repeat

The JIT of PCRE2 may find another match than the interpreter, or none, most often with
a pattern that repeats one character, such as `\d+` or `b*`. Up to 10.49 it remembers
where the last run of the repeat ended, and refuses some later tries of it without
looking at them. A capture counted possessively it may not enter again to take another
alternative. It also looks for the first characters of a match before it tries one, with
or without a repeat: it may ask for more than the pattern does, or start between the two
characters of a newline, which the interpreter passes over for a pattern that writes
neither `\r` nor `\n`, or that opens on `^` under `m`. All of it is right in most
patterns, and wrong in some. Each row below tells one shape in a few words, a pattern of
that shape, and the releases seen to misread that very pattern. The words name the shape
and not its limits: other patterns near it are misread too, and many that look like it
are read right. `(*UTF)` at the start of a pattern counts as `u`, but for `\w`, `\d` and
`\s`, which are misread where `(*UCP)` stands there too; the library takes `(*UTF)` alone
for `u`.

| What misleads it | PCRE2 | Pattern | Subject | Interpreter | JIT |
|---|---|---|---|---|---|
| The first repeat comes after alternatives of several lengths | 10.35 to 10.42 | `/(?:19\|1)\d+99/` | `1999` | `1999` | nothing |
| An atomic group, or a group counted possessively as `{2}+`, holds the first repeat, lazy | 10.38 to 10.42 | `/(?>9+?)1/` | `991` | `91` | nothing |
| Such a group holds the repeat, and another alternative after it | 10.35 to 10.42 | `/(?>a+\|a)a/` | `aaa` | nothing | `aa` |
| Such a group holds the repeat after an item of several lengths | 10.41 and 10.42 | `/(?>.??b*)aa/` | `bxaa` | `aa` | `xaa` |
| `(*PRUNE)`, `(*SKIP)` or `(*THEN)` comes after the repeat | 10.32 to 10.49 | `/\w*a(*PRUNE)a\|./` | `a1a` | nothing | `1` |
| A greedy `+` comes after an item of several lengths, or a counted one, and before a character | 10.35 to 10.40 | `/-?\w+a/` | `b ba` | `ba` | nothing |
| A capture of alternatives is counted possessively from two or more, without an upper bound | 10.32 to 10.49 | `/(aa\|a){2,}+/` | `aa` | `aa` | nothing |
| The same, and the capture holds another | 10.32 to 10.50 | `/(aa\|(a)){2,}+/` | `aa` | `aa` | nothing |
| The same, and the capture holds `\K` or a verb with a name | 10.32 to 10.50 | `/(aa\|a(*:m)){2,}+/` | `aa` | `aa` | nothing |
| The same, and the capture calls a group that holds one of them | 10.32 to 10.50 | `/(aa\|(?2)){2,}+(?(DEFINE)(a(*:m)))/` | `aa` | `aa` | nothing |
| Under `u`, an item other than one plain character, as a type, `.`, a property or a letter of several cases, is counted after alternatives | 10.45 to 10.49 | `/(?:ab\|b)\w{2}/u` | `baa` | `baa` | nothing |
| Under `u`, such an item is counted in an alternative with another after it | 10.45 to 10.49 | `/abcd\w{2}\|wxyz/u` | `wxyz` | `wxyz` | nothing |
| Under `u`, such an item is counted after a character the match may skip, then another item | 10.45 to 10.49 | `/x?a\w{2}/u` | `abb` | `abb` | nothing |
| Under `u`, such an item is counted after a character repeated between two bounds, then another item | 10.45 to 10.49 | `/b{2,3}c\w{2}/u` | `bbcaa` | `bbcaa` | nothing |
| Without `u`, `\h`, `\H`, `\v`, `\V`, `\R` or `\X` is counted in one of these four places | 10.45 to 10.49 | `/(?:ab\|b)\X{2}/` | `baa` | `baa` | nothing |
| A class is counted from none to two or more in one of these four places | 10.45 to 10.47 | `/abcd[ef]{0,2}\|wxyz/` | `wxyz` | `wxyz` | nothing |
| Without `u`, a class that holds a Unicode property may be skipped, after characters of which there are few. Under `(*UCP)`, `\w` or a POSIX class in brackets is such a class | 10.32 to 10.50 | `/aaaa[\pL]*/` | `aaaa` | `aaaa` | nothing |
| The same, where a class stands for one of the characters | 10.32 to 10.44 | `/aaa[ab][\pL]?/` | `aaaa` | `aaaa` | nothing |
| `(*CRLF)`, `(*ANYCRLF)` or `(*ANY)` makes `\r\n` a newline, a match could start at its `\n`, and the pattern has no `u`, opens on `^` under `m`, or holds `(*SKIP)` | 10.32 to 10.50 | `/(*ANYCRLF)[^a]b?c/` | `a\r\nc` | nothing | `\nc` |

Each was run on every release from 10.32 to 10.50, as PCRE2 published it. A build may
hold changes of a later release under its own number, and PHP's do: its 10.35 reads
`/(?>9+?)1/` as 10.38 does from PHP 7.4.26 and 8.0.13 on, as does its 10.37; its 10.39
from PHP 8.1.25 on and its 10.40 from PHP 8.2.12 on read `/-?\w+a/` and `/(?>.??b*)aa/`
as 10.41 does. The 10.46 of Debian 13 finds `wxyz` with `/abcd[ef]{0,2}|wxyz/`, as 10.48
does. The library goes by the number: it reads 10.35 to 10.40 alike, 10.41 and 10.42
alike, 10.43 and 10.44 alike, but for 10.43 an atomic group as for 10.42, and 10.45 to
10.49 alike, but for a class counted from none, and takes a release before 10.35 as
10.35. The runs were made with the JIT for arm64; that of 10.44 for x86_64 reads
`/aaaa[\pL]*/` the same way. PHP 7.4.12 to 8.3 bundle 10.35 to 10.42, and PHP 8.4 to 8.6
bundle 10.44.

Three releases misread more shapes as PCRE2 published them, which the library does not
tell: 10.37 and 10.38 find nothing in `a1` with `/(\w+):|\d+/`, and 10.35 nothing in
`aaaaab` with `/a[ab]*a*b/`. PHP's own copies of 10.35 and 10.37 read both right.

The JIT remembers no repeat of a character in brackets, so `/(?:19|1)(?:\d)+99/`
finds `1999` on each of them, and the brackets are worth something there. It does
remember the repeats inside a group counted from two or more, or from one to an upper
bound, whose first copies PCRE2 writes in place: from 10.35 to 10.42, but for 10.37,
`/(?:19|1)(?:\d+){1,2}99/` finds nothing in `1999`.

The library does not work out which matches are lost. It tells a pattern by its shape:
one that holds a shape of the table for the target's release, or one an edit may turn
into such a shape, is counted as one the JIT may misread. It counts wider than the
patterns that are misread, among others:

- up to 10.43, a repeat without an upper bound in an atomic group, or in a group
  counted possessively as `{2}+`, whatever comes before or after it, but for an atomic
  group that goes one way, as in `/(?>a+c)b/`: characters and possessive `*+` or `++`,
  then one `*` or `+` that is not lazy, then characters alone, in its last branch and in
  no other, as in `/(?>b|a+c)d/`. With a possessive repeat
  after that one, `/(?>a+c++)b/`, or an optional character before it, `/(?>c?+a+)b/`, the
  pattern is counted;
- from 10.45 to 10.49, any item counted under `u`, a plain character too, and wherever
  the choice stands: `/(?:ab|b)a{2}/u` and `/\w{2}(?:ab|b)/u` are read right;
- from 10.45 to 10.47, a class counted from none counts wherever the choice stands, as in
  `/abcd[ef]{0,2}g?/`, which is read right, and so does a type or a choice of characters,
  `\d{0,2}` or `(?:e|f){0,2}`, where a pattern is rewritten as the class it may become;
- up to 10.40, a lookaround, an atomic group or two spaces in a row stand for an item of
  several lengths too, and a repeated group for a `+`;
- `(*UCP)` without `u` counts as a class that holds a Unicode property does, whatever the
  classes hold, as in `/(*UCP)aaaab?/`, which is read right, and any newline of two
  characters as in the table. A property in no class counts too where a
  pattern is rewritten, as a rewrite may put it in one, and not where the solver
  compares two patterns as they are written: every release reads `/aaaa\pL?/` right.

`(*NO_JIT)` at the start of a pattern saves it from all of them. A pattern anchored at
the start, or under the modifier `A`, or that opens with `(*NO_START_OPT)`, is counted
for one shape only, the capture counted possessively, which the JIT misreads there too.

Four more misreadings are known up to 10.50 and not counted, as no rewrite was seen to
bring them about. `(*THEN)` after a lookaround that chooses, or in a repeated group that
does: `/a?(?=[ab])(*THEN)a/` finds nothing in `ab` with the JIT and `a` with the
interpreter, and `/^((*THEN)(b|))+./` nothing in `b`, where the interpreter finds `b`.
`(*SKIP)` under `A`: `/.(*SKIP)b/A` finds `ab` in `aab` with the JIT, and nothing with the
interpreter. `(*SKIP:m)` that finds no mark `m`, with one start to try:
`/^(?:a(*SKIP:m)c|ab)/` finds `ab` in `ab` with the JIT, and nothing with the
interpreter. And `(*SKIP)` that stops at the `\n` of a newline of two characters, under
`(*NO_START_OPT)`: `/(*NO_START_OPT)(*ANYCRLF)\v(*SKIP)a/` finds `"\na"` in `"\r\na"` with
the JIT, and nothing with the interpreter.

Without a target, the `Modernizer` counts what the JIT of any release may misread; the
others read the PCRE2 that runs them.

The optimizer, the `Modernizer` and the ReDoS repairs do not write such a pattern,
unless it is the one given in another spelling, which PCRE2 compiles to the same
code: `/(?:19|1)\d{1,}99/` becomes `/(?:19|1)\d+99/`. PCRE2 compiles a class, a type
and a choice of characters apart, so `/(?:19|1)[0-9]+99/` stays for a release up to
10.42: the JIT of 10.46 and 10.50 finds `aaaa1` with `/a{4}[0-9][\pL]?/`, and nothing
with `/a{4}\d[\pL]?/`. In such a pattern a lint rule whose hint takes an item out or
writes it otherwise stays silent, or reports without the hint, and its page says
which; a hint that gives another spelling is kept, as `a` for `a{1}` or for `[a]`.
General advice, to make a repeat possessive, to use an atomic group or to write once
what two branches share, is not checked.

Over a range of PHP versions, an optimization and `regex.lint.flag.useless.i` ask each
of them; the hint of another rule asks the lowest one alone. Every shape counted for a
later version is counted for it too, but for those that start at 10.45. Each version of
a range is judged with the PCRE2 its PHP bundles, and no PHP bundles 10.45 to 10.49: a
project that allows PHP 8.2 and runs on one of these, as with the PHP 8.4 of Debian 13,
may be told, by such a hint or by an optimization, to write `/(?:ab|b)\w{2}/u`, which
finds nothing in `baa` there. With `pcreVersion` set to that release, it is not.

Most of these patterns are read right, so rewrites that lose nothing are withheld
too. Of about 9,800 patterns taken from PHP projects in December 2026, the optimizer
rewrites about 1,270 with its default options for 10.50 and 10.44, 1,260 for 10.46,
1,230 for 10.42 and 1,130 for 10.35.

That these shapes are all of them was searched for, not proved. In December 2026
thousands of random short patterns, for 10.35, 10.37, 10.39, 10.40, 10.42, 10.44, 10.46
and 10.50, were rewritten in every way the optimizer, the `Modernizer`, the ReDoS repairs and these
hints offer, and run with the JIT and with the interpreter. With no shape refused,
more than a thousand of them lose a match on each release; with these refused, none
was seen to. Patterns with `(*NOTEMPTY)` were left out.

## PCRE settings

The library runs regexes of its own: to tokenize and parse a pattern, to
validate it, to scan the classes the ReDoS proof reads, and in the optimizer,
the transpiler and the explanations. Those run under at least PHP's default
limits, a `pcre.backtrack_limit` of 1 000 000 and a `pcre.recursion_limit` of
100 000, whatever your configuration says, so a pattern is read the same way
and gets the same verdict under a tiny limit as under the default.

- **Raised, never lowered.** A limit below its default is raised for the
  library's call only, and set back right after it, also when the call throws.
  A limit at or above its default, or -1 (unlimited), is kept. The values
  are read as PHP hands them to the engine: `1M` is 1 048 576, and only the low
  32 bits count, so `4294967296` is 0 and is raised like any tiny limit.
- **Nothing written when nothing is needed.** With both limits already high
  enough, which is the case under PHP's defaults, the library reads them and
  calls no `ini_set()`.
- **Only around the library's own regexes.** No code of yours runs while a
  limit is raised: no pattern you passed, no cache adapter, no callback.
- **Your pattern keeps your limits.** A pattern the library is given and runs
  (runtime validation, the samples `generate()` checks, `PcreEngine` without
  explicit limits) runs under the limits you set. The ReDoS confirmation runs
  under the limits of its `ConfirmationOptions`, and the `redos` command's
  benchmark under the ones its options name.
- **A refused raise changes nothing.** With `ini_set()` or `ini_get()`
  disabled, or the limits fixed by `php_admin_value`, the library runs under
  the current limits, as it did before it raised them.
- **`PcreEngine` with `ini_set()` disabled or refusing a limit.** A call that
  asks for explicit limits (`PcreLimits`, as the ReDoS confirmation does) does
  not run: it returns a `PcreMatch` with a `null` result, the error `The PCRE
  limits could not be set: ini_set() is disabled` (or `… ini_set() refused
  pcre.backtrack_limit` where `php_admin_value` fixes it) and the code
  `PREG_INTERNAL_ERROR`, `matchAll()` and `answer()` return `null`, and a
  limit already changed is put back. The ReDoS confirmation then reports the
  run as skipped, its evidence `engine limits unavailable`, as it does where
  `ini_set()` is disabled. So does the engine that replays a pattern under
  the JIT where `ini_set()` refuses `pcre.jit` (`… ini_set() refused
  pcre.jit`), with or without limits. A pattern the engine runs without the JIT by
  turning `pcre.jit` off (one whose delimiters leave no room for
  `(*NO_JIT)`) runs with your settings instead. The engine reads no setting
  with `ini_get()`: it restores the value `ini_set()` hands back, so a
  disabled `ini_get()` alone changes nothing.
- **`preg_last_error()`** after a library call reports the library's own last
  regex, not yours: read it right after your own `preg_*` call.
- **A fatal error inside such a call** ends the request before the limits are
  set back. PHP puts every `ini_set()` back at the end of a request, so under
  FPM the next request starts with its configured limits.

## PCRE vs other regex engines

| Feature               | PCRE (PHP) | JavaScript | Python | .NET |
|-----------------------|------------|------------|--------|------|
| Lookaheads            | Yes        | Yes        | Yes    | Yes  |
| Lookbehinds           | Yes        | Yes (ES2018) | Yes  | Yes  |
| Variable-length lookbehind | PCRE2 10.43+, up to 255 per branch | Yes (unbounded) | No | Yes |
| Recursion             | Yes        | No         | No     | Yes (balancing groups) |
| Atomic groups         | Yes        | No         | Yes (3.11+) | Yes  |
| Possessive quantifiers| Yes        | No         | Yes (3.11+) | No   |
| Unicode properties    | Yes        | Yes        | No     | Yes  |
| Named groups          | Yes        | Yes        | Yes    | Yes  |
| Branch reset          | Yes        | No         | No     | No   |

Two nuances that matter when transpiling to JavaScript: its lookbehind arrived with
ES2018 and is unbounded - `/(?<=a+)b/` compiles where PCRE2 would refuse a branch
longer than 255 characters - and .NET recursion means balancing groups, not `(?R)`
or `(?1)`.

## PCRE-specific features

### 1. Recursion

```php
// Match balanced parentheses
$pattern = '/\((?:[^()]++|(?R))*\)/';
preg_match($pattern, '(a(b)c)', $matches);
```

### 2. Branch Reset

```php
// Reset capture numbering per branch
$pattern = '/(?|(a)|(b)|(c))+/';
preg_match($pattern, 'abc', $matches);
```

### 3. Atomic Groups

```php
// Prevent backtracking
$pattern = '/(?>a+)b/';
preg_match($pattern, 'aaaa!', $matches); // Fails quickly
```

### 4. Possessive Quantifiers

```php
// No backtracking
$pattern = '/a++b/';
preg_match($pattern, 'aaaa!', $matches); // Fails quickly
```

For the PHP basics - delimiters, pattern modifiers and `preg_quote()` - see the [Regex in PHP guide](../guides/regex-in-php.md).

## Related concepts

- **[ReDoS Deep Dive](redos.md)** - PCRE's backtracking vulnerabilities
- **[Architecture](../architecture.md)** - How PHPRegex handles PCRE
- **[Regex in PHP Guide](../guides/regex-in-php.md)** - PHP-specific regex details

## Further reading

- [PCRE Documentation](https://www.pcre.org/) - Official PCRE docs
- [PHP Regex Functions](https://www.php.net/manual/en/book.pcre.php) - PHP manual
- [Regex101 PCRE Reference](https://regex101.com/) - Interactive tester
