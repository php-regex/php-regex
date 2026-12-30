CHANGELOG
=========

2.0
---

 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * With `verifyWithAutomata: false`, a pattern whose lookahead asserts a
   character PCRE2 may look for in the wrong place stays as written, but for
   a flag nothing in it reads, and so does one a rewrite would bring there:
   `/(?=a)x{0}A/i`, which finds nothing in `a`, became `/(?=a)A/i`, which
   finds it. For a PCRE2 before
   10.45 `/(?=a)x{0}a/` stays too, and so does `/(?=a)b?a(?:(*ACCEPT)){0}/`,
   whose item repeated zero times holds the only `(*ACCEPT)`. A pattern
   PCRE2 reads right in both spellings is rewritten: `/(?=(?:x|a){0}a)b?/`
   becomes `/(?=a)b?/`.
 * The `Modernizer` leaves a pattern PCRE2 would read so as written, whole,
   whether it is the pattern given or the modern one: it took the
   empty group out of `/(?:)(?=a)b?A/i`, which finds `a`, and
   `/(?=a)b?A/i` finds nothing, and the brackets off
   `/(?=(?:(?:x|y)){0}a)b?/`, which finds an empty match before an `a`,
   and `/(?=(?:x|y){0}a)b?/` finds nothing. Without a target it judges both
   for PCRE2 10.32, and keeps the empty group of `/(?:)(?=ÿ)./iu` as well,
   without which that release finds nothing in `Ÿ`.
 * A pattern where a `(*COMMIT)`, with a name or without, runs before a
   character is read stays as written, whole, with the default options,
   with `verifyWithAutomata: false` and in the `Modernizer`: the verb ends
   the search at the first start PCRE2 tries, which how the pattern is
   written decides. `/(?:)(*COMMIT:c)(?=a)\w/`, which finds nothing in `ba`,
   became `/(*COMMIT:c)(?=a)\w/`, which finds `a`, and with
   `verifyWithAutomata: false` `/(*COMMIT)(?:a|A)/` became
   `/(*COMMIT)[aA]/`. `/^(*COMMIT)x{0}a/` and `/b(*COMMIT)x{0}a/` are
   rewritten as before. A pattern that opens on a reference to a name two
   groups share stays as written too.
 * A condition repeated zero times counts as a group there and in a pattern
   where one decides where a match may start: the optimizer given
   `verifyWithAutomata: false` and the `Modernizer` leave `/(?:)(?(R)x|^){0}a/`
   as written, which finds `a` in `ba`, where `/(?(R)x|^){0}a/` finds
   nothing.
 * `OptimizationResult::$changes` and `$kinds` no longer name a rewrite
   made inside an item repeated zero times, which then goes whole:
   `/(?:[0-9]+b){0}c/` becomes `/c/`, and the list said `Wrote [0-9] as
   \d.`, a change nothing of the result shows.
 * For a target of PCRE2 10.50 or later, a pattern that calls itself whole
   is rewritten as any other by the `Modernizer` given that target, and by
   the optimizer given `verifyWithAutomata: false`: 10.50 leaves a repeat
   at its end as written
   (`PcreFeature::RepeatEndingAPatternThatCallsItselfKeptAsWritten`), and
   `/x(?R)a|(?:a)*/` becomes `/x(?R)a|a*/`, both finding `xaa` in `xaa`,
   where up to 10.49 the second finds the empty string. The optimizer's
   default options still keep it as written, as the automata cannot prove
   a rewrite of a pattern that calls itself. A target before 10.50, or
   none, keeps such a pattern as written.
 * An alternation whose alternatives are all written alike becomes the one
   alternative left, no longer a class of one character: `(a|a)` becomes
   `(a)`, not `([a])`, and `(?:a|a)+` becomes `a+`. The group left around
   it goes where no quantifier repeats it, `(?:a*|a*)b` becoming `a*b`.
   Alternatives written alike go before the classes of an alternation are
   merged, and a member the merged class already holds is not written
   again: `(?:\d|\d)+` becomes `\d+`, no longer `[0-90-9]+`, and
   `[a]|[b]|[ab]` becomes `[ab]`.
 * A pattern of wide classes under `iu` is optimized in a time that follows
   its size: `/^(?:[…]|[…])+x/iu`, each class 100 letters of its own, in
   40 ms where it took 1.6 s.
 * An alternative past an option an earlier one sets, `ab|b(?i)|ab`, reads
   otherwise than the one written alike before it, and one that holds
   `(*THEN)` goes on to the next: both stay, where the optimizer dropped
   them with `verify_with_automata` off. So does the group that ends an
   option, `(?:(?i)a|(?i)a)b` becoming `(?:(?i)a)b`.
 * `Optimizer::optimize()` takes, third, the flags the caller found the
   pattern does not read, as the linter's useless-flag rules judge them:
   each `i`, `m`, `s`, `x` or `D` given goes, and the pattern without them
   is rewritten and checked, so `optimize('/^<svg[\s>]/iD', null, 'D')`
   gives `/^<svg[\s>]/i` and `optimize('/[0-9]-\b/i', null, 'i')` gives
   `/\d-\b/`. The check reads the rest of the rewrite and not the flag, which
   goes on the caller's word, so `$proven` is false: told `i`,
   `optimize('/a{1}b/i', null, 'i')` gives `/ab/`, which no longer matches
   `AB`. Any other flag given stays. Without it, the optimizer drops the `s`
   and the `m` nothing in the pattern reads, as before.
 * A rewrite writes a hyphen first or last in a class without a backslash:
   `#--[a-zA-Z-]{2,}|-[a-zA-Z]{1}#` becomes `#--[a-zA-Z-]{2,}|-[a-zA-Z]#`,
   no longer `#--[a-zA-Z\-]{2,}|-[a-zA-Z]#`. A hyphen between two members
   keeps its backslash.
 * The `word` option and `RewriteKind::Word` are gone: a word class is never
   written `\w`, which follows the locale without `u`.
   `canonicalize_char_classes` keeps a class whose members would only move
   as it is written, `[a-zA-Z0-9_]` staying, and still merges the others,
   `[cbaa]` becoming `[a-c]`.
 * A pattern where a group repeated no time holds, in an alternative after
   its first, a repeat from zero without bound, an anchor, an assertion or a
   positive lookahead is left as written: PCRE2 reads that alternative as the item
   the pattern opens with, so `/(?:x|.*){0}a/`, which finds nothing in `ba`,
   no longer becomes `/a/`, which finds `a`, and `/(?:)(?:x|^){0}a/`, which
   finds `a` there, no longer becomes `/(?:x|^){0}a/`, which finds nothing,
   from PCRE2 10.39 to 10.49, with the JIT and without. `/(?:x|.+){0}a/`
   still becomes `/a/`. The `Modernizer` leaves such a pattern as written,
   whole, too: it wrote `/(?:(?:x|^)){0}a/`, which finds `a` in `ba`, as
   `/(?:x|^){0}a/`.
 * `RewriteKind` names each kind of rewrite, its `message()` the sentence
   `OptimizationResult::$changes` holds for it. `OptimizationResult::$kinds`
   lists the kinds of the rewrites made, in the order first made, and
   `$changes` is the message of each; `$proven` says whether the automata
   checked the rewrite, true under `verifyWithAutomata` and for a possessive
   rewrite, false for one shipped unchecked or a pattern left as written.
   The JSON of a result keeps its keys.
 * `Modernizer` takes the `PcreTarget` the pattern runs for, null when its
   release and locale are unknown, and writes `\s` for `[\t\n\x0B\f\r ]` under
   a target whose locale is `C` or `POSIX`. `RedosRepairer` takes a parser
   and a DFA cache, and builds its analyzer and its solver from the parser:
   the pattern and its rewrites are read for one target. `repair()` returns
   no repair, and `firstRepair()` null, for a pattern that does not lex or
   parse.
 * The group of a dot repeated before `\R`, and of `\R` repeated before a
   dot, stays as written: PCRE2 makes the repeat of a dot possessive before
   `\R` as if the two shared no character, and leaves the repeat of a group
   alone. `/x(?:.)*\R/` became `/x.*\R/`, which finds nothing in `"x\r"`
   where the pattern finds it, and `/x(?:\R)?./` became `/x\R?./`, with and
   without the JIT. A pattern that holds such a repeat is no longer
   rewritten where the check of the rewrite reads the two alike.
 * The brackets of a possessive repeat of a group, or of an atomic group,
   that may match nothing stay as written after a repeated character that
   could give back to what follows: PCRE2 makes that character possessive,
   as if the group could not be skipped, and `/a+(?:b)?+a/` finds nothing in
   `aa`, where `/a+b?+a/`, which the check proved alike and the optimizer
   wrote, finds `aa`. The pattern now ships as written, and so do
   `/a+(?:b|c)?+a/`, which became `/a+[bc]?+a/`, and `/a+(?>(?:b)?)a/`,
   which became `/a+(?>b?)a/`. `/a+(?:b)?+c/` still becomes `/a+b?+c/`.
   Such a rewrite is checked by the automata whatever `verifyWithAutomata`
   says, and the `Modernizer` keeps the group: it wrote `/a+(?:b)?+a/` as
   `/a+b?+a/`. Of the groups around a repeated character, which each go
   alone, it keeps one in such a pattern: it wrote `/(?:(?:a))+(?:b|c)?+a/`
   as `/a+(?:b|c)?+a/`, and now writes `/(?:a)+(?:b|c)?+a/`.
   It reads the brackets where PCRE2 does, on its way from the repeat into
   such a group, no further than the first character that must be there,
   where it kept every group of a pattern that held, anywhere, a repeat
   before such a group: `/a+x(?:b)?+a/` now becomes `/a+xb?+a/`,
   `/a+(?>c(?:b)?|)a/` becomes `/a+(?>cb?|)a/`, and
   `/(?:\\)?define [a-z]++ (?:,x)*+ /` becomes
   `/\\?define [a-z]++ (?:,x)*+ /` for a target from PCRE2 10.41 on. A group
   outside such a group goes as before: `/a+(?:)(?>(?:b)?)a/` becomes
   `/a+(?>(?:b)?)a/`. A repeat that runs lazy, which PCRE2 leaves as written,
   decides nothing: `/a+?(?:b)?+a/` becomes `/a+?b?+a/`, and `/a+?(?:b)?+a/U`
   keeps its group.
 * The same brackets stay where they open a counted group, which PCRE2
   compiles once per round: the repeat that ends one round is read against
   the group that opens the next, and `/(?:(?:b)?+a+){2}/` finds nothing in
   `aa`, where `/(?:b?+a+){2}/`, which the check proved alike and the
   optimizer wrote, finds it. The pattern now ships as written;
   `/(?:(?:b)?+a+c){2}/`, where a letter that must be there parts the
   rounds, still becomes `/(?:b?+a+c){2}/`.
 * The group around a repeat of the byte 0xFF before `\w`, or of `\w`
   before that byte, stays as written without `u`: PCRE2 makes the repeat
   possessive once the group is out, as if 0xFF were no word character,
   and under fr_FR.ISO8859-1, where `\w` takes it, `/\xFF+\w/`, which the
   check proved alike and the optimizer wrote for `/(?:\xFF)+\w/`, finds
   nothing in `\xFF\xFF`, where `/(?:\xFF)+\w/` finds it. `/(?:\xFF)+?\w/`,
   `/(?:\xFF)?\w/`, `/(?:\w)+\xFF/` and `/(?:\w)+?\xFF/` stay as well. The
   rewrite ships only under a target that names a locale whose tables
   leave 0xFF out of `\w`, as el_GR.ISO8859-7 does, and such a rewrite is
   checked by the automata whatever `verifyWithAutomata` says. The
   `Modernizer` keeps the groups of such a pattern, whatever locale it is
   given, the empty group in `/\xFF+?(?:)\w/` too, at whose end PCRE2
   stops the lazy repeat: it wrote `/(?:\xFF)+\w/` as `/\xFF+\w/`, and
   `/\xFF+?(?:)\w/` as `/\xFF+?\w/`, which finds nothing in `\xFF\xFF`
   under fr_FR.ISO8859-1. So does the group around a repeat of `\h` or `\v`
   before `\S`, or of `\S` before `\h`, `\v` or `\R`, where `\S` may take
   one of their characters: without `u` or `(*UCP)`, or under `(?aS)` or
   `(?a)`. PCRE2 makes such a repeat possessive as if the two shared no
   character, and under `C`'s tables, which leave 0x85 and 0xA0 out of
   `\s`, `/^\v+\S\z/`, which the check proved alike and the optimizer
   wrote for `/^(?:\v)+\S\z/`, finds nothing in `\x85\x85`, where
   `/^(?:\v)+\S\z/` finds it. `/^(?:\h)+\S\z/`, `/^(?:\S)+\h\z/`,
   `/^(?:\S)+\v\z/` and `/^(?:\S)+\R\z/` stay as well. Such a rewrite is
   checked by the automata whatever `verifyWithAutomata` says, and ships
   only under a target that names a locale whose tables hold the byte in
   `\s`, as macOS's fr_FR.UTF-8 holds 0xA0. The `Modernizer` keeps the
   groups of such a pattern, whatever locale it is given, the empty group
   in `/^\v+?(?:)\S\z/` too, and both groups of `/^(?:(?:\v))+\S\z/`, which
   it took out together: it wrote `/^(?:\v)+\S\z/` and `/^(?:(?:\v))+\S\z/`
   as `/^\v+\S\z/`, and `/^\v+?(?:)\S\z/` as `/^\v+?\S\z/`, which finds
   nothing in `\x85\x85`. It keeps both groups of `/(?:(?:\xFF))+\w/` too,
   which it wrote as `/\xFF+\w/`.
 * The possessive rewrite leaves a repetition greedy before a lookaround
   that may hold once the repetition gave back, which reads nothing yet
   looks at the characters given back: `/a+(?!b)/` matches `a` in `aab`,
   `/a++(?!b)/` nothing. The lookaround may stand past the group the
   repetition ends, after items that may match nothing: `/(a+b?)(?!c)/`
   matches `a` in `aac`. It may
   stand past a scan substring too, which what follows backtracks into:
   `/^(aac)(*scs:(1)(a+b?))(?=\2ac)/` matches `aac` in `aacaac` with
   group 2 given back to `a`, and `/^(aac)(*scs:(1)(a+b?))(?=\2ac)[0-9]/` now becomes
   `/^(aac)(*scs:(1)(a+b?))(?=\2ac)\d/`. Such a
   rewrite, which the check of the result refused, no longer takes the
   other rewrites of the pattern with it: under the possessive option
   `/x\s+(?!y)/s` and `/(a+b?)(?!c)/s` lose their useless `s`. No
   lookaround follows the repetition that ends
   `/^[a-z](?:[a-z0-9_](?!__))*[a-z0-9]+$/`, which becomes
   `/^[a-z](?:[a-z0-9_](?!__))*[a-z0-9]++$/`. The last `\s*` of
   `#^(?:([=<>!]=?|<>)\s*)?((?:\d*\.)?\d+)\s*(K|M|G|)B?$#Di` stays greedy:
   the empty branch lets `B` or the end follow it, which the first
   characters of the other branches left out.
 * The possessive rewrite reads past the group a repetition ends when the
   items after it in the group may match nothing: `/(a+b?)a/`,
   `/(?:a+b?)*a$/` and `/(?:[0-9]+b?)1/` keep their repetition greedy, which
   the check of the result refused, and `/(a+b?)a[0-9]/` becomes
   `/(a+b?)a\d/`. The body of a group that must run again follows its own
   end: `/(?:a+b?){2}c/` gives an `a` back to its second run on `aac`. `$`
   and `\Z` read as the newline they may stand before, so `/^(\d+\s*)$/`
   still becomes `/^(\d++\s*)$/`, and `/[0-9]+\s*$/` now becomes
   `/\d++\s*$/`.
 * The possessive rewrite leaves every repetition greedy inside a group a
   call runs, `(?1)`, `(?-1)`, `(?+1)`, `(?&n)`, `(?P>n)` or `\g<n>`, a
   group a DEFINE holds included, and everywhere in a pattern that calls
   itself whole, `(?R)`, whatever follows it: PCRE2's JIT, which PHP runs
   by default, misses matches of a possessive quantifier there that its
   interpreter finds. `/(a++)c(?1)d/` finds no match in `acacad` with the
   JIT, from PCRE2 10.34 to 10.49, where `/(a+)c(?1)d/` matches `acad`, so
   `/(a+)c(?1)d/`, `/(a+b?)c(?1)d/`, `/(x(?1)?ca+b?)c/` and
   `/(?&n)c(?(DEFINE)(?<n>a+b?))/` stay as written. A group in a DEFINE
   that no call runs runs nowhere: `/(?(DEFINE)(?<n>a+b?))a/` now becomes
   `/(?(DEFINE)(?<n>a++b?))a/`. A repetition outside every group a call
   runs reads what follows it as before: `/a+;(x)(?1)/` becomes
   `/a++;(x)(?1)/`.
 * A pattern where a call runs a repeat whose count may vary, `a+` or
   `a{2,3}` but not `a{2}` nor a repeated call, in the group it calls or
   anywhere when the pattern calls itself whole, is no longer rewritten:
   PCRE2 makes such a repeat possessive by the brackets and the classes
   written around it, and its JIT then misses matches. `/((?:a)+b)c(?1)d/`
   became `/(a+b)c(?1)d/`, which finds nothing in `abcabcabd` with the JIT
   where the pattern finds `abcabd`, from PCRE2 10.39 to 10.49;
   `/(a+(?:b))c(?1)d/`, `/(a+(?:b|c))x(?1)d/` and `/([0-9]+b)c(?1)d/` lost a
   group, an alternation or a class the same way, and `/x(?R)a|(?:a)*/`
   became `/x(?R)a|a*/`, which finds the empty string in `xaa` where the
   pattern finds `xaa`, with and without the JIT from PCRE2 10.44. Nor is
   what stands outside such a group, PCRE2 compiling the pattern by how all
   of it is written: `/(?:x){0}(a+b)c(?1)d/` became `/(a+b)c(?1)d/`, and
   `/(?:x){0}a(a+b)c(?1)d/` became `/a(a+b)c(?1)d/`, which find nothing in
   `abcabcabd` and `aabcaabcaabd` with the JIT where the patterns find
   `abcabd` and `aabcaabd`; `factorize` and `possessive` broke what stands
   before such a group the same way. A useless `s` or `m` still goes. A
   pattern whose calls run no such repeat is rewritten as before:
   `/(?:a)+b(?1)(c)/` still becomes `/a+b(?1)(c)/`. Both hold whether
   `verifyWithAutomata` is on or off.
 * The check of the result runs the body of a group where each call of it
   stands, a group a DEFINE holds included, under the options in force
   where the DEFINE stands: `/(?(DEFINE)(?<n>a|b))x(?&n)/` becomes
   `/(?(DEFINE)(?<n>[ab]))x(?&n)/`, a rewrite the check left unproven. The
   calls the check proves a rewrite in read what a DEFINE holds: `^` in a
   group it holds asks for the search past the start of the subject. A
   group that calls itself is read through every call where the rewrite
   changes a quantifier outside every group a call runs:
   `/a+b(x(?1)?y)/` now becomes `/a++b(x(?1)?y)/`, where the check
   refused it.
 * The check of a rewrite reads lookarounds, `\b`, `\B`, `^` and `$` under
   `m`, and atomic groups, in every call a pattern may go to: under the
   possessive option `/\d+y\b/s` now becomes `/\d++y\b/`, `/^[0-9]+x/m`
   becomes `/^\d++x/m`, `/(?>y)[0-9]+x/` becomes `/(?>y)\d++x/` and
   `/a+b/m` becomes `/a++b/`, which shipped without a possessive, and
   `/(?<!x)((?:_|%))(?1)/` becomes `/(?<!x)([_%])(?1)/`, which shipped as
   written.
 * Under the possessive option, a rewrite whose possessive quantifiers the
   check of the result refuses is made again without them, and the other
   rewrites ship: the solver proves no possessive in a pattern that holds
   `\K` or a reference, and `/\d+y\K/s` now loses its useless `s`, as it
   does without the option. The second rewrite runs only on such a refusal.
   The possessive quantifiers are then offered again over what ships, and
   checked there: the check compares two patterns that hold a lookaround
   that captures as the match solver builds them, so that a possessive
   quantifier written beside another rewrite was refused with it.
   `/(?=(x))x(?:a|b)+c/` now becomes `/(?=(x))x[ab]++c/`, and shipped
   without a possessive.
   Nor does the check prove a group repeated from zero made possessive
   after a repeated character that could give back, PCRE2 making that
   character possessive before `(?:b)?+` as if the group could not be
   skipped, and such a group took the other possessive quantifiers of its
   pattern with it. A rewrite refused with one is made once more with
   every group repeated from zero left greedy: `/[bc]*(?:aa)*c\d+x/`,
   offered `(?:aa)*+` and shipped as written, now becomes
   `/[bc]*(?:aa)*c\d++x/`. `/b*(?:aa)*c\d+x/` still becomes
   `/b*+(?:aa)*+c\d++x/`, the check proving the group after a repeat that
   gives nothing back.
   `OptimizationResult::$kinds` names the kinds of the first rewrite, then
   those the second adds, and `$proven` is true where both were checked.
 * A rewrite the check refuses whole no longer keeps the `s` or the `m`
   nothing in the pattern reads: the flag goes on its own, the rest of the
   pattern as written. `/(\[(?:[^\]\[]+|(?R))*+\])/m`, where the check
   proves no rewrite of a pattern that holds a possessive quantifier a call
   runs, and `/a+(?:b)?+a/m`, whose rewrite takes out a group PCRE2 reads
   to make `a+` possessive, lose their `m` and nothing else; they came back
   as written. So does `/(?<=abc|abde)[0-9]+x/s` its `s` for a PCRE2 that
   refuses the lookbehind factorized. Dropping such a flag moves no bracket
   and no repeat, and PCRE compiles the pattern alike without it: it is not
   sent to the check, whatever `verifyWithAutomata` says.
 * Under the possessive option, a quantifier is made possessive in a
   pattern that holds a lookaround, which the check of the result now
   reads: `/(?=x)xa+b/` becomes `/(?=x)xa++b/`, `/\d+x(?!y)/s` becomes
   `/\d++x(?!y)/`, `/(?<=a)[0-9]+x/` becomes `/(?<=a)\d++x/` and
   `/(?!x[0-9]+)x/` becomes `/(?!x\d++)x/`; all four were left greedy. A
   repetition right before a lookaround is made possessive where the
   lookaround cannot hold once the repetition gave back, a lookahead whose
   body cannot start with a character given back, or a negative lookahead
   or a lookbehind followed by a character that cannot be one:
   `/a+(?=b)/` becomes `/a++(?=b)/`, `/[0-9]+(?=[a-z])/` becomes
   `/\d++(?=[a-z])/` and `/a+(?!b)c/` becomes `/a++(?!b)c/`; the three
   were left greedy. `/a+(?!b)/` stays greedy, as it finds `a` in `aab`
   where `/a++(?!b)/` finds nothing, and so does `/a+(?=a)/`.
 * The possessive rewrite reads an escape that names an ASCII character as
   that character: `/^[\x30-\x39]+x$/` becomes `/^[\x30-\x39]++x$/`, as
   `/^[0-9]+x$/` becomes `/^\d++x$/`; it was left greedy.
 * The possessive rewrite reads the flags in force where each item stands,
   and an option setting no longer keeps it out of the whole pattern:
   `/(?i)a+b?c/` now becomes `/(?i)a++b?c/`, and `/(?i:a+b?)c/` becomes
   `/(?i:a++b?)c/`, while `/(?i)a+b?A/` stays greedy.
   An option setting that names `U`, under which a plain quantifier is
   lazy, still keeps every quantifier of the pattern as written.
 * A non-atomic lookaround, `(*napla:...)`, `(*naplb:...)`, `(?*...)` or
   `(?<*...)`, no longer keeps the possessive rewrite out of the whole
   pattern: `/(*napla:x)xa+b/` becomes `/(*napla:x)xa++b/`
   and `/(*napla:xa+b)x/` becomes `/(*napla:xa++b)x/`. Past the end of
   a non-atomic lookahead the engine reads what follows from where the
   lookahead stands, whatever its body matched, and fails there again on
   every way the body ends: a repetition that may end one is made
   possessive, `/(*napla:xa+)x/` becoming `/(*napla:xa++)x/`, unless the pattern
   holds a reference, a condition on a group or a scan substring, which may
   read what the body captured. `/^(*napla:x(a+b?))x[ab-]*\1$/` matches
   `xaaba`, group 1 giving an `a` back to the reference, where `(a++b?)`
   finds nothing, and stays greedy, as does a repetition that may end a
   non-atomic lookbehind.
 * The possessive rewrite reads what follows a repetition that ends its
   sequence, or stands alone in its group, its branch or the pattern: what
   follows the group at every place it runs, the alternation or the
   conditional, up to the end of the pattern. `/(a+)c/` now becomes
   `/(a++)c/`, and `/x[0-9]+/` becomes `/x\d++/`,
   while `/(a+)a/`, `/(?:a+){2}/` and `/(a+)\1/` stay greedy. A repeated
   group that ends its sequence stays greedy, as it gives back whole runs.
   The next run of a group that may run again follows the repetition that
   ends it, as it did from a count of two: `/(b+|ba)*c/` stays greedy, and
   `/(?:a+b?)+c/` is no longer offered `a++`, which the check of the result
   refused.
 * The possessive rewrite keeps every repeated group greedy in a pattern
   that sets a limit on what PCRE2 spends on a match, `(*LIMIT_MATCH=n)`,
   `(*LIMIT_DEPTH=n)`, its old name `(*LIMIT_RECURSION=n)`, or
   `(*LIMIT_HEAP=n)`: without the JIT a possessive group may spend more of
   it than the greedy one, and `/(*LIMIT_MATCH=4)c(?:ab)+e/`, which matches
   `cababe`, is no longer rewritten `/(*LIMIT_MATCH=4)c(?:ab)++e/`, which
   gives up on it. A repeated character or class spends no more of any of
   them, and is still made possessive there:
   `/(*LIMIT_MATCH=10)^[a-z]+(?:-[a-z]+)*$/` now becomes
   `/(*LIMIT_MATCH=10)^[a-z]++(?:-[a-z]++)*$/`, where the check of the
   result refused the possessive group offered with them.
 * The possessive rewrite makes a repeated group possessive only where
   every run of its body matches one way, characters and literals in a
   row, and reads what follows the repeat against the character a run
   starts with, as the repeat gives back whole runs: `/(?:b|ba)*c/` and
   `/(?:ab)+ab/` are no longer offered `(?:b|ba)*+c` and `(?:ab)++ab`,
   which miss `bac` and `abab`, while `/(?:ab)+b/` now becomes
   `/(?:ab)++b/`. The possessive group the check of the result refused no
   longer takes the other possessives of the pattern with it:
   `/[a-z]+(?:-[a-z]+)*$/` now becomes `/[a-z]++(?:-[a-z]++)*$/`, and
   `/(?:b|ba)*c[0-9]+;/` becomes `/(?:b|ba)*c\d++;/`, where they shipped
   without a possessive.
 * `RedosRepairer::firstRepair()` returns the repair `repair()` offers first,
   or null, and stops at the first rewrite certified that writes the same
   `$matches`: the rewrites after it are not proven, nor is the optimizer
   asked for its own. The PHPStan rule asks for that repair alone.
 * `Modernizer` keeps a literal's value as decoded and leaves its escaping to
   the printer: a backslash written as a character to match stays one,
   `[^/\\]` no longer loses its `\\`.
 * `Modernizer` keeps a non-capturing group that holds an alternation:
   `/^(?:admin|user)$/` stays as written instead of becoming
   `/^admin|user$/`, which matched `admin-evil`.
 * `Modernizer` keeps a quantified non-capturing group unless it holds one
   item: `/(?:a+)?b/` stays as written instead of becoming `/a+?b/`, a lazy
   `a+` that no longer matched `b`, and `/(?:a*)*b/` no longer becomes
   `/a**b/`, which does not compile.
 * `Modernizer` keeps a non-capturing group that sets an option with no
   colon: `/(?:(?i)a)b/` stays as written instead of becoming `/(?i)ab/`,
   which also matched `aB`, and `/(?:(?n)a)(b)/` keeps its group 1.
 * `Modernizer` reads `(*UCP)` from the tree's opening options, not from the
   source text: `/(*UTF)(*UCP)^[0-9]$/` keeps `[0-9]` once the tree was
   rebuilt or modernized twice, where `\d` also matched `٣` (U+0663).
 * `Modernizer` leaves a group a call runs that repeats something, and a
   pattern that calls itself whole, as written, groups and classes alike:
   PCRE2 makes such a repeat possessive by the brackets and the classes
   written around it, and its JIT then misses matches. It wrote
   `/((?:a)+b)c(?1)d/` as `/(a+b)c(?1)d/` and `/([0-9]+b)c(?1)d/` as
   `/(\d+b)c(?1)d/`, which find nothing in `abcabcabd` and `1bc1bc1bd` with
   the JIT where the patterns find `abcabd` and `1bc1bd`, from PCRE2 10.39
   to 10.49, and `/x(?R)a|(?:a)*/` as `/x(?R)a|a*/`, which finds the empty
   string in `xaa`. How the rest of the pattern is written decides it as
   well: `/(?:x){0}(a+b)c(?1)d/`, written `/x{0}(a+b)c(?1)d/`, found nothing
   there either. Such a pattern is now left as written, whole; one whose
   calls run no repeat is modernized as before: `/(?:a)+b(?1)(c)/` becomes
   `/a+b(?1)(c)/`.
 * For a target before PCRE2 10.44, or none, `Modernizer` leaves a pattern
   that holds an atomic group, or a group repeated by `{1}+`, `{1,2}+` or
   `{2,}+`, with one character repeated without an upper bound in it as
   written, whole, and keeps the group around a capture a possessive
   quantifier repeats. The JIT of 10.35 to 10.42, which PHP 7.4.12 to 8.3
   bundle, may go on through a branch of such a group it never tried, or
   miss a match, and keeps what such a capture took at an earlier start: it
   wrote `/(?>(?:b)*+..+|)b/` as `/(?>b*+..+|)b/`, which
   finds `b` in `bbaa` with that JIT where the pattern finds nothing, and
   `/a(?:(a))*+b/` as `/a(a)*+b/`, which leaves `a` in group 1 on `aacab`
   where the pattern leaves it unset. The optimizer writes no such repeat
   into an atomic group there either: `/(?>(?:a|b)+c|b)a/`, which finds
   nothing in `abac`, became `/(?>[ab]+c|b)a/`, which finds `ba` under PHP
   7.4.12 to 8.3. A group
   made of characters around one `a*` or `a+` that is not lazy, that
   no repeat around it runs twice and with nothing before it but anchors, boundaries,
   comments and, from 10.41 on, lookarounds, is still modernized, `/(?>(?:a)+)b/` into
   `/(?>a+)b/`, and for 10.44 and later all are.
 * The optimizer, `Modernizer` and `RedosRepairer` no longer write a pattern
   the JIT of the target may misread, `Modernizer` without a target one that
   of any release may, unless it is the one given in another spelling, which
   PCRE2 compiles to the same code. The JIT of 10.35 to 10.42, which PHP 7.4.12
   to 8.3 bundle, remembers where a repeat of one character last ended, and
   refuses some later tries of it: `/(?:19|1)(?:\d)+99/` became
   `/(?:19|1)\d+99/`, and `/(b(?:x){0}|)b*b/` became `/(b|)b*b/`, which find
   nothing in `1999` and in `b` where the patterns find both, and
   `/(?:19|1)(?:\d+)+99/` got the first as its certified repair. Up to 10.49
   the JIT may lose a match before `(*PRUNE)`, `(*SKIP)` or `(*THEN)`:
   `/(?:\w)*a(*PRUNE)a|./`, which finds nothing in `a1a`, became
   `/\w*a(*PRUNE)a|./`, which finds `1`; and from 10.45 to 10.49 one of a pattern with a count from two or
   more beside a choice or an item the match may skip, whole or in part, as
   `b{2,3}`, under `u` or with `\h`, `\H`, `\v`, `\V`, `\R` or `\X` without
   it: `/(?:ab|b)(?:\w){2}/u` became `/(?:ab|b)\w{2}/u`, which finds nothing
   in `baa` with the JIT of 10.45. From 10.45 to 10.47 it may lose one of a
   pattern that counts a class from none beside another choice:
   `/x?abcd(?:e|f){0,2}/` became `/x?abcd[ef]{0,2}/`, which finds nothing in
   `abcd`. Up to 10.49 it does not go back into the
   first copies of a capture counted possessively from two or more, without an
   upper bound, and `/(aa|a){2,}+[0-9]/` stays too, nor up to 10.50 where that
   capture holds another, `\K` or a mark, as in `/(aa|(a)){2,}+[0-9]/`, or a
   call that returns a group or runs one of the two. Up to 10.50 it finds
   nothing in `aaaa` with `/aaaa[\pL]*/`, which `/aaaa(?:[\pL])*/` became, and
   finds `\nc` in `a\r\nc` with `/(*ANYCRLF)[^a]b?c/`, which
   `/(*ANYCRLF)[^a](?:b)?c/` became, where the interpreter finds nothing with
   either. They do not work out which matches are lost: they count the pattern
   by its shape, so some rewrites the JIT reads right are withheld too. The
   optimizer still drops an `s` or an `m` nothing reads, the flags given as
   `$unusedFlags` and the idle backslashes. An `i` goes there, given or not,
   only where nothing the pattern writes may have another case: a letter, a
   character past ASCII, a backreference or a control verb keeps it. With
   `simplify: false`, it stays, and so do the backslashes, as PCRE2 compiles a
   character otherwise under `i`. For 10.50 and later only a pattern with a Unicode property or
   `(*UCP)`, without `u`, one under `(*CRLF)`, `(*ANYCRLF)` or `(*ANY)`, or
   one with such a capture that holds another, `\K`, a mark or such a call, is
   concerned.
 * For a target of PCRE2 10.34 to 10.39, the last of which PHP 8.1 bundles,
   `optimize()` writes no class of the two cases of a letter of one byte but
   `k` and `s`, repeated twice or more, with `verifyWithAutomata` or without,
   and `Modernizer` keeps the group around one, without a target too:
   `/[aA][aA][aA][aA]/` became `/[aA]{4}/`, which finds nothing in `AAAA`
   there, `/(?:[aA]){2}/` became `/[aA]{2}/`, and `/[aA]{2}[aA]/` became
   `/[aA]{3}/`. `optimize()` leaves a pattern that holds such a repeat as it
   is written, but for a flag nothing reads and a backslash no one needs:
   what stands around it decides which case is looked for, and
   `/\d{0}[aA]{2}/` finds `aA` there, where `/[aA]{2}/` does not.
 * `OptimizerOptions` exports `OptimizerOptionsArray`, the closed shape of
   the array `optimize()` takes, so PHPStan checks each key and value.
 * `RedosRepair::$sameMatches` answers for every call, no longer for the
   first search of a subject alone: `/^|(?m:^)(?:b+)+b$/` and
   `/^|(?m:^)(?:b+)++b$/` both find the empty string first, then the first
   finds `bb` in a line below and the second nothing.
 * `RedosRepairer` certifies a rewrite that writes the same `$matches` in
   every call, which matches the same subjects: the possessive forms, that
   the automata do not read, had `sameSubjects` left to `null`. The first
   repair of `/href="([^"]+)*"/` now keeps what the pattern writes, a
   possessive, where `/href="([^"]*)"/` sets `$1` on `href=""`, and
   `/^(\w+\s?)+$/` has a certified repair, `/^(\w++\s?)+$/`.
 * `RedosRepairer` tries the rewrites of the quantifiers the analysis blames
   first, then every other as before; it proves each rewrite without the
   heuristics and the search cost of a full analysis, and keeps no tree of a
   rewrite in the parser: `/(?:x+…){0}^(?:a+)+$/` with 300 `x+` gets the same
   three repairs in under half the time, 11 MB at its peak where it took 49.
 * A rewrite that would write the delimiter as regex syntax, a range under
   `-`, a `?` quantifier under `?`, a possessive `+` under `+`, is no
   rewrite: `optimize('-[abcd]-')` gives the pattern back as written, where
   it threw a `ParserException` about a pattern PHP compiles, and
   `Regex::analyze()` reported that error. So is the drop of a flag nothing
   reads where the library cannot print the body under its delimiter.
 * `Modernizer` keeps `\1` as written under a `}` delimiter, where `\g{1}`
   would end the pattern, and leaves a pattern under a `)` delimiter as
   written: its word edges, `[[:<:]]` and `[[:>:]]`, would end it spelled
   `\b(?=\w)` and `\b(?<=\w)`. Under `=` and `?` they become
   `\b(*pla:\w)` and `\b(*plb:\w)` for a target that reads these names,
   PCRE2 10.33 or later, and stay for any other target or none.
 * The group around a repeat of a Unicode property stays before another
   property PCRE2 holds apart though the two share a character, as does an
   empty group beside a lazy one: `/^(?:\w)+\p{Pc}$/u` was rewritten to
   `/^\w+\p{Pc}$/u`, which finds nothing in `a_`, and
   `/(?:\w)+\p{M}/u` to `/\w+\p{M}/u`, which from PCRE2 10.43 finds nothing in
   `"a\u{301}"`: PCRE2 makes the bare repeat possessive. For a target before
   10.50, `/(?:\P{L})+\P{N}/` stays too, which was rewritten to a pattern
   that finds nothing in `__`. A pattern that already holds such a repeat
   bare is left as written whole, as any rewrite may change what the engine
   reads there: `/(?:x|y)-\w+\p{Pc}/u`, which became `/[xy]-\w+\p{Pc}/u`,
   is now given back unchanged.
 * A rewrite changes the text of what it rewrites, and nothing else. The
   rest keeps the spelling the author chose, `/(*pla:a)\cIb{1}/` becoming
   `/(*pla:a)\cIb/`, and only loses the backslashes that say nothing:
   `/\-[\.]{1}/` is given as `/-[.]/`. With `simplify: false`, a
   pattern no part of which is rewritten is given back as it is written,
   idle backslashes included.
 * A class is sorted only where the pattern is no longer for it as it is
   written, under its delimiter and its modifiers. A range stays whole,
   `/[^ -~]+a{1}/` becoming `/[^ -~]+a/`, where the punctuation, the digits
   and the letters it holds were written apart. Sorted to the same length, a
   class is left alone where that would write a range between punctuation
   marks: `[>=<]` is easier to read than `[<->]`. An alternation still
   becomes a class where that is one character more: `/a|b/` is given as
   `/[ab]/`.
 * A class beside a range that looks like a slip keeps its members:
   `[a-zA-z]` is `[A-z]`, and was more likely meant as `[a-zA-Z]`. The
   ranges are those `regex.lint.charclass.suspiciousRange` reports, so what
   the lint warns of is not merged away before it is read: neither
   `/[1-24]x/` nor `/[0-59]|[6-8]/` is rewritten, which became `/[124]x/` and
   `/[0-596-8]/`. `[ -~a]` still becomes `[ -~]`.
 * `optimize()` gives in one call what it needed two for: `/(?:ab){1}c/`
   becomes `/abc/`, no longer `/(?:ab)c/`, `/a{2}(?:ab)/` becomes `/a{3}b/`,
   no longer `/a{2}ab/`, and `/[90-9]/` becomes `/\d/`, no longer `/[0-9]/`:
   what a rewrite leaves is read once more by those made before it. Two
   things are not: what `factorize` writes, `/abc|abd/` being given as
   `/ab(?:c|d)/`, and what is left once the check refused a part.
   A count written `{3,3}` is written `{3}`. The whitespace before the
   delimiter and after the modifiers stays, a flag that goes included.
 * Under `x`, a rewrite keeps the layout of a pattern that holds a byte
   that is no UTF-8: the spaces between the letters beside such a byte were
   dropped. Those of a group whose brackets go still go with them, as in any
   pattern: `/(?:a b){1} c/x` becomes `/ab c/x`. So it does under a bracket
   delimiter, where a class that no longer holds both brackets has one
   escaped, `[{|}~]` becoming `[\{-~]` between braces, beside a comment that
   names `App\Entity`, and where a branch goes, its `|` with it.
 * The option `simplify`, on by default, takes out what says nothing: a
   member of a class the others hold, `[\s\t]` becoming `\s` and `[a-fA-F-]`
   under `i` `[a-f-]`; the brackets around one type, property, letter or
   digit, `[^\d]` becoming `\D`, where `[.]` and `[ ]` stay; an `i` no
   letter reads; a backslash no one needs, `/\<a\>/` becoming `/<a>/`;
   an item written before its own repeat, `\d\d*` becoming `\d+`; and a
   group that holds nothing together, `/a(?:\d+)b/` becoming `/a\d+b/`.
   Branches of one character each become a class, signs and types too:
   `(?:\+|-)?` becomes `[+-]?`, and `(?:\s|\n)+` becomes `\s+`. A letter
   past ASCII stays a branch under `i` without `u`: under a Greek locale,
   without the JIT, `/[\xF2+]/i` finds the capital of that final sigma, and
   `/\xF2|\+/i` does not. Each is
   proven as any other rewrite is, and one refused is made again without
   them, but for the `i` and the backslash, which go without a proof where
   the rest is refused or nothing else changes. `RewriteKind::CoveredMember` and `RewriteKind::ClassOfOne` name the
   first two. What goes is held in every locale and by the target's own
   tables of Unicode: `[a-zA-Z-]` keeps both cases under `i`, as Turkish
   does not pair `i` and `I`, and `[\w\x{A7DC}]` its letter for PCRE2 10.44,
   which does not know it.
 * Classes PCRE2 misreads beside one another are no longer made one:
   `/[[:print:]]|[[:space:]^2]/u` stays for a target before PCRE2 10.43,
   whose JIT finds no tab in `[[:print:][:space:]^2]`; so does
   `/[[:^ascii:]]|[[:ascii:]é]/u` before 10.45, which finds no `Ω` with one
   class, and `/[\p{L}]|[\p{Any}]/` from 10.45 on. From 10.45 on, too,
   `/(?:\d|\x{100}|[\x{3F4}-\x{520}])b/iu` stays: without the JIT, PCRE2
   takes any byte for `[\d\x{100}\x{3F4}-\x{520}]`. The `0` stays in
   `/x[^\d0\x{100}\x{3F4}-\x{520}]b/iu` for the same reason: without it,
   the class refuses `a`. For a target of 10.45 and later, a pattern that
   holds such a class stays as it is written, but for a flag nothing reads
   and a backslash no one needs: what is around the class may decide whether
   PCRE2 takes that byte. So does one that holds, for a release before, a
   class that may take more than it says: `/(?:\n)+[^[:print:]\s]/u` finds
   `"\n\n"` with the JIT of 10.42, and `/\n+[^[:print:]\s]/u` nothing.
 * Under UTF, where no property says what `\w` matches, it stays in its class:
   `/(*UTF)[\w]/` and `/(?aW)[\w]/u` find `é` under `fr_FR.ISO8859-1`, where
   `/(*UTF)\w/` finds nothing. So does `\W`: `/(*UTF)(?:^|\W)\w/` finds `é`
   under `ru_RU.KOI8-R`, and `/(*UTF)(?:^|[^\w])\w/` does not. No rewrite is
   made there of a pattern that holds `\w`, `\W`, `\s`, `\S` or `[[:<:]]` and
   a lookahead that is not negative: from PCRE2 10.43 `/(*UTF)(?=\w)\S/` finds `é` under
   `fr_FR.ISO8859-1`, and `/(*UTF)(?:(?=\w))\S/` does not. Nor is one that
   repeats one of these types outside a group, nor, in a pattern that holds one
   of these, anything but digits, a dot, characters of ASCII or all
   but one of those, except for a flag nothing reads and a backslash no one
   needs: under that locale `/(*NO_JIT)(*UTF)x\w\w*b/` finds `xéb`, and
   `/(*NO_JIT)(*UTF)x\w+b/` does not. `(?aD)`, `(?aP)` and `(?aT)` hold nothing
   back, nor does a POSIX class: `/(*UTF)x(?:\h)+[[:alpha:]]/` becomes
   `/(*UTF)x\h+[[:alpha:]]/`. Under `i`, `i`, `k` and `s` are held back too, which may have a case past
   ASCII: `/(*UTF)s?\w/i` finds `é` there, and `/(*UTF)(?:s)?\w/i` does not.
 * `[[:<:]]` and `[[:>:]]` stay as written in a pattern that keeps `\w` to
   ASCII, by `(?aW)` or `(?a)`: `/(?aW)é[[:>:]]/u` finds `é` in `éa`, where
   `/(?aW)é\b(?<=\w)/u`, which `Modernizer` wrote, finds nothing. The
   optimizer wrote it too with `verifyWithAutomata: false`, and the check
   refused it: `/(?aW)(?:é)[[:>:]]/u` becomes `/(?aW)é[[:>:]]/u`.
 * Under `u`, a letter such as `é` stays beside `[:^ascii:]`: PCRE2 asks the
   tables of the locale which characters are ASCII, and those of
   `fr_FR.ISO8859-1` hold `é`.
 * A run of a letter past ASCII is counted only where that is no longer:
   without `u`, `/éééé/` stays, where it became `/(?:\xC3\xA9){4}/`.
