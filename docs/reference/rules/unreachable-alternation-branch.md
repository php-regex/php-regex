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
- **An earlier branch matches all the branch matches.** In `/(?:\s|\t)+x/`, `\s` matches a tab too. When what follows fails after the tab, it fails after the same tab read by `\t`.

Both are proven on the strings the branches match, not guessed from their first letters. The rule stays silent where those strings do not decide:

- one of the two branches holds an anchor, a lookaround, an atomic group, a possessive repeat, `\R` or `\X`;
- one of the two holds a capturing group, and a back reference, a condition or a scan, `(*scs:(1)…)`, stands in the pattern: it may read which branch matched;
- the branch holds a capturing group, and a call such as `(?1)` stands in the pattern;
- under `(*CRLF)`, `(*ANYCRLF)` or `(*ANY)` the branch writes a `\r` or a `\n`: PCRE searches a pattern that writes one from more places. Under `(*CRLF)` a dot is not read either, for it refuses the `\r` of a `\r\n`.

A branch written twice is reported by [Duplicate Alternation Branches](duplicate-alternation-branches.md), unless it holds a capturing group: in `/(a)|(a)/`, `$2` is never set, and this rule says so.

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

**Fix:** Put the longer branch before the shorter one. When an earlier branch matches all the branch matches, remove the branch.

---

**Try it.** [Open `/(temp|templates|tmp)/` in the playground](/#pattern=%2F%28temp%7Ctemplates%7Ctmp%29%2F&subject=templates): the finding is in the Diagnostics tab.
