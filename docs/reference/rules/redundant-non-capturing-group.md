---
description: "A non-capturing group around one atom changes nothing, as x(?:a)y: when the linter reports it, and the groups that are needed after all."
head_title: "Redundant non-capturing group (?:…) in PHP regex"
parent: /reference/rules/
quick_fix: "Remove the group"
quick_fix_order: 17
rule_category: "Groups"
rule_order: 1
rule_ids:
  - regex.lint.group.redundant
---
# Redundant Non-Capturing Group

**Identifier:** `regex.lint.group.redundant`

**When it triggers:** A non-capturing group wraps a single atomic token without changing precedence. `(?:a)+` is reported: `a+` is the same.

**Example:**
```php
// WARNING: the group wraps one token, `a`
preg_match('/x(?:a)y/', $input);

// PREFERRED: Remove the group
preg_match('/xay/', $input);
```

**Fix:** Remove the unnecessary group.

## Exact conditions

### Groups that are not redundant

- An empty group is `regex.lint.group.empty`'s, and a group that keeps an escape apart from the digit after it is not redundant: `(a)\1(?:0)` matches `aa0`, `(a)\10` does not, and `(?:\N){U+41}` reads `{U+41}` as text where `\N{U+41}` is the code point under `/u`, and does not compile without it.
- Neither is a group that keeps braces from reading as a quantifier, `a{(?:2)}` (it matches `a{2}`, `a{2}` matches `aa`), nor a group a quantifier repeats around anything but one character: without the group, `(?:\Qab\E)+` repeats the `b` alone, `(?:é)+` without `/u` the last byte of the letter, and `(?:^)+` does not compile.

### Groups that decide what PCRE2 makes possessive

