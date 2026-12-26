---
description: "An empty non-capturing or atomic group, (?:) or (?>), matches the empty string and changes nothing: what to remove, and the exceptions that matter."
head_title: "Empty group (?:) in a PHP regex"
parent: /reference/rules/
rule_category: "Groups"
rule_order: 2
rule_ids:
  - regex.lint.group.empty
---
# Empty Group

**Identifier:** `regex.lint.group.empty`

**When it triggers:** A non-capturing or atomic group is empty, `(?:)` or `(?>)`: it matches the empty string and changes nothing.

**Example:**
```php
// WARNING: the group does nothing
preg_match('/a(?:)b/', 'ab');  // 1

// PREFERRED
preg_match('/ab/', 'ab');      // 1
```

**Fix:** Remove the group.

## Exact conditions

### Groups that are not reported

- An empty capturing group `()` is a placeholder that numbers a group and is left alone, as are empty lookarounds, which have rules of their own.
- So is a `(?:)` that keeps an escape apart from the digit after it, the form the library's own printer writes: `(a)\1(?:)0` is not `(a)\10`, and `\01(?:)2` is not the newline `\012`; one that keeps braces from a count, `a{(?:)2}`, `a{1,(?:)2}` or `a{(?:),2}` (`{,2}` is a quantifier since PCRE2 10.43); and one a quantifier repeats: `a(?:)?` matches `a` alone, `a?` the empty string too.
- An unbounded repeat of an empty group, `(?>)+`, is `regex.lint.quantifier.emptyRepeat`'s.

### Groups that decide what PCRE2 makes possessive

- So is an empty group PCRE2 enters to choose which repeats it makes possessive: `/a+(?>(?:)|b)a/` finds `aa`, where `/a+(?>|b)a/` finds nothing.
- The engine enters it inside an atomic group, or a possessive repeat of a group, that may match nothing, on its way from a repeated character, no further than the first character that must be there: `(?:)` is reported in `/a+x(?>(?:)|b)a/`, and in `/a+(?:)(?>(?:b)?)a/`, outside the atomic group.
- A repeat that runs lazy, which PCRE2 leaves as written, counts for nothing: `(?:)` is reported in `/a+?(?>(?:)|b)a/`, and stays in `/a+?(?>(?:)|b)a/U`.

### Engine quirks the rule works around

- Every empty group stays in a pattern where a call runs a repeat whose count may vary, `a+` or `a{2,3}` but not `a{2}` nor a repeated call, in the group it calls or anywhere when the pattern calls itself whole and the target is older than PCRE2 10.50: with the JIT, `/(a+(?:)c)x(?1)d/` finds `acxacd` in `acxacxacd`, `/(a+c)x(?1)d/` nothing, and `/(?>)(a+b)c(?1)d/` finds `abcabd` in `abcabcabd` from PCRE2 10.44, `/(a+b)c(?1)d/` nothing.
- For a target before PCRE2 10.44 every empty group also stays in a pattern that holds an atomic group, or a group repeated by `{1}+`, `{1,2}+` or `{2,}+`, with one character repeated without an upper bound in it, as `(?:)` in `/(?>b*+..+|(?:))b/`: the JIT of 10.35 to 10.42, which PHP 7.4.12 to 8.3 bundle, may go on through a branch the group never tried, and `/(?>b*+..+|)b/` finds `b` in `bbaa` with it, where its interpreter finds nothing. A group made of characters around one `a*` or `a+` that is not lazy, that no repeat around it runs twice and with nothing before it but anchors, boundaries, comments and, for a target from 10.38 on, lookarounds, is read right by that JIT, and `(?:)` is reported in `/(?>a+)b(?:)c/`.
- Every empty group stays in a pattern [the target's JIT may misread](../../concepts/pcre.md#matches-the-jit-loses-at-a-repeat), whether it loses a match there or not. With the JIT of 10.37 to 10.42, which PHP 8.1 to 8.3 bundle, `/(?:19|1)(((((?:)))))\d+99/` finds `1999`, and `/(?:19|1)(((())))\d+99/` finds nothing.
- Every empty group stays, too, in a pattern where a group or a condition repeated no time holds, in an alternative after its first, a repeat from zero without bound, an anchor, an assertion or a positive lookahead: PCRE2 reads that alternative as the item the pattern opens with once it has passed over what stands before, and `/(?:)(?:x|.*){0}a/` finds `a` in `ba`, with the JIT and without, where `/(?:x|.*){0}a/` finds nothing.
- Every empty group stays as well, without `u` or `(*UCP)`, or under `(?aS)` or `(?a)`, in a pattern that holds a repeat of `\h` or `\v` before `\S`, or of `\S` before `\h`, `\v` or `\R`: PCRE2 makes it possessive as if they shared no character, though `\S` takes 0x85 and 0xA0 under `C`'s tables, and stops a lazy one at the end of a group, so `/^\v+?(?:)\S\z/` finds `\x85\x85` where `/^\v+?\S\z/` finds nothing. A target that names a locale whose tables hold the byte in `\s` reports them.
- Every empty group stays, too, where PCRE2 may look for the character a lookahead asserts in the wrong place, in the pattern as written or with any choice of its empty groups, its repeats of zero copies and its redundant brackets taken out. A group before that character keeps PCRE2 from it: `/(?:)(?=a)b?A/i` finds `a`, where `/(?=a)b?A/i` finds nothing, and so does `/(?:(?:)(?:))(?=a)b?A/i`, whose three groups all stay. Before PCRE2 10.45 it stays in `/(?:)(?=a)b?a/` as well, and is reported from 10.45 on, where `/(?=a)b?a/` finds `a` too.
- Every empty group stays, for every target, where a `(*COMMIT)`, with a name or without, runs before the pattern reads a character: it ends the search at the first start PCRE2 tries, and a group there decides which one that is. `/(?:)(*COMMIT:c)(?=a)\w/` finds nothing in `ba`, where `/(*COMMIT:c)(?=a)\w/` finds `a`. The group is reported in `/^(?:)(*COMMIT)a/`, which has one start to try, and in `/b(*COMMIT)(?:)a/`.
- So does every empty group in a pattern that holds a repeat of a Unicode property before another one PCRE2 holds apart though they share a character, `\w` before `\p{Pc}` under `u`: `/^\w+?(?:)\p{Pc}$/u` finds `a__` where `/^\w+?\p{Pc}$/u` finds nothing. The [solver page](../logic-solver.md) lists the pairs.

---

**Try it.** [Open `/a(?:)b/` in the playground](/#pattern=%2Fa%28%3F%3A%29b%2F&subject=ab): the finding is in the Diagnostics tab.
