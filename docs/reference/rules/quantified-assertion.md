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

An assertion the match may skip is also left alone where it holds a verb, a callout or
`\K`, which act on the match: `/(?=(*COMMIT)b)?a/` finds nothing in `a`, where `/a/` finds
it. So is one that calls a group, in a pattern that holds such an item: the match of
`/(?=(?1))?a(?:((*:m)a)){0}/` has the mark `m`, set in the lookaround. And so is one
whose call returns a group, as `(?=(?1(2)))?` does from PCRE2 10.47.

In a pattern [the target's JIT may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat),
the hint does not say to remove the assertion, nor the quantifier of one checked once,
whether a match is lost there or not. With the JIT of 10.35 to 10.42, which PHP 7.4.12 to 8.3
bundle, `/(?:b|^)(?=x)?y*b/` finds `b` in `b`, and `/(?:b|^)y*b/` finds nothing in it.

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
