CHANGELOG
=========

2.0
---

 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * `optimizations.options.simplify`, on by default, suggests a pattern
   without what says nothing in it, `[\s\t]` as `\s` and `\d\d*` as `\d+`.
 * `regex:lint --format=sarif` writes a SARIF 2.1.0 report, for GitHub code
   scanning, and `--format=gitlab` a GitLab Code Quality report.
 * `regex:compare` says when a pattern matches no whole string, as
   `/a(?=b)/`, which is enough for a check to pass, or that a limit was
   reached before that was known, and the JSON document has it under
   `notes`. The document has the `encoding` of its examples: all in
   hexadecimal when one is not UTF-8, where the byte E9 and the text `\xE9`
   were written alike. `--method=subset` answers when it cannot tell
   whether the subset is a strict one, where it refused the patterns.
 * `php-regex.automata.determinization_algorithm` and `regex:compare
   --determinizer` name the indexed construction `subset_indexed`, the
   default, and still read `subset-indexed`; the JSON `algorithms` names it
   `subset_indexed`.
 * `regex:transpile` names the dialect `--dialect` or `-d`, as `regex
   transpile` does: `--target` and `-t` are unknown options.
 * `regex:explain`, `regex:compare` and `regex:transpile` run the commands
   of `vendor/bin/regex` and of the Symfony bundle, and print the same
   lines, colours, exit codes and JSON: `regex:lint`'s banner with the
   `Target` judged, numbered steps, a `PASS`, `FAIL` or `WARN` verdict (a
   `WARN` exits with 0), the dialect by its display name, `Dialect :
   JavaScript`, where 1.x said `Target (Javascript):`. They judge the
   patterns for the project's target, the one `regex:lint` judges for, and
   `regex:lint`'s `Target` row ends with the later PHP versions of a range,
   `; also PHP 8.3, 8.4`, as `vendor/bin/regex lint` prints it.
   `regex:explain` prints the explanation alone, without the optimization,
   ReDoS, lint and sample blocks (`vendor/bin/regex analyze` prints the
   ReDoS verdict of one pattern, `vendor/bin/regex generate` samples, and
   `regex:lint` reports the lint issues and the optimizations), loses
   `--highlight`, and takes `--format=json`.
 * `regex:transpile --rust-regex-version=<x.y[.z]>` names the oldest
   release of Rust's `regex` crate the pattern runs on, from 1.9 on, as
   `--python-version` names Python's: 1.9 when left out, and a release
   that names none is a usage error.
 * The `Regex` facade reads the cache through `cache()` and `cacheStats()`,
   as the toolkit's `Regex` does, where 1.x said `getCache()` and
   `getCacheStats()`.
 * `php-regex.optimizations.options.word` is gone, as the optimizer's `word` option is: an unknown key
   is refused.
 * `extractor` names a class, or a binding of the container, implementing
   `ExtractorInterface`: `regex:lint` reads the patterns of the PHP files
   with it, as the Symfony bundle's `extractor_service`.
 * The provider binds `PHPRegex\Toolkit\Regex` and its `php-regex` alias:
   the services behind the commands are bound under no class name, and
   `provides()` is gone, the provider not being deferred.
 * `regex:routes` names the pairs of routes left without a verdict in a
   warning, five at most, and its summary is then a warning, `No route
   conflicts detected, but not every route could be compared.`, where it was
   `PASS`, as it is for a route left out or a host not read. The exit code
   does not change, and `-v` gives the reason of the first hundred pairs.
 * `regex:lint` and `regex:routes` read a named group of a route constraint
   as non-capturing too where the installed `symfony/routing` drops its
   name, 6.4.51, 7.4.24 and 8.1.12 on: `->where('locale', '(?<l>en|fr)')`
   is linted as `{^(?P<locale>(?:en|fr))$}sDu`, and `(?<n>a)\k<n>` is
   invalid there, as the router compiles them.
 * `php_version` in `config/php-regex.php` takes a Composer constraint
   (`">=8.1"`, `"^8.1 <8.7"`) besides a single version: `regex:lint` judges
   the range as `regex lint --php-version` does, from its lowest PHP and at
   every later PHP it allows, with `config php-regex.php_version` as the
   target's source. A constraint that names no lowest version (`"<8.4"`,
   `"*"`) stops the command with exit code 2. The `Regex` service still
   judges for the running PHP.
 * `regex:lint` reads the pattern arguments `regex lint` now reads: those
   built from parts at the call, chosen by a ternary or a `match`, held in
   an array, at file level or in a global constant of another file. Under
   its summary line, the report says how many pattern arguments are built
   at run time, which no rule could verify: `Not verifiable: 3 pattern
   arguments (1 dynamic, 1 around a dynamic part, 1 around preg_quote())`.
 * `regex:explain --format=html` HTML-encodes every text it takes from the
   pattern, the message and the snippet of an invalid pattern included, so
   a pattern holding `<img onerror=…>` no longer writes a tag into the
   page; the fragment is never coloured.
 * `regex:lint` reads `paths` and `exclude` of `config/php-regex.php` from
   `base_path()`, whatever directory it runs from; the paths given on the
   command line are read from the working directory.
 * `regex:lint` stops with exit code 2 on a path that does not exist, as
   `regex lint` does, where it passed.
 * `regex:lint` runs the lint the Symfony bundle runs, and prints it as `regex lint`
   does: the steps and their progress bars on stderr, the banner and the
   report on stdout, and an error that stops the run as one line on stderr,
   `Error: ...`.
 * The console reports name the author and end on the request for a GitHub
   star under `-v` only.
 * `locale` in `config/php-regex.php` names the `LC_CTYPE` locale
   `regex:lint` judges patterns under; the `Regex` service judges under the
   running PHP's.
 * `report_unmatched_ignores`, on by default, makes `regex:lint` report each
   `@regex-ignore` marker, or issue identifier it names, that silences
   nothing, as `regex.ignore.unmatched`.
 * The facade's `create()` and `optimize()` take the `RegexOptionsArray` and
   `OptimizerOptionsArray` shapes of the toolkit, so PHPStan checks the
   options passed through them.
 * `complexity.enabled`, off by default, makes `regex:lint` report the
   patterns whose complexity score reaches `complexity.threshold`, 1 or
   more, as `regex lint` does under `checks.complexity`; `analysis` is gone.
 * `optimizations` is nested as `checks.optimizations` of `regex.json`:
   `enabled` switches the suggestions of `regex:lint`, `min_savings` is the
   saving `--min-savings` defaults to, and `options` holds the optimizer
   switches that sat at its top level.
 * `regex:compare --method intersection|subset|equivalence`, defaulting to
   `intersection` as the CLI and Symfony do; the JSON report names the
   method. `-j` for `regex:lint --jobs`, `-d` for `regex:transpile --dialect`.
 * `regex:lint` reads a `regex:` or `not_regex:` validation rule as Laravel
   reads it: a rules string is split on every `|`, so the rule after
   `nullable|string|` is read, and the parameter is linted as written,
   between braces or any other delimiter PHP takes.
 * `regex:lint --min-savings` takes a whole number, 0 or more, and refuses
   anything else as `--jobs` is refused, exit code 2 and `The --min-savings
   value must be a non-negative integer.`: `--min-savings=abc` was read as 0
   and `--min-savings=-5` as a negative saving.
 * `regex:lint` leaves the validation rules of a file out as it leaves out
   its PHP patterns: an `exclude` is a directory name below `base_path()`,
   never above it, or the path of a file or a directory, behind `./` or
   absolute. A directory of the same name above the application, `vendor/`
   for Testbench's skeleton, left every rule out.
 * `regex:lint` does not enter an excluded directory for the validation
   rules: one it could not read, as a cache a container wrote as another
   user, stopped the scan.
 * `regex:lint` reads a double-quoted validation rule as PHP decodes it, its
   `\u{…}`, `\x`, octal and `\$` escapes included:
   `"regex:/^[\u{0600}-\u{06FF}]+$/u"` was linted with its `\u`, which PCRE
   refuses, where Laravel runs the characters PHP decodes. An escape in the
   rule's name or the blanks around it, `"required|\tregex:/^a$/"`, no longer
   hides the rule.
 * `regex:lint` splits on `|` a rules string a call takes as rules, by
   position or by name, as `Validator::sometimes()`, `Rule::when()`,
   `Rule::unless()` and `ConditionalRules` do, through parentheses that only
   group it: `Rule::when($condition, 'regex:/^(a|b)$/')` runs `/^(a`, where
   `/^(a|b)$/` was linted. An element of an array literal, or a string
   another call takes, as `array_push()` appends it, stays one rule; one
   `array_push()`, `array_unshift()` or `[] =` adds with a rule before the
   regex one, `'nullable|regex:/x|y/'`, is a rule Laravel names
   `nullable|regex`, and no pattern is linted.
 * `regex:lint` splits on `|` each string element of the array
   `Rule::anyOf()` or `new AnyOf()` takes (Laravel 12.8 and later), which
   the rule validates alone through `Validator::make()`:
   `Rule::anyOf(['regex:/^(a|b)$/'])` runs `/^(a`, where `/^(a|b)$/` was
   linted. An array element, `Rule::anyOf([['required', 'regex:/^(a|b)$/']])`,
   stays one rule.
 * `regex:lint` reads the rule of Livewire's `#[Rule]` (Livewire 3.0 and
   later) and `#[Validate]` (3.2 and later) as Livewire hands it to Laravel,
   the property's rules: a string, given first or named `rule`, is split on
   every `|`, `#[Validate('regex:/^(a|b)$/')]` runs `/^(a`, where
   `/^(a|b)$/` was linted, and so is a value of keyed rules. A list keeps
   one rule per element, and so do the strings two attributes of one
   component give one key, whatever property each marks, which Livewire
   merges into one list:
   `'nullable|regex:/^a$/'` there is one rule Laravel names
   `nullable|regex`, and no pattern is linted.
 * `regex:lint` reads validation rules from the string literals of the PHP
   code as PHP reads them, where it searched the file's text for quotes. A
   rule whose `:` an escape writes, `"regex\x3a/^a$/"`, is read; a literal
   over several lines is read; a quoted rule in a comment, in a heredoc or a
   nowdoc, or in the text around the PHP tags, which Laravel never runs, is
   no longer linted. In a double-quoted rules string that interpolates, a
   rule between two `|` of its text is read, `"min:$min|regex:/^a$/"` runs
   `/^a$/`; one an expression is part of, `"regex:/^{$prefix}-\d+$/"`, is
   no longer linted with the expression as its text.
 * `regex:lint` reads literals joined with `.` as the one string PHP
   builds, where it read each literal alone: `'regex:/^(a' . 'b)$/'` runs
   `/^(ab)$/`, and `/^(a`, which Laravel never runs, was linted;
   `'required|' . 'regex:/^(a|b)$/'` is split as the rules string it is. An
   operand that is no literal is read as an expression of an interpolated
   string: the rule it is part of is not read, and `'regex:/^' . $prefix .
   '$/'` no longer lints `/^`. A heredoc is read as PHP decodes it, a nowdoc
   as written, where the code says it holds rules: given to a key,
   assigned, or taken by a call as rules.
 * `regex:lint` reads a regex rule whose name has blanks around it,
   `'required | regex:/^b+$/'` or `'regex :/^b+$/'`, which Laravel trims and
   runs: it was not linted. Laravel reads the parameter of such a rule as
   comma-separated values and runs the first, which is what is linted.
 * `regex:lint` reads the name of a validation rule as Laravel does, without
   case, and `notregex:` as `not_regex:`: `REGEX:/^a$/`, `Regex:` and
   `notregex:` run `preg_match()` and were not linted.
 * A route constraint is judged as the router compiles it: between braces,
   in a group named after the parameter, its own groups non-capturing.
   `[{]`, `a\$` and `(a)(b)\2`, which break the route, are invalid.
 * `regex:compare` prints its example quoted and escaped, as the CLI does.
 * The `regex:routes` and `regex:compare --format=json` reports are part of
   the backward compatibility promise, listed key by key in the JSON output
   reference: one document ending with a newline, Unicode and slashes
   unescaped, a byte that is not valid UTF-8 written `\xNN`. `regex:compare`
   prints the document of `regex compare`, every key whatever the method
   (`left_only_example` and `right_only_example` in snake_case), and a
   failure as the error envelope: stage `usage` for an option, `pattern`
   for an invalid pattern (with its `validation`) or one the automata cannot
   read, its `error` naming the invalid pattern, `Pattern 2: …`, and a
   minimizer or determinizer `config/php-regex.php` names wrong is a
   configuration error, stage `config`. Its `target` is the project's, as
   `regex:lint` writes it, and `pattern1_range` and `pattern2_range` give
   the verdict of each PHP version on each pattern.
 * The `ValidRegex` rule validates a pattern a user submits, with the
   application's `Regex` service and the library's message; with
   `redos: true` a ReDoS severity from `redosThreshold` (`high`) up is
   refused too. A pattern whose search is quadratic, as `/\s*$/`, ranks
   `medium`.
 * `regex:lint` shows the progress as the workers make it, in three steps
   (`[3/3] Suggesting optimizations`), counts the workers it started under
   `Processes`, and defaults to the logical CPUs the process may use, within a
   container's CPU quota. A worker that fails or exits stops it with exit code
   1, naming the files it was reading; JSON says stage `analyze`.
 * `regex:lint` counts the files the PHP parser could not read, read with the
   tokenizer instead, in `stats.parser_fallbacks` of its JSON report, and
   leaves them out of the number of patterns found.
 * `regex:transpile --format=json` prints the JSON of `regex transpile`, which
   replaces `{source, target, result, flags, warnings, compatible}` and the
   `{error, details, snippet}` errors; `regex:lint` prints its machine reports
   under `--quiet` and a JSON failure as the error envelope, with its `stage`.
 * `regex:transpile --dialect` takes the transpiler's dialects, as `regex
   transpile` does: `javascript` (alias `js`), `html_pattern` (alias `html`),
   `python` (alias `py`), `go` (alias `golang`) and `rust` (alias `rs`). `go`
   and `rust`, which 1.x listed and never transpiled, are translated now. The
   `ruby`, `java`, `csharp` and `swift` values, which never transpiled
   either, are gone; an unknown dialect is a usage error (exit 2, `stage`
   `usage` in JSON). `--format` values are case-insensitive.
 * `regex:transpile` prints the literal of the translation, the flags written
   in (`/a.b/s`, `` `(?s)a.b` ``), where it printed the pattern followed by
   `(flags: s)`, which lost the flags of the dialects that carry them inline.
 * `regex:lint` reads the functions marked `#[RegexPattern]` (or PhpStorm's
   `#[Language('RegExp')]`) in the configured `paths` (the linted ones when
   none are), with `exclude` where they are linted, and in `vendor/` whatever
   `exclude` says: a call to one is read as a `preg_*()` call.
 * `regex:lint` reads `php-regex.extraction.interop` (`null` for every
   preset, the default) and `php-regex.extraction.functions`, the shape of
   `extraction` in `regex.json`. An unknown preset stops `regex:lint`
   (exit 2), naming the preset it most likely means; an entry of either
   list that is no string is ignored with a warning naming its type.
 * A `functions` spec the lint cannot read is ignored with a warning,
   `Malformed pattern function "x#a", ignored.`
 * The `Regex` facade lists `patternsIn(string $source)` among its
   `@method` lines, as the facade of the toolkit has it.
 * The `Regex` facade lists the lengths `generate()` takes, and
   `generateDistinct()`, `generateNearMiss()` and `generateNearMisses()`,
   among its `@method` lines.
 * `regex:routes` finds the routes an earlier route shadows, and with
   `--show-overlaps` those it overlaps, with the analysis and the report of
   the Symfony bundle's `regex:routes`: the routes read in the order the
   router tries them, the fallback last, the path with its written
   trailing slashes trimmed off before it is decoded (an encoded slash,
   `%2F`, still ends it), under their methods, schemes, domains and `where()`
   constraints. A route a later one replaced for a method, domain and path
   is read for the methods it keeps, the later route in its place (a
   route for GET that lost HEAD takes no HEAD request); under
   `route:cache`, a route is read on the schemes its compiled route holds,
   none before Laravel 13, as the compiled matcher checks them. It exits
   with 1 when it lists one, `-v` adds the counts of the analysis, and the
   JSON report gains a `conflicts` section. A `--format` other than
   `console` or `json` is a usage error that exits with 2, where it printed
   the console report.
 * An error line takes the colours of the error output, not those of the
   standard output.
 * An option given from code, through `Artisan::call()`, is read as the
   command line gives it: a number as its digits (`'--jobs' => 4`, which
   was refused). A list where one value goes, or a boolean, is a usage
   error naming the option, exit code 2, where it was ignored: `The
   "--format" option takes a string, array given.`
 * Under `-q`, `regex:explain`, `regex:compare` and `regex:transpile` say
   why they failed in one `Error:` line on the error output, as `regex`
   does: the run exited 1 without a word.
 * Under `-q`, `regex:routes` and `regex:lint` say why they failed in one
   `Error:` line on the error output (`Error: 2 issues found.`, the option
   or setting refused), where the run exited without a word.
 * A `max_pattern_length` or a `max_lookbehind_length` the parser refuses
   stops the `regex:*` commands with exit code 2 and the setting named,
   `Invalid config/php-regex.php: "max_pattern_length" must be a positive
   integer.`, where `regex:routes` resolved the `Regex` service as artisan
   started and every artisan command stopped on its exception.
 * `regex:lint --jobs`, `-j`, `--min-savings` or `--exclude` written
   without a value is a usage error that exits with 2, as `regex lint` and
   Symfony's `regex:lint` refuse it, where the run took the default.
 * `regex:lint -vj`, a `-j` that ends a bundle of short flags without a
   value, is refused as a bare `--jobs` is, from `symfony/console` 7.1 on,
   where it ran with the automatic count of workers.
 * A `cache.store` the application cannot give stops the `regex:*`
   commands with exit code 2 and the setting named, `Invalid
   config/php-regex.php: "cache.store" names a cache store the application
   cannot give: Cache store [redis2] is not defined.`, where they stopped on
   the cache manager's exception.
 * `regex:routes --show-constraints` prints a constraint, and the error
   under it, as written, as the Symfony reports print a pattern: a console
   tag in it stays text, and a backslash before a `<` or at its end stays a
   backslash.
 * An argument given from code is read as the command line gives it too:
   a number as its digits (`'pattern' => 5`, which was refused); a path of
   `regex:lint` that is no string or number is a usage error naming the
   argument, where it was left out. A flag given
   from code takes `true` or `false`; any other value is a usage
   error, `The "--validate" option takes a boolean, int given.`, where `1`
   or `'false'` set it. The flags of artisan, `--verbose` among them, are
   Symfony's to read.
