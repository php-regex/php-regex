---
description: "A branch such as core in ^(core|[a-z]+)$ changes no match, for a later branch matches it too. When the style rule reports one, how it is proven, and the fix."
head_title: "An alternation branch that changes nothing"
parent: /reference/rules/
rule_category: "Alternation"
rule_order: 7
rule_ids:
  - regex.lint.alternation.redundant
---
# Redundant Alternation Branch

**Identifier:** `regex.lint.alternation.redundant` (off by default)

**When it triggers:** The pattern gives the same matches without a branch, because a later branch matches everything the branch matches. In `/^(core|[a-z][a-z0-9_]+)$/`, `[a-z][a-z0-9_]+` reads `core` too, and `$` makes both end at the same place.

The rule compares the pattern with the same pattern without the branch: they must write the same `$matches` in every call, on every subject, from every offset. So `/(core|[a-z]+)/` is not reported, for it finds `core` in `corex` and `[a-z]+` alone finds `corex`. A branch that holds a capturing group is not reported either: `$matches` tells whether it was taken. The rule stays silent when the pattern holds a lookaround, a `\b` or anything else the comparison does not read, when it sets a limit such as `(*LIMIT_MATCH=100)`, which the branch counts against, and past the eighth comparison in one pattern. It stays silent too in a pattern [the target's JIT may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat), whether it loses a match there or not: with the JIT of 10.35 to 10.42, which PHP 7.4.12 to 8.3 bundle, `/(?:1|19|\d)\d+99/` finds `1999` in `1999`, and `/(?:19|\d)\d+99/` finds nothing in it.

Such a branch is often written on purpose: it names a case the reader should know. This is why the rule is a style rule. Turn it on with `"alternation.redundant": true` under `checks.lint.rules`, or for one run with `--enable-rule=alternation.redundant`.

A branch that PCRE never takes, because an *earlier* branch wins, is another mistake, reported by default: see [Unreachable Alternation Branch](unreachable-alternation-branch.md). Both can be found in one alternation: in `/^(?:core|[a-z]+|foo)$/`, `core` changes nothing and `foo` is never taken. When only two branches repeat each other, one finding is enough: in `/^(?:foo|FOO)$/i`, `FOO` is never taken, and `foo` is not reported for it. An alternation whose branches overlap in a loop is left to the rules on [overlapping branches](overlapping-alternation-branches.md).

**Message:** `Alternation branch "core" at offset 2 changes nothing: without it the pattern gives the same matches.`

**Example:**
```php
// STYLE: "core" is one of the names [a-z][a-z0-9_]+ matches
preg_match('/^(core|[a-z][a-z0-9_]+)$/', $input);

// PREFERRED
preg_match('/^([a-z][a-z0-9_]+)$/', $input);
```

**Fix:** Remove the branch, or keep it for the reader and [silence the finding](/guides/cli/) on that line with `// @regex-ignore alternation.redundant`.

---

**Try it.** [Open `/^(core|[a-z]+)$/` in the playground](/#pattern=%2F%5E%28core%7C%5Ba-z%5D%2B%29%24%2F&subject=core): the rule is off by default, so the Diagnostics tab shows the findings of the rules that are on.
