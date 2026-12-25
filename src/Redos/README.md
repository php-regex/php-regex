<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=3">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=4">
        <img src="art/banner.png?v=4" alt="PHPRegex ReDoS" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-redos"><img src="https://img.shields.io/packagist/dt/php-regex/regex-redos.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-redos"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-redos.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex Redos
==============

Proves a pattern safe from catastrophic backtracking (ReDoS), or hands you the input that triggers it — and can replay that input on the engine.

Requires PHP 8.1+. MIT licensed.

Documentation: [php-regex.com](https://php-regex.com) — the [ReDoS guide](https://php-regex.com/guides/redos/) walks from risky shape to mitigation.

Features
--------

* One verdict per pattern, read straight from the AST: `safe`, `low`, `medium`, `high` or `critical` — or `unknown`, with the error, when the analysis itself fails.
* A backtracking model proves the cost of one match attempt — linear, polynomial (with its degree) or exponential — and the verdict says who decided: `proven`, `heuristic`, `budget_exceeded` or `not_analyzed`.
* Every proven vulnerable verdict carries a witness: the prefix, pump and suffix of the input family that drives the worst case, and the call of `preg_match()` that pays it, `RedosWitness::$call` (`WitnessCall::WithoutMatches` when only the call without `$matches` does). A witness through a lookaround is checked on the engine first; a witness without the code unit PCRE2 requires shows its cost past PCRE2's cap on that search (5,000 code units anchored, 5,000,000 unanchored, 500,001 under the JIT), and says from which n: `"<" . "-" x n, n >= 4999999 (500000 under the JIT)` for `/<[\w-]+[^>]*>/`, `RedosWitness::$minRepetitions` and `$minRepetitionsUnderJit`, asked of the running PHP at that n and at one less. Where there is none, `null`, `$noRepetitions` and `$noRepetitionsUnderJit` say why: PHP's default limits stop the attack before it costs, it is not known, or that engine was not asked.
* When one attempt is proven linear, the cost of the search that retries it is looked for too: `RedosSearchCost` holds the prefix, the run and the breaker on which an unanchored search is quadratic in PCRE2's interpreter, where `pcre.backtrack_limit`, counted per attempt, trips only when one attempt exceeds it. When that search has no witness, `RedosAnalysis::$everyMatchSearchCost` holds the one of `preg_match_all()`, `preg_replace()`, `preg_split()` and the other functions that look for every match: after an empty match PHP retries the same offset, in PCRE2's interpreter whatever `pcre.jit`, and `/(?:a+\d)?/` costs them n² on a run of `a` where `preg_match()` stops at once; so does `/a*b|a/`, whose attempt reads the run before each short match. `RedosSearchCost::$cause`, a `SearchCostCause`, says which: `UnanchoredSearch`, `EmptyMatchRetry` or `ShortMatch`.
* Confirmation adds runtime evidence: the witness replayed pump by pump, or growing inputs — without the JIT, but a pattern holding `(*SKIP:NAME)`, which is replayed under it, under the limits you set, with the failing evidence named.
* Outside the model, structural heuristics decide and say so: confidence level, false-positive risk, one `Finding` per risk with its message and suggested rewrite.
* The verdict serializes to JSON with the PCRE2 release and the analysis version; `Hotspot` objects pin each risk to byte offsets, for `Heatmap` to paint.

Installation
------------

```bash
composer require php-regex/regex-redos
```

`php-regex/regex-parser` is pulled in automatically, at the same version. To
scan a whole code base instead of one pattern at a time, use the
[linter](https://github.com/php-regex/php-regex/tree/2.x/src/Linter).

Configuration
-------------

`new RedosAnalyzer()` takes named arguments: `ignoredPatterns` (`array<string>`,
patterns skipped by their body, whatever their delimiters and modifiers:
listing `/(a+)+b/` skips `/(a+)+b/i` too; an entry written with modifiers
names that pattern only, the same body under the same modifiers in any order
and between any delimiters: `/(a+)+b/i` skips `#(a+)+b#i`, not `/(a+)+b/` or
`/(a+)+b/is`), `confirmationRunner` (what replays a heuristic verdict in
confirmed mode) and `options` (a `RedosOptions`, the options of every call
that names none).

`RedosOptions` says how a pattern is analysed, in one object: its `mode`
(`RedosMode::Theoretical` by default), the `threshold` a verdict is replayed
from in confirmed mode (`RedosSeverity::High`; it filters nothing out of the
analysis), the `confirmation` limits of that replay (a `ConfirmationOptions`),
and the budget of the backtracking model, counted in states and steps, never
in time — the same pattern gets the same verdict on every machine:

| Option | Default | Role |
| --- | --- | --- |
| `maxStates` | `2000` | states the pattern's automata may hold |
| `maxSteps` | `250_000` | states created, product pairs visited, class scans and the memory they take |
| `boundedRepeatCutoff` | `16` | largest bounded-repeat maximum unrolled; past it, `{m,n}` is analyzed as `{m,}` |

`ConfirmationOptions` drives the runtime probe:

| Option | Default | Role |
| --- | --- | --- |
| `minInputLength`, `maxInputLength`, `steps` | `16`, `128`, `3` | subject lengths probed, doubling up to the maximum |
| `iterations`, `timeoutMs` | `3`, `50.0` | runs per length, and the average duration that stops one |
| `backtrackLimit`, `recursionLimit` | `100_000`, `10_000` | engine limits during the probe; the recursion limit is 100,000 at most, and less for a pattern with many captures, 4,306 for 200, so that its frames take no more memory |
| `previewLength` | `64` | subject bytes kept per sample; `0` keeps none |

A value below its floor, as `steps: 0` or a `maxInputLength` below
`minInputLength`, throws `InvalidRegexOptionException` naming the option.

`analyze()` takes a `RedosOptions` of its own, which replaces the analyzer's
for that call. `RedosMode::Off` skips the analysis, `RedosMode::Theoretical`
reads the AST, and runs the pattern only to count what a witness costs before
it publishes one; `RedosMode::Confirmed` runs the confirmation for you.

Usage
-----

The first verdict:

```php
use PHPRegex\Redos\RedosAnalyzer;

$analysis = (new RedosAnalyzer())->analyze('/(\w+\s?)+$/');

echo $analysis->severity->value, "\n";   // critical
echo $analysis->complexity->value, "\n"; // exponential
echo $analysis->proof->value, "\n";      // proven
```

Proven safe, and polynomial with its degree:

```php
use PHPRegex\Redos\RedosAnalyzer;

$analyzer = new RedosAnalyzer();

var_dump($analyzer->analyze('/^\d{4}-\d{2}-\d{2}$/')->isProvenSafe()); // bool(true)

$adjacent = $analyzer->analyze('/\w+\w+!/');
echo $adjacent->severity->value, ' ', $adjacent->complexity->value, ' ', $adjacent->degree, "\n";
// medium polynomial 2
```

The witness — the input family that drives the worst case — and the headline every consumer prints:

```php
use PHPRegex\Redos\RedosAnalyzer;

$vuln = (new RedosAnalyzer())->analyze('/(a+)+b/');

echo $vuln->headline(), "\n";        // Exponential backtracking (proven)
echo $vuln->witness->render(), "\n"; // "a" x n . "!b"
echo $vuln->witness->build(3), "\n"; // aaa!b
```

Confirmed mode replays an exponential witness on the running engine; it tries several candidate suffixes and publishes the one that made `preg_match()` exhaust the backtrack limit:

```php
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;

$replayed = (new RedosAnalyzer())->analyze('/(a+)+b/', new RedosOptions(RedosMode::Confirmed));

echo $replayed->witness->render(), "\n";         // "a" x n . "!b"
var_dump($replayed->replayed);                   // bool(true)
echo $replayed->confidence->value, "\n"; // high
```

What the model analysed differently from the pattern, and the budget it ran under:

```php
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosOptions;

$bounded = (new RedosAnalyzer())->analyze('/(a{1,20})+$/');
echo $bounded->abstractions[0], "\n"; // {1,20} at offset 1 analysed as {1,}

$small = new RedosAnalyzer(options: new RedosOptions(maxStates: 100, maxSteps: 5_000));
echo $small->analyze('/^(?:\d{1,16}|[a-f]{1,16})+$/')->proof->value, "\n"; // budget_exceeded
```

The confirm step, with your own limits on the probe:

```php
use PHPRegex\Redos\ConfirmationOptions;
use PHPRegex\Redos\ConfirmationRunner;
use PHPRegex\Redos\RedosAnalyzer;

$analysis = (new RedosAnalyzer())->analyze('/(\w+\s?)+$/');

$confirmation = (new ConfirmationRunner())->confirm(
    '/(\w+\s?)+$/',
    $analysis,
    new ConfirmationOptions(backtrackLimit: 50_000),
);

var_dump($confirmation->confirmed); // bool(true)
echo $confirmation->evidence, "\n"; // backtrack_limit
```

The runner runs the pattern under the process's `LC_CTYPE`, where
`RedosAnalyzer` runs it under its target's locale:
`new ConfirmationRunner(locale: 'fr_FR.ISO8859-1')` runs it under that one,
and refuses a locale the machine cannot set.

Where `ini_set()` is disabled, or refuses one of those limits (fixed by
`php_admin_value`), the engine cannot set them: nothing is
run, `$confirmation->wasSkipped()` is true and its evidence is
`Confirmation::LIMITS_UNAVAILABLE`.

Documentation
-------------

* [Quick start](https://php-regex.com/quick-start/) — where the ReDoS check sits in the opening tour
* [ReDoS guide](https://php-regex.com/guides/redos/) — the attack in plain PHP, the verdict, confirmed mode and the fixes
* [ReDoS analysis reference](https://php-regex.com/reference/redos-analysis/) — what a verdict guarantees and its limits, every field of the result
* [ReDoS deep dive](https://php-regex.com/concepts/redos/) — how backtracking explodes, shape by shape, and how the model finds it
* [API reference](https://php-regex.com/reference/api/) — the analyzer's options and the aggregate analysis report
* [Backward compatibility](https://php-regex.com/reference/backward-compatibility/) — what stays stable across releases

Resources
---------

* [Upgrading from 1.x](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md) — moving from `yoeunes/regex-parser` 1.3 to 2.0, every change that needs one on your side
* [Documentation](https://php-regex.com/docs/)
* [All PHPRegex packages](https://github.com/php-regex/php-regex/blob/2.x/README.md) — one repo, one version number
* [Changelog](CHANGELOG.md)
* [Report issues](https://github.com/php-regex/php-regex/issues) and [send pull requests](https://github.com/php-regex/php-regex/pulls)
  in the [main PHPRegex repository](https://github.com/php-regex/php-regex)

Sponsors
---------

[![Sponsor](https://img.shields.io/badge/Sponsor-%E2%9D%A4-db61a2?logo=github)](https://github.com/sponsors/yoeunes)

This package belongs to the **Linter & ReDoS** spot, which one company backs for a whole release. The spot is open
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-redos` that Composer installs — and on its documentation pages.
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-linter-redos).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).

License
-------

MIT. See [LICENSE](https://github.com/php-regex/php-regex/blob/2.x/LICENSE).
