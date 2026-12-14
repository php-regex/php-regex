# TODO

## Before the tag

- **Psalm 7.39**: merge #529 first. Psalm 7.39.0 types the `$matches` of
  `preg_match()` itself, and 53 tests of the plugin fail on 2.x and on
  every pull request until then. The pull request keeps the plugin's shape
  alone where it types `$matches`, types nothing from a call another call
  of the same `&&` or `||` writes after, reads `$matches` past a loop and
  in an arm of `match (true)`, and adds a 7.38 cell to the Psalm job.
- **Three pull requests wait behind it**: #526 (`rustRegexVersion`, and Go
  output every Go from 1.21 compiles), #527 (the JSON of the solver
  results, the linear assertions failing on a search not read,
  `PatternCompatibility::validSince()`, and a quantifier after `[[:<:]]`
  bound to its lookaround as PCRE2 binds it, whose lint finding moves to
  `regex.lint.quantifier.assertion`) and #528 (samples of a given length,
  distinct samples, near misses with their own error codes and
  `regex generate`). Each
  rebuilds the playground bundle: once one is merged, the others take 2.x
  back in and rebuild it (`bin/playground-bundle`, then `--check`); merged
  together on 2.x, the four conflict in that file alone. Merge #527 before
  #526: with the parser of #527, the Rust and Go output of #526 refuses
  `/[[:<:]]+a/` as a lookahead. The commit that writes it (`f1963a5ca8`
  on the local branch `rust-quantified-edge-prep`: the edge once, or the
  word boundary where the match may skip it) needs both, and goes on #526
  once #527 is in 2.x. #526
  and #528 change the commands of the CLI and of both bridges, as the
  branch `bridge-command-parity` does.
- **`regex:lint` walks a linked repository whole**: the declaration walk
  follows a package Composer links from a path repository, so in the demo
  applications, whose `vendor/php-regex/php-regex` links the repository
  root, it reads 651,789 files (the repository's `vendor/`,
  `tools/*/vendor/` and corpus included) before it lints `app/`. Skip the
  `vendor/` of a linked package, whose dependencies Composer installs in
  the application's own `vendor/`.

## Open questions

- **The search of every match keeps to the run words**: it is not read
  over the attempts alive at each character, as the search of
  `preg_match()` is since #523, and
  `/[ab](?:aaa|bbb|abab|baba|[ab]+c)?/` stays proven safe though
  quadratic through `preg_match_all()` (1.0 then 13 ms on 500 then 2,000
  `aab`); the correctness contracts say so. Reading it needs the order
  PCRE2 tries the paths of an attempt in, which the sets of attempts do
  not keep. Three more shapes are proven safe though quadratic there, and
  both linear assertions pass them: `/^\s*|\s+$/` through `preg_replace()`
  (a later call starts past the start of the subject, where `^` cannot
  hold: 22 then 1,320 ms on 2,000 then 16,000 spaces between two letters,
  linear with the JIT), `/\G(?!a+b)a/` (the body of a lookaround read
  again at every call: 1.1 then 63 ms, with the JIT too) and `/a+b|a??/`
  (the retry after an empty match reads the run, then matches short
  through another branch: 2.2 then 127 ms, with the JIT too). A
  `preg_match()` given an offset is such a later call. #527 lists them in
  the correctness contracts. Keep them as documented limits until after
  2.0.0, or design that reading before the tag.
- **`$matches` as a list in the Psalm plugin**: the plugin types it
  `array{0: …, 1: …}`, and Psalm 7.39 alone `list{…}`. Passed to a
  `list<string>` parameter, the plugin's shape is reported
  (`ArgumentTypeCoercion`) where Psalm alone reports nothing. Type it as a
  list where PHP writes one, a pattern without a named group, or keep the
  shape. Psalm 7.39 itself keeps the type of the right call past
  `1 === preg_match(A, $s, $m) && 1 === preg_match(B, $t, $m)`, where `$m`
  may be `[]`: the plugin's guide names it as a limit of Psalm, and nothing
  was reported to Psalm.
- **A word edge under the ASCII word option**: under `(?aW)` or `(?a)`
  with `u` (PCRE2 10.43 and later), PCRE2 narrows the `\b` of `[[:<:]]` and
  `[[:>:]]` to ASCII and keeps their look at a word character Unicode; the
  library reads both as ASCII. `/(?aW)a[[:<:]]é/u` matches `aé` for the
  engine and nothing for the library, the solver's language is empty, and
  `/(?aW)[[:<:]]{N}a/u` is valid up to 9,360 for the library where the
  engine stops at 7,280. The tree has no node for a word character that is
  Unicode whatever the ASCII option: the validator, the solver's
  translation and the lint rule on Unicode properties each read a node's
  text back from the source, so the fix touches about eleven files. #527
  pins it in `PosixWordBoundaryTest`, with the engine in the same method.
  The size half holds for a written `\w` too: `/(?aD)\b(?=\w){7281}a/u` is
  valid for the library and too large for the engine.
