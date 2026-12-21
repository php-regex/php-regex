# TODO

## Before the tag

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

## Found on the pull requests of 2026-12-21

- **`/(?aW)\w/u` is not reported**: `ShorthandWithoutURule` stops under
  `/u`, though an option of `a` keeps `\w` to ASCII there (found on #545).
- **The language server offers "Add /u flag" where an option of `a`
  restricts the shorthand**: `/u` alone does not lift it
  (`CodeActionHandler`, found on #545).
- **A class under `(*TURKISH_CASING)` and `r` is left unread**
  (`ClassSetProvider::membersUnderRestrict()`): `/(*TURKISH_CASING)(?r)(?![i])I/iu`
  and `(?=[^i])I`, which match nothing, are not reported impossible. Under
  `r`, `i` and `I` hold each other, and U+0130 and U+0131 themselves alone
  (PCRE2 10.50).
- **The PHP 8.1 test cells are twice as slow**: #550 gave them 55 minutes
  (41 at the dependency floor under PHPUnit 10.5, where the other cells
  take about 20); #547 was cancelled at 97 % of the 40 it had. Find what
  makes that cell slow, so the limit comes back to 40.
- **`ExtendedCharClassDisplayTest` depends on the order**:
  `test_the_highlight_is_whole_or_fails_under_a_backtrack_limit_of_one`
  fails in a large mixed run and passes alone: an earlier test leaves a
  PCRE setting or a cache the highlight reads.
- **12 auto-possession tests fail on PCRE2 10.50**
  (`RedosAutoPossessionReadingTest`, `PossessivePairsTest`):
  `/\P{L}+\P{N}/u` matches `!!` there, and their oracle reads the
  auto-possession of 10.49.
- **Assertions under a lowered `pcre.backtrack_limit`**: about 20 test
  files lower it, and one that asserts before restoring it breaks under
  PHPUnit 10.5 once PHPUnit's own regex was compiled without the JIT
  (`RedosHeuristicShapesTest::steps()`, fixed in #550). Sweep the others.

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
