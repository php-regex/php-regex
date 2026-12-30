<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=3">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=3">
        <img src="art/banner.png?v=3" alt="PHPRegex Language Server" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-language-server"><img src="https://img.shields.io/packagist/dt/php-regex/regex-language-server.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-language-server"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-language-server.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex Language Server
========================

A language server for the regex patterns of PHP files: diagnostics, hovers, completions and code actions in any LSP editor.

The server reads PHP source over stdio, finds the regex literals in it — the patterns of `preg_*` calls, of library calls such as `Preg::match()` or `$this->assertMatchesRegularExpression()`, and of the calls to functions whose parameter is marked `#[RegexPattern]` — and answers in JSON-RPC, so every LSP editor can check patterns while you type.

Documentation: [php-regex.com](https://php-regex.com) — the [LSP guide](https://php-regex.com/guides/lsp/) gets diagnostics into your editor.

Features
--------

- Diagnostics on open and on change: every pattern of the file is parsed, validated and linted, and the findings are published to the editor; a pattern PCRE refuses gets that error alone.
- Hovers in plain English: hold the pointer on a pattern to read what it matches, token by token.
- Completions inside patterns: shorthands after a backslash, Unicode properties after `\p{`, POSIX classes after `[:`, groups after `(?`, flags after the closing delimiter.
- Code actions: one action adds the `u` flag a Unicode pattern lacks, one applies the optimizer's rewrite — `/[0-9]{1,}/` becomes `/\d+/` — and two lay a long pattern out over lines under `x` or compact it back to one line.
- The calls `regex lint` reads: the native ones (`preg_*`, `RegexIterator`, `filter_var()`), the presets `extraction.interop` in `regex.json` names (every one by default; an unknown name is an error, shown, and the server reads as without `regex.json`), the helpers `extraction.functions` names, a pattern held in a constant, a variable or a property of the same file, diagnosed at its literal, and one held in a class constant or an enum case of another file of the workspace or of `vendor/`, diagnosed at the argument naming it; `@regex-ignore` works as in the lint. A pattern assembled from several pieces at the call, or written as a heredoc, is reported by `regex lint` but gets no diagnostic in the editor.
- Functions marked `#[RegexPattern]` (or PhpStorm's `#[Language('RegExp')]`): their calls are checked at that argument, the declarations read at start-up from the workspace's PHP files (under `paths`, out of `exclude` in `regex.json`) and from `vendor/` whatever `exclude` says (read again when the editor reports `vendor/composer/installed.json` changed), and from the open documents as you type. A document in `vendor/` gets no diagnostics.
- One target per workspace: patterns are judged for one PHP and PCRE2 pair, resolved from the editor settings, `regex.json`, `composer.json` or the running PHP.

Installation
------------

```bash
composer require --dev php-regex/regex-language-server
```

Requires PHP 8.1+ with the `tokenizer` extension. The binary is installed as `vendor/bin/regex-lsp`; `--help` prints its options, `--version` the release it was built from.

Configuration
-------------

Every pattern of the workspace is judged for one target, a PHP and PCRE2 pair, resolved once at `initialize` and logged where the editor shows the server output (`Target: PHP 8.4.26, PCRE2 10.49 (running PHP)`).

| Option | Accepts | When absent |
|--------|---------|-------------|
| `initializationOptions.phpVersion` | `"8.2"`, `"8.2.4"` or `80200` | `phpVersion` in `regex.json`, then `composer.json`, then the running PHP |
| `initializationOptions.pcreVersion` | a PCRE2 release, `"10.42"` for instance, used as is | `pcreVersion` in `regex.json`, then `config.platform.lib-pcre` in `composer.json`, then the running PCRE2 when the target is the running PHP's minor, then the release the target PHP bundles |
| `initializationOptions.locale` | an `LC_CTYPE` locale this machine can set, `"tr_TR.UTF-8"` for instance | `locale` in `regex.json`, then the one of the PHP running the server |
| `initializationOptions.redos` | `true` or `false`: run the [ReDoS analysis](https://php-regex.com/guides/lsp/#redos-analysis) and publish its verdict on each pattern, with the mode and the threshold of `checks.redos` in `regex.json` | `checks.redos.enabled` in `regex.json`, then off |
| `initializationOptions.trace` | `"off"`, `"messages"` or `"verbose"`: [log every frame](https://php-regex.com/guides/lsp/#tracing-the-frames) read and written on stderr | the `trace` of the `initialize` request, then `"off"`; `$/setTrace` changes it during the session |

`regex.json` (and `regex.dist.json`) sits at the root of the first workspace folder. A value the server cannot read is logged as a warning and the next source is used. Changing the target or the ReDoS analysis takes a server restart.

Usage
-----

A file opens, and a broken pattern is reported where it sits. This notification was captured from a live session:

```json
{"jsonrpc":"2.0","method":"textDocument/publishDiagnostics","params":{"uri":"file:///demo/Mailer.php","diagnostics":[
  {"range":{"start":{"line":2,"character":13},"end":{"line":2,"character":16}},"severity":1,"code":"regex.delimiter.unclosed",
   "source":"php-regex","message":"No closing delimiter \"/\" found. You opened with \"/\"; expected closing \"/\". Tip: escape \"/\" inside the pattern (\\/) or use a different delimiter, e.g. #[a-#."}]}}
```

Hovering the pattern `/^\w+@\w+\.\w+$/` returns this markdown (abridged):

````text
**Regex Pattern**

```
/^\w+@\w+\.\w+$/
```

**Explanation**

```text
Regex matches
  Anchor: the start of the subject
  Character Type: A word character [a-zA-Z_0-9], and the letters of the LC_CTYPE locale when it is not C, one or more times
  …
  Anchor: the end of the subject, or just before a newline (\n) that ends it
```
````

The pattern and its explanation each stand in a code fence longer than any run of backticks they hold, and an error message or the file a constant is written in is escaped with backslashes: what they quote is shown as written, never drawn as markdown.

Code actions are offered on the pattern they fix:

* `/\p{L}+/` without the `u` flag gets "Add /u flag for Unicode support", rewriting the literal to `'/\p{L}+/u'`.
* `/[0-9]{1,}/` gets "Apply regex optimization", rewriting the literal to `'/\d+/'`; a rewrite is offered only once the automata prove it, as `regex lint` checks its suggestions, and not where it only drops a flag nothing reads or a backslash no one needs.
* A pattern too long for its line gets "Format pattern over lines", which lays it out under `x`, its continuation lines indented four spaces past the literal's line; a laid-out pattern gets "Compact pattern to one line". Each is offered only when it changes the literal.

Integration
-----------

### VS Code

VS Code has no setting that points at an arbitrary language server: a small
extension built on
[vscode-languageclient](https://www.npmjs.com/package/vscode-languageclient)
starts `vendor/bin/regex-lsp` for PHP files. The
[editor guide](https://php-regex.com/guides/lsp/) shows the whole client.

### PhpStorm

Install LSP4IJ from the JetBrains Marketplace, then Settings → Languages & Frameworks → Language Servers: a server definition named PHPRegex, command `vendor/bin/regex-lsp`, file mappings `*.php`.

### Neovim

`init.lua` with nvim-lspconfig:

```lua
local lspconfig = require('lspconfig')
local configs = require('lspconfig.configs')
if not configs.php_regex then
  configs.php_regex = {
    default_config = {
      cmd = { 'vendor/bin/regex-lsp' },
      filetypes = { 'php' },
      root_dir = lspconfig.util.root_pattern('composer.json', '.git'),
    },
  }
end
lspconfig.php_regex.setup({})
```

Vim, Emacs, Sublime Text, Helix, Zed and the OpenCode coding agent are wired the same way; the [LSP guide](https://php-regex.com/guides/lsp/#ide-configuration) holds each snippet.

Documentation
-------------

- [LSP guide](https://php-regex.com/guides/lsp/) — editor configurations, supported methods, troubleshooting.
- [Diagnostics reference](https://php-regex.com/reference/diagnostics/) — the codes the server publishes and how to read them.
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

This package belongs to the **Language server** spot, which one company backs for a whole release. The spot is open
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-language-server` that Composer installs — and on [its guide](https://php-regex.com/guides/lsp/).
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-lsp).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).

License
-------

MIT. See [LICENSE](https://github.com/php-regex/php-regex/blob/2.x/LICENSE).
