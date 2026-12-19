# TODO

## Before the tag

- **`regex:lint` walks a linked repository whole**: the declaration walk
  follows a package Composer links from a path repository, so in the demo
  applications, whose `vendor/php-regex/php-regex` links the repository
  root, it reads 651,789 files (the repository's `vendor/`,
  `tools/*/vendor/` and corpus included) before it lints `app/`. Skip the
  `vendor/` of a linked package, whose dependencies Composer installs in
  the application's own `vendor/`.
- **Findings name their place, in two pull requests**: the corpus log
  showed one rule's message thirteen times for one pattern
  (`PhpdocNullableTypeFixer.php:135`, "Alternation contains an empty
  alternative." ×13), each at its own offset. The first pull request gives
  the 22 rules that repeat a quote and `at offset N`, and PHPStan the
  message without its offset; the second gives the ~24 other per-node rules
  their offset and a test that holds every id to it. The second also
  reports every duplicate branch of `alternation.duplicateDisjunction`,
  which stops at the first (`/^(?:ab|cd|ab|ef|cd)$/` misses `cd`), and
  quotes the two branches of `overlap.charset` from where they differ,
  where both read `"[a-zA-Z_\x7f-\xff][a-zA-Z0-9_…"` today. Both merge
  before the tag, then `task corpus` refreshes the findings pages.
- **Rule precision from the corpus log, a spec first**: sort the corpus
  findings before narrowing anything.
  - `flag.override` reports `(?i)…(?-i)` 76 times, an idiom that reads as
    `(?i:…)`, and its hint says to remove an outer flag there is none of:
    offer `(?i:…)`.
  - `charclass.literalMetachar` reports 34 classes such as `[\s*/]`, most
    of them meant, a few maybe not (`[,\s+]`).
  - `charclass.redundant` and `charclass.duplicateChars` both report one
    class, each a different element; the second says "duplicate" for an
    element a shorthand covers (`\r` beside `\s`) and names the first only.
  - `charclass.suspiciousRange` reads a range of two letters only: it
    misses `+-^` in `[\w!#$&.+-^_]` (Adyen `HeaderSelector.php:123`), a
    range over digits and capitals meant as three characters, where
    `[ -~]` is meant.
  - `anchor.alternationPrecedence` leaves alone every alternation anchored on
    one side per branch, to spare the trim idiom `/^\s+|\s+$/`, and so
    misses `/^([12345]{1}\d{2})|([12345]{1}XX)$/` (swagger-php), which
    matches `123abc` and `abc123XX`: the trim idiom repeats one piece in
    both branches, this one does not.
  - The rewrite a TIP shows keeps a flag the block calls useless: 166
    blocks warn that `i` is useless and keep it (`#[^a-zA-Z0-9\-\_]#is`
    gives `#[^a-zA-Z0-9\-\_]#i`), 10 for `D`, 4 for `x`.
    `FlagRewrites::removeUselessFlags()` drops `s` and `m` only: drop a
    flag on the verdict of the `flag.useless.*` rules, not a copy of it.
    In `deptrac.yaml`, `Linter` depends on `Optimizer` and not the other
    way around, so the linter either passes those flags in or the check
    moves below both.
  - A pattern under `x` on one line gets the diff of a layout, a `---`
    between its `-` and `+` lines (10 single-line blocks, e.g.
    `/.*Array\s\( (.*)\)/msx`): `ConsoleFormatter::isExtendedModePattern()`
    reads the flag, not whether the pattern spans several lines.
  - The rewrite escapes a hyphen that closes a class, `[a-zA-Z-]` into
    `[a-zA-Z\-]` (php7mar `options.php:174`): longer, and nothing gained.
- **A proven ReDoS names the part its attack pumps, a spec first**: the
  witness comes from the proof, the risky part and the hotspot offsets
  from the heuristics, which name the first loop of the shape — or
  nothing when they miss it (`s9e/TextFormatter`
  `patchElementInspector.php:153`, `thephpleague/glide` `Size.php:119`).
  The attack `"[\n]:! (" . "\n\\!" x n` on `KeepAChangelogParser.php:76`
  pumps `\((?:[^()]|\\.)*\)`, and the report names `[^"]|\\.` at 31-39;
  `"-" x n` on `recipe.php:508` pumps `(?:[\-–—]+|…)+`, and the report
  names `^|\n|<p>`. The proof keeps no place in the pattern
  (`ProofResult` holds the prefix, pump and suffix only): carry the offset
  of the pumped loop up from the automaton, and let the heuristics speak
  only without a proof. The ten or so generic lines under each proven
  finding go with it.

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
- **The bridge commands differ**: explain, compare and transpile run one
  implementation in the CLI and both bridges, with the same lines,
  colours, exit codes and JSON (#532, #533). Left:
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
