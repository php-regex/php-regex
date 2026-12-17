<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=3">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=3">
        <img src="art/banner.png?v=3" alt="PHPRegex Toolkit" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-toolkit"><img src="https://img.shields.io/packagist/dt/php-regex/regex-toolkit.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-toolkit"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-toolkit.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex Toolkit
================

One entry point to every PHPRegex analysis library: parse, validate, explain, check ReDoS, optimize, generate, transpile and lint.

Requires PHP 8.1+. MIT licensed.

Documentation: [php-regex.com](https://php-regex.com) — the [quick start](https://php-regex.com/quick-start/) opens with the facade at work.

Features
--------

* One facade, `Regex::create()`, over the eight analysis packages it installs: parser, explain, generator, automata, linter, optimizer, redos, transpiler.
* Parse strictly (errors throw) or tolerantly (errors come back in the result), with byte-offset tokens; validation reports the error offset, a caret snippet and a hint.
* Explain a pattern in plain English, as text or HTML; highlight it for console or HTML output.
* Check for ReDoS: a verdict proven on a model of PCRE's backtracking, with the attack input when the pattern is vulnerable; theoretical by default, or replayed on the running PCRE.
* Optimize with rewrites proven equivalent to the original, generate a sample PCRE2's interpreter has verified to match, transpile to JavaScript, Python, Go or Rust.

Installation
------------

```bash
composer require php-regex/regex-toolkit
```

The eight libraries behind the facade come with it; nothing else to install. To drive the same analyses from the terminal, add `php-regex/regex-cli`. Upgrading from `yoeunes/regex-parser` 1.3? The `RegexSetList::UPGRADE_2_0` Rector set of `php-regex/regex-rector` moves your code to the 2.0 names; the [upgrade guide](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md) shows how to run it.

Configuration
-------------

`Regex::create()` reads an options array. Every key is validated; an unknown key throws.

| Option | Default | What it does |
| --- | --- | --- |
| `max_pattern_length` | `100000` | Longest pattern accepted, in bytes |
| `max_lookbehind_length` | `255` | Longest variable-length lookbehind; a fixed-length one is only limited by PCRE's 65535 |
| `max_nesting_depth` | `512` | How deep the parser may nest groups before it stops; PCRE refuses parentheses nested past 250 |
| `cache` | `ArrayCache` | `null` disables caching, a string names a directory for a `FilesystemCache` (it survives restarts), a `CacheInterface` is used as is |
| `redos_ignored_patterns` | `[]` | Patterns the ReDoS analysis skips |
| `runtime_pcre_validation` | `false` | Compile each pattern with the running PCRE to validate it; only when the running engine is the target (`php_version` unset or `"runtime"`, no other `pcre_version`), otherwise `create()` throws |
| `php_version`, `pcre_version` | running releases | The PHP (`"8.3"`, `80300`, `"runtime"`) and PCRE2 (`"10.44"`) the patterns are judged for |
| `locale` | the running PHP's | The `LC_CTYPE` locale (`"tr_TR.UTF-8"`) the patterns run under; one the machine cannot set is refused |

Usage
-----

Parse a pattern, then read it as an AST or as an English sentence:

```php
use PHPRegex\Toolkit\Regex;

$regex = Regex::create();
$ast = $regex->parse('/\d{3}-\d{4}/'); // RegexNode AST
echo $regex->explain('/\d{3}-\d{4}/'), "\n";
```
```
Regex matches
  Character Type: A digit [0-9], exactly 3 times
  '-'
  Character Type: A digit [0-9], exactly 4 times
```

Validate a pattern before it reaches `preg_match()` — the failing branch says where and why:

```php
$result = $regex->validate('/(?<year>\d{4})-(\k<month>/');
echo $result->error, "\n";
echo $result->caretSnippet, "\n";
```
```
Expected ) at end of input (found eof).
Line 1: (?<year>\d{4})-(\k<month>
                                 ^
```

Check a pattern for ReDoS, theoretically by default, or with the attack replayed on the running PCRE:

```php
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;

$analysis = $regex->redos('/(a+)+$/', new RedosOptions(RedosMode::Confirmed));
echo $analysis->severity->value, "\n";
echo $analysis->headline(), "\n";
echo $analysis->witness->render(), "\n";
echo $analysis->isConfirmed() ? "confirmed\n" : "theoretical\n";
```
```
critical
Exponential backtracking (proven)
"a" x n . "!"
confirmed
```

Rewrite, sample and port a pattern:

```php
echo $regex->optimize('/[0-90-9a-fA-F]+/')->optimized, "\n";
echo $regex->generate('/[a-z]+@[a-z]+\.[a-z]{2,}/'), "\n"; // random sample, one possible output
echo $regex->transpile('/^\d{4}-\d{2}-\d{2}$/', 'javascript')->constructor, "\n";
```
```
/[0-9A-Fa-f]+/
rcu@d.rx            # one possible output (random)
new RegExp("^\\d{4}-\\d{2}-\\d{2}(?=\\n?$)", "")
```

Or run every check at once — `analyze()` validates, lints, and reports ReDoS and optimizations in one report:

```php
$report = $regex->analyze('/(a+)+b/');
foreach ($report->violations as $issue) {
    echo $issue->id, ': ', $issue->message, "\n";
}
```
```
regex.lint.quantifier.nested: Nested quantifiers in capturing group 1 "(a+)" can cause catastrophic backtracking.
regex.lint.group.quantifiedCapture: Quantified capturing group 1 "(a+)" with "+": only the last iteration's capture is retained.
```

Documentation
-------------

* [Quick start](https://php-regex.com/quick-start/) — from installation to a first analysis, PHP API and CLI
* [API reference](https://php-regex.com/reference/api/) — every public class and method
* [ReDoS guide](https://php-regex.com/guides/redos/) — risky shapes, detection modes and mitigations
* [Backward compatibility](https://php-regex.com/reference/backward-compatibility/) — the promise every sibling ships under, one version number for all

Resources
---------

* [Upgrading from 1.x](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md) — moving from `yoeunes/regex-parser` 1.3 to 2.0, every change that needs one on your side
* [Documentation](https://php-regex.com/docs/)
* [Changelog](CHANGELOG.md)
* [Bridges and tools](https://github.com/php-regex/php-regex/blob/2.x/README.md#getting-started) — Laravel, Symfony, CLI, PHPStan and LSP
* [Report issues](https://github.com/php-regex/php-regex/issues) and [send pull requests](https://github.com/php-regex/php-regex/pulls) in the [main PHPRegex repository](https://github.com/php-regex/php-regex)

Sponsors
---------

[![Sponsor](https://img.shields.io/badge/Sponsor-%E2%9D%A4-db61a2?logo=github)](https://github.com/sponsors/yoeunes)

This package belongs to the **Core engine** spot, which one company backs for a whole release. The spot is open
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-toolkit` that Composer installs — and on its documentation pages.
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-core).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).

License
-------

MIT. See [LICENSE](https://github.com/php-regex/php-regex/blob/2.x/LICENSE).
