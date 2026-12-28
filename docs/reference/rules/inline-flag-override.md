---
description: "An inline flag that explicitly unsets a global modifier, as (?-i:foo) under the i modifier: why the rule reports it, and how to scope the flag."
head_title: "Inline flag overrides a PHP regex modifier"
parent: /reference/rules/
rule_category: "Inline Flags"
rule_order: 2
rule_ids:
  - regex.lint.flag.override
---
# Inline Flag Override

**Identifier:** `regex.lint.flag.override`

**When it triggers:** An inline flag explicitly unsets a global modifier. A flag an inline group turns on and a later one turns off, as in `(?i)abc(?-i)`, unsets no modifier: it reads as the scoped group `(?i:abc)` and is not reported.

The finding comes without its advice in a pattern [the JIT of the target may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat): an option set in another place compiles what it covers otherwise, a digit under `i` included, and the match the pattern makes may be lost. The advice is withheld whatever the flag.

**Example:**
```php
// WARNING: Inline flag '-i' in "(?-i:foo)" at offset 0 overrides a flag set globally.
preg_match('/(?-i:foo)/i', $input);

// CONSIDER: Scope the flag instead
preg_match('/(?i:foo)bar/', $input);

// Not reported: no modifier is unset, the flag is turned on inline first
var_dump(preg_match('/(?i)abc(?-i)d/', 'ABCd')); // int(1)
var_dump(preg_match('/(?i:abc)d/', 'ABCd'));     // int(1)
```

---

**Try it.** [Open `/(?-i:foo)/i` in the playground](/#pattern=%2F%28%3F-i%3Afoo%29%2Fi&subject=foo): the finding is in the Diagnostics tab.
