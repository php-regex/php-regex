---
description: "if (preg_match('/[0-9]*/', $s)) is always true: the pattern matches the empty string in every subject. The rule reports such a test, and how to fix it."
head_title: "A preg_match() test that is always true"
parent: /reference/rules/
rule_category: "Calls"
rule_order: 3
rule_ids:
  - regex.lint.test.alwaysTrue
---
# Test That Is Always True

**Identifier:** `regex.lint.test.alwaysTrue`

**When it triggers:** On a `preg_match()` read only as a yes or a no, when its pattern is proven
to match every subject. A lookaround and a word boundary are not read: `/(?=a*)/` always matches
too, and is left alone.

`*` and `?` accept nothing at all, so `[0-9]*` matches the empty string at the start of any text.
The test never fails, and never tells anything.

**Message:** `The pattern matches every subject, the empty one included: preg_match() never returns 0.`

**Example:**
```php
if (preg_match('/[0-9]*/', $reference)) {       // true for "abc" and for ""
    return 'a number';
}
```

**Fix:** Ask for what must be there:

```php
// PREFERRED: one digit at least
echo preg_match('/[0-9]+/', 'abc'), PHP_EOL;     // 0: a digit somewhere
echo preg_match('/^[0-9]+$/', 'a1'), PHP_EOL;    // 0: digits from start to end
echo preg_match('/^[0-9]+$/', '12'), PHP_EOL;    // 1
```

The call is read as a yes or a no in the condition of an `if`, a `while` or a ternary, under `!`
or `(bool)`, beside `&&`, `||`, `and`, `or` or `xor`, and in a comparison with `0` or `1`.

PHP may still stop a search that takes too many steps: `preg_match('/(?:a?|a)+$/', $s)` returns
`false` for forty `a` and a `!`. The ReDoS check reports such a pattern.

Nothing is reported when:

- the call takes `$matches`, or an offset other than a literal `0`: the match itself has a use, or
  the search does not start where the subject does;
- its result is assigned, returned, passed on, or compared with `false`;
- the subject is a string the code writes, as in `preg_match($pattern, '')`: the call checks the
  pattern;
- the pattern has the modifier `u`, or starts with `(*UTF)`: a test such as
  `preg_match('//u', $text)` asks whether the text is UTF-8, and returns `false` when it is not;
- the pattern sets a limit, as `(*LIMIT_MATCH=1000)`: `preg_match()` returns `false` for a
  subject that reaches it;
- the pattern is one of several the code chooses from, as `$strict ? '/^\d+$/' : '/.*/'`;
- the pattern reads a constant the project may define first, as
  `defined('NAME_RE') || define('NAME_RE', '/.*/')` or `@define('NAME_RE', '/.*/')`.

`regex lint` and the editor read how the call is used. The PHPStan, Psalm and Rector packages see
the call alone and do not report this rule.
