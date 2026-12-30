---
description: "Install the PHPRegex CLI and drive it end to end: parse, explain, analyze and lint patterns, with every option, exit code, output format and CI recipe."
head_title: "The regex command: lint and analyze patterns"
---

# CLI Guide

This guide covers PHPRegex's command-line tool and the workflows it enables.
The binary requires PHP 8.1 or later.

<div class="page-filter">
  <label class="visually-hidden" for="page-filter-input">Filter the CLI guide</label>
  <input type="search" id="page-filter-input" data-unit="commands" placeholder="Filter by command, flag or output — e.g. lint, explain, diagram, json" autocomplete="off" spellcheck="false">
  <span class="page-count"></span>
</div>
<p class="page-empty" role="status" hidden>Nothing matches that filter — try a shorter fragment, or press Escape to see the whole page again.</p>

{% include install.html package="php-regex/regex-cli" dev=true %}

Once installed, the binary is `vendor/bin/regex`. Three commands give a first
result in seconds.

## First Commands

### Explain a pattern

`explain` reads a pattern and says what it matches, in plain language:

```bash
vendor/bin/regex explain '/^\d{4}-\d{2}-\d{2}$/'
```

**Output:**
```
PHPRegex {{ site.data.product.version }}

Runtime : PHP 8.4.27
Target  : PHP 8.4.27, PCRE2 10.49 (running PHP)

  [1/2] Pattern
      → /^\d{4}-\d{2}-\d{2}$/

  [2/2] Explanation
      Regex matches
        Anchor: the start of the subject
        Character Type: A digit [0-9], exactly 4 times
        '-'
        Character Type: A digit [0-9], exactly 2 times
        '-'
        Character Type: A digit [0-9], exactly 2 times
        Anchor: the end of the subject, or just before a newline (\n) that ends it
```

The explanation is the one of the release the `Target` line names: under
`i`, `\p{Lu}` is "an uppercase letter" up to PCRE2 10.44 and "a letter of
any case" from 10.45, where `preg_match('/\p{Lu}/i', 'a')` returns 1. A
callout such as `(?C1)` is passed over, since PHP sets no callout function.

`explain`, `compare` and `transpile` print the banner of `lint`, the
`Target` it judges for included, and their verdict as `lint` prints one:
`PASS`, `FAIL` or `WARN`, a `WARN` exiting with 0. Symfony's and Laravel's
`regex:explain`, `regex:compare` and `regex:transpile` print the same lines.

### Analyze a pattern

`analyze` adds a validation pass and the [ReDoS](redos.md) verdict. When a
partial match fails, the engine backtracks: it steps back and tries another
way to match. ReDoS is the risk that a crafted subject makes it backtrack so
many times that PHP gives up:

```bash
vendor/bin/regex analyze '/(a+)+$/'
```

**Output:**
```
PHPRegex {{ site.data.product.version }} by Younes ENNAJI

Runtime   : PHP 8.4.27
Command   : analyze
PCRE      : 10.49
PCRE JIT  : 1
Backtrack : 1000000
Recursion : 100000

  [1/4] Parsing pattern
  Pattern
      → /(a+)+$/
  Parse : OK

  [2/4] Validation
  Valid : yes

  [3/4] ReDoS analysis
  Status     : Exponential backtracking (proven)
  Severity   : CRITICAL (score 10)
  Mode       : THEORETICAL
  Confidence : MEDIUM, the attack is proven but not replayed on PCRE (--redos-mode=confirmed replays it)
  Attack: "a" x n . "!"
  Hotspot:   0-5

  [4/4] Explanation
Regex matches
  Quantified group, one or more times
    Capturing group
      'a', one or more times
    End group
  End quantified group
  Anchor: the end of the subject, or just before a newline (\n) that ends it
```

### Lint a codebase

`lint` scans a directory for the patterns its PHP files pass to `preg_match()`
and the other native calls, and reports each one with a problem. Take a project
whose `composer.json` requires `"php": "^8.2"`, with a slug validator in
`src/Slug.php` whose nested quantifier can backtrack:

```php
<?php

final class Slug
{
    public function isValid(string $slug): bool
    {
        return 1 === preg_match('/^([a-z0-9-]+)+\z/', $slug);
    }
}
```

```bash
vendor/bin/regex lint src/
```

**Output:**
```
PHPRegex {{ site.data.product.version }}

Runtime   : PHP 8.4.27, PCRE2 10.49
Target    : PHP 8.2, PCRE2 10.40 (composer.json require.php); also PHP 8.3, 8.4, 8.4.25, 8.5, 8.5.10
Processes : 10
PCRE JIT  : 1
Backtrack : 1000000
Recursion : 100000

  [1/3] Scanning files
  Scanned 1 files, found 1 patterns.

  [2/3] Analyzing patterns
  [3/3] Suggesting optimizations
  src/Slug.php:7:33
      → /^([a-z0-9-]+)+\z/
    INFO Quantified capturing group 1 "([a-z0-9-]+)" with "+": only the last iteration's capture is retained.
         ↳ Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.
    WARN Nested quantifiers in capturing group 1 "([a-z0-9-]+)" can cause catastrophic backtracking.
         ↳ Consider atomic groups (?>...) or possessive quantifiers — verify the rewrite still matches everything you
           need.


  PASS 1 warnings, 1 infos found, 0 optimizations available.
  Time: 0.09s  Memory: 16 MB  Processes: 1
```

