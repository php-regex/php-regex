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

No repeat of zero copies is reported, no group is reported by `regex.lint.group.empty` or `regex.lint.group.redundant`, and neither the optimizer nor the `Modernizer` rewrites anything, in a pattern where a group or a condition repeated no time holds, in an alternative after its first, a repeat from zero without bound, an anchor, an assertion or a positive lookahead. PCRE2 passes over the first alternative of such a group alone and reads the second as the item the pattern opens with, so removing the group, or another before it, moves where a match may start: `/(?:x|.*){0}a/` finds nothing in `"ba"`, where `/a/` finds `a`, and `/(?:a|b){0}(?:x|^){0}a/` finds `a` where `/(?:x|^){0}a/` finds nothing, as `/(?(R)x|^){0}a/` does, from PCRE2 10.39 to 10.50, with the JIT and without.

Nor is one reported where PCRE2 may look for the character a lookahead asserts in the wrong place, which a repeat of zero copies after the lookahead decides: before PCRE2 10.45, `/(?=a)(?:x){0}a+/` finds nothing in `"a"`, where `/(?=a)a+/` finds it. From 10.45 on that repeat is reported, but not the one of `/(?=a)(?:x){0}A/i`, which still finds nothing in `"a"`. Nor is any in a pattern whose lookahead opens on a group or a condition repeated no time with a second alternative that starts with another character than a match may: `/(?=(?:x|y){0})a?/` finds nothing in `"a"` in any release, where `/(?=)a?/` finds it. The pattern is read with any choice of what the rules say can go taken out, as one may be removed and not another: `/(?=(?:x|a){0}(?:x|y){0}a)b?/` finds an empty match before an `a`, `/(?=(?:x|y){0}a)b?/` nothing, and neither repeat is reported. That of `/(?=(?:x|a){0}a)b?/`, whose second alternative starts with the `a` every match does, is. A repeat that holds the only `(*ACCEPT)` of the pattern counts too: before 10.45, `/(?=a)b?a(?:(*ACCEPT)){0}/` finds `a`, where `/(?=a)b?a/` finds nothing. Where PCRE2 misreads the pattern as written, or the rewritten one, the `Modernizer` leaves it as written, whole. The optimizer takes out no more than a flag nothing in the pattern reads, as the `s` of `/(?=a)x{0}A/is`, and a backslash no one needs, as that of `/(?=a)x{0}A\%/i`, with `verifyWithAutomata: false` and by default, where it offers only a rewrite the automata prove, and they refuse the pattern.

Nor is one reported, for any target, where a `(*COMMIT)`, with a name or without, runs before the pattern reads a character: it ends the search at the first start PCRE2 tries, and a repeat of zero copies decides which one that is. `/(*COMMIT)x{0}a/` finds nothing in `"ba"`, where `/(*COMMIT)a/` finds `a`. The `Modernizer` leaves such a pattern as written, whole, and the optimizer takes out no more than a flag nothing in it reads and a backslash no one needs, `/(*COMMIT)x{0}\%a/` becoming `/(*COMMIT)x{0}%a/`. The repeat is reported in `/^(*COMMIT)x{0}a/`, which has one start to try, in `/b(*COMMIT)x{0}a/`, and after `(*PRUNE)`, `(*SKIP)` or `(*THEN)`, which end no search. A pattern that opens on a reference to a name two groups share is read alike: `/(?J)(?=(?<n>b)|(?<n>c)|a)\k<n>(?(DEFINE)x){0}a/` finds nothing in `"ba"`, and `ba` without its repeat.

Nor is a group repeated no time reported in a pattern where it may be all that keeps PCRE2 from making a repeat possessive. PCRE2 compiles the group, and stops there when it looks for what follows the repeat: `/^\w+(?:a){0}\p{Pc}$/u` finds `a_`, where `/^\w+\p{Pc}$/u` finds nothing, and `/^a+(?:x){0}(?:b)?+a$/` finds `aa`, where `/^a+(?:b)?+a$/` finds nothing, from PCRE2 10.39 to 10.50. Every such group of a pattern that holds one of these repeats is left alone, wherever it stands. A character repeated no time, `a{0}`, compiles to nothing, and is reported there too. The [logic solver reference](../logic-solver.md) lists the pairs PCRE2 holds apart.

An item repeated no time also stays in a pattern [the target's JIT may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat), whether it loses a match there or not. With the JIT of 10.35 to 10.42, which PHP 7.4.12 to 8.3 bundle, `/(b(?:x){0}|)b*b/` finds `b`, and `/(b|)b*b/` finds nothing.

---

**Try it.** [Open `/ab{0}c/` in the playground](/#pattern=%2Fab%7B0%7Dc%2F&subject=ac): the finding is in the Diagnostics tab.
