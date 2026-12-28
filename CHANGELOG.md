# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.0.0] - Unreleased

2.0 is a new major line; 1.x lives on the `1.x` branch. [UPGRADE-2.0.md](UPGRADE-2.0.md) walks through every change below that needs one on your side.

Each package keeps its own changelog, with the details this page leaves out: [regex-automata](src/Automata/CHANGELOG.md), [regex-cli](src/Cli/CHANGELOG.md), [regex-explain](src/Explain/CHANGELOG.md), [regex-generator](src/Generator/CHANGELOG.md), [regex-infection](src/Infection/CHANGELOG.md), [regex-language-server](src/LanguageServer/CHANGELOG.md), [regex-laravel](src/Laravel/CHANGELOG.md), [regex-linter](src/Linter/CHANGELOG.md), [regex-mcp](src/Mcp/CHANGELOG.md), [regex-optimizer](src/Optimizer/CHANGELOG.md), [regex-parser](src/Parser/CHANGELOG.md), [regex-phpstan](src/PHPStan/CHANGELOG.md), [regex-phpunit](src/PHPUnit/CHANGELOG.md), [regex-psalm](src/Psalm/CHANGELOG.md), [regex-rector](src/Rector/CHANGELOG.md), [regex-redos](src/Redos/CHANGELOG.md), [regex-symfony](src/Symfony/CHANGELOG.md), [regex-toolkit](src/Toolkit/CHANGELOG.md), [regex-transpiler](src/Transpiler/CHANGELOG.md).

### Highlights

- Nineteen `php-regex/regex-*` packages under the `PHPRegex\` namespace, on PHP 8.1 and later: install the `Regex` facade (`regex-toolkit`), the parser alone, or one integration. The Rector set `RegexSetList::UPGRADE_2_0` moves 1.3 code to the 2.0 names.
- Patterns are judged for a target: a PHP version, a PCRE2 release and an `LC_CTYPE` locale (`php_version`, `pcre_version`, `locale`). Each PHP from 7.3 is judged with the PCRE2 it bundles: the rules of PCRE2 10.39 to 10.50 in full, the changes of 10.32 to 10.38 the library names.
- Validation follows PCRE2: its official test suite (10.49) is replayed against `Regex::validate()` and the results are published on the [PCRE2 conformance page](docs/reference/pcre2-conformance.md); errors carry an `ErrorCode` and the offset PCRE2 reports.
- `regex lint` judges the whole PHP range `composer.json` allows, or the one `--php-version` and `phpVersion` in `regex.json` name (`">=8.1"`, `"^8.1 <8.7"`, or `{"min": "8.1", "max": "8.6"}`), reads `PHP_VERSION_ID` guards and `@regex-target` markers, and reports a pattern a later PHP refuses or reads with another meaning (`regex.lint.compat.meaningChanges`).
- `validate`, `analyze`, `explain` and the other commands that read one pattern take a range in `--php-version` (`--php-version='>=8.1'`) and validate the pattern at every version of it: a later version that refuses it exits with 1, and their JSON, like the MCP tools' answers, carries `target` and `range` (`transpile` names its dialect `dialect`, which 1.x named `target`). Without the option they judge the running PHP, as before.
- The lint reads more patterns: eight library presets (composer/pcre, nette/utils, spatie/regex, Laravel's `Str`, PHPUnit, webmozart/assert, beberlei/assert, Symfony's `Regex` constraint), `RegexIterator`, `filter_var()`, patterns held in constants, variables and properties or built from them at the call, and parameters marked `#[RegexPattern]` or `#[Language('RegExp')]`. Every pattern argument is counted: the report ends on the number built at run time, which no rule verifies, and `--report-dynamic` lists each.
- ReDoS verdicts are proven: linear, polynomial with its degree, or exponential with an attack string; the confirmed mode replays the attack on the running PCRE2, the quadratic cost of an unanchored search is reported, and `RedosRepairer` offers repairs proven linear.
- The automata solver reads lookarounds, anchors, word boundaries and the `m` flag, and adds `matchEquivalent()` (same `$matches` on every subject), `language()` and `acceptsPrefix()`. The optimizer offers a rewrite only once the solver proves it.
- Capture shapes: `Regex::captureShape()` reads from the pattern alone what `preg_match()` and `preg_match_all()` write into `$matches`, written as a PHPStan type and used by the Psalm plugin.
- New integrations: a Psalm plugin (`regex-psalm`), Rector rules that turn `preg_*` calls into string functions or ready a pattern for an older PHP (`regex-rector`), PHPUnit assertions (`regex-phpunit`), Infection mutators for the regex literals of `preg_*()` calls, which drop every mutant proven to behave as the original and write into each mutant the subject that kills it when one is found (`regex-infection`), and an MCP server that serves validation, explanations, layout, translation, comparison, example subjects, lint findings and ReDoS verdicts to a coding agent over stdio (`regex-mcp`, `regex mcp`).
- The target settings of the integrations take a range too: Symfony's and Laravel's `php_version` (`'>=8.1'`), the PHPStan extension's `phpRegex.phpVersion` (a constraint or `{min, max}`, kept within PHPStan's own `phpVersion` range when that is one) and the Psalm plugin's `<phpVersion>`.
- The PHPStan extension judges for PHPStan's `phpVersion` range and reports what PHPStan does not: a pattern the target refuses, a replacement naming a missing group, a pattern passed to a `#[RegexPattern]` parameter.
- A language server, `bin/regex-lsp` or `regex lsp`, publishes the lint's diagnostics in the editor, with hover, completion and quick fixes.
- Symfony's `ValidRegex` constraint and Laravel's `ValidRegex` rule validate a pattern a user submits; the bridges' `regex:lint` runs the same lint as the CLI. Symfony 6.4 to 8 and Laravel 10.37 to 13 are supported.
- `regex format` and `Regex::format()` lay a long pattern out under `x`, and `Regex::compact()` puts it back on one line; a parsed pattern prints back byte for byte.
- `Regex::info()` and `Regex::compatibility()` give the facts PCRE2 computes on a compiled pattern and the PHP and PCRE2 releases a pattern is valid on; `JsonDumper` exports a tree described by `ast.schema.json`.
- The default cache no longer writes PHP files to the shared temp directory, and `regex.phar` is built in CI with a build provenance attestation (see **Security**).

### Backward-incompatible changes

