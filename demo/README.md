# PHPRegex demo applications

Everything needed to see the library working, in one place: one topic per
folder, one complete example per file. Every script runs on its own, from the
repository root:

```bash
php demo/validate/validate.php
```

## The library, script by script

- **[parser/](parser/)** — the AST and the tokens
  - `php demo/parser/parse.php` — parse a pattern, read the root node, the flags, the delimiter, the tokens
  - `php demo/parser/capture-shape.php` — the `$matches` layout `preg_match()` and `preg_match_all()` will produce
  - `php demo/parser/version-targets.php` — judge the same pattern for a pinned PHP and PCRE2 target
- **[validate/](validate/)** — is the pattern correct?
  - `php demo/validate/validate.php` — validation with the error, the hint and the complexity score
  - `php demo/validate/errors.php` — what a failed validation carries: the error code, the offset, the caret snippet and the hint
  - `php demo/validate/complexity.php` — the complexity score and the full analysis report in one call
- **[lint/](lint/)** — the mistakes that still compile
  - `php demo/lint/lint.php` — the rule violations of one pattern, and of the patterns of a PHP source
- **[explain/](explain/)** — patterns in plain English
  - `php demo/explain/explain.php` — a URL pattern explained
  - `php demo/explain/formats.php` — text, HTML and terminal highlighting
- **[redos/](redos/)** — catastrophic backtracking
  - `php demo/redos/analysis.php` — theoretical versus confirmed analysis, three safe rewrites
  - `php demo/redos/confirmed.php` — confirming the attack: witness samples and timings
- **[automata/](automata/)** — patterns as machines
  - `php demo/automata/build-dfa.php` — compile a pattern to a DFA and query prefixes
  - `php demo/automata/compare-patterns.php` — equivalence and sublanguage proofs, with witnesses
  - `php demo/automata/intersection.php` — a string two patterns both match, or the proof that there is none
- **[diagrams/](diagrams/)** — a pattern, drawn
  - `php demo/diagrams/railroad.php` — the pattern as an SVG railroad diagram
- **[visitors/](visitors/)** — the visitor pattern on the AST
  - `php demo/visitors/custom-visitor.php` — count nodes with a custom traversing visitor
- **[generate/](generate/)** — strings that match
  - `php demo/generate/generate.php` — samples proven against the real engine
  - `php demo/generate/test-cases.php` — matching and non-matching cases for a data provider
- **[optimize/](optimize/)** — better patterns
  - `php demo/optimize/optimize.php` — the rewrites the optimizer applies
- **[format/](format/)** — long patterns, readable
  - `php demo/format/format.php` — a pattern laid out over lines under `x`, and compacted back to one
- **[transpile/](transpile/)** — other dialects
  - `php demo/transpile/transpile.php` — the pattern rewritten for JavaScript and Python
- **[real-world/](real-world/)** — complete use cases
  - `php demo/real-world/email.php` — email validation with error handling
  - `php demo/real-world/route-requirements.php` — checking the compiled requirements of application routes

## Complete applications

One complete application per release line each bridge supports, in
`demo/<framework>/<version>`, from PHP 8.1:

- **[symfony/](symfony/)** — Symfony [6.4](symfony/6.4/) (PHP 8.1),
  [7.4](symfony/7.4/) (PHP 8.2) and [8.2](symfony/8.2/) (PHP 8.4), each
  created from `symfony/skeleton` with the PHPRegex bundle enabled: a demo
  endpoint, a route whose requirement is itself a regex, and a test suite
  that boots the real kernel and registers the `regex:*` console commands.

- **[laravel/](laravel/)** — Laravel [10](laravel/10/) (PHP 8.1),
  [11](laravel/11/) and [12](laravel/12/) (PHP 8.2) and [13](laravel/13/)
  (PHP 8.3), each created from `laravel/laravel` with the package
  auto-discovered by Composer: demo routes behind the facade, artisan
  commands, and a feature test suite.

Every application consumes this repository through a Composer path
repository (the `repositories` entry of its `composer.json` points at the
repository root), so what you run is always the code from this checkout —
never a released version. Each lock is resolved for the lowest PHP of its
line, which `config.platform.php` and the folder's `.php-version` name.

## Running the applications

```bash
# Symfony 6.4, on PHP 8.1 or later
composer install -d demo/symfony/6.4
php demo/symfony/6.4/bin/console list --raw | grep 'regex:'   # the eight bridge commands
(cd demo/symfony/6.4 && vendor/bin/phpunit)

# Laravel 10, on PHP 8.1 or later
composer install -d demo/laravel/10
cp -n demo/laravel/10/.env.example demo/laravel/10/.env
php demo/laravel/10/artisan key:generate
(cd demo/laravel/10 && vendor/bin/phpunit)
```

The other folders run the same way; the [Symfony](symfony/README.md) and
[Laravel](laravel/README.md) pages list them, with the commands and the way
to add a release.

The scripts are executed by the documentation suite, so they cannot rot;
every application's suite also runs in CI, on the lowest PHP of its line and,
for the newest application of each framework, on the newest PHP: on every
change that touches the bridges or the applications themselves, and once a
week to catch drift in the frameworks.
