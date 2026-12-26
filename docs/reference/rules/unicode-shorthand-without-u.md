---
description: "Without the u modifier, \\w, \\d and \\s match ASCII only, so é is no \\w match: a style rule, off by default, and what /u changes."
head_title: "\\w, \\d, \\s match ASCII only without /u"
parent: /reference/rules/
rule_category: "Bytes Without /u"
rule_order: 5
rule_ids:
  - regex.lint.unicode.shorthandWithoutU
---
# Unicode Shorthand Without /u

**Identifier:** `regex.lint.unicode.shorthandWithoutU` (off by default)

**When it triggers:** A `\w`, `\d`, `\s` or one of their negations, alone or in a character class, runs without `/u`: `\w` matches ASCII only, so `é` is no `\w` match, and `\W` excludes ASCII only, so `é` is a `\W` match. A class that holds a shorthand and its negation, `[\s\S]`, or every byte, `[\w\x00-\xFF]`, misses no character, and is not reported. A style rule: turn it on with `"unicode.shorthandWithoutU": true` under `checks.lint.rules`, or `--enable-rule=unicode.shorthandWithoutU` on the command line.

What turns Unicode on for a shorthand is UCP, which `/u` sets, and so does a pattern that opens with `(*UCP)`: there `\w` and `\s` read a byte past ASCII as the character it is, `/(*UCP)\w/` matches `"\xE9"`, and the rule stays silent. No such byte is a decimal digit, so `\d` is still reported under `(*UCP)` until `(*UTF)` joins it. `(*UTF)` alone does not set UCP: `/(*UTF)\w/` does not match `é`, and is reported.

From PCRE2 10.43, an option of `a` keeps a shorthand to ASCII under UCP all the same: `(?aW)` for `\w`, `(?aD)` for `\d`, `(?aS)` for `\s`, `(?a)` for all three. `/(?aW)\w/u` does not match `é`, and is reported under the option that keeps it there; `/u` cannot lift that, so the hint names the option to change instead, `Remove "(?aW)"`, or `Change "(?iaW)" to "(?i)"`:
```
      → /(?aW)\w/u
    INFO Shorthand "\w" at offset 5 matches only ASCII under "(?aW)".
         ↳ Remove "(?aW)" for Unicode support, or use \p{L} for letters.
```

Where an earlier group keeps the shorthand to ASCII as well, removing the last one changes nothing: `/(?a)\w/u` does not match `é` either. The hint then takes the option off there, `Change "(?aW)" to "(?-aW)"` for `/(?a)(?aW)\w/u`, and leaves what else the two groups set.

**Example** (real `regex lint` output):
```
      → /\w+/
    INFO Shorthand "\w" at offset 0 matches only ASCII without /u flag.
         ↳ Add /u flag for Unicode support, or use \p{L} for letters.
```

```php
preg_match('/^\w+$/', 'é');    // 0: é is no ASCII word character
preg_match('/^\w+$/u', 'é');   // 1
```

**Fix:** Add `/u`, or write the property you mean (`\p{L}`).

---

**Try it.** [Open `/^\w+$/` in the playground](/#pattern=%2F%5E%5Cw%2B%24%2F&subject=%C3%A9): the rule is off by default, so the Diagnostics tab shows the findings of the rules that are on.
