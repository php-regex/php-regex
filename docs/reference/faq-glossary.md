---
description: "Short answers to common PHPRegex questions — CI integration, caching, exceptions — plus a glossary of the terms used across the documentation."
head_title: "PHP regex FAQ and PHPRegex glossary"
---

# FAQ and Glossary

Short answers to common questions plus quick definitions of core terms used throughout PHPRegex documentation.

<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "FAQPage",
  "mainEntity": [
    {
      "@type": "Question",
      "name": "Does PHPRegex execute regexes?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Not on your input, until you ask it to. PHPRegex parses and analyzes patterns statically: the default verdicts never run the regex against input; the ReDoS analysis only checks a short witness it built on the engine, under a low limit, before it publishes it. The confirmed ReDoS mode, which replays the attack, is the exception by design."
      }
    },
    {
      "@type": "Question",
      "name": "Is this PCRE2-only?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Yes. PHPRegex targets PHP's preg_* engine, which uses PCRE2. PHP 7.3 is the first PHP on PCRE2; projects allowing older PHP versions are judged from the lowest supported one, with a note."
      }
    },
    {
      "@type": "Question",
      "name": "Does this guarantee ReDoS safety?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Within limits. For the patterns its backtracking model covers, PHPRegex proves the cost of one match attempt: safe (proven) means no input can make that attempt take more than a number of steps proportional to the input's length. Three limits bound that guarantee: it covers one attempt at one position, so the retries of an unanchored search and of preg_match_all() are not counted; it covers the pattern as the analysis read it, and its abstractions say where the analysis simplified a part; and it holds for the PCRE2 release it ran with. A pattern that holds what the model does not read, such as recursion or a backreference to a group of many texts, is judged by heuristics, and says so, unless an input slows it before that part."
      }
    },
    {
      "@type": "Question",
      "name": "What is tolerant parsing?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Tolerant parsing returns a partial AST plus errors, allowing tools to continue even when patterns are partially invalid."
      }
    },
    {
      "@type": "Question",
      "name": "Can I use this in CI?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Yes. PHPRegex is designed for CI/CD integration: the CLI exits non-zero on findings, and every verdict names its scope."
      }
    },
    {
      "@type": "Question",
      "name": "Why an AST?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "The Abstract Syntax Tree is what every analysis reads: explanations, validation, capture shapes, ReDoS findings and rewrites all walk the same tree, so they agree with each other."
      }
    },
    {
      "@type": "Question",
      "name": "What's the difference between validate() and parse()?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "parse() builds the tree and reports syntax errors; validate() runs the full analysis - syntax, semantics, compatibility for the target PHP and PCRE2 pair - and returns structured diagnostics."
      }
    },
    {
      "@type": "Question",
      "name": "What PHP versions are supported?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "PHP 8.1 and above, built on modern PHP features such as readonly properties and enums."
      }
    }
  ]
}
</script>

## Frequently Asked Questions

### General Questions

#### Does PHPRegex execute regexes?

**Not on your input, until you ask it to.** PHPRegex parses and analyzes patterns **statically**: the default verdicts never run the regex against input; the ReDoS analysis only checks a short witness it built on the engine, under a low limit, before it publishes it. The `confirmed` ReDoS mode is the exception by design — it replays the attack input through `preg_match()` under engine limits, to turn a theoretical verdict into a proven one.

```php
use PHPRegex\Toolkit\Regex;

// Static analysis - does NOT execute
$analysis = Regex::create()->redos('/(a+)+b/');
echo $analysis->severity->value, PHP_EOL; // critical - without running it!

// Runtime validation (optional, uses PCRE)
$regex = Regex::create(['runtime_pcre_validation' => true]);
$result = $regex->validate('/test/');
```
{: data-run="library" }

---

#### Is this PCRE2-only?

**Yes.** PHPRegex targets PHP's `preg_*` engine, which uses PCRE2. Patterns are validated against PCRE2 semantics.

