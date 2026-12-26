---
description: "ReDoS in PHP from scratch: watch preg_match() give up on 31 bytes, let PHPRegex find the same flaw before it ships, read its verdict, and fix the pattern."
head_title: "ReDoS in PHP: find and fix regexes that blow up"
redirect_from:
  - /REDOS_GUIDE.html
  - /redos_guide.html
---
# ReDoS Guide

Some regular expressions are fast on normal text and take forever on a crafted one. Anyone who can send that text to your application can burn your CPU, or make your validation give up. This is ReDoS: Regular Expression Denial of Service.

This guide starts with plain PHP: you break a regex with nothing but `preg_match()`. Then PHPRegex finds the same flaw before it ships, you read its verdict, and you fix the pattern.

## Break a regex with plain PHP

A validator for names made of words separated by spaces:

```php
function isValidName(string $name): bool
{
    return 1 === preg_match('/^(\w+\s?)+$/', $name);
}

var_dump(isValidName('Ada Lovelace'));  // bool(true)
var_dump(isValidName('Ada Lovelace!')); // bool(false)
```
{: data-run="" }

It works. Now send it 30 letters and a `!`:

```php
$name = str_repeat('a', 30).'!';

var_dump(preg_match('/^(\w+\s?)+$/', $name)); // bool(false)
echo preg_last_error_msg(), "\n";             // Backtrack limit exhausted
```
{: data-run="" }

`preg_match()` did not answer <q>no match</q>, which is `0`. It gave up, and returned `false`. Two problems:

- **It is slow.** PHP worked about 2 ms on those 31 bytes, until it hit its safety limit, `pcre.backtrack_limit`. Every request that sends them pays that again.
- **It fails silently.** No exception, no warning. Code that tests `if (preg_match(...))` cannot tell <q>no match</q> from <q>gave up</q>, so a check meant to reject an input can let it through.

The usual advice for <q>Backtrack limit exhausted</q> is to raise `pcre.backtrack_limit`. Don't: that limit is what stops this pattern early. Raise it to a billion, and each extra letter doubles the time:

| letters before the `!` | time |
|---|---|
| 20 | 6 ms |
| 24 | 0.1 s |
| 28 | 1.6 s |
| 30 | 2 s, then `false` all the same: a billion is not enough |

Measured with PHP 8.4, PCRE2 10.49 and the JIT on, PHP's default.

## Why it happens

PHP's regex engine, PCRE, tries one way to match. When that way fails, it goes back to its last choice and tries the next one. This is *backtracking*.

In `(\w+\s?)+` the space is optional, so a run of letters can be cut into words in many ways: `aaaa` is one word, or `aaa` then `a`, or `aa` then `aa`, or four words of one letter. Each extra letter doubles the number of ways. The `!` at the end makes every one of them fail, and the engine tries them all before it gives up.

That is the whole recipe:

1. a part of the pattern that can **match the same text in more than one way**,
2. an input that **makes the match fail** after it, so that the engine tries every way.

How fast the work grows depends on the pattern:

- **Exponential**: the work doubles with each character. A loop inside a loop, as `(\w+\s?)+` or `(a+)+`, or a loop over alternatives that overlap, as `(a|aa)+`. A few dozen bytes are enough.
- **Polynomial**: the work grows as n², n³… with the length n of the input. Several loops in a row that can read the same characters. It takes a longer input, but a form field is long enough.

This trim is a polynomial one. Its three loops, `\s*`, `.*?` and `\s*`, can all read the spaces. The newline stops `.*?`, which does not cross lines, and the `!` after it keeps `$` from matching, so every way to share the spaces between the three loops is tried:

```php
$input = str_repeat(' ', 200)."!\n!";

var_dump(preg_match('/^\s*(.*?)\s*$/', $input)); // bool(false)
echo preg_last_error_msg(), "\n";               // Backtrack limit exhausted
```
{: data-run="" }

182 bytes are enough to exhaust the limit. Raised to a billion, 1,000 spaces take 0.4 s, and 2,000 take 2.5 s. PHP's `trim()` does the same job and never backtracks.

## Check a pattern with PHPRegex

You do not have to find those inputs yourself. PHPRegex reads the pattern, without running it, and proves whether such an input exists. When one does, it hands it to you.

Install the command-line tool:

{% include install.html package="php-regex/regex-cli" dev=true inline=true %}

Then ask it about the validator:

```bash
vendor/bin/regex analyze '/^(\w+\s?)+$/'
```

The ReDoS part of the output:

```
  [3/4] ReDoS analysis
  Status     : Exponential backtracking (proven)
  Severity   : CRITICAL (score 10)
  Mode       : THEORETICAL
  Confidence : MEDIUM, the attack is proven but not replayed on PCRE (--redos-mode=confirmed replays it)
  Attack: "0" x n . "!"
  Hotspot:   1-10
```

The same from PHP:

```php
use PHPRegex\Toolkit\Regex;

$analysis = Regex::create()->redos('/^(\w+\s?)+$/');

echo $analysis->headline(), "\n";        // Exponential backtracking (proven)
echo $analysis->severity->value, "\n";   // critical
echo $analysis->witness->render(), "\n"; // "0" x n . "!"
```
{: data-run="library" }

