# TODO

The order: every point below, then 2.0.0-RC2, then what its testers find,
then 2.0.0.

## Before 2.0.0-RC2

- **The first two draws of a sample are checked under the caller's limits**,
  whatever length is asked: `/a+[a-z]*+xz/` takes 0.8 s on 2,000 `a` and
  `xz`, eight times more on twice as many. Documented in the API reference.
- **A near miss of an anchored `(*SKIP:NAME)` whose mark no `(*MARK:NAME)`
  set may match under the JIT**: it is checked without it, where the skip
  ends the attempt.
- **The optimizer removes a zero repeat that decides where PCRE2 looks for a
  match** when `verifyWithAutomata` is off: `/(?=a)x{0}A/i` comes back
  `/(?=a)A/i`, and PCRE2 10.50 finds nothing in `a` with the first and finds
  it with the second. With the default options the pattern stays as written.
  The linter leaves that repeat alone since #557: the same refusal belongs in
  `isRemovedRepeat()`, whatever the options, with its test.
- **`bin/status` says it reads only, and `bin/ci-answer`, which it runs,
  fetches** the head of a squashed pull request into the checkout. Limit the
  sentence in `bin/status` and in CONTRIBUTING.md, or compare without
  fetching. A lookup GitHub refuses (403, rate limit, no network) is also
  answered `unread` with nothing on stderr: say why, as the pushes probe of
  the same script does.
- **To check**: for a target before PCRE2 10.45, whether
  `regex.lint.quantifier.zero` still tells `/(?=a)b?a(?:(*ACCEPT)){0}/` that
  its repeat can be removed, and what PCRE2 10.32 to 10.44 find in `a` with
  and without it.
- **A transpiled pattern finds a match PCRE2 misses, and nothing says so**,
  where a lookahead asserts the character the pattern requires again:
  `/(?=a)b?A/i` and `/(?=(?:x|y){0})a?/` find nothing in `a` up to 10.50, and
  the pattern written for JavaScript finds it. Warn, as for a repeat PCRE2
  makes possessive.
- **A rewrite loses a match under the JIT of PCRE2 10.39 to 10.42**, whose
  code misses one where an alternative that can match nothing stands before a
  repeat of one character: `/(b(?:x){0}|)b*b/` finds `b` in `b`, and
  `/(b|)b*b/`, which the optimizer writes, finds nothing there.
  `/(?:b|^)(?:x*)+b/` finds it too, and `/(?:b|^)x*b/`, which the hint of
  `regex.lint.quantifier.emptyRepeat` writes, does not. The interpreter and
  the releases from 10.44 on find it.
- **To check**: `PatternInfoAnalyzer`, `RequiredLiteralAnalyzer` and
  `bin/regex graph` translate the pattern as the PCRE2 that runs reads it,
  not as the release the caller names: whether an answer changes, as with
  `\w` under `u` on each side of 10.43.
- **Three lint rules advise an edit that loses a match beside `\R`**:
  `regex.lint.quantifier.zero` on `/^.+(?:a){0}\R$/`, `regex.lint.group.redundant`
  on `/^(?:.)+\R$/` and `regex.lint.group.empty` on `/^.+?(?:)\R$/`. Each finds
  `"a\r"`, and nothing once edited: PCRE2 makes `.+` possessive before `\R`.
  The rules do not ask `NewlineSequencePossession`, as the optimizer does.
- **Asking whether a pattern compiles may take for ever**: `PcreEngine::compile()`
  matches the empty string, and `/(?:|(?=)){13}(*SKIP:n)(*F)/` takes 5 s
  there, twice as much or more for each choice added, as each skip whose mark is not
  found starts the attempt again. Under a backtrack limit of 1 it answers at
  once, and an error met while matching is no compilation error already. The
  Generator asks with the `A` modifier since #558; PHPStan, Psalm, the
  Optimizer, Infection, Rector, PHPUnit and the Transpiler ask as before.
- **A negative lookaround that holds inside a character is not warned of**
  when a pattern without `u` is transpiled: `/(?!^)/` and `/(?!é)/` match
  after the first byte of `é` in PCRE2, and at its end in JavaScript. It is
  the family of `\B`, which `regex transpile` warns of since #563.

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
   of `README.md`, `docs/llms.txt`, `UPGRADE-2.0.md` and the
   organization's profile (the two `composer config` lines, the
   `:2.x-dev` suffix, the "2.0 is coming" section). Read the diff.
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
