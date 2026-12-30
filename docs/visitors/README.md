---
permalink: /visitors/
description: "The built-in PHPRegex visitors — print, rewrite, modernize, validate, explain, render — each with its real output, and the base classes to extend for your own."
head_title: "Every built-in visitor of PHPRegex, and yours"
---
# AST Visitor Reference

Visitors are the algorithms that process the AST. They implement all the interesting behaviors — validation, optimization, explanation, visualization, and more. This reference documents every built-in visitor and shows how to build custom ones.

<div class="page-filter">
  <label class="visually-hidden" for="page-filter-input">Filter the visitor reference</label>
  <input type="search" id="page-filter-input" data-unit="visitors" placeholder="Filter by visitor or method — e.g. Visitor, enter, leave" autocomplete="off" spellcheck="false">
  <span class="page-count"></span>
</div>
<p class="page-empty" role="status" hidden>Nothing matches that filter — try a shorter fragment, or press Escape to see the whole page again.</p>

## How Visitors Work

Visitors walk the AST using `accept()` on each node. Each node dispatches to the matching `visit*()` method on the visitor, and the visitor controls whether and how to continue traversal.

---

## Base Classes and Interfaces

### Finding nodes without a visitor

Most tools only need to look at some nodes: every backreference, every
quantifier, the first lookbehind. `NodeFinder` does that for any tree,
without a method for each kind of node:

```php
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\RegexParser;

$tree = RegexParser::create()->parse('/(a)(b)\\2\\1/');

NodeFinder::findInstanceOf($tree, BackrefNode::class);            // both references, in order
NodeFinder::findFirst($tree, static fn (NodeInterface $node): bool => $node instanceof QuantifierNode);  // null: none
```

Every node gives its children in pattern order through `getChildren()`.
Anything more — the groups around a node, a depth, a rewrite — is a visitor:
extend one of the two base classes below.

### NodeVisitorInterface

**Purpose:** The contract every visitor answers to, with a `visitX()` method
for each node type.

**Usage:** extend `AbstractTraversingVisitor` or `AbstractNodeVisitor`
rather than implementing this interface. A new kind of node, as PCRE2 adds
syntax, adds a method to the interface in a minor release; both base classes
give it a default, so a visitor that extends one keeps working, and one that
implements the interface directly does not.

---

### Which base to extend

| You want to | Extend | A node you do not override |
|---|---|---|
| collect or check something wherever it stands in the pattern | `AbstractTraversingVisitor` | has its children visited, then returns `null` |
| compute a value per node and decide yourself which children to visit | `AbstractNodeVisitor` | returns the default value (`null`) without visiting its children |

With `AbstractNodeVisitor`, a node type added in a minor release returns the
default and the nodes below it are never visited. With
`AbstractTraversingVisitor`, they still reach your overrides.

### AbstractTraversingVisitor

**Purpose:** Base class that walks the whole tree: every `visitX()` method
visits the node's children, in the order they stand in the pattern, and
returns `null`.

**Usage:** Override the node types you care about. Call the parent method to
keep descending below the node; return without calling it to skip the
subtree.

```php
use PHPRegex\Parser\Node;
use PHPRegex\Parser\AbstractTraversingVisitor;
use PHPRegex\Toolkit\Regex;

class LiteralCollector extends AbstractTraversingVisitor
{
    private array $literals = [];

    public function visitLiteral(Node\LiteralNode $node)
    {
        $this->literals[] = $node->value;

        return parent::visitLiteral($node);
    }

    public function visitGroup(Node\GroupNode $node)
    {
        // Skip what lookaheads hold; descend into every other group.
        if (Node\GroupType::LookaheadPositive === $node->type) {
            return null;
        }

        return parent::visitGroup($node);
    }

    public function getLiterals(): array
    {
        return $this->literals;
    }
}

$visitor = new LiteralCollector();
Regex::create()->parse('/ab(?=cd)e/')->accept($visitor);

echo implode('', $visitor->getLiterals()), PHP_EOL; // abe
```
{: data-run="library" }

---

### AbstractNodeVisitor

**Purpose:** Base class that returns a default value for every node, `null`
unless you override `defaultReturn()`, and visits no children.

**Usage:** Extend it when each method computes the node's value and you
decide which children to visit, as the compiler and the explainer do.

```php
use PHPRegex\Parser\Node;
use PHPRegex\Parser\AbstractNodeVisitor;
use PHPRegex\Toolkit\Regex;

/** @extends AbstractNodeVisitor<bool> */
class StartsWithCaret extends AbstractNodeVisitor
{
    public function visitRegex(Node\RegexNode $node): bool
    {
        return $node->pattern->accept($this);
    }

    public function visitSequence(Node\SequenceNode $node): bool
    {
        return [] !== $node->children && $node->children[0]->accept($this);
    }

    public function visitAnchor(Node\AnchorNode $node): bool
    {
        return '^' === $node->value;
    }

    protected function defaultReturn(): bool
    {
        return false;
    }
}

var_dump(Regex::create()->parse('/^abc/')->accept(new StartsWithCaret())); // bool(true)
```
{: data-run="library" }

