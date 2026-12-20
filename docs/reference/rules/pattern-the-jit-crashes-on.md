---
description: "The JIT of PCRE2 10.47 to 10.49 crashes PHP on /(a(?R(1)))*+b/: the compat.jitCrash error, the shapes it covers, and the fix."
head_title: "A PHP regex the PCRE2 JIT crashes on"
parent: /reference/rules/
rule_category: "Compatibility & Limitations"
rule_order: 2
rule_ids:
  - regex.lint.compat.jitCrash
---
# Pattern the JIT Crashes On

**Identifier:** `regex.lint.compat.jitCrash`

**When it triggers:** The project's target runs PCRE2 10.47, 10.48 or 10.49, and a capturing
group repeated possessively without an upper bound (`*+`, `++`, `{n,}+`) holds a call
that returns that same group: `/(a(?R(1)))*+b/`, `(?1(2))` inside group 2 under `++`,
`/(?<n>a(?R(<n>)))*+b/`. The call may stand anywhere in the group, in a nested group, an
alternative or a lookahead. The JIT of those releases gives the group a frame of the wrong size
and writes past it (advisory GHSA-xp6h-2mfg-88g9, fixed in PCRE2 10.50): PHP 8.4 linked to
10.49 dies on `"aaab"` with SIGBUS or SIGSEGV. The interpreter is safe. PHP bundles none of these
releases; a PHP linked to the system's PCRE2, as Homebrew builds it, runs them.

The rule reports the shapes the JIT of 10.49 was seen to crash on, and a repeat that needs the
group twice or more (`{2,}+`), the shape of the regression test the fix adds, on which a write
out of bounds need not crash to corrupt memory. A bounded repeat (`?+`, `{0,5}+`), an atomic
group around a greedy repeat, a greedy repeat, a group the repeat is not on, and a call that
returns another group are left alone. So is a pattern that starts with `(*NO_JIT)`, and a target of PCRE2 10.50
or later. The [PCRE page](../../concepts/pcre.md#a-jit-bug-in-pcre2-1047-to-1049) lists what was
measured.

**Message:** `Capturing group 1 "(a(?R(1)))" repeated with "*+" holds "(?R(1))", a call that returns it, at offset 0: the JIT of PCRE2 10.49 writes out of bounds on it and may crash PHP (advisory GHSA-xp6h-2mfg-88g9, fixed in PCRE2 10.50).`

**Example:**
```php
// ERROR on PCRE2 10.47 to 10.49 with pcre.jit=1: the process dies
preg_match('/(a(?R(1)))*+b/', 'aaab');

// PREFERRED: the same pattern, run by the interpreter
preg_match('/(*NO_JIT)(a(?R(1)))*+b/', 'aaab');
```

**Fix:** Start the pattern with `(*NO_JIT)`, which keeps its matches, or link PCRE2 10.50 or
later. Dropping the possessive quantifier, or the argument of the call that names the group
around it, also avoids the fault but may change what the pattern matches:
`/(a|a(?R(1)))*+a/` finds nothing in `"a"`, where `/(a|a(?R(1)))*a/` matches it. Check such a
rewrite against the subjects it must match.
