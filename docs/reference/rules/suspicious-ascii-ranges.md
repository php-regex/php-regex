---
description: "[A-z] takes in the punctuation between Z and a, and [+-^] every digit and capital: write [A-Za-z], or escape the hyphen. What the rule reports, and the fix."
head_title: "[A-z] in PHP regex also matches punctuation"
parent: /reference/rules/
quick_fix: "Write [A-Za-z] for the letters"
quick_fix_order: 18
rule_category: "Character Classes"
rule_order: 4
rule_ids:
  - regex.lint.charclass.suspiciousRange
---
# Suspicious ASCII Ranges

**Identifier:** `regex.lint.charclass.suspiciousRange`

**When it triggers:** A range between two characters written as themselves takes in another kind of character than its ends announce:

- both ends are letters or digits, of two kinds, and the range takes in the punctuation between the kinds: `[A-z]` includes `` [ \ ] ^ _ ` ``, `[0-z]` also `: ; < = > ? @`;
- an end is punctuation, and the range takes in the digits or the letters of a kind neither end is: `[+-^]`, often meant as `+`, `-` and `^`, takes in the digits and the uppercase letters.

**Example:**
```php
// WARNING: Includes non-letters between Z and a
preg_match('/[A-z]/', $input);

// PREFERRED: Use two ranges
preg_match('/[A-Za-z]/', $input);
```

```php
// WARNING: takes in digits and uppercase letters between "+" and "^"
preg_match('~^application/[\w!#$&.+-^_]+\+json$~', 'application/a:b+json');   // 1

// PREFERRED: the hyphen escaped is itself
preg_match('~^application/[\w!#$&.+\-^_]+\+json$~', 'application/a:b+json');  // 0
```

**Fix:** Split into `[A-Z]` and `[a-z]`, or combine as `[A-Za-z]`; write `[0-9A-Za-z]` for `[0-z]`. When the hyphen is meant as itself, escape it (`[+\-^]`) or put it last in the class (`[+^-]`).

**When it stays silent:**

- A range from punctuation over every digit and letter, or from or to the edge of the printable characters (the space, `!` or `~`), spans a block of them on purpose: `[ -~]`, `[!-~]`, `[!-z]`, and the bytes of an ANSI escape sequence, `[ -?]` and `[@-~]`.
- A range in a class that writes another range with a punctuation end lists code points on purpose, as the characters a URL allows: `[!#$&-;=?-\[\]_a-z~]`.
- A range whose ends name every kind it takes in: `[a-z]`, `[0-9]`, `[!-/]`, `[+-9]`.
- A range with an end written as an escape meant as a code point: `[\x00-\x1F]`, `[\x20-~]`, `[\053-\136]`. An escaped punctuation character is the character itself: `[\+-\^]` is reported as `[+-^]` is.

---

**Try it.** [Open `/[A-z]/` in the playground](/#pattern=%2F%5BA-z%5D%2F&subject=%5B): the finding is in the Diagnostics tab.
