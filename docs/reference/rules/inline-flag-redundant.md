---
description: "An inline flag that sets or unsets a modifier already in that state, as (?i) under the i modifier: what the rule reads, and how (?xx) differs from x."
head_title: "Redundant inline flag in a PHP regex"
parent: /reference/rules/
rule_category: "Inline Flags"
rule_order: 1
rule_ids:
  - regex.lint.flag.redundant
---
# Inline Flag Redundant

**Identifier:** `regex.lint.flag.redundant`

**When it triggers:** An inline flag sets/unsets a modifier already in the desired state. `(?xx)` is an option of its own, under which a class drops its spaces and tabs: it is redundant where `(?xx)` holds already, not under the `x` modifier, which is `x` however many times it is written, and `(?x)` after `(?xx)` takes it off, so `/(?xx)(?x)[a b]/` and `/(?xx)[a b]/x` are not reported.

An option of `a`, from PCRE2 10.43, is read by what it keeps to ASCII: `(?aD)` the `\d`, `(?aS)` the `\s`, `(?aW)` the `\w`, `(?aP)` the POSIX classes, `(?aT)` the digit ones among them, `(?a)` all of these. So `(?aW)` is redundant after `(?a)`, not after `(?aD)`, and `(?a-aW)`, which leaves `\w` alone to Unicode, is not reported. The finding names the option as it is written:
```
      → /(?a)(?aW)\d\w/u
    WARN Inline flag 'aW' in "(?aW)" at offset 4 is redundant; it is already set by an earlier inline flag group.
```

A group sets its letters first, then takes off those after the hyphen: `(?i-i)` turns `i` off. Where `i` was off already the two letters do nothing together, though `/(?i)a/` matches `A` and `/(?i-i)a/` does not: the finding names both, and it is both that can go.
```
      → /(?i-i)a/
    WARN Inline flags 'i' and '-i' in "(?i-i)" at offset 0 are redundant; the group sets the flag and turns it off, and it was off before.
      ↳ Remove 'i' and '-i' from the inline flag group; together they change nothing.
```

**Example:**
```php
// WARNING: Redundant inline flag
preg_match('/(?i)foo/i', $input);  // Global i already set

// PREFERRED: Remove redundancy
preg_match('/foo/i', $input);
```

---

**Try it.** [Open `/(?i)foo/i` in the playground](/#pattern=%2F%28%3Fi%29foo%2Fi&subject=FOO): the finding is in the Diagnostics tab.
