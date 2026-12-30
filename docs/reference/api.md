---
description: "The PHPRegex facade — Regex::create() and every method, validate to transpile — with executed examples, result objects and the exception map."
head_title: "PHPRegex API reference: Regex and its results"
---
# API Reference

This reference documents the public API surface of PHPRegex: entry points, configuration options, return objects, and the exception hierarchy.

<div class="page-filter">
  <label class="visually-hidden" for="page-filter-input">Filter the API reference</label>
  <input type="search" id="page-filter-input" data-unit="methods" placeholder="Filter by method, class or return — e.g. parse, redos, equivalent" autocomplete="off" spellcheck="false">
  <span class="page-count"></span>
</div>
<p class="page-empty" role="status" hidden>Nothing matches that filter — try a shorter fragment, or press Escape to see the whole page again.</p>

The `Regex` facade lives in `php-regex/regex-toolkit` and needs PHP 8.1 or later with the `mbstring` extension. See [Quick Start](../quick-start.md) for a first tour.

{% include install.html package="php-regex/regex-toolkit" %}

## Entry Points

### Regex::create(array $options = []): Regex

Creates a configured Regex instance. This is the primary entry point for all library operations.

Factory steps:
- Validate options.
- Create a configured instance.
- Return a ready-to-use `Regex`.

**Example:**
```php
use PHPRegex\Toolkit\Regex;

$regex = Regex::create([
    'cache' => '/var/cache/regex',
    'max_pattern_length' => 100_000,
    'max_lookbehind_length' => 255,
    'runtime_pcre_validation' => false,
    'redos_ignored_patterns' => [],
    'max_nesting_depth' => 512,
    'php_version' => '8.2',
    'pcre_version' => '10.40',
]);

$result = $regex->validate('/foo|bar/');
echo $result->isValid ? 'Valid' : 'Invalid';
```
{: data-run="library" }

The options are a closed shape, `RegexOptionsArray` (imported from
`PHPRegex\Toolkit\Regex`): the parser's `OptionsArray` (imported from
`PHPRegex\Parser\ParserOptions`), which `RegexParser::create()` takes, and
`redos_ignored_patterns`, which the facade hands to the analyzer of `redos()`
and `analyze()`. PHPStan reports a misspelt key or a value
of the wrong type where the array is written, and `create()` checks the
ranges when it reads them. Options read from a configuration file go through
`ParserOptions::fromArray()`, which checks every key and value, then to
`Regex::fromOptions()` (or `RegexParser::fromOptions()`), whose ReDoS analysis
skips no pattern:

```php
use PHPRegex\Parser\ParserOptions;
use PHPRegex\Toolkit\Regex;

$regex = Regex::fromOptions(ParserOptions::fromArray(['php_version' => '8.2']));
```

---

### tokenize(string $regex): list<Token>

Lexes a regex into its tokens, as the parser reads them for the instance's target. Useful for custom analysis or debugging. Each `Token` exposes its `type`, its `value`, its `position` in the pattern body and `end()`, the byte offset just past it. The tokens come in source order, each one starting where the one before it ends, so together they cover the pattern body; the end-of-pattern token comes last, at the body's length.

How many characters one token covers is not part of the contract: `tokenize()` reads a literal character as one token today, and a later release may read a run of literal characters as one token. Rely on the positions, not on a count of tokens.

Like `parse()`, `tokenize()` holds the whole regex, delimiters and modifiers included, to the `max_pattern_length` option, and throws a `ResourceLimitException` past it: under a limit of 10, `/abcdefgh/` is lexed and `/abcdefgh/i` is refused.

```php
use PHPRegex\Toolkit\Regex;

foreach (Regex::create()->tokenize('/foo|bar/i') as $token) {
    echo "{$token->type->value} '{$token->value}' at {$token->position}-{$token->end()}\n";
}
// literal 'f' at 0-1
// literal 'o' at 1-2
// ...
// eof '' at 7-7
```
{: data-run="library" }

---

### RegexParser: reading and judging a pattern

`RegexParser` does the reading: `parse()`, `parseTolerant()`, `validate()`,
`parsePattern()`, `tokenize()`, with the cache and the target. It takes the same
options as `Regex::create()` and gives the same answers; `Regex` hands its own
to anything else that reads patterns, through `parser()`:

```php
use PHPRegex\Parser\RegexParser;

$parser = RegexParser::create(['php_version' => '8.2']);
$parser->validate('/(?[ \d ])/')->isValid;  // false: PHP 8.2 bundles PCRE2 10.40

$regex = \PHPRegex\Toolkit\Regex::create(['cache' => null]);
$regex->parser()->parse('/a+/');              // the tree $regex->parse() gives
```

A library that only reads and validates patterns needs nothing else.

### clearCaches(): void

Empties every process-wide cache the library keeps: the validator's, the lexer's, the compiler's, the complexity scorer's, the sample generator's and the automata's, and the `validate()` results the instance kept. Each is bounded, so memory does not grow without end: a cache keyed by what patterns hold keeps 1000 entries and drops the older half when full, the others hold a fixed handful. A long-running process may still empty them between batches. The method is called on an instance, and `$regex->parser()->clearCaches()` does the same.

```php
use PHPRegex\Toolkit\Regex;

$regex = Regex::create();

// Process many patterns...
foreach ($patterns as $pattern) {
    $regex->validate($pattern);
}

// Clear caches periodically
$regex->clearCaches();
```

### PcreEngine

`PHPRegex\Parser\Engine\PcreEngine` runs a pattern on the running PHP the way the
library runs every pattern it is given: without the JIT (`(*NO_JIT)` leads the
pattern), with its warning captured instead of raised, and with limits set for
the one call and put back after it.

```php
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreLimits;

$engine = new PcreEngine();

$engine->compile('/(?1)a/')?->message;  // "reference to non-existent subpattern at offset 3"
$engine->match('/a(b)/', 'xab')->groups; // ['ab', 'b']
$engine->match('/\Ga/', 'ba', offset: 1)->matched; // true: the search starts at byte 1
$engine->match('/(a+)+$/', str_repeat('a', 20).'!', limits: new PcreLimits(10, 100000))->error;
// "Backtrack limit exhausted"
```

`compile()` returns a `PcreError` (message and offset, as PHP reports them for
the pattern as written) or `null`. It compiles the pattern and matches nothing,
so it takes no longer on a pattern that backtracks, and leaves
`preg_last_error()` at no error for one that compiles. `match()` takes its flags
and its offset in `preg_match()`'s order, then the limits, and returns a
`PcreMatch` whose `matched` is `null` when the engine gave no answer,
`$pcreError` then holding the `preg_last_error()` code. The offset `match()` takes
is the one `preg_match()` takes: the byte the search starts at in the whole
subject, so `\b` and a lookbehind still see what lies before it, and `^` does
not hold there; past the end of the subject the answer is `null`, with the
error `Internal error`. `test()` calls `preg_match()` without `$matches`, as
most code does, and takes no offset: `preg_match()` takes one only after
`$matches`.

### LanguageSolver

`PHPRegex\Automata\LanguageSolver` compares the languages of two patterns of
the regular subset: `intersection()`, `subsetOf()` and `equivalent()` each
return a result carrying the shortest string that proves the answer, and
`compile()` returns a pattern's DFA. Every character set is asked from the
running PCRE2, so each result carries the release that answered, in
`pcreVersion`, beside the target the patterns were read for, in `target`
(a `PcreTarget`): the target of the solver's parser, which the running engine
need not be.

```php
use PHPRegex\Automata\LanguageSolver;

$solver = new LanguageSolver();

$solver->intersection('/[a-c]+/', '/[b-d]+/')->example; // "b"
$solver->subsetOf('/\w+/', '/[a-zA-Z0-9]+/')->counterExample; // "_"
$solver->equivalent('/[0-9]+/', '/\d+/')->isEquivalent; // true
```

`json_encode()` writes a result under the verdict keys of `regex compare
--format=json`, with the target as `PcreTarget::toArray()` names it:

```php
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Parser\RegexParser;

$solver = new LanguageSolver(RegexParser::create(['php_version' => '8.4']));

json_encode($solver->equivalent('/ab?/', '/a/'));
// {"equivalent":false,"counterexample":"ab","left_only_example":"ab","right_only_example":null,"target":{"php":"8.4","pcre":"10.44","locale":"C"}}
```

A `SubsetResult` writes `subset`, `counterexample` and `target`, an
`IntersectionResult` `disjoint`, `example` and `target`, and a
`MatchEquivalenceResult` `equivalent`, `counterexample` and `target`. An
example is written as the solver found it: one of a pattern without `u` may
hold bytes that are not UTF-8, which `json_encode()` refuses unless it is
given `JSON_INVALID_UTF8_SUBSTITUTE`.

A pattern the target refuses has no language to compare: every method throws
what `validate()` refuses, as `info()` does, the exception `parse()` throws or
a `SemanticErrorException` carrying the validation error. A pattern outside
the regular subset, or a limit reached, throws a `ComplexityException`, whose
`isLimitReached()` tells the two apart: a limit reached names its `$phase` and
its `$limit`, and a larger budget in `SolverOptions` may answer.

