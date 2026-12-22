# TODO

## Before the tag

## Found on the pull requests of 2026-12-21

- **`/(?aW)\w/u` is not reported**: `ShorthandWithoutURule` stops under
  `/u`, though an option of `a` keeps `\w` to ASCII there (found on #545).
- **The language server offers "Add /u flag" where an option of `a`
  restricts the shorthand**: `/u` alone does not lift it
  (`CodeActionHandler`, found on #545).
- **`regex.lint.flag.redundant` misreads the options of `a`**: it calls
  `(?aW)` redundant in `/(?aD)(?aW)\d\w/u`, though `1é` matches without it
  and not with it, and `-aW` in `(?a-aW)`. `regex.lint.overlap.charset`
  reads `/(?a)(?aW)(?:\d|\x{663})+x/u` as overlapping, where `\d` keeps to
  ASCII. `NodePredicates::applyInlineFlags()` holds `a` and its letters
  apart (PCRE2 10.50).
- **Two rules advise a removal that changes the match**:
  `regex.lint.flag.redundant` calls `-i` redundant in `/(?i-i)a/`, though
  `(?i)a` matches `A`, and `regex.lint.charclass.duplicateChars` calls `a`
  covered in `/[[:lower:]a]/iu`, though `A` no longer matches without it:
  the rule reads no flag (PCRE2 10.50).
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
- **Assertions under a lowered `pcre.backtrack_limit`**: about 20 test
  files lower it, and one that asserts before restoring it breaks under
  PHPUnit 10.5 once PHPUnit's own regex was compiled without the JIT
  (`RedosHeuristicShapesTest::steps()`, fixed in #550). Sweep the others.

- **`regex analyze` prints two statuses for a proven ReDoS**: `Status: OK`,
  then `Status: Exponential backtracking (proven)`, under `Mode:
  THEORETICAL, Confidence: MEDIUM`, as analyze does not replay the attack.
  Say one status, the proven one.
- **`/^(?:\w+\s?)+(*SKIP:n):/` is critical for the JIT only.** The interpreter ends the anchored attempt at a skip no mark named (5 steps on 8 and on 12 letters, PCRE2 10.39 to 10.50), while the JIT grows; unanchored, both grow. The verdict follows the JIT, which PHP uses by default; a build without the JIT, or `pcre.jit=0`, reads it as a false critical. Kept as is in #550; decide whether the verdict should depend on the JIT.
- **On Psalm 7.48, `$matches` is `array<array-key, string>` past a loop its
  call does not decide alone**, as `while (preg_match('/(x)/', $s, $m) && $i < 2)`,
  where 7.30 to 7.47 give `array<never, never>|list{'x', 'x'}`: Psalm now
  keeps what the condition wrote, and `LoopConditions::leave()` adds the two
  sides to it. Right, but wider: leave out the type Psalm kept where the
  call always ran last and no `break`, `goto` or throw leaves the loop.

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
- **A sample without a most has no time bound**: under a most, a draw and a
  refusal are bounded since #528 (the refusals that took 20 to 65 s take
  under 1.5 s). Without one, a fuzzed pattern of nested possessive repeats,
  recursion and a conditional still takes 18.7 s at one seed, as before.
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
