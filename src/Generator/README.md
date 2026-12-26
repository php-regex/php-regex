<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="art/banner-dark.png?v=3">
        <source media="(prefers-color-scheme: light)" srcset="art/banner.png?v=3">
        <img src="art/banner.png?v=3" alt="PHPRegex Generator" width="100%">
    </picture>
</p>

<p align="center">
    <a href="https://php-regex.com"><img src="https://img.shields.io/badge/documentation-php--regex.com-blue" alt="Documentation Badge"></a>
    <a href="https://www.linkedin.com/in/younes--ennaji"><img src="https://img.shields.io/badge/author-@yoeunes-blue.svg" alt="Author Badge"></a>
    <a href="https://github.com/php-regex/php-regex/releases"><img src="https://img.shields.io/github/tag/php-regex/php-regex.svg" alt="GitHub Release Badge"></a>
    <a href="https://github.com/php-regex/php-regex/blob/2.x/LICENSE"><img src="https://img.shields.io/badge/license-MIT-brightgreen.svg" alt="License Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-generator"><img src="https://img.shields.io/packagist/dt/php-regex/regex-generator.svg" alt="Packagist Downloads Badge"></a>
    <a href="https://github.com/php-regex/php-regex"><img src="https://img.shields.io/github/stars/php-regex/php-regex.svg" alt="GitHub Stars Badge"></a>
    <a href="https://packagist.org/packages/php-regex/regex-generator"><img src="https://img.shields.io/packagist/php-v/php-regex/regex-generator.svg" alt="Supported PHP Version Badge"></a>
</p>

PHPRegex Generator
==================

Generates sample strings and test cases that a regex matches or rejects.