PHP 7.3 is the first PHP on PCRE2 (10.32); PHP 7.2 and earlier ship PCRE1
(8.x), a different engine that reads some patterns otherwise and whose last
release came out in 2021. `regex lint` never judges such a PHP as if it ran
PCRE2. A project whose `composer.json` allows PHP 7.3 or later as well,
`^7.1|^8.0` or `>=5.4`, is judged from the lowest such PHP, and a note
says the versions below 7.3 are not judged, even under a
`config.platform.php` below 7.3. A PHP below 7.3 named outright
(`--php-version`, `phpVersion`, a bridge setting), or a `composer.json` that
allows nothing from 7.3 on, is refused with a message that names PCRE1 and
exit code 2.

```php
// PCRE2-specific features work
preg_match('/\p{L}/u', $text);  // Unicode properties

// PCRE1 patterns may not work
// preg_match('/\g{0}/', $text);  // Invalid in PCRE2
```

---

#### Does this guarantee ReDoS safety?

**Within limits.** For the patterns its backtracking model covers, PHPRegex proves the cost of one match attempt: `safe (proven)` means no input can make that attempt take more than a number of steps proportional to the input's length. Three limits bound that guarantee. It covers one attempt at one position: an unanchored search, which retries along the subject, and `preg_match_all()` repeat the attempt, and those retries are not counted. It covers the pattern as the analysis read it: when the analysis simplifies a part, its `abstractions` say so. And it holds for the PCRE2 release it ran with. A pattern that holds what the model does not read, such as recursion or a backreference to a group of many texts, is judged by heuristics, and says so, unless an input slows it before that part. The [ReDoS analysis reference](redos-analysis.md#the-guarantee) lists every limit.

```php
$analysis = Regex::create()->redos('/(a+)+b/');
echo $analysis->headline(), PHP_EOL;         // Exponential backtracking (proven)
echo $analysis->witness->render(), PHP_EOL;  // "a" x n . "!b": the input that triggers it

var_dump(Regex::create()->redos('/^a+b/')->isProvenSafe()); // bool(true)
var_dump(Regex::create()->redos('/a+b/')->isProvenSafe());  // bool(false): one attempt is linear, the search is quadratic

// You should still:
// 1. Check preg_* results for false
// 2. Validate input length
// 3. Prefer atomic groups and possessive quantifiers
```

---

#### What is tolerant parsing?

Tolerant parsing returns a partial AST plus errors, allowing tools to continue even when patterns are partially invalid.

```php
use PHPRegex\Toolkit\Regex;

// Strict parsing - throws on error
$ast = Regex::create()->parse('/[broken/');  // Throws LexerException (a ParserException)

// Tolerant parsing - returns partial AST
$result = Regex::create()->parseTolerant('/[broken/');
var_dump($result->ast instanceof \PHPRegex\Parser\Node\RegexNode);  // bool(true) — partial AST
echo count($result->errors), PHP_EOL;  // 1
```

---

#### Can I use this in CI?

**Yes.** PHPRegex is designed for CI/CD integration.

```bash
# CLI linting; --redos adds the ReDoS findings the lint does not run by default
vendor/bin/regex lint src/ --redos --format=json > regex-issues.json

# Fail on any error-severity issue
if [ "$(jq '[.results[] | .issues[] | select(.severity == "error")] | length' regex-issues.json)" -eq 0 ]; then
    echo "No error-severity regex issues found"
else
    echo "Error-severity regex issues found!"
    exit 1
fi
```

A ReDoS finding is a `warning` in the default theoretical mode; it turns into the
`error` the gate above fails on when `--redos-mode=confirmed` replays the attack
on the engine and reproduces a `high`-or-above verdict.

```yaml
# GitHub Actions example
- name: Run PHPRegex
  run: vendor/bin/regex lint src/ --redos --format=github
```

The exit code fails the job: `0` clean, `1` errors found, `2` unusable configuration or command line. See
[the CLI guide](../guides/cli.md) for the report formats and the exit codes.

---

#### Why an AST?

