---
description: "A quantifier with a maximum of zero, as {0}, makes the element disappear: what to remove, and the repeats that still matter to PCRE2."
head_title: "PHP regex {0} quantifier removes the element"
parent: /reference/rules/
rule_category: "Quantifiers"
rule_order: 4
rule_ids:
  - regex.lint.quantifier.zero
---
# Zero Quantifier

**Identifier:** `regex.lint.quantifier.zero`

**When it triggers:** A quantifier with a maximum of zero (e.g., `{0}` or `{0,0}`), which makes the element disappear. A repeat whose removal changes the match is left alone, as the optimizer leaves it: one holding a group, which still takes its number and may be called (`(?<d>\d){0}(?&d)+`, the way to define a subpattern), a backreference or a conditional, and one holding an assertion, which still tells PCRE2 where a match may start (`/(?:x|(?=a)){0}\w/` never matches `"\tb"`, where `/\w/` does). Nor is a repeat reported in a pattern
where a call runs a repeat whose count may vary, `a+` or `a{2,3}` but not `a{2}` nor a repeated call, in the group it calls or anywhere when the pattern calls itself whole and the target is older than PCRE2 10.50: PCRE2 compiles
such a pattern by how all of it is written, and its JIT then misses matches its interpreter
finds. `/(a+(?:x){0}b)c(?1)d/` and `/(?:x){0}(a+b)c(?1)d/` find `abcabd` in `abcabcabd` with the
JIT, where `/(a+b)c(?1)d/` finds nothing, from PCRE2 10.39 to 10.50.

**Example:**
```php
// WARNING: {0} always matches zero occurrences
preg_match('/ab{0}c/', $input);

// PREFERRED: Remove the quantified element
preg_match('/ac/', $input);
```

**Fix:** Remove the quantified element or replace it with an empty pattern.

No repeat of zero copies is reported, no group is reported by `regex.lint.group.empty` or `regex.lint.group.redundant`, and neither the optimizer nor the `Modernizer` rewrites anything, in a pattern where a group repeated no time holds, in an alternative after its first, a repeat from zero without bound, an anchor, an assertion or a lookahead. PCRE2 passes over the first alternative of such a group alone and reads the second as the item the pattern opens with, so removing the group, or another before it, moves where a match may start: `/(?:x|.*){0}a/` finds nothing in `"ba"`, where `/a/` finds `a`, and `/(?:a|b){0}(?:x|^){0}a/` finds `a` where `/(?:x|^){0}a/` finds nothing, from PCRE2 10.39 to 10.50, with the JIT and without.

Nor is one reported where PCRE2 may look for the character a lookahead asserts in the wrong place, which a repeat of zero copies after the lookahead decides: before PCRE2 10.45, `/(?=a)(?:x){0}a+/` finds nothing in `"a"`, where `/(?=a)a+/` finds it. From 10.45 on that repeat is reported, but not the one of `/(?=a)(?:x){0}A/i`, which still finds nothing in `"a"`.

Nor is a group repeated no time reported in a pattern where it may be all that keeps PCRE2 from making a repeat possessive. PCRE2 compiles the group, and stops there when it looks for what follows the repeat: `/^\w+(?:a){0}\p{Pc}$/u` finds `a_`, where `/^\w+\p{Pc}$/u` finds nothing, and `/^a+(?:x){0}(?:b)?+a$/` finds `aa`, where `/^a+(?:b)?+a$/` finds nothing, from PCRE2 10.39 to 10.50. Every such group of a pattern that holds one of these repeats is left alone, wherever it stands. A character repeated no time, `a{0}`, compiles to nothing, and is reported there too. The [logic solver reference](../logic-solver.md) lists the pairs PCRE2 holds apart.

For a target before PCRE2 10.50, a group repeated no time also stays where [the JIT may lose a match](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat) without it. The JIT of 10.35 to 10.42, which PHP 8.0 to 8.3 bundle, looks for no repeat past such a group, and may lose a match of one it finds after alternatives of two lengths: `/(b(?:x){0}|)b*b/` finds `b`, where `/(b|)b*b/` finds nothing. From 10.43 to 10.49 only a pattern with `(*PRUNE)`, `(*SKIP)` or `(*THEN)` is concerned.

---

**Try it.** [Open `/ab{0}c/` in the playground](/#pattern=%2Fab%7B0%7Dc%2F&subject=ac): the finding is in the Diagnostics tab.
