CHANGELOG
=========

2.0
---

 * First release: `Plugin`, which types `$matches` of `preg_match()` and
   `preg_match_all()` from the pattern and reports invalid patterns as
   `InvalidRegexPattern`; see the
   [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * `RegexRedosSearch` is reported at `preg_match()` and `preg_match_all()`
   given an offset whose type may hold anything but `0` or a negative
   integer, as the PHPStan extension reports it: `/^\s*|\s+$/` searched from the offset, and
   `/\G\B(?:a+\d)?/` in the loop from there.
 * `<redos>true</redos>` reports the ReDoS findings of the PHPStan
   extension at the `preg_*` calls, from the same analysis and in its words,
   from `<redosThreshold>` on, `high` by default: `RegexRedos` for one
   attempt (`regex.lint.redos`), `RegexRedosSearch` for the cost of a search
   (`regex.lint.redos.search`), the loop of the functions that look for every
   match included. A constant subject is not reported.
 * The static methods of the wrapper libraries are read as the `preg_*`
   function they run, through the presets `regex lint` and the PHPStan
   extension read: composer/pcre, nette/utils, spatie/regex, Laravel's
   `Str`, PHPUnit's `Assert`, webmozart/assert and beberlei/assert. A
   constant pattern the target refuses is `InvalidRegexPattern` on its
   argument, and `<redos>true</redos>` reports `RegexRedos` and
   `RegexRedosSearch` there, the loop of a method that looks for every match
   included, in the words of a `preg_*` call. nette/utils' `utf8: true` is
   applied; the subject of a wrapper is not told apart, and nothing is
   typed.
 * The callback of `preg_replace_callback()` keeps the shape of its matches
   on Psalm 7.7 and later, which type that callback with a provider of their
   own, asked before the plugins: the plugin's is asked first, and a call it
   cannot read is left to Psalm's, where `$m` was `array<array-key, string>`.
 * `<locale>` names the `LC_CTYPE` locale the patterns run under, the one
   of the PHP running Psalm by default.
 * What the running PCRE2 answers about Unicode classes is kept in Psalm's
   cache directory, in `php-regex/`, for the next run: `--clear-cache`
   removes it, `--no-cache` keeps none.
 * `@regex-target` narrows the versions a call is judged for;
   `InvalidRegexTarget` reports the markers that keep no version or cannot
   be read.
 * A guard on `PHP_VERSION_ID` or `version_compare(PHP_VERSION, ...)` around
   a call narrows the versions it is judged for, read from the file as
   `regex lint` reads it; Psalm's own narrowing of the constant is not read.
 * A PHP below 7.3, which ships PCRE1, is judged as `regex lint` judges it:
   refused when `<phpVersion>` or Psalm's own PHP version names it, judged
   from the lowest PHP on PCRE2 of the `composer.json` Psalm read it from.
   The package requires `php-regex/regex-linter`, which reads the target.
 * `<phpVersion>` takes a Composer constraint (`>=8.1`) besides a single
   version: the range is judged as given, at the versions `regex lint`
   judges, from its lowest PHP on PCRE2 and at every later PHP where a rule
   of the library changes. Only a refusal is reported, as
   `InvalidRegexPattern` for the PHP that refuses the pattern: the lint's
   warning that a later PHP reads a pattern otherwise is not. A guard or a
   marker narrows the range. In `psalm.xml`, `<` and `>` are escaped:
   `<phpVersion>&gt;=8.1</phpVersion>`.
   A constraint with no lowest version, or one that allows no PHP on PCRE2,
   stops Psalm with the lint's error. `require.php` is never read as a range:
   without a range in `<phpVersion>`, one version is judged.
 * Runs on Psalm 7 as on Psalm 6.19 and later: the assertions the plugin
   sets on a `preg_match()` or `preg_match_all()` call reach the node data
   Psalm 7 reads, behind the view it hands a plugin, and the callback of
   `preg_replace_callback()` is typed with the constructor Psalm 7 keeps.
 * Narrows `$matches` and the subject of `preg_match()` on Psalm 7.11 to
   7.29, which answer the call with their own reading of its pattern and
   do not read the plugin's condition: the plugin writes its condition,
   beside Psalm's, into the cache Psalm reads a condition from. Psalm reads
   a few forms without that cache, and leaves `$matches` with its own type
   there: a condition inside a `case` of a `switch`, and a whole `||` or
   `&&` negated. Where a pattern anchored at both ends tells Psalm which
   characters the subject holds, `$matches` keeps Psalm's type, not `[]`,
   where the call returned 0. A baseline made on Psalm 7.11 or later should
   be regenerated.
 * Psalm 7.30 and later read the condition of a `preg_match()` call that
   types `$matches` from the plugin's assertions alone: the plugin sets
   Psalm's own reading of the pattern beside them, so that a subject held
   to letters and digits by a pattern anchored at both ends no longer
   reaches a sink as tainted, as `TaintedHtml` reported it. Where that
   reading speaks of a value no argument holds, as a subject cast to a
   string, the plugin sets no condition where the call returned 0.
 * Psalm 7.39 and later type `$matches` from the groups of a literal pattern
   in their own reading of a `preg_match()` call, ahead of the plugin's
   shape: the plugin leaves that reading out wherever it writes the
   condition of a call, so that `$matches` is the plugin's shape, or Psalm's
   stub where the plugin tells none (a shape past `maxShapedArraySize`, a
   call compared with a value), on every release. Before, such a Psalm kept
   its own list in place of the shape, without the literals, and under a
   `||` reported a `TypeDoesNotContainType`. Where two calls write the same
   variable in one `&&` or `||`, be it a condition, an arm of
   `match (true)` or a value returned or assigned, the plugin types nothing
   from the left call, since the right one may have written the variable
   after it, and from 7.39 on nothing from the right call beside a left
   call compared with 1 or loosely with a boolean, which such a Psalm reads
   itself.
 * Psalm 7.58 and later read a silenced call through its `@`, and type
   `$matches` from the groups in `if (@preg_match(…))`, unless the call reads
   an array element or a property. On such a Psalm, a condition that
   compares one silenced call is now typed as without the `@`, in an `if`, a
   loop, a ternary or an arm of `match (true)`. Before,
   `if (false !== @preg_match(…))`, true of a call that left `[]`, gave the
   shape, and `if (false !== @preg_match_all(…))` gave lists that are never
   empty: both were wrong.
   `if (1 === @preg_match(…))` gave the groups, which was right, and now
   gives the stub's type.
 * `$matches` keeps Psalm's type where the plugin's condition would speak of
   another value than the one the variable holds, and typed it as a shape,
   or as `array<never, never>`, that PHP does not leave: where the right
   operand of a `&&` or a `||` writes the variable again, as in
   `preg_match('/(x)/', $s, $m) && !preg_match('/(a)(b)?/', $t, $m)`, the
   left call's condition goes, the right one's stays, and so where the
   right operand may write any variable, through `extract()`, `eval`, an
   `include` or a variable variable; where a loop body changes the pattern,
   the condition the pass before set goes; and on Psalm 6, where
   `if ($found = preg_match(…))` is false, which Psalm 6 read as where it
   is true.
 * Past `while (preg_match('/(x)/', $s, $m) && $i < 2)`, `$m` is
   `array<never, never>|list{'x', 'x'}` on Psalm 7.48 and later too, which
   kept `array<array-key, string>` there, and what the body wrote to `$m` is
   no longer part of the type on any release.
 * Past a loop, `$matches` holds what the call of its condition left where
   the loop ended: `[]` after `while (preg_match(…))`, the shape after
   `while (!preg_match(…))`, and never one of the two alone where a `break`,
   another operand of the condition, or a throw inside a `try` may have
   ended it. It was the shape of the body, or `array<never, never>` after
   `while (!preg_match(…))`.
 * The plugin drops its condition from a comparison that is itself compared,
   as an arm of `match (true)`: `match (true) { preg_match(…) !== false => $m }`
   typed `$m` as the shape where the call returned 0 and left `[]`.
 * `$matches` is a `list{…}` where PHP writes a list, for a pattern without
   a named group or a mark, whatever the flags, in `preg_match()`, in each
   match of `preg_match_all()` under `PREG_SET_ORDER` and in its array of
   lists under `PREG_PATTERN_ORDER`, and in the callback of
   `preg_replace_callback()`: passed where a `list<string>` is expected, it
   is no longer reported as an `ArgumentTypeCoercion`. A named group keeps
   the `array{…}` shape.
 * A `catch` and a `finally` read what a call of their `try` may have left
   in `$matches`, the shape beside `[]`: Psalm 7.38 and earlier build them
   from the types before the `try` and at its end, never at the throw, and
   after `try { if (preg_match('/(x)/', $s, $m)) { throw …; } } catch (…)`
   typed `$m` as `array<never, never>|null`, with an `EmptyArrayAccess` up
   to 7.22, where PHP holds `['x', 'x']`. A throw in a `catch` reaches the
   `finally` of its `try`; past a `try` whose `catch` is empty, `$matches`
   holds the same.
 * A closure that takes `$matches` by reference leaves the scope it is
   written in with what a call of its body left where the closure returned
   or threw, the shape beside `[]`: Psalm 7.34 and earlier give that scope
   what the body ends with, and after
   `(function () use ($s, &$m) { if (preg_match('/(x)/', $s, $m)) { throw …; } })()`
   in a `try`, the `catch` typed `$m` as `array<never, never>|null` (`null`
   on 7.29), where PHP holds `['x', 'x']`; on Psalm 6, a closure that
   returned where the call matched left `[]`. A closure that neither
   returns nor throws leaves what its body ends with.
 * The callback of `preg_replace_callback()`, each match of
   `preg_match_all()` under `PREG_SET_ORDER`, and `$matches` of a
   `preg_match()` call from an offset other than a constant 0, a negative or
   unknown one included, read past a zero-width first branch (`^`, `\A`,
   `\b`): it is sure to win the match from the start of the subject alone. The
   callback of `/^|1?$/` was typed `list{''}`, where it receives `['1']` on
   `1`; `preg_match('/^|a/', 'xa', $m, 0, 1)` was typed `list{''}`, where
   PHP writes `['a']`, and Psalm reported `'a' === $m[0]` as never true; so
   was `$m[0]` of `preg_match_all('/^|(b)/', $s, $m)`. They are
   `list{''|'1'}`, `list{''|'a'}` and `list<''|'b'>`.
 * The plugin starts on Psalm 7.50, where every run stopped with "Failed to
   invoke plugin PHPRegex\Psalm\Plugin": the list of the providers Psalm
   asks for the parameters of a call, which the plugin puts itself first in,
   is no longer shared but each provider's own.
 * On Psalm 7.39 and later, the plugin no longer stops the run where
   `preg_match(...)`, the function and not a call, is compared.
