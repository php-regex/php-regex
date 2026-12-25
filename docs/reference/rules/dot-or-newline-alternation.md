---
description: "The (.|\\n) anti-pattern for matching any character: the dot already matches all but the newline, so the s flag or [\\s\\S] does it in one step."
head_title: "(.|\\n) in PHP regex: use the s flag instead"
parent: /reference/rules/
rule_category: "Alternation"
rule_order: 4
rule_ids:
  - regex.lint.alternation.dotNewline
---
# Dot or Newline Alternation

**Identifier:** `regex.lint.alternation.dotNewline`

**When it triggers:** An alternation reads `(.|\n)`, the anti-pattern for <q>any character including newlines</q>. The dot already matches every character but a newline, so the branch adds nothing but a slower, two-way choice.

It stays silent in a pattern where a call runs a repeat whose count may vary, `a+` or `a{2,3}` but not `a{2}` nor a repeated call, in the group it calls or anywhere when the pattern calls itself whole and the target is older than PCRE2 10.50: PCRE2 compiles such a pattern by how all of it is written, and its JIT then
misses matches its interpreter finds. `/(a++(?:.|\n))c(?1)d/` finds `abcabd` in `abcabcabd`
with the JIT, where `/(a++[\s\S])c(?1)d/` finds nothing, from PCRE2 10.39 to 10.50.

For a target before PCRE2 10.50 it also stays silent where [the JIT may lose a
match](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat) of the class.
The JIT of 10.35 to 10.42, which PHP 8.0 to 8.3 bundle, looks for no repeat past a repeated group,
and may lose a match of one it finds after alternatives of two lengths: `/(?:19|1)(?:.|\n)+99/`
finds `1999`, where `/(?:19|1)[\s\S]+99/` finds nothing. From 10.43 to 10.49 only a pattern with
`(*PRUNE)`, `(*SKIP)` or `(*THEN)` is concerned.

Nor does it report a pattern that opens with another newline convention than `\n`, as `(*CR)`, `(*CRLF)`, `(*ANYCRLF)`, `(*ANY)` or `(*NUL)`: the dot then stops at another character, which neither `[\s\S]` nor the `s` flag refuses. `/(*CR)^(?:.|\n)$/` does not match `"\r"`, where `/(*CR)^[\s\S]$/` does.

**Example** (real `regex lint` output):
```
      → /(.|\n)/
    WARN Alternation ".|\n" at offset 1 is an anti-pattern for matching any character including newlines.
         ↳ Use the "s" (PCRE_DOTALL) flag to make "." match newlines, or use [\s\S] instead of (.|\n).
```

**Fix:** Use the `s` flag so the dot crosses newlines, or write `[\s\S]`.

---

**Try it.** [Open `/(.|\n)/` in the playground](/#pattern=%2F%28.%7C%5Cn%29%2F&subject=a%0Ab): the finding is in the Diagnostics tab.
