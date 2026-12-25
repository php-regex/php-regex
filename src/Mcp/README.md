<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=2">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=2">
        <img src="art/banner.png?v=2" alt="PHPRegex MCP" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-mcp"><img src="https://img.shields.io/packagist/dt/php-regex/regex-mcp.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-mcp"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-mcp.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex MCP
============

An MCP server for coding agents: validate, lint, explain, format, transpile, compare and judge PCRE patterns for ReDoS, and draw subjects that test them, read-only, over stdio.

A coding agent that writes a `preg_match()` call can ask this server whether the pattern compiles on the project's PHP, what it means, how it lays out over lines, how it reads in JavaScript, HTML, Python, Go or Rust, whether it backtracks catastrophically, how it compares with another one, which subjects it matches or narrowly refuses, and what the lint rules find in it. Every answer comes from the library that judges patterns for a PHP version and the PCRE2 it bundles, and every tool is read-only.

Documentation: [php-regex.com](https://php-regex.com) — the [MCP guide](https://php-regex.com/guides/mcp/) wires the server into Claude Code, Claude Desktop, Cursor, Zed and VS Code.

Features
--------

- Each tool answers a question about a pattern written as in PHP source (`/…/flags`, delimiters included): `regex_validate`, `regex_explain`, `regex_format`, `regex_transpile`, `regex_redos`, `regex_compare`, `regex_generate` and `regex_lint`.
- Every tool answers a text for a client that reads prose, and a structured document for one that reads data: the document `regex <command> --json` prints for the same question, one contract for the CLI and the server.
- An invalid pattern, a construct a dialect cannot express, a limit of the library: a flagged tool result carrying the CLI's error envelope, so the agent reads the message and fixes the pattern. A protocol error is for the protocol only: an unknown tool, an argument the schema refuses.
- Every tool takes `php_version` and `pcre_version`; the server's `--php-version`, `--pcre-version` and `--locale` are the defaults; without them, the running PHP. The server reads no `regex.json` and no `composer.json`.
- `php_version` is a single version (`"8.2"`) or a Composer constraint (`">=8.1"`, `"^8.1 <8.7"`). A constraint is judged as `regex lint` judges a range: the tool's answer is computed for the lowest version, and the pattern is checked at every later version where one of the library's rules changes. What a later version finds, a refusal, another reading, a change of meaning, closes the text answer in the words of `regex lint`; the answer stays a success when the lowest version accepts the pattern.
- Every tool is read-only and idempotent, and says so to the client; a client may call them without asking.
- The `regex_redos` tool has a confirmed mode that replays the witness through the engine on this machine, bounded by the library's own caps.

Installation
------------

```bash
composer require --dev php-regex/regex-mcp
```

Requires PHP 8.1 or newer with `mbstring`, which the parser needs; the SDK installed on PHP 8.1 and carried by the phar, `mcp/sdk` 0.9, also needs the `fileinfo` extension. The binary is installed as `vendor/bin/regex-mcp`; `--help` prints its options, `--version` the release it was built from. The [regex.phar](https://php-regex.com/guides/cli/) carries the server too: `php regex.phar mcp` starts it with nothing else installed.

Usage
-----

Start the server as a client does, over stdin and stdout:

```bash
vendor/bin/regex-mcp
vendor/bin/regex-mcp --php-version=8.2
vendor/bin/regex mcp --php-version=8.2 --pcre-version=10.40
```

A client configuration names the command. Claude Code:

```bash
claude mcp add php-regex -- /path/to/project/vendor/bin/regex-mcp --php-version=8.2
```

Claude Desktop, Cursor and the others take the same command in their JSON settings; the [MCP guide](https://php-regex.com/guides/mcp/) holds each snippet. Name the binary by its absolute path: a desktop client starts the server with no project directory and no promise about `PATH`.

The tools
---------

| Tool | Arguments | Answers |
|------|-----------|---------|
| `regex_validate` | `pattern` | whether the target PHP compiles the pattern: the error, its byte offset, a hint. An invalid pattern is the answer, not a failure |
| `regex_explain` | `pattern` | the pattern in plain language, construct by construct |
| `regex_format` | `pattern`, `width` (default 80), `compact` | the pattern laid out over lines under `x`, or compacted to one line; the result matches exactly what the pattern given matches |
| `regex_transpile` | `pattern`, `dialect` (`javascript` or `js`, `html_pattern` or `html`, `python` or `py`, `go` or `golang`, `rust` or `rs`), `python_version`, `rust_regex_version` | the pattern in the dialect, with every note on what was rewritten and every warning on what matches differently; a construct the dialect cannot express is refused with its reason |
| `regex_redos` | `pattern`, `mode` (`theoretical`, `confirmed`), `threshold` | severity, complexity, the witness that pumps the backtracking, the hotspots, the recommendations |
| `regex_compare` | `pattern1`, `pattern2`, `method` (`intersection`, `subset`, `equivalence`) | whether the two patterns share a subject, whether the second matches all the first does, or whether they match the same ones, each read as matching the whole subject; with a subject both match, or one that only one of them does, when there is one. A pattern the comparison cannot read is refused with its reason, and so are two too large to compare in seconds, some of which `regex compare` answers |
| `regex_generate` | `pattern`, `near_miss`, `count` (1 to 50, default 1), `seed` | different strings the pattern matches, or its near misses, strings it refuses one edit away from a match; each one checked by the PCRE2 that runs the server. Each check has 250,000 steps of the engine divided by `count`, so a pattern that backtracks a lot may be refused, or answered with other strings than the command's |
| `regex_lint` | `pattern` | what the lint rules find in the pattern, each finding with its severity, its place, a suggestion and the page of its rule, and the shorter forms that match the same. How long a match may take is for `regex_redos` to judge |

Every tool also takes `php_version` and `pcre_version`. The structured answer of each tool is the document the CLI prints: `regex validate --json`, `regex explain --json`, `regex format --json`, `regex transpile --json`, `regex compare --json`, `regex generate --json`, the `redos` member of `regex analyze --json`, and for `regex_lint` the issues of `regex lint --format=json` without the keys that place them in a file and without the ReDoS analysis, all described in the [JSON output reference](https://php-regex.com/reference/json-output/). Each answer carries `target`, the PHP versions judged, and `range`, the verdict of each of those versions on the pattern, the lowest first (`pattern1_range` and `pattern2_range` for `regex_compare`).

A tool call with `/^(a+)+$/` answers, as text:

```text
Exponential backtracking (proven)
Make the risky part possessive, or wrap it in an atomic group (?>...), where no match needs it to give back what it read: its rounds then read the attack one way.
```

and, as structured content, the ReDoS analysis object: `severity`, `complexity`, `witness` (`prefix`, `pump`, `suffix`, `call`), `hotspots` and the rest.

Integration
-----------

The server is one class, started by the CLI's `regex mcp` and by `vendor/bin/regex-mcp` alike:

```php
use PHPRegex\Mcp\Application;

exit((new Application())->run(['php_version' => '8.2']));
```

`run()` serves the catalog built for the target; `serve()` serves a `ToolCatalog` built beforehand, as `(new Application())->serve(ToolCatalog::create(['php_version' => '8.2']))`. A minor release may add tools to the catalog.

Until the session ends, both send PHP's own messages to stderr, whatever `display_errors` says, since one on stdout would be read as protocol. `run()` also raises a `memory_limit` of 128M, PHP's default, to 512M: a comparison of two patterns may take 230 MB. `serve()` leaves the limit of your program as it is. Each setting has its former value once the method returns, but for a `memory_limit` PHP cannot lower: with more than 128 MB in use by then, in your logger say, it stays at 512M.

The tools run without the protocol: `ToolCatalog::create()` lists them, and each one answers a `ToolResult` from an array of arguments, which is how they are tested.

```php
use PHPRegex\Mcp\ToolCatalog;

$result = ToolCatalog::create(['php_version' => '8.2'])->get('regex_validate')->tool->execute(['pattern' => '/a+/']);
$result->text;       // "Valid."
$result->structured; // ['pattern' => '/a+/', 'validation' => [...], 'target' => [...], 'range' => [...]]
$result->isError;    // false
```

The protocol is spoken by the official PHP SDK, [mcp/sdk](https://github.com/modelcontextprotocol/php-sdk), through one class of this package; the SDK is experimental, pinned to the minors that class is tested with, 0.9 on PHP 8.1 and 0.10 from PHP 8.2 (the phar carries 0.9), and a change of SDK is a change of that class alone.

Documentation
-------------

- [MCP guide](https://php-regex.com/guides/mcp/) — client configurations, the tools, troubleshooting.
- [JSON output reference](https://php-regex.com/reference/json-output/) — the documents the tools answer.
- [Backward compatibility promise](https://php-regex.com/reference/backward-compatibility/) — what stays stable across releases.

Resources
---------

* [Upgrading from 1.x](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md) — moving from `yoeunes/regex-parser` 1.3 to 2.0, every change that needs one on your side
* [Documentation](https://php-regex.com/docs/)
* [Report issues](https://github.com/php-regex/php-regex/issues) and [send pull requests](https://github.com/php-regex/php-regex/pulls) in the [main PHPRegex repository](https://github.com/php-regex/php-regex)
* [Changelog](CHANGELOG.md)

Sponsors
---------

[![Sponsor](https://img.shields.io/badge/Sponsor-%E2%9D%A4-db61a2?logo=github)](https://github.com/sponsors/yoeunes)

This package belongs to the **MCP server** spot, which one company backs for a whole release. The spot is open
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-mcp` that Composer installs — and on [its guide](https://php-regex.com/guides/mcp/).
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-mcp).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).

License
-------

MIT. See [LICENSE](https://github.com/php-regex/php-regex/blob/2.x/LICENSE).

The server depends on [mcp/sdk](https://packagist.org/packages/mcp/sdk), the official Model Context Protocol SDK for PHP, which is released under the Apache License 2.0; the license is permissive and the code of this package stays MIT.
