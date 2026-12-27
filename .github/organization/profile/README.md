<p align="center">
    <img src="org-icon.svg?v=1" alt="PHPRegex" width="140">
</p>

<h1 align="center">PHPRegex</h1>

<h3 align="center">Static analysis, linter & logic solver for PHP regular expressions</h3>

<p align="center">
    <em>Every package is a read-only split of the
    <a href="https://github.com/php-regex/php-regex">PHPRegex</a> —
    please open issues and pull requests there.</em>
</p>

<!-- dev-channel -->
<p align="center"><strong>2.0 is coming</strong> — try the dev builds and bring
your wishes to the <a href="https://github.com/php-regex/php-regex/discussions">discussions</a>.</p>
<!-- /dev-channel -->

## Start here

- **[`regex-toolkit`](https://github.com/php-regex/regex-toolkit)** — one entry point to every PHPRegex library: parse, validate, explain, check ReDoS, optimize, generate, transpile and lint.

## Libraries

- [`regex-parser`](https://github.com/php-regex/regex-parser) — lexer, immutable AST, printers and validators for PCRE-style patterns.
- [`regex-linter`](https://github.com/php-regex/regex-linter) — lints the regex patterns of a PHP code base; console, JSON, GitHub, Checkstyle, JUnit, SARIF and GitLab reports.
- [`regex-redos`](https://github.com/php-regex/regex-redos) — finds the patterns that backtrack catastrophically (ReDoS), confirmed against the engine.
- [`regex-automata`](https://github.com/php-regex/regex-automata) — compares pattern languages through automata: equivalence, intersection, subset.
- [`regex-optimizer`](https://github.com/php-regex/regex-optimizer) — rewrites patterns into shorter equivalents, checked by language equivalence.
- [`regex-explain`](https://github.com/php-regex/regex-explain) — explains, highlights and draws regex ASTs: text, HTML, ASCII trees, Mermaid and railroad diagrams.
- [`regex-generator`](https://github.com/php-regex/regex-generator) — generates sample strings and test cases a pattern matches or rejects.
- [`regex-transpiler`](https://github.com/php-regex/regex-transpiler) — transpiles PCRE patterns to JavaScript, HTML `pattern`, Python, Go and Rust, with the losses reported.

## Tooling

- [`regex-cli`](https://github.com/php-regex/regex-cli) — the `regex` command: validate, explain, analyze, lint and compare patterns from the terminal.
- [`regex-phpstan`](https://github.com/php-regex/regex-phpstan) — PHPStan extension that reports the regex patterns your target PHP refuses.
- [`regex-psalm`](https://github.com/php-regex/regex-psalm) — Psalm plugin that types the matches of `preg_match()` and `preg_match_all()`, and reports invalid patterns.
- [`regex-rector`](https://github.com/php-regex/regex-rector) — Rector rules that rewrite `preg_*` calls into the string functions the automata prove they match.
- [`regex-phpunit`](https://github.com/php-regex/regex-phpunit) — PHPUnit assertions backed by the parser: exact captures, engine compilation and proven-linear ReDoS verdicts.
- [`regex-infection`](https://github.com/php-regex/regex-infection) — Infection mutators for regex literals: no mutant proven to behave as the original, each with the subject that kills it when one is found.
- [`regex-language-server`](https://github.com/php-regex/regex-language-server) — a Language Server for the regex patterns of PHP files: diagnostics, hovers and code actions.
- [`regex-mcp`](https://github.com/php-regex/regex-mcp) — an MCP server for coding agents: validation, explanations, layout, translation, comparison, example subjects, lint findings and ReDoS verdicts, read-only, over stdio.

## Integrations

- [`regex-symfony`](https://github.com/php-regex/regex-symfony) — Symfony bundle: the Regex service and the regex:* commands.
- [`regex-laravel`](https://github.com/php-regex/regex-laravel) — Laravel integration: the Regex facade and the regex:* artisan commands.

## Documentation

- [Quick start](https://php-regex.com/quick-start/) — install and parse your first pattern in two minutes.
- [Tutorial](https://php-regex.com/tutorial/) — a guided walk through regex syntax, concept by concept.
- [PCRE2 conformance](https://php-regex.com/reference/pcre2-conformance/) — how closely the parser follows the real engine, case by case.
