---
description: "The same character written twice in a character class: how the rule reads ranges, shorthands and escapes, and the class that says it once."
head_title: "Duplicate elements in a PHP regex class"
parent: /reference/rules/
rule_category: "Character Classes"
rule_order: 2
rule_ids:
  - regex.lint.charclass.duplicateChars
---
# Duplicate Character Class Elements

**Identifier:** `regex.lint.charclass.duplicateChars`

**When it triggers:** A character class contains an element that is fully covered by another element (e.g., `\d` plus `0-9`).

**Example:**
```php
// WARNING: Character class element "0-9" at offset 3 is covered by "\d".
preg_match('/[\d0-9]/', $input);

// WARNING: Character class element "A-Z" at offset 3 is covered by "\w".
preg_match('/[\wA-Z]/', $input);

// WARNING: Character class element "\r" at offset 1 is covered by "\s".
// WARNING: Character class element "\n" at offset 3 is covered by "\s".
preg_match('/[\r\n\s]/', $input);

// PREFERRED: Remove the redundant element
preg_match('/[\d]/', $input);
preg_match('/[\w]/', $input);
preg_match('/[\s]/', $input);
```

Each element the others cover is reported, with the elements that cover it. Of a range and a shorthand that match the same characters, the range is the one reported. A character written twice, a range inside another and two ranges that overlap are left to [Redundant Character Class Elements](redundant-character-class-elements.md), which names the character or the range they repeat: `/[aa\w]/` is reported there alone. A class that reads as an alternation, `[\w|\d]`, the digits of a range of numbers, `[1-12\d]`, and a range such as `A-z` are left to the rules that name those mistakes: [Alternation-like Character Classes](alternation-like-character-classes.md) and [Suspicious ASCII Ranges](suspicious-ascii-ranges.md).

The elements are compared as PCRE2 reads them where the class stands: under `i`, `u`, `(*UCP)`, `r` and the options of `a`, and under the tables of the target's locale. `/[[:lower:]a]/u` is reported, `/[[:lower:]a]/iu` is not: `i` lets `a` match `A`, which `[:lower:]` leaves out under `u`. In `/(*UCP)(?aW)[[:lower:]\w]/`, `(?aW)` keeps `\w` to ASCII and `[:lower:]` still matches `é`. An element whose characters are not known, because the running PCRE2 refuses an option the class stands under, is not reported. Nor is one in a class that the PCRE2 of the target misreads: up to 10.42, the JIT does not match `\n` in `/[[:print:]\s]/u`, though `\s` holds it, and up to 10.44, `/(?aS)[\Sk]/iu` does not match `€`, though `\S` does.

The finding comes without a hint in a pattern [the target's JIT may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat).

**Fix:** Remove the redundant character class element. Where a bare `-` or `^` after it would then turn into syntax, the hint says to escape it: `/[+0-9-.\d]/` becomes `/[+\-.\d]/`, as `[+-.\d]` is a range that matches a comma, and `/[a^[:lower:]]/` becomes `/[\^[:lower:]]/`, as `[^[:lower:]]` is negated. So for a `.`, `=` or `:` that would then open a POSIX item, which PCRE2 refuses: `/[a.\w.]/` becomes `/[\.\w.]/`.

---

**Try it.** [Open `/[\d0-9]/` in the playground](/#pattern=%2F%5B%5Cd0-9%5D%2F&subject=5): the finding is in the Diagnostics tab.
