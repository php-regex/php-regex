# TODO

The order: every point below, then 2.0.0-RC2, then what its testers find,
then 2.0.0.

## Before 2.0.0-RC2

- **On Psalm 7.48, `$matches` is `array<array-key, string>` past a loop its
  call does not decide alone**, as `while (preg_match('/(x)/', $s, $m) && $i < 2)`,
  where 7.30 to 7.47 give `array<never, never>|list{'x', 'x'}`: Psalm now
  keeps what the condition wrote, and `LoopConditions::leave()` adds the two
  sides to it. Right, but wider: leave out the type Psalm kept where the
  call always ran last and no `break`, `goto` or throw leaves the loop.
- **`/[ab](?:aaa|bbb|abab|baba|[ab]+c)?/` is called safe though its search
  of every match is quadratic**: `preg_match_all()` takes 1.0 then 13 ms on
  500 then 2,000 `aab`. Documented in the correctness contracts. Reading it
  needs the order PCRE2 tries the paths of an attempt in, which the sets of
  attempts do not keep.
- **The first two draws of a sample are checked under the caller's limits**,
  whatever length is asked: `/a+[a-z]*+xz/` takes 0.8 s on 2,000 `a` and
  `xz`, eight times more on twice as many. Documented in the API reference.
- **A near miss of an anchored `(*SKIP:NAME)` whose mark no `(*MARK:NAME)`
  set may match under the JIT**: it is checked without it, where the skip
  ends the attempt.

## Release 2.0.0-RC2

By hand, once the section above is empty.

1. **Bump**, on a branch of its own: `bin/bump --dry-run 2.0.0-RC2`, then
   `bin/bump 2.0.0-RC2`. It sets the version in `Regex.php` and in
   `docs/_data/product.yml`; the CHANGELOG section stays "Unreleased" and
   the pages keep installing from the dev channel.
2. **Rebuild the playground bundle** on the same branch, as in step 2 of
   2.0.0 below.
3. **Merge that branch**, then `bin/status` as in step 3 below.
4. **Tag**: `bin/release --dry-run 2.0.0-RC2`, then `bin/release 2.0.0-RC2`.
5. **Check it**: `regex.phar`, its signature, its checksum and its
   attestation, the phar on PHP 8.1, `v2.0.0-RC2` on Packagist for the
   nineteen packages and the twin, and `^2.0@RC` in an empty project.

## Release 2.0.0

By hand, in this order, once RC2 has been out long enough to be tried and
nothing it brought up is open.

1. **Bump**, on a branch of its own: `bin/bump --dry-run 2.0.0`, then
   `bin/bump 2.0.0`. It sets `Regex::VERSION` and `Regex::VERSION_ID`,
   dates the CHANGELOG section, sets `stable: true` in
   `docs/_data/product.yml`, and takes the dev-channel install story out
   of `README.md` and `docs/llms.txt` (the two `composer config` lines,
   the `:2.x-dev` suffix, the "2.0 is coming" section). Read the diff.
   Two texts it leaves, to take out by hand: in `UPGRADE-2.0.md`, the
   paragraph that starts at "Until 2.0.0 is tagged" and the three
   commands under it; in `.github/organization/profile/README.md`, the
   "2.0 is coming" line.
2. **Rebuild the playground bundle** on the same branch:
   `wasm/pcre2-trace/build.sh`, then `bin/playground-bundle` (it stops
   without the trace module). The bundle in `docs/assets/playground/`
   runs the last pre-release.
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
