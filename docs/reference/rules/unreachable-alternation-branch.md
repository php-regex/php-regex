---
description: "PCRE tries the branches of an alternation from left to right: in (temp|templates) the second branch is never taken. The rule, its proof and the fix."
head_title: "An alternation branch a PHP regex never takes"
parent: /reference/rules/
rule_category: "Alternation"
rule_order: 6
rule_ids:
  - regex.lint.alternation.unreachable
---
# Unreachable Alternation Branch

**Identifier:** `regex.lint.alternation.unreachable`

**When it triggers:** A branch of an alternation is never taken, because a branch before it always matches first. PCRE tries the branches from left to right and keeps the first one that lets the pattern match. There are two cases:

- **The branch starts with a match of an earlier one, and nothing after the alternation can fail.** In `/(temp|templates|tmp)/`, `temp` matches the start of `templates`, the pattern ends there, and the match is `temp`. What follows matters: in `/^(temp|templates)$/`, `$` fails after `temp`, PCRE comes back and takes `templates`, and nothing is reported.
- **An earlier branch matches all the branch matches.** In `/^(?:\s|\t)x/`, `\s` matches a tab too. When what follows fails after the tab, it fails after the same tab read by `\t`.

Both are proven on the strings the branches match, not guessed from their first letters. The rule stays silent where those strings do not decide:

- one of the two branches holds an anchor, a `\b`, a lookaround, an atomic group, a possessive repeat, `\R` or `\X`;
- the earlier branch may match nothing, as in `/(?:a?|b)/`: `preg_match_all()` tries the next one after an empty match, and takes `b`;
- something after the alternation can fail, one of the two branches holds a capturing group, and a back reference, a condition or a scan, `(*scs:(1)…)`, stands in the pattern: it may read which branch matched;
- the branch holds a capturing group, and a call such as `(?1)` stands in the pattern;
- a call runs a part of the pattern that repeats something: in `/(a*b|b)c(?1)d/` PCRE's JIT needs the `b` branch to find `abcabd` in `abcabcabd`;
- the pattern repeats a character before a property PCRE2 takes for one that shares none with it: in `/^(?:\w+|a)\p{Pc}$/u`, `\w+` gives nothing back, and `a_` is found by the second branch;
- for a target of PCRE2 10.35 to 10.43, an atomic group of the pattern repeats a character without an upper bound: the JIT may take a branch it never tried, in that group or before it, and `/(?>b+|b)b/` finds `bb` in `bbb`, where `/(?>b+)b/` finds nothing;
- under `(*CRLF)`, `(*ANYCRLF)` or `(*ANY)` the branch writes a `\r` or a `\n`: PCRE searches a pattern that writes one from more places. Under `(*CRLF)` a dot is not read either, for it refuses the `\r` of a `\r\n`;
- the rule has asked eight questions about the pattern, one or two for each pair of branches, or read a very long list of them: it asks nothing more. Two branches of plain characters read in the same case, as `foo` and `foobar`, are compared without a question, and the second is still reported; one written with an escape such as `\x61`, or with a comment, takes questions.

In a pattern [the target's JIT may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat), whether it loses a match there or not, the finding comes without a hint: with the JIT of 10.44, which PHP 8.4 and 8.5 bundle, `/(?:.|9)b+?(*PRUNE)ab/` finds `bbab` in `1bbab`, and `/(?:.)b+?(*PRUNE)ab/` finds nothing.

One mistake is reported once, so other rules come first:

- [Duplicate Alternation Branches](duplicate-alternation-branches.md) reports a branch written twice, unless it holds a capturing group: in `/(a)|(a)/`, `$2` is never set, and this rule says so;
- [Empty Alternatives](empty-alternatives.md) reports an empty branch, as the second one of `/^(?:a||)$/`;
- [Overlapping Alternation Branches](overlapping-alternation-branches.md) and [Overlapping Character Sets](overlapping-character-sets.md) report the alternation when it is in a loop, as in `/(?:\s|\t)+x/`: there the useless branch costs time too. This rule reports the branch when they are off, and when the ReDoS analysis proves the loop linear, as in `/^(?:\s|\t)+/`;
- [Dot or Newline Alternation](dot-or-newline-alternation.md) reports `/(.|\n)/s`.

**Message:** `Alternation branch "templates" at offset 6 is never taken: "temp" before it always matches first.`

**Example:**
```php
// WARNING: finds "temp" in "templates"
preg_match('/(temp|templates|tmp)/', $input);

// PREFERRED: the longer word first
preg_match('/(templates|temp|tmp)/', $input);

// WARNING: "1.5" gives "1"
preg_match('/(\d+)|(\d+\.\d+)/', $input);

// PREFERRED: "1.5" gives "1.5"
preg_match('/(\d+\.\d+)|(\d+)/', $input);
```

**Fix:** The finding names one of three:

- put the branch before the one that wins, `(templates|temp)`, when it matches a longer text there;
- remove the branch when it matches nothing more, as `\t` after `\s`;
- remove one of the two when the other would never be taken in its turn: `(a|a+)` always stops after one `a`, and in `(a+|a)` it is `a` that is never taken.

---

**Try it.** [Open `/(temp|templates|tmp)/` in the playground](/#pattern=%2F%28temp%7Ctemplates%7Ctmp%29%2F&subject=templates): the finding is in the Diagnostics tab.
