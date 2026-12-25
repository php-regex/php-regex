---
description: "preg_quote() escapes the delimiter of a pattern only when its second argument names it: without it, a text that holds a / ends the pattern early."
head_title: "preg_quote() without the delimiter"
parent: /reference/rules/
rule_category: "Calls"
rule_order: 1
rule_ids:
  - regex.lint.quote.missingDelimiter
---
# Quoted Text Without Its Delimiter

**Identifier:** `regex.lint.quote.missingDelimiter`

**When it triggers:** On a `preg_quote()` call whose text goes into a pattern, when the text can
hold the delimiter of that pattern, the call does not name it, and PHP does not escape it by
itself.

`preg_quote()` always escapes `# $ ( ) * + - . : < = > ? [ \ ] ^ { | }`, `!` and the NUL
byte, so a text in `#...#` or `{...}` needs no second argument. It leaves
``" % & ' , / ; @ _ ` ~`` as they are. A text that holds one of these ends the pattern at that
character when it is the delimiter, and what follows is read as modifiers.

**Message:** `preg_quote() does not escape "/", the delimiter of the pattern: a text that holds "/" ends the pattern early.`

**Example:**
```php
public function hasWord(string $word, string $text): bool
{
    return 1 === preg_match('/\b' . preg_quote($word) . '\b/', $text);  // reported at preg_quote()
}
```

With `km/h` as the word, PHP warns `Unknown modifier 'h'`, and the method returns false for
every text.

**Fix:** Pass the delimiter as the second argument:

```php
return 1 === preg_match('/\b' . preg_quote($word, '/') . '\b/', $text);
```

The call may stand in the pattern, in a `sprintf()` argument, or in a variable first. The text
is reported when it is:

- a text the code writes with the delimiter in it, as `preg_quote('a/b')`, or a constant that
  holds it;
- an item of `$_GET`, `$_POST`, `$_REQUEST` or `$_COOKIE`, as `preg_quote($_GET['q'])`;
- a parameter with no type or with a string one.

The function names that item or that parameter nowhere else than in `preg_quote()` calls. For
code outside any function, the rest of that code counts.

Any other text is left alone, as `preg_quote(trim($word))` or `preg_quote($file->getName())`: the
code may know that it does not hold the delimiter. So is a parameter or an item the function does
anything else with, as `ctype_alnum($word)` or `isset($_GET['q'])`, and a parameter:

- with a value of its own, as `$separator = ','`;
- to which its comment gives another type or a list of values, on the line of its `@param` or on
  the lines below, up to the next tag;
- of a closure or of a private method;
- of a function that calls `eval()`, `extract()` or `parse_str()`, or that includes a file.

Nor is anything reported when the start of the pattern, and so its delimiter, is not known, or
when the second argument is a variable, a constant or a call.

`regex lint` and the lint commands of Symfony and Laravel report this rule. The editor and the
PHPStan extension do not.
