---
description: "A | inside [...] is a literal character, so [error|failure] matches one character of those words: write (error|failure) for the alternation."
head_title: "| is literal inside a PHP regex character class"
parent: /reference/rules/
quick_fix: "Write an alternation, (error|failure)"
quick_fix_order: 19
rule_category: "Character Classes"
rule_order: 5
rule_ids:
  - regex.lint.charclass.suspiciousPipe
---
# Alternation-like Character Classes

**Identifier:** `regex.lint.charclass.suspiciousPipe`

**When it triggers:** A character class holds a `|` written as an "or". Inside `[...]` it is the character `|` itself, and the class matches it too. The rule reports a `|` that stands between two members of the class, when one of these is true:

- the members on both sides are letters or digits, or sets of them: a range, a shorthand such as `\w`, a POSIX class or a property. `[W|F]`, `[1|2]`, `[jpg|png]`, `[a-z|0-9]` and `[\w|\s]` are reported;
- the class holds two such `|` or more: `[(_|\.|\-)]`. Two side by side, `[a||b]`, are not counted: the second is reported as [a repeated member](redundant-character-class-elements.md).

A class that really lists the pipe holds it once, beside the other signs, and is not reported: `[|,;]`, `[a-z|]`, `[<|>]`, `[,|\s]`. A pipe escaped or quoted, `\|` or `\Q|\E`, is never reported.

A character such a class writes twice, as the `p` and the `g` of `[jpg|png]`, comes from the same mistake: the rules on repeated members leave the class to this one.

**Example:**
```php
// WARNING: | is literal inside []
preg_match('/[error|failure]/', $input);

// PREFERRED: Use alternation
preg_match('/(error|failure)/', $input);

// WARNING: matches "|" as well as "W" and "F"
preg_match('/^[W|F]$/', $input);

// PREFERRED: list the characters
preg_match('/^[WF]$/', $input);
```

**Fix:** Write an alternation group when you mean words. Leave the `|` out when you mean one of the characters. When the pipe is meant, write it `\|`.

---

**Try it.** [Open `/[error|failure]/` in the playground](/#pattern=%2F%5Berror%7Cfailure%5D%2F&subject=error): the finding is in the Diagnostics tab.
