<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=3">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=3">
        <img src="art/banner.png?v=3" alt="PHPRegex Automata" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-automata"><img src="https://img.shields.io/packagist/dt/php-regex/regex-automata.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-automata"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-automata.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex Automata
=================

Compiles the regular subset of PCRE to automata to compare languages: equivalence, intersection, subset and example strings.

Documentation: [php-regex.com](https://php-regex.com) — the [logic solver reference](https://php-regex.com/reference/logic-solver/) explains what the solver answers, and what it refuses.

Features
--------

- Equivalence, intersection and subset checks, each answered with the shortest witness or counter-example string, and stamped with the PCRE2 release that answered (`pcreVersion`) and the target the patterns were read for (`target`)
- Patterns compile to DFAs: NFA construction, determinization, then Hopcroft or Moore minimization
- Two match semantics: the whole input (`MatchMode::Full`) or any substring (`MatchMode::Partial`)
- The `i`, `s` and `u` flags, character classes and ranges, dot, `^`/`$`, alternation, groups and quantifiers — and POSIX classes, Unicode properties (`\p{...}`), Perl extended classes (`(?[ ... ])`) and `\C`
- Every character set is asked from the PCRE2 that runs in your PHP, so verdicts follow the engine (bytes without `/u`, code points minus the surrogate block with it)
- Lookarounds, `(?=...)`, `(?!...)`, `(?<=...)` and `(?<!...)`, read as the regular languages they keep: a password rule `^(?=.*\d)(?=.*[a-z]).{8,}$` compares like any pattern
- `matchEquivalent()` proves that two patterns write the same `$matches`, or gives the shortest subject that tells them apart; it runs lookarounds, `\b`, atomic groups and possessive quantifiers
- Backreferences, recursion and other non-regular constructs throw a `ComplexityException` instead of a wrong answer, and a pattern PCRE2 refuses to compile throws its validation error
- NFA, DFA and transition budgets bound the work on pathological patterns
- A pluggable DFA cache (`DfaCacheInterface`) reuses compiled automata across questions
- `compile()` exposes the DFA of a single pattern

Installation
------------

```bash
composer require php-regex/regex-automata
```

PHP 8.1 or newer. `php-regex/regex-parser` is pulled in automatically.

Configuration
-------------

Every question takes an optional `SolverOptions` object as its last argument.

| Option | Values | Default |
|--------|--------|---------|
| `matchMode` | `MatchMode::Full`, `MatchMode::Partial` | `Full` |
| `maxNfaStates` | int | `5000` |
| `maxDfaStates` | int | `10000` |
| `minimizeDfa` | bool | `true` |
| `minimizationAlgorithm` | `MinimizationAlgorithm::Hopcroft`, `::Moore` | `Hopcroft` |
| `determinizationAlgorithm` | `DeterminizationAlgorithm::SubsetIndexed`, `::Subset` | `SubsetIndexed` |
| `maxTransitionsProcessed` | int, `null` to disable the guard | `1000000` |

Reaching a limit throws the same `ComplexityException` as an unsupported construct; only a limit names it, `isLimitReached()` then true and `$phase` and `$limit` naming the budget, as `$diagnostic` does. `maxDfaStates` also bounds retained state pairs per comparison search, which bounds witness length. `maxTransitionsProcessed` also bounds comparison transition probes and the threads `matchEquivalent()` steps, with the groups they carry. The solver constructor also accepts a `DfaCacheInterface` (`InMemoryDfaCache` ships with the package) to reuse compiled automata across questions; a cache does not change how the solver searches, nor what it answers.

Usage
-----

Are two patterns interchangeable? When they are not, the shortest string only one side matches tells you where they differ:

```php
use PHPRegex\Automata\LanguageSolver;

$solver = new LanguageSolver();

$result = $solver->equivalent('/a+/', '/a*a+/');
var_dump($result->isEquivalent); // bool(true)

$result = $solver->equivalent('/\w+/', '/[a-z]+/');
var_dump($result->isEquivalent);     // bool(false)
var_dump($result->leftOnlyExample);  // string(1) "0"
var_dump($result->rightOnlyExample); // NULL
```

Do two route patterns ever match the same URL?

```php
use PHPRegex\Automata\LanguageSolver;

$solver = new LanguageSolver();

$result = $solver->intersection('/user\/[a-z0-9_]+/', '/user\/[0-9]+/');

var_dump($result->isEmpty);      // bool(false)
echo $result->example, PHP_EOL;  // user/0
```

Is every string of one pattern also matched by the other?

```php
use PHPRegex\Automata\LanguageSolver;

$solver = new LanguageSolver();

var_dump($solver->subsetOf('/\d{3}/', '/\d+/')->isSubset); // bool(true)

$result = $solver->subsetOf('/\d+/', '/\d{3}/');

var_dump($result->isSubset);       // bool(false)
var_dump($result->counterExample); // string(1) "0"
```

Match semantics change what a pattern means. `/a/` alone accepts only the string `a`; searched anywhere in the input it accepts every string that contains an `a`:

```php
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;

$solver = new LanguageSolver();
$options = new SolverOptions(matchMode: MatchMode::Partial);

var_dump($solver->equivalent('/a/', '/^a$/', $options)->isEquivalent); // bool(false)
var_dump($solver->equivalent('/a/', '/^a$/')->isEquivalent);           // bool(true)
```

Outside the regular subset there is no answer to fake — the exception names the limit:

```php
use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;

$solver = new LanguageSolver();

try {
    $solver->equivalent('/(a)\1/', '/aa/');
} catch (ComplexityException $e) {
    echo $e->getMessage(), PHP_EOL; // Backreferences, subroutines, callouts and control verbs carry match state the automata solver cannot read as a pure language.
}
```

Every reason has its own message — conditionals, nested lookarounds, atomic groups, zero-width conditions, unsafe possessives, unsupported flags — listed in the [logic solver reference](https://php-regex.com/reference/logic-solver/#what-the-solver-refuses).

A pattern PCRE2 refuses to compile has no language at all: every method throws what `validate()` says of it, the parser's exception or a `SemanticErrorException` carrying the validation error:

```php
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Parser\Exception\SemanticErrorException;

$solver = new LanguageSolver();

try {
    $solver->intersection('/a{2,1}/', '/a/');
} catch (SemanticErrorException $e) {
    echo $e->getMessage(), PHP_EOL; // Invalid quantifier range "{2,1}": min > max.
}
```

Documentation
-------------

- [Logic solver reference](https://php-regex.com/reference/logic-solver/) — the concept, the route-conflict, security-audit and refactoring use cases, strategy tuning and safety limits
- [API reference](https://php-regex.com/reference/api/) — the solver entry points among the library's public API
- [Feature support matrix](https://php-regex.com/reference/feature-support-matrix/) — which constructs every component supports, the solver column included
- [Correctness contracts](https://php-regex.com/reference/correctness-contracts/) — the semantics each solver answer rests on
- [Backward compatibility promise](https://php-regex.com/reference/backward-compatibility/) — what stays stable across releases

This package is part of [PHPRegex](https://github.com/php-regex/php-regex), released with its siblings under one version number.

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
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-automata` that Composer installs — and on its documentation pages.
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-core).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).

License
-------

MIT. See [LICENSE](https://github.com/php-regex/php-regex/blob/2.x/LICENSE).