The CLI brings the PHP API with it. To call it from production code, require `php-regex/regex-toolkit` alone.

## Read the verdict

### Status: how bad, and how sure

The status says how the work grows with the length of the input, and how PHPRegex knows it:

| status | what it means | severity |
|---|---|---|
| `safe (proven)` | No input makes a match attempt do more work than the length of the input. | `safe` |
| `Polynomial backtracking, degree 2 (proven)` | An input costs n² steps: ten times longer, a hundred times slower. | `medium` |
| `Polynomial backtracking, degree 3 (proven)` | n³ steps, or worse. | `high` |
| `Polynomial backtracking, degree 2 or more (proven)` | The attack shown costs n² steps, and another input may cost more: nothing proves it, nothing rules it out. | the check of its shape, `medium` at least |
| `Exponential backtracking (proven)` | 2ⁿ steps: each extra character doubles the work. | `critical` |
| `Potential backtracking (heuristic)` | The pattern uses a feature the proof does not cover, such as recursion or a backreference to a group of many texts (`(\w+)\1`), or the proof found no input that shows the cost, and a check of its shape found a risk. | from that check |
| `no risk found (heuristic)` | Same, and the check of its shape found nothing. This is not a proof. | `safe` or `low` |

`(proven)` is a proof: PHPRegex builds a model of how PCRE backtracks through the pattern, and computes the answer from it. `(heuristic)` is an educated guess from the shape of the pattern: a reason to look, not a verdict. `not analyzed` means the check was off, or could not run. [The guarantee](../reference/redos-analysis.md#the-guarantee) says exactly what `safe (proven)` covers, and where it stops.

### Attack: the input that breaks it

`"0" x n . "!"` reads, in PHP, `str_repeat('0', $n).'!'`: n digits, then a `!`. It is the input you broke the validator with, with digits instead of letters, since `\w` takes both. PHPRegex builds it for you, ready for a regression test:

```php
use PHPRegex\Toolkit\Regex;

$analysis = Regex::create()->redos('/^(\w+\s?)+$/');
$attack = $analysis->witness->build(30); // str_repeat('0', 30).'!'

var_dump(preg_match('/^(\w+\s?)+$/', $attack)); // bool(false)
echo preg_last_error_msg(), "\n";              // Backtrack limit exhausted
```
{: data-run="library" }

Once the pattern is fixed, the same test must get `0`, not `false`.

`Hotspot: 1-10` points at the part at fault, `(\w+\s?)+`: the loop whose rounds the attack splits in more than one way.

### Severity: what gets reported

The severity follows from the status. `regex lint`, PHPStan and the other integrations report a pattern from `high` up by default: the exponential and the cubic ones. A quadratic pattern is `medium`; pass `--redos-threshold=medium` to see those too.

### Confidence: proven, or replayed

`Mode: THEORETICAL` means the verdict was read from the pattern and the attack was not replayed (the engine only checks a short witness before it is shown). The confidence is a level, then what it rests on: `MEDIUM, the attack is proven but not replayed on PCRE` is a proof on the model that your PCRE has not run yet, not a doubt about the proof. Confirmed mode runs the attack on your PHP:

```bash
vendor/bin/regex analyze '/^(\w+\s?)+$/' --redos-mode=confirmed
```

```
  [3/5] ReDoS analysis
  Status     : Exponential backtracking (proven)
  Severity   : CRITICAL (score 10)
  Mode       : CONFIRMED
  Confidence : HIGH, the attack is proven and PCRE reproduced it
  Attack: "0" x n . "!"
  Replayed on PCRE2 10.49: preg_match fails from length 17 (backtrack_limit 100000, JIT off).
  Hotspot:   1-10
```

PCRE gave up on 17 bytes, under a limit ten times lower than PHP's default: the confidence is now `HIGH`. A polynomial verdict is not replayed: the time it takes depends on the machine, so its confidence stays `MEDIUM`. [Confirmed mode](../reference/redos-analysis.md#confirmed-mode) has the details.

## Fix the pattern

A fix removes the second way to match. Here, a word must never give its letters back to the next one: make the inner `\w+` possessive, with a second `+`.

```bash
vendor/bin/regex analyze '/^(\w++\s?)+$/'
```

```
  Status     : safe (proven)
```

A possessive quantifier, `++`, `*+` or `?+`, keeps everything it matched: one way is left to cut the letters into words, and nothing to backtrack into. An atomic group, `(?>\w+)`, does the same.

Or write what you mean: a word, then any number of spaces each followed by a word, then an optional space at the end.

```bash
vendor/bin/regex analyze '/^\w+(?:\s\w+)*\s?$/'
```

```
  Status     : safe (proven)
```

A rewrite can change what a pattern accepts. `regex compare` proves this one does not:

```bash
vendor/bin/regex compare '/^(\w+\s?)+$/' '/^\w+(?:\s\w+)*\s?$/' --method=equivalence
```

```
  [2/2] Comparison
      PASS Patterns are mathematically equivalent.
```

Drop the `\s?` at the end, and it shows you what you lost, a word followed by a tab:

```bash
vendor/bin/regex compare '/^(\w+\s?)+$/' '/^\w+(?:\s\w+)*$/' --method=equivalence
```

```
  [2/2] Comparison
      FAIL Patterns are different.
      Pattern 1 only : "0\t"
```

The usual shapes, and their fix:

| vulnerable | why | fix |
|---|---|---|
| `(a+)+` | a loop inside a loop | `a+`, or `a++` |
| `(\w+\s?)+` | the same, with an optional separator | `\w+(?:\s\w+)*\s?`, or `(\w++\s?)+` |
| `(a\|aa)+` | alternatives that can match the same text | `a+` |
| `(a*)*` | a loop over something that can match nothing | `a*` |
| `\d+\d+` | two loops in a row read the same digits | `\d{2,}` |
| `^\s*(.*?)\s*$` | three loops read the same spaces | `trim()` |

Run the analysis again on the fix, and keep your tests: a rewrite that is safe but matches other strings is a new bug. [Repairs with proofs](../reference/redos-analysis.md#repairs-with-proofs) shows how PHPRegex proposes a fix and proves what it keeps.

## Check every pattern of your project

`regex analyze` judges one pattern. `regex lint` reads every pattern of your code. Its ReDoS check is off by default; `--redos` turns it on:

```bash
vendor/bin/regex lint app/ --redos
```

On a file holding the validator above, the finding starts with:

```
  app/NameValidator.php:7:33
      → /^(\w+\s?)+$/
    WARN Exponential backtracking (proven). Severity: CRITICAL, confidence: MEDIUM.
         ↳ Attack: "0" x n . "!"
         ↳ The risky part is: (\w+\s?)+
```

A theoretical verdict is a warning, whatever its severity: it does not fail the build. With `--redos-mode=confirmed`, an attack PCRE reproduces is an error, and the command exits with 1:

```
    FAIL Exponential backtracking (proven). Severity: CRITICAL, confidence: HIGH.
         ↳ Attack: "0" x n . "!"
         ↳ Replayed on PCRE2 10.49: preg_match fails from length 17 (backtrack_limit 100000, JIT off).
```

The same check runs in the tools you already have, once you turn it on:

- `regex.json`: `checks.redos.enabled: true`, so that `regex lint` needs no `--redos`
- PHPStan: include `rules.neon`, or set `phpRegex.checks.redos.enabled: true` (see [the PHPStan guide](phpstan.md#redos-findings))
- Symfony: `php_regex.redos.enabled: true`; Laravel: `redos.enabled` in `config/php-regex.php`

`Regex::redos()`, `regex analyze` and `regex debug` always run it.

One more issue may show up, under its own id, `regex.lint.redos.search`: a pattern whose match attempt is safe, but whose search, which starts a new attempt at each position of the text, is quadratic. `/\s+$/` on a long run of spaces is the classic case, when PHP runs without the JIT. It is `medium`, so `regex lint` shows it from `--redos-threshold=medium`, and `regex analyze` always does, with the status `safe (proven) for one attempt, quadratic search`; [The cost of an unanchored search](../reference/redos-analysis.md#the-cost-of-an-unanchored-search) explains it.

## Defense in depth

The analysis finds vulnerable patterns before they ship. Your code should still survive one it was never shown:

- **Check for `false`.** `preg_match()` returns `false` when it gives up, `preg_replace()` returns `null`. Test for it, and throw in your own code:

  ```php
  $input = str_repeat('a', 30).'!';

  if (false === preg_match('/^(\w+\s?)+$/', $input)) {
      echo preg_last_error_msg(), "\n"; // Backtrack limit exhausted
  }
  ```
  {: data-run="" }

- **Cap the length of untrusted input** before you match it.
- **Keep `pcre.backtrack_limit` at its default.**
- **Prefer a string function** when one does the job: `trim()`, `explode()`, `str_contains()` and `ctype_digit()` never backtrack.

## Report a vulnerability

Found a vulnerable pattern in a library?

1. Run `regex analyze` with `--redos-mode=confirmed`, and keep the attack and the length it replayed.
2. Give the pattern, the input lengths, the timings, the JIT setting and the PCRE limits.
3. Show it on the library's real code path, not only in a test of the pattern alone.
4. Report it privately, as the project's security policy asks, never in a public issue.

For PHPRegex itself, see [SECURITY.md](https://github.com/php-regex/php-regex/blob/2.x/SECURITY.md).

## Go further

- [ReDoS deep dive](../concepts/redos.md): why backtracking explodes, and the shapes to recognize.
- [ReDoS analysis reference](../reference/redos-analysis.md): what `(proven)` guarantees and where it stops, how the attack is built and replayed, the cost of a search, when the heuristics decide, and every field of the result.
- [Chapter 8 of the tutorial](../tutorial/08-performance-redos.md): performance and ReDoS, step by step.
- [How PCRE2 matches](../concepts/how-pcre2-matches.md): the backtracking walk, in the engine's own traces.
