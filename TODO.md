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
- **A rewrite loses a match under the JIT of PCRE2 10.35 to 10.42**, whose
  code misses one where alternatives of two lengths, one of which may be
  empty, stand before a repeat of one character: `/(?:19|1)(?:\d)+99/` finds
  `1999`, and `/(?:19|1)\d+99/`, which the optimizer writes, finds nothing
  there; so for `/(b(?:x){0}|)b*b/` on `b` and `/(b|)b*b/`. The hint of
  `regex.lint.quantifier.emptyRepeat` does it too: `/(?:b|^)(?:x*)+b/` finds
  `b`, and `/(?:b|^)x*b/` does not. The interpreter and the releases from
  10.44 on find each.
- **Three lint rules advise an edit that loses a match beside `\R`**:
  `regex.lint.quantifier.zero` on `/^.+(?:a){0}\R$/`, `regex.lint.group.redundant`
  on `/^(?:.)+\R$/` and `regex.lint.group.empty` on `/^.+?(?:)\R$/`. Each finds
  `"a\r"`, and nothing once edited: PCRE2 makes `.+` possessive before `\R`.
  The rules do not ask `NewlineSequencePossession`, as the optimizer does.
- **The transpiler's oracle excuses a character by its release alone**, for any
  property: key the table by the property as well. A test tool, no user sees
  it.
- **A short bounded repeat is called exponential where it costs a small
  power**: `/^(?:a+,?){1,3}$/` takes n² steps on n `a` and `!`, 10,002 for 100
  and 40,002 for 200, and the report says "Exponential backtracking
  (proven)", for a repeat whose copies can read one input in two ways is
  analysed as unbounded. The page says so; the verdict should give the degree.
- **A wide class takes seconds under `iu`**: `/^(?:[…]?[…]?[…]?)+x/iu`, each
  class 50 letters three code points apart from U+0100 on, 320 bytes in all,
  is analysed in 4 s, and in 11 s with 200 letters a class; without `i`, in
  0.2 s. The time goes to the other cases of each member, which
  `ClassSetProvider` asks of the engine over every character.
- **The optimizer writes some patterns longer**: `/[^ -~]/` becomes
  ``/[^ -\/0-9:-@A-Z[-`a-z{-~]/``, 19 characters more, for it cuts a range at
  the letters and the digits, and `/\[Page]a{1}/` gets an escape `]` did not
  need. A rewrite should never be longer than the pattern.
- **The optimizer leaves simple shortenings out**: a class of one member,
  `[\s]`; a member another one covers, `[\s\t\n]`; `A-Z` beside `a-z` under
  `i`; an `i` nothing reads, `/\W/i`; a group that says nothing, `/(?:(a))/`;
  an escape no one needs, `/\%/`. Each proven as the others are, and behind
  one option, on by default.
- **`optimize()` runs out of 512 MB on 2 KB under `u`**: 1,024 `\w` side by
  side. 512 of them take 381 MB, and without `u` 1,024 take 14 MB.
- **`optimize()` takes seconds on alternatives nested deep**: `(?:b|a` opened
  224 times and closed as often, 1.5 KB, takes over twenty times the 112
  levels before it.
- **`redos()` runs out of 512 MB on a few hundred bytes**: lazy loops nested
  112 deep, `(?:a(?:a…)*?)*?`, 786 bytes, where 56 levels take 82 MB; and 130
  `a*` side by side, 262 bytes, where 65 take 130 MB and 33 take 20 MB.
- **The measure of the compiled length is quadratic in the groups of one
  name**: under `(?J)`, 4,096 groups named `n` and 4,096 `\k<n>`, 48 KB, take
  twenty times the time of 4,090 of each in `validate()`, seconds in all. Past
  that size the length is measured exactly, and
  `CompiledLength::referenceLength()` reads every group of the name for each
  reference. `optimize()`, `redos()`, `literals()`, `info()`, `highlight()`
  and the transpilers pay it too.
- **`compatibility()` parses the pattern once per target, 190 times**: 2 KB
  of digits take 1.5 s where one parse takes 8 ms, with the checker's own
  cache as with the caller's.
- **The playground's Step through tab shows every step and adds none up**:
  a summary under the debugger, with the steps of each piece of the pattern,
  the text tinted by where the cursor stood, and the ReDoS verdict quoted
  beside the counts. Written on the branch `step-through-summary`, to open
  as a pull request.
- **The playground's Compare tab says whether two patterns agree, and not
  what each costs**: several patterns on one text, each with the steps PCRE2
  takes. Counted as the Step through tab counts them, never timed: the
  browser's engine runs without the JIT, and a time there says nothing of a
  server's.
- **The playground prints a suggested rewrite and cannot try it**: the
  optimizer's rewrite is shown as a diff to copy by hand. A button puts it in
  the pattern field and steps through it, beside the trace of the pattern as
  written.
- **The playground draws no automaton**: `regex graph` prints the one a
  pattern compiles to, in Dot or Mermaid, and no tab shows it.
- **The playground's Format tab lays a pattern out and explains nothing**:
  an annotated form under `x`, a comment beside each piece saying what it
  matches.
- **The playground's ReDoS tab names a quadratic search and gives no text
  that costs it**: for `/\s+$/` the analysis holds a witness of the
  unanchored search (`search_cost`: a prefix, a run, a breaker), and the
  tab offers to try the witness of one attempt alone. The words "quadratic
  search" and "search not read" come with the branch `step-through-summary`.
- **The playground's ReDoS tab stays green for a quadratic search**: for
  `/\s+$/` its badge and its verdict box wear the level of one attempt
  (`safe`), where `regex analyze` prints `SAFE (score 0) for one attempt,
  MEDIUM for the search`. To decide: the level the tab wears when the search
  costs more than its attempts. The summary under the step debugger quotes
  the same word in bold, and follows whatever is decided.
- **The Step through tab's summary is out of sight on a short screen**: it
  stands under the debugger, and on a window about 720 px tall or less
  nothing of it shows before the panel is scrolled; where scrollbars are
  overlays nothing announces it. To decide: a control in the debugger's bar
  that goes to the summary. Comes with the branch `step-through-summary`.
- **A tap on a piece of the summary shows nothing on a narrow screen**: the
  button lights its bytes in the pattern field, which stands far above the
  table on a phone, and the page does not move. The button still names the
  piece and its offset. To decide: a line of the pattern beside the table,
  or bringing the field into view on a tap.
- **The step debugger's self-check words a cut group with a replacement
  character**: when the trace module and PHP disagree on a group that ends
  inside a character, the sentence "the trace holds …, PHP wrote …" decodes
  both, where the captures and the pieces beside it write the bytes
  (`\xC3`).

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