- **A repeat of quantified assertions is `critical`**: the ReDoS analysis
  reports `/(?:\b(?<=\w){2,3})+?/` and `/(\b(?=\w){2} +)*a/` as `critical`,
  as it does `/(?:[[:>:]]{2,3})+?/` and `/([[:<:]]{2} +)*a/`, where PCRE2
  finds nothing in 16,000 bytes in under a millisecond: a repeated
  assertion consumes nothing.
- **A sample without a most has no time bound**: under a most, a draw and a
  refusal are bounded since #528 (the refusals that took 20 to 65 s take
  under 1.5 s). Without one, a fuzzed pattern of nested possessive repeats,
  recursion and a conditional still takes 18.7 s at one seed, as before.
- **A call in a `try`, read in its `catch`**: Psalm builds the types of a
  `catch` from those before the `try` and at its end. After
  `try { if (preg_match('/(x)/', $s, $m)) { throw …; } } catch (…) { … }`,
  PHP has `['x', 'x']` in the catch; the plugin types `$m` as
  `array<never, never>|null` on Psalm 6.19 to 7.38, with an
  `EmptyArrayAccess` up to 7.22, where Psalm alone says
  `array<array-key, string>|null`; 7.39 is right. #529 no longer sharpens
  `$matches` past a loop written inside a `try`; an `if` there is as it
  was. Decide what a call inside a `try` may assert.
- **The bridge commands differ**: explain, compare and transpile now run
  one implementation in the CLI and both bridges, with the same lines,
  colours, exit codes and JSON (branch `bridge-command-parity`, not merged
  yet: over 90 files, it goes in two pull requests, the move of
  `TargetRange` and `PatternDisplay` into the toolkit first). Left:
  `regex:routes` lists and validates the constraints in Laravel but finds
  shadowed and overlapping routes in Symfony; the conflict analysis moves
  to the toolkit and both bridges report it. Two small gaps stay open: an
  error line written to stderr takes its colours from stdout (the CLI did
  already), and an option given from code as something other than a string
  is ignored. `regex:security` and `regex:validator` stay Symfony's, and
  Laravel gets no `regex:analyze`. Names, options and JSON freeze with the
  tag.

## Release 2.0.0

By hand, in this order.

1. **Bump**, on a branch of its own: `bin/bump --dry-run 2.0.0`, then
   `bin/bump 2.0.0`. It sets `Regex::VERSION` and `Regex::VERSION_ID`,
   dates the CHANGELOG section, sets `stable: true` in
   `docs/_data/product.yml`, and takes the dev-channel install story out
   of `README.md` and `docs/llms.txt` (the two `composer config` lines,
   the `:2.x-dev` suffix, the "2.0 is coming" section). Read the diff.
2. **Rebuild the playground bundle** on the same branch:
   `wasm/pcre2-trace/build.sh`, then `bin/playground-bundle` (it stops
   without the trace module). The bundle in `docs/assets/playground/`
   still runs `2.0.0-RC1`.
3. **Merge that branch**, then run `bin/status`: the twenty split
   repositories (the nineteen packages and the PHP 7.4 twin) carry the
   new 2.x head and a crawled dev version, and `ci.yml`, `workflows.yml`,
   `spelling.yml` and `demo.yml` answer for HEAD. A workflow that does not
   answer for a commit pushed without a pull request runs with
   `gh workflow run <file> --ref 2.x`.
4. **Tag**: `bin/release --dry-run 2.0.0`, then `bin/release 2.0.0`. The
   split pushes are not atomic: until the last webhook lands, a `^2.0`
   resolution fails on missing siblings.
5. **Check the release**:
   - the assets: `regex.phar`, its signature and its checksum;
     `gh attestation verify regex.phar --repo php-regex/php-regex`; the
     phar runs on PHP 8.1;
   - `bin/status` and Packagist show `v2.0.0` for the nineteen packages
     and the twin (the packages require each other at `self.version`: one
     missing tag leaves the others uninstallable);
   - the "Latest" release carries the 2.0 `regex.phar`, which
     `regex self-update` and `releases/latest` serve;
   - `uses: php-regex/php-regex@v2.0.0` once on a test repository: the
     action downloads that phar and checks its checksum.
6. **Open 2.0.1**: `bin/bump --next 2.0.1`, and commit it.
