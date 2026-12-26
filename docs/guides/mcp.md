---
description: "Give a coding agent the regex judgement of PHPRegex over the Model Context Protocol: install the server, wire it into your client, and debug it."
head_title: "PHPRegex as an MCP server for a coding agent"
---

# MCP Server Guide

This guide covers the PHPRegex MCP server, which serves the library's read-only questions about a pattern to any client of the Model Context Protocol: a coding agent that writes a `preg_match()` call can ask whether the pattern compiles on your PHP, what it means, how it lays out, how it reads in JavaScript, HTML, Python, Go or Rust, whether it backtracks catastrophically, how it compares with another one, which subjects it matches or narrowly refuses, and what the lint rules find in it.

<div class="page-filter">
  <label class="visually-hidden" for="page-filter-input">Filter the MCP guide</label>
  <input type="search" id="page-filter-input" data-unit="sections" placeholder="Filter by section — e.g. install, Claude Code, tools, target" autocomplete="off" spellcheck="false">
  <span class="page-count"></span>
</div>
<p class="page-empty" role="status" hidden>Nothing matches that filter — try a shorter fragment, or press Escape to see the whole page again.</p>

---

## Overview

The server speaks the Model Context Protocol over stdin and stdout, one JSON document per line, and serves these tools:

| Tool | Question |
|------|----------|
| `regex_validate` | Does the target PHP compile this pattern? With the error, its byte offset and a hint when it does not |
| `regex_explain` | What does this pattern match, in plain language? |
| `regex_format` | How does this pattern lay out over lines, or compact to one? |
| `regex_transpile` | How does this pattern read in JavaScript, in an HTML `pattern` attribute, in Python, in Go, in Rust, and what is lost on the way? |
| `regex_redos` | Does this pattern backtrack catastrophically? With the witness input, the hotspots and the recommendations |
| `regex_compare` | Do two patterns share a subject, does one match all the other does, do they match the same ones? With a subject both match, or one that only one of them does, when there is one |
| `regex_generate` | Which strings does this pattern match, and which ones does it refuse by one edit? |
| `regex_lint` | What do the lint rules find in this pattern? With a suggestion and the page of the rule |

Every tool is read-only and idempotent, and tells the client so. Every tool takes the pattern as written in PHP source, delimiters and flags included (`/^\d+$/i`), and judges it for a PHP version and the PCRE2 release it bundles.

---

## Quick Start

The server requires PHP 8.1 or later with `mbstring`, which the parser needs. It speaks through `mcp/sdk`: Composer installs 0.10 from PHP 8.2 and 0.9 on PHP 8.1, and the phar carries 0.9, which also needs the `fileinfo` extension.

{% include install.html package="php-regex/regex-mcp" dev=true %}

The binary is `vendor/bin/regex-mcp`; `--help` prints its options, `--version` the release it was built from:

```bash
vendor/bin/regex-mcp --help
```

The [phar](cli.md) carries the server too: `php regex.phar mcp` runs it, one download for any client, with nothing installed in the project. Wherever the sections below name `vendor/bin/regex-mcp`, the phar's command works the same way, as does `vendor/bin/regex mcp`.

Then name the command in your client's configuration, as the next section shows for each client.

---

## Client Configuration

Name the binary by its absolute path: a desktop client starts the server with no project directory and no promise about `PATH`. The `--php-version` option makes every answer a verdict for your project's PHP.

### Claude Code

```bash
claude mcp add php-regex -- /path/to/project/vendor/bin/regex-mcp --php-version=8.2
```

Or in the project's `.mcp.json`, shared with the team:

```json
{
  "mcpServers": {
    "php-regex": {
      "command": "/path/to/project/vendor/bin/regex-mcp",
      "args": ["--php-version=8.2"]
    }
  }
}
```

### Claude Desktop

In `claude_desktop_config.json` (Settings, Developer, Edit Config):

```json
{
  "mcpServers": {
    "php-regex": {
      "command": "php",
      "args": ["/path/to/regex.phar", "mcp", "--php-version=8.2"]
    }
  }
}
```

### Cursor

In `.cursor/mcp.json` at the project root, or in the global settings:

```json
{
  "mcpServers": {
    "php-regex": {
      "command": "/path/to/project/vendor/bin/regex-mcp",
      "args": ["--php-version=8.2"]
    }
  }
}
```

### Zed

In `settings.json`, under `context_servers`:

```json
{
  "context_servers": {
    "php-regex": {
      "command": {
        "path": "/path/to/project/vendor/bin/regex-mcp",
        "args": ["--php-version=8.2"]
      }
    }
  }
}
```

### VS Code

In `.vscode/mcp.json`:

```json
{
  "servers": {
    "php-regex": {
      "type": "stdio",
      "command": "/path/to/project/vendor/bin/regex-mcp",
      "args": ["--php-version=8.2"]
    }
  }
}
```

---

## The Tools

Each tool answers two things: a text, for a client that reads prose, and a structured document, for one that reads data. The document is the one the CLI prints for the same question with `--json`, so the [JSON output reference](../reference/json-output.md) describes every key; `regex_lint` answers the issues of the lint report without the keys that place a pattern in a file and without the ReDoS analysis, which `regex_redos` gives.

Both travel as JSON, which holds UTF-8 only: a byte of the pattern that no UTF-8 character takes is spelled `\xNN` in the text as in the document, as the CLI's `--json` spells it. Without `u`, `regex_format` laying `/é{2}/` out at a narrow width puts the two bytes of `é` on two lines, and answers them `\xC3` and `\xA9{2}`.

### `regex_validate`

| Argument | Meaning |
|----------|---------|
| `pattern` | The pattern as written in PHP source, delimiters and flags included |
| `php_version`, `pcre_version` | The target to judge for; see [Target PHP and PCRE2](#target-php-and-pcre2) |

The document of `regex validate --json`: the pattern and its [validation](../reference/json-output.md#validation-validation) object. An invalid pattern is the answer, not a failure of the tool: `is_valid` is false, `error` says why, `offset` where, `hint` how to fix it.

```text
Expected ) at end of input (found eof).
```

### `regex_explain`

| Argument | Meaning |
|----------|---------|
| `pattern` | The pattern |
| `php_version`, `pcre_version` | The target |

The document of `regex explain --json`: the pattern and its explanation, the text the CLI prints.

### `regex_format`

| Argument | Meaning |
|----------|---------|
| `pattern` | The pattern |
| `width` | The width a line aims at, indent included; 80 by default |
| `compact` | `true` to write the pattern on one line, without `x`, layout or comments |
| `php_version`, `pcre_version` | The target |

The document of `regex format --json`: the pattern laid out or compacted, whether it changed, and the reason when it was given back as written. The result matches exactly what the pattern given matches.

### `regex_transpile`

| Argument | Meaning |
|----------|---------|
| `pattern` | The pattern |
| `dialect` | `javascript` or `js`, `html_pattern` or `html`, `python` or `py`, `go` or `golang`, `rust` or `rs` |
| `python_version` | The Python release the pattern runs on, as `3.11`, which carries atomic groups |
| `rust_regex_version` | The release of Rust's `regex` crate the pattern runs on, as `1.10` or `1.13.2`: 1.9 when left out, the oldest one written for |
| `php_version`, `pcre_version` | The target |

The document of `regex transpile --json`: the pattern in the dialect, as a literal and as a constructor call, the notes on what was rewritten to match the same, the warnings on what matches differently. A construct the dialect cannot express is refused with its reason, never approximated:

```text
Subroutine calls are not supported in JavaScript.
```

### `regex_redos`

| Argument | Meaning |
|----------|---------|
| `pattern` | The pattern |
| `mode` | `theoretical` (default) reads the pattern; `confirmed` also replays the witness through the engine on this machine, under the library's own caps |
| `threshold` | The lowest severity confirmed mode replays: `low`, `medium`, `high` or `critical` |
| `php_version`, `pcre_version` | The target |

The `redos` member of the document `regex analyze --json` prints, the [ReDoS analysis](../reference/json-output.md#redos-analysis-redos_analysis) object: `severity`, `complexity`, the `witness` that pumps the backtracking (`prefix`, `pump`, `suffix`), the `hotspots` in the pattern, the `recommendations`, and in confirmed mode the `confirmation` with its samples. The text reads the headline then the recommendations:

```text
Exponential backtracking (proven)
Make the risky part possessive, or wrap it in an atomic group (?>...), where no match needs it to give back what it read: its rounds then read the attack one way.
```

The [ReDoS guide](redos.md) explains the verdicts, and the [ReDoS analysis reference](../reference/redos-analysis.md) what they guarantee.

### `regex_compare`

| Argument | Meaning |
|----------|---------|
| `pattern1`, `pattern2` | The two patterns |
| `method` | `intersection` (default): do they share a subject? `subset`: does `pattern2` match every subject `pattern1` does? `equivalence`: do they match the same subjects? |
| `php_version`, `pcre_version` | The target |

The document of [`regex compare --json`](../reference/json-output.md#compare). The answer holds for every subject, not for a sample of them. Each pattern has to match the whole subject, as if written between `\A` and `\z`: `/a/` and `/^a$/` match the same ones. Two routes, `/^\/blog\/\d+$/` and `/^\/blog\/[a-z0-9]+$/`, share a path:

```text
Both patterns match the whole of "/blog/0".
```

When the patterns share no subject, when the first is a subset of the second or when the two are equivalent, the check passes, and there is no subject to show. A pattern may match no whole subject at all: `/a(?=b)/` needs a `b` past the end. That is enough for the check to pass, whatever the other pattern is, and a line says so. `/a(?=b)/` and `/c(?=d)/` under `equivalence`:

```text
The patterns match the same whole subjects.
Note: Neither pattern matches a subject as a whole, which is enough for the check to pass.
```

Where a limit is reached before that is known, the line says that it is not known.

A pattern the comparison cannot read, one with a back reference say, is refused with its reason, never approximated. So are two patterns too large to compare. The tool stops sooner than the command on some of them, so that it answers in seconds: its searches read five million states of the patterns at most, a count the command does not keep. Two patterns the tool refuses with `Automata work budget exceeded` may have an answer from `regex compare`.

### `regex_generate`

| Argument | Meaning |
|----------|---------|
| `pattern` | The pattern |
| `near_miss` | `true` to draw strings the pattern refuses, one edit away from a match: the negative cases of a test |
| `count` | How many different strings to draw, 1 to 50; 1 by default |
| `seed` | An integer, to draw the same strings on every call |
| `php_version`, `pcre_version` | The target |

The document of [`regex generate --json`](../reference/json-output.md#generate). `count` and `seed` may be written `3.0`, as a JSON integer may. A string holds 1,000 characters at most, and each one is checked by the PCRE2 that runs the server: a pattern the target reads otherwise, as `/a{,3}/` for PHP 8.1 where PCRE2 10.43 or later runs, is refused. The text quotes one string a line. Three near misses of `/^[A-Z]{3}-\d{4}$/`, with the seed 7:

```text
3 near misses, which the pattern refuses:
"MEF-798A"
"KYT8605"
"GRQ3566"
```

When fewer different strings are found than `count` asks for, the call is refused, and the message says how many were found: the pattern may match others.

```text
Only 2 different samples matching /^(?:yes|no)$/D were found, 5 were asked for.
```

A client stops waiting after a minute, and a draw can take that long where the engine backtracks: to refuse a near miss of `/^(?:a?){1000}$/`, it tries every way to share the `a` between a thousand `a?`. The tool gives each check 250,000 steps of the engine divided by `count`, 5,000 for fifty strings, where PHP gives a million. A string that takes more is not given, so on such a pattern the strings may be others than the command's, or too few, and the call is refused. Asking for fewer gives each one more steps. A `pcre.backtrack_limit` set lower for the server is kept.

A pattern longer than 500 bytes is refused as well, for the memory: the engine keeps every capturing group again at each group it enters, and 8,000 bytes of nested groups take it 480 MB. The command has neither limit.

### `regex_lint`

| Argument | Meaning |
|----------|---------|
| `pattern` | The pattern |
| `php_version`, `pcre_version` | The target |

What [`regex lint`](cli.md) finds in one pattern, without a file: `issues`, the findings of the [lint rules](../reference/rules.md), and `optimizations`, the shorter forms that match the same. The document is described in [One pattern without a file](../reference/json-output.md#one-pattern-without-a-file). `/^[a-zA-z0-9_]+$/` reads, as text:

```text
Warning: Character class "[a-zA-z0-9_]" at offset 1 holds redundant elements. (regex.lint.charclass.redundant)
Suggestion: Redundant elements: range 'a'-'z' (covered by range 'A'-'z'), '_' (covered by range 'A'-'z')
Read more: https://php-regex.com/reference/rules/redundant-character-class-elements/
Warning: Suspicious ASCII range "A-z" at offset 5 includes non-letters between "A" and "z" in ASCII order. (regex.lint.charclass.suspiciousRange)
Suggestion: Use separate ranges like [A-Z] and [a-z] (or combine as [A-Za-z]).
Read more: https://php-regex.com/reference/rules/suspicious-ascii-ranges/
```

A pattern with nothing to report reads:

```text
No issue found. How long a match may take is not judged here: regex_redos judges it.
```

The rules run with their defaults, as `regex lint` runs them, so without the ReDoS analysis. A rule that warns of backtracking reads the shape of the pattern: `regex_redos` may prove safe a pattern warned of here, and slow a pattern with no issue, as `/^\s*(.*?)\s*$/`.

The pattern stands alone, where `regex lint` reads the code around it. `regex.lint.literal.invisible`, which compares a pattern with the source that writes it, has no source to read. `regex.lint.anchor.alternationPrecedence` does not know the call: it reports `/^<|>$/`, a likely mistake in a test of a subject, and `regex lint` reports nothing on `preg_replace('/^<|>$/', '', $tag)`, which means to strip either end, nor on `preg_split()`.

---

## Target PHP and PCRE2

Every answer is a verdict for a PHP version and a PCRE2 release, resolved in this order:

1. `php_version` and `pcre_version` in the tool call;
2. `--php-version`, `--pcre-version` and `--locale` given to `regex-mcp` or `regex mcp`;
3. the PHP running the server, and the PCRE2 it bundles.

`php_version` names one version (`"8.2"`) or a range, as a Composer constraint (`">=8.1"`, `"^8.1 <8.7"`): a library that installs on several PHP versions passes its `require.php`. The answer is computed for the lowest version, and the pattern is also validated at every later version of the range where a rule of the library changes. The structured content carries `target`, the versions judged, and `range`, each version's verdict, the floor first, as the [CLI's JSON](../reference/json-output.md#range-point-range_point) does. The text answer says it too, in the words of `regex lint`: an `Error:` line when a later version refuses the pattern, a `Warning:` line when one reads it otherwise or gives it another meaning, and a `Note:` line for each note of the resolution (a range clipped to PHP 7.3, a PCRE2 judged with older rules). The answer stays a success when the lowest version accepts the pattern.

A PHP of 7.2 or earlier is refused: it ships PCRE1, which the library does not judge. The server reads no `regex.json` and no `composer.json`: a client started from another directory would read the wrong project's, so the target is what the command line and the call say.

---

## Errors

An invalid pattern, a construct a dialect cannot express, a width below one, a target the library does not judge for: each is answered as a flagged tool result (`isError`), whose text is the message and whose structured content is the CLI's [error envelope](../reference/json-output.md#the-error-envelope), with the pattern's validation when the pattern is what failed. The agent reads the message and fixes the pattern.

A protocol error is for the protocol only: an unknown tool name, or an argument the tool's schema refuses (an unknown key, a `mode` outside `theoretical` and `confirmed`), is answered as a JSON-RPC error by the server. A tool that fails for another reason is answered as an internal error and the server keeps serving.

---

## Troubleshooting

### The server does not start

Run the command the client runs, by hand, and send it one line:

```bash
echo '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"shell","version":"0"}}}' | vendor/bin/regex-mcp
```

One JSON line comes back, with `"serverInfo":{"name":"php-regex"}`. A message about `mcp/sdk` instead means the SDK is not installed where the command runs: `composer require --dev php-regex/regex-mcp` installs it beside the package, and the phar carries it.

### Stdout must stay clean

The protocol is stdout: a byte of anything else there ends the session. The server sends PHP's warnings and its own log to stderr, where every client shows them. A PHP extension or an `auto_prepend_file` that prints on start-up breaks the channel: run the command by hand, as above, and read what comes before the first `{`.

### The server runs out of memory

A long pattern can take more than the 128 MB PHP gives a script by default, and a PHP that runs out of memory ends the server. The server raises a `memory_limit` of 128M, the default and the value of PHP's sample `php.ini` files, to 512M. It keeps any other one: raise yours if it is lower. What a call read, the patterns and their trees, is dropped before the next one, so a long session takes no more than its hardest call.

### The answers judge the wrong PHP

Without `--php-version`, the server judges for the PHP that runs it, which is the one the client started, not the project's: name the project's PHP on the command line, or in each call.

---

## Related Pages

- **[CLI guide](cli.md)** — the commands whose documents the tools answer
- **[JSON output reference](../reference/json-output.md)** — every key of every document
- **[ReDoS analysis reference](../reference/redos-analysis.md)** — what the verdicts guarantee
- **[LSP guide](lsp.md)** — the same judgement in an editor