- Everything under **Removed** below, and every change [UPGRADE-2.0.md](UPGRADE-2.0.md) lists.
- The library ships as nineteen `php-regex/regex-*` packages from the `php-regex/php-regex` repository; `yoeunes/regex-parser` is abandoned. See [Packages](UPGRADE-2.0.md#packages).
- Every class moved from `RegexParser\` to `PHPRegex\<Package>\`, many under a new name (`RegexParser\Regex` is `PHPRegex\Toolkit\Regex`, `CompilerNodeVisitor` is `Parser\Printer\PatternPrinter`); the entries below use the 2.0 names. See [Names](UPGRADE-2.0.md#names).
- The aliases that kept the 1.x class names resolving are gone, with the file Composer loaded on every request for them. See [Names](UPGRADE-2.0.md#names).
- The public API is declared: everything else is `@internal` (the CLI and language server classes, the bridges' commands, the lint rules and diagnostics, the transpiler targets, the lexer, the grammar, the validator), as [the backward compatibility promise](docs/reference/backward-compatibility.md) states. See [Names](UPGRADE-2.0.md#names).
- The constructors of result objects (`RedosAnalysis`, `CaptureShape`, `EquivalenceResult`, …) are `@internal`, and each package requires its siblings at its own version (`self.version`). See [Packages](UPGRADE-2.0.md#packages).
- Enum cases are in PascalCase, and `TokenType`, `GroupType` and `QuantifierType` drop their `T_` and `T_GROUP_` prefixes (`TokenType::T_LITERAL` is `TokenType::Literal`); values are unchanged. See [Names](UPGRADE-2.0.md#names).
- The configuration takes the PHPRegex name: `PHPRegexSymfonyBundle` under `php_regex`, the PHPStan parameter `phpRegex`, Laravel's `PHPRegexServiceProvider` with `config/php-regex.php`; `config/regex-parser.php` is no longer read. See [Laravel](UPGRADE-2.0.md#laravel-configphp-regexphp-replaces-configregex-parserphp).
- One target, `PcreTarget`, replaces the PHP version id the lexer, parser, validator and `DelimitedPattern` took. See [One target](UPGRADE-2.0.md#one-target-pcretarget-replaces-the-php-version-id).
- `php_version` refuses a version below PHP 7.0 or past 9.99, and `pcre_version` a release below PCRE2 10.00; the Rector rules judge a target of PHP 10 as 9.99. See [php_version](UPGRADE-2.0.md#php_version-names-a-release-and-the-limits-are-checked-where-the-options-are-built).
- `php_version` is read whole, so `"8.2foo"`, `"8.2.100"` and `82` throw where a prefix was read, and `new ParserOptions()` checks its limits as `fromArray()` did. See [php_version](UPGRADE-2.0.md#php_version-names-a-release-and-the-limits-are-checked-where-the-options-are-built).
- The options of `RegexParser::create()` are the closed shape `OptionsArray`, and those of `Regex::create()` `RegexOptionsArray`, which adds `redos_ignored_patterns`; options read from a file go through `ParserOptions::fromArray()` or the new `Regex::fromOptions()`. See [php_version](UPGRADE-2.0.md#php_version-names-a-release-and-the-limits-are-checked-where-the-options-are-built).
- `redos_ignored_patterns` is an option of `Regex::create()` only: `RegexParser::create()`, which dropped it, refuses it, and `RedosAnalyzer` takes the patterns as `$ignoredPatterns`. See [redos_ignored_patterns](UPGRADE-2.0.md#redos_ignored_patterns-is-an-option-of-the-facade-not-of-the-parser).
- `PcreLimits`, `RedosOptions` and `SolverOptions` refuse a limit that means nothing (a cap below 1, a budget below 0) with `InvalidRegexOptionException`. See [php_version](UPGRADE-2.0.md#php_version-names-a-release-and-the-limits-are-checked-where-the-options-are-built).
- `Regex::tokenize()` is an instance method; it and `RegexParser::tokenize()` return a `list<Token>` read for the instance's target. See [tokenize()](UPGRADE-2.0.md#tokenize-returns-the-tokens-for-the-instances-target).
- One parameter name per concept, which named arguments make part of the API: `$regex` for a delimited pattern, `$ast`, `$subject`, `$parser`. See [One name per argument](UPGRADE-2.0.md#one-name-per-argument).
- `AnalysisReport` holds what each method of the facade returns alone: `$validation` (the `ValidationResult`, where it held `$isValid` and the messages), `$violations`, `$redos` and `$optimization`, with `$errors` for a part that could not finish on a valid pattern; `Regex::explain()` and `Regex::highlight()` give the explanation and the highlighted pattern, which the report no longer computes; `DelimitedPattern` drops `fromRaw()` and `toString()` for its constructor and `(string)`. See [One way to do each thing](UPGRADE-2.0.md#one-way-to-do-each-thing-on-the-facade).
- Error codes are the enum `PHPRegex\Parser\ErrorCode`, one per syntax or semantic error, where 1.x said `parser.error`, `lexer.error` or `regex.semantic`; exceptions take the code as second argument. See [Error codes](UPGRADE-2.0.md#error-codes-are-an-errorcode-enum).
- Error codes write a segment of several words in camelCase, as the lint identifiers do: `regex.backref.invalid_syntax` is `regex.backref.invalidSyntax`, `regex.control_char.invalid` is `regex.controlChar.invalid`. See [Error codes](UPGRADE-2.0.md#error-codes-are-an-errorcode-enum).
- The exceptions are read through their readonly properties: `getErrorCode()`, `getPosition()`, `getSnippet()` and `getHint()` are gone, and where the fault is reads `$offset` and `$caretSnippet`, as on `ValidationResult`. See [ValidationResult](UPGRADE-2.0.md#validationresulterror-is-the-message-alone).
- The `category` of a validation the running engine refuses is `pcre_runtime`, in snake_case as every other value of the JSON documents, where it was `pcre-runtime`.
- Enum values are in snake_case too: `DeterminizationAlgorithm::SubsetIndexed` is `subset_indexed` (`regex compare --determinizer`, `automata.determinization_algorithm` in the Symfony and Laravel configurations), where it was `subset-indexed`, and the transpiler's `Dialect::HtmlPattern` is `html_pattern`; both dashed names are still read. See [JSON output](UPGRADE-2.0.md#json-output).
- `LexerException` extends `ParserException`: one `catch (ParserException)` holds every pattern `parse()` refuses as malformed. See [A lexer error](UPGRADE-2.0.md#a-lexer-error-is-a-parserexception).
- An exception holds its snippet once, in `RegexException::$caretSnippet`: `getVisualSnippet()` is gone. See [The snippet](UPGRADE-2.0.md#the-snippet-of-an-exception-is-caretsnippet).
- `RegexException::$pattern` holds the pattern the snippet is drawn from: `getPattern()` and `VisualContextTrait` are gone, and `ComplexityException::getDiagnostic()` is the readonly `$diagnostic`. See [The snippet](UPGRADE-2.0.md#the-snippet-of-an-exception-is-caretsnippet).
- What the library throws says whose mistake it is: a caller's mistake implements `PHPRegex\Parser\Exception\ExceptionInterface` (new `LintException`, `CliException`), a bug of the library is a plain `\LogicException`. See [Exceptions](UPGRADE-2.0.md#exceptions-say-whose-mistake-it-is).
- `validate()` lets an exception that is not the library's through, where it turned it into an invalid-pattern result. See [Exceptions](UPGRADE-2.0.md#exceptions-say-whose-mistake-it-is).
- `RedosAnalyzer` reports a pattern as not analysed only when the library refuses it; any other error surfaces instead of an `Unknown` verdict. See [Exceptions](UPGRADE-2.0.md#exceptions-say-whose-mistake-it-is).
- A limit of the library is no longer an invalid pattern: the new `LimitException` sits beside `ParserException`, `validate()` gives the category `limit`, and the lint, the CLI and the editor say `not analyzed`. See [A limit of the library](UPGRADE-2.0.md#a-limit-of-the-library-is-no-invalid-pattern).
- `ValidationResult::$error` is the message alone, the caret snippet staying in `$caretSnippet`. See [ValidationResult](UPGRADE-2.0.md#validationresulterror-is-the-message-alone).
- `json_encode()` of a `ValidationResult` gives snake_case keys (`is_valid`, `complexity_score`, `caret_snippet`, `error_code`). See [JSON output](UPGRADE-2.0.md#json-output).
- The JSON documents name the engine that ran them `runtime`, keyed as a target is: `{php, pcre, jit, backtrack_limit, recursion_limit}` in `analyze`, `debug`, `redos` and the lint report, where `runtime.version` held the PCRE2 version with its date, and `{php, pcre}` in a ReDoS analysis. See [JSON output](UPGRADE-2.0.md#json-output).
- The `target` of the JSON documents and of the MCP tools' answers names where the PHP came from `php_source`, beside `pcre_source` and `locale_source`. See [JSON output](UPGRADE-2.0.md#json-output).
- Every offset counts from the first character of the pattern body, as PCRE2's do. See [Every offset](UPGRADE-2.0.md#every-offset-counts-from-the-pattern-body).
- Runtime validation (`runtime_pcre_validation`) reports PCRE's message without PHP's "Compilation failed: ", and `/(?R)/` is valid. See [runtime_pcre_validation](UPGRADE-2.0.md#runtime_pcre_validation-needs-the-running-engine-as-target).
- `CacheInterface` stores trees (`write(string $key, RegexNode $ast)`, `load()`), `getTimestamp()` and `CachePayloadDecoder` are gone, and the default cache is `ArrayCache`. See [The cache](UPGRADE-2.0.md#the-cache-stores-trees-in-memory-by-default).
- The parser's nesting limit is named for what it counts: `max_nesting_depth`, `ParserOptions::$maxNestingDepth`, `NestingLimitException` and the message `Nesting limit of 512 exceeded.`, where 1.x said `maxRecursionDepth`, `RecursionLimitException` and `Recursion limit`. See [A limit of the library is no invalid pattern](UPGRADE-2.0.md#a-limit-of-the-library-is-no-invalid-pattern).
- `RemovableCacheInterface` is `ClearableCacheInterface`, and its `clear()` takes no argument and empties the cache; `DfaCacheInterface::get()` and `set()` are `load()` and `write()`, as `CacheInterface` names them; `FilesystemCache::clear()` removes only the files it wrote. See [A cache is emptied whole](UPGRADE-2.0.md#a-cache-is-emptied-whole).
- `clearCaches()` replaces `clearValidatorCaches()` on `Regex` and `RegexParser`, and empties every process-wide cache of the library. See [clearCaches()](UPGRADE-2.0.md#clearcaches-replaces-clearvalidatorcaches).
- `getCache()` and `getCacheStats()` are `cache()` and `cacheStats()` on `Regex` and `RegexParser`, as `target()` and `parser()` are; the Rector set renames the calls. See [Names](UPGRADE-2.0.md#names).
- `FormatResult::$changed` is `isChanged()`, as on `OptimizationResult`; the JSON of `regex format` keeps its `changed` key. See [FormatResult](UPGRADE-2.0.md#formatresult-says-whether-the-pattern-changed-through-ischanged).
- `SequenceNode::$children` and `AlternationNode::$alternatives` are lists: the constructors renumber the array they are given. See [Sequences and alternations](UPGRADE-2.0.md#sequences-and-alternations-hold-lists).
- `CalloutNode::accept()` and `DefineNode::accept()` drop their native `mixed` return type; the `$phpVersionRange` of the PHPStan rules is typed `int|array|null`. See [accept()](UPGRADE-2.0.md#accept-has-no-native-return-type-on-any-node).
- `Regex::highlight()` refuses a format other than `console` and `html`, `text` included. See [Regex::highlight()](UPGRADE-2.0.md#regexhighlight-refuses-an-unknown-format).
- `Regex::highlight()` shows the pattern as it is written, delimiters and modifiers included, and an invalid pattern with its failing token marked, where it wrote the pattern back from its tree (`/a\.b/` was shown `a.b`) and threw on an invalid one; its HTML classes are `rx-*`, its console colours the structure alone, for a dark or a light theme, and `Regex::highlightStylesheet()` gives the stylesheet. `ConsoleHighlighter` and `HtmlHighlighter` are gone, and so is `AnalysisService::highlightBody()`: `highlight()` takes the delimited pattern. See [Regex::highlight() shows the pattern as it is written](UPGRADE-2.0.md#regexhighlight-shows-the-pattern-as-it-is-written).
- `RailroadSvgRenderer` is a `string` visitor; its layout and `Svg*` type aliases are internal. See [Names](UPGRADE-2.0.md#names).
- `Regex::optimize()` and `Optimizer::optimize()` take an `OptimizerOptions` or an array keyed in snake_case; an unknown key throws, `autoPossessify` is `possessive`, `allowAlternationFactorization` is `factorize`. See [Optimizer options](UPGRADE-2.0.md#optimizer-options-are-typed-and-keyed-in-snake_case).
- The array options of `optimize()` are the closed shape `OptimizerOptionsArray`, so PHPStan reports a misspelt key or a wrong value where the array is written. See [Optimizer options](UPGRADE-2.0.md#optimizer-options-are-typed-and-keyed-in-snake_case).
- `verify_with_automata` is on by default: a rewrite is offered only once the automata prove it writes the same `$matches`, which makes `optimize()` slower. See [Optimizer options](UPGRADE-2.0.md#optimizer-options-are-typed-and-keyed-in-snake_case).
- The optimizer's `word` option is gone, from `regex.json`, the Symfony and Laravel configurations and the PHPStan parameters too: a word class is never written `\w`, which follows the locale without `u`. `canonicalize_char_classes` keeps a class whose members would only move as it is written: `[a-zA-Z0-9_]` stays, `[cbaa]` becomes `[a-c]`. See [Optimizer options](UPGRADE-2.0.md#optimizer-options-are-typed-and-keyed-in-snake_case).
- `RedosRepair::$complexity` is gone: every repair is proven linear. See [RedosRepair](UPGRADE-2.0.md#redosrepair-has-no-complexity).
- `LiteralExtractionResult::$confidence` is the `LiteralConfidence` enum. See [LiteralExtractionResult](UPGRADE-2.0.md#literalextractionresultconfidence-is-an-enum).
- `RedosAnalysis` reads through its properties: `$confidence` (never null) replaces `confidenceLevel()`, `$culpritNode` replaces `getCulpritNode()`, `getPrimaryHotspot()` is `primaryHotspot()`. See [ValidationResult](UPGRADE-2.0.md#validationresulterror-is-the-message-alone).
- `PatternLinter` reads a tree through `analyze()`, which returns its findings (the `visit*()` methods are internal, and nothing gives the findings again: `getIssues()` is gone), takes the target and the rules to turn on or off, and throws `UnknownLintRuleException` for a rule it does not run; `Transpiler` takes the parser only. See [ValidationResult](UPGRADE-2.0.md#validationresulterror-is-the-message-alone).
- `RedosAnalyzer`, `LanguageSolver`, `Transpiler` and `AnalysisService` take a `RegexParser` instead of a `Regex`; `CharSet` is `PHPRegex\Parser\Analysis\ByteCharSet`. See [What reads patterns](UPGRADE-2.0.md#what-reads-patterns-takes-a-regexparser).
- `SampleGenerator` takes the parser first, then the repetition cap and the seed, and only its constructor sets the seed: `setSeed()` and `resetSeed()` are gone. See [What reads patterns](UPGRADE-2.0.md#what-reads-patterns-takes-a-regexparser).
- The automata solver has one entry point, `LanguageSolver`: `intersectionEmpty()` is `intersection()`, `prepare()` is `compile()`, and the other solver classes are gone or internal. See [LanguageSolver](UPGRADE-2.0.md#one-automata-entry-point-languagesolver).
- `Model\DfaState` reads its moves through `transitionFor()`, `rangeCount()` and `ranges()`; its public arrays are gone, and a large DFA holds less than half the memory. See [LanguageSolver](UPGRADE-2.0.md#one-automata-entry-point-languagesolver).
- `SolverOptions` does not take the search strategy, the solver's own choice: `SolverStrategy` and `SolverOptions::withStrategy()` are `@internal`. See [LanguageSolver](UPGRADE-2.0.md#one-automata-entry-point-languagesolver).
- `ConfirmationOptions` refuses an out-of-range value with `InvalidRegexOptionException`, where it clamped it. See [The ReDoS confirmation options](UPGRADE-2.0.md#the-redos-confirmation-options-refuse-a-value-they-clamped).
- The ReDoS confirmation always runs without JIT and reports so (`jit_setting` is `false`), with the limits of its options. See [No JIT switch](UPGRADE-2.0.md#the-redos-confirmation-has-no-jit-switch).
- `regex analyze` and `regex debug` refuse `--redos-no-jit`; `ReDoSConfirmOptions::$disableJit` and `jit_disable_requested` are gone. See [No JIT switch](UPGRADE-2.0.md#the-redos-confirmation-has-no-jit-switch).
- `LanguageServer\Server::run()` returns the exit code instead of ending the process; `bin/regex-lsp` exits with it.
- ReDoS analysis is off by default: `--redos` or `checks.redos.enabled` for the CLI, `rules.neon` for PHPStan, `redos.enabled` in the Symfony and Laravel configurations. See [The PHPStan extension](UPGRADE-2.0.md#the-phpstan-extension-reports-what-phpstan-does-not).
- A ReDoS threshold is `low`, `medium`, `high` or `critical` everywhere, read by `RedosSeverity::fromConfig()`; `safe`, `unknown` and any other word are refused. See [A ReDoS threshold](UPGRADE-2.0.md#a-redos-threshold-is-low-medium-high-or-critical-everywhere).
- `regex.json` is read strictly: an unknown key or rule id, a value of the wrong kind or a 1.x key is an error (exit code 2), only `enabled` switches a check on, and a list in `regex.json` replaces the one in `regex.dist.json`. See [regex.json](UPGRADE-2.0.md#regexjson-one-spelling-per-setting-and-nothing-unknown).
- The lint judges for the project's lowest PHP: `--php-version`, `phpVersion` in `regex.json`, `composer.json`, else the running PHP; PHP 7.2 and earlier (PCRE1) are refused, and the later PHP versions the constraint allows are checked too. See [The lowest PHP](UPGRADE-2.0.md#the-lint-command-judges-for-the-projects-lowest-php).
- `regex lint`, the language server and the bridges' `regex:lint` read more patterns, so a project clean on 1.x may report findings on unchanged code; `extraction.interop` narrows what is read. See [The lint reads more patterns](UPGRADE-2.0.md#the-lint-reads-more-patterns).
- A name in `extraction.interop` that is no preset is a configuration error naming the preset it most likely means, in the CLI, the bridges, PHPStan and the language server. See [The lint reads more patterns](UPGRADE-2.0.md#the-lint-reads-more-patterns).
- `@regex-ignore` and `@regex-ignore-next-line` markers, and baseline entries, that silence nothing are reported as `regex.ignore.unmatched`; `--no-report-unmatched-ignores` or `reportUnmatchedIgnores` turns it off. See [Markers that silence nothing](UPGRADE-2.0.md#markers-and-baseline-entries-that-silence-nothing).
- `@regex-ignore` and `@regex-ignore-next-line` are read only where they start a comment or a line of a doc comment: `// legacy, @regex-ignore` silences nothing. See [Markers that silence nothing](UPGRADE-2.0.md#markers-and-baseline-entries-that-silence-nothing).
- A short id after a marker, `// @regex-ignore quantifier.useless`, silences that issue only, where it silenced the whole line. See [Markers that silence nothing](UPGRADE-2.0.md#markers-and-baseline-entries-that-silence-nothing).
- `regex lint --baseline` reads a new format, `{"version": 1, "issues": [...]}`, matched on identifier, file and pattern hash; a 1.x baseline or a missing file is a usage error, and `--baseline <file>` takes its file after a space. See [regex lint --baseline](UPGRADE-2.0.md#regex-lint---baseline).
- The lint honours each rule's severity in every report: `critical` and `error` fail the run (`unicode.multibyteInClassWithoutU`, `unicode.quantifiedMultibyteWithoutU`, `unicode.propertyWithoutU`), `style`, `perf` and `info` are infos. See [Exit codes and streams](UPGRADE-2.0.md#the-lint-commands-exit-codes-and-streams).
- `regex.lint.unicode.shorthandWithoutU` is off by default: `--enable-rule=unicode.shorthandWithoutU` or `checks.lint.rules` turns it on.
- Lint identifiers are camelCase, as PHPStan wants: `unicode.shorthand_without_u` is `unicode.shorthandWithoutU`, and likewise `alternation.duplicateDisjunction`, `charclass.duplicateChars`, `charclass.suspiciousRange`, `charclass.suspiciousPipe`.
- Some lint messages are reworded (useless `m` and `s` flags, a lazy quantifier under `/U`, the redundant-class hint, the invalid delimiter): a PHPStan baseline holding lint issues is regenerated once.
- The lint command exits with 2 on a configuration or usage error and writes errors to stderr, or as the envelope `{"error": ..., "stage": ...}` under `--format=json`. See [Exit codes and streams](UPGRADE-2.0.md#the-lint-commands-exit-codes-and-streams).
- Every command writes a usage error (exit code 2) to stderr with its usage line, where only `lint` did; the JSON error envelope stays on stdout. See [Every command exits with 0, 1 or 2](UPGRADE-2.0.md#every-command-exits-with-0-1-or-2).
- Every CLI command exits with 0, 1 or 2 as the lint does, and refuses an option it does not know. See [Every command exits with 0, 1 or 2](UPGRADE-2.0.md#every-command-exits-with-0-1-or-2).
- `regex lint` refuses a path that does not exist (exit code 2). See [JSON output](UPGRADE-2.0.md#json-output).
- Laravel's `regex:lint` fails on a file whose validation rules it cannot read, reported as `regex.lint.source.unreadable`. See [Exit codes and streams](UPGRADE-2.0.md#the-lint-commands-exit-codes-and-streams).
- `--format` says `console` for the terminal on every command; `text`, `ascii` and `cli` are refused. See [--format](UPGRADE-2.0.md#--format-says-console-for-the-terminal).
- `regex transpile` and the Symfony and Laravel `regex:transpile` name the dialect `--dialect` (`-d`); `--target` is gone, the PHP target being `--php-version`. The console output names the dialect under its display name, `Dialect : JavaScript`, where it said `Target: JAVASCRIPT` (`Target (Javascript):` in Laravel). See [--dialect](UPGRADE-2.0.md#transpile-names-the-dialect---dialect).
- `regex explain`, `regex compare`, `regex transpile` and the Symfony and Laravel `regex:explain`, `regex:compare` and `regex:transpile` run one implementation and print the same lines, colours, exit codes and JSON: `lint`'s banner with the `Target` judged, numbered steps, and a `PASS`, `FAIL` or `WARN` verdict, a `WARN` exiting with 0; a command line the framework refuses itself, an unknown option or a missing argument, exits with 1 in Symfony and Laravel, with 2 in the CLI. The bridges judge the patterns for the project's target, the one `regex:lint` judges for. Without `--ansi` or `--no-ansi`, the CLI reads `NO_COLOR`, `FORCE_COLOR` and `TERM=dumb` as Symfony's console does, `FORCE_COLOR` from Symfony 7.2 on. `regex:explain` prints the explanation alone, without the optimization, ReDoS, lint and sample blocks (`regex analyze` prints the ReDoS verdict, `regex lint` the lint findings and the optimizations, `regex generate` samples), and loses `--highlight`; `regex explain` refuses a pattern PHP refuses with exit code 1, where it explained it. `regex compare` and Symfony's `regex:compare` take `--format=json`, the document Laravel's printed, its `target` now `lint`'s target with `pattern1_range` and `pattern2_range` beside it. See [one output](UPGRADE-2.0.md#explain-compare-and-transpile-one-output-in-the-cli-and-both-bridges).
- The JSON, Checkstyle and JUnit reports carry each pattern as written, escaping only invalid UTF-8 and what XML cannot hold; the console and GitHub reports escape the characters that hide or move text. See [JSON output](UPGRADE-2.0.md#json-output).
- `lint --format=github` writes the pattern's column in the file as `col=`, and escapes `%`, `:` and `,` as GitHub requires; the Checkstyle `column` is that column. See [GitHub and Checkstyle](UPGRADE-2.0.md#github-and-checkstyle-reports-point-at-the-pattern).
- The Checkstyle `source` is the issue identifier alone, without the `regex-parser.` prefix. See [GitHub and Checkstyle](UPGRADE-2.0.md#github-and-checkstyle-reports-point-at-the-pattern).
- The PHPStan extension reports by default only `regex.invalidForTarget`; lint rules and ReDoS are opt-in through `rules.neon`, and ReDoS findings share the identifiers the lint gives them, `regex.lint.redos` and `regex.lint.redos.search`. See [The PHPStan extension](UPGRADE-2.0.md#the-phpstan-extension-reports-what-phpstan-does-not).
- The PHPStan ReDoS threshold is `high` by default, where it was `critical`. See [The PHPStan ReDoS threshold](UPGRADE-2.0.md#the-phpstan-redos-threshold-is-high-by-default).
- The PHPStan ReDoS message is `Exponential backtracking (ReDoS): <pattern>` (or `Polynomial`, `Potential`), stable for 2.x; baselines holding one are regenerated once. See [ReDoS verdicts](UPGRADE-2.0.md#redos-verdicts-are-proven-and-the-phpstan-redos-message-changed).
- The PHPStan messages show the pattern as the console does, cut after 50 characters on a character boundary; a baseline holding such a pattern is regenerated once. See [ReDoS verdicts](UPGRADE-2.0.md#redos-verdicts-are-proven-and-the-phpstan-redos-message-changed).
- Symfony bundle: `runtime_pcre_validation` defaults to `false`, `exclude_paths` is `exclude`, `analysis.ignore_patterns` is merged into `redos.ignored_patterns`, `analysis.redos_threshold` is gone, and `php_version` / `pcre_version` set the target of `regex:lint`. See [Symfony](UPGRADE-2.0.md#symfony-the-bundle-configuration-in-20).
- Laravel: `config/php-regex.php` takes the same names, `runtime_pcre_validation` defaults to `false`, and `php_version` / `pcre_version` set the target of `regex:lint`. See [Laravel](UPGRADE-2.0.md#laravel-configphp-regexphp-replaces-configregex-parserphp).
- Symfony's `regex:compare` no longer answers to `debug:compare`. See [Symfony](UPGRADE-2.0.md#symfony-debugcompare-is-gone).
- Symfony's `regex:routes` no longer takes `--check-conflicts`, which changed nothing. See [Symfony](UPGRADE-2.0.md#symfony-regexroutes---check-conflicts-is-gone).
- The language server judges for the workspace's target (`initializationOptions`, `regex.json`, `composer.json`, the running PHP). See [The language server](UPGRADE-2.0.md#the-language-server-judges-for-the-workspaces-target).
- `Regex::optimize()` and `Optimizer::optimize()` take `?OptimizerOptions $options = null`; the array form is gone: read a configuration array once with `OptimizerOptions::fromArray()`. See [Optimizer options](UPGRADE-2.0.md#optimizer-options-are-typed-and-keyed-in-snake_case).
- `explain()` takes `string|ExplainFormat` (`Text`, `Html`) and `highlight()` `string|HighlightFormat` (`Console`, `Html`), so a format the method does not write cannot be named; `'text'`, `'html'` and `'console'` stay accepted.

### Security

- The default cache wrote parsed trees as PHP files under the shared temp directory and `include`d them, so another local user could run code or change a verdict. Nothing is written to disk by default (the latest 1024 trees stay in memory); `FilesystemCache` runs only on a directory you name, stores data read back with a class allowlist, writes `0700`/`0600`, and ignores a directory another user owns or can write to.
- The JIT of PCRE2 10.47 to 10.49 writes out of bounds on a possessive capturing group that a call inside it returns, `/(a(?R(1)))*+b/` (advisory GHSA-xp6h-2mfg-88g9, fixed in 10.50). The ReDoS confirmation and `regex redos`, the only runs of the library under the JIT, run a pattern holding a call that returns groups without it on those releases, and `regex lint` reports the shapes that crash as an error, `regex.lint.compat.jitCrash`, when the target runs one of them.
- The JIT of PCRE2 10.48 and 10.49 may write past its memory on a back reference repeated possessively with a count range, `/(a+)\1{2,}+b/` (advisory GHSA-q9x7-hgmq-fm6m, fixed in 10.50): `preg_match('/(*NO_START_OPT)(?i)(a+)\1{2,}+\x00a/u', "aaa\0a", $m)` returns `false` where the pattern matches, and some shapes bring PHP down. `regex lint` reports such a repeat as a warning, `regex.lint.compat.jitBackrefRange`, when the target runs one of those releases, and the ReDoS confirmation and `regex redos` run a pattern it reports without the JIT there.
- `regex.phar` is built by a GitHub Actions workflow from the release tag and carries a build provenance attestation: `gh attestation verify regex.phar --repo php-regex/php-regex` checks it.

### Added

#### Parser and toolkit
- `QuantifierNode::$bounds` holds the least and the most repetitions of a quantifier, read once when the node is built (null only for a node built by hand around a token that is no quantifier).
- `new SampleGenerator(?RegexParser $parser = null, int $maxRepetition = 3, ?int $seed = null)` takes the parser `generate(string $regex)` reads with, first as every service takes it, and the seed, and each sample drawn on a seeded instance starts again from the seed. `new TestCaseGenerator(?RegexParser $parser = null)` draws with that parser the samples its heuristics miss.
- `new Optimizer()` and `new Transpiler()` without a parser read with `RegexParser::create()`.
- `new CompatibilityChecker($parser)` and `RangeDiff::between($from, $to, $parser)` judge every target with that parser's locale, nesting depth and limits.
- `Regex::patternsIn(string $source)` lists the regex patterns a PHP source hands to the functions the library reads, delimiters and modifiers included, in the order they are written; a snippet may omit its opening tag. `SourcePatterns::read()` is the same reading in `regex-linter` alone.

- `RegexParser`, the class that reads and judges a pattern (`parse()`, `parseTolerant()`, `validate()`, `tokenize()`, the cache, the target); `Regex::parser()` gives the facade's one, `Regex::parseTolerant()` replaces the `$tolerant` flag.
- `pcre_version`, `locale` and `php_version: "runtime"` (also `--pcre-version`, `--locale`, `--php-version=runtime`); `PcreTarget`, `Regex::target()`, `withTarget()`, `PcreTarget::bundledWith()`, `judgedWith()` and `phpVersionBoundaries()`.
- `PcreFeature` and `PcreTarget::supports()`: each behaviour PCRE2 changed, with the release it arrived in, as [the PCRE page](docs/concepts/pcre.md#what-changed-in-which-release) lists them.
- PCRE2 10.45 and 10.47 syntax for a target that has it: substring scan assertions `(*scan_substring:(1)abc)`, Perl extended classes `(?[ \p{L} - [aeiou] ])`, and calls that return groups `(?1(2,<name>))`.
- Alphabetic assertions (`(*pla:...)`, `(*atomic:...)`, …) and script runs (`(*sr:...)`, `ScriptRunNode::$atomic`) parse into the tree; `(?x)`, `(?x:...)` and `(?-x)` drive extended mode.
- `RangeDiff::between()` answers whether a pattern changes between two PHP versions; `CompatibilityChecker` and `Regex::compatibility()` give its verdict per PHP version and PCRE2 release.
- `PatternCompatibility::validSince()` gives the PCRE2 release a pattern needs on a PHP version: the oldest from which every later one accepts it, on PHP 8.4 `/(*pla:a)b/` from 10.33 and `/\p{ ^L }/u` from 10.45, which PHP 7.4 takes from 10.32, and `null` when the newest refuses it.
- `PatternInfoAnalyzer` and `Regex::info()`: capture count, group names, newline conventions, match limits and length bounds, as PCRE2 computes them.
- `CaptureShapeAnalyzer` and `Regex::captureShape()`: per group, whether it is set and whether PHP may write it unset where a call returns it, its length bounds and values, and facts such as `digitsOnly`, `decimalInt`, `lowercase`; `matchShape()` and `matchAllShape()` write PHPStan types. See [Capture Shapes](docs/reference/capture-shapes.md).
- `JsonDumper` exports a tree for `json_encode()`, described by `ast.schema.json`.
- `NodeInterface::getChildren()`, `NodeFinder` and `AbstractTraversingVisitor`; the visitor bases default their `TReturn` to `null`.
- `RegexNode::isUnicode()`, `ValidationResult::render()` and `jsonSerialize()`, `LintSeverity::level()` and `failsRun()`, and named PHPStan type aliases for the arrays the library returns.
- `PatternPrinter::asWritten()`, `normalized()` and `pretty()`; a parsed pattern prints back byte for byte, spelling and `/x` layout included.
- `regex format`, `Regex::format()`, `regex format --compact` and `Regex::compact()`.
- `validate()` fills `hint` for the common mistakes, and a "Did you mean" for a near group or property name.
- The attribute `PHPRegex\Parser\Attribute\RegexPattern` marks a parameter that receives a pattern.
- Deprecations are raised as Symfony's `trigger_deprecation()` does; nothing is deprecated in 2.0.0.

#### Lint and CLI
- `Regex::lint()` runs the lint rules for the facade's target, and nothing else: no validation, ReDoS, optimization, ignores or baseline; an invalid pattern throws what `parse()` throws. `new PatternLinter($target, $rules)` takes the target first, and the rules map after it.

- Lint rules for the regex defects SonarPHP reports, mapped in [SonarPHP Regex Rules](docs/reference/sonar.md): on by default at `warning`, `regex.lint.quantifier.emptyRepeat`, `regex.lint.anchor.alternationPrecedence`, `regex.lint.quantifier.possessiveImpossible`, `regex.lint.anchor.impossible.boundary`, `regex.lint.lookaround.impossible` and `regex.lint.group.empty`; off by default, `regex.lint.charclass.single` (style), `regex.lint.literal.multipleSpaces` (style) and `regex.lint.quantifier.lazyToClass` (perf).
- More lint rules, on by default: `regex.lint.alternation.unreachable`, `regex.lint.compat.meaningChanges`, `regex.lint.group.alwaysEmptyCapture`, `regex.lint.literal.invisible`, `regex.lint.literal.unescapedDot`, `regex.lint.flag.useless.D`, `regex.lint.flag.useless.x`, `regex.lint.quantifier.lazyEnd`, `regex.lint.quantifier.literalBraces`, `regex.lint.quantifier.assertion`, `regex.lint.unicode.multibyteInClassWithoutU` and `regex.lint.unicode.quantifiedMultibyteWithoutU` (errors), `regex.lint.unicode.propertyWithoutU` and `regex.lint.unicode.bracedHexWithoutU` (errors), and checks for a backreference read as octal in a class, quantifier characters in a class, `(.|\n)` and a quantified capturing group.
- Checks of the call around a pattern, on by default: `regex.lint.quote.missingDelimiter` (a `preg_quote()` that leaves the delimiter), `regex.lint.replacement.undefinedGroup` (a replacement that refers to a group the pattern does not have) and `regex.lint.test.alwaysTrue` (a `preg_match()` test no subject fails). `PatternUse` has a case `Test`, a `preg_match()` whose answer alone is read.
- More lint rules, off by default: `regex.lint.anchor.dollarNewline`, `regex.lint.quantifier.uselessLazy`, `regex.lint.lookaround.edgeQuantifier`, `regex.lint.lookaround.redundant`, `regex.lint.alternation.redundant`.
- `regex.lint.complexity` on demand (`checks.complexity`), and the ReDoS verdict as `regex.lint.redos` and `regex.lint.redos.search`.
- `checks` in `regex.json` (`checks.lint.rules`, `checks.redos`, `checks.optimizations`, `checks.validation`), each check an object switched by its `enabled` key, `--lint`, `--no-lint`, `--enable-rule`, `--disable-rule`, `--redos`; a rule id is taken short or in full, and a misspelt one or a mistyped command is told the nearest name.
- Every lint finding links to the page of its rule in [the rule reference](docs/reference/rules.md): `docs_url` in JSON, `Read more:` in GitHub and Checkstyle, `codeDescription` in the editor, the PHPStan tip.
- `@regex-target php>=8.4` and `@regex-target-next-line` narrow the versions a pattern is judged for; `PHP_VERSION_ID` and `version_compare()` guards do the same.
- `@regex-ignore` takes the identifiers it silences, comma-separated.
- `--pattern-function` and `extraction.functions` declare project helpers that carry a pattern; `--interop` and `--no-interop` choose the presets.
- `regex --cache-dir <dir>` keeps the running PCRE2's answers about Unicode classes between runs.
- The JSON outputs name the target's locale and the PHP that ran the analysis, and the JSON of every command is written down in [the JSON output reference](docs/reference/json-output.md), frozen for 2.x.
- `regex lint` names the file it is held on once its workers have reported nothing for 10 seconds, the time spent starting them aside, and writes a progress line every 30 seconds without a terminal.
- `regex lint --format=sarif` writes a SARIF 2.1.0 report, which GitHub code scanning reads, and `--format=gitlab` a GitLab Code Quality report. See [Code scanning](docs/guides/cli.md#code-scanning) and [GitLab CI](docs/guides/cli.md#gitlab-ci).
- A GitHub Action, `uses: php-regex/php-regex@v2.0.0`, runs `regex lint --format=github` from the PHAR of a release, checked against its checksum; a release signed with the project's key carries `regex.phar.asc`, so `phive install php-regex/php-regex` installs it.
- `PHPRegex\Linter\Extraction\ExtractorInterface` is public: an application reads its own calls with it (the Symfony `extractor_service` setting), returning a list of `PatternOccurrence::found()`; the `@regex-ignore` markers of the files it reads apply to its patterns.

#### Analysis

- `RedosAnalyzer` proves the complexity class of one match attempt, with an attack string and `$upperBoundDegree`; `RedosAnalysis::headline()` is the one verdict every surface prints. See the [ReDoS guide](docs/guides/redos.md).
- The confirmed ReDoS mode replays an exponential attack on the running PCRE2 without the JIT; `Confirmation::wasSkipped()` tells a run that could not set the engine limits.
- `RedosAnalysis::$searchCost` prices the retries of an unanchored search, as for `/\s+$/` on a long run of spaces. A search the model does not read exactly, through a lookaround, an atomic body or a bounded repeat it reads as unbounded, and that no replay confirms, goes unread: `abstractions` lists `unanchored search not read exactly` and `RedosAnalysis::isProvenSafe()` is false, where `/(?! +)[^x]/`, quadratic, was proven safe. So does a search past the sets of attempts the model reads. The run of the witness may be a word a loop gives past its first eight: `/a|b|c|d|e|f|g|h|[a-p]+q/`, quadratic on a run of `i`, was proven safe. It may be the word an attempt reads from where it starts into a loop: `/a0[^x]++./`, quadratic on a run of `a0`, was proven safe. It may alternate the classes a step of a loop reads: `/aa|bb|[ab]+c/`, quadratic on a run of `ab`, was proven safe. It may go round several cycles of a loop in turn, or lie past every word tried: `/aa|bcbc|(?:a|bc)+d/`, quadratic on a run of `abc`, was proven safe. The search of every match goes unread where an attempt went round a repeat above 64 and no witness is found: `/a(?:a+\d|a{1,100})?/`, quadratic through `preg_match_all()`, was proven safe. So does the search of a lazy `Strings::matchAll()` with no witness behind a lookaround: `/(?=a)a(?:a+\d)?/A` was proven safe for that loop.
- `RedosAnalysis::$everyMatchSearchCost` prices the search of `preg_match_all()`, `preg_replace()`, `preg_split()` and the other functions that look for every match: after an empty match PHP tries the same offset again, so `/(?:a+\d)?/` costs them n² on a run of `a`, whatever `pcre.jit`, while `preg_match()` stops at once. The linter, PHPStan and the language server report it as `regex.lint.redos.search` (in PHPStan, `Quadratic search (ReDoS): %s`) at those calls, and at the composer/pcre, nette/utils, spatie/regex, Laravel `Str` and `RegexIterator` forms of them, when no literal limit bounds them. Severity `medium`: hidden at the default `high` threshold, shown from `--redos-threshold=medium` (PHPStan `threshold: medium`), where a baseline gains these entries.
- A lazy `Strings::matchAll()` of nette/utils, which looks for every match through `preg_match()` itself and makes no retry after an empty match, gets the cost of that loop: `/(?:a+\d)?/`, whose attempt reads to the end of the run before each empty match, is reported there (1.2, 3.7 and 13 ms on 2,000, 4,000 and 8,000 `a`), `/(?:a+\d)??/` at the `preg_match_all()` call alone.
- A pattern several calls read through a variable or a constant gets that cost for each of them that looks for every match, one finding per function, where `$p` read by `preg_match()` before `preg_match_all()` got none. So does each item of a list of patterns a variable holds, `$l = ['/a/', '/b/']; preg_replace($l, '', $s);`.
- `RedosAnalysis::$everyMatchSearchCost` also prices short matches: when the attempt that finds each one first reads to the end of the run, as in `/a(?:a+\d)?/`, `/a*b|a/` and `/a\K(?:a+\d)?/`, each call of the loop pays the run again, 63 ms through `preg_match_all()` on 16,000 `a` where `preg_match()` takes 0.01 ms. `RedosSearchCost::$cause` tells it apart, and the message of `regex.lint.redos.search` then starts with `Quadratic search over short matches`. A short match reads up to 64 run words, the last success the attempt meets (`/a{5}(?:a+\d)?/`, `/a(?:a+\d|a{20})?/`), and the first call may fail where the subject starts (`/\Ba(?:a+\d)?/`). A bounded repeat above 16 ends a short match at its bound (`/a(?:a+\d|a{1,20})?/`). Confirmed mode follows the loop from the subject's start before it confirms a witness the model does not read exactly, and pins two of the calls it makes: `/(?<!a)a+|a*b|a/`, whose first call matches the whole run, is not reported, and a short match behind a lookaround or an atomic body is reported once so replayed (`/(?<=a)a(?:a+\d)?/`, `/(?<=a)aaa(?:a+\d)?/` and `/a(?>a+\d|a{1,20})?/`, where `/(?<=a{5})a(?:a+\d)?|a+/`, whose first call reads the whole run, is not), and so is the retry after an empty match behind a lookaround (`/(?<=a)(?:a+\d)?/`). Such a witness that no replay confirms leaves the search of every match unread, and the pattern is no longer proven safe, as those three are not in theoretical mode: `isProvenSafe()` is false and `abstractions` lists `search of every match not read exactly`, the verdict of one attempt unchanged. So is a search of every match whose attempt went through an atomic body kept with every way through it, where no witness is found: `/a++(?>[^b]++\w)?/`, whose every match is one `a` found once the rest of a run of `ac` is read (32 ms through `preg_match_all()` on 8,000 `ac`), was proven safe.
- `RedosAnalysis::isSearchRead()` and `isEveryMatchSearchRead()` say whether the analysis read the search of `preg_match()`, and what the functions that look for every match add to it: a `null` cost says that no quadratic input was found only where the method is true, and `isProvenSafe()` is both with no quadratic search. Where `$searchCost` holds a witness the analysis stops there: `$everyMatchSearchCost` is `null` and `isEveryMatchSearchRead()` true.
- `RedosRepairer` rewrites a vulnerable pattern into one proven linear, saying whether the automata prove it matches the same.
- `RedosOptions` says how a pattern is analysed, in one object: the mode, the threshold a verdict is replayed from, the limits of the replay and the budget of the proof. `RedosAnalyzer::analyze()`, `Regex::redos()` and `Regex::analyze()` take it as their second argument, where they took a threshold, a mode and the confirmation options one by one. See [The ReDoS options](UPGRADE-2.0.md#the-redos-options-are-one-object).
- `TranspileResult::$dialect` is the `Dialect` the pattern was written for, where `$target` held its name; `Dialect::label()` is the name a console shows it under (`JavaScript`, `HTML pattern attribute`, `Python`, `Go`, `Rust`).
- A ReDoS ignore entry written with modifiers, `/(a+)+b/i`, skips that pattern only: the same body under the same modifiers, in any order and between any delimiters. A body, a fragment or a delimited entry without modifiers still skips its body under any modifiers, in the lint of the bridges as in `RedosAnalyzer`, where the lint compared a delimited entry byte for byte.
- `LanguageSolver` reads lookarounds, word boundaries, anchors anywhere, the `m` flag and the `x`, `U`, `n`, `J`, `S`, `X` flags; its character sets come from the running PCRE2.
- `LanguageSolver::matchEquivalent()`, `language()` and `acceptsPrefix()`. See [the solver reference](docs/reference/logic-solver.md).
- `ComplexityException::isLimitReached()`, `$phase` and `$limit` tell a budget that ran out from a pattern outside what the automata read.
- `RedosWitness::$call` (`WitnessCall::WithMatches` or `WithoutMatches`, `call` in JSON) names the call of `preg_match()` a witness gives up in, and `ConfirmationRunner` replays the witness by it, injected or not.
- A result says what it was computed for: `RedosAnalysis::$target` and the `$target` of the solver's four results are the `PcreTarget` judged, the PHP version, the PCRE2 release and the locale, beside `$pcreVersion`, the engine that ran. `PcreTarget::toArray()` writes it as `{php, pcre, locale}`, and the JSON of a ReDoS analysis carries it as `target`.
- `json_encode()` of a solver result writes it under the keys `regex compare --format=json` writes it under: `{equivalent, counterexample, left_only_example, right_only_example, target}`, `{subset, counterexample, target}`, `{disjoint, example, target}`, and `{equivalent, counterexample, target}` for a `MatchEquivalenceResult`. `json_encode()` of a `PcreTarget` gives its `toArray()`.
- `TrivialMatchClassifier` (with `matchedLiteral()`) and `RequiredLiteralAnalyzer` find the `preg_*` calls a string function can do or prefilter. See [Prefilters](docs/reference/prefilters.md).
- `Optimizer\Optimizer`, the optimization `Regex::optimize()` runs, on any `RegexParser`; `OptimizationResult::$changes` names each kind of rewrite made, `$kinds` the `RewriteKind` of each, and `$proven` whether the automata checked the rewrite.
- The optimizer's `simplify` option, on by default, takes out what says nothing: `[\s\t]` becomes `\s`, `/^\d+$/i` becomes `/^\d+$/`, `\%` becomes `%`, `\d\d*` becomes `\d+`, `a(?:\d+)b` becomes `a\d+b` and `(?:\+|-)` becomes `[+-]`. `regex.json`, the PHPStan parameters and the Symfony and Laravel configurations have it too.
- `SampleGenerator::generate()` returns a sample the running engine matches: PCRE2's interpreter, never its JIT, and the package's README lists where `preg_match()`, which runs the JIT by default, answers otherwise.
- `SampleGenerator::generate()` and `Regex::generate()` take `$minLength` and `$maxLength`, counted in characters under `u` and in bytes otherwise; `generateDistinct()` gives samples no two alike, `generateNearMiss()` a string the pattern refuses, one edit away from a string it matches, and `generateNearMisses()` as many of those as asked for, no two alike. A list that stalls draws wider, any member of a class, a letter either case under `i`, each branch of an alternation, and a near miss starts with the word a negative lookahead forbids, then with a character the pattern's classes leave out. A search is bounded by the bytes its draws held, with no clock, so that a seed gives the same answer on every machine. A near miss is one or an exception: a pattern with none throws with the code `regex.generate.noNearMiss`, fewer strings found than asked for with `regex.generate.tooFew`, a negative count with `regex.generate.invalidCount` and a length that cannot be with `regex.generate.invalidLength`. `regex generate` prints them (`--count`, `--seed`, `--min-length`, `--max-length`, `--near-miss`, `--json`), and `PHPRegex\Generator\Faker\SampleProvider` gives them to `fakerphp/faker` as `regexSample()` and `regexNearMiss()`.
- The transpiler's `html_pattern` dialect (`regex transpile --dialect=html`), the value of an HTML `pattern` attribute.
- The transpiler's `go` and `rust` dialects (`regex transpile --dialect=go`, `--dialect=rust`), for Go's `regexp` package and Rust's `regex` crate: a raw string with the flags written before the pattern, and a `regexp.MustCompile()` or `Regex::new()` call. What an engine that matches in linear time cannot say (a backreference, a lookaround, a recursion, a commitment that decides the match) is refused; `$` without `m` or `D`, `\Z` and `^` under `m`, which read a newline that ends the subject otherwise there, are written with a warning. Both are run against their engines by the transpiler oracle.
- `TranspileOptions::$rustRegexVersion` (`regex transpile --rust-regex-version=1.13.2`) names the oldest release of Rust's `regex` crate the pattern runs on, from 1.9 on, as `$pythonVersion` names Python's; left out, it is 1.9. Before 1.13.2 the crate reads an item every alternative starts with once for all of them, which may change the match found: such an item is written another way that matches the same (`/ab*b|ab*c/` is `a(?:b+)?b|ab*c`), with a note; before 1.13.1 a note tells of a match the crate may start too late. From 1.10 the start and the end of a word (`[[:<:]]`, `[[:>:]]`) are written, from 1.11 the scripts Unicode 16 added. For Go, what some Go from 1.21 on does not compile is refused (the scripts Unicode 16 and 17 added, a script whose name holds an underscore, `SignWriting`), and `\p{C}` and `\p{Cn}` are written by the categories they leave out.

#### Integrations

- `php-regex/regex-psalm`: types `$matches` of `preg_match()`, `preg_match_all()`, `preg_replace_callback()` and `preg_split()` from the pattern, narrows the subject, and reports invalid patterns and, under `<redos>true</redos>`, the ReDoS findings of the PHPStan extension (`RegexRedos`, `RegexRedosSearch`), in the `preg_*` calls and in the static methods of the wrapper libraries `regex lint` reads (composer/pcre, nette/utils, spatie/regex, Laravel's `Str`, the assertion libraries).
- `php-regex/regex-rector`: `RegexSetList::STRING_FUNCTIONS` turns `preg_*` calls into `str_contains()`, `str_replace()` or `explode()` once the automata prove it; `RegexSetList::PCRE_UPGRADE` readies patterns for an older PHP; `RegexSetList::UPGRADE_2_0` moves 1.3 code to the 2.0 names.
- `php-regex/regex-phpunit`: `assertPatternMatches()`, `assertPatternDoesNotMatch()`, `assertPatternCompiles()`, `assertPatternIsLinear()` and `assertPatternIsLinearForEveryMatch()`. The last two fail with `could not analyze:` on a search the analysis did not read, where `assertPatternIsLinear()` passed `/(?! +)[^x]/`, quadratic on a run of spaces; the second also fails on a witness of a quadratic search of `preg_match_all()`, `preg_replace()` and `preg_split()` alone, as `/(?:a+\d)?/` holds, and on such a search the analysis did not read.
- PHPStan: `phpRegex.phpVersion`, `phpRegex.pcreVersion`, `phpRegex.locale`, `phpRegex.extraction.interop`; `RegexPatternArgumentRule` for `#[RegexPattern]` and `#[Language('RegExp')]` parameters; `regex.replacement.undefinedGroup`, always reported; `regex.trivialMatch`; the presets' static methods judged like `preg_*()`.
- Symfony: the `ValidRegex` constraint and its English catalogue; registration by Symfony Flex on `composer require`, the bundle being `PHPRegexSymfonyBundle`; `regex:explain`; `php_regex.extraction`, `locale`, `redos.enabled`, `complexity` and `report_unmatched_ignores`; `optimizations` nested as `checks.optimizations` of `regex.json`.
- Laravel: the bridge, with its `Regex` facade and the `regex:lint`, `regex:routes`, `regex:explain`, `regex:compare` and `regex:transpile` commands; the `ValidRegex` rule; `php-regex.extraction`, `vendor_paths`, `locale`, `complexity` and `report_unmatched_ignores`; `optimizations` nested as `checks.optimizations` of `regex.json`; Laravel 13.
- A language server, `bin/regex-lsp` (also `regex lsp`), with diagnostics, hover, completion and quick fixes, and the ReDoS verdict when `initializationOptions.redos` or `checks.redos.enabled` asks for it.

### Changed

- PHP 8.1 is supported by every package; the Symfony bundle runs on Symfony 6.4, 7.4 and 8, the Laravel bridge on Laravel 10.37 to 13.
- ReDoS severities follow the proven class: exponential is `critical`, polynomial of degree 3 or more `high`, of degree 2 `medium`, linear `safe`; a pattern proven linear carries none of the heuristics' findings. `RedosAnalyzer::ANALYSIS_VERSION` is `'1'`.
- The optimizer keeps a rewrite only when it writes the same `$matches`, checked by `LanguageSolver::matchEquivalent()`; a rewrite that adds a possessive quantifier or an atomic group is always proven. A rewrite of a pattern under `x` keeps its layout and comments.
- A rewrite the optimizer's check refuses whole still loses the `s`, the `m` or the `i` nothing in the pattern reads: `/a+(?:b)?+a/m` becomes `/a+(?:b)?+a/`, and `/(\[(?:[^\]\[]+|(?R))*+\])/m` loses its `m`.
- `regex.lint.group.redundant` and `regex.lint.group.empty` report a group again, and the `Modernizer` takes it out, where PCRE2 does not read its brackets to make a repeat possessive, as `(?:\\)` in `/(?:\\)?define [a-z]++ (?:,x)*+ /`, for a target from PCRE2 10.41 on, and `(?:)` in `/a+x(?>(?:)|b)a/`, or beside a repeat that runs lazy, which PCRE2 leaves as written, as `(?:b)` in `/a+?(?:b)?+a/` (not under `U`); all three keep `(?:b)` in `/(?:(?>(?:b)?)a+){2}/`, which the `a+` of the round before is read against.
- The transpiler warns of a repeat PCRE2 makes possessive where JavaScript and Python run it as written: `/a+(?:b)?+a/`, which finds nothing in `aa`, is written `a+(?:b)?a` for JavaScript, which finds it; `/a+(?:b)?+c/`, where nothing after `a+` may start with an `a`, gets no warning. `php-regex/regex-transpiler` requires `php-regex/regex-automata`.
- A counted group is read as PCRE2 compiles it, once per round, the repeat that ends one round standing before the group that opens the next: `/(?:(?:b)?+a+){2}/` finds nothing in `aa`, and the optimizer no longer writes it `/(?:b?+a+){2}/`, which finds it, nor does `LanguageSolver::equivalent()` call `/(?:(?>(?:b)?)a+){2}/` and `/(?:(?>b?)a+){2}/` equivalent.
- `matchEquivalent()` runs lookarounds, `\b`, `\B`, `^` and `$` under `m`, atomic groups and possessive quantifiers: `/(?!a)b/` and `/b/` are proven to write the same `$matches`, `/\bfoo/` and `/foo/` are told apart on `0foo`, and `/a++a/` and `/a+a/` on `aa`. Under `possessive`, the optimizer turns `/(?=x)xa+b/` into `/(?=x)xa++b/`, `/(?<=a)[0-9]+x/` into `/(?<=a)\d++x/` and a repetition right before a lookaround that cannot hold once it gave back, `/a+(?=b)/`, into `/a++(?=b)/`, and leaves `/a+(?!b)/` greedy. A repetition that ends a non-atomic lookahead is proven too, past which the engine reads from where the lookahead stands: `/(*napla:xa+)x/` becomes `/(*napla:xa++)x/`, unless the pattern holds a reference, a condition on a group or a scan substring. A possessive quantifier the check refuses beside another rewrite of the pattern is offered again over what ships without it: `/(?=(x))x(?:a|b)+c/` becomes `/(?=(x))x[ab]++c/`. A group repeated from zero that the check refuses possessive, after a repeated character that could give back, is left greedy, and no longer takes the other possessive quantifiers of its pattern with it: `/[bc]*(?:aa)*c\d+x/` becomes `/[bc]*(?:aa)*c\d++x/`. For a PCRE2 before 10.41, whose JIT may misread what they become, `/(?=x)xa+b/`, `/(?<=a)[0-9]+x/`, `/(?=(x))x(?:a|b)+c/` and `/[bc]*(?:aa)*c\d+x/` stay as written.
- `max_lookbehind_length` limits only variable-length lookbehinds, as PCRE2's `max_varlookbehind` does.
- `Regex::generate()` throws `SampleGenerationException` when no sample matches, or when the running PHP does not compile the pattern. See [generate()](UPGRADE-2.0.md#generate-throws-when-it-finds-no-matching-sample).
- `TestCaseGenerator` puts one near miss, a matching case with one edit the engine refuses, first among the non-matching cases, ahead of the ones it gave before, and `generate()` draws the samples that follow of one pattern about three times faster, nine times on a seeded generator.
- A character type, POSIX class or property can no longer end a class range (`[\w-_]` is refused, as PCRE refuses it).
- Reading and judging a pattern is faster: `validate()` of a new pattern takes about 60 µs where it took about 110 µs, `parse()` about 43 µs where it took 84 (about 24,000 patterns from open-source projects, PHP 8.4, PCRE2 10.49).
- The lint reads each pattern once, shares its automata between rules, skips a rule whose every identifier is off, and caps its workers by the CPU quota and memory limit of a container.
- The lint shares its work between workers as each finishes, shows the progress on stderr in three steps, and defaults to the logical CPUs the process may use.
- The language server analyses only the patterns a change touched.
- The language server reads a class constant or an enum case of another file, `preg_match(Patterns::EMAIL, $s)`, as the lint does, and reports its pattern at the argument naming it; `PatternOccurrence` carries that argument (`argumentOffset`, `argumentLength`).
- `ArrayCache` drops the tree used longest ago; a parser with a filesystem or PSR cache keeps the trees it read in memory in front of it.
- `RegexParser::CACHE_VERSION` fingerprints the code that builds a tree, and DFA caches are keyed on it: caches written by an earlier release are rebuilt. See [Cached ASTs](UPGRADE-2.0.md#cached-asts-are-rebuilt).
- A cache that throws while reading is a miss; an `\Error` it throws surfaces.
- The JSON the `regex` command prints is snake_case throughout, and the JSON of Symfony's `regex:analyze` and Laravel's `regex:routes` follows the same rules.
- The PHPStan rule no longer reports ReDoS on a call whose subject is constant.
- The Symfony bundle is an `AbstractBundle` whose services are private and named `php_regex.*`: autowire `PHPRegex\Toolkit\Regex`. See [Symfony](UPGRADE-2.0.md#symfony-the-bundles-services-are-private).
- The console commands name the author and ask for a GitHub star under `-v` only; `regex --help` lists the commands without every option.
- Patterns are displayed so that they read back as the same pattern: control bytes and invalid UTF-8 as `\xHH`, non-ASCII characters kept.
- Some messages are reworded: parse errors end with a period, `--php-version` errors name the option.
- Explanations read one sentence per line: `Character Type: A digit [0-9], exactly 4 times`, where 1.x wrote `A digit: [0-9] (exactly 4 times)`, and `Quantified group, one or more times`.
- Every exception lives in the `Exception` namespace of its package (`PHPRegex\Transpiler\Exception\TranspileException`, `PHPRegex\Generator\Exception\SampleGenerationException`, `PHPRegex\Linter\Exception\LintException`, `UnknownLintRuleException`, `UnsupportedTargetException`); `UnsupportedTargetException` and `PHPRegex\Parser\Exception\JsonEncodingException` are public. See [Breaking Changes](UPGRADE-2.0.md#every-exception-sits-in-the-exception-namespace-of-its-package).

### Removed

- The `regex clear-cache` command and its `cache:clear` alias, which cleared nothing. See [regex clear-cache](UPGRADE-2.0.md#regex-clear-cache-is-gone).
- `UnicodeNode`, `ClassOperationNode` and `ReDoSAnalyzerInterface`, which nothing produced or implemented, with `visitUnicode()`, `visitClassOperation()` and the class operation tokens. See [UnicodeNode](UPGRADE-2.0.md#unicodenode-and-visitunicode-are-gone) and [ClassOperationNode](UPGRADE-2.0.md#classoperationnode-and-the-class-operation-tokens-are-gone).
- `Automata\Alphabet\CharSet` and `AstToNfaTransformer`.
- `Regex::new()`, the `$tolerant` argument of `Regex::parse()`, and `Regex::cacheSeed()`. See [One way to do each thing](UPGRADE-2.0.md#one-way-to-do-each-thing-on-the-facade).
- The accessors of `ValidationResult` (`isValid()`, `getErrorMessage()`, …) and the methods of `AnalysisReport` that repeated its properties: read the properties. See [ValidationResult](UPGRADE-2.0.md#validationresulterror-is-the-message-alone).
- The three-argument form of `new UnicodePropNode()`.
- The PHPStan parameter `phpRegex.noNewMixed`, with `NoNewMixedRule` and `MixedTypeCollector`. See [The PHPStan extension](UPGRADE-2.0.md#the-phpstan-extension-reports-what-phpstan-does-not).
- `(*LIMIT_LOOKBEHIND=n)` as an override of `max_lookbehind_length`: PHP refuses the verb.
- Reading a 1.x lint baseline: regenerate it once. See [regex lint --baseline](UPGRADE-2.0.md#regex-lint---baseline).
- The 1.x comments `// @regex-lint-ignore` and `@regex-suppress`: write `@regex-ignore-next-line` and `@regex-ignore`. See [// @regex-lint-ignore](UPGRADE-2.0.md#-regex-lint-ignore) and [@regex-suppress](UPGRADE-2.0.md#regex-suppress).
- The `REGEX_PARSER_IDE` variable, replaced by `PHP_REGEX_IDE`, and every message naming the replacement of a 1.x configuration key: an old key is refused as unknown, or ignored in Laravel's configuration. See [Laravel](UPGRADE-2.0.md#laravel-configphp-regexphp-replaces-configregex-parserphp).

### Fixed

Most fixes of 2.0 bring a verdict in line with what PCRE2 and PHP do. The package changelogs list the fixes of the CLI, the lint, the bridges, the language server, the ReDoS analysis and the transpiler.

- `Regex::compatibility()` judged every point under the runtime's locale and default limits, whatever the facade was created with, and `Regex::analyze()` linted for the running PHP and PCRE2 instead of the facade's target.
- Validation follows the targeted PCRE2 release: variable-length lookbehinds, `{,n}` and padded counts (10.43), `\K` in a lookaround (refused from PHP 8.5), spaces in `\x{ 41 }` and braced references, the `r` and `n` modifiers, ASCII options `(?aD)`, `(*CASELESS_RESTRICT)`, `\k` in a class, script and property names per Unicode release, group names of 33 to 128 characters.
- Patterns PHP refuses are refused: unknown escapes (`\i`), `\p` with no property, `\N{name}`, surrogates and code points past U+10FFFF, `\c` before a control character, `(?u)`, a quantifier on a start-of-pattern setting, quoted or escaped group names, a malformed `\k`, `(**...)`, mixed-case `(*PLA:...)`, a `(*MARK)` name past 255, NUL bytes before PHP 8.2, invalid UTF-8 under `(*UTF)`, conditions that are no assertion, number, version or name.
- A syntax error after a class PCRE2 compiles too large on its own is reported as that error, at the offset PCRE2 gives it, not as a pattern too large; finding it after many classes, or after a long run of start options, takes linear time.
- Patterns PHP compiles are accepted: `\K` in a lookbehind, `[[:^word:]]`, `(?i-i)`, version conditions, `(?(R)...)` naming a group `R`, `(?(R0)...)`, `[a&&b]` and `[a--b]` as members, `\N{U+0041}` in a class, relative calls `\g<-1>`, bounded calls in a lookbehind, a verb wrapping nested groups (`(*atomic:((a)))`).
- A pattern too large to compile, a lookbehind too long or too complicated, and nesting past 250 parentheses are judged as the targeted PCRE2 counts them, the locale's character tables included.
- `\NN` is a back reference or an octal escape as PCRE reads it (`(a)\11`, `\128`, `\666`), and `\g{name}`, `\g'1'` and relative references across a branch reset mean what PCRE says.
- Byte-mode patterns are read byte by byte: a quantifier after `é` repeats its last byte, and a class range ends on a byte.
- `\Q...\E`, `(?#...)` comments and `#` comments under `x` are read as PCRE reads them: between an item and its quantifier, in a class, inside alphabetic assertions, ending at the newline the leading verb sets.
- A delimiter is read as PHP reads it: a delimiter inside a class or a comment still ends the pattern, a form feed before it is skipped, a tab after it is refused.
- Verdicts no longer depend on the process locale, `intl`, mbstring's internal encoding or the caller's `pcre.backtrack_limit`, and every pattern the library runs (runtime validation, the ReDoS replay, the generators, the PHPStan extension) runs without the JIT, which crashes PHP on some patterns in PCRE2 10.40 to 10.50.
- The first error reported is the one PCRE2 meets first, at the offset and with the code the targeted release reports (10.45 and 10.47 moved most offsets): ranges in open classes, unclosed names, references, callouts, verbs, counts and conditions.
- An error on a Unicode property quotes the property as the pattern writes it, whatever the targeted release reads in it: `/\P{ ^Lu}/` for PCRE2 10.44 quoted `\p{Lu}`, a property every release knows, and `/\P{Foo}/` quoted `\p{^Foo}`.
- `parseTolerant()` reports the same error as `validate()`; an unescaped delimiter that ends the pattern early is named as such.
- `{,5}` and padded counts mean the same to every visitor, and `\b{g}`, `[[:<:]]`, `\x0` and `\N{U+ }` parse as PCRE reads them.
- A quantifier after `[[:<:]]` or `[[:>:]]` repeats the lookaround of the `\b(?=\w)` or `\b(?<=\w)` PCRE2 reads there, and the boundary stays: `/[[:<:]]*a/` was read as `/(?:\b(?=\w))*a/`, which finds the `a` of `ba` where PCRE2 finds none. The lint finding on `[[:<:]]*` or `[[:<:]]+` moved from `regex.lint.quantifier.emptyRepeat` to `regex.lint.quantifier.assertion`, so a baseline keyed on the old identifier no longer matches it; its hint names `\b`, which the pattern matches as, where it advised removing the assertion. An edge is sized as PCRE2 compiles it, and no printer writes an edge for a class that is none (`/[[:<:\E]]*a/`), nor spells one out under a delimiter its text would end.
- Printing keeps what PCRE reads: no item fused into a longer escape (`(a)\1\E0`), no double-wrapped POSIX class, version and recursion conditions, string callouts, `(*:label)`, `\g{name}`, bracket delimiters and `\c\` before a delimiter.
- Explanations, text and HTML, say what each construct matches under the flags in force (`.`, anchors, `\X`, `\d` under `/u`, conditions, Unicode properties) and escape their HTML once; the HTML highlighter escapes `<`, `>` and `&`.
- Highlighters, explanations and the Mermaid diagram spell invalid UTF-8 as `\xHH` or U+FFFD and cut labels on a character boundary.
- `Regex::highlight()` and the commands that show a pattern no longer read a piece of it again as a pattern: a `(?x)` in a class, a quote or a comment, and anywhere once colours are off, dropped the comments and the white space after it, the closing delimiter and the modifiers included (`#(?x)café#iu` was shown `#(?x)café`).
- Where the library's regexes give up under PCRE limits PHP would not raise, `Regex::highlight()` spells a pattern under `u` or `(*UTF)` by code points (`/\x{E9}/u`), where it spelled `é` as the two characters `\xC3\xA9`.
- The HTML of `Regex::highlight()`, `regex highlight` and `regex debug` spell a control character an error message quotes from the pattern, and `regex debug` the one its heatmap line shows: a raw `ESC` reached the page's `title` or the terminal.
- `regex analyze`, `compare`, `diagram`, `explain`, `format`, `graph`, `parse` and `transpile` spell a control character their failure message quotes from the pattern, and `compare` and `transpile` the pattern they show: a raw `ESC` reached the terminal.
- `regex debug` places its carets in the columns the terminal shows, where it counted bytes: under a pattern holding `é` or `中` before the hotspot they stood too far right.
- `Regex::highlight()` marks the fault PCRE reports first: on `/a{3,2}[/` it marked the class left open, where PCRE refuses the numbers out of order before it.
- `Regex::highlight()` cuts no character in two: `/(?#abé/u` and `/a/é` showed their `é` as `\xC3\xA9`, the failing token starting on its last byte.
- `Regex::highlight()` marks the fault inside `(*atomic:…)`, `(*sr:…)` and `(?[…])`, where it marked the whole construct; a group's opening is its marker alone, without the white space `x` skips or a quote after it; and what stands before a group holding the fault keeps its roles.
- The lint findings that quote a piece of the pattern (a duplicate or overlapping branch, a group), and the lines and snippets the reports show, spell it one character at a time, as the highlighter does: a `(?x)` in quoted text or in a branch dropped the `# ...` after it (`\Q(?x)a # c\E` was quoted `(?x)a`).
- The optimizer no longer changes what a pattern matches: no `\w` for `[a-zA-Z0-9_]`, no dropped group a quantifier or `(?1)` needs, no `/s` or `/m` dropped for a dot or anchor in a DEFINE group, no branch reordering by `factorize`, no possessive under `U`, bytes counted as bytes without `/u`.
- A group a call runs that holds a repeat whose count may vary, or a pattern that calls itself whole and holds one, is no longer called removable by `regex.lint.group.redundant` or `regex.lint.group.empty`, and a pattern that holds one is no longer rewritten by the optimizer anywhere, nor proven alike to another spelling by `matchEquivalent()`: PCRE2 makes such a repeat possessive by the brackets and classes around it and compiles the pattern by how all of it is written, and its JIT then misses matches. `/((?:a)+b)c(?1)d/` became `/(a+b)c(?1)d/`, which finds nothing in `abcabcabd` with the JIT where the pattern finds `abcabd`, and so did `/(?:x){0}(a+b)c(?1)d/`, which `matchEquivalent()` proved alike to it. The `Modernizer` leaves such a pattern as written, whole, and neither `regex.lint.group.empty` nor `regex.lint.group.redundant` reports a group in it: `(?:a)` was reported in `/(?:)(?:a)?(?<q>a+b)c(?&q)d/`, and `(?>)` in `/(?>)(a+b)c(?1)d/`, though without them the JIT finds nothing there either, from PCRE2 10.44 for the last. In such a pattern `regex.lint.quantifier.zero`, `regex.lint.quantifier.assertion`, `regex.lint.quantifier.concatenation`, `regex.lint.alternation.dotNewline` and `regex.lint.quantifier.uselessLazy` no longer offer a rewrite the JIT reads otherwise, and `regex.lint.quantifier.emptyRepeat` and `regex.lint.alternation.empty` report theirs without one.
- The `Modernizer` writes `\s` and `\d` only where they match the same characters, keeps condition references, and keeps one of the groups around a repeated character where all would go before a group PCRE2 may skip: `/(?:(?:a))+(?:b|c)?+a/` became `/a+(?:b|c)?+a/`, which finds nothing in `aa`, and now becomes `/(?:a)+(?:b|c)?+a/`.
- For a target before PCRE2 10.44, or none, the `Modernizer` leaves a pattern as written that holds one character repeated without an upper bound in an atomic group, or in a group repeated by `{1}+`, `{1,2}+` or `{2,}+`, and keeps the group around a capture a possessive quantifier repeats; `regex.lint.group.redundant` and `regex.lint.group.empty` report no group of such a pattern, the optimizer writes no such repeat, and the solvers refuse it. The JIT of 10.35 to 10.42, which PHP 7.4.12 to 8.3 bundle, may go on through a branch the group never tried, or miss a match, and keeps what such a capture took at an earlier start, as that of 10.32 to 10.34 does: `/(?>(?:a|b)+c|b)a/` became `/(?>[ab]+c|b)a/`, which finds `ba` in `abac` under those PHP versions where the pattern finds nothing, and `/a(?:(a))*+b/` became `/a(a)*+b/`, which leaves `a` in group 1 on `aacab` where the pattern leaves it unset. A group made of characters around one `a*` or `a+` that is not lazy, that no repeat around it runs twice and with nothing before it but anchors, boundaries, comments and, from 10.41 on, lookarounds, is read right by that JIT: `/(?>(?:a)+)b/` becomes `/(?>a+)b/`, and its `(?:a)` is reported.
- The optimizer, the `Modernizer` and the ReDoS repairs no longer write a pattern the JIT of the target may misread, unless it is the one given in another spelling, which PCRE2 compiles to the same code; in such a pattern a lint rule whose hint takes an item out or writes it otherwise stays silent, or reports without the hint. The JIT of 10.35 to 10.42, which PHP 7.4.12 to 8.3 bundle, remembers where a repeat of one character last ended, and refuses some later tries of it: `/(?:19|1)(?:\d)+99/` became `/(?:19|1)\d+99/`, which finds nothing in `1999` where the pattern finds it. Up to 10.49 it may lose a match before `(*PRUNE)`, `(*SKIP)` or `(*THEN)`, from 10.45 to 10.49 one of a pattern with a count, under `u` or with `\h`, `\H`, `\v`, `\V`, `\R` or `\X`, from 10.45 to 10.47 with a class counted from none, `/abcd[ef]{0,2}|wxyz/` finding nothing in `wxyz`, and up to 10.50 with a capture counted possessively, `/(aa|(a)){2,}+/` finding nothing in `aa`, or a Unicode property without `u`, `/aaaa[\pL]*/` finding nothing in `aaaa`; under `(*CRLF)`, `(*ANYCRLF)` or `(*ANY)` it may start one between `\r` and `\n`. The pattern is counted by its shape, without working out which matches are lost, so some rewrites and hints that lose nothing are withheld too. `LanguageSolver::matchEquivalent()` refuses to prove two such patterns alike, unless the one is the other in another spelling: `/aaaa(?:[\pL])?/` and `/aaaa[\pL]?/` were called equivalent. See [Matches the JIT loses at a repeat](docs/concepts/pcre.md#matches-the-jit-loses-at-a-repeat).
- For a target of PCRE2 10.34 to 10.39, the last of which PHP 8.1 bundles, `optimize()` writes no class of the two cases of a letter of one byte but `k` and `s`, repeated twice or more, with `verifyWithAutomata` or without, the `Modernizer`, without a target too, and `regex.lint.group.redundant` leave the group around one, and the solvers refuse it: those releases look for the letter in the case written first alone, and `/[aA][aA][aA][aA]/` became `/[aA]{4}/`, which finds nothing in `AAAA`.
- The optimizer and the `Modernizer` keep the group around a repeated Unicode property, or `\w`, `\s` or `\D` under `u`, before another one PCRE2 holds apart from it though the two share a character, and the solvers refuse the pattern without the group: `/(?:\w)+\p{M}/u` became `/\w+\p{M}/u`, which finds nothing in `a` and a combining accent from PCRE2 10.43 on, and `/(?:\P{L})+\P{N}/` became `/\P{L}+\P{N}/`, which finds nothing in `__` before PCRE2 10.50.
- The automata solver reads possessive quantifiers and atomic groups, `$` before a final newline, newline conventions such as `(*CRLF)`, `(*UTF8)`, the `r` modifier, ASCII options and Unicode case folds (the Kelvin sign under `/iu`); counter-examples without `/u` are raw bytes, and `SolverOptions::$maxTransitionsProcessed` defaults to 1,000,000.
- The automata solver and the match solver no longer answer for a pattern holding a group repeated no time an alternative after the first of which repeats a dot from zero without bound: PCRE2 passes over the first alternative of such a group alone and reads the second as what the pattern opens with, a dot repeated there making every match start at the start of the subject or of a line, and `/(?:x|.*){0}a/` finds nothing in `ba` from PCRE2 10.39 to 10.49, with the JIT and without, where the solvers said it matches. `regex.lint.quantifier.zero` no longer offers to remove a group repeated no time from such a pattern, nor from one where an anchor, an assertion or a lookahead stands there, and the optimizer and the `Modernizer` leave those patterns as written, nor do `regex.lint.group.empty` and `regex.lint.group.redundant` report a group in them: `/(?:x|.*){0}a/` no longer becomes `/a/`, and `(?:)` is no longer reported in `/(?:)(?:x|.*){0}a/`, which finds `a` in `ba`. The transpiler refuses them for every dialect, where JavaScript and Python skip the group and find `a` in `ba`.
- `LanguageSolver` refuses a pattern PCRE2 refuses, in every method, with the validation error (a `SemanticErrorException`, as `Regex::info()` throws), where it read the tree and answered: `intersection('/a{2,1}/', '/a/')` was empty and `acceptsPrefix('/^a{2,1}$/', 'a')` false. `TrivialMatchClassifier` names no string function for such a pattern (`/^\N{U+41}/` was `str_starts_with($s, 'A')`), a `FirstMatchPartition` candidate holding one is refused with the error, and `regex compare` prints it. See [Facts about the matches](UPGRADE-2.0.md#facts-about-the-matches-refuse-a-pattern-the-engine-refuses).
- The automata solver and the match solver no longer answer for a pattern opened by a lookahead on a character the pattern requires again, for a target before PCRE2 10.45, or in the other case, for any: PCRE2 looks for the asserted character, then for the required one past it, and `/(?=a)b?a/` finds nothing in `a` with the PCRE2 that PHP 7.3 to 8.5 bundle, `/(?=a)b?A/i` nothing in `a` up to 10.49, where the solvers said both match; in every release `/(?=A|[Aa])/` finds nothing in `a` too, PCRE2 taking the case of the first alternative of the lookahead, and from 10.45 to 10.49 `/(?=(?[\x61]))b?(?i:A)/` nothing in `a`, an extended class counting as the character it holds. Before 10.45 the same character is found where the compiler takes it, so `/^(?=a)b?a/`, `/(*COMMIT)(?=a)b?a/` and `/(?=a|b)x?a/` are read and `/(*COMMIT:c)(?=a)b?a/` is not, and a pattern that holds `(*ACCEPT)` requires no character, as `/(?=a)b?A(*ACCEPT)/i`. An empty intersection, and a subset of which such a pattern is the left side, are still answered; such a pattern reads like no other, so no rewrite is proven on it (`PcreFeature::AssertedFirstCharacterCheckedAgainstRequired`).
- A DFA cache no longer forces the solver's eager search: with a cache as without one the lazy search runs first, so `intersection('/^(a|b)*a(a|b){15}$/', '/^b+$/')` is empty at once where a solver given a cache threw a `ComplexityException` past 10,000 DFA states; the NFAs the lazy search reads are kept beside the cache.
- The ReDoS proof and heuristics read inline options, `xx`, lookarounds, conditions, atomic alternations and a repeat PCRE2 makes possessive beside an item that reads one of its characters as PCRE does (the searches of `/a*(?:b)?+a/`, `/\d*(?:\s)?+\d/` and `/\p{Pc}+\w/u`, said safe (proven), are quadratic), and give one verdict to two spellings of one pattern; a proven verdict no longer turns `Unknown` where the replay cannot set its limits.
- The ReDoS proof reads a possessive or atomic repeat of every character with no upper bound as the targeted PCRE2 runs it, moved to the end of the subject in one step: `/\A.+.*+x/s` is `safe (proven)`, no longer quadratic, where `/\A.+.*+x/` stays quadratic; a class such as `[\s\S]*+` moves so from PCRE2 10.45, and the dot under `s` under the JIT from 10.34, so `/a[\s\S]*+x/` is a quadratic search for an earlier target.
- The search cost reads a leading repeat of every character as the targeted PCRE2 anchors it: `.*` under `s` on every release, `\p{Any}*` from PCRE2 10.33, a class such as `[\s\S]*` from 10.45, so `/[\s\S]*x!\d/`, `safe (proven)` for every target, is a quadratic search for PCRE2 10.44 (36 then 575 ms on 1,000 then 4,000 `x!` with `pcre.jit=0`). A property alone other than `\p{Any}` (`\P{Cs}*`), a class holding one without `/u` (`[\p{L}\P{L}]*`), `[\s\S]*` under `(*UCP)`, a negated class under `/u` other than `[^\P{Any}]` and, under `/iu`, a class whose ranges leave out a character no other case of theirs fills, though a property beside them matches it (`[\x{0}-\x{4DFF}\x{4E01}-\x{10FFFF}\p{L}]*`), are neither anchored nor moved in one step on any release: their searches, `safe (proven)`, are quadratic, and `/\A.+\P{Cs}*+x/` is quadratic too.
- Under `/u` and tables that give an ASCII letter no other case, as glibc's `tr_TR.UTF-8` gives `i` and `I`, the lint rules, the automata solver, the ReDoS proof and its heuristics read a letter written alone (`i`, `[i]`, `[i-i]`, `[^i]`) by those tables and a class of several characters (`[ij]`) by Unicode, as PCRE2 compares them: there `/^I$/iu` no longer reads as `/^[iI]$/u`, nor is `/(?:i|I)+$/iu` critical.
- Under `(*TURKISH_CASING)` the automata solver pairs `i` and `I` read caselessly with `İ` and `ı`, as PCRE2 10.45 does, where it paired them with each other (`/(*TURKISH_CASING)^I$/iu` read as `/^[Ii]$/u`), and the lint rules that compare bytes say nothing of such a pattern, where `/(*TURKISH_CASING)(?:i|I)+$/iu` was reported.
- `generate()` gives samples the pattern matches: `\p{...}` properties, negated classes, lookarounds, references, multibyte ranges, `_`, `*` or `)` as delimiter.
- `generate()` finds a sample for a class the usual characters all stand outside, a class of high bytes without `u`, a possessive repeat followed by what it would take, a `\K` past the end of the match, a lookbehind nested in another, word boundaries between drawn pieces, substring scans and a `(*ACCEPT)` in a called group.
- `literals()` claims no prefix a lookaround or an unknown branch does not guarantee, and `Regex::literals('/a{99999999}/')` returns at once; length ranges count `\Q...\E`, empty groups and settings right.
- Lint rules read constructs as PCRE does, without the false positives they gave: branch-reset numbering, newline conventions (`anchor.impossible.end`), `(?^)` (`flag.redundant`), script runs (`backref.useless`), caseless branches (`alternation.overlap`), `\N{U+41}` (`escape.suspicious`), octal `\NN` (`backref.undefined`), `(*UTF)` (`unicode.propertyWithoutU`), and the target's PCRE2 for the rules that ask the automata.
- `regex.lint.quantifier.lazyEnd` no longer says that a lazy quantifier an empty match runs always matches its minimum: after an empty match, `preg_match_all()`, `preg_replace()` and `preg_split()` try again at the same offset for one that is not empty, and there the quantifier takes more. `/x|b*?/` finds `"b"` twice in `bb`, where the `/x|/` the rule suggested finds only empty matches.
- `regex.lint.quantifier.uselessLazy` and `regex.lint.group.alwaysEmptyCapture` read a call of a group that may match nothing as one that may match nothing, and stay silent in a pattern that may then match the empty string: `preg_match_all()` finds `"bb"` in `bba` with `/(x|)(?:(?1)|b{1,2}?.)/`, and `"bba"` with the `/(x|)(?:(?1)|b{1,2}.)/` the rule suggested, and puts `a` in `$2` of `/(x|)(?:(?1)|(a))/` on `a`, a group the rule said never captures any text.
- `MetricsCollector` counts each tree afresh, and every visitor covers every node type.
- `ArrayCache` returns the trees it stores, which it never did, the PSR-6 and PSR-16 caches too for a pattern holding a comma, PSR adapters count their hits, and a cache key names the PHP version, the PCRE2 release and the target.
- Hostile patterns are read in linear time: long `\Q...\E` runs, unclosed callouts, verbs and version conditions, nested subroutine calls in a lookbehind, `explain()` of nested quantified groups; checking a suggested rewrite stays within a budget (Symfony's 4 KB URL pattern took about 1 GB), and process-wide caches are bounded.
- `regex redos` restores the ini settings it changed, and the CLI runs where `ini_get()` or `ini_set()` is disabled.
- PHPStan reads a `preg_*` call with named arguments and each pattern of an array, and refuses a `phpRegex.phpVersion` it cannot read; the Rector rules require Rector 2.4.
- Laravel: `redos.enabled`, the `automata` settings, every optimization setting and `php-regex.cache.store` are honoured; an unknown threshold no longer breaks `php artisan list`, `regex:lint` without a path lints `app/` and refuses a bad `--jobs`, and the rule extractor no longer backtracks on a run of backslashes.
- Symfony: `regex:security` reads quoted firewall patterns, console output escapes `<` in patterns and values, `regex:transpile` refuses an empty `--dialect`, `regex:lint` no longer reports on a route requirement what the router adds to it, and `regex:routes` no longer calls a route shadowed on a host it did not read, reports the overlap of a route with a slash after its variable whose path an earlier route redirects (`/{p<admin/>}/` after `/{x<admin>}`), reads a greedy catch-all such as `/{any<.+>}` as taking every path it matches as is, and no longer calls shadowed a route ending on an optional variable that takes a path with two trailing slashes (`/{a<x/>}{b<\d+>?1}` takes `/x//`), one after a route that passes on `GET //` and every other path made only of slashes it reads with its last variable left out (`/{y<a?>}` after `/{x<[^/]+>?}`, `/{x<.*>}/` after `/{a<.*>}/{b?}`, from `symfony/routing` 6.4.51, 7.4.24 and 8.1.12 until 7.4.26, 8.1.14 and 8.2.1), or one ending on two slashes that takes its path with one (`/{p}//` takes `/x/`), and reads a path an earlier route may take as is, rather than redirect, as taken on that route's schemes alone (`/{y<a/>}` after `/{x<.+>}/` on `https` is reachable), gives a reachable route an example request only when the compiled matcher takes it for that route as is, or none, and names beside a route several earlier routes shadow together only those that take a request from it first, as that matcher serves it.
- The rewrite the lint suggests for a Symfony or Laravel route requirement keeps the flags the router adds and no longer names a flag removed, in its `kinds` or in the `changes` of the JSON report: `{^[0-9]+$}sD` is offered `{^\d+$}sD` for its `\d` alone.
- `regex lint --redos`, and the bridges' `redos.enabled`, report ReDoS findings, which they never did; both PHP extractors read the same calls, arrays of patterns included.
- The lint report: `--baseline` keeps columns, `--generate-baseline` with `--baseline` covers the full report, `--format=json` encodes byte-mode patterns, a file of invalid UTF-8 or of several megabytes no longer breaks the run.
- The CLI: `regex version`, `self-update` and `help` refuse arguments they do not take, the GitHub, Checkstyle and JUnit reports show a low ReDoS verdict as a warning, every finding of one rule in one pattern is reported, and forked workers neither run the shutdown functions they inherit nor repeat the caller's output buffers.
- The language server places diagnostics on the text at fault, publishes the hint, reads any delimiter PHP accepts and `checks.lint.rules`, offers only proven quick fixes with their quotes escaped, answers a malformed message or a request after `shutdown` with an error, and reports the library's version.
- `php-regex/php-regex` refuses the Laravel and Symfony releases its bridges refuse, and the linter conflicts with `nikic/php-parser` older than 4.18.

## [1.3.0] - 2026-01-12

### Added
- Transpiler API (`Regex::transpile`) with JavaScript and Python targets plus CLI/Symfony commands.
- CLI `graph` command to export NFA diagrams (DOT/Mermaid).
- Unicode-aware automata mode for `/u` patterns with code point literals, dot, and character class handling.
- Effective alphabet optimization in DFA construction plus a new benchmark script for Unicode-heavy ranges.
- RegexLanguageSolver facade factory plus DFA cache interfaces for reuse across automata comparisons.
- Work-budget limits for automata processing via SolverOptions `maxTransitionsProcessed`.
- Facade precompile hook for warm DFA caching in high-volume analyzers.

### Changed
- Automata-based analyzers now generate Unicode-aware examples when working with `/u` patterns.
- CLI compare and Symfony route/security analyzers now use the facade and shared DFA caching.
- Optimizer can optionally verify language equivalence with automata via `verifyWithAutomata`.

### Documentation
- Documented automata work-budget limits and diagnostic payloads in the logic solver guide.
- Added correctness contracts and feature support matrix references.
- API reference now includes transpile and optimize equivalence verification options.

### Fixed
- Sort Symfony routes by specificity before conflict analysis to reduce false-positive overlaps.
- Symfony access_control analysis now uses search semantics to match preg_match behavior and catch prefix shadowing.
- Redundant character class detection now accounts for escaped literals (e.g. octal sequences).
- Runtime `/r` modifier probing now avoids static modifier validation failures on PHP 8.2/8.4.

### Benchmarks
- Added automata transform, DFA minimizer, and effective alphabet benchmark scripts.

### Tests
- Added unit coverage for automata solver, minimization, Unicode support, and transpiler targets.

## [1.2.0] - 2026-01-08

### Added
- Symfony `regex:routes` command to analyze routing conflicts and overlaps with ordering-aware suggestions.
- Automata-based route conflict analyzer for Symfony routing collections.
- Symfony `regex:security` command to analyze access_control shadowing and firewall ReDoS risks.
- Access-control security analyzer with critical shadowing detection.
- Firewall regex ReDoS checks for Symfony security firewalls.
- Symfony `regex:analyze` command to run bridge analyzers with JSON output and fail-on controls.
- Bridge analyzer registry with shared console/JSON formatting for Symfony diagnostics.
- Equivalence and redundancy detection notes for route and access_control conflicts.

### Documentation
- Documented Symfony bundle commands in the CLI guide.

### Tests
- Added unit coverage for route conflict analysis and the new Symfony command.
- Added unit coverage for Symfony security access_control and firewall analysis.

## [1.1.0] - 2026-01-07

### Added
- Automata-based regex logic solver (AST -> NFA -> DFA) with intersection, subset, and equivalence checks plus shortest counter-example search.
- CLI `compare` command and Symfony console `regex:compare` (alias `debug:compare`) to compare patterns.
- Regular-subset validator and ComplexityException for non-regular constructs.
- ReDoS benchmark tooling (`bin/redos-bench`) and CLI `redos` command with confirmation support.
- New lint rules ported from eslint-plugin-regexp for duplicate character class elements, useless ranges, zero quantifiers, redundant `{1}` quantifiers, empty alternatives, duplicate disjunctions, useless backreferences, and optimal quantifier concatenation.

### Changed
- CLI output and banner formatting refined for consistency across commands.
- Symfony bundle service wiring and lint command structure refactored for maintainability.
- Parser, lexer, regex facade, and node visitor refactors for clarity and stricter typing.
- Alternation duplicate warnings now use the `regex.lint.alternation.duplicateDisjunction` identifier.

### Fixed
- PHPStan type errors in CLI ReDoS command and progress bar type hints.
- Runtime `r` modifier tests now respect actual PCRE support across PHP versions.

### Documentation
- Added a logic solver deep dive and compare command usage to the docs.
- Updated reference and quick start documentation with new lint rules and compare examples.
- Refreshed corpus and ReDoS guide wording for clarity.

### Tests
- Added automata solver coverage including unsupported construct checks.
- Added data-provider coverage for the new lint rules and expanded corpus-based validation.

## [1.0.10] - 2026-01-04

### Added
- JSON schema for regex-parser configuration to provide validation and IDE autocompletion for config files.
- JSON schema validation for regex config to catch configuration errors early.
- Corpus update script (`corpus/update`) for automated test pattern collection from open-source projects.
- Git helper functions for corpus management and repository operations.
- Debug option to corpus update process to show git commands being executed.

### Changed
- ReDoS risk analysis improved with better clarity, control, and reporting.
- ReDoS analysis configuration refactored for improved maintainability.
- `canonicalizeCharClasses` optimization toggle for character class normalization (CLI config, PHPStan, Symfony bundle).
- Optimization output now preserves the original pattern body when only flags are removed, reducing escape-only diff noise.
- Symfony bundle now exposes default lint optimization settings via `regex_parser.optimizations`.
- Linter warnings for redundant character classes and redundant inline flags now include hints with actionable details.
- Corpus update process improved with better error handling and file cleanup.

### Fixed
- CLI analyze command output spacing issue resolved.
- PHPUnit output break fixed by capturing SelfUpdateCommand banner in test.

### Documentation
- Documented `canonicalizeCharClasses` in the CLI config and optimize API.

### Tests
- Improved test assertions for command output validation.
- Added data-provider coverage for canonicalization toggles, anchor conflict cases, and flag-only optimization outputs.
- Added data-provider coverage for redundant character class hints and redundant inline flag hints.
- Fixed linter test assertions for more reliable test validation.
- Added return type array shapes for `jsonSerialize()` methods.

## [1.0.9] - 2026-01-03

### Changed
- Unified CLI output styling across commands (banner, sections, badges, and pattern blocks) to match the lint command's look.
- Debug command now shows a syntax-highlighted pattern block alongside the heatmap output.
- Highlight/parse/analyze/validate/diagram/self-update/version/clear-cache/help outputs now use the shared console presentation style.

## [1.0.8] - 2026-01-03

### Changed
- Improved lint command output clarity: changed progress labels from "Collecting patterns" to "Scanning files" and added clear summary showing "Scanned X files, found Y patterns" to eliminate confusion about what progress bars represent.
- Removed redundant collection timing display from lint output.

### Fixed
- Fixed Lexer token offsets for `\xNN` escape sequences.
- Fixed Compiler output for non-ASCII characters when using the `/u` flag.
- Fixed cache key generation to include library versioning.
- Improved CLI pattern detection for non-standard delimiters.

## [1.0.7] - 2026-01-03

### Added
- Corpus-based test suite (`LinterNodeVisitorCorpusBugsTest`) to prevent regressions based on real-world patterns from open-source projects.
- Tests to verify suspicious ASCII range `A-z` detection (includes non-letter characters between Z and a).

### Fixed
- Corrected suspicious ASCII range detection to properly identify `A-z` as including non-letter characters (`[ \ ] ^ _ \` `) and recommend `A-Za-z` instead.
- Linter now correctly skips unparseable regex patterns in test extraction to prevent crashes.
- Improved corpus log generation to include accurate pattern column and file offset metadata.

## [1.0.6] - 2026-01-02

### Added
- Lint results now include pattern columns and file offsets to disambiguate multiple patterns on the same line.

### Changed
- Default lint excludes now skip `vendor`, `tests`, and `Fixtures` in the CLI and Symfony bridge configuration.
- Console and Symfony lint output now include column numbers when available.

### Fixed
- Inline flag linting now respects flags set by earlier inline modifiers in the same sequence.
- Alternation duplicate linting now ignores lookaround-only branches to avoid false positives.
- ReDoS empty-repeat severity is downgraded for recursive patterns with possess/atomic branches.

### Tests
- Added coverage for token-based and PHPStan extraction column/offset metadata, inline-flag sequencing, lookaround alternations, and Symfony route requirement patterns.

## [1.0.5] - 2026-01-02

### Added
- Python named group syntax preservation: `(?P<name>...)` syntax is now preserved when parsing and compiling regex patterns instead of being converted to `(?<name>...)`.
- Added `usePythonSyntax` property to `GroupNode` to track original named group syntax.
- Added `Style` and `Perf` severity levels to the `Severity` enum for categorizing lint issues.
- Added `severity` property to `LintIssue` class for categorizing issues by severity level.

### Changed
- Linter now only flags overlapping alternation warnings when the alternation is inside an unbounded quantifier (e.g., `+`, `*`, `{n,}`), reducing false positives for safe patterns like `/\r\n|\r|\n/` and `/^(978|979)/`.
- Improved heuristic for detecting alternations inside unbounded quantifiers to properly handle nested parentheses.

### Fixed
- Fixed false positive overlap warnings for patterns without quantifiers that don't pose ReDoS risk.
- Fixed pretty-print mode in `CompilerNodeVisitor` to output correct regex syntax for lookaheads (`(?=`), lookbehinds (`(?<!`), atomic groups (`(?>`), branch resets (`(?|`), and inline flags (`(?im:`).
- Built the `/r` modifier probe regex dynamically to avoid static regex validation false positives.

### Tests
- Updated `LinterRulesTest::test_alternation_overlap_warning` to use pattern with unbounded quantifier.
- Updated `OptimizerTest` to expect Python syntax preservation.
- Updated `CompilerNodeVisitorCoverageTest` to expect correct regex syntax in pretty-print mode.
- Reworked formatter and visitor coverage tests to assert behavior, and added coverage for JSON payload normalization and validator errors.

## [1.0.4] - 2026-01-02

### Added
- Added a formatter benchmark script to measure lint output throughput and memory usage.
- Added atomic-group tip suggestions for nested-quantifier and dot-star lint warnings.

### Documentation
- Documented formatter benchmark usage in the README and benchmarks guide.
- Documented the `suggestedPattern` lint issue field in diagnostics reference.

### Changed
- Optimizer now reuses a compiler visitor while resetting its state between string conversions.
- Lint output formatters now assemble output using buffered chunks for large reports.
- PHPStan pattern truncation now relies on a named constant.
- Suspicious ASCII range warnings now describe the ASCII-order endpoints of the reported range.
- Atomic-group lint suggestions are now validated before being emitted.
- Extended-mode optimization tips now diff against a normalized baseline to avoid mixing raw formatting with pretty-printed suggestions.

### Tests
- Added regression coverage to ensure non-alternation patterns do not trigger overlap warnings.
- Added ReDoS coverage for nested possessive quantifier patterns that should remain safe.
- Added coverage for compiler state resets between compilations.
- Added coverage for the PHPStan truncation default length.
- Added coverage for lint suggestion tips and the updated ASCII range message.
- Added coverage for escaped dollar literals, char-class group-like tokens, and extended-mode optimization baselines.
- Added coverage for invalid delimiter validation in lint analysis.

## [1.0.3] - 2026-01-02

### Added
- ReDoS analysis now detects empty-match repetitions and ambiguous adjacent quantifiers.
- Suggested rewrites are surfaced for the highest-severity ReDoS finding.
- Linter warns about suspicious ASCII ranges like `[A-z]` and alternation-like character classes such as `[error|failure]`.

### Changed
- Optimizer now respects Unicode mode when merging digit classes and cleans up unused multiline flags.
- Optimizer can reduce negated digit/word classes to `\D`/`\W` and applies safer auto-possessify rules.
- Linter now recognizes escaped literals and Unicode property classes when evaluating case-sensitive flags, and validates `\g{n}` backreferences and anchor assertions more consistently.
- Optimizer avoids creating new character-class ranges that start or end with `-` unless the range was explicit in the original pattern.
- Highlighter visitors now cover all AST nodes, preserve inline comment text, and emit richer HTML token classes with updated console colors.

### Fixed
- Lint output now properly escapes special characters in alternation branch literals to prevent display issues.

### Tests
- Expanded the ReDoS test suite with real-world patterns and mitigation cases.
- Added optimizer coverage for Unicode handling, negated classes, auto-possessify safety, and flag cleanup.
- Added a corpus-driven linter regression suite plus new unit coverage for Unicode escapes, property flags, anchor assertions, and `\g{}` backreferences.

## [1.0.2] - 2025-12-31

### Added
- Optimization option `minQuantifierCount` to control when repeats are compacted into `{n}`.

### Fixed
- Optimizer now preserves explicit fixed quantifiers (e.g., `\d{2}`) instead of expanding them into repeated literals.

## [1.0.1] - 2025-12-31

### Added
- Regression coverage for optimized character class ranges that include the delimiter.

### Fixed
- Character class compilation now preserves literal `[` where safe and escapes delimiters to prevent invalid ranges.
- Lexer tests updated to reflect literal `[` handling inside character classes.
- Linter anchor checks now reindex sliced sequences to satisfy static analysis.

## [1.0.0] - 2025-12-31

### Added
- **Parser & Lexer**: Full PCRE2-compliant recursive descent parser with lexer that produces a well-typed Abstract Syntax Tree (AST)
- **AST Nodes**: Complete node types including groups, alternations, quantifiers, lookarounds, character classes, subroutines, conditionals, callouts, verbs, and more
- **Regex Facade**: High-level API (`Regex::create()`) for all operations:
  - `parse()` - Parse regex into AST
  - `validate()` - Validate with detailed error codes, caret snippets, and optional runtime PCRE validation
  - `analyze()` - Comprehensive analysis including validation, ReDoS risk, optimizations, and explanations
  - `redos()` - Static ReDoS risk analysis returning `ReDoSAnalysis` with severity scoring and `isSafe()` check
  - `optimize()` - Pattern optimization with configurable rules
  - `explain()` - Human-readable regex explanations
  - `highlight()` - Syntax highlighting for console
  - `generate()` - Generate sample strings matching the pattern
  - `literals()` - Extract literal strings from patterns
- **AST Visitors**: Extensible visitor pattern for transformations:
  - `CompilerNodeVisitor` - Compile AST back to regex string
  - `OptimizerNodeVisitor` - Optimize patterns for performance
  - `ModernizerNodeVisitor` - Modernize legacy patterns
  - `LinterNodeVisitor` - Check patterns for issues
  - `ExplainNodeVisitor` / `HtmlExplainNodeVisitor` - Generate explanations
  - `ConsoleHighlighterVisitor` / `HtmlHighlighterVisitor` - Syntax highlighting
  - `LiteralExtractorNodeVisitor` - Extract literal strings
  - `SampleGeneratorNodeVisitor` - Generate matching samples
  - `ComplexityScoreNodeVisitor` - Calculate complexity scores
- **ReDoS Analyzer**: Static analysis engine for detecting Regular Expression Denial of Service risks with severity levels (CRITICAL, HIGH, MEDIUM, LOW) and actionable recommendations
- **CLI Tool**: Full-featured `vendor/bin/regex` command with subcommands:
  - `parse` - Parse and recompile patterns
  - `analyze` - Full pattern analysis
  - `debug` - Deep ReDoS analysis with heatmap
  - `diagram` - ASCII AST diagrams
  - `highlight` - Syntax highlighting
  - `validate` - Pattern validation
  - `lint` - Lint entire codebases for regex issues
  - `self-update` - PHAR self-update
- **CI/CD Integration**: Multiple output formats (console, JSON, GitHub, Checkstyle, JUnit)
- **Symfony Bridge**: `RegexParserBundle` with DI integration and console commands
- **PHPStan Integration**: Static analysis rule for detecting invalid regex patterns
- **Caching**: PSR-6 / PSR-16 compatible caching with `ArrayCache`, `FilesystemCache`, and stats
- **Configuration**: Comprehensive options for pattern length, lookbehind limits, recursion depth, PHP version targeting
- `explain` command to CLI tool for regex explanations
- `bin/phpunit` and `bin/infection` symlinks for easier tooling access
- `regex.phar` binary for standalone CLI usage

### Documentation
- **Quick Start Guide**: Getting started in 5 minutes
- **CLI Guide**: Complete command reference with examples
- **Regex Tutorial**: Comprehensive tutorial from basics to advanced
- **API Reference**: Complete PHP API documentation
- **ReDoS Guide**: Understanding and preventing ReDoS attacks
- **Cookbook**: Common patterns and recipes
- **Architecture Guide**: Internal design documentation
- **Extending Guide**: Custom visitors and integrations

### Fixed
- None (initial release)

### Changed
- Updated CI workflows to install PHPUnit tooling consistently across jobs
- Improved `.gitattributes` for cleaner distribution archives (excluded more dev files)
- Updated PHP-CS-Fixer config to preserve `@var` tags in `phpdoc_to_comment`
- Added `Fixtures/` exclusion in PHPLint configuration
- Completely rewrote README.md for better user onboarding and navigation

### Deprecated
- None

### Removed
- Deleted automated release workflow from GitHub Actions (manual releases for pre-versions)

### Breaking Changes
- None (initial release)
