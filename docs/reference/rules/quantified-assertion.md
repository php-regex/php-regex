---
description: "A quantifier on a lookaround: with a minimum of zero PCRE may skip the assertion, so (?=\\d)? constrains nothing. Remove the quantifier or the assertion."
head_title: "Quantified lookahead in PHP regex: (?=\\d)?"
parent: /reference/rules/
rule_category: "Quantifiers"
rule_order: 12
rule_ids:
  - regex.lint.quantifier.assertion
---
# Quantified Assertion

**Identifier:** `regex.lint.quantifier.assertion`

**When it triggers:** A lookaround carries a quantifier. With a minimum of zero PCRE tries
the rest of the pattern with and without the assertion, so it constrains nothing; with a
minimum of one or more, PCRE checks it once. A lookaround that captures is left alone:
`(?=(\w+))?` still sets its group when it holds. So is one a match may skip in a pattern where a call runs a repeat whose count may vary, `a+` or `a{2,3}` but not `a{2}` nor a repeated call, in the group it calls or anywhere when the pattern calls itself whole and the target is older than PCRE2 10.50: PCRE2 compiles such a
pattern by how all of it is written, and its JIT then misses matches its interpreter finds.
`/(a+(?=a)?b)c(?1)d/` and `/(?=a)?(a+b)c(?1)d/` find `abcabd` in `abcabcabd` with the JIT, where
`/(a+b)c(?1)d/` finds nothing, from PCRE2 10.39 to 10.50.

For a target before PCRE2 10.50, an assertion a match may skip is also left alone where [the JIT
may lose a match](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat) without it.
The JIT of 10.35 to 10.42, which PHP 8.0 to 8.3 bundle, looks for no repeat past a lookaround, and
may lose a match of one it finds after alternatives of two lengths: `/(?:b|^)(?=x)?y*b/` finds `b`,
where `/(?:b|^)y*b/` finds nothing. From 10.43 to 10.49 only a pattern with `(*PRUNE)`, `(*SKIP)`
or `(*THEN)` is concerned.

**Example:**
```php
// WARNING: the lookahead may be skipped
preg_match('/(?=\d)?\w/', 'a');  // 1

// PREFERRED
preg_match('/(?=\d)\w/', 'a');   // 0
```

**Fix:** Remove the quantifier, or the assertion.

**A word edge.** A quantifier written after `[[:<:]]` or `[[:>:]]` repeats the lookaround of the
`\b(?=\w)` or `\b(?<=\w)` PCRE2 reads there, and the `\b` stays. With a minimum of zero the
match skips the look at a word character, not the boundary: `/[[:<:]]*a/` matches as `/\ba/`
does, and finds nothing in `ba`, where `/a/` finds `a`. Write `\b`, or remove the quantifier to
require the start or the end of a word.

---

**Try it.** [Open `/(?=\d)?\w/` in the playground](/#pattern=%2F%28%3F%3D%5Cd%29%3F%5Cw%2F&subject=a): the finding is in the Diagnostics tab.
