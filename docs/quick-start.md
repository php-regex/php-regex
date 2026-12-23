---
description: "Install PHPRegex and run your first regex analysis in five minutes with the CLI or the PHP API."
head_title: "PHPRegex quick start: install and first analysis"
redirect_from:
  - /QUICK_START.html
---
# Quick Start

This page is the shortest path from installation to a useful result. It does not teach regular expressions; the [tutorial](/tutorial/) does that. When this page ends, the linked guide picks up the deeper workflow.

## Installation

{% include install.html package="php-regex/regex-cli" dev=true inline=true %}

You need PHP {{ site.data.product.php_floor }} or later with the `mbstring` and `tokenizer` extensions. {% unless site.data.product.stable %}The first two Composer commands run once: while the focused packages are `{{ site.data.product.release }}-dev`, they allow those prerelease versions while still preferring stable releases for everything else. {% endunless %}The CLI package provides the `regex` binary and pulls in the toolkit facade, so this page can use both the terminal and the PHP API. For another surface, [choose the right package](/packages/).

Verify the binary:

```bash
vendor/bin/regex --version
```
{: data-copy="" }

## Run your first analysis

Start with a date pattern you can read at a glance:

```bash
vendor/bin/regex validate '/^\d{4}-\d{2}-\d{2}$/'
vendor/bin/regex explain '/^\d{4}-\d{2}-\d{2}$/' --no-visuals
```
{: data-copy="" }

`validate` answers whether the target PHP and its PCRE2 release accept the pattern; its report ends with `Status : OK`. `explain` walks the tree the parser built from the pattern and describes each part in plain English, in order:

```text
Regex matches
  Anchor: the start of the subject
  Character Type: A digit [0-9], exactly 4 times
  '-'
  Character Type: A digit [0-9], exactly 2 times
  '-'
  Character Type: A digit [0-9], exactly 2 times
  Anchor: the end of the subject, or just before a newline (\n) that ends it
```

[See the same pattern as a tree in the playground](/#pattern=%2F%5E%5Cd%7B4%7D-%5Cd%7B2%7D-%5Cd%7B2%7D%24%2F&subject=2026-11-19) — the tree, the diagnostics and the step-through of the match, in your browser.

Now try a pattern with catastrophic backtracking:

```bash
vendor/bin/regex analyze '/^(?:a+)+$/' --no-visuals
```
{: data-copy="" }

The verdict comes first, before the explanation of the pattern:

```text
  Pattern: /^(?:a+)+$/
  Parse: OK
  Valid: yes
  Status: Exponential backtracking (proven)
  Severity: CRITICAL (score 10)
  Mode: THEORETICAL
  Confidence: MEDIUM, the attack is proven but not replayed on PCRE (--redos-mode=confirmed replays it)
  Attack: "a" x n . "!"
  Hotspot:   1-8
```

`Attack:` is the input that makes the pattern blow up, written as PHP: `"a" x n . "!"` means `str_repeat("a", $n) . "!"`. The longer the run of `a`, the longer one match attempt takes: the time roughly doubles with every extra character. [Watch it backtrack, step by step](/#pattern=%2F%5E%28%3F%3Aa%2B%29%2B%24%2F&subject=aaaaab) — the Step through tab draws every retry the engine makes.

The important distinction is the verdict label:

- **Proven**: the analyzer built a model of how the engine retries this pattern and checked every case the model covers.
- **Heuristic**: the pattern uses a construct, or needs a budget, outside that model, so conservative structural rules decided.
- **Unknown**: the analysis refuses to guess.

Read the scope before acting on a security finding: [correctness contracts](/reference/correctness-contracts/).

## Try the PHP API

The `Regex` facade is the fastest way to explore the API. Press **Run** to see what it prints, in your browser, before you install anything:

```php
use PHPRegex\Toolkit\Regex;

$regex = Regex::create();

$validation = $regex->validate('/^\d{4}-\d{2}-\d{2}$/');
echo $validation->isValid ? "valid\n" : $validation->error."\n"; // valid

$redos = $regex->redos('/^(?:a+)+$/');
echo $redos->headline(), "\n"; // Exponential backtracking (proven)
```
{: data-run="library" }

If `redos()` proves the pattern vulnerable, the result also carries its witness: the input that makes the pattern backtrack, the one the `Attack:` line prints. Use that witness in a regression test before you rewrite the pattern.

For lower-level work, call `Regex::parser()` and reuse one configured parser instead of building a new one for every analysis:

```php
use PHPRegex\Toolkit\Regex;

$regex = Regex::create();
$parser = $regex->parser();
$ast = $parser->parse('/(?<year>\d{4})/');
$result = $parser->validate('/(?<year>\d{4})/');
```

## Pick your integration

| You want findings in… | Start with… |
|-----------------------|-------------|
| A terminal or CI job | [CLI and lint guide](/guides/cli/) |
| PHPStan | [PHPStan extension guide](/guides/phpstan/) |
| Psalm | [Psalm plugin guide](/guides/psalm/) |
| Your editor | [Language server guide](/guides/lsp/) |
| Laravel | [Laravel integration guide](/guides/laravel/) |
| Symfony | [Symfony bundle guide](/guides/symfony/) |

For a codebase-wide first run:

```bash
vendor/bin/regex lint src/ --redos
```
{: data-copy="" }

Start without `--redos` on a large legacy project, then enable it once the ordinary validation and lint findings are under control. Use `--format=github` in GitHub Actions or `--format=json` when another tool consumes the report.

## Where next?

- Learn regex from zero: [tutorial](/tutorial/).
- Understand a warning: [diagnostics cheat sheet](/reference/diagnostics-cheatsheet/).
- Read the PHP surface: [API reference](/reference/api/).
- Check a safety claim: [ReDoS guide](/guides/redos/).
- See what is proved: [correctness contracts](/reference/correctness-contracts/).
