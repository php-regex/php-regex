---
description: "A backreference written before its group can be set, or to a group that is always empty, as \\1(a): why it adds no constraint, and where to move it."
head_title: "Useless backreference in a PHP regex"
parent: /reference/rules/
quick_fix: "Move it after its group, or remove it"
quick_fix_order: 20
rule_category: "Backreferences"
rule_order: 1
rule_ids:
  - regex.lint.backref.useless
---
# Useless Backreferences

**Identifier:** `regex.lint.backref.useless`

**When it triggers:** A backreference is used before its capturing group can be set or when the group is guaranteed to be empty.

A backreference inside a group that a subroutine call runs again is not reported: the call may run it after the group has captured, as in `/^(?:(a)|(\1))(?2)$/`. A recursive pattern (`(?R)`, `(?0)`) is not checked by this rule.

Nor is a backreference that a loop around it and its group runs after an earlier iteration has captured, where an iteration may skip the reference through another branch or an optional item: `/^(a|b\1)+$/`, the PCRE2 manual's example, matches `aba`, and `/^(?:x(a)|\1)+$/` matches `xaa`. Where every way through the loop passes the reference first, as in `/^(a\1)+$/`, no iteration ever sets the group, and the reference is reported.

The other branch of a conditional is such a way too: `/^(?(1)\1|(a))+$/` matches `aa`, its first iteration capturing `a`, its second reading it. Under a test of the group itself, the "no" branch runs only while the group is unset, and a reference to it there is reported: in `/(?:(?(1)b|\1)(a))+/` it never matches.

A reference to a group that always captures an empty string is reported only where the group has always taken part by the time the reference runs. A reference to a group that did not take part fails, so where the group may be skipped the reference is a test: `/(\b)?a\1/` does not match `ba`, which `/(\b)?a/` matches, and it is not reported. The same holds for a group in another alternative, under a count that may be zero, or in a negative lookaround.

For a target before PCRE2 10.50, a reference to an empty group also stays where [the JIT may lose a match](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat) without it. The JIT of 10.35 to 10.42, which PHP 8.0 to 8.3 bundle, looks for no repeat past a reference, and may lose a match of one it finds after alternatives of two lengths: `/()(?:19|1)\1\d+99/` finds `1999`, where `/()(?:19|1)\d+99/` finds nothing. From 10.43 to 10.49 only a pattern with `(*PRUNE)`, `(*SKIP)` or `(*THEN)` is concerned.

**Example:**
```php
// WARNING: Backreference appears before the group closes
preg_match('/\1(a)/', $input);

// WARNING: Capturing group is always empty
preg_match('/(\b)a\1/', $input);

// PREFERRED: Move the backreference after the group
preg_match('/(a)\1/', $input);
```

**Fix:** Move the backreference after the capturing group or remove it if it adds no constraint.

---

**Try it.** [Open `/\1(a)/` in the playground](/#pattern=%2F%5C1%28a%29%2F&subject=aa): the finding is in the Diagnostics tab.
