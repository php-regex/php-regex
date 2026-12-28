---
description: "The same alternative written twice in an alternation, as (a|a): the rule that reports it, and the single literal or character class to write instead."
head_title: "Duplicate branch in a PHP regex alternation"
parent: /reference/rules/
quick_fix: "Keep one branch"
quick_fix_order: 15
rule_category: "Alternation"
rule_order: 1
rule_ids:
  - regex.lint.alternation.duplicateDisjunction
---
# Duplicate Alternation Branches

**Identifier:** `regex.lint.alternation.duplicateDisjunction`

**When it triggers:** The same alternative appears more than once.

Two branches are the same when they read the same text with the same flags. A standalone setting such as `(?i)` holds for the branches after it, so in `/(?:(?i)a|a)/` the second `a` reads caselessly too, and is reported. A branch whose own setting reaches the branches after it is not: in `/(?:(?i)a|(?-i)x|(?i)a|b)/` the second `(?i)a` makes `b` caseless, and without it the pattern no longer matches `B`. The options of `a` count too: `/(?a)(?:\d|(?-aD)\d)/u`, whose second branch alone matches a digit past ASCII, is not reported, and `/(?a)(?:\d|(?aD)\d)/u` is.

The rule stays silent where a call runs a part of the pattern that repeats something, as in `/(a*b|a*b)c(?1)d/`: PCRE's JIT needs both branches there to find `abcabd` in `abcabcabd`. It stays silent too, for a target of PCRE2 10.35 to 10.43, where an atomic group of the pattern repeats a character without an upper bound: the JIT may take the second branch of `/(?:a|a)(?>b+|)b/`, and finds `ab`. In any other pattern [the target's JIT may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat), whether it loses a match there or not, the finding comes without a hint: with the JIT of 10.44, which PHP 8.4 and 8.5 bundle, `/(?:b|b)b+?(*PRUNE)ab/` finds `bbab` in `bbbab`, and `/(?:b)b+?(*PRUNE)ab/` finds nothing.

**Example:**
```php
// WARNING: Duplicate branch
preg_match('/(a|a)/', $input);

// PREFERRED: Use a single literal
preg_match('/a/', $input);
```

**Fix:** Remove duplicates or use a character class.

---

**Try it.** [Open `/(a|a)/` in the playground](/#pattern=%2F%28a%7Ca%29%2F&subject=a): the finding is in the Diagnostics tab.
