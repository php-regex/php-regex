---
description: "One literal alternative that is a prefix of another, as (a|aa)+b: the backtracking it causes, and how to write what the branches share once."
head_title: "(a|aa)+ in PHP regex: overlapping branches"
parent: /reference/rules/
quick_fix: "Write what the branches share once"
quick_fix_order: 14
rule_category: "Alternation"
rule_order: 3
rule_ids:
  - regex.lint.alternation.overlap
---
# Overlapping Alternation Branches

**Identifier:** `regex.lint.alternation.overlap`

**When it triggers:** One literal alternative is a prefix of another. In a repeated group, the engine can then read the same text through either branch, as `a` and `aa` in `(a|aa)+`.

**Visual Explanation:**
```
Pattern: /(a|aa)+b/
Input: "aaaaab"
The engine can split the a's as: a+a+a+a+a or aa+a+a+a, ...
Result: overlapping paths trigger heavy backtracking
```

**Example:**
```php
// VULNERABLE: "aa" is "a" read twice
preg_match('/(a|aa)+b/', $input);

// SAFER: leave out the branch that repeats another
preg_match('/a+b/', $input);

// VULNERABLE: "ab" starts with "a"
preg_match('/(?:a|ab)+c/', $input);

// SAFER: write what the branches share once
preg_match('/(?:ab?)+c/', $input);
```

**Fix:** Write what the branches share once, or leave out a branch that repeats another.

An atomic group, `(?>…)`, stops the backtracking too, but it changes the matches. It keeps the first branch that matches, so `(?>a|aa)` never takes `aa`, and [Unreachable Alternation Branch](unreachable-alternation-branch.md) reports it. With the longer branch first the group still gives nothing back: `/(?:a|ab)+bc/` matches `abc`, and `/(?>ab|a)+bc/` does not.

## Exact conditions

### Which rule reports the branch

A branch written twice is reported by [Duplicate Alternation Branches](duplicate-alternation-branches.md) and not compared here, unless that rule is off. A branch the loop never takes, as `AB` in `/(?:ab|AB)+x/i`, is reported here, and not by [Unreachable Alternation Branch](unreachable-alternation-branch.md): it costs time too.

### Case and locales

- Under `i` the texts are compared in one case: every letter under `/u`, and without it the letters the tables of the target's locale pair, the ASCII ones under `C`. In PHP, `"/(?:\xC9x|\xE9x)+/i"`, with raw bytes, is reported under `fr_FR.ISO8859-1`, where the Latin-1 tables pair `\xC9` with `\xE9`, and not under `C`. A byte is paired as the target's PCRE2 release reads the tables, and one they pair one way alone keeps its own case.
- An escape that names one character, `\x41`, `\x{E9}`, `\101`, `\o{101}`, `\N{U+E9}` or `\cA`, is literal text, as it is to the engine: `/(?:\x41x|ax)+/i` is reported as `/(?:Ax|ax)+/i` is, with the same message, `Alternation branches "Ax" and "ax" overlap.`, and `'/(?:\xC9x|\xE9x)+/i'`, written with escapes, under `fr_FR.ISO8859-1` as the raw bytes are.
- Each character is read in the case the options in force where it stands give it: an option setting at the start of a branch, `(?-i)`, or a group around it, `(?-i:…)`, reads the branch in its own case, so `/(?:(?-i)Ax|(?-i)ax)+/i` is not reported, and the setting holds in the branches after its own, as PCRE reads it.
- Two characters meet when they are the same or, where either is read caselessly, one letter in two cases: `/(?:(?i:A)x|ax)+/` is reported, `/(?:(?i:A)x|aX)+/` is not.
- Under `/u` an ASCII letter keeps its own case where the tables of the target's locale give it no other, as PCRE2 compares a letter written alone: under glibc's `tr_TR.UTF-8`, which gives `i` and `I` none, `/(?:i|I)+$/iu` is not reported; `k` and `s`, which Unicode pairs with the Kelvin sign and the long s, keep both cases.
- Under `(*TURKISH_CASING)`, which pairs `i` with `İ` and `I` with `ı`, two characters that start with one byte, the rule stays silent in a pattern that may read a letter caselessly.

---

**Try it.** [Open `/(a|aa)+b/` in the playground](/#pattern=%2F%28a%7Caa%29%2Bb%2F&subject=aaaab): the finding is in the Diagnostics tab.
