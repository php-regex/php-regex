CHANGELOG
=========

2.0
---

 * `Dialect::Go` (`go`, alias `golang`) and `Dialect::Rust` (`rust`, alias
   `rs`) write a pattern for Go's `regexp` package and for Rust's `regex`
   crate, which read one syntax and match in a time linear in the subject.
   The literal is a raw string, `` `^\d+$` `` and `r"^[0-9]+$"`, with the
   flags the engine reads before the pattern, `(?ims)`, and the constructor
   a `regexp.MustCompile()` or a `Regex::new()` call.
   A backreference, a lookaround, a recursion, a conditional, `\K`, `\G`
   and a verb are refused, and so are a possessive quantifier, an atomic
   group and `\R` whose commitment decides the match, `/a++a/`; one without
   which the pattern finds the same match and the same groups is written
   plain, with a note: `/a++b/` is `a+b`, `/^\d*+\.?+(\d*+)$/D` is
   `^\d*\.?(\d*)$` and `/^"(?:[^"\\]++|\\.)*+"/` is `^"(?:[^"\\]+|\\.)*"`,
   which the automata prove. Without `u`, case is spelled out, `[aA]`,
   since `(?i)` folds Unicode in both engines, and Rust's Unicode `\d`,
   `\w`, `\s` and `\b` are written for ASCII; under `u`, `(?i)` is
   written, `\d`, `\w`, `\s` and a POSIX class by the properties PCRE
   reads, and `\b` is refused. Under a repeat without bound PCRE takes
   one repetition that matches empty, with the groups it sets, where these
   engines take none: such a repeat whose empty repetition sets a group,
   `/(a?)+/`, or is tried before a longer one, `/(?:a??b?)*/`, is refused.
   Go alone refuses a count past 1000, the counts of the repeats it stands
   in multiplied, a group named past ASCII, and the script extensions PCRE2
   reads for a bare script name from 10.40.
   Two differences neither engine has the lookahead to write are warned
   of, once per pattern: `$` without `m` or `D` and `\Z` also match before a
   newline that ends the subject, where the engines read the end alone,
   and under `m` a `^` a match may end on does not match after a newline
   that ends the subject, where theirs does.
 * `TranspileOptions::$rustRegexVersion`, the third argument of the
   constructor, names the oldest release of Rust's `regex` crate the
   pattern runs on, as `'1.10'` or `'1.13.2'`, from 1.9 on, the way
   `$pythonVersion` names Python's. `null` is 1.9; a release above 1.13.2,
   the newest one known, reads as it; a string of another shape, a release
   before 1.9 and another major throw `InvalidRegexOptionException`.
   Before 1.13.2 the crate reads an item every alternative starts with
   once for all of them, which changes the match found when the item can
   match in more than one way, `ab*b|ab*c` finding `abbc` in `abbc`: the
   first such item is written another way that matches the same,
   `a(?:b+)?b|ab*c`, with a note that names it. Before 1.13.1 the crate
   may report a match that starts too late, which no spelling avoids: the
   result carries a note that says so, with the remedy. From 1.10 the
   start and the end of a word, `[[:<:]]`, `[[:>:]]`, `\b(?=\w)` and
   `\b(?<=\w)` without `u`, are `(?-u:\b{start})` and `(?-u:\b{end})`,
   refused before; with a quantifier that may be zero after it, `[[:<:]]*`
   or `[[:>:]]?` is the word boundary PCRE2 leaves there, written for
   every release and for Go. The scripts Unicode 16 added are written
   from 1.11 and refused before, and those Unicode 17 added are refused
   for every release.
 * What a Go from 1.21 to 1.26 does not compile is refused for Go: the
   scripts Unicode 16 and 17 added, which Go reads from 1.27, and every
   script whose name holds an underscore, `\p{sc:Old_Italic}`, with
   `\p{sc:SignWriting}`, which Go 1.25 and 1.26 refuse however they are
   written. `\p{C}`, which holds the unassigned characters in Go from
   1.25 alone, and `\p{Cn}`, which Go reads from 1.25 alone, are written
   by the categories they leave out, `[^\p{L}\p{M}\p{N}\p{P}\p{S}\p{Z}]`
   and `[^\p{L}\p{M}\p{N}\p{P}\p{S}\p{Z}\p{Cc}\p{Cf}\p{Co}\p{Cs}]`, `\P{C}`
   and `\P{Cn}` by the same classes without the `^`; beside other items
   of a class, where Go has no class inside a class, `\p{C}` and `\p{Cn}`
   are refused.
 * `Dialect::HtmlPattern` is `html_pattern`, in snake_case as every value
   of the JSON documents, where the 2.0 development snapshots said
   `html-pattern`; `Dialect::fromName()` still reads `html-pattern`.
 * A pattern whose repeat PCRE2 makes possessive where the target runs it
   as written is transpiled with a warning. PCRE2 makes a character repeated
   before an atomic group, or a possessive repeat of a group, that may match
   nothing possessive, as if the group could not be skipped: `/a+(?:b)?+a/`
   finds nothing in `aa`, where JavaScript finds it with `/a+(?:b)?a/`, and
   Python 3.11.5 with `a+(?:b)?+a`; `/a+(?>(?:b)?)a/` reads alike. Both were
   written without a word. `TranspileResult::$warnings` now names the first
   such repeat and the group PCRE2 reads it against, once per pattern, for
   JavaScript, the HTML pattern attribute and Python: `PCRE2 makes "a+" at
   offset 0 possessive before "(?:b)?+" at offset 2, as if that group could
   not be skipped, and this target does not: the two differ on a subject
   where the repeat must give back to what follows the group.` No warning
   where a character that must be there parts the repeat from the group,
   `/a+x(?:b)?+a/`, nor for a repeat that runs lazy, which PCRE2 leaves as
   written, nor for one with nothing to give back, where nothing that may
   follow it starts with a character it takes: `/a+(?:b)?+c/` finds what
   `/a+(?:b)?c/` finds in every subject. The package requires
   `php-regex/regex-automata`, which reads where PCRE2 makes such a repeat
   possessive.
 * JavaScript, the HTML pattern attribute and Python warn of a match PCRE2
   misses by the character a lookahead asserts. It starts a match only at
   that character, where no item of the pattern gives one, and looks past
   it for the character the pattern requires: `/(?=a)b?A/i` finds nothing
   in `a`, nor does `/(?=a)b?a/` before PCRE2 10.45, `/a?(?=a)[Aa]/` from
   10.34 to 10.42 and `/(?=(?=\w)a)b?[Aa]/` from 10.43 on, and a class that takes one
   letter, `[aa]` too, asserts it as `/(?=[aa])b?[Aa]/` does, one negated
   under `u` as the target's release compiles it. It may take the wrong
   character too, `/(?=(?:x|y){0})a?/` finding nothing in `a`, and before
   10.34 the first byte of a letter past ASCII in the case written,
   `/(?=ÿ)./iu` finding nothing in `Ÿ`. The targets start a match anywhere
   and find these, and nothing said so.
 * Every target warns, for PCRE2 10.34 to 10.39, of a class of the two cases
   of a letter repeated twice or more: those releases look for the letter in
   the case written first, and `/[Aa]{2}/` finds nothing in `aa`, where the
   targets find it. `/(?:[Aa]){2}/` finds it too.
 * JavaScript, the HTML pattern attribute and Python warn of a lookbehind of
   several lengths, which PCRE2 takes from 10.43, where its JIT reads an item
   as if the subject ended there: a lookahead, `\b`, `\B`, `$`, `\z`, `\Z`, or
   `^` under `m`. `/(?<=\w{1,3}\b)b/` finds `b` in `ab` by the JIT, and nothing
   by the interpreter nor in JavaScript. Python refuses an alternative of
   several lengths there, and warns where one holds a group whose own have one
   length in characters and several in bytes, as `(?<=(?:a|é)\b)`. `(*NO_JIT)`
   has PCRE2 read on.
 * Every target warns of a repeat PCRE2 makes possessive beside `\R`: of a
   dot or `\N` before it, `/^.*\R/`, which finds nothing in `"a\r"`, and of
   `\R` before a dot, `\N` or `\s`, `/^\R+\s/`, which finds nothing in
   `"\n\n"`. PCRE2 reads the two as sharing no character, where both take
   `"\r"`; the targets run the repeat as written and find both, and nothing
   said so. `/^(?:.)*\R/`, which the warning gives, reads alike everywhere,
   and `/^.*\R/s` gets no warning.
 * A pattern where a group repeated no time, a condition being one, holds,
   in an alternative after its first, a repeat from zero without bound, an
   anchor, an assertion or a positive lookahead is refused for JavaScript,
   the HTML pattern attribute and Python, with a `TranspileException` at the
   offset of that group. PCRE2 reads that alternative as the item the pattern
   opens with: `/(?:x|.*){0}a/` finds nothing in `ba`, where JavaScript
   finds `a` with `/(?:x|[^\n]*){0}a/` and Python with `(?:x|.*){0}a`, and
   `/(?:x|(?=a)){0}\w/` nothing in `\tb`, where both find `b`; the two
   were written without a word, as `/(?(1)x|^){0}a(b)?/` was for Python.
   `/(?:x|.+){0}a/` is written as before.
 * `TranspileResult::$dialect` is the `Dialect` the pattern was written
   for, where `$target` held its name; its name is `$dialect->value`.
 * The `Dialect` enum names the dialects a pattern transpiles to:
   `JavaScript`, `HtmlPattern`, `Python`, `Go` and `Rust`. `Transpiler::transpile()` takes
   a case or a name, as `transpile($regex, Dialect::Python)` or
   `transpile($regex, 'py')`, in its `$dialect` argument (1.x `$target`).
   `Dialect::fromName()` reads `javascript` or `js`, `html_pattern`,
   `html-pattern` or `html`, `python` or `py`, `go` or `golang`, `rust` or
   `rs`, and `Dialect::names()` lists them. A name no
   dialect answers to throws `InvalidRegexOptionException` before the
   pattern is read, where 1.x threw `TranspileException`.
   `Dialect::label()` is the name a console shows the dialect under:
   `JavaScript`, `HTML pattern attribute`, `Python`, `Go` or `Rust`.
 * `VModeCompatibility::check()` lists what a browser does wrong with a
   pattern written for PCRE and read as is under the `v` flag, as the HTML
   `pattern` attribute reads it, one `VModeFinding` per construct, with its
   `offset`, its `construct`, its `message` and whether the browser
   `refused` to compile the pattern for it: each construct it refuses (a
   possessive, an atomic group, `\h`, `\A`, `(?P<name>`, `\Q...\E`, `(?#`,
   an unescaped `-` or `(` in a class, a lone `{`, an escape JavaScript does
   not know, a property it does not name, `\p{Greek}`) or reads otherwise (a
   POSIX class, `&&` between single operands, `\v`).
 * JavaScript and the HTML pattern attribute refuse what a lookbehind
   matched right to left reads otherwise than PCRE: a group in a branch of
   more than one length, `/(?<=(ab|a)b?)c/`, which captures `ab` in PCRE
   and `a` in JavaScript; a group repeated in it, `/(?<=(.){2})$/`; and a
   reference to a group of the same lookbehind, `/(?<=(a)\1)b/`. All three
   were printed as written.
 * JavaScript, the HTML pattern attribute and Python write a possessive
   quantifier, an atomic group or `\R`, which JavaScript has none of and
   Python has from 3.11 alone, in a form that adds no group, with a note;
   each was refused. One that commits to nothing is printed plain:
   `/^\d++$/` gives `^\d+$` as an HTML pattern and `^\d+(?=\n?$)` in
   JavaScript. One whose commitment changes the match is written with a
   lookahead: `/a++a/` is `/a+(?!a)a/`, `/a?+a/` is `/(?:a|(?!a))a/`,
   `/(?>a|ab)c/` is `/(?:a|(?!a)ab)c/`, and `\R` before a `\n` is
   `(?:\r\n|(?!\r\n)[\x0A-\x0D\x85])`. So is a run of runs,
   `/^(?:a+)++b$/`: printed plain, it would try every split of its run
   before rejecting a subject. What has no such form stays refused, and the
   message gives the one to write by hand, which adds a group: a repeat
   that gives back inside an atomic group, `/(?>a*ab)c/`, an item that may
   match nothing, `/(?:a?)*+a/`, and a count over a capturing group,
   `/(a){1,2}+a/`. One a lookbehind ends with is refused too where a
   character may take it further, `/(?<=\R)/`, and the message says to write
   the lengths out; `/(?<=\Rx)/` is printed.
 * A POSIX class is written with the characters PCRE reads it as, for the
   targets that have none: `/[[:alnum:]_]+/` is `/[0-9A-Za-z_]+/` in
   JavaScript and `[0-9A-Za-z_]+` in Python, and `/[[:^space:]]/` is
   `/(?:[^\x09-\x0D\x20])/`; both refused every one. Under `u`, which PHP
   compiles with UCP, `/[[:alpha:]]/u` is `/[\p{L}]/u`, and Python, which
   names no property, gets `[:ascii:]`, `[:blank:]`, `[:cntrl:]`,
   `[:digit:]` and `[:space:]`. Refused there, with what to write:
   `[:graph:]` and `[:print:]`, which leave out characters no property
   names, `[:xdigit:]`, which takes the fullwidth digits from PCRE2 10.43
   alone, and, under `/iu` for JavaScript, which folds them, `[:ascii:]`,
   `[:lower:]` and `[:upper:]`; Go and Rust write `/[[:lower:]]/iu` as
   `(?i)(?-i:[\p{Ll}])`.
 * The `A` flag, which holds a match to the place the search starts at, is
   written for every target, which refused it: as the `y` flag in
   JavaScript, `/a|b/A` as `/a|b/y`, and as `\A` before the pattern in
   Python, Go and Rust, `\A(?:a|b)`; the HTML pattern takes no padding
   before it. A note tells the difference left. A search from an offset,
   and each further one of `preg_replace()`, takes a match that starts
   there, as `y` does at `lastIndex`, and `\A` none: `/a/A` replaces both
   `a` at the start of `aaba`, and `re.sub(r"\Aa", …)` the first alone.
   JavaScript's `split()` leaves `y` out.
 * A Unicode property is written for Python, whose `re` names none, by the
   characters PCRE takes for it, where they are 100 ranges at most:
   `/\p{Zs}/u` is `[\x20\xA0\u1680\u2000-\u200A\u202F\u205F\u3000]`, and
   `\p{Cc}`, `\p{Han}`, `\p{Cyrillic}` or a class of a few scripts are
   written too. A note names the PCRE2 and the version of Unicode the
   ranges come from. Every property was refused; those of many ranges
   still are, the letters, `\p{L}`, being over 600, and the message says how
   many. So is one that takes bytes above 0x7F without `u`.
 * Without `u`, a class with bytes above 0x7F in it is written where it
   takes the characters of a UTF-8 subject whole: the PHP identifier,
   `/^[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*$/D`, is
   `/^[A-Z_a-z\x7F-\uFFFF][0-9A-Z_a-z\x7F-\uFFFF]*$/` in JavaScript, with a
   note that the two agree on valid UTF-8. So are a class that takes no
   such byte, `/[^@\x80-\xFF]/`, which is `/[\x00-\x3FA-\x7F]/`, and a
   character spelled by its bytes, `/^\xEF\xBB\xBF/`, which is `/^\uFEFF/`.
   A property beside such a class is written by the characters PCRE takes
   for it without `u`, `/[\x80-\xFF]+\p{Nd}/` as `/[\x80-\uFFFF]+[0-9]/`,
   and the note speaks of one search alone where a further one may match
   nothing inside a character. Every one was refused. `/[\x80-\xFF]/`, which stops inside a character,
   and a class of some of the bytes, `/[\xC0-\xFF]/`, still are, and the
   message says what to write. Go and Rust refuse the last under `i` too:
   they wrote `/[\xE9]/i` as the character of that value, `é`, which PCRE
   does not find there.
 * A refusal says what to write instead, where PCRE has another way to say
   the same: `\K` asks for a group around what follows it, `/\Ga/` for the
   `A` flag, `(a)?(?(1)b|c)`, `(?1)`, a `DEFINE` group and `(?|(a)|(b))` for
   the alternatives or the group written out, `(?(?=a)ab|c)` in JavaScript
   and Python for `(?:(?=a)ab|(?!a)c)`, `(?i:a)` in JavaScript for `[aA]`,
   and in Go and Rust a backreference, `a(?=b)` and `(?<=a)b` for a pattern
   without them. They gave the construct, or the reason, alone.
 * Python from 3.11.5 gets a possessive quantifier that repeats a group
   twice or more as an atomic group: `/(?:a|ab){2}+/` is
   `(?>(?:a|ab){2})`, which matches `aba` as PCRE does. It was written
   `(?:a|ab){2}+`, which Python reads without ever going back into the
   first copy, and which finds nothing there. A group repeated from zero or
   from one, and a single character, keep the possessive quantifier.
 * JavaScript under `/iu` refuses a set that holds one case of an ASCII
   letter alone: `/^\p{Uppercase}$/iu`, `\p{Lowercase}`, `\p{ASCII}`, which
   leaves out the long s and the Kelvin sign, and a class that holds one.
   JavaScript folds what a property holds and PCRE does not: the pattern
   was written as it stands, without a word, and took `a` there. A set
   that leaves out a case past ASCII is written with a warning that names
   the characters: `/\p{L}/iu` takes U+0345 in JavaScript, the iota below,
   and not in PCRE. A set that holds every case, `\p{N}`, `\p{Latin}`, or
   `\w` from PCRE2 10.43, goes without one.
 * A pattern is read for the PCRE2 its target names (`pcre_version`), where
   the running one decided what `\w` takes under `u`, the marks and the
   connectors from 10.43: written for 10.43 on a host running 10.42,
   `/^(?>\w+|\p{M}-a)!/u` let its second alternative start with a mark the
   first one takes.
 * Without `u`, a `\B` that PCRE may ask between the two bytes of `é` has a
   warning, as a set past ASCII has: `/\Ba*/` finds a match of nothing there
   in `aé`, where no target stands. `/a\B/`, which asks it beside a
   character of ASCII, has none. A negative lookaround that PCRE may find
   there, and not before the character, has one too in JavaScript and
   Python: `/(?!^)/` and `/(?!é)/` match after the first byte of `é`, and at
   its end in the target. `/(?!\B)-?/`, which never holds there, and
   `/(?!a)b?/`, which holds before the `é` as well, have none. The HTML
   pattern attribute, which accepts a value or refuses it, has both warnings
   where that answer may differ: `/(?!^)(?!$)/`, and not `/(?!^)/`. A pattern
   has one warning of this kind, on the first set, `\B` or negative
   lookaround as it is written. It is on the first match from the start of a
   character: after a match of nothing `preg_match_all()` and
   `preg_replace()` go on one byte further without `u`, whatever the
   pattern, and no warning says so.
 * Python writes a class under `(?xx)`, `i` and `u` without the spaces the
   pattern leaves out: `/(?xx)[h -k]/iu` is `(?-i:[H-Kh-k\u212A])`, where it
   was read as a range from the space, which takes `1`.
 * JavaScript and the HTML pattern attribute refuse `\p{Bidi_Mirrored}`,
   which PCRE2 reads as the characters that have a mirror image, `(` and
   `<`, and JavaScript as all that are mirrored, `∑` among them. It was
   written as it stands.
 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * The advice to add `u` looks at the target: where the target refuses the
   pattern under `u`, as Python does `\w` or `\b`, which UCP widens, the
   warning or the refusal names that refusal instead of advising `u`. A
   pattern the parser cannot read with `u` added, one byte past a
   `max_pattern_length`, keeps the advice PCRE gives instead of failing the
   transpile.
 * The snippet of a `TranspileException` points at the construct refused:
   its position counts in the body of the pattern, which the snippet now
   shows, as a parse error's does, where it showed the pattern with its
   delimiters and put the caret one column left. `RegexException::$pattern`
   holds that body, where `getPattern()` returned it.
 * For JavaScript and `html_pattern`, whether a construct may match empty is
   read once per construct: a chain of references to groups that each refer
   to the one before twice is transpiled in milliseconds instead of seconds,
   and past 100,000 readings the transpiler throws `TranspileException`.
   So is whether it may match empty before a longer match, or with a group
   set: 240 optional groups in one another, `(?:b|(?:b|...)?)?`, take a
   tenth of a second instead of two.
 * A named reference whose group may not have matched is refused for
   JavaScript and `html_pattern` under every spelling of its name, a
   Unicode one (`\k<é>`) included: PCRE fails it where JavaScript matches
   the empty string.
 * Without `u`, a byte above 0x7F on its own (`\xE9`, `[\x80-\xFF]`, invalid
   UTF-8) is refused for JavaScript and Python, which read characters; a
   multibyte character written whole stays that character, outside a class:
   in one (`/[é]/`) PCRE reads each of its bytes as a member, and the class
   is refused. Each refusal names the fix PCRE takes: `u`, after writing a
   raw byte of invalid UTF-8 as its character.
 * For Python, a lookbehind is measured in characters without `u` too, as
   Python reads them: `/(?<=(?:ab|é))c/` is refused, where it was written
   as a pattern `re.compile()` refuses, "look-behind requires fixed-width
   pattern", and `/(?<=(?:a|é))c/` is written, where it was refused.
 * Without `u`, `\s` is `[\t-\r ]` and `\S` is `[^\t-\r ]` for JavaScript and
   `html_pattern`: JavaScript's `\s` also takes the Unicode spaces, so
   `/^\s+$/` matched `U+00A0` there and not in PCRE. `\h` and `\v` are
   written with the bytes PCRE takes, `[\x09\x20\xA0]` and
   `[\x0A-\x0D\x85]`, in every target, no longer with the Unicode spaces
   PCRE reads under `u` alone.
 * Without `u`, a set that reaches past ASCII takes one byte in PCRE and one
   character in the targets: the dot, a negated class, `\D`, `\W`, `\S`,
   `\h`, `\v` and a property. The pattern is written as before, and
   `warnings` names the first such set and its offset: the two differ on a
   subject holding a character outside ASCII, and agree under `u`.
 * The `html_pattern` target (alias `html`): the value of an HTML `pattern`
   attribute, matched whole under the `v` flag; an unanchored side is padded
   so it accepts what `preg_match()` finds, and classes escape what `v`
   reserves. `/i` and `(?i)` are spelled out, each letter written with every
   case PCRE takes for it (`[aA]`, `[kK\u212A]` under `u`).
 * A script property is written as JavaScript reads it: `\p{Han}`, which
   PCRE2 reads as the script's extensions, is `\p{Script_Extensions=Han}`,
   `\p{sc:Han}` is `\p{Script=Han}`, a name written loosely takes its
   Unicode spelling. A Bidi_Class is refused.
 * The JavaScript and `html_pattern` targets drop `/S`, which PHP has
   ignored since 7.3, with a note.
 * The JavaScript and `html_pattern` targets carry `/U` and `(?U)` by
   swapping greedy and lazy in the quantifiers they govern.
 * Each target writes what its engine reads otherwise as PCRE reads it:
   `$` before a final newline, `^` and `$` under `/m`, the dot, and, under
   `u`, `\d`, `\w`, `\s` and `\b` (JavaScript), `\Z` and `\z` (Python),
   `re.ASCII` without `u` (Python). What it cannot write so is refused: `\w`
   under `u` in Python, and in JavaScript a backreference to a group that
   may not have matched or a group a repetition may leave unset.
 * The Python target carries `(?i:…)`, which it dropped, `(?i)`, `/U` and
   `/x`, which lost an escaped space.
 * The JavaScript literal writes U+2028 and U+2029 as `\u2028` and
   `\u2029`: written as they are, they ended the regex literal, which did
   not parse. An empty pattern is written `/(?:)/`, as RegExp's `source`
   spells it, where `//` opened a comment. The pattern and the constructor
   are unchanged.
 * The Python target escapes `&`, `|` and `~` in a class, as `[a\&\&b]`:
   `re.compile()` warned of `&&`, `||` and `~~` there, which a later
   release may read as set operations.
 * A group name PCRE takes under `u` and the target does not is refused:
   U+2E2F for JavaScript and `html_pattern`, and for Python the letters
   `str.isidentifier()` leaves out, as U+037A, or takes only after the
   first character, as U+0E33. They were written into a pattern the engine
   does not compile.
 * A relative backreference, `\g{-1}`, `\g-1` or `\g{+1}`, is written with
   the number of the group it stands for, `/(a)\g{-1}/` becoming `(a)\1`,
   for JavaScript, `html_pattern` and Python, which refused it. It is then
   read as that number would be: refused in JavaScript where the group may
   not have matched, in Python where it has not closed.
 * The Python target writes a condition on a group, `(?(1)a|b)`,
   `(?(<n>)a|b)`, `(?('n')a|b)` or `(?(n)a|b)`, as `re` spells it,
   `(?(1)a|b)` or `(?(n)a|b)`: by number for a relative condition,
   `(?(-1)…)`, and for a name whose group comes later, which `re` does not
   know yet. A condition on an assertion, on recursion, `(?(R)…)`, or on
   the version is still refused, and so is one inside a lookbehind on a
   group that has not closed before it.
 * The Python target refuses a reference to the group 100 or later,
   `\100`, `\g{100}` or a relative one that numbers it: `re` reads `\100`
   as the octal escape `@`, and the pattern matched `a@` where PCRE
   matches `aa`.
 * A wide class is written in a time that follows its size: for JavaScript,
   50 letters under `iu` in 25 ms where they took 440 ms, and 8,000 under `u`
   in 70 ms where they took 2 s. So are letters one after the other for
   `html_pattern`, which writes both cases of each: 200 under `iu` in 50 ms
   where they took 3.4 s.
 * A repeat PCRE2 may make possessive before a Unicode property it shares a
   character with is warned of, once per pattern, with the repeat and the
   property named: `/^\w+\p{Pc}$/u` finds nothing in `a_` with PCRE2, and
   finds it in JavaScript, `html_pattern`, Go and Rust, which run the repeat
   as written.