The Abstract Syntax Tree provides:

| Benefit            | Description                                            |
|--------------------|--------------------------------------------------------|
| **Precision**      | Exact error locations, not just "somewhere in pattern" |
| **Analysis**       | Detect complex issues like ReDoS, proven on a model of PCRE |
| **Transformation** | Refactor patterns safely without string hacking        |
| **Tooling**        | Support IDEs, linters, formatters                      |

```php
// String-based tools can only guess:
preg_match('/test/', $pattern);  // What if 'test' is escaped?

// AST knows the structure:
$ast = Regex::create()->parse('/test/');
$sequence = $ast->pattern;  // Exact structure known
```

---

### Usage Questions

#### How do I check if a pattern is safe from ReDoS?

```php
use PHPRegex\Toolkit\Regex;

$analysis = Regex::create()->redos('/(a+)+b/');

echo $analysis->severity->value, PHP_EOL;     // critical ('safe', 'low', 'unknown', 'medium', 'high', 'critical')
echo $analysis->headline(), PHP_EOL;          // Exponential backtracking (proven)
echo $analysis->confidence->value, PHP_EOL; // medium ('high' once replayed on PCRE)
echo $analysis->recommendations[0], PHP_EOL;  // Suggested fix

$analysis->isProvenSafe();                    // false: true only for 'safe (proven)'
```
{: data-run="library" }

---

#### How do I optimize a pattern?

```php
use PHPRegex\Toolkit\Regex;

$result = Regex::create()->optimize('/[0-9]+/');

echo $result->original, PHP_EOL;   // /[0-9]+/
echo $result->optimized, PHP_EOL;  // /\d+/
echo var_export($result->changes, true), PHP_EOL;
// array (
//   0 => 'Wrote [0-9] as \\d.',
// )
```
{: data-run="library" }

---

#### How do I explain a pattern to users?

```php
use PHPRegex\Toolkit\Regex;

$explanation = Regex::create()->explain('/\d{3}-\d{4}/');
echo $explanation;
/*
Regex matches
  Character Type: A digit [0-9], exactly 3 times
  '-'
  Character Type: A digit [0-9], exactly 4 times
*/
```
{: data-run="library" }

---

#### How do I generate a matching sample?

```php
use PHPRegex\Toolkit\Regex;

$sample = Regex::create()->generate('/[A-Z][a-z]{3,5}\d{2}/');
echo $sample, PHP_EOL; // e.g. Word12
```
{: data-run="library" }

---

### Technical Questions

#### What's the difference between validate() and parse()?

| Method       | Returns          | On Error                              |
|--------------|------------------|---------------------------------------|
| `parse()`    | RegexNode (AST)  | Throws exception                      |
| `validate()` | ValidationResult | Returns result with `isValid = false` |

```php
use PHPRegex\Toolkit\Regex;

// parse() - throws
try {
    $ast = Regex::create()->parse('/[broken/');
} catch (\PHPRegex\Parser\Exception\ExceptionInterface $e) {
    echo "Parse failed: {$e->getMessage()}", PHP_EOL;
}

// validate() - returns result
$result = Regex::create()->validate('/[broken/');
echo $result->isValid ? 'Valid' : "Invalid: {$result->error}", PHP_EOL;
```
{: data-run="library" }

---

#### How does caching work?

```php
use PHPRegex\Toolkit\Regex;

// Default: the latest 1024 trees in memory, nothing on disk
$regex = Regex::create();

// Custom cache location
$regex = Regex::create(['cache' => '/my/app/cache']);

// Disable cache
$regex = Regex::create(['cache' => null]);

// Long-running processes should clear cache
$regex->clearCaches();
```

---

#### What PHP versions are supported?

- **PHP 8.1** and above
- Uses modern PHP features (readonly properties, enums, etc.)

```php
// Requires PHP 8.1+
$regex = Regex::create([
    'php_version' => '8.2',  // Target version
]);
```

---

## Glossary

