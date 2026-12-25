---
description: "Embed PHPRegex in your own tool: configuration options, the exception surface, lint JSON for CI gates, and the wrapper and visitor integration patterns."
head_title: "Embed PHPRegex in your own tool"
redirect_from:
  - /MAINTAINERS_GUIDE.html
---
# Maintainers Guide

This guide is for framework maintainers, library maintainers, and tooling authors who want to integrate PHPRegex as a first-class analysis component. Whether you're building a PHPStan rule, a Symfony bundle, or a custom CLI tool, this guide covers everything you need.

The PHP snippets below use the `Regex` facade, which ships in `regex-toolkit`. It needs PHP 8.1 or later and the `mbstring` extension (PCRE ships with PHP); the [Quick Start](quick-start.md) covers the first steps if you are new here.

{% include install.html package="php-regex/regex-toolkit" %}

## Contributor Checklist

If you are new to the codebase, this short checklist helps you get oriented quickly:

- Read [docs/architecture.md](architecture.md) and [docs/extending.md](extending.md).
- Install everything with `task -t taskfile.dist.yaml install` — Composer dependencies plus the dev tools, each in its own vendor under `tools/` — then verify `composer phpunit` passes before changes (`composer test:parallel` runs the same suite across one process per CPU core).
- When touching Lexer/Parser or AST nodes, update relevant visitors and add tests.
- Preserve byte offsets in diagnostics and update [docs/reference/diagnostics.md](reference/diagnostics.md) for new codes.
- Keep docs in sync with behavior changes, especially [docs/reference/rules.md](reference/rules.md).

## Where to Start

For first-time contributors, this is a good entry path:

- Skim `src/Toolkit/Regex.php` to understand the public API and options flow.
- Read `src/Parser/Lexer.php`, `src/Parser/Syntax/TokenParser.php`, and `src/Parser/Validation/Validator.php` for the core pipeline.
- Use `tests/Fixtures/*` and `tests/Unit/*` to see real patterns and expected behavior.
- Scan `tests/Fixtures/pcre_patterns.php` for real-world patterns to reuse in examples.
- Run `php src/Cli/bin/regex parse '/^hello$/'` and `php src/Cli/bin/regex analyze '/(a+)+$/'` from the repository root to connect CLI output with AST behavior (a Composer-installed dependency links the same binary as `vendor/bin/regex`).

## The Integration Landscape

**PHPRegex** is typically embedded in:

- PHPStan rules and custom static analyzers
- Symfony bundles and validators
- CLI tools and CI pipelines

Integration flow:

```
Your app -> PHPRegex -> AST + visitors -> results
```

---

## Configuration Reference (Regex::create($options))

`Regex::create()` accepts a validated array of options. Invalid keys raise `InvalidRegexOptionException`.

### Available Options

| Option                    | Purpose                                   |
|---------------------------|-------------------------------------------|
| `cache`                   | Configure caching behavior                |
| `max_pattern_length`      | Set maximum pattern length                |
| `max_lookbehind_length`   | Limit variable-length lookbehinds         |
| `runtime_pcre_validation` | Enable runtime PCRE checks                |
| `redos_ignored_patterns`  | Skip ReDoS analysis for specific patterns |
| `max_nesting_depth`     | Set how deep groups may nest              |
| `php_version`             | Target PHP version for validation         |
| `pcre_version`            | Target PCRE2 release for validation       |

