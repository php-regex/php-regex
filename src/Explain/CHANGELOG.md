CHANGELOG
=========

2.0
---

 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * The highlighter reads a pattern as it is written, delimiters and modifiers
   included, and shows an invalid one with its failing token marked; its
   colours are semantic roles, in a dark and a light theme. The
   `ConsoleHighlighter` and `HtmlHighlighter` visitors are gone:
   `Regex::highlight()` of `php-regex/regex-toolkit` is the way in.
 * The explanations read the `U` flag and `(?U)`, which swap greed: `/a+/U`
   says "one or more times (as few as possible)", and `/a+?/U` no longer
   does, as `preg_match()` takes `a` from `aaa` with the one and `aaa` with
   the other. `AsciiTreeRenderer` labels a quantifier with that greed too:
   `Quantifier (+, lazy)` for `a+` under `U`.
 * Under `i`, the explanations say that `\p{Lu}`, `\p{Ll}` and `\p{Lt}`
   match a letter of any case where the target is PCRE2 10.45 or later, as
   `preg_match('/\p{Lu}/i', 'a')` returns 1 there and 0 on 10.44; without a
   target they name both readings. `\p{Ll}` and `\p{Lt}` are described by
   name, as `\p{Lu}` was.
 * A relative call, `(?-1)` or `\g<+1>`, is explained as the group it counts
   to from where it stands, "the group 1 back from here", no longer as
   "group -1". A call "recurses" only where it stands inside the group it
   calls, as in `(a(?1)?b)`; elsewhere it "calls" the group, as `(?1)` does
   in `(a)(?1)`. A part of a pattern explained on its own says so where the
   part shows it: a call by number in a part that starts past the start of
   the pattern "calls" its group, as groups may open before the part.
 * The ASCII tree, the railroad SVG, the Mermaid source and the HTML
   explanation spell a string callout with the delimiter it was written
   with, `(?C`a``b`)` or `(?C{x})`, where the tree and the SVG wrote
   `(?C="x")`, which PCRE2 refuses. The SVG keeps the spaces of a callout
   too long for one line, which it wrote as one or dropped, and asks the
   viewer to draw each space of a label.
 * A callout is explained as what PHP does with it: PHP sets no callout
   function, so PCRE2 passes it over, where the explanation said it passed
   control to a user function.
 * `TextExplainer` and `AsciiTreeRenderer` stop at 8 MiB of output and throw a
   `ResourceLimitException` with the error code `regex.rendering.outputTooLarge`,
   so a short pattern whose nesting multiplies the indentation cannot exhaust memory.
 * `TextExplainer` and `AsciiTreeRenderer` write a comment, a callout string or a
   verb's name in display form: a control character is spelled out, so an explanation
   keeps one line per construct and sends the terminal no escape sequence.
 * `ConsoleHighlighter` spells a control character, a hidden character or an
   invalid byte of a token as an escape before colouring it.
 * `MermaidRenderer` spells a control character, a line break or a hidden
   character (U+202E and the other bidirectional controls) of a label as an
   escape, as the HTML explanation does, and writes `#` and `%` as the entity
   codes `#35;` and `#37;`: a `%%` of the pattern no longer empties its label.
 * The Mermaid source of a control escape `\cX`, a script run `(*sr:…)` and a
   version condition `(?(VERSION…))` is a whole drawing: each has its node,
   where the edge went nowhere.
 * The highlighter spells a pattern one character at a time and never reads
   it again as a pattern: a `(?x)` in a class, a quote or a comment drops
   no `#` comment or white space after it, and without colours
   `#(?x)café#iu` keeps its closing delimiter and its modifiers, where it
   was shown `#(?x)café`. A pattern no UTF-8 holds is spelled byte by byte,
   coloured or not.
 * Where the library's regexes give up under PCRE limits PHP would not
   raise, the highlighter spells a pattern under `u` or `(*UTF)` by code
   points: `/é/u` is shown `/\x{E9}/u`, where `/\xC3\xA9/u` named two
   characters.
 * The `title` the HTML highlighter gives a failing token spells a control
   or a hidden character its message quotes from the pattern, as the
   pattern is spelled: a raw `ESC` reached the page.
 * An invalid pattern is marked where PCRE reports its first fault:
   `/a{3,2}[/` marks `{3,2}` with "numbers out of order", where it marked
   the class left open after it.
 * A failing token ends on a character: under `u` the last character of a
   body left open fails whole, and a modifier PHP refuses is a whole
   character, so `/(?#abé/u` and `/a/é` show their `é`, where it was cut
   into `\xC3\xA9`.
 * The highlighter marks the fault inside `(*atomic:…)`, `(*sr:…)`,
   `(*pla:…)` and `(?[…])`, where it marked the whole construct, and an
   atomic group of letters left open at its opening. A group's opening is
   its marker alone: the white space `x` skips and a quote after it keep
   their role (`(?<year> \d{4})` under `x`). What stands before a group
   holding the fault keeps its roles: `/(?<n>a)(b**)/` shows its name.
 * `(?&R)` calls group R: the explanations said that it recurses to the
   entire pattern, and the highlighter showed no name in it.
