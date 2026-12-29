CHANGELOG
=========

2.0
---

 * `DelimitedPattern` implements `\Stringable` on PHP 7.4 too, as on PHP 8:
   the PHP 8.0 polyfill the package requires declares the interface there.
 * On PHP 7.4, the analyses sort as PHP 8 does, keeping the order of the
   items they rank alike: `CaptureShape::matchShape()` lists the types of a
   group named `MARK` beside sixteen mark verbs in the original's order.
 * On PHP 7.4, a class that holds an escape PHP 8 refuses is read as PHP 8
   reads it: `Analysis\RequiredLiteralAnalyzer` found a `7` in `/[\777]/`
   for a target of PHP 8, which does not compile it.
 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * `PatternPrinter::shortened()` prints a pattern in its author's spelling
   without the backslashes and the escapes a character needs none of, where
   that is shorter: what the optimizer writes. `open()` stands a printer at
   the start of a pattern and `part()` prints one node of it, or one written
   in its place, under its delimiter and its modifiers.
 * `PatternPrinter::asWritten()` gives a backslash to a closing bracket, a
   hyphen or a caret that a rewritten class no longer holds where it could be
   written bare: with their members swapped, `[]a]` was printed `[a]]` and
   `[a^]` was printed `[^a]`, two other patterns, and are now `[a\]]` and
   `[\^a]`.
 * `PatternPrinter` keeps the backslash of the first of two dots, colons or
   equal signs a class begins and ends with: `[\.a\.]` was printed `[.a.]`,
   which PCRE2 refuses as a POSIX element.
 * `Analysis\RequiredLiteralAnalyzer` takes an optional `PcreTarget`, the
   running PHP's PCRE2 unless one is given: on PCRE2 10.44,
   `/[^\P{Lu}B-Zb-z\x80-\x{10FFFF}]/iu` was said to require `A` for 10.45
   too, where it takes `a`. It requires nothing past a `(*ACCEPT)`, which may
   end the match there: `/foo(?:x(*ACCEPT)|y)bar/` was said to require `bar`,
   and matches `foox`.
 * `Analysis\RequiredLiteralAnalyzer` looks for each string in the longer
   ones together, where it compared every two: 8,000 strings took five
   seconds.
 * `Analysis\PatternInfoAnalyzer` tells `alwaysMatches` from the classes of
   the target it is given: on PCRE2 10.50, `/^[\p{Lu}\P{L&}]*$/iu` was said to
   match any subject for 10.44 too, where it does not match `a`. The least
   length of a repeat a `(*ACCEPT)` may end is the one of its first round:
   `/(?:a(*ACCEPT)b){2}/` matches `a`, and was said to match two characters
   or more. `PatternInfoAnalyzer::ANALYSIS_VERSION` is `5`.
 * `Engine\PcreEngine::compile()` compiles the pattern and matches nothing:
   it matched the empty string, which took seconds for
   `/(?:|(?=)){13}(*SKIP:n)(*F)/`, and twice as long or more for each choice
   added, and left the error of that match in `preg_last_error()`. Its error
   leaves out the link to the manual PHP writes where `docref_root` is set,
   and counts its offset in the pattern as written there too.
 * The analyses read one character under `r` or the ASCII options as the
   target does when the running PCRE2 is older than 10.43, which refuses
   them: `Analysis\RequiredLiteralAnalyzer` finds `-` in `#$(?i)-#ur` for a
   PCRE2 10.44 target on PHP 8.1 as on PHP 8.4, and the long s alone in
   `/(?i)\x{17F}/ur`. A class of characters and ranges under `r` is read
   from its members, on every engine: `/(?i)[\x{17F}]=/ur` requires `ſ=`
   and `[^k]` takes the Kelvin sign. Under `(*TURKISH_CASING)` such a class
   holds `i` and `I` together and the capital dotted I and the small
   dotless i alone, as PCRE2 reads them, where it was left unread:
   `/(*TURKISH_CASING)(?r)(?![i])I/iu`, which matches nothing, is reported
   by `regex.lint.lookaround.impossible`. Any other class under `r` that
   holds `k`, `s`, the long s, the Kelvin sign or, under the verb, an `i` of
   either alphabet, or that negates anything, is left unread.
 * `Analysis\LiteralExtractor` reads the options that change what `i` takes
   wherever they open the pattern: under `(*UTF8)`, as under `(*UTF)`, `s`
   also takes the long s and `k` the Kelvin sign, and under
   `(*TURKISH_CASING)` `i` takes the capital dotted I and `I` the small
   dotless i. `/(*UTF8)^stats/i`, which finds `ſtats`, listed the ASCII
   letter cases alone as what every match starts with; it now says
   nothing of that start. An option with no body, `(?-i:)`, changes nothing
   of what follows it, as in PCRE2: `/(?i)^a(?-i:)b/`, which finds `aB`,
   listed `ab` and `Ab` alone. Nor does one set in a script run, past its
   end: `/(?i)^(*sr:(?-i)a)b/` finds `aB` too, and listed `ab` alone.
 * `CalloutNode` keeps the delimiter its string opens with in `delimiter`
   (`` ` ' " ^ % # $ { ``, null for a number or `(?C)`), and
   `Callout::spell()` writes a callout back with it: `PatternPrinter` prints
   `(?C{a}}b})` for a node built without source, unless the delimiter is
   the pattern's, and `(?C"a}b")` once normalized. The JSON dump and
   `ast.schema.json` carry the delimiter.
 * The set of a class is the one the target's release matches where a
   release changed its meaning, whatever release runs: under `i`,
   `\p{Lu}`, `\p{Ll}` and `\p{Lt}` match as written before PCRE2 10.45
   and every cased letter from it; under UCP, `\w`, `[[:word:]]` and
   `\p{Xwd}` take the non-spacing marks and the connector punctuation
   (`\u{301}`, `\u{203F}`) from 10.43 only, and so does `[[:xdigit:]]`
   with the fullwidth hex digits, the new `PcreFeature::UcpHexDigitTakesFullwidthForms`.
   `/^(?:\w|\x{301})+$/u` is safe on PCRE2 10.42, and so is
   `/^(?:\p{Lu}|(?-i:a))+$/iu` on 10.44, whichever release judges them;
   for a PCRE2 10.50 target on 10.44, `/(?i)(?=\p{Lt})A/u`, which finds
   `A`, no longer reads as a pattern that matches nothing. A class such a
   target reads otherwise than the running engine, and that is not read
   from its members, is left unread: `[\p{Lu}x]` under `i` without `u`.
 * The runtime's locale is `C.UTF-8` where a program named that locale to
   `setlocale()` and the C library's tables for it, which PHP then compiles
   with, read bytes past ASCII (macOS): a target of `C` reads PCRE2's own
   tables there, where `\w` and `[[:alpha:]]` held the Latin-1 letters.
 * A cached tree is stored after a checksum, in a directory and in a PSR
   pool: one that went wrong since it was written, a property missing, a
   node swapped or a letter changed, is a miss and the pattern is read
   again, where it came back as a tree every call then failed on with an
   `Error` or a `TypeError`. Trees stored before are read as misses once.
 * `FilesystemCache` under a directory holding a NUL byte is a cache it
   cannot write to, a miss and a write that does not happen, where the
   parse failed with a `ValueError`; on PHP 8.6 too, where `is_dir()` and
   `is_file()` throw on it as well.
 * The `cache` option refuses a path holding a NUL byte with
   `InvalidRegexOptionException`, where it is read.
 * The class-set store reads a file without its final newline, cut short,
   as nothing, where one cut where a range ends gave a smaller set.
 * A class is read in a time that follows its size, under `i` too, and
   behind a start option such as `(*UCP)` or `(*NO_JIT)`: the other cases of
   its characters past ASCII are asked of the engine once for the class,
   over the seventeen to nineteen thousand characters that may have one,
   where each letter was asked over the whole of Unicode. Under `iu`, 200
   letters are read in 25 ms where they took 1.7 s, and without `i`, 8,000
   are in 0.05 s where they took 1.9 s. Without `i`, a character is no
   longer asked at all, nor is a class of characters under an option of `a`,
   except one whose text holds a `[` or a type, such as `[\[é]`. A
   directory given to keep the class scans holds one file for the caseless
   letters, where it held one for each.
 * A class under `ir` that a caret negates behind the end of a quote, or
   behind a space under `xx`, is read as negated: `[\E^k]` and `(?xx)[ ^k]`
   held every character, where the engine leaves `k` and `K` out. One that
   holds a type away from `k` and `s` is known beside them: `[\dk]`. Under
   `ir` without `u`, behind `(*UCP)`, `k` and `s` have the capitals the
   running PCRE2 gives them: those of the locale's tables for one of them
   alone, and for a class of several, such as `[ks]`, those of Unicode on
   10.44 and of the tables on 10.46 and 10.50.
 * Under `u` the classes PCRE2 reads by the tables of the locale are read for
   the locale of the target: `[:ascii:]`, and `\w`, `\s` and the POSIX
   classes that an option of `a` keeps to ASCII, but for the digits. Under
   `fr_FR.ISO8859-1`, `[[:ascii:]]` and `(?aW)\w` hold `é`. So is a letter
   under `i` written `\x69` or in an extended class, and a class of the two
   characters the tables pair. What a locale decides is not kept in the
   directory given for the class scans.
 * Behind `(*NO_JIT)` a caseless class is read as the interpreter of the
   target reads it, where the running one answered for it: for PCRE2 10.42
   `/(*NO_JIT)[\p{Lu}]/iu` does not match `a`. The interpreter of 10.46 and
   10.50 takes every character below U+0100 for some classes that write
   none, as `[\x{100}\x{3F4}-\x{520}]`: such a class is not known when the
   running PCRE2 is 10.44 or older, and an extended class is read as the JIT
   reads it. `LanguageSolver` refuses a pattern that holds such a class of
   characters alone: where a match may open with it, PCRE2 may refuse what
   the interpreter would take.
 * `PatternPrinter` writes a hyphen first or last in a class without a
   backslash, where it is a member as written: `normalized()` prints both
   `/[a-z-]/` and `/[a-z\-]/` as `/[a-z-]/`, and `asWritten()` writes a
   hyphen the source does not hold, one an optimizer built, bare. A
   hyphen between two members, a range end or the delimiter keeps its
   backslash.
 * `Validation\PatternCompatibility::validSince($phpVersion)` gives the PCRE2
   release a pattern needs on a PHP version, a `PHP_VERSION_ID` or a
   version as the `php_version` option reads it: the oldest verdict of that
   PHP from which every later release accepts the pattern, `null` when the
   newest refuses it. `/(*pla:a)b/` needs 10.33 and `/\p{ ^L }/u` 10.45 on
   PHP 8.4, `/\p{ ^L }/u` 10.32 on PHP 7.4, and `\K` in a lookaround gets
   `null` on PHP 8.5, which refuses it whatever its PCRE2. So does `/\x/`
   on PHP 8.4, which 10.44 accepts and 10.45 refuses.
 * The nesting limit is named for what it counts: `max_nesting_depth`,
   `ParserOptions::$maxNestingDepth` and `DEFAULT_MAX_NESTING_DEPTH`, and
   `NestingLimitException`, whose message reads `Nesting limit of 512
   exceeded.`; "recursion" names `(?R)` and `pcre.recursion_limit`.
 * `RemovableCacheInterface` is `ClearableCacheInterface`: it empties a cache
   and counts its hits and misses, and removes nothing one by one.
 * `PcreTarget::toArray()` writes a target as the JSON documents name it,
   `['php' => '8.4', 'pcre' => '10.44', 'locale' => 'C']`: the PHP version
   as major.minor, with its patch when that is not 0, the PCRE2 release and
   the locale. The shape is the alias `TargetArray`. `PcreTarget` implements
   `JsonSerializable`, so `json_encode()` of a target writes that array,
   where it dumped the public properties (`pcreVersion`, `locale`,
   `phpVersionId`).
 * `Exception\LexerException` extends `Exception\ParserException`: one
   `catch (ParserException)` holds every pattern `parse()` refuses as
   malformed, whichever stage of the parser met the fault.
 * `Exception\RegexException` names where the fault is as
   `Validation\ValidationResult` does: `$offset` and `$caretSnippet`.
 * `Validation\ValidationErrorCategory::PcreRuntime` is `pcre_runtime`, in
   snake_case as every other value the JSON documents carry (1.x
   `pcre-runtime`).
 * `ErrorCode` writes a segment of several words in camelCase, as the lint
   identifiers do: `regex.backref.invalidSyntax`, `regex.controlChar.invalid`
   (1.x `regex.backref.invalid_syntax`, `regex.control_char.invalid`).
 * `ErrorCode` names what the sample generator refuses, each with its own
   code: `GenerateInvalidLength` (`regex.generate.invalidLength`) for a
   length that cannot be, `GenerateInvalidCount`
   (`regex.generate.invalidCount`) for a negative count, `GenerateNoNearMiss`
   (`regex.generate.noNearMiss`) for a pattern no near miss was found of, and
   `GenerateTooFew` (`regex.generate.tooFew`) for fewer different samples, or
   near misses, than asked for. `GenerateNoMatch` stays the code of a
   pattern no sample was found of.
 * `ParserOptions` holds no ReDoS list: `ParserOptions::fromArray()` and
   `RegexParser::create()`, which dropped `redos_ignored_patterns`, refuse
   it and name `RedosAnalyzer`'s `$ignoredPatterns`. Every argument of
   `new ParserOptions()` has its default, a new `ArrayCache` for the cache.
 * `PatternFormatter::compact()` keeps a group of comments inside an atomic
   group or a possessive repeat as `(?:)`: PCRE2 makes a character repeated
   before such a group possessive as if the group could not be skipped, and
   the empty group it enters stops it. `/a+(?>(?:#c\n)|b)a/x` compacted to
   `/a+(?>|b)a/`, which finds nothing in `aa`; it is now
   `/a+(?>(?:)|b)a/`. So is one after a lazy repeat, up to the next
   character: `/\v+?(?:#c\n)\S/x` finds `\x85\x85`, where `/\v+?\S/`, which
   it compacted to, finds nothing.
 * `Exception\FormattingException` is a `RuntimeException`, not a
   `RegexException`: the formatter refusing its own output is a bug of the
   library, never a verdict on the pattern. It carries `$errorCode`, always
   `regex.formatting.unsafe`, and holds the pattern to report in `$pattern`.
 * `Validation\ValidationResult::isLimit()` tells a limit of the library,
   which says nothing of the pattern, from a verdict; `isPatternRefused()`
   is true for a pattern refused only, false for a valid one and at a limit.
 * `Exception\InvalidRegexOptionException::$option` names the option a
   `ParserOptions` or a `PcreTarget` refused, by its key (`"php_version"`,
   `"pcre_version"`, `"locale"`, `"max_pattern_length"`, ...); null when
   the fault is no single option's, as an unknown key.
 * `Analysis\CaptureShapeAnalyzer` without a target reads the pattern for
   the running engine, as the parser does; `forEveryRelease()` reads it
   for every PCRE2 release at once, both arms of a `(?(VERSION>=...)`
   condition kept.
 * `Printer\FormatResult` is a result object, built by the formatter
   alone, and says whether the pattern changed through `isChanged()`, as
   `OptimizationResult` does, where `$changed` held it.
   `Validation\PatternCompatibility::$verdicts` holds the verdicts, as
   `verdicts()` gives them.
 * `Analysis\LengthRangeCalculator` takes the Unicode mode alone; the
   calculator that follows calls into the groups they run is internal, as
   is `PcreTarget::cacheKey()`.
 * The `PcreFeature` cases that say only where or how PCRE2 reports an
   error, for a pattern refused either way (`ErrorOffsetPastTheFault`,
   `TooLargeAtPatternStart`, ...), are internal: a minor release may merge
   or remove one.
 * PCRE2 10.50 is a release a target may name, and two of its changes are
   cases of `PcreFeature`: `RefusedPropertiesOfOneKindShareACharacter`
   (`/\P{L}+\P{N}/u` finds `!!`, where up to 10.49 the repeat was made
   possessive and found nothing) and `ReturnedGroupsCountedWhereSet` (the
   interpreter counts a group a call returns only where it is set:
   `/(*NO_JIT)(?&r(2))(x)?(?(DEFINE)(?<r>(a)))/` writes `['a']` on `a`,
   where 10.47 to 10.49 write `[0 => 'a', 1 => '', 'r' => '', 2 => '']`).
   Judged for 10.50, the capture shape of such a call holds no
   `writtenUnset` group. `CaptureShapeAnalyzer::ANALYSIS_VERSION` is `'24'`.
 * `PcreFeature::RepeatEndingAPatternThatCallsItselfKeptAsWritten` (10.50):
   a repeat at the end of a pattern that calls itself whole is left as
   written, and `/x(?R)a|a*/` finds `xaa` in `xaa`, where up to 10.49 it
   found the empty string.
 * `PcreFeature::JitSizesAPossessiveReferenceRange` (10.50): the JIT keeps
   room for the count of a back reference repeated possessively with a
   count range, as `\1{2,}+`, where 10.48 and 10.49 may leave it out and
   write past their memory (advisory GHSA-q9x7-hgmq-fm6m).
 * `PcreFeature::JitTriesARepeatFromAnEarlierPlace` (10.43): the JIT tries a
   repeat of one character again where a later try starts it earlier than the
   last one did, `/(?:19|1)\d+99/` finding `1999`, where the JIT of 10.35 to
   10.42 finds nothing.
 * `PcreFeature::JitTriesARepeatPastAShortRun` (10.41): the JIT tries a repeat
   such as `\w+` again after a run of one character that the character written
   after it does not follow, `/-?\w+a/` finding `ba` in `b ba`, where the JIT
   of 10.35 to 10.40 finds nothing.
 * `PcreFeature::JitTriesARepeatAVerbGaveUp` (10.50): the JIT tries a repeat of
   one character again after `(*PRUNE)`, `(*SKIP)` or `(*THEN)` gave up a run
   of it, `/\w*a(*PRUNE)a|./` finding nothing in `a1a`, where the JIT of an
   earlier release finds `1`.
 * `PcreFeature::JitGoesBackIntoACountedCapture` (10.50): the JIT goes back into
   the first copies of a capture counted possessively from two or more, without
   an upper bound, to take another alternative there, `/(aa|a){2,}+/` finding `aa` in `aa`, where the
   JIT of an earlier release finds nothing. A capture that holds another, `\K`,
   a mark, or a call that returns a group or runs one of the two is left out: `/(aa|(a)){2,}+/` and `/(aa|a\K){2,}+/` find nothing
   in `aa` with that of 10.50 either.
 * `PcreFeature::JitKeepsACountPastItsAlternative` (10.45): where the JIT
   looks for the first characters of a match, the count of an item it cannot
   read stays for the alternative it reads next, or for what follows an item
   the match may skip, `/(?:ab|b)\w{2}/u` finding nothing in `baa`, where the
   JIT of an earlier release finds it; 10.50 corrects it.
 * `PcreFeature::JitForgetsTheCountOfASkippedClass` (10.48): where the JIT
   looks for the first characters of a match, the count of a class the match
   may skip is not kept for what it reads next, `/abcd[ef]{0,2}|wxyz/` finding
   `wxyz`, where the JIT of 10.45 to 10.47 finds nothing.
 * `PcreFeature::AtomicGroupLeftOnceABranchMatched` (10.44): the JIT leaves
   an atomic group once a branch of it matched, whatever character is
   repeated without an upper bound in it: `/(?>b*+..+|)b/` finds nothing in
   `bbaa`, where the JIT of 10.35 to 10.42 went on through the empty branch
   and found `b`, and `/(?>a+?)b/` finds `ab` in `aab`, where it found
   nothing.
 * `PcreFeature::LookbehindBranchReadAfterOneOfOneLength` (10.46): without
   the JIT, a lookbehind branch of more than one length after a first one of
   one length is read as the JIT reads it, and `/(?<=x|b{1,2})b/` finds the
   second `b` of `bb`, where 10.43 and 10.44 found nothing.
 * `PcreFeature::AssertedFirstCharacterCheckedAgainstRequired` (10.45): the
   character a lookahead opening the pattern asserts is not looked for
   first where the pattern requires a character of the same value, and
   `/(?=a)b?a/` finds `a` in `a`, where 10.32 to 10.44 found nothing.
 * `PcreFeature::StudyPassesOverLookaheadBeforeCharacter` (10.43): the
   start-up study passes over a lookahead that stands before an item that
   always reads a character. `/a?(?=a)[Aa]/` finds `a` in `a`, where up to
   10.42 it found nothing, and `/(?=(?=\w)a)b?[Aa]/` no longer does.
 * `PcreFeature::AssertedFirstByteSharedByBothCases` (10.34): a lookahead
   opening the pattern on a letter past ASCII read in either case has its
   first byte looked for only where the two cases share it, and
   `/(?=ÿ)./iu` finds `Ÿ`, where up to 10.33 it found nothing.
 * `PcreFeature::JitGoesOnThroughABranchNotTried` (10.35): the JIT may take a
   branch an atomic group never tried where the group repeats a character
   without an upper bound, up to 10.43: `/(?>b+|b)b/` finds `bb` in `bbb`,
   where 10.34 and 10.44 find nothing.
 * `PcreFeature::JitReadsPrintingClassesBesideAnother` (10.43): under UCP the
   JIT reads `[:print:]` and `[:graph:]` beside another class as the
   interpreter does, and `/[[:print:]\s]/u` matches a newline, where up to
   10.42 it matched none.
 * `PcreFeature::CasePastOneByteLeftOutOfTheTables` (10.43): the tables of a
   locale leave out a case past one byte, where they held the low byte of it.
 * `PcreFeature::NegatedAsciiClassHeldBesideAMember` (10.45): under UTF a
   negated type or POSIX class kept to ASCII holds what it does alone beside
   another member, and `/(?aS)[\Sk]/iu` matches `Ā`, which 10.44 left out.
 * `PcreFeature::WideClassMayTakeEveryByte` (10.45): the interpreter takes
   every character below U+0100, or none, for a class that writes no such
   character and whose characters, other cases included, stand in six places
   or more, the first of them opening at U+0100 and holding U+0101:
   `/(*NO_JIT)x[\x{100}\x{3F4}-\x{520}]/iu` matches `xb`. It is read right
   beside `\h`, `\v` or `\p{Any}`; where a match may open with the class,
   what PCRE2 looks for first may hide it.
 * The characters a run of items that may match nothing opens with are read in
   a time in line with its length: `/a?c?e?…/u` of 20,000 optional characters took 49 s.
 * `PcreFeature::RepeatedCasePairSoughtInEitherCase` (10.40): a class of the
   two cases of a letter repeated twice or more has the letter looked for
   in either, and `/[Aa]{2}/` finds `aa`, where from 10.34 to 10.39 it
   found nothing in it.
 * `PcreFeature::JitReadsAllButALetterOfThreeCases` (10.40): `/[^s]b/iu` finds
   `一b`, where the JIT up to 10.39 took no character of three or four bytes
   for `[^s]`, nor for all but any one letter of three cases.
 * `PcreFeature::JitReadsANonAtomicLookbehindEnteredAgain` (10.48): the JIT
   enters a non-atomic lookbehind again with another length as the
   interpreter does, and `/^a(?<*a?)$/` refuses `aa`, where the JIT of 10.44
   matched it.
 * `PcreFeature::UnicodeSixteenTables` (10.45): the Unicode tables are those
   of Unicode 16, and `/\x{A7CB}/iu` finds `ɤ`, which 10.44 does not.
 * `PcreFeature::AnyAddsNothingBesideAProperty` (10.45): without UTF,
   `[\p{L}\p{Any}]` does not match `1`, as it did up to 10.44.
 * `PcreFeature::JitMovesAnyCharacterRunInOneStep` (10.34): the JIT moves a
   possessive or atomic repeat of the dot under s or of `\p{Any}` with no
   upper bound to the end of the subject in one step (a bounded one stops at
   its bound), as the interpreter does: the search of
   `/a.*+x/s` on 2,000 then 8,000 `a` and an `x` takes 0.68 then 10.7 ms
   with the JIT of 10.33, 0.02 then 0.08 ms with that of 10.34.
 * `PcreFeature::JitCompilesNonAtomicAssertions` (10.35) and
   `PcreFeature::JitCompilesCutVerbsInNonAtomicAssertions` (10.45): the JIT
   of 10.34 compiles no non-atomic assertion, and that of 10.35 to 10.44
   none that holds `(*COMMIT)`, `(*PRUNE)`, `(*SKIP)` or a named
   `(*THEN:NAME)`. It reports a failed allocation, and PHP warns
   `Allocation of JIT memory failed` and turns its JIT off for every
   pattern it compiles after that one.
 * `Analysis\GroupNumbering::getWrittenGroupCount()` counts the capturing
   groups as written, not PCRE2's capture count: `/(?|(a)|(b))/` writes two,
   PCRE2 counts one, `$maxGroupNumber`.
 * `Engine\PcreEngine::match()` takes its flags and its offset in
   `preg_match()`'s order, then the limits: `match($regex, $subject, $flags,
   $offset, $limits)`. `Engine\PcreMatch::$pcreError` holds the
   `preg_last_error()` code. `matchAll()` is internal.
 * `Analysis\InertCommitments::of()`, internal, names the possessive
   quantifiers and the atomic groups of a pattern searched that commit to
   nothing: nothing that may follow one can take back a character it
   matched. The transpiler's JavaScript printer, its one reader, prints
   those plain. It names none in a pattern that calls a group, none in a
   script run or in a lookaround the match may backtrack into, no run of
   runs, and, where a conditional tests a group, none that holds a capture.
 * Without UTF mode the tree holds a multibyte character of a class as its
   bytes, wherever it stands, as PCRE2 reads it: `/[à-é]/` is `\xC3`, the
   range `\xA0` to `\xC3`, then `\xA9`, where it was one range from `à` to
   `é`, which the explanation, the lint rules and the sample generator read
   as code points. `/^[é]$/` now has a sample, and a reversed range names
   the bytes PCRE2 reads: `/[é-a]/` is "Invalid range "\xA9-a"", where it
   was "é-a". The pattern prints back as written.
 * A quantifier written after `[[:<:]]` or `[[:>:]]` repeats the lookaround
   of the `\b(?=\w)` or `\b(?<=\w)` PCRE2 reads there and the boundary
   stays, where it repeated the whole edge: `/[[:<:]]*a/` was read as
   `/(?:\b(?=\w))*a/`, which finds the `a` of `ba` where PCRE2 finds none,
   and `/(?<=[[:<:]]*)a/`, which PCRE2 compiles, was refused as an unbounded
   lookbehind. The repeat starts where the edge does, so what is shown for
   a finding on it is the edge and its quantifier, `[[:<:]]*`. The lint
   finding on `[[:<:]]*` or `[[:<:]]+` moved from
   `regex.lint.quantifier.emptyRepeat` to `regex.lint.quantifier.assertion`,
   which reports a counted or optional edge too: a baseline keyed on the
   old identifier no longer matches it. `/[[:<:]]*/` no longer
   `alwaysMatches`, as it finds nothing in an empty subject, and
   `PatternInfoAnalyzer::ANALYSIS_VERSION` rose to `4`.
 * An edge is as large as PCRE2 compiles it, its `\b` and its lookaround
   with no brackets around them: a run of more than 4,680 `[[:<:]]` was
   refused as too large where PCRE2 compiles 8,191, and a count on an edge
   before the last one PCRE2 compiles.
 * Under `(?aW)`, or `(?a)`, with `u` or `(*UCP)`, the look of `[[:<:]]` and
   `[[:>:]]` is at a word character of Unicode, as PCRE2 reads it: the
   option keeps their `\b` to ASCII, and not the `\p{Xwd}` PCRE2 writes for
   the look. `/(?aW)a[[:<:]]é/u` matches `aé`, where the library read
   nothing there, and the edge spelled out from the tree looks at
   `\p{Xwd}`. Under Unicode properties `\d`, `\s` and `\w` are as large as
   PCRE2 compiles them, the ASCII option of each read where it is set,
   turned off or ended with its group: `/(?aW)[[:<:]]{7281}a/u` and
   `/(?aD)\b(?=\w){7281}a/u` are too large, where any inline `a` made them
   valid up to 9,360.
 * No printer writes `[[:<:]]`, `[[:>:]]` or the start of a POSIX class for
   a class that is none: `/[[:<:\E]]*a/`, a class of three characters then
   a `]`, was printed `/[[:<:]]*a/`, the start of a word, and `compact()`
   refused it. What kept the class one stays before its `]`, as written or
   as `\E`. Under a delimiter that is `?`, `=` or `)`, `normalized()` and
   `pretty()` keep an edge as it was written, where the `(?:\b(?=\w))`
   they spell it as ended the pattern. A tree that repeats the whole edge
   is printed from its nodes, `(?:\b(?=\w))*`: as `[[:<:]]*` it repeated
   the lookaround alone.
 * What follows an operand of an extended class, where an operator, a `)`
   or the `]` is due, is refused as PCRE2 names it: a character that starts
   no operand is `regex.extendedClass.unexpectedCharacter`, `/(?[\d a])/`
   at offset 7, where it was `regex.extendedClass.missingOperator`, which
   a class, an escape, a `(` or a `!` there stays.
 * A nested class an extended class leaves open is read as written to the
   end of the pattern, with no `]` added, and a fault there comes before the
   missing `]`: `/(?[[\c/` is `regex.controlChar.invalid` at offset 6 and
   `/(?[[\p{Lu}|-[:alpha:]/` is `regex.range.invalidBounds` at 21, where
   both were `regex.charclass.unclosed`. A range to an unknown POSIX class is
   refused as the range, before PCRE2 reads the name: `/(?[[a-[:foo:]])/` is
   `regex.range.invalidBounds` at 13, where it was `regex.posix.invalid`.
   Past the depth limit such a class is refused on its `[`, before what it
   holds, as one that closes is: `(?[`, 14 `(`, then `[\p{L]` or `[a` is
   `regex.extendedClass.nestedTooDeep` at offset 17, where they were
   `regex.unicode.propertyMalformed` at 23 and `regex.charclass.unclosed`
   at 19.
 * The braced name of a `\p{` or `\P{` in an extended class is read as PCRE2
   reads it, past the `]` of a nested class, a `\Q` or a `-`, up to its `}`
   or to where PCRE2 gives up on it: `/(?[[\p{-\Q\cé]])/` is
   `regex.unicode.propertyMalformed` at offset 13, where it was
   `regex.range.reversed` at 11, `/(?[\p{L é])/` is refused at 9, where it
   was 12, and `/(?[[\p{]}])/` is `regex.unicode.propertyInvalid` at 9,
   where it was `regex.unicode.propertyMalformed` at 11.
 * `regex.unicode.propertyInvalid` quotes the property as the pattern writes
   it, whatever the release judged reads in it, where some of its messages
   quoted it as the tree spells it, `\P` read as a `^`, two carets cancelled
   and the spaces before a `^` dropped: for PCRE2 10.44, `/\P{ ^Lu}/` is
   "Invalid or unsupported Unicode property: \P{ ^Lu}. It needs PCRE2 10.45,
   and the target is PCRE2 10.44.", where it quoted `\p{Lu}`, which every
   release knows, and `/\P{Foo}/` quotes `\P{Foo}`, where it quoted
   `\p{^Foo}`.
 * `PatternPrinter::asWritten()` keeps the spaces a property holds before
   its `^`, which PCRE2 skips from 10.45 and no node keeps: `/\P{ ^Lu}/xu`
   and `/[\P{ ^Lu}]/u` print back as written, where they came back as
   `/\P{^Lu}/xu` and `/[\P{^Lu}]/u`. `normalized()` writes none.
 * The options PCRE2 10.43 added, `r` and `a` with the class letter after
   it, are read with the opener of the level past 250 as `i` is: 250 `(`
   then `(?^a[` is `regex.group.syntax` at offset 255, where it was
   `regex.group.nestedTooDeep` at 254, and an option setting `(?a)` there
   opens no level. The letters are read to their end, however many: 250 `(`
   then `(?`, 160 `i`, `:` and `\x{}` is `regex.group.nestedTooDeep` at
   413, where it was `regex.escape.digitsMissing` at 416, and an option
   setting of that many letters still opens none.
 * A condition on a relative zero, `/(?(+0)a)/`, is `regex.backref.zero`, as
   `(?(0)` and `\g{-0}` are, where it was `regex.backref.relative`. A zero
   that no `)` follows is refused on the number, as PCRE2 refuses it before
   it looks for the `)`: `/(?(0x)a)/` and `/(?(+0 )a)/` are
   `regex.backref.zero`, where they were `regex.conditional.unclosed`.
 * The characters a node may start and end with, which the linter's rules,
   the ReDoS heuristics and the optimizer's possessive rewrite compare, are
   read past a lookaround, in either direction, positive or negative and in
   its alphabetic forms, and past a substring scan: they read nothing.
   `(?!x)a` and `(?<=x)a` start with `a`, where they were read as starting
   with `x`, `a(?=x)` and `a(?<!x)` end with it, and a lookaround alone
   reads nothing. An alternation that may match empty through one branch
   lets the items around it lead too: `(?:|b)a` starts with `a` or `b`,
   where it was read as starting with `b` alone. So does a repeat of an
   item that may match empty, whatever its count: `(?=b){1}b` starts with
   `b`, where it was read as starting with nothing, and `(a?)+b` with `a`
   or `b`, where it was `a` alone. The ReDoS heuristics rate
   `/(x)[^a]+(?:(?=b){1}b)+\1/` medium, where it was safe: PCRE takes 74,
   274 and 1 058 steps on `x` then 8, 16 and 32 `b`. Two branches overlap on
   the characters they take, never on what a lookaround looks at:
   `regex.lint.overlap.charset` no longer reports `/(?:[^$]+|(?<=\\)\$)+/`
   or `/^(?:>(?:(?!!)|!))+$/`, and reports `/^(?:(?!x)a|a)+$/`, which the
   ReDoS heuristics, where it was medium, now rate critical: PCRE takes 94,
   1 534 and 393 214 steps on 4, 8 and 16 `a` then `!`.
 * Those characters follow what the start options set, read once for the
   pattern rather than again at each option setting. `(*CASELESS_RESTRICT)`
   keeps `k` and the Kelvin sign apart from the start, as the `r` modifier
   does, until `(?-r)` or `(?^)` turns it off. `(*TURKISH_CASING)` pairs `i`
   with `İ` and `I` with `ı`, never `i` with `I`, unless `r` holds. `\R`
   takes CR and LF alone under `(*BSR_ANYCRLF)`. The ReDoS heuristics rate
   `/(*CASELESS_RESTRICT)[^\x{212A}]+(?-i:k)+!/iu` and
   `/(*TURKISH_CASING)[^I]+i+!/iu` medium, where they were safe: PCRE takes
   30, 122 and 498 steps on 8, 16 and 32 `i` for the second. They rate
   `/(*BSR_ANYCRLF)\R+\x85+$/` safe, where it was medium. Under `(*UCP)`
   without UTF, `(?aS)` and `(?a)` hold `\s` to ASCII, and `\S` takes the
   next line and the no-break space, `\x85` and `\xA0`, until `(?-aS)` or
   `(?-a)` lets them go: `\S` was read as taking neither.
 * A mark written short accepts an `=` in its name, `/(*:foo=bar)/`, and
   four characters after it, `/(*:x)a=b/`: the check that only the limits
   take a value read it as `(*MARK:`, four characters longer, and refused
   that `=` as `regex.verb.invalid`.
 * `(*TURKISH_CASING)` under the `r` modifier is refused where the opening
   run of settings ends, `regex.verb.conflictingCasings`, as with
   `(*CASELESS_RESTRICT)`: `/(*UTF)(*TURKISH_CASING)a/r` was valid. A pattern
   that also leaves out UTF mode is refused for that first, as PCRE2 does:
   `/(*TURKISH_CASING)(*CASELESS_RESTRICT)a/` is
   `regex.verb.turkishCasingWithoutUtf`.
 * `PatternPrinter`, and with it `PatternFormatter` and the optimizer, keeps
   the `|` of a conditional whose "no" branch is written empty, `(?(c)X|)`:
   it wrote `(?(c)X)`, which PCRE gives, in a lookbehind, the length of `X`
   alone, so `/(?<!(?(?=a)bb|))c/` compacted matched `c`. The formatter's
   check of its own output reads the two apart.
 * A substring scan, `(*scs:(1)...)`, adds no length to the lookbehind that
   holds it, and repeated directly it is measured as a lookahead is, as PCRE2
   does: `/(q)(?<=(*scs:(1)a+))/` was refused as unbounded, and
   `/(q)(?<=b{1,200}(*scs:(1)a{100}))/` as longer than 255.
 * `validate()` reports `/(*UTF)(*TURKISH_CASING)a{2}{3}[a-[:alpha:]]/` at
   the repeat, offset 30, without the warning "Undefined array key 0": the
   class after the error, read up to it to look for an earlier one, holds
   no item yet, which the measure of the compiled length read as a pair of
   letters. A framework that turns warnings into exceptions threw there.
 * A callout opened by a character past ASCII, `(?Cé)`, and `(?+` followed
   by one, `(?+😀)`, are refused past that whole character in UTF mode from
   PCRE2 10.47, as PCRE2 reports them: `/(?Cé)/u` at offset 5 and
   `/a(?+😀)/u` at 8, where the offset fell inside the character, at 4 and 5.
 * A reference to a missing group in a lookbehind comes before the errors of
   the whole pattern only where the measure of that lookbehind meets it:
   one in a lookahead, in a DEFINE group or after an `(*ACCEPT)` there waits
   its turn, as PCRE2 orders them. `/\g{1}(?<=(?=\k{n}))/` is refused on
   `\g{1}`, offset 5, where it was refused on `\k{n}`.
 * A missing group numbered below 10 is reported where the first back
   reference to it is written, as PCRE2 reports it, whichever reference the
   measure of a lookbehind meets first: `/\1(?<=\1)/` is
   `regex.backref.missingGroup` at offset 2, where it was 8, and
   `/(?<=(?=\1)\1)/` at 9, where it was 12.
 * A PHP 7.3 or 7.4 target linked against PCRE2 10.45 or later reads `\x`
   with no hex digit as the letter `x`, as PHP does there: PCRE2 refuses it
   from 10.45, and PHP 7 compiles with `PCRE2_EXTRA_BAD_ESCAPE_IS_LITERAL`.
   `/\x/` matches `x` and `/[\x-a]/` is `regex.range.reversed` at offset 5,
   where both were `regex.escape.digitsMissing`; under the `X` modifier,
   which turns the option off, `/\x/X` stays refused.
 * A reversed range in a class nested in an extended class comes before a
   range further on that no class takes, as PCRE2 reads them:
   `/(?[[^]--[a-\d]])/` is `regex.range.reversed` at offset 8, where it was
   refused for `a-\d` at 13.
 * `validate()` reports parentheses nested past the parser's own limit,
   `max_nesting_depth`, as PCRE2 does when it has refused them before that
   limit: `regex.group.nestedTooDeep` at the level past 250, offset 251 for
   600 `(` in a row, or an error PCRE2 meets before that level, where it gave
   the limit, `regex.nesting.tooDeep`, and no verdict. A limit met before
   that level stays the outcome. An error the parser meets before the level
   past 250 is no longer hidden by it: `)` followed by 300 `(` is
   `regex.group.unmatchedClose` at offset 1, where it was refused at 252.
 * The level of parentheses past 250 is refused where PCRE2 refuses it, past
   its opener whole, wherever the parser stopped reading: 250 `(` then `(?:`
   is `regex.group.nestedTooDeep` at offset 253 and `(?<n>` at 255, where a
   later error made it 252. An opener PCRE2 refuses for itself comes first:
   250 `(` then `(?%` is `regex.group.syntax` at 253 on PCRE2 10.49, and
   `(?<1` `regex.group.nameInvalid`.
 * A possessive count of one, `X{1}+` or `X{1,1}+`, stays possessive where
   the automata read the pattern: it never gives back what `X` matched, as
   PCRE2 runs it. `TrivialMatchClassifier` named `/^(?:a|ab){1}+c\z/` one of
   `ac` and `abc`, where `preg_match()` refuses `abc`; it names none now,
   and the solver refuses it as it refuses `{2}+`.
 * A caret snippet in a JSON, Checkstyle or JUnit report stays under the
   character at fault once the invalid bytes before it are spelled `\xHH`:
   `Line 1: \xFF\xFE(` had its caret under the first `\xFF`.
 * `max_nesting_depth` is 512 by default, where it was 1024: PCRE refuses
   parentheses nested past 250, which the parser reads in 251 levels, and
   some 800 levels end PHP on a C stack of 1 MB.
 * A `\x{...}` past `\xFF` without UTF-8 mode is reported as
   `regex.unicode.outOfRange`, as one past U+10FFFF is: `/\x{100}/` was
   `regex.octal.outOfRange`, which stays for the octal escapes, `/\o{400}/`
   and `/\400/`.
 * `\C` under a leading `(*UTF)` or `(*UTF8)` is refused for every PHP, as
   under the `u` flag (`regex.escape.singleByteInUtf`, at the `\C`): PHP
   8.4.29, 8.5.14 and 8.6.1 refuse it once compiled (GH-25452), and earlier
   releases, which run it, can crash matching it. Any error PCRE meets is
   reported first, as PHP does: `/(*UTF)\C(/` is refused for the group left
   open, at offset 9. In a lookbehind it is refused where the measure meets
   it, through a call too: `/(*UTF)(?<=a+\C)/` is a lookbehind of no bound,
   and `/(*UTF)(\C)(?<=(?1))/` is refused at the lookbehind, offset 10.
 * The build that runs, its PHP patch release included, is asked, once per
   process, two facts its release does not name: whether it carries the
   size-limit fix PCRE2 gives the distributors of 10.39 to 10.47, which
   moves the error a pattern too large is refused with, and whether its
   interpreter keeps what a subroutine call captured in the groups inside
   the called one, as the releases PCRE2 tagged before 10.43 do and the
   copies PHP bundles do not. The capture shape of such a target, a PHP
   linking a system PCRE2 10.42, lets those groups hold a value:
   `''|numeric-string` for group 2 of
   `/(?(DEFINE)(?<pair>(\d)(\d)))((?&pair)(?&pair))/`, where it said `''`.
 * `ClassSetProvider::query()` answers for a class holding the eight
   delimiters its probe was written with, `[/#~%!@;\x01]`: the probe takes
   another one, among the punctuation and the control characters PHP reads
   as delimiters, when the class leaves one of them out. The transpiler
   carries such a class under `/i` into the HTML pattern attribute, where it
   refused it.
 * `CaptureShapeAnalyzer` reads each case of a pattern with the start and
   the end of that case alone: a zero-width branch read first put what
   follows it at the start, and the next case kept that, so
   `/(?:(?=y)|(x))(^|a)/` read `0: 'x'` where `preg_match()` writes `'xa'`
   on `xa`. `CaptureShapeAnalyzer::ANALYSIS_VERSION` is `'21'`.
 * `CaptureShapeAnalyzer` lets a group a call returns, `(?&r(2))`, read
   `''` where no later group is set: the interpreter of PCRE2 10.47 to
   10.49 counts such a group once the call set a later one, set or not, and
   PHP writes it. Without the JIT, `/(?&r(2))(x)?(?(DEFINE)(?<r>(a)))/`
   writes `[0 => 'a', 1 => '', 'r' => '', 2 => '']` on `a`, where the shape
   said `2?: 'a'`; it says `2?: ''|'a'`. `Analysis\CaptureGroupShape::$writtenUnset`
   tells such a group. `CaptureShapeAnalyzer::ANALYSIS_VERSION` is `'22'`.
 * `CaptureShape::scanShape()` and `matchAllShape()` read past a zero-width
   first branch (`^`, `\A`, `\b`) in every case of a split pattern: it wins
   the one match from the start of the subject, never a scan, which resumes
   after an empty match. `/^|(b)/` read `0: list<''>` under
   `PREG_PATTERN_ORDER`, where `preg_match_all('/^|(b)/', 'b', $m)` writes
   `[['', 'b'], ['', 'b']]`, and `/(?:^|ab)(?:(c)|d)?/` left `'ab'` out of
   each row under `PREG_SET_ORDER` and out of what a replace callback
   receives. `matchShape()` holds for a call from the start of the subject;
   the set-order rows are `scanShape()`, which also types `preg_match()` from
   any other offset, a negative one included.
   `CaptureShapeAnalyzer::ANALYSIS_VERSION` is `'23'`.
 * `PatternFormatter` keeps a `#` comment that ends in an escaped space as
   written wherever it lays it out: on a line of its own, after the start
   options and past ten indent levels, `# path\ ` came out as `# path\x20`,
   the spelling meant for a space of the pattern that ends its line. So does
   an inner line of a `(?#...)` comment, which also counts as written
   against the width.
 * The body of an alphabetic assertion nested in others, `(*pla:(*nla:a))`, is
   read from the pattern by its offsets, and the text a level read is dropped
   before the bodies inside it are read: every level kept three copies of its
   body. 240 nested `(*pla:` around a 60,000-byte comment, which PCRE compiles,
   peaked at 46 MB and take 3 MB; 900 around 93,000 bytes peaked at 264 MB, a
   fatal error under a 128 MB `memory_limit`, and take 11 MB. The tokens, the
   tree and the errors of a pattern are what they were.
 * `validate()` reports, for PHP 8.2.35 and later 8.2 releases with PCRE2
   10.40, the error that engine gives a pattern too large to compile that is
   wrong elsewhere too: those releases bundle 10.40 with the fixes PCRE2 keeps
   for it, one of which checks each branch against the size limit on its own,
   as 10.48 does. `/(?:[^a]){8190}aaa\d|\k<n>/` is `regex.pattern.tooLarge`
   at offset 0 there, and the missing group on PHP 8.2.34, as on any other
   10.40. No pattern changes verdict, so `PcreTarget::phpVersionBoundaries()`
   lists no new version.
 * `validate()` reports a version condition whose major is over 1000 where
   PCRE2 10.45 and 10.46 report it, past the last digit of the number: those
   releases read every number whole, and only the minor as two digits, until
   10.47. `/(?(VERSION>=99999999999)a)(c/` is `regex.conditional.versionSyntax`
   at offset 23 for them, as from 10.47, where the library gave 16, the offset
   of 10.44 and earlier. No pattern changes verdict.
 * `validate()` reports an error PCRE meets measuring the lookbehinds before it
   estimates the compiled size, and one measure walks 10,000 branches at most:
   calls doubled level after level behind a branch reset are refused as
   `regex.lookbehind.tooComplex` in milliseconds, as PCRE refuses them, instead
   of being expanded for close to a minute. A pattern PCRE compiles measures 2,001
   branches at most, so `PatternInfo::maxLookbehind` reads as before; on the tree
   of a pattern PCRE refuses, `analyze()` counts no lookbehind past that walk.
 * `CaptureGroupShape::$values` lists values of at most 4,096 bytes each and
   65,536 bytes together, and is `null` past either bound: nested repeats such
   as `/((?:(?:a{32}){32}){32})/` no longer spell their 32,768-byte value (and
   deeper nests, which PCRE refuses as too large, no longer spell a gigabyte
   one), and two thousand calls to a group of long values no longer
   build every call's values before the first product past the bound.
   `CaptureShapeAnalyzer::ANALYSIS_VERSION` is `'20'`.
 * `PatternFormatter` keeps the rest of a construct past ten indent levels
   on one line even when it holds a `#` comment, keeping only the line
   break that ends the comment: a hundred nested groups each opening on a
   comment, 1.4 KB under `x`, were laid out as 62 KB, they take 2 KB.
 * `JsonDumper` resolves at most 100,000 reference targets in one document,
   counted before duplicates are dropped, and throws `ResourceLimitException`
   (`regex.complexity`) past them: a pattern that names one group many times,
   under `(?J)`, no longer expands to hundreds of megabytes.
 * `LengthRangeCalculator` measures each node once per pattern, so a body
   that several calls share is read once: a pattern whose groups each call
   the previous one twice no longer takes time that doubles with each
   group. A call followed past 1024 nested calls, or a pattern past 100,000
   measured nodes, reads as unbounded from zero there.
 * `CaptureShapeAnalyzer` reads the body of a called group once for each
   fact it asks of it, however many calls run it: the shape of a pattern
   whose groups each call the previous one twice no longer takes time that
   doubles with each group, seconds at twenty of them. Every shape reads
   as before.
 * `RegexParser::tokenize()`, and `Regex::tokenize()` through it, hold the
   regex to `max_pattern_length` as `parse()` does, and throw a
   `ResourceLimitException` past it: they lexed a pattern of any length.
 * The mark `PatternPrinter` stands in for a bracket until the text is known
   keeps a fixed length, at most nineteen bytes on a 64-bit build: a comment
   holding twenty thousand of its bytes no longer lengthens it to as many, and
   five thousand brackets no longer copy it into 210 MB.
 * Outside Windows, the AST file cache and the class-set store no longer read
   write or clear an existing directory whose owner they cannot check, as when
   `ext-posix` is missing or `posix_geteuid()` is disabled: another user's
   files were trusted there.
 * There, the class-set store makes no directory and keeps no answer either,
   and it checks a directory it has just made before writing into it.
 * `PcreEngine` runs nothing where `ini_set()` refuses a limit the call asks
   for, as where `ini_set()` is disabled, and puts back a limit it already
   changed: the call no longer runs under a higher limit fixed by
   `php_admin_value`.
 * `FormatRefusal::note()` says in one sentence why the formatter gave a
   pattern back as written, the sentence the console prints.
 * An empty script run, `(*sr:)` or `(*asr:)`, parses as a `ScriptRunNode`.
 * The ini masks fit a 32-bit PHP: `IniFlag::INT_MASK` is an int on every
   width, `IniFlag::unsignedInt()` reads a limit as the engine's unsigned
   32-bit int, and the backtrack and recursion floors are compared through
   it. On a 32-bit PHP (the browser engine of the playground) the ReDoS
   confirmation threw a `TypeError` and the limit check raised a
   deprecation.
 * The `locale` option and `PcreTarget::$locale` name the `LC_CTYPE` locale
   the patterns run under, the runtime's by default: the size verdict
   counts exactly the classes whose length follows its character tables,
   read from the engine once per process. `PcreTarget::withLocale()` and
   `key()`, and `RegexParser::withTarget()`, a parser for another target
   with every other option.
 * `ParserOptions::DEFAULT_MAX_PATTERN_LENGTH`, `DEFAULT_MAX_LOOKBEHIND_LENGTH`
   and `DEFAULT_MAX_NESTING_DEPTH` hold the default limits, which
   `Regex::DEFAULT_*` repeat on the facade.
 * `php_version` is read whole, each part after the major at most 99, and a
   PHP_VERSION_ID is at least `ParserOptions::OLDEST_PHP_VERSION_ID`, 70000;
   the constructor of `ParserOptions` checks the ranges of the limits.
 * `RegexException::$caretSnippet` is the one snippet accessor:
   `getVisualSnippet()` is gone. A snippet is never cut inside a UTF-8
   character.
 * `RegexException::$pattern` holds the pattern the snippet is drawn from,
   null without one: `getPattern()` and `VisualContextTrait` are gone, and
   every exception that shows the pattern extends `RegexException`.
 * `RegexParser::cache()` and `cacheStats()`, where they were `getCache()` and
   `getCacheStats()`: a noun, as `target()`.
 * `Exception\InternalFailureException`: the library could not finish its own
   work, one of its regexes giving up under PCRE limits PHP would not raise.
   `parse()`, `parseTolerant()` and `validate()` throw it, where they
   reported an error of the pattern.
 * `Attribute\RegexPattern`: marks a parameter that receives a regex pattern, for
   the tools that read it (`regex lint`).
 * `PatternInfo::$alwaysMatches` and `$alwaysMatchesFromAnyOffset`: proven
   when `preg_match()` cannot return 0 on any subject, from offset 0 or from
   any offset within the subject, so a static analysis tool types the call
   `1|false`. `/(.*)/` and `/^(.*)$/s` are proven, `/^(.*)$/` is not (it
   returns 0 on `"a\nb"`), nor is a pattern holding a backtracking verb or a
   start anchor after what may have consumed text (`/(?>a|)^/` returns 0 on
   `"a"`). `PatternInfoAnalyzer::ANALYSIS_VERSION` is `3`.
 * `RegexParser::validate()` keeps the results of the last 1024 patterns an
   instance validated, and `clearCaches()` empties them: a pattern validated
   again costs a lookup.
 * `ValidationResult::$ast` carries the tree of a valid pattern: one
   `validate()` call gives the verdict and the tree, where a consumer that
   needed both parsed the pattern again.
 * `PcreVerbNode::$name` and `$argument` read a verb once for every
   consumer: the name as PCRE2 documents it (`MARK` for `(*:x)`, `FAIL` for
   `(*F)`, `LIMIT_DEPTH` for `(*LIMIT_DEPTH=5)`) and what follows it, the
   name of a mark or of a cut, the value of a limit, null when the verb
   takes none. The JSON export writes both (`name`, `argument`) beside
   `verb`.
 * `ArrayCache` drops the tree read or written longest ago, where it dropped
   the one written first.
 * `PatternInfoAnalyzer` takes an optional `PcreTarget`, the running PHP's
   PCRE2 by default: its release decides which lookbehinds `maxLookbehind`
   counts, as PCRE2 measures them.
 * `PatternInfoAnalyzer::analyzePattern()` reads the facts of a delimited
   pattern with a `RegexParser`, at the parser's target, and throws what the
   parser refuses there, as `Regex::info()` does.
 * `PatternPrinter` writes a lookaround or an atomic group by its name under
   a delimiter its symbol holds: `asWritten()` gives `!a(*nla:b)!` back as
   written, and `normalized()` writes `!a(*negative_lookahead:b)!` as
   `!a(*nla:b)!`, where both wrote `!a(?!b)!`, which PHP ends at the `!`.
   The formatter lays such a pattern out where it threw a
   `FormattingException`. A string callout under a `"` delimiter is quoted
   with `'`.
 * `PatternFormatter` writes the body of a script run again as it does a
   group's: `compact('/(*sr: a)/x')` gives `/(*sr:a)/`, and `format()`
   escapes a space or a `#` the added x would skip, where both threw a
   `FormattingException` about the pattern.
 * `PatternPrinter` writes no name, reference, call, script run or group
   in a spelling that holds the delimiter: under `>` a name is quoted,
   `(?'n'`, a reference braced, `\k{n}`, and a call quoted, `\g'n'`, as
   `asWritten()` now keeps it; under `_` a script run takes its short name,
   `(*sr:`; under `?` with `n` a group that captures nothing is written `(`.
 * `(?&R)`, `(?P>R)` and `\g<R>` call the group named `R`, as PCRE2 reads
   them, not the whole pattern: `/a(?&R)/`, which PHP refuses, was valid. A
   name such as `R7` is a name too: `/(?<R7>a)(?&R7)/`, which PHP takes, was
   refused for want of a group 7. `SubroutineNode::callsWholePattern()`
   tells `(?R)`, `(?0)` and `\g<0>` from the calls of a group.