- A group whose brackets decide which repeats PCRE2 makes possessive stays too: PCRE2 makes a character repeated before an atomic group, or a possessive repeat of a group, that may match nothing possessive, as if the group could not be skipped, so `/a+(?:b)?+a/` finds nothing in `aa` where `/a+b?+a/` finds it, and `/(?:a)+(?:b)?+a/` finds `aa` where `/a+(?:b)?+a/` does not.
- The engine reads those brackets on its way from the repeated character to the group it may skip, no further than the first character that must be there: `(?:b)` stays in `/a+c?(?:b)?+a/`, and is reported in `/a+x(?:b)?+a/`, as `(?:\\)` is in `/(?:\\)?define [a-z]++ (?:,x)*+ /` for a target from PCRE2 10.41 on (before it, the condition below on a pattern the target's JIT may misread holds it back).
- A repeat that runs lazy, which PCRE2 leaves as written, decides nothing: `(?:b)` is reported in `/a+?(?:b)?+a/`, and stays in `/a+?(?:b)?+a/U`, where `U` makes `a+?` greedy.
- A group repeated more than once is read again for each round, `(?:b)` in `/(?:(?>(?:b)?)a+){2}/` staying for the `a+` of the round before, and a pattern that holds a subroutine call is read whole: there a group stays wherever a repeat stands before such a group.

### Patterns with a subroutine call

- In a pattern where a call runs a repeat whose count may vary, `a+` or `a{2,3}` but not `a{2}` nor a repeated call, in the group it calls or anywhere when the pattern calls itself whole and the target is older than PCRE2 10.50, a group stays wherever it stands: PCRE2 makes such a repeat possessive by the brackets around it, its JIT then misses matches, and how the whole pattern is written decides which. `/(a+b)c(?1)d/` finds nothing in `abcabcabd` where `/((?:a)+b)c(?1)d/` and `/(a+(?:b))c(?1)d/` find `abcabd`, `/x(?R)a|a*/` finds the empty string in `xaa` up to PCRE2 10.49 where `/x(?R)a|(?:a)*/` finds `xaa`, and `/(?:)a?(?<q>a+b)c(?&q)d/` finds nothing in `aabcaabcabd` where `/(?:)(?:a)?(?<q>a+b)c(?&q)d/` finds `aabcabd`. `(?:a)` is still reported in `/(?:a)+b(?1)(c)/`, whose call runs no repeat.

### Engine quirks the rule works around

- For a target of PCRE2 10.34 to 10.39, the last of which PHP 8.1 bundles, a group around a class of the two cases of a letter of one byte but `k` and `s` stays where it is repeated twice or more: those releases look for the letter in the case written first alone, and `/(?:[aA]){2}/` finds `AA` where `/[aA]{2}/` finds nothing. In `/(?:[aA])+/` it is reported.
- For a target before PCRE2 10.44 a group also stays in a pattern that holds an atomic group, or a group repeated by `{1}+`, `{1,2}+` or `{2,}+`, with one character repeated without an upper bound in it, `b*` or `(?:b)*`: the JIT of 10.35 to 10.42, which PHP 7.4.12 to 8.3 bundle, may go on through a branch the group never tried, so `/(?>b*+..+|)b/` finds `b` in `bbaa` where `/(?>(?:b)*+..+|)b/` finds nothing. A group made of characters around one `a*` or `a+` that is not lazy, that no repeat around it runs twice and with nothing before it but anchors, boundaries, comments and, for a target from 10.41 on, lookarounds, is read right by that JIT, and `(?:a)` is reported in `/(?>(?:a)+)b/`.
- Every group stays in a pattern [the target's JIT may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat), whether it loses a match there or not. Up to 10.49 the JIT remembers where a repeat of one character last ended, and refuses some later tries of it; it remembers nothing of a character repeated in brackets, `(?:\d)+`. With the JIT of 10.35 to 10.42, which PHP 7.4.12 to 8.3 bundle, `/(?:19|1)(?:\d)+99/` finds `1999` in `1999`, and `/(?:19|1)\d+99/` finds nothing in it. Up to 10.49, `/(?:\w)*a(*PRUNE)a|./` finds nothing in `a1a`, and `/\w*a(*PRUNE)a|./` finds `1`.
- A group stays, with the JIT and without, in a pattern where a group or a condition repeated no time holds, in an alternative after its first, a repeat from zero without bound, an anchor, an assertion or a positive lookahead: PCRE2 reads that alternative as the item the pattern opens with, and `/(?:(?:x|^)){0}a/` finds `a` in `ba` where `/(?:x|^){0}a/` finds nothing.
- Without `u` or `(*UCP)`, or under `(?aS)` or `(?a)`, PCRE2 also makes a repeat of `\h` or `\v` possessive before `\S`, and one of `\S` before `\h`, `\v` or `\R`, as if they shared no character, though `\S` takes 0x85 and 0xA0 under `C`'s tables, and never one written as a group: `/^(?:\v)+\S\z/` finds `\x85\x85` where `/^\v+\S\z/` finds nothing. A pattern that holds such a repeat, or would hold one with its repeated groups taken out, reports none of its groups, `(?:\S)` in `/^(?:\S)+\h\z/` and `(?:a)` in `/^\S+\h(?:a)/` alike, unless the target names a locale whose tables hold the byte in `\s`.
- Every group stays where PCRE2 may look for the character a lookahead asserts in the wrong place, in the pattern as written or with any choice of its redundant brackets, its empty groups and its repeats of zero copies taken out. Brackets before that character keep PCRE2 from it: `/(?:\b)(?=a)b?A/i` finds `a`, where `/\b(?=a)b?A/i` finds nothing. Those of a group repeated no time decide it too: with the JIT, `/(?=(?:a|b){0}a)(?:x){0}a/` finds nothing in `aa`, where `/(?=(?:a|b){0}a)x{0}a/` finds `a`. `(?:b)` is reported in `/^(?=.*x)(?:b)?X/i`: past `.*`, a lookahead sets no such character.
- Every group stays, for every target, where a `(*COMMIT)`, with a name or without, runs before the pattern reads a character: it ends the search at the first start PCRE2 tries, and brackets there decide which one that is. `/(?:\B)(*COMMIT:c)(?=a)\w/` finds nothing in `bba`, where `/\B(*COMMIT:c)(?=a)\w/` finds `a`. `(?:a)` is reported in `/^(*COMMIT)(?:a)b/`, which has one start to try, and in `/b(*COMMIT)(?:a)c/`.
- PCRE2 also makes a repeat of a Unicode property, `\w`, `\s` and `\D` under `u` or `(*UCP)` included, possessive before another one it holds apart though they share a character, and never one written as a group: `/^(?:\w)+\p{Pc}$/u` finds `a_` where `/^\w+\p{Pc}$/u` finds nothing. A pattern that holds such a repeat, or would hold one with its repeated groups taken out, reports none of its groups. The [solver page](../logic-solver.md) lists the pairs; before PCRE2 10.50, `(?:\P{L})+\P{N}` is one.

---

**Try it.** [Open `/x(?:a)y/` in the playground](/#pattern=%2Fx%28%3F%3Aa%29y%2F&subject=xay): the finding is in the Diagnostics tab.