For a full list of options, types, and default values, see the [API Reference](reference/api.md#configuration-options).

### Configuration flow

```
Regex::create([options])
  -> validate keys/types/values
  -> build Regex instance
```

### Example

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Parser\Cache\FilesystemCache;

$regex = Regex::create([
    'cache' => new FilesystemCache('/var/cache/php-regex'),
    'max_pattern_length' => 100_000,
    'max_lookbehind_length' => 255,
    'runtime_pcre_validation' => true,
    'redos_ignored_patterns' => [
        '/^([0-9]{4}-[0-9]{2}-[0-9]{2})$/',  // Trusted date pattern
        '/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',  // Safe email
    ],
    'max_nesting_depth' => 512,
]);

// 'runtime_pcre_validation' compiles with the running PHP, so it cannot be
// combined with a 'php_version' target such as '8.2': create() throws.
// To judge for another PHP, set 'php_version' and drop the runtime check.

// Now use $regex for parsing, validation, or analysis
$result = $regex->validate('/foo|bar/');
echo $result->isValid ? 'Valid' : 'Invalid';
```
{: data-run="library" }

### Common Configuration Pitfalls

```php
// PITFALL 1: Cache path not writable
// No error is raised: a directory that cannot be created, or that someone
// other than its owner may write to, is skipped silently and every parse
// misses the cache (cacheStats() reports only misses)
$regex = Regex::create([
    'cache' => '/nonexistent/path/cache',  // WRONG
]);

// FIX: Use null to disable cache, or ensure path exists
$regex = Regex::create(['cache' => null]);  // or a directory of the project: ['cache' => __DIR__.'/var/cache/regex']

// PITFALL 2: max_lookbehind_length caps the span of a variable-length
// lookbehind — raising it lifts the cap, it does not validate unbounded ones
// (a 1,000,000 ceiling is accepted silently; (?<=a+) stays invalid anyway)
$regex = Regex::create([
    'max_lookbehind_length' => 1000000,
]);

// By default the cap is 255: '/(?<=a{1,300})x/' is refused with
// "Lookbehind exceeds the maximum length of 255 (max=300)"; lower the
// option for stricter validation, raise it to accept wider spans
$regex = Regex::create([
    'max_lookbehind_length' => 100,  // Stricter
]);

// PITFALL 3: Invalid PHP version
// ERROR: "php_version" must be a version string like "8.2", a PHP_VERSION_ID integer, or "runtime".
$regex = Regex::create([
    'php_version' => 'invalid-version',  // WRONG
]);

// FIX: Use valid version string or integer
$regex = Regex::create(['php_version' => '8.2']);
// or a PHP_VERSION_ID integer:
$regex = Regex::create(['php_version' => 80200]);
```

---

## Exception Hierarchy

PHPRegex exposes a stable exception surface for precise error handling:

Exception hierarchy (simplified):
- `Throwable`
  - `RegexException`
    - `ParserException`
      - `LexerException`
      - `SyntaxErrorException`
    - `LimitException`
      - `NestingLimitException`
      - `ResourceLimitException`
    - `SemanticErrorException`
- `InvalidRegexOptionException` extends `\InvalidArgumentException`, and `CacheException` extends `\RuntimeException` — both outside `RegexException`, both implementing `ExceptionInterface`

Every exception above implements `ExceptionInterface`, the catch-all.

Catch-all:
- `ExceptionInterface`

Specific catches:
- `ParserException`, for every malformed pattern: `LexerException` and
  `SyntaxErrorException` are its subclasses

Note that `SemanticErrorException` sits beside `ParserException`, directly
under `RegexException`: a `catch (ParserException)` block does not intercept it.
Neither does it intercept a `LimitException`: a limit of the library is no
grammar error, and `validate()` reports it with the `limit` category.

### Exception Handling Examples

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;

try {
    $ast = Regex::create()->parse('/[a-z]+/');
} catch (InvalidRegexOptionException $e) {
    // Configuration error - check your options
    echo "Invalid configuration: " . $e->getMessage(), PHP_EOL;
} catch (ParserException $e) {
    // A malformed pattern, whichever stage of the parser met the fault
    echo "Parse error at offset {$e->offset}: {$e->getMessage()}", PHP_EOL;
} catch (ExceptionInterface $e) {
    // Any other parser/lexer error
    echo "PHPRegex error: {$e->getMessage()}", PHP_EOL;
}

// Handling specific error codes
try {
    $result = Regex::create()->validate('/(?<=a+)b/');
    if (!$result->isValid) {
        echo "Error {$result->errorCode?->value}: {$result->error}", PHP_EOL;
        echo "Hint: {$result->hint}", PHP_EOL;
    }
} catch (\Throwable $e) {
    echo "Unexpected error: {$e->getMessage()}", PHP_EOL;
}
```
{: data-run="library" }

### Exception Reference Table

| Exception                     | When It's Thrown          | Common Cause                                |
|-------------------------------|---------------------------|---------------------------------------------|
| `LexerException`              | Tokenization fails        | Invalid escape, malformed character class   |
| `ParserException`             | AST construction fails    | Missing delimiter, unbalanced groups        |
| `SyntaxErrorException`        | Invalid syntax            | Unrecognized token                          |
| `SemanticErrorException`      | Invalid semantics         | Unbounded lookbehind, invalid backreference |
| `LimitException`              | A limit of the library    | Parent of the two below: no verdict         |
| `NestingLimitException`     | Groups nest too deep      | Nested patterns exceed limit                |
| `ResourceLimitException`      | Resource limits exceeded  | Pattern too long                            |
| `InvalidRegexOptionException` | Invalid `create()` option | Unknown key, wrong type                     |

---

## JSON Output Schema (CLI Linting)

Use `vendor/bin/regex lint --format=json` for machine-readable output suitable for CI/CD pipelines, IDEs, and custom tooling.

### Output Structure Overview

```json
{
  "target": {
    "php": "8.4.26",
    "pcre": "10.49",
    "php_source": "running PHP",
    "pcre_source": null,
    "locale_source": null,
    "range": [{"php": "8.4.26", "pcre": "10.49"}]
  },
  "stats": {
    "errors": 0,
    "warnings": 1,
    "optimizations": 1,
    "redos_errors": 0,
    "infos": 0,
    "lint_errors": 0,
    "parser_fallbacks": 0,
    "not_analyzed": 0,
    "arguments_constant": 1,
    "arguments_finite_set": 0,
    "arguments_quoted_shell": 0,
    "arguments_raw_shell": 0,
    "arguments_opaque": 0
  },
  "results": [
    {
      "file": "app/Service/Validator.php",
      "line": 9,
      "column": 33,
      "file_offset": 147,
      "source": "preg_match()",
      "pattern": "/^(?:[0-9]+\\s?)+$/",
      "expression": null,
      "location": null,
      "issues": [
        {
          "severity": "warning",
          "file": "app/Service/Validator.php",
          "line": 9,
          "column": 33,
          "file_offset": 147,
          "offset": 1,
          "end": 15,
          "issue_id": "regex.lint.quantifier.nested",
          "docs_url": "https://php-regex.com/reference/rules/nested-quantifiers-redos-risk/",
          "message": "Nested quantifiers in \"(?:[0-9]+\\s?)\" at offset 1 can cause catastrophic backtracking.",
          "hint": "Consider atomic groups (?>...) or possessive quantifiers ...",
          "tip": null,
          "source": "preg_match()",
          "validation": null,
          "analysis": null,
          "target": null
        }
      ],
      "optimizations": [
        {
          "file": "app/Service/Validator.php",
          "line": 9,
          "column": 33,
          "file_offset": 147,
          "optimization": {
            "original": "/^(?:[0-9]+\\s?)+$/",
            "optimized": "/^(?:\\d+\\s?)+$/",
            "changes": ["Wrote [0-9] as \\d."]
          },
          "savings": 3,
          "source": "preg_match()"
        }
      ]
    }
  ]
}
```

Notes:
- `target` names the PHP and PCRE2 release the patterns were judged for; `target.range` lists every PHP and PCRE2 they were validated at, the floor first.
- `stats` contains the run summary; every key is always present, `0` when there is none.
- `results` contains one entry per pattern with something to report, sorted by file, line and column.
- `issues` and `optimizations` are always present, empty when there is none; every issue carries every key, `null` when it does not apply.

### Field Reference

The [JSON output reference](reference/json-output.md) lists every key of this
report, with its type and meaning, and the JSON of `analyze`, `debug`, `redos`
and `transpile`. It also gives the units of each position, the error envelope
printed when a run fails, and what a minor release may add.

### CLI Examples

```bash
# Analyze a single pattern
vendor/bin/regex analyze '/(a+)+b/'

# Lint with JSON output
vendor/bin/regex lint --format=json src/

# Lint with minimum savings threshold
vendor/bin/regex lint --min-savings 5 src/

# Lint without optimization suggestions (they are on by default)
vendor/bin/regex lint --no-optimize src/
```

### Integrating with CI/CD

```yaml
# .github/workflows/regex-lint.yml
name: Regex Lint

on: [push, pull_request]

permissions:
  contents: read

jobs:
  lint:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
        with:
          persist-credentials: false
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'
      - name: Install dependencies
        run: composer install --no-progress
      - name: Run PHPRegex linter
        run: vendor/bin/regex lint src/ --format=json > regex-issues.json
      - name: Check for critical issues
        run: |
          # "critical" and "error" both surface with severity "error" in the JSON
          ERRORS=$(jq '[.results[] | .issues[] | select(.severity == "error")] | length' regex-issues.json)
          if [ "$ERRORS" -gt 0 ]; then
            echo "Found $ERRORS critical regex issues"
            cat regex-issues.json | jq '.results[] | select(.issues | length > 0) | {file, line, issues: [.issues[].message]}'
            exit 1
          fi
```

---

## Building Custom Integrations

### Integration Pattern 1: Simple Wrapper

```php
namespace MyApp\Regex;

use PHPRegex\Toolkit\Regex;

class RegexValidator
{
    private Regex $regex;

    public function __construct()
    {
        $this->regex = Regex::create([
            'runtime_pcre_validation' => true,
            'max_pattern_length' => 10000,
        ]);
    }

    public function validatePattern(string $pattern): bool
    {
        $result = $this->regex->validate($pattern);
        return $result->isValid;
    }

    public function checkReDoS(string $pattern): array
    {
        $analysis = $this->regex->redos($pattern);
        return [
            'severity' => $analysis->severity->value,
            'confidence' => $analysis->confidence->value,
        ];
    }
}
```

### Integration Pattern 2: Custom Visitor

The full walkthrough of a typical visitor — the `LiteralCollector` class, what
extending `AbstractTraversingVisitor` buys you, how to skip one subtree — lives
in the [visitor reference](visitors/README.md#abstracttraversingvisitor). From
an integration, the shape is:

```php
namespace MyApp\Regex;

use PHPRegex\Toolkit\Regex;

class PatternAnalyzer
{
    public function extractLiterals(string $pattern): array
    {
        $ast = Regex::create()->parse($pattern);
        $visitor = new LiteralCollector();
        $ast->accept($visitor);

        return $visitor->getLiterals();
    }
}
```

### Integration Pattern 3: Symfony Integration

```php
// src/Validator/RegexConstraintValidator.php
namespace App\Validator;

use PHPRegex\Toolkit\Regex;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

class RegexConstraintValidator extends ConstraintValidator
{
    public function validate($value, Constraint $constraint): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $regex = Regex::create([
            'runtime_pcre_validation' => true,
        ]);

        $result = $regex->validate($value);

        if (!$result->isValid) {
            $this->context->buildViolation($constraint->message)
                ->setParameter(':error', $result->error)
                ->addViolation();
            return;
        }

        // Check ReDoS safety
        $analysis = $regex->redos($value);
        if ($analysis->severity->value !== 'safe') {
            $this->context->buildViolation($constraint->redosMessage)
                ->setParameter(':severity', $analysis->severity->value)
                ->addViolation();
        }
    }
}
```

---

## Best Practices for Integrations

- Always configure `max_pattern_length` for user-supplied patterns.
- Use `runtime_pcre_validation` for critical paths.
- Cache ASTs for repeated pattern analysis.
- Handle exceptions at the right level.
- Clear validator caches in long-running processes.
- Prefer `ValidationResult` over exceptions for validation.
- Use `redos()` for ReDoS checks before storing patterns.
- Log diagnostics for debugging integration issues.

---

## Memory Management for Long-Running Processes

For long-running processes (daemons, workers), manage memory carefully:

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Parser\Cache\FilesystemCache;

class RegexProcessor
{
    private Regex $regex;

    public function __construct()
    {
        $this->regex = Regex::create([
            'cache' => new FilesystemCache(__DIR__.'/var/cache/regex'),
        ]);
    }

    public function processPatterns(array $patterns): void
    {
        foreach ($patterns as $pattern) {
            // Process pattern...
            $result = $this->regex->validate($pattern);

            // Periodically clear caches
            static $counter = 0;
            if (++$counter % 100 === 0) {
                $this->regex->clearCaches();
            }
        }
    }
}
```

---

## Deprecations the suite fails on

A PHP deprecation — engine or user-level — whose frame lands under `src/` fails
the test run: this library deprecating itself is never silent. The rule lives
in `tests/Support/SourceDeprecationListener.php` and its two subscriber
classes, wired in `phpunit.xml.dist`: a subscriber throws, and PHPUnit reports
a third-party subscriber exception as a test runner warning that exits the run
non-zero on its own — no `failOn*` attribute carries this gate.

Every vendor or tool deprecation stays PHPUnit's display-only signal. The dev
locks are re-resolved weekly, and Symfony, Laravel, Psalm and Rector deprecate
for reasons that are not this library's; failing on them would be a chronic
red that trains people to ignore the signal, which is why PHPUnit's own
`failOnDeprecation` — unable to tell own deprecations from vendor ones — is
rejected here.

---

## Capture Shapes Next to PHPStan

The default test run replays the capture shapes on the engine over a corpus of
`preg_match()` cases, `tests/Fixtures/CaptureShapeParity/cases.php`: for each pattern
and each flag set, the shape must hold every `$matches` PHP writes, key by key.

A report puts the type PHPStan infers for `$matches` next to the shape PHPRegex writes,
for every row of that corpus. It is left out of the default run; run it alone, and it
writes `var/capture-shape-parity.md`:

```bash
tools/phpunit/vendor/bin/phpunit --group capture-shape-parity
```

The report lists the rows where either type refuses a `$matches` the engine writes,
and compares the two types (equal, narrower, wider or incomparable). It fails only when
PHPRegex's shape refuses one; what PHPStan infers is recorded, never asserted. CI runs
it on each PHP of the bundled PCRE2 job, after the formatter corpus.

The time to read a shape from the pattern string, over that corpus and over the lint
corpus:

```bash
tools/phpbench/vendor/bin/phpbench run tests/Benchmark/PHPBench/CaptureShapeBench.php --report=default
```

## The Playground Bundle

The home page's playground runs PHPRegex inside a PHP compiled to
WebAssembly, in the visitor's browser. What that engine loads is one
committed file, `docs/assets/playground/bundle.json`: the core library (every
package under `src/` but the CLI, the language server and the framework
bridges) and the driver `docs/assets/playground/driver.php`, comments
stripped, with a manifest naming the version, the commit and the date of the
snapshot. The page captions that snapshot; between two regenerations the
playground runs the library as it was, not as `src/` is.

Regenerate it before a release, after any change to the driver, and whenever
a change under `src/` should reach the playground:

```bash
bin/playground-bundle
```

The script also writes `docs/_data/playground.json`, the answers the home
shows before a visitor asks for a run, judged for the default browser
engine: the analysis and the lint findings of the sample, and the answer
of each of its five tools (the ReDoS verdict, the JavaScript translation,
the samples drawn for the pattern, the layout at width 80, and the test
written from the subject and those samples). Each tool's answer is stored
beside the request it answers, under `default.tools`, in the page's own
words: the page holds the answer while its tab asks that very request,
and `bin/playground-check` asks the browser engine the same questions and
expects the same answers, word for word. The test's header carries the
day the sample was first written, kept from one regeneration to the next
so the stored file stays byte-stable. A change to the driver or to the
generators makes the stored data stale, so regenerate after one. The suite
holds the bundle's shape, runs the bundled driver against the bundled
library, and fails when the driver in the tree differs from the bundled
one.

The driver answers fourteen requests, each one JSON in, one JSON document out:
`analyze`, `match`, `lint` and `describe` feed the syntax tree, the
diagnostics and the matches, the first three tabs of the results panel;
`format`, `diagram`, `compare`, `redos`, `transpile`, `samples`, `check`
and `export` feed its tool tabs; `extract` reads the patterns of the PHP
code pasted into the pattern field;
`trace-input` hands the step trace the pattern body,
its modifiers and the body's offsets as the library's delimiter rules read
them, with the subject cut at the trace's own cap (1 000 bytes, on a
character boundary), and refuses a pattern with an explicit callout.
The ReDoS verdict is asked on every run, whatever tab is open,
for the badge its tab carries. `match` and `check` touch no class of the library,
so they run on PHP 8.0 too, where the library does not; the driver keeps to
PHP 8.0 syntax for that reason. The answers carry a protocol number
(`PHPREGEX_PLAYGROUND_PROTOCOL`, 3 today, read by the page as `PROTOCOL`):
a field added to an answer is additive, a field removed or renamed bumps
it, and the page refuses an answer whose number it does not know.
Every answer also carries `notices`: a notice, warning or deprecation the
library raised while answering, each once, collected instead of printed
(printed, it would break the envelope). The page shows them in its status
line when it has nothing else to say, once per run, so what the engine
raised is never hidden; the sample stored in `_data/playground.json` holds
none, and `bin/playground-check` prints the ones the browser engine raised.

`match` also runs the call the visitor wrote, beside the internal call that
gathers the sets. Four request keys, all optional: `function`
(`preg_match`, `preg_match_all`, `preg_replace`, `preg_split` or
`preg_grep`; absent or unknown reads as `preg_match_all`, the behavior of
no function asked), `flags` (a list of `PREG_*` names: absent, the defaults
of the table below; an empty list, no flag), `replacement` (a string,
2 000 bytes at most) and `limit` (an integer; absent or not an integer reads
as -1, so does anything below -1). The table is what PHP accepts, the engine
reading flags as one mask:

| function | flags it takes | when `flags` is absent |
|---|---|---|
| `preg_match` | `PREG_OFFSET_CAPTURE`, `PREG_UNMATCHED_AS_NULL` | both |
| `preg_match_all` | the two, `PREG_PATTERN_ORDER`, `PREG_SET_ORDER` | the two and `PREG_SET_ORDER` |
| `preg_replace` | none | none |
| `preg_split` | `PREG_SPLIT_NO_EMPTY`, `PREG_SPLIT_DELIM_CAPTURE`, `PREG_SPLIT_OFFSET_CAPTURE` | none |
| `preg_grep` | `PREG_GREP_INVERT` | none |

A name the function does not take is refused: `callError` says
`"PREG_SET_ORDER" is not a flag of preg_match().` (the name between double
quotes), `call` is `null` and `matches` answers as with no function asked.
What the table lets through and the engine still refuses (two order flags at
once on `preg_match_all`) is caught as a `ValueError` and lands in
`callError` with the engine's own words. The sets keep their shape and
follow the function once its call answered: the first alone for
`preg_match`, whose `count` is then 0 or 1; as before for `preg_match_all`
and `preg_replace`; the separators for `preg_split`, one set for each
separator `preg_split()` cut on; and the sets of before for `preg_grep`,
which the page does not use to mark the text. The separators are the
occurrences of the internal call that the engine's own loop went through,
read on the kept pieces with their offsets: under `PREG_SPLIT_NO_EMPTY` a
dropped empty piece does not count toward the limit, so more than
`limit - 1` separators can be cut on. The sets keep their shape whatever
flags were chosen, so the marks of the page keep theirs.

What PHP returned stands in `call`: the `function` that ran, the `flags`
as applied, `returned` (the nature of what `dump` shows: `array`,
`string`, `false` or `null`), `count` (what `preg_match` and
`preg_match_all` return, the `$count` of `preg_replace`, the number of
pieces or of elements kept; `null` when PHP returned `false` or `null`)
and `dump`, a `var_export()` of what PHP returned (`$matches` for the two
search functions) cut at 100 elements per array level and 20 000 bytes
(`dumpCut` says whether it was cut). Then the lists of the function, each
500 elements shown at most with its `…Shown` and `…Total` counts: `text`
and `replaced` for `preg_replace` (the resulting text, then the replaced
spans), `pieces` for `preg_split` (the pieces and their offsets), `kept`
for `preg_grep` (the elements kept, with their keys) and `lines` (each
line of the text). The spans of `replaced` and the lines carry their byte
offset beside its index in UTF-16 units, as the captures do; a piece
carries its byte offset alone, which places it in the text. Two keys more
stand in `call`: `error`, the PCRE error of the call itself — before
PHP 8.6 `preg_grep()` keeps the lines it read before the engine gave up,
and returns them with it; from 8.6 on it returns `false` —, `null` when
the call went through; and
`spelled`, whether the result holds a byte that is no UTF-8, one half of
a character a match without `u` cut in two. Such a byte is written `\xHH`
on the way to the page in every string of an answer, never substituted,
and nothing is located in a text so spelled: the page says both. A
capture that cut a character says, fourth in its set, how many units its
match takes in the field, and the page sizes the mark by it.

A refusal is a sentence in `callError`, never a `fatal`: a flag refused, a
replacement over 2 000 bytes, a result that would pass 1 000 000 bytes, or
a split that would build more than 1 000 000 elements (`The split would
build more than 1000000 elements: lower the limit.`). The last is counted
on the sets before the engine is asked: under `PREG_SPLIT_DELIM_CAPTURE`
each separator brings the captures up to the highest group that took part
in it; the count is exact without `PREG_SPLIT_NO_EMPTY` and from below
under it; a limit caps the pieces PHP keeps, and 0 is no limit (under
`PREG_SPLIT_NO_EMPTY` an empty piece does not use it up, so the
separators cut on may be many more than the limit). A
separator of 400 groups on 10 000 bytes builds four million elements, six
seconds in the browser's engine, where the page gives a request four. The
count stops once past the bound, so a refusal costs no more than the
search that gathered the sets. When that search gave up, the split may
still run (a limit stops it before the part of the text the search gave
up on): the separators are then asked of the engine one by one, as far as
the count needs them.
The last is bounded before `preg_replace` is asked, from the sets the
internal call already gathered: for each occurrence the limit lets the
replacement touch, what it writes (the literal bytes of the replacement,
and each reference as many times as it is written, for the bytes of the
capture it names), over the bytes of the subject the occurrences leave in
place; the sum is the size of the result, and a result of exactly
1 000 000 bytes is answered. The text returned is measured the same way.
`preg_grep` receives `explode("\n", $subject)` with nothing removed, so a
text that ends with a newline has a last, empty line, as in PHP. A `flags` that is no
list — a map, as JSON gives an object — means the defaults, as an absent
key does. And the visitor's call runs under the capture of PHP's warnings
the sets already run under: a warning of a pattern that does not compile
(`preg_last_error()` says internal error, whatever words PHP warns with)
fills `engineError` with its text, without the frame of the function, and
leaves `call` at `null`, so `preg_replace('/foo/g', …)` answers `Unknown
modifier 'g'` and not the "Internal error" of `preg_last_error_msg()`. A
search that fails on its way, the pattern having compiled
(`/a|(?=b\K)/` on `ab` up to PCRE2 10.44: a reversed second match, `Get
subpatterns list failed`; from 10.45 on, `\K` in a look-ahead does not
compile), is a warning with no error of the engine: the call is asked all
the same and answered beside `engineError`, `matches` at `null`. And when
the engine gives up on the search after it found occurrences, the
occurrences the call acted on are kept for the marks, `found` staying
`null`: the first for `preg_match()`, those a limit lets `preg_replace()`
touch, each gathered from where the last ended. The caps have not moved:
pattern 2 000 bytes, subject 10 000 bytes, 500 sets.

`extract` takes `{code}` and answers `extract`: `{patterns}`, the patterns
of the code with their delimiters and modifiers, in the order of the code,
and `error` past 20 000 bytes (`The pasted code is over 20000 bytes.`).
Each pattern comes with every byte that is not valid UTF-8 written `\xHH`
again: a literal between double quotes decodes `\x80` to the byte itself,
the envelope would substitute it, and the field must hold what the code
means. PCRE reads `\xHH` as that byte wherever it reads the bare byte as
a character. The spelling is byte by byte, and differs from the bare byte
in three places: under `u`, where the bare byte does not compile and `\xA0`
is U+00A0; right after a backslash that escapes it; and inside `\Q…\E`.
When a pattern whose bytes were spelled carries `u`, the answer says so
under `notices`: there the pattern of the page reads as the code point,
where the bytes of the code do not compile.
It reads through `Regex::patternsIn()`, the facade's method over
`SourcePatterns::read()`, the door the linter package opens on the reading
`regex lint` makes: a source that opens PHP nowhere is read as a snippet,
its opening tag assumed. The playground adds one tolerance of its own, for
an attribute pasted alone: when nothing was read and the code holds
`#[Assert\Regex`, the driver reads it once more with
`use Symfony\Component\Validator\Constraints as Assert;` written where it
binds: right after the code's first opening tag (a code without one gets
it), and after a leading `namespace …;` statement when there is one; what
stands before the tag is never read as code. The spelling
`#[\Assert\Regex` is read by nothing, so it is not tried again.

`diagram` takes `{regex, target?}` and answers `diagram`: `{svg, mermaid}`,
`error` and `timing.diagramMs`. Its guard is `analyze`'s: a pattern the
tolerant parse finds at fault or that `validate()` refuses gives `error`
and `diagram: null`, and a recovered tree is not drawn
(`/(?<d>\d{4})-(/` parses with a defect, `/a{2,1}/` parses without
compiling). The SVG is `RailroadSvgRenderer` on the parsed tree, the
Mermaid source the same tree through `MermaidRenderer`. The request has no
cap of its own: the heaviest drawing a pattern of 2 000 bytes produces
(`a*` repeated 999 times) is 525 454 bytes of SVG and 103 210 of Mermaid,
so the cap of the pattern is the bound.

`compare` takes `{left, right, target?}` and answers `compare`: `verdict`
(`equivalent` or `different`), `leftOnly` and `rightOnly` (a string only
that pattern finds, `null` when there is none), the same in
`leftOnlyEscaped` and `rightOnlyEscaped` (double-quoted: a byte outside
0x20-0x7E as `\xHH`, a backslash as `\\`, a double quote as `\"`),
`leftOnlyPrintable` and `rightOnlyPrintable` (whether the text field can
hold the string: valid UTF-8, no byte under 0x20 but 09 and 0A; `false`
when the string is `null`), then `timing.compareMs`. It asks
`LanguageSolver::equivalent()` with `MatchMode::Partial`, the way
`preg_match()` searches, where `regex compare` compares whole strings
(`MatchMode::Full`), with the library's default budgets (5 000 NFA states,
10 000 DFA states, a million transitions). Each pattern is held to the cap
of 2 000 bytes, then to `validate()`: the first refused gives `error`,
with `side`. A `ComplexityException` gives `refusal`: `kind: 'limit'` with
the `phase` and the `limit` when `isLimitReached()` is true, else
`kind: 'unsupported'` with the message that names the construct. Any
other `Throwable` gives `error` too: `compare` never answers `fatal`. A
`target` that names another PCRE2 release than the engine's is refused
before anything is computed: `kind: 'engine'`, and the message names both
releases. A comparison is judged with the character tables of the engine
that runs it (`\w` under `u` reads one way on PCRE2 10.44 and another on
10.35), so PHP 8.0, shown on the 8.4 engine, is told that nothing was
compared.

