CHANGELOG
=========

2.0
---

 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * `regex.lint.redos.search` is published at `preg_match()` and
   `preg_match_all()` given an offset other than `0`, as `regex lint`
   reports them: the search from that offset, `/^\s*|\s+$/`, and the loop
   from there, `/\G\B(?:a+\d)?/`, each analysed once per pattern.
 * The hover shows the pattern and its explanation in code fences longer
   than any run of backticks they hold: a line of backticks in an `x`
   pattern closed the fence, and a link in a comment was drawn as one. The
   error of a pattern, and the file a constant is written in, are escaped
   with backslashes, a line break of theirs made a hard break: a link, an
   HTML tag or a backtick they quote is drawn as written.
 * A hover, completion or code action request whose position, range or
   context diagnostics the protocol does not allow is answered `-32602`
   Invalid params, naming the field: `{"line": "1"}` was answered
   `-32603` with PHP's own message, the server's file paths included.
 * A position whose character is past the end of its line stands at that
   line's end, before its line break, as the protocol reads it, where it
   stood at the start of the next line: a completion there completed what
   the next line held.
 * The "Add /u flag" quick fix inserts the flag and leaves the rest of the
   literal as it is spelled: `"/\0?\p{L}/"` is no longer written back as a
   concatenation, nor a `\n` as a raw line break.
 * The "Add /u flag" quick fix is no longer offered for a shorthand an
   option of `a` keeps to ASCII, `\w` in `/(?aW)\w/`, which `u` leaves
   ASCII, and names only the diagnostics `u` lifts: in `/\w(?aW:\w)/`,
   the first `\w`, not the second.
 * A rewrite of a literal a call adds modifiers to, as Nette's `utf8: true`
   adds `u`, is written without them; a literal two calls read is rewritten
   once, and only when both read the same new literal, where formatting
   one with `utf8: true` wrote `u` into the pattern `preg_match()` reads.
 * A function or a class the workspace declares hides the one a library
   declares under its name, whether it marks a parameter or not, as
   `regex lint` reads them: with `function grep($a)` in the project and
   `function grep(#[RegexPattern] $a)` in `vendor/`, both of `namespace App`,
   the calls of `App\grep()` are no longer read. One that marks nothing hides
   the library's in two cases, even where PHP runs the library's: a function
   under no condition, and a class in a file of its own name. A document opened
   from `vendor/` stays a library's, its constants too.
 * "Apply regex optimization" is not offered for a rewrite that only drops a
   flag nothing in the pattern reads or a backslash no one needs, as the
   `m` of `/a+(?:b)?+a/m`: both go along with another rewrite.
 * "Apply regex optimization" is offered where every version of the range the
   project is judged for reads the rewrite as the pattern, as `regex lint`
   suggests it: under a guard on `PHP_VERSION_ID` or a `@regex-target` marker,
   every version they keep, the lowest of them making the rewrite. A pattern
   no rewrite can be looked for in keeps its other actions: the request was
   answered with an error. The package now requires
   `php-regex/regex-optimizer`, which the linter already brought along.
 * A rewrite of a constant's literal takes into account the calls of the
   other open documents that read it: with `'/^[0-9]+$/'` read by
   `preg_match(self::RE)` in one file and by
   `Strings::match($s, P::RE, utf8: true)` in another, `'/^\d+$/'` was
   offered, and under `u` it matches digits `[0-9]` does not. The calls of
   a file that is not open stay unknown.
 * No rewrite of a constant's literal is offered when a call of the open
   documents adds modifiers known at run time only, `utf8: $u` or a spread,
   when its function is, `$m(...)`, or when it joins the literal to more
   text. The default of a parameter is one more reading of the literal it
   names.
 * A class reads the constants it inherits from a class of the workspace,
   `self::RE` and `parent::RE` say, as `regex lint` reads them, and a
   change to what a class of another file extends or implements is
   followed.
 * A workspace, or a library, that marks some thousand functions or methods is
   read: no document got a diagnostic.
 * A function a workspace file or an open document declares under the name
   of one of PHP's, `function preg_match()` in `namespace App`, takes the
   calls PHP sends it away from `preg_match()`, as `regex lint` reads them;
   one a library declares is still a drop-in, but in a `vendor/` path that
   `regex.json` lists among the project's.
 * An open document that declares nothing stands for its file still once
   the file changes on the disk, in a checkout say: a constant the new text
   declares is read when the document is closed.
 * The declarations of a package Composer links from a path repository
   are read where Composer autoloads them, as `regex lint` reads them: the
   paths of the `autoload` of its `composer.json`, not its `autoload-dev`,
   the rest of its working copy, nor the `vendor/` it is developed with. A
   project linking a library's checkout read 54,067 files in 35 s, and
   stopped at the 20,000-file limit with part of the declarations; it reads
   864 in under a second.
 * The lint rules read a pattern for the workspace's target, as the
   validation beside them does, where they read it for the PHP and the
   locale the server runs on: `/(*UCP)(?=\xC9)\xE9/i` is reported by
   `regex.lint.lookaround.impossible` for PCRE2 10.34 only.
 * `regex.lint.redos.search` is published for each call that looks for
   every match and reads a pattern through a variable or a constant, as
   `regex lint` reports it, not only at the first call that reads it.
 * `regex.lint.redos.search` at the calls that look for every match also
   covers short matches, as `/a*b|a/` on a run of `a`, in the words of
   `regex lint`: `Quadratic search over short matches`.
 * `regex.lint.redos.search` is published at the calls that look for every
   match, `preg_match_all()` or `preg_split()` for instance, on a pattern
   whose search costs them n² through PHP's retry after an empty match, as
   `regex lint` reports it.
 * A pattern holding bytes that are no UTF-8, `"/^\xff\xd8\xff/"`, is
   hovered and diagnosed, each such byte spelled `\xFF`: the hover was
   answered with an Internal Error (`-32603`, malformed UTF-8) and the
   diagnostics of a document whose message quoted one were not published.
   A code action writes such a pattern between double quotes, the byte as
   `\xFF`, and the quick fix adding `u`, which PCRE refuses on it, is not
   offered.
 * A `textDocument/hover` request without a document or a position is
   answered with `null`, as a completion request is, where it was left
   unanswered and the client waited. A completion or a code action sent as
   a notification is no longer answered under the id `0`.
 * `textDocument/didChange` applies its changes in order: the last whole
   text is the document, where the first one was kept and the diagnostics
   lagged one edit behind a client that sends several at once. A change
   naming a range is no whole text and is passed over.
 * A ternary or a `match` whose arms are literals is diagnosed at each
   arm, and a global constant of another file of the workspace, a
   `const` or a `define()` at the top level of its file, is read like a
   class constant: the pattern is reported at the argument naming it.
 * `initializationOptions.phpVersion` and `phpVersion` in `regex.json` take a
   range, as a Composer constraint or `{"min": …, "max": …}`. A pattern is
   validated at the versions of the range `regex lint` judges (its lowest,
   then each later one where a rule changes), from `composer.json`
   `require.php` too: a version that refuses it is an error, one that reads
   it otherwise a warning. Opening a file publishes the lowest version's
   diagnostics first, then every version's. A flag is reported as useless
   only when each version that accepts the pattern finds it useless: the `i`
   of `/(*UCP)[0-9]\xE9/i`, which PCRE2 reads from 10.35 (PHP 8.0, and PHP
   7.4 from 7.4.12), was reported under `>=7.4`.
 * The "Add /u flag" quick fix names only the Unicode diagnostics whose
   range lies inside its own literal, and a literal without one is checked
   by the linter itself: a range over several literals no longer offers the
   fix on a literal that needs no `/u`.
 * A lint finding, a ReDoS verdict and an inline marker diagnostic carry a
   `codeDescription` linking to the section of the docs that explains them.
 * A request whose answer cannot be written as JSON, a hover on a pattern
   holding a byte that is no UTF-8, is answered with an internal error
   (`-32603`) instead of nothing; a notification that cannot be written is
   left out with one line on stderr.
 * `initializationOptions.locale`, then `locale` in `regex.json`, name the
   `LC_CTYPE` locale the patterns are judged under; the versions a
   `@regex-target` marker keeps are judged under it too.
 * A change analyses only the patterns whose text it changed: the findings
   of each pattern are kept for the session, and moved with the pattern. A
   keystroke inside a pattern a call takes whole is read in place, without
   reading the document again.
 * A guard on `PHP_VERSION_ID` around a pattern narrows the versions it is
   judged for, as in `regex lint`.
 * `@regex-target` narrows the versions a pattern is judged for, as in
   `regex lint`; a marker that keeps no version, or cannot be read, is an
   error on the marker.
 * `@regex-ignore` and `@regex-ignore-next-line` may name the issues they
   silence; a marker that silences nothing is a warning on the marker,
   `regex.ignore.unmatched`, unless `reportUnmatchedIgnores` in `regex.json`
   is `false`.
 * `vendor/bin/regex-lsp` loads the autoloader Composer names, so a package
   installed from a symlinked path repository runs on the project's
   dependencies.
 * Diagnostics run the validator too: a pattern that parses but that PCRE
   refuses (an unbounded lookbehind, a reference to a missing group) is
   published with that error, and no lint issue beside it.
 * A call to a function or static method declaring a parameter with
   `#[RegexPattern]`, or PhpStorm's `#[Language('RegExp')]`, is checked at
   that argument, as `regex lint` checks it. The declarations are read from
   the workspace's PHP files at `initialize` (regex.json's `paths` and
   `exclude`, `vendor` left out by default, 20,000 files at most) and from
   the open documents on every change; `textDocument/didSave` and
   `workspace/didChangeWatchedFiles` read a file again.
 * A double-quoted pattern is read as PHP reads it: `"/\d+\.x/"` is
   `/\d+\.x/`, where the escapes PHP keeps as written lost their backslash.
 * The server reads the calls `regex lint` reads, configured by
   `extraction.interop` and `extraction.functions` in the workspace's
   `regex.json` (one it cannot read, an unknown preset included, is an
   error shown to the user, and the file is ignored), and diagnoses a
   pattern held in a constant, a variable or a property at its literal.
   A class constant or an enum case of another file of the workspace or of
   `vendor/` is read as the lint reads it, and its pattern diagnosed at the
   argument naming it, the message naming the constant and where it is
   written; the hover shows the pattern, and no quick fix edits it.
   The declarations of `vendor/` are read too, 20,000 PHP files at most,
   with a warning logged past that.
 * PHP's own warnings go to stderr, never between the JSON-RPC frames on
   stdout.
 * A failing handler leaves one stderr line, for a request as for a
   notification — the request is still answered Internal Error (-32603),
   where it used to be answered in silence.
 * The completion context is computed on the pattern's bytes: a cursor past
   an escape the literal spells (`\x5b`, `\u{e9}`) or a multibyte character,
   or on a later line of a multi-line pattern, offers what belongs there,
   where columns used to be mixed with byte offsets.
 * A second `initialize` is answered Invalid Request (-32600) instead of
   re-initializing the whole session; notifications that arrive before
   `initialize` are dropped — with a line on stderr, the `$/` ones
   silently — instead of being served.
 * A frame that declares more than 16 MiB of body, or a header block over
   8 KiB, is refused: the oversized body is drained and the session goes
   on, the unbounded header block ends it at exit 0 — exit 1 stays the
   crash signal.
 * A client that offers dynamic registration is asked, after `initialized`,
   to watch the workspace's PHP files and `vendor/composer/installed.json`;
   the events it then sends are read, vendor files aside, once per
   notification.
 * Every diagnostics push carries the document's `version` when the client
   sent one, the clearing push on close aside.
 * A pattern not analyzed for a limit is published as a Warning, the
   severity `regex lint` reports for the same outcome, where it used to be
   Information.
 * The client capabilities are read from `capabilities`, where the
   `initialize` request carries them: the watched-files registration is
   offered to the clients that really offer dynamic registration.
 * A frame log on stderr: the protocol's `trace` setting at `initialize`,
   `initializationOptions.trace` over it, and `$/setTrace` after it turn it
   on — `messages` writes one line per frame read or written, its kind,
   method and id; `verbose` adds its payload as JSON, cut past 1 KiB on a
   character boundary. A value that is not `off`, `messages` or `verbose`
   is ignored with a warning.
 * A workspace whose `composer.json` requires a package but has no
   `vendor/` (installed in a container, or not yet), and a workspace or a
   `vendor/` past the 20,000-file limit, are shown once as a warning
   (`window/showMessage`), where they were at most a log line.
