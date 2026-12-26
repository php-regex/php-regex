---
description: "Without a comma between its counts, {1-3} is no quantifier: PCRE reads the braces as text, so \\d{1-3} never matches 12. What the rule reads, and the fix."
head_title: "Braces a PHP regex reads as text, as \\d{1-3}"
parent: /reference/rules/
rule_category: "Quantifiers"
rule_order: 13
rule_ids:
  - regex.lint.quantifier.literalBraces
---
# Braces Read as Text

**Identifier:** `regex.lint.quantifier.literalBraces`

**When it triggers:** Two counts stand in braces without a comma between them, after something that can be repeated: `\d{1-3}`. PCRE accepts the pattern and reads the braces as text. Nothing is repeated: `/^\d{1-3}$/` matches `1{1-3}`, and neither `1` nor `12`.

`{1-3}`, `{1.3}`, `{1..3}` and `{1;3}` are reported after a character class, a type such as `\d`, a dot, a Unicode property or a group that reads a character. The rule stays silent after a letter, as in `a{1-3}`, where the braces may be the text to find, when the brace is escaped, and when the first count is the larger one. It is also silent where PCRE refuses the quantifier, which was then never meant: `/(?:ab){1,9999}/` is too large to compile, `/(?<=\d{1,300})x/` reads too far back, and before 10.43 a lookbehind takes no `{1,3}` at all. The quantifier is tried for the first eight of a pattern, on the PCRE2 of the target: braces past them are not reported. `{,3}` and `{1, 3}`, which PCRE2 reads as quantifiers from 10.43 on, belong to [Meaning That Changes Across PHP Versions](meaning-that-changes-across-php-versions.md).

**Message:** `Braces "{1-3}" at offset 3 are no quantifier: PCRE reads them as text.`

**Example:**
```php
// WARNING: matches the text "1{1-3}", never "12"
preg_match('/^\d{1-3}$/', $input);

// PREFERRED
preg_match('/^\d{1,3}$/', $input);
```

**Fix:** Write a comma between the counts, `{1,3}`, and no second count past 65535: `{1,}` for `{1-99999}`. That comma would end a pattern written between commas, `,^\d{1-3}$,`: change its delimiters as well. To match the braces, escape the first one, `\{1-3}`, or both in a pattern written between braces, `{^\d\{1-3\}$}`: the last would end it.

---

**Try it.** [Open `/^\d{1-3}$/` in the playground](/#pattern=%2F%5E%5Cd%7B1-3%7D%24%2F&subject=12): the finding is in the Diagnostics tab.
