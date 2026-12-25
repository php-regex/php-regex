CHANGELOG
=========

2.0
---

 * First release as its own package; see the
   [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * New tool, `regex_compare`: whether two patterns share a subject,
   whether the second matches every subject the first does, or whether
   they match the same ones, with a subject both match, or one that only
   one of them does, when there is one. It answers the document of
   `regex compare --json`. Its searches read five million states of the
   patterns at most, so two patterns that would take a minute are refused
   in seconds, some of which the command answers.
 * New tool, `regex_generate`: up to 50 different strings the pattern
   matches, or its near misses, strings it refuses one edit away from a
   match. It answers the document of `regex generate --json`. A string
   holds 1,000 characters at most, and a pattern longer than 500 bytes is
   refused. Each check has 250,000 steps of the engine divided by `count`,
   where PHP gives a million: fifty near misses of `/^(?:a?){1000}$/` take
   7 seconds, and more than a minute without it.
 * New tool, `regex_lint`: what the lint rules find in one pattern, each
   finding as the JSON report of `regex lint` writes it, with the
   validation of a later version that refuses the pattern, and the shorter
   forms that match the same. It leaves the ReDoS analysis out, as
   `regex lint` does by default, and says that `regex_redos` runs it.
 * An integer argument may be written with no fraction, `3.0`, as JSON
   Schema allows: the `width` of `regex_format` refused it.
 * `Application::run()` raises PHP's default `memory_limit` of 128 MB to
   512 MB for the session, which a long pattern can take, and keeps any
   other value; `serve()` raises none. Both give `display_errors` its value
   back at the end. What a call leaves in the caches of the library, the
   trees and the verdicts of the patterns it read among them, is dropped
   before the next one.
 * The text of an answer spells a byte no UTF-8 character takes as `\xNN`,
   as its structured document does: `regex_format` laying `/é{2}/` out at a
   narrow width, which puts the two bytes of `é` on two lines, was answered
   with a JSON-RPC internal error.
 * `regex_transpile` names the HTML pattern attribute `html_pattern` in its
   `dialect`, and still reads `html-pattern` and `html`.
 * `regex_transpile` takes `go` (or `golang`) and `rust` (or `rs`) for its
   `dialect`, and writes the pattern for Go's `regexp` package and for
   Rust's `regex` crate.
 * `regex_transpile` takes `rust_regex_version`, the oldest release of
   Rust's `regex` crate the pattern runs on, from 1.9 on, as
   `python_version` names Python's: 1.9 when left out, and a release that
   names none is a usage failure.
 * The `target` of every structured answer names where the PHP came from
   `php_source`, beside `pcre_source` and `locale_source`, and the output
   schemas declare it so.
 * `Application::run()` serves the catalog `ToolCatalog::create()` builds
   for the target, and `Application::serve()` a catalog built beforehand;
   the constructor takes the logger only. `ToolCatalog::with()` and
   `forget()`, the constructor of `ToolDefinition` and `ServerInterface`
   are `@internal`.
 * The server speaks to `mcp/sdk` 0.9 and 0.10: Composer installs 0.9 on
   PHP 8.1 and 0.10, which requires PHP 8.2, from PHP 8.2. The phar carries
   0.9.
 * An MCP server over stdio, `regex mcp` or `vendor/bin/regex-mcp`, serving
   read-only tools: `regex_validate`, `regex_explain`, `regex_format`,
   `regex_transpile` and `regex_redos`. Each tool answers a text and the
   structured document the CLI prints for the same question with `--json`.
 * Every tool takes `php_version` and `pcre_version`; the server's
   `--php-version`, `--pcre-version` and `--locale` are the defaults.
 * `php_version`, as a tool argument and as the server's `--php-version`,
   takes a Composer constraint (`">=8.1"`, `"^8.1 <8.7"`) as well as a single
   version. The tool's answer is computed for the lowest version, and the
   pattern is checked at every later version where one of the library's
   rules changes. The server reads no file from its working directory.
 * Every structured answer ends with `target`, the PHP versions judged, and
   `range`, the verdict of each version on the pattern, with its error and
   hint. The output schemas declare both. `regex_transpile` takes its dialect in `dialect`
   (`javascript` or `js`, `html_pattern` or `html`, `python` or `py`, `go`
   or `golang`, `rust` or `rs`) and
   names it `dialect` in its answer.
 * Each tool's output schema is an object at its root (`"type": "object"`
   beside the `oneOf` of the success document and the error envelope), as
   the protocol's tool schema requires: a client that checks it, as the
   TypeScript SDK's `listTools()` does, refused the whole list of tools.
 * Over a range, the text answer says what the later versions find in a
   pattern the lowest accepts, in the words of `regex lint`: an `Error:`
   line for the lowest version that refuses it, else a `Warning:` line for
   the lowest that reads it otherwise or matches it otherwise, then a
   `Note:` line for each change the target's resolution made, as a range
   clipped to the PHP versions on PCRE2. The answer stays a success: the
   lowest version accepts the pattern.
 * An invalid pattern, a refusal or a limit is answered as a flagged tool
   result carrying the CLI's error envelope, never as a protocol error.
 * `regex-mcp` spells a control or a hidden character of an unknown option in
   its error, which stays on one line, and which is written where PCRE cannot
   run the library's regexes too.