The comparison does not run in the main engine. The Compare tab has a
second one, created by `compareWorkerCreate()` at the first comparison
only, from the same worker script and for the chosen PHP version (for PHP
8.0, the analysing engine, as for every tool of the library, and the
comparison is then refused: its tables are not the ones shown): a
visitor who never compares loads one engine. A request there waits 30
seconds and is not replayed, and a response that arrives after the fields
changed is dropped, so a slow comparison holds no run; the engine is
stopped and created again when the PHP version changes. The library has
no time budget of its own: the page's delay is the only bound.

Over the driver's answers, the page holds a few rules of its own. A PHP
call pasted in the pattern field is read with the line endings of the
field — the clipboard keeps those of the file, and a CRLF file was never
« the pasted text » —, and each paste starts with a fresh retry budget.
The diagnostics of a run the engine gave up on say what became of the
call: that it did not run, what it returned, or that it answered while
the search over the whole text gave up. The count beside the text follows
the call when the search answers no sets. A match of the translation that
was compared only in part says how many were compared. « Use in the field »
acts only while the second field still holds the compared pattern, the
answer of another PHP version draws nothing, the replacement is a field of
several lines sized by its text, and the PNG of a drawing wider or taller
than 32 767 pixels shrinks to that side, each side rounded down.

The driver may still name only public classes, and stays in PHP 8.0
syntax. The new requests bring six names to the list the test holds:
`RailroadSvgRenderer`, `MermaidRenderer`, `LanguageSolver`,
`SolverOptions`, `MatchMode` and `ComplexityException`.

