<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=1">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=1">
        <img src="art/banner.png?v=1" alt="PHPRegex Psalm" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-psalm"><img src="https://img.shields.io/packagist/dt/php-regex/regex-psalm.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-psalm"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-psalm.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex Psalm
==============

A Psalm plugin that reads your regex patterns: it types `$matches` from the
pattern of `preg_match()` and `preg_match_all()`, and reports the patterns the
PHP version you target refuses.

Requires PHP 8.1+ to run and Psalm 6.19+ or 7. MIT licensed.

Documentation: [php-regex.com](https://php-regex.com) — the [Psalm guide](https://php-regex.com/guides/psalm/) is the place to start.

Features
--------

* Where `preg_match()` returned 1, `$matches` is the shape of the pattern: one
  key per group, named groups included, each holding what the group can
  capture (literals, as `'a'|'aa'|'aaa'` for `(a{1,3})`, a non-falsy string,
  a non-empty string), optional where PHP may leave the key out. Where it did
  not, `$matches` is `[]`.
* After `preg_match_all()`, `$matches` is the shape of the pattern, in either
  order, for a pattern without `\K` and an offset absent or a constant ≤ 0;
  where it returned a count of 1 or more, no list in it is empty.
* The callback of `preg_replace_callback()` takes the shape of the pattern, as
  `preg_match()` writes it on a match.
* `preg_split()` returns a `list<non-empty-string>` under
  `PREG_SPLIT_NO_EMPTY`, and `[piece, offset]` pairs typed
  `list{string, int<0, max>}` under `PREG_SPLIT_OFFSET_CAPTURE`, in a
  `non-empty-list` unless empty pieces are left out.
* Where `preg_match()` returned 1, a `string` subject is a `non-empty-string`
  when the pattern never matches `''`, a `non-falsy-string` when it matches
  neither `''` nor `'0'`, on a call that does not type `$matches`. When the
  pattern matches no more than 16 strings, as `/^(?:yes|no)$/D`, the subject
  is one of them.
* `PREG_OFFSET_CAPTURE` and `PREG_UNMATCHED_AS_NULL` are read, as are named
  arguments in any order.
* `preg_quote()` of literals is the literal it returns, so a pattern
  concatenated from literals and such calls is read as any literal. Around
  `preg_quote()` of a text not known, as `'/^' . preg_quote($id, '/') . '-(\d+)$/'`,
  `$matches` of `preg_match()` is typed from the rest of the pattern.
* An invalid pattern is reported as `InvalidRegexPattern`, with the error and
  its offset in the pattern, in every `preg_*` call: `preg_match()`,
  `preg_match_all()`, `preg_replace()`, `preg_replace_callback()`,
  `preg_replace_callback_array()` (its keys), `preg_split()`, `preg_grep()` and
  `preg_filter()`.
* With `<redos>true</redos>`, the ReDoS findings of the PHPStan extension are
  reported at the `preg_*` calls, from the same analysis and in its words:
  `RegexRedos` for one attempt that backtracks past the threshold,
  `RegexRedosSearch` for a search whose cost is quadratic, the loop of
  `preg_match_all()`, `preg_replace()` or `preg_split()` after an empty match
  included.
* The static methods of the wrapper libraries are read as the `preg_*`
  function they run: composer/pcre's `Preg::match()`, nette/utils'
  `Strings::replace()`, spatie/regex's `Regex::matchAll()`, Laravel's
  `Str::isMatch()` and the assertion libraries, the presets `regex lint` and
  the PHPStan extension read. Their patterns are validated and, with
  `<redos>true</redos>`, checked for ReDoS, in the same words.
* Patterns are judged for the PHP version Psalm analyses for, with the PCRE2
  release that PHP bundles: a pattern your PHP 8.4 accepts but PHP 8.2 refuses
  is reported on a project that targets 8.2.
* The plugin keeps Psalm's own description of the `preg_*` functions: their
  purity, parameter checks and taint flows stay as they are, and a type it
  narrows keeps the data flow of Psalm's.

Installation
------------

```bash
composer require --dev php-regex/regex-psalm
vendor/bin/psalm-plugin enable php-regex/regex-psalm
```

`psalm-plugin enable` adds the plugin to your `psalm.xml`; you can add it by
hand instead:

```xml
<plugins>
    <pluginClass class="PHPRegex\Psalm\Plugin"/>
</plugins>
```

The plugin runs on every PHP Psalm runs on: 8.1 or later with Psalm 6, 8.2 or
later with Psalm 7. The code you
analyse may target an older PHP (see "Configuration").

Usage
-----

Run Psalm as usual. Below each example is the message of Psalm's `Trace`
issue for the `@psalm-trace` annotation, as Psalm printed it.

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

Without a named group or a mark, PHP writes `$matches` as a list, whatever
the flags, and the shape is a `list{…}`: it passes where a `list<string>`
is expected. A named group keeps the `array{…}` shape.

With flags:

```php
if (preg_match('/(\w+)@(\w+)?/', $text, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) {
    /** @psalm-trace $m */
}
```

```
$m: list{list{non-falsy-string, int<0, max>}, list{non-empty-string, int<0, max>}, list{non-empty-string|null, int<-1, max>}}
```

After `preg_match_all()`:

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

Where `preg_match_all()` found a match (Psalm reports the bare call as a
`RiskyTruthyFalsyComparison`; a cast to `bool` reads the same):

```php
if ((bool) preg_match_all('/#([a-z]+)/', $text, $m)) {
    /** @psalm-trace $m */
}
```

```
$m: list{non-empty-list<non-falsy-string>, non-empty-list<non-falsy-string>}
```

The callback of `preg_replace_callback()`, and `preg_split()`:

```php
preg_replace_callback('/#([a-z]+)(?::(\d+))?/', static function (array $m): string {
    /** @psalm-trace $m */

    return $m[1];
}, $text);

$words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY);
$pieces = preg_split('/,/', $text, -1, PREG_SPLIT_OFFSET_CAPTURE);
/** @psalm-trace $words */
/** @psalm-trace $pieces */
```

```
$m: list{0: non-falsy-string, 1: non-falsy-string, 2?: non-empty-string}
$words: false|list<non-empty-string>
$pieces: false|non-empty-list<list{string, int<0, max>}>
```

The subject, where `preg_match()` returned 1:

```php
function order_id(string $input): string
{
    if (!preg_match('/^\d+$/', $input)) {
        throw new InvalidArgumentException('Not an order id.');
    }

    /** @psalm-trace $input */

    return $input;
}
```

```
$input: non-empty-string
```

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

`$` matches before a final `"\n"` too: `/^(?:yes|no)$/D` or `\z` leaves it out.
Psalm 7.20 and later print the same type as `"no\n"|"yes\n"|'no'|'yes'`.

An invalid pattern, in `app/broken.php`:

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

### What is typed, and what is not

`$matches` of `preg_match()` takes the shape where Psalm reads the call as a
condition:

* `if (preg_match(…))`, and the code that follows `if (!preg_match(…)) { return; }`;
* the condition of a ternary, `preg_match(…) ? $m[1] : null`;
* `&&` and `||`, `(bool) preg_match(…)`, and `if ($found = preg_match(…))`.

No condition is read from the other forms: there, and outside the checked
branch, `$matches` keeps the type Psalm gives it, `array<array-key, string>`:

* a comparison, with anything: `1 === preg_match(…)`,
  `preg_match(…) !== false`, `false === preg_match(…)`, `preg_match(…) > 0`.
  Psalm reads a condition through a comparison with `true` or `false` as if
  the call returned a boolean; it returns `0` when nothing matches, so the
  plugin drops its condition from every comparison, in an arm of
  `match (true)` as in an `if`;
* a silenced call, `@preg_match(…)`, which Psalm 7.58 and later type from the
  groups they count themselves in some conditions (below);
* a result kept in a variable and tested later: `$ok = preg_match(…); if ($ok)`;
* `$matches` that is not a variable, as `$this->matches`.

Nor is a condition read where it would speak of another value than the one
`$matches` holds:

* a call on the left of a `&&` or a `||` whose right operand writes the
  variable again: in `preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m)`,
  `$m` is typed from the right call alone: where the left one was false,
  the right one never ran. The right operand writes what it assigns or
  increments, the `$matches` or `$count` of a `preg_*` call, and the
  variables a closure takes by reference; `extract()`, `eval`, an `include`
  and an assignment to a variable variable, `$$name = …`, may write any
  variable. A function written in the operand writes its own variables: its
  `$m` is not the one of the condition;
* where `if ($found = preg_match(…))` is false, and in the body of
  `if (!($found = preg_match(…)))`: there the call wrote `[]`, and `$matches`
  keeps Psalm's type on every release, the shape where it is true;
* a loop body read again with a pattern it changed: Psalm reads the body
  more than once, and the pattern then holds either value.

A loop ends where its condition is false, and past it `$matches` holds what
the call left there:

* `[]` past `while (preg_match(…))` and past a `for` of that condition, the
  shape past `while (!preg_match(…))`;
* where the call does not decide alone, as in
  `while (preg_match(…) && $i < 2)`, in a loop a `break` may leave, or in a
  loop written inside a `try` statement, which a throw may leave with what
  its body held, never one of the two alone:
  `array<never, never>|list{'x', 'x'}` for `/(x)/`, `[]` beside the shape;
  the two as one list every key of which may be missing,
  `list{0?: 'a'|'ab', 1?: 'a', 2?: 'b'}` for `/(a)(b)?/`, as Psalm writes
  `[]` beside a list one key of which is optional already, and on some
  releases up to 7.29 beside any shape; or Psalm's
  `array<array-key, string>`, which holds both;
* Psalm's type is left out where the call comes first in the condition, what
  follows it only reads, compares or counts, as `$i < 2`, `isset($m[1])` or
  `++$i`, and nothing else leaves the loop. Where a function is called after
  it, as in `while (preg_match(…) && $check($s))`, or a `break` may leave the
  loop, Psalm's type stays beside the two, and Psalm 7.48 and later keep
  `array<array-key, string>` there;
* inside the body, where the condition held, the shape on Psalm 7.9, 7.10,
  and 7.30 and later, and Psalm's type on the other releases.

Psalm 7.22 and earlier hold a variable first written in the condition of a
`while` or a `for` for undefined past the loop, with or without the plugin.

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
`preg_match()` call: the plugin hands it to Psalm through the cache Psalm
reads a condition from. Psalm reads a few forms without that cache, and
there `$matches` keeps Psalm's type on 7.11 to 7.29, where Psalm 7.10 and
earlier, and 7.30 and later, narrow it:

* a condition inside a `case` of a `switch`, or in a function written
  there: Psalm keeps no such cache while it reads a `switch`;
* a whole `||` or `&&` negated, as `if (!(!preg_match(…) || $x))`.

Where the call returned 0, a pattern anchored at both ends from which Psalm
itself learns which characters the subject holds, as `/^(\d+)$/D`, also
leaves `$matches` with Psalm's type rather than `[]` on 7.11 to 7.29: the
condition then speaks of the subject too.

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
`[]`, in the body of a `switch`, and past a condition of two compared calls
(below). Psalm 7.58 and later also read a silenced call through its `@`,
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

* Neither call is compared, and the left one is not silenced. Where one
  path alone leaves the condition, `$m` is what that path left: past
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

* The left call is compared with 1, or loosely with `true` or `false`:
  Psalm 7.39 reads such a call itself, and from 7.39 on the plugin types
  nothing from the right call. Inside the `if`, `$m` is
  `array<array-key, string>`, where Psalm 7.38 and earlier give the right
  call's shape, `list{0: 'a'|'ab', 1: 'a', 2?: 'b'}`. Beside any other
  comparison, as `preg_match(…) > 0`, the right call keeps its shape on
  every release. A left call that Psalm reads through its `@`,
  `@preg_match(…) && preg_match(…)`, counts as one compared with 1.

  ```php
  if (1 === preg_match('/(x)/', $s, $m) && preg_match('/(a)(b)?/', $t, $m)) {
      /** @psalm-trace $m */
  }
  ```

  ```
  $m: array<array-key, string>
  ```

* Both calls are compared: the plugin types neither. Past the condition,
  Psalm 7.39 types `$m` from the right call alone, although the left one
  may have emptied it: that type is Psalm's, and can be wrong there with
  or without the plugin. Psalm 7.38 and earlier give
  `array<array-key, string>`. A call that Psalm reads through its `@` counts
  as a compared one here too: past
  `if (@preg_match(…) && !@preg_match(…)) { return; }`, the type can be
  wrong from 7.58 on. Give each call its own variable.

  ```php
  if (1 === preg_match('/(x)/', $s, $m) && 1 !== preg_match('/(a)(b)?/', $t, $m)) {
      return;
  }

  /** @psalm-trace $m */
  ```

  ```
  $m: list{0: non-empty-string, 1: non-empty-string, 2?: non-empty-string}
  ```

The plugin reads a call only when it can tell what the pattern is:

* the pattern and the flags must each have one constant value: a literal, a
  constant, or a variable holding one literal. A pattern that may be one of
  two literals, or flags from a parameter, are left to Psalm.
* a pattern concatenated around `preg_quote()` of a text not known types
  `$matches` of `preg_match()` where it returned 1, and nothing else: it is
  never reported, the subject is not narrowed, and where the call did not
  return 1 `$matches` keeps Psalm's type (a text holding the delimiter makes
  the pattern fail to compile, which leaves `$matches` as it was). Where the
  text would not be read as literal characters (in a class, in braces, after
  `\`, `(?` or `\Q`, before a quantifier), the call is left to Psalm.
* Psalm keeps a literal string only below `maxStringLength` bytes (1000 by
  default, an attribute of `<psalm>`): a longer pattern is not constant for
  Psalm, and is not read.
* a call that unpacks its arguments, `preg_match(...$args)`, is left alone.
* a function of the same name in your namespace is yours: an unqualified
  `preg_match()` that reaches it is left alone.
* a pattern the PHP running Psalm does not compile, or the target PHP refuses,
  is not typed (the second is reported).
* a pattern past the library's length limit
  (`ParserOptions::DEFAULT_MAX_PATTERN_LENGTH`) is neither typed nor reported:
  PCRE may accept it.
* a shape of more keys than Psalm's `maxShapedArraySize` is left to Psalm.
* `preg_match_all()` returns `false` and leaves `[]` for an offset past the
  subject, and for a match that ends before it starts (`\K` in a lookahead):
  a call whose pattern holds `\K`, or whose offset is not a constant ≤ 0, is
  left to Psalm.
* Psalm gets no `numeric-string`: Psalm 6.19's type combiner collapses
  `numeric-string|'a'` to `numeric-string`, which would reject `'none'` in
  `preg_match(…) ? $m[1] : 'none'`. A group of digits is a `non-falsy-string`
  where it cannot be `'0'`, else a `non-empty-string`; so is the subject of
  `/^\d+$/`.
* a subject is narrowed to the strings its pattern matches only from offset
  0 (no offset argument), up to 16 strings each below `maxStringLength`
  bytes, and not when it holds literals already: where the call is false,
  Psalm would take those strings out of it, and a match error returns `false`
  on them too. Without `/u`, a caseless part, a shorthand class (`\d`, `\w`,
  `\s`…), a POSIX class or `\b` reads the character tables of the locale
  `setlocale()` sets: such a subject keeps the facts of its pattern.
* the subject of a call that types `$matches` keeps its type: Psalm reads a
  false condition as the negation of what holds where it is true, and on two
  variables that negation would take the `[]` from `$matches`. A subject that
  may be another type than `string`, or that is read from the `$matches`
  variable, keeps its type too.

The callback of `preg_replace_callback()` takes the shape of a constant
pattern, or of a pattern built around `preg_quote()`, and the flags must be
constant too; a callback the plugin cannot type keeps Psalm's
`callable(string[]): string`. `preg_match_all()` reads its success from the
forms `preg_match()` reads its own from: compared with anything, as
`preg_match_all(…) > 0`, it says nothing of `$matches`. `preg_split()` reads
constant flags only. The callbacks of `preg_replace_callback_array()`, and the
results of `preg_grep()`, `preg_replace()` and `preg_filter()`, keep Psalm's
types, which already follow the subject's: the plugin only checks their
patterns.

### Compared with the PHPStan extension

The plugin reads the same facts of a pattern as the PHPStan extension, and
says less in two places:

* A group of digits is never a `numeric-string`. For
  `/^(\d+)-(?<y>\d+)?$/`, PHPStan types `$matches` as
  `array{0: non-falsy-string, 1: numeric-string, y?: numeric-string, 2?: numeric-string}`,
  the plugin as
  `array{0: non-falsy-string, 1: non-empty-string, 2?: non-empty-string, y?: non-empty-string}`.
  Psalm's type combiner reads `numeric-string|'none'` as `numeric-string`, so
  with a `numeric-string` group Psalm would type
  `preg_match(…) ? $m[1] : 'none'` as a `numeric-string` and reject
  `'none' === $v`.
* A replacement of `preg_replace()` or `preg_filter()` that refers to a group
  the pattern does not have is not reported. `preg_replace('/(a)/', '[$2]', 'xay')`
  returns `'x[]y'`: PHP replaces `$2` with nothing. The PHPStan extension
  reports it as `regex.replacement.undefinedGroup`.

### Wrapper libraries

A pattern passed to a static method of a wrapper library is validated, and
checked for ReDoS under `<redos>true</redos>`, as one passed to the `preg_*`
function the method runs, at the argument the library takes it:
`Preg::match()` of composer/pcre, `Strings::match()` of nette/utils (the
pattern second), `Regex::match()` of spatie/regex, `Str::isMatch()` of
Laravel, `Assert::regex()` of webmozart/assert, `Assertion::regex()` of
beberlei/assert and PHPUnit's assertions called as
`PHPUnit\Framework\Assert::assertMatchesRegularExpression()`: every preset
`regex lint` and the PHPStan extension read. The issues and their messages
are those of a `preg_*` call.

* A method that looks for every match is priced as the function it runs:
  `Preg::matchAll()` as `preg_match_all()`, `Strings::split()` as
  `preg_split()`, `Str::replaceMatches()` as `preg_replace()`, or as
  `preg_replace_callback()` when its replacement is a closure. A limit the
  call gives, as its type says, bounds the loop.
* nette/utils appends `u` to its patterns under `utf8: true`: the pattern is
  judged with it. A `utf8` argument whose type is neither `true` nor `false`
  leaves the pattern unknown, and nothing is reported.
* `Strings::replace()` takes its patterns from the keys of an array whose
  first key is a string, when the replacement is a string or left out, and
  from its values when the replacement is a closure, an object or an array;
  a replacement that may be either leaves the array unread.
* Nothing is typed, and the subject is not told apart: a constant subject
  does not quiet a ReDoS finding as it does in `preg_match()`.
* Static calls only: `$this->assertMatchesRegularExpression()`,
  `new Regex(...)` and `#[Assert\Regex(...)]` of the `symfony-validator`
  preset, `new RegexIterator()` and `filter_var()` are read by `regex lint`,
  not by the plugin. A class Psalm does not know is not read either: Psalm
  analyses no argument of such a call, and reports `UndefinedClass` there.

Configuration
-------------

Patterns are judged for the PHP version Psalm analyses for (`phpVersion` in
`psalm.xml`, `--php-version`, or your `composer.json`), 8.1 at least. That
version, and each version a guard or a marker keeps, gets its PCRE2 in this
order:

1. the release `<pcreVersion>` names, else the one the `composer.json` of
   Psalm's base directory pins in `config.platform.lib-pcre` (`"10.42"`, or
   `"10.42.0"` as Composer spells it), used as is, older or newer than the one
   that PHP bundles;
2. the PCRE2 of the PHP running Psalm, when the version judged is its minor
   version: on a PHP 8.4.27 that links 10.49, PHP 8.4 is judged with 10.49;
3. the PCRE2 that PHP bundles: 10.39 for 8.1, 10.40 for 8.2, 10.42 for 8.3,
   10.44 for 8.4 and 8.5.

The plugin's options override the version and the release:

```xml
<plugins>
    <pluginClass class="PHPRegex\Psalm\Plugin">
        <phpVersion>8.2</phpVersion>
        <pcreVersion>10.40</pcreVersion>
        <locale>tr_TR.UTF-8</locale>
    </pluginClass>
</plugins>
```

* `<phpVersion>`: a version (`8.2`), a `PHP_VERSION_ID` (`80200`),
  `runtime`, the PHP running Psalm with the PCRE2 it links, or a Composer
  constraint (`>=8.1`, written `&gt;=8.1` in the XML) for a library that
  installs on several PHP versions: the range is judged at the versions
  `regex lint` judges, from its lowest PHP and at every later PHP where a
  rule of the library changes, and a pattern a later PHP refuses is reported
  for that PHP. Only refusals are reported: the lint's warning that a later
  PHP reads a pattern otherwise is not. `require.php` is never read as a
  range.
* `<pcreVersion>`: a PCRE2 release (`10.40`), for a PHP built against another
  PCRE2 than the one it bundles, as some Linux distributions do.
* `<locale>`: the `LC_CTYPE` locale the patterns run under (`tr_TR.UTF-8`),
  the one of the PHP running Psalm by default.
* `<redos>`: `true` to report the ReDoS findings, off by default, as the
  analysis is the expensive check (see below).
* `<redosThreshold>`: the lowest severity reported, `low`, `medium`, `high`
  (the default) or `critical`.

A value the plugin cannot read, or a locale this machine cannot set, stops
Psalm before any file is analysed.

With `<phpVersion>8.2</phpVersion>`, on Psalm running with PHP 8.4, the
`(?a…)` options of PCRE2 10.43 are reported in `app/numbers.php`:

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

On a project analysed below PHP 8.2, a pattern using the `n` modifier, which
PHP reads from 8.2 only, is not typed, and is reported as `InvalidRegexPattern`.

A call under `if (PHP_VERSION_ID >= 80400)`, or after an early `return` below
it, is judged for the versions the guard keeps of the series Psalm analyses
for, the guard read from the file as `regex lint` reads it; one that keeps
none leaves the call unjudged. Psalm's own narrowing of the constant is not
read: Psalm narrows it under `function_exists()` of a newer function too,
polyfilled or not. A call under `// @regex-target php>=8.4` (or
`pcre>=10.43`) is judged for the versions the marker keeps, and for those the
guard keeps too; a marker that keeps none, or cannot be read, is reported as
`InvalidRegexTarget`.

### The `InvalidRegexPattern` issue

It is a plugin issue: set its level, or suppress it, as any other.

```xml
<issueHandlers>
    <PluginIssue name="InvalidRegexPattern" errorLevel="info"/>
</issueHandlers>
```

```php
/** @psalm-suppress InvalidRegexPattern */
```

### The `RegexRedos` and `RegexRedosSearch` issues

With `<redos>true</redos>`, a pattern one attempt of which backtracks at or
above `<redosThreshold>` is `RegexRedos`, the PHPStan extension's
`regex.lint.redos`; one whose attempt is linear while its search is quadratic is
`RegexRedosSearch`, the extension's `regex.lint.redos.search`, at severity
`medium`, so `<redosThreshold>medium</redosThreshold>` shows it. The message is
the extension's, followed by what its tip says: the severity, the attack and
a proven repair, or what the search cost means. In `app/Validator.php`:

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

The cost of the loop of `preg_match_all()`, `preg_replace()`, `preg_filter()`,
`preg_replace_callback()`, `preg_replace_callback_array()` and `preg_split()`
after an empty match is `RegexRedosSearch` too, unless a limit the type of the
argument knows bounds the call. A call whose subject Psalm knows to be
constant is not reported. Both are plugin issues, set and suppressed as any
other. See [the Psalm guide](https://php-regex.com/guides/psalm/#redos-findings).

Adopting on an existing project
-------------------------------

The plugin may find invalid patterns, and the narrower `$matches` types may
show code that reads a key the pattern never writes. In `app/release.php`:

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

Record what the plugin finds in a baseline, and fix the entries over time:

```bash
vendor/bin/psalm --set-baseline=psalm-baseline.xml
```

A later release may type a pattern more narrowly than the one before, which
may require regenerating the baseline with `--set-baseline`; the CHANGELOG
says when.

Backward compatibility
----------------------

The `Plugin` class, the `InvalidRegexPattern`, `RegexRedos` and
`RegexRedosSearch` issue names and the `<phpVersion>`, `<pcreVersion>`,
`<redos>` and `<redosThreshold>` options stay for all of 2.x. See
[the backward compatibility promise](https://php-regex.com/reference/backward-compatibility/).

Documentation
-------------

* [Psalm guide](https://php-regex.com/guides/psalm/) — the shape of `$matches`, the invalid patterns, the ReDoS findings, the PHP version judged, adopting the plugin
* [Diagnostics](https://php-regex.com/reference/diagnostics/) — how findings are reported and how to read them

Resources
---------

* [Upgrading from 1.x](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md) — moving from `yoeunes/regex-parser` 1.3 to 2.0, every change that needs one on your side
* [Documentation](https://php-regex.com/docs/)
* [Report issues](https://github.com/php-regex/php-regex/issues) and
  [send pull requests](https://github.com/php-regex/php-regex/pulls) in the
  [main repository](https://github.com/php-regex/php-regex)

Sponsors
--------

[![Sponsor](https://img.shields.io/badge/Sponsor-%E2%9D%A4-db61a2?logo=github)](https://github.com/sponsors/yoeunes)

This package belongs to the **Psalm integration** spot, which one company backs for a whole release. The spot is open
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-psalm` that Composer installs — and on [its guide](https://php-regex.com/guides/psalm/).
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-psalm).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).
