<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=3">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=3">
        <img src="art/banner.png?v=3" alt="PHPRegex Transpiler" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-transpiler"><img src="https://img.shields.io/packagist/dt/php-regex/regex-transpiler.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-transpiler"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-transpiler.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex Transpiler
===================

Transpiles PCRE patterns to JavaScript regular expressions, HTML `pattern` attributes and Python, Go and Rust regular expressions, with the losses reported.

Documentation: [php-regex.com](https://php-regex.com) — the [API reference](https://php-regex.com/reference/api/) documents `transpile()` in full.

Features
--------

- Five dialects, the cases of the `Dialect` enum: `JavaScript` (`javascript`, alias `js`), `HtmlPattern` (`html_pattern`, alias `html`), `Python` (`python`, alias `py`), `Go` (`go`, alias `golang`) and `Rust` (`rust`, alias `rs`), each producing a paste-ready literal and a constructor call
- Dialect rewrites: `(?P<name>)` becomes `(?<name>)` in JavaScript, `\k<name>` becomes `(?P=name)` in Python, `\h`, `\v` and a POSIX class (`[[:alnum:]]`, `[0-9A-Za-z]` without `u` and `[\p{L}\p{N}]` under it) become character classes
- What a target reads otherwise is written out as PCRE reads it: `$`, which also matches before a final newline, `^` and `$` under `m`, the dot, which leaves out `\n` alone, `\s` without `u`, six bytes in PHP where JavaScript's also takes the Unicode spaces, and `\S`, its complement, which takes a byte of `U+00A0` in PHP where JavaScript's leaves that space out, and, under `u`, `\d`, `\w`, `\s` and `\b`, which PHP reads in Unicode
- A possessive quantifier, an atomic group and `\R` are written for the targets that have none: plain where nothing that follows can take back what they matched, with a lookahead in JavaScript and Python where something can (`/a++a/` is `/a+(?!a)a/`), with no group added, so the groups keep their numbers
- A Unicode property is written for Python, whose `re` names none, as ranges, `\p{Zs}` as `[\x20\xA0\u1680\u2000-\u200A\u202F\u205F\u3000]`, where 100 ranges or less hold it, with a note that names the version of Unicode; `\p{L}`, over 600 ranges, is refused, as is a property that takes bytes above 0x7F without `u`
- Flags are mapped per target: JavaScript keeps `i`, `s`, `u`, gains `u` when Unicode escapes need it, takes `y` for `/A`, and has `/m`, `/D`, `/x` and `/U` applied while printing; Python keeps `i` and `s`, gains `re.ASCII` without `u`, has `/m`, `/D`, `/x` and `/U` applied while printing, and spells flags inline or as `re` constants; Go and Rust, which have no regex literal, get `m`, `s` and, under `u`, `i` written before the pattern, `(?ims)`; `/A` is `\A` before the pattern in Python, Go and Rust, with a note on a search from an offset; every target drops `/S`, which PHP has ignored since 7.3, with a note
- Warnings list every rewrite to review and, when the pattern has no `u`, the first item that reads bytes in PCRE and characters in the target: a set, or a `\B` or a negative lookaround PCRE may find between two bytes of one; notes list the flags applied or dropped
- A construct the target cannot express without matching otherwise — `\w` under `u` in Python, a backreference to a group that may not have matched in JavaScript, a backreference or a lookaround in Go and Rust, whose engines match in linear time — throws a `TranspileException` carrying the position in the pattern, the reason, and what to write instead where another pattern says the same
- A pattern is written for the release it runs on: `pythonVersion` names the oldest Python, `rustRegexVersion` the oldest release of Rust's `regex` crate, and what an older release reads otherwise is written around with a note, or refused with the release that reads it
- Every target is checked against its own engine: the test suite runs the transpiled patterns in Node, Python, Go's `regexp` and Rust's `regex` crate on the subjects `preg_match()` is run on, and compares the matches and the groups

Installation
------------

```bash
composer require php-regex/regex-transpiler
```

PHP 8.1 or newer. `php-regex/regex-parser` and `php-regex/regex-automata` are
pulled in automatically.

Configuration
-------------

`transpile()` takes an optional `TranspileOptions` object:

- `allowLookbehind` (bool, default `true`) — `false` makes lookbehind throw for JavaScript targets.
- `pythonVersion` (string or null, default `null`) — the oldest Python the pattern runs on, as `'3.11'` or
  `'3.11.4'`. Python's `re` takes atomic groups and possessive quantifiers from 3.11: from that version they are
  written as they are, before it, or with `null`, in another form that matches the same, or refused where there is
  none.
- `rustRegexVersion` (string or null, default `null`) — the oldest release of Rust's `regex` crate the pattern runs
  on, as `'1.10'` or `'1.13.2'`, from 1.9 on; `null` is 1.9. What an older release reads otherwise is written
  around with a note, and what it does not read is refused with the release that does: the table under
  [Usage](#usage) lists what each release changes.

```php
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Transpiler;
use PHPRegex\Transpiler\TranspileOptions;

$result = (new Transpiler())->transpile('/\d++(?>px|em)/', Dialect::Python, new TranspileOptions(pythonVersion: '3.12'));

echo $result->literal, PHP_EOL; /* r'(?a)\d++(?>px|em)' */
```

A possessive quantifier is the atomic group around the greedy repetition to PCRE, and is written so where Python's
own goes wrong: before 3.11.5, where a possessive repetition inside another runs past its end (`a++` is `(?>a+)` for
`'3.11'`), over a group that captures, which Python 3.11 to 3.12.7 and 3.13.0 lose the capture of (`(a|b)++` is
`(?>(a|b)+)`), and over two copies of a group or more, where no Python goes back into the first copy (`(?:a|ab){2}+` is
`(?>(?:a|ab){2})`).

Usage
-----

A PCRE pattern with a named group and a backreference, for a JavaScript codebase:

```php
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();
$result = $transpiler->transpile('/(?P<word>\w+)\k{word}/i', Dialect::JavaScript);

echo $result->literal, PHP_EOL;  // /(?<word>\w+)\k<word>/i

// "$" also matches before a newline that ends the subject; JavaScript's does not.
echo $transpiler->transpile('/^\d+$/', 'javascript')->literal, PHP_EOL;
// /^\d+(?=\n?$)/
```

The dialect is a `Dialect` case, or a name `Dialect::fromName()` takes, as the
examples below write it: `javascript` or `js`, `html_pattern`, `html-pattern`
or `html`, `python` or `py`, `go` or `golang`, `rust` or `rs`, in any case.
`Dialect::names()` lists them all; a name no dialect answers to throws
`InvalidRegexOptionException` before the pattern is read. `$dialect->label()`
is the name a console shows it under: `JavaScript`, `HTML pattern attribute`,
`Python`, `Go` or `Rust`.

Without a parser the transpiler reads with `RegexParser::create()`; pass the
one your code reads with, as `new Transpiler($parser)`, to read the pattern for
its target and limits. Under `u` the locale that parser names is not followed:
the target gives a letter both cases under `i`, and `[[:ascii:]]` is ASCII,
with no warning where the tables of the locale say otherwise in PCRE.

For Python, the literal is a raw string carrying the flags inline, and the constructor is a `re.compile()` call.
Without `u` PCRE reads `\w`, `\d`, `\s`, `\b` and case in ASCII, so the pattern gains `re.ASCII`:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

$result = $transpiler->transpile('/(?P<word>\w+)\k<word>/i', 'python');

echo $result->literal, PHP_EOL;      // r'(?ai)(?P<word>\w+)(?P=word)'
echo $result->constructor, PHP_EOL;  // re.compile(r'(?P<word>\w+)(?P=word)', re.ASCII | re.IGNORECASE)
```

Go's `regexp` package and Rust's `regex` crate read one syntax, RE2's, and
match in a time linear in the subject. Neither language has a regex literal:
for Go the literal is a raw string between back quotes and the constructor a
`regexp.MustCompile()` call, for Rust a raw string and a `Regex::new()` call,
and the flags the engine reads are written before the pattern, `(?ims)`:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

$result = $transpiler->transpile('/^(?<year>\d{4})-(?<month>\d{2})$/D', 'go');

echo $result->literal, PHP_EOL;      // `^(?P<year>\d{4})-(?P<month>\d{2})$`
echo $result->constructor, PHP_EOL;  // regexp.MustCompile(`^(?P<year>\d{4})-(?P<month>\d{2})$`)

// Without u PCRE reads "\d" in ASCII, as Go does; Rust's reads Unicode.
$result = $transpiler->transpile('/^(?<year>\d{4})-(?<month>\d{2})$/D', 'rust');

echo $result->literal, PHP_EOL;      // r"^(?P<year>[0-9]{4})-(?P<month>[0-9]{2})$"
echo $result->constructor, PHP_EOL;  // Regex::new(r"^(?P<year>[0-9]{4})-(?P<month>[0-9]{2})$").unwrap()

echo $transpiler->transpile('/^line \d+:/mu', 'rust')->literal, PHP_EOL; // r"(?m)^line \p{Nd}+:"
```

An engine that matches in linear time keeps no text to match again, never
looks around and never commits to what it matched. A backreference, a
lookahead, a lookbehind, a recursion, a conditional, `\K`, `\G` and a verb
have no equivalent there, and are refused with the reason. A possessive
quantifier, an atomic group and `\R` are written plain, with a note, where the
pattern finds the same match and the same groups without them, and refused where
they decide the match, or where no proof is found: `/^\d*+\.?+(\d*+)$/D` is
`^\d*\.?(\d*)$`, and `/a++a/` is refused:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

echo $transpiler->transpile('/\d++px/', 'go')->literal, PHP_EOL; // `\d+px`

try {
    $transpiler->transpile('/(?<quote>[\'"]).*?\k<quote>/', 'rust');
} catch (\PHPRegex\Transpiler\Exception\TranspileException $e) {
    echo $e->getMessage(), PHP_EOL;  // Backreferences are not supported in Rust regex, which matches in linear time and keeps no text to match again. Write an alternative for each text the group may match, as "aa|bb" for "([ab])\1".
}
```

What the two engines read otherwise than PCRE is written as PCRE reads it:

- Case. Without `u` PCRE folds the ASCII letters alone, where `(?i)` folds
  Unicode in both engines, `k` with the Kelvin sign and `s` with the long s:
  case is spelled out, `/colou?r/i` is `[cC][oO][lL][oO][uU]?[rR]` and
  `/[a-f0-9]+/i` is `[0-9A-Fa-f]+`. Under `u` both fold Unicode, and `(?i)` is
  written. PCRE folds a letter and a range, never `\w` or a property, which
  the engines fold too: under `/iu` those are written outside the folding,
  `(?i)a(?-i:\p{L})`.
- `\d`, `\w`, `\s` and `\b`. Without `u` PCRE reads them in ASCII. Go does
  too, but for `\s`, which leaves the vertical tab out and is written
  `[[:space:]]`. Rust's read Unicode, and are written `[0-9]`, `[[:word:]]`,
  `[[:space:]]` and `(?-u:\b)`. Under `u`, where PHP reads them in Unicode,
  both get `\p{Nd}`, a class of the spaces and `[\p{L}\p{N}_\p{Mn}\p{Pc}]`,
  as PCRE2 reads `\w` from 10.43; for a PCRE2 before, named by `pcre_version`
  or running, `\w` takes no mark and is `[\p{L}\p{N}_]`. `\b` under `u` is
  refused: neither engine reads the word characters PCRE does there, and
  neither has the lookaround to write it with. A POSIX class under `u`, which
  PCRE reads with the Unicode properties and the engines in ASCII, is written
  by those properties, `[[:alpha:]]` as `[\p{L}]`; `[:graph:]`, `[:print:]`
  and `[:xdigit:]`, which no property holds in every PCRE2, are refused.
- Scripts. PCRE2 reads a bare script name as its script extensions from
  10.40, and `sc:` as the script alone. Rust names both, `\p{scx=Greek}` and
  `\p{sc=Greek}`. Go knows the script alone: `/\p{sc:Greek}/u` is `\p{Greek}`
  there, and `/\p{Greek}/u` is refused with that advice. Neither names
  Unknown, the script of the characters no script takes: `\p{sc:Unknown}`,
  `\p{Zzzz}` and their other spellings are refused.
  A script an engine may not know is refused: the scripts Unicode 16 added
  (`Garay`, `Kirat_Rai`, `Todhri`, …) for Go, whose releases up to 1.26 read
  Unicode 15, and for a `regex` crate before 1.11; those Unicode 17 added
  (`Sidetic`, `Tai_Yo`, …) for both, no released crate reading them. Go 1.25
  and 1.26 also refuse every script whose name holds an underscore, and
  `SignWriting`, however it is written (`Old_Italic`, `OldItalic`, `Ital`):
  such a script is refused for Go.
- The start and the end of a word. `[[:<:]]` and `[[:>:]]`, and what PCRE2
  reads them as, `\b(?=\w)` and `\b(?<=\w)`, are `(?-u:\b{start})` and
  `(?-u:\b{end})` for a `regex` crate from 1.10, without `u`. Before 1.10,
  under `u` and for Go, which has neither, they are refused. A quantifier
  after `[[:<:]]` or `[[:>:]]` repeats the lookaround alone, as PCRE2 reads
  it: asked once or more (`[[:<:]]+`, `[[:>:]]{2,3}`), the edge is written
  once; where the match may skip it (`[[:<:]]*`, `[[:>:]]?`), the word
  boundary is left, `(?-u:\b)` for every `regex` crate and `\b` for Go.

In two places neither engine can say what PCRE says, and a refusal would
refuse most patterns: the pattern is written, with a warning. `$` without `m`
or `D`, and `\Z`, also match before a newline that ends the subject, where the
engines' `$` and `\z` are the end alone and no lookahead can say more. Under
`m` the engines' `$` matches before every newline as PCRE's does, and is not
warned of. And under `m` their `^` also matches after a newline that ends the
subject, where PCRE's does not: a `^` a match may end on (`/^$/m`, `/^a*/m`)
is warned of, one a character must follow (`/^a/m`) reads alike and is not:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

$result = $transpiler->transpile('/^\d+$/', 'go');

echo $result->literal, PHP_EOL;      // `^\d+$`
echo $result->warnings[0], PHP_EOL;  // Without the D flag "$" at offset 4 also matches before a newline that ends the subject, where Go regexp reads the end alone and has no lookahead to say more: the two differ on a subject that ends with a newline. Add D, which leaves "$" the end alone, and the two agree.

var_dump($transpiler->transpile('/^\d+$/D', 'go')->hasWarnings()); // bool(false)
```

Under a repeat without bound (`*`, `+`, `{n,}`) PCRE takes one repetition that
matches empty, with the groups it sets, and stops there, where an engine that
simulates an automaton never takes one. In `a`, `/(a?)+/` gives group 1 the
empty string after the `a` in PCRE, and the `a` in Go and Rust; in `ba`,
`/(?:a??b?)*/` finds `b` in PCRE and `ba` in both. A repeat without bound
whose repetition sets a group when it matches empty, or tries empty before a
longer match, is refused. A repeat with a bound, `/(a?){2}/`, and one whose
empty repetition sets no group and comes last, `/(?:a?)*b/`, read alike and
are written.

Go compiles a count up to 1000, the counts of the repeats it stands in
multiplied, and names a group with ASCII letters, digits and underscores:
`/a{1001}/`, `/(?:a{500}){3}/` and `/(?<année>\d+)/u` are refused for Go and
written for Rust. Go names no unassigned character before 1.25, and its
`\p{C}` holds them from 1.25 and not before: PCRE's `\p{C}` and `\p{Cn}` are
written by the categories they leave out, `[^\p{L}\p{M}\p{N}\p{P}\p{S}\p{Z}]`
and `[^\p{L}\p{M}\p{N}\p{P}\p{S}\p{Z}\p{Cc}\p{Cf}\p{Co}\p{Cs}]`, and `\P{C}`
and `\P{Cn}` by the same classes without the `^`, which every Go reads
alike. In a class `\P{C}` and `\P{Cn}` give their items; `\p{C}` and
`\p{Cn}` are written alone in a class, and refused beside other items, Go
having no class inside a class. Rust names no surrogate
(`\p{Cs}`). Rust compiles a pattern into a program of 10 MiB at
most, which a large count over a class of Unicode passes: `/\w{500}/u` is
written, and takes `RegexBuilder::size_limit()` raised to compile.

A pattern written for Rust runs on a release of the `regex` crate, which
`TranspileOptions(rustRegexVersion: '1.10')` names as `pythonVersion` names
Python's: the oldest release the pattern runs on, as `'1.10'` or `'1.13.2'`,
from 1.9 on. Left out, it is 1.9. A release above the newest one known,
1.13.2, reads as it; a string of another shape, a release before 1.9 and
another major throw `InvalidRegexOptionException`. The other dialects ignore
it.

| from | what the pattern gains |
|------|------------------------|
| 1.9 | the oldest release written for |
| 1.10 | the start and the end of a word, `\b{start}` and `\b{end}` |
| 1.11 | the scripts Unicode 16 added |
| 1.13.1 | no note on a match that may start late |
| 1.13.2 | nothing written around: the pattern as it is |

Before 1.13.2 the crate reads an item every alternative starts with once
for all of them, `ab*b|ab*c` as `ab*(?:b|c)`, which changes the match found
when that item can match in more than one way: in `abbc`, PCRE finds `abb`
and the crate `abbc`. The first such item is written another way, which the
crate does not join and which matches the same, with a note that names it:

| the item | written as |
|----------|------------|
| `X*` | `(?:X+)?` |
| `X+` | `XX*` |
| `X?` | `(?:X\|)` |
| `X{0,m}` | `(?:X{1,m})?` |
| `X{n,}` | `X{n}X*` |
| `X{n,m}` | `X{n}X{0,m-n}` |
| `A\|B` | `A\|B\|B` |

A lazy repeat is written the same way and stays lazy, `X??` as `(?:|X)`.
`X+`, `X{n,}` and `X{n,m}` write the item twice, and no other spelling does
without the copy: a large item may then pass the size the crate compiles by
default, which `RegexBuilder::size_limit()` raises. Alternatives of one
character or one class each are one class to the crate where it reads them
all as characters, or all as classes. Where one of them may be either, there
or among those another alternative starts with, they get an alternative that
never matches in place of their last one again, `A|B|[^\x00-\x{10FFFF}]{2}`:
a negated class that may leave a single character, and a character past
ASCII under `(?i)` that may have another case for the crate and none for the
running PCRE2, or the reverse. Each reads its own Unicode, 16 from regex 1.11
and from PCRE2 10.45: such a character is any one that has another case and,
before PCRE2 10.45, any one at all, so the same pattern may be written
otherwise there, and matches the same. What a property holds is the crate's
Unicode to tell as well, a script and its extensions being one set in one
version and two in the next: `\p{…}`, and a class that holds one, is the same
as an item written alike and is taken for any character or class written
otherwise, whatever the running PCRE2 reads for both
(`/\p{sc:Thai}x*x|\p{scx:Thai}x*y/u` is written
`\p{sc=Thai}(?:x+)?x|\p{scx=Thai}x*y`). With the characters around it, one
that may be either is one run or several items, and a class under `(?i)` that
holds one is the same as another class for some tables only; the crate takes
out what alternatives start with when each is several items, as far as they
start alike. Alternatives for which that depends on the crate get the one
that never matches as well, where another item is compared with them or other
alternatives take theirs up, and more than one item may be written another
way, each with its note.

Before 1.13.1 the crate may also report a match that starts too late, which
no spelling avoids: the result carries a note that says so, with the remedy.

```php
use PHPRegex\Transpiler\TranspileOptions;
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

// No release named is regex 1.9.
$result = $transpiler->transpile('/ab*b|ab*c/', 'rust');

echo $result->literal, PHP_EOL;   // r"a(?:b+)?b|ab*c"
echo $result->notes[0], PHP_EOL;  // Wrote "b*" at offset 1 as "(?:b+)?": every alternative starts with it, and before 1.13.2 the regex crate then reads it once for all of them, which may change the match found. For regex 1.13.2 or later it is written as it is.
echo $result->notes[1], PHP_EOL;  // Before 1.13.1 the regex crate may report a match that starts too late: "(baa|a+)" finds "aa" in "xbaax", where PCRE finds "baa", and no spelling of a pattern avoids it. regex-automata 0.4.16 fixes it: run "cargo update -p regex-automata" (regex 1.10 or later), then name regex 1.13.1 or later as the version to write for, and this note goes.

$result = $transpiler->transpile('/ab*b|ab*c/', 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'));

echo $result->literal, PHP_EOL;   // r"ab*b|ab*c"
echo count($result->notes), PHP_EOL; // 0

echo $transpiler->transpile('/[[:<:]]\w+/', 'rust', new TranspileOptions(rustRegexVersion: '1.10'))->literal, PHP_EOL; // r"(?-u:\b{start})[[:word:]]+"
```

The release to name is the one `Cargo.lock` holds, which `cargo tree -i regex`
prints, not the requirement of `Cargo.toml`. The crate reads a pattern with
`regex-syntax` and matches it with `regex-automata`, which the lock pins
apart from it: a release named stands for the three as Cargo locked them on
its day. `cargo update -p regex -p regex-syntax -p regex-automata` moves the
three to the newest `Cargo.toml` allows, and the release to name is the one
the lock then holds.

Every rewrite is reported, and what a target cannot express is refused rather than approximated:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

$result = $transpiler->transpile('/\p{L}+/', 'javascript');

echo $result->literal, PHP_EOL;      // /\p{L}+/u
echo $result->warnings[0], PHP_EOL;  // Added /u for Unicode property escapes.

// PCRE2 reads a bare script name as the script's extensions (from 10.40; the script alone before); JavaScript names them.
echo $transpiler->transpile('/\p{Han}+/u', 'javascript')->literal, PHP_EOL; // /\p{Script_Extensions=Han}+/u

try {
    $transpiler->transpile('/a\Kb/', 'javascript');
} catch (\PHPRegex\Transpiler\Exception\TranspileException $e) {
    echo $e->getMessage(), PHP_EOL;  // \K is not supported in JavaScript. Capture what follows it and read the group, as "a(b)" for "a\Kb".
}
```

JavaScript has no possessive quantifier and no atomic group, and Python has
them from 3.11 only. A possessive quantifier keeps the longest repeat: it is a
greedy one with a lookahead after it, which says that the item does not match
once more. An alternative of an atomic group is tried where none before it
matches. Neither adds a group, so `\1`, `$1` and the arguments of a `replace()`
callback stay as they are:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

// "a++" gives nothing back to the "a" after it.
$result = $transpiler->transpile('/a++a/', 'javascript');

echo $result->literal, PHP_EOL;   // /a+(?!a)a/
echo $result->notes[0], PHP_EOL;  // Wrote the possessive quantifier in another form, which still gives back nothing it matched.

echo $transpiler->transpile('/(?>a|ab)c/', 'javascript')->literal, PHP_EOL;       // /(?:a|(?!a)ab)c/
echo $transpiler->transpile('/"([^"]++|"")*+"/', 'javascript')->literal, PHP_EOL; // /"([^"]+(?![^"])|"")*(?![^"]|"")"/

// Nothing after "\d++" starts with a digit: it is written plain.
echo $transpiler->transpile('/\d++px/', 'javascript')->literal, PHP_EOL; // /\d+px/
```

What has no such form is refused, with the form to write by hand,
`(?=(...))\1`, which adds a group: a repeat that gives back inside an atomic
group (`(?>a*ab)c`), an item that may match nothing (`(?:a?)*+a`), a count over
a capturing group that something can take back from (`(a){1,2}+a`). So is one a
lookbehind ends with, where a character may take it further: `(?<=\R)` is
refused, with the lengths to write out, and `(?<=\Rx)` is written.

For an HTML form, the `pattern` attribute matches the whole value under the
`v` flag; the `html_pattern` target pads an unanchored side so the attribute
accepts what `preg_match()` finds, and escapes in classes what `v` reserves:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

$result = $transpiler->transpile('/^[\w.-]+@[\w-]+\.[a-z]{2,}$/', 'html_pattern');

echo $result->literal, PHP_EOL;     // ^[\w\.\-]+@[\w\-]+\.[a-z]{2,}$
echo $transpiler->transpile('/\d{4}/', 'html')->literal, PHP_EOL; // [\s\S]*(?:\d{4})[\s\S]*
```

No flag reaches the attribute. `/i`, `(?i)` and `(?i:…)` are spelled out:
each letter, class or property is written with every character PCRE2 takes
for it caselessly in the release the pattern is read for, so the
attribute works in every browser that has the `v` flag, and under `u`
the Kelvin sign and the long s come along:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

echo $transpiler->transpile('/^[a-z]+-\d+$/i', 'html')->literal, PHP_EOL;  // ^[a-zA-Z]+-\d+$
echo $transpiler->transpile('/^ok$/iu', 'html')->literal, PHP_EOL;         // ^[oO][kK\u212A]$
```

A backreference under `/i` is refused: it would match its group's text in
one case only. `/s`, `/m` and `/D` change nothing in a field value, which
holds no line break. `/S`, which PHP has ignored since 7.3, is dropped with a
note, there as for JavaScript, and `/U` or `(?U)` swaps greedy and lazy in the
quantifiers it governs: `/<.+>/U` is `/<[^\n]+?>/` for JavaScript, the dot
written as PCRE reads it.

JavaScript matches a lookbehind right to left, where PCRE matches it left to
right. A group in a lookbehind branch of more than one length, a group
repeated in a lookbehind, and a reference to a group of the same lookbehind
would be read otherwise, and are refused: on `abc`, `/(?<=(ab|a)b?)c/`
captures `ab` in PCRE and `a` in JavaScript. A branch of one length with no
group repeated in it is printed as it reads.

Under `u` PCRE names a group with any letter or decimal digit, where
JavaScript and Python take an identifier: a name holding U+2E2F, and for
Python one holding a letter `str.isidentifier()` leaves out (U+037A, U+FDFA)
or starting with one it takes only after the first character (U+0E33), is
refused for those targets. The JavaScript literal writes U+2028 and U+2029 as
`\u2028` and `\u2029`, which as they are would end it, and an empty pattern as
`/(?:)/`; in a Python class `&`, `|` and `~` are escaped, as `[a\&\&b]`, which
`re.compile()` warns of doubled there.

A relative backreference counts the groups opened before it: `\g{-1}` is the
last of them, `\g{+1}` the next one. JavaScript and Python number every group,
and the reference is written with the number it stands for, `/(a)(b)\g{-2}/`
becoming `(a)(b)\1`, then read as that number would be. Python's `re` also
tests whether a group has matched: `(?(1)a|b)`, `(?(<n>)a|b)`, `(?('n')a|b)`
and `(?(-1)a|b)` are written `(?(1)a|b)` or `(?(n)a|b)`, by number where the
group comes after the condition. A condition `re` has no spelling for, on a
lookaround, on recursion (`(?(R)…)`) or on the version, is refused, and so
is one inside a lookbehind on a group that has not closed before it, which
`re` does not compile. JavaScript has no condition, and refuses all of them.

JavaScript and Python read characters, where PCRE without `u` reads bytes. A
multibyte character written whole outside a class (`/café/`) stays that
character, and so does one spelled by its bytes (`\xC3\xA9` is `\xE9`). A class
with bytes above 0x7F in it is written where PCRE takes characters whole with
it: it takes none of these bytes (`[^@\x80-\xFF]`), or it takes them all in a
repeat that goes to the end of a character, as in `/[\x80-\xFF]+/` and in the
PHP identifier. The result notes that the two agree on valid UTF-8:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

$result = $transpiler->transpile('/^[a-z_\x80-\xff][\w\x80-\xff]*$/D', 'javascript');

echo $result->literal, PHP_EOL;   // /^[_a-z\x80-\uFFFF][0-9A-Z_a-z\x80-\uFFFF]*$/
echo $result->notes[0], PHP_EOL;  // Wrote "[a-z_\x80-\xff]" with every character past ASCII for its bytes above 0x7F: the two agree on a subject that is valid UTF-8.
```

The rest has no equivalent there and is refused with the advice that works: a
class that may stop inside a character (`/[\x80-\xFF]/`, `/[\x80-\xFF]{2}/`)
asks to be repeated, or for `u` and the characters to match; a byte above 0x7F
on its own (`\xE9`), or the last byte of a character that a quantifier repeats
(`/é+/`), asks for `u`; a raw byte of
invalid UTF-8 asks to be written as the character, as UTF-8, before `u`, which
refuses such a pattern; and a multibyte character in a class (`/[é]/`), each of
whose bytes PCRE reads as a member of its own, asks for `u`. Before advising
`u`, the transpiler asks the engine whether the pattern compiles with it: where
something else is refused under `u` (`/[é](?<=\C)/`, a `\C` in a lookbehind),
the advice says to rewrite that construct first. Adding `u` changes what the
pattern matches, characters instead of bytes (`/[é]/` matches `à` through its
first byte, `/[é]/u` does not): confirm that matching characters is what the
pattern means before taking the advice.

A set is not refused, where PCRE takes one byte for it and the targets one
character: most patterns hold a dot or a negated class, and on ASCII subjects
the two agree. Once the set reaches past ASCII (the dot, a negated class, `\D`,
`\W`, `\S`, `\h`, `\v`, a property) they differ on a subject holding a
character outside it, and the first such set is named in a warning, with the
advice a refusal gives:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

$result = $transpiler->transpile('/^\S+$/D', 'javascript');

echo $result->literal, PHP_EOL;      // /^[^\t-\r ]+$/
echo $result->warnings[0], PHP_EOL;  // Without the u flag "\S" at offset 1 takes one byte in PCRE and one character in this target, so the two differ on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. Add u.

var_dump($transpiler->transpile('/^\S+$/Du', 'javascript')->hasWarnings()); // bool(false)
```

A `\B` or a negative lookaround gets such a warning when PCRE may find it between
two bytes of a character and not before the character: `/(?!^)/` and `/(?!é)/`
match after the first byte of `é`, where JavaScript and Python match at the end
of it. A pattern has one warning of this kind, on the first of the three as it is
written: a set, a `\B` or a negative lookaround.

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

echo $transpiler->transpile('/(?!^)/', 'python')->warnings[0], PHP_EOL; // Without the u flag "(?!^)" at offset 0 also holds between two bytes of a character in PCRE, where this target never stands, so the two differ on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. Add u.

var_dump($transpiler->transpile('/a(?!é)/', 'python')->hasWarnings()); // bool(false)
var_dump($transpiler->transpile('/(?!a)b?/', 'python')->hasWarnings()); // bool(false)
```

`/a(?!é)/` asks it after a character of ASCII alone, and `/(?!a)b?/`, which holds
before `é` too, finds its match there in both. What is read is the first match
from the start of a character: after a match of nothing `preg_match_all()` and
`preg_replace()` go on one byte further without `u`, whatever the pattern, and no
warning says that `preg_replace('/(?!a)b?/', '-', 'é')` puts a `-` between the two
bytes. The HTML pattern attribute accepts a value or refuses it, and warns of
these two where that answer may differ: `/(?!^)(?!$)/`, and not `/(?!^)/`, which
matches at the end of `é` too.

PCRE2 starts a match only at the character a lookahead asserts, where no item of
the pattern says which one it starts with, and looks past it for the character
the pattern requires: `/(?=a)b?A/i` finds nothing in `a`, where the one letter is
both. JavaScript and Python start a match anywhere, and find it. Such a
pattern is written, and the lookahead is named in a warning:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

echo $transpiler->transpile('/(?=a)b?A/i', 'javascript')->warnings[0], PHP_EOL; // PCRE2 starts a match only at the character "(?=a)" at offset 0 asserts, and looks past it for the "A" the pattern requires, and this target does neither: it finds a match PCRE2 may miss, one where a single character is both. PCRE2 finds it too in a pattern that opens with "(*NO_START_OPT)".

var_dump($transpiler->transpile('/(?=a)b?\w/i', 'javascript')->hasWarnings()); // bool(false)
```

From PCRE2 10.45 it is found where the two are written alike: `/(?=a)b?a/` finds
`a` there, and is warned of for a target before it. `/a?(?=a)[Aa]/` misses `a`
from 10.34 to 10.42 alone, and `/(?=(?=\w)a)b?[Aa]/` from 10.43 on. A match is also
missed where PCRE2 takes the wrong character of the lookahead: of a group
repeated no time it takes the second alternative, and `/(?=(?:x|y){0})a?/` finds
nothing in `a`. Before 10.34 it takes a letter past ASCII in the case written, and
`/(?=ÿ)./iu` finds nothing in `Ÿ`.

From PCRE2 10.34 to 10.39, before the release of PHP 8.2, a class of the two cases
of a letter repeated twice or more is looked for in the case written first:
`/[Aa]{2}/` finds nothing in `aa`. Every target finds it, and the repeat is named
in a warning for such a target.

From PCRE2 10.43 a lookbehind may read several lengths, and the JIT, which PHP
runs a pattern with by default, then reads it as if the subject ended where the
lookbehind is asked: a lookahead, `\b`, `\B`, `$`, `\z`, `\Z`, or `^` under `m`, at
the end of it does not see what follows. `/(?<=\w{1,3}\b)b/` finds `b` in `ab`,
where the interpreter of PCRE2 and JavaScript find nothing. The lookbehind and
the item are named in a warning:

```php
use PHPRegex\Parser\RegexParser;
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler(RegexParser::create(['pcre_version' => '10.44']));

echo $transpiler->transpile('/(?<=\w{1,3}\b)b/', 'javascript')->warnings[0], PHP_EOL; // In the lookbehind "(?<=\w{1,3}\b)" at offset 0 the JIT of PCRE2 10.43 and later reads "\b" at offset 11 as if the subject ended with the text behind, and this target reads on: the two may differ. PCRE2 reads on too in a pattern that opens with "(*NO_JIT)".

var_dump($transpiler->transpile('/(?<=\w{1,3})\bb/', 'javascript')->hasWarnings()); // bool(false)
```

PCRE2 makes a character repeated before an atomic group, or a possessive repeat
of a group, that may match nothing possessive, as if the group could not be
skipped: `/a+(?:b)?+a/` finds nothing in `aa`. JavaScript and Python run the
repeat as written, and find `aa` with what is written for them, `a+(?:b)?a` and,
from Python 3.11.5, `a+(?:b)?+a`. Such a pattern is not refused either, most
subjects leaving the repeat nothing to give back: the first such repeat is named
in a warning, once per pattern, with the group PCRE2 reads it against:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

$result = $transpiler->transpile('/a+(?:b)?+a/', 'javascript');

echo $result->literal, PHP_EOL;      // /a+(?:b)?a/
echo $result->warnings[0], PHP_EOL;  // PCRE2 makes "a+" at offset 0 possessive before "(?:b)?+" at offset 2, as if that group could not be skipped, and this target does not: the two differ on a subject where the repeat must give back to what follows the group.

var_dump($transpiler->transpile('/a+x(?:b)?+a/', 'javascript')->hasWarnings()); // bool(false)
var_dump($transpiler->transpile('/a+(?:b)?+c/', 'javascript')->hasWarnings()); // bool(false)
```

PCRE2 reads the repeat against what stands after it, no further than the first
character that must be there, and leaves a lazy repeat as written: neither
`/a+x(?:b)?+a/` nor `/a+?(?:b)?+a/` is warned of.

Nor is a repeat with nothing to give back: where nothing that may follow it, up
to the end of the pattern or of an atomic group around it, starts with a
character it takes, the two find the same match in every subject.
`/a+(?:b)?+c/`, `/a+(?:b)?+$/` and `/a+(?:b)?+/` get no warning;
`/a+(?:b)?+A/i` and `/a+(?:b)?+c?a/` do, and so does a repeat followed by what
is not read that closely: a lookaround, a backreference, an assertion other than
`$`, `\Z` and `\z`.

PCRE2 also reads `\R` and a dot, or `\s` without `u`, as sharing no character,
where both take `"\r"`: `/^.*\R/` finds nothing in `"a\r"`, and `/^\R+\s/`
nothing in `"\n\n"`. Every target finds them, and the repeat is named in a
warning with the spelling PCRE2 runs as written, `(?:.)*` and `(?:\R)+`.

PCRE2 also makes a repeat possessive, lazy or not, before a Unicode property it
holds apart from it though the two share a character: `/^\w+\p{Pc}$/u` finds
nothing in `a_`, where JavaScript, `html_pattern`, Go and Rust find it. The
first such repeat is named in a warning too:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

echo $transpiler->transpile('/^\w+\p{Pc}/u', 'javascript')->warnings[0], PHP_EOL; // PCRE2 may make "\w+" at offset 1 possessive before "\p{Pc}" at offset 4, as if the two shared no character, and this target does not: the two engines differ on a subject where the repeat must give such a character back.

var_dump($transpiler->transpile('/^(?:\w)+\p{Pc}/u', 'javascript')->hasWarnings()); // bool(false)
```

The repeat written as a group, and a class after it, `\w+[\p{Pc}]`, are read as
written, and get no warning. The warning says "may", as the pattern is read a
little wider than PCRE2 reads it: `/^\p{Hebrew}+\p{Thai}$/u` gets one, though no
character is in both scripts.

PCRE2 reads the second alternative of a group repeated no time as the item the
pattern opens with: `/(?:x|.*){0}a/` finds nothing in `ba`, the `.*` making
every match start at the start of a line, and `/(?:x|(?=a)){0}\w/` nothing in
`"\tb"`. It reads the second branch of a condition so too:
`/(?(1)x|^){0}a(b)?/` finds nothing in `ba`. Python skips such a group and
finds a match, and so does JavaScript, which has no condition but reads the
two patterns before. A pattern where a group repeated no time holds, in
an alternative after its first, a repeat from zero without bound, an anchor, an
assertion or a positive lookahead is refused, for every dialect, at the offset
of that group:

```php
use PHPRegex\Transpiler\Transpiler;

$transpiler = new Transpiler();

try {
    $transpiler->transpile('/(?:x|.*){0}a/', 'javascript');
} catch (\PHPRegex\Transpiler\Exception\TranspileException $e) {
    echo $e->getMessage(); // A group repeated no time that holds, in an alternative after its first, a repeat from zero without bound, an anchor, an assertion or a positive lookahead cannot be carried into this target: PCRE2 reads that alternative as the item the pattern opens with, "/(?:x|.*){0}a/" finding nothing in "ba", where the target finds "a".
}

echo $transpiler->transpile('/(?:x|.+){0}a/', 'javascript')->literal;
// /(?:x|[^\n]+){0}a/
```

Documentation
-------------

- [API reference](https://php-regex.com/reference/api/) — the `transpile()` entry point and the `TranspileResult` fields
- [CLI guide](https://php-regex.com/guides/cli/) — the `regex transpile` command, its `--dialect` option and its exit codes
- [Backward compatibility promise](https://php-regex.com/reference/backward-compatibility/) — what stays stable across releases

Resources
---------

* [Upgrading from 1.x](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md) — moving from `yoeunes/regex-parser` 1.3 to 2.0, every change that needs one on your side
* [Documentation](https://php-regex.com/docs/)
* The parsing core it builds on: [regex-parser](https://github.com/php-regex/php-regex/tree/2.x/src/Parser)
* [Changelog](CHANGELOG.md)
* [Report issues](https://github.com/php-regex/php-regex/issues) and [send pull requests](https://github.com/php-regex/php-regex/pulls) in the [main PHPRegex repository](https://github.com/php-regex/php-regex)

Sponsors
---------

[![Sponsor](https://img.shields.io/badge/Sponsor-%E2%9D%A4-db61a2?logo=github)](https://github.com/sponsors/yoeunes)

This package belongs to the **Core engine** spot, which one company backs for a whole release. The spot is open
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-transpiler` that Composer installs — and on its documentation pages.
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-core).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).

License
-------

MIT. See [LICENSE](https://github.com/php-regex/php-regex/blob/2.x/LICENSE).
