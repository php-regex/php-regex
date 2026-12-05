<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=3">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=3">
        <img src="art/banner.png?v=3" alt="PHPRegex Explain" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-explain"><img src="https://img.shields.io/packagist/dt/php-regex/regex-explain.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-explain"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-explain.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex Explain
================

Explains, highlights and draws regex ASTs: plain text and HTML explanations, console and HTML highlighting, ASCII trees, Mermaid and railroad diagrams.

Every class here is a node visitor: parse once with regex-parser, then walk the AST with `accept()`. There is nothing to configure.

Documentation: [php-regex.com](https://php-regex.com) — the [visitor reference](https://php-regex.com/visitors/) is the class-by-class tour.

Features
--------

* Plain-English explanation, one line per construct (`TextExplainer`)
* The same explanation as HTML, each node carrying a `title` tooltip (`HtmlExplainer`)
* Syntax highlighting of a pattern as it is written, delimiters and modifiers included, for a terminal or as HTML, through `Regex::highlight()` of `php-regex/regex-toolkit`
* ASCII tree of the AST, for logs and code review (`AsciiTreeRenderer`)
* Mermaid flowchart source, for Markdown and docs sites (`MermaidRenderer`)
* Standalone railroad-diagram SVG with its stylesheet embedded (`RailroadSvgRenderer`)
* Covers the parser's whole PCRE node set: groups, quantifiers, class-set operations, conditionals, subroutines, callouts

Installation
------------

```bash
composer require php-regex/regex-explain
```

Requires PHP 8.1+ and `php-regex/regex-parser` at the same version, pulled in
automatically.

Usage
-----

Explain a pattern in plain English:

```php
use PHPRegex\Explain\TextExplainer;
use PHPRegex\Parser\RegexParser;

$ast = RegexParser::create()->parse('/[A-Z][a-z]+\d*/');

echo $ast->accept(new TextExplainer()), PHP_EOL;
// Regex matches
//   Character Class: any character in [ Range: from 'A' to 'Z' ]
//   Character Class: any character in [ Range: from 'a' to 'z' ], one or more times
//   Character Type: A digit [0-9], zero or more times
```

A few readings moved across PCRE2 releases and locales: `\w` under `u` takes non-spacing marks from PCRE2 10.43,
`\w` and `\s` without `u` follow the tables of the LC_CTYPE locale, and `(?(VERSION>=10.5)` reads its minor as
two digits up to 10.46. Give the explainer the target the pattern is judged for, and each is explained as that
engine reads it; without one, the explanation names the release or the locale the reading depends on.
`Regex::explain()` passes the target of its instance.

```php
use PHPRegex\Parser\PcreTarget;

$ast = RegexParser::create()->parse('/\w+/u');

echo $ast->accept(new TextExplainer(new PcreTarget(80300, '10.42'))), PHP_EOL;
// Regex matches (with flags: u)
//   Character Type: A word character: a Unicode letter (\p{L}) or number (\p{N}), or an underscore, one or more times
```

Print the AST itself as a tree:

```php
use PHPRegex\Explain\AsciiTreeRenderer;

$ast = RegexParser::create()->parse('/(?<year>\d{4})-\d{2}/');

echo $ast->accept(new AsciiTreeRenderer()), PHP_EOL;
// Regex
// \-- Sequence
//     |-- Group (named) name="year"
//     |   \-- Quantifier ({4}, greedy)
//     |       \-- CharType (\d)
//     |-- Literal ('-')
//     \-- Quantifier ({2}, greedy)
//         \-- CharType (\d)
```

Both write the text a pattern carries, a comment, a callout string or the
name of a verb such as `(*MARK:…)`, in
display form: a control character is written `\xHH` (`\x1B`), a line break,
a tab or a carriage return `\n`, `\t` or `\r`, and a character that moves or
hides text such as U+202E `\x{202E}`. An explanation keeps one line per
construct, and the escape sequences of a pattern never reach the terminal.

Both stop at 8 MiB of output, indentation and line breaks counted: a pattern of
a few dozen kilobytes can nest a long run deep enough to need far more, and
rendering it throws a `ResourceLimitException` whose `errorCode` is
`ErrorCode::RenderingOutputTooLarge` (`regex.rendering.outputTooLarge`)
instead of exhausting memory. The visitor can be reused after it threw.

Highlight the pattern instead of explaining it, as it is written — ANSI for a
terminal, span classes for a web page. Highlighting reads the source, not the
tree, so it goes through the facade of `php-regex/regex-toolkit`, installed
beside this package:

```bash
composer require php-regex/regex-toolkit
```

```php
use PHPRegex\Toolkit\Regex;

// each token as \e[38;2;R;G;Bm...\e[0m where COLORTERM says truecolor
echo Regex::create()->highlight('/\d{2,}/'), PHP_EOL;

echo Regex::create()->highlight('/\d{2,}/', 'html'), PHP_EOL;
// <span class="rx"><span class="rx-delimiter">/</span><span class="rx-class">\d</span><span class="rx-quantifier">{2,}</span><span class="rx-delimiter">/</span></span>
```

Render an explanation ready for a web page — the `title` attribute holds the detail:

```php
use PHPRegex\Explain\HtmlExplainer;

echo RegexParser::create()->parse('/\d{3}-\d{4}/')->accept(new HtmlExplainer());
// <div class="regex-explain">
// <strong>Regex matches:</strong>
// <ul><li><span title="Character Type: A digit [0-9], exactly 3 times">Character Type: <strong>\d</strong> (A digit [0-9])</span>, exactly 3 times</li>…
// </ul>
// </div>
```

Draw the pattern — Mermaid source for a docs page, a complete SVG for anywhere else:

```php
use PHPRegex\Explain\MermaidRenderer;
use PHPRegex\Explain\RailroadSvgRenderer;

$ast = RegexParser::create()->parse('/a(b|c)*/');

echo $ast->accept(new MermaidRenderer());
// graph TD;
//     node0["Regex: none"]
//     node1["Sequence"]
//     node2["Literal: a"]
//     node1 --> node2
//     node3["Quantifier: *"]
//     … remaining nodes and edges …

file_put_contents('railroad.svg', $ast->accept(new RailroadSvgRenderer()));
// a complete XML document: an <svg> root with its stylesheet embedded
```

Documentation
-------------

* [Quick start](https://php-regex.com/quick-start/) — explain and highlight in the opening tour
* [Visitor reference](https://php-regex.com/visitors/) — every Explain class, with examples
* [CLI guide](https://php-regex.com/guides/cli/) — the `regex explain`, `highlight` and `diagram` commands
* [Backward compatibility](https://php-regex.com/reference/backward-compatibility/) — what stays stable across releases

Resources
---------

* [Upgrading from 1.x](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md) — moving from `yoeunes/regex-parser` 1.3 to 2.0, every change that needs one on your side
* [All PHPRegex packages](https://github.com/php-regex/php-regex/blob/2.x/README.md) — one repo, one version number
* [Changelog](CHANGELOG.md)
* [Report issues](https://github.com/php-regex/php-regex/issues) and [send pull requests](https://github.com/php-regex/php-regex/pulls) in the [main repository](https://github.com/php-regex/php-regex)

Sponsors
---------

[![Sponsor](https://img.shields.io/badge/Sponsor-%E2%9D%A4-db61a2?logo=github)](https://github.com/sponsors/yoeunes)

This package belongs to the **Core engine** spot, which one company backs for a whole release. The spot is open
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-explain` that Composer installs — and on its documentation pages.
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-core).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).

License
-------

MIT. See [LICENSE](https://github.com/php-regex/php-regex/blob/2.x/LICENSE).
