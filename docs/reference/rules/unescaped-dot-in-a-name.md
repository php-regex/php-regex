---
description: "In /composer.json$/ the dot matches any character, so composer-json matches too. Which dots the rule reports, which it leaves alone, and the fix."
head_title: "An unescaped dot in a file name or a host"
parent: /reference/rules/
rule_category: "Literals"
rule_order: 3
rule_ids:
  - regex.lint.literal.unescapedDot
---
# Unescaped Dot in a Name

**Identifier:** `regex.lint.literal.unescapedDot`

**When it triggers:** A dot stands in a file name or a host, where it was written for the character `.`. In a pattern, `.` matches any character: `/composer.json$/` matches `composer-json`, and `/^www.example.com$/` matches `www-example-com`, which is another host.

Nothing in a pattern says what a dot was meant for, so the rule reports two shapes only. Both are made of letters, digits, `_` and `-` joined by dots:

- **A file name.** It ends on a file extension, or on a group that lists extensions, `(tpl|php)`. Nothing follows it but the end of its part of the pattern, an end anchor or `\b`.
- **A host.** It ends on `com`, `net` or `org`, after a name of two characters or more, and nothing that may go on with the name is written next: a letter, a digit, `_` or `-`, a class that holds one of these, a character past ASCII, a property, a reference or a call. `/foo.com(pany)?$/` is no host, nor is `/foo.org[-_]chart/`. What reads any character but a few, or any sign, ends the name, as `.*`, `\S`, `\W` or a negated class: `/example.com.*/`, `/example.com\S+/` and `/"example.com[^"]*"/` are reported. Signs that may be left out, `/?`, `\W*` or `[^a-z]*`, and one character that may be, `.?`, leave the answer to what follows them: `/foo.com\W*pany/` and `/foo.com.?pany/` are left alone. One dot more is read as a part of the name, which then ends on none of the three: `/foo.com./` is left alone.

Where the name ends a group, what follows the group decides: `/(?:foo.com|bar)pany/` and `/(?:foo.js)on/` are left alone, `~(?:foo.com|bar)/~` is reported. The group is read where it is written: neither the next round of a loop nor what follows a call, `(?&host)`, counts.

The extensions are those of the files a web project holds: `bmp`, `cjs`, `css`, `csv`, `docx`, `eot`, `exe`, `gif`, `gz`, `htm`, `html`, `ico`, `ini`, `jpeg`, `jpg`, `js`, `json`, `jsx`, `latte`, `md`, `mjs`, `mp3`, `mp4`, `neon`, `ogv`, `pdf`, `phar`, `php`, `phpt`, `phtml`, `png`, `pptx`, `rst`, `scss`, `sqlite`, `svg`, `tgz`, `tpl`, `ts`, `tsv`, `tsx`, `ttf`, `twig`, `txt`, `vue`, `webm`, `webp`, `woff`, `woff2`, `xhtml`, `xlsx`, `xml`, `xsd`, `xsl`, `yaml`, `yml`. One that also ends a name of two words is not read, for there the dot may stand for any separator: `log`, `lock`, `sql`, `zip`.

Every other dot is left alone: `/^date.time$/`, `/^change.log$/`, and a media type, where the dot may stand for `/` or `+` (`/^text.html$/`, `/^(text|application).xml$/`, `/hal.json$/`, `~^application/[\w.-]+.json$~`). A dot after `<`, `=`, `:`, a quote or another dot is no part of the name, and may stand for the sign that follows there, as the `?` of `<?xml` in `/<.xml/`.

**Message:** `Unescaped dot in "composer.json" at offset 0 matches any character.`

**Example:**
```php
// WARNING: also matches "composer-json"
preg_match('/composer.json$/', $path);

// PREFERRED
preg_match('/composer\.json$/', $path);

// WARNING: also matches "https://www-example-com/"
preg_match('~^https://www.example.com/~', $url);

// PREFERRED
preg_match('~^https://www\.example\.com/~', $url);
```

**Fix:** Write `\.` for the dot itself, and leave a group that lists extensions as it is. For a name held in a variable, call [`preg_quote()`](https://www.php.net/preg_quote) with the delimiter. When the dot does mean any character, silence the finding on that line with `// @regex-ignore literal.unescapedDot`.

---

**Try it.** [Open `/composer.json$/` in the playground](/#pattern=%2Fcomposer.json%24%2F&subject=composer-json): the finding is in the Diagnostics tab.
