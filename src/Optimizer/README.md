<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=3">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=3">
        <img src="art/banner.png?v=3" alt="PHPRegex Optimizer" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-optimizer"><img src="https://img.shields.io/packagist/dt/php-regex/regex-optimizer.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-optimizer"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-optimizer.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex Optimizer
==================

Rewrites regex patterns into shorter equivalents and modernizes old syntax, with rewrites checked by regex-automata by default.

Documentation: [php-regex.com](https://php-regex.com) — the [API reference](https://php-regex.com/reference/api/) documents `optimize()`, and the [correctness contracts](https://php-regex.com/reference/correctness-contracts/) spell out what each rewrite must prove.

Features
--------

* `[0-9]` becomes `\d`; character class members are sorted, merged and deduplicated
* Repeated items collapse into a quantifier, `/aaaa/` becoming `/a{4}/`, from `min_quantifier_count` repetitions on
* Alternatives sharing a prefix share it, `/abc|abd/` becoming `/ab(?:c|d)/` — opt-in
* A quantifier becomes possessive where nothing after it can take back what it matched, `/[0-9]+;/` becoming `/\d++;/` — opt-in
* By default a rewrite is offered once the automata engine has proven that it writes the same `$matches`, or reads as the pattern does; an idle backslash and a flag nothing reads go without that proof
* `RedosRepairer` repairs a pattern open to catastrophic backtracking, `/^(a+)+$/` becoming `/^(a+)$/`, each repair proven linear and, where the solvers can tell, proven to match the same subjects and to write the same `$matches`
* A `Modernizer` visitor cleans legacy syntax: unneeded escapes dropped, redundant non-capturing groups unwrapped, `\1` written `\g{1}`
* A pattern that cannot be improved comes back unchanged, with an empty change log

Installation
------------

```bash
composer require php-regex/regex-optimizer
```

Requires PHP 8.1+. MIT licensed. `php-regex/regex-parser`, and the `php-regex/regex-automata`
engine the equivalence proof runs on, are installed with it. This package is part of
[PHPRegex](https://github.com/php-regex/php-regex), released with its siblings under one version number.

Configuration
-------------

`optimize()` takes an `OptimizerOptions` value, or null for the defaults. Its
constructor names each option below in camelCase (`verifyWithAutomata` for
`verify_with_automata`); a configuration array keyed in the snake_case names
becomes one through `OptimizerOptions::fromArray()`, and `regex.json` and the
PHPStan parameters spell the same options in camelCase
(`OptimizerOptions::fromCamelCaseArray()`).

| Option                      | Type | Default | What it does                                                                |
|-----------------------------|------|---------|-----------------------------------------------------------------------------|
| `digits`                    | bool | `true`  | `[0-9]` becomes `\d`                                                        |
| `ranges`                    | bool | `true`  | runs of consecutive characters become ranges                                |
| `canonicalize_char_classes` | bool | `true`  | members of a class are sorted and merged, `[cbaa]` becoming `[a-c]`; a class whose members would only move, that sorted would be longer, or as long with a range between punctuation marks it did not have, `[>=<]`, or that holds a range that looks like a slip, `[A-z]`, stays as written |
| `possessive`                | bool | `false` | a quantifier becomes possessive where nothing after it can take the match back |
| `factorize`                 | bool | `false` | alternatives sharing a prefix share it                                      |
| `min_quantifier_count`      | int  | `4`     | how many repetitions of an item become a quantifier, at least 2             |
| `verify_with_automata`      | bool | `true`  | a rewrite is only offered when the automata prove it writes the same `$matches`, or, where the match solver does not read it, when it reads as the pattern does or each part it changed is proven alone |
| `simplify`                  | bool | `true`  | what says nothing goes: a member of a class the others hold, `[\s\t]` becoming `\s`, the brackets around one type, letter or digit, an `i` no letter reads, a backslash no one needs, `\%` becoming `%`, an item written before its own repeat, `\d\d*` becoming `\d+`, a group that holds nothing together, and branches of one character each, `(?:\+\|-)` becoming `[+-]` |

`possessive` and `factorize` are off by default: a backreference can make a
possessive quantifier change what the pattern matches, and factorization makes
an `/x` pattern harder to read. `verify_with_automata` is on, as it is for the
lint's suggestions, the PHPStan rule and the editor's quick fix: a rewrite it
disproves, or cannot prove within a budget of its own, is withdrawn, the
original pattern returned. The proof builds automata for both patterns: on some
600 patterns gathered from open-source projects it made `optimize()` about two
and a half times as slow on average, about a second for the slowest, and
withdrew none of the rewrites. Turned off, the rewrites ship as the rewriter
writes them, but one that adds a possessive quantifier or an atomic group,
which is proven whatever the option says. A pattern where a call runs a repeat
whose count may vary, `a+` or `a{2,3}` but not `a{2}` nor a repeated call, in
the group it calls or anywhere when the pattern calls itself whole and the
target is older than PCRE2 10.50, is not
rewritten at all, whatever the options say, but for a useless `s` or `m` and,
under `simplify`, a useless `i` and its idle backslashes:
PCRE2 compiles such a pattern by how all of it is written, and its JIT then
misses matches its interpreter finds. `/(?:x){0}(a+b)c(?1)d/` keeps its zero
repeat, as `/(a+b)c(?1)d/` finds nothing in `abcabcabd` with the JIT where
the pattern finds `abcabd`. A rewrite whose possessive
quantifiers are not proven is made again without them, and the other rewrites
ship: the proof reads no possessive quantifier in a pattern that holds `\K`
or a reference, and under `possessive` `/\d+y\K/s` still becomes `/\d+y\K/`.
The possessive quantifiers are then offered again over what ships, and proven
there: the proof compares two patterns that hold a positive lookaround that
captures as it builds them, so that a possessive quantifier written beside another rewrite
is refused with it. `/(?=(x))x(?:a|b)+c/` becomes `/(?=(x))x[ab]++c/`.
A lookaround is read, and so are `\b`, `\B`, the `^` and `$` of `m`, and an
atomic group:
`/(?=x)xa+b/` becomes `/(?=x)xa++b/`, `/\d+x(?!y)/s` becomes `/\d++x(?!y)/`,
`/(?<=a)[0-9]+x/` becomes `/(?<=a)\d++x/`, `/\d+y\b/s` becomes `/\d++y\b/`,
`/^[0-9]+x/m` becomes `/^\d++x/m` and `/(?>y)[0-9]+x/` becomes `/(?>y)\d++x/`. A
repetition right before a lookaround is made possessive where the lookaround
cannot hold once the repetition gave back: `/a+(?=b)/` becomes `/a++(?=b)/`,
the lookahead failing on the `a` given back, and `/a+(?!b)c/` becomes
`/a++(?!b)c/`, the `c` failing there. `/a+(?!b)/` stays greedy, as it finds
`a` in `aab` where `/a++(?!b)/` finds nothing, and so does `/a+(?=a)/`. A
rewrite refused for what `simplify` takes out is made again without it, and one
refused whole still loses the `s` or the `m` nothing in the pattern reads and,
under `simplify`, such an `i` and its idle backslashes, which moves no bracket
and no repeat and needs no proof: `/a+(?:b)?+a/m` becomes `/a+(?:b)?+a/`, the group PCRE2 reads to make
`a+` possessive kept.
A group a DEFINE holds that no call runs is read as any other:
`/(?(DEFINE)(?<n>a+b?))a/` becomes `/(?(DEFINE)(?<n>a++b?))a/`. A group that
calls itself is read through every call, what may follow it after each
return included, where the rewrite changes a repetition outside it:
`/a+b(x(?1)?y)/` becomes `/a++b(x(?1)?y)/`. The
rewrite reads the flags in force where each item stands: `/(?i)a+b?c/` becomes
`/(?i)a++b?c/`, while `/(?i)a+b?A/` stays greedy, and an option setting that
names `U` keeps every quantifier of the pattern as written. Beside a
non-atomic lookaround, `(*napla:...)` or `(?*...)`, a repetition is read as
anywhere else, `/(*napla:x)xa+b/` becoming `/(*napla:x)xa++b/`
and `/(*napla:xa+b)x/` becoming `/(*napla:xa++b)x/`. Past the end of a non-atomic
lookahead the engine reads what follows from where the lookahead stands,
whatever its body matched, and fails there again on every way the body ends:
a repetition that may end one is made possessive, `/(*napla:xa+)x/` becoming
`/(*napla:xa++)x/`, unless the pattern holds a reference, a condition on a group or
a scan substring, which may read what the body captured:
`/^(*napla:x(a+b?))x[ab-]*\1$/` matches `xaaba`, group 1 giving an `a` back
to the reference, where `(a++b?)` finds nothing, and stays greedy. So does a
repetition that may end a non-atomic lookbehind, `(*naplb:...)` or `(?<*...)`.
A repetition that ends its group reads what follows the group, every
call of it and the end of the pattern: `/(a+)c/` becomes `/(a++)c/`, and
`/(a+)a/` stays greedy. A repeated group is made possessive only where every
run of its body matches one way, characters and literals in a row, and what
follows never starts as a run does: `/(?:ab)+b/` becomes `/(?:ab)++b/`, while
`/(?:b|ba)*c/` stays greedy, as a run of `ba` may follow one of `b`, and
`/[a-z]+(?:-[a-z]+)*$/` becomes `/[a-z]++(?:-[a-z]++)*$/`. A group repeated
from zero stays greedy after a repeated character that could give back: the
proof reads no possessive group that may match nothing there, PCRE2 making
the character before `(?:b)?+` possessive as if the group could not be
skipped, and a rewrite refused for one is made again with every group
repeated from zero left greedy. `/[bc]*(?:aa)*c\d+x/` becomes
`/[bc]*(?:aa)*c\d++x/`, where
`/b*(?:aa)*c\d+x/` becomes `/b*+(?:aa)*+c\d++x/`. Under a limit the
pattern sets on what PCRE2 spends on a match, `(*LIMIT_MATCH=n)`,
`(*LIMIT_DEPTH=n)` or `(*LIMIT_HEAP=n)`, every repeated group stays greedy, as a
possessive one may spend more of it without the JIT:
`/(*LIMIT_MATCH=4)c(?:ab)+e/` matches `cababe`, on which
`/(*LIMIT_MATCH=4)c(?:ab)++e/` gives up. A repeated character or class spends
no more: `/(*LIMIT_MATCH=9)a+b/` still becomes `/(*LIMIT_MATCH=9)a++b/`. Every repetition inside a group a call runs, a group a DEFINE
holds included, and everywhere in a pattern that calls itself whole, stays
greedy, whatever follows it: PCRE2's JIT, which PHP runs by default, misses
matches of a possessive quantifier there that its interpreter finds.
`/(a++)c(?1)d/` finds no match in `acacad` with the JIT, from PCRE2 10.34 to
10.49, where `/(a+)c(?1)d/` matches `acad`, so `/(a+)c(?1)d/`,
`/(a+b?)c(?1)d/` and `/(?&n)c(?(DEFINE)(?<n>a+b?))/` stay as written. A
repetition outside every group a call runs is read as before: `/a+;(x)(?1)/`
becomes `/a++;(x)(?1)/`. The rewrite reads the flags in force where each item
stands: `/(?i)a+b?c/` becomes `/(?i)a++b?c/`, while `/(?i)a+b?A/` stays
greedy, and an option setting that names `U` keeps every quantifier of the
pattern as written. A repetition that ends its group
reads what follows the group up to the end of the pattern: `/(a+)c/` becomes
`/(a++)c/`, and `/(a+)a/` stays greedy.

A rewrite is withdrawn whole, but for a useless `s` or `m` and the flags given as
`$unusedFlags`, where the JIT of the target may misread it. Under `simplify` the
idle backslashes go there too. An `i`, given or not, goes there under `simplify`
alone, and only where nothing the pattern writes may have another case, which a
letter or a character past ASCII may: PCRE2 compiles a character otherwise under
`i`, and `/(19|1)\d+\1/i` keeps it for 10.42. Under
`possessive` it is first made again without the possessive quantifiers, and the
other rewrites ship where the JIT reads them right. The JIT of
10.35 to 10.42, which PHP 7.4.12 to 8.3 bundle, remembers where a repeat of one
character last ended, and refuses some later tries of it:
`/(?:19|1)(?:[0-9])+99/` finds `1999` and stays as written, as
`/(?:19|1)\d+99/` finds nothing. For 10.43 and later it becomes
`/(?:19|1)\d+99/`. For 10.35 to 10.40, which PHP 7.4.12 to 8.2 bundle,
a `+` or a repeated group after a lookaround, an atomic group or an item of
several lengths is enough. Of the examples above, `/(?=x)xa+b/`,
`/(*napla:x)xa+b/`, `/(?<=a)[0-9]+x/`, `/(?>y)[0-9]+x/`, `/(?=(x))x(?:a|b)+c/`,
`/[a-z]+(?:-[a-z]+)*$/`, `/[bc]*(?:aa)*c\d+x/` and `/b*(?:aa)*c\d+x/` stay as
written there, and for a target before 10.35, taken as 10.35. Up to 10.49 the JIT also loses matches of a pattern with
`(*PRUNE)`, `(*SKIP)` or `(*THEN)`: `/(?:\w)*a(*PRUNE)a|./` finds nothing in `a1a`
and stays, as `/\w*a(*PRUNE)a|./` finds `1`. Up to 10.50 it finds nothing in
`aaaa` with `/aaaa[\pL]*/`, so `/aaaa(?:[\pL])*/` stays for every target. The
other shapes concerned, and the releases, are listed in
[Matches the JIT loses at a repeat](https://php-regex.com/concepts/pcre/#matches-the-jit-loses-at-a-repeat).
The optimizer does not work out which matches are lost, so a pattern of these
shapes may stay though the JIT reads its rewrite right. Another spelling, which
PCRE2 compiles to the same code, is written for every target:
`/(?:19|1)\d{1,}99/` becomes `/(?:19|1)\d+99/`. `[0-9]` and `\d` are compiled
apart, so `/(?:19|1)[0-9]+99/` stays for a target up to 10.42.

A rewrite holds whatever locale the program runs under. Without `u`, PHP builds
the tables of `\w`, `\s` and the POSIX classes from `LC_CTYPE` once a program
calls `setlocale()`: under a Latin-1 locale `\w` takes `"\xE9"`, which
`[a-zA-Z0-9_]` does not, and with `u` it takes every letter: a word class
is never written `\w`. For the same reason a byte past ASCII stays beside
`\W`, `\S` or `[:^alpha:]`, which hold it in one locale and not in another, and
`[a-zA-Z]` keeps both cases under `i`: a Turkish locale does not pair `i` and
`I`. `[a-fA-F]` holds neither, and becomes `[a-f]`; under `iu`, `[a-zA-Z]`
becomes `[a-z]`. For a target whose locale is not `C`, a letter alone joins no
class under `iu`: PCRE2 reads the other case of `i` from the tables of the
locale in `(?:i|\d)`, and from Unicode in `[i\d]`.
`[0-9]` becomes `\d` under every locale, as the C library's digits are the ten
ASCII ones, but not under `u` or `(*UCP)`, where `\d` matches every decimal
digit.

Under `/x` the rewrite keeps the pattern as its author laid it out: only the
parts it changes are written again, in place, and the newlines, indents and
comments around them stay. The lint suggests for such a pattern what
`optimize()` gives it with `factorize` off, whatever its options say, so the
alternatives keep the order and the lines the author gave them.

A rewrite compiles wherever the original does, for the target the parser judges
for: the automata read what a pattern matches, never whether PCRE compiles it,
so a rewrite PCRE would refuse, as `(?<=abc|abde)` factorized into
`(?<=ab(?:c|de))` for PHP 8.2, whose PCRE2 refuses a lookbehind branch of two
lengths, is withdrawn whatever the options say. A DEFINE group keeps its
quantifier as written, and a run of the same item is counted up to 65535, the
largest count PCRE takes.

Read from an array, an unknown key or a value of the wrong type throws `InvalidRegexOptionException`. The 1.x names
`autoPossessify` and `allowAlternationFactorization` were renamed `possessive` and `factorize`:
the old names meet the same unknown-option error as any typo.

Usage
-----

```php
use PHPRegex\Optimizer\Optimizer;

$optimizer = new Optimizer();

$result = $optimizer->optimize('/[0-9][0-9][0-9][0-9]/');

echo $result->optimized, PHP_EOL;   // /\d{4}/
echo $result->changes[0], PHP_EOL;  // Wrote [0-9] as \d.
// The kind of the first change, a RewriteKind
echo $result->kinds[0]->value, PHP_EOL;  // digits
// The automata checked the rewrite
var_dump($result->proven);               // bool(true)
```

Each rewrite is opt-out: turn off the ones you do not want, keep the rest.

```php
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;

$optimizer = new Optimizer();
$result = $optimizer->optimize('/[abc][0-9]/', new OptimizerOptions(digits: false));

echo $result->optimized, PHP_EOL; // /[a-c][0-9]/
```

The two off-by-default rewrites, turned on:

```php
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;

$optimizer = new Optimizer();
$options = new OptimizerOptions(possessive: true, factorize: true);

echo $optimizer->optimize('/[0-9]+;/', $options)->optimized, PHP_EOL;  // /\d++;/
echo $optimizer->optimize('/abc|abd/', $options)->optimized, PHP_EOL;  // /ab(?:c|d)/
```

The instance keeps the solver its automata checks ask: keep one instance for
a batch of patterns rather than building one per call. The check of a
rewrite builds no DFA to keep between calls, so the constructor takes the
parser alone, and that one is optional: without it the optimizer reads with
`RegexParser::create()`. Pass the parser your code already reads with, as
`new Optimizer($parser)`, to optimize for its target, cache and limits.

To take the rewrite unproven, faster:

```php
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;

$optimizer = new Optimizer();
$result = $optimizer->optimize('/[0-9][0-9][0-9][0-9]/', new OptimizerOptions(verifyWithAutomata: false));

echo $result->optimized, PHP_EOL; // /\d{4}/
```

The optimizer drops on its own the `s` no dot reads, the `m` no `^` or `$`
reads and, under `simplify`, the `i` no letter reads. The flags it cannot judge
alone, an `x`, a `D` or an `i` beside a letter the linter's useless-flag rules
call useless, go when the caller names them, third:

```php
use PHPRegex\Optimizer\Optimizer;

echo (new Optimizer())->optimize('/^<svg[\s>]/iD', null, 'D')->optimized, PHP_EOL; // /^<svg[\s>]/i
```

The `Modernizer` visitor rewrites old syntax on the AST; render its result with
the parser's printer:

```php
use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;

$parser = RegexParser::create();
$modernized = $parser->parse('/a\-(?:[0-9])/')->accept(new Modernizer());

echo $modernized->accept(PatternPrinter::asWritten()), PHP_EOL; // /a-\d/
```

`[\t\n\x0B\f\r ]` becomes `\s` only when the Modernizer is given a target whose
locale is `C` or `POSIX`, `new Modernizer($parser->target())`: without `u`, most other
locales give `\s` the no-break space, byte `0xA0`, which the class does not hold. The
release of the target counts as well: before PCRE2 10.44, or without a target, the
Modernizer keeps the shapes the JIT of 10.35 to 10.42 reads otherwise than its
interpreter, such as an atomic group with a repeated character in it, `/(?>(?:b)*+..+|)b/`,
and from 10.34 to 10.39, or without a target, the group of `/(?:[aA]){2}/`. It also keeps
a pattern whose modern form the JIT of the target may misread, such as
`/(?:19|1)(?:\d)+99/` for a target up to 10.42 or without one, unless the two are one
pattern spelled two ways, as `(?P<n>19|1)` and `(?<n>19|1)`.

Documentation
-------------

* [API reference](https://php-regex.com/reference/api/) — `optimize()` in full: its options, read from a value or a configuration array, and `OptimizationResult`
* [Correctness contracts](https://php-regex.com/reference/correctness-contracts/) — what the optimizer guarantees, and when it declines a rewrite
* [Backward compatibility promise](https://php-regex.com/reference/backward-compatibility/) — the public surface of this package and what stays stable within 2.x
* [Feature support matrix](https://php-regex.com/reference/feature-support-matrix/) — which constructs each analyzer, the optimizer included, handles

Resources
---------

* [Upgrading from 1.x](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md) — moving from `yoeunes/regex-parser` 1.3 to 2.0, every change that needs one on your side
* The batteries-included facade: [regex-toolkit](https://github.com/php-regex/php-regex/tree/2.x/src/Toolkit)
* The equivalence engine: [regex-automata](https://github.com/php-regex/php-regex/tree/2.x/src/Automata)
* [Documentation](https://php-regex.com/docs/)
* [Changelog](CHANGELOG.md)
* [Report issues](https://github.com/php-regex/php-regex/issues) and [send pull requests](https://github.com/php-regex/php-regex/pulls) in the
  [main PHPRegex repository](https://github.com/php-regex/php-regex)

Sponsors
---------

[![Sponsor](https://img.shields.io/badge/Sponsor-%E2%9D%A4-db61a2?logo=github)](https://github.com/sponsors/yoeunes)

This package belongs to the **Core engine** spot, which one company backs for a whole release. The spot is open
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-optimizer` that Composer installs — and on its documentation pages.
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-core).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).

License
-------

MIT. See [LICENSE](https://github.com/php-regex/php-regex/blob/2.x/LICENSE).
