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

**When it triggers:** On a `preg_quote()` call whose text goes into a pattern, when the call
does not name the delimiter of that pattern and PHP does not escape it by itself.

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

The call may stand in the pattern, in a `sprintf()` argument, or in a variable first. Nothing is
reported when:

- the start of the pattern, and so its delimiter, is not known;
- the second argument is not a literal;
- the text is known and holds no delimiter, as `preg_quote('::')`;
- the text comes from a constant whose value is not known, or is the name of a class;
- the code handles the delimiter itself, as `preg_quote(str_replace('/', '\\', $path))`, or
  the text is the name of a file, as `preg_quote(basename($path))` in `/.../`.