---

## Compilation and Transformation Visitors

### PatternPrinter

**Purpose:** Converts the AST back into a PCRE string. Useful for round-tripping or pattern normalization.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Parser\Printer\PatternPrinter;

$ast = Regex::create()->parse('/foo/i');

// Compile back to string, as written
$pattern = $ast->accept(PatternPrinter::asWritten());
echo $pattern, PHP_EOL; // /foo/i
```
{: data-run="library" }

Four printers write a pattern back:

- `PatternPrinter::asWritten()` gives it back as its author wrote it: the
  escapes, the comments and the white space `x` skips come from the source,
  and a node the source does not hold, one an optimizer wrote, is spelled by
  the library. `new PatternPrinter()` is the same printer.
- `PatternPrinter::shortened()` gives it back as written too, but for the
  backslashes and escapes a character needs none of: `/\%/` prints `/%/`.
- `PatternPrinter::normalized()` writes it in the library's spelling whatever
  its source, so that two patterns written differently print the same:
  `/a\-b/` prints `/a-b/`.
- `PatternPrinter::pretty()` writes the normalized spelling too and, under `x`
  only, lays the pattern out over lines with the rules of
[the formatter](../guides/formatting.md): a construct that fits the line stays
on it, a broken group indents its body, and a broken alternation hangs its
`| ` in the indent. Without `x` the newlines and indents would change what the
pattern matches, so it stays on one line: the output is always the same
pattern. To keep the author's spelling, add `x` where it is missing, and be
told when a layout would be unsafe, use `PatternFormatter` instead.

**Use Cases:**
- Normalize patterns (remove unnecessary whitespace, standardize escapes)
- Round-trip parsing and compilation
- Transform patterns programmatically

---

### Rewriter

**Purpose:** Applies safe optimizations to make patterns more efficient without
changing behavior. It is internal: call `Regex::optimize()` (or
`Optimizer::optimize()`), which runs it and returns an `OptimizationResult`.

**Optimizations Applied:**

| Before          | After  | Why                   |
|-----------------|--------|-----------------------|
| `[0-9]`         | `\d`   | Shorthand is faster   |
| `[0123456789]`  | `\d`   | The ten digits, shorter |
| `[\s\t]`        | `\s`   | The type holds the tab |
| `(?:a)`         | `a`    | Unnecessary group     |
| `a{1}`          | `a`    | Redundant quantifier  |
| `a{0,1}`        | `a?`   | Same bounds, shorter  |

```php
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Toolkit\Regex;

echo Regex::create()->optimize('/(?:foo)/')->optimized, PHP_EOL;  // /foo/

