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

A range of numbers is reported too: `[1-12]` is the range `1-1` and the character `2`, so it matches one digit, `1` or `2`, and never `5` or `12`. A class reads one character. That `1-1` is reported here, and as a [Useless Character Range](useless-character-range.md) only where this rule is off. The rule reads a number where the range holds one digit, as `1-1` in `[1-15]`, or where the digits around it repeat one or go on from its ends: `[1-31]`, `[0-23]`, `[0-255]`, `[10-20]`. The minutes and the hours, `[0-59]` and `[1-24]`, are read as numbers where the class holds nothing else and the pattern may read no digit and no dot beside it.

What such a range covers is not reported as repeated: `[A-z_]` holds `_` twice, and needs it once the range is right, `[A-Za-z_]`.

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

```php
// WARNING: one digit, "1" or "2"
preg_match('/^[1-12]$/', '7');                // 0

// PREFERRED: the numbers from 1 to 12
preg_match('/^(?:[1-9]|1[0-2])$/', '7');      // 1
```

```php
// WARNING: one character, neither "1" nor "2"
preg_match('/^[^1-12]$/', '13');              // 0

// PREFERRED: any number but those from 1 to 12
preg_match('/^(?!(?:[1-9]|1[0-2])$)\d+$/', '13');  // 1
```

**Fix:** Split into `[A-Z]` and `[a-z]`, or combine as `[A-Za-z]`; write `[0-9A-Za-z]` for `[0-z]`. When the hyphen is meant as itself, escape it (`[+\-^]`) or put it last in the class (`[+^-]`). Write a range of numbers as an alternation. Where the class is negated, `[^1-12]`, refuse the numbers with a lookahead, and write after it what reads the number: the lookahead reads nothing by itself.

**When it stays silent:**

- A range from punctuation over every digit and letter, or from or to the edge of the printable characters (the space, `!` or `~`), spans a block of them on purpose: `[ -~]`, `[!-~]`, `[!-z]`, and the bytes of an ANSI escape sequence, `[ -?]` and `[@-~]`.
- A range in a class that writes another range with a punctuation end lists code points on purpose, as the characters a URL allows: `[!#$&-;=?-\[\]_a-z~]`.
- A range whose ends name every kind it takes in: `[a-z]`, `[0-9]`, `[!-/]`, `[+-9]`.
- Digits that may be listed one by one: `[1-35]` holds 1, 2, 3 and 5, and `[1-90]` every digit. Where a digit or a dot may be read beside the class, or a call runs it, a digit after the range stands apart unless the range holds one digit or a digit is repeated: in the phone numbers of `/^1[0-59]\d{8}$/` and `/^1[3-568]\d{9}$/`, and in the version of `/^8\.[0-24]$/`, the class lists the digits a number goes on with.
- A range with an end written as an escape meant as a code point: `[\x00-\x1F]`, `[\x20-~]`, `[\053-\136]`. An escaped punctuation character is the character itself: `[\+-\^]` is reported as `[+-^]` is.

---

**Try it.** [Open `/[A-z]/` in the playground](/#pattern=%2F%5BA-z%5D%2F&subject=%5B): the finding is in the Diagnostics tab.