Warnings leave the exit code at 0; a run that finds nothing wrong ends with
`PASS No issues found, 0 optimizations available.` For everything else —
every command, every option, every exit code — start at the
[command overview](#command-overview). `vendor/bin/regex --help` prints that
overview, and `vendor/bin/regex help <command>` shows the options, notes and
examples of one command.

## Other Ways to Install

**Via PHAR (standalone):**

The PHAR needs no PHP project and no Composer:

```bash
# Download the PHAR
curl -Ls https://github.com/php-regex/php-regex/releases/latest/download/regex.phar \
  -o ~/.local/bin/regex
chmod +x ~/.local/bin/regex

# Use it
regex --help
```
{: data-copy="" }

Every release's PHAR is built from its tag by a GitHub Actions workflow, which
attests where it was built. With the [GitHub CLI](https://cli.github.com),
check that the file you downloaded is that build:

```bash
gh attestation verify ~/.local/bin/regex --repo php-regex/php-regex
```
{: data-copy="" }

The release also carries `regex.phar.sha256`, which `regex self-update`
checks before it replaces the PHAR.

**Via Phive:**

A release signed with the project's key also carries `regex.phar.asc`, the
signature [Phive](https://phar.io) checks before it installs the PHAR:

```bash
phive install php-regex/php-regex
```
{: data-copy="" }

Phive asks you to trust the key the first time: accept it only if its
fingerprint is the release key's,
`35F6 CC1E 3F10 AF99 4FE5  F522 D7A2 6CD2 AB19 F97E`. It installs a signed
release only: for a release that carries no `regex.phar.asc`, download the
PHAR as above.

> **Note:** Replace `vendor/bin/regex` with `regex` in every example of this guide if using the PHAR.

---

## Command Overview

PHPRegex CLI provides these commands:

| Command       | Description                                              |
|---------------|----------------------------------------------------------|
| `parse`       | Parse and recompile a pattern                            |
| `analyze`     | Pattern analysis (validation + ReDoS + explanation)      |
| `compare`     | Compare two regex patterns using automata logic          |
| `explain`     | Explain a regex pattern in plain language                |
| `debug`       | Detailed ReDoS analysis with heatmap                     |
| `redos`       | Benchmark regex patterns for ReDoS behavior              |
| `diagram`     | Render the pattern's [AST](../concepts/ast.md) (abstract syntax tree) as a diagram |
| `graph`       | Generate a graph diagram (DOT/Mermaid) of the NFA (nondeterministic finite automaton) |
| `highlight`   | Syntax highlighting (console or HTML)                    |
| `validate`    | Validate pattern syntax                                  |
| `transpile`   | Transpile a PCRE regex to JavaScript (`js`), an HTML `pattern` attribute (`html`), Python (`py`), Go (`go`) or Rust (`rust`); `--python-version=3.11` names the Python it runs on, `--rust-regex-version=1.13.2` the release of Rust's `regex` crate |
| `format`      | Lay a pattern out over lines under `x`, or `--compact` it to one line |
| `generate`    | Draw strings a pattern matches, or `--near-miss` strings it refuses, for test data |
| `lint`        | Lint entire codebase for regex issues                    |
| `lsp`         | Run the [language server](lsp.md) over stdio             |
| `mcp`         | Run the [MCP server](mcp.md) over stdio, for a coding agent |
| `version`     | Display version information                              |
| `self-update` | Update PHAR to latest version                            |
| `help`        | Show help message                                        |

### Global Options

| Option                | Description                       |
|-----------------------|-----------------------------------|
| `--ansi`              | Force ANSI colors                 |
| `--no-ansi`           | Disable ANSI colors; without either, each stream is read on its own (the error lines take the colors of the error output, so `2>errors.log` holds none), a terminal gets colors, a pipe does not, and `NO_COLOR` turns them off, `FORCE_COLOR` on, `TERM=dumb` off, as in Symfony's console (`FORCE_COLOR` from Symfony 7.2 on) |
| `-q, --quiet`         | Silence the output, the warnings and the notes, never the errors: a run that fails still says why in one `Error:` line on stderr, with its exit code, and stdout stays empty (a line feed, a carriage return or an escape character of what the line quotes is spelled, as `\x0A`, so it starts no second line); a machine report (JSON, SARIF, Checkstyle, any but the console's), the one of the error included, or `explain`'s HTML fragment, is still printed |
| `--silent`            | Write nothing, the errors and the reports included, as Symfony's `--silent` does from 7.2 on: the exit code alone says how the run went |
| `--php-version <ver>` | Target PHP version for validation |
| `--pcre-version <ver>` | Target [PCRE2](regex-in-php.md#what-is-pcre) release (the regex engine PHP bundles) for validation, as `10.42` |
| `--locale <name>`      | Target `LC_CTYPE` locale for validation, as `tr_TR.UTF-8` (see [The locale](#the-locale)) |
| `--cache-dir <dir>`    | Keep the Unicode class scans in `<dir>` for the next run (see [Unicode classes between runs](#unicode-classes-between-runs)) |
| `--no-visuals`         | Disable banner and section visuals (aliases: `--no-art`, `--no-splash`) |
| `--help`              | Show help                         |

Options may come before or after the pattern; `--` ends them, so that what
follows is read as the pattern, or as `lint`'s paths, even when it starts with
`-`: `regex lint -- -legacy.php`.

`--format` chooses the rendering. What each command accepts:

- `console`, the rendering for a terminal, is the default of every command
  that takes `--format`, save two: `highlight` defaults to `auto`, which
  picks `console` from the command line, coloured on a terminal and plain in
  a pipe or a file (`--format=html` writes the HTML fragment), and `graph`
  defaults to `dot`;
- `json`: `analyze`, `compare`, `debug`, `explain`, `format`, `generate`,
  `lint`, `redos`, `transpile` and `validate`;
- `github`, `checkstyle`, `junit`, `sarif` and `gitlab`: `lint` only;
- `html`: `explain` and `highlight`;
- `svg`: `diagram`;
- `dot` (the default), `graphviz` or `mermaid`: `graph`.

`parse` prints one rendering and takes no `--format`: giving it one is a
usage error. So is an unknown value, and the error names the values
the command takes. A value is read in any case: `--format=JSON` is `json`.

### Exit Codes

Every command exits with one of three codes:

| Code | Meaning                                                                   |
|------|---------------------------------------------------------------------------|
| `0`  | The command did what it was asked and found nothing wrong                 |
| `1`  | The patterns or the files it judged have a problem, or the run failed: PHP stopping any command with a fatal error (`memory_limit`, a time limit) exits with 1, not PHP's 255 |
| `2`  | The command line or the configuration cannot be used; nothing was judged |

What each command counts as a problem, and everything code 2 covers, is
detailed in [Errors and Exit Codes](#errors-and-exit-codes).

---

## Command Examples

### 1. Parse a Pattern

Parse and show the recompiled pattern:

```bash
# Basic parse
vendor/bin/regex parse '/^[a-z]+@[a-z]+\.[a-z]+$/i'

# Parse with validation
vendor/bin/regex parse '/^hello/' --validate --no-visuals
```

**Output:**
```
  Pattern: /^hello/
  Parse: OK
  Recompiled: /^hello/
  Status: OK
```

---

### 2. Analyze a Pattern

Detailed analysis including validation, ReDoS verdict, and explanation:

```bash
# Analyze email pattern
vendor/bin/regex analyze '/^[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}$/i'
```

**Output:**
```
  [1/4] Parsing pattern
  Pattern
      → /^[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}$/i
  Parse : OK

  [2/4] Validation
  Valid : yes

  [3/4] ReDoS analysis
  Status     : safe (proven)
  Severity   : SAFE (score 0)
  Mode       : THEORETICAL
  Confidence : HIGH, proven for one match attempt

  [4/4] Explanation
Regex matches (with flags: i)
  Anchor: the start of the subject
  Character Class: any character in [ Range: from 'a' to 'z', Range: from '0' to '9', '.', '_', '%', '+', '-' ], one or more times
  '@'
  ...
```

`Valid` says whether PHP accepts the pattern, and nothing more: a valid pattern
may still backtrack. `Status` is the verdict in one line, from `safe (proven)` to
`Exponential backtracking (proven)`; [the ReDoS analysis reference](../reference/redos-analysis.md#what-the-verdict-means)
lists every verdict and what it means. `Confidence` is a level, the
`confidence` of the JSON document, then what it rests on: a proven attack is
`MEDIUM` until PCRE reproduces it. A pattern the analysis did not judge, under
`--redos-mode=off` or past its budget with nothing found, has neither severity
nor confidence. Up to three lines follow:

- `Model:` what the analysis read differently from the pattern as written, as
  a bounded repeat above 16 analysed as unbounded; the proof is about that
  model;
- `Note: analysis budget exceeded, the heuristics decided`;
- `Attack:` the input that drives the worst case, written as PHP would build
  it: `"a" x n . "!"` means `str_repeat("a", $n) . "!"`, any number of `a`
  followed by one `!`.

```bash
vendor/bin/regex analyze '/(a{1,20})+$/'
```

```
  [3/4] ReDoS analysis
  Status     : Exponential backtracking (proven)
  Severity   : CRITICAL (score 10)
  Mode       : THEORETICAL
  Confidence : MEDIUM, the attack is proven but not replayed on PCRE (--redos-mode=confirmed replays it)
  Model: {1,20} at offset 1 analysed as {1,}
  Attack: "a" x n . "!"
  Hotspot:   0-10
```

`--redos-mode=confirmed` replays an exponential attack on the running PCRE,
without the JIT (PCRE2's just-in-time compiler, enabled by default in PHP),
and says at which length `preg_match()` gives up:

```bash
vendor/bin/regex analyze '/(a+)+$/' --redos-mode=confirmed   # exits 1
```

```
  [3/5] ReDoS analysis
  Status     : Exponential backtracking (proven)
  Severity   : CRITICAL (score 10)
  Mode       : CONFIRMED
  Confidence : HIGH, the attack is proven and PCRE reproduced it
  Attack: "a" x n . "!"
  Replayed on PCRE2 10.49: preg_match fails from length 17 (backtrack_limit 100000, JIT off).
  Hotspot:   0-5

  [4/5] Confirmation
  Confirmed: yes
  Evidence:  backtrack_limit
  Samples:   len=17 avg=1.25ms
  JIT:       0
  Backtrack: 100000
  Recursion: 10000
```

The confirmation adds a step, so the steps are numbered out of five. The
evidence line names the limit PCRE hit and the JIT setting it ran under; only
an exhausted backtrack limit counts as reproduced. When the engine does not
fail, as for `/(?:.|\s)*?;/s`, the line reads `Not reproduced on PCRE2 10.50
(PCRE's optimisations defuse it).`; when the replay reaches its recursion
limit first, as for `/^(?:a|[^b])+b/`, it reads `Not reproduced on PCRE2 10.50:
the replay stops at its recursion_limit 10000 first, at length 5000.` In both
cases the confirmation reads `Confirmed: no`, the confidence stays `MEDIUM`,
and the command exits with 0. A polynomial verdict is never replayed.

`--format=json` prints the same verdict under `redos`, with `complexity`,
`degree`, `proof`, `witness`, `replayed`, `abstractions`, `target`, `runtime`
and `analysis_version` next to `severity`, `score` and the other keys (every key is in the
[JSON output reference](../reference/json-output.md#redos-analysis-redos_analysis)):

```bash
vendor/bin/regex analyze '/(a+)+$/' --format=json
```

```json
"redos": {
    "severity": "critical",
    "score": 10,
    "mode": "theoretical",
    "confirmed": false,
    "confidence": "medium",
    ...
    "confirmation": null,
    "complexity": "exponential",
    "degree": null,
    "proof": "proven",
    "witness": {
        "prefix": "",
        "pump": "a",
        "suffix": "!",
        "call": "with_matches",
        "min_repetitions": 0,
        "min_repetitions_under_jit": 0
    },
    "replayed": null,
    "abstractions": [],
    "target": {
        "php": "8.4.26",
        "pcre": "10.49",
        "locale": "C"
    },
    "runtime": {
        "php": "8.4.26",
        "pcre": "10.49"
    },
    "analysis_version": "2"
},
```

---

### 3. Debug (Deep ReDoS Analysis)

Show detailed ReDoS analysis with heatmap. `debug` reads the ReDoS mode and
threshold of `regex.json` when there is one; the options win:

```bash
# Analyze dangerous pattern
vendor/bin/regex debug '/(a+)+$/'
```

**Output:**
```
  [1/1] Heatmap
  Pattern:    /(a+)+$/
               ^^^^^
  Status:    Exponential backtracking (proven)
  Severity:  CRITICAL (score 10)
  Mode:      THEORETICAL
  Confidence: MEDIUM, the attack is proven but not replayed on PCRE (--redos-mode=confirmed replays it)
  Culprit:    (a+)+
  Hotspots:   1
  Attack: "a" x n . "!"
  Input:      "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa!" (auto)
```

The carets under the pattern mark the hotspot. The pattern line, the error
and a message quoting the pattern spell a control character as
`regex highlight` does (`/x(\x1B|\x1B)+$/`), the carets under the hotspot
as it is shown, counted in the columns the terminal shows: `é` takes one,
`中` two. A pattern proven safe, as
`/a+/`, gets no carets, no `Hotspots:`, `Culprit:` or `Trigger:` line, no
`Findings` step and no generated `Input:` (one given with `--input` is still
shown): the proof settles the verdict, and the analysis carries nothing of
the heuristics. Nor is an `Input:` generated for an attack longer than 64 KiB,
as that of `/<[\w-]+[^>]*>/`. A proven risk marks the loop its attack pumps, the one
hotspot and the culprit, and leaves out the heuristics' `Trigger:` line and
`Findings` step: `(a+)+`, whose rounds split the run of `a`. With
`--redos-mode=confirmed`, the `Replayed on …` or `Not reproduced on …` line
follows the attack, a `Confirmation` step follows the heatmap, and the
exit code follows the same rule as `analyze`.

---

### 4. Diagram (AST Visualization)

Render a text diagram of the pattern structure (`--format=console`, the default):

```bash
vendor/bin/regex diagram '/^[a-z]+@[a-z]+\.[a-z]+$/i' --no-visuals
```

**Output:**
```
Regex (flags: i)
\-- Sequence
    |-- Anchor (^)
    |-- Quantifier (+, greedy)
    |   \-- CharClass
    |       \-- Range
    |           |-- Literal ('a')
    |           \-- Literal ('z')
    |-- Literal ('@')
    |-- Quantifier (+, greedy)
    |   \-- CharClass
    |       \-- Range
    |           |-- Literal ('a')
    |           \-- Literal ('z')
    |-- Literal ('.')
    |-- Quantifier (+, greedy)
    |   \-- CharClass
    |       \-- Range
    |           |-- Literal ('a')
    |           \-- Literal ('z')
    \-- Anchor ($)
```

A quantifier is labelled with the greed it has where it stands: under the
`U` flag or after `(?U)`, `a+` is `lazy` and `a+?` is `greedy`.

Render SVG (prints XML to stdout):

```bash
vendor/bin/regex diagram '/^[a-z]+@[a-z]+\.[a-z]+$/i' --format=svg
```

Write SVG to a file:

```bash
vendor/bin/regex diagram '/^[a-z]+@[a-z]+\.[a-z]+$/i' --format=svg --output=graph.svg
```

Nothing is printed: the SVG goes to the file.

---

### 5. Highlight (Syntax Coloring)

**Console output:**

```bash
vendor/bin/regex highlight '/^[a-z]+@[a-z]+\.[a-z]+$/i'
```

The pattern is shown as it is written, its delimiters and modifiers included,
on as many lines as it is written on: a comment under `x` stays a comment. The
structure is coloured, the literal text keeps the terminal's colour. A control
character, a comment's included, never reaches the terminal raw: it is spelled
as an escape in the pattern's mode (`\x1B`, `\r`, per byte without `u`,
`\x{202E}` under it), a tab and a newline staying as they are, and a backslash
before a raw control stays one escape (`/a\x1Bb/`). An error that quotes the
pattern spells it the same way, on stderr as in the `title` of the HTML.

The colours follow the terminal: 24 bits where `COLORTERM` is `truecolor` or
`24bit`, 16 under `TERM=dumb`, 256 otherwise, none under `NO_COLOR` or
`--no-ansi`. `--theme=light` writes them for a light background and
`--theme=dark` for a dark one; `--theme=auto`, the default, reads `COLORFGBG`
and takes the dark theme without it. Another value is a usage error, exit code
2.

An invalid pattern is shown too, on stdout, the token where it fails marked.
A pattern that does not parse, as `/a(b/`, has its error on stderr and exits
with 1. One that parses but the target refuses, as `/x(?<=a*)b/` and its
lookbehind of no bounded length, writes nothing on stderr and exits with 0:
the marked token says why in its `title` under `--format=html`, and
`regex validate` prints the error.

**HTML output:**

```bash
vendor/bin/regex highlight '/^hello$/' --format=html --no-visuals
```

**Output (HTML):**
```html
<span class="rx"><span class="rx-delimiter">/</span><span class="rx-anchor">^</span>hello<span class="rx-anchor">$</span><span class="rx-delimiter">/</span></span>
```

The classes are those of `Regex::highlight()`, which `Regex::highlightStylesheet()`
colours (see [the API reference](../reference/api.md)).

---

### 6. Validate Pattern

Check pattern syntax:

```bash
# Valid pattern
vendor/bin/regex validate '/^[a-z]+$/' --no-visuals

# Invalid pattern (unbounded lookbehind)
vendor/bin/regex validate '/(?<=a+)b/' --no-visuals
```

**Valid Output:**
```
  Pattern: /^[a-z]+$/
  Status: OK
```

**Invalid Output:**
```
  Pattern: /(?<=a+)b/
  Status: INVALID
  Lookbehind is unbounded. PCRE requires a bounded maximum length.
Line 1: (?<=a+)b
        ^
```

**Not analyzed** (a pattern past one of the library's own limits, which PCRE
may compile: no verdict, exit code 1):
```
  Status: NOT ANALYZED
  Regex pattern exceeds the maximum length of 100000 bytes, delimiters and modifiers included.
  A limit of this library, not of PCRE: raise the "max_pattern_length" option to analyze the pattern.
```

**As JSON** (`--json` or `--format=json`): the pattern and its validation
object, the same document for a valid and an invalid pattern, told apart by
the exit code; see the [JSON output reference](../reference/json-output.md#validate).
```bash
vendor/bin/regex validate '/(a/' --json
```

---

### 7. Lint Your Codebase

Scan PHP files for regex patterns and issues:

```bash
# Lint src directory
vendor/bin/regex lint src/

# Lint with verbose output
vendor/bin/regex lint src/ -v

# Lint with JSON output (CI/CD)
vendor/bin/regex lint src/ --format=json

# Lint with GitHub Actions format
vendor/bin/regex lint src/ --format=github

# Exclude directories
vendor/bin/regex lint src/ --exclude=vendor --exclude=tests

# Lint a script without the .php suffix
vendor/bin/regex lint bin/console
```

A directory is walked for its `.php` files, templates such as `.blade.php`
left out. A file named as a path is read as PHP whatever its suffix, as PHP
runs a script it is given.

#### Patterns Behind a Wrapper

Not every pattern reaches PCRE through `preg_match()`. Codebases that route
them through composer/pcre, nette/utils, an assertion library or a helper of
their own would otherwise be reported as having fewer patterns than they hold,
or none at all.

Besides the `preg_*` functions, the lint always reads the other native calls
that compile a delimited pattern: `new RegexIterator($iterator, $pattern)` and
`new RecursiveRegexIterator(...)` (the pattern second), and `filter_var()` or
`filter_input()` with `FILTER_VALIDATE_REGEXP`, whose `regexp` option is read
when the filter is that constant and the options are an array written in the
call.

The libraries are presets, named after their Composer package. Every preset is
read by default:

| Preset               | Recognised calls                                                                                                          |
|----------------------|---------------------------------------------------------------------------------------------------------------------------|
| `composer-pcre`      | the static methods of `Composer\Pcre\Preg` and `Composer\Pcre\Regex`                                                     |
| `nette-utils`        | `Nette\Utils\Strings::match`, `matchAll`, `split`, `replace` (the pattern second; a `utf8` of `true`, by name or in its place, adds `u`)  |
| `spatie-regex`       | `Spatie\Regex\Regex::match`, `matchAll`, `replace`                                                                        |
| `illuminate-support` | `Illuminate\Support\Str::match`, `matchAll`, `isMatch`, `replaceMatches`                                                  |
| `phpunit`            | `assertMatchesRegularExpression`, `assertDoesNotMatchRegularExpression`, `matchesRegularExpression`, `expectOutputRegex`, `expectExceptionMessageMatches`, `expectUserDeprecationMessageMatches`, and PHPUnit 9's `assertRegExp`, `assertNotRegExp` |
| `webmozart-assert`   | `Webmozart\Assert\Assert::regex`, `notRegex`, and their `nullOr` and `all` forms (the pattern second)                       |
| `beberlei-assert`    | `Assert\Assertion::regex`, `notRegex`, and their `nullOr` and `all` forms (the pattern second)                              |
| `symfony-validator`  | `new Regex(...)` and `#[Regex(...)]` of `Symfony\Component\Validator\Constraints`: `pattern`, never `htmlPattern`         |

```bash
# Every preset, the default
vendor/bin/regex lint src/

# Exactly these presets
vendor/bin/regex lint src/ --interop=composer-pcre,phpunit

# No wrapper preset: the native calls (preg_*, RegexIterator, filter_var()) stay
vendor/bin/regex lint src/ --no-interop
```

Naming presets, on the command line or in `extraction.interop`, turns off the
ones you do not name, including any preset a later release adds; there is no
way to say <q>every preset but one</q> other than listing the others. To turn every
preset off, pass `--no-interop` or set `extraction.interop` to `[]`. The native
calls are still read, and so are the functions you name with
`--pattern-function` or `extraction.functions`, and the Twig templates, which
`--no-twig` leaves out.

A name that is no preset is a configuration error, exit code 2, that names the
preset it most likely means: left out, it would leave a list that reads fewer
calls than meant, and no wrapper preset at all when it was the only one.

```
Error: Unknown extraction preset "laravel-str" in --interop: did you mean "illuminate-support"?
Error: Invalid "extraction.interop" in /app/regex.json: unknown preset "laravel-str"; did you mean "illuminate-support"?
```

`regex debug` reads `regex.json` too, and stops on the same error.

A warning or an error on stderr is one line: a line break, a tab or a
control character it quotes from `regex.json` or the command line is
written `\xHH` (`\x0A`, `\x1B`), and a character that moves or hides text,
such as U+2028, `\x{2028}`, so that a value cannot open a line of its own,
a `::error::` workflow command included. The `error` of `--format=json`
keeps the text as found: JSON escapes it already.

Wrappers are matched on their fully qualified name, using the file's `use`
statements: a class of your own named `Preg` is left alone, and so is a
subclass of an assertion class (`class Assert extends \Webmozart\Assert\Assert`
called as `App\Assert::regex()`). A class is never looked up in the global
namespace as a fallback: in `namespace App`, `new RegexIterator(...)` without a
`use` or a leading `\` is not read, as PHP would not find the class either.
PHPUnit's methods are the exception: their names are PHPUnit's own, so they
are read by name, on `$this->`, `self::`, `static::` and `parent::`, on
`PHPUnit\Framework\Assert::` and `PHPUnit\Framework\TestCase::`, and as the
functions of `PHPUnit\Framework`, in any class, a test case or not. A named
argument is read under the name the library gives the parameter, case
included, as PHP compares it: `expectOutputRegex(expectedRegex: '/.../')`,
`Assert::regex(pattern: '/.../', value: $v)`; `preg_match(PATTERN: '/.../')`
is not read. nette/utils' `utf8` is read by name or in its place (sixth for
`match()` and `split()`, seventh for `matchAll()` and `replace()`): `true`
adds `u`, `false` adds nothing, and anything else, a spread included, leaves
the pattern's flags unknown, so the pattern is not read.

##### Patterns held in a constant, a variable or a property

A pattern argument that names a value the same file proves is read:

```php
final class Slug
{
    private const PATTERN = '/^[a-z0-9-]+$/i';

    public function isValid(string $slug): bool
    {
        return 1 === preg_match(self::PATTERN, $slug);
    }

    public function split(string $text): array
    {
        $separator = '/(\s+)+$/';

        return preg_split($separator, $text);
    }
}
```

- **Constants**: `self::X`, and `ClassName::X` of a class declared in the
  same file or in another file of the project (see below), its name resolved
  through the `use` imports; `static::X` only when
  the class or the constant is `final`, as a subclass may redeclare it; a
  namespace `const X`, or a `define('X', value)` with a literal name and these
  two arguments only (a `define()` written otherwise, with named arguments, a
  third argument or a name that is no quoted literal, is not read); an
  unqualified name tried in the namespace, then globally; the backing value
  of an enum case through `->value` (`Kind::Re->value`, `self::Re->value` in
  the enum's own methods), never the case itself or its `->name`. A constant
  built from other constants (`'/'.self::PART.'/'`, `self::Re->value`) is
  folded, up to 32 constants deep; a cycle reads nothing, and neither does a value folded past 64 KiB. A
  constant holding an integer is folded as the text PHP makes of it
  (`'/^\d{1,'.self::MAX.'}$/'`), and one whose value is a ternary or a `??`
  gives each value it may take; a ternary on the literal `true` or `false`
  gives the arm it takes, as PHP does. A
  constant array feeds `preg_replace()` its values and
  `preg_replace_callback_array()` its keys, and Symfony's `Regex` its
  `pattern` option alone. A `define()` or a global `const` of a name PHP
  already defines, `PHP_EOL` say, is not read: PHP keeps its own value
  (three of those are read with the values PHP gives them, see
  [Constants of the platform](#constants-of-the-platform)).
- **Local variables**: a variable of the function body whose every assignment
  that may reach the call is a literal, a concatenation of literals, a
  constant the file proves, another such variable (`$b = $a`), or a ternary,
  a `??` or a `match` over them; each of those literals is a pattern the call may
  receive. An assignment another one replaces on every path to each read
  is none of them: `$re = '/a/'; $re = '/b/'; preg_match($re, ...)` reads
  `/b/`, the later one a statement of the body or of the block of braces
  the read stands in; one in a branch or a loop of its own leaves the
  earlier value among those read. An assignment written after the
  variable's last read as a pattern
  never reaches it, unless a loop (`for`, `foreach`, `while`, `do`) holds
  both or the body has a `goto`: `$type = 'int'` after `preg_match($type,
  ...)` is not read. A `for`, `foreach` or `while` whose body is a control
  structure without braces counts as holding the whole function body; a `do`
  ends at its `while`, whatever its body is. The variable is
  not read when it may hold anything else: a parameter, a reference (`=&`),
  a compound assignment (`.=`, `??=`), `global`, `static`, a destructuring,
  a `catch` target, a `foreach` target (but the one of a `foreach` over
  literals, see [Patterns chosen among several](#patterns-chosen-among-several)),
  `unset()`, `++` or `--`, a `yield` in a
  generator that returns by reference (`function &gen()`), or the variable
  passed to any other call, as `preg_match()`'s `$matches`; `preg_quote()`,
  `sprintf()`, `implode()`, `join()`, `str_starts_with()`, `str_ends_with()`,
  `str_contains()`, `strpos()`, `substr()` and `strlen()` take their
  arguments by value, and leave it read. A function body
  that writes `$$name`, or calls `extract()`, `compact()`, `eval()`,
  `include`, or `parse_str()` or `mb_parse_str()` with a single argument
  (which writes the variables of the scope on PHP 7), has none of its
  variables read; a callable taken from one of them, `extract(...)`, writes
  nothing, as PHP refuses to call them dynamically. A variable does not cross into a closure.
  One at file level, outside any function, is a global: whatever runs
  between its assignment and the call that reads it may give it another
  value, and PHP runs code where the file writes no call (a magic method,
  an autoloader, a destructor). It is read when its assignment is a
  statement of its own and nothing stands between the two but assignments
  of literals to other variables, comments, and `if` conditions that
  compare such values: `$pattern = '/^\d+$/'; if (preg_match($pattern, $line)) {`
  is read; a call, a `new`, an `echo`, a property or an array access, a
  loop or a declaration between them leaves it unread. Nor is it read
  when the file holds an `include`, a `require`, `eval()`, `extract()`,
  `compact()`, `$$name`, `global`, `$GLOBALS` or `declare(ticks=1)`.
- **Properties**: `$this->p` with a literal default, `private` (in a `final`
  class, or a `final` property) or `protected` (in a `final` class that
  extends none), in a class using no trait the file does not declare,
  neither static nor promoted nor
  hooked, and whose name is never written in the file, on any object; a
  by-reference `foreach` over `$this->p`, or `$x->p`, writes it too. Nor is
  any property of a class whose body may write them all at once: a
  by-reference `foreach` over `$this`, a variable or any other expression but
  a literal array or a named property, or `$this` passed to a call; and no
  property of any class of the file when `array_walk()` or
  `array_walk_recursive()` walks anything but a literal array. A public
  property can be given another value where this file cannot see it, a
  protected one by a subclass or a parent class, and any one by a trait of
  another file; a private one of a class that may be extended is left out as
  well, a rule deliberately stricter than PHP, which lets no subclass write it.
  In a closure or an arrow function, which `Closure::bind()` may give another
  class, `$this->p` is not read, and `self::X` or `static::X` is read only
  where the closure cannot be bound again: every closure around the call is
  written as an argument of one of the PHP functions that call it
  themselves, `array_map()`, `array_filter()`, `array_reduce()`,
  `array_walk()`, `array_walk_recursive()`, `array_find()`,
  `array_find_key()`, `array_any()`, `array_all()`, `usort()`, `uasort()`,
  `uksort()`, `array_udiff()` and `array_uintersect()` with their `_assoc`
  and `_uassoc` forms, `array_diff_ukey()`, `array_diff_uassoc()`,
  `array_intersect_ukey()`, `array_intersect_uassoc()`,
  `preg_replace_callback()`, `call_user_func()`, `call_user_func_array()`
  and `iterator_apply()`. A closure kept in a variable first, or passed to a
  method or to any other function, is not followed, and neither is one
  passed to a function of the project that takes one of these names in the
  namespace of the call.
  Writes the file does not show are not seen: those of another file, of
  Reflection, of `Closure::bind()`, or of `array_walk()` on the object from
  another scope. The default is still linted, as one of the values the
  property holds.

A pattern read through a name is reported once, where its literal is written,
whatever the number of calls that use it: `regex lint` points at the line of
`private const PATTERN`, and the JSON report gives the first call as `source`
and the way it reached the literal as `location`, `via self::PATTERN` (see the
[JSON output reference](../reference/json-output.md#result-lintresults)). Each
of those calls that looks for every match, `preg_match_all()` or `preg_split()`
for instance, still gets the search cost of its own loop there, one
`regex.lint.redos.search` for each such function. The console shows it under
the pattern:

```
  app/Slug.php:14:22
      → /(\s+)+$/
     ↳ via $separator
```

A pattern assembled at the call, `preg_match('/'.self::PART.'/', $s)`, is
reported at the call. To silence a pattern read through a name,
put `@regex-ignore` on the line of its declaration: a marker on the call does
not reach it.

##### Patterns built from parts

A pattern put together where it is used is read when each of its parts is:

```php
final class Version
{
    private const MAJOR = 2;
    private const MAX_DIGITS = 4;

    public function isTag(string $tag): bool
    {
        $number = '\d{1,' . self::MAX_DIGITS . '}';

        return 1 === preg_match("/^v($number\.)+$number$/", $tag);
    }

    public function isBranch(string $name): bool
    {
        return 1 === preg_match(sprintf('/^(%s)+-%d\.x$/', implode('|', ['feature', 'fix']), self::MAJOR), $name);
    }
}
```

```
  app/Version.php:12:33
      → /^v(\d{1,4}\.)+\d{1,4}$/
    INFO Quantified capturing group 1 "(\d{1,4}\.)" with "+": only the last iteration's capture is retained.
         ↳ Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.

  app/Version.php:17:33
      → /^(feature|fix)+-2\.x$/
    INFO Quantified capturing group 1 "(feature|fix)" with "+": only the last iteration's capture is retained.
         ↳ Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.
```

- **A concatenation** of literals, constants, properties and local
  variables. A variable is followed when one assignment written before the
  call reaches it, as `$number` above. With two, one in an `if` and one in
  its `else` say, the pattern is not read: nothing in the file tells which
  value meets which piece. The same variable passed alone is read, each of
  its literals being a pattern of its own. An assignment written in a
  branch counts as the others do: the path that leaves the variable
  undefined, where PHP raises a warning and joins an empty string, is not
  followed.
- **An interpolated string or a heredoc**: `"$x"`, `"{$x}"`, `"${x}"`,
  `"$this->p"`, `"{$this->p}"`, `"$a[key]"` and `"{$a['key']}"`, each read
  by the rules of the variable, the property or the array it names, and
  the rest of the string as PHP decodes it (`\t`, `\$`, `\x41`). Any other
  expression between the braces, a method call say, is a part built at run
  time.
- **An integer**, written in the call or held in a constant or a variable,
  reads as PHP prints it: `'/^\d{' . 3 . '}$/'` is `/^\d{3}$/`. A float, a
  boolean or `null` is not read.
- **`sprintf()`** whose format is a literal or a constant holding no
  directive but `%s`, `%d` and `%%`, numbered or not: `%1$s` takes the
  first argument, and a directive without a number the next argument no
  such directive took yet, as PHP counts them. A `%d` takes an integer; an
  argument no directive takes is ignored, as PHP ignores it. A padding
  (`%05d`, `%1$5s`), a named or a spread argument, an argument missing, or
  one that takes several values and fills two directives leaves the call
  unread, and so does `vsprintf()`.
- **`implode()` and `join()`** of an array of literals, written in the call
  or held in a constant, with a literal separator or none.

One part may take several values: a ternary, a `match`, the target of a
`foreach` over literals, a variable assigned one of these, a
[constant of the platform](#constants-of-the-platform). The call then
receives one pattern per value, each of them linted, 32 at most: past
that number nothing is read. Two such parts in one pattern, or the same
variable written twice, would give combinations the code may never build
(`$open` and `$close` set together in each branch of an `if`), so the
pattern is not read.

##### Patterns chosen among several

```php
final class Tags
{
    private const RULES = ['/^v\d+$/', '/^(\d+\.)+\d+$/'];

    public function isVersion(string $tag, bool $strict): bool
    {
        return 1 === preg_match($strict ? '/^v\d+\.\d+\.\d+$/' : '/^v?\d+(\.\d+)*$/', $tag);
    }

    public function isKnown(string $tag): bool
    {
        foreach (self::RULES as $rule) {
            if (1 === preg_match($rule, $tag)) {
                return true;
            }
        }

        return false;
    }
}
```

Each of the four literals is linted, where it is written:

```
  app/Tags.php:5:40
      → /^(\d+\.)+\d+$/
     ↳ via $rule
    INFO Quantified capturing group 1 "(\d+\.)" with "+": only the last iteration's capture is retained.
         ↳ Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.

  app/Tags.php:9:66
      → /^v?\d+(\.\d+)*$/
    INFO Quantified capturing group 1 "(\.\d+)" with "*": only the last iteration's capture is retained.
         ↳ Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.
```

- **A ternary, `?:`, `??` or a `match`**, written in the call or assigned
  to a variable: each arm is a pattern. `A ?: B` and `A ?? B` over a
  constant give what PHP gives: `self::A ?? '/b/'` is `self::A` alone, and
  `self::A ?: '/b/'` too unless `A` is `''` or `'0'`. Over a variable the
  right side is always kept beside the values of the left one, as no file
  proves a variable assigned on every path. An arm that is `false`, `true`
  or a number is passed over. An arm that is `null`, or one the file does
  not prove (a parameter, a call, a `throw`), leaves the whole argument
  unread: none of its arms is linted. They are read one inside another 32
  levels deep, `A ?? B ?? C` being `A ?? (B ?? C)`; an arm written deeper
  is not read. A ternary written after another without parentheses
  (`$a ? '/x/' : $b ? '/y/' : '/z/'`) is not read either: PHP 8 refuses
  it and PHP 7 reads the two from the left. `A ?: B ?: C`, which means
  the same both ways, is read.
- **An array of patterns held in a local variable** feeds `preg_replace()`,
  `preg_replace_callback()` and `preg_filter()` its values, as a constant
  array does. `preg_replace_callback_array()` reads its keys from a
  constant array only.
- **The target of a `foreach`** over an array of literals, written in the
  loop, held in a local variable or in a constant: the value target is each
  value, the key target each key. A `foreach` by reference, a target
  assigned again in the loop, a target read after the loop and a `foreach`
  over a property are not read.
- **An item of such an array**, `$map['word']`, `$list[0]` or
  `self::MAP['word']`: that item under a literal key, each value of the
  array under any other key, nothing under a key the array does not hold.
  An item may be missing, so its fallback is kept beside the values:
  `self::MAP[$type] ?? '/^\w+$/'` is each value of `MAP` and `/^\w+$/`.

##### Values a condition rules out

A value the code tests before the call, and which fails the test, never
reaches the call, and is not linted. This list holds names beside one
pattern, and only the pattern reaches `preg_match()`:

```php
final class Providers
{
    private const KNOWN = ['Debian', 'Fedora Project', '|^Remi\'s RPM repository|'];

    public function isKnown(string $provider): bool
    {
        foreach (self::KNOWN as $known) {
            if ($provider === $known || ($known[0] === '|' && preg_match($known, $provider))) {
                return true;
            }
        }

        return false;
    }
}
```

`|^Remi's RPM repository|` is linted; `Debian` and `Fedora Project`, which
`preg_match()` never receives, are not reported as patterns without
delimiters.

The lint reads a condition PHP evaluates on the value alone. Its operands
are the variable, one byte of it (`$known[0]`, `$known[-1]`), strings,
integers, `true`, `false` and `null`, and `str_starts_with()`,
`str_ends_with()`, `str_contains()`, `strpos()`, `substr()` and `strlen()`
called by their name with such operands. It compares them with `===` and
`!==`, with `==` and `!=` between two strings, two integers or two booleans,
and with `<`, `<=`, `>` and `>=` between two integers, and joins the
comparisons with `!`, `&&`, `||`, `and` and `or`. The condition holds over
the right operand of `&&` and `and` (where the left one holds) and of `||`
and `or` (where it fails), over the branches of an `if`, an `elseif` and an
`else`, the conditions of the `elseif` after it included, and over the rest
of a block after an `if` whose body only returns, throws, continues, breaks
or exits. With `nikic/php-parser` installed, the lint also reads it on the
branches of a ternary and of `?:`, on the arms of a `match` and in the
alternative syntax (`if (...): ... endif;`); the tokenizer, which reads the
files otherwise, does not, and keeps every value there. A variable of the
file level is read by the same rules, where the lint reads it at all (see
**Local variables** above).

Any other condition keeps every value: a comparison with a parameter or
with a constant, a cast, a concatenation, an ordering of texts (`$p < 'q'`),
`<=>`. So does one PHP 7 and PHP 8 do not evaluate alike: `substr()` past
the end of the value, `strpos()` of an empty needle, `==` between texts
holding a digit (`"1 " == "1"` holds on PHP 8 only). So do `substr()`,
`strpos()` and `strlen()` of a value past ASCII, which
`mbstring.func_overload` reads by character on PHP 7, and an empty needle
given to `str_starts_with()`, `str_ends_with()` or `str_contains()`, which
some functions of those names written for PHP 7 never find. A condition that
passes the variable to any other function (`self::isRegex($p)`,
`ctype_alpha($p)`) leaves the variable unread, as every call it is passed
to does: the function may take it by reference. The variable must keep, up
to the call, the value the condition saw: an assignment of it anywhere in
the stretch the condition rules, even after the call (a loop there may run
it first), the head of a `foreach` that assigns it, a `goto` in the
function body, or a loop whose body is a control structure without braces
keeps every value. A value the condition lets through is linted as before,
a valid pattern or not, and no value is left out because the others are
patterns: `foreach (['/a/', 'b'] as $p) { preg_match($p, $s); }` still
reports `b`.

##### Constants of another file

A class constant, or a backed enum case, of another file of the project is
read as one of the same file is: `preg_match(Patterns::EMAIL, $s)` reads the
`EMAIL` of `App\Patterns` wherever the project declares it. The constants
of every file under the configured `paths` (and under the paths named on the
command line) are read once before the patterns, in the same pass as the
`#[RegexPattern]` declarations, and the libraries of `vendor/` give theirs
for the classes the project does not declare. The pattern is reported once,
at its literal, in the file that writes it, with the first call that reads
it as its `source` and `via Patterns::EMAIL` as its `location`; a marker on
the line of the literal silences it, and a version guard around its class
narrows it, as the guards of the reading file do not. The rules of the file apply across
files: a value holding a variable, a property or an expression the file
cannot fold is not read, `static::X` needs a `final` class or constant, a
constant built from constants of other files is folded, 32 constants deep
at most. A class the project declares in two files, in a fixture or a stub
say, is ambiguous: nothing is read through it.

A literal several calls read, each with the modifiers it adds, is judged
once for each reading: `/^[0-9]+$/` for `preg_match(self::RE, $s)`, and
`/^[0-9]+$/u` for Nette's `Strings::match($s, self::RE, utf8: true)`. It is
one text to edit, so an optimization is suggested only when every call the
run reads would read the same new literal. Here none is: under `u`, `\d`
matches digits `[0-9]` does not. The same holds for the text the patterns of
one argument share: the `[0-9]` of `'/^[0-9]+'.($u ? '\p{L}$/u' : '$/')` is
left as it is. When the readings disagree nothing is suggested, not even the
part of a rewrite that would suit them all.

Nothing is suggested either for a literal that a call reads in one of these
ways:

- its modifiers are known only when the code runs:
  `Strings::match($s, self::RE, utf8: $u)`, or a spread that may hold them,
  `Strings::match($s, self::RE, ...$options)`;
- its function is known only when the code runs: `$m($s, self::RE)`,
  `[$class, $m]($s, self::RE)`;
- the literal is one part of its pattern: `preg_match(self::RE.'u', $s)`. The
  joined pattern gets its own suggestion, at the call. To apply it is to edit
  the parts, so look at what else reads them.

The default of a parameter, `function find($s, $re = self::RE)`, is compared
as one more reading: the function may be called without that argument. So is
the value a `static` variable starts with.

The run compares the calls it can follow. Look for the others before you
apply a suggestion to a constant other code reads:

- a call in a file the run does not lint, or in a file that names none of the
  functions the run reads patterns from;
- a call of a function or a method the run does not know, as
  `$this->find(self::RE, $s)`;
- a call that takes the constant from a place the run does not follow: a
  property or an array item the code sets, a variable a closure reads, what a
  cast gives, `(string) self::RE`, or what a function returns,
  `trim(self::RE)` and `constant('P::RE')` included.

A class reads the constants it inherits: `self::RE`, `static::RE` of a
`final` class, `Child::RE` and `parent::RE` go up the classes it extends,
in the file or in another file, to the first one that declares `RE`, and
read its value as that class does: a `self::` written in the parent's
value names the parent. Nothing is read when a class on the way declares
`RE` with a value its file does not prove, when that constant is private
(PHP passes it on to no other class), or when a class on the way
implements an interface or uses a trait, either of which may give the
name too. A class of another file is followed only when that file declares
a constant.

A `const` or a `define()` outside a class is read from another file too,
`preg_match(SLUG, $s)` or `preg_match('/^'.PART.'$/', $s)`, by the name PHP
resolves: in the namespace of the call, then globally, or through a
`use const`. The project must declare the name once, at the top level of
its file: one declared in two files, in a function, under a condition
(`if (!defined('SLUG')) { define('SLUG', '...'); }`) or after a `return` of
its file is not read from another file, and neither is a `define()` that
reaches a function of that name the namespace declares. The libraries of `vendor/` give theirs for the names the
project does not declare.

The language server reads the constants of another file as well, and
reports the pattern at the argument naming it (see
[the language server guide](lsp.md)).

##### Constants of the platform

`DIRECTORY_SEPARATOR`, `PHP_EOL` and `PATH_SEPARATOR` have one value on
Windows and another elsewhere: `\` or `/`, `"\r\n"` or `"\n"`, `;` or `:`.
A pattern built with one of them is read as two patterns, one per value,
and both are linted:

```php
final class Path
{
    public function segments(string $path): array
    {
        return preg_split('~' . DIRECTORY_SEPARATOR . '~', $path);
    }
}
```

```
  app/Path.php:7:27
      → ~\~
    WARN No closing delimiter "~" found. You opened with "~"; expected closing "~". Tip: escape "~" inside the pattern
         (\~) or use a different delimiter, e.g. #\~#. Holds when DIRECTORY_SEPARATOR is "\".


  PASS 1 warnings found, 0 optimizations available.
```

`~/~` compiles; `~\~` does not, as the backslash escapes the closing
delimiter. An issue that holds for one of the two values only is at most a
warning, where an invalid pattern is otherwise an error, and its message
ends by naming the value: a project that runs on one system is not failed
by the other. An issue both values share keeps its level. The same
constant written twice in a pattern takes the same value at both places;
two different ones in one pattern are not read. A class that names both
separators, `'~[/\\\\]~'`, is the same pattern on every system.

##### Arguments built at run time

What is left is a pattern the file does not hold: one its caller gives, one
read from a configuration, one built around such a text. No rule runs on
it, and the lint gives no verdict on the part it could read, since the text
that joins it at run time decides whether the pattern compiles and what it
matches. The run counts these arguments instead of passing over them:

```php
final class Search
{
    public function matches(string $pattern, string $text): bool
    {
        return 1 === preg_match($pattern, $text);
    }

    public function startsWith(string $prefix, string $text): bool
    {
        return 1 === preg_match('/^' . $prefix . '\d+$/', $text);
    }

    public function hasWord(string $word, string $text): bool
    {
        return 1 === preg_match('/\b' . preg_quote($word, '/') . '\b/i', $text);
    }
}
```

```bash
vendor/bin/regex lint app/
```

```
  PASS No regex patterns found.
  Not verifiable: 3 pattern arguments (1 dynamic, 1 around a dynamic part, 1 around preg_quote())
```

- **dynamic**: nothing of the argument is known where it is written, as
  `$pattern` above, the result of a method, or a text that does not start
  with a literal, whose delimiter is then unknown.
- **around a dynamic part**: the argument starts with a literal and holds a
  part the file does not prove, as `$prefix` above.
- **around `preg_quote()`**: the argument starts with a literal, and every
  part the file does not prove is a `preg_quote()` call, written in the
  pattern, assigned to a variable first, or given to `sprintf()`.

The line counts the pattern arguments of the PHP calls the lint reads: an
array written in the call counts once per item. A figure that is zero is
left out, and a run where every argument was read prints no such line.
`--quiet` prints none either. With `--format=json` or another machine format
the line goes to stderr, and the JSON report carries the five counts under
`stats` (see [JSON](#json)).

`--report-dynamic`, or `"reportDynamic": true` in `regex.json`, lists each
of these arguments as an issue of severity `info`, at the argument:

```bash
vendor/bin/regex lint app/ --report-dynamic
```

```
  app/Search.php:7:33
    INFO The pattern is built at run time: it is not verified.

  app/Search.php:12:33
    INFO The pattern holds a part built at run time: it is not verified.

  app/Search.php:17:33
    INFO The pattern holds a preg_quote() text: it is not verified.


  PASS 0 warnings, 3 infos found, 0 optimizations available.
  Not verifiable: 3 pattern arguments (1 dynamic, 1 around a dynamic part, 1 around preg_quote())
```

Their identifiers are `regex.lint.source.dynamic`,
`regex.lint.source.dynamicPart` and `regex.lint.source.quotedPart` (see the
[rule reference](../reference/rules/pattern-built-at-run-time.md)). An info
never fails a run: the exit code is the one the other issues leave. In the
JSON report such a result has no `pattern`: the argument is under
`expression`, as the file writes it. A marker on the line silences the
issue as any other; name the identifier in it, as
`// @regex-ignore regex.lint.source.dynamic`, so that a run without
`--report-dynamic` passes the marker over instead of reporting that it
silences nothing. `--no-report-dynamic` turns the list off for one run
when `regex.json` turns it on.

##### What is not read

Counted among the arguments built at run time, though the text is in the
file: `self::` inside a trait, `static::X` of a class that may be extended,
a constant a class inherits past an interface or a trait it implements or
uses, a private property of a
class that is not `final`, a variable captured by a closure's `use` or an
arrow function, a variable built with `.=`, a variable two assignments
reach when it is one piece of a larger pattern, and a pattern with a
`preg_quote()` call, whose text is not known.

Not read and not counted, as the lint does not take them for a pattern
argument: a method called on an object
(`$str->matches()`: Laravel's `Stringable`, Symfony String, Finder's
`->name()`, Pest's `->toMatch()`, beberlei's `Assert::that($v)->regex()`), and
`mb_ereg()` and `mb_split()`, whose patterns are not PCRE.
[Extraction coverage](../reference/extraction-coverage.md) lists what each
tool reads.

##### Your own helpers

A project's own helpers are declared as `function` or `Some\Class::method`.
Append `#<index>` when the pattern is not the first argument, and
`#<index>:keys` when that argument is an array whose keys hold the patterns:

```bash
vendor/bin/regex lint src/ --pattern-function='App\Support\Str::matches#1'
```

A call that passes the pattern by name is read under `pattern:`, `patterns:`
or `regex:`. When the helper names its parameter otherwise, append
`$<name>` to the index: `App\grep#1$expression` reads `grep($list,
expression: '/.../')`, and that name alone. A spec the lint cannot read,
`x#a` or `x#1$` say, is left out with a warning on stderr, once per spec,
which `-q` silences: `Malformed pattern function "x#a", ignored.`

```json
{
  "extraction": {
    "interop": ["composer-pcre", "nette-utils"],
    "functions": ["App\\Support\\Str::matches#1"]
  }
}
```

Or mark the parameter at the source, with the attribute
`PHPRegex\Parser\Attribute\RegexPattern`, or with PhpStorm's
`#[Language('RegExp')]` (`jetbrains/phpstorm-attributes`) if the code already
carries it: the functions and static methods that declare one are read first,
and their calls are then read as if they were configured. The declarations
are read project-wide, whatever paths are linted: in the linted paths, in the
configured `paths` and in `vendor/` of the working directory; with no `paths`
configured, in the linted paths and `vendor/`. Below a linted path they are
read as the lint reads the files: what `exclude` and `--exclude` keep out of
the lint there is not read, so a plain `regex lint`, which lints `.` with
`"exclude": ["var", "vendor"]`, reads nothing under `var/cache/`. A configured
path the run does not lint, and `vendor/`, are read whatever `exclude` says:
a helper declared there, or in a library, is still known. With `paths`
configured, `regex lint $(git diff --name-only)`
still knows a helper declared in a project file it does not lint. The
`vendor/`, the `composer.json` and the `regex.json` used are those of the
directory the lint runs from. A declaration file or directory that cannot be
read, or a file too large for `memory_limit`, is skipped silently.

A package Composer links into `vendor/` from a path repository is read
through its symlink, for what Composer autoloads from it: the `psr-4`,
`psr-0` and `classmap` paths and the `files` of the `autoload` section of its
own `composer.json`, without what `exclude-from-classmap` leaves out. Its
`autoload-dev`, its tests, tools and other working files are not read, so an
application linking a whole repository reads its library code only. A
`composer.json` with no `autoload` gives nothing to read. A linked directory
with no `composer.json` is read whole, except the dependencies Composer
installed inside it, in its own `vendor/` or a tool's: the application's
`vendor/` holds the ones it runs.

A directory linked anywhere else below a configured path, as `helpers/shared`
to a repository beside the project, is the project's own code: it is read
whole, whatever its `composer.json` autoloads, except the same dependencies.
What that file autoloads from another directory, or names under another suffix
(`boot.inc`), is read too.

When two files of that directory declare one class or one function, as its
tests may do, the one a `composer.json` autoloads is used: its own, that of
another linked package, or the project's. As for the class map of Composer, a
link below an autoloaded directory is followed, and `exclude-from-classmap`
leaves out a path as it is reached through the link, `helpers/shared/tests/`.
Below a `psr-4` or `psr-0` directory, a file reached through such a link
counts when it declares the class its path gives; any other file there counts
whatever it declares, where Composer skips one whose class is not the one of
its path. A file that more than a hundred paths lead to counts as loaded. The
project's `autoload-dev` counts as its `autoload` does; that of a package it
links does not. A file none of them autoloads, a script say, counts as not
loaded, even when a loaded file requires it: an `App\preg_match()` declared in
one takes no call of `namespace App` from PHP's `preg_match()`. A file named
under `files` counts as loaded. With no `composer.json`, or one that autoloads
nothing, every file of the directory counts as loaded.

A link to the project itself, or to a directory that holds the project, is not
followed, nor is an autoload path that leads there from a linked directory:
the configured paths say what is read there. Below a path the run lints, no
link is followed, as the lint reads no file through one: with `helpers` in
`paths`, `regex lint app` reads the helpers of `helpers/shared`, and a plain
`regex lint`, which lints `helpers` too, does not. Name the linked directory
itself in `paths` to have it linted and read.

When several declarations name one function, a configured spec
(`--pattern-function`, `extraction.functions`) always wins over a declaration
the lint finds. The declarations then come in this order: those of the files
that count as loaded (every file of the linted and configured paths, an
`_ide_helper.php` too, and what a directory linked there autoloads), those of
`vendor/`, PHP's own, and last those of the other files of a linked directory.
Constants and classes come in the same order, except that a class of those last
files wins over a copy in `vendor/`. A call is read by the first one, whether it
marks a parameter or not, and a method goes with its class: an `App\grep()` of
the project that marks nothing leaves the call unread, whatever a library marks
under that name. Two project declarations marking different parameters are both
read, whatever the order of the paths or the number of jobs; two that mark one
position under different parameter names read a named argument under either name.

One that marks nothing hides a library's in two cases only, both in a file that
counts as loaded: a function under no condition, whatever the file, and a class
in a file of its own name, `Text.php` for `App\Text`. PHP may still run the
library's, when nothing loads the file of the function, or when Composer finds
the class in the library first or never looks for it in the project's file, and
a pattern broken there is then not reported. A function that marks nothing under
`if (!function_exists('App\grep'))`, or under any other condition, and a class
that marks nothing in a file of another name leave the call to the declaration a
library marks. PHP may run the project's all the same, and the pattern is then
reported where nothing reads it as one.

That order is the one of the files, whatever PHP runs first, and a condition
does not change it for a declaration that marks a parameter: one the project
declares under `if (!function_exists('App\grep'))`, or under any other
condition, is read before the one a library or PHP declares under that name. PHP
may have kept the other, which the lint does not tell: a function of PHP itself,
a function of a file a library names under `files`, which Composer runs before
those of the project, or a class that Composer finds in the library first, by
its class map say.

A constant of a class the project declares, under a condition or not, is read
before the one of a library's class of that name. A `define()` of the project
under a condition, `if (!defined('SLUG'))` say, gives no value to another file,
and the library's is not read in its place. In both cases PHP may have the
library's value.

A call written unqualified in the function's own namespace, `grep()` in
`namespace App`, is read, as PHP calls `App\grep()` first; and when a file the
project loads, or a library, declares that `grep()`, marked or not, a global
`grep()` marked in a library or named with `--pattern-function` or
`extraction.functions` does not capture the call. An `App\grep()` that only a
file of a linked directory declares, one that does not count as loaded, leaves
the call to the global one.
So does one that marks nothing under a condition, `if (PHP_VERSION_ID >= 80100)`
say, as it may not be there; `if (!function_exists('App\grep'))` leaves one
there, and hides the global one.
A call that names the function whole, `\App\grep()` or `grep()` after
`use function App\grep`, reaches that function wherever it is declared. A
static method is read when the call names its class, `Str::matches(...)`, not
through `self::`, `static::` or `parent::`. An instance call
(`$str->matches(...)`, `$this->matches(...)`), a method marked
`#[RegexPattern]` included, names no class the linter can know, and is not
read; the PHPStan extension, which knows the type of `$str`, reads it (see
[the PHPStan guide](phpstan.md#pattern-parameters)).

```php
use PHPRegex\Parser\Attribute\RegexPattern;

final class Str
{
    public static function matches(string $subject, #[RegexPattern] string $regex): bool
    {
        return 1 === preg_match($regex, $subject);
    }
}

$input = 'aaa';
Str::matches($input, '/(a+)+$/'); // linted as preg_match('/(a+)+$/', ...)
```

A function or method that marks several parameters is read at each of them,
by position and by name: in `between(#[RegexPattern] string $from, string
$subject, #[RegexPattern] string $to)`, both `$from` and `$to` are linted.

Functions republished under another namespace with the same signature — as
`thecodingmachine/safe` does with `Safe\preg_match()` — are recognised
without any configuration. A function the project declares itself under the
name of one of PHP's, `function preg_match()` in `namespace App`, is its own
and not read, as PHP sends it the calls that name it: an unqualified
`preg_match()` in `namespace App` wherever the file or another file of the
project declares it, `\App\preg_match()`, `namespace\preg_match()`, and a
call through `use function App\preg_match`. Mark its parameter with
`#[RegexPattern]` to have its calls read. One of a library is still read as a
drop-in.

**Console Output:**
```
PHPRegex {{ site.data.product.version }}

Runtime       : PHP 8.4.26, PCRE2 10.49
Target        : PHP 8.2, PCRE2 10.40 (composer.json require.php); also PHP 8.3, 8.4, 8.4.25, 8.5, 8.5.10
Processes     : 10
PCRE JIT      : 1
Backtrack     : 1000000
Recursion     : 100000
Configuration : regex.dist.json

  [1/3] Scanning files
  Scanned 1 files, found 1 patterns.

  [2/3] Analyzing patterns
  [3/3] Suggesting optimizations

  PASS No issues found, 0 optimizations available.
  Time: 0.02s  Memory: 8 MB  Processes: 1
```

Under `--verbose` the title names the author, and the report ends on a
request for a GitHub star, as Symfony's and Laravel's `regex:lint -v` end.

**With Issues:**

```bash
vendor/bin/regex lint src/ --redos
```

```
  [1/3] Scanning files
  Scanned 1 files, found 2 patterns.

  [2/3] Analyzing patterns
  [3/3] Suggesting optimizations
  src/Example.php:3:12
      → /(?<=a+)b/
    FAIL Lookbehind is unbounded. PCRE requires a bounded maximum length.
         ↳         (?<=a+)b
                   ^
         ↳ Use a bounded quantifier instead of "+".

  src/Example.php:4:12
      → /^(a+)+$/
    WARN Exponential backtracking (proven). Severity: CRITICAL, confidence: MEDIUM.
         ↳ Attack: "a" x n . "!"
         ↳ The risky part is: (a+)+
         ↳ Hotspot offsets: 1-6
         ↳ Suggested (verify behavior):
             - Make the risky part possessive, or wrap it in an atomic group (?>...), where no match needs it to give
               back what it read: its rounds then read the attack one way.
    INFO Quantified capturing group 1 "(a+)" with "+": only the last iteration's capture is retained.
         ↳ Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.
    WARN Nested quantifiers in capturing group 1 "(a+)" can cause catastrophic backtracking.
         ↳ Consider atomic groups (?>...) or possessive quantifiers — verify the rewrite still matches everything you
           need.

  FAIL 1 invalid patterns, 2 warnings, 1 infos found, 0 optimizations.
```

The summary counts infos only when there are some: a run with infos and
nothing worse ends with `PASS 0 warnings, 2 infos found, 0 optimizations
available.`, and exits with 0.

The ReDoS issue, `regex.lint.redos`, carries the verdict's headline, then
`Severity: …, confidence: …`, and in its hint the attack. It is a warning in
theoretical mode. With `--redos-mode=confirmed`, a verdict the running PCRE
reproduced at `high` or above, or a proven one it cannot replay because `ini_set()` is disabled, is an error, and makes the command exit with 1;
its hint adds the replay, and the summary counts it apart from the invalid
patterns:

```bash
vendor/bin/regex lint src/ --redos --redos-mode=confirmed
```

```
  src/Example.php:4:12
      → /^(a+)+$/
    ...
    FAIL Exponential backtracking (proven). Severity: CRITICAL, confidence: HIGH.
         ↳ Attack: "a" x n . "!"
         ↳ Replayed on PCRE2 10.49: preg_match fails from length 17 (backtrack_limit 100000, JIT off).
         ↳ The risky part is: (a+)+
         ...

  FAIL 1 invalid patterns, 1 ReDoS errors, 1 warnings, 1 infos found, 0 optimizations.
```

An exponential verdict the engine did not reproduce is dropped, and a
polynomial one, never replayed, stays a warning:

```bash
vendor/bin/regex lint src/ --redos --redos-mode=confirmed --format=github
```

```
::error file=src/Validator.php,line=7,col=33,title=Security (regex.lint.redos)::Exponential backtracking (proven). Severity: CRITICAL, confidence: HIGH.%0AAttack: "0" x n . "!"%0AReplayed on PCRE2 10.49: preg_match fails from length 17 (backtrack_limit 100000, JIT off).%0ASuggestion: ...
::warning file=src/Validator.php,line=12,col=33,title=Security (regex.lint.redos)::Polynomial backtracking, degree 3 (proven). Severity: HIGH, confidence: MEDIUM.%0AAttack: "0" x n . "!"%0ASuggestion: ...
```

Here `/^(\d+)+$/` sits on line 7 and `/^\d*\d*\d*$/` on line 12, each in a
`preg_match()` call whose opening quote is at column 33. The lint issues of the
same lines (nested quantifiers, a quantified capturing group) are left out.

In JSON, the issue carries the whole analysis under `analysis`, with the keys
`analyze --format=json` prints (see the
[JSON output reference](../reference/json-output.md)).

When one attempt is proven linear but the unanchored search retries it along a
run, as `/\s+$/` on a run of spaces, the issue is `regex.lint.redos.search`: the
search is quadratic in PCRE2's interpreter, `pcre.backtrack_limit` does not stop
it, and the JIT may avoid it for some patterns (see the
[ReDoS analysis reference](../reference/redos-analysis.md#the-cost-of-an-unanchored-search)). It runs
under `--redos`, is `medium` like a proven quadratic attempt, so the default
`high` threshold hides it, and is a warning in every mode:

```bash
vendor/bin/regex lint app --redos --redos-threshold=medium
```

```
  app/Whitespace.php:3:12
      → /\s+$/
    WARN Quadratic search: one attempt is linear (proven); an unanchored search is quadratic in PCRE2's interpreter
         (pcre.jit=0, a build without JIT, or (*NO_JIT)); the JIT may avoid it for some patterns. Severity: MEDIUM.
         ↳ Attack: " " x n . "!".
         ↳ pcre.backtrack_limit does not stop it: the limit counts each attempt apart.
         ↳ preg_match_all(), preg_replace() and preg_split() retry the same way.
         ↳ Anchor the pattern when every match starts at a known place (^, \A, \G or the A modifier), or bound the
           length of the run.


  PASS 1 warnings found, 0 optimizations available.
```

Its attack is in the analysis' `search_cost`; `--disable-rule=regex.lint.redos.search`,
or `"redos.search": false` in `checks.lint.rules`, turns it off.

The same issue is raised at a call of `preg_match_all()`, `preg_replace()`,
`preg_filter()`, `preg_replace_callback()`, `preg_replace_callback_array()` or
`preg_split()`, or a `Safe\`, composer/pcre, nette/utils, spatie/regex or
Laravel `Str` form of one, or a `RegexIterator` built in the `ALL_MATCHES`,
`SPLIT` or `REPLACE` mode, that no literal limit bounds (see the
[ReDoS analysis reference](../reference/redos-analysis.md#the-calls-that-run-the-loop) for the list). The pattern is one whose `preg_match()` search stops at an empty match
inside a run: these functions go on after it, and PHP's retry of each empty match
reads to the end of the run. Or it stops at a short match inside the run, which
its attempt finds after it read to the end of the run: these functions start
again where it ends, and pay the run at each match (see the
[ReDoS analysis reference](../reference/redos-analysis.md#the-search-of-the-functions-that-look-for-every-match)).
The message then starts with `Quadratic search over short matches`. Its attack
is in the analysis' `every_match_search_cost`:

```
  app/Fields.php:3:22
      → /(?:[^,]*,)?/
    WARN Quadratic search after an empty match: one attempt is linear (proven), but preg_split() finds an empty match at
         each position of the run and, as PHP does after every empty match, tries that position again for a non-empty
         one, which reads to the end of the run; PHP runs that retry in PCRE2's interpreter, whatever pcre.jit.
         Severity: MEDIUM.
         ↳ Attack: "!" x n.
         ↳ pcre.backtrack_limit does not stop it: the limit counts each call apart.
         ↳ preg_match() and preg_grep() stop at the first match and make no such retry.
         ↳ Make every match read at least one character, or bound the length of the run; ^ or \A before every
           alternative stops it, \G and the A modifier do not.
```

#### Twig templates

Twig's `matches` operator is a `preg_match()`: {% raw %}`{% if slug matches '/^[a-z]+$/' %}`{% endraw %}
compiles to a call of the engine on that literal. The lint reads it from the
`*.twig` files under the linted paths (list `templates` in `paths`, or name
the directory on the command line), and reports it at the template, the line
and the column of its opening quote, with `twig:matches` as its source, under
the same rules and the same ReDoS verdict as a pattern of the PHP files.
`--no-twig` leaves the templates out.

The pattern is the one Twig hands to the engine, not the text between the
quotes: Twig folds the backslash escapes of its strings as C does, so
`'/\d+/'` is the pattern `/d+/` and `'/\\d+/'` the pattern `/\d+/`. A
template that writes `'/\d+/'` matches a `d`; the lint reports what the
engine runs.

The operator is read inside {% raw %}`{{ }}` and `{% %}`{% endraw %} only, never in a `{# #}`
comment, a {% raw %}`{% verbatim %}`{% endraw %} block or the text around the tags, and only when
its right operand is one string literal: a variable, a concatenation
(`'/' ~ sep ~ '/'`) or an interpolated string (`"/#{sep}/"`) is not read. A
`{# @regex-ignore #}` comment silences the line as a PHP comment does, and
`{# @regex-ignore-next-line #}` the line after; a marker that silences
nothing is reported the same way.

---

### 8. Graph (Automaton)

Print the automaton a pattern compiles to — Dot by default (`--format=dot`, or `graphviz`), Mermaid with `--format=mermaid`, the format read in any case:

```bash
vendor/bin/regex graph '/ab?c/'
```

**Output:**
```
digraph NFA {
  rankdir=LR;
  node [shape=circle, fontname="Helvetica", fontsize=10];
  edge [fontname="Helvetica", fontsize=10];
  start [shape=point, width=0];
  start -> 0;
  ...
```

The Mermaid form pastes straight into GitHub issues and pull requests:

```bash
vendor/bin/regex graph '/\d{3}-\d{4}/' --format=mermaid
```

Each edge is labelled with the characters it reads, as `dot` and Mermaid read them back: a quote and a backslash are escaped in the Dot form, and the Mermaid form writes `:`, `;`, `#` and `%` as the entity codes `#58;`, `#59;`, `#35;` and `#37;`.

---

### 9. Redos (Measure the Cost)

`analyze` proves the risk; `redos` measures it. It builds the attack input, runs the
pattern on it, and reports the wall time and the failure mode — here, the backtrack
limit giving out:

```bash
vendor/bin/regex redos '/(a+)+$/'
```

**Output:**
```
  [1/3] Patterns
  Pattern
      → /(a+)+$/

  [2/3] Input
  Source       : auto
  Base length  : 33
  Final length : 33
  Iterations   : 1 (warmup 0)
  Preview      : "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa!"

  [3/3] Benchmark
case     | result   |    wall_ms |     avg_ms |     cpu_ms |     mem_kb |    peak_kb | err
----------------------------------------------------------------------------------------------
pattern  | error    |       2.57 |       2.57 |       2.39 |       +0.0 |       +0.0 | Backtrack limit exhausted
```

The input is the witness of a proven verdict, 32 pumps of an exponential one and 1,000 of a polynomial one, more where
its attack costs nothing before (`min_repetitions`) and fewer where a long pump would pass 64 KiB, so it holds what
every match needs: `/(a+)+b/` runs on `"a" x 32 . "!b"`, where `"a" x 50 . "!"` would be rejected before any
backtracking for want of a `b`. An attack that needs more than 64 KiB, as `/<[\w-]+[^>]*>/` does, of 500,001 bytes under
the JIT and 5,000,000 without it, is not run: a note says its length, and the default input is used. Where the length is
known without the JIT alone, the note says so. `--jit 0` turns the JIT off for the analysis too: of an attack whose
length is known under the JIT alone, it says that no input is known to show it. An attack that costs from 5,000 bytes
on without the JIT, as that of `/^<[\w-]+[^>]*>/`, is run on them, and under the JIT a note says to add `--jit 0` to see
its cost, as it does where the length the JIT needs is not known, as for `/^(?:a|[^b])+b/`, or was not asked, as for a
`--pcre-version` that is not the running one. Where no length is known to show the attack, as for `/(?:.|\s)*?;/s`, the note says so, and the default
input is used. A pattern that opens with `(*NO_JIT)` never runs under the JIT, and is told the lengths of the interpreter.
Without a proof, the input is built from the culprit the heuristics name.
`--safe '<pattern>'` measures a fixed variant alongside, `--input` pins the subject,
`--jit 0` forces the interpreter, which also runs both patterns, and `PCRE JIT` says so, when one holds a call that
returns groups on PCRE2 10.47 to 10.49, whose [JIT writes out of bounds](../concepts/pcre.md#a-jit-bug-in-pcre2-1047-to-1049) there,
or a back reference repeated possessively with a count range whose two bounds differ, as `\1{2,}+`, on 10.48 and 10.49, whose
[JIT may write past its memory](../reference/rules/back-reference-range-the-jit-misreads.md) there (`{0,}+`, `{1,}+` and `{0,1}+` keep it). See the [ReDoS analysis reference](../reference/redos-analysis.md#confirmed-mode) for
what a replay does and does not prove.

`--repeat <n>` repeats the input n times between `--prefix` and `--suffix`. The repeated
input weighs 8 MiB (8,388,608 bytes) at most: printed with `--show-input`, an 8 MiB subject
of bytes to escape as `\xHH` takes up to about 115 MiB, which must fit in PHP's default
`memory_limit` of 128M. A larger count is refused before the subject is built, with exit
code 2 and the largest count the input takes:

```bash
vendor/bin/regex redos '/a+$/' --input a --repeat 8388609
# Error: --repeat 8388609 repeats the 1-byte input past 8 MiB (8388608 bytes), ...
# The largest count for this input is 8388608.
```

An `--input-file` is read to one byte past the limit, never whole: a longer file is
refused the same way, whatever the count, with the length the file system gives it.
A pipe is read as a file is, so the input may come from another program:

```bash
python3 -c 'print("a" * 30, end="!")' | vendor/bin/regex redos '/(a+)+$/' --input-file=/dev/stdin
```

---

### 10. Format (Lay Out or Compact)

`format` lays a long pattern out over lines under `x`, keeping its comments and
its spelling; `--compact` writes it back on one line, without `x`, layout or
comments. A pattern that already fits comes back unchanged:

```bash
vendor/bin/regex format '/^(?:GET|POST|PUT|DELETE|PATCH|HEAD|OPTIONS)\s+(?<path>\/[^\s?]*)(?:\?(?<query>\S*))?\s+HTTP\/(?<version>1\.[01]|2(?:\.0)?)$/'
```

**Output:**
```
/
    ^
    (?:GET|POST|PUT|DELETE|PATCH|HEAD|OPTIONS)
    \s+
    (?<path>\/[^\s?]*)
    (?:\?(?<query>\S*))?
    \s+HTTP\/
    (?<version>1\.[01]|2(?:\.0)?)
    $
/x
```

`--width=N` sets the width a line may take (80 by default); `--json` prints
`{"pattern", "formatted", "changed", "refusal"}`. Where a layout under `x` would
change what the pattern matches, the pattern is printed unchanged with a note on
stderr, and the exit code stays 0. See [Formatting patterns](formatting.md) for
the layout rules, the guarantees and the refusals.

---

### 11. Generate (Samples and Near Misses)

`generate` draws strings a pattern matches, each one checked by PCRE2's
interpreter, and prints them alone, one a line, so that they can be piped
into a file of test data. `--count=N` draws that many, no two alike, and `--seed=N`
draws the same strings on every run:

```bash
vendor/bin/regex generate '/^[A-Z]{3}-\d{4}$/' --count=3 --seed=7
```

**Output:**
```
MEF-7981
FDU-6238
QTQ-3708
```

`--near-miss` draws the negative cases a test of a rule needs: each string
is refused by the pattern and one edit away from a string it matches, a
character removed, added or changed, or two neighbours swapped. It is close
enough to a match that a rule written too loosely would take it. With
`--count=N` they are no two alike, and a seed draws the same list again:

```bash
vendor/bin/regex generate '/^[A-Z]{3}-\d{4}$/' --near-miss --count=3 --seed=7
```

**Output:**
```
MEF-798A
KYT8605
GRQ3566
```

No other string is printed in place of a near miss: a pattern that matches
every string tried, as `/.*/s`, or a length no string one edit away from a
match holds, is an error.

The PCRE2 that runs the command checks every string. Under `--php-version` or
`--pcre-version`, a pattern the release asked for reads otherwise is an error
too, as `/a{,3}/` for PHP 8.1: `{,3}` is a repeat from PCRE2 10.43, and text
before. So is a pattern that PCRE2 does not compile, which it could check no
string of.

`--min-length=N` and `--max-length=N` bound what a string holds, a near miss
included, counted as the pattern counts it: in characters under the `u` flag,
in bytes otherwise. The length is the string's: the match, and the text an
assertion reads around it. The pattern decides what its matches hold: a
length none of them has is an error, which names the lengths they hold. The
longest string drawn holds 1,048,576 bytes: a `--min-length` past that is a
usage error, exit code 2.

```bash
vendor/bin/regex generate '/^\w+$/' --min-length=8 --max-length=12
vendor/bin/regex generate '/^abc$/' --min-length=5
# Error: No sample of /^abc$/ holding 5 bytes or more can be drawn: its matches hold 3 bytes.
```

A dash in place of the pattern reads it from the standard input, a final line
break left out, for a pattern a shell would mangle. After `--`, which ends
the options, a dash is a pattern as any other argument:

```bash
vendor/bin/regex generate - --count=20 < pattern.txt > subjects.txt
```

On the console a string is written as it is: a control character and a byte
that is not UTF-8 go to the terminal as they are, and a string that holds a
line break spans lines. `--json` is the form to read: it prints `{"pattern",
"samples", "encoding", "near_miss", "seed", "min_length", "max_length"}` with
the target, tells the strings apart, and loses no byte of them. `encoding` is
`utf-8` when every string is UTF-8; when one is not, as for a pattern that
matches bytes without the `u` flag, it is `hex` and every string of the
document is written in hexadecimal, two digits a byte:

```bash
vendor/bin/regex generate '/^[\x80-\xff]{3}$/' --seed=1 --json
# "samples": ["ebc889"], "encoding": "hex"
```

The command exits with 1 when it has no string to print: the pattern does
not parse, no sample of it was found, fewer different strings were found
than `--count` asks for, or, with `--near-miss`, no near miss was found. See the
[generate document](../reference/json-output.md#generate) for the JSON keys.

---

## Symfony and Laravel Commands

The Symfony bundle and the Laravel package expose the same engine as console
commands — `bin/console regex:lint`, `regex:routes`, `regex:security` and
`regex:analyze`, or `php artisan regex:lint` — and exit with the same codes as
the binary. See [the Symfony guide](symfony.md#commands) and
[the Laravel guide](laravel.md#commands) for their full list and configuration.

---

## Configuration File

Create `regex.json` or `regex.dist.json` in your project root:

```json
{
  "$schema": "./vendor/php-regex/regex-linter/regex.schema.json",
  "format": "console",
  "jobs": 4,
  "exclude": ["vendor", "var", "tests"],
  "ide": "phpstorm",
  "phpVersion": "8.2",
  "checks": {
    "validation": {
      "enabled": true
    },
    "redos": {
      "enabled": true,
      "mode": "theoretical",
      "threshold": "high"
    },
    "optimizations": {
      "minSavings": 2,
      "options": {
        "digits": true,
        "ranges": true,
        "canonicalizeCharClasses": true,
        "minQuantifierCount": 4,
        "verifyWithAutomata": true,
        "simplify": true
      }
    }
  }
}
```

`regex.dist.json` is the file you commit; `regex.json` is read after it and
wins. Keys merge the way you would expect from a settings file: an object is
merged key by key, and anything else, a list included, is replaced whole. So
`{"exclude": ["build"]}` in `regex.json` replaces the whole `exclude` list of
`regex.dist.json`, and `{"exclude": []}` clears it. A file that cannot be
read, holds no JSON object or breaks the schema stops the run with exit code
2, the file named; so does one saved with a UTF-8 byte order mark, as Composer
refuses one: save it without.

### Configuration Options

| Option                          | Type             | Description                                              |
|---------------------------------|------------------|----------------------------------------------------------|
| `paths`                         | array or string  | Paths to scan (default: the working directory)           |
| `exclude`                       | array or string  | Paths to exclude (default: `vendor`)                     |
| `format`                        | string           | Output format (console, json, github, checkstyle, junit, sarif, gitlab) |
| `jobs`                          | int              | Number of parallel workers, at least 1 (default: the logical CPUs the process may use, see [Parallel workers](#parallel-workers)) |
| `ide`                           | string           | IDE for clickable links                                  |
| `reportUnmatchedIgnores`        | boolean          | Report the inline markers and baseline entries that silence nothing, as `regex.ignore.unmatched` (default `true`, see [Markers that silence nothing](#markers-that-silence-nothing)) |
| `reportDynamic`                 | boolean          | List each pattern argument built at run time as an info (default `false`, see [Arguments built at run time](#arguments-built-at-run-time)) |
| `phpVersion`                    | string, int or object | PHP version the patterns are judged for: `"8.3"`, `80300`, or `"runtime"` for the PHP running the command; or a range, as a Composer constraint (`">=8.1"`) or `{"min": "8.1", "max": "8.6"}` (see [Several PHP versions](#several-php-versions)) |
| `pcreVersion`                   | string           | PCRE2 release the patterns are judged for: `"10.44"`     |
| `locale`                        | string           | `LC_CTYPE` locale the patterns run under: `"tr_TR.UTF-8"` (default: the one of the PHP running the command) |
| `extraction.interop`            | array            | Libraries whose calls carry patterns (default: every preset; a list reads exactly those, `[]` none: the native calls, configured functions and Twig templates are still read) |
| `extraction.functions`          | array            | Project helpers carrying patterns                        |
| `checks.validation`             | object           | `enabled` (default `true`): report the patterns PCRE2 refuses |
| `checks.redos`                  | object           | `enabled` (default `false`), `mode` (`theoretical` or `confirmed`), `threshold` (`low`, `medium`, `high`, `critical`) |
| `checks.optimizations`          | object           | `enabled` (default `true`), `minSavings`, `options`      |
| `checks.optimizations.options`  | object           | digits, ranges, canonicalizeCharClasses, possessive, factorize, minQuantifierCount, verifyWithAutomata, simplify |
| `checks.lint`                   | object           | `enabled` (default `true`) and `rules`, a map of rule id to `true` or `false`, the id written without `regex.lint.` (`quantifier.useless`) or in full (`regex.lint.quantifier.useless`); `redos.search` turns the search cost of the ReDoS check off |
| `checks.complexity`             | object           | `enabled` (default `false`) and `threshold`, an integer of at least 1 (default `50`): a warning, `regex.lint.complexity`, for each pattern whose complexity score reaches it |

`checks.validation`, `checks.redos`, `checks.optimizations`, `checks.lint` and `checks.complexity`
are objects, and only their `enabled` key switches a check on or off: setting
`threshold`, `mode`, `minSavings`, `options` or `rules` alone never enables it. `mode` and
`threshold` are read whatever their case.

The lint command refuses a file it cannot fully use. Every unknown key, every
unknown lint rule id and every value of the wrong kind is an error, and the
command lists all of them at once, each with the key it is about, then exits
with code 2 before scanning anything. A misspelt key or rule id is told the
one it most likely means, in the spelling it was written in
(`Did you mean "regex.lint.quantifier.nested"?`), and a rule named in both
spellings in one file is an error too. A rule `regex.json` names in one
spelling overrides what `regex.dist.json` says of it in the other.

### Removed Keys

These 1.x keys no longer exist: each is refused like any unknown key, with a
plain unknown-key error naming it (a <q>Did you mean</q> hint appears when a known
key is close). The table says where each setting went:

| 1.x key                 | Use instead                                                  |
|-------------------------|--------------------------------------------------------------|
| `rules`                 | `checks` (`rules.optimization` is `checks.optimizations.enabled`, `rules.validation` is `checks.validation.enabled`) |
| `redosMode`             | `checks.redos.mode`                                          |
| `redosThreshold`        | `checks.redos.threshold`                                     |
| `redosNoJit`            | nothing: the ReDoS confirmation always runs without JIT      |
| `optimizations`         | `checks.optimizations.options`                               |
| `minSavings`            | `checks.optimizations.minSavings`                            |
| `checks.redos.noJit`    | nothing: the ReDoS confirmation always runs without JIT      |
| `checks.redos.mode: "off"` | `checks.redos.enabled: false`                             |
| `checks.redos: true`, `checks.validation: true` (and the other boolean forms) | `checks.redos: {"enabled": true}`, `checks.validation: {"enabled": true}` |

### Schema

`regex.schema.json`, shipped by `php-regex/regex-linter`, describes every key, so an
editor can complete and check the file: point `$schema` at it, as in the
example above. The lint command validates against the same definition, so
the editor and the command accept exactly the same files; the command is
only more lenient about the case of `mode` and `threshold`.

The file is generated. When a key changes, it is written again from the
definition with:

```bash
php tests/Tools/write_config_schema.php
```

### Target PHP and PCRE2

Whether a pattern compiles, and how it behaves, depends on the PCRE2 release
and, for a few rules, on the PHP version. The lint command judges every
pattern for one target, chosen in this order:

1. `--php-version` and `--pcre-version` on the command line;
2. `phpVersion` and `pcreVersion` in `regex.json`;
   a range named there (`">=8.1"`, `{"min": "8.1", "max": "8.6"}`) is judged
   from its lowest PHP, then on the later versions it allows, as a
   `require.php` range is ([Several PHP versions](#several-php-versions));
3. `composer.json` in the working directory: `config.platform.php` if set
   (one below 7.3 gives way to `require.php`, see below), else the lowest
   version `require.php` allows (`^8.2|^8.3` is PHP 8.2),
   and then the patterns are also validated on the later PHP versions the
   constraint allows ([Several PHP versions](#several-php-versions));
   The `COMPOSER` environment variable names another file, as it does for
   Composer;
4. the PHP running the command.

`runtime`, given to `--php-version` or as `phpVersion`, names the PHP running
the command and the PCRE2 it links, as PHPStan's `phpVersion` does: a project
that lints for its floor can still ask what the engine at hand says.

The commands that read one pattern (`validate`, `analyze`, `explain`,
`redos`, `parse`, `diagram`, `format`, `transpile`, `highlight`, `compare`,
`graph`, `debug`) take their target from the command line alone:
`--php-version`, `--pcre-version` and `--locale`, read as the lint reads
them, else the running PHP. They read no `composer.json`, and no
`regex.json` for their target: `debug` alone reads `regex.json`, for its
ReDoS defaults, and stops with exit code 2 on a file it cannot read.
`--php-version` takes a range as the lint does:
`regex validate '/(?<=a\Kb)c/' --php-version='>=8.1'` judges the pattern
for PHP 8.1 and the later versions the lint judges. Their own output (the
explanation, the tree, the rewrite) is the floor's; the pattern is also
validated at the later versions the lint validates it at: each version of
the range where a rule of the library changes, and the lowest version of
each branch of an OR constraint unless a version already judged with the
same PCRE2 stands for it ([Several PHP versions](#several-php-versions)). A later version that
refuses a pattern the floor accepts is an error and the command exits with 1;
a version that reads it otherwise, or gives it another meaning with the same
tree, is a warning. Both go to stderr, as the notes of the resolution do, so
that stdout stays the product; `--quiet` silences the warnings and the notes,
not the errors. A pattern the floor refuses keeps the exit code the command
gives it at a single version. With `--format=json`, the document carries
`target` and `range`; `transpile` names its dialect `dialect`
([JSON output](../reference/json-output.md#range-point-range_point)). The
errors, warnings and notes still go to stderr: stdout holds the document
alone. Without the banner (`--no-visuals`), the notes go to stderr too.

Each version is chosen on its own. A PHP version does not decide the PCRE2 a
build links, so every version judged (the target, each later version of the
range, each version a guard or a marker keeps) gets its PCRE2 in this order:

1. `--pcre-version`, else `pcreVersion` in `regex.json`, else the release
   `composer.json` pins in `config.platform.lib-pcre` (`"10.42"`, or
   `"10.42.0"` as Composer spells it). A pin is used as is, older or newer
   than the one that PHP bundles;
2. the PCRE2 of the running PHP, when the version judged is the running PHP's
   minor version: on a PHP 8.4.27 that links 10.49, `--php-version=8.4` is
   judged with 10.49;
3. the PCRE2 that PHP bundles: 10.32 for PHP 7.3, 10.33 for 7.4, 10.35 for
   8.0, 10.39 for 8.1, 10.40 for 8.2, 10.42 for 8.3, 10.44 for 8.4 and 8.5.

A `config.platform.lib-pcre` that names no PCRE2 release is passed over with a
notice. The language server, the Symfony and Laravel bridges, the PHPStan
extension and the Psalm plugin follow the same order.

#### The locale

PHP hands PCRE2 the character tables of the `LC_CTYPE` locale a call of
`setlocale()` names, and they decide the size of a few classes (see
[Which locale judges a pattern](../concepts/pcre.md#which-locale-judges-a-pattern)).
The locale is chosen in this order, the same for every version of the range:

1. `--locale` on the command line;
2. `locale` in `regex.json`;
3. the locale of the PHP running the command, `C` unless it called
   `setlocale()`.

The target line names it when it is not `C`, and the JSON report always, as
`target.locale`:

```text
Target: PHP 8.2, PCRE2 10.40, locale fr_FR.ISO8859-1 (composer.json require.php; --locale)
```

A locale this machine cannot set is an error, exit code 2.

The lowest PHP is the one that matters because a library, or an application
deployed on several servers, runs on every version its constraint allows: a
pattern that only compiles on a newer PCRE2 fails on the oldest one. PHP 7.3
is the oldest PHP the command judges, the first on PCRE2. A PCRE2 release
older than 10.39, the oldest whose rules the library knows in full, is judged
with the 10.39 rules but for the few older changes it names, and the command
says so with a note such as `PCRE2 10.33 is judged with the PCRE2 10.39
rules, the oldest this library knows in full.` (see
[PHP 7.3 to 8.0, and PCRE1](../concepts/pcre.md#php-73-to-80-and-pcre1)). A
release newer than 10.50, the newest the library knows, is judged with the
10.50 rules, and the command says so too: `PCRE2 10.51 is judged with the
PCRE2 10.50 rules, the newest this library knows.`

PHP 7.2 and earlier are never judged: they ship PCRE1, another engine than
PCRE2, and no verdict of this library holds for it. PHP 7.3 is the first PHP
on PCRE2 (10.32), with no release in between. What happens to a project that
allows such a PHP depends on where the version comes from:

- A `require.php` that starts below 7.3 but also allows PHP 7.3 or later,
  `^7.1|^8.0` or `>=5.4` for instance, or such a range named by
  `--php-version` or `phpVersion`, is judged from the lowest PHP of
  7.3 or later it allows, usually 7.3, as any other floor. The versions below
  7.3 are left out, and a note says so; the note does not change the exit
  code:

  ```text
  Note: composer.json require.php allows PHP 7.1, and PHP 7.2 and earlier ship PCRE1, which this library does not judge: judging from PHP 7.3, the lowest version it allows on PCRE2.
  ```

- A `config.platform.php` below 7.3 pins the PHP Composer resolves the
  dependencies for, not the only PHP the code runs on: it gives way to a
  `require.php` that also allows 7.3 or later, judged from the lowest such
  PHP the same way, with the note naming the platform:

  ```text
  Note: composer.json config.platform.php pins PHP 7.2, and PHP 7.2 and earlier ship PCRE1, which this library does not judge: judging from PHP 7.3, the lowest version require.php allows on PCRE2.
  ```

- A `require.php` that allows no PHP of 7.3 or later (`7.2.*`, `~7.1.0`,
  `>=5.6 <7.3`) is refused, and so is a `config.platform.php` below 7.3 with
  no such `require.php` beside it, and a range named by `--php-version` or
  `phpVersion` that ends below 7.3. So is a
  version below 7.3 named by `--php-version`, `phpVersion` in `regex.json` or
  a bridge setting: that names a PHP on PCRE1 outright. The run stops until
  a PHP version of 7.3 or later is named:

  ```text
  Error: composer.json require.php allows PHP 5.6: PHP 7.2 and earlier ship PCRE1, which this library does not judge. Name a PHP version of 7.3 or later to judge for.
  ```

A refused run exits with 2, and with `--format=json` prints the
[error envelope](../reference/json-output.md#the-error-envelope) with stage
`target`, so that a pipeline never reads a project the command refused to
judge as a clean one. The Symfony and Laravel `regex:lint` commands follow the
same rule; the language server logs the note, or shows the refusal and judges
no pattern. `validate`, `analyze` and the other commands that read one pattern
refuse a `--php-version` below 7.3 the same way, with exit code 2 and, under
`--json` where the command takes it, the envelope with stage `target`; the
PHPStan extension and the Psalm plugin refuse one too. A constraint the command cannot read (`*`, `<9`, a branch name)
falls back to the running PHP, with a note naming it: a `composer.json` the
command cannot read never stops a run.

Where the target is recorded depends on the format. The console format shows
it as a `Target` row in the banner, right under `Runtime`, with any `Note:`
lines from the resolution below the table — so it lives wherever the banner
lives: on the terminal, and in a shell redirect such as
`regex lint src/ > report.txt`, but never in the file named by `--output`,
which holds the report alone. The other machine formats but JSON keep
stdout report-only and print a stable stderr line instead:

```text
Target: PHP 8.2, PCRE2 10.40 (composer.json require.php)
```

Machine consumers that need the target programmatically should read the JSON
report's `target` key (see [JSON](#json) below) rather than parse that line;
with `--format=json` the notes stay on stderr, so a JSON pipeline that
discards stderr loses the why behind `target.php_source`. Two neighbouring
surfaces keep their own spelling: the language server logs its own
`Target: ...` line on initialization, and the Symfony and Laravel commands
print the stderr line for the JSON format too.

#### Several PHP versions

A pattern valid on the lowest PHP may be refused by a later one the project
installs on: PHP 8.5 refuses `\K` in a lookaround, which PHP 8.4 compiles.
When the target is a range, read from `require.php` or named by
`--php-version` or `phpVersion`, the command therefore also
validates every pattern at each PHP version above the floor where a rule of
the library changes, as long as the constraint allows it: today 8.3, 8.4,
8.4.25, 8.5 and 8.5.10. Each is judged with the PCRE2 release the order above
gives it. `>=8.2 <8.5` stops at
8.4.25, `~8.3.0` is 8.3 alone, and an open constraint such as `>=8.2` runs to
the newest version the library knows. Each branch of an OR constraint is also
validated at its own lowest version, unless a version already judged with
the same PCRE2 stands for its stretch between two rule changes: `~8.3.0 || >=8.5.3` is judged at
8.3, 8.5.3 and 8.5.10, and a pattern PHP 8.5 refuses is reported "On PHP 8.5.3
and later"; `8.1.0 || 8.1.1 || 8.1.2` is judged at 8.1 alone.

What runs where:

- **At the floor**, everything: validation, the lint rules, the ReDoS
  analysis and the optimizations. A pattern the floor refuses is reported
  there, once, and not validated elsewhere.
- **At every later version**, validation and three questions, each with its
  bullet below: does that version read a flag the floor finds useless, does an
  optimization hold there too, and does it read the pattern otherwise? The
  pattern is parsed and checked as that PHP and PCRE2 would compile it. A pattern the floor accepts and a later
  version refuses is reported as an error naming the versions that refuse it,
  and fails the run:

```text
  app/Example.php:3:12
      → /(?<=a\Kb)c/
    FAIL On PHP 8.5 and later: \K is not allowed in a lookaround from PHP 8.5, which compiles without PCRE2_EXTRA_ALLOW_LOOKAROUND_BSK.
         ↳         (?<=a\Kb)c
                             ^
         ↳ Up to PHP 8.4 a \K in a lookaround resets the start of the match from inside it: "(?=\Ka)" matches an empty string in "a", and "(?<=\Ka)b" matches "ab" in "ab". No spelling keeps that in general: rewrite the pattern without it.
```

  The lint changes no code. A `\K` alone at the start of a plain lookahead is
  the one case a spelling keeps: `(?=\Kab)a` resets the start of the match
  where `\K(?=ab)a` does, on every PHP, and the hint says
  `This \K opens the lookahead: write "\K(?=" for "(?=\K", which every PHP reads alike.`

- **A flag is useless when no version reads it.** A flag the lint rules find
  useless at the floor is checked again at each later version that accepts the
  pattern. It is reported, and an optimization drops it, only when each one
  finds it useless too. The `i` of `/(*UCP)[0-9]\xE9/i` makes `\xE9` match
  `\xC9` from PCRE2 10.35, which PHP 8.0 bundles, and nothing before. Under
  `>=7.4` the flag is not reported, and no optimization drops it. Under
  `~7.4.0` it is, and one does: the lint judges the whole PHP 7.4 series with
  the PCRE2 10.33 of PHP 7.4.0. PHP 7.4.12 and later bundle 10.35 too; name it
  with `--pcre-version=10.35` when no earlier PHP 7.4 runs the project.

- **An optimization holds on every version.** It is made for the floor and
  proven again at each later version that accepts the pattern: one of them that
  could match otherwise, and it is not suggested. `/^[\p{L}\p{N}\p{Pc}\w]+$/u`
  becomes `/^[\p{L}\p{N}\p{Pc}]+$/u` under `8.2 - 8.3`, whose `\w` is a
  letter, a digit or `_`. Under `>=8.2` it stays: from PCRE2 10.43, which
  PHP 8.4 follows, `\w` is a non-spacing mark too.

- **A pattern every version accepts but one reads otherwise** is a warning,
  `regex.lint.compat.meaningChanges`, naming the first version that parses it
  into another meaning: `/a{,3}/` is the text `a{,3}` under PCRE2 before 10.43
  (PHP 8.2 and 8.3) and `a` zero to three times from 10.43 (PHP 8.4). Write
  `a{0,3}` or `a\{,3}`, which every version reads alike; `"compat.meaningChanges":
  false` in `checks.lint.rules` turns the check off. The same warning names a
  change of meaning that keeps the tree, from the release table: a possessive
  `{1}+` on a group (PCRE2 10.34), a group that refers to itself, a repeated
  assertion holding a group and `(*UCP)` casing without UTF (10.35), a bare
  script name (10.40); see [the rules reference](../reference/rules/meaning-that-changes-across-php-versions.md).

The console banner names the floor, then the later versions judged:

```text
Target    : PHP 8.1, PCRE2 10.39 (regex.json); also PHP 8.2, 8.3, 8.4, 8.4.25, 8.5, 8.5.10
```

The JSON report lists every PHP and
PCRE2 it validated at under `target.range`, and the issue carries the lowest
one that refuses the pattern under `target`
([JSON output](../reference/json-output.md#target-linttarget)).

##### Naming a range

`--php-version` and `phpVersion` in `regex.json` take a range in the words
of `require.php`: a Composer constraint that names a lowest version. Each
of its versions is written `x.y`, `x.y.z` or `x.y.*`, the wildcard alone,
never after an operator (`">=8.1.*"` is refused, as Composer refuses it).
`>` is strict: `">8.4"` starts at 8.4.1, and `!=` leaves its version out:
`">=8.4 !=8.4.25"` judges 8.4.26 where 8.4.25 would stand. `regex.json` also
takes an object `{"min": …, "max": …}`, each bound a version string
(`"8.1"`) or a PHP_VERSION_ID (`80100`). `max` is included;
a `max` written `x.y` takes in the whole series. A range named this way
replaces `require.php`, so a project can judge fewer versions than it
installs on, or a range of its own where no `composer.json` sits beside
the code. In `regex.json`, an object `phpVersion` replaces the one of
`regex.dist.json` as a whole: a local file cannot override `max` alone.

| `phpVersion`                     | Versions judged                 |
|----------------------------------|---------------------------------|
| `"8.5"`                          | 8.5 alone                       |
| `">=8.5"`                        | 8.5, 8.5.10                     |
| `"8.4 - 8.5"`                    | 8.4, 8.4.25, 8.5, 8.5.10        |
| `{"min": "8.4", "max": "8.5"}`   | 8.4, 8.4.25, 8.5, 8.5.10        |
| `{"min": 80400, "max": 80599}`   | 8.4, 8.4.25, 8.5, 8.5.10        |
| `{"min": 80400, "max": 80500}`   | 8.4, 8.4.25, 8.5                |
| `"^8.1 <8.7"`                    | 8.1, 8.2, 8.3, 8.4, 8.4.25, 8.5, 8.5.10 |

A single version names that version only, even when `require.php` allows
more: `"8.5"` misses the rule that changes at 8.5.10, and `"8.1"` in a
library whose `require.php` is `>=8.1` judges 8.1 alone. To judge every
version the library installs on, write `">=8.1"`, or remove the key and let
`require.php` speak. A constraint with no lowest version (`"<=8.5"`, `"*"`),
a PHP_VERSION_ID inside a constraint (`">=80100"`), a bare major (`">=8"`)
and `runtime` inside a constraint are refused: the run stops with exit
code 2 and says what to write.

Quote a range on the command line: an unquoted `>` redirects the output,
`||` runs a second command, and Windows' `cmd.exe` drops a `^`:

```bash
vendor/bin/regex lint src/ --php-version='>=8.1'
```

`cmd.exe` takes no single quotes: there, the range goes between double
quotes (PowerShell takes either):

```bat
vendor\bin\regex lint src/ --php-version=">=8.1"
```

To judge one version of a project whose `require.php` spans
several, name it:

```bash
vendor/bin/regex lint src/ --php-version=8.2
```

Symfony's and Laravel's `regex:lint` judge the same range when they read
`composer.json`; their `php_version` setting takes a single version or a
Composer constraint, as `--php-version` does (`'>=8.1'`), but not the
`{min, max}` object, which is `regex.json`'s.

#### Code that runs on some PHP versions only

A pattern the code only runs on some of the versions judged is judged for
those alone: the lint narrows the versions, it never silences the pattern.
The guard around it says which:

```php
if (PHP_VERSION_ID >= 80400) {
    preg_match('/a{,3}/', $s);   // judged for 8.4 and later: a quantifier everywhere
}
preg_match('/a{,3}/', $s);       // regex.lint.compat.meaningChanges: text on 8.2 and 8.3
```

Under `require.php` `^8.2`, the first `a{,3}` is judged for 8.4, 8.4.25, 8.5
and 8.5.10, which all read a quantifier there, and is not reported; the
second is judged for the whole range, and PCRE2 before 10.43 (PHP 8.2 and
8.3) reads it as text.

The guards the lint reads:

- `PHP_VERSION_ID` or `\PHP_VERSION_ID` compared to an integer literal, on
  either side, with `>=`, `>`, `<`, `<=`, `===`, `!==`, `==` or `!=`;
- `version_compare(PHP_VERSION, '8.4', '>=')`, with a literal version (`x.y`
  or `x.y.z`) and one of `>=`, `ge`, `>`, `gt`, `<`, `lt`, `<=`, `le`;
- `&&` of those, in parentheses or not;

on the branches of an `if`, an `elseif` and an `else` (each where its
condition holds and the ones before it fail), and on the rest of a block
after `if (<guard>) { return; }`, `throw`, `continue`, `break` or `exit` alone
in the body, up to the next `case` of a `switch` or the end of a block of the
alternative syntax (`endforeach`, `else:`). An `if` that is itself the body
of a loop or of another `if` without braces
(`while ($more) if (PHP_VERSION_ID < 80000) break;`) is no early exit: what
follows the loop runs on every version. A function or a class
declared after such an exit is judged for the whole range: PHP declares those
of a file before running it, whatever the file returns. A file holding a
`goto` reads no early exit. With `nikic/php-parser` installed, the lint also reads them on
the branches of a ternary, on the arms of `match (true)` and in the
alternative syntax (`if (...): ... endif;`); the tokenizer, which reads the
files otherwise, does not, and judges those for the whole range. Anything else is no guard, and the pattern is judged for the whole
range: a negation (`!(PHP_VERSION_ID >= 80400)`), an `||`, a comparison with
anything but a literal, an `&&` one side of which is no guard,
`version_compare()` with `==` or `!=`, a guard in the calling function. In a
namespace, an unqualified `PHP_VERSION_ID` is read only when the file
declares no constant of that name. A pattern held in a constant or a property
is judged where its literal is written, as for `@regex-ignore`: a guard
around the call does not narrow it, and a constant of another file is
judged by the guards of that file. A guard that keeps no version of the
range leaves the pattern unjudged: the code never runs there.

Where no guard says it, `@regex-target` names the versions, as a Composer
constraint after `php`, `pcre`, or both:

```php
preg_match('/(?a)\d+/', $s); // @regex-target php>=8.4

// @regex-target-next-line pcre>=10.43
preg_match('/(?a)\d+/', $s);

/**
 * @regex-target php>=8.4 pcre>=10.43
 */
final class AsciiMatcher
{
    // every pattern of the class is judged for 8.4 and later
}
```

Under `require.php` `^8.2`, `(?a)` (an option PCRE2 10.43 added) is judged
for 8.4, 8.4.25, 8.5 and 8.5.10, and not reported; without the marker, PHP
8.2 refuses it. The versions judged are the lowest one the marker keeps, with
the PCRE2 the [target order](#target-php-and-pcre2) gives it, then each later version of the
range it keeps. `pcre>=10.43` keeps the versions whose PCRE2 is 10.43 or
later.

- **Placement.** As for `@regex-ignore`: `@regex-target` covers the last line
  of its comment, `@regex-target-next-line` the line after it. In a doc
  comment that opens its line, `@regex-target` covers the statement or the
  declaration after it, whole: a class, an interface, a trait, an enum, a
  function, a method, a constant.
- **Several markers.** Markers that cover one line all apply, and so does
  the guard around them: the versions judged are those every one keeps.
- **A marker that keeps no version** of the range, `php>=9.0` under `^8.2`, is
  an error, `regex.target.empty`, on the marker's line, and the patterns it
  covers are not judged. Under one version named, `--php-version=8.2`, the
  range is the 8.2 series.
- **A marker that cannot be read**, `php>=eight`, is an error,
  `regex.target.invalid`, and the patterns it covers are judged for the whole
  range.
- **In the JSON report**, an issue of a pattern a guard or a marker narrows names the version that
  reported it in `target` and the constraint in `target.guard` (`>=8.4`), the
  PCRE2 part in `target.guard_pcre`
  ([JSON output](../reference/json-output.md#issue-target-lintresultsissuestarget)).

The PHPStan extension, the Psalm plugin and the language server read the
same markers.

Single-pattern commands, such as `analyze` or `validate`, judge for the
running PHP unless `--php-version`, `--pcre-version` or `--locale` is given
(see [Target PHP and PCRE2](#target-php-and-pcre2)). Their banner shows a
`Target PHP` row only when one of those flags is passed: the PHP, PCRE2 and
locale judged, where they came from, and the later versions of a range.
Guards and markers do not apply to them: they read no code around the
pattern.

### Errors and Exit Codes

`lint` exits with the codes every command uses (see
[Exit Codes](#exit-codes)). What each command counts as a problem (code 1):

| Command                                      | Exits with 1 when                                                                  |
|----------------------------------------------|------------------------------------------------------------------------------------|
| `lint`                                       | A pattern does not compile, a ReDoS verdict reproduced at high or above, or a lint rule of error severity fires (warnings and infos alone leave 0), unless `--generate-baseline` writes them to a baseline, which leaves 0; or the files cannot be read; or a worker fails or exits |
| `validate`, `parse --validate`, `analyze`, `explain` | The pattern is invalid, a semantic error such as `/(?<=a+)b/` included, or a later version of a range named with `--php-version` refuses it |
| `parse`, `diagram`, `highlight`              | The pattern does not parse, or a later version of a range named with `--php-version` refuses it |
| `graph`                                      | The pattern does not parse, a later version of a range named with `--php-version` refuses it, or it cannot be drawn as an automaton |
| `transpile`                                  | The pattern is invalid, cannot be written in the dialect, or a later version of a range named with `--php-version` refuses it |
| `format`                                     | The pattern does not parse, a later version of a range named with `--php-version` refuses it, or the formatter could not prove its output the same pattern; a refusal leaves 0 |
| `generate`                                   | The pattern does not parse, the PCRE2 that runs does not compile it, no string was found for it (no sample PCRE2's interpreter matches, no match of the length asked for, fewer different strings than `--count` asks for, or with `--near-miss` no near miss), or a later version of a range named with `--php-version` refuses it |
| `debug`                                      | The pattern is invalid, a semantic error such as `/(?<=a+)b/` included, in every format, or a later version of a range named with `--php-version` refuses it |
| `analyze`, `debug`                           | `--redos-mode=confirmed` reproduces a ReDoS verdict of high severity or more, at or above `--redos-threshold`, on the running PCRE, or proves one it cannot replay because `ini_set()` is disabled |
| `compare`                                    | The answer is no: the patterns intersect, the first is not a subset of the second, or they differ; or they cannot be compared; or a later version of a range named with `--php-version` refuses either pattern |
| `redos`                                      | PHP refuses to compile the pattern or the `--safe` one, or a later version of a range named with `--php-version` refuses either; a slow run alone leaves 0 |
| `self-update`                                | The update fails, or the latest release is older than the one installed, or its version cannot be read, without `--force` |

Every command also exits with 1, `Error: A regex of the library gave up: …` on
stderr, when one of the library's own regexes gives up: `pcre.backtrack_limit`
or `pcre.recursion_limit` stands below PHP's default and `ini_set()` cannot
raise it. No verdict is given on the pattern; raise the limit, or allow
`ini_set()`. An unknown command or option, a value an option does not take and
a file not found are still said as such. A value of `--php-version`, which a
regex of the library reads, gets the message above, right or wrong. So does a
locale other than `C` that the machine has, given to `--locale`: its character
tables are read with regexes. One the machine does not have, `--locale=zz`, is
said as such where the JIT of PCRE runs, and gets the message above where it
does not. It gets it with the JIT too when the PHP to judge for is read from a
file, by a regex that runs first: `regex lint` reads the PHP constraint of
`composer.json` and its `config.platform.php`, and `regex lint` and
`regex debug` the `phpVersion` of `regex.json`.

The lint rules of error severity target patterns that compile but do not do
what they say without `/u`: a multibyte character in a class, a quantified
multibyte character, a Unicode property. The `lint` summary counts them as lint
errors (`FAIL 1 lint errors, 2 warnings, 0 optimizations.`), apart from the
invalid patterns, which PCRE refuses to compile. Every other rule is a warning or
an info, printed without changing the code.

A theoretical ReDoS verdict is a warning, as it is for `lint`: it is printed
and leaves the code at 0, proven or not. A verdict the confirmed mode did not
reproduce (`Not reproduced on PCRE2 …`), and a polynomial verdict, which is
never replayed, leave 0 too.

Code 2 covers an unknown command or option, an option without its value or
with a value the command does not accept (an unknown `--format`, `--dialect`,
`--method` or `--redos-mode`, an invalid `--php-version` or `--pcre-version`,
a `--locale` this machine cannot set),
a missing pattern, an argument the command does not take (one pattern more
than it reads, or anything after `version`, `self-update`, `lsp` or `mcp`),
a target given to `lsp` (the server reads it from the editor), an
`--input-file` that cannot be read, an `--output` file that cannot be written,
a `regex.json` that cannot be read (`lint` and `debug`), and, for `lint`, a
target PHP of 7.2 or earlier, which ships PCRE1: one named outright, or a
`composer.json` that allows no PHP of 7.3 or later (see
[Target PHP and PCRE2](#target-php-and-pcre2)) — in which case nothing was
scanned. `regex` run without a command prints the help and exits
with 2, as `regex help` with an unknown command does.

Every command that PHP stops with a fatal error (`memory_limit`, a time
limit) exits with 1, not PHP's 255, and stderr gets the error line, as for
any other failure:

```text
Error: Fatal error: Allowed memory size of 134217728 bytes exhausted (tried to allocate 2097152 bytes)
```

With `--format=json` the command prints the
[error envelope](../reference/json-output.md#the-error-envelope), stage
`internal`, and `lint` the failure document of its other machine formats
(see below), with or without `--jobs`: PHP's own message goes to
stderr then, off the document. Otherwise it stays where `display_errors`
sends it.

For `lint`, code 2 also covers the paths it is given, as it does for
Symfony's and Laravel's `regex:lint`:

| Case                                                         | Exit code | JSON `stage` |
|--------------------------------------------------------------|-----------|--------------|
| A path on the command line that does not exist               | `2`       | `usage`      |
| A path listed in `regex.json` that does not exist            | `2`       | `config`     |
| A `--baseline` file that is missing, cannot be read, or is not a baseline | `2` | `usage` |
| A `--generate-baseline` file that cannot be written          | `2`       | `usage`      |
| An `--output` file that cannot be written                    | `2`       | `usage`      |
| A path that exists but holds no pattern                      | `0`       | none         |

With `--format=json`, a configuration or command-line error is printed on
stdout as the error envelope, `{"error": "...", "stage": "config"}` (stage
`usage` for the command line, a path argument that does not exist included,
`config` for a path in `regex.json` that does not exist, `collect` when the
files cannot be read, `analyze` when a worker fails or exits, `internal` for
a fatal error of PHP, in a worker as in a run in one process), so that stdout
always holds one JSON document. See
[the error envelope](../reference/json-output.md#the-error-envelope).

The other machine formats hold their document as well, so that a CI step
reading it does not get an empty file. The error line goes to stderr, and
stdout holds the error in the format asked for (a run ended by a signal,
Ctrl-C or a cancelled job, prints nothing there: read its exit code):

- `github`: one `::error` annotation, on the file or directory the error
  names when it names one (`::error file=missing::Path not found: missing`),
  the `regex.json` an error of the configuration comes from included;
- `checkstyle`: one `<error severity="error">`, in a `<file>` named after
  the file or directory the error names (the `regex.json` an error of the
  configuration comes from), `.` when it names none;
- `junit`: one failing test case, the error as its message;
- `sarif`: a run whose invocation is not successful, with the error in a
  notification, on the file or directory it names, and no `results`;
- `gitlab`: one finding of severity `blocker`, on the file or directory the
  error names, `.` when it names none.

The exit code is the run's. The console format prints the error on stderr
only. Some installs of PHP 8.1 write nothing once a process has run out of
memory: the report is then empty, and the exit code, 1, alone tells.

### IDE Integration

Enable clickable file links in lint output:

```json
{
  "ide": "phpstorm"
}
```

**Supported IDEs:**
- `"phpstorm"` - phpstorm://open?file=%f&line=%l
- `"vscode"` - vscode://file/%f:%l
- `"textmate"` - txmt://open?url=file://%f&line=%l
- `"sublime"` - subl://open?url=file://%f&line=%l
- `"emacs"` - emacs://open?url=file://%f&line=%l
- `"atom"` - atom://core/open/file?filename=%f&line=%l
- `"macvim"` - mvim://open?url=file://%f&line=%l
- `""` - Disable clickable links

Any other value is a URL template of your own, which holds at least one of
these placeholders, filled in for each link:

| Placeholder          | Filled in with                                   |
|----------------------|--------------------------------------------------|
| `%f` or `%file%`     | The absolute path of the file, URL-encoded       |
| `%relFile%`          | The path relative to the working directory, URL-encoded |
| `%l` or `%line%`     | The line                                         |
| `%c` or `%column%`   | The column                                       |

```json
{
  "ide": "myeditor://open?file=%f&line=%l&column=%c"
}
```

A value that is no IDE name and holds no placeholder is refused.
A link whose address is not valid UTF-8, or holds a control character (an
escape, a line break, a C1 control) or a `>`, is not written: the pen, or
the file name in the Symfony and Laravel `regex:lint` commands, is printed
without it, so a template from a project's configuration cannot send the
terminal a sequence of its own. Write such characters URL-encoded (`%1B`,
`%3E`).

---

## Ignoring Patterns

### Inline Comments

`// @regex-ignore` at the end of a line silences the issues of that line;
`// @regex-ignore-next-line` silences those of the line after the comment.
A marker starts its comment (after `//`, `#`, `/*` or `/**`) or a line of a
doc comment: one quoted or met in the middle of a sentence is prose about the
markers, and does nothing.

```php
// @regex-ignore-next-line
preg_match('/(a+)+$/', $input);
```

A pattern read through a constant, a variable or a property is silenced on
the line of its literal, where it is reported, not on the call:

```php
private const LEGACY = '/(a+)+$/'; // @regex-ignore
```

In a Twig template, the marker is a Twig comment, on the line or the line
before: `{# @regex-ignore #}`, `{# @regex-ignore-next-line #}`, with the
same words after it.

A marker may name the issues it silences, comma-separated, right after it.
The other issues of the line are still reported:

```php
preg_match('/\d+[11]/i', $input); // @regex-ignore regex.lint.flag.useless.i
```

The identifiers are the `issue_id` of the JSON report (the error code, such
as `regex.group.unclosed`, for a pattern that does not compile). An issue of
the lint may be named without `regex.lint.`, as `regex.json` names it:
`// @regex-ignore flag.useless.i, redos` names `regex.lint.flag.useless.i`
and `regex.lint.redos`. The list ends at the first word that is neither an
identifier starting with `regex.` nor the short id of an issue of the lint;
that word and the rest of the comment, or all of it after a marker that names
nothing, is a note for the reader: `// @regex-ignore legacy input, see #12`
silences the whole line.

The grammar, after the marker and one space or tab:

```text
list       = identifier { [ " " | "\t" ] "," [ " " | "\t" ] identifier }
identifier = "regex." word { "." word }        (as written)
           | short-id                           (read as "regex.lint." short-id)
word       = one or more of A-Z a-z 0-9 _
short-id   = the id of a lint rule or analysis issue, without "regex.lint.",
             not followed by "-"
```

#### Markers that silence nothing

A marker left behind once its issue is fixed would silence the next issue of
its line unseen. The lint reports each marker that silences nothing, and each
identifier of a marker that silences no issue of that name, as an error,
`regex.ignore.unmatched`, on the line of the marker:

```text
src/Legacy.php:14  The @regex-ignore marker silences nothing: no issue is reported on line 14. Remove it.
src/Legacy.php:20  The @regex-ignore marker names regex.lint.redos, which no issue reports on line 20. Remove the identifier.
```

An identifier naming a check the run leaves off is passed over, as CI often
runs the lint and the ReDoS analysis apart on the same code: `regex.lint.redos`
in a run without `--redos`, a lint rule `checks.lint.rules` turns off (or one
off by default and not turned on), `regex.optimization` under `--no-optimize`,
`regex.lint.complexity` without `checks.complexity`, an error code under
`--no-validate`, `regex.lint.compat.meaningChanges` when one PHP version is
judged, `regex.lint.source.dynamic`, `regex.lint.source.dynamicPart` or
`regex.lint.source.quotedPart` without `--report-dynamic`. A marker whose
every identifier is passed over is not reported. An
identifier that names no check the library knows is reported all the same,
by name. `--no-report-unmatched-ignores` turns the report off for one run,
and `"reportUnmatchedIgnores": false` in `regex.json` for every run. The
report itself is never silenced by a marker.

### Config Exclude

In `regex.json`:
```json
{
  "exclude": ["src/Legacy", "src/Deprecated"]
}
```

An exclude, in `regex.json` or as `--exclude`, is a directory name, left out
wherever it stands below a linted path (`tests` leaves out `src/Bundle/tests/`
too), or the path of a file or a directory, from the working directory, behind
`./` or absolute: `src/Kernel.php`, `./var/cache`, `/srv/app/build`. A file
named on the command line is linted whatever the excludes say. An excluded
directory is not entered, so one the lint cannot read, as a cache a container
wrote as another user, does not stop the run. One the lint walks and cannot
read stops it, named: `Error: Failed to collect patterns: The directory
"./var/cache" cannot be read.`, exit code 1. An `exclude`
key, even an empty list, or an `--exclude` replaces the default `vendor`: list
`vendor` again to keep it out.

---

## Output Formats

### Console (Default)

Human-readable colored output for terminal.

`parse`, `analyze` and `validate` echo the pattern, its error and the caret
line under it in display form: a control character, a character that hides
or moves text, or an invalid byte is spelled as PCRE reads it in the
pattern's mode, per byte in byte mode (`\xE2\x80\xAE`) and per code point in
UTF mode, under `u` or after a leading `(*UTF)` (`\x{202E}`), and the pattern
is then printed without colours. The caret stays under the character at
fault. JSON output keeps the pattern as given, except that each invalid
UTF-8 byte becomes the text `\xNN`, in uppercase hexadecimal (`\xFF`); the
caret of a snippet moves with it, under the same character, in every machine
report.

`lint` ends its report on a summary line, then, when some pattern arguments
are built at run time, on the number it could not verify:

```
  PASS 1 warnings, 1 infos found, 0 optimizations available.
  Not verifiable: 3 pattern arguments (1 dynamic, 1 around a dynamic part, 1 around preg_quote())
```

The three figures are those of
[Arguments built at run time](#arguments-built-at-run-time); one that is
zero is left out, and the line is not printed when all three are. On a
large codebase it reads, for example,
`Not verifiable: 5805 pattern arguments (2168 dynamic, 2416 around a dynamic part, 1221 around preg_quote())`.

### JSON

```bash
vendor/bin/regex lint src/ --format=json

# The sample below: one invalid pattern, one replayed ReDoS verdict
vendor/bin/regex lint src/ --redos --redos-mode=confirmed --no-lint --no-optimize --format=json
```

**Output (trimmed):**
```json
{
    "target": {
        "php": "8.4.26",
        "pcre": "10.49",
        "php_source": "running PHP",
        "pcre_source": null,
        "locale_source": null,
        "range": [
            {
                "php": "8.4.26",
                "pcre": "10.49"
            }
        ]
    },
    "stats": {
        "errors": 2,
        "warnings": 0,
        "optimizations": 0,
        "redos_errors": 1,
        "infos": 0,
        "lint_errors": 0,
        "parser_fallbacks": 0,
        "not_analyzed": 0,
        "arguments_constant": 2,
        "arguments_finite_set": 0,
        "arguments_quoted_shell": 0,
        "arguments_raw_shell": 0,
        "arguments_opaque": 0
    },
    "results": [
        {
            "file": "src/Example.php",
            "line": 3,
            "column": 12,
            "file_offset": 18,
            "source": "preg_match()",
            "pattern": "/(?<=a+)b/",
            "expression": null,
            "location": null,
            "issues": [
                {
                    "severity": "error",
                    "file": "src/Example.php",
                    "line": 3,
                    "column": 12,
                    "file_offset": 18,
                    "offset": 0,
                    "end": null,
                    "issue_id": "regex.lookbehind.unbounded",
                    "docs_url": null,
                    "message": "Lookbehind is unbounded. PCRE requires a bounded maximum length.",
                    ...
                    "validation": { ... },
                    "analysis": null,
                    "target": null
                }
            ],
            "optimizations": []
        },
        {
            "file": "src/Example.php",
            "line": 4,
            ...
            "pattern": "/^(a+)+$/",
            "issues": [
                {
                    "severity": "error",
                    ...
                    "issue_id": "regex.lint.redos",
                    "docs_url": "https://php-regex.com/reference/rules/catastrophic-backtracking/",
                    "message": "Exponential backtracking (proven). Severity: CRITICAL, confidence: HIGH.",
                    "hint": "Attack: \"a\" x n . \"!\" Replayed on PCRE2 10.49: preg_match fails from length 17 (backtrack_limit 100000, JIT off). ...",
                    "source": "preg_match()",
                    "validation": null,
                    "analysis": { ... },
                    "target": null
                }
            ],
            "optimizations": []
        }
    ]
}
```

`stats.errors` counts every error; `stats.redos_errors` counts the ReDoS errors
among them and `stats.lint_errors` the lint rules of error severity that fired;
`stats.infos` counts the issues of severity `info`; `stats.parser_fallbacks` counts
the files the PHP parser could not read, whose patterns the tokenizer read instead;
`stats.not_analyzed` counts the patterns past one of the library's own limits,
among the warnings: the run has no verdict on them, and the summary says so,
`PASS 1 warnings (1 not analyzed) found`. Such a run still exits as its warnings
leave it, 0 when nothing else fails.
The five `stats.arguments_*` keys count the pattern arguments of the PHP calls
the lint reads, each under what the lint made of it: `arguments_constant` for one
pattern, `arguments_finite_set` for several, and, for those it could not verify,
`arguments_opaque`, `arguments_raw_shell` and `arguments_quoted_shell`, the
`dynamic`, `around a dynamic part` and `around preg_quote()` figures of the
console's `Not verifiable` line (see
[Arguments built at run time](#arguments-built-at-run-time)).
Every key is always present,
`0` when there is none, and every issue carries every key, `null` when it does
not apply. An issue's `severity` is `error`, `warning` or `info`, from the
severity of the rule that reported it (see
[Severity in Each Format](../reference/diagnostics.md#severity-in-each-format)).
Results are sorted by file, line and column, the same whatever `--jobs` says.

The [JSON output reference](../reference/json-output.md) lists every key of
this report and of the other commands' JSON (`analyze`, `debug`, `redos`,
`transpile`), with the units of each position, the error envelope and what a
minor release may add.

### GitHub Actions

```bash
vendor/bin/regex lint src/ --format=github
```

**Output:**
```
::error file=src/Example.php,line=3,col=16,title=Semantic (regex.lookbehind.unbounded)::Lookbehind is unbounded. PCRE requires a bounded maximum length.%0ALine 1: (?<=a+)b%0A        ^%0ASuggestion: Use a bounded quantifier instead of "+".
```

This is `if (preg_match('/(?<=a+)b/', $input)) {` on line 3. `col` is the
column of the pattern in the file, its opening quote, the `column` of the JSON
report; it is left out when the column is unknown, as for a pattern not read
from a PHP string. The message is escaped as GitHub's format requires: a
newline is `%0A`, a carriage return `%0D` and `%` is `%25`. In the `file` and
`title` properties, `:` and `,` are escaped too, as `%3A` and `%2C`. A lint
rule, a ReDoS verdict or another issue the [rule reference](../reference/rules.md)
explains ends its message with `Read more: ` and the address of its section,
as `https://php-regex.com/reference/rules/useless-quantifier/`.

### Checkstyle (for CI)

```bash
vendor/bin/regex lint src/ --format=checkstyle --output=checkstyle.xml
```

Each `<error>` names the issue in `source`, as the JSON report's `issue_id`
(`regex.lint.quantifier.nested`, `regex.group.unclosed`), and `php-regex` for
an issue that has none. A lint rule, a ReDoS verdict or another issue the
[rule reference](../reference/rules.md) explains ends its `message` with
`Read more: ` and the address of its section.

### JUnit

```bash
vendor/bin/regex lint src/ --format=junit --output=junit.xml
```

### SARIF

[SARIF](https://docs.oasis-open.org/sarif/sarif/v2.1.0/sarif-v2.1.0.html) 2.1.0
is the format GitHub code scanning reads (see
[Code scanning](#code-scanning)), and some editors.

```bash
vendor/bin/regex lint src/ --format=sarif --output=regex.sarif
```

The report describes every rule of the lint once, with its page of the
[rule reference](../reference/rules.md), then lists one result per issue.
This is `if (preg_match('/(?<=a+)b/', $input)) {` on line 3:

```json
{
    "ruleId": "regex.lookbehind.unbounded",
    "level": "error",
    "message": {
        "text": "Lookbehind is unbounded. PCRE requires a bounded maximum length.\nLine 1: (?<=a+)b\n        ^\nSuggestion: Use a bounded quantifier instead of \"+\"."
    },
    "locations": [
        {
            "physicalLocation": {
                "artifactLocation": {
                    "uri": "src/Example.php",
                    "uriBaseId": "%SRCROOT%"
                },
                "region": {
                    "startLine": 3,
                    "startColumn": 16,
                    "endLine": 3,
                    "endColumn": 40
                }
            }
        }
    ],
    "partialFingerprints": {
        "phpRegexFinding/v1": "31c6dbb22022a758c806384aaa18f900"
    }
}
```

- `level` is `error`, `warning` or `note`, the `info` of the JSON report.
- `region` runs from the start of the pattern to the end of its line, or from
  the start of the replacement or of the `preg_quote()` call the issue is
  about. Its columns count UTF-16 code units, as GitHub and the editors do,
  where the `column` of the JSON report counts bytes. A pattern whose column
  is unknown, or whose line is not UTF-8, has its line alone. An issue past
  the end of its file, as the entry of a baseline whose code is gone, is on
  the last line.
- `uri` is relative to the directory the run started in, `%SRCROOT%`; the
  report does not say where that is on your machine. A file outside it has an
  absolute `file://` address.
- `phpRegexFinding/v1` names the issue by its identifier, its file and the
  exact pattern, as a [baseline](#baseline) does: it stays the same when the
  line moves or the message is reworded. An issue about a replacement, a
  `preg_quote()` call or an argument built at run time is named by that text
  in place of the pattern, and a marker that silences nothing by its file
  alone. When two issues of a file have the same name, their order in the
  report tells them apart. GitHub does not read it: it follows an alert by a
  hash of the line, which its upload action computes.
- A `{` or a `}` in a message, or in the text of a rule, is written twice,
  {% raw %}`a{{2}}`{% endraw %}, as SARIF asks: a single one names an argument of the message. A
  pattern that holds `[a-f](12)` is quoted as it is, though SARIF writes a
  link so and has no other spelling for a text that is none: a viewer may show
  a link there, to the address between the parentheses when the pattern holds
  one.

### GitLab Code Quality

The report GitLab reads as an `artifacts:reports:codequality` file (see
[GitLab CI](#gitlab-ci)).

```bash
vendor/bin/regex lint src/ --format=gitlab --output=gl-code-quality-report.json
```

The same line 3 gives:

```json
[
    {
        "description": "Lookbehind is unbounded. PCRE requires a bounded maximum length.\nSuggestion: Use a bounded quantifier instead of \"+\".",
        "check_name": "regex.lookbehind.unbounded",
        "fingerprint": "31c6dbb22022a758c806384aaa18f900",
        "severity": "major",
        "location": {
            "path": "src/Example.php",
            "lines": {
                "begin": 3
            }
        }
    }
]
```

- `severity` is `major` for an error, `minor` for a warning and `info` for an
  info. An error the ReDoS analysis rates critical is `critical`. A run that
  stops before its report prints one finding, a `blocker`, on the standard
  output: `--output` then writes no file.
- `fingerprint` names the issue as the SARIF report does, by its identifier,
  its file and the exact pattern, or what stands in its place: it stays the
  same when the line moves, so a merge request does not show an old issue as
  new. No two issues of a report share one: when two issues of a file have the
  same name, their order in the report tells them apart, so once the first is
  fixed the second has the fingerprint of the first.

---

## Lint Options

| Option              | Description                                        |
|---------------------|----------------------------------------------------|
| `--exclude <path>`  | Exclude path (repeatable)                          |
| `--min-savings <n>` | Minimum optimization savings, in characters: a whole number, 0 or more; anything else is a usage error (exit 2) |
| `-j, --jobs <n>`    | Parallel workers, a whole number of 1 or more (default: the logical CPUs, see [Parallel workers](#parallel-workers)) |
| `--format <format>` | Output format (console, json, github, checkstyle, junit, sarif, gitlab) |
| `--json`            | Same as `--format=json`                            |
| `--output <file>`   | Also write the report to a file                    |
| `--baseline <file>` | Leave out the issues a baseline file lists (see [Baseline](#baseline)); `--baseline=<file>` works too |
| `--generate-baseline <file>` | Write every issue of this run to a baseline file; `--generate-baseline=<file>` works too |
| `--no-report-unmatched-ignores` | Do not report the inline markers and baseline entries that silence nothing |
| `--report-unmatched-ignores` | Report them when `regex.json` turns the report off (the default) |
| `--report-dynamic`  | List each pattern argument built at run time as an info (see [Arguments built at run time](#arguments-built-at-run-time)) |
| `--no-report-dynamic` | Do not list them when `regex.json` turns the list on (the default) |
| `--redos`           | Run the ReDoS analysis, off by default             |
| `--no-redos`        | Skip it when `regex.json` turns it on              |
| `--redos-mode <mode>` | `off`, `theoretical` or `confirmed`; `off` is `--no-redos` |
| `--redos-threshold <sev>` | Lowest severity replayed and failing the run, and reported: low, medium, high, critical |
| `--no-validate`     | Skip validation                                    |
| `--no-optimize`     | Disable optimization suggestions                   |
| `--lint`            | Run the lint rules (the default)                   |
| `--no-lint`         | Skip the lint rules                                |
| `--enable-rule <id>` | Turn a lint rule on (repeatable)                  |
| `--disable-rule <id>` | Turn a lint rule off (repeatable)                |
| `--interop <presets>` | Libraries to read patterns from, every preset by default (comma separated, `none` turns every preset off, as `--no-interop` does) |
| `--no-interop`      | Turn off every wrapper preset; the native calls (`preg_*`, `RegexIterator`, `filter_var()`) and the functions you configure are still read |
| `--no-twig`         | Skip the `matches` patterns of the Twig templates under the paths |
| `--pattern-function <spec>` | Extra call carrying a pattern (repeatable) |
| `-v, --verbose`     | Detailed output                                    |
| `--debug`           | Debug information                                  |

> **Note:** ReDoS analysis is disabled by default for performance. Enable it with `--redos` or via configuration. The default threshold is `high`: a proven quadratic pattern is `medium`, and is reported with `--redos-threshold=medium` only.

`--redos-mode` takes `off`, `theoretical` or `confirmed`, as in `analyze`
and `debug`; `off` skips the analysis, as `--no-redos` does, and the last of
them wins. The confirmation always runs without JIT. Any other mode is a usage
error (exit code 2), as is an unknown `--format`, and an `--enable-rule` or
`--disable-rule` id that `checks.lint.rules` in `regex.json` would refuse
(`Unknown lint rule "quantifer.nested" in --disable-rule. Did you mean "quantifier.nested"?`).
Both options take the id without `regex.lint.` or in full, after a space or
an `=`.

`--report-dynamic` adds one issue of severity `info` per pattern argument
built at run time, and leaves the exit code as it is. With
`--format=github` each one is a `notice` annotation, and GitHub shows only
the first few annotations of a step, ten of each level today: on a large
project, read the list from the console or the JSON report.

When `nikic/php-parser` is installed, and the lint reads files with it, a
file the PHP parser cannot read (a syntax error, for one) is read again
with PHP's tokenizer, so its patterns are still linted. The run counts such
files in `stats.parser_fallbacks` of the JSON report, never as an error, and
`--verbose` names each one with the parser's message:

```text
  Parsed with the tokenizer: src/Broken.php (Syntax error, unexpected EOF on line 12)
```

Outside the console format, that line goes to stderr, so that stdout holds
the report alone.

### Parallel workers

Without `--jobs` (or `"jobs"` in `regex.json`), the lint runs one worker per
logical CPU the process may use: the CPUs it is pinned to on Linux, else
`nproc` or `sysctl hw.logicalcpu`, else `/proc/cpuinfo`. Inside a container,
the cgroup CPU quota (`docker run --cpus=2`) and `KUBERNETES_CPU_LIMIT` cap
that number, a fraction rounding up, and so does the cgroup memory limit
(`docker run --memory=1g`): each worker is a copy of the main process, so the
limit holds the main process and as many workers as fit beside it, at least
one. `regex:lint` in Symfony and Laravel counts the same way. Without the
`pcntl` extension, on Windows for one, the lint runs in one process and the
banner says so beside the count asked for. Elsewhere the banner shows the
number planned; the `Processes:` line under the report shows the number of
workers the run started, 1 when it had a single file or pattern to share out.

The workers take the files, then the patterns, a few at a time, as each one
finishes the last, and report as they go: the progress moves with the work
and its clock keeps running while the run waits. The console format shows
each step and its progress on stderr, so that
`vendor/bin/regex lint src/ > report.txt` keeps the report alone:

```text
  [1/3] Scanning files
   Patterns
       1240/4510 [▓▓▓▓▓▓▓░░░░░░░░░░░░░░░░░░░░░]  27%    00:04
```

Step 1 names what it reads on a line above its bar, so that its bar lines up
with those of the next steps: `Finding files`, then `Declarations` (the files
read for the `#[RegexPattern]` functions they declare, see [Patterns Behind a Wrapper](#patterns-behind-a-wrapper)),
`Functions` when namespaced functions are read too, then `Patterns`. Step 2
analyses the patterns, step 3 suggests the optimizations; with
`--no-optimize` the run has two steps. The bar is drawn where stderr is a
terminal, whatever stdout is. Without a terminal there, in a CI log or
`2>steps.log`, the bar is not drawn: a line every 30 seconds says where a long step stands,
such as `   7449/24824 (30%) 01:30` under `[2/3] Analyzing patterns`.
When no worker has reported for 10 seconds, the run names the file it is
held on, the first file of the oldest share still being worked on
(`Still on src/web/Request.php`): above the bar in a terminal until the next
file is done, on a line of its own in a log. The 10 seconds start when the
workers get their first files: the time spent starting them, which a large
process on a slow machine can make seconds, is not counted. `regex:lint` in
Symfony and Laravel does the same.

A worker that fails or exits, the system killing it for memory for one,
stops the run with exit code 1 and a message naming the files it was
reading:

```text
Error: Parallel analysis failed: a worker exited unexpectedly while reading src/Huge.php and 41 more
```

With `--format=json` the error envelope says `"stage": "analyze"` (see
[JSON output](../reference/json-output.md)). A worker that dies of a fatal
error of PHP, `memory_limit` for one, stops the run as a run in one process
stops on it: in PHP's words, stage `internal`, exit code 1, with the files
the worker was reading.

```text
Error: Fatal error: Allowed memory size of 134217728 bytes exhausted (tried to allocate 2097152 bytes) (in src/Huge.php and 41 more)
```

What PHP displays of an error in a worker goes to stderr, never into the
report on stdout. `--jobs=1` runs everything in one process.

The main process holds what the workers found in about the memory a run
in one process takes. One that dies all the same, of a fatal error such as
PHP's `memory_limit`, ends its workers on its way out and removes the
results they handed over (`regex-lint-*` files in the temp directory). So
does one stopped by `SIGINT` (Ctrl-C), `SIGTERM` or `SIGHUP`: it ends its
workers first, then dies of the signal, with the exit status the signal
gives (130, 143, 129 in a shell); on a PHP without the `posix` extension it
fails with exit code 1 and names the signal. A signal the process ignores stays
ignored: `nohup` ignores `SIGHUP` for the command it runs, and a shell
script `SIGINT` for one it runs in the background.

### Unicode classes between runs

The ReDoS analysis, the automata and the lint rules that ask them read the
characters a Unicode class matches (`\p{Han}`, `\w` under `/u`, `[[:alpha:]]`)
from the running PCRE2, by matching it over every code point: a few
milliseconds per class, once per process. The binary keeps nothing between
runs, unless `--cache-dir <dir>` names a directory to keep those answers in:

```bash
vendor/bin/regex lint src/ --redos --cache-dir=var/cache/regex
```

The next run reads them back instead of asking the engine again; the
workers of `--jobs` share them. For the characters a class writes under `i`,
one answer is kept for all of them, which characters may have another case:
each run asks the engine for the other cases of each class again, in less
than a millisecond for most. Each answer is one small text file under
`<dir>/class-sets-<hash>/`, `<hash>` naming the library release, the PHP
and the PCRE2 that gave it, so an upgrade of any of them reads the classes
again. A directory other users may write into, or one another user owns,
is not read; one that cannot be written keeps nothing, and the run goes on.
Outside Windows the owner is checked with `posix_geteuid()`: where
`ext-posix` is missing or the function is disabled, `--cache-dir` keeps
nothing and makes no directory, and each run reads the classes again. Removing the directory
empties it. On about 1,800 Unicode patterns gathered from open-source
projects, `--redos` on, a second run takes about 2.3 s where the first takes
2.7 s.

### Baseline

A baseline records the issues a codebase has today, so that a CI run fails
only on new ones:

```bash
vendor/bin/regex lint src/ --generate-baseline regex-baseline.json
vendor/bin/regex lint src/ --baseline regex-baseline.json
```

Both options take their file after a space or an `=`.

- **What an entry matches.** An issue is left out when an entry has the same
  issue identifier, the same file and the same pattern (compared by a hash of
  its exact bytes). The line only decides between entries that share all
  three, so moving a pattern down a file, or a message reworded in a newer
  release, does not bring the issue back. One entry leaves out one issue: a
  second, identical pattern in the same file is reported. When copies of a
  pattern are added, the entries are aligned with the issues in line order,
  as a diff aligns two versions of a file, so the copy reported is the one
  inserted, not one that moved. An argument built at run time, listed under
  `--report-dynamic`, has no pattern: its entry is compared by the argument
  as the file writes it.
- **Every format.** A baselined issue is gone from every report, whatever its
  format, and the exit code is computed without it.
- **Paths.** Files are recorded relative to the directory of the baseline
  file, as PHPStan records them: `build/regex-baseline.json` names
  `../src/Form.php`. The baseline then serves a run from any directory, and
  moves with the project. A file on another drive than the baseline is
  recorded absolute.
- **The file.** `{"version": 1, "issues": [...]}`, each issue with its `file`,
  `line`, `column`, `issue_id`, `message`, `severity`, `pattern`,
  `expression` and `pattern_hash`; the [JSON output reference](../reference/json-output.md#baseline-file)
  lists them. Bytes that are not valid UTF-8 are written `\xHH`, so the file
  is always valid JSON.
- **Entries that match nothing.** An entry no issue takes any more, the
  issue fixed or its pattern removed, is reported as `regex.ignore.unmatched`
  on the entry's file and line: remove it, or generate the baseline again.
  The entries of a file gone since, under a path the run lints and out of
  those it excludes (each exclude read as the lint reads it, a directory
  name or the path of a file or a directory), are stale and reported too. A run over `src/Controller`
  says nothing of the entries of `src/Legacy`, read or gone. `--no-report-unmatched-ignores`
  turns the report off, as it does for the inline markers. A baseline holds
  what the run that wrote it reported: one written with `--report-dynamic`
  holds an entry for each argument built at run time, and a run without the
  flag, which reports none of them, finds those entries unmatched. Apply a
  baseline with the options it was generated with.
- **A 1.x baseline**, a plain list, is refused like any non-baseline file:
  exit code 2, `stage: "usage"` in JSON, before anything is scanned — even on
  a run that also passes `--generate-baseline`. Regenerate it once.
- **Exit code 0** once `--generate-baseline` has written the file: the
  errors the run found are the ones the baseline now knows. The report still
  lists them.
- **Exit code 2** when the baseline file is missing, empty or not a baseline,
  or when the generated file cannot be written.

The `column` of a JSON result is a 1-based byte column in its line, and
`file_offset` a 0-based byte offset in the file.

---

## CI/CD Integration

### GitHub Actions

The action at the root of the repository downloads the PHAR of a release,
checks it against the checksum the release carries, and runs `regex lint`
with `--format=github` on the PHP of the runner (8.1 or later). GitHub
shows the first ten errors and the first ten warnings of the step as
annotations on the pull request; the log of the step lists every finding.
Nothing is installed in the project:

```yaml
name: regex-lint
on: [pull_request]

permissions:
  contents: read

jobs:
  regex:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
        with:
          persist-credentials: false
      - uses: php-regex/php-regex@v2.0.0
        with:
          paths: src
          args: --redos
```
{: data-file=".github/workflows/regex-lint.yml" data-copy="" }

| Input     | Default  | Meaning                                                                  |
|-----------|----------|--------------------------------------------------------------------------|
| `paths`   | (none)   | The files and directories to lint, separated by spaces; those `regex.json` lists when empty |
| `args`    | (none)   | More options of `regex lint`, separated by spaces, as `--redos --php-version=8.2` |
| `version` | `latest` | The release whose PHAR runs, as `2.0.0`                                  |
| `php`     | `php`    | The PHP binary that runs the PHAR: set up another PHP before the action to choose it |

With the library in the project's `composer.json`, the same lint runs from
`vendor/bin`:

```yaml
name: regex-lint
on: [pull_request]

permissions:
  contents: read

jobs:
  regex:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
        with:
          persist-credentials: false
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'
      # The monorepo is a dev dependency of composer.json
      # (see the install block at the top of this guide)
      - run: composer install --no-interaction --no-progress
      - run: vendor/bin/regex lint src/ --format=github
```
{: data-file=".github/workflows/regex-lint.yml" data-copy="" }

#### Code scanning

[Code scanning](https://docs.github.com/en/code-security/code-scanning) keeps
the issues between two runs: the *Security* tab of the repository lists the
open ones, and a pull request shows those it adds. It reads the SARIF report,
which its own action uploads:

```yaml
name: regex-scanning
on:
  push:
    branches: [main]
  pull_request:

permissions:
  contents: read
  security-events: write

jobs:
  regex:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
        with:
          persist-credentials: false
      - uses: php-regex/php-regex@v2.0.0
        with:
          paths: src
          args: --redos --format=sarif --output=regex.sarif
      # The lint fails on an error it finds: its report is uploaded all the same
      - uses: github/codeql-action/upload-sarif@v4
        if: {% raw %}${{ !cancelled() }}{% endraw %}
        with:
          sarif_file: regex.sarif
          category: regex
```
{: data-file=".github/workflows/regex-scanning.yml" data-copy="" }

Run it from the root of the repository, which the paths of the report start
from. A run that stops before its report (a path that does not exist, a
`regex.json` it cannot read) writes no file, and the alerts stay as they are.
GitHub refuses a report of more than 25,000 results, and keeps the 5,000 most
severe: on a large code base, start from a [baseline](#baseline).

### GitLab CI

```yaml
regex-lint:
  image: composer:2
  script:
    - composer install
    - vendor/bin/regex lint src/ --format=gitlab --output=gl-code-quality-report.json
  artifacts:
    reports:
      codequality: gl-code-quality-report.json
```
{: data-file=".gitlab-ci.yml" data-copy="" }

GitLab uploads the report when the job fails too, and shows a merge request
the issues it adds and those it fixes, compared with the last report of the
target branch: run the job on both. The paths of the report start from the
directory the lint runs in, which has to be the root of the repository. A run
that stops before its report writes no file: the job fails, and the merge
request has no report to compare.

### Jenkins

```bash
vendor/bin/regex lint src/ --format=checkstyle --output=regex-checkstyle.xml
```

---

## Tips and Tricks

### Quick Pattern Test

```bash
# Test a pattern inline
vendor/bin/regex explain '/^[a-z]+$/'

# Test multiple patterns
for pattern in '/^test$/' '/^hello$/i' '/\d+/'; do
  echo "Pattern: $pattern"
  vendor/bin/regex validate "$pattern"
done
```

### Debug ReDoS Issues

```bash
# Find all ReDoS issues in your code
vendor/bin/regex lint src/ --redos --no-lint --no-validate --no-optimize

# Get detailed analysis
vendor/bin/regex debug '/your-pattern/'
```

### Generate HTML for Documentation

```bash
vendor/bin/regex highlight '/^your-pattern$/' --format=html
```

---

## Common Issues

### <q>Unknown command</q>

Every command name is listed in the [command table](#command-overview). An
unknown name prints `Unknown command: <name>`, followed by
`Did you mean "<command>"?` when a command is one or two letters away
(`anlyze`), then the help, and exits with 2:
```bash
# Wrong
vendor/bin/regex check '/test/'

# Correct
vendor/bin/regex analyze '/test/'
```

### <q>Pattern not found</q>

The CLI expects a pattern in a specific format:
```bash
# Wrong (missing delimiters)
vendor/bin/regex validate 'test'

# Correct
vendor/bin/regex validate '/test/'
vendor/bin/regex validate '#test#'
```

### Colors Not Showing

Force ANSI output:
```bash
vendor/bin/regex highlight '/test/' --ansi
```

---

## Learn More

- **[LSP Integration](lsp.md)** - IDE integration via Language Server Protocol
- **[MCP Server](mcp.md)** - The same judgement for a coding agent, over the Model Context Protocol
- **[ReDoS Guide](redos.md)** - Preventing catastrophic backtracking
- **[Cookbook](../cookbook.md)** - Ready-to-use patterns

New to regex? Start with [the tutorial](../tutorial/README.md), or read
[Regex in PHP](regex-in-php.md) for the PHP fundamentals first.

---

## Language Server

`regex lsp` runs the [language server](lsp.md) on stdin and stdout, as
`vendor/bin/regex-lsp` does: the phar carries it, so one download serves the
editor too. Point the editor's server command at it:

```bash
php regex.phar lsp
```

The CLI package installed alone does not carry the server: there, the
command exits with code 2 and names the package to install,
`php-regex/regex-language-server`.

---

## MCP Server

`regex mcp` runs the [MCP server](mcp.md) on stdin and stdout, as
`vendor/bin/regex-mcp` does: the phar carries it, so one download serves a
coding agent too. Name it in the client's configuration:

```bash
php regex.phar mcp --php-version=8.2
```

`--php-version`, `--pcre-version` and `--locale` set the target every tool
judges for; a call may name its own `php_version` and `pcre_version`. The
CLI package installed alone does not carry the server: there, the command
exits with code 2 and names what to install, `php-regex/regex-mcp` for the
server, `mcp/sdk` when the package is present without its SDK.

---

## Self-Update (PHAR Only)

If using the PHAR, update to the latest version:

```bash
regex self-update
```

The version of the latest release is read from the PHAR downloaded, once its
checksum is verified, and compared with the version installed as
`version_compare()` orders them, a pre-release before its release
(`2.1.0-RC1` before `2.1.0`). A newer release replaces the PHAR. The same
one changes nothing: `PHPRegex is already up to date (2.1.0).`, exit 0. An
older one, as the latest stable release is when a newer pre-release is
installed, is refused with exit 1, naming both versions: `The latest
release, 2.1.0, is older than the installed 2.2.0-RC1: run self-update
--force to install it.` So is a release whose version cannot be read.
`--force` installs either.

```bash
regex self-update --force
```

The new PHAR is downloaded into a directory of its own, created with a
random name under the system's temporary directory and readable by your
user alone (`0700` where the system keeps the mode), and that directory is
removed whether the update succeeds or fails. When that directory cannot be
created, the temporary directory full or not writable, the update stops
before the download with `Unable to create a temporary directory.` and
exits with 1.

---

End of CLI guide.
