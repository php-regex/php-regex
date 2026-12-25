---
description: "$10 in a preg_replace() replacement is group 10, and ${name} is plain text: the rule reports a missing group, and one given by its name."
head_title: "Undefined group in a preg_replace() replacement"
parent: /reference/rules/
rule_category: "Calls"
rule_order: 2
rule_ids:
  - regex.lint.replacement.undefinedGroup
---
# Replacement Without Its Group

**Identifier:** `regex.lint.replacement.undefinedGroup`

**When it triggers:** On the replacement of `preg_replace()` or `preg_filter()` when it refers to
a group its pattern does not have, or writes the name of one of its groups.

PHP reads a reference as `$n`, `${n}` or `\n`, with one or two digits. `$10` is group 10, never
group 1 followed by a `0`. A group that does not exist gives the empty string, with no warning.
There is no reference by name: PHP leaves `${name}` and `$name` in the result as written.

**Message:** one of
- `Replacement reference $10 names group 10, but /(\d+) euros?/ has 1 capturing group: preg_replace() substitutes an empty string.`
- `Replacement text ${year} is not a group reference: preg_replace() reads group numbers only and leaves it in the result as written.`

**Example:**
```php
// WARNING: group 10 does not exist
echo preg_replace('/(\d+) euros?/', '$10 euros', '12 euros'), PHP_EOL;         // " euros"

// WARNING: the names stay in the result
echo preg_replace('/(?<year>\d{4})-(?<month>\d\d)/', '${month}/${year}', '2026-12'), PHP_EOL; // ${month}/${year}
```

**Fix:** Close the number with braces, and refer to a named group by its number:

```php
// PREFERRED: the groups the pattern has
echo preg_replace('/(\d+) euros?/', '${1}0 euros', '12 euros'), PHP_EOL;       // 120 euros
echo preg_replace('/(?<year>\d{4})-(?<month>\d\d)/', '${2}/${1}', '2026-12'), PHP_EOL; // 12/2026
```

To write the text itself, put a backslash before the dollar sign: `\${year}`, in single quotes.

Nothing is reported when:

- the pattern or the replacement is not known whole, or reads a constant the project may define
  first, as `defined('DATE_RE') || define('DATE_RE', '/(\d+)/')` or
  `@define('DATE_RE', '/(\d+)/')`. In an array that holds a variable, the other items are still
  read;
- the code chooses between several patterns and one of them has the group;
- the code chooses between several replacements and one of them is right, as in
  `$c ? '$2' : '$1'` for a pattern with one group, or is not known, as in `$c ? '$2' : $text`;
- no group of the pattern has the name written after the `$`: `'DB_HOST=${DB_HOST}'` is a text
  PHP keeps as it is.

`regex lint` also reads the replacement of `Safe\preg_replace()`, of `Preg::replace()` and
`Regex::replace()` of composer/pcre, of `Strings::replace()` of nette/utils, of `Regex::replace()`
of spatie/regex and of Laravel's `Str::replaceMatches()`. The editor does not report this rule.
PHPStan does for `preg_replace()` and `preg_filter()`, `Safe\preg_replace()` included, with the
types it knows and under its own identifier, `regex.replacement.undefinedGroup`.