$optimizer = new Optimizer();
echo $optimizer->optimize('/a{0,1}/')->optimized, PHP_EOL;  // /a?/
```
{: data-run="library" }

---

### Modernizer

**Purpose:** Converts legacy or verbose syntax to modern equivalents.

**Transformations:**

| Before     | After       | Why                                       |
|------------|-------------|-------------------------------------------|
| `[0-9]`    | `\d`        | The shorthand says it shorter; kept under `/u` and `(*UCP)`, where `\d` matches every decimal digit |
| `(?:foo)`  | `foo`       | A plain non-capturing group that changes nothing; one around an alternation stays, <code>^(?:a&#124;b)$</code> is not <code>^a&#124;b$</code>, so does one a quantifier repeats unless it holds one item, `(?:a+)?` is not `a+?`, and one that sets an option with no colon: `(?:(?i)a)b` is not `(?i)ab` |
| `\-`       | `-`         | An escape of a character that needs none  |
| `\1`       | `\g{1}`     | The braces end the number: no digit after it can join it |
| `[\t\n\x0B\f\r ]` | `\s` | The same six characters under the `C` locale: only with a target whose locale is `C` or `POSIX`, `new Modernizer($parser->target())`, and kept under `/u` and `(*UCP)`, where `\s` matches more |

Without `u`, PHP builds the table of `\s` from `LC_CTYPE` once a program
calls `setlocale()`, and many locales give it the no-break space, byte `0xA0`:
more than half of those macOS installs. The Modernizer writes `\s` only
when its one constructor argument, a `PcreTarget`, names `C` or `POSIX`;
by default the class stays as written. `\d` is the ten ASCII digits under every
locale, so `[0-9]` becomes `\d` without it.

A group whose brackets decide which repeats PCRE2 makes possessive stays as
well. PCRE2 makes a character repeated before an atomic group, or before a
possessive repeat of a group, that may match nothing possessive, as if the
group could not be skipped: `/a+(?:b)?+a/` finds nothing in `aa`, where
`/a+b?+a/` finds it. The engine reads those brackets on its way from the repeated
character into that group, no further than the first character that must be
there, and the others go: `/a+x(?:b)?+a/` becomes `/a+xb?+a/`, as does a group beside
a repeat that runs lazy, which PCRE2 leaves as written: `/a+?(?:b)?+a/` becomes
`/a+?b?+a/`, but not under `U`. Of the groups around such a repeated character, one
stays: `/(?:(?:a))+(?:b|c)?+a/` becomes `/(?:a)+(?:b|c)?+a/`.

PCRE2 also makes a repeat of `\h` or `\v` possessive before `\S`, and one of `\S`
before `\h`, `\v` or `\R`, as if they shared no character, though `\S` takes 0x85
and 0xA0 where the tables leave them out of `\s`, as `C`'s do, and never one written
as a group: `/^(?:\v)+\S\z/` finds `\x85\x85`, where `/^\v+\S\z/` finds nothing.
Without `u` or `(*UCP)`, or under `(?aS)` or `(?a)`, a pattern that holds such a repeat, or
would hold one with its repeated groups taken out, keeps every group, whatever locale
the Modernizer is given. Under `u`, `/^(?:\v)+\S\z/u` becomes `/^\v+\S\z/u`.

So does a repeat of a Unicode property before another one PCRE2 holds apart though they
share a character, `\w`, `\s` and `\D` being properties under `u` or `(*UCP)`:
`/^(?:\w)+\p{Pc}$/u` finds `a_`, where `/^\w+\p{Pc}$/u` finds nothing. A pattern that
holds such a repeat, or would hold one with its repeated groups taken out, keeps every
group. `/^(?:\P{L})+\P{N}$/` is one before PCRE2 10.50, and without a target; for a target
of 10.50 it becomes `/^\P{L}+\P{N}$/`.

A pattern in which a call, through `(?1)`, `(?&name)` or `(?R)`, runs a group
that repeats something stays as written, whole: PCRE2 makes such a repeat
possessive by how the pattern is written, and its JIT then misses matches.
`/(a+b)c(?1)d/` finds nothing in `abcabcabd`, where `/((?:a)+b)c(?1)d/` and
`/(?:x){0}(a+b)c(?1)d/` find `abcabd`. `/(?:a)+b(?1)(c)/`, whose call runs no
repeat, becomes `/a+b(?1)(c)/`.

The JIT of PCRE2 10.35 to 10.42, which PHP 7.4.12 to 8.3 bundle, reads two more
shapes otherwise than its interpreter, and the Modernizer keeps them for a target
before 10.44, or without one. In an atomic group, or a group repeated by `{1}+`,
`{1,2}+` or `{2,}+`, that holds one character repeated without an upper bound,
that JIT may go on through a branch the group never tried, or miss a match:
`/(?>b*+..+|)b/` finds `b` in `bbaa`, where `/(?>(?:b)*+..+|)b/` finds nothing.
A pattern that holds such a group, a repeated `(?:b)` read as `b`, stays as
written, whole, but for the groups that JIT reads as its interpreter does (see
[Logic solver](../reference/logic-solver.md)): `/(?>(?:a)+)b/` becomes
`/(?>a+)b/`. And it keeps what a capture repeated possessively took
at an earlier start: `/a(a)*+b/` leaves `a` in group 1 on `aacab`, so
`/a(?:(a))*+b/` keeps its group. `new Modernizer($parser->target())` names the
release; for 10.44 and later both are modernized.

A pattern also stays as written, whole, where
[the target's JIT may misread](../concepts/pcre.md#matches-the-jit-loses-at-a-repeat)
its modern form, or that of any release without a target, unless the two are one
pattern spelled two ways, which PCRE2 compiles to the same code. The JIT of 10.35 to 10.42,
which PHP 7.4.12 to 8.3 bundle, remembers where a repeat of one character last
ended, and refuses some later tries of it: `/(?:19|1)(?:\d)+99/` finds `1999`,
where `/(?:19|1)\d+99/` finds nothing. The Modernizer does not work out which
matches are lost: `/(?:1|19)(?:\d)+99/` stays too, though that JIT finds the same
without the brackets, and so does `/(?:19|1)[0-9]+99/`, as PCRE2 compiles `[0-9]`
and `\d` apart. `/(?P<n>19|1)\d+99/` becomes `/(?<n>19|1)\d+99/` for every target.
From 10.43 to 10.49 a pattern with `(*PRUNE)`, `(*SKIP)` or `(*THEN)` may stay for
the same reason, as `/(?:\w)*a(*PRUNE)a|./` does, and from 10.45 to 10.49 one with a
count, as `/x?a(?:\h){2}/` does.
For every release so may one with a Unicode property without `u`, as
`/aaaa(?:[\pL])*/` does, or under `(*CRLF)`, `(*ANYCRLF)` or `(*ANY)`.

PCRE2 10.34 to 10.39, the last of which PHP 8.1 bundles, look for the letter of a class
of its two cases, repeated twice or more, in the case written first alone: `/[aA]{2}/`
finds nothing in `AA`. For such a target, or without one, `/(?:[aA]){2}/`, which finds
it, keeps its group.

A pattern where a group or a condition repeated no time holds, in an alternative after its
first, a repeat from zero without bound, an anchor, an assertion or a
positive lookahead stays as written, whole, for every release: PCRE2 reads that
alternative as the item the pattern opens with once it has passed over what
stands before, so `/(?:(?:x|^)){0}a/` finds `a` in `ba`, with the JIT and
without, where `/(?:x|^){0}a/` finds nothing.

So does one whose lookahead asserts a character PCRE2 may look for in the wrong
place, in the pattern as written or in the modern one: `/(?:)(?=a)b?A/i` finds `a`,
where `/(?=a)b?A/i` finds nothing, and `/(?=(?:(?:x|y)){0}a)b?/` finds an empty
match before an `a`, where `/(?=(?:x|y){0}a)b?/` finds nothing. Before PCRE2
10.45 that is also the character the pattern requires again, as in `/(?:)(?=a)b?a/`,
which stays as written for a target of 10.44 or older, or without one, and becomes
`/(?=a)b?a/` for 10.45 and later.

So does one where a `(*COMMIT)`, with a name or without, runs before the pattern
reads a character, for every release. It ends the search at the first start PCRE2
tries, and how the pattern is written decides which one that is:
`/(?:)(*COMMIT:c)(?=a)\w/` finds nothing in `ba`, where `/(*COMMIT:c)(?=a)\w/`
finds `a`.

Its scope is deliberately narrow: it leaves inline flags (`(?i)foo`), legacy
escapes that PCRE2 still reads (`\0`), redundant quantifiers (`a{1}`) and the
reference of a condition (`(?(1)a|b)`) alone — those pass through unchanged.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Optimizer\Modernizer;

$ast = Regex::create()->parse('/[0-9](?:foo)/');
$modernized = $ast->accept(new Modernizer());

$pattern = $modernized->accept(PatternPrinter::asWritten());
echo $pattern, PHP_EOL; // /\dfoo/
```

