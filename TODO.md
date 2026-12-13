# TODO

## Before the tag

- **PHPStan 2.4.0**: merge #521 once its checks pass. 2.x pins PHPStan
  2.4.0 and phpstan-phpunit 2.1.10 since the tools bump, and
  `composer phpstan` stops there on an internal error; the pull request
  works around the crash, registers PHPUnit's autoloader from a
  configuration file (2.4.0 runs the bootstrap files after the PHPUnit
  extension has looked for the installed version) and rewrites the reads
  2.4.0 no longer follows.
- **Searches proven safe though quadratic**: merge #523 once its checks
  pass, after #521, whose commits it holds. It reads the search of
  `preg_match()` over the attempts alive at each character
  (`/aa|bcbc|(?:a|bc)+d/` and its family are reported), leaves the search
  of every match unread past an atomic body kept whole
  (`/a++(?>[^b]++\w)?/`), and prints `\P{ ^Lu}` as written. Then refresh
  the findings pages: nine searches of the corpus are newly reported.
- **`regex:lint` walks a linked repository whole**: the declaration walk
  follows a package Composer links from a path repository, so in
  `demo/laravel`, whose `vendor/php-regex/php-regex` links the repository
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
  not keep. Keep it as a documented limit until after 2.0.0, or design
  that reading before the tag.
- **`json_encode()` of a solver result** dumps its public properties
  (camelCase, the target as `{pcreVersion, locale, phpVersionId}`), where
  `regex:compare --format=json` writes snake_case keys and
  `target{php,pcre,locale}`. Give the results (and `PcreTarget`) a
  `jsonSerialize()` before the tag, or leave the dump. Proposed: the four
  results and `PcreTarget` implement `\JsonSerializable` with the keys
  the compare commands write.
- **`PatternLab::isLinear()` and `assertPatternIsLinear()`** pass a
  pattern whose search of every match is quadratic
  (`IsLinearTest::test_is_linear_passes_a_search_quadratic_only_for_every_match`
  pins it, and the bridge's docs promise only "the unanchored search"),
  and one whose first-match search went unread (`/(?! +)[^x]/`). Failing
  there needs a public way to tell that the search was read, such as
  `RedosAnalysis::isSearchRead()`. Proposed: `isSearchRead()` and
  `isEveryMatchSearchRead()` on the analysis, `assertPatternIsLinear()`
  failing on an unread first-match search, and an
  `assertPatternIsLinearForEveryMatch()` beside it.
- **Demo applications cover the newest lines only**: `demo/symfony`
  (Symfony 8) and `demo/laravel` (Laravel 13) need PHP 8.4, where the
  bridges declare Symfony 6.4, 7.4 and 8 and Laravel 10.37 to 13 on PHP
  8.1. Both bridges run on PHP 8.1 under Symfony 6.4.52 and Laravel
  10.50.5; Laravel 10 installs only with `audit.block-insecure` off.
  Proposed: one application per line, `demo/symfony/{6.4,7.4,8.2}` and
  `demo/laravel/{10,11,12,13}`, each locked on its lowest PHP
  (`config.platform.php` and `.php-version`), the workflow running each on
  that PHP and on the newest, Dependabot reading `/demo/*/*`.
- **The bridge commands differ**: `regex:routes` lists and validates the
  constraints in Laravel but finds shadowed and overlapping routes in
  Symfony; `regex:compare --format=json` exists only in Laravel; explain,
  compare and transpile render three ways (the CLI, Symfony's console
  style, Laravel's own banner), and Laravel's transpile alone leaves out
  the `new RegExp()` form; Laravel has no `regex:analyze`. Only `regex:lint`,
  rendered by the linter, reads the same in both. Proposed: one
  implementation per command (options, rendering, JSON) shared by the CLI
  and both bridges, each bridge supplying only what its framework holds
  (routes, configuration); `regex:security` and `regex:validator` stay
  Symfony's. Names, options and JSON freeze with the tag.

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
