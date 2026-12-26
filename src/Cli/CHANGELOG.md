CHANGELOG
=========

2.0
---

 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * `regex graph` draws the automaton of the release `--pcre-version` or
   `--php-version` names: it drew that of the running PCRE2, `\w` under `u`
   with the combining marks for 10.42 as well.
 * `regex redos` compiles a pattern to tell a refused one, where it matched
   the empty string: some took seconds, and twice as long for each choice
   added.
 * `regex lint --format=sarif` writes a SARIF 2.1.0 report, for GitHub code
   scanning, and `--format=gitlab` a GitLab Code Quality report.
 * `regex compare` says when a pattern matches no whole string, as
   `/a(?=b)/`, which is enough for a check to pass, or that a limit was
   reached before that was known, and the JSON document has it under
   `notes`. The document has the `encoding` of its examples: all in
   hexadecimal when one is not UTF-8, where the byte E9 and the text `\xE9`
   were written alike. `--method=subset` answers when it cannot tell
   whether the subset is a strict one, where it refused the patterns.
 * `regex debug` shows a pattern between brackets closed by its closing
   bracket: `{(a+)+$}` was shown as `{(a+)+${` above the caret under the
   loop the attack pumps.
 * `regex graph` writes a label Graphviz and Mermaid read back as it is:
   the Dot form escapes the backslashes and the quotes in one pass, where a
   quote became `\\"` and `dot` refused the file; the Mermaid form keeps a
   quote, where it became `'`, and writes `:`, `;`, `#` and `%` as `#58;`,
   `#59;`, `#35;` and `#37;`, where a colon became a space and a `;` ended
   the transition.
 * `regex self-update` on a PHP that does not load the phar extension
   refuses as it does outside the phar, before it downloads anything,
   where it stopped on an unknown `Phar` class.
 * `regex mcp` without `php-regex/regex-mcp` installed says to install it
   with `composer require --dev`, as `regex lsp` does for the language
   server and as the package's README does.
 * The usage line `regex lint` prints after an unknown option names
   `--no-twig`, as its help does.
 * `regex redos` runs an attack of 64 KiB at most: for a longer one, as that of
   `/<[\w-]+[^>]*>/`, 500,001 bytes under the JIT and 5,000,000 without it,
   it says the length and runs its default input, and `regex debug` shows no
   input. An attack that costs nothing on a short text is built as long as it
   needs without the JIT, where both wrote 1,000 repetitions, and
   `regex redos` says when the JIT needs a longer one. Its `note` tells apart
   an attack whose length is known without the JIT alone, one whose length is
   not known, and one the JIT was not asked about. A pattern that opens with
   `(*NO_JIT)` is told the lengths of the interpreter, which runs it.
 * `regex lint --format=checkstyle`, `junit` or `github` writes a document
   on stdout when the run fails, as `--format=json` writes its envelope: a
   checkstyle error or a GitHub annotation set on the file or directory the
   error names, a failing JUnit test case. A CI step reading the report got
   an empty file. The `Error:` line stays on stderr, and the exit code is
   the run's. An error in `regex.json` is set on the file it comes from.
 * A command that PHP stops with a fatal error, `memory_limit` or a time
   limit, exits with 1 where it exited with PHP's 255, and says it on
   stderr, `Error: Fatal error: ` and PHP's message, as `--format=json`
   says it in its envelope. `regex lint --format=checkstyle`, `junit` or
   `github` writes its failure document too, and PHP's own message goes to
   stderr, off the document; otherwise it stays where `display_errors`
   sends it.
 * `regex compare --determinizer` names the indexed construction
   `subset_indexed`, as `DeterminizationAlgorithm` does, and still reads
   `subset-indexed`.
 * `regex transpile` names the dialect `--dialect` or `-d`, where 1.x read
   `--target`: `--target` is an unknown option, the PHP target being
   `--php-version`. The console output shows the dialect under its display
   name, `Dialect : JavaScript` (`HTML pattern attribute`, `Python`, `Go`,
   `Rust`), where it said `Target: JAVASCRIPT`.
 * `explain`, `compare` and `transpile` print `lint`'s banner, with the
   `Target` judged, numbered steps and a `PASS`, `FAIL` or `WARN` verdict (a
   `WARN` exits with 0), as the Symfony and Laravel `regex:explain`,
   `regex:compare` and `regex:transpile` print them. `compare` takes
   `--format=json` (or `--json`); `explain` refuses a pattern PHP refuses
   with exit code 1, where it explained it, and its `--format=html` fragment
   is printed under `--quiet`, as a JSON document is.
 * Without `--ansi` or `--no-ansi`, colour follows `NO_COLOR` (off),
   `FORCE_COLOR` (on, a pipe included) and `TERM=dumb` (off), as in Symfony's
   console (`FORCE_COLOR` from Symfony 7.2 on); a terminal gets colour
   otherwise and a pipe does not.
 * `regex transpile --dialect=go` and `--dialect=rust` write a pattern for
   Go's `regexp` package and for Rust's `regex` crate.
 * `regex transpile --rust-regex-version=<x.y[.z]>` names the oldest
   release of Rust's `regex` crate the pattern runs on, from 1.9 on, as
   `--python-version` names Python's: 1.9 when left out, and a release
   that names none is a usage error.
 * The `target` of the JSON documents names where the PHP came from
   `php_source`, beside `pcre_source` and `locale_source`.
 * The `runtime` of `regex analyze`, `regex debug` and `regex redos` in JSON
   is keyed as a target is, `{php, pcre, jit, backtrack_limit,
   recursion_limit}`: `php` is the running PHP and `pcre` the PCRE2 release
   without its date, as `10.49`, where `version` held `10.49 2026-09-28`.
   The `PCRE` row of their console output drops the date too.
 * `regex highlight` shows the pattern as it is written, writes one that
   does not parse on stdout and its error on stderr, exit code 1, marks one
   that parses but the target refuses with exit code 0, and takes
   `--theme=auto|dark|light`; the other commands show the pattern they read
   the same way.
 * `regex self-update` reads the version of the latest release from the
   PHAR it downloads and compares it with the version installed: a newer
   release is installed, the same one is left as it is (`PHPRegex is already
   up to date`, exit 0), and an older one is refused with exit 1, naming
   both versions, as is one whose version cannot be read, unless `--force`
   is given. The latest stable release replaced a newer pre-release
   installed.
 * A baseline entry of a file gone is read with the excludes as the lint
   reads them: under an `--exclude` naming a file or a directory by its
   path, behind `./` or absolute, it is not reported as stale.
 * `regex lint --jobs` takes a whole number, 1 or more, written in digits
   alone, as `regex:lint` does in the Symfony and Laravel packages:
   `--jobs=4abc` was read as 4 workers and `--jobs=1e3` as one. The counts
   of `regex redos` (`--repeat`, `--iterations`, `--warmup`,
   `--backtrack-limit`, `--recursion-limit`, `--time-limit`) refuse a value
   past the integer range or with a leading zero: `--repeat=99999999999999999999`
   was read as `PHP_INT_MAX` and stopped PHP on its memory limit.
 * `regex redos --repeat` refuses a count that repeats the input past 8 MiB
   before it builds the subject, exit code 2, naming the largest count the
   input takes: `--repeat=10000000000` on a one-byte input asked PHP for
   10 GB. Printed with `--show-input`, an 8 MiB subject of bytes to escape
   takes up to about 115 MiB, within PHP's default `memory_limit` of 128M.
   An `--input-file` is read to one byte past the limit, never whole: a
   longer file is refused the same way, where one past the `memory_limit`
   stopped PHP before the refusal.
 * `regex lint --min-savings` takes a whole number, 0 or more, and refuses
   anything else as `--jobs` does, exit code 2 and `The --min-savings value
   must be a non-negative integer.`: `--min-savings=abc` was read as 0 and
   `--min-savings=-5` as a negative saving.
 * `regex lint` spells a control character a note quotes from
   `composer.json` for the terminal (`\x1B`), in the banner as on stderr.
 * `regex lint` reads more pattern arguments (patterns built from parts,
   chosen by a ternary or a `match`, held in an array, at file level or in
   a global constant of another file), and ends its report on the number of
   those built at run time, which no rule could verify: `Not verifiable: 3
   pattern arguments (1 dynamic, 1 around a dynamic part, 1 around
   preg_quote())`. The line goes to stderr with `--format=json`, `github`,
   `checkstyle` or `junit`, and `--quiet` prints none.
 * `--report-dynamic` lists each pattern argument built at run time as an
   info (`regex.lint.source.dynamic`, `regex.lint.source.dynamicPart`,
   `regex.lint.source.quotedPart`), a `notice` with `--format=github`; the
   exit code does not move. `--no-report-dynamic` turns the list off for one
   run when `regex.json` turns it on. A baseline entry gains `expression`,
   the argument as written for such an issue and `null` otherwise; a
   baseline written before the key is read as it was.
 * `regex lint --php-version` takes a range, as a Composer constraint
   (`--php-version='>=8.1'`), and the banner's `Target` row names the later
   versions judged after the floor.
 * The commands that read one pattern (`validate`, `analyze`, `explain`,
   `redos`, `parse`, `diagram`, `format`, `transpile`, `highlight`,
   `compare`, `graph`, `debug`) take a range in `--php-version`, as
   `regex lint` does (`--php-version='>=8.1'`). They compute their output at
   the lowest version and validate the pattern at every later version lint
   judges: one that refuses a pattern the floor accepts is an error and the
   command exits 1, its output still printed; one that reads it into another
   tree, or gives it another meaning with the same tree, is a warning, exit
   code unchanged. Both are written on stderr in lint's words, beside a JSON
   document as on the console, so `format`, `transpile` and `highlight` keep
   stdout for what they produce; `compare` starts each line with the pattern
   it is about (`Pattern 1: `, `Pattern 2: `), and `redos --safe` judges the
   safe pattern too. Their JSON gains lint's `target` object and a `range`
   list, the verdict of each version with its error and hint, and
   `safe_range` for `redos --safe`;
   `transpile` names its dialect `dialect`, which 1.x named `target`. The banner's `Target PHP` line, shown when `--php-version`,
   `--pcre-version` or `--locale` is given, names the target resolved, where
   it came from and the later versions judged, followed by lint's `Note:`
   lines (on stderr beside JSON and the other formats, and without the banner
   under `--no-visuals`), a control character in them spelled out. Without
   `--php-version` they judge the running PHP alone, as before, and read no
   `regex.json` or `composer.json`; a pattern the lowest version refuses
   keeps the exit code it had.
 * `regex self-update` stages the download in a private directory of a random
   name instead of a predictable file in the shared temporary directory, and
   removes it after a failure as after a success.
 * `parse`, `analyze` and `validate` print a pattern holding a terminal
   control, a hidden character or an invalid byte spelled out in its own
   mode, and its caret line escaped with the caret still under the fault: an
   escape sequence in a pattern no longer reaches the terminal.
 * `regex highlight` spells a control character of the pattern as an escape,
   coloured or not, so a pattern can no longer send the terminal a sequence
   of its own; without colours the pattern is spelled in its own mode.
 * `regex highlight` spells a control character its error quotes from the
   pattern on stderr, and `regex debug` the one its heatmap line, its error
   and its failure show, the carets under the hotspot as it is shown: a
   pattern with no closing delimiter sent its raw `ESC` to the terminal.
 * `regex analyze`, `compare`, `diagram`, `explain`, `format`, `graph`,
   `parse` and `transpile` spell a control character their failure message
   quotes from the pattern the same way, and `compare` and `transpile` the
   pattern they show: a raw `ESC` reached the terminal.
 * `regex transpile` spells a control character its warnings and its notes
   quote from the pattern the same way, and writes a hidden character of the
   literal and of the constructor by the escape the dialect reads, U+202E as
   `\u202E` in JavaScript and `\x{202E}` in Go. The JSON keeps the text.
 * `regex debug` places its carets in the columns the terminal shows, where
   it counted bytes: under a pattern holding `é` or `中` before the hotspot
   they stood one or two columns too far right, and too many under one in it.
 * `regex lint` writes the warnings and errors it prints on stderr in display
   form: a line break, a tab or a control character quoted from the
   configuration is `\xHH`, so a value can no longer start a line of its own
   such as `::error::`. The JSON `error` keeps the text as found.
 * `regex mcp` runs the MCP server of `php-regex/regex-mcp` over stdio, as
   `regex lsp` runs the language server; the phar carries it. The CLI alone
   names what to install.
 * `regex validate --json` prints the pattern and its validation object, exit
   code 1 for an invalid pattern; `regex explain --json` prints the pattern
   and its explanation, and stops with the error envelope on a pattern the
   target refuses.
 * `regex lint` reads the `matches` patterns of the Twig templates under the
   linted paths; `--no-twig` leaves them out.
 * `regex lint` names the author in its title and ends on the request for a
   GitHub star under `--verbose` only, as the bridges' `regex:lint` does.
 * Without `--ansi` or `--no-ansi`, colour follows the standard output on
   every system: a terminal gets it, a pipe does not, and on Windows a
   console that renders the escape sequences; it never depended on the
   posix extension.
 * `--locale <name>` names the `LC_CTYPE` locale patterns are judged under,
   and wins over `locale` in `regex.json`.
 * Where the PHP cannot fork, Windows among others, `--jobs` above one runs
   in one process and the banner says so beside the count asked for, as the
   bridges' `regex:lint` does.
 * `--cache-dir <dir>` keeps what the running PCRE2 answered about Unicode
   classes in `<dir>`, for the next run to read instead of asking again.
 * `regex lsp` runs the language server over stdio, so `regex.phar` carries
   it; installed without `php-regex/regex-language-server`, the command
   exits with code 2 and names the package.
 * `lint` reports the inline markers and the baseline entries that silence
   nothing, as `regex.ignore.unmatched`; `--no-report-unmatched-ignores`
   turns the report off for one run.
 * `validate`, `analyze` and the other commands that read one pattern refuse
   a `--php-version` below 7.3 as `lint` does, with exit code 2.
 * `regex.phar` is built from the release tag by a GitHub Actions workflow
   and carries a build provenance attestation:
   `gh attestation verify regex.phar --repo php-regex/php-regex` checks it.
 * `regex analyze` and `regex debug` show no hotspot or finding for a pattern
   proven safe: the analysis carries none.
 * `regex debug` names no culprit or trigger and generates no attack subject
   for a pattern proven safe; a subject given with `--input` is still shown.
 * The progress and the steps of `regex lint` go to stderr, so that a report
   redirected to a file holds no progress frames; the run has a third step,
   `[3/3] Suggesting optimizations`, and its clock keeps running while the
   workers work.
 * The default `--jobs` is the number of logical CPUs the process may use,
   within a container's CPU quota; `swoole_cpu_num()`, `hw.ncpu` and `wmic`
   are no longer read, and without `pcntl` the run uses one process.
 * A worker that fails or exits stops `regex lint` with exit code 1 and names
   the files it was reading; `--format=json` prints the envelope with stage
   `analyze`.
 * `regex lint --verbose` names each file read with the tokenizer because the
   PHP parser could not read it (`Parsed with the tokenizer: <file> (<reason>)`),
   and the JSON report counts them in `stats.parser_fallbacks`.
 * `regex lint --output=<file>` writes the console report without the
   terminal's margin: each report starts at the first column of the file.
 * `vendor/bin/regex` loads the autoloader Composer names, so a package
   installed from a symlinked path repository runs on the project's
   dependencies; with no autoloader at all it says to run `composer install`
   and exits with 1.
 * `regex lint --output=<file>` refuses a file it cannot write before the
   run, with exit code 2 and the JSON stage `usage`, as `--generate-baseline`
   does; it used to report it on stderr after the run and exit with 0.
 * The help screens list every option each command accepts (`lint`,
   `compare`, `diagram`; `--json` on `analyze`, `debug`, `redos` and
   `transpile`).
 * `regex lint` reads the eight presets by default, `RegexIterator`,
   `filter_var()` and the patterns the same file proves through a constant,
   a variable or a property; `--interop`, `--no-interop` and
   `extraction.interop` narrow what is read, an unknown preset name is a
   usage error (exit 2) that names the preset it most likely means, and
   `regex debug` prints the warnings of `regex.json` on stderr.
 * A `--pattern-function` or `extraction.functions` spec the lint cannot
   read, `x#a` say, is ignored with a warning instead of silently.
 * `graph` reads `--format` in any case, as the other commands do, and
   names `graphviz`, an alias of `dot`, in its usage, its error and its help.
 * A JSON run PHP stops at its time limit prints the envelope, stage
   `internal`, however long the shutdown takes: PHP stopped the shutdown
   too once the limit had run out again, and the run then exited with 255
   and printed nothing.
 * The JSON documents name one thing one way: the ReDoS verdict of
   `regex debug` is `redos`, as in `regex analyze`; `regex analyze` carries
   no `parse` object, `validation.is_valid` says it; a measurement of
   `regex redos` sits under `bench.pattern`, labelled `pattern`, writes
   `error` and `error_code`, `null` without an error, and its `result` is
   `match`, `no_match` or `error`.
 * `regex lint --generate-baseline` exits with 0 once the baseline is
   written, the errors found being the ones it now knows, and with 2 when it
   cannot be written, where 1.x exited with 1 on code with errors.
 * A baseline names each file relative to its own directory, as PHPStan's
   does (`../src/Form.php` for a baseline under `build/`), and reads it so:
   one baseline serves a run from any directory. A file on another drive is
   named absolute, and a baseline behind a stream wrapper names its files
   from the working directory.
 * `regex lint --redos-mode` takes `off`, `theoretical` or `confirmed`, as
   `analyze` and `debug` do: `off` skips the analysis, as `--no-redos` does.
   `--redos-threshold` says what it sets in one wording everywhere: the
   lowest severity replayed and failing the run, and, for `lint`, reported.
 * `regex lint --enable-rule` and `--disable-rule` take their id after a
   space too, as every other option that takes a value.
 * `regex generate <pattern>` prints strings the pattern matches, one a
   line, each checked by PCRE2's interpreter: `--count`, `--seed`,
   `--min-length`, `--max-length`, `--near-miss` for strings the pattern
   refuses one edit away from a match, `--json`, and `-` to read the pattern
   from the standard input (after `--` it is a pattern). The console writes
   the strings as they are; the JSON document loses no byte of them: its
   `encoding` is `utf-8`, or `hex` with every string in hexadecimal when one
   is not UTF-8. A `--min-length` past 1,048,576, the bytes of the longest
   string drawn, is a usage error, exit code 2, as a negative one is. The
   package requires `php-regex/regex-generator`.
 * Colour is decided for each stream on its own: an error line takes the
   colours of the error stream, so `regex explain … 2>errors.log` on a
   terminal leaves the file free of escape sequences, and a piped standard
   output beside a terminal colours the error lines alone. `--ansi` and
   `--no-ansi` still set both.
 * The steps of `regex lint` are drawn as the error stream they are written
   to takes colour: a terminal there redraws the bar in place and dims the
   status lines, even with the standard output piped, and a file there gets
   plain lines, even with the standard output on a terminal.
 * `regex redos` runs both patterns without the JIT when the running PCRE2
   is 10.47 to 10.49 and one of them holds a call that returns groups, as
   `(?R(1))`, `--jit 1` or not: the JIT of those releases writes out of
   bounds on a possessive group such a call returns (advisory
   GHSA-xp6h-2mfg-88g9, fixed in 10.50). `PCRE JIT` reads `0 (the
   interpreter: ...)`, and `runtime.jit` is `false` in the JSON document.
   It does the same when the running PCRE2 is 10.48 or 10.49 and one of
   them holds a back reference repeated possessively with a count range,
   as `\1{2,}+`, on which the JIT of those releases may write past its
   memory (advisory GHSA-q9x7-hgmq-fm6m, fixed in 10.50).
 * An unknown command and a global option without its value (`regex
   analyze /a/ --php-version`) are reported on stderr, as every other usage
   error is: they were printed on stdout. The list of the commands after an
   unknown one stays on stdout, as `regex help <command>` writes it.
 * `regex lint --output=` names no file and is a usage error, `Missing
   value for --output.`, before anything is scanned, as `--baseline=` is: the
   run printed its report, then failed with exit code 2.
 * `regex redos --input-file` reads a pipe too, `/dev/stdin` or a shell's
   `<(...)`: anything that can be read but a directory, where a regular
   file alone was read.
 * The help of `explain`, `graph` and `transpile` lists `--php-version`,
   `--pcre-version` and `--locale`, which they read as every command that
   reads a pattern does, and `regex help <command>` prints the page
   `regex <command> --help` prints: `help transpile` described the command
   in other words.
 * `regex highlight` reads `--format` and `--theme` in any case, as the
   other commands read their format: `--format=HTML` was a usage error.
 * `-q` silences the output, the warnings and the notes, never the errors,
   as Symfony's `--quiet` does from 7.2 on: a run that fails says why in one
   `Error:` line on stderr, with its exit code, and stdout stays empty.
   `analyze`, `validate`, `explain`, `parse`, `transpile`, `compare`,
   `diagram`, `graph`, `redos`, `debug` and `lint` exited 1 without a word.
 * `--silent` writes nothing, the errors and the reports included, as
   Symfony's `--silent` does from 7.2 on: the exit code alone says how the
   run went. It was the same as `--quiet`.
 * `regex graph` writes the error of a pattern it cannot draw on stderr, as
   every other command writes its error line: it was on stdout, where the
   graph goes.
 * `--` ends the options of `regex lint` too, as the guide says: `regex lint
   -- -legacy.php` lints the file, where `--` was an unknown option.
 * `regex help lint` lists `--report-unmatched-ignores`,
   `--no-report-unmatched-ignores` and `--no-report-dynamic`, which the
   guide documents and the command read without listing them.
 * `regex analyze` and `regex debug` print one `Status`, the ReDoS verdict.
   `regex analyze '/^(a+)+$/'` said `Status : OK`, the pattern being valid,
   before `Status : Exponential backtracking (proven)`: the first row is now
   `Valid : yes`, or `no`, and that of the confirmation `Confirmed: yes`,
   `no` or `not run`. The reason a pattern is invalid is said once. The JSON
   documents and the exit codes do not change.
 * The `Confidence` of `regex analyze` and `regex debug` says what it rests
   on beside its level, `MEDIUM, the attack is proven but not replayed on
   PCRE (--redos-mode=confirmed replays it)`, where a verdict marked
   `(proven)` read `MEDIUM` alone. A pattern not analysed, under
   `--redos-mode=off` or past the budget with nothing found, no longer reads
   `Severity : SAFE`, and has no confidence.
 * `regex redos` names a pattern run alone `Pattern`, where it called every
   one `Vulnerable`, `/^a+$/` included; beside a `--safe` one, the two keep
   their names.
 * `regex analyze` and `regex debug` say what the search costs where one
   attempt is proven linear: `/\s+$/`, which `regex lint` warns about, has
   the status `safe (proven) for one attempt, quadratic search`, then the
   words of the lint, where it read `safe (proven)` alone. A search the
   analysis did not read, as that of `/(?! +)[^x]/`, reads `search not read`.
 * An error stays on one line whatever it quotes: a line feed, a carriage
   return, a backspace or an escape sequence of a command name, an option, a
   file name or a pattern is spelled, as `\x0A`, as `regex lint` spelled it.
   `regex $'foo\nFAIL: x' -q` printed a second line, `FAIL: x`, and an
   escape sequence reached the terminal. The reports of `parse`, `analyze`,
   `debug`, `diagram`, `explain`, `transpile` and `compare` say why they
   failed on one line too, and the banner of `help`, which an unknown command
   is answered with, spells the version, the release and the locale it names.
   The lines that name the file written by `regex graph` and `regex lint`
   spell it the same way.
 * An unknown command or option, a value an option does not take and a file
   not found are said where PCRE cannot run the library's regexes, as with
   `pcre.backtrack_limit=1` and `ini_set()` disabled: the run answered
   `A regex of the library gave up` in their place. A value of
   `--php-version` is read with a regex, and is still answered so, right or
   wrong. So is a locale other than `C` that the machine has, given to
   `--locale`: its character tables are read with regexes. One the machine
   does not have, `--locale=zz`, is said as such where the JIT of PCRE runs,
   and answered so where it does not, or when a regex reads the PHP to judge
   for first: `regex lint` reads the PHP constraint of `composer.json`. A
   letter past ASCII is spelled there, as `\x{E9}`.
 * `regex self-update -q` says why it failed, on stderr: it failed without a
   word.
