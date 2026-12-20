---
description: "The PCRE2 JIT refuses (*ACCEPT) in a non-atomic assertion, and PHP warns at each compile: the compat.jitUnsupported warning, the releases, and the fix."
head_title: "A PHP regex the PCRE2 JIT does not compile"
parent: /reference/rules/
rule_category: "Compatibility & Limitations"
rule_order: 3
rule_ids:
  - regex.lint.compat.jitUnsupported
---
# Pattern the JIT Does Not Compile

**Identifier:** `regex.lint.compat.jitUnsupported`

**When it triggers:** A non-atomic assertion, `(*napla:...)`, `(?*...)`, `(*naplb:...)` or
`(?<*...)`, holds a verb the JIT of the target's PCRE2 does not compile there, at any depth:
in a nested group, a conditional, a `(?(DEFINE)...)` group, or a group repeated `{0}`. PHP then
warns each time it compiles the pattern, and runs it in the interpreter, which matches as the JIT
would. The verbs depend on the release:

| PCRE2 | Refused in a non-atomic assertion | What PHP does |
|-------|-----------------------------------|---------------|
| 10.45 and later | `(*ACCEPT)`, in a substring scan `(*scs:...)` too | warns `JIT compilation failed: feature is not supported by the JIT compiler` at each compile |
| 10.35 to 10.44 | `(*ACCEPT)`, `(*COMMIT)`, `(*PRUNE)`, `(*SKIP)`, and `(*THEN:NAME)` with a name | warns `Allocation of JIT memory failed, PCRE JIT will be disabled...`, and turns its JIT off for every pattern it compiles after this one |
| 10.34 | every non-atomic assertion | as from 10.35 to 10.44 |

`(*ACCEPT)` in an atomic assertion such as `(?=...)`, after the assertion, or in a group the
assertion calls is compiled, and so are `(*MARK:NAME)`, `(*THEN)` without a name and `(*FAIL)`.
A verb inside `\Q...\E` or a comment is text. A pattern that starts with `(*NO_JIT)` is left alone. An
assertion inside another gets one finding, at the first verb refused.

**Message:** `Non-atomic lookahead "(*napla:a(*ACCEPT))" holds "(*ACCEPT)" at offset 9: the JIT of PCRE2 10.50 does not compile it, so PHP warns "JIT compilation failed: feature is not supported by the JIT compiler" each time it compiles the pattern, and runs it without the JIT.`

On PCRE2 10.44 and earlier the message gives the consequence: `Non-atomic lookbehind "(?<*a(*COMMIT))" holds "(*COMMIT)" at offset 5: the JIT of PCRE2 10.44 does not compile it, so PHP warns "Allocation of JIT memory failed" when it compiles the pattern, runs it without the JIT, and turns the JIT off for every pattern compiled after it in the process.`

**Example:**
```php
// WARNING with pcre.jit=1: preg_match(): JIT compilation failed: feature is not supported by the JIT compiler
preg_match('/(*napla:a(*ACCEPT))b/', 'ab');

// PREFERRED: the same matches, run by the interpreter, without the warning
preg_match('/(*NO_JIT)(*napla:a(*ACCEPT))b/', 'ab');
```

**Fix:** Start the pattern with `(*NO_JIT)`. The interpreter already runs the pattern, so its
matches stay the same, and PHP no longer warns. On PCRE2 10.44 and earlier this also keeps the
JIT on for the patterns compiled after it.
