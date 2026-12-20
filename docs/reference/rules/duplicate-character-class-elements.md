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

Each element the others cover is reported, with the elements that cover it. Of a range and a shorthand that match the same characters, the range is the one reported. A character written twice, a range inside another and two ranges that overlap are left to [Redundant Character Class Elements](redundant-character-class-elements.md), which names the character or the range they repeat: `/[aa\w]/` is reported there alone.

**Fix:** Remove the redundant character class element.

---

**Try it.** [Open `/[\d0-9]/` in the playground](/#pattern=%2F%5B%5Cd0-9%5D%2F&subject=5): the finding is in the Diagnostics tab.