---

## Validation and Linting Visitors

### Validator

**Purpose:** Performs semantic validation of the pattern. It is internal: call
`Regex::validate()` (or `RegexParser::validate()`), which runs it and returns a
`ValidationResult`.

**Checks Performed:**
- Valid backreference targets
- Lookbehind length constraints
- Balanced groups
- Valid group numbers and names

```php
use PHPRegex\Toolkit\Regex;

$result = Regex::create()->validate('/(?<n>a)\k<m>/');  // Invalid: no group "m"

var_dump($result->isValid);                // bool(false)
echo $result->errorCode?->value, PHP_EOL;  // regex.backref.missingNamedGroup
```
{: data-run="library" }

---

### PatternLinter

**Purpose:** Checks for performance issues, anti-patterns, and readability problems. Used by CLI linter and PHPStan rule.

**Linting Rules:** each issue carries a rule id. A few of them:

| Rule ID                              | Description                                       | Severity                         |
|--------------------------------------|---------------------------------------------------|----------------------------------|
| `regex.lint.quantifier.nested`       | Nested quantifiers can backtrack catastrophically | warning                          |
| `regex.lint.group.quantifiedCapture` | A repeated capture keeps only its last iteration  | info (warning for a named group) |
| `regex.lint.group.redundant`         | A group that changes nothing                      | warning                          |
| `regex.lint.escape.suspicious`       | An escape that does not mean what it looks like   | warning                          |