| Term                      | Definition                                                     |
|---------------------------|----------------------------------------------------------------|
| **AST**                   | Abstract Syntax Tree - structured representation of the regex  |
| **Node**                  | Single element in the AST (literal, group, quantifier, etc.)   |
| **Visitor**               | Algorithm that traverses the AST (compile, explain, lint)      |
| **PCRE2**                 | Perl Compatible Regular Expressions - the engine PHP uses      |
| **ReDoS**                 | Regular Expression Denial of Service - catastrophic backtracking |
| **Backtracking**          | Engine behavior that retries alternative paths on failure      |
| **Lookaround**            | Zero-width assertion like `(?=...)` or `(?<=...)`              |
| **Atomic group**          | `(?>...)` - prevents backtracking inside the group             |
| **Possessive quantifier** | `*+`, `++`, `{m,n}+` - no backtracking                         |
| **Branch reset**          | `(?\|...)` - resets capture numbering per branch |
| **Subroutine**            | `(?1)` or `(?&name)` - reuses a group definition               |
| **Lexer**                 | Tokenizes the pattern string into tokens                       |
| **Parser**                | Builds the AST from tokens                                     |
| **Tokenizer**             | Same as Lexer                                                  |
| **Delimiter**             | Character marking pattern boundaries (e.g., `/` in `/pattern/`) |
| **Flag**                  | Modifier like `i` (case-insensitive) or `s` (dotall)           |
| **Quantifier**            | `*`, `+`, `?`, `{m,n}` - specifies repetition                  |
| **Greedy**                | Default quantifier behavior - matches as much as possible      |
| **Lazy**                  | `*?`, `+?`, `??` - matches as little as possible               |
| **Capturing group**       | `(...)` - captures matched text                                |
| **Non-capturing group**   | `(?:...)` - groups without capture                             |
| **Named group**           | `(?<name>...)` - captures with a name                          |
| **Backreference**         | `\1`, `\k<name>` - refers to previous capture                  |
| **Escape sequence**       | `\d`, `\w`, `\x{...}` - special character representation       |
| **Character class**       | `[...]` - matches one character from a set                     |
| **Negated class**         | `[^...]` - matches any character NOT in the set                |
| **Shorthand class**       | `\d`, `\w`, `\s` - common character classes                    |
| **Anchor**                | `^`, `$`, `\A`, `\z` - matches position, not characters        |
| **Assertion**             | Zero-width check like `\b` or `(?=...)`                        |
| **Word boundary**         | `\b` - transition between word and non-word characters         |
| **Unicode property**      | `\p{L}`, `\p{N}` - characters matching Unicode properties      |
| **Subject**               | The string a pattern is run against (the second argument of `preg_match()`) |
| **Zero-width**            | Consumes no characters; only checks a condition at one position |
| **Match attempt**         | One try at matching from one position in the subject            |
| **Unanchored**            | A search that can start again at a later position of the subject when an attempt fails. A `^` or `\A` in front of the whole pattern usually rules that out; one in a single alternative does not, and under `/m`, `^` also matches after a newline |
| **JIT**                   | PCRE2's just-in-time compiler, enabled by default in PHP       |
| **Automaton (NFA, DFA)**  | A machine describing the ways a pattern can match: an NFA may follow several paths at once, a DFA exactly one. The logic solver compares patterns through them |
| **Witness**               | The input built to trigger the worst case: a prefix, a part repeated n times, then a failing suffix; the CLI prints it on the `Attack:` line |
| **Proven**                | A verdict that follows from the parsed pattern, from a mathematical model built on it, or from running the real engine |
| **Heuristic**             | A verdict decided by conservative structural rules, for a pattern outside the proof model |
| **Oracle**                | The real PHP engine used as the judge: the pattern runs through `preg_match()` and the result is observed |

---

## Pattern Quick Reference

The regex basics — from `.` and `\d` to possessive quantifiers — are taught by the
[tutorial](../tutorial/README.md), which starts at [the atoms of a pattern](../tutorial/01-basics.md).
