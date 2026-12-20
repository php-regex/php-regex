---
description: "An anchor binds tighter than |: in ^a|b|c$ only a is anchored at the start and c at the end. Group the alternatives when you meant all of them."
head_title: "Anchors and alternation in PHP regex: ^a|b|c$"
parent: /reference/rules/
rule_category: "Anchors"
rule_order: 2
rule_ids:
  - regex.lint.anchor.alternationPrecedence
---
# Anchor Precedence in Alternation

**Identifier:** `regex.lint.anchor.alternationPrecedence`

**When it triggers:** An anchor binds tighter than `|`: `/^a|b|c$/` is `^a`, or `b` anywhere, or `c$`. The rule reports a pattern whose first alternative starts with an anchor, or whose last ends with one, while another alternative has none: `/^(?:a|b|c)$/` is often what was meant. It also reports two alternatives anchored on one side each, as `/^a|b$/`, where the pattern tests a subject: `^a` matches whatever follows it, and `b$` whatever precedes it. The rule speaks of intent and never says the pattern is wrong.

**Example:**
```php
// WARNING: "b" matches anywhere
preg_match('/^a|b|c$/', 'xbx');      // 1

// PREFERRED, if the anchors are meant for every alternative
preg_match('/^(?:a|b|c)$/', 'xbx');  // 0
```

```php
// WARNING: "123abc" and "abc123XX" match
preg_match('/^([12345]{1}\d{2})|([12345]{1}XX)$/', 'abc123XX');      // 1

// PREFERRED, if the anchors are meant for both alternatives
preg_match('/^(?:([12345]{1}\d{2})|([12345]{1}XX))$/', 'abc123XX');  // 0
```

```php
// SILENT: a replacement strips either end, as meant
preg_replace('/^<|>$/', '', '<a>');  // 'a'
```

**Fix:** Group the alternatives, as the tip shows, when the anchors are meant for all of them.

## Exact conditions

### Where the anchor counts

- It fires when the first alternative of the pattern starts with `^`, `\A` or `\G` (past the option settings, verbs and comments before it), or the last one ends with `$`, `\z` or `\Z`, and some alternative has an anchor on neither side.
- It fires as well when the first alternative starts with an anchor and the last ends with one, and the two are not the same piece apart from the anchor: `/^a|b$/`, `/^\s+|\s*$/`. This one depends on what the call does with the pattern: it fires where the call matches (`preg_match()`, `preg_match_all()`, `preg_grep()`, and the wrappers, assertions and constraints that test a subject) and where the call is unknown (a route requirement, a configuration value, a function the configuration or `#[RegexPattern]` names, a pattern the facade or the language server reads without a call).
- The anchor may sit inside a group that changes nothing about where the alternative matches (`(?:b$)`, `(b$)`, `(?>b$)`, a one-alternative `(?|b$)`) or be all a positive lookaround asserts (`b(?=$)`).

### When the rule stays silent

- Two alternatives anchored on one side each are left alone where the call replaces or splits: `preg_replace()`, `preg_replace_callback()`, `preg_replace_callback_array()`, `preg_filter()`, `preg_split()`, their wrappers, and a `RegexIterator` in `REPLACE` or `SPLIT` mode. There `/^<|>$/` strips, or cuts at, the `<` opening the subject and the `>` closing it, as meant. An alternative anchored on neither side is reported in every call.
- Two alternatives that are the same piece anchored at either end are left alone, as the trim idiom `/^\s+|\s+$/` is (or `/^\s*|\s*$/`, `/\A\s+|\s+\z/`): the pieces are compared as written, without the anchor and without the layout and comments at their ends. So is an alternative that is the anchor alone (`/a|$/`: <q>or the end</q>).
- As in SonarPHP, an anchor anywhere but the start of the first alternative and the end of the last shows the anchors are placed alternative by alternative, and the rule stays silent (`/^ +| +$|,/`, `/^a|b|^c/`), as it does under the `A` modifier, which anchors every alternative at the start.
- An alternative of verbs and comments only, as `(*FAIL)`, is not counted, and an empty one (`/^a|/`) is `regex.lint.alternation.empty`'s.
- A verb that ends the match attempt on backtracking, accepts at once or fails (`(*COMMIT)`, `(*PRUNE)`, `(*SKIP)`, `(*ACCEPT)`, `(*FAIL)`), in an alternative that reads something, leaves the rule silent: it can keep the engine from the other alternatives (`/(*COMMIT)^a|b/` and `/^(*COMMIT)a|b/` never match `b`), and a failing verb would carry into the grouped form, which then matches nothing. A `(*SKIP:n)` that no `(*MARK:n)` names is ignored by the engine, and by the rule.

### The rewrite in the tip

- The tip keeps the options before the anchor (`(?i)^(?:a|b)`), keeps text quoted with `\Q...\E` quoted (`^(?:a|\Qb)\E)` for `/^a|\Qb)\E/`), and leaves out the comments ending each alternative, so that it compiles under `/x`.
- A group holding the anchor alone leaves with it (`^(?:a|b)` for `/(?:^)a|b/`), but a capturing group stays, keeping its number, and a group setting `m` moves as written (`(?m:^)(?:a|b)`).

---

**Try it.** [Open `/^a|b|c$/` in the playground](/#pattern=%2F%5Ea%7Cb%7Cc%24%2F&subject=xbx): the finding is in the Diagnostics tab.
