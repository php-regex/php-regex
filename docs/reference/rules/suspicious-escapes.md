---
description: "An escape that names a value PCRE cannot read, as \\x{110000} or \\777 in byte mode, and a \\b written in a character class, where it is a backspace."
head_title: "Suspicious escape sequences in a PHP regex"
parent: /reference/rules/
rule_category: "Escapes"
rule_order: 1
rule_ids:
  - regex.lint.escape.suspicious
---
# Suspicious Escapes

**Identifier:** `regex.lint.escape.suspicious`

**When it triggers:** An escape names a value PCRE cannot read: a `\x{...}` code point past U+10FFFF, an octal escape past `\377` in byte mode (`\777` without `/u`), or a `\N{name}` no character answers to (the name lookup needs `intl`). `\d` and the other shorthands are never suspicious, and `\8` is not an escape question at all: PCRE reads it as a backreference, and validation refuses it as `regex.backref.missingGroup`.

A `\b` beside other characters in a class is reported as well. There it is a backspace, the character `\x08`, and no word boundary: `[\s\b]` matches a space or a backspace, and `[^\b]` anything but a backspace. In `/(.*::[^\b]+)( with data set (.*))?$/`, `[^\b]+` reads to the end of the subject, spaces and line breaks included. `[\b]` alone and a list of control characters such as `[\b\f\n\r\t]` are left alone, and so is a pattern that also writes a backspace alone, as `[^\b][\b]` or `[^\b]\x08`, a character and the backspace that erases it.

The first three defects are refused at validation first — `regex.unicode.outOfRange`, `regex.octal.outOfRange`, `regex.escape.unsupported` — so `regex lint` reports the pattern as invalid rather than printing a warning. The lint id is what the linter reports on a parsed tree.

**Example** (real `regex lint` output):
```
      → /\x{110000}/
    FAIL Invalid Unicode codepoint "\x{110000}" (out of range).

      → /\777/
    FAIL Invalid legacy octal codepoint "\777" (out of range).
```

**Example:**
```php
// WARNING: a space or a backspace before "foo", so not at the start
preg_match('/[\s\b]foo/', 'foo');          // 0

// PREFERRED: the boundary outside the class
preg_match('/(?:\s|\b)foo/', 'foo');       // 1
```

**Fix:** Write a value in range: `\x{10FFFF}` under `/u`, `\777` under `/u`, or `\377` in byte mode. Move a word boundary out of the class, and write a backspace `\x08`. For `[^\b]`, write `\B` where no word boundary may stand, or `[^\x08]` for any character but a backspace.

---

**Try it.** [Open `/\x{110000}/` in the playground](/#pattern=%2F%5Cx%7B110000%7D%2F&subject=): the Diagnostics tab shows what PHP prints and the code PHPRegex gives it.
