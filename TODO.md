# TODO

## Before the tag

- **Merge #501**, then retarget #502 on 2.x, merge `origin/2.x` into
  `pre-tag-leftovers-2`, push and merge it.
- **Refresh the findings pages** once #502 is in: `quantifier.lazyEnd` no
  longer reports eight published findings, where the rewrite it offered
  changes what `preg_replace()` returns (WordPress `canonical.php` lines
  585 and 688, two DataDog copies, four in mpdf).
- **Name the dialect in the playground**: `docs/assets/js/playground.js`
  still labels it "Target", where the commands now show
  `Dialect: <name>`.
- **ReDoS verdicts the engine contradicts**: `/(?:[^b]|b(?!c)|a)*/` and
  `/(?:\r(?!\n)|a|a)*/` are reported exponential though neither can fail,
  and `/\A.+[\s\S]*+x/` quadratic though PCRE2 passes the possessive run
  in one step.

- **`quantifier.emptyRepeat` in quadratic time**: a pattern of 1,000
  copies of `x(?:a*)+` takes some 22 s to lint with that rule alone, four
  times as long for twice the copies; the other rules read such a pattern
  in linear time.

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
