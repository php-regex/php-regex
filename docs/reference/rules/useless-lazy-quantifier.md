---
description: "A lazy quantifier that writes the same matches as its greedy form on every subject, as /(a+?)b/: a style rule the automata prove before they speak."
head_title: "PHP regex lazy quantifier that changes nothing"
parent: /reference/rules/
rule_category: "Quantifiers"
rule_order: 10
rule_ids:
  - regex.lint.quantifier.uselessLazy
---
# Useless Lazy Quantifier

**Identifier:** `regex.lint.quantifier.uselessLazy` (off by default)

**When it triggers:** A lazy quantifier writes the same `$matches` as its greedy form on every subject: `/(a+?)b/` and `/(a+)b/` stop at the same `b`, since the run cannot take one, and a fixed count such as `a{3}?` has nothing to choose. A style rule: turn it on with `"quantifier.uselessLazy": true` under `checks.lint.rules`.

**Example:**
```php
// INFO: lazy for nothing
preg_match('/(\d+?)\D/', 'ab12x', $m);  // "12x", "12"

// PREFERRED: the same $matches
preg_match('/(\d+)\D/', 'ab12x', $m);   // "12x", "12"
```

**Fix:** Drop the `?`.

## Exact conditions

### How the rule decides

- The automata prove the two patterns equivalent before the rule speaks, from any offset (a pattern with a start anchor is asked again with the anchor failing).

### When the rule stays silent

- It stays silent where the lazy marker matters (`/(a+?)a/` on `aaa` captures `a`, the greedy form `aa`), under `U`, where `+?` is the greedy one, where nothing that can fail follows a variable count (`quantifier.lazyEnd` reports that), in a pattern that may match the empty string, through a call of a group that may match nothing as well (after an empty match, `preg_match_all()`, `preg_replace()` and `preg_split()` try again for a non-empty one, where the two forms part: `/(\d+?,?)??/` finds `1` and `2` in `12`, the greedy form `12`) or that sets a `(*LIMIT_MATCH=…)`, `(*LIMIT_DEPTH=…)` or `(*LIMIT_HEAP=…)`, which the lazy form, backtracking more, may reach first, and past the eighth question it asks the automata about in a pattern.
- Nor does it speak in a pattern where a call runs a repeat whose count may vary, `a+` or `a{2,3}` but not `a{2}` nor a repeated call, in the group it calls or anywhere when the pattern calls itself whole and the target is older than PCRE2 10.50: the automata read PCRE2's interpreter, and its JIT reads such a pattern by how all of it is written. `/b*?(a*b)c(?1)d/` finds `abcabd` in `abcabcabd` with the JIT, where `/b*(a*b)c(?1)d/` finds `bcabd`, from PCRE2 10.39 to 10.50.
- Nor does it speak in a pattern [the target's JIT may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat), whether it loses a match there or not.

---

**Try it.** [Open `/(\d+?)\D/` in the playground](/#pattern=%2F%28%5Cd%2B%3F%29%5CD%2F&subject=ab12x): the rule is off by default, so the Diagnostics tab shows the findings of the rules that are on.
