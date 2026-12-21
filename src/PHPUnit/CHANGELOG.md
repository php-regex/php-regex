CHANGELOG
=========

2.0
---

 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * `assertPatternIsLinear()` fails on a pattern whose unanchored search the
   analysis did not read, with `could not analyze: unanchored search not
   read exactly`: `/(?! +)[^x]/`, quadratic on a run of spaces, passed it.
 * `assertPatternIsLinearForEveryMatch()` asserts a pattern run through
   `preg_match_all()`, `preg_replace()`, `preg_split()` or another function
   that looks for every match: it fails where `assertPatternIsLinear()`
   does, and where the analysis holds a witness of a quadratic search of
   those functions (`proven unsafe:`, as for `/(?:a+\d)?/`) or did not read
   it (`could not analyze:`), a held witness leading a search that was not
   read. `IsLinearPattern::forEveryMatch()` builds its constraint.
 * Each value a failure message quotes, the pattern, the subject or a
   capture, is cut at 256 values, eight levels deep and 8,192 bytes, between
   characters and ended with `…`: a large or shared array subject no longer
   exhausts memory while the message is written.
 * Five assertions: `assertPatternMatches()` runs one guarded match attempt
   and judges a capture expectation, `$captures`, against the pattern's own groups,
   `assertPatternDoesNotMatch()` asserts no match, `assertPatternCompiles()`
   asks the running engine, and `assertPatternIsLinear()` and
   `assertPatternIsLinearForEveryMatch()` ask the ReDoS analysis for a proof.
 * `MatchesPattern`, `DoesNotMatchPattern`, `CompilesPattern` and
   `IsLinearPattern` constraints, so every assertion composes with
   `assertThat()` and boolean composition. `DoesNotMatchPattern` fails on a
   pattern that does not parse or an engine refusal, which `LogicalNot`
   around `MatchesPattern` would pass as "not a match".
 * Offsets are bytes, and one match attempt is one `preg_match()` call —
   both said in every failure the assertions render.
 * Requires `php-regex/regex-parser` and `php-regex/regex-redos` only: the
   assertions read patterns through the parser and the ReDoS analyzer, not
   through the `Regex` facade.
 * A failure message writes the bytes a reader cannot see as escapes: `\0`,
   `\t`, `\n`, `\r`, and `\xHH` for another C0 control, DEL and a byte that
   is not valid UTF-8, so `"x\0z"` no longer prints as `"x z"`. Valid UTF-8
   is written as it is, and a cut never falls inside an escape. So is the
   line of a parse error, its caret moved to stay under the character it
   points at.