The sandbox state has one builder, for the address bar and for the
address a visitor copies or shares from the sandbox. A finding has its
own address, `findingUrl()`: `/findings/<repository>/#<id>`, which
carries none of the keys below, its card holding the finding's pattern and
text. The sandbox state holds eight keys: `pattern`, `subject` and `php`, as before, and
`function`, `flags` (the names, comma-joined), `replacement`, `limit` and
`with`, the second pattern of the Compare tab. The page reads it in two
forms. The readable form is the one the documentation's links are written
in: `#`, then the keys as `URLSearchParams` spells them, the empty ones
left out. Past 800 characters the page writes the compressed form
instead: `#c=`, then the base64url, unpadded, of the `deflate-raw` stream
of `CompressionStream` over the UTF-8 of a JSON `{v: 2, …}` holding the
same keys. The two carry the same state, and a link is read `c=` first,
through `DecompressionStream`. A browser without `CompressionStream`
writes the readable form whatever the length; one without
`DecompressionStream` cannot open a compressed link: the page falls back
to its default settings and the status line says "This link could not be
read here." A compressed link is written from the state cut at the caps of
its fields, so it never inflates past the 128 000 bytes the reader stops
at: the largest state a page holds weighs 96 000 as a link writes it, each
of its bytes six in the JSON when it is a control character, and a crafted
one of 13 676 characters inflates to 10 MB (measured). The link is handed
to the decompressor in pieces of a kilobyte: handed whole, Chrome inflates
all of it before the first piece comes back and the cap bounds the reading
alone — a link of 1.9 MB put the heap at 1 459 MB, and under 50 MB since
(measured). Whatever a link brings is cut at its cap before it enters a
field, the pattern, the replacement and the second pattern as the subject
is (2 000 bytes each, 10 000 for the text), with the sentence that says
so; a limit is kept as the field keeps one, a safe integer of -1 or more
written in decimal digits. The address is
computed ahead at each run: the click on <q>Copy link</q> or <q>Share</q> reads the
string already there, since Safari forgets the click at the first
`await`. The address is kept for the state it was built for: when the
fields say another state — a keystroke waits for its run, or a run is
asked and its address is still being compressed —, the click builds the
readable form of the fields at once. The copy names the fields the writer
cut, and a field is cut on the boundary of a character. A link restores
an untouched page alone: an edit made before a compressed link finished
opening is kept. An old link opens the page as before, `function` reading as
`preg_match_all`. Nothing is written before the link of the address has
been read, `readHash()` being asynchronous now and `fromHash` awaiting it
before the first run; a later writing carries a sequence number and only
the last one applies, and the guard that keeps a finding's page from
writing a pattern into its address is read again once the compression is
done.

