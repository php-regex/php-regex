# TODO

## Before the tag

- **PHPStan 2.4.0**: 2.x pins PHPStan 2.4.0 and phpstan-phpunit 2.1.10
  since the tools bump, and `composer phpstan` stops there on an internal
  error ("Maximum call stack size … Infinite recursion?") in
  `tests/Integration/Bridge/PHPUnit/MatchesPatternTest.php`, on a loop
  that writes an array into itself by reference. The branch
  `phpstan-24-fallout` (`852d30dbd7`) works around the crash. Behind it,
  2.4.0 loads the bootstrap files later, so the PHPUnit data providers
  are no longer exempted: 68 findings in the providers and 12 others,
  counted before the bump landed. Pin `<2.4` or adapt.

## Open questions

- **Searches still proven safe though quadratic**: a loop whose steps
  read classes that behave apart, beside branches that take some of the
  mixed runs. `/aa|bcbc|(?:a|bc)+d/` takes 411 ms on 2,700 `abc`,
  `/axz|byz|(?:[ab][xy]z)+!/` 79 ms on 2,700 `ayz`, and
  `/aaa|bbb|abab|baba|[ab]+c/` is of the same family on `aab`; the run
  words of the correctness contracts do not close it. Keep it as a
  documented limit until after 2.0.0, leave the search unread wherever a
  step mixes such classes (119 proofs of the corpus lost, 332 in strict
  mode), or read the search over the live attempts before the tag.

- **`json_encode()` of a solver result** dumps its public properties
  (camelCase, the target as `{pcreVersion, locale, phpVersionId}`), where
  `regex:compare --format=json` writes snake_case keys and
  `target{php,pcre,locale}`. Give the results (and `PcreTarget`) a
  `jsonSerialize()` before the tag, or leave the dump.
- **`PatternLab::isLinear()` and `assertPatternIsLinear()`** pass a
  pattern whose search of every match is quadratic
  (`IsLinearTest::test_is_linear_passes_a_search_quadratic_only_for_every_match`
  pins it, and the bridge's docs promise only "the unanchored search"),
  and one whose first-match search went unread (`/(?! +)[^x]/`). Failing
  there needs a public way to tell that the search was read, such as
  `RedosAnalysis::isSearchRead()`.
- **The lexer's own regexes through `preg_match_all()`**: a floor on
  atomic bodies reports `/a++(?>[^b]++\w)?/`, still proven safe though
  quadratic through `preg_match_all()` (31.9 ms on 8,000 `ac`), but it
  reports two of the lexer's own regexes too, which
  `RedosCallerPcreLimitsTest::test_the_internal_regexes_are_linear` wants
  proven linear: they are quadratic through `preg_match_all()` (72.7 ms
  on 8,000 `(?C`), and the lexer only runs them with `preg_match()` at an
  offset. Narrow the test to that call or rewrite the two regexes, then
  land the floor.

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
