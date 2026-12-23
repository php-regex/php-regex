<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=3">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=3">
        <img src="art/banner.png?v=3" alt="PHPRegex CLI" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-cli"><img src="https://img.shields.io/packagist/dt/php-regex/regex-cli.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-cli"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-cli.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex CLI
============

The regex console: eighteen subcommands to parse, explain, validate, lint, hunt ReDoS, transpile, diagram and debug patterns — also shipped as a self-updating regex.phar.

Documentation: [php-regex.com](https://php-regex.com) — the [CLI guide](https://php-regex.com/guides/cli/) takes the eighteen subcommands one by one.

Features
--------

- Lints a whole codebase: patterns extracted from `preg_*` calls, `RegexIterator` and `filter_var()`, eight library presets and your own helpers, followed through the constants, variables and properties that hold them and the concatenations, interpolations and `sprintf()` calls that build them, then judged by 56 lint rules; the pattern arguments built at run time are counted, and `--report-dynamic` lists them.
- ReDoS verdicts proven on a model of PCRE's backtracking, with the input that triggers a vulnerable pattern; confirmed mode replays it on the running PCRE — plus a benchmark command.
- Automata comparison of two patterns: intersection, subset, equivalence, with counter-examples.
- Transpiles PCRE patterns to JavaScript, HTML `pattern` attributes, Python, Go and Rust; renders the AST as text or SVG and the NFA as DOT or Mermaid.
- CI-ready reports in five formats with three stable exit codes, and a self-updating `regex.phar`.

Installation
------------

```bash
composer require --dev php-regex/regex-cli
```

The binary is `vendor/bin/regex` and requires PHP 8.1+.

### Standalone phar

```bash
curl -Ls https://github.com/php-regex/php-regex/releases/latest/download/regex.phar -o ~/.local/bin/regex && chmod +x ~/.local/bin/regex
regex self-update
```

The phar is built from the release tag by a GitHub Actions workflow and
attested: `gh attestation verify ~/.local/bin/regex --repo php-regex/php-regex`
checks that yours is that build.

Commands
--------

| Command | Description | Command | Description |
|---------|-------------|---------|-------------|
| `parse` | Parse and recompile a pattern | `highlight` | Highlight a regex for display |
| `analyze` | Parse, validate, analyze ReDoS risk | `validate` | Validate a pattern |
| `compare` | Compare two patterns (automata) | `transpile` | Transpile to js, html, python, go or rust |
| `explain` | Explain a pattern in plain language | `lint` | Lint patterns in PHP sources |
| `debug` | Deep ReDoS analysis, heatmap | `version` | Display version information |
| `redos` | Benchmark patterns for ReDoS | `self-update` | Update the phar in place |
| `diagram` | AST diagram, text or SVG | `help` | Display the help message |
| `graph` | NFA graph, DOT or Mermaid | `format` | Lay a pattern out over lines, or compact it |
| `lsp` | Run the language server (the phar carries it) | `generate` | Draw strings a pattern matches, or near misses it refuses |

Configuration
-------------

Global options:

| Option | Effect |
|--------|--------|
| `--ansi` / `--no-ansi` | Force or disable ANSI output |
| `-q`, `--quiet` | Silence the output, the warnings and the notes, never the errors |
| `--silent` | Write nothing, the errors included: the exit code alone says how the run went |
| `--no-visuals` | Disable banner and section visuals |
| `--php-version <ver>` | Target PHP version or range for validation, as `8.1` or `>=8.1` |
| `--pcre-version <ver>` | Target PCRE2 release for validation |
| `--locale <name>` | Target `LC_CTYPE` locale for validation |
| `--cache-dir <dir>` | Keep the Unicode class scans in `<dir>` for the next run |

`lint` reads defaults from `regex.json` or `regex.dist.json` in the working directory — paths, excludes, extraction interop, which checks run. Command-line options win; `--output <file>` writes the report to a file.

Every command exits `0` when it found nothing wrong, `1` when the patterns or files it judged have a problem, `2` when the command line or configuration cannot be used.

Usage
-----

Validate a pattern — the hello world of the console (outputs below come from `--no-visuals` runs):

```bash
vendor/bin/regex validate '/^[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}$/i' --no-visuals
#   Pattern: /^[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}$/i
#   Status: OK

vendor/bin/regex validate '/(?<=a+)b/' --no-visuals  # exits 1
#   Pattern: /(?<=a+)b/
#   Status: INVALID
#   Lookbehind is unbounded. PCRE requires a bounded maximum length.
# Line 1: (?<=a+)b
#         ^
```

`analyze` adds a ReDoS report before explaining the pattern:

```bash
vendor/bin/regex analyze '/(a+)+$/' --no-visuals
#   Pattern: /(a+)+$/
#   Parse: OK
#   Valid: yes
#   Status: Exponential backtracking (proven)
#   Severity: CRITICAL (score 10)
#   Mode: THEORETICAL
#   Confidence: MEDIUM, the attack is proven but not replayed on PCRE (--redos-mode=confirmed replays it)
#   Attack: "a" x n . "!"
#   Hotspot:   0-5
```

`lint` walks PHP sources and reports in five formats; with `--format=github` each finding becomes an annotation GitHub renders natively:

```bash
vendor/bin/regex lint src/ --format=github --no-visuals
# Target: PHP 8.2, PCRE2 10.40 (composer.json require.php)
# ::notice file=src/demo.php,line=3,col=12,title=Lint (regex.lint.group.quantifiedCapture)::Quantified capturing group 1 "(a+)" with "+": only the last iteration's capture is retained.%0ASuggestion: Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.%0ARead more: https://php-regex.com/reference/rules/quantified-capturing-group/
# ::warning file=src/demo.php,line=3,col=12,title=Lint (regex.lint.quantifier.nested)::Nested quantifiers in capturing group 1 "(a+)" can cause catastrophic backtracking.%0ASuggestion: Consider atomic groups (?>...) or possessive quantifiers — verify the rewrite still matches everything you need.%0ARead more: https://php-regex.com/reference/rules/nested-quantifiers-redos-risk/
```

`transpile` writes the pattern for another engine:

```bash
vendor/bin/regex transpile '/[a-z]+\d/' --dialect=js --no-visuals
# PASS Transpiled to JavaScript.
# Literal     : /[a-z]+\d/
# Constructor : new RegExp("[a-z]+\\d", "")
```

Documentation
-------------

- [Quick start](https://php-regex.com/quick-start/) — from installation to a first analysis.
- [CLI guide](https://php-regex.com/guides/cli/) — every subcommand in depth, the lint configuration file, CI recipes.
- [ReDoS guide](https://php-regex.com/guides/redos/) — the risky shapes, the two analysis modes, mitigation.
- [Backward compatibility](https://php-regex.com/reference/backward-compatibility/) — the promise that holds across 2.x.

Resources
---------

* [Upgrading from 1.x](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md) — moving from `yoeunes/regex-parser` 1.3 to 2.0, every change that needs one on your side
* [Changelog](CHANGELOG.md)
* [All PHPRegex packages](https://github.com/php-regex/php-regex), released with their siblings under one version number
* [Report issues](https://github.com/php-regex/php-regex/issues) and [send pull requests](https://github.com/php-regex/php-regex/pulls) in the [main PHPRegex repository](https://github.com/php-regex/php-regex)

Sponsors
---------

[![Sponsor](https://img.shields.io/badge/Sponsor-%E2%9D%A4-db61a2?logo=github)](https://github.com/sponsors/yoeunes)

This package belongs to the **Linter & ReDoS** spot, which one company backs for a whole release. The spot is open
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-cli` that Composer installs — and on its documentation pages.
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-linter-redos).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).

License
-------

MIT. See [LICENSE](https://github.com/php-regex/php-regex/blob/2.x/LICENSE).
