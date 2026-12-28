---
description: "A character class with duplicate elements or overlapping ranges, as [a-zA-Za-z]: what the rule reports, and the clean class to write instead."
head_title: "Redundant elements in a PHP regex character class"
parent: /reference/rules/
rule_category: "Character Classes"
rule_order: 1
rule_ids:
  - regex.lint.charclass.redundant
---
# Redundant Character Class Elements

**Identifier:** `regex.lint.charclass.redundant`

**When it triggers:** A character class contains redundant elements or overlapping ranges.

**Example:**
```php
// WARNING: Character class "[a-zA-Za-z]" at offset 0 holds redundant elements.
// ↳ Redundant elements: range 'a'-'z' (overlaps 'a'-'z')
preg_match('/[a-zA-Za-z]/', $input);

// PREFERRED: Remove duplicates
preg_match('/[a-zA-Z]/', $input);

// WARNING: Character class "[a-fc-d]" at offset 0 holds redundant elements.
// ↳ Redundant elements: range 'c'-'d' (covered by range 'a'-'f')
preg_match('/[a-fc-d]/', $input);

// PREFERRED: Use clean ranges
preg_match('/[a-f]/', $input);

// WARNING: Character class "[a-mk-z]" at offset 0 holds redundant elements.
// ↳ Redundant elements: ranges 'a'-'m' and 'k'-'z' overlap: merge them into 'a'-'z'
preg_match('/[a-mk-z]/', $input);

// PREFERRED: One range
preg_match('/[a-z]/', $input);
```

The hint (`↳`) names what to change: a repeated range is named with the one it repeats, a range another one covers is named with the range that covers it, and two ranges that only partly overlap, which are both needed as written, come with the range to merge them into.

A repeat that comes from another mistake is left to the rule that names it: the `p` of `[jpg|png]` to [Alternation-like Character Classes](alternation-like-character-classes.md), the second `1` of `[1-31]` and the `_` of `[A-z_]` to [Suspicious ASCII Ranges](suspicious-ascii-ranges.md).

Four classes are left alone. The first is a single letter repeated, `/[ii]/iu`, for a target whose locale gives the letter no other case, as glibc's `tr_TR.UTF-8` does for `i`. PCRE2 reads a class of two members by Unicode's cases and one of a single letter by the locale's, so `/[ii]/iu` matches `I` there and `/[i]/iu` does not.

The second is a single nonspacing mark or connector repeated, `[\x{301}\x{301}]`, in a pattern under `u` where it stands beside a repeat of `\w`, or is repeated before a `\w`, for a target of PCRE2 10.43 or later. PCRE2 reads a class of one character as that character, and makes a `\w+` before it possessive: `/^\w+[\x{301}\x{301}]$/u` finds `"a\u{301}"`, where `/^\w+[\x{301}]$/u` finds nothing. The byte 0xFF repeated beside `\w` is left alone in the same way, for a locale whose tables hold it in `\w`.

The third is a letter of one byte and its other case with one of them repeated, `[aAa]{2}`, taken twice or more without the `i` flag, for a target of PCRE2 10.34 to 10.39. Those releases look for a letter of `[aA]{2}` in the case written first alone, and `/[aA]{2}/` finds nothing in `AA`, where `/[aAa]{2}/` finds it. The letters `k` and `s`, which have a third case, are read right. Such a class, or a letter repeated alone, is left alone beside a repeated `[aA]{2}` too: `/[aA][Aa]{2}/` finds nothing in `Aaa`.

The fourth is a letter repeated alone, or with its other case, in a pattern whose search it would move once PCRE2 reads the class as that letter. A match starts at the letter a lookahead asserts, and the letter the pattern requires is looked for past it: `/(?=[aa])b?A/i` finds `a`, and `/(?=[a])b?A/i` finds nothing, on every release. It is left alone as well where an atomic group of the pattern repeats a character without an upper bound, for a target of PCRE2 10.35 to 10.43, whose JIT may take a branch such a group never tried.

The finding comes without a hint where the class would hold one character, or the two cases of a letter, once cleaned, in a pattern [the target's JIT may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat): PCRE2 compiles such a class as that character. For a target up to PCRE2 10.42, `/(?:19|1)[xx]?\d+99/` is reported without one, and `/(?:19|1)[xx_]?\d+99/` with it.

**Fix:** Remove duplicates or merge ranges.

---

**Try it.** [Open `/[a-zA-Za-z]/` in the playground](/#pattern=%2F%5Ba-zA-Za-z%5D%2F&subject=a): the finding is in the Diagnostics tab.
