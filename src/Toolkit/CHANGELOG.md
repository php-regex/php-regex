CHANGELOG
=========

2.0
---

 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * `Regex::create()`, `Regex::fromOptions()` and `withTarget()` refuse PHP
   7.2 and earlier, which ship PCRE1, with `UnsupportedTargetException` and
   the message `regex lint`, PHPStan and the MCP server give, where the
   facade judged them as the oldest PCRE2.
 * Requires `php-regex/regex-automata`, and suggests `symfony/console`: the
   package holds the console commands `explain`, `compare` and `transpile`
   the `regex` command and the Symfony and Laravel bridges run.
 * `highlight()` shows the pattern as it is written, an invalid one included,
   takes a `HighlightTheme` (`auto`, `dark`, `light`) for the console, and
   writes `rx-*` HTML classes, which `highlightStylesheet()` colours.
 * `Regex::redos()` and `Regex::analyze()` take one `RedosOptions` where
   they took a threshold, a mode and the confirmation options.
 * `AnalysisReport` holds what each method of the facade returns alone:
   `$validation` (the `ValidationResult`, where it held `$isValid` and the
   messages), `$violations` (1.x `$lintIssues`), `$redos`, `$optimization`,
   and `$errors` for a part that could not finish on a valid pattern. It no
   longer computes `$explanation` and `$highlighted`: call `explain()` and
   `highlight()`.
 * `Regex::create()` reads `redos_ignored_patterns` itself and hands the
   patterns to the analyzer `redos()` and `analyze()` use; its options are
   the closed shape `RegexOptionsArray`, the parser's `OptionsArray` and
   that key. A facade built by `Regex::fromOptions()` skips no pattern.
 * `Regex::create()` takes the `locale` option, and `Regex::withTarget()`
   gives a facade for another target with every other option.
 * `Regex::transpile()` takes a `PHPRegex\Transpiler\Dialect` case or its
   name in its `$dialect` argument (1.x `$target`), and reads it before the
   pattern: a name no dialect answers to throws `InvalidRegexOptionException`.
 * `Regex::cache()` and `cacheStats()`, where 1.x had `getCache()` and
   `getCacheStats()`: a noun, as `target()` and `parser()`.
 * `optimize()`, `literals()` and `captureShape()` say in their `@throws` the
   `SemanticErrorException` they throw for a pattern the engine refuses, and
   `explain()` the `ParserException` it throws for one that does not parse.
 * `Regex::patternsIn(string $source)` lists the regex patterns a PHP
   source hands to the functions the library reads, delimiters and
   modifiers included, in the order they are written; a snippet may omit
   its opening tag.
 * `Regex::generate()` takes `int $minLength = 0` and `?int $maxLength =
   null`, the lengths the sample holds; `Regex::generateDistinct()` gives
   samples no two alike, `Regex::generateNearMiss()` a string the pattern
   refuses, one edit away from a string it matches, and
   `Regex::generateNearMisses()` as many of those as asked for, no two
   alike. See the changelog of `php-regex/regex-generator`.
 * The route conflict analysis of `regex:routes` lives in the toolkit, with
   the report the Symfony commands print: both bridges map their routes to
   one neutral shape, and the Symfony and the Laravel `regex:routes` find
   the shadowed and overlapping routes alike, in the same lines, colours
   and JSON section. The report names the pairs of routes left without a
   verdict, the first hundred of them, and passes only when every route was
   compared.
 * The console commands colour an error line as the error output takes
   colours, apart from the standard output: a terminal beside a redirected
   file leaves the file free of escape sequences. An option given from
   code is read as the command line gives it (a number as its digits, one
   value of an option that takes several as a list of one), and one no
   command line gives, a list where one value goes, a boolean, is a usage
   error naming the option, exit code 2. An argument given from code is
   read so too, a number as its digits and one value where several go as a
   list of one, and a flag of the command takes `true` or `false` only.
 * The sectioned console reports, Symfony's `regex:routes`,
   `regex:security`, `regex:validator` and `regex:analyze` and Laravel's
   `regex:routes`, print a backslash before a `<` or a `>` as written,
   `a\<b`, with every release of `symfony/console`: before 6.4.44, 7.4.17
   and 8.1.5 the backslash was dropped.
 * The `Error:` line of `explain`, `compare` and `transpile` spells a control
   or a hidden character of the option it quotes, as `\x0A`, and stays on one
   line. So does the line of their report that says why a pattern is refused:
   a line feed of the pattern it quotes started a second one. The line is
   written where PCRE cannot run the library's regexes too, where an
   exception ended the command.
