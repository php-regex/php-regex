---
description: "A Unicode property, \\p{…} or \\P{…}, without the u modifier compiles but covers only the first 256 code points: add /u. An error of the lint."
head_title: "Unicode property \\p{L} without the u flag"
parent: /reference/rules/
rule_category: "Bytes Without /u"
rule_order: 3
rule_ids:
  - regex.lint.unicode.propertyWithoutU
---
# Unicode Property Without /u

**Identifier:** `regex.lint.unicode.propertyWithoutU`

**When it triggers:** A Unicode property (`\p{…}` or `\P{…}`) is used, alone or in a character
class, and the pattern has neither `/u` nor `(*UTF)`. The property then reads one byte at a
time, as a code point below 256, so it covers only the first 256 code points. It is not
reported in a class that also holds a shorthand and its negation, `[\s\S\p{L}]`, or every byte,
`[\x00-\xFF\p{L}]`: such a class misses no character.

**Example:**
```php
// ERROR: "é" is the bytes \xC3 \xA9, and \xA9 is no letter
preg_match('/^\p{L}+$/', 'é');     // 0

// ERROR: the byte \xA9 is no letter, so the class takes it
preg_match('/[^ -~\p{L}]/', 'é');  // 1

// PREFERRED
preg_match('/^\p{L}+$/u', 'é');    // 1
preg_match('/[^ -~\p{L}]/u', 'é'); // 0
```

**Fix:** Add `/u`.

---

**Try it.** [Open `/^\p{L}+$/` in the playground](/#pattern=%2F%5E%5Cp%7BL%7D%2B%24%2F&subject=%C3%A9): the finding is in the Diagnostics tab.
