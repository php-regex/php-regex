---
description: "A capturing group that is empty wherever the pattern matches, as $1 in /^\\w+(\\d*)$/: how the automata prove it, and how to narrow what precedes it."
head_title: "A capture group that always captures nothing"
parent: /reference/rules/
rule_category: "Groups"
rule_order: 3
rule_ids:
  - regex.lint.group.alwaysEmptyCapture
---
# Capture That Never Captures Text

**Identifier:** `regex.lint.group.alwaysEmptyCapture`

**When it triggers:** A capturing group is empty or unset wherever the pattern matches: in
`/a+(a*)/` the greedy `a+` takes every `a`, so `$1` is always `""`; in `/^\w+(\d*)$/` `\w+`
takes the digits.

The automata prove it: the pattern with the group's body removed writes the same `$matches` on
every subject and in every call, from offset 0, from further on, where a start anchor no longer
holds (`/^.|.(c)/s` fills `$1` there), and in the second try `preg_match_all()` makes after an
empty match. So `/a*(a*)/` and the last group of `/^(.*(.*(.*)))/` are reported, though both
patterns may match nothing.

A group right after an end anchor is reported too: in `/^.*$(.*)/` nothing is left to read after
`$`. `$` and `\Z` also match before a final newline, so `/^a*$(\s*)/`, which captures that
newline, is not. Under `m`, `$` matches at the end of each line: only `\Z` and `\z` are read as
the end there, and only `\z` under another newline convention, as `(*CRLF)`.

It stays silent on:

- a group with nothing in it, `()`, which is a marker, and a group whose body must read a character;
- a group in a branch reset (`(?|...)`), whose number another alternative may fill;
- a group `quantifier.lazyEnd` already explains (`/^L_(.*?)/`);
- a group in a repeat of zero copies, which defines a group a call may reach (`/(b){0}/`);
- a group after an end anchor whose body holds an assertion, `\b` or a lookaround, as in
  `/^\w+\.\w+$([a-z]*(?<!\.php))/`: it captures nothing, and still refuses `index.php`;
- a group after an end anchor in a pattern that holds a back reference, a condition or a call,
  whatever they read;
- a group a reference or a call reads, which the automata do not follow, and any group past the
  eighth question it asks them about in a pattern.

**Example:**
```php
// WARNING: $1 is always ""
preg_match('/^(\w+)(\d*)$/', 'abc123', $m);  // ["abc123", "abc123", ""]

// PREFERRED
preg_match('/^([a-z]+)(\d*)$/', 'abc123', $m);  // ["abc123", "abc", "123"]
```

**Fix:** Remove the group, or narrow what precedes it so the group can read text. Move a group written after an end anchor before it, or remove it.

The hint does not say to remove the group in a pattern [the target's JIT may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat), whether it loses a match there or not. With the JIT of 10.35 to 10.42, which PHP 7.4.12 to 8.3 bundle, `/(?:19|1)(9??)\d+99/` finds `1999`, and `/(?:19|1)\d+99/` finds nothing.

---

**Try it.** [Open `/^(\w+)(\d*)$/` in the playground](/#pattern=%2F%5E%28%5Cw%2B%29%28%5Cd%2A%29%24%2F&subject=abc123): the finding is in the Diagnostics tab.
