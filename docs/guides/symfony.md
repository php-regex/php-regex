---
description: "Register the PHPRegex bundle in Symfony 6.4, 7.4 or 8.x: the php_regex.regex service, regex:* console commands, route and firewall analysis, the 1.x upgrade."
head_title: "Symfony: the PHPRegex bundle and regex:lint"
---

# Symfony Bundle Guide

The bundle registers a `Regex` service for your application and the
`bin/console regex:*` commands. Its configuration lives under the
`php_regex` key.

Requires PHP 8.1 or later with the `tokenizer` extension, and Symfony 6.4 LTS, 7.4 or 8.x.
{% include install.html package="php-regex/regex-symfony" %}

With Symfony Flex, `composer require` registers the bundle in
`config/bundles.php` for every environment (for `dev` and `test` only when it
is installed with `--dev`). Without Flex, add it by hand:

```php
// config/bundles.php
return [
    // ...
    PHPRegex\Symfony\PHPRegexSymfonyBundle::class => ['all' => true],
];
```

Register it for every environment as soon as your code injects the `Regex`
service: the service is then a runtime dependency, and prod needs it too. If
you only want the `regex:*` commands, a `['dev' => true, 'test' => true]`
registration works, with two consequences: the configuration below moves
under `when@dev:` (and `when@test:`), since prod has no extension to load a
`php_regex` key, and no `Regex` service exists in prod.

```yaml
# config/packages/php_regex.yaml, with a dev-only registration
when@dev:
    php_regex:
        paths: [src]
```

## First Run

The configuration file is optional: every key of
`config/packages/php_regex.yaml` has a default, so you can lint your code as
soon as the bundle is registered:

```bash
bin/console regex:lint src
```