Part of [PHPRegex](https://github.com/php-regex/php-regex), released with its siblings under one version number.

Documentation: [php-regex.com](https://php-regex.com) — the [API reference](https://php-regex.com/reference/api/) documents `generate()` end to end.

Features
--------

- Generates a random string the pattern matches, from the parsed AST, and checks it with PCRE2's interpreter, the running one
- Samples of a length: a fewest and a most, counted in characters under `u`, in bytes otherwise
- Distinct samples: as many as asked for, no two alike
- Near misses: a string the pattern refuses, one edit away from a string it matches, for the negative cases of a test; one, or as many as asked for, no two alike
- A [Faker](https://fakerphp.org) provider, `regexSample()` and `regexNearMiss()`, seeded by Faker
- Reproducible samples: seed the generator, reset the seed, draw again
- Open-ended quantifiers (`*`, `+`, `{n,}`) capped by a configurable repetition limit
- Unicode properties (`\p{Lu}`), POSIX classes (`[[:alpha:]]`) and negated classes resolved by asking the running PCRE engine
- Lookaheads and lookbehinds held where they stand; backreferences repeat what their group captured
- Matching and non-matching strings for a pattern, ready for a test suite
- `SampleGenerationException` when no sample can be built

Installation
------------

```bash
composer require php-regex/regex-generator
```

Requires PHP 8.1+ and `php-regex/regex-parser`. MIT licensed. The Faker provider needs `fakerphp/faker` 1.17 or
later, which the package suggests and does not require.

Configuration
-------------

- `parser` (`?RegexParser`, default `null`, first argument of `SampleGenerator` and only one of `TestCaseGenerator`): reads and judges every pattern `generate()` takes, and the patterns of the samples `TestCaseGenerator` draws, with its options and its target; `null` builds `RegexParser::create()` on the first pattern
- `maxRepetition` (int, default `3`, second argument of `SampleGenerator`): extra repetitions drawn for `*`, `+` and `{n,}`
- `seed` (`?int`, default `null`, third argument of `SampleGenerator`): locks the random source of the instance for reproducible samples; each sample drawn starts again from it, and the draws `generate()` checks before it settles on one go on from one another
- What a class or a property holds is asked of the running PCRE engine, whose interpreter checks every sample and every case
- Where the target of the parser is another PCRE2 release than the running one and the two read the pattern otherwise, as `a{,3}`, text up to PCRE2 10.42 and a repeat from 10.43, or `(?(VERSION>=10.43)a|b)`, no string is given: `generate()` throws a `SampleGenerationException` that names both releases
- A pattern the running engine does not compile gives no string either, as nothing would check it: the exception has the code `regex.pcre.runtime`

Usage
-----

A sample PCRE2's interpreter matches: `generate()` draws from the pattern and checks each draw
with the running engine, its JIT left out (the [known limits](#known-limits) say where the two differ),
padding the sample when an assertion asks for text around it, and throws
`SampleGenerationException` when no draw matches:

```php
use PHPRegex\Generator\SampleGenerator;

echo (new SampleGenerator())->generate('/(?!^)a/'), PHP_EOL; // aa
```

A sample is at most 1,048,576 bytes, and so is every piece built on the way to it, a lookahead's
text and a padded candidate included: a pattern whose backreferences double the text at each
step, `/(a)(\g{1}\g{1})(\g{2}\g{2})…/`, throws `SampleGenerationException` ("No sample matching … was
built: it would pass 1048576 bytes.", which names the pattern and the lengths asked for) before the string is
built. One candidate can go further:
a group fitted to substring scans, `(*scs:…)`, joins a drawn prefix under the limit to its text for
each scan that reads it, and checks the candidate against the group and the scan before the sample
refuses it, so a group that two scans read can reach three times the limit.

A lookahead draws what follows it again, so lookaheads in a row nest: at most 128 deep, and at most
131,072 sequence entries copied for one sample. Past either, `SampleGenerationException` says which
limit was met. A plain repetition copies nothing and is not charged: `/^(?:a.)+$/` repeated 37,329
times builds its 74,658-byte sample.

A repeat that adds text is bounded by the length of the sample; one that adds none, as a reference
to a group that captured nothing, is counted apart, 1,048,576 of them over the draws of one sample.
`/()(?:\1{65535}){100}/`, which PCRE compiles, throws `SampleGenerationException` ("No sample was
built: more than 1048576 repeats added nothing to it.") where it went through 6,553,500 repeats of
nothing; `/a{65535}b{65535}/` builds its 131,070 bytes as before.

Repeats drawn inside repeats multiply their turns, so a draw counts them: past 65,536 turns, a repeat
whose count is drawn takes its fewest, and one whose count the pattern sets takes that count. Sixteen
`+` nested give a sample of some 40,000 bytes where a draw went on for seconds before it passed the
longest sample, and eighty `*` nested no longer reach a million repeats that added nothing.

A sample of a length: `$minLength` and `$maxLength` bound what it holds, counted as the pattern counts it, in
characters under `u` and in bytes otherwise. The length is the sample's, the subject the engine is given: the
match, and the text an assertion reads around it. The pattern decides what its matches hold: no other text is
added to reach a length none of them has, and such a length throws `SampleGenerationException`, which names the
lengths the matches hold as far as they are known (every match holds them, or no match lies outside them) and says
when a sample holds more than its match. The longest sample holds 1,048,576 bytes whatever the unit: `$minLength`
is 1,048,576 at most, and a most past that bound is the bound. Under `u` a fewest within the bound may still take
more bytes than the longest sample holds: it is refused before a sample is drawn where the pattern tells, its
samples holding the characters it writes and no other, none of one byte, as `/^é+$/u` asked for 600,000 characters;
where a set, a dot or a letter in either case may give a character of one byte, the sample is refused as it is
built. A negative length, a most below the fewest or a fewest past the longest sample throws it with the code
`regex.generate.invalidLength`:

```php
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;

$generator = new SampleGenerator(seed: 42);

echo $generator->generate('/^\w+$/', minLength: 12, maxLength: 12), PHP_EOL; // 5_a55_aa5Z55
echo $generator->generate('/^\p{Lu}\p{Ll}+$/u', 6, 6), PHP_EOL;              // Bαжcÿd
echo $generator->generate('/a(?=b)/', 2, 2), PHP_EOL;                        // ab

try {
    $generator->generate('/^abc$/', minLength: 5);
} catch (SampleGenerationException $e) {
    echo $e->getMessage(), PHP_EOL;
    // No sample of /^abc$/ holding 5 bytes or more can be drawn: its matches hold 3 bytes.
}

try {
    $generator->generate('/a(?=b)/', 1, 1);
} catch (SampleGenerationException $e) {
    echo $e->getMessage(), PHP_EOL;
    // No sample matching /a(?=b)/ and holding 1 byte was found: its matches hold 1 byte, and a sample also holds the text its assertions read around a match.
}
```

Distinct samples, in the order drawn. A seeded generator gives the same list again. A count of 0 gives none, and a
negative one throws with the code `regex.generate.invalidCount`. The first sample is the one `generate()` draws; a list
that stalls, eight draws in a row bringing nothing new, or fewer that held 65,536 bytes, draws wider, a class then
giving any of the printable characters it holds, a letter either case under `i`, an alternation each of its branches as
often as the others, and a lookbehind that asks for nothing where the sample starts, as in `/(?<=[ab]?)c/`, its text one
time in two; once it stalls again, one draw in two is made near a length, each of those the pattern allows as often as
the others: up to 1,024 characters past the fewest at first, twice as far each time eight of these draws in a row bring
nothing new, and none once the samples found hold 4,194,304 bytes. How many are asked for changes none of them: a
shorter list is the start of a longer one. Where fewer different samples were found than asked for,
`SampleGenerationException` with the code `regex.generate.tooFew` says how many were found, not how many the pattern
has: the search ends once 8,192 draws in a row bring no new sample, and after thirty-two draws for each sample asked
for, so it ends whatever the count. Long samples end it sooner, once the draws in a row that brought nothing new held
524,288 bytes, half of what the longest sample holds, or as many as the samples found hold where those hold more, and
the message then counts those draws and their bytes. A long pattern ends it after fewer draws than 8,192, once those
that brought nothing new read 524,288 bytes of it, or were as many as the samples found, and twenty-four at least, for
the wider draws to be made. Once a draw had something to choose, a character among those of a set or a branch among
those of an alternation, those draws may be, and hold, eight times what the samples found do, and those of a long
pattern are 1,024 at least: the last sample a pattern has is met after many met before, and the ten samples of 100,001
bytes of `/^\d(?:c{50000}){2}$/` are found, where a rare seed may still end a list short of the last. A search for
nothing new so costs no more than eight times what was found did, past those at least, and no more than what was found
did where the draws had nothing to choose, as `/^a+$/` asked for a million bytes. The search for one sample ends the
same way, once the strings tried for it held 524,288 bytes, past its first two draws, one for each way of sharing the
length between the parts of the pattern, and the two that follow a match of another length. After a draw the engine gave
up on, the second is owed only where it shares the length differently, as `/(.*)(Debug|Info)(.*)/` asked for a million
bytes, which it gives. The draws refused are given again with text around them, and those strings end the search the
same way, past the first two draws': `/^[a-z]++c/` asked for 20,000 bytes or more tries 45 strings, where every draw was
given nine times again. Where every draw was refused before the bytes ended them, thirty-two more are made wider, a set
giving any of the printable characters it holds: `[^a]` gives `b` first, which `/^[^a]\B$/` refuses at every draw. The
strings past the first two draws, and the draws given with text around them, are also given a number of steps: the
engine is asked first whether a match starts where the sample does, under the steps that would read 134,217,728 bytes,
or once for each sample under your limits, then at every start under a share of 1,048,576 backtracking steps spread over
the starts of the string, past which it gives up on it. A pattern whose search may end before that start, failing past
`(*COMMIT)`, moving past it after `(*SKIP)`, or tried at the first start alone under the `A` modifier, is searched at
every start, as `preg_match()` searches it. The bytes the other starts of a long string read again are counted too, up
to 1,073,741,824 for one sample: past them a string, one of the first two draws included, is checked where the sample
starts alone, and `/a++c(*F)/` asked for 100,000 bytes or more is refused in a second. The backtrack limit counts steps,
not the bytes a step reads: once the first start of one of the first two draws refused it, the others are given four
steps, then four times more where they need them, and may read half of what is left of 1,073,741,824 bytes for the
sample. Past them, two starts are tried under your limits, the first of those left and the one the match was drawn at.
`/a+[a-z]*+xz/`, each step of which reads the rest of a run again, is refused in 0.4 s on 6,000 `a` and `xz`, where it
took 20. The bytes of the pattern, which the engine is given again for each start asked alone, are added to them. What
is left costs what `preg_match()` itself does at one start under your `pcre.backtrack_limit`, three at most for each
check of the first two draws. No clock is read, so a seed gives the same answer on every machine:

```php
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;

$generator = new SampleGenerator(seed: 42);

echo implode(', ', $generator->generateDistinct('/^[A-Z]{3}-\d{4}$/', 3)), PHP_EOL; // VEL-0403, CYW-5576, OBF-1979

try {
    $generator->generateDistinct('/^(?:a|b|c)$/', 5);
} catch (SampleGenerationException $e) {
    echo $e->getMessage(), PHP_EOL;
    // Only 3 different samples matching /^(?:a|b|c)$/ were found, 5 were asked for.
}
```

A near miss is a string the pattern refuses, one edit away from a string it matches: a character removed, added or
changed, or two neighbours swapped. It is the negative case a test of a rule needs, close enough to a match that a
rule written too loosely would take it. PCRE2's interpreter checks both: it refuses the near miss, and matches the
string one edit away. The lengths bound the near miss itself.

The string one edit away is a sample: one drawn for the near miss, then the shortest and the longest the pattern
has, since `/^.{0,5}$/s` refuses six characters alone. The edits most likely to be refused are tried first: a
character outside a class, a character type or a property of the pattern, then a letter, a digit, a space or a
punctuation mark that neither the sample nor the pattern holds, put at a place drawn, then at the start, the middle
and the end; a removal at each end; the characters the pattern writes; and last what does not print, a line break,
the control characters and, without `u`, a high byte. A rule on what a text may hold, as `/^[^\x00]*$/` or
`/^[\x20-\x7E]*$/`, so has the character it refuses as its near miss. An edit is of one character as the pattern
reads its subject: under `u` a near miss is UTF-8, and without it an edit is of one byte, which may cut a character
of several bytes in two.

The word a rule forbids comes before those edits, since it is what the rule is tested with: where a negative
lookahead writes a word of two characters or more, as `/^(?!.*admin).*$/` or `/^(?!root$)[a-z]{4}$/`, the word is
put at the start of the sample, and that string is the near miss when the engine refuses it and matches the same
string with the last character of the word changed or removed, as it checks every near miss. When it does not, the
search goes on with the edits of one character. A word the pattern writes elsewhere is put in a sample the same
way once no edit of one character was refused.

No other string is given in its place: when none of these is refused, `SampleGenerationException` is thrown with
the code `regex.generate.noNearMiss`, and says whether the pattern matched every string tried, as `/.*/s` does,
whether no string one edit away from a sample holds the length asked for, or whether the engine gave up checking
the strings tried, sixteen of which end the search. Long strings end it sooner: the samples edited for one near miss
hold 524,288 bytes in all, beside the shortest and the longest the pattern has and one of the length asked for,
where a character is changed, and the edits given to the engine 67,108,864; the message then says how many strings
were tried.

An edit is searched where it starts, under your limits, then at its other starts. A search that reads the string
again from each start costs the square of its length, and the engine does not count the characters one step reads,
as those of `a{100}`: the bytes the other starts may read, the most a match reads for each start the engine tries,
are counted, 1,073,741,824 for one near miss, and an edit past them is given up on; the message says the search
of the other starts of that many strings would read more than 1,073,741,824 bytes, and names the engine's own limit
only where the engine gave up. Where no length is asked, the other starts are searched, as a sample past its first
two draws is, under a share of 1,048,576 backtracking steps. A pattern `^` or `\A` anchors has no other start:
`/^(?:a{1000}){1000}$/` has its near miss of a million bytes, where `/(?:a{1000}){1000}/`, whose edits took
minutes, is refused in under a second.

`generateNearMisses()` gives as many as asked for, no two alike, the first being the one `generateNearMiss()`
draws. A list that stalls draws wider, as a list of samples does: once eight draws in a row bring nothing new, or
fewer that held 65,536 bytes, the near misses found are passed over and every character is put in a sample, those
that print first, then the control characters and, without `u`, the high bytes; under `u`, a few characters past
ASCII. A wider draw that finds no near miss the list does not hold ends it. Where fewer were found than asked for,
the exception with the code `regex.generate.tooFew` says how many were found, not how many the pattern has, a near
miss being an edit of a sample that was drawn, at the places the edits are made; its previous exception is the
failure of the draw that ended the list, where one did:

```php
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;

$generator = new SampleGenerator(seed: 42);

echo $generator->generateNearMiss('/^[A-Z]{3}-\d{4}$/'), PHP_EOL;       // VEL-04!3
echo $generator->generateNearMiss('/^[A-Z]{3}-\d{4}$/', 9, 9), PHP_EOL; // VEL-!0403
echo $generator->generateNearMiss('/^[A-Z]{3}-\d{4}$/', 0, 7), PHP_EOL; // VEL-043

echo implode(', ', $generator->generateNearMisses('/^[A-Z]{3}-\d{4}$/', 4)), PHP_EOL; // VEL-04!3, JVP6-963, VFO0593, KOP-9_33

try {
    $generator->generateNearMiss('/^abc$/', 10, 10);
} catch (SampleGenerationException $e) {
    echo $e->getMessage(), PHP_EOL;
    // No near miss of /^abc$/ holding 10 bytes was found: it is one edit away from a sample, and no sample holding 9 to 11 bytes was found.
}
```

With [Faker](https://fakerphp.org), the provider gives both as formatters. Each string takes one number of Faker's
random source and is drawn from it, so a seeded Faker repeats its strings, and the formatters work under
`unique()`: a sample is drawn wider than `generate()` draws it, a class giving any of the printable characters it
holds and a letter either case under `i`, so that two strings of one pattern differ where the pattern lets them.
Which strings a seed gives depends on the release of Faker and of PHP, as for Faker's own formatters. A pattern is
read once while its strings are asked for in a row:

```php
use Faker\Factory;
use PHPRegex\Generator\Faker\SampleProvider;

$faker = Factory::create();
$faker->addProvider(new SampleProvider($faker));

$plate = $faker->regexSample('/^[A-Z]{3}-\d{4}$/');   // a plate, as MKG-5265
$wrong = $faker->regexNearMiss('/^[A-Z]{3}-\d{4}$/'); // one edit away from a plate, as CTR-496
$code = $faker->unique()->regexSample('/^[a-c]\d$/'); // one of the thirty codes, never given twice
$name = $faker->regexSample('/^\w+$/', 12, 12);

var_dump(preg_match('/^[A-Z]{3}-\d{4}$/', $plate)); // int(1)
var_dump(preg_match('/^[A-Z]{3}-\d{4}$/', $wrong)); // int(0)
var_dump(strlen($name));                            // int(12)

$faker->seed(1);
$first = $faker->regexSample('/^[A-Z]{3}-\d{4}$/');
$faker->seed(1);
var_dump($first === $faker->regexSample('/^[A-Z]{3}-\d{4}$/')); // bool(true)
```

Faker finds a formatter by its name when it is called, so a static analyser does not know `regexSample()` on
`Faker\Generator`: where the call must be typed, call the provider itself, `(new SampleProvider($faker))->regexSample(…)`.
The provider takes the parser that reads its patterns as a second argument, as the generators do.

Visiting the tree draws from the tree alone, unchecked; a sample, made reproducible with a seed:

```php
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\RegexParser;

$generator = new SampleGenerator(seed: 42);

echo RegexParser::create()->parse('/[A-Z]{3}-\d{4}/')->accept($generator), PHP_EOL; // VEL-0403
```

Test cases, matching and not, each one checked by PCRE2's interpreter (it gives 1 on every
matching case, 0 on every non-matching one). The non-matching cases start with one near
miss, a matching case with one edit the engine refuses, and go on with the cases built from the pattern:

```php
use PHPRegex\Generator\TestCaseGenerator;
use PHPRegex\Parser\RegexParser;

$cases = RegexParser::create()->parse('/\d{3}-\d{4}/')->accept(new TestCaseGenerator());

echo $cases['matching'][0], PHP_EOL;      // 000-0000
echo $cases['non_matching'][0], PHP_EOL;  // 000-0!000
```

When no sample can be built, the visitor says why:

```php
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\RegexParser;

try {
    RegexParser::create()->parse('/(?&missing)/')->accept(new SampleGenerator());
} catch (SampleGenerationException $e) {
    echo $e->getMessage(), PHP_EOL; // Sample generation for subroutines is not supported.
}
```

The [Toolkit facade](https://php-regex.com/reference/api/) checks each sample with PCRE2's interpreter and retries before settling.

Known limits
------------

- A pattern whose lookaheads each ask for a character no later one may repeat, as the pangram pattern
  `/^(?=.*(?=(([A-Z]).*(?(1)\1)))(?!.+\2)){26}/i`, which matches the twenty-six letters and nothing less, has no
  sample: `SampleGenerationException` says none was found.
- A length only a backreference reaches, or the text that follows an `(*ACCEPT)`, is not found: `/^(.+)\1+$/`
  matches seven times one character and `/^(a(*ACCEPT)b)c$/` matches `ac`, and asked for seven and for two
  characters they throw `SampleGenerationException`, whose message says that no sample of that length was drawn.
- An exact length is not found where a lookahead adds text in some turns of a repeat only: the text it adds is not
  the same at each draw, and what is taken off the length after a draw that held too many is not what the next
  one adds. `/^(?:\d(?=\d)|\d$)+$/` matches `123`, and asked for three bytes it throws
  `SampleGenerationException`, where three to four bytes give a sample. A word boundary at an end of the match is
  not that case: `/^ {1,3}\b/` asked for two bytes gives a space and the letter the boundary reads.
- Under a length, the text of a lookahead is drawn at its fewest, and the match alone takes what the length has to
  spare: `/^x(?=a{2,5})/` matches `xaaa`, and asked for four bytes it throws, where three give `xaa`;
  `/^x+(?=a{2,5})/` asked for four gives `xxaa`.
- Each check of the first two draws tries three starts at most under your limits, and nothing else ends one: a long
  sample takes the engine several steps for each byte, which no number of steps tells from a refusal. A draw is
  checked once more without the character a word boundary reads past it, and again as the JIT reads its skips and
  its lookbehinds.
  Where each step reads a long run again, one start reads the square of its length: `/a+[a-z]*+xz/` asked for
  100,000 bytes takes 7 s to say that no sample was found, and 12 for twice as many. A pattern that holds `\G` or
  `(*NOTEMPTY_ATSTART)` has every start of those two draws checked under your limits.
- A long sample that matches from a later start alone is given where that start takes few steps, or is the one the
  match was drawn at. Where it is another, past starts that read more bytes than those counted, it is refused.
- A long sample of a pattern that calls itself is slow to draw, and each way of sharing its length is drawn once
  before the search ends: a million bytes of `/^(?<x>\[(?:(?&x)|,)*\])$/` take ten seconds or more to be refused,
  the engine giving up on both draws.
- A sample is one PCRE2's interpreter matches, and a near miss one it refuses. The JIT, which `preg_match()` runs by
  default (`pcre.jit=1`), is never given a drawn subject, since it [crashes PHP on some of
  them](https://php-regex.com/concepts/pcre/#a-known-jit-crash). It is known to answer otherwise in the cases of this
  point and of the next five, and the cases of `TestCaseGenerator` hold them too. A long sample of a group that is
  repeated exhausts its stack: `generate('/^(a|b)+$/', 8000, 8000)` gives a sample for which `preg_match()` returns
  `false`, with "JIT stack limit exhausted".
- Where a branch calls a group that starts with an unbounded repeat, the JIT may refuse what another branch matches
  with that group: `ab` is a sample of `/(?1)c|(a+b)/`, and `b` one of `/(a*b)(?1)|(?1)/`, which the JIT refuses.
- In the PCRE2 that PHP 8.1 to 8.4 bundle, the JIT may match where a repeat opens a branch of an atomic group, or
  stands before a verb: `aa` for `/(?>a*|)a/` with 10.42 and `aaab` for `/(?:a+b|(*PRUNE)a){2}/` with 10.44, which the
  interpreter refuses. PCRE2 10.50 refuses both.
- Beside a lookaround, the JIT may read a `(*THEN)` otherwise: `_` is a near miss of `/((*COMMIT)(?=)(*THEN))$/`,
  which the JIT matches.
- The JIT, as `preg_match()` runs it, ignores `(*NOTEMPTY)` and `(*NOTEMPTY_ATSTART)`: a near miss of
  `/(*NOTEMPTY)a*/`, as `b`, is matched by it, by an empty match.
- A sample of a recursion that may match nothing, as the empty string for `/^(?R)??a*$/`, is one `preg_match()`
  matches when it is given `$matches`: given none, from PCRE2 10.44, which PHP 8.4 bundles, it returns `false`
  with "Internal error", as `preg_replace()` does, or with "Backtrack limit exhausted" where the pattern holds a
  `\K` in a negative lookahead, `(?!\K…)`, beside a call as `(?1)`.
- The two read a skip otherwise, and the verbs beside it, in four cases, and the interpreter is asked for both
  readings. The JIT passes over a `(*SKIP:NAME)` whose mark was not met, where the interpreter starts the attempt
  again without it and fails if the pattern is anchored. Under the `A` modifier the JIT goes on from where a skip
  moves the search, where the interpreter tries the first start alone. One may try a start the other passes over, and
  meet there the `(*SKIP)` or the `(*COMMIT)` of a lookahead. And a verb met in a group that calls itself may end
  another call for each. `ac`, which `/^(?:a(*SKIP:n)b|ac)/` and `/a(*SKIP)b|c/A` match under the JIT alone, `ba` for
  `/(?=(*COMMIT)a)(?:a)|c/` and `bbbb` for `/^(b(?:(?1)(*SKIP)(?1)|b))/` are so neither samples nor near misses. A
  string the JIT may answer otherwise is passed over, whether it does or not, and a pattern may be left with none.
- From PCRE2 10.43, where a lookbehind takes several lengths, the JIT matches one as if the subject ended where it
  stands, and the interpreter reads on: `aa` is matched by `/(?<=a{1,2}+)a/` under the JIT alone, and `b` by
  `/(?<!b?+)b/` under the interpreter alone. Where the JIT runs (`pcre.jit=1`, and no `(*NO_JIT)` that opens the
  pattern), a string the two answer otherwise is neither a sample, a near miss nor a case of `TestCaseGenerator`, and
  one they answer alike is given: the interpreter is asked, at each place of the string, for the lookbehind as the JIT
  reads it there. Three forms are left, which the place does not settle, and their pattern gets no string: a lookbehind
  that holds a verb other than `(*FAIL)`, one that shares a captured group with the rest of the pattern, as
  `/(a|b)(?<=\1{1,2}+)c/`, and, up to PCRE2 10.47, a non-atomic one, as `(?<*a?)`, which the JIT may take up again
  wrongly. It shares one where it refers to a group outside it, where a reference outside it names a group in it, where
  it refers to a group of its own in a repeat or beside a call, and where it calls a group in a pattern that has a
  reference or a verb; a substring scan refers to the groups it lists. A lookbehind both read alike by its form is none
  of these: one whose branches have a length each, or a `(?<=...)` or `(?<!...)` that only takes characters and may give
  them back, as `(?<=\1\w{0,3})`. A string of thousands of characters may be refused as well, each of its places being
  asked for. Each different lookbehind is asked for with all the groups of the pattern, as it may call one: hundreds of
  them that each call another group take the square of their number, with 480 of each over ten times what the same
  pattern takes under `(*NO_JIT)`.
- A sample of a pattern whose `\K` moves the start of the match past its end, as `/(?=.{10}(?1))x(\K){0}/`, is
  the reverse, one `preg_match()` matches when it is given no `$matches`: asked for the groups of such a match,
  PHP returns `false` with the warning "Get subpatterns list failed".

Documentation
-------------

- [Quick start](https://php-regex.com/quick-start/) — parse, generate and analyze in one tour
- [API reference](https://php-regex.com/reference/api/) — the `generate()` facade: retries, engine checks, error codes
- [Visitors](https://php-regex.com/concepts/visitors/) — the visitor pattern both generators implement
- [Testing and debugging](https://php-regex.com/tutorial/09-testing-debugging/) — generated samples in a test workflow
- [Backward compatibility](https://php-regex.com/reference/backward-compatibility/) — what stays stable across releases

Resources
---------

* [Upgrading from 1.x](https://github.com/php-regex/php-regex/blob/2.x/UPGRADE-2.0.md) — moving from `yoeunes/regex-parser` 1.3 to 2.0, every change that needs one on your side
* [Changelog](CHANGELOG.md)
* [Bridges and tools](https://github.com/php-regex/php-regex/blob/2.x/README.md#getting-started) — Laravel, Symfony, CLI, PHPStan and LSP
* [Report issues](https://github.com/php-regex/php-regex/issues) and
  [send pull requests](https://github.com/php-regex/php-regex/pulls)
  in the [main PHPRegex repository](https://github.com/php-regex/php-regex)

Sponsors
---------

[![Sponsor](https://img.shields.io/badge/Sponsor-%E2%9D%A4-db61a2?logo=github)](https://github.com/sponsors/yoeunes)

This package belongs to the **Core engine** spot, which one company backs for a whole release. The spot is open
for PHPRegex 2.0: its company is named here — in every `vendor/php-regex/regex-generator` that Composer installs — and on its documentation pages.
The first to ask takes it: see [how spots work](https://php-regex.com/sponsorship/#spot-core).

Anyone can back PHPRegex, for the amount they choose. The people and companies who already do are listed in
[BACKERS.md](https://github.com/php-regex/php-regex/blob/2.x/BACKERS.md).

License
-------

MIT. See [LICENSE](https://github.com/php-regex/php-regex/blob/2.x/LICENSE).