See [the logic solver reference](logic-solver.md#php-api) for the options, the
DFA cache and the classes of the namespace that are public.

---

## Configuration Options

All options are validated. Unknown keys throw `InvalidRegexOptionException`. The exception names the option at
fault in `$option`, by its key (`"php_version"`, `"max_pattern_length"`), and null for unknown keys: read which
option was refused there, never from the message.

| Option                    | Type                                   | Default           | Description                    | Performance Impact              |
|---------------------------|----------------------------------------|-------------------|--------------------------------|---------------------------------|
| `cache`                   | `null` \| `string` \| `CacheInterface` | `ArrayCache`      | Cache for parsed ASTs: the latest 1024 in memory by default, files under a directory you name, a PSR-6/PSR-16 adapter, or `null` for none | High - speeds repeated patterns |
| `max_pattern_length`      | `int`                                  | `100_000`         | Maximum length of the regex as written, in bytes, delimiters and modifiers included | Low - prevents abuse            |
| `max_lookbehind_length`   | `int`                                  | `255`             | Maximum length of a variable-length lookbehind; a fixed-length one is only limited by PCRE's 65535 | Low - PCRE compliance           |
| `runtime_pcre_validation` | `bool`                                 | `false`           | Compile-check via preg_match() | Medium - extra compile step     |
| `redos_ignored_patterns`  | `array<string>`                        | `[]`              | Patterns `redos()` and `analyze()` skip; `Regex::create()` only: `RegexParser::create()` refuses it, `RedosAnalyzer` takes them as `$ignoredPatterns` | Low - reduces false positives   |
| `max_nesting_depth`     | `int`                                  | `512`             | How deep groups may nest       | Low - prevents stack overflow   |
| `php_version`             | `string` \| `int`                      | the running PHP   | PHP version judged, with the PCRE2 it bundles | Low - feature validation        |
| `pcre_version`            | `string`                               | the linked PCRE2  | PCRE2 release judged, `"10.42"` | Low - feature validation        |
| `locale`                  | `string`                               | the runtime's     | `LC_CTYPE` locale judged, `"tr_TR.UTF-8"` | Low - read once per process |

`php_version` is a version from `"7.0"` to `"9.99.99"`, `"8.2"` or `"8.2.1"`,
each part after the major at most 99, a PHP_VERSION_ID from 70000 to 99999
(`80200`, or `"80200"`), or `"runtime"`; `pcre_version` is a PCRE2 release,
`"10.00"` or later. Anything else throws `InvalidRegexOptionException`.
PHP 7.2 and earlier ship PCRE1, which the library does not judge: the facade
refuses them with `UnsupportedTargetException`, as `regex lint`, PHPStan and
the MCP server do, with the same message: `"php_version" names PHP 7.2: PHP 7.2
and earlier ship PCRE1, which this library does not judge. Name a PHP version
of 7.3 or later to judge for.` `Regex::fromOptions()` and `withTarget()` refuse
them too.

Without `php_version` nor `pcre_version`, patterns are judged for the running PHP
and the PCRE2 it links; without `locale`, under the locale of the running PHP,
`C` unless it called `setlocale()`. A locale the machine cannot set is refused
with `InvalidRegexOptionException`. `runtime_pcre_validation` compiles with the
running PHP, under its locale, so it is refused with a target that is not that
engine. Another patch release of the running PHP, with the PCRE2 it links, is
that engine: PHP compiles only a pattern the library accepted for the target,
and the library judges what moves at a patch release first (`\C` under `u`,
which PHP 8.4.25 and 8.5.10 refuse, is refused for every PHP). See
[Which PHP and which PCRE2 judge a pattern](../concepts/pcre.md#which-php-and-which-pcre2-judge-a-pattern)
and [Which locale judges a pattern](../concepts/pcre.md#which-locale-judges-a-pattern).

### target(): PcreTarget

The PHP version (`$phpVersionId`), the PCRE2 release (`$pcreVersion`) and the
`LC_CTYPE` locale (`$locale`) the instance judges for. `PcreTarget::runtime()`
is the running engine, `PcreTarget::bundledWith(80400)` a PHP version with its
bundled PCRE2, and `new PcreTarget(80400, '10.42', 'tr_TR.UTF-8')` any of them,
under the runtime's locale when the third is left out. `withLocale()` gives the
same PHP and PCRE2 under another locale, and `key()` tells two targets apart,
as `'80400/10.42/tr_TR.UTF-8'`; `toArray()` writes it as the JSON documents
do, `['php' => '8.4', 'pcre' => '10.42', 'locale' => 'tr_TR.UTF-8']`, which is
what `json_encode()` of a target writes too, and a
ReDoS analysis and the solver's results carry the one they were computed for
in `$target`. `RegexParser` judges for one too (its
`target()`), and `ParserOptions` carries the one the `php_version`,
`pcre_version` and `locale` options name. `withTarget()`, on `Regex` and on
`RegexParser`, gives an instance judging for another target with every other
option and the same cache.

A rule that depends on the release asks the target for a behaviour, named in
`PcreFeature`, rather than for a release written by hand:

```php
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;

(new PcreTarget(80400, '10.44'))->supports(PcreFeature::ScanSubstring);  // false: it arrived in 10.45
PcreFeature::ScanSubstring->release();                                   // '10.45'
```

`pcreAtLeast('10.45')` stays for a release that comes from data; it refuses a
release spelled short, as `'10.4'`, which would read as 10.04.

`judgedWith()` names the release whose rules judge the target: its own, or
`'10.39'` for an older one. The library knows the rules of PCRE2 10.39 and
later in full; of an older release, such as the 10.32 of PHP 7.3, only the few
changes it names:

```php
(new PcreTarget(70300, '10.32'))->judgedWith(); // '10.39'
PcreTarget::bundledWith(70400)->pcreVersion;    // '10.33', PHP 7.4.0's
```

### PcreTarget::phpVersionBoundaries(): list<int>

The PHP versions, as `PHP_VERSION_ID`s in ascending order, at which a verdict
of the library may change: the lowest PHP it supports, then each version that
bundles a newer PCRE2 or where a rule changes. PHP 8.5 refuses `\K` in a
lookaround, and stops refusing `\C` under `u` until 8.5.10:

```php
use PHPRegex\Parser\PcreTarget;

PcreTarget::phpVersionBoundaries(); // [70300, 70400, 80000, 80100, 80200, 80300, 80400, 80425, 80500, 80510]
```

Judging a range of PHP versions at these points judges all of it:
`Regex::compatibility()` and the lint range read them. The list may grow in a
minor release, when the library learns a PHP release or a rule (see
[Backward Compatibility](backward-compatibility.md)).

## Parsing Methods

### parsePattern(string $pattern, string $flags = '', string $delimiter = '/'): RegexNode

Parses a pattern body plus flags/delimiter into a `RegexNode`. Use this when you have separate pattern components.

```php
use PHPRegex\Toolkit\Regex;

$pattern = 'foo|bar';
$flags = 'i';
$delimiter = '/';

$ast = Regex::create()->parsePattern($pattern, $flags, $delimiter);

echo $ast->flags, PHP_EOL;      // i
echo $ast->delimiter, PHP_EOL;  // /
echo $ast->pattern::class, PHP_EOL;  // PHPRegex\Parser\Node\AlternationNode
```
{: data-run="library" }

---

### parse(string $regex): RegexNode

Parses a full PCRE string (`/pattern/flags`); `parseTolerant()` returns the
errors with a best-effort tree instead of throwing.

```php
use PHPRegex\Toolkit\Regex;

// Strict parsing
$ast = Regex::create()->parse('/foo|bar/i');
echo $ast->flags, PHP_EOL;      // i
echo $ast->delimiter, PHP_EOL;  // /

// Tolerant parsing - returns AST even with errors
$result = Regex::create()->parseTolerant('/[unclosed/i');

echo $result->ast::class, PHP_EOL;             // PHPRegex\Parser\Node\RegexNode (partial)
echo $result->errors[0]->getMessage(), PHP_EOL;  // First error
```
{: data-run="library" }

---

## Validation and Analysis Methods

### validate(string $regex): ValidationResult

Returns a structured validation result without throwing exceptions.

An instance keeps the results of the last 1024 patterns it validated: a pattern validated again returns the same `ValidationResult` object at the cost of a lookup (well under a microsecond), where it walked the tree again. The result depends only on the pattern and on the instance's options and target, which never change. A pattern answered this way does not reach the AST cache, so `cacheStats()` counts no hit for it. `clearCaches()` empties the results.

```php
use PHPRegex\Toolkit\Regex;

$result = Regex::create()->validate('/foo|bar/');

echo var_export($result->isValid, true), PHP_EOL;       // true
echo $result->complexityScore, PHP_EOL;  // 7
var_dump($result->category);             // NULL: no error, no category
```
{: data-run="library" }

**ValidationResult Fields:**

| Field             | Type                    | Description              |
|-------------------|-------------------------|--------------------------|
| `isValid`         | bool                    | Whether pattern is valid |
| `error`           | string\|null            | Error message if invalid |
| `errorCode`       | ErrorCode\|null         | Stable error code        |
| `offset`          | int\|null               | Byte offset of the error, from the start of the pattern body |
| `caretSnippet`    | string\|null            | Snippet with caret       |
| `hint`            | string\|null            | Fix suggestion           |
| `complexityScore` | int                     | Pattern complexity       |
| `category`        | ValidationErrorCategory\|null | Error category, `null` when valid |
| `ast`             | RegexNode\|null          | The tree of a valid pattern, `null` when invalid: one call gives the verdict and the tree |

`render()` gives the message, the caret snippet and the hint (`Hint: …`) as
one block of plain text, each on its own line and left out when absent; an
empty string for a valid pattern.

---

### analyze(string $regex, ?RedosOptions $options = null): AnalysisReport

Aggregates validation, lint, ReDoS analysis and optimization into a single report: each part is what
`validate()`, `lint()`, `redos()` and `optimize()` return alone. The options are those of `redos()`, below, and
`$report->redos` is what `redos()` returns with them.

```php
use PHPRegex\Toolkit\Regex;

$report = Regex::create()->analyze('/(a+)+b/');

echo var_export($report->validation->isValid, true), PHP_EOL;  // true or false
echo $report->validation->error, PHP_EOL;                      // why the target refuses the pattern; null when it accepts it
echo count($report->violations), PHP_EOL;                      // what the lint rules report
echo $report->redos->severity->value, PHP_EOL;                 // 'critical', 'safe', etc.
echo $report->optimization->optimized, PHP_EOL;                // the rewrite offered
```
{: data-run="library" }

**AnalysisReport Fields:**

| Field           | Type                 | Description                    |
|-----------------|----------------------|--------------------------------|
| `validation`    | ValidationResult     | Whether the target accepts the pattern, and why not: the error, its code, its offset, its hint |
| `violations`    | list\<RuleViolation\> | Lint findings, as `lint()` gives them; none for a pattern the target refuses |
| `redos`         | RedosAnalysis        | ReDoS analysis result          |
| `optimization`  | OptimizationResult   | Suggested optimizations        |
| `errors`        | list\<string\>       | What kept the lint or the optimizer from finishing on a valid pattern, as a limit of the library; empty otherwise |

The explanation and the highlighted pattern are not part of the report: call `explain()` and `highlight()`.

---

### lint(string $regex): list<RuleViolation>

Runs the lint rules on the pattern, read for the instance's target: a rule that asks what a part of the pattern
matches reads it as the PHP and PCRE2 judged read it. It runs the rules only — no validation, ReDoS analysis,
optimization, `@regex-ignore` marker or baseline — so it is not what the `regex lint` command reports for a
project. A pattern that does not parse throws the `ParserException` `parse()` throws.

```php
use PHPRegex\Toolkit\Regex;

foreach (Regex::create()->lint('/(?=a)b/') as $violation) {
    echo $violation->id, PHP_EOL;       // regex.lint.lookaround.impossible
    echo $violation->message, PHP_EOL;  // Lookahead "(?=a)" at offset 0 asks for what the pattern after it can never read: ...
    echo $violation->offset, PHP_EOL;   // 0, in bytes from the start of the pattern body
}
```
{: data-run="library" }

Each `RuleViolation` (`PHPRegex\Linter\Rule\RuleViolation`) carries the rule's `id`, its `message`, the `offset`
and `end` of the text it names in the pattern body, a `hint` when the rule has one, and its `severity`
(`LintSeverity`). `analyze()` puts the same list in `$report->violations`. Without the facade,
`(new PatternLinter($parser->target()))->analyze($parser->parse($regex))` returns it too: `PatternLinter`
(`PHPRegex\Linter\PatternLinter`) takes the target, then a map turning rules on and off by id. Its `analyze()`
takes, second, what the call holding the pattern does with it, a `PatternUse` (`PHPRegex\Linter\PatternUse`):
`Test`, `Match`, `Replace`, `Split`, or `Unknown`, the default. A rule may read the pattern otherwise: `/^<|>$/` is
[a slip](rules/anchor-precedence-in-alternation.md) where it tests a subject, and strips both ends in a replacement.
`Test` is a `preg_match()` whose answer alone is read, as a yes or a no: only there is a pattern that matches every
subject [reported](rules/test-that-is-always-true.md).

---

### redos(string $regex, ?RedosOptions $options = null): RedosAnalysis

Analyzes ReDoS risk without an analysis report. Default mode is **theoretical**: the verdict is read from the pattern and the attack is never replayed (the engine only checks a short witness before it is published), and the verdict is proven where the backtracking model covers the pattern, heuristic elsewhere. **Confirmed** mode replays the attack on the running PCRE (see [the ReDoS guide](../guides/redos.md)).

`RedosOptions` (`PHPRegex\Redos\RedosOptions`) says how the pattern is analysed, in one object: the `mode`, the `threshold` (the severity a verdict is replayed from in confirmed mode, `RedosSeverity::High` by default; it filters nothing out of the analysis), the `confirmation` limits of the replay (a `ConfirmationOptions`) and the budget of the proof (`maxStates`, `maxSteps`, `boundedRepeatCutoff`).

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;

$analysis = Regex::create()->redos('/(a+)+b/');

echo $analysis->severity->value, PHP_EOL;     // critical
echo $analysis->headline(), PHP_EOL;          // Exponential backtracking (proven)
echo $analysis->complexity->value, PHP_EOL;   // exponential
echo $analysis->proof->value, PHP_EOL;        // proven
echo $analysis->witness->render(), PHP_EOL;   // "a" x n . "!b"
echo $analysis->score, PHP_EOL;               // 10
echo $analysis->confidence->value, PHP_EOL; // medium until replayed
echo $analysis->vulnerablePart, PHP_EOL;      // (a+)+
echo $analysis->recommendations[0], PHP_EOL;  // Suggested fix

// Optional: replay the attack on the running PCRE
$confirmed = Regex::create()->redos('/(a+)+b/', new RedosOptions(RedosMode::Confirmed));
echo $confirmed->isConfirmed() ? 'confirmed' : 'theoretical', PHP_EOL;  // confirmed
var_dump($confirmed->replayed);                                         // bool(true)
```
{: data-run="library" }

**RedosAnalysis Fields:**

| Field              | Type              | Description                              |
|--------------------|-------------------|------------------------------------------|
| `severity`         | RedosSeverity      | Risk level                                |
| `score`            | int               | Risk score (0-10)                         |
| `mode`             | RedosMode          | off, theoretical, or confirmed            |
| `complexity`       | RedosComplexity    | linear, polynomial, exponential, or unknown when nothing was proven |
| `degree`           | int\|null         | Degree of a polynomial verdict (2 or more) |
| `isLowerBound`     | bool              | Whether the attempt costs the proven degree or more: the bound proven is higher, or none is, so a worse class is neither proven nor ruled out |
| `proof`            | RedosProof         | proven, heuristic, budget_exceeded or not_analyzed |
| `witness`          | RedosWitness\|null | Attack input of a proven vulnerable verdict: `render()`, `build($n)`, `toArray()`, and `$call`, the `WitnessCall` of `preg_match()` it costs that much in (`WithMatches`, or `WithoutMatches` when only the call without `$matches` does), and `$minRepetitions` and `$minRepetitionsUnderJit`, the least `$n` it costs something from in PCRE2's interpreter and under its JIT, `0` where the first repetitions show the cost, or `null`, with `$noRepetitions` and `$noRepetitionsUnderJit`, the `NoRepetitions` that says why: `NotKnown` where no run showed one, or `NotAsked` where that engine was not run |
| `replayed`         | bool\|null        | Whether the witness made the running PCRE exhaust its backtrack limit; `null` when not replayed |
| `abstractions`     | list<string>      | What the model analysed differently from the pattern |
| `target`           | PcreTarget        | The PHP version, the PCRE2 release and the locale the verdict was computed for |
| `pcreVersion`      | string            | PCRE2 release that ran the analysis: the running engine, which `target` need not be |
| `analysisVersion`  | string            | `RedosAnalyzer::ANALYSIS_VERSION`         |
| `confidence`       | RedosConfidence       | Analysis confidence, `Low` when nothing raised it |
| `confirmation`     | Confirmation\|null | Bounded evidence details              |
| `vulnerablePart`   | string\|null       | Risky subpattern                          |
| `recommendations`  | array              | Suggested fixes (verify behavior)         |
| `hotspots`         | array              | Problem locations                         |
| `suggestedRewrite` | string\|null       | Suggested rewrite (verify behavior)       |

`headline()` is the verdict in a few words, the one every consumer prints; `isProvenSafe()` is true only for a proven linear verdict, while `isSafe()` is true for `safe` and `low`, proven or not. `isSearchRead()` and `isEveryMatchSearchRead()` say whether the analysis read the search of `preg_match()`, and what the functions that look for every match add to it: only then does a `null` search cost say that no quadratic input was found. Where `searchCost` holds a witness the analysis stops there, and `everyMatchSearchCost` is `null` with `isEveryMatchSearchRead()` true (see [the ReDoS reference](redos-analysis.md)).

---

### captureShape(string $regex): CaptureShape

Reads what a successful `preg_match()` writes into `$matches`, from the pattern alone. The pattern is parsed through
the facade's cache and validated at the facade's target, as `info()` does: a pattern the engine refuses has no
matches to describe, and throws what `parse()` throws or a `SemanticErrorException` carrying the validation error. `$groups` is keyed by group number;
`matchShape()` writes the array as a PHPStan type and takes `PREG_OFFSET_CAPTURE` and `PREG_UNMATCHED_AS_NULL`;
`matchAllShape()` writes what `preg_match_all()` fills, under `PREG_PATTERN_ORDER` or `PREG_SET_ORDER`, with the same flags.
A `(?(VERSION>=10.45)...)` condition is read for the facade's target, its `pcre_version`.

```php
use PHPRegex\Toolkit\Regex;

$shape = Regex::create()->captureShape('/(GET|POST) (\S+)/');

$shape->groups[1]->values;  // ['GET', 'POST']
$shape->matchShape();       // "array{0: non-falsy-string, 1: 'GET'|'POST', 2: non-empty-string}"
$shape->matchAllShape();    // "array{0: list<non-falsy-string>, 1: list<'GET'|'POST'>, 2: list<non-empty-string>}"
```

A static analysis extension calls `CaptureShapeAnalyzer` from `php-regex/regex-parser` instead. See
[Capture Shapes](capture-shapes.md) for the facts, the flags and what a release may change.
For the group numbers alone, branch resets and duplicate names included, see
[Group numbers](capture-shapes.md#group-numbers).

---

### info(string $regex): PatternInfo

Reads the facts PCRE2 computes on the compiled pattern, which PHP does not expose, with the length and the anchoring of
what the pattern matches and whether it is sure to match. The pattern is validated first at the facade's target: `info()` throws what `validate()`
refuses, the exception `parse()` throws or a `SemanticErrorException` carrying the validation error and its code.

```php
use PHPRegex\Toolkit\Regex;

$info = Regex::create()->info('/^(?<year>\d{4})-(?<month>\d\d)$/D');

$info->captureCount;   // 2
$info->names;          // ['month' => [2], 'year' => [1]]
$info->minMatchLength; // 7
$info->anchoredStart;  // true
$info->alwaysMatches;  // false: the pattern needs seven characters

Regex::create()->info('/(.*)/')->alwaysMatches; // true: preg_match() never returns 0
```

`captureCount`, `names`, `maxBackreference`, `usesBackslashC`, `matchLimit`, `depthLimit`, `heapLimit`, `newline` and
`bsr` equal what PCRE2 reports. `minMatchLength`, `maxMatchLength`, `maxLookbehind`, `anchoredStart`, `anchoredEnd`,
`alwaysMatches` and `alwaysMatchesFromAnyOffset` are sound bounds a minor release may narrow. A static analysis extension calls `PatternInfoAnalyzer` from
`php-regex/regex-parser` instead. See [Pattern Info](pattern-info.md) for each fact and its PCRE2 counterpart.

---

### compatibility(string $regex): PatternCompatibility

Judges the pattern on every PHP version a rule of the library changes at, each with every PCRE2 release from 10.32 to
the newest the library knows, whatever target the facade judges for, each under the facade's locale, nesting depth
and limits. It never throws for the pattern: one no target accepts, a missing delimiter included, gets a verdict
refusing it at every point.

```php
use PHPRegex\Toolkit\Regex;

$compatibility = Regex::create()->compatibility('/(?<=a\Kb)c/');

$compatibility->isValidEverywhere();                        // false: PHP 8.5 refuses \K in a lookaround
$compatibility->invalidVerdicts()[0]->target->phpVersionId; // 80500
```

`$verdicts`, which `verdicts()` gives too, lists one `TargetVerdict` per point, ordered by PHP version, then by PCRE2 release: its `target` (a
`PcreTarget`) and its `validation` (a `ValidationResult`). `invalidVerdicts()` keeps the ones that refuse the pattern.
Validity is not monotone, and the matrix widens when the library learns a PHP or PCRE2 release, so a minor release may
add verdicts. `new CompatibilityChecker($parser)` gives the same answer from `php-regex/regex-parser`, each point judged
by `$parser->withTarget()`. See
[Pattern Info](pattern-info.md#compatibility-where-a-pattern-is-valid).

`validSince(int|string $phpVersion): ?TargetVerdict` gives the PCRE2 release the pattern needs on a PHP version: the
oldest verdict of that PHP from which every later release of the matrix accepts the pattern. The verdict just before it
in `$verdicts`, when it judges the same PHP, says why an older release does not. It is `null` when the newest release
refuses the pattern: where every release does, and where an older one accepts what a later one refuses, as for `/\x/`
on PHP 8.4, which PCRE2 10.44 accepts and 10.45 refuses. The verdicts tell which.

```php
use PHPRegex\Toolkit\Regex;

$regex = Regex::create();

$regex->compatibility('/(*pla:a)b/')->validSince(\PHP_VERSION_ID);             // on the PHP that runs this line
$regex->compatibility('/(*pla:a)b/')->validSince('8.4')?->target->pcreVersion; // '10.33'
$regex->compatibility('/\p{ ^L }/u')->validSince('8.4')?->target->pcreVersion; // '10.45'
$regex->compatibility('/\p{ ^L }/u')->validSince('7.4')?->target->pcreVersion; // '10.32': every release accepts it
$regex->compatibility('/(?=a\K)b/')->validSince('8.4')?->target->pcreVersion;  // '10.32'
$regex->compatibility('/(?=a\K)b/')->validSince('8.5');                        // null: PHP 8.5 refuses \K in a lookaround
$regex->compatibility('/\x/')->validSince('8.4');                              // null: refused from 10.45
```

The version is a `PHP_VERSION_ID` or a version, read as the `php_version` option reads it, and judged at the highest
PHP of the matrix at or below it: `'8.4'` at PHP 8.4.0, `'8.4.30'` at PHP 8.4.25. A PHP older than the oldest of the
matrix is judged at the oldest, and one newer than the newest at the newest. What the option refuses throws
`InvalidRegexOptionException`, and it refuses `\PHP_VERSION` on a build that adds to it, `8.5.13RC1` or
`8.1.2-1ubuntu2.14`: pass `\PHP_VERSION_ID` for the PHP that runs the code.

---

## Transform and Extract Methods

### optimize(string $regex, ?OptimizerOptions $options = null): OptimizationResult

Applies safe optimizations to the pattern. A pattern the engine refuses throws, as `info()` does: it has no matches a
rewrite could keep (`/(?:\d){65536}/` is refused, so is the `\d{65536}` it would become). `Optimizer`, called directly,
returns it unchanged instead. The options are an `OptimizerOptions` value, its arguments named;
null reads the defaults. Options read from a configuration, keyed in snake_case as `Regex::create()`'s are,
become one through `OptimizerOptions::fromArray()`, which throws `InvalidRegexOptionException` on an unknown
key or a value of the wrong type (`fromCamelCaseArray()` reads the camelCase keys of `regex.json`).

```php
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Toolkit\Regex;

$result = Regex::create()->optimize('/[0-9]+/', new OptimizerOptions(
    digits: true,                   // [0-9] -> \d
    ranges: true,                   // Normalize ranges
    canonicalizeCharClasses: true,  // Sort and merge class members, [cbaa] -> [a-c]
    possessive: false,              // Add possessive quantifiers
    factorize: false,               // Factor common prefixes of alternatives
    minQuantifierCount: 4,          // Use {n} only when repetition >= 4
    verifyWithAutomata: true,       // Offer only a rewrite the automata prove
    simplify: true,                 // Take out what says nothing, [\s\t] -> \s
));

// The same, read from a configuration array:
$result = Regex::create()->optimize('/[0-9]+/', OptimizerOptions::fromArray(['possessive' => false]));

echo $result->original, PHP_EOL;    // /[0-9]+/
echo $result->optimized, PHP_EOL;   // /\d+/
echo $result->changes[0], PHP_EOL;  // Wrote [0-9] as \d.
```
{: data-run="library" }

Under `simplify`, on by default, what says nothing goes: a member of a class the others hold (`[\w\d-]` becomes
`[\w-]`), the brackets around one type, letter or digit (`[^\s]` becomes `\S`; `[.]` and `[ ]` stay), an `i` nothing
in the pattern reads (`/\d+-/i` becomes `/\d+-/`; it stays beside a letter, a character past ASCII, a class or a
property the case may change, an extended class, a backreference, a control escape such as `\cA`, a condition, a verb, a callout and an option set inside), a backslash no one needs (`\%` becomes `%`), an item written before its own repeat (`\d\d*` becomes `\d+`),
and a group that holds nothing together (`/a(?:\d+)b/` becomes `/a\d+b/`). Branches of one character each become a
class, which PCRE2 tries once: `(?:\+|-)?` becomes `[+-]?`, and `(?:\s|\n)+` becomes `\s+`.
A member goes where the others hold it in every locale and in the target's tables of Unicode: `/[a-fA-F]/i` becomes
`/[a-f]/i`, and `/[a-zA-Z]/i` stays, as a Turkish locale does not pair `i` and `I`.

When `verifyWithAutomata` is enabled, as it is by default, PHPRegex validates that the optimization writes the same `$matches` as the
pattern on every subject (`LanguageSolver::matchEquivalent()`). Where the match solver does not read the pattern, only
a rewrite that reads as the pattern does (`[0-9]` for `\d`), or whose changed parts are each proven alone (`[_%]` for
`(?:_|%)` beside `\K`), is kept: matching the same strings is not enough, as `/a(?!b)/` and `/a/` show on `"ab"`. A
rewrite [the JIT of the target may misread](../concepts/pcre.md#matches-the-jit-loses-at-a-repeat) is kept only as another
spelling of the pattern. The check works within a budget of its own: one it runs out of proves nothing,
and the original pattern is returned. The rewrite must hold in `preg_match_all()`, `preg_replace()`, `preg_split()` and from an offset
too: a pattern that reads where the search starts or the text before it (`^`, `\A`, a lookbehind, `\b`, `\B`), or that
may match empty, is checked in those runs as well, and one that moves the start of its match (`\K`) keeps only a
rewrite that reads as it does or whose changed parts are each proven alone (see [the logic solver](logic-solver.md)).
Under `possessive`, a rewrite refused for its possessive quantifiers is made again without them, and the other rewrites
ship: `/\d+y\K/s` becomes `/\d+y\K/`, the `\K` keeping the solver from proving `\d++`. The possessive quantifiers
are then offered again over what ships, and proven there: the solver compares two patterns that hold a lookaround that
captures as it builds them, so that `/(?=(x))x(?:a|b)+c/` becomes `/(?=(x))x[ab]++c/` in two steps. A rewrite refused for a group repeated from zero it made possessive, which the solver does not prove
after a repeated character that could give back, is made once more with such groups left greedy:
`/[bc]*(?:aa)*c\d+x/` becomes `/[bc]*(?:aa)*c\d++x/`. Beside a lookaround, a word boundary or an
atomic group, a possessive quantifier that gives nothing back is proven: `/\d+x(?!y)/s` becomes `/\d++x(?!y)/`,
`/(?<=a)[0-9]+x/` becomes `/(?<=a)\d++x/`, and `/a+(?=b)/`, whose lookahead fails on an `a` given back, becomes
`/a++(?=b)/`, while `/a+(?!b)/` stays greedy. For a PCRE2 before 10.41, `/(?=(x))x(?:a|b)+c/`, `/[bc]*(?:aa)*c\d+x/` and
`/(?<=a)[0-9]+x/` stay as written: its JIT may misread what they become. A rewrite refused for what `simplify`
takes out is made again without it. One refused whole still loses the `s` or the `m` nothing in the pattern reads and,
under `simplify`, such an `i` and the backslashes no one needs: they move no bracket and no repeat, and go without a proof. `/a+(?:b)?+a/m`
becomes `/a+(?:b)?+a/`, the group kept, which PCRE2 reads to make `a+` possessive.

---

### format(string $regex, int $width = 80): FormatResult

Lays the pattern out over lines under `x` when it does not fit the width, keeping its comments and its spelling.
A pattern that fits comes back byte for byte. A width below 1 throws `InvalidRegexOptionException`.

```php
use PHPRegex\Toolkit\Regex;

$result = Regex::create()->format('/^(?<user>[\w.+-]+)@(?<domain>(?:[a-z0-9-]+\.)+[a-z]{2,})$/i', 40);

echo $result->pattern, PHP_EOL;
// /
//     ^
//     (?<user>[\w.+-]+)
//     @
//     (?<domain>
//         (?:[a-z0-9-]+\.)+
//         [a-z]{2,}
//     )
//     $
// /ix
```
{: data-run="library" }

The formatter parses its own output before returning it; if the tree differs from the input's, it throws
`FormattingException` (code `regex.formatting.unsafe`) instead of returning a different pattern: a bug of the
library, reported with the pattern in `$pattern`, and no `RegexException`, since the pattern is not at fault. See
[Formatting patterns](../guides/formatting.md) for the layout rules and the refusals.

---

### compact(string $regex): FormatResult

Writes the pattern on one line: no `x`, no layout, no comments. Where removing them would fuse two tokens, an
empty `(?:)` separates them.

```php
echo Regex::create()->compact("/\n    (?<year>\d{4})   # year\n    -\n    (?<month>\d{2})  # month\n/x")->pattern, PHP_EOL;
// /(?<year>\d{4})-(?<month>\d{2})/
```

---

### transpile(string $regex, Dialect|string $dialect, ?TranspileOptions $options = null): TranspileResult

Transpiles a PCRE literal to another regex dialect: JavaScript, the HTML `pattern` attribute, Python, Go or Rust.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Dialect;

$result = Regex::create()->transpile('/(?P<word>\\w+)/i', Dialect::JavaScript);

echo $result->literal, PHP_EOL;      // /(?<word>\w+)/i
echo $result->constructor, PHP_EOL;  // new RegExp("(?<word>\\w+)", "i")

$result = Regex::create()->transpile('/(?P<word>\\w+)/i', 'python');

echo $result->literal, PHP_EOL;      // r'(?ai)(?P<word>\w+)'
echo $result->constructor, PHP_EOL;  // re.compile(r'(?P<word>\w+)', re.ASCII | re.IGNORECASE)
```
{: data-run="library" }

Notes:
- The dialect is a case of `PHPRegex\Transpiler\Dialect` (`JavaScript`, `HtmlPattern`, `Python`, `Go`, `Rust`), or
  a name `Dialect::fromName()` takes: `javascript` or `js`, `html_pattern`, `html-pattern` or `html`, `python` or
  `py`, `go` or `golang`, `rust` or `rs`, in any case.
  `Dialect::names()` lists them. A name no dialect answers to throws `InvalidRegexOptionException`, before the
  pattern is read. `$dialect->label()` is the name the console commands show it under: `JavaScript`,
  `HTML pattern attribute`, `Python`, `Go` or `Rust`.
- Go's `regexp` package and Rust's `regex` crate read one syntax and match in a time linear in the subject. Neither
  language has a regex literal: `literal` is a raw string, `` `^\d+$` `` for Go and `r"^[0-9]+$"` for Rust, with the
  flags the engine reads written before the pattern (`(?ims)`), and `constructor` a `regexp.MustCompile()` or a
  `Regex::new()` call. Such an engine keeps no text to match again, never looks around and never commits: a
  backreference, a lookaround, a recursion, a conditional, `\K`, `\G` and a verb throw `TranspileException`, and so
  does a possessive quantifier, an atomic group or `\R` whose commitment decides the match (`/a++a/`). One without
  which the pattern finds the same match and the same groups is written plain, with a note: `/a++b/` is `a+b`, and
  `/^\d*+\.?+(\d*+)$/D` is `^\d*\.?(\d*)$`. That is proven with the automata of `php-regex/regex-automata`; what they
  do not read (a repeated item that may match nothing, a lazy repeat inside an atomic group, a `\b` or a `^` after the
  commitment, `U`, an option set for the rest of a group) is refused. What the engines read otherwise is written as
  PCRE reads it: without `u`, case is spelled out
  (`/ok/i` is `[oO][kK]`, since `(?i)` folds `k` with the Kelvin sign in both engines) and Rust's Unicode `\d`, `\w`,
  `\s` and `\b` are `[0-9]`, `[[:word:]]`, `[[:space:]]` and `(?-u:\b)`; under `u`, `(?i)` is written, and `\d`,
  `\w` and `\s` are `\p{Nd}`, `[\p{L}\p{N}_\p{Mn}\p{Pc}]` (`[\p{L}\p{N}_]` for a PCRE2 before 10.43, whose `\w` takes
  no mark) and a class of the spaces, a POSIX class is written by its properties (`[[:alpha:]]` is `[\p{L}]`), and
  `\b` is refused. A
  bare script name, which PCRE2 reads as the script extensions from 10.40, is `\p{scx=Greek}` for Rust and refused
  for Go, which knows the script alone (`\p{sc:Greek}` is `\p{Greek}` there). Under a repeat without bound PCRE
  takes one repetition that matches empty, with the groups it sets, where these engines take none: such a repeat
  whose empty repetition sets a group (`/(a?)+/`) or is tried before a longer one (`/(?:a??b?)*/`) is refused. Go
  alone refuses a count past 1000, the counts of the repeats it stands in multiplied, and a group named past ASCII.
  Two differences are written with a warning in `$result->warnings`, no lookahead being there to write them with:
  `$` without `m` or `D` and `\Z` also match before a newline that ends the subject, where the engines read the end alone
  (`Add D`, or write `\z`, and the two agree), and under `m` a `^` that a match may end on (`/^$/m`) does not match
  after a newline that ends the subject, where theirs does.
  A script an engine may not know is refused: those Unicode 16 added (`\p{sc:Garay}`) for Go, whose releases up to
  1.26 read Unicode 15, and for a `regex` crate before 1.11, those Unicode 17 added (`\p{sc:Sidetic}`) for both, and
  for Go every script whose name holds an underscore, and `SignWriting` (`\p{sc:Old_Italic}`, however it is
  written), which Go 1.25 and 1.26 refuse. Go names no unassigned character before 1.25, and its `\p{C}` holds them
  from 1.25 and not before: `\p{C}` and `\p{Cn}` are written by the categories they leave out
  (`[^\p{L}\p{M}\p{N}\p{P}\p{S}\p{Z}]`, and with `\p{Cc}\p{Cf}\p{Co}\p{Cs}` among them for `\p{Cn}`),
  `\P{C}` and `\P{Cn}` by the same classes without the `^`; in a class the last two give their items, and the first
  two are written alone there and refused beside other items. For Rust, the start and the end of a word (`[[:<:]]`,
  `[[:>:]]`, and `\b(?=\w)`, `\b(?<=\w)`, which PCRE2 reads them as) are `(?-u:\b{start})` and `(?-u:\b{end})`
  without `u`, from regex 1.10. Go has neither, and both are refused for it. A quantifier after `[[:<:]]` or
  `[[:>:]]` repeats the lookaround alone: one that may be zero (`[[:<:]]*`, `[[:>:]]?`) leaves the word boundary,
  `(?-u:\b)` for every regex and `\b` for Go, and any other writes the edge once.
- A pattern the engine refuses throws what `validate()` refuses, as `info()` does: `/\N{U+41}/` without `u` has
  nothing to translate. `Transpiler`, called directly, reads the tree as it parses.
- `/A` holds a match to the place the search starts at. JavaScript gets the `y` flag, which does the same at
  `lastIndex`; the RegExp keeps `lastIndex` from one call to the next, so it is set before each one. Python, Go and Rust
  get `\A` before the pattern (`/a|b/A` is `\A(?:a|b)`), which agrees on one search from the start of the subject. From
  an offset, and in each further search of `preg_replace()`, `/A` takes a match that starts there, and `\A` none:
  `preg_replace('/a/A', 'x', 'aaba')` is `xxba`, and `re.sub(r'\Aa', 'x', 'aaba')` is `xaba`. JavaScript's `split()`
  leaves `y` out and splits at every match. A note says so.
- A POSIX class is written with the characters PCRE reads it as: ASCII without `u` (`[[:alnum:]]` is `[0-9A-Za-z]` in
  JavaScript, the HTML attribute and Python, which have no POSIX class), the Unicode properties under `u`
  (`[\p{L}\p{N}]`). Under `u`, `[:graph:]`, `[:print:]` and `[:xdigit:]` throw `TranspileException` for every
  target, and a class of letters or of punctuation does for Python, which names no property. Under `/iu`,
  `[[:lower:]]` and `[[:upper:]]` stay one case to PCRE: Go and Rust get them with `i` turned off,
  `(?-i:[\p{Ll}])`, and JavaScript, which folds them, refuses them.
- Under `/iu` JavaScript folds what a property or a POSIX class holds, where PCRE folds a letter and a range alone:
  `\p{Uppercase}` takes `a` there. A set that holds one case of an ASCII letter alone (`\p{Uppercase}`,
  `\p{Lowercase}`, `\p{ASCII}`, `[[:ascii:]]`, `[[:lower:]]`) throws `TranspileException`: leave out `i`, and write
  both cases where they matter. One that leaves out a case past ASCII is written, and a warning names the characters: `U+0345`,
  `U+0399`, `U+03B9` and `U+1FBE` for `\p{L}`. `\p{N}`, `\p{Han}` or `\p{Latin}` hold every case, and get none;
  nor does `\w` from PCRE2 10.43, where it takes the marks.
- Python's `re` names no Unicode property: `\p{…}`, and a class that holds one, is written by the characters it takes
  in the release the pattern is read for, 100 ranges at most (`\p{Zs}`, `\p{Han}`, `[\p{Latin}\p{Greek}\p{Cyrillic}]`),
  with a note that names that release, the running PCRE2, whose tables list them, and their version of Unicode. One of more
  ranges throws `TranspileException`: `\p{L}`, over 600 of them, `\p{N}` or `\p{P}`. So does one that takes bytes above 0x7F without `u`.
- Unsupported PCRE constructs throw `TranspileException`, whose message says what to write instead where another
  pattern says the same, as `a(b)` for `a\Kb` and `/a/A` for `/\Ga/`; and so does a construct the target engine would
  match otherwise and has no way to write: in Python a backreference inside a lookbehind or under `/iu`, or to the group
  100 or later (`re` reads `\100` as an octal escape), a lookbehind
  branch whose length in characters varies (`(?<=a{1,3})`, and `(?<=(?:ab|é))` without `u` too; a top-level
  alternation of fixed branches is split, `(?<=ab|c)`), and `\w` or `\b` under `u`; in JavaScript a backreference to a group that may
  not have matched (it matches the empty string there), a capturing group a
  repetition may leave unset, a repetition whose empty match sets a group or may be tried before a longer match, and
  `\p{Lu}`, `\p{Ll}` or `\p{Lt}` under `/i`. PCRE takes one empty repetition and stops where JavaScript takes none:
  the two agree, and the pattern is written, where the empty repetition sets no group and comes after every longer
  one (`/(?:(a)|b?)?c/`, `/(a)(\1)*b/`, `/(?:x*?y|z?)*w/`). The rule reads each repetition on its own, so it also refuses
  some patterns where the two would agree only through what follows the repetition (`/(?:a|(?=b)|.)*\z/`), or through
  a body that only matches empty (`/^(){3,5}/`): a refusal, never a translation that matches otherwise. Whether a
  construct may match empty is read once per construct, and again only past a reference inside the group being read;
  past 100,000 such readings the transpiler throws `TranspileException` ("Capture emptiness analysis exceeded its work
  limit.") rather than walk a chain of references that doubles at each group.
- A possessive quantifier, an atomic group and `\R` are written in JavaScript, and in Python where `pythonVersion` is
  not 3.11 or later, without adding a group: plain where nothing that follows can take back what they matched
  (`/a++b/` is `/a+b/`), with a lookahead elsewhere (`/a++a/` is `/a+(?!a)a/`, `/a?+a/` is `/(?:a|(?!a))a/`,
  `/a{2,4}+a/` is `/(?:a{4}|a{2,3}(?!a))a/`, `/(?>a|ab)c/` is `/(?:a|(?!a)ab)c/`), each with a note. Where no such form
  exists they are refused, and the message gives the form that adds a group, `(?=(...))\1`: a repeat that gives back
  inside an atomic group (`/(?>a*ab)c/`), a repeated item that may match nothing (`/(?:a?)*+a/`), a count over a
  capturing group (`/(a){1,2}+a/`), an item that reads a group of its own (`/(?:(a)\1)++a/`), and, in a lookbehind,
  what the lookbehind may run past.
- What a target reads otherwise is written as PCRE reads it: `$` is `(?=\n?$)` in JavaScript, as it also matches before
  a newline that ends the subject, `$` under `/D` and `\z` are `$`, `\Z` is `(?=\n?$)`, and `^` and `$` under `/m` see
  `\n` alone end a line (`(?:^|(?<=\n)(?!$))` and `(?=\n|$)`); in Python `\z` is `\Z` and `\Z` is `(?=\n?\Z)`. The dot,
  which leaves out `\n` alone, is `[^\n]` in JavaScript. Under `u`, where PHP reads `\d`, `\w`, `\s` and `\b` in
  Unicode, JavaScript gets `\p{Nd}`, a class of the word characters and one of the spaces, and Python, without `u`,
  `re.ASCII`. Without `u`, JavaScript's `\s`, which also takes the Unicode spaces (`U+00A0`, `U+2028`, `U+FEFF`), is
  written `[\t-\r ]`, the six bytes PCRE reads as spaces, and `\S` is `[^\t-\r ]`.
- JavaScript targets may add `/u` when Unicode properties or code point escapes are used.
- Without `u`, PHP reads the pattern byte by byte where JavaScript and Python read it character by character: a
  multibyte character written whole outside a class, and not cut by a quantifier, stays that character (`/café/`
  passes through; in `/é+/` the `+` repeats the last byte only), and so does one spelled by its bytes (`/^\xEF\xBB\xBF/`
  is `/^\uFEFF/`). A class with bytes above `0x7F` in it is written where it takes the characters of a UTF-8 subject
  whole: `/[^@\x80-\xFF]/`, which takes none of these bytes, by the ASCII characters it takes, and one that takes them
  all in a repeat that goes to the end of a character with every character past ASCII, as
  `/^[a-z_\x80-\xff][\w\x80-\xff]*$/D`, which is `/^[_a-z\x80-\uFFFF][0-9A-Z_a-z\x80-\uFFFF]*$/` in JavaScript; a note says
  that the two agree on valid UTF-8. Where such a pattern may match nothing inside a character it does not take
  (`/[a-z]*(?:[\x80-\xFF]+x)?/` on `é`), the note says so of one search from the start of the subject alone:
  `preg_replace()` goes on by one byte after an empty match, and the target by one character, JavaScript by one UTF-16
  unit, which is half a character past U+FFFF. A property or a class
  with one in it is written there by the characters PCRE takes for it without `u`: `/[\x80-\xFF]+\p{Nd}/` is
  `/[\x80-\uFFFF]+[0-9]/`, `\p{Nd}` being ten digits to it. A class that may stop inside a character
  (`/[\x80-\xFF]/`, `/[\x80-\xFF]{2}/`) or takes some of these bytes (`/[\xC0-\xFF]/`), a lone byte above `0x7F`, which matches that byte alone
  in PCRE, and a multibyte character in a class (`/[é]/`), whose bytes PCRE reads as separate members, have no character
  equivalent in the targets and are refused: add `u`, after writing a raw byte of invalid UTF-8 as the character it
  stands for, since `u` refuses a pattern that is not valid UTF-8. The advice is checked against the engine: where the
  pattern holds something else `u` refuses (`/[é](?<=\C)/`), it says to rewrite that construct before adding `u`.
  Adding `u` changes what the pattern matches, characters instead of bytes (`/[é]/` matches `à` through its first byte,
  `/[é]/u` does not): confirm that matching characters is what the pattern means before taking the advice.
  A set takes one byte in PCRE, one UTF-16 code unit in JavaScript, one code point in Python and in `html_pattern`,
  matched under `v`. While the set stays in ASCII (`\d`, `\w`, `\s`, `[a-z]`, `[^\D]`) PCRE and the target agree on
  every subject. Once it reaches past ASCII they differ on a subject holding a character outside it: the dot, a negated
  class, `\D`, `\W` and `\S` take every byte above `0x7F` (`/^\S$/` fails `U+00A0`, two bytes, where `/^[^\t-\r ]$/`
  matches it in JavaScript; that JavaScript pattern fails `U+1F600`, two UTF-16 code units, and matches it under `v`),
  `\h` takes `0xA0` and `\v` `0x85` (they are written with the bytes PCRE takes, `[\x09\x20\xA0]` and
  `[\x0A-\x0D\x85]`, which a target reading the subject as Latin-1 takes too; under `u`, with the Unicode spaces), and
  a property reads a byte as a Latin-1 character where the target reads the
  character (`/^\p{L}$/` matches `0xC3`, the first byte of `é`, and not `é`). Such a pattern is not refused: most
  patterns hold a dot or a negated class, and on ASCII subjects the two agree. It is written, and
  `$result->warnings` names the first such set with its offset in the pattern:
  `Without the u flag "\S" at offset 1 takes one byte in PCRE and one character in this target, so the two differ on a
  subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. Add u.` A pattern
  has one warning of this kind, on the first of three as it is written: such a set, a `\B`, or a negative lookaround
  that PCRE may find between two bytes of a character. In `aé`, `/\B-?/` matches the empty string
  inside the `é`, where the target never stands, though JavaScript stands inside `😀`, two UTF-16 units to it.
  `/a\B/` or `/\B(?=(\d{3})+(?!\d))/`, which ask it beside a character
  of ASCII, get none. `/(?!^)/` and `/(?!é)/` match after the first byte of `é`, and at its end in the target.
  `/a(?!é)/`, asked beside a character of ASCII, `/(?!\B)-?/`, which never holds inside one, and `/(?!a)b?/`, which holds before it as well, get
  none. In `/(?!.b)-?/` the lookaround is named, and not the dot inside it. What is read is the first match PCRE finds
  from the start of a character. After a match of nothing, `preg_match_all()` and `preg_replace()` go on one byte
  further without `u`, whatever the pattern: `preg_replace('/(?!a)b?/', '-', 'é')` puts a `-` between the two bytes, as
  `/b?/` does, and no warning says so. `html_pattern` accepts a value or refuses it: a `\B` or a negative lookaround has
  its warning where that answer may differ, as in `/(?!^)(?!$)/`, which finds a match inside `é` alone, and none in
  `/(?!^)/`, which matches at the end of `é` too. The advice is the one a refusal gives, checked against the engine the
  same way and to be weighed the same way; where the target refuses the pattern under `u`, as Python does `\w`, the advice names that refusal
  instead: under `u` PHP also reads
  `\d`, `\w`, `\s`, `\b` and case in Unicode. Which bytes a set takes is asked for the release and the
  locale of the target, under the inline `(?xx)` in force, which Python carries: `[^\S]`, six ASCII bytes,
  gets no warning, and `[ ^a]`, which is `[^a]` under `(?xx)`, gets one there. Under `u` there is none, and a set the target refuses (`\H`, `\V`, `\N`, `\C`,
  `\X`) is refused as before.
- PCRE2 starts a match only at the character a lookahead asserts, where no item of the pattern says which one it starts
  with, and looks past it for the character the pattern requires: `/(?=a)b?A/i` finds nothing in `a`, where
  JavaScript and Python find it. Such a pattern is written, and `$result->warnings` names the lookahead: `PCRE2 starts
  a match only at the character "(?=a)" at offset 0 asserts, and looks past it for the "A" the pattern requires, and
  this target does neither: it finds a match PCRE2 may miss, one where a single character is both. PCRE2 finds it too
  in a pattern that opens with "(*NO_START_OPT)".` The verb is for the pattern PHP runs: a pattern that opens with it
  is refused. Which match is missed depends on the release, and the warning follows the target (`pcre_version`):
  `/(?=a)b?a/`, where the two are written alike, finds nothing in `a` before 10.45 alone, `/a?(?=a)[Aa]/` from 10.34 to
  10.42 alone, and `/(?=(?=\w)a)b?[Aa]/` from 10.43 on. Another warning names a lookahead PCRE2 takes the wrong character
  of: the second alternative of a group repeated no time, the case the first alternative takes where the next takes both,
  from 10.34, or up to 10.33 the first byte of a letter past ASCII in the case written. `/(?=(?:x|y){0})a?/` and
  `/(?=A|[Aa])\w/` find nothing in `a`, nor `/(?=ÿ)./iu` in `Ÿ`. A third names a class of the two cases of a letter
  repeated twice or more, which PCRE2 10.34 to 10.39 looks for in the case written first, whatever the dialect:
  `/[Aa]{2}/` finds nothing in `aa` there, and `/(?:[Aa]){2}/` finds it. A pattern where no such match exists gets
  none: `/(?=a)b?\w/i`, which requires no one character, `/(?=a)b?Ab/i`, whose match goes on past it, and
  `/(?=a)a?+A/i`, whose possessive repeat keeps the letter. A lookahead that can never hold beside what follows it is
  not seen as such: `/(?=ab)b?A$/i`, which matches nothing, has the warning. Neither is a pattern whose sets hold too
  many ranges of characters together, as 200 classes that take `\w` under `u` do: the warning then ends with `Whether
  the pattern has such a match was not read`.
- From PCRE2 10.43 a lookbehind may read several lengths, and the JIT, which PHP runs a pattern with unless `pcre.jit`
  is off, then reads it as if the subject ended where the lookbehind is asked. What looks at the text after it answers
  otherwise there: `/(?<=\w{1,3}\b)b/` finds `b` in `ab`, and `/(?<=[a-z]{1,3}(?=[A-Z]))[A-Z]/` finds nothing in `abC`,
  where the interpreter of PCRE2 and JavaScript say the opposite. Such a pattern is written, and `$result->warnings`
  names the lookbehind and the first item it is so for, a lookahead, `$`, `\z`, `\Z`, `\b`, `\B`, or `^` under `m`: `In
  the lookbehind "(?<=\w{1,3}\b)" at offset 0 the JIT of PCRE2 10.43 and later reads "\b" at offset 11 as if the subject
  ended with the text behind, and this target reads on: the two may differ. PCRE2 reads on too in a pattern that opens
  with "(*NO_JIT)".` The three agree on `/(?<=\w{1,3})\bb/`, which asks it outside. A lookbehind whose alternatives have
  one length each is read whole, `/(?<=a(?=b)|bb(?=c))b/`, and so is an item that reads no further than the lookbehind,
  `/(?<=a{1,2}(?=a)a)b/`: neither gets a warning. Whether what follows the lookbehind leaves room for the difference is
  not read: `/(?<=\w{1,3}\b)-/`, where there is none, has the warning.
- PCRE2 makes a character repeated before an atomic group, or a possessive repeat of a group, that may match nothing
  possessive, as if the group could not be skipped: `/a+(?:b)?+a/` finds nothing in `aa`, where JavaScript finds it
  with `a+(?:b)?a` and Python, from 3.11.5, with `a+(?:b)?+a`. Such a pattern is written, and `$result->warnings`
  names the first such repeat and the group PCRE2 reads it against, once per pattern: `PCRE2 makes "a+" at offset 0
  possessive before "(?:b)?+" at offset 2, as if that group could not be skipped, and this target does not: the two
  differ on a subject where the repeat must give back to what follows the group.` PCRE2 reads the repeat against what
  stands after it, no further than the first character that must be there, and leaves a lazy repeat as written:
  `/a+x(?:b)?+a/` and `/a+?(?:b)?+a/` get no warning, and under `U` the repeat written lazy is the one named. Nor
  does a repeat with nothing to give back, where nothing that may follow it, up to the end of the pattern or of an
  atomic group around it, starts with a character it takes: `/a+(?:b)?+c/`, `/a+(?:b)?+$/` and `/a+(?:b)?+/` get no
  warning, `/a+(?:b)?+A/i` and `/a+(?:b)?+c?a/` get one, and so does a repeat followed by a lookaround, a
  backreference or an assertion other than `$`, `\Z` and `\z`, which are not read that closely. PCRE2 also makes a dot
  or `\N` repeated before `\R` possessive, and `\R` repeated before a dot, `\N` or, without `u`, `\s`, though both take
  `"\r"`: `/^.*\R/` finds nothing in `"a\r"`, where every target finds it. The warning gives the spelling PCRE2 runs as
  written, `(?:.)*`; under `s` the dot is left as written, and there is none.
- PCRE2 also makes a repeat possessive before a Unicode property it holds apart from it though the two share a
  character: `/^\w+\p{Pc}$/u` finds nothing in `a_`, where JavaScript, `html_pattern`, Go and Rust find it. Such a
  pattern is written, and the first such repeat and the item it is read against are named, once per pattern: `PCRE2 may
  make "\w+" at offset 1 possessive before "\p{Pc}" at offset 4, as if the two shared no character, and this target does
  not: the two engines differ on a subject where the repeat must give such a character back.` A lazy repeat is named
  too, as PCRE2 makes it possessive as well. `/^(?:\w)+\p{Pc}$/u` and `/^\w+[\p{Pc}]$/u`, which PCRE2 reads as written,
  get no warning, nor does `/^\w+\p{M}$/u` for a target before PCRE2 10.43. The warning says "may", as the pattern is
  read a little wider than PCRE2 reads it: `/^\p{Hebrew}+\p{Thai}$/u` gets one, though no character is in both scripts.
- PCRE2 reads the second alternative of a group repeated no time, or the second branch of such a condition, as the
  item the pattern opens with: `/(?:x|.*){0}a/` finds nothing in `ba` and `/(?:x|(?=a)){0}\w/` nothing in `"\tb"`,
  where JavaScript and Python skip the group and find a match. A pattern where a group repeated no time holds, in an
  alternative after its first, a repeat from zero without bound, an anchor, an assertion or a positive lookahead is
  refused for every dialect, at the offset of that group: `A group repeated no time that holds, in an alternative after its first,
  a repeat from zero without bound, an anchor, an assertion or a positive lookahead cannot be carried into this target: PCRE2
  reads that alternative as the item the pattern opens with, "/(?:x|.*){0}a/" finding nothing in "ba", where the
  target finds "a".` `/(?:x|.+){0}a/` and `/(?:.*|x){0}a/` are written as before.
- A script property takes the name JavaScript reads: PCRE2 reads `\p{Han}` as the script's extensions, so it is
  `\p{Script_Extensions=Han}`, and `\p{sc:Han}` is `\p{Script=Han}`; a Bidi_Class (`\p{bc:L}`) is refused. For a
  target before PCRE2 10.40 (PHP 8.1), which reads `\p{Han}` as the script alone, it is `\p{Script=Han}`.
- `/x` is dropped after comments/whitespace are normalized; `/m` and `/D` are dropped once `^` and `$` are written
  for them, each with a note.
- `/S` is dropped with a note in the JavaScript, `html_pattern` and Python targets: PHP has ignored it since 7.3.
- `/U` and `(?U)` are carried by swapping greedy and lazy in the quantifiers they govern (`/<.+>/U` is `/<[^\n]+?>/`);
  a possessive quantifier is left alone. JavaScript also takes `(?s)`, `(?m)` and `(?x)`, written out, and
  `(?i)` where it changes nothing; Python takes `(?i)` too, each atom it governs written `(?i:…)` or `(?-i:…)`.
- `TranspileOptions` lets you disable JS lookbehind support (`allowLookbehind: false`): `^` under `/m` and `\b` or
  `\B` under `u`, which are written with a lookbehind, are then refused.
- `TranspileOptions(pythonVersion: '3.11')` names the oldest Python the pattern runs on (`'3.11'` or `'3.11.4'`; a
  string of another shape throws `InvalidRegexOptionException`). Python's `re` takes atomic groups and possessive
  quantifiers from 3.11: from that version `(?>…)`, `*+`, `++`, `?+` and `{n,m}+` are written; before it, or with the
  default `null`, another form that matches the same is written, `/a++a/` as `a+(?!a)a`, and where there is none they
  are refused. A possessive quantifier is the atomic group around the greedy repetition to PCRE,
  and is written so where Python's own goes wrong: before 3.11.5, where a possessive repetition inside another runs
  past its end (`/a++/` is `(?>a+)` for `'3.11'`, `a++` for `'3.11.5'`), over a group that captures, which Python 3.11
  to 3.12.7 and 3.13.0 lose the capture of (`/(a|b)++/` is `(?>(a|b)+)`), and over two copies of a group or more, where
  no Python goes back into the first copy (`/(?:a|ab){2}+/` is `(?>(?:a|ab){2})`).
- `TranspileOptions(rustRegexVersion: '1.10')` names the oldest release of Rust's `regex` crate the pattern runs on
  (`'1.10'` or `'1.13.2'`, from 1.9 on; a string of another shape, a release before 1.9 and another major throw
  `InvalidRegexOptionException`). The default `null` is 1.9, and a release above the newest one known, 1.13.2, reads
  as it. The other dialects ignore it. From 1.10 the start and the end of a word are written, before it they are
  refused; from 1.11 the scripts Unicode 16 added are written; from 1.13.1 the result no longer carries the note on
  a match that may start too late (`(baa|a+)` finds `aa` in `xbaax` there, where PCRE finds `baa`; no spelling
  avoids it, and the note gives the remedy, `cargo update -p regex-automata`); from 1.13.2 nothing is written
  around. Before 1.13.2 the crate reads an item every alternative starts with once for all of them, which changes
  the match found when that item can match in more than one way (`ab*b|ab*c` finds `abbc` in `abbc`, where PCRE
  finds `abb`): the first such item is written another way that matches the same, `/ab*b|ab*c/` as
  `a(?:b+)?b|ab*c`, with a note in `$result->notes` that names the item, its offset and what it was written as.
  `X*` is `(?:X+)?`, `X+` is `XX*`, `X?` is `(?:X|)`, `X{0,m}` is `(?:X{1,m})?`, `X{n,}` is `X{n}X*`, `X{n,m}` is
  `X{n}X{0,m-n}`, each lazy alike, and a group of alternatives has its last one written twice. `X+`, `X{n,}` and
  `X{n,m}` write the item twice, and no other spelling does without the copy: a large item may then pass the size
  the crate compiles by default, which `RegexBuilder::size_limit()` raises. Two items are the same where the crate
  reads them the same: `[ab]` and `[ba]`, `a` and `[a]`, an item and the group around it, but never two capturing
  groups. A character and a class are told apart by what they hold, not by how they are written: a class of one
  character, and a character under `(?i)` that has no other case, are that character. Alternatives of one
  character or one class each are one class to the crate where it reads them all as characters, or all as classes;
  where one of them may be either, there or among those another alternative starts with, they get an alternative
  that never matches in place of their last one again, `A|B|[^\x00-\x{10FFFF}]{2}`: a negated class that may leave
  a single character, and a character past ASCII under `(?i)` that may have another case for the crate and none
  for the running PCRE2, or the reverse. Each reads its own Unicode, 16 from regex 1.11 and from PCRE2 10.45: such
  a character is any one that has another case and, before PCRE2 10.45, any one at all, so the same pattern may be
  written otherwise there, and matches the same. What a property holds is the crate's Unicode to tell as well, a
  script and its extensions being one set in one version and two in the next: `\p{…}`, and a class that holds
  one, is the same as an item written alike and is taken for any character or class written otherwise, whatever
  the running PCRE2 reads for both (`/\p{sc:Thai}x*x|\p{scx:Thai}x*y/u` is written
  `\p{sc=Thai}(?:x+)?x|\p{scx=Thai}x*y`). With the characters around it, one that may be either is one run or
  several items, and a class under `(?i)` that holds one is the same as another class for some tables only; the
  crate takes out what alternatives start with when each is several items, as far as they start alike.
  Alternatives for which that depends on the crate get the one that never matches as well, where another item is
  compared with them or other alternatives take theirs up, and more than one item may be written another way,
  each with its note. The release to name is the one `Cargo.lock` holds
  (`cargo tree -i regex`), with `regex-syntax` and `regex-automata` as Cargo locked them on its day;
  `cargo update -p regex -p regex-syntax -p regex-automata` moves the three to the newest `Cargo.toml` allows, and
  the release to name is the one the lock then holds.
- Available targets: `javascript` (alias: `js`), `html_pattern` (alias: `html`), `python` (alias: `py`), `go`
  (alias: `golang`) and `rust` (alias: `rs`).
- `html_pattern` gives the value of an HTML `pattern` attribute, which the browser matches whole under the `v` flag
  (`new RegExp("^(?:" + value + ")$", "v")`): an unanchored side is padded with `[\s\S]*`, so the attribute accepts
  what `preg_match()` finds, `\A`, `\z` and `\Z` become `^` and `$`, and classes escape what the `v` flag reserves.
  No flag can be passed: `/i`, `(?i)` and `(?i:…)` are spelled out, each atom written with the characters
  PCRE2 takes for it caselessly in the release the pattern is read for
  (`/^ab$/i` is `^[aA][bB]$`, `[a-z]` under `/iu` is `[a-zA-Z\u017F\u212A]`), and a
  backreference under `/i` is refused; `/s`, `/m` and `/D` change nothing in a field value, which holds no line
  break. `$result->flags` is `v`, `$result->literal` the attribute value, `$result->constructor` the browser's RegExp.

---

### literals(string $regex): LiteralExtractionResult

Extracts fixed literals and prefix/suffix data for fast prefilters or indexing. The literal set describes the text a
match consumes: every match starts with one of `literalSet->prefixes` and ends with one of `literalSet->suffixes`, and
an empty list says nothing about that end. Lookarounds add nothing, `(*ACCEPT)` drops the suffixes, and a set too large
to keep is dropped rather than cut.

A pattern the engine refuses throws, as `info()` does. `patterns` are those literals quoted for a `/` delimiter, never anchored: a subject the pattern matches holds one of
them, wherever the match sits in it, so they can reject a subject before `preg_match()` runs, never accept one. An
empty literal, held by every subject, is left out, and a pattern with no other literal is `low` confidence.

```php
use PHPRegex\Toolkit\Regex;

$result = Regex::create()->literals('/user-\d{4}/');

echo json_encode($result->literals), PHP_EOL;             // ["user-"]
echo $result->patterns[0], PHP_EOL;                       // user\-
echo $result->literalSet->getLongestPrefix(), PHP_EOL;    // user-
echo json_encode($result->literalSet->suffixes), PHP_EOL; // [] (the digits vary)
echo $result->confidence->value, PHP_EOL;                 // medium (LiteralConfidence::Medium)
```
{: data-run="library" }

---

### patternsIn(string $source): list<string>

Reads the regex patterns a PHP source hands to the functions the library reads: the `preg_*` functions, `RegexIterator`, `filter_var()` with `FILTER_VALIDATE_REGEXP`, and the wrapper libraries the lint's default presets cover ([extraction coverage](extraction-coverage.md)). It is the reading `regex lint` makes of a file, on a source held in a string: each pattern comes with its delimiters and modifiers, in the order the source writes them, and duplicates stay. The helpers a `regex.json` declares are not read here.

A snippet may omit its opening tag: a source that opens PHP nowhere is read with `<?php` assumed, so `preg_replace('/a-b+/', '-', $s);` on its own gives `['/a-b+/']`. That is the only leniency. Only a pattern handed to a call is read, so a bare literal (`'/^a-b+/'` on a line of its own), a string PHP interpolates (`"/a{$v}b/"`) and an attribute whose alias is not imported (`#[Assert\Regex('/x/')]` without `use Symfony\Component\Validator\Constraints as Assert;`) give an empty list, as they do `regex lint`. A pattern handed over through a variable follows the rule of the lint: inside a function every call reads it, while at the top level of a file only the call that follows its assignment at once does, and another call between the two leaves the variable unread. The patterns come as written, valid or not: nothing is compiled, and a source that is not valid PHP raises nothing. A source `memory_limit` cannot afford — too large, or too dense for the tokens the engine builds of it — gives an empty list too, as does one whose brackets nest more than a thousand deep, never an error.

```php
use PHPRegex\Toolkit\Regex;

$source = <<<'PHP'
<?php
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $slug = preg_replace('#[^a-z0-9]+#i', '-', $title);
}
PHP;

$patterns = Regex::create()->patternsIn($source);

echo count($patterns), PHP_EOL;  // 2
echo $patterns[0], PHP_EOL;      // /^\d{4}-\d{2}-\d{2}$/
echo $patterns[1], PHP_EOL;      // #[^a-z0-9]+#i
```
{: data-run="library" }

A project that installs `php-regex/regex-linter` alone gets the same reading from `PHPRegex\Linter\Extraction\SourcePatterns::read()`: the same source, the same list.

---

### generate(string $regex, int $minLength = 0, ?int $maxLength = null): string

Generates a sample string that matches the pattern. Useful for testing or documentation.

Each sample is checked by PCRE2's interpreter, on the running PHP, and
generation is retried until one matches: lookaheads, lookbehinds and assertions
such as `\b` are held where they stand. When none matches,
`SampleGenerationException` is thrown (error code `regex.generate.noMatch`): the
pattern matches nothing, as `a(*FAIL)` or `a^b`, or its constraints are too
tangled to guess. A sample the engine gives up on, past `pcre.backtrack_limit`
or `pcre.recursion_limit` or on an error it meets matching, is no answer either,
and another is tried, up to eight such samples; when none is found, the
exception's message says how many samples the engine gave up on and the error it
gave, as `Backtrack limit exhausted`. A pattern the running PHP cannot compile
gets no sample, as nothing would check it: `SampleGenerationException` is thrown
with the error code `regex.pcre.runtime`. A pattern the target reads otherwise
than the running PCRE2 gets none either, as `/a{,3}/` for PHP 8.1 on PHP 8.4:
`{,3}` is a repeat from PCRE2 10.43, and text before. The sample is drawn and
checked as the running PCRE2 spells the target's properties: for PHP 8.1,
`\p{Hiragana}` is the script alone, and running on PHP 8.1 for PHP 8.4,
`\p{sc=Grek}` is read as `\p{Greek}`. The running PCRE2 must match it with the
pattern as you wrote it too: `/^(?!\p{Hiragana})\x{30FC}$/u` matches `ー` on PHP
8.1 and nothing from PHP 8.2, so on PHP 8.4 it has no sample for PHP 8.1. A
property the running PCRE2 has no name for, as the target reads it (a bare
script name, which means its script extensions from PHP 8.2, on PHP 8.1;
`\p{Sunuwar}` before PCRE2 10.45), gives no sample: `SampleGenerationException`
is thrown. The characters of a property are those of the running PCRE2, whose
Unicode tables a later release may have changed: `/^\p{Greek}$/u` for PHP 8.4
(PCRE2 10.44), run on PCRE2 10.50, may give `·` (U+00B7), which 10.44 does not
count as Greek. A pattern that does not parse throws the parser's exception
(`SyntaxErrorException` for `/(/`); one that parses but is invalid, as
`/(?1)a/`, throws `SampleGenerationException`. So does a pattern whose repeats
add nothing to the sample more than 1,048,576 times over the draws of one call,
as a reference to a group that captured nothing in `/()(?:\1{65535}){100}/`;
repeats that add text are not counted.

`$minLength` and `$maxLength` bound what the sample holds, counted as the
pattern counts it: in characters under the `u` flag, in bytes otherwise. The
length is the sample's, the subject the engine is given: the match, and the
text an assertion reads around it, so `/a(?=b)/` asked for two characters
gives `ab`. The pattern decides what its matches hold: no other text is added
to reach a length none of them has, and such a length throws
`SampleGenerationException`, whose message names the lengths the matches
hold. It names them as far as they are known: `3 bytes` where every match
holds three, `2 to 6 bytes` or `3 bytes or more` for bounds no match lies
outside, a reference counted as the group it repeats; and it says so when
the pattern reads text around its match, which a sample holds too. A
recursion is drawn as deep as the length asked for. A length only a
backreference reaches, or the text that follows an `(*ACCEPT)`, is not found:
`/^(.+)\1+$/` asked for seven characters throws, in a message that says no
sample of that length was drawn.

The check is the interpreter's, never the JIT's: the JIT, which
`preg_match()` runs by default (`pcre.jit=1`), is not given a drawn subject,
since it [crashes PHP on some of them](../concepts/pcre.md#a-known-jit-crash).

#### Where the JIT answers otherwise

These are the differences known to reach a string the generators give:

- a long sample of a group that is repeated exhausts the stack of the JIT:
  `preg_match()` returns `false`, with "JIT stack limit exhausted", for the
  8,000 characters `generate('/^(a|b)+$/', 8000, 8000)` gives;
- where a branch calls a group that starts with an unbounded repeat, the JIT
  may refuse what another branch matches with that group: `/(?1)c|(a+b)/`
  matches `ab` under the interpreter alone, as `/(a*b)(?1)|(?1)/` does `b`;
- in the releases PHP 8.1 to 8.4 bundle, the JIT may match where a repeat
  opens a branch of an atomic group, or stands before a verb:
  `/(?>a*|)a/` matches `aa` under the JIT alone with PCRE2 10.42, and
  `/(?:a+b|(*PRUNE)a){2}/` matches `aaab` with 10.44, neither with 10.50;
- beside a lookaround, the JIT may read a `(*THEN)` otherwise:
  `/((*COMMIT)(?=)(*THEN))$/` matches `_` under the JIT alone, and
  `/(?!(?=(*THEN)b)|)/` the empty string;
- `preg_match()` runs the JIT with no regard for `(*NOTEMPTY)` and
  `(*NOTEMPTY_ATSTART)`: `/(*NOTEMPTY)a*/` matches `b` under it, by an empty
  match, and the generators give `b` as a near miss;
- a sample of a recursion that may match nothing, as the empty string for
  `/^(?R)??a*$/`, is matched by `preg_match()` given `$matches`, and from
  PCRE2 10.44, which PHP 8.4 bundles, the call given none returns `false`
  with "Internal error", or with "Backtrack limit exhausted" where the
  pattern holds a `\K` in a negative lookahead beside a call as `(?1)`.

They read a skip otherwise too, and the verbs beside it, and that is settled
before a string is given:

- at a `(*SKIP:NAME)` whose mark was not met, the JIT goes on as if the skip
  were not there. The interpreter starts the attempt again without it, and
  fails where the pattern is anchored: `/^(?:a(*SKIP:n)b|ac)/` matches `ac`
  under the JIT alone, and `/(?:a(*:m)a(*SKIP:m)(*SKIP:n)b|aad)/` matches
  `aad` under the interpreter alone;
- under the `A` modifier, the JIT goes on from where a skip moves the search,
  and `/a(*SKIP)b|c/A` matches `ac` under it alone;
- the two do not try the same starts, and one may meet a `(*SKIP)` or a
  `(*COMMIT)` of a lookahead that the other does not: `/(?=(*COMMIT)a)(?:a)|c/`
  matches `ba` under the JIT alone;
- a verb met in a group that calls itself, past a call that ended, ends
  another call for each: `/^(b(?:(?1)(*SKIP)(?1)|b))/` matches `bbbb` under
  the JIT alone.

The interpreter is so also asked for the pattern as the JIT reads its verbs:
both match a sample, and both refuse a near miss. Where the interpreter
alone cannot tell, a string the JIT may answer otherwise is not given,
whether it does or not. The message says how many there were where no other
string was found. A pattern that opens with `(*NO_JIT)` is asked once: the
JIT does not run it.

From PCRE2 10.43 a lookbehind takes several lengths, and the JIT matches such
a one as if the subject ended where it stands, where the interpreter reads
on: `/(?<=a{1,2}+)a/` matches `aa` under the JIT alone, and `/(?<!b?+)b/`
matches `b` under the interpreter alone. Where the JIT runs (`pcre.jit=1`,
and no `(*NO_JIT)` that opens the pattern), the interpreter is asked, at each
place of a string, for the lookbehind as the JIT reads it there: a string both
answer alike is given, and neither of those two is. The place does not settle
what the JIT makes of a lookbehind of several lengths that holds a verb other
than `(*FAIL)`, that shares a captured group with the rest of the pattern, as
`/(a|b)(?<=\1{1,2}+)c/`, or, up to PCRE2 10.47, that is a non-atomic one: that
pattern gets no string, and `SampleGenerationException` says why before one is
drawn. The JIT of those releases may take a non-atomic lookbehind up again
wrongly, and matches `aa` with `/^a(?<*a?)$/`, which the interpreter and the JIT
of 10.48 refuse. A `(?<=...)` or `(?<!...)` that only takes characters and may
give them back, as `(?<=\1\w{0,3})`, is read alike by both, whatever it shares.
A string of thousands of characters may be refused as well, each of its places
being asked for.

The longest sample drawn holds 1,048,576 bytes, whatever the unit the
pattern counts in, so `$minLength` is 1,048,576 at most; `$maxLength` may be
any number: a most past that bound is the bound. A negative length, a most
below the fewest or a fewest past that bound throws
`SampleGenerationException` with the error code
`regex.generate.invalidLength`, before the pattern is read. Under `u`, a
fewest within the bound whose characters take more bytes than the longest
sample holds throws it with the same code once the pattern is read, where
the pattern tells: its samples hold the characters it writes and no other,
none of one byte, as `/^é+$/u` asked for 600,000 characters. Where a set, a
dot or a letter in either case may give a character of one byte, the sample
is refused as it is built, in a message that names the pattern and the
lengths asked for.

The search for a sample is bounded by what its draws held, not by a clock,
so a seed gives the same answer on every machine: thirty-two draws at most,
and fewer of long samples, the draws ending once the strings tried held
524,288 bytes, half of what the longest sample holds. The first two draws
are made whatever they hold, one for each way of sharing the length between
the parts of the pattern, and the two that follow where one gave a match of
another length, as the text an assertion reads around the match makes it:
those are asked the length with that text taken off. Where the engine gave
up on the first, past a limit of its own, the second is owed only if it
shares the length differently: `/(.*)(Debug|Info)(.*)/` has its sample of a
million bytes from the second, and `/^(a|b)+$/`, whose samples of a length
all have one shape, is refused after the first. The draws refused are given
again with text around them, and those strings end the search the same way,
past the first two draws': `/^[a-z]++c/` asked for 20,000 bytes or more tries 45
strings, where every draw was given nine times again. The message then says how
many strings were tried, and how many bytes they held. Where every draw was refused before
the bytes ended them, thirty-two more are made wider, a set giving any of the
printable characters it holds: `[^a]` gives `b` first, which `/^[^a]\B$/`
refuses at every draw. A seed gives the samples it gave before, and the
failure, where those draws fail too, is that of the first ones.

Each string past the first two draws, and each draw given with text around
it, is also given a number of steps. Where the sample starts, it may take
as many as would read 134,217,728 bytes, each step reading the whole
string, and one string of each sample may take more, under your limits;
refused there, it is searched at every start, each under a share of
1,048,576 backtracking steps. A pattern whose search may end before that
start, failing past `(*COMMIT)`, moving past it after `(*SKIP)`, or tried
at the first start alone under the `A` modifier, is searched at every
start, as `preg_match()` searches it. A string it needs more on is one it
gave up on, and is not given again with text around it. A sample that ends at
a word boundary is checked without the character the boundary reads too, in
the same way.

The backtrack limit counts the steps of each start alone, not the bytes a
step reads. Three costs are so counted apart, whatever length is asked:

- the starts of a long run each read the rest of it in a step or two. The
  bytes the starts past the first may read are added over the strings
  tried for one sample, and past 1,073,741,824 a string is checked where
  the sample starts alone; the refusal then says for how many.
  `/a++c(*F)/` asked for 100,000 bytes or more is refused in a second,
  where it took 107. The first two draws are counted with the others, so a
  long sample that matches from a later start alone is refused:
  `/(?:a++a|(?<=a)a{40000})/` matches 40,001 `a` from the second, and has
  no sample of that length;
- where every step reads a long run again, the starts read the cube of its
  length. Once the first start of one of the first two draws refused it,
  the others are given four steps, then four times more where they need
  them, and the bytes those steps may read are added: the starts of one
  draw may read half of what is left of 1,073,741,824 for the sample. Past
  them, two starts are tried under your limits, the first of those left
  and the one the match was drawn at, and the draw is refused where both
  refuse it. `/a+[a-z]*+xz/` is refused in 0.2 s on 2,000 `a` and `xz`,
  where it took 0.9, and in 0.4 s on 6,000, where it took 20. The bytes of
  the pattern are added too for each start asked alone, as the engine is
  given it again: a comment of 60,000 bytes in that pattern adds half a
  second. A string that matches from another start alone, one that needs
  more steps than that, is refused too;
- the interpreter starts an attempt again at each `(*SKIP:NAME)` whose mark
  it does not find: `/(?:\w|\w){10}(*SKIP:n)c(*F)/` is refused in 0.2 s,
  where it took 20, and with twelve choices or more in little more than a
  second. Choices that take no character are the longest to refuse:
  `/(?:|(?=)){13}(*SKIP:n)(*F)/` takes 7 s, and more choices add nothing. The
  cases of `TestCaseGenerator` are checked under the same steps, and a string
  that needs more is no case.

What no count bounds is one start under your limits: each check of the first
two draws has three at most, as each of the two that may follow them. A draw
is checked once, once more without the character a word boundary reads past
it, and again as the JIT reads its skips, where it reads them otherwise. A long
sample takes the engine several steps for each byte, and a number of steps
does not tell it from a refusal.
One start is nearly always milliseconds. Where every step reads a long run
again, it reads the square of its length: `/a+[a-z]*+xz/` is refused in 7 s
on 100,000 `a` and `xz`, and in 12 on twice as many. A lower
`pcre.backtrack_limit` shortens it only where one start takes that many
steps. Two checks of those draws run whole, as `preg_match()` runs them: a
pattern that holds `\G` or `(*NOTEMPTY_ATSTART)`, which read where the search
begins, and a sample that matches from a later start, which costs the starts
before it.

Repeats drawn inside repeats multiply their turns, so a draw counts them:
past 65,536 turns, a repeat whose count is drawn takes its fewest, and one
whose count the pattern sets takes that count. Sixteen `+` nested give a
sample of some 40,000 bytes, where a draw went on for seconds before it
passed the longest sample.

```php
use PHPRegex\Toolkit\Regex;

$regex = Regex::create();

$sample = $regex->generate('/[A-Z][a-z]{3,5}\d{2}/');
echo $sample, PHP_EOL; // e.g. Word12

$code = $regex->generate('/^\w+$/', minLength: 12, maxLength: 12);
echo strlen($code), PHP_EOL; // 12
```
{: data-run="library" }

---

### generateDistinct(string $regex, int $count, int $minLength = 0, ?int $maxLength = null): list<string>

Generates `$count` samples, no two alike, in the order they were drawn. Each
one is checked as `generate()` checks its own and holds the length asked for.
A count of 0 gives an empty list; a negative count is the caller's mistake,
and throws `SampleGenerationException` with the error code
`regex.generate.invalidCount`.

The first sample is the one `generate()` draws, and the others go on from it. A
list that stalls draws wider: once eight draws in a row bring nothing new, or
fewer that held 65,536 bytes, a class gives any of the printable characters it
holds, a letter either case under `i`, and an alternation each of its branches
as often as the others; a lookbehind that asks for nothing where the sample
starts is given its text one time in two, so that `/(?<=[ab]?)c/` gives `ac`,
`bc` and `c`. Where it stalls again, one draw in two is made near a length, each
of those the pattern allows as often as the others: the 101 samples of `a?`
written a hundred times are found, where parts drawn each on its own give the
same few lengths. Those lengths go 1,024 characters past the fewest at first,
and twice as far each time eight of these draws in a row bring nothing new:
forty samples of `/^a*$/` of at most a million hold some 1,000 each at most.
None is drawn so once the samples found hold 4,194,304 bytes in all. How many
are asked for changes none of the samples: a shorter list is the start of a
longer one.

Where fewer different samples were found than asked for, it throws
`SampleGenerationException` with the error code `regex.generate.tooFew`,
whose message says how many were found: what the search found, not what the
pattern has. The search ends once 8,192 draws in a row bring no new sample,
and after thirty-two draws for each sample asked for: it ends whatever the
count. Long samples end it sooner, once the draws in a row that brought
nothing new held 524,288 bytes: `generateDistinct('/^a+$/', 10, 50000, 50000)`
says after eleven such draws that it found one sample, and the message
counts them and their bytes. Where the samples found hold more than that,
those draws may hold as many bytes as they do, and eight times as many once
a draw had something to choose, a character among those of a set or a branch
among those of an alternation: the last sample a pattern has is met after
many met before, and the ten samples of 100,001 bytes of
`/^\d(?:c{50000}){2}$/` are found, where a rare seed may still end a list
short of the last. A search for nothing new so costs no more than eight
times what was found did. A draw reads the pattern, so a long one ends the
search after fewer draws than 8,192, once those that brought nothing new read
524,288 bytes of it: after twenty-four of them at least, and after 1,024 at
least, and eight times the samples found, where a draw had something to choose.
It may so end short of a string the pattern gives seldom, once in hundreds of
draws. The message then counts the draws and the bytes of the pattern.

```php
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Toolkit\Regex;

$regex = Regex::create();

$plates = $regex->generateDistinct('/^[A-Z]{3}-\d{4}$/', 5);
echo count(array_unique($plates)), PHP_EOL; // 5

try {
    $regex->generateDistinct('/^(?:a|b|c)$/', 5);
} catch (SampleGenerationException $e) {
    echo $e->getMessage(), PHP_EOL; // Only 3 different samples matching /^(?:a|b|c)$/ were found, 5 were asked for.
}
```
{: data-run="library" }

---

### generateNearMiss(string $regex, int $minLength = 0, ?int $maxLength = null): string

Generates a near miss: a string the pattern refuses, one edit away from a
string it matches — a character removed, added or changed, or two neighbours
swapped. It is the negative case a test of a rule needs: close enough to a
match that a rule written too loosely would take it. PCRE2's interpreter
checks both, as it checks a sample: it refuses the near miss, and matches the
string one edit away. The
lengths bound the near miss itself, counted as `generate()` counts them.

The string one edit away is a sample of the pattern: one drawn for the near
miss, then the shortest and the longest the pattern has, since `/^.{0,5}$/s`
refuses six characters alone. The edits most likely to be refused are tried
first: a character outside a class, a character type or a property of the
pattern, then a letter, a digit, a space or a punctuation mark that neither
the sample nor the pattern holds, put at a place drawn, then at the start,
the middle and the end; a removal at each end; the characters the pattern
writes; and last what does not print, a line break, the control characters
and, without `u`, a high byte. A rule on what a text may hold, as
`/^[^\x00]*$/`, so has the character it refuses as its near miss.

The word a rule forbids comes before those edits, since it is what the rule
is tested with. Where a negative lookahead writes a word of two characters or
more, as `/^(?!.*admin)\w+$/` or `/^(?!root$)[a-z]{4}$/`, the word is put at
the start of the sample, and that string is the near miss when the engine
refuses it and matches the same string with the last character of the word
changed or removed, as it checks every near miss: a string as `admin_a` for
the first, which the engine refuses where it matches `admix_a`, and `root` for
the second, refused where `rood` is matched. When it does not, the search
goes on with the edits of one character. A word
the pattern writes elsewhere is put in a sample the same way once no edit of
one character was refused.

An edit is of one character as the pattern reads its subject. Under the `u`
flag a near miss is UTF-8. Without it the pattern reads bytes and an edit is
of one byte: a near miss of `/^café$/` may hold half of `é`, a string that
is not UTF-8.

No other string is given in place of a near miss. `SampleGenerationException`
is thrown with the error code `regex.generate.noNearMiss` when none was
found: the pattern matched every string that was tried, as `/.*/s` matches
them all, no string one edit away from a sample holds the length asked for,
as ten characters for `/^abc$/`, or the engine gave up checking the strings
tried, sixteen of which end the search. The message says which. Long strings
end the search sooner: the samples edited for one near miss hold 524,288
bytes in all, beside the shortest and the longest the pattern has and one of
the length asked for, where a character is changed, and the edits given to
the engine 67,108,864, after which the message says how many strings were
tried. A pattern the running PHP does not compile has no near miss either, as
it has no sample.

An edit is searched where it starts, under your limits, then at its other
starts. The engine does not count the characters one step reads, as
those of `a{100}`, and a search that reads the string again from each
start costs the square of its length: the bytes the other starts may
read, the most a match reads for each start the engine tries, are
counted, 1,073,741,824 for one near miss, and an edit past them is given
up on. The message says the search of the other starts of that many
strings would read more than 1,073,741,824 bytes, and names the engine's
own limit only for the strings the engine gave up on; the two count
together toward the sixteen that end the search. Where no length is
asked, the other starts are searched, as a sample past its first two
draws is, under a share of 1,048,576 backtracking steps. A pattern `^` or
`\A` anchors has no other start:
`/^(?:a{1000}){1000}$/` has its near miss of a million bytes, where
`/(?:a{1000}){1000}/`, whose edits took minutes, is refused in under a
second.

```php
use PHPRegex\Toolkit\Regex;

$nearMiss = Regex::create()->generateNearMiss('/^[A-Z]{3}-\d{4}$/');
echo $nearMiss, PHP_EOL; // e.g. VEL-04A3
echo preg_match('/^[A-Z]{3}-\d{4}$/', $nearMiss), PHP_EOL; // 0
```
{: data-run="library" }

---

### generateNearMisses(string $regex, int $count, int $minLength = 0, ?int $maxLength = null): list<string>

Generates `$count` near misses, no two alike, in the order they were drawn:
the first is the one `generateNearMiss()` gives. It is to near misses what
`generateDistinct()` is to samples, with the same contract: a count of 0
gives an empty list, a negative one throws with
`regex.generate.invalidCount`, and where fewer different near misses were
found than asked for it throws with `regex.generate.tooFew`, whose message
says how many were found: what the search found, not what the pattern has,
a near miss being an edit of a sample that was drawn, at the places the
edits are made. The search ends whatever the count.

A list that stalls draws wider, as a list of samples does: once eight draws
in a row bring nothing new, or fewer that held 65,536 bytes, the near misses
found are passed over and every character is put in a sample, those that
print first, then the control characters and, without `u`, the high bytes;
under `u`, a few characters past ASCII. `/^a$/` so has its 255 near misses
of one byte found, and `/\d+/` more than the seven the first edits give. A
wider draw that finds no near miss the list does not hold ends it, and the
failure of that draw is the previous exception of the one thrown.

```php
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Toolkit\Regex;

$regex = Regex::create();

$wrong = $regex->generateNearMisses('/^[A-Z]{3}-\d{4}$/', 5);
echo count(array_unique($wrong)), PHP_EOL; // 5
echo array_sum(array_map(static fn (string $plate): int => (int) preg_match('/^[A-Z]{3}-\d{4}$/', $plate), $wrong)), PHP_EOL; // 0

try {
    $regex->generateNearMiss('/^abc$/', minLength: 10, maxLength: 10);
} catch (SampleGenerationException $e) {
    echo $e->errorCode->value, PHP_EOL; // regex.generate.noNearMiss
}
```
{: data-run="library" }

---

### explain(string $regex, string|ExplainFormat $format = ExplainFormat::Text): string

Generates a human-readable explanation of the pattern. The format is one of the `PHPRegex\Toolkit\ExplainFormat` cases — `Text` or `Html` — or the matching string (`'text'`, `'html'`); any other string throws
`InvalidRegexOptionException`.

The pattern is explained for the target of the instance (`php_version`, `pcre_version`, `locale`): `\w` under
`u` with the non-spacing marks and connector punctuation only for PCRE2 10.43 and later, `\w` and `\s` without
`u` with the letters and spaces of a locale other than C, and a `(?(VERSION>=10.5)` condition with the number as
that release reads it and whether it holds.

```php
use PHPRegex\Toolkit\ExplainFormat;
use PHPRegex\Toolkit\Regex;

// Plain text explanation (the default)
$text = Regex::create()->explain('/\d{3}-\d{4}/');
echo $text, PHP_EOL;
/*
Regex matches
  Character Type: A digit [0-9], exactly 3 times
  '-'
  Character Type: A digit [0-9], exactly 4 times
*/

// HTML explanation for docs/UIs
$html = Regex::create()->explain('/\d{3}-\d{4}/', ExplainFormat::Html);
echo $html, PHP_EOL;
/*
<div class="regex-explain">
<strong>Regex matches:</strong>
<ul><li><span title="Character Type: A digit [0-9], exactly 3 times">Character Type: <strong>\d</strong> (A digit [0-9])</span>, exactly 3 times</li>
<li><span title="&#039;-&#039;"><strong>&#039;-&#039;</strong></span></li>
<li><span title="Character Type: A digit [0-9], exactly 4 times">Character Type: <strong>\d</strong> (A digit [0-9])</span>, exactly 4 times</li></ul>
</div>
*/
```
{: data-run="library" }

---

### highlight(string $regex, string|HighlightFormat $format = HighlightFormat::Console, string|HighlightTheme $theme = HighlightTheme::Auto): string

Shows a pattern as it is written, delimiters and modifiers included: the
output without its markup is the pattern, but a control byte or a character
that hides, which is spelled as its escape (`\x01`, per byte without `u`, as a
code point with it). A tab and a newline stay as they are. An invalid pattern
is shown too, the token where it fails marked: `highlight()` throws only for a
format or a theme it does not know (`InvalidRegexOptionException`). It reads
the pattern with the lexer and refines what the parser reads (a group's name,
the letters of inline flags, a comment under `x`); it rewrites nothing.

The format is one of the `PHPRegex\Toolkit\HighlightFormat` cases, `Console` or
`Html`, or the matching string (`'console'`, `'html'`). The structure is
coloured, the literal text keeps the colour of the text around it.

```php
use PHPRegex\Toolkit\HighlightFormat;
use PHPRegex\Toolkit\HighlightTheme;
use PHPRegex\Toolkit\Regex;

// ANSI colours for a terminal (the default); with COLORTERM=truecolor, no
// NO_COLOR and no light COLORFGBG:
echo Regex::create()->highlight('/\d+/'), PHP_EOL;
// prints these bytes, written as a PHP string (\033 is ESC):
// "\033[38;2;125;135;153m/\033[0m\033[38;2;253;186;116m\\d\033[0m\033[38;2;94;234;212m+\033[0m\033[38;2;125;135;153m/\033[0m"

// for a light background
echo Regex::create()->highlight('/\d+/', HighlightFormat::Console, HighlightTheme::Light), PHP_EOL;

// HTML for a page, coloured by highlightStylesheet()
echo Regex::create()->highlight('/[a-z]+/', 'html'), PHP_EOL;
// <span class="rx"><span class="rx-delimiter">/</span><span class="rx-pair"><span class="rx-bracket" data-pair="1">[</span>a<span class="rx-bracket">-</span>z<span class="rx-bracket" data-pair="1">]</span></span><span class="rx-quantifier">+</span><span class="rx-delimiter">/</span></span>
```
{: data-run="library" }

A terminal gets 24-bit colours where `COLORTERM` is `truecolor` or `24bit`,
the 16 colours of `TERM=dumb`, 256 otherwise, and none at all where `NO_COLOR`
is set. The theme is `HighlightTheme::Auto`, `Dark` or `Light`, or `'auto'`,
`'dark'`, `'light'`: `Auto` reads the background `COLORFGBG` names (7 or 15 is a
light one) and takes the dark theme without it. A group's parentheses take
one of three colours by depth; a group's marker, an anchor, an alternation and
a keyword are bold, a comment is in italics, and an error is underlined.

HTML is the pattern in `<span class="rx">`, each token in a
`<span class="rx-ROLE">`; a literal and white space are plain escaped text. A
group's parentheses add `rx-depth-1` to `rx-depth-3` and share a `data-pair`
id, as a class's brackets do, and each pair is wrapped in
`<span class="rx-pair">`. A failing token says why in its `title`. The theme
argument does not apply: the stylesheet decides.

| Class | What it marks |
|-------|---------------|
| `rx-delimiter` | the delimiters, `/` and `/`, `{` and `}` |
| `rx-flag` | a modifier after the pattern, a letter of inline flags `(?i-m)` |
| `rx-escape` | a character written as an escape or a code: `\.`, `\/`, `\n`, `\x41`, `\cA` |
| `rx-quote` | `\Q` and `\E`; the text between them is literal |
| `rx-class` | a type or a property: `.`, `\d`, `\w`, `\R`, `\pL`, `[:alpha:]` |
| `rx-bracket` | a class's brackets, its `^`, a range's `-`, the operators of `(?[...])` |
| `rx-group` | a group's parentheses and the marker of its kind: `(?:`, `(?=`, `(?<!` |
| `rx-name` | a group's name or number, defined or referred to; a verb's argument |
| `rx-reference` | the marker of a backreference or a call: `\1`, `\k<`, `(?&`, `(?R)` |
| `rx-quantifier` | `*`, `+?`, `{2,}+` |
| `rx-anchor` | `^`, `$`, `\b`, `\A`, `\z`, `\G`, `\K` |
| `rx-alternation` | `\|` |
| `rx-keyword` | `(*SKIP)`, `(*UTF)`, `DEFINE`, `VERSION`, the `C` of a callout |
| `rx-number` | a number that names no group: `LIMIT_MATCH=10`, `(?C7)` |
| `rx-comment` | `(?#...)`, and `#...` to the end of the line under `x` |
| `rx-error` | where an invalid pattern fails |

### highlightStylesheet(): string

The stylesheet of that HTML, static: each role's colour as a custom property
on `.rx` (`--rx-group-1`, `--rx-name`...), the light theme by default, the dark
one under `@media (prefers-color-scheme: dark)` unless the page says
`data-theme="light"`, and under `[data-theme="dark"]`; hovering a group or a
class underlines its two ends. Each colour reads at 4.5:1 or more on the
background of its theme.

```php
echo '<style>'.Regex::highlightStylesheet().'</style>';
```

---

## Result Objects

### ValidationResult

Returned by `validate()`. Provides structured validation feedback.

```php
$result = Regex::create()->validate('/[unclosed/');

if (!$result->isValid) {
    echo $result->error, PHP_EOL;             // Unclosed character class...
    echo $result->errorCode->value, PHP_EOL;  // regex.charclass.unclosed
    echo $result->offset, PHP_EOL;            // 9
    echo $result->caretSnippet, PHP_EOL;      // Line 1: [unclosed
                                              //                  ^
    echo $result->hint, PHP_EOL;              // Close the class with "]", or write "\[" ...
    echo $result->category->value, PHP_EOL;   // syntax

    // The same parts as one block of plain text, as a console prints it:
    // the message, the caret line, then "Hint: ...". Empty when valid.
    echo $result->render(), PHP_EOL;
}
```

---

### TolerantParseResult

Returned by `parseTolerant($regex)`. Contains partial AST plus errors.

```php
$result = Regex::create()->parseTolerant('/[broken/i');

var_dump($result->ast instanceof \PHPRegex\Parser\Node\RegexNode);      // bool(true) (partial)
echo count($result->errors), PHP_EOL;  // 1
echo $result->errors[0]->getMessage(), PHP_EOL;  // Unclosed character class "]" at end of input.
```

---

### AnalysisReport

Returned by `analyze()`. Comprehensive pattern analysis.

```php
$report = Regex::create()->analyze('/(a+)+b/');

if (!$report->validation->isValid) {
    // The verdict of validate(): its message, its code, where the fault is
    echo $report->validation->error, PHP_EOL;
}

// Check ReDoS safety
if ($report->redos->severity->value !== 'safe') {
    echo "Pattern may be vulnerable!", PHP_EOL;
    echo $report->redos->recommendations[0], PHP_EOL;
}

// The lint findings, as lint() gives them
foreach ($report->violations as $violation) {
    echo $violation->id, ': ', $violation->message, PHP_EOL;
}
```

---

### OptimizationResult

Returned by `optimize()`. Shows what changed: `$kinds` lists each kind of
rewrite once, a `RewriteKind`, in the order the optimizer first made it,
`$changes` the sentence of each (`RewriteKind::message()`), and both are empty
when the pattern comes back as written. `$proven` says whether the automata
checked that the rewrite matches what the pattern matches: true for a rewrite
`verifyWithAutomata` checked, and for a possessive one, which is checked
whatever the options; false for a rewrite shipped unchecked and for a pattern
left as written. It is also false when `Optimizer::optimize()` dropped a flag
its third argument named: the automata check the rest of the rewrite, and the
flag goes on the caller's word.

```php
use PHPRegex\Optimizer\RewriteKind;

$result = Regex::create()->optimize('/[0-9]+/');

echo $result->original, PHP_EOL;   // /[0-9]+/
echo $result->optimized, PHP_EOL;  // /\d+/

foreach ($result->changes as $change) {
    echo "- $change\n";
}
// Output:
// - Wrote [0-9] as \d.

var_dump($result->kinds === [RewriteKind::Digits]); // bool(true)
var_dump($result->proven);                          // bool(true)
```

---

### FormatResult

Returned by `format()` and `compact()`, never built by hand: its constructor is internal.

| member | type | meaning |
|---|---|---|
| `pattern` | `string` | the result; the input itself when nothing changed or the layout was refused |
| `isChanged()` | `bool` | whether `pattern` differs from the input |
| `refusal` | `?FormatRefusal` | why `format()` or `compact()` left the pattern as it was: `NewlineConvention`, `SpacedQuantifier`, `ExtendedModeSwitchedOff`, `LineBreakInName`, `ParenthesisInComment` or `DelimiterMisread`; `null` otherwise |

---

### TranspileResult

Returned by `transpile()`. Includes the output for the target, JavaScript, the HTML `pattern` attribute, Python, Go or Rust, and diagnostics.

```php
$result = Regex::create()->transpile('/(?P<word>\\w+)/i', 'javascript');

echo $result->dialect->value, PHP_EOL; // javascript
echo $result->pattern, PHP_EOL;      // (?<word>\w+)
echo $result->flags, PHP_EOL;        // i
echo $result->literal, PHP_EOL;      // /(?<word>\w+)/i
echo $result->constructor, PHP_EOL;  // new RegExp("(?<word>\\w+)", "i")

foreach ($result->warnings as $warning) {
    echo "- $warning\n";
}
// (no warnings for this pattern)

foreach ($result->notes as $note) {
    echo "- $note\n";
}
// (no notes for this pattern; /m, /x or /U would each add one)
```

---

### LiteralExtractionResult

Returned by `literals()`. Extracts fixed content.

```php
$result = Regex::create()->literals('/user-\d{4}/');

echo $result->literalSet->getLongestPrefix(), PHP_EOL;  // user-
var_dump($result->literalSet->complete);                // bool(false)
echo $result->confidence->value, PHP_EOL;               // medium (LiteralConfidence::Medium)

foreach ($result->literals as $literal) {
    echo "Found literal: $literal\n";
}
// Output: Found literal: user-
```

---

## Exception Map

PHPRegex uses a focused exception hierarchy for precise error handling:

Exception hierarchy (simplified):
- `ExceptionInterface`
  - `InvalidRegexOptionException` (invalid configuration option)
  - `CacheException` (a cache directory or file that cannot be written)
  - `InternalFailureException` (the library could not finish its own work: no verdict on the pattern)
  - `FormattingException` (the formatter could not keep the pattern's meaning: a bug of the library to report with `$pattern`)
  - `LintException` (`@internal`: a lint formatter or worker that failed, inside the lint commands)
  - `UnknownLintRuleException` (a rules map that names a rule the linter does not run)
  - `UnsupportedTargetException` (a target PHP whose engine the library does not judge: PHP 7.2 and earlier ship PCRE1; thrown by `Regex::create()`, the lint, PHPStan and the MCP server)
  - `JsonEncodingException` (a value the JSON output cannot write)
  - `RegexException` (base exception with offset and error code)
    - `ParserException` (a malformed pattern)
      - `LexerException` (met while reading the tokens)
      - `SyntaxErrorException` (met while reading the grammar)
    - `LimitException` (the library stopped at one of its own limits)
      - `NestingLimitException` (groups nested past `max_nesting_depth`)
      - `ResourceLimitException` (max pattern length, or a text explanation or ASCII tree past 8 MiB)
    - `SemanticErrorException` (semantic validation failure)
    - `TranspileException` (a construct or a flag the dialect cannot carry)
    - `SampleGenerationException` (no sample the pattern matches was found)
    - `ComplexityException` (a pattern outside what the automata can decide)

Each class lives in the `Exception` namespace of its package:
`PHPRegex\Parser\Exception\ExceptionInterface` and the parser's own,
`PHPRegex\Linter\Exception\LintException` (internal),
`PHPRegex\Linter\Exception\UnknownLintRuleException`,
`PHPRegex\Linter\Exception\UnsupportedTargetException`,
`PHPRegex\Transpiler\Exception\TranspileException`,
`PHPRegex\Generator\Exception\SampleGenerationException` and
`PHPRegex\Automata\Exception\ComplexityException`.

`SemanticErrorException` sits beside `ParserException`, not under it: a
`catch (ParserException)` does not see it — catch `RegexException` to handle
every parse-time failure. `LimitException` sits beside it too: a limit of the
library (`max_pattern_length`, `max_nesting_depth`) is no grammar error, the
pattern was not read to its end, and `validate()` reports it with the `limit`
category. An error PCRE meets before the level where the parser stopped comes
first: past 250 levels, PCRE refuses the parentheses themselves.

`InternalFailureException` is no `RegexException`: the library could not
finish its own work, which says nothing of the pattern, so `parse()`,
`parseTolerant()` and `validate()` throw it rather than report an invalid
pattern. Its usual cause is a host where PHP refuses to raise
`pcre.backtrack_limit` or `pcre.recursion_limit` (a disabled `ini_set()`, a
`php_admin_value`) while they stand below PHP's defaults: one of the regexes
the library reads patterns with then gives up. `$pcreError` holds the
`preg_last_error()` code. Raise the limits, or allow `ini_set()`.

A `RegexException` that shows the failing pattern holds a caret under the
offending character in `$caretSnippet`, and the pattern it is drawn from in
`$pattern`: `ParserException` and its subclasses, `LimitException` (and its
nesting and resource subclasses), `SemanticErrorException`,
`TranspileException` and the automata `ComplexityException`. `$pattern` is
null when the exception was built without one, as a `SampleGenerationException`
is. A line longer than 80 bytes is cut around the caret, never inside a UTF-8
character.

Which one to catch: `ParserException` holds every malformed pattern, one
`parse()` refuses. Its subclasses `LexerException` and `SyntaxErrorException`
say which stage of the library met the fault, which may move between
releases: catch the parent. Catch `RegexException` for every judgement on a
pattern (a semantic error and a limit of the library included), or read
`validate()`, which reports each with its category and error code.

**Usage Examples:**

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;

try {
    $regex = Regex::create(['invalid_key' => 'value']);
} catch (InvalidRegexOptionException $e) {
    echo "Bad option: {$e->getMessage()}", PHP_EOL;
}

try {
    $ast = Regex::create()->parse('/[unclosed/');
} catch (ParserException $e) {
    echo "Parse failed: {$e->getMessage()}", PHP_EOL;
}

// Catch-all for any library error
try {
    $result = Regex::create()->validate('/test/');
} catch (\PHPRegex\Parser\Exception\ExceptionInterface $e) {
    echo "PHPRegex error: {$e->getMessage()}", PHP_EOL;
}
```
{: data-run="library" }

---

## Quick Reference

| Method                  | Returns                 | Purpose           |
|-------------------------|-------------------------|-------------------|
| `create($options)`      | Regex                   | Factory method    |
| `fromOptions($options)` | Regex                   | Factory from ParserOptions |
| `withTarget($target)`   | Regex                   | Copy with a different PcreTarget |
| `tokenize($regex)`      | list<Token>             | Lex into tokens   |
| `parse($pattern)`       | RegexNode               | Parse to AST      |
| `parsePattern($pattern, $flags, $delimiter)` | RegexNode | Parse bare pattern without delimiters |
| `parseTolerant($pattern)` | TolerantParseResult   | Parse with errors |
| `validate($regex)`      | ValidationResult        | Check validity    |
| `analyze($regex, ...)`  | AnalysisReport          | Analysis report   |
| `redos($regex)`         | RedosAnalysis           | ReDoS check       |
| `captureShape($regex)`  | CaptureShape            | Shape of `$matches` |
| `info($regex)`          | PatternInfo             | PCRE2 facts, lengths, anchors |
| `compatibility($regex)` | PatternCompatibility    | Valid on which PHP and PCRE2 |
| `optimize($regex)`      | OptimizationResult      | Optimize pattern  |
| `transpile($regex, $dialect)` | TranspileResult   | Convert dialects  |
| `explain($regex)`       | string                  | Human explanation |
| `highlight($regex)`     | string                  | Syntax highlight  |
| `format($regex, $width)` | FormatResult           | Pretty-print with line wrapping |
| `compact($regex)`       | FormatResult            | Minify a pattern  |
| `generate($regex, $minLength, $maxLength)` | string | Generate sample   |
| `generateDistinct($regex, $count)` | list<string> | Samples, no two alike |
| `generateNearMiss($regex)` | string               | A string the pattern refuses, one edit from a match |
| `generateNearMisses($regex, $count)` | list<string> | Near misses, no two alike |
| `literals($regex)`      | LiteralExtractionResult | Extract literals  |
| `patternsIn($source)`   | list<string>            | Patterns in PHP code |
| `parser()`              | RegexParser             | The parser the facade uses |
| `target()`              | PcreTarget              | The PHP and PCRE2 judged for |
| `cache()`            | CacheInterface          | The shared AST cache |
| `cacheStats()`       | array                   | Hit/miss/size counters |
| `clearCaches()`         | void                    | Empty every process-wide cache |

## Importable Type Aliases

The classes above export named PHPStan type aliases for the array shapes they
hand you. Import one instead of restating the shape:

```php
/**
 * @phpstan-import-type CacheStats from PHPRegex\Parser\Cache\ClearableCacheInterface
 */
final class MyCacheMonitor
{
    /**
     * @param CacheStats $stats {hits: int, misses: int}
     */
    public function report(array $stats): string
    {
        return $stats['hits'].' hits, '.$stats['misses'].' misses';
    }
}
```

The table lists the aliases a consumer is most likely to import; internal
classes export their own beside these. The aliases are part of the surface [the compatibility promise](backward-compatibility.md)
freezes for all of 2.x: a name will not be renamed or removed within 2.x.

| Alias | Exported by | The shape |
|---|---|---|
| `CacheStats` | `Parser\Cache\ClearableCacheInterface` | `{hits: int, misses: int}` |
| `OptionsArray` | `Parser\ParserOptions` | the eight configuration keys, each optional |
| `RegexOptionsArray` | `Toolkit\Regex` | the eight configuration keys and `redos_ignored_patterns`, each optional, as `Regex::create()` reads them |
| `OptimizerOptionsArray` | `Optimizer\OptimizerOptions` | the eight optimizer options, in snake_case, each optional, as `OptimizerOptions::fromArray()` reads them |
| `ConfigArray` | `PHPStan\RegexPatternRule` | the `phpRegex` parameter of the PHPStan extension, every key optional |
| `NodeFilter` | `Parser\NodeFinder` | `Closure(NodeInterface): bool` |
| `LengthRange` | `Parser\Analysis\LengthRangeCalculator` | `{0: int, 1: int\|null}` — min and max match length |
| `Metrics` | `Parser\Analysis\MetricsCollector` | `{counts: array<string, int>, total: int, maxDepth: int}` |
| `WitnessArray` | `Redos\RedosWitness` | `{prefix, pump, suffix}` strings of the attack, its `call`, its `min_repetitions` and its `min_repetitions_under_jit`, each an int or null |
| `SearchCostArray` | `Redos\RedosSearchCost` | degree, witness and replay of a search |
| `AlphabetRange` | `Automata\Model\Dfa` | `{0: int, 1: int}` — code point range, both ends in |
| `RangeTransition` | `Automata\Model\DfaState` | `{0: int, 1: int, 2: int}` — range start, end, target state |
| `TestCases` | `Generator\TestCaseGenerator` | `{matching: array<string>, non_matching: array<string>}` |