The report is the one `vendor/bin/regex lint` prints: a header naming the PHP
version the patterns are judged for, each pattern with a problem under its
file and line, and a `PASS` or `FAIL` summary ([the CLI guide](cli.md#lint-a-codebase)
shows a sample). The command exits with 0 when it found nothing wrong;
[Commands](#commands) lists every command and its options.

## Configuration

Every key is optional; the values below are the defaults.

```yaml
# config/packages/php_regex.yaml
php_regex:
    max_pattern_length: 100000
    max_lookbehind_length: 255
    # Whether the php_regex.regex service also compiles every pattern
    # with the running PHP. regex:lint never does.
    runtime_pcre_validation: false
    # The PHP version, PCRE2 release and LC_CTYPE locale regex:lint
    # judges patterns for.
    php_version: null      # "8.2", "8.2.4", 80200, or a constraint like ">=8.1"
    pcre_version: null     # "10.42"
    locale: null           # "tr_TR.UTF-8"; the locale of the PHP running the command
    cache:
        pool: null         # a PSR-6 pool service id, used before "directory"
        directory: '%kernel.cache_dir%/php_regex'
        prefix: regex_
    extractor_service: null
    # The calls regex:lint reads patterns from, as "extraction" of regex.json.
    extraction:
        interop: [composer-pcre, nette-utils, spatie-regex, illuminate-support, phpunit, webmozart-assert, beberlei-assert, symfony-validator]
        functions: []      # your helpers: 'App\Support\Str::matches#1'
    redos:
        enabled: false
        threshold: high    # low, medium, high or critical, in any case
        ignored_patterns: []
    # The complexity report, as "checks.complexity" of regex.json.
    complexity:
        enabled: false     # regex:lint reports complex patterns
        threshold: 50      # the complexity score reported from, 1 or more
    automata:
        minimization_algorithm: hopcroft         # hopcroft or moore
        determinization_algorithm: subset_indexed # subset or subset_indexed
    # The suggestions, as "checks.optimizations" of regex.json.
    optimizations:
        enabled: true
        min_savings: 1     # characters a rewrite saves; --min-savings overrides it
        options:
            digits: true
            ranges: true
            canonicalize_char_classes: true
            possessive: false
            factorize: false
            min_quantifier_count: 4
            verify_with_automata: true  # suggest only the rewrites the automata prove
            simplify: true              # take out what says nothing, [\s\t] as \s
    paths: [src]       # read from %kernel.project_dir%
    exclude: [vendor]  # a directory of the project, wherever it lies under the paths
    report_unmatched_ignores: true  # report the @regex-ignore markers that silence nothing
    ide: null          # phpstorm, vscode or a URL template; null for framework.ide
```

`ide` names the editor the clickable links of the console report open:
`phpstorm`, `vscode`, `sublime`, `textmate`, `emacs`, `atom`, `macvim`, or a
URL template with `%f` (or `%%file%%`) and `%l` (or `%%line%%`). Left `null`,
the links open the editor FrameworkBundle links its own pages to:
`framework.ide`, which defaults to the `SYMFONY_IDE` environment variable
in a debug kernel.

`paths` and `exclude` are read from `%kernel.project_dir%`: `regex:lint`
lints the same files whatever directory it runs from. An `exclude` is a
directory name, left out wherever it lies under the project, never above
it, or the path of a file or a directory, from the project, behind `./` or
absolute, as `regex lint --exclude` reads it. The paths given to
`regex:lint` on the command line are read from the working directory, as
`lint:yaml` reads them. A path that does not exist stops `regex:lint` with
exit code 2, as it stops `regex lint`: `Path not found: src/Legacy`, stage
`usage` in the JSON envelope for a path given on the command line, `config`
for one of `php_regex.paths`, which the message names.

A value the bundle cannot read stops the container compile with the key
named: an unknown ReDoS threshold, a `php_version` that is no version and
no range `regex lint --php-version` takes, a `pcre_version` that is no
release, a `max_pattern_length`, a `complexity.threshold` or an
`optimizations.min_savings` below 1, or a negative `max_lookbehind_length`.
`safe` and `unknown` are not thresholds: they are the verdicts a pattern
gets.

`redos.ignored_patterns` lists patterns, fragments of patterns or whole
regexes the risk analysis skips, such as the requirement constants of
Symfony routes. A fragment, `(a+)+`, is matched against the body of each
pattern, with or without a `^` before it and a `$` after it, whatever its
delimiters and modifiers: it skips `/(a+)+$/`, `/(a+)+$/i`, `{(a+)+$}` and
`#(a+)+$#u` alike. A delimited pattern without modifiers, `/(a+)+$/`, is
read by its body the same way. One written with modifiers names that pattern
only, the same body under the same modifiers, in any order and between any
delimiters: `/(a+)+$/i` skips `#(a+)+$#i`, not `/(a+)+$/` or `/(a+)+$/iu`.

`extraction` takes the presets and the helpers `regex lint` takes under
`extraction` in `regex.json` (see
[the CLI guide](cli.md#patterns-behind-a-wrapper)); the bundle does not read
`regex.json`, and a custom `extractor_service` reads its own calls, leaving
`extraction` unused. The default is every preset, and `interop: ~` says the
same, as `null` does in the Laravel config and the PHPStan extension; a list
reads exactly the presets it names, and `[]` turns every preset off. Where several files configure
the bundle (`config/packages/php_regex.yaml`, then
`config/packages/dev/php_regex.yaml`), a later file's `interop` or
`functions` list replaces the earlier one, while `paths` and `exclude` add up.
A name that is no preset is a configuration error, raised as the container is
built, which names the preset it most likely means:

```
Invalid configuration for path "php_regex.extraction.interop": Unknown extraction preset "laravel-str": did you mean "illuminate-support"?
```

An entry of either list that is no string, a `false` say, is ignored, and
`regex:lint` says so under its banner, or on stderr with `--format=json` and
the other machine formats, the warning naming its type:

```
Warning: Extraction interop entry ignored: expected a string, got bool.
```

A `functions` spec the lint cannot read, `x#a` or `x#1$` say, is ignored
with `Malformed pattern function "x#a", ignored.`

One name written without a list, `interop: nette-utils`, is a list of that
name.

`extractor_service` names a service of yours implementing
`PHPRegex\Linter\Extraction\ExtractorInterface`. `regex:lint` then reads
patterns with it alone: the built-in extractors do not run, so the native
`preg_*` calls are read only if yours reads them, and `extraction` is unused.
`extract()` is handed the PHP files under the paths and returns a list of
`PatternOccurrence`, each built with `PatternOccurrence::found()`: the pattern
with its delimiters and modifiers, the file, the line, the column of the
literal that holds it (its opening quote, counted in bytes from 1) when your
extractor knows it, and the call that holds it, as the report names it:

```php
namespace App\Regex;

use PHPRegex\Linter\Extraction\ExtractorInterface;
use PHPRegex\Linter\PatternOccurrence;

final class RuleExtractor implements ExtractorInterface
{
    public function extract(array $files): array
    {
        $occurrences = [];
        foreach ($files as $file) {
            foreach (file($file) ?: [] as $index => $line) {
                if (1 === preg_match("~Rule::matches\\('([^']*)'~", $line, $match, \PREG_OFFSET_CAPTURE)) {
                    $occurrences[] = PatternOccurrence::found($match[1][0], $file, $index + 1, $match[1][1], 'Rule::matches()');
                }
            }
        }

        return $occurrences;
    }
}
```

```yaml
# config/packages/php_regex.yaml
php_regex:
    extractor_service: App\Regex\RuleExtractor
```

An occurrence your extractor builds carries no inline marker of its own:
`regex:lint` reads the markers of the file it names, so a `@regex-ignore` on
its line silences it as it silences a pattern the built-in extractors find,
and a marker that silences nothing is reported the same way.

To read your calls beside the native ones and the presets, leave
`extractor_service` out and decorate the built-in extractor, the service
`php_regex.extractor.instance`: yours is handed it, and returns its
occurrences with your own.

```php
namespace App\Regex;

use PHPRegex\Linter\Extraction\ExtractorInterface;
use PHPRegex\Linter\PatternOccurrence;

final class RuleExtractor implements ExtractorInterface
{
    public function __construct(private readonly ExtractorInterface $inner) {}

    public function extract(array $files): array
    {
        $occurrences = $this->inner->extract($files);
        foreach ($files as $file) {
            foreach (file($file) ?: [] as $index => $line) {
                if (1 === preg_match("~Rule::matches\\('([^']*)'~", $line, $match, \PREG_OFFSET_CAPTURE)) {
                    $occurrences[] = PatternOccurrence::found($match[1][0], $file, $index + 1, $match[1][1], 'Rule::matches()');
                }
            }
        }

        return $occurrences;
    }
}
```

```yaml
# config/services.yaml
services:
    App\Regex\RuleExtractor:
        decorates: php_regex.extractor.instance
        arguments: ['@.inner']
```

`regex:lint` reads the `Regex` constraints of the validator mapping files
FrameworkBundle hands the validator: `config/validator/*.yaml` and `*.xml`,
the files and directories of `framework.validation.mapping.paths`, and the
`validation.yaml` or `validation.xml` of each bundle, but those the
excludes leave out as they leave out a PHP file (`vendor/`). Each file is read with the
validator's own loader, nested constraints (`All`, `Collection`,
`Sequentially`) included, and each pattern is reported at the file and the
line that write it, its source naming the class and the member,
`validator:App\Entity\User::$name`:

```yaml
# config/validator/user.yaml
App\Entity\User:
    properties:
        name:
            - Regex: { pattern: '/[a-z/' }   # reported at config/validator/user.yaml:4
```

A pattern written over several lines, which no line spells whole, is
reported on the line of its class. A mapping file the validator cannot read,
or one that maps a property its class lacks, is reported as
`regex.lint.source.unreadable` with the validator's message. A constraint
written as an attribute, `#[Assert\Regex]`, is read from the PHP file (the
`symfony-validator` preset), once. `--no-validators` leaves the mapping files
out.

The `matches` operator of the Twig templates under the linted paths is read
too, as `preg_match()` of its literal: {% raw %}`{% if slug matches '/^[a-z]+$/' %}`{% endraw %}
is reported at the template, with `twig:matches` as its source (see the
[CLI guide](cli.md#twig-templates) for what Twig makes of the backslashes).
`--no-twig` leaves the templates out.

## Using the service

The container registers `php_regex.regex`, a private service autowirable as
`PHPRegex\Toolkit\Regex` — inject it like any other service:

```php
use PHPRegex\Toolkit\Regex;

final class PatternSupport
{
    public function __construct(private readonly Regex $regex) {}

    public function check(string $pattern): bool
    {
        return $this->regex->validate($pattern)->isValid;
    }
}
```

Every service of the bundle is private and named `php_regex.*`. Besides
`PHPRegex\Toolkit\Regex`, the application autowires only the validator of the
`ValidRegex` constraint, which the validator finds by its class name; the
other classes of the bundle are internal. The commands are lazy, built when
they run.

`validate()` returns the object [the Laravel facade returns](laravel.md#using-the-service): `$result->isValid`, `$result->error`,
`$result->caretSnippet`. [The API reference](../reference/api.md) lists every
method of the service — `parse`, `explain`, `redos`, `optimize`, `transpile`
and the rest.

## Validating a pattern a user submits

The `ValidRegex` constraint accepts a value that PCRE compiles, written as
`preg_match()` takes it: delimiters and flags included. It needs
`symfony/validator`. The verdict is the one `regex validate` gives, judged by
the bundle's `Regex` service with its limits, so a pattern longer than
`max_pattern_length` is refused too:

```php
use PHPRegex\Symfony\Validator\Constraints\ValidRegex;

final class SearchFilter
{
    #[ValidRegex]
    public string $pattern = '';

    #[ValidRegex(redos: true)]
    public string $routePattern = '';
}
```

- `message` (default {% raw %}`This value is not a valid regular expression: {{ error }}`{% endraw %})
  takes {% raw %}`{{ value }}`{% endraw %}, {% raw %}`{{ error }}`{% endraw %} (the library's message, `Unmatched closing
  parenthesis at position 4.` for `/abc)/`) and {% raw %}`{{ hint }}`{% endraw %} (how to fix it,
  or an empty string). The code is `ValidRegex::INVALID_ERROR`.
- `redos: true` also refuses a pattern whose [ReDoS](redos.md) severity reaches
  `redosThreshold`: `low`, `medium`, `high` (the default) or `critical`, as a
  string or a `RedosSeverity`. `/x*x*x*$/` (polynomial, `high`) is refused,
  `/a*a*$/` (`medium`) passes. `redosMessage` takes {% raw %}`{{ value }}`{% endraw %} and
  {% raw %}`{{ severity }}`{% endraw %}; the code is `ValidRegex::REDOS_ERROR`. An invalid pattern
  is never analysed for ReDoS.
  A pattern whose [search is quadratic](../reference/redos-analysis.md#the-cost-of-an-unanchored-search), as
  `/\s*$/`, ranks `medium`: one attempt is linear, the search is not.
- Null and the empty string are valid, as for every Symfony constraint: add
  `NotBlank` to refuse them.
- `message` and `redosMessage` are translation keys of the `validators`
  domain, as the messages of Symfony's own constraints are: the bundle ships
  their English catalogue (`Resources/translations/validators.en.xlf`), and
  your application translates them in its own `translations/validators.<locale>.*`
  files. {% raw %}`{{ error }}`{% endraw %} and {% raw %}`{{ hint }}`{% endraw %} are the library's English messages,
  not translated.

{% raw %}
```yaml
# translations/validators.fr.yaml
'This value is not a valid regular expression: {{ error }}': 'Cette valeur n''est pas une expression régulière valide : {{ error }}'
```
{% endraw %}

## How route requirements and security patterns are read

Each one is read as the pattern Symfony runs:

- A route requirement is a fragment of the compiled route. Its leading `^`
  or `\A` and its trailing `$` or `\z` are stripped once, as
  `Route::sanitizeRequirement()` does (`^^a` keeps one `^`), its groups
  are made non-capturing, a named group too where the application's
  `symfony/routing` drops its name (6.4.51, 7.4.24 and 8.1.12 on, never
  8.0: `(?<l>en|fr)` is read as `(?:en|fr)`, and a `\k<l>` after it names
  no group), and it is matched in a group named after the
  parameter with `{^...$}sD`, plus `i` for a host parameter and `u` when
  the route sets its `utf8` option: `\d+` on `{id}` is linted as
  `{^(?P<id>\d+)$}sD`. A requirement that starts with `/` or `#` is no
  delimited regex there either. A requirement that compiles alone but
  breaks the route is invalid: `[{]` leaves the router's braces
  unbalanced, `a\$` loses its `$` and escapes the group's `)`. What the
  router adds is not the requirement's to change: a useless `s` or `D`, a
  rewrite that only drops a flag, what `simplify` takes out, and a repeated unnamed group (the router
  makes it non-capturing), or a named one where the router drops its name,
  are not reported.
- A security `path` (in `access_control` or as a firewall `pattern`) is
  matched with `{...}sD`, and a `host` with `{...}i`, as written and without
  anchors: `path: /api` matches `/v1/api` too, and a space or a line feed
  at either end is part of the pattern, so `' ^/admin'` matches no path.
  `symfony/http-foundation` adds the `s` to a path since 6.4.46, 7.4.19
  and 8.1.7, and never on 8.0, and the `D` since 6.4.53, 7.4.26, 8.1.14
  and 8.2.1: a path is read with each modifier where the application's
  release adds it, and without it elsewhere, so that `.` takes the line
  feed a request path decodes `%0A` to, and `$` the one that ends it, only
  where Symfony lets them. An `access_control` path or host of `""` or `"0"` is none, as
  the security bundle reads it. The options a path opens with,
  `(*UTF)` or `(*LIMIT_MATCH=1000)`, are read there, as PCRE reads them,
  and a path ending on a comment of the `x` flag or on a `\Q` left open
  means what it means alone: `(?x)^/admin  # back office` takes every path
  under `/admin`. The rule of an `access_control` path PCRE refuses,
  `^/(admin`, is left out of the comparison and reported as skipped.
  A path under `(*UTF)` and one without it are compared on the request
  paths that are valid UTF-8, a character at a time for the one and a byte
  at a time for the other: `(*UTF)^/admin/users` before `^/admin` is a
  carve-out. A request path Symfony decodes into invalid UTF-8, `/%E9t%E9`,
  is not compared: PHP does not check it against a `(*UTF)` path, and PCRE2
  reads it as if it were valid, with no defined answer. Routes are compared
  the same way when only one sets the `utf8` option; such a route matches no
  path that is not valid UTF-8.

## The service and the lint judge for different targets

The `php_regex.regex` service (autowired as `PHPRegex\Toolkit\Regex`) runs in
your application: it judges patterns for the PHP running it, under the
locale it runs under, and `php_version` / `pcre_version` / `locale` do not
change that: a request may run under another `LC_CTYPE` than the console.

`regex:lint` judges the patterns of your code for the PHP your project
supports. It picks the target in this order:

1. `php_regex.php_version` and `php_regex.pcre_version`. A single version
   (`"8.2"`, `"8.2.4"`, `80200`) is judged alone. A Composer constraint
   (`">=8.1"`, `"^8.1 <8.7"`) is judged as a `require.php` range: from its
   lowest PHP, then at every later PHP it allows, and the report names
   `php_regex.php_version` as its `php_source`. A constraint that names no lowest
   version (`"<8.4"`, `"*"`), or a PHP_VERSION_ID inside a constraint
   (`">=80100"`), stops the container compile, see
   [Naming a range](cli.md#naming-a-range). A single version hides the wider
   range `composer.json` allows: write `">=8.1"`, or leave the key `null` to
   read `composer.json`;
2. `composer.json` in `%kernel.project_dir%`: `config.platform.php` if set,
   else the lowest version `require.php` allows, and then every pattern is also validated on
   the later PHP versions the constraint allows, as
   [the standalone command does](cli.md#several-php-versions);
3. the PHP running the command.

Each version is chosen on its own, and every version judged (the target,
each later version of the range, each version a guard or a marker keeps) gets
its PCRE2 in this order, the [order of every entry point](cli.md#target-php-and-pcre2):

1. `php_regex.pcre_version`, else the release `composer.json` in `%kernel.project_dir%` pins in `config.platform.lib-pcre`
   (`"10.42"`, or `"10.42.0"` as Composer spells it). A pin is used as is,
   older or newer than the one that PHP bundles;
2. the PCRE2 of the PHP running the command, when the version judged is its minor version:
   on a PHP 8.4.27 that links 10.49, PHP 8.4 is judged with 10.49;
3. the PCRE2 that PHP bundles: 10.32 for PHP 7.3, 10.33 for 7.4, 10.35 for
   8.0, 10.39 for 8.1, 10.40 for 8.2, 10.42 for 8.3, 10.44 for 8.4 and 8.5.

A `config.platform.lib-pcre` that names no PCRE2 release is passed over with
a notice.

The locale is `php_regex.locale`, else the one of the PHP
running the command (see
[Which locale judges a pattern](../concepts/pcre.md#which-locale-judges-a-pattern)):
its character tables decide the size of a few classes, and one the machine
cannot set is a configuration error. A `regex.json` in the project is the
configuration of the standalone `vendor/bin/regex` command, not of the
bundle.

The console report shows the target in its header. The JSON report carries it
as a top-level `target` object:

```json
{
    "target": {"php": "8.2", "pcre": "10.40", "locale": "C", "php_source": "php_regex.php_version", "pcre_source": null, "locale_source": null, "range": [{"php": "8.2", "pcre": "10.40"}]},
    "stats": {"errors": 0, "warnings": 0, "optimizations": 0, "redos_errors": 0, "infos": 0, "lint_errors": 0, "parser_fallbacks": 0, "not_analyzed": 0, "arguments_constant": 0, "arguments_finite_set": 0, "arguments_quoted_shell": 0, "arguments_raw_shell": 0, "arguments_opaque": 0},
    "results": []
}
```

`php_source` names where the PHP version came from: `php_regex.php_version`,
`composer.json require.php`, `composer.json config.platform.php` or
`running PHP`; `pcre_source` names `php_regex.pcre_version` when the PCRE2
release came from there, and `locale_source` `php_regex.locale` when the
locale did.

The report is the one `vendor/bin/regex lint --format=json` prints, and
`regex:explain`, `regex:compare` and `regex:transpile --format=json` print
the same documents as `vendor/bin/regex explain`, `compare` and `transpile`;
the [JSON output reference](../reference/json-output.md) lists every key.

`runtime_pcre_validation` compiles with the PHP that runs, which cannot tell
whether an older PHP accepts a pattern: the lint never uses it, whatever the
bundle says, and neither do `regex:explain`, `regex:compare` and
`regex:transpile`, which judge for the lint's target.

## Commands

| Command          | Description                                          |
|------------------|------------------------------------------------------|
| `regex:lint`     | Lint the regex patterns of your PHP code             |
| `regex:compare`  | Compare two patterns with automata                   |
| `regex:explain`  | Explain a pattern in plain English                   |
| `regex:routes`   | Detect route conflicts and overlaps                  |
| `regex:security` | Analyze access control ordering and firewall regexes |
| `regex:validator`| Audit Regex constraints against their HTML pattern   |
| `regex:analyze`  | Run the routes, security and validator analyzers     |
| `regex:transpile`| Translate a pattern for another regex engine         |

```bash
bin/console regex:lint
bin/console regex:lint src/ --format=json
bin/console regex:analyze --redos-threshold=medium
```

`--redos-threshold` takes the same values as `redos.threshold`, in any case.

`regex:lint` writes its banner and its report on stdout. Its steps, their
progress bars and an error that stops the run (`Error: Path not found:
src/Legacy`) go to stderr, as `regex lint` writes them, so
`bin/console regex:lint > lint.txt` keeps the report alone. The Symfony bundle and
the Laravel package run the same lint, and print it the same way. Under
`-v` the title names the author and the report ends on a request for a
GitHub star, as in `regex:routes`, `regex:security` and `regex:analyze`.

Under its summary line, the report says how many pattern arguments of the
PHP calls are built at run time, which no rule can verify, as `regex lint`
says it:

```
  Not verifiable: 3 pattern arguments (1 dynamic, 1 around a dynamic part, 1 around preg_quote())
```

The line is left out when there is none (see
[Arguments built at run time](cli.md#arguments-built-at-run-time)). The
command does not list them one by one:
`vendor/bin/regex lint --report-dynamic` does.

Every command is listed by `bin/console list`, and takes these arguments
and options. `regex:lint` refuses a `--jobs` that is not a whole number of 1
or more, a `--min-savings` that is not a whole number of 0 or more, and a
`--format` or an `--exclude` written without a value (`Missing value for
--exclude.`), with exit code 2 and stage `usage` in the JSON envelope, as
`regex lint` does. A `-j` that ends a bundle of short flags without a value,
`-vj`, is refused as a bare `--jobs` from `symfony/console` 7.1 on; with
an older console it reads as no `--jobs`.

| Command | Arguments | Options |
|---|---|---|
| `regex:lint` | `[paths]...` | `--exclude=...` (default: `exclude`), `--min-savings=1`, `-j`/`--jobs=N`, `--no-routes`, `--no-validators`, `--no-twig`, `--format=console\|json\|github\|checkstyle\|junit\|sarif\|gitlab` |
| `regex:routes` | | `--show-overlaps` (conflicts are always checked), `--reachability` |
| `regex:security` | | `--show-overlaps`, `-c`/`--config=<file>...`, `--skip-firewalls`, `--redos-threshold=high` |
| `regex:validator` | `[classes]...` | `--format=console\|json` |
| `regex:analyze` | | `--only=routes\|security\|validator...`, `--show-overlaps`, `-c`/`--config=<file>...`, `--skip-firewalls`, `--redos-threshold=high`, `--format=console\|json`, `--debug`, `--fail-on=shadowed,redos,critical` (also `overlap`, `validator`, `any`, `none`) |
| `regex:compare` | `<pattern1> <pattern2>` | `--method=intersection\|subset\|equivalence`, `--minimizer=hopcroft\|moore`, `--determinizer=subset_indexed\|subset` (defaults: `automata.*`), `--format=console\|json` |
| `regex:explain` | `<pattern>` | `--format=console\|html\|json` |
| `regex:transpile` | `<pattern>` | `-d`/`--dialect=js` (`javascript`, `js`, `html_pattern`, `html`, `python`, `py`, `go`, `golang`, `rust`, `rs`), `--python-version=<x.y>` (3.11 carries atomic groups), `--rust-regex-version=<x.y[.z]>` (the release of Rust's `regex` crate: 1.9 when left out, 1.13.2 needs nothing written around), `--format=console\|json` |

`regex:compare --method=subset` calls the first pattern a strict subset of
the second only when the second matches more strings; when the subset holds
both ways, it says the patterns are equivalent.

`regex:explain`, `regex:compare` and `regex:transpile` are the `explain`,
`compare` and `transpile` commands of `vendor/bin/regex`, and of the Laravel
package: the same options, lines, colours, exit codes and JSON. They judge
the patterns for the project's target, the one `regex:lint` judges for,
which their banner names:

```
PHPRegex 2.0.0

Runtime : PHP 8.4.28
Target  : PHP 8.4.28, PCRE2 10.49 (running PHP)

  [1/2] Pattern
      → /^[a-z]+$/

  [2/2] Explanation
      Regex matches
        Anchor: the start of the subject
        Character Class: any character in [ Range: from 'a' to 'z' ], one or more times
        Anchor: the end of the subject, or just before a newline (\n) that ends it
```

A verdict is `PASS`, `FAIL` or `WARN`, and a `WARN`, such as a translation
with a warning, exits with 0. `regex:explain` prints the explanation alone;
the ReDoS verdict of one pattern is what `vendor/bin/regex analyze` prints.
The standalone `vendor/bin/regex` takes more: `regex lint` its baseline
and check switches, and the commands that read one pattern a target
(`--php-version`, `--pcre-version`, `--locale`), where the bundle reads the
project's. `regex:lint` takes the options of the Laravel package's command
of the same name, under the same names and short forms. What stays the
bundle's own: `regex:routes`, `regex:security`
and `regex:analyze` read Symfony's router and security configuration;
Laravel's `regex:routes` finds the shadowed and overlapping routes with the
same analysis, and also lists and validates route constraints. An option
or an argument given from code, through an `ArrayInput`, is read as the
command line gives it: a number as its digits (`'--jobs' => 4`,
`'pattern' => 5`), a single value where several go as a list of one
(`'paths' => 'src'`), a flag as `true` or `false`. A list where one value
goes, a boolean for an option that takes a value, or anything but a
boolean for a flag, is refused with exit code 2 and a message naming the
option or the argument (`The "--format" option takes a string, array
given.`, `The "--no-routes" option takes a boolean, string given.`); the
flags of the application, `--verbose` among them, are read as Symfony
reads them. Every command writes an error that stops it to stderr,
`regex:analyze`, `regex:security`, `regex:validator` and `regex:routes`
included (`[ERROR] Router service is not available. …`); the standard
output holds the report alone, or the JSON envelope under `--format=json`.
An error line, and the progress bar of `regex:analyze`, take the colours
of the error output they are written to, not those of the standard
output.

Their console reports print what the configuration holds, paths, roles,
patterns and the attacks drawn from them, in display form: a line break, a
tab and a carriage return are written `\n`, `\t` and `\r`, another control
character `\xHH` (`\x1B`), a character that moves or hides text such as
U+2028 `\x{2028}`, and a console tag stays text. A pattern is spelled in its
own mode: without `u` that character is its bytes (`/a\xE2\x80\xA8/`), under
it `/a\x{2028}/u`. A value cannot open a line of its own or style the
report; the JSON report keeps each value as found.

`regex:routes --reachability` also reads each route against every route
the matcher tries before it at once, not one pair at a time: a request is
its method, scheme, host and path, and a route keeps the requests no earlier
route takes. `/n/{x}` (`\d+`) and `/n/{x}` (`[a-z]+`) declared before
`/n/{x}` (`\d+|[a-z]+`) leave it nothing, as do a route for `GET` and one for
`POST` before a route for both on the same path, though no single earlier
route takes all of its requests: the route is reported **shadowed by
several earlier routes together**, each with a request it is the first to
take from that route. The framework's compiled matcher tells which: it
serves the request to the route once the earlier one and the routes tried
after it are left out, and no longer once the earlier one is back. An
earlier route that takes no request first is not named, as a route for
`HEAD` declared after the one for `GET`, which takes the `HEAD` requests
too. Where the matcher shows one earlier route alone taking a request
first, the route is still reported shadowed by several routes together, as
the analysis reads them, and printed with that route alone, which may take
more of its requests than the analysis reads: `/{x<a/>}/` takes `/a/` as
is, where the analysis reads it as taking `/a//` alone. Two cases print
the requests the analysis draws unchecked: where the dumper refuses the
routes, as the router then refuses them, and where the matcher shows no
earlier route taking any of them first. The route is then printed with
each earlier route the analysis reads as taking one of its requests, and
the request drawn for it. A route for `GET` also takes the `GET` and `HEAD`
requests whose path differs from one of its own by the trailing slash
alone, which the matcher redirects, and is the one named for them,
whichever route the redirect lands on; a route with a condition takes
none, nor does a route on a host the analysis cannot read or the solver
gives up on, which has no verdict of its own either.
A route may lose its requests to one the analysis did not compare it with:
an earlier route the solver gives up on, one on such a host, one read in
another encoding, or one of two routes the router may try in either order,
as on `A.com` and `a.com`. The first two may take a `GET` request on
another scheme too, where the router redirects it for its slash. An
earlier route the solver reads may also take more than the analysis reads
it as taking, when its last variable may end on the slash or be empty:
`/p/{x<a|a/>}` on `http` redirects `GET https /p/a/`, and `/p/{x<a?>}/`
takes `/p/` as is. The report names the route that may lose its requests,
unless the framework's matcher serves it one, which proves that it is
reachable, or one earlier route alone shadows it, which the report says
already: `1 routes could not be compared with the routes before them all
together: letters (#2).`
A route ending on a variable whose value may end on the slash, or be
empty, may keep the path the router's optional slash ends after it:
`/{p<a/|b/>}` after `/{x<a>}` and `/{x<b>}` keeps `GET /a//`, and is
reachable. Such a route with no slash after its variable may read a path
of its own ending on the slash for the slash, and pass on the requests it
does not redirect: for those methods it is read as taking its paths that
end on no slash alone, so `/a/` after `/{x<.+?>}` keeps `POST /a/`, and is
reachable too, and as redirecting `GET` on its own schemes alone, as it
may take the path as is instead: after `/files/{p<.+?>}` on `https`,
`/files/{q<a/>}` keeps `GET http /files/a//`. A route with a slash after
its last text takes as is every path ending on the slash that its regex
matches with the optional slash, on its own schemes alone, and redirects
the others on any: after `/{x<.+>}/` on `https`, `/{y<a/>}` keeps
`GET http /a/`. A route whose last variable captures the slash, as
`/{any<.+>}` does, takes every path it matches as is: `/items/{id}/` for
`POST` after it is unreachable.
A reachable route comes with an example request, one the framework's
compiled matcher takes for that route as is, neither redirected nor passed
on: the analysis checks the request it draws on that matcher, a localized
route under its own name. When the matcher takes the request elsewhere, it
tries the same path under each method and scheme the route lists,
`POST /a/` where an earlier `/{x<.+?>}` for `GET` redirects `GET /a/`,
then draws again a few times, leaving out the paths with as many trailing
slashes that the route the matcher answered with matches, or the paths
ending on the one drawn when it answered with none. A reachable route
whose drawn requests all go elsewhere, or whose routes the dumper refuses,
as the router then refuses them, gets no example. A PHP warning the
matcher raises on one of those requests,
`preg_match(): Compilation failed` where it tried routes sharing a prefix
out of their order, stays out of the report: the matcher then answers with
none of those routes, and the analysis reads it so.

`regex:validator` needs Symfony Validator and its `validator` service:
`composer require symfony/validator`, which FrameworkBundle enables unless
`framework.validation` turns it off. Without that service the command
exits with code 2 before it reads a class, and `regex:analyze` reports its
validator section as a warning.

`regex:validator` audits the `Regex` constraints of the validated classes,
those the validator mapping files name and those `src/` declares with the
constraint, or the classes given, read through the application's
validator, so attributes and mapping files count as the validator counts
them. A form renders a `Regex` constraint as the HTML `pattern` attribute
`getHtmlPattern()` gives, and the browser compiles it as `^(?:pattern)$`
under the `v` flag. For each constraint the command reports:

- `html_pattern.dropped`: the pattern has flags, or a pair of delimiters
  such as `{^a$}`, so `getHtmlPattern()` gives no attribute and the browser
  checks nothing; the report suggests an
  `htmlPattern` written by the `html_pattern` target, and its message says
  whether the solver proved it accepts the same values (`/^[a-z]+$/i`
  gives `^[a-zA-Z]+$`, proved) or could not (`/^a++b$/i` gives
  `^[aA]+[bB]$`, a candidate to check by hand);
- `html_pattern.invalid`: a browser refuses to compile the attribute under
  `v`, and checks nothing: `[a-z0-9-]` (a class under `v` takes `-`
  escaped only), a possessive, an atomic group, `\h`, `\A`, `(?P<name>`,
  `\Q...\E`, an escape JavaScript does not know, a class or a group never
  closed, a `)` that closes none (a browser compiles the attribute alone
  before it wraps it in `^(?:...)$`, so `a)(b` is refused);
- `html_pattern.misread`: a browser compiles it but reads it otherwise than
  PCRE, a POSIX class as a nested class, `&&` as an intersection, `\v` as
  the vertical tab alone. An explicit `htmlPattern` is written for the
  browser: it is compared as a browser reads it, `\v` included, and one
  the comparison cannot read so (a POSIX class, `&&`) is reported as not
  compared;
- `html_pattern.looser` (an error) and `html_pattern.stricter` (a warning),
  with the shortest value the browser accepts and the server rejects, or
  the reverse. The browser side is read as JavaScript reads it: code points
  where a pattern without `u` reads bytes (`/^.{2}$/` refuses `aé`, which
  the browser lets through), `\w`, `\d` and `\b` over ASCII, `.` refusing
  U+2028, and only the values the browser checks: not the empty value,
  which neither the browser nor `Regex` checks, and none holding a line
  break, which no input holds. For a `match: false` pattern without `u`,
  a value the server accepts and the browser rejects is searched for only
  when the pattern matches the same UTF-8 values under `(*UTF)`; else the
  report says it was not. A constraint with a `normalizer` matches the
  normalized value, which the audit does not model: its HTML pattern is
  checked for what a browser compiles, and reported as not compared.

Across the constraints of a property, in a shared validation group, it
reports a `Length` no non-empty value of the pattern fits
(`length.contradiction`): `/^(?:a|aaa)$/` and `Length(exactly: 2)` leave no
value, though the lengths 1 and 3 straddle 2. It also reports a value a
`Choice` offers that the pattern rejects (`choice.rejected`), not one a
`match: false` `Choice` refuses, and two `Regex` constraints no
non-empty value passes together (`regex.contradiction`): `/^a*$/` and
`/^b*$/` share the empty value alone. `Regex` does not check an
empty value: the message says whether one can still pass, or whether a
`NotBlank` or the `Length` refuses it in every group both constraints
run in. A question the solver cannot answer
(`length.unchecked`, `regex.unchecked`, `html_pattern.unchecked`) is a
warning of the section, as is a class or a mapping file it cannot read:
the summary then says the audit is incomplete, or that a check could not
be made, never that every constraint agrees. The command exits 1 on an
error; `regex:analyze` runs the same section and fails on it with
`--fail-on=validator`.

```bash
bin/console regex:validator
bin/console regex:validator 'App\Entity\User' --format=json
bin/console regex:analyze --only=validator --fail-on=validator
```

`regex:routes` reads the routes in the order they are declared, as the router
matches them: the first route that matches a request wins it. A route is
**shadowed** when an earlier route takes every request it takes, every path
it matches, its methods, its schemes and its host included, so it can never
be reached. Two routes that share some requests but not all are an
**overlap**, listed with `--show-overlaps`: `/blog/{slug}` (`[a-z]+`) declared
before `/blog/{id}` (`\d+|new`) takes `/blog/new`, and a route for `GET` and
`POST` declared before a route for `GET` and `PUT` on the same path leaves
it the `PUT` requests. A route declared before a wider one, strictly
narrower by path or with all its requests among the later route's, is a
**carve-out**, the order the router expects, and is not reported, as an
`access_control` rule is: `/users/list` before `/users/{id}`, a route for
`GET` before a route for `GET` and `POST` on the same path, a route for
`https` before one for any scheme, a route for a host before one for any
host. Two hosts the analysis cannot compare,
a host it cannot read or one the solver gives up on (a conditional in a
host requirement, say, or `{a}.{sub}.example.com`, whose two variables
the router compiles into possessive repeats), leave the paths to decide
whether the routes conflict, and the finding notes
`Host requirements were not evaluated.` No verdict calls a route
unreachable on a host the analysis did not read: a pair the paths alone
would make shadowed is an overlap, as `/p` on `app-{sub}.example.com`
before `/p` on `{a}.{sub}.example.com` is, `www.x.example.com/p` reaching
the later route. An earlier route that names no host takes every one, so
it shadows a later route whose host was not read as the paths say. Two
routes whose hosts part on
letter case alone, `A.COM` and `a.com`, or `A.{sub}.example.com` and
`a.{sub}.example.com`, are counted among the pairs
skipped: the router sorts the routes that name a host by the end of it,
letter case included, and may try the later one first. Before
`symfony/routing` 6.4.51, 7.4.24 and 8.1.12, and on 8.0, it also sorts them
on every variable of a host, and may try a route on
`app-{sub}.example.com` before an earlier one on `{sub}.example.com`,
which takes the same hosts: on those releases, two routes on distinct
hosts whose shared end holds a variable next to other characters in its
label, or one whose requirement may match a dot, `.+`, as the router has
read it since (word characters, `\d`, `\w` and classes of them match
none), are counted among the pairs skipped too, and `--reachability`
reads the earlier one as taking nothing from the later. Since those releases the
router keeps their order, and the pair is read as declared. A route that names no method or no
scheme takes any; one given only empty ones, `setMethods([''])` or
`setSchemes([''])`, takes no request, as Symfony's matchers read it, and
conflicts with no other route. A route for `GET` takes the `HEAD` requests
too, as the router sends them: a later route for `HEAD` only on the same
path is shadowed, and a route for `HEAD` only declared before a route for
`GET` on the same path is a carve-out that serves both. The report suggests
moving a later route first, or merging two routes on the same paths, only
where neither would leave a route unreachable. The router redirects a `GET`
or `HEAD` request whose path differs from a route's by a trailing slash
alone to that route, and tries no later one: `/foo/` declared before
`/foo` takes `GET /foo`, so the later route is shadowed when it takes only
`GET` and `HEAD`, and an overlap otherwise; the report then suggests paths
that differ by more than the slash. A route carved out of a catch-all,
`/admin` declared before `/{path<.*>}`, takes `GET /admin/` the same way:
that is the router normalising the slash, not a conflict, and the pair is
not reported. The router checks the slash before the
scheme: a later route on another scheme loses those requests too, and
keeps on its own scheme the paths both routes match: `/{x<a|b>}.html` on
`https` before `/{y<a\.html|b\.html/>}` on `http` is an overlap, the later
route serving `http://…/a.html` and losing `/b.html/` to the redirect. A
later route serves the path a redirect leads to when it matches it: one
that matches every path of the earlier one, `/{path<.*>}` on `http` after
`/admin` on `https`, loses none. Where it serves the path the shortest
redirected one leads to but not every path of the earlier route,
`/files/{path<[a-z/]+>}` on `http` after `/files/{name}` on `https`, which
paths it loses is a question on three languages the solver does not
answer, and the pair is counted among the pairs skipped. Where the
earlier route ends on a variable a value of which may end on the slash or
be empty, `.+?` or `[a-z]*`, the router matches a path ending on the slash
as is, on that route's schemes, or redirects it, as PCRE captured the
value: on another scheme such a pair is counted among the pairs skipped, a
later route it matches only with the slash, `/{y<a/>}/` after
`/{x<a/?>}`, is shadowed only when the earlier route takes every scheme of
it, and a later route for other methods than `GET` and `HEAD` keeps those
on its paths ending on the slash, `/files/{name}/` after
`/files/{path<.+?>}` being an overlap. A variable that is not optional,
whose requirement repeats one character of a set holding the slash,
greedily or possessively and with no bound, `.+`, `[^?]*` or `[\w/]++`,
captures the slash of every path its route matches: the router takes the
path as is and redirects none, so `/files/{name}/` after
`/files/{path<.+>}` is shadowed for any method, and on another scheme the
pair is no conflict, the later route keeping its requests. The default
requirement `[^/]++`, or `\d+`, redirects whatever that order, and the
pair is read as any other. A requirement holding a lookaround, a boundary or an anchor reads
the route around the variable, `(?<=e)a/` matching after `pre` alone, and
counts as one that may end on the slash. A later
route whose paths the earlier one matches in part and redirects for the
rest, `/{y<a|b>}/` after `/{x<a|b/>}/`, is shadowed the same way. A
route that takes no `GET` request redirects none. The router writes its
own optional slash after every route it tries with a regex, and takes as is
the path that slash ends when the value PCRE captured for the variable the
route ends on ends on the slash, or is empty: `/{p<admin/>}` takes
`/admin//` too, `/a{y<b?>}` takes `/a/`, and `/{p<a/>}/` takes `/a/`. An
optional variable left out leaves the value before it, which may end on
the slash: the router reads the path for its slash only where the path,
its trailing slashes trimmed off, is one of the route, so
`/{a<x/>}{b<\d+>?1}` takes `/x//` as is, `/x` being none of its paths.
A route ending on two slashes after other text than a variable takes the
path with one of them as is too, the router trimming one off before its
optional slash: `/{p}//` takes `/x/`, and after `/{a<[^/]+//>}`, which
takes `/x//`, it keeps `GET /x/`, an overlap. Such a path the earlier
route takes on its own schemes alone, where it redirects the path with no
slash on any: `/{q<[^/]+/>}` after `/{p}//` on `https` keeps
`GET http /x/`, an overlap, and `/{y<a>}` after `/{x<a>}/` on `https` is
shadowed. A later route keeps such a
path when the earlier one neither takes nor
redirects it: `/{p<admin/>}` after `/{x<admin>}` is an overlap, the
earlier route redirecting `GET /admin/` and the later one keeping
`GET /admin//`, as are `/{p<admin/>}/` after `/{x<admin>}`, which loses
to the redirect the `GET /admin/` it takes as is, `/{y<a/>}` after
`/{x<a>}/`, `/{y<a//>}` after
`/{x<a/?>}`, `/{a<x/>}{b<\d+>?1}` after `/x/{b<\d+>?1}`, which keeps
`GET /x//`, and, for the `POST` requests of `/a/`, `/a{y<b?>}` after
`/{x<a|ab>}`. It is shadowed where the earlier route takes that path too:
`/{y<a/>}` after `/{x<a|a/>}`. The router looks a route
with no variable up by its path before it tries any route with a regex,
unless a route it tries with a regex and sorts before it matches that
path, the routes sorted by host first when one names a host, as the
router's dumper reads them. A route tried with a regex takes its path with
one slash at most. How many trailing slashes of the request the router
reads on a route it looks up by its path depends on the release, and the
analysis reads them as the application's `symfony/routing` does. Before
6.4.51, 7.4.24 and 8.1.12, and on 8.0, it trims every trailing slash off
the request first: `/admin` redirects `GET /admin//` too, so
`/{p<admin//>}` and `/{p<admin/>}` after it are shadowed, as
`/blog{slash}` (`/?`) is after `/blog`, `/admin/` takes `/admin//` as is,
for any method on its own schemes, and `/` answers `GET //` with a 404, as
does a root route the router tries with a regex. A route with no variable
therefore takes the requests of a route tried with a regex declared before
it, `/admin/` those of `/{x<admin//>}`: the pair is read in the order the
router tries them, noted, and offered distinct paths, which a reorder
would not give. Since those releases, it looks a route up for a request
with one trailing slash at most, as it reads a route tried with a regex,
and tries the routes with a regex on a request with more: `/{p<admin//>}`
after `/admin` keeps `GET /admin//`, as `/{p<admin/>}` and `/blog{slash}`
(`/?`) keep it for the optional slash the router reads after their value,
an overlap, and `/` takes no request but its own,
`GET //` going on to the routes after it, as it does, before 7.4.26,
8.1.14 and 8.2.1, with every other path made only of slashes it reads
with its last variable left out, from a route the router tries with a
regex that takes `/` and reads `//` for its slash, that variable left
out: `/{y<a?>}` after `/{x<[^/]+>?}` keeps `GET //`, and `/{x<.*>}/`
after `/{a<.*>}/{b?}` keeps `GET //` and `GET ///`, an overlap, where a
second `/{a<.*>}/{b?}`, which passes them on too, is shadowed. A route
`/` is no path of takes such a path as is, as does one that reads it with
a value of that variable alone: `/{p</>}` after `/{a<//?>}{b<1>?}` is
shadowed, and `/{p<///>}` after `/{a</?>}{b<//>?}`, which takes `////`
with a value of `b`. A
later route ending on a variable that may end on the
slash, with no slash after it, `/{y<a|a/|b>}`, reads a path of its own
ending on the slash for the slash, as PCRE captures the value: it
redirects `GET /a/` to `/a`, and passes `POST /a/` on to the routes after
it. Since 7.4.26, 8.1.14 and 8.2.1, the router reads no path ending on
two slashes for the slash: a route ending on a variable with no slash
after it takes such a path as is, for any method, where, its last
variable left out, it redirected `GET /x//` to `/x` and passed
`POST /x//` on, as `/{a<.+>}/{b?}` did, and `/{x<[^/]+>?}` takes `//`,
so `/{y<a?>}` after it is shadowed there. A route that takes no `GET`
redirects nothing, and passes the `HEAD` request on as well:
`/files/{q<a>}/` for `HEAD` after
`/files/{p<a|a/>}` for `HEAD` keeps `HEAD /files/a/`. A request it passes
on is none it loses, nor is one the earlier route
passes on, so a pair whose shortest shared path either route passes on
for the methods both routes take is counted among the pairs skipped; a
redirect of an earlier route leading to
a path it reads for its slash still loses it the request. Each such
finding notes what the router does with the
request: it redirects it to the earlier route, matches it as is where the
earlier route ends on a variable whose value PCRE captures with the slash,
or on a path ending on two slashes since 7.4.26, 8.1.14 and 8.2.1, or,
for `//` after `/` on a release that trims every slash, answers it with a
404.

`regex:security` reads `access_control` the same way: the first rule whose
path, host, methods, addresses, port, route and attributes take a request
applies to it. A later rule is **shadowed** when an earlier one takes every
request it takes, its path, its host, its methods, its addresses, its port,
its route and its attributes included: it never applies.
An earlier rule is a **carve-out** of a later one when its path is strictly
narrower, or when it takes only requests the later one takes too: that is
the order `access_control` expects, and it is never reported.

```yaml
access_control:
    - { path: ^/admin/public, roles: PUBLIC_ACCESS }   # a carve-out of the next rule
    - { path: ^/admin, roles: ROLE_ADMIN }
```

The path of a request always starts with `/`, so `^/` takes every request: a
rule after `{ path: ^/ }` with no method, host or other condition is
shadowed, one with no `path` included. Before `symfony/http-foundation`
6.4.29 a request for `/index.phpadmin` has the path `admin`, which `^/` does
not take: where such a release is installed, a rule with no `path` after
`{ path: ^/ }` is not reported.

A rule whose path matches no request never applies, and protects nothing:
with `{ path: ^admin, roles: ROLE_ADMIN }` alone, `/admin` is open to
everyone. It is reported, and the command exits with 1 as for a shadowed
rule:

```text
FAIL  1 rules match no path.

FAIL  #1 (config/packages/security.yaml:3) matches no path
   ↳ Rule: #1 config/packages/security.yaml:3  path=^admin  roles=ROLE_ADMIN
   ↳ Note: Every path starts with "/", and none matches this one: the rule never applies.
```

Before `symfony/http-foundation` 6.4.29, `^admin` takes `/index.phpadmin`
and is not reported.

Any other pair of rules that share a request is an **overlap**, listed with
`--show-overlaps`: the order decides which rule applies to the requests both
take. `{ path: ^/admin, methods: [GET] }` before `{ path: ^/admin/users }`
leaves `POST /admin/users` to the later rule, an overlap and not a shadow.
Roles, methods and addresses are read as the security bundle reads them,
trimmed of nothing: a string of roles or methods is split on its commas
once its parameters are resolved (`roles: '%admin_roles%'` holding
`ROLE_A,ROLE_B` is two roles, `['%admin_roles%']` one),
the request matchers split each method and each address on its commas
(`['GET,POST']` takes `GET` and `POST`), and a method written ` get` takes
no request. A rule is open to everyone for `PUBLIC_ACCESS` written so and
alone (`IS_AUTHENTICATED_ANONYMOUSLY` grants nothing since Symfony 6.0), or
with neither roles nor an `allow_if`: Symfony then asks for nothing. Any
other rule is restricted, one with an `allow_if` included, whatever its
roles, and so is `roles: [~]`, whose one item no voter grants. An open rule
that shadows a restricted one is critical. A rule whose
roles are read from the environment is called neither, as only their value
tells, unless it has an `allow_if`.
Each key is read under every name the bundle gives it: `role`, `method`,
`ip` and `attribute` beside `roles`, `methods`, `ips` and `attributes`,
`rule` and `firewall` beside `access_control` and `firewalls`, and a dash for
an underscore (`allow-if`). `role: 'ROLE_A, ROLE_B'` is one role, commas
included, `attribute: { key: _format, value: json }` one attribute, and the
list wins where both are written, an empty one too: `roles: [], role: ROLE_A`
is open to everyone. A null or a boolean in a list of methods stays in it,
and takes no request: `methods: [~]` is not a rule for every method.
An `allow_if` is read as the installed security bundle reads it: `true` is an
expression everywhere, and `"0"`, `0` or `false`, written so or held by a
parameter, is one since Symfony 6.4.53, 7.4.26, 8.1.14 and 8.2.1, and none
before.
Addresses, a route and attributes are compared as written: an earlier rule
holding a route or an attribute the later one does not require the same way
leaves it the other requests, so `{ route: app_login }` before
`{ path: ^/admin }` is an overlap. Two rules for different ports share no
request. A rule for `GET` takes the `HEAD` requests too where the
application's `symfony/http-foundation` sends them to it, as the router
does (6.4.50, 7.4.23 and 8.1.11 on, never 8.0): there a rule for `HEAD`
only declared after a rule for `GET` on its paths is shadowed, and one
declared before it is a carve-out. A host the analysis cannot read, or one the
solver gives up on (a backreference, say), leaves
the paths to decide, and the finding notes `Host restrictions are not
evaluated.`; `allow_if` and `requires_channel` decide access, not
which rule applies, and play no part.

The solver gives up on some paths too: one with a backreference, or two
whose comparison reaches a limit. The report then names the two rules, with
no option needed, since the order may be wrong there and only you can tell:

```yaml
access_control:
    - { path: '^/(a|b)/\1', roles: PUBLIC_ACCESS }   # takes /a/a
    - { path: '^/a/a', roles: ROLE_ADMIN }           # never applies
```

```text
WARN  1 pairs of access_control rules could not be compared: #1 (config/packages/security.yaml:3) with #2 (config/packages/security.yaml:4).
WARN  No access_control conflicts detected, but not every rule could be compared.
```

It names five pairs at most, then says how many more there are; `-v` lists
the first hundred, each with the reason. An open rule before a restricted one comes first.
Two paths that start with different texts share no request, `^/api/(a|b)/\1`
and `^/login` for example, and their pair is not named.

A pair is named too where the PCRE2 the application runs may miss a match of
a path or a host. Before PCRE2 10.45, and PHP 8.1 to 8.5 bundle an older
one, a pattern that opens with a lookahead may find nothing where it should:
`(?=/admin).*/` does not take `/admin`, where `^(?=/admin).*/` does (see
[What the Solver Refuses](../reference/logic-solver.md#what-the-solver-refuses)).
On every release, a pattern under `(*CRLF)`, `(*ANYCRLF)` or `(*ANY)` may
miss a match that starts between a `\r` and the `\n` after it:
`(*ANYCRLF)\s\z` does not take `/%0D%0A`. Such a pair is not named where the
two patterns describe no request in common, or where the other rule takes
every request this one describes.

A rule compared with each earlier one alone, and not with several of them
together, is named in a warning of its own. The summary passes only when
every rule was compared: a file, a rule or a pair left out, or a host not
read, makes it a warning, as a file or a firewall left out does for the
firewalls. A warning never changes the exit code: with no conflict and no
risky firewall, `regex:security` exits with 0.

`regex:routes` does the same with the pairs of routes it leaves without a
verdict: `1 pairs of routes could not be compared: words (#1) with letters
(#2).`

`regex:security` and `regex:analyze` read the security configuration the
application runs with, as `bin/console debug:config security` shows it:
`config/packages/security.yaml`, `security.php` or any other file the kernel
loads, in any YAML shape (block or flow lists, anchors and aliases,
`when@<env>` blocks), with its `%parameters%` resolved, as the kernel
resolves them, and checked as the bundle checks what they hold:
`port: '%admin_port%'` is the port the parameter holds, a parameter holding
a list gives a rule its roles, methods or addresses, and one holding the
string `'8080'` as a port is refused, as the bundle refuses it.
An `%env()%` value is known at run time only, in the environment the
application runs in: it is never read from the one the command runs in,
not even its `env()` default, and a rule holding one in its path, host,
addresses, route or attributes is restricted to a value the analysis cannot
know. Through that value it shadows no later rule, a later rule holding one
is shadowed only by an earlier rule that takes every value of it, and the
finding notes `Values read from the environment are not evaluated: host.`;
one on a path read from the environment gives no example path.
The same expression, the same processors over the same variable, gives the
same value: two rules with `host: '%env(ADMIN_HOST)%'`, written so or
through a parameter, compare as holding one host, and
`'%env(trim:ADMIN_HOST)%'` is another value, as is an attribute written
`'%%env(FORMAT)%%'`, the text itself. A firewall whose pattern holds
an `%env()%` value is skipped. A `port` or `methods` read
from the environment is refused: the security bundle builds the port
matcher, and upper-cases the methods, when the container is compiled, from
the environment of the machine that compiles, which the analysis never
reads. Before Symfony 8.2 the bundle refuses such a value and the
application does not boot; from 8.2 on it boots where the variable is set.
Each finding names the file and the line its value is written on, or
`security configuration` when no `security.*` file under `config/` writes it.
A rule with no path, host, `route`, `request_matcher` or `allow_if`, such as
`{ roles: ROLE_USER }`, is found by its roles, `ips`, `methods` or
`requires_channel`, on the line that opens its entry.
`--config=<file>` analyzes that YAML file instead, read with `symfony/yaml`
(`composer require symfony/yaml`), its `%parameters%` taken from its own
`parameters` and then from the application's, as its compiled container
holds them, a parameter a compiler pass sets included, its `%env()%` values
left unknown as above: a parameter the application reads from the
environment stays unknown too. The application's container is built only
when the file asks for one of its parameters.

A security configuration either command cannot read stops it with exit code 2:
a `--config` file that is missing, is not YAML or does not parse, a parameter
nothing defines, a configuration the SecurityBundle refuses (a `port` or
`methods` read from the environment among them, the message naming the
field and the rule), `symfony/yaml` not installed. `regex:analyze --format=json` prints the
[error envelope](../reference/json-output.md#the-error-envelope), stage
`config`. An application without the SecurityBundle has no security
configuration: `regex:security` stops with exit code 2 and says so, and
`regex:analyze` prints it as a warning.

`regex:lint` reads the functions marked `#[RegexPattern]` (or PhpStorm's
`#[Language('RegExp')]`) in the configured `paths`, with `exclude` where they are linted, and
in `%kernel.project_dir%/vendor`, whatever `exclude` says; one marked in the
project, under a condition or not, wins over a copy in `vendor/`. A call to
one is linted as a `preg_*()` call (see
[the CLI guide](cli.md#patterns-behind-a-wrapper)); every rule it can report is
catalogued in [Lint rules](../reference/rules.md).

## ReDoS findings

With `redos.enabled: true`, `regex:lint` adds the ReDoS issue,
`regex.lint.redos`, to the lint findings of each pattern at or above
`redos.threshold`, as `vendor/bin/regex lint --redos` does (see
[the CLI guide](cli.md#7-lint-your-codebase)): the verdict's headline, such as
`Exponential backtracking (proven)`, then the severity, the confidence and the
attack.

`regex:security` and `regex:analyze` run the same analysis on the `pattern` of
each firewall. A finding names the verdict and, when it was proven, the attack:

```yaml
# config/packages/security.yaml
security:
    firewalls:
        api:
            pattern: ^/api/(\w+/?)+$
            stateless: true
```

```bash
bin/console regex:security
```

```
 Security Firewall Regex

Firewalls : 1
ReDoS >=  : high
Flagged   : 1

   FAIL  1 firewall regex patterns exceed the ReDoS threshold.

   CRIT  api (config/packages/security.yaml:4)
      ↳ Severity: CRITICAL
      ↳ Verdict: Exponential backtracking (proven)
      ↳ Score: 10
      ↳ Pattern: ^/api/(\w+/?)+$
      ↳ Attack: "/api/" . "0" x n . "!"
```

`"/api/" . "0" x n . "!"` reads as PHP: `"/api/" . str_repeat("0", $n) .
"!"`, a request path that makes `preg_match()` give up from 19 repetitions
under PHP's default limits. `regex:routes` and `regex:security` print the
sections of `regex:analyze`, the same analysis printed the same way, and
the JSON report of `regex:analyze` carries the rows as details:

```json
{
    "kind": "redos",
    "severity": "critical",
    "title": "api (config/packages/security.yaml:4)",
    "details": [
        {"label": "Severity", "value": "CRITICAL", "kind": "text"},
        {"label": "Verdict", "value": "Exponential backtracking (proven)", "kind": "text"},
        {"label": "Score", "value": "10", "kind": "text"},
        {"label": "Pattern", "value": "^/api/(\\w+/?)+$", "kind": "pattern"},
        {"label": "Attack", "value": "\"/api/\" . \"0\" x n . \"!\"", "kind": "text"}
    ],
    "notes": []
}
```

The [ReDoS guide](redos.md) explains the verdicts and the attack, and the
[JSON output reference](../reference/json-output.md#symfony-analyze) lists
every key of the `regex:analyze` report.

Each command exits with 0 when it found nothing wrong, 1 when the patterns or
the files it judged have a problem, and 2 when an option or the configuration
cannot be used (see [the CLI guide](cli.md#exit-codes)).
Under `-q` the report is silenced and the reason the run failed is not: one
`Error:` line on the error output, such as `Error: 2 issues found.` or the
refused option.

## Upgrading from 1.x

See [UPGRADE-2.0.md](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md): `exclude_paths` is now `exclude`,
`analysis.ignore_patterns` is merged into `redos.ignored_patterns`, and
`analysis.redos_threshold` is gone. A 1.x key stops the container compile with
Symfony's own unrecognized-option message, naming the key and the valid
options.

`redos.enabled: true` now makes `regex:lint` report ReDoS findings: 1.x read
the setting and never ran the analysis. Expect new warnings on the first run.
