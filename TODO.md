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
- **`/a(?:b.*c)?/` is proven safe though its search of every match is
  quadratic**: `preg_match_all()` takes 44 then 695 ms on 4,000 then 16,000
  bytes of `ab`. So are `/\w+(?:\(.*\))?/`, `/<!--.*?-->|./s` and the
  pattern of `Gitignore.php` in Symfony Finder. `SearchCostProver` drops
  the run of a call that fails where it starts or stops before the end,
  and still counts the search as read.
- **`/^(?:(?=b)a*a*x|a*)/` is reported polynomial, and
  `/(?:(?=\Qb\E)(?:a|a)+$|a*)/` exponential, both proven**: the engine takes
  0.05 ms on 100,000 `a`, the lookahead never holding there.
- **The witness of a slow pattern may lack the character PCRE2 looks for
  first**, and then costs nothing under 5,000,000 bytes: 32 patterns of the
  corpus, `/<\/([\w-]+)[^>]*>/` among them. Four of them at least are slow on
  a short text all the same, with that character after a line break:
  `/{(field|fieldgroup)\s+(.*?)}/i` takes 5.7 then 90 ms on 1,000 then 4,000
  spaces, two line breaks and `}`. Give that witness where there is one, and
  say where the cost starts for the others.
- **The optimizer lists a change it made inside a part it then removed**:
  `/(?:[0-9]+b){0}c/` becomes `/c/`, and the list says "Wrote [0-9] as \d.".
- **`regex.lint.quantifier.zero` says `(?:x){0}` can be removed from
  `/(?=a)(?:x){0}a+/`**, which changes the match before PCRE2 10.50: the
  optimizer refuses that rewrite for those targets.
- **`bin/corpus` takes a pull that timed out for a branch gone from the
  remote**, and moves the checkout to the default branch.
- **The samples "Pattern 1" and "Pattern 2" of `docs/visitors/README.md`
  miss two `use` lines**, and stop on an error when copied.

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