Every rule id is listed in the [Rule Reference](../reference/rules.md#quick-reference-table).

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Linter\PatternLinter;

$linter = new PatternLinter();

foreach ($linter->analyze(Regex::create()->parse('/(a+)+b/')) as $issue) {
    echo $issue->message, "\n";
}
// Nested quantifiers in capturing group 1 "(a+)" can cause catastrophic backtracking.
// Quantified capturing group 1 "(a+)" with "+": only the last iteration's capture is retained.
```
{: data-run="library" }

`analyze()` takes the root of the tree, the `RegexNode` `parse()` gives: the rules read the groups and the flags of
the whole pattern, so a node below the root is no pattern to lint. It returns the findings, which nothing gives again,
and the `visit*()` methods are `@internal`.

The lint rules read the shape of the pattern. The ReDoS verdict comes from `Regex::redos()`, below.

---

### RedosProfiler (Internal)

**Purpose:** Internal visitor behind the structural heuristics of `Regex::redos()`. The verdict itself comes from a model of PCRE's backtracking built from the AST; the heuristics decide for the constructs outside that model (see [the ReDoS guide](../guides/redos.md)).

**Severities:**

| Severity   | Proven verdict                       | Action                 |
|------------|--------------------------------------|------------------------|
| `safe`     | linear: no input blows up an attempt | Accept pattern         |
| `low`      | (heuristics only) minimal risk       | Accept with monitoring |
| `medium`   | polynomial, degree 2                 | Consider refactoring   |
| `high`     | polynomial, degree 3 or more         | Refactor               |
| `critical` | exponential                          | Refactor               |
| `unknown`  | the analysis failed                  | Check the error        |

```php
use PHPRegex\Toolkit\Regex;

$analysis = Regex::create()->redos('/(a+)+b/');
echo $analysis->severity->value, PHP_EOL;   // critical
echo $analysis->proof->value, PHP_EOL;      // proven
echo $analysis->confidence->value, PHP_EOL;   // medium: not replayed on the engine yet
```
{: data-run="library" }

---

### ComplexityScorer

**Purpose:** Returns a numeric complexity score for a pattern. Useful for CI quality gates.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Parser\Analysis\ComplexityScorer;

$ast = Regex::create()->parse('/^(?:(?:25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\.){3}(?:25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)$/');
$score = $ast->accept(new ComplexityScorer());

echo $score, PHP_EOL; // 65
```
{: data-run="library" }

**Interpretation:**

| Score  | Complexity   |
|--------|--------------|
| 0-20   | Simple       |
| 21-50  | Moderate     |
| 51-100 | Complex      |
| 100+   | Very Complex |

The IPv4 pattern above lands at 65 — Complex.

---

### MetricsCollector

**Purpose:** Counts the nodes of the AST by type and measures its depth.

`accept()` returns an array with three keys:

| Key        | Description                                                |
|------------|------------------------------------------------------------|
| `counts`   | Number of nodes per node type, keyed by short class name   |
| `total`    | Total number of nodes in the AST, the `RegexNode` included |
| `maxDepth` | Maximum nesting depth, the `RegexNode` counting as 1       |

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Parser\Analysis\MetricsCollector;

$ast = Regex::create()->parse('/\d{4}-\d{2}-\d{2}/');
$metrics = $ast->accept(new MetricsCollector());

echo $metrics['total'], PHP_EOL;                     // 10
echo $metrics['maxDepth'], PHP_EOL;                  // 4
echo $metrics['counts']['QuantifierNode'], PHP_EOL;  // 3
```
{: data-run="library" }

The full `counts` entry for this pattern:

```text
RegexNode => 1, SequenceNode => 1, QuantifierNode => 3, CharTypeNode => 3, LiteralNode => 2
```

A node type that does not occur in the pattern has no key in `counts`.

---

### LengthRangeCalculator

**Purpose:** Computes the minimum and maximum length of the text a match consumes, as `[min, max]`, with `null` for
no upper bound. Lengths count bytes, or UTF-8 characters when the pattern is in UTF mode. `(*ACCEPT)` ends the match
early and lowers the minimum; `\K` only moves the start of the reported match and does not change the range.

A call such as `(?&name)` reads as unbounded from zero unless the calculator is given a `calledBody` closure that
returns the body the call runs; each body is then measured once, however many calls share it. A call followed past
1024 nested calls, or a pattern past 100,000 measured nodes, reads as unbounded from zero there: the range stays
true, only less precise.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Parser\Analysis\LengthRangeCalculator;

$ast = Regex::create()->parse('/a{2,4}b*/');
[$min, $max] = $ast->accept(new LengthRangeCalculator());

echo $min, PHP_EOL;  // 2 (aa)
var_dump($max);      // NULL (unbounded)
```
{: data-run="library" }

---

## Extraction and Generation Visitors

### LiteralExtractor

**Purpose:** Extracts fixed literals from the pattern, useful for optimization or indexing.

`accept()` returns a `LiteralSet`. Its `prefixes` list the strings every match starts with one of, and its `suffixes`
the strings every match ends with one of. An empty list says nothing about that end. `complete` is `true` when the
prefixes list every string the pattern matches.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Parser\Analysis\LiteralExtractor;

$ast = Regex::create()->parse('/user-\d{4}\.log/');
$literals = $ast->accept(new LiteralExtractor());

echo json_encode($literals->prefixes), PHP_EOL;  // ["user-"]
echo json_encode($literals->suffixes), PHP_EOL;  // [".log"]
var_dump($literals->getLongestPrefix());         // string(5) "user-"
var_dump($literals->getLongestSuffix());         // string(4) ".log"
var_dump($literals->complete);                   // bool(false)
```
{: data-run="library" }

`getLongestPrefix()` and `getLongestSuffix()` return `null` when the list is empty.

---

### SampleGenerator

**Purpose:** Generates a sample string that matches the pattern. Used by `Regex::generate()`.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Generator\SampleGenerator;

$ast = Regex::create()->parse('/[A-Z][a-z]{3,5}\d{2}/');
$sample = $ast->accept(new SampleGenerator());

echo $sample, PHP_EOL; // e.g. Word12
```
{: data-run="library" }

Visiting the tree draws a sample from the tree alone: an assertion, a condition or a
backreference can make it one the engine does not match (`/(?!^)a/` draws `a`). `generate()`
draws again and checks each sample with PCRE2's interpreter, as `Regex::generate()` does, and
throws `SampleGenerationException` when none matches, or when the running engine does not
compile the pattern. It reads and judges the pattern with the
parser the generator was built with, the first argument of
`new SampleGenerator(?RegexParser $parser = null, int $maxRepetition = 3, ?int $seed = null)`,
or with one for the running PHP:

```php
use PHPRegex\Generator\SampleGenerator;

echo (new SampleGenerator())->generate('/(?!^)a/'), PHP_EOL; // aa
```
{: data-run="library" }

---

### TestCaseGenerator

**Purpose:** Generates test cases for the pattern, useful for QA tooling. Every case is
checked by PCRE2's interpreter, the running one: it gives 1 on each matching case and 0 on each
non-matching one, and the JIT, which `preg_match()` runs by default, answers otherwise in the
cases the [API reference](../reference/api.md) lists for `generate()`. Where the parser it is given
targets another PCRE2 release, a string that release answers otherwise is no case. A pattern the engine refuses has no case,
nor has one the target reads as another pattern (the padding of `a{ 2 }`, which the tree does not
keep, makes none), and one that matches every subject
(`/a*/`) has no non-matching case. A string the engine gives up on is no case either; for a pattern that
runs a `(*SKIP:NAME)`, it does after fewer steps than your limits allow, as for a sample. The non-matching cases start with one near miss, a matching
case with one edit (a character removed, added or changed, or two neighbours swapped) which the
engine refuses, ahead of the cases built from the pattern. No case is longer than 1,048,576 bytes, the longest sample
`SampleGenerator` builds: `/^(?:a{65535}){100}$/` has no matching case. A matching case its
heuristics miss, as `/^(a)\1$/`, is a sample `SampleGenerator::generate()` draws with the parser
of `new TestCaseGenerator(?RegexParser $parser = null)`.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Generator\TestCaseGenerator;

$ast = Regex::create()->parse('/\d{3}-\d{4}/');
$cases = $ast->accept(new TestCaseGenerator());

// ['matching' => ['000-0000'], 'non_matching' => ['000-000', '00.000', '00.00000']]
```

---

## Presentation and Visualization Visitors

### TextExplainer

**Purpose:** Generates a plain-text explanation of what the pattern does. Used by `Regex::explain()`.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Explain\TextExplainer;

$ast = Regex::create()->parse('/\d{3}-\d{4}/');
$explanation = $ast->accept(new TextExplainer());

echo $explanation;
/*
Regex matches
  Character Type: A digit [0-9], exactly 3 times
  '-'
  Character Type: A digit [0-9], exactly 4 times
*/
```
{: data-run="library" }

Both explainers take an optional `PcreTarget`, the PHP version, PCRE2 release and locale the pattern is judged
for. With it, what moved across releases or locales is explained as that engine reads it: `\w` under `u` with
or without the non-spacing marks PCRE2 10.43 added, `\w` and `\s` without `u` by the tables of its locale, a
`(?(VERSION>=10.5)` condition with the number as that release reads it and whether it holds. Without it, the
explanation names the release or the locale the reading depends on. `Regex::explain()` passes its own target.

```php
use PHPRegex\Parser\PcreTarget;

$ast = Regex::create()->parse('/(?(VERSION>=10.5)new|old)/');
echo $ast->accept(new TextExplainer(new PcreTarget(80400, '10.44')));
/*
Regex matches
  IF (Version Condition: PCRE2 >= 10.5, read as 10.50, which does not hold for PCRE2 10.44) THEN
    'n'
    'e'
    'w'
  ELSE
    'o'
    'l'
    'd'
*/
```

---

### HtmlExplainer

**Purpose:** Generates HTML explanation for use in documentation or web UIs.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Explain\HtmlExplainer;

$ast = Regex::create()->parse('/\w+@\w+\.\w+/');
$html = $ast->accept(new HtmlExplainer());

echo $html, PHP_EOL;
// <div class="regex-explain">
// <strong>Regex matches:</strong>
// <ul><li><span title="Character Type: A word character [a-zA-Z_0-9], and the letters of the LC_CTYPE locale when it is not C, one or more times">Character Type: <strong>\w</strong> (A word character [a-zA-Z_0-9], and the letters of the LC_CTYPE locale when it is not C)</span>, one or more times</li>
// <li><span title="&#039;@&#039;"><strong>&#039;@&#039;</strong></span></li>
// <li><span title="Character Type: A word character [a-zA-Z_0-9], and the letters of the LC_CTYPE locale when it is not C, one or more times">Character Type: <strong>\w</strong> (A word character [a-zA-Z_0-9], and the letters of the LC_CTYPE locale when it is not C)</span>, one or more times</li>
// <li><span title="&#039;.&#039;"><strong>&#039;.&#039;</strong></span></li>
// <li><span title="Character Type: A word character [a-zA-Z_0-9], and the letters of the LC_CTYPE locale when it is not C, one or more times">Character Type: <strong>\w</strong> (A word character [a-zA-Z_0-9], and the letters of the LC_CTYPE locale when it is not C)</span>, one or more times</li></ul>
// </div>
```
{: data-run="library" }

---

### NodeDumper

**Purpose:** Generates a debug-friendly AST dump. Useful for development and debugging.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Parser\Printer\NodeDumper;

$ast = Regex::create()->parse('/foo/');
$dump = $ast->accept(new NodeDumper());

echo $dump;
/*
Regex(delimiter: /, flags: )
  Sequence:
    Literal('f')
    Literal('o')
    Literal('o')
*/
```
{: data-run="library" }

---

### JsonDumper

**Purpose:** Exports the tree as data, for a playground, an editor client or a snapshot test. The result is an array ready for `json_encode()`; [`ast.schema.json`](https://github.com/php-regex/php-regex/blob/2.x/src/Parser/ast.schema.json), shipped with `php-regex/regex-parser`, describes it.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Parser\Printer\JsonDumper;

$ast = Regex::create()->parse('/(a)+\1/i');

echo json_encode($ast->accept(new JsonDumper()), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
```
{: data-run="library" }

The document carries the format's `version`, the `delimiter`, the `flags`, the `source` between the delimiters and the tree under `pattern`. Each node gives its kind under `type`, a stable name such as `group`, `quantifier` or `char_class` rather than a class name, its byte offsets in the pattern under `start` and `end`, and its own fields:

```json
{"type": "quantifier", "start": 0, "end": 4, "min": 1, "max": null, "mode": "greedy",
 "child": {"type": "group", "start": 0, "end": 3, "kind": "capturing", "name": null, "flags": null,
           "number": 1, "scanned_groups": [], "child": {"type": "literal", "start": 1, "end": 2, "value": "a"}}}
```

Group numbers, and the groups a back reference or a call resolves to (`groups`), come from the whole pattern: a subtree exported alone has none. Every string is valid UTF-8; a literal holding bytes that are not gives them in hexadecimal under `bytes`. A minor release may add keys and node kinds; `version` changes only when a key is renamed, removed or given another meaning.

---

### MermaidRenderer

**Purpose:** Renders the AST as a Mermaid diagram for documentation or visualization.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Explain\MermaidRenderer;

$ast = Regex::create()->parse('/a|b/');
$mermaid = $ast->accept(new MermaidRenderer());

echo $mermaid;
/*
graph TD;
    node0["Regex: none"]
    node1{"Alternation"}
    node2["Literal: a"]
    node1 --> node2
    node3["Literal: b"]
    node1 --> node3
    node0 --> node1
*/
```
{: data-run="library" }

A label shows the pattern's text inertly: a control character, a line break or a bidirectional control such as U+202E is spelled as an escape (`\x01`, `\n`, `\x{202E}`), and `#` and `%` are written as the Mermaid entity codes `#35;` and `#37;`, which Mermaid draws as the characters themselves.

---

### AsciiTreeRenderer

**Purpose:** Renders a text-based tree of the AST for quick inspection.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Explain\AsciiTreeRenderer;

$ast = Regex::create()->parse('/^a+$/');
$tree = $ast->accept(new AsciiTreeRenderer());

echo $tree;
/*
Regex
\-- Sequence
    |-- Anchor (^)
    |-- Quantifier (+, greedy)
    |   \-- Literal ('a')
    \-- Anchor ($)
*/
```
{: data-run="library" }

---

### RailroadSvgRenderer

**Purpose:** Renders a railroad-style SVG diagram suitable for graphical output.

A box holds the text it matches, wherever the literal stands: `/(a|bc)+d/` draws the boxes `a`, `bc` and `d`, and
a character written as an escape keeps its spelling, `\x41`. A label too long for a box is wrapped between two
characters, a full-width one counting as two columns.

```php
use PHPRegex\Toolkit\Regex;
use PHPRegex\Explain\RailroadSvgRenderer;

$ast = Regex::create()->parse('/a|b/');
$svg = $ast->accept(new RailroadSvgRenderer());

echo $svg;
// <svg ...>...</svg>
```
{: data-run="library" }

---

### Highlighting

Highlighting is no visitor: it reads the pattern as it is written, its
delimiters and modifiers included, where a visitor would write the tree back
and lose what the author wrote. `Regex::highlight()` writes ANSI colours for a
terminal or HTML spans (`rx-escape`, `rx-group`, `rx-comment`...) that
`Regex::highlightStylesheet()` colours; see [the API reference](../reference/api.md).

```php
use PHPRegex\Toolkit\Regex;

// with COLORTERM=truecolor, no NO_COLOR and no light COLORFGBG:
echo Regex::create()->highlight('/\d+/'), PHP_EOL;
// prints these bytes, written as a PHP string (\033 is ESC):
// "\033[38;2;125;135;153m/\033[0m\033[38;2;253;186;116m\\d\033[0m\033[38;2;94;234;212m+\033[0m\033[38;2;125;135;153m/\033[0m"
```
{: data-run="library" }

---

## Building Custom Visitors

### Pattern 1: Stateless Visitor (Returns a Value)

```php
use PHPRegex\Parser\AbstractNodeVisitor;
use PHPRegex\Parser\Node;
use PHPRegex\Toolkit\Regex;

class LiteralCountVisitor extends AbstractNodeVisitor
{
    public function visitRegex(Node\RegexNode $node): int
    {
        return $node->pattern->accept($this);
    }

    public function visitLiteral(Node\LiteralNode $node): int
    {
        return 1;
    }

    public function visitSequence(Node\SequenceNode $node): int
    {
        return array_sum(
            array_map(fn($child) => $child->accept($this), $node->children)
        );
    }
}

// Usage
$ast = Regex::create()->parse('/hello world/');
$visitor = new LiteralCountVisitor();
$count = $ast->accept($visitor);

echo $count, PHP_EOL; // 11, one literal per character
```
{: data-run="library" }

---

### Pattern 2: Stateful Visitor (Accumulates State)

```php
use PHPRegex\Parser\AbstractTraversingVisitor;
use PHPRegex\Parser\Node;
use PHPRegex\Toolkit\Regex;

class GroupCollectorVisitor extends AbstractTraversingVisitor
{
    private array $groups = [];

    public function visitGroup(Node\GroupNode $node)
    {
        if ($node->name !== null) {
            $this->groups[] = $node->name;
        }

        return parent::visitGroup($node); // keep descending: groups nest
    }

    public function getGroupNames(): array
    {
        return $this->groups;
    }
}

// Usage
$ast = Regex::create()->parse('/(?<year>\d{4})-(?<month>\d{2})/');
$visitor = new GroupCollectorVisitor();
$ast->accept($visitor);

echo json_encode($visitor->getGroupNames()), PHP_EOL; // ["year","month"]
```
{: data-run="library" }

---

### Pattern 3: Transforming Visitor

`AbstractNodeVisitor` returns `null` for every node it does not override: a
transformer rebuilds the tree itself. Override the node types you rewrite, and
the containers that hold them — `visitRegex` and `visitSequence` at minimum,
since every pattern is a `RegexNode` around a `SequenceNode`:

```php
use PHPRegex\Parser\AbstractNodeVisitor;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Toolkit\Regex;

class UppercaserVisitor extends AbstractNodeVisitor
{
    public function visitRegex(RegexNode $node): RegexNode
    {
        return new RegexNode(
            $node->pattern->accept($this),
            $node->flags,
            $node->delimiter,
            $node->startPosition,
            $node->endPosition,
        );
    }

    public function visitSequence(SequenceNode $node): SequenceNode
    {
        return new SequenceNode(
            array_map(
                fn (NodeInterface $child): NodeInterface => $child->accept($this),
                $node->children,
            ),
            $node->startPosition,
            $node->endPosition,
        );
    }

    public function visitLiteral(LiteralNode $node): LiteralNode
    {
        return new LiteralNode(
            strtoupper($node->value),
            $node->startPosition,
            $node->endPosition
        );
    }
}

// Usage: Transform /hello/ to /HELLO/
$ast = Regex::create()->parse('/hello/');
$newAst = $ast->accept(new UppercaserVisitor());

echo $newAst->accept(PatternPrinter::asWritten()), PHP_EOL; // /HELLO/
```
{: data-run="library" }

For a transformation that spans the whole tree, every container node
(`GroupNode`, `QuantifierNode`, `AlternationNode`…) needs the same rebuild —
`Rewriter` and `Modernizer` are full working examples of the pattern.

---

## Visitor Quick Reference

Compilation and transformation:
- `PatternPrinter` converts the AST to a pattern string.
- `Rewriter` applies safe optimizations (internal: run it through `Regex::optimize()`).
- `Modernizer` modernizes legacy syntax.

Validation and linting:
- `Validator` performs semantic validation.
- `PatternLinter` checks performance and readability.
- `ComplexityScorer` computes a complexity score.
- `MetricsCollector` collects metrics.
- `LengthRangeCalculator` estimates match length.

Extraction and generation:
- `LiteralExtractor` extracts literals.
- `SampleGenerator` generates matching strings.
- `TestCaseGenerator` generates test cases.

Presentation and visualization:
- `TextExplainer` provides plain-text explanations.
- `HtmlExplainer` provides HTML explanations.
- `NodeDumper` dumps the AST for debugging.
- `JsonDumper` exports the AST as data, described by `ast.schema.json`.
- `MermaidRenderer` builds Mermaid diagrams.
- `AsciiTreeRenderer` prints an ASCII tree.
- `RailroadSvgRenderer` renders railroad SVGs.

---

## Common Use Cases

| Use Case                 | Visitor(s)                               |
|--------------------------|------------------------------------------|
| Check pattern validity   | `Regex::validate()` (uses internal visitor) |
| Check for ReDoS          | `Regex::redos()` (uses internal visitor) |
| Optimize pattern         | `Regex::optimize()` (uses internal visitor) |
| Explain pattern to users | `TextExplainer`                     |
| Generate test cases      | `TestCaseGenerator`           |
| Count groups/metrics     | `MetricsCollector`                     |
| Visualize AST            | `MermaidRenderer`, `AsciiTreeRenderer`, `RailroadSvgRenderer` |
| Highlight in CLI         | `Regex::highlight()`, no visitor     |
| Round-trip parsing       | `PatternPrinter`                    |

---

## Summary

| Category  | Key Visitors                                                 |
|-----------|--------------------------------------------------------------|
| Base      | `NodeVisitorInterface`, `AbstractTraversingVisitor`, `AbstractNodeVisitor` |
| Compile   | `PatternPrinter`, `Rewriter`                |
| Validate  | `Validator`, `PatternLinter`                  |
| Analyze   | `ComplexityScorer`, `MetricsCollector`           |
| Generate  | `SampleGenerator`, `TestCaseGenerator` |
| Visualize | `TextExplainer`, `MermaidRenderer`, `AsciiTreeRenderer`, `RailroadSvgRenderer` |
