---
description: "How PHPRegex reports errors: validation layers, ValidationResult fields, CLI and JSON output, error-code categories and the fixes for each diagnostic."
head_title: "PHP regex errors: every message and its fix"
---
# Diagnostics and Error Messages

Two things meet here. The messages PHP itself prints for a pattern, each with a page of its own under [The errors PHP prints](#the-errors-php-prints). And the way PHPRegex reports an error or a warning: its layers, the fields of a result, the CLI and JSON output, and the code of every diagnostic. For a fix at a glance, the [cheat sheet](diagnostics-cheatsheet.md) gives one line per common error.
<div class="page-filter">
  <label class="visually-hidden" for="page-filter-input">Filter the messages of the engine</label>
  <input type="search" id="page-filter-input" data-items=".message-index > li" data-unit="messages" placeholder="Filter by message, code or cause — e.g. unknown modifier, lookbehind, regex.group.unclosed" autocomplete="off" spellcheck="false">
  <span class="page-count"></span>
</div>
<p class="page-empty" role="status" hidden>No message matches that filter — try a shorter fragment, or press Escape to see them all again.</p>

## The errors PHP prints

Every warning `preg_match()` and the other `preg_*` functions print for a pattern, and every error a match ends with, has a page of its own: the smallest pattern that prints the message, why the engine prints it, how to fix it, where the cause hides, and the code PHPRegex gives the same pattern.

{%- assign message_pages = site.pages | where_exp: "p", "p.engine" | sort: "engine_order" %}
### The checks of PHP

PHP reads the delimiter and the modifiers before PCRE2 sees anything.

<ul class="message-index">
{%- assign messages_of_the_family = message_pages | where_exp: "p", "p.engine_family == 'The checks of PHP'" -%}
{%- for p in messages_of_the_family -%}
{%- include message-row.html p=p -%}
{%- endfor -%}
</ul>

### Compilation failed

PCRE2 refuses the pattern: nothing matches, and every `preg_*` function prints the message under its own name.

<ul class="message-index">
{%- assign messages_of_the_family = message_pages | where_exp: "p", "p.engine_family == 'Compilation failed'" -%}
{%- for p in messages_of_the_family -%}
{%- include message-row.html p=p -%}
{%- endfor -%}
</ul>

### The match

The pattern compiles. The call returns `false`, prints no warning, and `preg_last_error_msg()` says why.

<ul class="message-index">
{%- assign messages_of_the_family = message_pages | where_exp: "p", "p.engine_family == 'The match'" -%}
{%- for p in messages_of_the_family -%}
{%- include message-row.html p=p -%}
{%- endfor -%}
</ul>

### The JIT

The pattern compiled. PHP handed it to its JIT, and the JIT refused it: PHP prints the warning, then matches without the JIT.

<ul class="message-index">
{%- assign messages_of_the_family = message_pages | where_exp: "p", "p.engine_family == 'The JIT'" -%}
{%- for p in messages_of_the_family -%}
{%- include message-row.html p=p -%}
{%- endfor -%}
</ul>

---

## Table of Contents
{: .filter-toc }

| Section                                             | Description                          |
|-----------------------------------------------------|--------------------------------------|
| [The errors PHP prints](#the-errors-php-prints)     | One page per message                 |
| [Validation Layers](#validation-layers)             | How validation works                 |
| [Reading Diagnostics](#reading-diagnostics)         | Output and ValidationResult fields   |
| [CLI Examples](#cli-examples)                       | Command-line output                  |
| [CLI Output Types](#cli-output-types)               | What each command prints             |
| [Lint Diagnostics](#lint-diagnostics)               | Linting output                       |
| [Error Code Categories](#error-code-categories)     | Which layer refused the pattern      |
| [Error Codes](#error-codes)                         | Every stable code                    |

## Validation Layers

PHPRegex validates patterns through four layers, each catching different types of issues:

```
Pattern literal
  -> Parse (Lexer + Parser): syntax errors, malformed patterns
  -> Semantic validation: PCRE rules, group and reference checks
  -> Runtime validation (optional): preg_match compilation
  -> Linting & analysis: ReDoS, performance, best practices
```

Examples by layer:

- Parse: unbalanced brackets `[a-z`, invalid escapes `\x`, missing delimiters `foo`
- Semantic: unbounded lookbehind `(?<=a+)`, backreference to non-existent group `\2`, duplicate group names
- Runtime: engine-specific compilation errors
- Linting & analysis: nested quantifiers `(a+)+`, useless flags `/\d+/i`, redundant groups `(?:foo)`

---

## Reading Diagnostics

### ValidationResult Fields

When you call `Regex::validate()`, you get a `ValidationResult` object:

```php
use PHPRegex\Toolkit\Regex;

$result = Regex::create()->validate('/[unclosed/');

if (!$result->isValid) {
    // Access all diagnostic information
    echo var_export($result->isValid, true), PHP_EOL;  // false
    echo $result->error, PHP_EOL;                      // Unclosed character class "]" at end of input.
    echo $result->errorCode->value, PHP_EOL;           // regex.charclass.unclosed
    echo $result->offset, PHP_EOL;                     // 9
    echo $result->caretSnippet, PHP_EOL;
    // Line 1: [unclosed
    //                  ^
    echo $result->hint, PHP_EOL;                       // Close the class with "]", or write "\[" to match a literal "[".
    echo $result->complexityScore, PHP_EOL;            // 0
    echo $result->category->value, PHP_EOL;            // syntax
}
```
{: data-run="library" }

**Field Reference Table:**

| Field             | Type                    | Description               | Example                          |
|-------------------|-------------------------|---------------------------|----------------------------------|
| `isValid`         | bool                    | Whether pattern passed    | `false`                          |
| `error`           | string\|null            | Human-readable message    | `"Unclosed character class..."`  |
| `errorCode`       | ErrorCode\|null         | Stable code for handling  | `ErrorCode::CharclassUnclosed`   |
| `offset`          | int\|null               | Byte offset from the body | `9`                              |
| `caretSnippet`    | string\|null            | Visual snippet with caret | See below                        |
| `hint`            | string\|null            | Suggested fix             | `"Use \g<0> for recursion..."`   |
| `complexityScore` | int                     | Pattern complexity        | `0`                              |
| `category`        | ValidationErrorCategory | Error type                | `syntax`                         |

### Understanding Caret Snippets

The `caretSnippet` shows exactly where the error occurred:

```
Line 1: [unclosed
                 ^
```

This visual representation helps you quickly locate and fix issues.

---

## CLI Examples

The `regex` binary ships with php-regex/regex-cli: `composer require --dev php-regex/regex-cli` (see [Quick Start](../quick-start.md)).

### Validation Error with Caret

```bash
vendor/bin/regex --no-ansi validate '/(?<=a+)b/'
```

**Output** (after the version and runtime header):
```
  [1/1] Validating pattern
  Pattern
      → /(?<=a+)b/
  Status : INVALID
  Lookbehind is unbounded. PCRE requires a bounded maximum length.
Line 1: (?<=a+)b
        ^
```

**What to notice:**
1. `Status : INVALID` indicates failure
2. The message explains the problem
3. The caret (`^`) shows exact position

---

### Successful Validation

```bash
vendor/bin/regex --no-ansi validate '/^[a-z]+$/'
```

**Output** (after the version and runtime header):
```
  [1/1] Validating pattern
  Pattern
      → /^[a-z]+$/
  Status : OK
```

---

### ReDoS Analysis Summary

```bash
vendor/bin/regex --no-ansi analyze '/(a+)+$/'
```

**Output:**
```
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

**What to notice:**
- `Parse` says whether the library reads the pattern, `Valid` whether PHP accepts it: `/(?<=a+)b/` is `Parse : OK` and `Valid : no`, as PCRE refuses a lookbehind without a longest length. Neither says anything about its risk
- `Status` is the verdict: `(proven)` when the backtracking model decided, `(heuristic)` when structural rules did
- `Confidence` says what the verdict rests on: the attack is proven on the model, and PCRE has not run it yet
- `Attack` is the input that triggers it, as PHP: `str_repeat("a", $n) . "!"`
- `Explanation` translates AST to plain language

---

## CLI Output Types

| Command                 | Output                      | Use Case      |
|-------------------------|-----------------------------|---------------|
| `validate '/pattern/'`  | Validation status + errors  | Quick check   |
| `analyze '/pattern/'`   | Analysis + explanation      | Deep dive     |
| `explain '/pattern/'`   | Plain text explanation      | Documentation |
| `highlight '/pattern/'` | Colored pattern             | Display       |
| `lint src/`             | Issues across codebase      | CI/CD         |

---

## Lint Diagnostics

Linting finds issues beyond validity — performance, security, and best practices.

### CLI Lint Output

```bash
vendor/bin/regex lint app/ --no-ansi
```

**Output (trimmed):**
```
  [1/3] Scanning files
  Scanned 1 files, found 1 patterns.

  [2/3] Analyzing patterns
  [3/3] Suggesting optimizations
  app/Service/Validator.php:9:33
      → /^(?:[0-9]+\s?)+$/
    WARN Nested quantifiers in "(?:[0-9]+\s?)" at offset 1 can cause catastrophic backtracking.
         ↳ Consider atomic groups (?>...) or possessive quantifiers — verify the rewrite still matches everything you need.
    TIP
         - /^(?:[0-9]+\s?)+$/
         + /^(?:\d+\s?)+$/

  PASS 1 warnings found, 1 optimizations available.
```

Each finding opens on `file:line:column` and the pattern, then one line per issue,
its badge (`FAIL`, `WARN` or `INFO`) and its hint, and a `TIP` for a shorter
equivalent. The `TIP` drops every flag a `regex.lint.flag.useless.*` warning
above it calls useless: `#[^a-zA-Z0-9\-\_]#is` is offered `#[^a-zA-Z0-9\-\_]#`.
A pattern on one line gets its `-` and `+` lines, whatever its flags; a pattern
laid out over lines under `x` gets the diff of its lines, a `---` between the
lines a change removes and those it adds. Warnings alone leave the exit code at 0.

### JSON Output for CI

```bash
vendor/bin/regex lint app/ --format=json
```

**Output:**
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
                        "changes": [
                            "Wrote [0-9] as \\d."
                        ]
                    },
                    "savings": 3,
                    "source": "preg_match()"
                }
            ]
        }
    ]
}
```

**Issue Fields:** every issue carries every key, `null` when it does not apply.

| Field         | Description                                                        |
|---------------|--------------------------------------------------------------------|
| `severity`    | `error`, `warning` or `info`                                       |
| `file`        | Source file path, relative to the working directory when under it |
| `line`        | Line number, 1-based                                               |
| `column`      | Column number, 1-based, in bytes; `null` when unknown              |
| `file_offset` | Byte offset of the pattern in the file, 0-based                    |
| `position`    | Byte offset of the issue in the pattern body, 0-based              |
| `issue_id`    | Diagnostic identifier; for an invalid pattern, its error code      |
| `message`     | Human-readable explanation                                         |
| `hint`        | Suggested fix                                                      |
| `tip`         | A further suggestion for an invalid pattern                        |
| `source`      | The call the pattern was found in, as `preg_match()`               |
| `validation`  | Why an invalid pattern is invalid                                  |
| `analysis`    | The ReDoS verdict of a ReDoS issue                                 |
| `target`      | The later PHP and PCRE2 that refuse a pattern the floor accepts    |

The [JSON output reference](json-output.md) lists every key of the report,
with its type, and the rules every JSON document follows.

**Stats Fields:** the JSON report always carries every key, in this order, `0` when there
is none:

| Field           | Counts                                                                        |
|-----------------|-------------------------------------------------------------------------------|
| `errors`        | Every issue of severity `error`: invalid patterns, ReDoS errors and lint errors |
| `warnings`      | Every issue of severity `warning`                                             |
| `optimizations` | The optimization suggestions                                                  |
| `redos_errors`  | The ReDoS errors, among `errors`                                              |
| `infos`         | Every issue of severity `info`                                                |
| `lint_errors`   | The lint rules of error severity that fired, among `errors`                   |
| `parser_fallbacks` | The files the PHP parser could not read, read with the tokenizer instead   |
| `not_analyzed`  | The patterns past one of the library's own limits, among `warnings`           |
| `arguments_constant` | The pattern arguments read as one pattern                                |
| `arguments_finite_set` | The pattern arguments read as several patterns, each of them linted    |
| `arguments_quoted_shell` | The pattern arguments not verified, built around a `preg_quote()` text |
| `arguments_raw_shell` | The pattern arguments not verified, built around another part known at run time only |
| `arguments_opaque` | The pattern arguments not verified, of which the file proves nothing       |

The last three are the figures of the console's `Not verifiable` line, printed under the
summary when a pattern argument is built at run time; `--report-dynamic` lists each of them
(see [Arguments built at run time](../guides/cli.md#arguments-built-at-run-time)).

The console summary names each kind of error apart: `1 invalid patterns, 1 ReDoS errors,
1 lint errors, 2 warnings, 0 optimizations.` An invalid pattern is one PCRE refuses to
compile; a lint error is a pattern that compiles but that a rule of error severity reports.

### Severity in Each Format

Each lint rule declares a severity, and every output format maps it the same way:

| Rule severity           | Console | JSON `severity` | GitHub    | Checkstyle | JUnit        | SARIF     | GitLab     | LSP         |
|-------------------------|---------|-----------------|-----------|------------|--------------|-----------|------------|-------------|
| `critical`              | `FAIL`  | `error`         | `error`   | `error`    | `error`      | `error`   | `critical` | Error       |
| `error`                 | `FAIL`  | `error`         | `error`   | `error`    | `failure`    | `error`   | `major`    | Error       |
| `warning`               | `WARN`  | `warning`       | `warning` | `warning`  | `system-out` | `warning` | `minor`    | Warning     |
| `style`, `perf`, `info` | `INFO`  | `info`          | `notice`  | `info`     | `system-out` | `note`    | `info`     | Information |

An issue of severity `error` makes `regex lint` exit with 1; warnings and infos leave 0. In
JUnit, a `critical` problem is an `<error>` element and an `error` one a `<failure>`; a
warning or an info is a passing test case that carries the message in `system-out`.
See the [severity table](rules.md#quick-reference-table) for the severity of each rule.

---

## Error Code Categories

`ValidationResult::$category` tells which layer refused the pattern:

| Category       | Meaning                                    | Examples                                 |
|----------------|--------------------------------------------|------------------------------------------|
| `syntax`       | The pattern cannot be read                 | Unclosed class, missing delimiter        |
| `semantic`     | The pattern reads, but PCRE refuses it     | Unbounded lookbehind, missing group      |
| `pcre_runtime` | PCRE itself failed on the pattern          | Compilation error the checks do not know |
| `limit`        | The library stopped at one of its own limits: no verdict | A pattern past `max_pattern_length`, nesting past `max_nesting_depth` |

A `limit` result is not a judgement on the pattern: PCRE may compile it. The
result is still not valid, since nothing was checked; `hint` names the option
to raise. An error PCRE meets before the level where the parser stopped is
reported instead, parentheses nested past 250 levels among them. The lint reports it as a warning, `Not analyzed: …`, never as an
invalid pattern.

---

## Error Codes

Every `RegexException` carries an `ErrorCode` (`RegexException::$errorCode`), and so does a
failed validation (`ValidationResult::$errorCode`). An invalid option (`InvalidRegexOptionException`)
or a cache failure (`CacheException`) is no judgement on a pattern and carries none. Lint advice has
ids of its own, `regex.lint.<area>.<rule>` in camelCase (see the lint rule reference): PHPStan reports
them as identifiers, and PHPStan identifiers take no underscore. The values are stable: match
on the enum case, or on its string value when the code crosses a process boundary (the CLI's
JSON output and the lint problems carry the string). A code that an error of the engine triggers
has a page of its own under [The errors PHP prints](#the-errors-php-prints), which names the
message PHP prints and the fix.

```php
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Toolkit\Regex;

$result = Regex::create()->validate('/(?<=a+)b/');

if (ErrorCode::LookbehindUnbounded === $result->errorCode) {
    // ...
}
```

Each value reads `regex.<area>.<problem>`. The one value without a problem segment is
`regex.complexity`, raised when an analysis runs out of its work budget.

| Code | Case | Meaning |
|------|------|---------|
| `regex.assertion.invalid` | `AssertionInvalid` | An escape written as an assertion is not one PCRE knows. |
| `regex.backref.invalidSyntax` | `BackrefInvalidSyntax` | A backreference is not written in a form PCRE reads. |
| `regex.backref.missingGroup` | `BackrefMissingGroup` | A backreference points to a group number the pattern does not have. |
| `regex.backref.missingNamedGroup` | `BackrefMissingNamedGroup` | A backreference names a group the pattern does not have. |
| `regex.backref.relative` | `BackrefRelative` | A relative backreference points before the first group or past the last one. |
| `regex.backref.zero` | `BackrefZero` | A backreference points to group 0, which is the whole match and no group. |
| `regex.callout.invalidDelimiter` | `CalloutInvalidDelimiter` | A callout string opens with a character that is no string delimiter. |
| `regex.callout.outOfRange` | `CalloutOutOfRange` | A callout number is above 255. |
| `regex.callout.unclosed` | `CalloutUnclosed` | A callout argument is not followed by ")". |
| `regex.callout.unclosedString` | `CalloutUnclosedString` | A callout string is not closed by its delimiter. |
| `regex.charclass.invalidEscape` | `CharclassInvalidEscape` | An escape is not allowed inside a character class. |
| `regex.charclass.unclosed` | `CharclassUnclosed` | A character class is not closed by "]". |
| `regex.comment.unclosed` | `CommentUnclosed` | A "(?#" comment is not closed by ")". |
| `regex.complexity` | `Complexity` | The pattern is past the budget of the automata analysis. |
| `regex.conditional.assertionExpected` | `ConditionalAssertionExpected` | A conditional group needs a lookaround assertion as its condition here. |
| `regex.conditional.missingGroup` | `ConditionalMissingGroup` | A condition names a group the pattern does not have. |
| `regex.conditional.unclosed` | `ConditionalUnclosed` | The condition of a conditional group is not closed by ")". |
| `regex.conditional.versionOperator` | `ConditionalVersionOperator` | A VERSION condition compares with an operator other than "=" or ">=". |
| `regex.conditional.versionSyntax` | `ConditionalVersionSyntax` | A VERSION condition does not name a version as major.minor. |
| `regex.conditional.invalid` | `ConditionalInvalid` | A condition is neither a group reference, a lookaround, nor DEFINE. |
| `regex.conditional.tooManyBranches` | `ConditionalTooManyBranches` | A conditional group has more than two branches. |
| `regex.controlChar.invalid` | `ControlCharInvalid` | "\c" is not followed by a character it can XOR with 0x40. |
| `regex.define.tooManyBranches` | `DefineTooManyBranches` | A "(?(DEFINE)...)" group has more than one branch. |
| `regex.delimiter.invalid` | `DelimiterInvalid` | The pattern opens with an alphanumeric, backslash or NUL delimiter. |
| `regex.delimiter.unclosed` | `DelimiterUnclosed` | The pattern has no closing delimiter. |
| `regex.delimiter.unescaped` | `DelimiterUnescaped` | An unescaped delimiter ends the pattern early, and what follows reads as modifiers. |
| `regex.encoding.invalidUtf8` | `EncodingInvalidUtf8` | The pattern is not valid UTF-8 under the "u" modifier. |
| `regex.escape.digitsMissing` | `EscapeDigitsMissing` | An escape such as "\x{}", "\o{}" or "\N{U+}" holds no digit. |
| `regex.escape.singleByteInUtf` | `EscapeSingleByteInUtf` | "\C" matches a single byte, which UTF mode does not allow. |
| `regex.escape.trailingBackslash` | `EscapeTrailingBackslash` | A backslash ends the pattern with nothing to escape. |
| `regex.escape.unrecognized` | `EscapeUnrecognized` | A backslash is followed by a letter PCRE knows no escape for. |
| `regex.escape.unsupported` | `EscapeUnsupported` | The escape is not supported by PCRE, or not by the targeted PCRE release. |
| `regex.extendedClass.besideLookbehind` | `ExtendedClassBesideLookbehind` | PCRE2 10.45 to 10.47 fail on an operator of an extended class in a pattern that holds a lookbehind, where the operator stands outside it. |
| `regex.extendedClass.bracketWithoutParen` | `ExtendedClassBracketWithoutParen` | The "]" closing an extended class is not followed by ")". |
| `regex.extendedClass.emptyExpression` | `ExtendedClassEmptyExpression` | An extended class, or a parenthesis in it, holds no expression. |
| `regex.extendedClass.missingOperand` | `ExtendedClassMissingOperand` | An operator in an extended class has no operand before or after it. |
| `regex.extendedClass.missingOperator` | `ExtendedClassMissingOperator` | Two operands in an extended class have no operator between them. |
| `regex.extendedClass.nestedTooDeep` | `ExtendedClassNestedTooDeep` | Parentheses in an extended class are nested deeper than PCRE allows. |
| `regex.extendedClass.tooComplex` | `ExtendedClassTooComplex` | An extended class runs out of the operation budget. |
| `regex.extendedClass.unclosed` | `ExtendedClassUnclosed` | An extended class "(?[" is not closed by "])". |
| `regex.extendedClass.unclosedParen` | `ExtendedClassUnclosedParen` | A parenthesis in an extended class is not closed by ")". |
| `regex.extendedClass.unexpectedCharacter` | `ExtendedClassUnexpectedCharacter` | An extended class holds a character that is no operand and no operator. |
| `regex.extendedClass.unmatchedClose` | `ExtendedClassUnmatchedClose` | A ")" in an extended class closes no open parenthesis. |
| `regex.flag.removedE` | `FlagRemovedE` | The "e" modifier was removed in PHP 7.0. |
| `regex.flag.unknown` | `FlagUnknown` | A modifier after the closing delimiter is not one PHP knows. |
| `regex.formatting.unsafe` | `FormattingUnsafe` | The formatter wrote a pattern that does not read back as the one it was given. |
| `regex.generate.invalidCount` | `GenerateInvalidCount` | The count of samples, or of near misses, asked for is negative. |
| `regex.generate.invalidLength` | `GenerateInvalidLength` | The lengths asked of a sample cannot be: a negative one, the most below the fewest, or the fewest past the longest sample drawn. |
| `regex.generate.noMatch` | `GenerateNoMatch` | No sample the pattern matches was found. |
| `regex.generate.noNearMiss` | `GenerateNoNearMiss` | No near miss of the pattern was found: it matched every string tried, no edit of a sample holds the length asked for, or the engine gave up checking the strings tried. |
| `regex.generate.tooFew` | `GenerateTooFew` | Fewer different samples, or near misses, than asked for were found. |
| `regex.group.duplicateName` | `GroupDuplicateName` | Two groups share a name, which needs the "J" modifier or "(?J)". |
| `regex.group.nameConflict` | `GroupNameConflict` | Groups of the same number in a branch reset have different names. |
| `regex.group.nameExpected` | `GroupNameExpected` | A group name is expected where none is written. |
| `regex.group.nameInvalid` | `GroupNameInvalid` | A group name holds a non-word character, or starts with a digit. |
| `regex.group.nameTooLong` | `GroupNameTooLong` | A group name is longer than PCRE allows. |
| `regex.group.nameUnterminated` | `GroupNameUnterminated` | A group name is not closed by its ">", "'" or "}". |
| `regex.group.nestedTooDeep` | `GroupNestedTooDeep` | Groups are nested deeper than PCRE allows. |
| `regex.group.numberTooBig` | `GroupNumberTooBig` | A group number is above 65535. |
| `regex.group.optionHyphen` | `GroupOptionHyphen` | An option setting has a hyphen PCRE does not take: a second one, or one after "(?^". |
| `regex.group.syntax` | `GroupSyntax` | A "(?" is followed by a character PCRE does not read there. |
| `regex.group.unclosed` | `GroupUnclosed` | A group is not closed by ")". |
| `regex.group.unmatchedClose` | `GroupUnmatchedClose` | A ")" closes no open group. |
| `regex.groupList.itemExpected` | `GroupListItemExpected` | A list of groups, as "(*scs:(1,<n>)" or "(?1(2))" holds, has an item that is no group number or name. |
| `regex.groupList.missingGroup` | `GroupListMissingGroup` | A list of groups, as "(*scs:(1,<n>)" or "(?1(2))" holds, names a group the pattern does not have. |
| `regex.groupList.relativeZero` | `GroupListRelativeZero` | A list of groups, as "(*scs:(1,<n>)" or "(?1(2))" holds, has the relative number zero. |
| `regex.internal.pcreFailure` | `InternalPcreFailure` | Not reported for a pattern: a regex of the library that gives up throws InternalFailureException, no verdict on the pattern. |
| `regex.internal.unexpectedState` | `InternalUnexpectedState` | The library reached a state it does not expect, which is a bug to report. |
| `regex.keep.inLookaround` | `KeepInLookaround` | "\K" is used inside a lookaround, which the targeted PHP refuses. |
| `regex.lookbehind.tooComplex` | `LookbehindTooComplex` | PCRE gave up measuring the lookbehinds: past 2,001 branches measured for all of them, a group counted again at each call after a branch reset. |
| `regex.lookbehind.tooLong` | `LookbehindTooLong` | A lookbehind is longer than PCRE allows. |
| `regex.lookbehind.unbounded` | `LookbehindUnbounded` | A lookbehind can match text of unbounded length. |
| `regex.lookbehind.variableLengthNotSupported` | `LookbehindVariableLengthNotSupported` | A lookbehind of variable length needs a newer PCRE than the target. |
| `regex.nesting.tooDeep` | `NestingTooDeep` | The pattern nests deeper than the configured nesting limit. |
| `regex.octal.invalidDigit` | `OctalInvalidDigit` | An octal escape holds a digit that is not octal. |
| `regex.octal.missingBrace` | `OctalMissingBrace` | "\o" is not followed by "{". |
| `regex.octal.outOfRange` | `OctalOutOfRange` | An octal escape names a code point past the allowed maximum. |
| `regex.pattern.empty` | `PatternEmpty` | The pattern is empty, or only whitespace. |
| `regex.pattern.nulByte` | `PatternNulByte` | The pattern holds a NUL byte, which PHP refuses before 8.2. |
| `regex.pattern.tooLarge` | `PatternTooLarge` | The pattern compiles to more than PCRE's 64 KiB. |
| `regex.pattern.tooLong` | `PatternTooLong` | The pattern is longer than the configured maximum length. |
| `regex.pcre.runtime` | `PcreRuntime` | PHP refused to compile the pattern. |
| `regex.posix.collatingElement` | `PosixCollatingElement` | A POSIX collating element such as "[.a.]" or "[=a=]" is not supported. |
| `regex.posix.invalid` | `PosixInvalid` | A POSIX class name is not one PCRE knows. |
| `regex.posix.outsideClass` | `PosixOutsideClass` | A POSIX class is written outside a character class. |
| `regex.quantifier.invalidRange` | `QuantifierInvalidRange` | A "{min,max}" quantifier has its numbers out of order. |
| `regex.quantifier.nothingToRepeat` | `QuantifierNothingToRepeat` | A quantifier follows nothing it can repeat. |
| `regex.quantifier.tooBig` | `QuantifierTooBig` | A quantifier number is above 65535. |
| `regex.range.invalidBounds` | `RangeInvalidBounds` | A range in a character class runs from or to something that is not a character. |
| `regex.range.invalidEnd` | `RangeInvalidEnd` | A range in a character class ends on more than one character. |
| `regex.range.invalidStart` | `RangeInvalidStart` | A range in a character class starts on more than one character. |
| `regex.range.reversed` | `RangeReversed` | A range in a character class runs from a higher code point to a lower one. |
| `regex.rendering.outputTooLarge` | `RenderingOutputTooLarge` | The expanded explanation exceeds the rendering output budget. |
| `regex.scanSubstring.missingList` | `ScanSubstringMissingList` | A scan substring assertion has no "(" to open its group list. |
| `regex.subroutine.invalidSyntax` | `SubroutineInvalidSyntax` | A subroutine call is not written in a form PCRE reads. |
| `regex.subroutine.missingGroup` | `SubroutineMissingGroup` | A subroutine call points to a group number the pattern does not have. |
| `regex.subroutine.missingNamedGroup` | `SubroutineMissingNamedGroup` | A subroutine call names a group the pattern does not have. |
| `regex.subroutine.recursion` | `SubroutineRecursion` | A recursion condition points to a group the pattern does not have. |
| `regex.subroutine.relativeMissing` | `SubroutineRelativeMissing` | A relative subroutine call points before the first group or past the last one. |
| `regex.subroutine.relativeZero` | `SubroutineRelativeZero` | A subroutine call holds the relative number zero. |
| `regex.token.unexpected` | `TokenUnexpected` | A token stands where the pattern cannot take it. |
| `regex.transpile.unsupported` | `TranspileUnsupported` | The pattern holds a construct the target dialect cannot express. |
| `regex.unicode.invalidDigit` | `UnicodeInvalidDigit` | A braced escape holds a character that is not a hexadecimal digit. |
| `regex.unicode.outOfRange` | `UnicodeOutOfRange` | A code point is past U+10FFFF, or past 0xFF outside UTF mode. |
| `regex.unicode.propertyInvalid` | `UnicodePropertyInvalid` | A Unicode property is unknown, or needs a newer PCRE than the target. |
| `regex.unicode.propertyMalformed` | `UnicodePropertyMalformed` | A "\p" or "\P" escape is not written in a form PCRE reads. |
| `regex.unicode.surrogate` | `UnicodeSurrogate` | A code point is a surrogate, which UTF mode does not allow. |
| `regex.unicodeNamed.requiresUtf` | `UnicodeNamedRequiresUtf` | "\N{U+hhhh}" needs the "u" modifier. |
| `regex.verb.conflictingCasings` | `VerbConflictingCasings` | "(*TURKISH_CASING)" goes with "(*CASELESS_RESTRICT)" or the "r" modifier. |
| `regex.verb.invalid` | `VerbInvalid` | A verb, or an alphabetic assertion, is unknown or malformed. |
| `regex.verb.limitTooLarge` | `VerbLimitTooLarge` | A "(*LIMIT_...)" value is larger than PCRE takes. |
| `regex.verb.markNameMissing` | `VerbMarkNameMissing` | "(*MARK)" has no name. |
| `regex.verb.misplaced` | `VerbMisplaced` | A start-of-pattern verb is written past the start of the pattern. |
| `regex.verb.nameTooLong` | `VerbNameTooLong` | The name of a verb is longer than PCRE allows. |
| `regex.verb.turkishCasingWithoutUtf` | `VerbTurkishCasingWithoutUtf` | "(*TURKISH_CASING)" is used without UTF mode. |
| `regex.verb.unclosed` | `VerbUnclosed` | A verb such as "(*MARK:name" is not closed by ")". |

The delimiter follows PHP: it must not be alphanumeric, a backslash or a NUL byte, and the
leading whitespace before it (space, tab, newline, carriage return, vertical tab, form feed)
is skipped, as PHP does. `"\f/a/"` is the pattern `a`; `"\0/a/"` is refused with
`regex.delimiter.invalid`: `Invalid delimiter "\x00". Delimiters must not be alphanumeric,
backslash, or NUL byte.`