What the suite cannot see is the browser engine itself: the extensions it
lacks, the way it runs a request. `bin/playground-check` runs the bundle
inside that engine under Node (php-wasm and its mbstring extension are
installed into a temporary directory for the run; PHP 8.6 is the web build
the site serves, run as the page's worker runs it) and compares its answers
with the local driver's. It also has the worker of the Run buttons run every
example that declares a class or a function twice: a declaration stays in the
engine's memory, so the worker starts PHP anew before the next example. The
documentation workflow runs it on every change to the docs; run it by hand
before regenerating:

```bash
bin/playground-check
```

The engine and the extension are loaded from jsDelivr by version, without
subresource integrity, as the tutorial's Run buttons already do. PHP 8.6 is
the exception, described below: the site builds and serves it.

### The PHP 8.6 engine

php-wasm 0.2.0 publishes PHP 8.0 to 8.5.2 and its Makefile refuses 8.6, and
nobody publishes an 8.6.0 build, so the 8.6 engine is built in the tree:
`wasm/php-wasm/build.sh` takes php-wasm's v0.2.0 sources, adds 8.6.0 with
three patches kept beside it (the php-src patch ported to 8.6.0, the
version lists of php-wasm's Makefile, `PhpWeb.mjs` and mbstring, and vrzno,
php-wasm's JavaScript bridge, ported to the 8.6 API), and runs
php-wasm's own recipe inside php-wasm's own builder image, on the Emscripten
image pinned by digest:

```bash
wasm/php-wasm/build.sh 8.6.0 --write-manifest
```

`wasm/php-wasm/manifest.json` pins the sources (php-src tag and commit,
php-wasm tag and commit, each patch's sha256), the image, the build date
stamped into PHP, and every file the site serves, by size and sha256.
`bin/playground-bundle` copies the build into `docs/assets/php-wasm/` and
`docs/assets/php-wasm-mbstring/`, the layout of the two npm packages, only
when each file is the pinned one; without a build it requires the served
files to be the pinned ones. The worker loads PHP 8.6 from there,
same-origin, with the module API of 0.2.0, and every other version from
jsDelivr. The engine reports PHP 8.6.0 and PCRE2 10.44, so the step debugger
traces it with the `pcre2-10.44` module and the 8.6.0 options row. The
`PHP Engine` workflow, run by hand on the branch of a change to the recipe
or the served files, rebuilds the engine and compares every sha256 with the
manifest;
`bin/playground-check` runs the served build on every outcome, every probe
witness, and three answers that tell 8.6.0 from the 8.5.2 engine (`\C`
under `u`, one `MARK` key, `preg_grep()` on a malformed subject).
`wasm/README.md` has the rest, the port of the patch included.

### The step debugger's modules

The Tools panel's <q>Step through</q> tab shows the match as PCRE2 ran it. The
engine that ran it is not the browser's PHP: php-wasm exposes no trace, so
the tab runs the same PCRE2 release a second time, compiled to WebAssembly
with `PCRE2_AUTO_CALLOUT` set and a callout recording every item the matcher
reaches. There is one module per release the page's engines bundle:

| engine | PCRE2 | patches |
|---|---|---|
| 8.0.30 | 10.35 | none |
| 8.1.28 | 10.39 | `gh-11374` |
| 8.2.11 | 10.40 | none |
| 8.3.11 | 10.42 | `gh-11374` |
| 8.4.1, 8.5.2, 8.6.0 | 10.44 | none |

Each module is built from the upstream tag plus the patches php-src applies
to its bundled copy of that release, so its library sources equal
php-src's byte for byte. Today that is one patch: `patches/gh-11374.patch`,
php-src's backport of PCRE2 10.43's fix for captures restored after a
recursion (php-src commit `83a505e85f9`, in 8.1.26 and later and in 8.3.0
and later, not in 8.2.11). The browser's engines run the interpreter,
never the JIT, so that fix changes their answers, and
`tests/Documentation/Fixtures/pcre2-trace/outcomes.json` carries the case
that shows it. The modules are built 8-bit, Unicode on, no JIT, no DFA, with
the limits of php-src's bundled copy asserted by the build script. The
trace is one `pcre2_match()`: the first match, with the options PHP's
wrapper would pass at that exact PHP version.

The build runs inside one Emscripten image, pinned by digest, so the bytes
are the same on every machine, one release per run:

```bash
for release in 10.35 10.39 10.40 10.42 10.44; do
  docker run --rm --platform linux/amd64 -v "$PWD:/work" -w /work \
    emscripten/emsdk@sha256:27bc6267cb285223b8aebb7627bfebae7cb3ad2aaa0d5923b8aa5321793033e8 \
    wasm/pcre2-trace/build.sh "$release" --write-manifest
done
```

`wasm/pcre2-trace/manifest.json` records each build under its release: the
PCRE2 tag and its commit, the patches, the image and its digest, the
module's name, size and sha256 (about 260 to 290 KB each), its exports and
its one import (Emscripten's memory-growth notice, which the page answers
with a no-op; the memory grows on demand up to 1 GB, enough for PHP's own
recursion limit over hundreds of groups). The script refuses to run outside
the container and writes the modules to `wasm/pcre2-trace/build/`, which git
ignores. Run a build twice; the sha256 must not move. `wasm/README.md` has
the rest.

The modules reach the site as files of their own:
`bin/playground-bundle` reads them from `wasm/pcre2-trace/build/`, checks
each against the manifest, and writes it beside the bundle as
`docs/assets/playground/pcre2-<release>.wasm`, with the release, the
sha256 and the size named in the bundle's manifest. It refuses to run when
a pinned module is not built, so the site cannot lose one by accident, and
it removes the file of a release the manifest no longer pins. The trace
worker fetches the one module of the engine it traces on, only when the tab
traces, and checks the sha256 before instantiating the bytes. Each module
weighs about 70 to 80 KB gzip.

CI keeps the three in step. The documentation workflow's `pcre2-module` job
rebuilds every module in the pinned container (`build.sh <release>
--check`, one matrix cell per release), which fails by name when a sha256
is not the manifest's; the documentation job then downloads those bytes
into `wasm/pcre2-trace/build/`, and `bin/playground-check` compares them
with the files the site serves, runs each module under Node against the
pinned `pcre2test` traces of its release
(`tests/Documentation/Fixtures/pcre2-trace/<release>.txt`, item by item),
and then, on every engine the options table has a row for, compares the
module of the engine's release with the engine's own `preg_match()` over
the pinned outcomes and runs the probe's four witnesses on both, as the
page does once per engine.

Those traces are pinned per PCRE2 release by `pin-traces.sh`, from a
`pcre2test` of that release at hand, built with the release's patches; the
script refuses a binary of another release. Before 10.38 `pcre2test` has
no `allow_lookaround_bsk` modifier, and needs none: the script drops it for
those releases.

```bash
wasm/pcre2-trace/pin-traces.sh 10.45 /path/to/pcre2test
```

After adding a case to `tests/Documentation/Fixtures/pcre2-trace/cases.txt`,
re-pin every release listed in `wasm/README.md` and add the case to the
shim test's table.

The options PHP passes are a table, `docs/assets/js/php-pcre-options.js`,
one row per exact PHP version the page's engines report, each read from
`ext/pcre/php_pcre.c` at the version's tag and naming the commit. The
table holds one row per engine, never two for the same minor:
`bin/playground-check` boots each engine and requires its exact version.
When php-wasm moves an engine (8.4.1 to 8.4.2), that engine's tag is
replaced in the command; a new minor adds its tag. `php_pcre.c` reads the
BSK default and the `r` modifier under `#ifdef` on PCRE2's macros, so the
generator drops either for a bundled release older than its macro (10.38
and 10.43): 8.0.30's row passes no BSK bit. The generator writes only the
tags it is given, in that order:

```bash
php wasm/pcre2-trace/php-pcre-options/generate.php /path/to/php-src php-8.0.30 php-8.1.28 php-8.2.11 php-8.3.11 php-8.4.1 php-8.5.2 php-8.6.0
```

The row's excerpt of `php_pcre.c` goes beside the others under
`tests/Documentation/Fixtures/php-pcre/<version>.txt`, headed by the tag
and the commit, and the version takes its place in the list in
`PhpPcreOptionsTableTest`, the versions the page offers; an upgraded
engine's old excerpt and list entry go. The test fails, version named,
until the excerpt and the row agree.

The rule behind all of it: the tab serves no trace it cannot vouch for. A
php-wasm upgrade whose engine reports a PHP version without a row makes the
tab say <q>No trace for PHP x.y.z yet</q>; an engine whose PCRE2 release has no
module, <q>No trace module for PCRE2 x.y yet</q>; a witness the module and the
engine answer differently disables the tab on that engine with the witness
named. Each is a sentence in the tab, never a trace of another release
passed off as the engine's.

## The Corpus

The linter and the ReDoS analyzer are run over a corpus of real PHP projects
to check that their rules produce sensible output on real code. This run is
not part of the automated CI differential tests; its lint results are in
`var/log/corpus.log`.

The corpus checkouts themselves are not committed. `corpus.json`, at the root
next to `composer.json`, lists every repository with its URL, branch and the
commit it was pinned to, much like a lock file. Each entry also carries the
platform constraints the repository's own `composer.json` declares — `php`,
`ext-pcre`, `lib-pcre` under `require`, and `config.platform.php` — so the
manifest can be filtered by target without opening every checkout again;
`bin/corpus update` refreshes them with the commit. `bin/corpus` manages the
checkouts, composer-style:

```bash
php bin/corpus install                 # rebuild corpus/ exactly at the pinned commits
php bin/corpus update                  # prune, clone what is missing, then pull everything,
                                       # and write the new commits back to corpus.json
php bin/corpus update --no-prune       # keep checkouts that are no longer listed
php bin/corpus update --add https://github.com/vendor/repo.git # add a repository to corpus.json
php bin/corpus update --write-manifest # rewrite corpus.json from what is on disk
```

Every `corpus.json` key is a `vendor/name` path — a repository added without
`--as` is checked out under the `vendor/name` derived from its URL, and a URL
that offers no vendor segment is refused rather than guessed at. `--add` also
takes `--as <path>`, the path under `corpus/`, and `--branch <name>`, a branch
other than the remote's default.

`install` never writes to `corpus.json`: delete `corpus/` at any time and one
command rebuilds it, repository by repository, at the exact commits the
manifest pins. `update` is the only command that moves the pins. A listed
checkout with local changes is never reset unless `--force` is given. A
checkout no longer listed is removed only if it has no local changes:
`update --force` alone removes one that has them, and `install --force` keeps
it. Local changes are what `git status --porcelain` reports, so ignored files
(an installed `vendor/`, a `.env`) do not keep a checkout and are deleted with
it: copy out what you need before pruning. A clean repository cloned by hand is removed on the next run unless it is
added with `--add` or listed with `--write-manifest` first.

Regenerate `var/log/corpus.log` after updating the corpus, sweeping it
repository by repository:

```bash
php bin/corpus-lint
```

One lint run per repository, the target read from its own `composer.json`:
`config.platform.php` when it declares a plain version, else the lowest PHP
`require.php` allows, with the PCRE2 release `config.platform.lib-pcre` pins,
else the running one for the running PHP's minor, else the one bundled with
that PHP. A release
older than the library knows in full is judged with the oldest rules it does
— the notice the linter prints is carried into the log — and a repository
that declares neither `config.platform.php` nor `require.php` falls back to
`--php` (`8.1` by default). That fallback run does not read the repository's
`composer.json` at all, so a `config.platform.lib-pcre` it pins is ignored:
the PCRE2 is the one the working directory's `composer.json` pins, else the
running or bundled one for that PHP. Every run also reads `regex.dist.json`
and `regex.json` from the working directory, and they come before any
`composer.json`: a `pcreVersion` there judges every repository with that
PCRE2, its own `config.platform.lib-pcre` included, and a `phpVersion` there
replaces the PHP each repository requires. The `regex.dist.json` at the root
sets neither, so keep them out of a local `regex.json` before a sweep. PHP 7.2 and
earlier ship PCRE1, which the linter never judges: a `require.php` that also
allows PHP 7.3 or later is judged from the lowest such PHP, with the note
saying so in the log, and a `composer.json` that allows nothing from 7.3 on
is refused: the section names no target (`Target: none — exit 2`) and
carries the refusal, and the sweep counts it as a failure, never as a clean
repository. Each run carries the ReDoS analysis in confirmed mode
(`--redos --redos-mode=confirmed`): a pattern the analysis proves linear
loses the warnings that only guess at backtracking, and an exponential
verdict is replayed on the running PCRE: when the replay reproduces it, the
log says at which length `preg_match()` gives up. A polynomial verdict is not
replayed, and an exponential one the replay does not reproduce, or cannot run
because the limits cannot be set, carries no length (see
[Confirmed mode](reference/redos-analysis.md#confirmed-mode)). The merged
`var/log/corpus.log` keeps the issue format of a single run and gains one
`###` header per repository; each repository's own
log stays under `var/log/corpus-parts/`. `--only` and `--limit` sweep a slice
of the corpus, and the merged log renders the same whether the command runs
in a terminal or through a pipe, and whatever `COLUMNS` the shell exports:
every run folds its lines at 120 columns.

The merged log is rebuilt from every part the sweep has recorded, so a slice
keeps the sections of the repositories it leaves alone. A repository removed
from `corpus/` leaves at the next sweep, a slice included: its section, its
two parts and its manifest entry go, and the sweep names it, so neither the
log nor the site's findings keep a judgement of an earlier day.

To judge the whole tree for one target instead, the PHP running the command
and the PCRE2 it links, without touching the tracked log:

```bash
php bin/regex lint corpus/ --php-version=runtime
```

## Findings

The playground's second list, and the pages under `/findings/`, show what
the linter reports on the corpus: every FAIL and WARN on the repositories
under `corpus/`, each judged for the PHP its own composer.json asks for
(its require.php floor, or the platform PHP it pins; PHP 8.1 when it names
none).
INFO-level advice is left out. Run daily:

```bash
php bin/corpus update --force    # clone or reset every repository
php bin/corpus-lint              # the log, and one JSON part per repository
php bin/findings-report          # the site's findings, from the JSON parts
```

`bin/corpus-lint` lints each repository twice under the same target: once
for `var/log/corpus.log`, once with `--format=json` into
`var/log/corpus-parts/<vendor>__<repo>.json` (`--no-json` skips it).
Given `--report-dynamic`, the script passes the flag on to both runs, so
that the log and the part list each pattern argument built at run time,
which the linter does not verify; without it, neither run lists them.
`bin/findings-report` reads those parts and the clones, and writes:

- `docs/assets/findings/index.json`: each repository with findings, its
  owner, the PHP and PCRE2 it was judged for, its clone's commit, its
  counts and the rules it met; fetched when the Findings list opens;
- `docs/assets/findings/repos/<vendor>__<repo>.json`: its findings, each
  with the linter's words and rule links, the optimizer's rewrite when it
  printed one, the code around it at the clone's commit, and for a proven
  ReDoS the witness and the length at which the replay gave up, and the
  repository on GitHub its clone was taken from (`github`, which the
  Composer name is not always: `phpunit/phpunit` is
  `sebastianbergmann/phpunit`), which the permalinks name; fetched when
  the repository opens;
- `docs/_findings/<vendor>__<repo>.md`: its page, `/findings/<vendor>/<repo>/`
  (in the site's file names a dot of the repository's name is spelled `~`:
  `scrivo/highlight.php` is `scrivo__highlight~php`);
- `docs/assets/findings/avatars/<owner>.png`: the owner's avatar, downloaded
  once (`--offline` refuses a missing one instead).

Each JSON part names the commit it judged (`head`); the report refuses to
publish a part whose commit is not the one its clone stands on (run
`bin/corpus-lint` again), and refuses a `--corpus` that holds none of the
parts' repositories, so a wrong directory never empties the site. A
repository without a FAIL or a WARN, or gone from `corpus/`, gets nothing,
and the files of the day before are removed, avatars of owners gone
included. Avatars are kept at 48 pixels, rescaled when GitHub sends
another size. A finding's id
(`#f-…` on its repository's page) hashes its file and its pattern, so a
shared link survives a line added above it. The output is sorted and
dated by each clone's commit only: a day the corpus did not move writes
the same bytes.

A witness goes into the text field with four times the pumps the replay
needed under the library's backtrack limit, so PHP's default limit gives
up on it too; the suite runs each one through `preg_match()` to hold that.

## Benchmarks

`tests/Benchmark/` holds two suites over the same workloads (`Support/`,
`data/`, `Fixtures/`): `PHPBench/` times them, `Tally/` counts them (see
[Counted benchmarks](#counted-benchmarks)). `PHPBench/` measures time and
memory, one group per subsystem:

| group | measures |
|---|---|
| `lexer`, `parser`, `validate` | tokenizing, parsing and validating |
| `lint` | the lint run over a fixed set of files, one process; the default rules alone over the lint corpus and over the cases of `data/lint/` |
| `redos` | the theoretical ReDoS analysis |
| `redos-corpus` | the same analysis once per pattern of the lint corpus, ASTs cached (the longest group) |
| `automata` | NFA construction, determinization, minimization and the language solver |
| `optimizer` | the optimizer, with its default options and with every rewrite verified by automata (the PHPStan extension's options) |
| `capture-shape`, `formatter` | reading a capture shape, writing lint reports |
| `generator` | drawing samples of the patterns of `tests/Fixtures/Generator/real-world-patterns.php`: the first sample of each, read and judged, and twenty in a row of each |
| `generator-corpus` | one more sample of a pattern already read, once per pattern of that list: the median over its variants is the cost of a sample |

```bash
composer bench -- --group=automata
```

Three kinds of input:

- **The lint corpus** (`tests/Fixtures/Corpus/lint-expectations.json`): one
  subject runs every pattern of it, so the number is the cost of real code.
- **One case per file** under `tests/Benchmark/data/<group>/<slug>.php`, each
  returning its `pattern`, its `origin` (`synthetic`, `issue #N` or
  `corpus:<where>`) and a `note`. A case of `redos` or `automata` also
  declares the outcome it measures in `expect`: `proven`, `heuristic` or
  `budget_exceeded` for `redos`, `complete` or `guard` for `automata`; no
  other group takes it. A change that moves the case to another outcome
  fails the check below, as the timing would no longer measure the same
  work. A pattern PCRE refuses, kept to time the error path, says so with
  `'invalid' => true`. A pattern that was slow, or that someone reported as
  slow, gets a file here in the same commit as its fix, and the file stays:
  the case is measured from then on. The slug is the case's name in every
  comparison: choose it once.
- **Growth series** (`automata`, `redos`): the same pattern family at growing
  sizes (`a{80}`, `a{160}`, `a{320}`, `a{640}`). How the time grows from one
  size to the next shows the complexity class; every point stays under the
  default resource limits, so a series measures work, not a limit tripping.

Most subjects are cold: the caches are emptied before each measurement,
which is what a linter pays when it sees a pattern once. Subjects ending in
`Warm` keep the caches, as a long-running process does; a subject run over
several revolutions finds the process-wide caches filled after its first
one, and its docblock says so. `benchNoop` in each
class gives the memory floor of the process; subtract it to read a subject's
own memory, and read that figure as coarse.

`phpbench.json` pins the settings that matter (PCRE JIT, OPcache, memory
limit, and Xdebug and PCOV off, which would otherwise skew every number) for
every benchmark process. Where the local `php.ini` loads extensions that
make each PHP process slow to start, `--php-disable-ini` runs the processes
without it, provided `php -n -m` still lists `mbstring`. Compare numbers from
the same machine only.

CI runs every subject once, each variant for one revolution, and fails on a
subject that throws or on a run past its time limit: that job is the gate.
The same run, locally:

```bash
tools/phpbench/vendor/bin/phpbench run --iterations=1 --revs=1 --progress=none --stop-on-error
```

No CI job compares times: the counted benchmarks below measure a change.
To compare the time of two revisions, run a group from the base commit and
then from the change, on the same idle machine:

```bash
tools/phpbench/vendor/bin/phpbench run --group=parser --tag=base
tools/phpbench/vendor/bin/phpbench run --group=parser --ref=base --report=table
```

`tests/Unit/Benchmark/BenchmarkDataTest.php` checks every case file: the real
PCRE engine compiles each pattern (or refuses it, for a case marked
`'invalid' => true`), the library parses it, and every growth series stays
under the limits.

### Counted benchmarks

`tests/Benchmark/Tally/` holds the benchmarks [Tally](https://github.com/phpstan/tally)
counts instead of timing: it runs each case once under a simulation of the
CPU and counts its instructions, its cycles and the memory it allocates.
The counts repeat from run to run, so they are checked like the expected
output of a test, and the `Benchmarks (counted)` job gates on them, every
Monday on 2.x and on a run of the `Benchmarks` workflow by hand. A pull
request does not run it: a change meant to move the counts counts them with
`task tally`, or runs the workflow by hand on its branch, and accepts the
new numbers in the change.
Two kinds of benchmark live there:

- **Growth** (`*GrowthBench.php`): one method per input the library once
  read in quadratic time, read at a base size, twice and four times as
  much, under a complexity class such as `#[Linear('size')]`. Four times
  the input may cost at most 4.4 times the instructions of the base. The
  growth is judged here alone: the tests that time the same inputs read
  one far larger size, once, under a budget of a few seconds, a tripwire
  on every host the suite runs on. A fix that removes a quadratic reading
  adds a method here in the same commit.
- **Expected numbers** (`ValidationBench`, `AnalysisBench`, `LinterBench`):
  the data cases of `tests/Benchmark/data/` and the first patterns of the
  lint corpus, each with the numbers Tally counted written next to it as
  `#[ExpectedFor]`. A case more than 2 % of its instructions, 5 % of its
  cycles (2,000 at least) or 5 % of its memory past its numbers fails the
  job; a case as far below them passes and asks for its new numbers, so
  that a later slowdown back to the old ones does not go unnoticed.
  `ValidationBench::benchValidateKept` allows its cycles 12,000 at least:
  the job counts its two long patterns, which the call hashes again,
  about 9,600 cycles apart on heads that never reach the validation path.

Tally runs on Linux alone, and the counts depend on the PHP build, the
system libraries and the CPU architecture. `task tally` runs the cases in
the official PHP image the CI job runs, at the same digest, with Docker:
on an arm64 host (Apple silicon) it counts as the job does, the
instructions within a few tenths of a percent and the memory to the byte,
so numbers accepted from a local run pass the job.

```bash
task tally                                    # every case
task tally -- --filter=LexerGrowthBench       # the cases whose name holds this
task tally:accept                             # write the counted numbers in
```

When the job fails, its report lists the cases, the command that counts one
of them again, and the commands that download the job's counts and accept
them; `tally accept` reads the counts and rewrites the attributes, on any
host. On an x86_64 host, take the numbers from the job, not from a local
run. Accept new numbers for work the change meant to do, and say why in the
commit. A new image digest (in `benchmarks.yml` and `taskfile.dist.yaml`
alike), a new release of Tally or another PHP setting in `tally.php` moves
every count: make that move in a pull request of its own, with the numbers
its job counted.

### Comparing two revisions on more patterns

A change meant to make the library faster must not change what it says.
Two scripts compare two revisions on as many patterns as you can gather:

```bash
# the distinct patterns of a tree of PHP code: the preg_* calls, or (--literals)
# every string literal that reads as a delimited pattern, the tests' included
php tests/Tools/harvest_patterns.php --out=var/patterns.json path/to/projects
php tests/Tools/harvest_patterns.php --literals --out=var/test-patterns.json tests

# per pattern and per target (the running engine, each PHP version boundary,
# PHP 8.4 on the later PCRE2 releases): tokens, tree, tolerant tree and its
# errors, every field of the validation result
php tests/Tools/behaviour_fingerprint.php --out=var/after.txt fixture var/patterns.json var/test-patterns.json
php tests/Tools/behaviour_fingerprint.php --autoload=../other-checkout/vendor/autoload.php \
    --out=var/before.txt fixture var/patterns.json var/test-patterns.json
diff var/before.txt var/after.txt
```

The harvest reads directories in a fixed order and keeps each pattern once,
where it is first met, so the same code gives the same list on every machine;
`--sample=N --seed=S` draws a reproducible subset. The patterns of
third-party code are not committed: only the corpus fixture is.

## Pattern Info Next to pcre2test

The exact facts of `PatternInfo` (capture count, names, max back reference,
`\C`, the limits, the newline and `\R` conventions) are checked against what
PCRE2 itself reports. `tests/Fixtures/PatternInfo/pcre2test.out` holds the
`/I` output of `pcre2test` for every pattern of
`tests/Fixtures/PatternInfo/patterns.txt`, and
`tests/Integration/PatternInfo/PatternInfoPcre2ParityTest.php` reads it,
block by block, in pattern order.

After adding a pattern to `patterns.txt`, or to check a newer PCRE2,
regenerate the output with a `pcre2test` binary:

```bash
php tests/Fixtures/PatternInfo/generate.php /opt/homebrew/bin/pcre2test
```

The argument is the binary to run, `pcre2test` on the `PATH` when it is left
out. The committed output was written by PCRE2 10.49. The script turns each
PHP modifier into the one PHP passes to PCRE2 (`u` is `utf,ucp`; `S` and `X`
pass nothing) and compiles every pattern with `allow_lookaround_bsk`, as PHP
8.2 to 8.4 do. It exits with 1 when a pattern has a modifier it cannot
convert or when `pcre2test` fails; a pattern PCRE2 refuses shows as a
`Failed:` line, which the test rejects. Every pattern of the file must compile
on PHP 8.4 and be one the library accepts, as the test reads its facts through
`Regex::info()`. Commit `patterns.txt` and `pcre2test.out` together: the test
fails when their counts or their order differ.

## The Transpiler Oracle

The transpiler is checked against the engines it writes for. The group
`transpiler-oracle` runs each pattern of a corpus through `preg_match()`
and, transpiled, through Node's `RegExp`, Python's `re`, Go's `regexp` and
Rust's `regex` crate, on the same subjects, and compares the match and the
groups. It is left out of the default run, needs the four toolchains, and
fails on one missing:

```bash
tools/phpunit/vendor/bin/phpunit --group transpiler-oracle tests/Integration/Transpiler
```

Rust's crate is the one a `Cargo.lock` names, which Cargo builds under
`--locked` into the temporary directory of the system. Three projects under
`tests/Integration/Transpiler/Oracle/` share one program,
`rust/src/main.rs`:

| project | `regex` | `regex-syntax` | `regex-automata` | what runs on it |
|---------|---------|----------------|------------------|-----------------|
| `rust/` | 1.13.2 | 0.8.12 | 0.4.19 | the corpus, written for no release, for 1.10 and for 1.13.2 |
| `rust-1.13.0/` | 1.13.0 | 0.8.11 | 0.4.12 | what a release changes, written for 1.13 |
| `rust-1.9.6/` | 1.9.6 | 0.7.5 | 0.3.9 | what a release changes, written for 1.9 |

The crate reads a pattern with `regex-syntax` and matches it with
`regex-automata`, and what `rustRegexVersion` decides lives in those two.
An older project therefore locks them at the lowest versions its `regex`
asks for, the oldest crates a project locked on that release may run.
`RustLockOracleTest` runs every pattern a release changes on each lock,
written for the release of the lock, and holds it to `preg_match()`; it
also runs them as regex 1.13.2 takes them on the two older locks, where
each must differ on a subject at least.

To add a release, as when a newer `regex` fixes something the transpiler
writes around, or reads a newer Unicode:

```bash
cd tests/Integration/Transpiler/Oracle
cp -r rust-1.13.0 rust-1.14.0           # Cargo.toml and Cargo.lock: the program stays in rust/
# in rust-1.14.0/Cargo.toml: regex = "=1.14.0"
cargo generate-lockfile --manifest-path rust-1.14.0/Cargo.toml
# the lowest versions the Cargo.toml of that regex asks for (0.4.19 and 0.8.12 stand for them here),
# regex-automata first: a newer one asks for a newer regex-syntax
cargo update --manifest-path rust-1.14.0/Cargo.toml -p regex-automata --precise 0.4.19
cargo update --manifest-path rust-1.14.0/Cargo.toml -p regex-syntax --precise 0.8.12
```

Then name the release in `RustRegexRelease`, with what it changes, in the
tables of `RustLockOracleTest`, and in what the
[API reference](reference/api.md) and the README of the transpiler say of
each release; move `rust/Cargo.lock` to the newest crates with
`cargo update --manifest-path rust/Cargo.toml`; and name the locks in the
job of `.github/workflows/tests.yml` that runs the group. A script a newer
Unicode adds is named in `ScriptNames`, with the Unicode version that added
it.

---

## Related Documentation

| Topic           | File                                       |
|-----------------|--------------------------------------------|
| API Reference   | [api.md](reference/api.md)                 |
| Diagnostics     | [diagnostics.md](reference/diagnostics.md) |
| ReDoS Guide     | [guides/redos.md](guides/redos.md)           |
| Architecture    | [architecture.md](architecture.md)         |
| Extending Guide | [extending.md](extending.md)   |

---

## Summary

| Topic         | Key Points                                            |
|---------------|-------------------------------------------------------|
| Configuration | Use `Regex::create()` with validated options          |
| Exceptions    | Catch specific types for precise error handling       |
| JSON Output   | Schema includes stats, results, issues, optimizations |
| Integration   | Build wrappers, visitors, or Symfony integrations     |
| Memory        | Clear caches in long-running processes                |
