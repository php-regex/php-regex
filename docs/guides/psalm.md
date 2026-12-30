---
description: "The PHPRegex Psalm plugin: how $matches gets the shape of the pattern, what it leaves to Psalm, its ReDoS findings, and the PHP version it judges for."
head_title: "Psalm and PHP regexes: the PHPRegex plugin"
---
# Psalm

`php-regex/regex-psalm` is a Psalm plugin that reads the pattern of every
`preg_*` call. Before 7.39, Psalm gives `$matches` one type whatever the
pattern, `array<array-key, string>`; from 7.39 on, it counts the groups of a
`preg_match()` pattern without reading their text. With the plugin, where
`preg_match()` returned 1, `$matches` is the shape of the pattern, and after
`preg_match_all()` too. The plugin also reports the patterns the PHP you
target refuses and, when asked, their ReDoS risks, in the `preg_*` calls and
in the static methods of the
[wrapper libraries](#wrapper-libraries) `regex lint` reads.

{% include install.html package="php-regex/regex-psalm" dev=true %}

Then declare the plugin in `psalm.xml`:

```xml
<plugins>
    <pluginClass class="PHPRegex\Psalm\Plugin"/>
</plugins>
```

From the 2.0.0 tag and the split package, `vendor/bin/psalm-plugin enable
php-regex/regex-psalm` writes that line for you.

The plugin needs Psalm 6.19 or later, Psalm 7 included (`vimeo/psalm ^6.19|^7.0`),
run with the PHP Psalm itself runs on: 8.1 or later for Psalm 6, 8.2 or later for Psalm 7.

## The shape of `$matches`

Each example is followed by the message of the `Trace` issue Psalm printed
for its `@psalm-trace`.

```php
function release(string $tag): ?int
{
    if (!preg_match('/^v(?<major>\d+)\.(?<minor>\d+)(?:-(rc|beta)(\d+))?$/', $tag, $m)) {
        return null;
    }

    /** @psalm-trace $m */

    return (int) $m['major'];
}
```

```
$m: array{0: non-falsy-string, 1: non-empty-string, 2: non-empty-string, 3?: ''|'beta'|'rc', 4?: non-empty-string, major: non-empty-string, minor: non-empty-string}
```

A key PHP may leave out is optional, a group with a few possible values
holds them as literals. The shape follows `CaptureShape` (see
[Capture Shapes](../reference/capture-shapes.md)): the same facts the PHPStan
extension's types are built from, but `numeric-string`. Psalm 6.19's type
combiner collapses `numeric-string|'a'` to `numeric-string`: after
`$v = preg_match(…) ? $m[1] : 'none'`, Psalm would reject `'none' === $v`. So
a group of digits is a `non-falsy-string` where it cannot be `'0'`, else a
`non-empty-string`. The cases of a pattern the analysis splits, as
`/(a)|(b)/`, are merged key by key into one array shape.

Without a named group or a mark, PHP writes `$matches` as a list, whatever
the flags: it leaves out the trailing groups no match sets, never a group
before a set one. The shape is then a `list{…}`, which passes where a
`list<string>` is expected. A named group puts its name in, and the shape
stays an `array{…}`.

A zero-width first branch, `^`, `\A` or `\b`, is sure to win the one
match from the start of the subject alone: from an offset other than `0`,
a negative or unknown one included, it may fail where the search starts,
and `$matches` may hold the later branches' values too.
`preg_match('/^|b/', 'xb', $m)` writes `['']`, and
`preg_match('/^|b/', 'xb', $m, 0, 1)` writes `['b']`:

```php
if (preg_match('/^|b/', $text, $m, 0, $offset)) {
    /** @psalm-trace $m */
}
```

```
$m: list{''|'b'}
```

`PREG_OFFSET_CAPTURE` and `PREG_UNMATCHED_AS_NULL` are read:

```php
if (preg_match('/(\w+)@(\w+)?/', $text, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) {
    /** @psalm-trace $m */
}
```

```
$m: list{list{non-falsy-string, int<0, max>}, list{non-empty-string, int<0, max>}, list{non-empty-string|null, int<-1, max>}}
```

`preg_match_all()` writes its shape whenever it returns an int, `0`
included. It returns `false` and leaves `[]` for an offset past the subject,
and for a match that ends before it starts (`\K` in a lookahead): the plugin
types the call only for a pattern without `\K` and an offset absent or a
constant ≤ 0 (PHP counts a negative offset back from the end of the
subject, and from its start once that reaches past it).

```php
preg_match_all('/#([a-z]+)/', $text, $m);
/** @psalm-trace $m */

preg_match_all('/#([a-z]+)(?::(\d+))?/', $text, $sets, PREG_SET_ORDER);
/** @psalm-trace $sets */
```

```
$m: list{list<non-falsy-string>, list<non-falsy-string>}
$sets: list<list{0: non-falsy-string, 1: non-falsy-string, 2?: non-empty-string}>
```

Where `preg_match_all()` returned a count of 1 or more, every list holds
that many entries: none is empty. The marks under `MARK` sit only under the
matches that set one, so their array may still be empty. The call is read
from the forms `preg_match()` is read from (see "Where `preg_match()` is
narrowed"); Psalm reports the bare call as a `RiskyTruthyFalsyComparison`,
and a cast to `bool` reads the same:

```php
if ((bool) preg_match_all('/#([a-z]+)/', $text, $m)) {
    /** @psalm-trace $m */
}
```

```
$m: list{non-empty-list<non-falsy-string>, non-empty-list<non-falsy-string>}
```

### The callback of `preg_replace_callback()`

The callback receives what `preg_match()` writes on a match, the flags of the
call included: its parameter takes the shape of the pattern. Psalm types an
untyped closure parameter from it, and narrows an `array` one.

```php
preg_replace_callback('/#([a-z]+)(?::(\d+))?/', static function (array $m): string {
    /** @psalm-trace $m */

    return $m[1];
}, $text);
```

```
$m: list{0: non-falsy-string, 1: non-falsy-string, 2?: non-empty-string}
```

The call scans the subject, and a scan tries again at the same place after
an empty match without letting it be empty: a zero-width first branch does
not win its matches. `preg_replace_callback('/^|b/', $callback, 'b')` calls
`$callback([''])`, then `$callback(['b'])`, and the parameter is
`list{''|'b'}`. The same holds for each list of `preg_match_all()`.

The pattern and the flags must be constant: a literal, a constant, a variable
holding one literal, or a pattern built with `preg_quote()`. Psalm reads the
parameters before the arguments, so the plugin reads only arguments that
write nothing (a call to anything but `preg_quote()`, an assignment, are left
to Psalm). An array of patterns, and `preg_replace_callback_array()`, keep
Psalm's type. From Psalm 7.7 on, Psalm types the callback from the flags
itself: the plugin is asked first, and a call it leaves to Psalm gets Psalm's
type, `string|null` under `PREG_UNMATCHED_AS_NULL` for instance. From 7.59.1
on, the callback of an array of patterns, called without flags, takes
`array{0: string, ...<array-key, string>}`.

### `preg_split()`

Under `PREG_SPLIT_NO_EMPTY` the pieces are `non-empty-string`, and under
`PREG_SPLIT_OFFSET_CAPTURE` each is a `list{string, int<0, max>}` pair;
without `PREG_SPLIT_NO_EMPTY` there is always one piece at least, the whole
subject when the pattern never matches. Psalm's stub says only the first of
these, for the default flags:

```php
$words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY);
$pieces = preg_split('/,/', $text, -1, PREG_SPLIT_OFFSET_CAPTURE);
/** @psalm-trace $words */
/** @psalm-trace $pieces */
```

```
$words: false|list<non-empty-string>
$pieces: false|non-empty-list<list{string, int<0, max>}>
```

The `false` of a failed call stays, ignored as Psalm's stub ignores it. The
flags must be one constant. `preg_grep()`, `preg_replace()` and
`preg_filter()` keep Psalm's types, which already follow the subject's.

### Where `preg_match()` is narrowed

In the branch where `preg_match()` returned 1, `$matches` is the shape; in the
branch where it did not, `[]`. Psalm reads that branch from:

- `if (preg_match(…))`, and the code after `if (!preg_match(…)) { return …; }`;
- a ternary, `preg_match(…) ? $m[1] : null`;
- `&&` and `||`, `(bool) preg_match(…)`, and `if ($found = preg_match(…))`.

Outside the checked branch, `$matches` keeps Psalm's own type: the plugin
does not change what an unchecked read of `$matches` costs.

No branch is read from these, and `$matches` keeps Psalm's own type in them:
a call compared with anything (`1 === preg_match(…)`,
`preg_match(…) !== false`, `false === preg_match(…)`, `preg_match(…) > 0`),
`@preg_match(…)`, which Psalm 7.58 and later may read themselves (below),
`$ok = preg_match(…); if ($ok)`, and a `$matches` that is
not a variable, as `$this->matches`. Psalm reads a plugin's condition only
from a call that is the condition itself or its negation: this is a limit of
Psalm. It also reads it through a comparison with `true` or `false`, as if
the call returned a boolean; `preg_match()` returns `0` when nothing
matches, so `preg_match(…) !== false` holds on a call that left `[]`, and
the plugin drops its condition from every comparison, in an arm of
`match (true)` as in an `if`.

Nor is a branch read where it would speak of another value than the one
`$matches` holds. A call on the left of a `&&` or a `||` whose right operand
writes the variable again keeps no condition: in
`preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m)`, `$m` is
typed from the right call alone, since the right one never ran where the
left one was false. The right operand writes what it assigns or increments,
the `$matches` or `$count` of a `preg_*` call, and the variables a closure
takes by reference; `extract()`, `eval`, an `include` and an assignment to a
variable variable, `$$name = …`, may write any variable. A function written
in the operand writes its own variables: its `$m` is not the one of the
condition. Where `if ($found = preg_match(…))` is false, and in the
body of `if (!($found = preg_match(…)))`, `$matches` keeps Psalm's type on
every release. A loop body that changes its pattern is read again by Psalm
with the pattern holding either value: `$matches` keeps Psalm's type there.

A loop ends where its condition is false, and past it `$matches` holds what
the call left there: `[]` past `while (preg_match(…))` and past a `for` of
that condition, the shape past `while (!preg_match(…))`. Where the call does
not decide alone, as in `while (preg_match(…) && $i < 2)`, in a loop a
`break` may leave, or in a loop written inside a `try` statement, which a
throw may leave with what its body held, `$matches` is never one of the two
alone past the loop: it is `[]` beside the shape,
`array<never, never>|list{'x', 'x'}` for `/(x)/`; the two as one list every
key of which may be missing, `list{0?: 'a'|'ab', 1?: 'a', 2?: 'b'}` for
`/(a)(b)?/`, as Psalm writes `[]` beside a list one key of which is
optional already, and on some releases up to 7.29 beside any shape; or
Psalm's `array<array-key, string>`, which holds both. The plugin leaves
Psalm's type out where the call comes first in the condition, what follows
it only reads, compares or counts, as `$i < 2`, `isset($m[1])` or `++$i`,
and nothing else leaves the loop. Where a function is called after it, as in
`while (preg_match(…) && $check($s))`, or a `break` may leave the loop,
Psalm's type stays beside the two, and Psalm 7.48 and later keep
`array<array-key, string>` there. Inside the body, the
condition held, and `$matches` is the shape on Psalm 7.9, 7.10, and 7.30
and later; it keeps Psalm's type on the other releases. Psalm 7.22 and
earlier hold a variable first written in the condition of a `while` or a
`for` for undefined past the loop, with or without the plugin.

A throw leaves a `try` with what `$matches` held where it was thrown.
Psalm 7.38 and earlier give a `catch` and a `finally` what a variable held
before the `try` and at its end, never at the throw: after
`try { if (preg_match('/(x)/', $s, $m)) { throw …; } } catch (…) { … }`,
the end of the `try` holds `[]`, where PHP has `['x', 'x']` in the `catch`.
So a `catch` and a `finally` start with every type a call of the `try` gave
`$matches`, the shape beside `[]`: `array<never, never>|list{'x', 'x'}|null`
for the `$m = null` the `try` started from, `list{0?: 'x', 1?: 'x'}|null` up
to 7.29. A throw in a `catch` reaches the `finally` of its `try` as well,
and past a `try` whose `catch` is empty `$matches` holds the same. Inside
the `try`, and past it where no throw left it, the call keeps its shape.
Psalm 7.39 and later read the types at the throw themselves.

A closure that takes `$matches` by reference leaves it with what it held
where the closure returned or threw. Psalm 7.34 and earlier give the scope
what the body ends with alone: after
`(function () use ($s, &$m) { if (preg_match('/(x)/', $s, $m)) { throw …; } })()`
in a `try`, the `catch` read `array<never, never>|null` (`null` on 7.29),
where PHP has `['x', 'x']`; Psalm 6 reads no `return` there either, and
past a closure that returns where the call matched, the scope read `[]`.
Past a closure whose body returns or throws, `$matches` holds every type a
call of the body gave it, the shape beside `[]`; a closure that neither
returns nor throws leaves what its body ends with. Psalm 7.35 and later
read the types where the closure returns or throws themselves.

Psalm 7.11 to 7.29 do not read the condition a plugin sets on a
`preg_match()` call, so the plugin hands it to Psalm through the cache Psalm
reads a condition from. Psalm reads a few forms without that cache, and
there `$matches` keeps Psalm's type on 7.11 to 7.29, where Psalm 7.10 and
earlier, and 7.30 and later, narrow it: a condition inside a `case` of a
`switch`, or in a function written there, since Psalm keeps no such cache
while it reads a `switch`; and a whole `||` or `&&` negated, as
`if (!(!preg_match(…) || $x))`. Where the call returned 0, a pattern
anchored at both ends from which Psalm itself learns which characters the
subject holds, as `/^(\d+)$/D`, also leaves `$matches` with Psalm's type
rather than `[]` on 7.11 to 7.29.

Psalm 7.30 and later read the condition of a call that types `$matches`
from the plugin's assertions alone, and no longer from their own reading of
the pattern: the plugin sets that reading beside its own, so that the
subject of a pattern anchored at both ends is still cleared of the taints
the pattern rules out. Where Psalm's reading speaks of a value no argument
holds, as the subject of `preg_match('/^(\d+)$/D', (string) $id, $m)`, the
plugin sets no condition where the call returned 0, and `$matches` keeps
Psalm's type there.

Psalm 7.39 and later type `$matches` from the groups of a literal pattern
themselves: they count the groups and know nothing of their text,
`list{0: non-empty-string, 1: non-empty-string, 2?: non-empty-string}` for
`/(a)(b)?/` whatever `maxShapedArraySize`, and a named group makes no list:
`/(?<year>\d{4})-(\d\d)/` gives
`array{0: non-empty-string, 1: non-empty-string, 2: non-empty-string, year: non-empty-string}`.
That reading comes ahead of the plugin's shape, and the plugin leaves it out
wherever it writes the condition of a call. Where the plugin types
`$matches`, the type is its shape alone on every release,
`list{0: 'a'|'ab', 1: 'a', 2?: 'b'}` for `/(a)(b)?/`. Where it types
nothing, as after `1 === preg_match(…)` or `preg_match(…) == true`, and for
a shape of more keys than `maxShapedArraySize`, `$matches` keeps the stub's
`array<array-key, string>`. Psalm still types it from the groups where
the plugin does not reach, as past `while (1 === preg_match(…))` from 7.39
to 7.47, where its list stands although the call that ended the loop left
`[]`, for `1 === preg_match(…)` in the body of a `switch`, and past a
condition of two compared calls (below). Psalm 7.58 and later also read a
silenced call through its `@`,
as in `if (@preg_match(…))`, unless the call reads an array element or a
property, `@preg_match(…, $row['name'], $m)`.

Psalm 7.23 to 7.29 drop the false branch of such a condition once the if
is behind: after `if (preg_match('/(a)(b)?/', $s, $m)) { … }`, `$m` is the
shape alone, `list{0: 'a'|'ab', 1: 'a', 2?: 'b'}`, where Psalm 7.22 and
earlier give `list{0?: 'a'|'ab', 1?: 'a', 2?: 'b'}`: in each branch the
type is right, and the merge keeps the true one. The same holds for any
function that asserts a shape where it returns true and the empty array
where it returns false. Psalm 7.30 and later keep both branches apart,
`array<never, never>|list{'x', 'x'}` for `/(x)/`, but for a list one key of
which is optional already, which they write as 7.22 does.

Two calls may write the same variable in one condition. A `&&` or a `||`
that is returned, assigned or passed as an argument is read the same way.

- Neither call is compared. Where one path alone leaves the condition,
  `$m` is what that path left: past
  `if (preg_match(…) || preg_match(…)) { return; }`, both calls failed, and
  `$m` is `array<never, never>`. Past the `&&` below, either call may have
  been the last to write `$m`, which is `array<array-key, string>` on every
  release.

  ```php
  if (preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m)) {
      return;
  }

  /** @psalm-trace $m */
  ```

  ```
  $m: array<array-key, string>
  ```

- The left call is compared with 1, or loosely with `true` or `false`:
  Psalm 7.39 reads such a call itself, and from 7.39 on the plugin types
  nothing from the right call. Inside the `if`, `$m` is
  `array<array-key, string>`, where Psalm 7.38 and earlier give the right
  call's shape, `list{0: 'a'|'ab', 1: 'a', 2?: 'b'}`. Beside any other
  comparison, as `preg_match(…) > 0`, the right call keeps its shape on
  every release.

  ```php
  if (1 === preg_match('/(x)/', $s, $m) && preg_match('/(a)(b)?/', $t, $m)) {
      /** @psalm-trace $m */
  }
  ```

  ```
  $m: array<array-key, string>
  ```

- Both calls are compared: the plugin types neither. Past the condition,
  Psalm 7.39 types `$m` from the right call alone, although the left one
  may have emptied it: that type is Psalm's, and can be wrong there with
  or without the plugin. Psalm 7.38 and earlier give
  `array<array-key, string>`.

  ```php
  if (1 === preg_match('/(x)/', $s, $m) && 1 !== preg_match('/(a)(b)?/', $t, $m)) {
      return;
  }

  /** @psalm-trace $m */
  ```

  ```
  $m: list{0: non-empty-string, 1: non-empty-string, 2?: non-empty-string}
  ```

- A call is silenced and not compared. From 7.58 on, Psalm reads it through
  its `@`: past `if (@preg_match(…) && !preg_match(…)) { return; }`, the type
  of `$m` says that a call matched, where the first one may have left `[]`.
  It is wrong there with or without the plugin: give each call its own
  variable.

### The subject of `preg_match()`

Where `preg_match()` returned 1, a `string` subject is narrowed: to
`non-empty-string` when the pattern never matches `''`, to
`non-falsy-string` when it matches neither `''` nor `'0'`. The plugin asks
the PHP running Psalm, from every offset the call may start at: `/a+/`,
`/ab/` and `/(?<=a)/` make a `non-falsy-string`, `/\d/` a
`non-empty-string`, and `/x*/`, which matches `''`, leaves a `string`.

```php
function order_id(string $input): string
{
    if (!preg_match('/^\d+$/', $input)) {
        throw new InvalidArgumentException('Not an order id.');
    }

    /** @psalm-trace $input */

    return $input;
}

function slug(string $input): void
{
    $slug = preg_match('/^[a-z]+(?:-[a-z]+)*$/', $input) ? $input : null;

    /** @psalm-trace $slug */
}
```

```
$input: non-empty-string
$slug: non-falsy-string|null
```

Where the call did not return 1, the subject keeps its type. No
`numeric-string` either, for the reason the groups of digits have none:
`/^\d+$/` makes a `non-empty-string`.

A pattern anchored at both ends may match only a few strings. Up to 16 of
them, each below `maxStringLength` bytes, the subject is one of them; the
plugin reads them from the pattern's automaton (`php-regex/regex-automata`),
and each one is matched by the PHP running Psalm before it is used:

```php
function answer(string $input): bool
{
    if (!preg_match('/^(?:yes|no)$/', $input)) {
        throw new InvalidArgumentException('Answer yes or no.');
    }

    /** @psalm-trace $input */

    return 'yes' === $input;
}
```

```
$input: 'no'|'no\n'|'yes'|'yes\n'
```

`$` matches before a final `"\n"` too, so `"yes\n"` is among them;
`/^(?:yes|no)$/D` or `/^(?:yes|no)\z/` leaves it out. Psalm 7.20 and later
print the same type as `"no\n"|"yes\n"|'no'|'yes'`. Under `/iu`, the
strings follow Unicode case folding: `/^(?:ok)$/Diu` matches six, `k` folding
with U+212A KELVIN SIGN. The strings are read only from offset 0, a call with
no offset argument. A subject that holds literals already keeps them: where
the call is false, Psalm would take the strings out of it, and a match error
(a backtrack limit the runtime lowered) returns `false` on them too. Without
`/u`, PHP builds PCRE's character tables from the locale `setlocale()` sets:
after `setlocale(LC_CTYPE, 'fr_FR.ISO8859-1')`, `preg_match('/^\w$/', "\xE9")`
returns 1. A caseless part, a shorthand class, a POSIX class or `\b` without
`/u` leaves the subject the facts of its pattern.

A group reads its literals the same way, through alternations and bounded
repeats: `(a{1,3})` holds `'a'|'aa'|'aaa'`.

The subject is narrowed on a call that does not type `$matches`. Psalm reads
a false condition as the negation of what holds where it is true; on two
variables that negation says nothing of either, and `$matches` would lose
its `[]`. A subject that may be another type than `string` (PHP reads an
`int` as a string) or that is read from the `$matches` variable is left as
it is, and so is every form the previous section lists.

### Patterns built with `preg_quote()`

`preg_quote()` of literals is the literal it returns:
`preg_quote('1+1=2')` is `'1\+1\=2'` to Psalm, and a pattern concatenated
from literals and such calls is a literal, typed, narrowed and validated as
any other.

`preg_quote()` of a text the analysis does not know escapes every character
that means something in a pattern: where the pattern reads the text as
literal characters, it adds no group. Where `preg_match()` returned 1,
`$matches` is then the shape of the rest of the pattern, the text read as any
string:

```php
function ticket(string $prefix, string $input): ?int
{
    if (!preg_match('/^' . preg_quote($prefix, '/') . '-(\d+)$/', $input, $m)) {
        return null;
    }

    /** @psalm-trace $m */

    return (int) $m[1];
}
```

```
$m: list{non-falsy-string, non-empty-string}
```

The text is not read as literal characters everywhere, and there the call is
left to Psalm: in a class (`'/[' . preg_quote($x) . ']/'`), in braces, where
digits make a quantifier, after a `\` or a `(?`, which it would continue,
after `\Q`, where a quoted `\E` ends the quoting, and before a quantifier,
which an empty text leaves to what precedes it (`'/(a)' . preg_quote($x) . '{0}/'`).
Where the call did not return 1, `$matches` keeps Psalm's type: a text
holding the delimiter, which `preg_quote()` escapes only when it is given,
makes the pattern fail to compile, and the call then leaves `$matches` as it
was. The pattern is never reported, nor is the subject narrowed: the plugin
does not know it. Only `preg_match()` reads such a pattern;
`preg_match_all()` writes its shape only for a pattern that compiles.

### What the plugin leaves to Psalm

- A pattern or flags without one constant value: a parameter, a variable that
  may hold one of two literals, a concatenation with anything but literals
  and `preg_quote()`. A constant, a class constant and a variable holding one
  literal are read.
- A pattern of `maxStringLength` bytes or more (1000 by default, an attribute
  of `<psalm>`): Psalm does not keep it as a literal.
- A call that unpacks its arguments, `preg_match(...$args)`.
- An unqualified `preg_match()` in a namespace that declares its own
  `preg_match()`: the call reaches that function, as in PHP.
- A pattern the PHP running Psalm does not compile, or the target PHP refuses
  (the second is reported): it leaves `$matches` as it was, so no branch can
  say what it holds.
- A pattern past the library's length limit (100,000 bytes,
  `ParserOptions::DEFAULT_MAX_PATTERN_LENGTH`): neither typed nor reported.
- A shape of more keys than `maxShapedArraySize`: Psalm keeps no such shape.
- A `preg_match_all()` call whose pattern holds `\K`, or whose offset is not
  a constant ≤ 0: it may return `false` and leave `[]`.
- `preg_match_all()` compared with anything, as `preg_match_all(…) > 0`: no
  success is read from it.
- The callbacks of `preg_replace_callback_array()`, and the results of
  `preg_grep()`, `preg_replace()` and `preg_filter()`.

The plugin keeps the stubs Psalm describes the `preg_*` functions with: their
purity, parameter checks and taint flows stay, and a type the plugin narrows
keeps the data flow of Psalm's.

### Compared with the PHPStan extension

The plugin reads the same facts of a pattern as the
[PHPStan extension](phpstan.md), and says less in two places:

- A group of digits is never a `numeric-string`. For
  `/^(\d+)-(?<y>\d+)?$/`, PHPStan types `$matches` as
  `array{0: non-falsy-string, 1: numeric-string, y?: numeric-string, 2?: numeric-string}`,
  the plugin as
  `array{0: non-falsy-string, 1: non-empty-string, 2?: non-empty-string, y?: non-empty-string}`.
  Psalm's type combiner reads `numeric-string|'none'` as `numeric-string`, so
  with a `numeric-string` group Psalm would type
  `preg_match(…) ? $m[1] : 'none'` as a `numeric-string` and reject
  `'none' === $v`.
- A replacement of `preg_replace()` or `preg_filter()` that refers to a group
  the pattern does not have is not reported.
  `preg_replace('/(a)/', '[$2]', 'xay')` returns `'x[]y'`: PHP replaces `$2`
  with nothing. The PHPStan extension reports it as
  `regex.replacement.undefinedGroup`.

## Invalid patterns

The constant pattern of every `preg_*` call is validated: `preg_match()`,
`preg_match_all()`, `preg_replace()` and `preg_replace_callback()` (each
pattern of an array too), the keys of `preg_replace_callback_array()`,
`preg_split()`, `preg_grep()` and `preg_filter()`. In `app/broken.php`:

```php
<?php

function broken(string $text): ?string
{
    return preg_replace('/(?<n>a)(?<n>b)/', '', $text);
}
```

```
ERROR: InvalidRegexPattern - app/broken.php:5:25 - Regex pattern is invalid for PHP 8.4 with PCRE2 10.44: Duplicate group name "n" at position 12 (offset 12).
```

`InvalidRegexPattern` is a plugin issue, configured and suppressed as any
other:

```xml
<issueHandlers>
    <PluginIssue name="InvalidRegexPattern" errorLevel="info"/>
</issueHandlers>
```

```php
/** @psalm-suppress InvalidRegexPattern */
```

## ReDoS findings

With `<redos>true</redos>`, the plugin also reports the
[ReDoS findings](phpstan.md#redos-findings) of the PHPStan extension, from
the same analysis and in the same words. The analysis is the expensive check,
so it is off unless asked for, as in PHPStan:

```xml
<plugins>
    <pluginClass class="PHPRegex\Psalm\Plugin">
        <redos>true</redos>
        <redosThreshold>medium</redosThreshold>
    </pluginClass>
</plugins>
```

`<redos>` takes `true` or `false`. `<redosThreshold>` takes `low`, `medium`,
`high` or `critical`, `high` when unset, as everywhere else (see
[the ReDoS guide](redos.md)). A value the plugin cannot read stops Psalm before
it reads any file.

A pattern one attempt of which backtracks at or above the threshold is
`RegexRedos`, the extension's `regex.lint.redos`. Its message is the extension's,
`Exponential backtracking (ReDoS): <pattern>`, `Polynomial backtracking (ReDoS): <pattern>`
or `Potential backtracking (ReDoS): <pattern>`, followed by what the extension
prints in its tip: the severity and how it was reached, the attack, and a
proven repair. In `app/Validator.php`:

```php
<?php

function words(string $value): bool
{
    return 1 === preg_match('/^(\w+\s?)+$/', $value);
}
```

```
ERROR: RegexRedos - app/Validator.php:5:29 - Exponential backtracking (ReDoS): /^(\w+\s?)+$/. Severity: critical, exponential (proven). Attack: "0" x n . "!"
```

A pattern one attempt of which is proven linear while its unanchored search
is quadratic in PCRE2's interpreter is `RegexRedosSearch`, the extension's
`regex.lint.redos.search`: `Quadratic search (ReDoS): <pattern>`, followed by what
the cost means and its attack (see
[the cost of an unanchored search](../reference/redos-analysis.md#the-cost-of-an-unanchored-search)).
It is `medium`, so `<redosThreshold>medium</redosThreshold>` or `low` shows it.
So is the cost of the loop of `preg_match_all()`, `preg_replace()`,
`preg_filter()`, `preg_replace_callback()`, `preg_replace_callback_array()`
and `preg_split()`, which PHP retries after each empty match, on a pattern
whose `preg_match()` search stops there (see
[the search of the functions that look for every match](../reference/redos-analysis.md#the-search-of-the-functions-that-look-for-every-match)).
The message then names the function. A `preg_match()` call of that pattern is
not reported, and neither is a call whose limit, as its type says, bounds the
matches. In `app/Fields.php`:

```php
<?php

$fields = preg_split('/(?:[^,]*,)?/', $line);
```

```
ERROR: RegexRedosSearch - app/Fields.php:3:22 - Quadratic search (ReDoS): /(?:[^,]*,)?/. Quadratic search after an empty match: one attempt is linear (proven), but preg_split() finds an empty match at each position of the run and, as PHP does after every empty match, tries that position again for a non-empty one, which reads to the end of the run; PHP runs that retry in PCRE2's interpreter, whatever pcre.jit. Severity: MEDIUM. Attack: "!" x n. pcre.backtrack_limit does not stop it: the limit counts each call apart. preg_match() and preg_grep() stop at the first match and make no such retry. Make every match read at least one character, or bound the length of the run; ^ or \A before every alternative stops it, \G and the A modifier do not.
```

Each issue points at the pattern: the argument, the element of an array of
patterns, or the key of `preg_replace_callback_array()`. A call whose subject
Psalm knows to be constant, a literal or an array of literals, is not
reported: it backtracks the same way on every run, or never, so no input can
turn it into an attack. A pattern the target refuses is reported as
`InvalidRegexPattern` alone, and one the PHP running Psalm does not compile is
not analysed. The pattern is judged for the lowest version the call is judged
for, under its guards and markers.

Both are plugin issues, set and suppressed as any other, by name:

```xml
<issueHandlers>
    <PluginIssue name="RegexRedosSearch" errorLevel="suppress"/>
</issueHandlers>
```

The names stay for all of 2.x. Which patterns are reported is not frozen:
when the analysis improves, a finding may appear, disappear or change class,
and a Psalm baseline may need regenerating.

## Wrapper libraries

A pattern passed to a static method of a wrapper library is validated, and
checked for ReDoS under `<redos>true</redos>`, as one passed to the `preg_*`
function the method runs, at the argument the library takes it:
`Preg::match()` of composer/pcre, `Strings::match()` of nette/utils (the
pattern second), `Regex::match()` of spatie/regex, `Str::isMatch()` of
Laravel, `Assert::regex()` of webmozart/assert and `Assertion::regex()` of
beberlei/assert (the pattern second), and PHPUnit's assertions called as
`PHPUnit\Framework\Assert::assertMatchesRegularExpression()`. They are the
presets `regex lint` reads under `extraction.interop`
([CLI guide](cli.md#patterns-behind-a-wrapper)) and the PHPStan extension
reads ([Wrapper libraries](phpstan.md#wrapper-libraries)), every one of them.
The class is the one Psalm resolved, an aliased import included; a method of
another class with the same name is not read. In `app/Slug.php`:

```php
<?php

use Composer\Pcre\Preg;

function slug(string $title): string
{
    return Preg::replace('/(?<word>\w+)(?<word>-)/', '$1', $title);
}
```

```
ERROR: InvalidRegexPattern - app/Slug.php:7:26 - Regex pattern is invalid for PHP 8.4 with PCRE2 10.44: Duplicate group name "word" at position 20 (offset 20).
```

The issues are those of a `preg_*` call, with its messages: `InvalidRegexPattern`
on the pattern, each pattern of an array written at the call, the keys of the
map `Preg::replaceCallbackArray()` takes; `RegexRedos` and `RegexRedosSearch`
under `<redos>`. A method that looks for every match is priced as the function
it runs, `Preg::matchAll()` as `preg_match_all()`, `Strings::split()` as
`preg_split()`, `Str::replaceMatches()` as `preg_replace()`, or as
`preg_replace_callback()` when its replacement is a closure; a limit the call
gives, as its type says, bounds the loop.

Three things are read from the call as the library reads them:

- nette/utils appends `u` to its patterns under `utf8: true`: the pattern is
  judged with it, `Strings::match($s, '/\x{100}/', utf8: true)` is valid where
  `Strings::match($s, '/\x{100}/')` is not. A `utf8` argument whose type is
  neither `true` nor `false` leaves the pattern unknown: nothing is reported.
- `Strings::replace()` takes its patterns from the keys of an array whose
  first key is a string, when the replacement is a string or left out, and
  from its values when the replacement is a closure, an object or an array.
  A replacement that may be either leaves the array unread.
- `Strings::matchAll()` runs the loop of `preg_match_all()` when `lazy` is
  left out or `false`. Under `lazy: true` the call is read as `regex lint`
  reads it, and a `lazy` whose type says neither names no loop.

The plugin reads less of a wrapper than of a `preg_*` call:

- Nothing is typed: what a wrapper returns, and what it writes in `$matches`,
  is its library's to say.
- The subject is not told apart, so a constant subject does not quiet a ReDoS
  finding as it does in `preg_match()`.
- Static calls only. An assertion called on the test case,
  `$this->assertMatchesRegularExpression()` or `self::…`, `new Regex(...)` and
  `#[Assert\Regex(...)]` of the `symfony-validator` preset,
  `new RegexIterator()` and `filter_var()` are read by `regex lint`, not by
  the plugin.
- A class Psalm does not know is not read: Psalm analyses no argument of such
  a call, and reports `UndefinedClass` there.

## The PHP version judged

Patterns are judged for the PHP version Psalm analyses for (below 7.3, see
below). That version, and each version a guard or a marker keeps, gets its
PCRE2 in this order, the [order of every entry point](cli.md#target-php-and-pcre2):

1. `<pcreVersion>`, else the release `composer.json` in Psalm's base directory` pins in `config.platform.lib-pcre`
   (`"10.42"`, or `"10.42.0"` as Composer spells it). A pin is used as is,
   older or newer than the one that PHP bundles;
2. the PCRE2 of the PHP running Psalm, when the version judged is its minor version:
   on a PHP 8.4.27 that links 10.49, PHP 8.4 is judged with 10.49;
3. the PCRE2 that PHP bundles: 10.32 for PHP 7.3, 10.33 for 7.4, 10.35 for
   8.0, 10.39 for 8.1, 10.40 for 8.2, 10.42 for 8.3, 10.44 for 8.4 and 8.5.

Two options of the plugin override the version and the release, and a third
names the locale:

```xml
<plugins>
    <pluginClass class="PHPRegex\Psalm\Plugin">
        <phpVersion>8.2</phpVersion>
        <pcreVersion>10.40</pcreVersion>
        <locale>tr_TR.UTF-8</locale>
    </pluginClass>
</plugins>
```

`<phpVersion>` takes a version (`8.2`), a `PHP_VERSION_ID` (`80200`),
`runtime`, the PHP running Psalm and the PCRE2 it links, or a Composer
constraint (`>=8.1`, `^8.1 <8.5`, `8.1 - 8.6`) for a library that installs on
several PHP versions (see [Several PHP versions](#several-php-versions)). In
the XML, `<` and `>` are escaped: `&lt;` and `&gt;`, `&gt;=8.1` for `>=8.1`
(`&lt;` is required, `>` alone is accepted). `<pcreVersion>`
takes a PCRE2 release, for a PHP linked against another PCRE2 than the one it
bundles. A `config.platform.lib-pcre` that names no release stops Psalm.
A `(?(VERSION>=10.45)...)` condition in a pattern is read as the target's
PCRE2 release reads it, keeping only the arm that release takes.
`<locale>` takes the `LC_CTYPE` locale the patterns run under, the
one of the PHP running Psalm by default: its character tables decide the size
of a few classes (see
[Which locale judges a pattern](../concepts/pcre.md#which-locale-judges-a-pattern)).
A value the plugin cannot read, or a locale this machine cannot set, stops
Psalm before it reads any file.

The target follows the rules of [`regex lint`](cli.md#target-php-and-pcre2): PHP
7.2 and earlier ship PCRE1, which the library does not judge. A
`<phpVersion>` below 7.3 stops Psalm before it reads any file, and a PHP below
7.3 Psalm was told to analyse for, by `--php-version` or `phpVersion` in
`psalm.xml`, stops it at the first `preg_*()` call, with the error the lint
gives:

```text
<phpVersion> names PHP 7.2: PHP 7.2 and earlier ship PCRE1, which this library does not judge. Name a PHP version of 7.3 or later to judge for.
```

When Psalm read its PHP from `composer.json`, the plugin reads `composer.json`
as the lint does: a `require.php` that also allows 7.3 or later, `>=7.1 <7.3 ||
^8.0` for one, is judged from the lowest PHP on PCRE2 it allows, 8.0 there;
one that allows none is refused. Psalm shows no note.

With `<phpVersion>8.2</phpVersion>`, Psalm running on PHP 8.4 reports the
`(?a…)` options PCRE2 10.43 added, in `app/numbers.php`:

```php
<?php

function is_ascii_number(string $input): bool
{
    return 1 === preg_match('/^(?aD)\d+$/u', $input);
}
```

```
ERROR: InvalidRegexPattern - app/numbers.php:5:29 - Regex pattern is invalid for PHP 8.2 with PCRE2 10.40: Invalid group modifier syntax at position 3 (offset 3).
```

When Psalm analyses for a PHP older than 8.2, a pattern with the `n` modifier,
which PHP reads from 8.2 only, is not typed, and is reported as
`InvalidRegexPattern`.

### Several PHP versions

A single version is exact: `<phpVersion>8.1</phpVersion>` judges PHP 8.1
alone, and so does Psalm's own PHP version, read from `composer.json` or not.
The plugin never reads `require.php` as a range. To judge every PHP a library
installs on, name the range:

```xml
<pluginClass class="PHPRegex\Psalm\Plugin">
    <phpVersion>&gt;=8.1</phpVersion>
</pluginClass>
```

The range is judged as given, whatever PHP Psalm analyses for, at the
versions [`regex lint`](cli.md#several-php-versions) judges: from its lowest
PHP on PCRE2, then at every later PHP where a rule of the library changes
that the range allows. Only a refusal is reported: the lint's warning that a
later PHP reads a pattern otherwise is not. A pattern PHP 8.1 compiles and
PHP 8.5 refuses is reported for PHP 8.5, in `app/keep.php`:

```php
<?php

function after_a(string $s): bool
{
    return 1 === preg_match('/(?<=a\Kb)c/', $s);
}
```

```
ERROR: InvalidRegexPattern - app/keep.php:5:29 - Regex pattern is invalid for PHP 8.5 with PCRE2 10.44: \K is not allowed in a lookaround from PHP 8.5, which compiles without PCRE2_EXTRA_ALLOW_LOOKAROUND_BSK (offset 10).
```

`^8.1 &lt;8.5` (`^8.1 <8.5` once the XML is read) or `8.1 - 8.4` stop before
PHP 8.5 and report nothing there. A
range that starts above the last version the library knows a rule change
at, `>8.6` for one, is judged at its lowest version alone. The types of
`$matches` are those of the lowest version.

A constraint with no lowest version (`<8.4`), one that names a
`PHP_VERSION_ID` (`>=80100`), or `*` stops Psalm before it reads any file.
So does a range that allows no PHP on PCRE2, in the lint's words:

```text
<phpVersion> allows PHP 7.1: PHP 7.2 and earlier ship PCRE1, which this library does not judge. Name a PHP version of 7.3 or later to judge for.
```

A range that also allows 7.3 or later, `^7.1 || ^8.0` for one, is judged
from the lowest PHP on PCRE2 it allows. Psalm shows no note.

### Code that runs on some PHP versions only

A call under a guard on `PHP_VERSION_ID`, or under `@regex-target`, is
judged for the versions they keep of the series Psalm analyses for, or of the
range `<phpVersion>` names. The
plugin reads the guards from the file as `regex lint` reads them with
`nikic/php-parser` (see
[the CLI guide](cli.md#code-that-runs-on-some-php-versions-only)): with
`<phpVersion>8.2</phpVersion>`, a call under `if (PHP_VERSION_ID >= 80205)` is
judged for PHP 8.2.5, and one under `if (PHP_VERSION_ID >= 80400)`, or after
`if (PHP_VERSION_ID < 80400) { return; }`, runs on no version of that series
and is not judged.

```php
if (PHP_VERSION_ID >= 80400) {
    preg_match('/^(?aD)\d+$/u', $input);   // not judged for PHP 8.2
}
```

It does not read Psalm's own narrowing of the constant: Psalm narrows it
under `function_exists('array_find')` too, to PHP 8.4 and later, a polyfill
loaded or not, and a call such a check holds is judged for the whole series.
A file PHP cannot parse holds no guard the plugin reads.

The marker reads as for `regex lint`: with `<phpVersion>8.2</phpVersion>`,
`// @regex-target php>=8.2.5` judges the call for PHP 8.2.5. A guard and a
marker on one call both apply: the versions judged are those both keep. A marker that keeps none of that series, `php>=8.4` there, is
reported as `InvalidRegexTarget` on the marker, and its call is not judged;
so is a marker whose constraint cannot be read, and its call is judged as if
it held none. The types of `$matches` stay those of the PHP Psalm analyses
for.

The characters a Unicode class matches, which the plugin reads from the
running PCRE2 to type a subject, are kept in Psalm's cache directory, in
`php-regex/`, for the next run and the other threads: `--clear-cache`
removes them, and `--no-cache` keeps none. The other cases of the characters
a class writes under `i` are not kept: each run asks for them, in less than
a millisecond for most classes.

## Adopting the plugin

The narrower types may show code that reads a key the pattern never writes,
as in `app/release.php`:

```php
<?php

function patch(string $tag): string
{
    if (preg_match('/^v(\d+)\.(\d+)$/', $tag, $m)) {
        return $m[3];
    }

    return '';
}
```

```
ERROR: InvalidArrayOffset - app/release.php:6:16 - Cannot access value on variable $m using offset value of '3', expecting 0, 1 or 2 (see https://psalm.dev/115)
ERROR: MixedReturnStatement - app/release.php:6:16 - Could not infer a return type (see https://psalm.dev/138)
```

On an existing project, record what the plugin finds in a baseline and fix
it over time:

```bash
vendor/bin/psalm --set-baseline=psalm-baseline.xml
```

A minor release may type a pattern more narrowly than the one before, which
may require regenerating the baseline; its CHANGELOG says so. The `Plugin`
class, the `InvalidRegexPattern`, `InvalidRegexTarget`, `RegexRedos` and
`RegexRedosSearch` names and the options (`<phpVersion>`, `<pcreVersion>`,
`<locale>`, `<redos>`, `<redosThreshold>`) stay for all of 2.x: see [the backward compatibility promise](../reference/backward-compatibility.md).
