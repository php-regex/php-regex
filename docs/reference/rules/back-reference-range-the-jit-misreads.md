---
description: "The JIT of PCRE2 10.48 and 10.49 may write past its memory on /(a+)\\1{2,}+b/: the compat.jitBackrefRange warning and its fix."
head_title: "A back reference range the PCRE2 JIT misreads"
parent: /reference/rules/
rule_category: "Compatibility & Limitations"
rule_order: 4
rule_ids:
  - regex.lint.compat.jitBackrefRange
---
# Back Reference Range the JIT Misreads

**Identifier:** `regex.lint.compat.jitBackrefRange`

**When it triggers:** The project's target runs PCRE2 10.48 or 10.49, and a back reference is
repeated possessively with a count range whose two bounds differ: `\1{2,}+`, `\1{2,5}+`,
`\k<n>{3,}+`, `\g{-1}{1,3}+`. PCRE2 10.48 compiles such a repeat in place, where earlier
releases wrapped the reference in an atomic group, and the JIT of 10.48 and 10.49 reads its
bounds from the wrong place: where the bytes it reads happen to be equal, it leaves out the room
for the count and writes past its memory (advisory GHSA-q9x7-hgmq-fm6m, fixed in PCRE2 10.50).
Measured on PHP 8.4 linked to 10.48 and to 10.49, `pcre.jit=1`:
`preg_match('/(*NO_START_OPT)(?i)(a+)\1{2,}+\x00a/u', "aaa\0a", $m)` returns `false` with the
warning `Get subpatterns list failed`, and `preg_replace()` returns `null`, where the interpreter,
and the JIT of 10.44, 10.47 and 10.50, match `aaa\0a`; some shapes bring PHP down. PHP bundles
none of these releases; a PHP linked to the system's PCRE2, as Homebrew builds it, runs them.

Whether the room goes depends on the compiled bytes after the repeat, which the linter does
not write: the rule reports every count range with two different bounds on a back reference.
`*+`, `++`, `?+` and the same counts in braces (`{0,}+`, `{1,}+`, `{0,1}+`) compile to other
codes, and a single count (`{2}+`) needs no room: they are left alone. So are a greedy or a
lazy range, a range on a group around the reference (`(?:\1){2,}+`) or on a class, a pattern
that starts with `(*NO_JIT)`, and a target of PCRE2 10.47 or earlier, or 10.50 or later.

**Message:** `Back reference "\1" repeated with "{2,}+" at offset 4: the JIT of PCRE2 10.49 may leave out the room for its count and write past its memory, so that preg_match() returns false, with the warning "Get subpatterns list failed", where the pattern matches, or PHP crashes (advisory GHSA-q9x7-hgmq-fm6m, fixed in PCRE2 10.50).`

**Example:**
```php
// WARNING on PCRE2 10.48 and 10.49 with pcre.jit=1: false, where the pattern matches
preg_match('/(*NO_START_OPT)(?i)(a+)\1{2,}+\x00a/u', "aaa\0a", $matches);

// PREFERRED: the same pattern, run by the interpreter
preg_match('/(*NO_JIT)(*NO_START_OPT)(?i)(a+)\1{2,}+\x00a/u', "aaa\0a", $matches);
```

**Fix:** Start the pattern with `(*NO_JIT)`, which keeps its matches, or link PCRE2 10.50 or
later. Dropping the possessive quantifier may change what the pattern matches: check such a
rewrite against the subjects it must match.

The ReDoS confirmation and the `redos` command run a pattern the rule reports without the JIT
when the running PCRE2 is 10.48 or 10.49, as they do for
[a call that returns groups](../../concepts/pcre.md#a-jit-bug-in-pcre2-1047-to-1049): the
same reading decides both. The ReDoS analysis then asks nothing of the JIT either, and its
`min_repetitions_under_jit` is `null`.
