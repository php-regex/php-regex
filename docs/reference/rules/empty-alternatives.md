---
description: "An alternation with an empty branch, as a trailing |, matches the empty string: why the rule reports it, and the quantifier to write instead."
head_title: "Empty alternative in a PHP regex: a|"
parent: /reference/rules/
quick_fix: "Write a quantifier, as a?"
quick_fix_order: 16
rule_category: "Alternation"
rule_order: 2
rule_ids:
  - regex.lint.alternation.empty
---
# Empty Alternatives

**Identifier:** `regex.lint.alternation.empty`

**When it triggers:** An alternation contains an empty branch (e.g., trailing `|` or `||`).
The hint offers the quantifier that matches what the alternation matches, in the order PCRE
tries it: `?` for an empty branch written last, `??` for one written first, and none for one
between two others. In a capturing group the quantifier goes inside the group: `(a?)`
captures `""` where `(a|)` does, where `(a)?` leaves the group unset. Under `U` the two
spellings swap, by the flags in effect where the quantifier is written: `??` for an empty
branch written last, `(a??)` for `(a|)`, and `?` for one written first. A standalone `(?U)`
counts, and a `(?U:...)` group reads the flags outside it, since the quantifier stands after
the group. A `(?U)` or `(?-U)` that changes them inside the alternation itself leaves no hint
in a capturing group or in the pattern: written after its atom the quantifier reads it, as in
`((?U)a??)` for `((?U)a|)`, written around a new group it does not, as in `((?:(?U)a)?)`.
There is no hint either in a pattern where a call runs a repeat whose count may vary, `a+` or `a{2,3}` but not `a{2}` nor a repeated call, in the group it calls or anywhere when the pattern calls itself whole and the target is older than PCRE2 10.50: PCRE2 compiles such a pattern by how all of it is
written, and its JIT then misses matches its interpreter finds. `/(?:a*(?:b)?a)(a++b)c(?1)d/`
finds `aabcaabd` in `aabcaabcaabd` with the JIT, where `/(?:a*(?:b|)a)(a++b)c(?1)d/` finds
nothing, from PCRE2 10.39 to 10.50.

There is no hint either in a pattern
[the target's JIT may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat),
whether it loses a match there or not. With the JIT of 10.35 to 10.40, which PHP 7.4.12
to 8.2 bundle, `/(-|)\w+a/` finds `-aa` in `a-aa`, and `/(-?)\w+a/` finds nothing. PHP
8.1.25 and 8.2.12, and their later releases, hold the correction, and the hint is left out
for them too: a target is judged by the number of its PCRE2.

Nor is there one where PCRE2 would make the quantifier possessive, before an atomic or
possessive group that may match nothing: `/(?:a|)(?:b)?+a/` finds `a` in `a`, and
`/a?(?:b)?+a/` finds nothing, with the JIT and without. The hint is left out there even
where nothing that follows could read the character. Nor inside such a group, where a
repeated character stands before it: `/a+(?>9a|)a/` finds `aa` in `aa`, and
`/a+(?>(?:9a)?)a/` finds nothing.

**Example:**
```php
// WARNING: Empty alternative
preg_match('/a|/', $input);
preg_match('/(a|)b/', $input);

// PREFERRED: Use a quantifier, inside the group that captures
preg_match('/a?/', $input);
preg_match('/(a?)b/', $input);

// Under U, "?" is the lazy spelling and "??" the greedy one
preg_match('/(a|)/U', $input);
// PREFERRED: The quantifier that tries "a" first
preg_match('/(a??)/U', $input);
```

**Fix:** Replace the empty alternative with a quantifier, inside the group when it captures, or an explicit empty group if intentional.

---

**Try it.** [Open `/a|/` in the playground](/#pattern=%2Fa%7C%2F&subject=a): the finding is in the Diagnostics tab.
