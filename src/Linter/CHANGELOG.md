CHANGELOG
=========

2.0
---

 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * `checks.optimizations.options.simplify`, on by default, suggests a pattern
   without what says nothing in it, `[\s\t]` as `\s` and `\d\d*` as `\d+`.
   A pattern that would lose nothing but backslashes is not reported.
 * Over a range of PHP versions, an optimization is suggested where each of
   them reads the rewrite as the pattern: `/^[\p{L}\p{N}\p{Pc}\w]+$/u` loses
   its `\w` under `8.2 - 8.3`, and keeps it under `>=8.2`, as `\w` takes the
   non-spacing marks from PCRE2 10.43 on. It was proven for the lowest version
   alone.
 * `regex.lint.alternation.unreachable`, a warning on by default, reports a
   branch PCRE never takes because a branch before it always matches first:
   `templates` in `/(temp|templates|tmp)/`, which finds `temp` in
   `templates`, `(\d+\.\d+)` in `/(\d+)|(\d+\.\d+)/`, and `\t` in
   `/^(?:\s|\t)x/`. What follows the alternation is read:
   `/^(temp|templates)$/` takes both branches, and is not reported.
 * A finding a rule leaves to `regex.lint.quantifier.nested`,
   `regex.lint.dotstar.nested` or `regex.lint.overlap.charset` is reported
   where the ReDoS analysis proves the pattern linear and drops theirs:
   `/^(?:c?)+$/` by `regex.lint.quantifier.emptyRepeat`, `/^(?:\s|\t)+/` by
   `regex.lint.alternation.unreachable`.
 * `regex.lint.flag.override` comes without its hint in a pattern the JIT of
   the target may misread, as `/(?:19|1)(?-i)\d+99/i` for PCRE2 10.35 to
   10.42: PCRE2 compiles a character otherwise under `i`.
 * One mistake in an alternation is reported once: `/(?:a|a)+b/` by
   `regex.lint.alternation.duplicateDisjunction` and `/(.|\n)+x/s` by
   `regex.lint.alternation.dotNewline`, where `regex.lint.overlap.charset`
   reported them too.
 * The hints of `regex.lint.alternation.overlap` and
   `regex.lint.overlap.charset` say how to write the branches so that a loop
   reads a text in one way. They asked for an atomic group: `(?>a|aa)+b`
   never takes `aa`.
 * `regex.lint.group.alwaysEmptyCapture` reads patterns that may match
   nothing, the retry of `preg_match_all()` after an empty match included:
   `/a*(a*)/` and the last group of `/^(.*(.*(.*)))/` were not reported.
   It also reports a group right after an end anchor, `/^.*$(.*)/`.
 * `regex.lint.quantifier.literalBraces`, a warning on by default, reports
   two counts in braces that are no quantifier: `\d{1-3}`, which matches the
   text `1{1-3}` and not `12`. `{1.3}`, `{1..3}` and `{1;3}` are read too,
   after a class, a type, a dot, a property or a group.
 * `regex.lint.charclass.suspiciousRange` reports a range of numbers in a
   class: `[1-12]`, which matches one digit, `1` or `2`, also `[1-31]`,
   `[0-255]` and `[10-20]`, and `[0-59]` where the class holds nothing else
   and no digit and no dot is read beside it. `regex.lint.range.useless`
   said that `1-1` is unnecessary, and `regex.lint.charclass.redundant` to
   remove the second `1` of `[1-31]`: both leave those digits to it, and so
   does `regex.lint.charclass.duplicateChars`. In `[A-z_]` the `_` is no
   longer called redundant: `[A-Za-z_]` needs it.
 * `regex.lint.escape.suspicious` reports a `\b` beside other characters in a
   class, `[\s\b]` or `[^\b]`, where it is a backspace and no word boundary.
   `[\b]`, a list of control characters and `[^\b][\b]` are left alone. An
   escape no character answers to is reported in a class as it is outside
   one: `[\777]`, `[\x{110000}]`.
 * `regex.lint.literal.unescapedDot`, a warning on by default, reports a dot
   that matches any character where a file name or a host is written:
   `/composer.json$/`, `/^(.*).(tpl|php)$/` and `/^www.example.com$/`. The
   name ends on a known file extension, last in its part of the pattern, or
   on `com`, `net` or `org`; any other dot is left alone.
 * `regex.lint.alternation.redundant`, a style finding off by default, reports
   a branch the pattern matches alike without, because a later branch matches
   all it matches: `core` in `/^(core|[a-z][a-z0-9_]+)$/`. The `$matches` of
   both patterns are compared in every call, so `/(core|[a-z]+)/`, which
   finds `core` in `corex`, is not reported.
 * `regex.lint.charclass.suspiciousPipe` reports a `|` between two letters,
   digits or sets, and two `|` or more between other characters: `[W|F]`,
   `[1|2]`, `[.jpg|png|gif]` and `[\w|\s]` were not reported, for it asked
   for ASCII letters only, and four of them. A pipe listed once beside other
   signs, `[|,;]` or `[a-z|]`, is not reported, and `[abcd|]` no longer is.
   The hint says to write `\|` where the pipe is meant. A member such a
   class writes twice, the `p` of `[jpg|png]`, is no longer reported beside
   it by `regex.lint.charclass.redundant`.
 * `regex.lint.unicode.propertyWithoutU` reports a property inside a class,
   as it does outside one: `/[^ -~\p{L}]/`, which matches a byte of `é`
   without `/u`, was not reported. So does
   `regex.lint.unicode.shorthandWithoutU`, off by default, of `\w` in
   `/[\w-]+/`.
 * A `(?s)` that a branch sets is read in the branches after it: the end
   anchor of `/a$(?:(?s)a|.)/`, which matches `a` and a final newline, was
   reported by `regex.lint.anchor.impossible.end`, and the group of
   `/^a*$((?:(?s)a|.)?)/` by `regex.lint.group.alwaysEmptyCapture`.
 * New report format, `sarif`: SARIF 2.1.0, which GitHub code scanning reads.
   It describes every rule with its page of the docs, and places each
   result from the start of its pattern to the end of the line, in UTF-16
   code units. A run that stops writes a report without `results`, where an
   empty list would say that it found nothing.
 * New report format, `gitlab`: the Code Quality report GitLab shows in a
   merge request. An issue keeps its fingerprint when its line moves or its
   message changes, and no two issues of a report share one: the same issue
   of the same pattern twice in a file is told apart by its order. A run
   that stops prints one finding of severity `blocker`, and writes no
   `--output` file.
 * A pattern of a Twig template, and the inline markers of a template or of
   a PHP file, count a carriage return alone as the end of a line, as PHP
   and Twig do: a pattern on line 4 was reported on line 2, and a marker
   after one silenced another line. In such a PHP file, a pattern built from
   `PHP_EOL` or whose parenthesis opens on an earlier line stands on its own
   line too, a `@regex-target` comment covers the statement after it, and its
   constraint stops at the end of its line.
 * A PHP file or a Twig template larger than `memory_limit` leaves room for
   is reported as `regex.lint.source.unreadable`, judged by its size before
   it is read, and by the patterns it may hold for a template: it stopped the
   run with a fatal error, and the report of every other file was lost. The
   `sarif` format gives the line of such a file alone.
 * A PHP file whose brackets nest more than a thousand deep is reported as
   `regex.lint.source.unreadable`: one that nests tens of thousands of them,
   which PHP itself refuses to compile, ended the run with a crash, and the
   report of every other file was lost. The constants it declares are still
   read for the calls of the other files, but for a value that itself nests
   too deep to be read.
 * A report names a Laravel rules file that cannot be read from the
   directory of the run, as every other file, and the directory of the run
   itself `.`, where both had the absolute path of the machine.
 * `regex.lint.group.alwaysEmptyCapture` no longer runs a pattern of so many
   capturing groups that the engine would take tens of megabytes for each
   match: `((a))` written 2,400 times took it 560 MB, and ended a PHP whose
   `memory_limit` is 512 MB.
 * A pattern of wide classes under `iu` is linted in a time that follows its
   size: `/^(?:[…]|[…])+x/iu`, each class 100 letters of its own, in 30 ms
   where it took 1.6 s.
 * `regex.lint.quantifier.zero` no longer says an item repeated zero times
   can be removed where it decides which character PCRE2 looks for after a
   lookahead: before PCRE2 10.45 `/(?=a)(?:x){0}a+/` finds nothing in `a`,
   where `/(?=a)a+/` finds it. From 10.45 on it finds it too, and the item is
   reported, as before. `/(?=a)(?:x){0}A/i` and `/(?=(?:x|y){0})a?/` find
   nothing in `a` in any release, and theirs is never reported. Nor is,
   before 10.45, an item that holds the only `(*ACCEPT)` of the pattern:
   `/(?=a)b?a(?:(*ACCEPT)){0}/` finds `a`, where `/(?=a)b?a/` finds nothing.
 * `regex.lint.group.empty` no longer reports an empty group there either:
   `/(?:)(?=a)b?A/i` finds `a`, where `/(?=a)b?A/i` finds nothing. Nor does
   `regex.lint.group.redundant` report a group there: `/(?:\b)(?=a)b?A/i`
   finds `a`, where `/\b(?=a)b?A/i` finds nothing, and with the JIT
   `/(?=(?:a|b){0}a)(?:x){0}a/` finds nothing in `aa`, where
   `/(?=(?:a|b){0}a)x{0}a/` finds `a`.
 * The three rules are silent where any choice of what they say can go
   leaves such a pattern, as the advice about one may be followed and not
   that about another: `/(?=(?:x|a){0}(?:x|y){0}a)b?/` finds an empty
   match before an `a`, and `/(?=(?:x|y){0}a)b?/`, its first repeat
   removed, nothing. They report
   the repeat of `/(?=(?:x|a){0}a)b?/`, whose second alternative starts
   with what follows it.
 * The three rules are silent in a pattern where a `(*COMMIT)`, with a name
   or without, runs before a character is read, which ends the search at
   the first start PCRE2 tries: `/(*COMMIT)x{0}a/` finds nothing in `ba`,
   where `/(*COMMIT)a/` finds `a`, and `/(?:)(*COMMIT:c)(?=a)\w/` nothing,
   where `/(*COMMIT:c)(?=a)\w/` finds `a`. So are they in one that opens on
   a reference to a name two groups share, as
   `/(?J)(?=(?<n>b)|(?<n>c)|a)\k<n>(?(DEFINE)x){0}a/`, which finds nothing in
   `ba`, and `ba` without its repeat.
 * The three rules read a condition repeated no time as they read a group:
   `/(?:)(?(R)x|^){0}a/` finds `a` in `ba`, where `/(?(R)x|^){0}a/` finds
   nothing, and the empty group was reported.
 * `regex.lint.quote.missingDelimiter`, on by default, warns about a
   `preg_quote()` call that leaves the delimiter of its pattern as it is:
   `'/\b' . preg_quote($word) . '\b/'`, which a word such as `km/h` ends
   early. PHP escapes `#`, `!` and every bracket by itself, so a text in
   `#...#` is not reported. The text is one the code writes the delimiter
   in, or an item of the request, as `$_GET['q']`, or a parameter with no
   type or a string one, that the function names nowhere else: `$word` is
   not reported once the function calls `ctype_alnum($word)` or
   `trim($word)`. The finding stands at the call. Nothing was reported.
 * `regex.lint.replacement.undefinedGroup`, on by default, warns about the
   replacement of `preg_replace()`, `preg_filter()` or a wrapper that refers
   to a group its pattern does not have: `$10` for `/(\d+)/`, which PHP reads
   as group 10 and replaces with nothing. It warns about `${name}` and
   `$name` too, where a group of the pattern has this name: PHP leaves both
   as text. A call that may be given a value that is not known is left
   alone; in an array, the other items are read. Only PHPStan reported it.
 * `regex.lint.test.alwaysTrue`, on by default, warns about a `preg_match()`
   read only as a yes or a no whose pattern matches every subject:
   `if (preg_match('/[0-9]*/', $s))` is true for `abc` and for the empty
   string. A call that takes `$matches`, or an offset other than a literal
   `0`, is not reported, nor is a pattern under `/u`, which `//u` uses to
   check that a text is UTF-8. Nothing was reported.
 * `PatternUse` has a new case, `Test`, for a `preg_match()` whose answer
   alone is read. The rules that tell a match from a replacement read it as
   a match.
 * A pattern in a variable given to `preg_split()`, then to `preg_match()`,
   is judged for both, as one in a constant was: `/^<|>$/`, where the test
   matches any text that starts with `<`, was judged for the split alone and
   got no `regex.lint.anchor.alternationPrecedence`.
 * Without `nikic/php-parser`, `[$re, $flags] = load();` right after a block
   or the head of an `if` or of a loop is an assignment of `$re`: with
   `$re = '/(/';` above the block, a `preg_match($re, $s)` below was reported
   for `/(/`, which it no longer holds. `++$re;` after a block is one too.
 * The finding of a quadratic search at a call given an offset says that a
   later offset is as slow with as much text before the run: its attack
   names offset 1 for a call that starts at 5.
 * `regex.lint.unicode.shorthandWithoutU` reports a shorthand an option of
   `a` keeps to ASCII under `/u`, as it does under `(*UCP)`: `/(?aW)\w/u`,
   which does not match `é`, was not reported. Where the option alone
   keeps it there, under `/u` or `(*UCP)`, the finding names it,
   `Shorthand "\w" at offset 5 matches only ASCII under "(?aW)".`, where
   `/(*UCP)(?aW)\w/` got `matches only ASCII without /u flag.`; its hint
   names the option to change, `Remove "(?aW)"`, and does not ask for
   `/u` again. Several options of `a` are read together, as PCRE2 reads
   them: `/(?a)(?aW)\d/u` and `/(?a-aW)\d/u` keep `\d` to ASCII, and were
   not reported. They are read once for the whole pattern, where a pattern
   of 2,000 `\w` under `(?a)` took 4 seconds. Where an earlier group keeps
   the shorthand to ASCII as well, as in `/(?a)(?aW)\w/u`, the hint takes
   the option off, `Change "(?aW)" to "(?-aW)"`: removing `(?aW)` alone
   leaves `\w` to ASCII.
 * `regex.lint.group.alwaysEmptyCapture`, `regex.lint.quantifier.lazyToClass`
   and `regex.lint.quantifier.uselessLazy` are proven in a pattern that holds
   a lookaround, `\b`, `\B`, an anchor under `m` or an atomic group too, from
   any offset and with any text before it: `/\ba+?b/`, `/(?<=x)(a+?)b/` and
   `/(?>x)a+?b/` are reported by `uselessLazy`, which left such a pattern
   alone.
 * `regex.lint.unicode.shorthandWithoutU` says of `\W`, `\D` and `\S` that
   they exclude only ASCII, `Shorthand "\W" at offset 0 excludes only ASCII
   without /u flag.`, where it said they match only ASCII: `/\W/` matches
   `é`.
 * Every rule reads an option of `a` by what it sets, as PCRE2 does: `(?a)`
   sets those of `\d`, `\s`, `\w` and the POSIX classes, and `(?aW)` or
   `(?-aW)` after it changes the one of `\w` alone.
   `regex.lint.overlap.charset` no longer reports
   `/(?a)(?aW)(?:\d|\x{663})+x/u`, whose `\d` stays ASCII, and
   `regex.lint.alternation.duplicateDisjunction` no longer reports
   `/(?a)(?-aS)(?:\d|(?-aD)\d)/u`, whose second branch alone matches an
   Arabic digit; it now reports `/(?a)(?:\d|(?aD)\d)/u`, whose branches
   read the same.
 * `regex.lint.flag.redundant` reports an option of `a` only where it
   changes nothing, and names it as it is written: `(?aW)` in
   `/(?aD)(?aW)\d\w/u`, which keeps `\w` to ASCII, is no longer reported,
   nor is `(?a-aW)`, which frees `\w` alone; `(?aW)` after `(?a)` still is,
   as `aW`, where the finding named `a`, and so is a second `(?aW)`, once,
   where it got a finding for `a` and one for `W`.
   `regex.lint.flag.override` no longer reads `(?-aD)` as the `D` modifier
   turned off, nor `(?-aS)` as the `S` one.
 * `regex.lint.flag.redundant` names the two letters of `(?i-i)` together
   where `i` was off: it said to remove `-i` alone, which leaves `(?i)`,
   and `/(?i)a/` matches `A` where `/(?i-i)a/` does not. So for every
   letter and every option of `a`, in `(?i-i:...)` too. In
   `/(?x)(?xx-x)a b/`, where `-x` has an `x` to turn off, `xx` alone is
   reported. A letter written twice in a group gets one finding, not two.
   Letters that keep two `x` apart are not reported: without `i` and `-i`,
   `(?xix-i)` is `(?xx)`, under which `[a b]` no longer matches a space.
 * `regex.lint.charclass.duplicateChars` compares the elements of a class as
   PCRE2 reads them there, under `i`, `u`, `(*UCP)`, `r`, the options of `a`
   and the target's locale, where it read their ASCII whatever the options:
   it no longer reports `a` in `/[[:lower:]a]/iu`, which alone matches `A`,
   `k` in `/(?a)[k[:alpha:]]/iu`, which alone matches the Kelvin sign,
   `[:lower:]` in `/(*UCP)(?aW)[[:lower:]\w]/`, which alone matches `é`, nor
   `A` in `/[[:^lower:]A]/i`. It reports what it did where the element adds
   no character, but in a class that the target's PCRE2, before 10.45,
   misreads, as `/[[:print:]\s\n]/u` up to 10.42, where `(*NO_JIT)` does
   not leave it to the interpreter, and in one that may be read right for
   that element alone: without its `\n`, `/[^\s\n\x{100}\x{3F4}-\x{520}]/iu` refuses `a`
   from 10.45 on where the JIT does not run. `[:xdigit:]` in
   `/[[:xdigit:]\x00-\x7f]/u` is reported for a target before 10.43, which
   adds the fullwidth digits to it, whatever PCRE2 runs. Its hint says to escape
   the sign the removal would turn into syntax: without `0-9`,
   `/[+0-9-.\d]/` became `/[+-.\d]/`, which matches a comma, and
   `/[\d0-9-.]/` became `/[\d-.]/`, which PCRE2 refuses, as it does
   `/[.\w.]/`, which `/[a.\w.]/` became without `a`.
 * `regex.lint.charclass.redundant` no longer reports `/[ii]/iu` for a
   target whose locale gives `i` no capital, as glibc's `tr_TR.UTF-8`: the
   class matches `I` there and `/[i]/iu` does not.
 * `preg_match()` given an offset other than the literal `0` or a negative
   literal, which counts from the end, or one a spread may hold, names the
   search it runs, `PregFunctions::OFFSET_CALL`, in both extraction
   strategies: its search starts past the subject's start, where `^` fails,
   and `regex.lint.redos.search` reports one that reads the rest of the run
   from each attempt, as `/^\s*|\s+$/` does in
   `while (preg_match($p, $s, $m, PREG_OFFSET_CAPTURE, $offset))`, with a
   message starting `Quadratic search from an offset` and an attack that
   names the offset. `preg_match_all()` given such an offset names its
   loop from there, `PregFunctions::OFFSET_LOOP`: the cost of its loop from
   the start is reported for it where there is one, and otherwise the cost
   of the loop from the offset, as for `/\G\B(?:a+\d)?/`. The literal is
   read under its signs and parentheses with the tokenizer as with the PHP
   parser: `-(0)` starts at the subject's start and `-(1)` reads its last
   byte, where the tokenizer took both for an offset it could not read, and
   a limit of `+(1)` bounds `preg_replace()`.
 * `regex.lint.overlap.charset` reads the classes as the target's release
   does: `/(?:\w|\x{301})+x/u` and `/(?:[[:xdigit:]]|\x{FF10})+x/u` overlap
   from PCRE2 10.43 only, `/(?:\p{Lu}|(?-i:a))+x/iu` from 10.45 only.
 * A message that quotes a quantifier on its own quotes it as written, the
   lazy `?` or the possessive `+` after it included: `/(a)++/` is reported
   as a quantified capturing group `with "++"`, no longer `with "+"`. The
   quantified-assertion, empty-repeat and multibyte-without-`u` messages
   follow, and the multibyte hint groups the character before the whole
   quantifier, `(?:é)++`.
 * `regex.lint.quantifier.concatenation` names where the other run stands
   when it is written as the one reported: `/\d*\d*\d*$/` reports
   `"\d*" at offset 0 and "\d*" at offset 3`. A PHPStan baseline holds
   neither offset.
 * A run with `--jobs` takes about the memory of the same run in one
   process: the main process read back what the workers found, the
   constants of each file and the patterns of each call, at four times the
   memory they took in the workers, and ran out of a memory limit the
   serial run kept within (the Symfony sources, `--redos`: 236 MB where
   the serial run takes 132 MB, 117 MB now).
 * A run whose main process dies in the middle, of a fatal error such as
   the memory limit or of an `exit`, ends its workers and leaves none of
   their results in the temp directory (`regex-lint-*` files, several
   megabytes each on a large project). So does a run stopped by `SIGINT`
   (Ctrl-C), `SIGTERM` or `SIGHUP`: it ends its workers, then dies of the
   signal, with the exit status the signal gives, or fails where PHP has no
   `posix` extension.
 * A signal handler a PHP script sets before it lints with several workers
   runs once, in that script, and gets what PHP knows of the signal beside
   its number: Ctrl-C reached the workers too, and each of them ran it once
   more.
 * A worker that dies of a fatal error of PHP, the memory limit for one,
   stops the run as a run in one process stops on it: `Fatal error:` and
   PHP's message, with the files the worker was reading, stage `internal`
   in JSON, where it said only that a worker exited. What PHP displays of
   it goes to stderr, never into a report on stdout.
 * A failure of the run is set on the file or directory it names in the
   checkstyle report (`<file name="missing">`, `.` when it names none,
   where it was `php-regex`) and in the GitHub annotation
   (`::error file=missing::...`), in `regex:lint` of Symfony and Laravel.
 * A path of `regex.json` holding a NUL byte is a path not found on PHP
   8.6 too, where the run died of an uncaught `ValueError`.
 * The console lint of the Symfony and Laravel bridges says why a quiet run
   failed, as `regex lint -q` does (`Error: 1 invalid patterns.`), and
   keeps under `-q` the error line of a run it stops or of a format it
   does not know.
 * `regex.lint.backref.useless` reads the other branch of a conditional
   as a way an earlier iteration of a loop takes to set the group:
   `/^(?(1)\1|(a))+$/`, which matches `aa`, is no longer reported. Under a
   test of the group itself, a reference in the "no" branch, which runs
   only while the group is unset, still is, the test written by number,
   by name, or counted from it as `(?(+1)`.
 * `regex.lint.alternation.dotNewline` no longer reports `(.|\n)` in a
   pattern that opens with another newline convention than `\n`, as
   `(*CR)`: the dot stops at another character there, and `[\s\S]` or the
   `s` flag would match it.
 * `regex.lint.unicode.shorthandWithoutU` reads UCP rather than UTF: a
   pattern that opens with `(*UCP)`, where `\w` and `\s` match a byte
   past ASCII, is no longer reported for them, and one that opens with
   `(*UTF)` alone, where they match ASCII only, now is. A shorthand the
   options of `a` keep to ASCII there, `\w` under `(?aW)` or `(?a)`, is
   still reported.
 * The hint of `regex.lint.unicode.shorthandWithoutU` names the option of
   `a` that keeps the shorthand to ASCII, where one does, and the option
   to write instead: `/(*UCP)(?iaW)\w/` gets `Change "(?iaW)" to "(?i)"`,
   where it got `Add /u flag`, which leaves `\w` ASCII. `/u` is asked for
   too where the pattern needs it as well, as `/(?aW)\w/` does.
 * The finding of `regex.lint.literal.multipleSpaces` ends where the run
   of spaces ends, its quantifier included, as the span its tip writes
   again: in `/a    b/`, from offset 1 to 5, no longer to 2.
 * The tip of `regex.lint.quantifier.lazyToClass` writes a control
   character in its class as an escape, never raw: `".*?\t` gets
   `"[^\t\n]*\t`, `".*?\e` gets `"[^\x1B\n]*\e`.
 * `regex.lint.backref.useless` reports a reference to a group that
   always captures an empty string only where the group has always taken
   part when the reference runs: a reference to a group that did not take
   part fails, and `/(\b)?a\1/`, which does not match `ba` where
   `/(\b)?a/` does, is no longer reported.
 * `regex.lint.alternation.duplicateDisjunction` reads the settings at the
   head of a branch into its flags, so `/(?:(?i)a|a)/` is reported, and no
   longer reports a branch whose own setting reaches the branches after
   it, as the second `(?i)a` of `/(?:(?i)a|(?-i)x|(?i)a|b)/`, which `b`
   needs to match `B`.
 * `regex.lint.compat.jitBackrefRange`, a warning on by default, reports a
   back reference repeated possessively with a count range of two
   different bounds, as `/(a+)\1{2,}+b/`, when the target runs PCRE2 10.48
   or 10.49: their JIT may leave out the room for its count and write past
   its memory (advisory GHSA-q9x7-hgmq-fm6m, fixed in 10.50), and
   `preg_match('/(*NO_START_OPT)(?i)(a+)\1{2,}+\x00a/u', "aaa\0a", $m)`
   returns `false` where the pattern matches. The hint is `(*NO_JIT)`.
 * For a target of PCRE2 10.50 or later, a pattern that calls itself whole
   gets the rewrites any other gets: `(?:a)` is reported by
   `regex.lint.group.redundant` in `/x(?R)a|(?:a)*/`, which finds `xaa` in
   `xaa` as `/x(?R)a|a*/` does from 10.50 on. A target before 10.50 keeps
   such a pattern unreported, as before.
 * A class reads the constants it inherits: `self::RE`, `static::RE` of a
   `final` class, `Child::RE` and `parent::RE` go up the classes it
   extends, in the file or in another file, to the first that declares
   `RE`. A private constant, a value its file does not prove, or a class
   that implements an interface or uses a trait on the way leaves the
   argument unread.
 * `sprintf()` reads numbered directives, `%1$s` and `%2$d`, as PHP fills
   them; an argument of several values two directives take leaves the call
   unread.
 * A variable no longer gives the call a value another assignment replaces
   on every path before each read: `$re = '/a/'; $re = '/b/';
   preg_match($re, $s)` reads `/b/` alone, at the file level too. A later
   assignment in a branch or a loop of its own still leaves the earlier
   value among those read.
 * A ternary on the literal `true` or `false`, `const RE = true ? '/a/' :
   '/b/'`, gives the arm PHP takes, and no longer both. A `true` that
   `use const App\FLAG as true` imports is that constant.
 * Without `nikic/php-parser`, a number in parentheses is the number in the
   condition before a call: of the values `$re` may hold,
   `if ($re[(0)] === '/') preg_match($re, $s)` keeps those that start with
   `/`, where it kept them all. The name of a method is no operator there:
   `if (Token::and($re[0] === '#'))` keeps every value, where it kept those
   that start with `#`.
 * Without `nikic/php-parser`, a `true`, `false` or `null` the file imports,
   `use const App\FLAG as true`, is that constant in the condition before a
   call, in `Strings::match($s, $re, utf8: true)` and `Strings::matchAll($s,
   $re, lazy: true)` of nette/utils, and as the first key of the list given
   to `Strings::replace()`; it was read as the keyword. A first key such as
   `-(1)` is the integer PHP stores, and the values of the list are the
   patterns.
 * Without `nikic/php-parser`, a file with thousands of `use` statements is
   read in a time that grows with its length, and no longer with its square.
 * A function the project declares under the name of one of PHP's,
   `function preg_match()` in `namespace App`, is no longer read as a
   drop-in: PHP sends it an unqualified call of its namespace, wherever the
   project declares it, `\App\preg_match()`, `namespace\preg_match()` and a
   call through `use function`, and its argument is no pattern. One
   declared in a block, `if (false) { function preg_match() }` say, may not
   be there, and the call is still read, but under
   `if (!function_exists('App\preg_match'))`, which leaves one there, in a
   file that does not call it before. One a
   library declares, `Safe\preg_match()`, is still read as the function it
   stands for.
 * `regex.lint.quantifier.possessiveImpossible` no longer reports a dot
   without `s`, or `\N`, repeated possessively before an atom that reads a
   `\r` under `(*CRLF)`: there they leave the `\r` a `\n` follows, and
   `/(*CRLF).++\r/` matches `a\r` in `"a\r\n"`.
 * `regex.lint.lookaround.edgeQuantifier` no longer reports a repeat of no
   minimum that writes a `\r` or a `\n` under `(*CRLF)`, `(*ANYCRLF)` or
   `(*ANY)`: a search tries the start between the two only where the
   pattern writes one, and `/(*CRLF)(?=\r*)\N*a/` finds `\na` in `"\r\na"`
   where the rewrite `/(*CRLF)(?=)\N*a/` finds `a`.
 * `regex.lint.quantifier.lazyToClass` proves its rewrite wherever a search
   starts, as `preg_match_all()` or an offset starts one, and no longer
   from offset 0 alone, as the other rules that offer a rewrite do.
 * The hint of `regex.lint.flag.override` names the modifier the inline
   group turns off and where it is set: for `/(?-i:numeric)/i`, the `i`
   after the closing delimiter sets the flag for the whole pattern, and
   `-i` turns it off there; the modifier can go, set as `(?i:...)` on the
   groups that need it.
 * `regex.lint.charclass.suspiciousRange` reads more than a range of two
   letters. It reports a range from a digit to a letter, `[0-z]`, which
   takes in the punctuation between them, and a range with a punctuation
   end that takes in digits or letters neither end is: `[\w!#$&.+-^_]`,
   where `+-^` is meant as three characters, matches `:` and `@`. A range
   from punctuation over every digit and letter or from or to the edge of
   the printable characters, `[ -~]` or `[@-~]`, a range in a class that
   writes another range with a punctuation end, `[!#$&-;=?-\[\]_a-z~]`,
   and a range written with an escape meant as a code point,
   `[\x00-\x1F]`, stay silent.
 * `regex.lint.anchor.alternationPrecedence` reports two alternatives
   anchored on one side each, `/^([12345]{1}\d{2})|([12345]{1}XX)$/`, which
   matches `123abc` and `abc123XX`, where the call matches: `preg_match()`,
   `preg_match_all()`, `preg_grep()` and the wrappers that test a subject,
   or a call whose use is unknown. It leaves them alone where the call
   replaces or splits (`preg_replace()`, `preg_replace_callback()`,
   `preg_replace_callback_array()`, `preg_filter()`, `preg_split()` and
   their wrappers), which strip, or cut at, either end as meant, and in
   the trim idiom `/^\s+|\s+$/`, whose two alternatives are the same piece
   apart from the anchor. `PatternLinter::analyze()` takes what the call
   does with the pattern as a new `PatternUse`, `Unknown` when left out;
   `regex lint`, PHPStan and the language server pass it. A pattern several
   calls read through one constant is judged as a test when one of them
   tests a subject with it, whichever is read first.
 * The rewrite a lint run suggests drops every flag its
   `regex.lint.flag.useless.*` findings call useless, not only an `s` or an
   `m`: `#[^a-zA-Z0-9\-\_]#is` is offered `#[^a-zA-Z0-9\-_]#`, no longer
   `#[^a-zA-Z0-9\-\_]#i`, and `/^<svg[\s>]/iD` is offered `/^<svg[\s>]/i`.
   A rule the configuration turns off adds nothing to what the rewrite
   drops, where an `s` with no dot and an `m` with no `^` or `$` still go,
   as before; a route requirement keeps the flags the router adds.
 * The console report shows the rewrite of a pattern under `x` written on
   one line as the two lines of any other, with no `---` between them: only
   a pattern laid out over lines gets the diff of its lines.
 * The hint of a proven `regex.lint.redos` issue keeps the attack, the loop
   it pumps and its offsets, and one advice: the generic lines of the
   heuristics, the rewrites guessed from the pattern's text and the test
   advice are left out.
 * A package Composer links from a path repository is read for the
   functions marked `#[RegexPattern]` at what Composer autoloads from it,
   the `psr-4`, `psr-0`, `classmap` and `files` of its `autoload`, without
   what `exclude-from-classmap` leaves out: an application whose `vendor/`
   links a whole repository no longer reads its tests, its tools, the
   libraries it is developed with and every other working file before it
   lints. A linked directory with no `composer.json` is still read whole,
   except the Composer installations inside it; one that a package installed
   in `vendor/` ships is still read. A directory linked below a configured
   path, out of `vendor/`, is the project's own code and is read whole: with
   `helpers` in `paths`, a helper outside what the `composer.json` of a
   linked `helpers/shared` autoloads was not known, and its calls were not
   read. A class or a function that directory declares twice is read where a
   `composer.json` autoloads it: its own, that of another package, or the
   project's, `autoload-dev` included. A link below a directory it names is
   followed, as Composer follows it for its class map, and a file is read
   once however many links lead to it, a `composer.json` that is no JSON
   too. What the `composer.json` of the linked directory autoloads from another
   directory, or under another suffix, is still read. A function or a constant of a file
   none of them autoloads comes after those the project, its libraries and PHP
   declare: `App\grep()` hides no global `grep()` from the calls of its
   namespace, and `\App\grep()` still reaches it. A `composer.json` that
   autoloads nothing says nothing of what is loaded. A link to the project, or
   to a directory that holds it, is not followed, nor is an autoload path that
   leads there.
 * A function or a class the project declares hides the one a library
   declares under its name, whether it marks a parameter or not, as a
   constant does: with `function grep($a)` in the project and
   `function grep(#[RegexPattern] $a)` in `vendor/`, both of `namespace App`,
   the calls of `App\grep()` are read by the first and no longer give a
   pattern. One that marks nothing hides the library's in two cases, even where
   PHP runs the library's: a function under no condition, not one under
   `if (!function_exists('App\grep'))`, and a class in a file of its own name.
   A class hides every method of the other. The files of a linked directory
   that do not count as loaded take their place in that order: before the
   libraries for a class that marks a parameter, after them for a function.
 * A constant, a method, an enum case or an argument named by a word PHP
   reserves is read as any other. Without `nikic/php-parser`,
   `preg_match(self::FN.'(/')` was not read, nor was a pattern after
   `if ($token === Token::Use) {`; with or without it, neither were the
   constants another file declares after `$type = Token::Return;`, nor the
   marked function it declares under `if (!function_exists(…))` after
   `Foo::class` or `f(class: 'x')`.
 * A run of comments or of blanks no longer ends the whole lint with
   `A regex of the library gave up`: sixteen block comments in a row after
   the word `function`, in a comment or not, did, and so did a comment line
   that starts with 1,600 blanks and holds a word such as `@regex-ignored`.
   Nor does the time grow with the square of a run that repeats the word
   before it: 8,000 lines of `// the function` took 1.3 seconds, they take
   0.03, and so for `class`, for the class of a wrapper, `Strings`, and for
   the `@regex-ignore` and `@regex-target` markers of one comment, or of the
   comments of one line, those of a Twig template among them.
 * A project, or a library, may mark any number of functions and methods: past
   some thousand names, `regex lint` stopped with
   `A regex of the library gave up` and linted nothing.
 * Many `@regex-ignore` comments in one file no longer take a time that grows
   with the square of their number: 8,000 lines with an issue and a comment
   that silences it took seven seconds, they take one.
 * Nor do many `@regex-target` comments: 8,000 calls with one each took
   twelve seconds, they take four. The editor, PHPStan and Psalm look them up
   the same way. Where several cover a line, as the items of one array do,
   the ranges they leave are joined: thirteen items under
   `@regex-target php ^8.1 || ^8.2 || ^8.3` filled 512 MB.
 * A long text after `@regex-target` makes it no constraint, as a short one
   does, and is reported so: past some thousand characters, `regex lint`
   stopped with `A regex of the library gave up`.
 * Without `nikic/php-parser`, a constant beside a function in an array item,
   a `match` or a ternary is read as with it:
   `[$x ? fn () => 1 : self::A => self::B]`, `match ($x) { fn () => 1 => self::A }`
   and `$x ? fn (): int => 1 : self::A` gave none.
 * A literal several calls read, each with its own modifiers, gets an
   optimization only when every call the run reads would read the same new
   literal: `'/^[0-9]+$/'` read by `preg_match(self::RE)` and by Nette's
   `Strings::match($s, self::RE, utf8: true)` was suggested as `/^\d+$/`,
   which matches more digits under `u`. The calls may be in one file or in
   several. A literal gets none either when a call adds modifiers known at
   run time only, `utf8: $u` or a spread, when its function is, `$m(...)`,
   or when it joins the literal to more text. The default of a parameter is
   one more reading.
 * An argument that joins one literal to one of several others gets an
   optimization of the text its patterns share only when each of them reads
   the same new text: the `[0-9]` of
   `'/^[0-9]+'.($u ? '\p{L}$/u' : '$/')` was suggested as `\d` for the
   pattern without `u`, and would have changed the one with it.
 * Over a range of PHP versions, a flag is reported as useless, and an
   optimization drops it, only when each version that accepts the pattern
   finds it useless: under `>=7.4` the `i` of `/(*UCP)[0-9]\xE9/i`, which
   PCRE2 reads from 10.35 (PHP 8.0, and PHP 7.4 from 7.4.12), was reported and
   dropped.
 * The rewrite suggested for a route requirement, which keeps the flags the
   router adds, no longer names a flag removed: `{^[0-9]+$}sD` is offered
   `{^\d+$}sD` with `RewriteKind::Digits` alone in its kinds, and its
   `changes` in the JSON report no longer say "Removed a flag nothing in
   the pattern reads.".
 * `regex.lint.flag.override` reports an inline flag that turns off a
   modifier of the pattern, as its page says, and no longer a flag an inline
   group turned on before: `/(?i)abc(?-i)d/` reads as `/(?i:abc)d/`, and
   was told to remove an outer flag it does not have.
 * `regex.lint.charclass.duplicateChars` reports every element the others
   of the class cover, each in a finding of its own, where it named the
   first alone, and names what covers it: `Character class element "\r" at
   offset 1 is covered by "\s".`, where it said "is a duplicate that adds no
   new match". Of a range and a shorthand that match alike, the range is
   reported: `/[\d0-9]/` names `0-9`. A character written twice, as an
   escape or as it is (`/[\x41A]/`), and two ranges that overlap are left to
   `regex.lint.charclass.redundant`, which reported them already.
 * `regex.lint.charclass.literalMetachar` is an info, where it was a
   warning: most classes such as `[\s*/]` mean the literal.
 * `PatternLinter::getIssues()` is gone: `analyze()` returns the findings of
   the pattern it reads, and nothing gives them again.
 * `regex.lint.quantifier.zero` reports no repeat of zero copies in a
   pattern where a group repeated no time holds, in an alternative after its
   first, a repeat from zero without bound, an anchor, an assertion or a
   positive lookahead: PCRE2 reads that alternative as the item the pattern opens
   with, so `/(?:x|.*){0}a/` finds nothing in `ba`, where `/a/`, the rewrite
   it offered, finds `a`. Nor do `regex.lint.group.empty` and
   `regex.lint.group.redundant` report a group in such a pattern:
   `/(?:)(?:x|.*){0}a/` finds `a` in `ba`, where `/(?:x|.*){0}a/` finds
   nothing.
 * `regex.lint.quantifier.assertion` reports a quantifier written after
   `[[:<:]]` or `[[:>:]]`, which repeats the lookaround of the `\b(?=\w)`
   or `\b(?<=\w)` PCRE2 reads there, and shows the edge and its
   quantifier, `[[:<:]]*`. `regex.lint.quantifier.emptyRepeat` reported
   `[[:<:]]*` and `[[:<:]]+`, and no longer does: a baseline keyed on that
   identifier no longer matches the finding. Where the match may skip the
   repeat, the message says that the word boundary stays, and the hint
   names `\b`, which the pattern matches as, then the edge without its
   quantifier, which requires the start or the end of a word. Removing the
   assertion, as the hint of a skipped lookaround advises, changes the
   matches here: `/[[:<:]]*a/` finds nothing in `ba`, where `/a/` finds `a`.
 * The JSON report names the engine that ran the lint `runtime`, as the
   documents of `regex analyze`, `debug` and `redos` do: `{php, pcre, jit,
   backtrack_limit, recursion_limit}`, the engine's settings included.
 * `checks.optimizations.options.word` in `regex.json` is gone, as the optimizer's `word` option is: an unknown key
   is refused.
 * The console reports colour a pattern with the highlighter of
   `Regex::highlight()`, delimiters, modifiers and an invalid pattern
   included. `AnalysisService::highlightBody()` is gone: `highlight()`
   takes the delimited pattern.
 * `regex.lint.overlap.charset` reads the text a branch starts with through
   an atomic group and a script run, and tells two texts one of which
   starts the other apart by what follows the shorter one, where both are
   read in their own case: `/(?:(?>ab)|ac)+/`, `/(?:(*sr:öa)|öb)+x/u`,
   `/(?:a\d|aa)+/` and `/(?:a\d|a[a-z])+/`, no input of which starts two
   branches, are no longer reported. `/(?:a\w|ab)+/` still is, and so are
   `/(?:a\d|aa)+/i` and `/(?:a\d|aa)+/u`: read caselessly, or where the
   bytes of what follows are not known, the texts alone are compared. Two
   literal branches written alike are reported wherever they stand:
   `/(?:é|é|)+/u` and `/(?:É|É|)+/iu` were missed, past ASCII beside a
   branch that may match nothing, though `/^(?:é|é|)+$/u` exhausts the
   backtrack limit on 20 `é` then `!`.
 * Under u, `regex.lint.lookaround.impossible`,
   `regex.lint.alternation.overlap`, `regex.lint.overlap.charset`,
   `regex.lint.quantifier.nested` and `regex.lint.quantifier.concatenation`
   read an ASCII letter written alone, `i`, `\x69`, `[i]`, `[i-i]` or
   `[^i]`, with the case the tables of the target's locale give it, as PCRE2 compares
   it, where they read Unicode's: a class of several characters and a
   backreference still read Unicode's cases. Under glibc's tr_TR.UTF-8,
   whose tables give `i` and `I` no other case and where `/^I$/iu` does not
   match `i`, `/(?:i|I)+$/iu`, `/(?:i+I)+$/iu` and `/i+I+$/iu` are no
   longer reported, while `/(?:[ij]|I)+$/iu` still is and
   `/(?:[^i]+I)+$/iu`, whose class takes `I` there, now is; `/(?!i)I/iu`,
   which matches `I` there, is no longer an impossible lookahead, and
   `/(?![^i])I/iu`, which matches nothing there, is one. `k` and `s`,
   which Unicode pairs with the Kelvin sign and the long s, keep both
   cases. Nothing changes under C.
 * Under `(*TURKISH_CASING)`, which pairs `i` and `I` read caselessly with
   the capital dotted I and the small dotless i, two characters that start
   with one byte, `regex.lint.lookaround.impossible` reads them as PCRE2
   does, and `regex.lint.alternation.overlap`, `regex.lint.overlap.charset`,
   `regex.lint.quantifier.nested` and `regex.lint.quantifier.concatenation`,
   which compare bytes, say nothing of a pattern that may read a letter
   caselessly. `/(*TURKISH_CASING)(?!i)I/iu`, which matches `I` and `ı`,
   was an impossible lookahead, and `/(*TURKISH_CASING)(?:i|I)+$/iu`, whose
   branches never meet, overlapping branches.
 * `regex.lint.quantifier.nested` no longer reports the loops of a pattern
   whose every repeat is bounded and that the engine reads in few ways:
   one attempt then costs a number of steps the pattern alone bounds. The
   whole pattern is counted, and 2,048 ways are allowed where every attempt
   starts at one place (`^` without m, `\A`, `\G` or the A modifier), 7
   where a search may start anywhere, as it pays the attempt at every
   offset. `/^(a{0,4}){0,4}$/`, `/^(a?){0,10}$/`, `/(a?){0,2}(?:b|c)/` and
   the syllable patterns of an Indic shaper that nest `?`, `{0,2}`, `{0,3}`
   and `{0,4}`, 73 steps at most on PCRE2 10.49, are no longer reported;
   `/^(a?){0,12}$/`, `/^(a{0,16}){0,16}$/`, `/^(a?){0,10}(a?){0,10}$/`,
   `/^\w*(a?){0,10}$/` and `/(a?){0,10}(?:b|c)/`, which takes about ten
   seconds on 100,000 `a` without the JIT, still are.
 * The overlap rules read an escape that names one character, `\x41`,
   `\x{E9}`, `\101`, `\o{101}`, `\N{U+E9}` or `\cA`, as that character,
   literal text included, as the engine does: `/(?:\x41x|ax)+/i` is reported
   by `regex.lint.alternation.overlap`, with the message of
   `/(?:Ax|ax)+/i`, where `regex.lint.overlap.charset` reported it, and so
   are `'/(?:\xC9x|\xE9x)+/i'` and `'/(?:\xC9|\xE9|)+/i'` under
   fr_FR.ISO8859-1, as their raw bytes are; `'/(?:\xC9x|\xE9y)+/i'` there
   and `/(?:\x{E9}a|\x{E9}b)+/u`, whose texts tell the branches apart as
   those of `/(?:éa|éb)+/u` do, are no longer reported. Under u, where the
   engine judges no branch, a character past ASCII is known by the byte it
   starts with, written as it is, as an escape or in a range:
   `/(?:[a-z]|\x{E9}|[a-c]|)+/u` and `/(?:[a-z]|[é-ÿ]|[a-c]|)+/u` are
   reported by `regex.lint.overlap.charset`, as `/(?:[a-z]|é|[a-c]|)+/u` is;
   neither was.
 * The overlap rules read each character of a branch in the case the
   options in force where it stands give it, where they read the whole
   branch caselessly once i held at its start or a group in it turned i on:
   `/(?:(?-i)Ax|(?-i)ax)+/i`, `/(?:(?-i)Ax|ax)+/i`, `/(?:a(?-i)B|A(?-i)b)+/i`,
   `/(?:(?-i:AA)|AB)+/i` and `/(?:(?i:A)x|aX)+/` are no longer reported, as
   no input starts both branches, nor under fr_FR.ISO8859-1
   `"/(?:(?-i)\xC9x|(?-i)\xE9x)+/i"`; `/(?:(?i:A)x|ax)+/` still is. The texts
   that tell branches apart go on past an option setting and through a
   group setting options: `/(?:a(?i)b\d|a(?i)c\w)+/` and
   `/(?:(?i:öa)|Öb)+x/u` are no longer reported.
 * `\cA` reads one character in every rule, as `\x01` does:
   `/^(?:a+\cA)+$/` no longer reports nested quantifiers, and `/\cA+\cA+$/`
   reports `regex.lint.quantifier.concatenation`, as `/\x01+\x01+$/` does.
 * `regex.lint.redos.search` at the calls that look for every match also
   covers short matches, as `/a*b|a/` on a run of `a`: the attempt that
   finds each one reads to the end of the run first. The message then
   starts with `Quadratic search over short matches`.
 * `regex.lint.redos.search` is raised for each call that looks for every
   match and reads a pattern through a variable or a constant, not only at
   the first call that reads it: `$p` read by `preg_match()` then
   `preg_match_all()` was not reported. The pattern is still reported once,
   where its literal is written, with one finding for each function of
   those calls. Through a variable, a call runs in its loop the value of
   the latest assignment before it when that one runs first on every path
   to it: a statement of the body or of the block of braces the call
   stands in, the head of a `foreach` over literals, or a composition of
   such values. A list of patterns a variable is assigned,
   `$l = ['/a/', '/b/']; preg_replace($l, '', $s);`, gives each of its
   items the loop of the call, unless an item reads a variable. Where one
   in a branch or a loop of its own may stand between, in a `switch` or in
   a block of the alternative syntax, the call names no loop. A block of
   braces ends at its brace whatever stands before it, an empty statement
   or text out of PHP (`?>…<?php`), with nikic/php-parser as without it.
 * Without u, under another locale's tables than PCRE2's own,
   `regex.lint.quantifier.nested`, `regex.lint.quantifier.concatenation`
   and `regex.lint.overlap.charset` read the characters of a run or a
   branch every byte as the target's tables give them, the other case of an
   ASCII letter and the bytes of `\w`, `\d` and `\s` above ASCII included,
   where they folded ASCII letters by PCRE2's own pairs. Under glibc's
   tr_TR.ISO-8859-9, which pairs `i` with `\xDD` and `I` with `\xFD`,
   `/(?:i|I)+$/i`, `/(?:i+I)+$/i` and `/i+I+$/i` are no longer reported,
   and `/i+\xDD+$/i` and `"/(?:\w+\xDD)+$/"`, with the byte written as it
   is, are; under fr_FR.ISO8859-1, `"/\xC9+\xE9+$/i"` is reported and
   `"/(?:\xC9+\xEA)+$/i"` no longer. Where the engine's paths read the case
   of a byte otherwise, as macOS's tr_TR.ISO8859-9 reads `i`, `I` and
   `\xDD`, a pattern read caselessly is read in ASCII as before, every
   caseless set holding such a byte, a caseless `[a-z]` among them, being
   unknown otherwise. Nothing changes under C.
 * Without u nor UCP, under another locale's tables than PCRE2's own,
   `regex.lint.anchor.impossible.end` reads which bytes are word
   characters from the target's tables, where it took every byte above
   ASCII for both: under glibc's tr_TR.ISO-8859-9, `/\W$\b\n/` and
   `/\xDD$\B\n/`, which never match there, are reported, as
   `"/\xE9$\B\n/"` is under fr_FR.ISO8859-1. Nothing changes under C.
 * The rules read `(?xx)` apart from `(?x)`, as PCRE2 does: a class drops
   its spaces and tabs under it, a group setting `x` alone takes it off,
   and `(?-x)` and `(?^)` take both off, while PHP's `x` modifier is `x`
   however many times it is written. `regex.lint.overlap.charset` no
   longer reports `/(?xx)(?:[a b]|\x20|\xE9)+/`, whose class takes no
   space, and reports `/(?:[a b]|\x20|\xE9)+/xx`, whose class does;
   `regex.lint.flag.redundant` no longer calls `(?x)` redundant after
   `(?xx)`, nor `(?xx)` under the `x` modifier, and names `(?xx)` once
   where it is.
 * `regex.lint.group.redundant`, `regex.lint.group.empty` and
   `regex.lint.quantifier.concatenation` no longer advise a change of the
   brackets or the repeats PCRE2 reads to make a repeat possessive: PCRE2
   makes a character repeated before an atomic group, or a possessive
   repeat of a group, that may match nothing possessive, as if the group
   could not be skipped. `(?:b)` in `/a+(?:b)?+a/`, `(?:a)` in
   `/(?:a)+(?:b)?+a/`, `(?:)` in `/a+(?>(?:)|b)a/` and `a?` in
   `/[ab]{2,}a?(?:b){0,2}+a/` were reported, where the pattern without them
   matches otherwise.
 * `regex.lint.group.redundant` reports again a group PCRE2 does not read
   to make a repeat possessive: it kept quiet about every group of a
   pattern that holds, anywhere, a character repeated before an atomic
   group or a possessive repeat of a group that may match nothing, and
   `(?:\\)` in `/(?:\\)?define [a-z]++ (?:,x)*+ /` was not reported, and is
   for a target from PCRE2 10.41 on. PCRE2
   judges a repeated character against what stands after it, no further
   than the first item that must take a character, and only the brackets
   it reads on the way stay: `(?:b)` in `/a+c?(?:b)?+a/` and `(?:a)` in
   `/(?:a)+c?(?:b)?+a/` stay, `(?:b)` in `/a+x(?:b)?+a/` and `(?:a)` in
   `/(?:a)+x(?:b)?+a/` are reported, each pattern matching alike with and
   without them, with and without the JIT, from PCRE2 10.39 to 10.49. A
   group repeated more than once is compiled once per round, so that the
   repeat of one round stands before what opens the next: `(?:b)` in
   `/(?:(?>(?:b)?)a+){2}/`, which finds nothing in `aa` where
   `/(?:(?>b?)a+){2}/` finds it, was reported and no longer is. A pattern
   that holds a subroutine call is read whole, as before.
   `regex.lint.group.empty` reads the same way, and keeps an empty group
   only where the brackets of the group PCRE2 may skip hold it as well:
   `(?:)` in `/a+x(?>(?:)|b)a/` and in `/a+(?>c(?:)|)a/` is reported again,
   and `(?:)` in `/a+(?:)(?>(?:b)?)a/`, outside the atomic group, still is.
   Neither rule counts a repeat that runs lazy, which PCRE2 leaves as
   written: `(?:b)` in `/a+?(?:b)?+a/` is reported, and stays in
   `/a+?(?:b)?+a/U`, where `a+?` runs greedy, as it does after `(?U)`. A
   pattern that holds a call counts every repeat, as before.
 * `regex.lint.group.empty` no longer calls `(?:)` removable in
   `/(?:(?>(?:)|b)a+){2}/`, which finds `aa` where `/(?:(?>|b)a+){2}/`
   finds nothing: in a counted group, compiled once per round, the repeat
   that ends one round is read against the atomic group that opens the
   next. `regex.lint.quantifier.concatenation` keeps a repeat of such a
   round as written, and so does `regex.lint.group.redundant` where the
   pattern holds a subroutine call.
 * `regex.lint.group.redundant` and `regex.lint.group.empty` no longer call
   a group removable inside a group a call runs that repeats something
   some number of times, nor anywhere in a pattern that calls itself whole:
   PCRE2 makes such a repeat possessive by the brackets around it, and its
   JIT then misses matches. `(?:a)` in `/((?:a)+b)c(?1)d/` and `(?:b)` in
   `/(a+(?:b))c(?1)d/` were reported, yet `/(a+b)c(?1)d/` finds nothing in
   `abcabcabd` with the JIT where both find `abcabd`, from PCRE2 10.39 to
   10.49; so was `(?:a)` in `/x(?R)a|(?:a)*/`, yet `/x(?R)a|a*/` finds the
   empty string in `xaa`, with and without the JIT from PCRE2 10.44, and
   `(?:)` in `/(a+(?:)c)x(?1)d/`. `(?:a)` in `/(?:a)+b(?1)(c)/`, outside
   the group the call runs, is still reported. Neither rule reports a
   group anywhere in a pattern whose calls run such a group: how the whole
   pattern is written decides what the JIT finds. `/(?>)(a+b)c(?1)d/` finds
   `abcabd` in `abcabcabd` with it, from PCRE2 10.44, where `/(a+b)c(?1)d/`
   finds nothing, and `/(?:)(?:a)?(?<q>a+b)c(?&q)d/` finds `aabcabd` in
   `aabcaabcabd`, from PCRE2 10.39, where `/(?:)a?(?<q>a+b)c(?&q)d/` finds
   nothing; `(?:a)` in `/(?:a)+b(?1)(c+d)/` is no longer reported either.
 * In a pattern where a call runs a repeat whose count may vary, `a+` or
   `a{2,3}` but not `a{2}` nor a repeated call, in the group it calls or
   anywhere when the pattern calls itself whole,
   `regex.lint.quantifier.zero`, `regex.lint.quantifier.assertion` on a
   repeat from zero, `regex.lint.quantifier.concatenation`,
   `regex.lint.alternation.dotNewline` and
   `regex.lint.quantifier.uselessLazy` no longer report, and
   `regex.lint.quantifier.emptyRepeat` and `regex.lint.alternation.empty`
   report with no hint: PCRE2 compiles such a pattern by how all of it is
   written, and its JIT then misses matches its interpreter finds, whether
   the rewrite stands inside the group or outside it.
   `/(a+(?:x){0}b)c(?1)d/` and `/(?:x){0}(a+b)c(?1)d/` find `abcabd` in
   `abcabcabd` with the JIT where `/(a+b)c(?1)d/` finds nothing, from PCRE2
   10.39 to 10.49; so do `/(a+(?=a)?b)c(?1)d/`, `/(a*a+b)c(?1)d/` and
   `/(a++(?:.|\n))c(?1)d/` where the rewrite each was offered finds nothing,
   and `/b*?(a*b)c(?1)d/` where `/b*(a*b)c(?1)d/` finds `bcabd`.
   `/((?:a*)+b)c(?1)d/` was offered `a*`, and `/(?:a*(?:b|)a)(a++b)c(?1)d/`
   a quantifier, which the JIT reads otherwise too. In a pattern whose calls
   run no such repeat each rule reports as before.
 * For a target before PCRE2 10.44, `regex.lint.group.redundant` and
   `regex.lint.group.empty` report no group of a pattern that holds an
   atomic group, or a group repeated by `{1}+`, `{1,2}+` or `{2,}+`, with one
   character repeated without an upper bound in it: the JIT of 10.35 to
   10.42, which PHP 7.4.12 to 8.3 bundle, may go on through a branch the group
   never tried. `regex.lint.group.redundant` still reports `(?:a)` in
   `/(?>(?:a)+)b/`: that JIT reads right a group made of characters around
   one `a*` or `a+` that is not lazy, that no repeat around it runs twice and with
   nothing before it but anchors, boundaries, comments and, from 10.41 on,
   lookarounds.
   `(?:b)` was reported in `/(?>(?:b)*+..+|)b/`, yet `/(?>b*+..+|)b/` finds
   `b` in `bbaa` with that JIT, where the pattern finds nothing. From
   10.44 such groups are reported as before.
 * The rules named here no longer tell to take out or rewrite an item in a pattern
   the JIT of the target may misread. The JIT of 10.35 to 10.42, which PHP 7.4.12 to
   8.3 bundle, remembers where a repeat of one character last ended, and refuses
   some later tries of it: `/(?:19|1)(?:\d)+99/` finds `1999`, and
   `/(?:19|1)\d+99/` nothing. Up to 10.49 it may lose a match before `(*PRUNE)`,
   `(*SKIP)` or `(*THEN)`, `/\w*a(*PRUNE)a|./` finding `1` in `a1a`, and from
   10.45 to 10.49 one of a pattern with a count from two or more beside a choice
   or an item the match may skip, whole or in part, as `b{2,3}`, under `u` or with
   `\h`, `\H`, `\v`, `\V`, `\R` or `\X` without it: `/(?:ab|b)\w{2}/u` finds
   nothing in `baa` with the JIT of 10.45. From 10.45 to 10.47 it may lose one of
   a pattern that counts a class from none beside another choice,
   `/abcd[ef]{0,2}|wxyz/` finding nothing in `wxyz`. Up to 10.50 it may lose one after four
   characters alike and a class that holds a Unicode property, without `u`,
   `/aaaa[\pL]*/` finding nothing in `aaaa`, and find one that starts at the `\n`
   of `\r\n` under `(*CRLF)`, `(*ANYCRLF)` or `(*ANY)`, where the interpreter
   starts none in a pattern that names neither. Up to 10.49 it may miss one of a
   capture of alternatives counted possessively from two or more, without an upper
   bound, `/(aa|a){2,}+/` finding nothing in `aa`, and up to 10.50 where that
   capture holds another, `\K` or a mark, `/(aa|(a)){2,}+/`, or a call that returns
   a group or runs one of the two. The rules do not work out which matches are lost:
   they count the pattern by its shape, and most of those are read right.
   `regex.lint.group.redundant`, `regex.lint.group.empty`,
   `regex.lint.quantifier.zero`, `regex.lint.quantifier.concatenation`,
   `regex.lint.quantifier.uselessLazy`, `regex.lint.quantifier.lazyToClass`,
   `regex.lint.alternation.redundant`, `regex.lint.lookaround.edgeQuantifier`,
   `regex.lint.lookaround.redundant`, `regex.lint.flag.useless.i` and, for a
   reference to an empty group, `regex.lint.backref.useless` report nothing in
   such a pattern. `regex.lint.quantifier.emptyRepeat`,
   `regex.lint.quantifier.lazyEnd`, `regex.lint.alternation.dotNewline`,
   `regex.lint.alternation.empty`, `regex.lint.alternation.duplicateDisjunction`,
   `regex.lint.alternation.unreachable`, `regex.lint.charclass.duplicateChars`,
   `regex.lint.overlap.charset` and `regex.lint.literal.multipleSpaces` report
   without their hint, as does `regex.lint.charclass.redundant` where the class
   would hold one character, or the two cases of a letter, once cleaned:
   `/(?:19|1)[xx]?\d+99/`, and not `/(?:19|1)[xx_]?\d+99/`.
   `regex.lint.quantifier.assertion` no longer says to remove the assertion, nor a
   quantifier that changes nothing on it, and
   `regex.lint.group.alwaysEmptyCapture` to remove the group. Over a range of PHP
   versions the lowest one decides, but for `regex.lint.flag.useless.i`, which
   asks them all.
 * `regex.lint.quantifier.assertion` and `regex.lint.quantifier.concatenation`
   no longer report a lookaround the match may skip, or a run, that holds a verb,
   a callout or `\K`: `/(?=(*COMMIT)b)?a/` finds nothing in `a`, and `/a/` finds it.
   Nor does the first report one that calls a group, in a pattern that holds such an
   item, nor one whose call returns a group, `(?=(?1(2)))?`.
 * `regex.lint.alternation.empty` gives no quantifier where PCRE2 would make it
   possessive, before an atomic or possessive group that may match nothing:
   `/(?:a|)(?:b)?+a/` finds `a`, and `/a?(?:b)?+a/` nothing. Nor in such a group
   a repeated character stands before: `/a+(?>9a|)a/` finds `aa`, and
   `/a+(?>(?:9a)?)a/` nothing.
 * `regex.lint.quantifier.emptyRepeat` no longer writes `\d*` for `(?:\d*)+`
   before a possessive or atomic group the match may skip, where PCRE2 makes
   the first possessive: `/^(?:\d*)+(?:,)?+5/` matches `15`, and
   `/^\d*(?:,)?+5/` does not.
 * For a target of PCRE2 10.34 to 10.39, `regex.lint.group.redundant` leaves
   the group around a class of the two cases of a letter of one byte but `k`
   and `s`, repeated twice or more: `/(?:[aA]){2}/` finds `AA`, where
   `/[aA]{2}/` finds nothing.
 * Without u, `regex.lint.group.redundant` and `regex.lint.group.empty` no
   longer call a group removable in a pattern that holds a repeat of the
   byte 0xFF before `\w`, or of `\w` before that byte, or would hold one
   with the groups repeats read taken out: PCRE2 makes such a repeat
   possessive as if 0xFF were no word character, never one written as a
   group, and stops a lazy one at the end of a group. Under
   fr_FR.ISO8859-1, where `\w` takes 0xFF, `/(?:\xFF)+\w/` finds
   `\xFF\xFF` where `/\xFF+\w/` finds nothing, and `/\xFF+?(?:)\w/` finds
   it where `/\xFF+?\w/` does not; `(?:\xFF)`, `(?:\w)` in `/(?:\w)+\xFF/`
   and `(?:)` were reported. A target that names no locale but C may run
   under any tables, and keeps them too; one that names a locale whose
   tables leave 0xFF out of `\w`, as el_GR.ISO8859-7 does, still reports
   them. Nor in a pattern that holds, or would hold, a repeat of `\h` or
   `\v` before `\S`, or of `\S` before `\h`, `\v` or `\R`, where `\S` may
   take one of their characters: without `u` or `(*UCP)`, or under `(?aS)`
   or `(?a)`. PCRE2 makes such a repeat possessive as if the two shared no
   character, and under `C`'s tables, which leave 0x85 and 0xA0 out of
   `\s`, `/^(?:\v)+\S\z/` finds `\x85\x85` where `/^\v+\S\z/` finds
   nothing, and `/^\v+?(?:)\S\z/` finds it where `/^\v+?\S\z/` does not;
   `(?:\v)`, `(?:\h)` in `/^(?:\h)+\S\z/`, `(?:\S)` in `/^(?:\S)+\h\z/`,
   `/^(?:\S)+\v\z/` and `/^(?:\S)+\R\z/`, and `(?:)` were reported. A
   target that names a locale whose tables hold the byte in `\s`, as
   macOS's fr_FR.UTF-8 holds 0xA0, still reports them.
 * `regex.lint.anchor.impossible.start` reports `^` under `m` after a
   character that ends no line under the newline convention (`/a$^/m`,
   `/(*CRLF)a$\r^\n/m`), beside `\z` once a character was read (`/a\z^/m`,
   `/\n^\z/m`), and in a lookahead after characters the items after it read
   as many of before `\z` (`/a(?=\n^)\n\z/m`). Under `(*CRLF)` and
   `(*ANYCRLF)`, `regex.lint.anchor.impossible.end` reads the newline that
   ends the subject after `\Z` and `$` without `m`: `/(*CRLF)a\Z\r\n^/m` is
   reported, and `/(*ANYCRLF)a\Z\r^/m`, which matches `"a\r\n"`, is not.
 * Without u, where the bytes of the branches decide,
   `regex.lint.overlap.charset` reads a byte read caselessly under
 * Without u, `regex.lint.overlap.charset`, where the bytes of the
   branches decide as where PCRE judges them, and
   `regex.lint.lookaround.impossible` read a byte read caselessly under
   `(*UCP)` as the target's PCRE2 does: the case of the character of the
   same value from 10.35, the tables' case before it.
   `/(*UCP)(?:\xC9|\xE9|)+/i` and `/(*UCP)(?:\xC9|\xE9)+$/i`, where `\xC9`
   matches itself alone on 10.34, are no longer reported for PHP 7.4 with
   PCRE2 10.34, and `/(*UCP)(?:[^\xE9]|\xC9|)+/i`, where `[^\xE9]` takes
   `\xC9` there, is. `/(*UCP)(?!\xC9)\xE9/i`, which 10.34 matches on
   `\xE9`, is no longer reported impossible for that target, and
   `/(*UCP)(?=\xC9)\xE9/i`, which it never matches, is.
 * Without u, under another locale's tables, `regex.lint.overlap.charset`
   and `regex.lint.lookaround.impossible` read a byte as every path of the
   engine does: the interpreter compares a character matched alone by the
   small letters of the tables, where the JIT and a repeat take the byte
   and the other case the tables give it, and PCRE2 reads a class of a
   byte and that other case as the byte, caseless. Where the paths read a
   byte apart, a lookahead is not judged and two branches meet where
   either path starts both with the same byte. Under macOS's
   `tr_TR.ISO8859-9`, `/(?=\xFD)i/i`, which the JIT matches on `I`,
   `/(?![\xFDI])I/` and `/(?=[Ii])\xDD/`, which the interpreter matches,
   are no longer reported impossible, and under `el_GR.ISO8859-7`
   `/(?:\xF2|\xD3)+/i`, whose branches the JIT starts both with `\xD3`,
   is reported.
 * `regex.lint.redos.search` is raised at the calls of `preg_match_all()`,
   `preg_replace()`, `preg_filter()`, `preg_replace_callback()`,
   `preg_replace_callback_array()` and `preg_split()`, of their `Safe\`,
   composer/pcre, nette/utils, spatie/regex and Laravel `Str` forms, and of
   a `RegexIterator` built in the `ALL_MATCHES`, `SPLIT` or `REPLACE` mode,
   on a pattern whose search costs them n² through
   PHP's retry after an empty match (`RedosAnalysis::$everyMatchSearchCost`),
   with the message `Quadratic search after an empty match: ...` naming the
   function, `preg_replace_callback()` for a replacement written as a
   closure. A literal limit that bounds the call keeps it quiet, and so does
   a `preg_match()` call and a `RegexIterator` mode the call does not spell
   out.
   Severity `medium`: hidden at the default `high`
   threshold, shown from `--redos-threshold=medium`.
 * `regex.lint.redos.search` prices the loop a lazy nette/utils
   `Strings::matchAll()` runs itself: `preg_match()` again where each match
   ended, one byte on after an empty one, with no retry there. A call that
   spells out `lazy: true` gets the cost of that loop where each of its
   attempts reads to the end of the run before it settles on a match, short
   or empty, with a message that names it, `Quadratic search over short
   matches: ... the loop that calls preg_match() again where each match
   ends ...`. `/(?:a+\d)?/` costs that loop 1.2, 3.7 and 13 ms on 2,000,
   4,000 and 8,000 `a` (`pcre.jit=1`) and is reported there; `/(?:a+\d)??/`,
   which costs it 0.5, 1.1 and 2.1 ms and `preg_match_all()` its retries, is
   reported at the `preg_match_all()` call alone. A pattern holding `\K`
   is not read for that loop, and the language server leaves the call
   unreported.
 * The class rules read the bytes PCRE2 reads in a class without UTF mode:
   `regex.lint.charclass.redundant` reports a character written twice,
   `/[ää]/` or `/[ö¤ää]/`, and a byte written beside a character that
   starts with it, `/[aä\xC3]/`, where each multibyte character was left
   out as one it could not read. A byte two different characters share,
   the `\xC3` of `/[äö]/`, is no duplicate, nor is the `\xA4` of
   `/[a-ä]/`, which the range `a-\xC3` holds:
   `regex.lint.unicode.multibyteInClassWithoutU` reports that class, with
   the fix, `/u`.
 * The rules that compare first and last characters read an escape that
   names an ASCII character, `\x41`, `\101`, `\x{41}`, `\o{101}` or `\cA`,
   as that character, where they asked the engine or gave up:
   `/^(?:\x20*[\x22-\x7E])*$/`, which PCRE reads in 11 and 19 steps on 8 and
   16 units, no longer reports nested quantifiers, nor does the quoted
   text of the RFC 5322 address pattern of Symfony Mime and SwiftMailer,
   and the branches `[^\s\042\047=><`]+` and `\s*(?U:[^\s\042\047=><`]*)` of
   CodeIgniter's attribute pattern, which both start with `a`, are
   reported as overlapping. An escape above ASCII is left to the engine as
   before.
 * A byte above ASCII written as it is, not as an escape, is read as the
   target reads it. `\b` or `\B` after it, before the newline an end anchor
   lets through, is not reported as never matching where the engine
   matches: it is no word character under PCRE2's own tables, so, in PHP,
   `"/\xFF\$\\B\\n/"` matches `"\xFF\n"`, and may be one under u, (*UCP)
   or another locale's tables, so `"/(*UCP)\xFF\$\\b\\n/"` and
   `'/é$\b\n/u'` match too; all three were reported. So were `\B` after a
   class of the bytes above ASCII, `'/a[^\x00-\x7F]$\B\n/'` on
   `"a\xFF\n"`, and `\b` after a class of the characters above ASCII under
   u, `'/[^\x00-\x7E]$\b\n/u'` on `"é\n"`, and `\b` after a class read
   under the pattern's i where an option setting lifts it:
   `'/(?-i)[^a-z\x00-\x40\x5B-\x60\x7B-\x7E]$\b\n/i'` takes `A` and
   matches `"A\n"`. The character before the anchor is now read under the
   flags in effect where it stands. Without u a branch starting
   with such a byte is compared with the others by the engine under the
   target's locale: `"/(?:\\W|\xE9)+/"` overlaps under C and
   `"/(?:\\w|\xE9)+/"` under fr_FR.ISO8859-1, which were not reported.
 * Without u, where the engine judges no branch, one that matches empty
   above all, `regex.lint.overlap.charset` reads the bytes above ASCII a
   negated class takes: `"/(?:[^a]|\xC3|)+/"` with a raw `\xC3` is
   reported, and so is `"/(?:\\W|\xE9|)+/"` under C, where `\W` takes
   every byte above ASCII; neither was. `"/(?:\\W|\xE9|)+/"` is not
   reported under fr_FR.ISO8859-1, where `\xE9` is a letter. A case is
   read from that locale's tables: `"/(?:(?i:[^a])|\xC3|)+/"` is
   reported there, as under C, which it was not.
 * Without u, where the engine judges no branch,
   `regex.lint.overlap.charset` reads the bytes of `\d`, `\s` and `\w`
   from the tables of the target's locale, where it read them in ASCII:
   `"/(?:\\w|\xE9|)+/"` and `"/(?:\\W|\xD7|)+/"`, with raw bytes, are
   reported under fr_FR.ISO8859-1, where the Latin-1 tables put `\xE9` in
   `\w` and leave `\xD7` out; neither was.
 * Without u, where the engine judges no branch,
   `regex.lint.overlap.charset` reads the other case of a byte above ASCII
   read caselessly from the tables of the target's locale, where it left
   the branches unjudged: `"/(?:\xC9|\xE9|)+/i"`, with raw bytes, is
   reported under fr_FR.ISO8859-1, where the Latin-1 tables pair `\xE9`
   with `\xC9`, and so is `"/(?:\xC9|[\xC9\xCA]|)+/i"` under C, whose
   branches both take `\xC9`; neither was. A byte whose case the engine's
   paths read otherwise still leaves the branches unjudged.
 * Without u, where the engine judges no branch,
   `regex.lint.overlap.charset` reads a byte above ASCII written as an
   escape, `\xE9`, `\x{E9}`, `\351` or `\o{351}`, as the byte written as
   it is, where it left the branches unjudged: `'/(?:\W|\xE9|)+/'` is
   reported under C, and `'/(?:\w|\xE9|)+/'` under fr_FR.ISO8859-1;
   neither was.
 * The rules that compare first and last characters read a POSIX class
   without u, `[[:alpha:]]` or `[[:^alpha:]]`, where they left it unknown:
   in ASCII as they read `\w`, so `#^(?:[[:alnum:]_]+/)+$#`, which PCRE
   reads in 26, 50, 98 and 194 steps on 8 to 64 times `ab/` then `!`, no
   longer reports nested quantifiers; and where the engine judges no
   branch, `regex.lint.overlap.charset` reads its bytes above ASCII from
   the tables of the target's locale: `"/(?:[[:alpha:]]|\xE9|)+/"`, with a
   raw `\xE9`, is reported under fr_FR.ISO8859-1, where the Latin-1
   tables put `\xE9` in `[:alpha:]`, and `"/(?:[[:^alpha:]]|\xD7|)+/"`
   under C as there; neither was.
 * Without u, `regex.lint.alternation.overlap` reads the text of a branch
   read caselessly in one case as the tables of the target's locale give
   it, where it folded the ASCII letters alone: `"/(?:\xC9x|\xE9x)+/i"`,
   with raw bytes, is reported under fr_FR.ISO8859-1, where the Latin-1
   tables pair `\xC9` with `\xE9` and PCRE matches `\xE9x` with `\xC9x`,
   and `"/(?:\xC9|\xE9)+/i"` and `"/(?:\xC9|\xE9|)+/i"` are reported there
   by that rule rather than by `regex.lint.overlap.charset`; nothing
   changes under C. The texts
   `regex.lint.overlap.charset` tells branches apart by are read the same
   way: `"/(?:\xC9x\\d|\xE9x\\w)+/i"` is reported under fr_FR.ISO8859-1,
   which it was not. A byte is paired as the target's release reads the
   tables, and one they pair one way alone keeps its own case.
 * `regex.lint.flag.useless.i` reads the case of a byte above ASCII, and
   under u of an ASCII character, from the tables of the target's locale:
   under fr_FR.ISO8859-1, where `"/\xE9/i"` matches `\xC9`, the flag is no
   longer called useless, which dropping it would have changed. A byte
   whose case the engine's paths or releases read otherwise keeps the
   flag too. Under C, only ASCII letters have a case without u, as before.
 * Under u, `regex.lint.flag.useless.i` reads every character of a range,
   where it read its two ends: `/[×-÷]/iu`, which holds `Ø` to `ö` and
   matches `ø` only with i, is no longer reported, nor is
   `/[\x{2000}-\x{2BFF}]/iu`, which holds the Roman numerals and the
   circled letters. A character has a case where PCRE2's tables of the
   target's release give it another, as well as where mbstring does:
   `/\x{A7CE}/iu`, which PCRE2 10.48 pairs with `\x{A7CF}` and the
   mbstring of PHP 8.4 does not, keeps its flag. A wide range is read from
   those tables at once, so `/[\x{4E00}-\x{9FFF}]/iu` is still reported.
 * Without u, `regex.lint.flag.useless.i` reads a byte above ASCII under
   `(*UCP)` as the character of the same value, from PCRE2's tables of the
   target's release, as PCRE2 does from 10.35 under any locale:
   `/(*UCP)\xE9/i`, which matches `\xC9` only with i, is no longer
   reported, nor is `/(*UCP)[\xD7-\xF7]/i`, which holds `\xD8` to `\xF6`.
   A byte whose other case is no byte matches no other one, and
   `/(*UCP)\xB5/i` is still reported. The tables of another locale give
   the case of ASCII alone there: `/(*UCP)\xD7/i` is reported under
   ru_RU.KOI8-R, whose tables pair `\xD7` with `\xF7`, which it was not.
   Before 10.35, (*UCP) leaves the case of a byte to those tables, as
   before.
 * Without u, `regex.lint.flag.useless.i` reports a class that holds the
   other case of every byte it holds, which matches the same bytes with i:
   `/[aA]/i`, `/[A-z]/i`, and under `(*UCP)` `/(*UCP)[\xC9\xE9]/i` or
   `/(*UCP)[\xC0-\xFE]/i`, whose signs and sharp s have no other case
   that is a byte. Under u, and under (*UCP) with another locale's tables,
   a class with a case keeps the flag, as before. A character, a class or
   a backreference after an inline option that turns i off, or sets it
   again, keeps it no more, the flag deciding nothing there: `/(?-i)a/i`,
   `/(*UCP)(?i)\xE9/i` and `/(?-i)a|b/i`, where the option holds for the
   alternatives after its own, are reported; `/(?:(?-i)a|b)c/i` is not.
 * Under u, `regex.lint.flag.useless.i` reports a class that holds every
   character the target's PCRE2 folds each of its own with, its caseless
   set included, which matches the same characters with i: `/[aA]/iu`,
   `/[kK\x{212A}]/iu` and `/[a-zA-Z\x{17F}\x{212A}]/iu` are reported,
   `/[kK]/iu` and `/[a-zA-Z]/iu`, which match the Kelvin sign and the long
   s only with i, are not. Under (*UCP) with another locale's tables, a
   class reads a byte above ASCII as the character of the same value, and
   an ASCII letter where the tables pair it as Unicode does:
   `/(*UCP)[\xC9\xE9]/i` is reported under fr_FR.ISO8859-1. A
   backreference to a group that captures nothing with a case,
   `/(1)\1/i` or `/(\d)\1/i`, is read without one. `\p{Lu}`, `\p{Ll}` and
   `\p{Lt}` are read caseless before PCRE2 10.45, where i leaves them as
   written: `/\p{Lu}/i` is reported for PHP 8.4 with PCRE2 10.44. `\p{Lc}`,
   `\p{L&}`, `\p{Upper}` and `\p{Lower}`, which i changes on no release,
   no longer keep the flag, and `\P{Lu}` and `\p{^Lu}` keep it from 10.45,
   where i changes them: `/\P{Lu}/iu` was reported though it matches 2,314
   characters fewer with i on PCRE2 10.49.
 * Under u or `(*UCP)`, `regex.lint.flag.useless.i` reads `[:upper:]` and
   `[:lower:]` as PCRE2 reads them in a class there, as `\p{Lu}` and
   `\p{Ll}`, which i leaves as written on every release:
   `/[aA[:upper:]]/iu`, `/[[:lower:]]/iu` and `/(*UCP)[aA[:upper:]]/i` are
   reported, where they kept the flag. Without UCP, i widens them to the
   letters: `/[aA[:upper:]]/i` and `/(*UTF)[[:upper:]]/i` keep it, as does
   a pattern that sets an ASCII option, `(?aP)` or `(?a)`, which gives the
   POSIX classes back to the tables.
 * `regex.lint.flag.useless.i` reads `[:upper:]` and `[:lower:]` where they
   stand on their own among the operands of an extended class, from PCRE2
   10.45: `/(?[ [:upper:] ])/i`, which matches the 52 letters with i and
   the 26 capitals without, and `/(?[ [:alpha:] - [:lower:] ])/i`, which
   matches nothing with i, were reported and are no more.
 * Under u, `regex.lint.flag.useless.i` reads a class under the
   restriction of caseless matching, set by `(?r)`, the r modifier or
   `(*CASELESS_RESTRICT)`, as PCRE2 does from 10.43: a caseless set that
   starts with an ASCII letter is not read, so `k` and `K` fold with each
   other alone, and the Kelvin sign and the long s with nothing.
   `/(?r)[kK]/iu`, `/(?r)[sS]/iu` and `/(?r)[a-zA-Z]/iu` are reported,
   where they kept the flag; `/(?r)[k]/iu`, `/(?r)(?-r)[kK]/iu`, where the
   restriction is lifted, and `/(?r)[\x{C5}\x{E5}]/iu`, whose set holds the
   Angstrom sign and no ASCII letter, still keep it.
 * Under u, `regex.lint.flag.useless.i` no longer gives a character a case
   for a full mapping of mbstring, one character to several, which PCRE2
   does not fold: `/\x{149}/iu`, whose `ŉ` has `ʼN` for capital, and
   `/\x{FB00}/iu` are reported, as `/[\x{149}]/iu` was. Such a character is
   read from PCRE2's tables of the target's release, which pair the sharp
   s with its capital, so `/\x{DF}/iu` keeps its flag, and from 10.45
   `\x{390}` with `\x{1FD3}`. The simple mappings of mbstring are still
   read: the long s, the Kelvin sign, `İ` and `ı` keep the flag.
 * `regex.lint.flag.useless.i` reads a backreference to a group that
   holds a lookaround, a call or the decimal digits. What a lookaround
   reads is no part of the text the group captures, a call matches what
   the group it runs matches, and `\p{Nd}` holds no character with a
   case, as `\d` holds none: `/(\d(?=\w))\1/i`, `/(\d)((?1))\2/i` and
   `/([\p{Nd}])\1/i` are reported, where they kept the flag.
   `/(\w)((?1))\2/i`, `/(\P{Nd})\1/i` and a group that calls the whole
   pattern, `(?R)`, still keep it, as `\p{Nd}` does under another
   locale's tables.
 * Without u, under another locale's tables, `regex.lint.flag.useless.i`
   reads a class of two bytes or more from the pairs of the tables alone,
   as PCRE2 compiles it with i and without: a byte the interpreter reads
   otherwise matched alone no longer keeps the flag there. Under macOS's
   tr_TR.ISO8859-9, whose interpreter takes `\xDD` for `I` or `i` alone,
   `/[Ii\xDD\xFD]/i`, `/(*UCP)[iI]/i` and `/(*UCP)[iI\xDD\xFD]/i` are
   reported, each matching the same bytes with i and without; `/[I]/i`,
   a class of one byte, and `/[i\xDD]/i`, which matches `I` with i alone,
   keep it. A byte the tables of either side of PCRE2 10.43 hold
   otherwise still keeps the flag whatever the class holds.
 * An `exclude` of `regex.json` or `--exclude` leaves out the file or the
   directory its path names, from the working directory, behind `./` or
   absolute: `--exclude=src/Kernel.php`, `--exclude=./var/cache` and
   `--exclude=$PWD/build` left nothing out, as an exclude matched a
   directory below a linted path only. A directory name is still matched
   anywhere under the linted paths, and any exclude still replaces the
   default `vendor`.
 * A directory the lint excludes is not entered: one it cannot read, as a
   cache a container wrote as another user, stopped `regex lint` with
   `Failed to collect patterns` and exit code 1 even under
   `--exclude=var/cache`. The Twig templates and Laravel's validation
   rules are walked the same way.
 * A PCRE2 release newer than the library knows, `--pcre-version=10.51` or
   the release of the running PHP, is said in a note, `PCRE2 10.51 is judged
   with the PCRE2 10.50 rules, the newest this library knows.`, as an older
   one is: it was judged with the newest rules without a word.
 * `regex.json` and `regex.dist.json` saved with a UTF-8 byte order mark are
   refused by name, as Composer refuses one in `composer.json`: `Config file
   starts with a UTF-8 byte order mark; save it without one: ...`, exit code
   2, stage `config`, where the run said `Invalid JSON in ...: Syntax
   error`. One that is a directory is named as one, `Config file is a
   directory, not a file: ...`, where it was reported as invalid JSON.
 * A directory the lint walks and cannot read, or cannot search, stops the
   run in the library's words, `Failed to collect patterns: The directory
   "./var/cache" cannot be read.`, exit code 1 and stage `collect`: the
   message was PHP's own, `RecursiveDirectoryIterator::__construct(...)`,
   and a directory without the search permission was passed over without a
   word. The walks of the Twig templates and of Laravel's validation rules
   stop the same way.
 * A file named as a path to lint is read whatever its suffix: `regex lint
   bin/console` and `regex lint Legacy.PHP` found no pattern and passed. A
   directory is still walked for its `.php` files.
 * `regex.lint.overlap.charset` compares characters, not first bytes, past
   ASCII: under u, `/(?:ö|è)+/u` was reported because both start with the
   byte `\xC3`, and a byte read caselessly, `/(?:\xE9+|c)+/i` with a raw
   `\xE9`, met every other branch. PCRE gives those sets, as the target
   reads them, through the atomic or options group a branch opens with:
   `/(?:(?>ö)|è)+x/u` is no longer reported either, nor are a branch read
   past its optional first item, `/(?:ö?è|ê)+x/u`, or past a lookaround,
   which takes nothing, whatever options its body sets,
   `/^(?:(?=ö)ö|è)+$/u` and `/\A(?:(?=(?i:b))b|B)+\z/`, every branch of a branch
   reset group, `/(?:(?|ö|ê)|è)+x/u`, and an atom under the very options of
   `a` that stand where it does, which restrict `\d`, `\s`, `\w`, their
   negations and the POSIX classes alone, `/(?:(?a:[ö])x|èy)+z/u`; the
   pattern's own `/D` and `/S` are no `(?aD)` or `(?aS)`. The caseless
   restriction `(*CASELESS_RESTRICT)` sets holds there until `(?-r)` lifts
   it: `/(*CASELESS_RESTRICT)(?-r:\x{212A}|[^k])+/iu`, whose Kelvin sign
   then matches `k` and `K`, which `[^k]` refuses, is no longer reported.
   A lookahead before a branch narrows the characters it starts with, with
   or without u: a positive one to those its body starts with, a negative
   one to all but those its body refuses whatever follows them, so
   `/\A(?:(?=b)[ab]|a)+\z/` and `/\A(?:(?!a)[ab]|a)+\z/` are no longer
   reported, while `/\A(?:(?=a)[ab]|a)+\z/` and `/(?:(?!ab)a|a)+/` are; a
   lookahead the rule cannot read leaves the branch unjudged.
   `/(?:[à-ÿ]+|é)+/u`, `/(?:(?a:\p{Lu})x|\p{L}y)+z/u` and
   `/(?:(?aD:\w)x|éy)+z/uD`, which it missed, are reported. The message quotes each branch as the
   pattern writes it, `\d+` rather than `\\d+`, and `é` under u rather than
   `\xC3\xA9`, on thirty columns at most, an escape never cut, and without
   the layout and the comments `x` skips: a branch laid out over lines is
   quoted from its first atom.
 * `regex.lint.group.quantifiedCapture` and `regex.lint.quantifier.nested`
   name the group they report and quote it, so two findings on one
   pattern read apart: `Quantified capturing group 2 "(b)" with "+"` for
   `/(a)(b)+/`, `Nested quantifiers in named group "(?<run>a+)"` for
   `/(?<run>a+)+b/`, and a loop that captures nothing by its offset in
   bytes, `Nested quantifiers in "(?:a+)" at offset 1` for `/x(?:a+)+b/`.
   A quote is the group as the pattern writes it, on one line without the
   layout and the comments `x` skips, on thirty columns at most, as the
   branches of `regex.lint.overlap.charset` are quoted; neither keeps a
   comment group, `(?#...)`, any longer.
 * The messages of the rules that most often report twice on one pattern
   name their place too, so the findings of one rule read apart: a group by
   its number or name, any other piece by a quote and its offset in bytes.
   `/(?<a>x|)y|/` gives `Alternation in named group "(?<a>x|)" has an empty
   alternative at offset 7.` and `The pattern has an empty alternative at
   offset 10.`, where both read "Alternation contains an empty
   alternative." before; the same holds for the inline flags (`Inline flag
   '-i' in "(?-i)" at offset 6 …` for `/a(?i)b(?-i)c/`), the redundant,
   duplicate, suspicious and useless parts of a class, the useless, zero,
   concatenated and empty repeats, a dot-star in a repeat, overlapping
   character sets, `(.|\n)`, raw invisible characters, multibyte characters
   and Unicode properties without `u`, a final `$`, a run of spaces and
   backreferences. A named group's label shows its whole name, and a number
   or a name two groups share, under `(?|...)` or `(?J)`, comes with the
   group's offset. PHPStan reports each message without the offset of its
   finding, which its tip gives.
 * `regex.lint.alternation.empty` offers the quantifier that matches what
   the alternation matches: inside a capturing group, `(a?)` for `(a|)`,
   which still captures `""` where `(a)?` left the group unset; `??` for an
   empty alternative written first, which PCRE tries before the others; and
   none for one between two others, which no quantifier tries there. Under
   `U` the two spellings swap, `(a??)` for `(a|)` and `(a?)` for `(|a)`, by
   the flags in effect where the quantifier is written: a standalone `(?U)`
   counts, and a `(?U:...)` group is read by the flags outside it. A `(?U)`
   or `(?-U)` that changes them inside the alternation leaves no hint in a
   capturing group or in the pattern, where the spelling depends on whether
   the quantifier is written after its atom or around a new group.
 * The messages of the other rules that report a piece of the pattern give
   its offset too, after the piece they quote: `Lookahead "(?=a)" at offset
   0 asks for …` for `/(?=a)b/`, `Suspicious \1 at offset 4 inside
   character class …` for `/(a)[\1]/`. A quantifier shows the item it
   repeats, `Lazy quantifier "+?" in "\d+?" at offset 1 …` for `/a\d+?/`,
   and a group that never captures its label, `Capturing group 2 "(b*)" …`
   for `/a+(a*)b+(b*)/`.
   `regex.lint.alternation.overlap` reads as `regex.lint.overlap.charset`
   does, `Alternation at offset 3 has branches "a" and "ab" that overlap.`
   for `/(?:a|ab)+/`.
   `regex.lint.alternation.duplicateDisjunction` reports every branch
   written again, each at its offset, where it reported the first one
   alone: `/^(?:ab|cd|ab|ef|cd)$/` gives `"ab"` at offset 10 and `"cd"` at
   offset 16. A branch read with other flags than the one it repeats is no
   duplicate: in `/(?:a|b(?i)|a)/` the last `a` matches `A`, which nothing
   else does. Two branches with overlapping character sets that read alike
   for their first 30 characters are quoted from a little before the place
   they differ. `regex.lint.anchor.alternationPrecedence` and the useless
   flags `D`, `i`, `m`, `s` and `x`, which report once per pattern, keep
   their messages.
 * `regex.lint.quantifier.nested` looks for the inner loop past a count
   fixed above zero and inside it: `/^(?:\d{4}|[a-z]+)+$/`,
   `/^(?:[0-9]{2}\w+)+$/` and `/^(?:(?:a+){2})+$/`, which it missed, are
   reported. A separator inside the count still keeps the iterations apart,
   `/^(?:(?:\d+\.){3}\d+,)+$/` stays silent.
 * `regex.lint.quantifier.nested` also reads the loops of an iteration that
   only items which may match nothing come before: `/^(?:b?c+)+$/` and
   `/^(?:x*a+y*)+$/`, whose runs meet across iterations where the first
   loop matches nothing, are reported, and so is the package name pattern
   `/^[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$/`,
   which the ReDoS proof finds exponential. A separator after the run, as
   in `/^(?:b?c+,)+$/`, still keeps the iterations apart.
 * `regex.lint.quantifier.nested` reads every loop of an iteration against
   what follows it, the iteration read as a ring whose last item comes
   before its first: `/^\w+(?:\s+\w+\s*)*$/`, `/^(?:\s*,\s*\w+\s*)*$/`
   and `/^(?:\s*;\s*\w+\s*\w+)*$/`, which PCRE runs out of its backtrack
   limit on and the rule passed, are reported, whatever the number of
   items that may match nothing before a loop:
   `/^(?:a?b?c?d?e?f?g?h?i?j?k?l?m?n?o?p?q?r?s?t?\d+\d+)*$/` is. A separator may stand
   behind items that may match nothing and take none of the loop's
   characters: `/^(?:\s*\d+\s*,)*\s*\d+\s*$/` and `/^(\s*\w+\s*,)*$/`,
   which were reported, are not.
 * `regex.lint.quantifier.nested` no longer looks for the inner loop inside
   a lookaround, which holds without being tried again once it has
   matched: `/^(?:(?=\w+)\w)+$/` and `/^(?:(?<=\s{1,3})\w)+$/`, which PCRE
   reads in linear steps, are no longer reported. A non-atomic lookahead,
   `(*napla:...)`, is backtracked into, and `/^(?:(*napla:a+)a)+$/` still is.
 * A loop that ends an atomic group or a possessive body is no longer left
   alone by `regex.lint.quantifier.nested`, `regex.lint.dotstar.nested` and
   `regex.lint.overlap.charset` where a subroutine call runs a group between
   the two, without the atomic group: `/^(?:(?>x((?:a+)+))|y(?1)$)/` and
   `/^(?:x((?:a+)+)++|y(?1)$)/` are reported.
 * `regex.lint.backref.useless` no longer reports a backreference a loop
   runs after an earlier iteration has set its group, where an iteration may
   skip the reference: `/^(a|b\1)+$/`, which matches `aba`, and
   `/^(?:x(a)|\1)+$/`, which matches `xaa`.
 * `regex.lint.quantifier.useless` no longer reports a `{1}` that keeps an
   escape apart from the digit after it, `/(a)\1{1}0/` or `/\x4{1}1/`, whose
   removal would read `\10` or `\x41`; its tip names the count as written,
   `{1}?` in `/a{1}?b/`, which without the `?` would read `/a?b/`.
 * The lint reads pattern arguments it left out: a pattern built at the call
   from a local variable, an interpolated string or a heredoc
   (`"/^{$part}$/"`), an integer, a `sprintf()` whose format holds only
   `%s`, `%d` and `%%`, or an `implode()` of literals; a ternary, `?:`, `??`
   or a `match`, at the call or as the value of a variable, and a ternary
   or a `??` as the value of a constant; an array of patterns held in a
   local variable, the target of a `foreach` over literals, and an item of
   such an array (`$map['word']`, `self::MAP['word']`); a variable at file
   level, when nothing but assignments of literals stands between its
   assignment and its read;
   `self::X` in a closure written as
   an argument of `array_map()`, `array_filter()`, `usort()`,
   `preg_replace_callback()` and the other PHP functions that call it
   themselves; a global `const` or `define()` of another file of the
   project. A part that may take several values gives one pattern per
   value, 32 at most. More patterns read means more findings on unchanged
   code.
 * Of the values a variable may hold, a call is linted with those that pass
   the conditions on the way to it: in
   `if ($known[0] === '|' && preg_match($known, $s))` over a list of names
   and one `|...|` pattern, the names are no longer reported as patterns
   without delimiters. The lint reads a condition PHP evaluates on the value
   alone (a byte of it, `str_starts_with()`, `str_ends_with()`,
   `str_contains()`, `strpos()`, `substr()`, `strlen()`, `===` and `!==`,
   `==` and `!=` between values of one type, `<`, `<=`, `>` and `>=`
   between integers, and the boolean operators) over the right operand of
   `&&` and `||`, the branches of an `if` and the rest of a block after an
   early exit; any other condition keeps every value. Passing the variable
   to one of those six functions no longer leaves it unread; passing it to
   any other function still does. A function body calling `parse_str()` or
   `mb_parse_str()` with a single argument, which writes its variables on
   PHP 7, has none of its variables read, as one calling `extract()`.
 * `DIRECTORY_SEPARATOR`, `PHP_EOL` and `PATH_SEPARATOR` in a pattern give
   one pattern per value the constant takes, on Windows and elsewhere. An
   issue that holds for one value only is at most a warning, and its
   message ends by naming it: `Holds when DIRECTORY_SEPARATOR is "\".`
 * Every pattern argument of the PHP calls is counted. The report ends on
   the number no rule could verify, `Not verifiable: 3 pattern arguments
   (1 dynamic, 1 around a dynamic part, 1 around preg_quote())`, when there
   are some, and the JSON `stats` carry five counts, always present:
   `arguments_constant`, `arguments_finite_set`, `arguments_quoted_shell`,
   `arguments_raw_shell` and `arguments_opaque`.
 * `reportDynamic` in `regex.json`, off by default, lists each of these
   arguments as an info, at the argument: `regex.lint.source.dynamic` (the
   pattern is built at run time), `regex.lint.source.dynamicPart` (it holds
   a part built at run time) or `regex.lint.source.quotedPart` (it holds a
   `preg_quote()` text). Such a result has no `pattern` in the JSON report:
   the new `expression` key, `null` on every other result, holds the
   argument as the file writes it. None of the three is a lint rule, and a
   marker naming one is passed over when the list is off. An earlier
   release refuses a `regex.json` that holds `reportDynamic`, as any key it
   does not know.
 * `phpVersion` in `regex.json` takes a range, as a Composer constraint
   (`">=8.1"`, `"^8.1 <8.7"`) or as `{"min": "8.1", "max": "8.6"}`,
   and a range named there is judged as a `composer.json` `require.php`
   range: from its lowest PHP on PCRE2, then at each later version where a
   rule changes. A single version still names that version alone. An object
   in `regex.json` replaces the one of `regex.dist.json` whole. A constraint
   no PHP satisfies (`">=8.4 <8.2"`), or one naming PHP 10 or later, is
   refused.
 * The overlapping branches of an alternation are found without comparing
   every pair of them: branches whose first characters never meet are not
   compared, and the texts the others start with are read in byte order,
   where a text comes right before the texts it starts. A quantified list of
   2,000 names that all start alike took over ten seconds to lint, it takes
   a fraction of one; the findings are the same.
 * `regex.lint.lookaround.impossible`, `regex.lint.lookaround.edgeQuantifier`,
   `regex.lint.quantifier.possessiveImpossible` and the
   `regex.lint.anchor.impossible.*` rules read the option settings of a
   pattern once, not again for each item they ask the automata about, and
   the first reads the flags in force at each lookahead, and its place in
   its sequence, once for the pattern. A pattern of 4,000 lookaheads,
   possessive quantifiers or word boundaries took from 15 seconds to
   almost a minute to lint, it takes a fraction of one; the findings are
   the same.
 * Nine rules lint a long pattern in a time that grows with its length,
   where it grew with its square, and their findings are the same.
   `regex.lint.charclass.single`, `regex.lint.group.redundant`,
   `regex.lint.group.empty`, `regex.lint.quantifier.useless` and
   `regex.lint.quantifier.emptyRepeat` read only the end of the text
   before a rewrite to tell whether it joins an escape with the text after
   it: 19,900 `\{[a]` took 4 seconds, they take 0.3.
   `regex.lint.literal.invisible` finds the `\Q...\E` quote that holds a
   character by halving the list of quotes: 12,000 quotes of a zero-width
   space took 6 seconds, they take 0.25. `regex.lint.anchor.impossible.end`
   reads the items after each end anchor where they stand: 12,000 `a$\n`
   under `(*ANYCRLF)` took over two minutes, twice as many take under a
   second. `regex.lint.quantifier.possessiveImpossible` looks for the item
   after a repeat only after a repeat: `a*+`, 39,592 comments and `a` took
   32 seconds, they take 0.12. `regex.lint.flag.useless.i` reads the
   options in force at each node once for the pattern: `(?i)` and 12,000
   letters took 37 seconds, they take 0.06. It reads the groups its
   references name once for the pattern too: `/(1…1)\1…\1/i`, with 2,048
   digits and as many references, took 7 seconds, it takes 0.03.
 * A script run reads what its body reads, where the rules took it for an
   item that reads nothing: `regex.lint.quantifier.emptyRepeat` no longer
   reports `/(?:(*sr:ö)|è)+/u`, and `regex.lint.anchor.impossible.start`
   reports `/(*sr:a)^b/`, which never matches. `regex.lint.overlap.charset`
   reads a branch through its script run, which starts with what its body
   starts with, and asks the engine about it: `ö` and `è` no longer meet
   there on their shared UTF-8 lead byte. Where the engine cannot be asked
   about a branch, as a class holding every delimiter, the rule compares
   the first bytes, under `u` the ASCII ones alone: a lead byte two
   characters share is no overlap.
 * `regex.lint.overlap.charset` reads a negative lookahead of a repeated
   character, `(?!a+)`, as refusing `a`, where it left the branch
   unjudged, and one whose character needs what follows it to hold,
   `(?!a$)`, `(?!a\b)` or `(?!a(?=b))`, as refusing nothing, where it took
   `a` as refused: `/\A(?:(?!a$)[ab]|a)+\z/` is reported. Lookaheads that
   differ by the way taken, `(?:(?=a)|(?=b))[ab]`, let through what either
   way does, where the branch was left unjudged; past sixteen ways it still
   is.
 * The diff of a suggested rewrite skips the lines both sides share at the
   start and at the end before it looks for the longest run of kept lines:
   a 10,000-line pattern with one line changed took 15 seconds and 2.6 GB,
   it takes milliseconds. When the table of the changed lines left in the
   middle, one row and one column more than their counts, would hold more
   than 65,536 cells (255 lines against 255 fit, 256 against 255 do not),
   they are shown deleted then inserted whole, without the lines they share
   kept between the changes.
 * The value of a property read through `$this` looks into each trait of the
   file once when it checks for a trait the file does not declare: forty traits
   that each use the two before them no longer take exponential time to lint.
 * The statement a `@regex-target` doc comment covers is found for every
   marker of a file in one pass: 2,000 nested marked `if` bodies took some
   20 seconds, they take a tenth of one. A `}` or a `;` in inline HTML or
   in the text of a string, and the `}` that closes a `{$variable}` in a
   string, no longer end that statement. A file with room under
   `memory_limit` to be tokenized but not for the tables this pass builds
   keeps no marker, as one too large to tokenize.
 * The lock file the forked workers of `--jobs` share is created with no
   permission for anyone but its owner (`0600` under the usual umask): another
   user can no longer read or write it.
 * An editor link is left out when its address is not valid UTF-8 or holds a
   control character or a `>`, in the console report as in the Symfony and
   Laravel `regex:lint` output: an `ide` template could otherwise send the
   terminal escape sequences of its own through the OSC 8 hyperlink.
 * Looking for the parameters marked as patterns reads a file once, even one
   holding thousands of unclosed declarations or attributes: 500 lines of
   `function f(#[Language('SQL',` took about 20 seconds, they take
   milliseconds.
 * The character-set overlap of an alternation is no longer reported for two
   branches whose leading literal texts tell them apart,
   `associative-array|array`: the second character already decides which
   branch takes the input, so no backtracking between them follows. The
   texts are folded as PCRE folds under `/i`, a final sigma meeting its
   sigma, and the case a branch starts in is read at its first atom: a
   `(?i:` later in the branch leaves its start case-sensitive.
 * A character range of two consecutive characters, `[a-b]` or
   `[\x{5C4}-\x{5C5}]`, is no longer reported: it is correct as written,
   the list saves one character only, and a generated Unicode table holds
   thousands. A range of one character, `[a-a]`, stays a warning.
 * A class constant or an enum case of another file of the project is read
   as one of the same file is: the constants of every file are read once
   before the patterns, with the declarations, and a call naming a class its
   file does not declare resolves it through them. The pattern is reported
   once, at its literal, in the file that writes it, judged by the version
   guards of that file. A class declared in two files reads nothing; a
   project class hides a library's of the same name, and a linted file a
   declaration path reaches under another spelling is one file.
 * A pattern read through the backing value of an enum case,
   `Kind::Re->value` or `self::Re->value`, is read as one held in a class
   constant is: reported once, at the case. Parentheses around the case,
   `(Kind::Re)->value`, change nothing, with the tokenizer as with the
   parser.
 * The `matches` operator of the Twig templates under the linted paths is
   read as the `preg_match()` it compiles to: the pattern as Twig hands it
   to the engine (its backslash escapes folded), reported at the template,
   the line and the column of its quote with `twig:matches` as its source,
   silenced by a `{# @regex-ignore #}` comment as a PHP line is. The
   `TwigTemplatePatternSource` is one more pattern source, named `twig`.
 * The ReDoS ignore list reads an entry as `RedosAnalyzer` does: a delimited
   pattern without modifiers, `/(a+)+b/`, skips its body under any
   modifiers, where it skipped that string byte for byte only; one written
   with modifiers skips that pattern only, between any delimiters.
 * One catalogue describes every lint rule: what it reports, its default and
   the section of the docs that explains it. Every rule declares its
   identifier as a public constant (`ID`, or `ID_*` for a rule of several),
   the `regex.json` schema reads its descriptions and defaults, and every
   report links each finding to the docs on php-regex.com: `docs_url` in the
   JSON report, a `Read more:` line in the GitHub and Checkstyle messages.
 * The Checkstyle `source` is the issue's identifier, without a prefix.
 * The Checkstyle and JUnit reports end with a newline, as the JSON and
   GitHub reports do: what a terminal prints after one, a status line such
   as `Output also written to:` or the prompt, starts on a line of its own
   where it followed `</checkstyle>` on the same line.
 * Where the PHP cannot fork, Windows among others, `--jobs` above one runs
   in one process and the banner says so beside the count asked for.
 * The console report ends its lines with "\n" on every host, as the rest
   of the output does, where it ended them with "\r\n" on Windows.
 * The console report writes a hint one line per sentence behind its arrow,
   folded at 120 columns (the terminal's width when narrower, `COLUMNS` when
   the shell exports it) with the continuation under the text, the rewrites
   to try once under one `Suggested (verify behavior):` heading as dashed
   items, and an issue message folded under its badge; a hint past 200 bytes
   was cut at 197 with `...` unless `--verbose` was given, which dropped the
   fix a ReDoS hint names after its replay. A tool that reads the console
   line by line reads `--format=json` instead. The JSON `hint` stays one
   string, deduplicated; the GitHub, Checkstyle and JUnit `Suggestion` is
   the rewrite the console lists first.
 * `--jobs` reads a positive integer written in digits: a sign or a space
   around the number, which the option let through, is refused with the
   usage message.
 * The error for an `ide` value `regex.json` refuses names every placeholder
   a template may hold, `%f`, `%file%`, `%relFile%`, `%l`, `%line%`, `%c` and
   `%column%`, where it named `%f` and `%l` only though `%c` alone was taken.
 * `PatternOccurrence` is read through `$pattern`, `$file`, `$line`,
   `$column` and `$source`, the five an extractor of your own gives
   `found()`; its other properties are `@internal`.
 * `PatternLinter::analyze($ast)` returns the findings of the rules on the
   tree `parse()` gives; the `visit*()` methods of the linter are
   `@internal`.
 * `LintException` is `@internal`: only the lint commands' own services
   throw it, a formatter they do not know or a worker that failed. Catch
   `ExceptionInterface` around them.
 * `new PatternLinter($target, $rules)` takes the `PcreTarget` its rules read
   the pattern for, the running PHP's when null, and then the map turning
   rules on and off, as `checks.lint.rules` does.
 * `PatternLinter` throws `UnknownLintRuleException` for a rules map naming
   a rule it does not run, the nearest rule named, where a typo turned
   nothing off; the map takes each id short or in full.
 * `checks.validation` in `regex.json` is an object, `{"enabled": false}`,
   as every other check: a boolean is refused, the object it means named.
 * `checks.lint.rules` takes a rule id in full as well as short, and a
   misspelt id is told the nearest one, in `regex.json` and on the command
   line; an inline marker reads a short id as that issue, where it was a
   note that silenced the whole line.
 * The Symfony and Laravel bridges run their `regex:lint` through the
   linter's own console run, on `symfony/console`, which the package
   suggests.
 * `regex.json` takes `locale`, the `LC_CTYPE` locale the patterns run
   under; the JSON report names it as `target.locale`.
 * `group.alwaysEmptyCapture` asks the automata about a capturing group only
   when no subject built from the pattern shows the engine filling it, and
   keeps each answer per pattern and target: the same findings, about eight
   times less time.
 * A rule whose every identifier is turned off, by default or in the
   configuration, no longer runs: it ran and its findings were dropped.
 * A guard on `PHP_VERSION_ID` or `version_compare(PHP_VERSION, …)` around a
   pattern narrows the versions it is judged for, in both extraction
   strategies.
 * `@regex-target` narrows the versions a pattern is judged for, and an issue
   of a narrowed pattern carries `target.guard` in the JSON report.
 * An inline marker may name the issues it silences, and the markers that
   silence nothing are reported (`reportUnmatchedIgnores`, on by default).
 * The workers, and the process that forked them, load their classes one at a
   time while the workers run: workers loading the classes of a phar their
   parent held open read each other's bytes through the one file offset
   they share, and died on a parse error.
 * On macOS, ending a worker the moment it is forked no longer ends the
   process that forked it: a worker is forked with SIGTERM blocked, and
   lets it through once set up.
 * The workers take the files and the patterns a few at a time, as each one
   finishes, and report their progress as they go; the inline ignore markers
   are read by the workers, and a file's source is read once for all its
   issues.
 * A PHP file the lint cannot read, or that does not fit in `memory_limit`,
   is reported as `regex.lint.source.unreadable`, an error, instead of being
   left out.
 * The patterns past one of the library's own limits are counted among the
   warnings in `stats.not_analyzed` of the JSON report and in the console
   summaries (`1 warnings (1 not analyzed) found`); the exit code is
   unchanged.
 * A PHP file the PHP parser cannot read is read with the tokenizer instead
   of being left out, and counted once in `stats.parser_fallbacks` of the
   JSON report; a first-class callable such as `preg_match(...)` or a
   partial application such as `preg_match(?, $s)` no longer drops the other
   patterns of its file. A file holding a NUL byte is read as PHP reads it:
   in a comment, a string or a pattern the file is valid and linted, where
   both readers skipped it; anywhere else the NUL is a syntax error, read
   with the tokenizer. An inline ignore on the first line of a file the lint
   could not read no longer silences its `regex.lint.source.unreadable`
   error.
 * The lint command reads the file of `--baseline` and `--generate-baseline`
   after a space too (`--baseline base.json`); either option with no file is a
   usage error.
 * `regex.lint.flag.useless.D` and `regex.lint.flag.useless.x`: a `D`
   modifier with no `$` read without `m`, an `x` modifier on a pattern with
   no whitespace and no `#` comment, at severity `warning`, on by default.
 * `regex.lint.redos.search`: the quadratic cost of an unanchored search whose
   every attempt is proven linear, under the ReDoS check, at severity `medium`;
   `redos.search` in the rules map of `regex.json` turns it off.
 * `regex.lint.quantifier.emptyRepeat`: an unbounded quantifier on an item
   that can match the empty string, `(a*)*`, `(?:a|b?)+`, at severity
   `warning`, on by default; silent where `alternation.empty`,
   `quantifier.assertion`, `quantifier.nested` or `dotstar.nested` reports the
   same repeat, as long as the rules map turns that rule on.
 * `regex.lint.anchor.alternationPrecedence`: an anchor on the first or last
   alternative while another alternative has none, `/^a|b|c$/`, at severity
   `warning`, on by default.
 * `regex.lint.quantifier.possessiveImpossible`: a possessive repeat that
   takes every character the next atom could read, `/a*+a/`, at severity
   `warning`, on by default.
 * `regex.lint.anchor.impossible.boundary`: `\b` between two word or two
   non-word characters, `\B` between a word and a non-word character,
   `/a\bb/`, at severity `warning`, on by default.
 * `regex.lint.lookaround.impossible`: a lookahead what follows it
   contradicts, `/(?=a)b/`, at severity `warning`, on by default.
 * `regex.lint.group.empty`: an empty `(?:)` or `(?>)` that can go, at
   severity `warning`, on by default; never one a quantifier repeats, nor one
   that keeps an escape from a digit (`(a)\1(?:)0`) or braces from a count
   (`a{(?:)2}`).
 * `regex.lint.charclass.single`: a class of one character, `[a]`, at
   severity `style`, off by default.
 * `regex.lint.literal.multipleSpaces`: two or more literal spaces in a row,
   at severity `style`, off by default.
 * `regex.lint.quantifier.lazyToClass`: `".*?"` where `"[^"\n]*"` matches the
   same text, at severity `perf`, off by default.
 * `regex.lint.quantifier.uselessLazy`: a lazy quantifier whose greedy form
   writes the same `$matches`, `(a+?)b`, proven by the automata, at severity
   `style`, off by default. It stays silent in a pattern that may match the
   empty string, through a call of a group that may match nothing as well:
   `/(x|)(?:(?1)|b{1,2}?.)/` finds `""`, `"bb"`, `""` and `""` in `bba` with
   `preg_match_all()`, where `/(x|)(?:(?1)|b{1,2}.)/` finds `""`, `"bba"` and `""`.
 * A function or static method declaring a parameter with the attribute
   `PHPRegex\Parser\Attribute\RegexPattern`, or PhpStorm's
   `#[Language('RegExp')]`, is a pattern function, as if
   configured: the linted paths, the configured paths and `vendor/` are read
   once for such declarations before the files are shared out between the
   workers; below a linted path `exclude` applies, `vendor/` and a configured
   path the run does not lint are read whatever it says. A configured spec wins over a declaration
   found that way, a project declaration over a copy in `vendor/`, and
   project declarations marking different parameters are all read.
   A call written unqualified in a namespace, `grep()` in `namespace App`, is
   matched first as that namespace's function, `App\grep()`, as PHP calls it;
   where the namespace declares its own `grep()`, marked or not, a global
   `grep()`, declared or configured, does not capture the call.
 * `regex.lint.compat.meaningChanges`: a pattern a later PHP of the
   project's range parses into another meaning, `/a{,3}/` from PHP 8.4, at
   severity `warning`, on by default. It also names a change of meaning
   that keeps the tree, from the release table, with its witness: a
   possessive `{1}+` on a group (PCRE2 10.34), a group that refers to
   itself, a repeated assertion holding a group and `(*UCP)` casing without
   UTF (10.35), a bare script name (10.40).
 * `regex.lint.group.alwaysEmptyCapture`: a capturing group that is empty or
   unset wherever the pattern matches, `a+(a*)`, proven by the automata, at
   severity `warning`, on by default. It stays silent in a pattern that may
   match the empty string, through a call of a group that may match nothing
   as well: `preg_match_all()` puts `a` in `$2` of `/(x|)(?:(?1)|(a))/` on `a`.
 * `regex.lint.lookaround.edgeQuantifier`: a repeat past its minimum at the
   end of a lookahead or the start of a lookbehind, `(?=a{2,6})`, proven by
   the automata, at severity `perf`, off by default.
 * `regex.lint.anchor.dollarNewline`: a `$` that ends a pattern anchored at
   its start, read without `D` or `m`, which also matches before a trailing
   newline, `/^\d+$/` on `"123\n"`, at severity `info`, off by default; the
   tip is `\z` or the `D` modifier.
 * `regex.lint.lookaround.redundant`: a positive lookahead that ends a
   lookahead, or a positive lookbehind that starts a lookbehind,
   `(?=a(?=b))` for `(?=ab)`, at severity `style`, off by default.
 * `regex.lint.unicode.shorthandWithoutU`, renamed from
   `unicode.shorthand_without_u`, is off by default: most code means the
   ASCII `\w`, `\d` and `\s` it reports, at severity `style`.
 * The rules off by default are `anchor.dollarNewline`,
   `unicode.shorthandWithoutU`, `charclass.single`, `literal.multipleSpaces`,
   `quantifier.lazyToClass`, `quantifier.uselessLazy`,
   `lookaround.edgeQuantifier`, `lookaround.redundant` and
   `alternation.redundant`;
   `true` for its id in the rules map of `regex.json` turns one on.
 * `regex.lint.quantifier.lazyEnd` also reports a lazy quantifier followed
   only by items that may match nothing and hold no test that can fail,
   `/a+?b*/`. It no longer reports one that an empty match runs: after an
   empty match, `preg_match_all()`, `preg_replace()` and `preg_split()` try
   again at the same offset for one that is not empty, and there the
   quantifier takes more than its minimum. `/x|b*?/` finds `""`, `"b"`,
   `""`, `"b"`, `""` in `bb`, where the `/x|/` it suggested finds three
   empty matches; `/ab*?/`, `/b+?/` and `/(?>b*?)/` are still reported.
 * `regex.lint.group.redundant` no longer reports an empty group (now
   `group.empty`), a group that keeps an escape from a digit (`(a)\1(?:0)`) or
   braces from a count (`a{(?:2)}`), or a group a quantifier repeats around
   anything but one character (`(?:\Qab\E)+`, `(?:^)+`); `(?:a)+` is still
   reported.
 * A file that calls a regex wrapper, or a static method declared in
   configuration or with `#[RegexPattern]`, only through an aliased import
   (`use Composer\Pcre\Preg as P;`, `use Composer\{Pcre\Preg as P}`) is
   read instead of skipped.
 * Without `nikic/php-parser`, the lint reads a nowdoc or a heredoc without
   interpolation, a pattern passed by name, and the string form of a call
   whose array form holds patterns in its keys (`Strings::replace($s, '/a/',
   'b')`), as the AST extractor does.
 * Without `nikic/php-parser`, the column and offset of a pattern are right
   after an argument holding braces (a closure body, `"{$x}"`), and a binary
   string, `b'/a/'`, is read as PHP reads it.
 * `Strings::replace()` of nette/utils is read as Nette reads it: the keys of
   an array of patterns only when its first key is a string and the
   replacement is no callable, the values otherwise. A key PHP stores as an
   int (an int, a float, `true`, `false`) makes a list; a replacement that is
   always an object or an array (`$this`, a cast, `clone`,
   `Closure::fromCallable()`) counts as a callable.
 * Without `nikic/php-parser`, `\X41` is read as `A`, a newline after the
   closing delimiter is kept, an attribute or an interpolation inside an
   array of patterns no longer hides or invents a key, and nested wrapper
   calls are read in linear time.
 * The extraction reads more calls: eight presets, all on by default
   (composer/pcre, nette/utils, spatie/regex, Laravel's `Str`, PHPUnit,
   webmozart/assert, beberlei/assert, Symfony's `Regex` constraint),
   `RegexIterator` and `filter_var()`, and a pattern held in a constant, a
   variable or a property the same file proves, reported once at its
   literal with `location` saying the way. A configured helper is read
   under `pattern:`, `patterns:` or `regex:`, or under the one name a
   `$<name>` suffix gives (`App\grep#1$expression`). Of the other sources,
   only the Symfony validator's occurrence of a pattern the PHP file already
   gives is dropped; a Laravel `regex:` rule stays.
 * A file cut short inside a call's arguments reads nothing from that call,
   instead of stopping the run with a TypeError. A named argument is matched
   with its case, as PHP does; nette/utils' `utf8` is read in its place too,
   and one that is neither `true` nor `false` leaves the pattern unread.
   Symfony's `Regex` reads only `pattern` from an array of options held in a
   constant, and a spread after the key leaves it unread.
 * The reading of names is bounded and stricter: a local assignment after
   the last read outside any loop is not read; a protected property is read
   only in a final class that extends none, and no property of a class using
   a trait of another file, nor through `self::`, `static::` or `$this->` in
   a closure; `array_walk()` over an object, and a `yield` in a by-reference
   generator, count as writes; a constant PHP defines keeps its value; a
   folded value past 64 KiB is not read, and a variable read many times is
   read once.
 * The lint reads a file PHP warns about as it tokenizes it without a word:
   a double-quoted literal holding an octal escape above `\377` printed
   `Warning: Octal escape sequence overflow` on stdout, by default, once for
   each reader of the file, in the middle of the report of `regex lint`, a
   checkstyle, JUnit or GitHub document included, and of the JSON report of
   `php artisan regex:lint`.
 * A lint issue of the JSON report places itself in the pattern body with
   `offset` and `end`, exclusive, the span of the node a lint rule names,
   `null` where unknown; its `issue_id` is always a string, an invalid
   pattern refused without an error code of its own reported as
   `regex.pcre.runtime`, as the language server reports it, and baselined
   under it.
 * The target of the JSON report names where each of its parts came from:
   `php_source` the PHP's, `pcre_source` the PCRE2 release's and
   `locale_source` the locale's, the last two `null` when nothing named
   them.
   `ProjectTarget::toArray()` writes them so.
 * `SourcePatterns::read(string $source)` is the public door on the regex
   patterns a PHP source hands to the functions the linter reads,
   delimiters and modifiers included, in the order they are written. A
   snippet may omit its opening tag; a bare literal, an interpolated
   string and an attribute whose alias is not imported are not patterns.
 * A finding that quotes a piece of the pattern, and a report line or
   snippet of it, spells the piece one character at a time, as the
   highlighter does: a `(?x)` in quoted text or in a branch no longer drops
   the `# ...` after it nor turns its white space into spaces
   (`\Q(?x)a # c\E` was quoted `(?x)a`).
 * `regex.lint.unicode.propertyWithoutU` quotes the property with the
   spaces the pattern writes before its `^`, on one line: `/\p{ ^L}/` is
   quoted `\p{ ^L}`, where it was `\p{^L}`.
 * `regex.lint.compat.jitCrash`, an error on by default, reports a pattern
   the JIT of the target's PCRE2 crashes on: on 10.47 to 10.49, a capturing
   group repeated possessively without an upper bound that holds a call
   returning it, as `/(a(?R(1)))*+b/` (advisory GHSA-xp6h-2mfg-88g9, fixed
   in 10.50), and `{2,}+`, the shape of the fix's regression test: a
   bounded repeat, an atomic group and a pattern that starts with
   `(*NO_JIT)` are left alone.
 * `regex.lint.compat.jitUnsupported`, a warning on by default, reports a
   pattern the JIT of the target's PCRE2 does not compile, on which PHP
   warns at each compile and runs the interpreter: `(*ACCEPT)` in a
   non-atomic assertion or a substring scan, as `/(*napla:a(*ACCEPT))b/`,
   on every release. On 10.35 to 10.44 it also reports `(*COMMIT)`,
   `(*PRUNE)`, `(*SKIP)` and a named `(*THEN:NAME)` there, which make PHP
   turn its JIT off for the patterns it compiles next, and on 10.34 any
   non-atomic assertion. A pattern that starts with `(*NO_JIT)` is left
   alone.
 * The error line of the console lint run prints a backslash before a `<`
   or a `>` as written, `Path not found: a\<b`, with every release of
   `symfony/console`: before 6.4.44, 7.4.17 and 8.1.5 the backslash was
   dropped.
 * In confirmed mode, the message of a heuristic ReDoS verdict replayed
   under the JIT says so, `confirmed, evidence: backtrack_limit, JIT on`:
   a pattern holding `(*SKIP:NAME)` is, even under `pcre.jit=0`, and
   `/^(?:\w+\s?)+(*SKIP:n):/`, which exhausts the limit there, takes five
   steps without it. The message named the limit alone.
 * `regex.lint.group.redundant` and `regex.lint.group.empty` no longer report
   a group of a pattern that holds a repeat of a Unicode property before
   another one PCRE2 holds apart though they share a character:
   `/^(?:\w)+\p{Pc}$/u` finds `a_`, where `/^\w+\p{Pc}$/u` finds nothing.
 * `regex.lint.flag.useless.i` reads what a call of a group named `R` may
   match: it kept the flag of `/(?<R>-)\w?((?&R)|1)\2/i`.
 * `regex.lint.quantifier.zero` no longer reports a group repeated no time
   in a pattern where it may be all that keeps PCRE2 from making a repeat
   possessive: `/^\w+(?:a){0}\p{Pc}$/u` finds `a_` where `/^\w+\p{Pc}$/u`
   finds nothing, and so does `/^a+(?:x){0}(?:b)?+a$/` in `aa` where
   `/^a+(?:b)?+a$/` finds nothing. `a{0}`, which PCRE2 compiles to nothing,
   is still reported.
 * `regex.lint.charclass.redundant` no longer reports a class that writes a
   single mark or connector several times in a pattern where, written once,
   it would make a repeat of `\w` possessive: from PCRE2 10.43,
   `/^\w+[\x{301}\x{301}]$/u` finds `"a\u{301}"` and `/^\w+[\x{301}]$/u`
   nothing. Nor one that repeats the byte 0xFF beside `\w`, for a locale
   whose tables hold that byte in `\w`.
 * The hint of `regex.lint.quantifier.possessiveImpossible` no longer advises
   a greedy repeat where PCRE2 may make that one possessive as well:
   `/^\w+\p{Pc}$/u` finds nothing in `a_`, as `/^\w++\p{Pc}$/u` does.
 * Advice that lost a match on the target's PCRE2 is no longer given.
   `regex.lint.flag.useless.i` keeps the flag of `/[aA]{2}/i` for a target of
   10.34 to 10.39, where `/[aA]{2}/` finds nothing in `AA`.
   `regex.lint.charclass.redundant` leaves `/[aAa]{2}/` and
   `/[aAa][Aa]{2}/` alone there for the same reason, and for any target the
   class of `/(?=[aa])b?A/i`, which finds `a` where `/(?=[a])b?A/i` finds
   nothing. For a target of 10.35 to 10.43,
   `regex.lint.alternation.unreachable` and
   `regex.lint.alternation.duplicateDisjunction` report no branch of a
   pattern that repeats a character without an upper bound in an atomic
   group, whose JIT may take a branch the group never tried: `/(?>b+|b)b/`
   finds `bb` in `bbb`, and `/(?>b+)b/` nothing. For any target the first
   leaves alone the branch of `/^(?:\w+|a)\p{Pc}$/u`, which finds `a_`.
 * Which brackets decide what PCRE2 makes possessive is read once for a
   pattern, and not again for each of its groups: `regex.lint.group.empty` reads
   `/a+(?:)(?>b?)x/` written 1,000 times in 0.2 seconds and not 20, and
   `regex.lint.group.redundant` `(?:a)+x` written 1,000 times before `(?>b?)` in
   0.1 seconds and not 17.
