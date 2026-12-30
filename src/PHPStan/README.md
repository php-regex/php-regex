<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=3">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=3">
        <img src="art/banner.png?v=3" alt="PHPRegex PHPStan" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-phpstan"><img src="https://img.shields.io/packagist/dt/php-regex/regex-phpstan.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-phpstan"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-phpstan.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex PHPStan
================

PHPStan extension that reports the regex patterns your target PHP refuses, and, opt-in, lint, ReDoS and optimization findings.

Requires PHP 8.1+ and PHPStan 2.x. MIT licensed.

Documentation: [php-regex.com](https://php-regex.com) — the [PHPStan guide](https://php-regex.com/guides/phpstan/) is where the extension is documented in depth.

Features
--------

* Reports the patterns your target PHP refuses while the engine running PHPStan compiles them; what that engine refuses stays with PHPStan core, never reported twice.
* Reads the eight `preg_*` functions, patterns held in constants and constant expressions, each pattern of an array given to `preg_replace()`, `preg_replace_callback()` or `preg_filter()`, and the keys of the map given to `preg_replace_callback_array()`, written in the call or held in a variable or a constant.
* Reads the namespaced drop-ins of those functions (`Safe\preg_match()`), and the static methods of the libraries `regex lint` reads, every one by default: composer/pcre (`Preg::match()`, `Regex::isMatch()`…), nette/utils (its `utf8: true` appending `u` to the pattern judged), spatie/regex, Laravel's `Str`, webmozart/assert, beberlei/assert, and PHPUnit's assertions called on `PHPUnit\Framework\Assert`. Calls on `$this`, `new` and attributes are read by `regex lint` only.
* Reads the constant pattern passed to a parameter marked `#[PHPRegex\Parser\Attribute\RegexPattern]` or PhpStorm's `#[Language('RegExp')]`, in calls to functions, static and instance methods and constructors: a pattern the running PHP refuses is reported there under PHPStan's `regexp.pattern`, as PHPStan core reads only `preg_*` calls, and every other check applies as to a `preg_*` pattern. PHPStan offers parameter attributes from 2.1.31 at least; on an older 2.x release that lacks them, no parameter is read.
* Reports, always, a constant replacement of `preg_replace()` or `preg_filter()` that refers to a group the pattern does not have (`$2`, `${2}`, `\2`, and `$10`, which PHP reads as group 10, never group 1 then `0`), or that writes the name of a group of the pattern (`${name}` or `$name`, which PHP never substitutes). The replacement is read after PHP's string escapes, an array of patterns paired with the replacement of the same position. When both the pattern and the replacement may take several values, which may vary together (a ternary on one condition, two maps read with one key), a reference is reported only if no possible pattern defines its group.
* Opt-in lint: 51 of the 61 lint rules of [php-regex/regex-linter](https://github.com/php-regex/php-regex/tree/2.x/src/Linter), each finding carrying its rule identifier and a tip: those the linter runs by default, less `regex.lint.test.alwaysTrue`, about a call read as a yes or a no: `regex lint` and the language server report it. `regex.lint.quote.missingDelimiter` is none of the 61: it is about a `preg_quote()` call and no pattern. `regex lint` reports it, this extension does not.
* Opt-in ReDoS analysis, theoretical only — the attack is never replayed inside PHPStan, the engine only checks a short witness — with four severity thresholds: a proven exponential or polynomial verdict, or a heuristic one, with the attack input in the tip, and, under `regex.lint.redos.search`, the quadratic cost of an unanchored search whose every attempt is linear. A call whose subject PHPStan knows to be constant is not reported: no input can reach it.
* Opt-in optimization suggestions behind a minimum-savings setting; every rewrite is proven equivalent by the automata solver before it is reported.
* With optimizations on, a `preg_match($pattern, $subject)` a string function answers alike is reported with the function: `/^https:/` is `str_starts_with($subject, 'https:')`, `/^(?:GET|POST)\z/` an `in_array()`. Each is proven by the automata; `/^foo$/` is no `===`, as `$` also takes `"foo\n"`. A subject that may be an int is left alone, as `preg_match()` reads `1` as `"1"` where `in_array()` and `===` do not, and the `str_*()` functions are named only for PHP 8.0 and later.
* Stable identifiers for `ignoreErrors` and baselines: `regex.invalidForTarget`, `regexp.pattern` (a marked parameter), `regex.replacement.undefinedGroup`, `regex.lint.redos`, `regex.lint.redos.search`, `regex.optimization`, `regex.trivialMatch`, `regex.lint.<rule>`, `regex.lint.complexity`, and `regex.target.invalid` and `regex.target.empty` for a `@regex-target` marker that cannot be read or keeps no version.
* The `phpRegex` parameter is validated by a Neon schema before analysis starts; a version or threshold that names no real value stops the run there.

The shape of `$matches`
-----------------------

The extension reports patterns; it does not widen the array PHPStan core
types into `$matches`, and no extension can. The shape of `preg_match()`'s
third argument is written by PHPStan's own pipeline — today it reads its
patterns through the PCRE grammar it vendors — and a third-party extension
cannot replace it: a `FunctionParameterOutTypeExtension` registered for
`preg_match()` at any tag priority loses to the built-in one, without even
a union showing through. The same extension, registered for a function
PHPStan types nothing about, writes its array whole — the mechanism works,
the ground is reserved.

What PHPRegex reads instead is the analysis: its [Psalm
plugin](https://github.com/php-regex/php-regex/tree/2.x/src/Psalm) builds
the full `$matches` type from its capture shape — sealed array shapes,
honouring `PREG_OFFSET_CAPTURE` and `PREG_UNMATCHED_AS_NULL` — because
Psalm's plugin ground is open to it. On PHPStan, the same capture shape
feeds PHPStan's own pipeline through the [phpstan-src
fork](https://github.com/php-regex/phpstan-src/pull/1), which swaps the
vendored grammar for PHPRegex whole: every `$matches` shape comes from the
capture shape analysis, sharper at every line PHPStan's grammar misread.

Installation
------------

```bash
composer require --dev php-regex/regex-phpstan
```

With [phpstan/extension-installer](https://github.com/phpstan/extension-installer) this is
everything: the extension registers itself.

Without it, include the extension in your `phpstan.neon`:

```neon
includes:
    - vendor/php-regex/regex-phpstan/extension.neon
```

`rules.neon` turns the lint rules and the ReDoS analysis on — optimizations
and the complexity check stay off, enable them with your own parameters:

```neon
includes:
    - vendor/php-regex/regex-phpstan/extension.neon
    - vendor/php-regex/regex-phpstan/rules.neon
```

Configuration
-------------

Everything lives under the `phpRegex` parameter; suppress findings by identifier
in `ignoreErrors`, as with any PHPStan rule. The defaults as shipped:

| Option | Default | Meaning |
| --- | --- | --- |
| `phpVersion` | `null` | PHP the patterns are judged for: `null` for PHPStan's `phpVersion` (a `{min, max}` range there is validated at each later PHP up to `max` where a rule changes), `'runtime'` for the PHP running the analysis, `'8.2'` or `80200` for a release |
| `pcreVersion` | `null` | PCRE2 release the patterns are judged for, `'10.42'`, used as is; `null` for the one `composer.json` pins in `config.platform.lib-pcre`, else the PCRE2 running PHPStan when the PHP judged is its minor version, else the one the PHP version bundles |
| `locale` | `null` | `LC_CTYPE` locale the patterns run under, `'tr_TR.UTF-8'`; `null` for the one of the PHP running PHPStan. Its character tables decide the size of a few classes |
| `extraction.interop` | `null` | Libraries whose static methods carry a pattern, as `extraction.interop` of `regex lint`: `composer-pcre`, `nette-utils`, `spatie-regex`, `illuminate-support`, `phpunit`, `webmozart-assert`, `beberlei-assert`, `symfony-validator`; `null` for every preset, a list for exactly those, `[]` for the native functions only; an unknown name stops PHPStan as it loads the configuration |
| `checks.lint.enabled` | `false` | lint rules |
| `checks.redos.enabled` | `false` | ReDoS analysis |
| `checks.redos.threshold` | `high` | lowest severity reported: `low`, `medium`, `high` or `critical` |
| `checks.optimizations.enabled` | `false` | optimization suggestions |
| `checks.optimizations.minSavings` | `1` | characters saved before a suggestion is reported |
| `checks.optimizations.options` | as shipped | which rewrites the optimizer may apply: `digits`, `ranges`, `canonicalizeCharClasses`, `verifyWithAutomata` and `simplify` on, `possessive` and `factorize` off, `minQuantifierCount` at `4` |
| `checks.complexity.enabled` | `false` | `regex.lint.complexity`, for a pattern whose complexity score reaches the threshold |
| `checks.complexity.threshold` | `50` | the complexity score from which a pattern is reported, at least `1` |

The rules are silent for a pattern the PCRE2 running PHPStan refuses to
compile: PHPStan core's own `regexp.pattern` rule reports those, for the
engine it runs on. What that engine does compile, the rules judge for the
target the options above name; `pcreVersion` judges it for any PCRE2 release,
not only the one the PHP version bundles.

A PHP version does not decide the PCRE2 a build links, so each version
judged gets its PCRE2 in this order:

1. the release `pcreVersion` names, else the one `composer.json` pins in
   `config.platform.lib-pcre` (`"10.42"`, or `"10.42.0"` as Composer spells
   it), used as is, older or newer than the one that PHP bundles;
2. the PCRE2 running PHPStan, when the version judged is the running PHP's
   minor version: PHP 8.4.0 is judged with the PCRE2 of the PHP 8.4.27
   running the analysis;
3. the PCRE2 that PHP's sources bundle: 10.40 for 8.2, 10.42 for 8.3, 10.44
   for 8.4 and 8.5.

The order holds for the target, each later PHP of a `phpVersion` range, and
each version a guard or a `@regex-target` marker keeps. A
`config.platform.lib-pcre` that names no PCRE2 release stops PHPStan as it
starts.

Usage
-----

The default check needs no configuration beyond the include — run
`vendor/bin/phpstan analyse`; the target is PHPStan's `phpVersion`, here PHP 8.2:

```php
// (*scs:...) arrived in PCRE2 10.45; PHP 8.2 bundles 10.40.
preg_match('/(a)(*scs:(1)a)/', $value);
```

```
Regex pattern is invalid for PHP 8.2 with PCRE2 10.40: Invalid or unsupported PCRE verb: "scs".
🪪 regex.invalidForTarget
```

Under a `phpVersion` range, a call PHPStan knows runs on some versions only,
inside `if (PHP_VERSION_ID >= 80400)` say, is judged for those versions
alone: the guard narrows the versions judged, it never silences the call. A
`// @regex-target php>=8.4` marker does the same where no guard says it, and
a marker that keeps no version, or cannot be read, is reported as
`regex.target.empty` or `regex.target.invalid`.

A replacement that refers to a missing group is reported with no configuration
either:

```php
preg_replace('/(a)/', '[$10]', $value); // "[]": there is no group 10
```

```
Replacement reference $10 names group 10, but /(a)/ has 1 capturing group: preg_replace() substitutes an empty string.
🪪 regex.replacement.undefinedGroup
💡 Two digits are read after "$": write ${1}0 for group 1 followed by "0".
```

With `rules.neon`, lint and ReDoS findings appear:

```php
preg_match('/no_dot/s', $value);   // flag 's' with no dot to match
preg_match('/(a+)+$/', $value);    // nested unbounded quantifiers
```

```
Flag 's' is useless: the pattern contains no unescaped dot outside a character class.
🪪 regex.lint.flag.useless.s
Nested quantifiers in capturing group 1 "(a+)" can cause catastrophic backtracking.
🪪 regex.lint.quantifier.nested
💡 Consider atomic groups (?>...) or possessive quantifiers — verify the rewrite still matches everything you need.
Quantified capturing group 1 "(a+)" with "+": only the last iteration's capture is retained.
🪪 regex.lint.group.quantifiedCapture
Exponential backtracking (ReDoS): /(a+)+$/
🪪 regex.lint.redos
💡 Severity: critical, exponential (proven).
💡 Attack: "a" x n . "!"
```

A ReDoS message is `Exponential backtracking (ReDoS)`, `Polynomial backtracking (ReDoS)` or `Potential backtracking (ReDoS)`, then the pattern as the console shows it (escaped, on one line, cut after 50 characters); the text of each stays the same for all of 2.x, and the severity, how the verdict was reached and the attack (`str_repeat("a", $n) . "!"`) are in the tip. When the analysis improves, an error may appear, disappear or change class: regenerate the baseline after such an upgrade, and once after moving from 1.x.

Every lint issue is a PHPStan error, whatever the rule's severity: an issue the `regex lint` console prints as `INFO`, such as `regex.lint.group.quantifiedCapture` on an unnamed group, is reported too, under its own identifier, so you can ignore it by identifier. The rules the linter leaves off by default, such as `regex.lint.unicode.shorthandWithoutU` or the style rule `regex.lint.charclass.single`, do not run here. A lint message quotes the piece of the pattern it is about, `Quantifier in "b{1}" is redundant; it matches exactly once.` for the second `{1}` of `/a{1}b{1}/`, and its offset is in the tip, `At offset 4 of the pattern.`, where a baseline does not hold it: an edit early in a pattern leaves the entries of the findings after it as they are, save one that names a group by where it starts, a group whose number or name another group shares under `(?|...)` or `(?J)`. Lint messages and the set of reported issues moved in 2.0.0: after upgrading, regenerate the baseline once with `vendor/bin/phpstan analyse --generate-baseline`.

Optimizations, once enabled, suggest the shorter equivalent as a tip:

```php
preg_match('/[0-9]+/', $value);
```

```
Regex pattern can be optimized: "/[0-9]+/"
🪪 regex.optimization
💡 Consider using: /\d+/
```

Documentation
-------------

* [PHPStan guide](https://php-regex.com/guides/phpstan/) — the target model, each check, every identifier
* [Diagnostics](https://php-regex.com/reference/diagnostics/) — how findings are reported and how to read them
* [ReDoS guide](https://php-regex.com/guides/redos/) — risky shapes, severities, mitigations
* [Quick start](https://php-regex.com/quick-start/) — the PHPRegex packages in five commands

This package is part of [PHPRegex](https://github.com/php-regex/php-regex), released
with its siblings under one version number. Read
[the backward compatibility promise](https://php-regex.com/reference/backward-compatibility/).

Resources
---------

* [Upgrading from 1.x](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md) — moving from `yoeunes/regex-parser` 1.3 to 2.0, every change that needs one on your side
* [Documentation](https://php-regex.com/docs/)
* The linter behind the opt-in checks: [regex-linter](https://github.com/php-regex/php-regex/tree/2.x/src/Linter)
* [Changelog](CHANGELOG.md)
* [Report issues](https://github.com/php-regex/php-regex/issues) and
  [send pull requests](https://github.com/php-regex/php-regex/pulls)
  in the [main PHPRegex repository](https://github.com/php-regex/php-regex)

Sponsors
---------

[![Sponsor](https://img.shields.io/badge/Sponsor-%E2%9D%A4-db61a2?logo=github)](https://github.com/sponsors/yoeunes)

This package belongs to the **PHPStan integration** spot, which one company backs for a whole release. The spot is open
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-phpstan` that Composer installs — and on [its guide](https://php-regex.com/guides/phpstan/).
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-phpstan).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).

License
-------

MIT. See [LICENSE](https://github.com/php-regex/php-regex/blob/2.x/LICENSE).
