<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=2">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=2">
        <img src="art/banner.png?v=2" alt="PHPRegex PHPUnit" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-phpunit"><img src="https://img.shields.io/packagist/dt/php-regex/regex-phpunit.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-phpunit"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-phpunit.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex PHPUnit
================

PHPUnit assertions backed by the PHPRegex parser: assert what a pattern captures with exact capture semantics, assert the running engine compiles it, and assert a proven-linear ReDoS verdict — with group names validated against the pattern itself, so a typo'd name is a failure that names the real groups, never a silent pass.

Requires PHP 8.1+, ext-mbstring and PHPUnit 9.6 or later — 10, 11, 12 and 13 (10 runs on PHP 8.1, 11 on 8.2, 12 on 8.3, 13 on 8.4).

Documentation: [php-regex.com](https://php-regex.com) — the [PHPUnit guide](https://php-regex.com/guides/phpunit/) walks the assertions end to end.

Features
--------

* `assertPatternMatches()` runs one guarded match attempt and judges a capture expectation: which groups participated, what each captured, and at which byte offset
* The expectation's keys are validated against the pattern's own groups before any value is compared: an unknown name or number fails listing the pattern's real groups, a name that owns several group numbers (a `(?J)` pattern) fails listing them, and a number with no group behind it under the `n` modifier — where only named groups still capture, renumbered — fails saying what the modifier did
* `assertPatternDoesNotMatch()` asserts no match — a pattern that does not parse or an engine refusal fails the assertion instead of passing it as "not a match"
* `assertPatternCompiles()` asks the running engine, carrying the PCRE message and the offset it names on a refusal
* `assertPatternIsLinear()` asserts a proven-linear ReDoS verdict, and fails with a stable first line — `proven unsafe:` for a held witness or a quadratic unanchored search, `could not analyze:` for a budget, a model or a parse refusal, or a search the analysis did not read
* `assertPatternIsLinearForEveryMatch()` asserts it for the functions that look for every match too — `preg_match_all()`, `preg_replace()`, `preg_split()` — whose search can be quadratic where the one of `preg_match()` is linear: it fails too on a witness of a quadratic search of every match, and on a search of every match the analysis did not read
* The four constraints behind the assertions — `MatchesPattern`, `DoesNotMatchPattern`, `CompilesPattern`, `IsLinearPattern`, the last one built by `IsLinearPattern::forEveryMatch()` for every match — compose with `assertThat()` and boolean composition; assert no match with `DoesNotMatchPattern`, since `LogicalNot` around `MatchesPattern` reads a pattern that does not parse, or an engine refusal, as "not a match"
* A parse failure carries the library's message, byte position and caret snippet; an engine refusal carries `preg_last_error_msg()`

Installation
------------

```bash
composer require --dev php-regex/regex-phpunit
```

The package brings `php-regex/regex-parser` and `php-regex/regex-redos` with it: the parser, the pattern facts and the ReDoS analysis the assertions read.

Usage
-----

Add the trait to your test case and assert:

```php
use PHPRegex\PHPUnit\RegexAssertions;

final class SlugTest extends TestCase
{
    use RegexAssertions;

    public function test_a_slug_matches(): void
    {
        self::assertPatternMatches('/^[a-z0-9-]{3,}$/', 'php-regex');
        self::assertPatternDoesNotMatch('/^[a-z0-9-]{3,}$/', 'PHP Regex!');
    }
}
```

The methods are static, so the trait also works in a bare `Assert` subclass — arrange-only helpers included.

### The capture expectation

`assertPatternMatches()` takes an expectation keyed by group number or name. An empty expectation asks only whether the pattern matched.

| expectation | asks |
|-------------|------|
| `true` | the group participated, any value |
| `false` | the group did not participate |
| `'value'` | exactly that captured string |
| `['value', byteOffset]` | that string, at that byte offset |

```php
self::assertPatternMatches('/(?<alpha>a+)(?<beta>b+)?/', 'aa', [
    'alpha' => 'aa',          // exactly 'aa'
    'beta' => false,          // present in the pattern, did not participate
]);

self::assertPatternMatches('/(\d{4})-(\d{2})-(\d{2})/', '2026-10-17', [
    1 => '2026',
    2 => ['10', 5],           // '10', starting at byte 5
]);
```

When only the captures differ, the failure renders the expectation against the engine's answer, both in the expectation's own spelling:

```text
Failed asserting that '2026-10-17' matches the pattern '/(\\d{4})-(\\d{2})/'.
--- Expected
+++ Actual
@@ @@
-[1 => '2026', 2 => '01']
+[1 => '2026', 2 => '10']
```

A byte the reader cannot see is written as an escape, so `"x\0z"` never reads as `"x z"`: `\0`, `\t`, `\n` and `\r`, and `\xHH` for another ASCII control character, DEL and a byte that is not valid UTF-8. Valid UTF-8 is written as it is, and a backslash of the value is doubled: `'a\\nb'` is the four characters, `'a\nb'` holds a newline. The line a parse error points into is written the same way, its caret kept under the character it points at.

The output above is pinned to PHPUnit 11; the wording of the surrounding frame moves with the PHPUnit release, the diff lines do not.

### Offsets are bytes

Offsets are byte offsets everywhere, `PREG_OFFSET_CAPTURE` semantics, under `/u` as everywhere else — `é` is two bytes:

```php
self::assertPatternMatches('/é(l+)/u', 'héllo', [1 => ['ll', 3]]);
```

### One match attempt

Each `assertPatternMatches()` call runs one `preg_match()` attempt, never `preg_match_all()`: repeated captures are not collected, and a group that could match twice is judged on the attempt the engine made — the leftmost one.

### Validation failures

Every expectation key is resolved against the pattern's own groups before any value is compared:

```text
Failed asserting that 'ab' matches the pattern '/(?<alpha>a)(?<beta>b)/'.
the pattern has no group named 'alpa'; its groups are 0 (the whole match), 1 'alpha', 2 'beta'.
```

A name that owns several group numbers — a `(?J)` pattern — fails rather than trusting one of them:

```text
the group name 'dup' owns several group numbers (1, 2); assert by number instead.
```

Group 0 is the whole match: it participates whenever the pattern matches, so `0 => false` is a contradiction and fails as one. A shape the vocabulary does not spell fails naming what it expected. Under the `n` modifier the engine keeps only the NAMED groups capturing, renumbered from 1 — in `/(a)(?<x>b)/n` the group `x` is group 1 — so a name, or the number the renumbering gave it, asserts as usual, and a number with no group behind it fails saying what the modifier did:

```text
the pattern has no group 2 under the n modifier; only named groups capture under it, renumbered from 1. Its groups are 0 (the whole match), 1 'x'.
```

A pattern that does not parse fails with the library's message, byte position and caret snippet; `preg_match()` answering `false` fails with `preg_last_error_msg()`, never as "no match".

### Compilation and linearity

```php
self::assertPatternCompiles('/^\d{4}-\d{2}-\d{2}$/');
self::assertPatternIsLinear('/^[a-z0-9-]{3,}$/');
self::assertPatternIsLinearForEveryMatch('/^[a-z0-9-]{3,}$/');
```

`assertPatternCompiles()` leaves the truth to the engine alone: a pattern beyond the library's own parse limits still passes here when the engine takes it — while `assertPatternMatches()`, which parses to validate the expectation, fails with the limit message. The asymmetry is deliberate: each assertion asks its own question.

`assertPatternIsLinear()` fails unless one match attempt is proven linear, and the unanchored search was read and carries no quadratic-cost witness. It speaks of the search of `preg_match()`. A pattern your code runs through `preg_match_all()`, `preg_replace()`, `preg_split()` or another function that looks for every match is asserted with `assertPatternIsLinearForEveryMatch()`, which fails too when the analysis holds a witness of a quadratic search of every match, or did not read that search: `/(?:a+\d)?/` passes the first, `preg_match()` stopping at its first, empty match, and fails the second, the retry after each empty match in a run of `a` reading the rest of the run. `/^\s*|\s+$/` passes the first too and fails the second: each call of `preg_replace()` past the first starts where `^` fails, and `\s+$` reads the rest of a run of spaces from each offset. So does `/a(?:b.*c)?/`, which finds an `a` at each call on a run of `ab`, once `.*` has read the rest of the run. What leaves that search unread, a loop that holds more than the analysis reads, or a cost found through a lookaround that no replay confirmed, is among the limits the [correctness contracts](https://php-regex.com/reference/correctness-contracts/) list with their measures. The failure's first line is a stable prefix, so a quarantine can tell the two apart, and a held witness leads a search that was not read:

| first line | verdict |
|------------|---------|
| `proven unsafe:` | a witness is held: of an unsafe attempt (with the witness input), of a quadratic unanchored search or, for every match, of a quadratic search of every match |
| `could not analyze:` | the analysis budget was exceeded, the pattern sits outside the analyzer's model, or a search was not read |

```text
proven unsafe: Exponential backtracking (proven). A witness input is "a" x n . "!".
```

A search that was not read is no search proven linear: `/(?! +)[^x]/`, quadratic on a run of spaces, fails both assertions with

```text
could not analyze: unanchored search not read exactly. One match attempt is proven linear, but the analyzer could not read the unanchored search that retries it at each offset: that search may be quadratic.
```

Verdicts are memoized per pattern for the process — per worker under paratest — and the analysis is deterministic per release, so the memoization cannot be observed.

Documentation
-------------

* [The PHPUnit guide](https://php-regex.com/guides/phpunit/) — every assertion, the expectation vocabulary, the failure taxonomy
* [The ReDoS guide](https://php-regex.com/guides/redos/) — how the linearity verdict is reached and what a witness means
* [Choose a package](https://php-regex.com/packages/) — the other eighteen packages of the family
* [Backward compatibility promise](https://php-regex.com/reference/backward-compatibility/) — what stays stable across releases

Resources
---------

* [Upgrading from 1.x](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md) — moving from `yoeunes/regex-parser` 1.3 to 2.0, every change that needs one on your side
* [Documentation](https://php-regex.com/docs/)
* The analysis layer behind the assertions: [regex-parser](https://github.com/php-regex/php-regex/tree/2.x/src/Parser) and [regex-redos](https://github.com/php-regex/php-regex/tree/2.x/src/Redos)
* [Changelog](CHANGELOG.md)
* [Report issues](https://github.com/php-regex/php-regex/issues) and [send pull requests](https://github.com/php-regex/php-regex/pulls) in the [main PHPRegex repository](https://github.com/php-regex/php-regex)

Sponsors
---------

[![Sponsor](https://img.shields.io/badge/Sponsor-%E2%9D%A4-db61a2?logo=github)](https://github.com/sponsors/yoeunes)

This package belongs to the **PHPUnit integration** spot, which one company backs for a whole release. The spot is open
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-phpunit` that Composer installs — and on [its guide](https://php-regex.com/guides/phpunit/).
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-phpunit).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).

License
-------

MIT. See [LICENSE](https://github.com/php-regex/php-regex/blob/2.x/LICENSE).
