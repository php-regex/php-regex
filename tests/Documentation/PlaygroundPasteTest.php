<?php

declare(strict_types=1);

/*
 * This file is part of the PHPRegex package.
 *
 * (c) Younes ENNAJI <younes.ennaji.pro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PHPRegex\Tests\Documentation;

use PHPRegex\Tests\Support\PlaygroundDriver;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A PHP call pasted into the pattern field. The text enters the field as
 * any paste does; only code that may carry a pattern is read by the
 * engine, and only the pattern replaces the field — the first one, while
 * the field still holds what was pasted, with a way back. The tests read
 * the include and the script as the page ships them.
 */
#[Group('documentation')]
final class PlaygroundPasteTest extends TestCase
{
    private const INCLUDE = PlaygroundDriver::ROOT.'/docs/_includes/playground.html';
    private const SCRIPT = PlaygroundDriver::ROOT.'/docs/assets/js/playground.js';

    /**
     * What tells that a pasted text may carry a pattern: the opening tag
     * of PHP, a call of a preg_* function, an attribute whose name ends in
     * Regex, the class of the library or its iterator being instantiated,
     * filter_var(), or one of the four Laravel helpers that take a pattern.
     * The page's own expression, read here by PCRE.
     */
    private const PASTE_CODE = '/<\?php|\bpreg_\w+\s*\(|#\[[ \t]*\\\\?[\w\\\\]*Regex\b|\bnew\s+\\\\?Regex(?:Iterator)?\b|\bfilter_var\s*\(|\b(?:Preg|Regex|Strings|Str)::/';

    /**
     * What asks the page to run again: the run itself, or the debounce
     * the fields share.
     */
    private const RUNS_AGAIN = '/\b(?:analyzeNow|schedule)\(\);|dispatchEvent\(new Event\(\x27input\x27/';

    #[Test]
    public function test_the_paste_listener_stands_on_the_pattern_field_alone(): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertStringContainsString("el.pattern.addEventListener('paste', onPatternPaste", $script, 'The pattern field listens to a paste, and hands it to onPatternPaste().');
        $this->assertSame(1, preg_match_all('/addEventListener\(\x27paste\x27/', $script), 'Nowhere else: the text field, the second pattern and the rest paste as they always did.');
    }

    #[Test]
    public function test_the_text_enters_the_field_first_and_only_code_is_read(): void
    {
        $script = self::source(self::SCRIPT);
        $paste = self::between($script, 'function onPatternPaste(event) {', "\n  }\n");
        $flow = self::flow($script, $paste);

        $this->assertStringNotContainsString('preventDefault', $paste, 'The paste is not held back: the text enters the field, as any paste does.');
        $this->assertStringNotContainsString('el.pattern.value = ', $paste, 'And the hand that pasted writes the field: the handler only reads.');
        $this->assertStringContainsString('clipboardData', $paste, 'It reads the text the clipboard gave.');

        $this->assertSame(1, preg_match('/var PASTE_CODE = (\/.+?\/);/', $script, $code), 'The signatures that may carry a pattern are declared once.');
        $this->assertSame(self::PASTE_CODE, $code[1], 'The page\'s own expression: these signatures may carry a pattern, and no others.');
        $this->assertStringContainsString('PASTE_CODE.test(', $paste, 'A paste is code only if one of them is in it.');
        $this->assertStringContainsString('byteLength(', $paste, 'And only if it is 20 000 bytes at most.');
        preg_match('/var (\w+) = 20000;/', $script, $cap);
        $this->assertTrue(str_contains($flow, '20000') || (isset($cap[1]) && str_contains($flow, $cap[1])), 'The cap of the pasted code, the driver\'s own.');

        // An ordinary paste stays ordinary: nothing is asked of the engine
        // unless the text looked like code. The request — written in the
        // handler, or in the one function it hands the code to — stands
        // …outside every block that gives other texts up, and, where the
        // test opens a block of its own, inside the branch it lets through.
        // Read in the body of the handler, its head left out: a name the
        // head carries is no call.
        $head = (int) strpos($paste, "\n");
        $body = substr($paste, $head + 1);
        Assert::assertIsString($body);
        $asks = self::offsets($body, "'extract'");
        foreach (self::functions($script) as $function) {
            if ($function['declared'] && 'onPatternPaste' !== $function['name'] && str_contains($function['body'], "'extract'")) {
                $asks = [...$asks, ...self::offsets($body, $function['name'].'(')];
            }
        }
        $this->assertNotSame([], $asks, 'What looks like code is sent to the driver to be read.');
        // The test itself, or a name it was kept under.
        $tests = ['PASTE_CODE\.test\('];
        preg_match_all('/(\w+)\s*=[^;\n]*PASTE_CODE\.test\(/', $body, $kept);
        foreach ($kept[1] as $name) {
            $tests[] = '\b'.preg_quote($name, '/').'\b';
        }
        $exits = [];
        $guards = [];
        foreach (self::conditions($body) as [$condition, $from, $to, $else]) {
            if (1 !== preg_match('/(?:'.implode('|', $tests).')/', $condition, $found, \PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $branch = substr($body, $from, $to - $from);
            Assert::assertIsString($branch);
            if (!$else && 1 === preg_match('/^\s*return;?\s*$/D', $branch)) {
                $exits[] = [$from, $to];

                continue;
            }
            $guards[] = [self::lets($condition, $found[0][1], \strlen($found[0][0])) !== $else, $from, $to];
        }
        foreach ($asks as $ask) {
            // Past every block that gives other texts up…
            $past = true;
            // …and, where there is none, inside a branch the test lets through.
            $inside = [] !== $exits;
            foreach ($exits as [, $shut]) {
                $past = $past && $ask >= $shut;
            }
            foreach ($guards as [$lets, $from, $to]) {
                $inside = $inside || ($lets && $from <= $ask && $ask < $to);
            }
            $this->assertTrue($past && $inside, 'Nothing is asked of the engine unless the pasted text looks like code.');
        }
        $this->assertStringContainsString('code:', $flow, 'The request carries the code.');
        $this->assertMatchesRegularExpression('/\bsend\(/', $flow, 'It takes the engine\'s own queue: on a cold page it starts the engine and shows the loader, as a run does.');
    }

    /**
     * The expression of the page, read by PCRE — it holds no lookaround
     * and no class but the ASCII ones, which both engines read alike —
     * against the texts of each kind. The opening tag of PHP, a preg_*
     * call, an attribute, an instantiation, filter_var() and a Laravel
     * helper are code that may carry a pattern: each asks the driver, and
     * nothing else does — a bare literal, prose, the name of a function
     * without a call, an interpolated string alone and the lookalike of
     * each signature are an ordinary paste.
     */
    #[Test]
    #[DataProvider('providePastedTexts')]
    public function test_only_a_text_that_may_carry_a_pattern_is_code(string $pasted, bool $code): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertSame(1, preg_match('/var PASTE_CODE = (\/.+?\/);/', $script, $found), 'The page declares what it reads as code.');
        $this->assertSame($code, 1 === preg_match($found[1], $pasted), $pasted.' is '.($code ? 'code that may carry a pattern' : 'an ordinary paste').'.');
    }

    /**
     * @return iterable<string, array{pasted: string, code: bool}>
     */
    public static function providePastedTexts(): iterable
    {
        $calls = [
            'the opening tag' => "<?php\n\$p = '/a/';",
            'a call, without the tag' => "preg_match('/^a-b+/', \$x);",
            'a call, spaces before the paren' => "preg_replace  ('/a/', 'b', \$s)",
            'an attribute with its alias' => "#[Assert\\Regex('/x/')]",
            'an attribute, fully qualified' => "#[\\Assert\\Regex('/x/')]",
            'an attribute, a space in the brackets' => "#[  Assert\\Regex('/x/')]",
            'the class, imported' => "new Regex('/a/')",
            'the class, qualified' => "new \\Regex('/a/')",
            'its iterator' => "new RegexIterator(new ArrayIterator([]), '/a/')",
            'filter_var' => 'filter_var($email, FILTER_VALIDATE_EMAIL)',
            'Laravel Preg' => "Preg::match('/a/', \$s)",
            'Laravel Str' => "Str::is('/a/', \$x)",
            'the Strings helper' => 'Strings::trim($s)',
            'the facade, statically' => 'Regex::create()',
        ];
        foreach ($calls as $label => $pasted) {
            yield $label => ['pasted' => $pasted, 'code' => true];
        }

        $plain = [
            'a bare literal' => "'/^a-b+\$/'",
            'the name of a function, no call' => 'the preg_match function',
            'prose' => 'hello world',
            'an interpolated string alone' => '"/a{$v}b/"',
            'a lookalike of preg_' => 'pregx_match($a)',
            'a lookalike of the class' => "new Regexes('/a/')",
            'a lookalike of filter_var' => 'filter_variable($x)',
            'a lookalike of Str::' => 'Stray::foo($x)',
            'a validation rule of Laravel' => "'regex:/^a/'",
            'another tag that starts with php' => '<?xml version="1.0"?>',
        ];
        foreach ($plain as $label => $pasted) {
            yield $label => ['pasted' => $pasted, 'code' => false];
        }
    }

    #[Test]
    public function test_the_first_pattern_takes_the_field_only_while_it_holds_the_pasted_text(): void
    {
        $script = self::source(self::SCRIPT);
        $answer = self::answer($script);

        $this->assertNotSame('', $answer, 'The page reads the driver\'s answer to the paste.');
        // The field is compared with the text that was pasted, to hold it
        // still or to have moved — either way the comparison is made.
        $this->assertSame(1, preg_match('/el\.pattern\.value !== ([\w.]+)/', $answer, $guard), 'The field must still hold exactly the text that was pasted: an edit since the paste is the case the reading stands down for.');
        $this->assertStringContainsString('if (!paste || paste.text !== request.code || el.pattern.value !== '.$guard[1].') {', $answer, 'Inverted, the guard would replace an unchanged field and leave an edited one: the direction is pinned.');
        $this->assertStringContainsString('patterns[0]', $answer, 'The first pattern the driver read takes the field.');
        $checked = strpos($answer, $guard[0]);
        $taken = strpos($answer, 'el.pattern.value = ');
        $this->assertNotFalse($checked);
        $this->assertNotFalse($taken);
        $this->assertLessThan($taken, $checked, 'Only once the field was found unchanged: a field edited since the paste is left alone.');
        // What the reading of the paste touches, one call deep: the text
        // field is not written there.
        $this->assertStringNotContainsString('el.subject.value = ', self::answer($script, 1), 'The field of the text is not touched.');
    }

    #[Test]
    public function test_the_paste_line_says_what_was_read_and_offers_undo(): void
    {
        $xpath = self::include();
        $notice = '//div[@id="pg-paste-notice"]';

        $this->assertSame(1, self::nodes($xpath, $notice), 'One line for the paste.');
        $this->assertSame(1, self::nodes($xpath, $notice.'//button[normalize-space(.)="Undo"]'), 'With its Undo.');

        $script = self::source(self::SCRIPT);
        $this->assertStringContainsString("'Pattern read from the pasted PHP code.'", $script, 'The line says that a pattern was read.');
        $this->assertStringContainsString("'No pattern found in the pasted code: pasted as written.'", $script, 'And, when nothing was, that the text stays as pasted.');

        // The sentence is said by the page's own live line and by the
        // status line, as every answer of the engine is. The notice itself
        // is no live region: a region shown after one wrote in it does not
        // always say what it holds, and this one holds commands.
        $this->assertSame(0, self::nodes($xpath, $notice.'[@role="status"]'), 'The line of the paste is no live region of its own.');
        $this->assertSame(0, self::nodes($xpath, $notice.'[@aria-live]'), 'Nor is it made one by aria-live.');
        $read = self::withoutComments(self::answer($script, 1));
        // Where the sentence is read from: its own words, the element that
        // shows it, or a name it was kept under.
        $sentence = '\x27(?:Pattern read from the pasted PHP code\.|No pattern found in the pasted code: pasted as written\.)\x27';
        $sources = [$sentence];
        foreach (self::names($script, 'pg-paste-text') as $name) {
            $sources[] = '\b'.preg_quote($name, '/').'\.textContent\b';
        }
        preg_match_all('/(?<![\w.])(\w+)\s*=[^\n;]*'.$sentence.'/', $read, $kept);
        foreach (array_unique($kept[1] ?? []) as $name) {
            $sources[] = '\b'.preg_quote($name, '/').'\b';
        }
        foreach (['announce', 'setStatus'] as $through) {
            $said = false;
            preg_match_all('/\b'.$through.'\(([^;\n]*)/', $read, $calls);
            foreach ($calls[1] as $argument) {
                $said = $said || 1 === preg_match('/(?:'.implode('|', $sources).')/', $argument);
            }
            $this->assertTrue($said, 'The sentence of a paste goes through '.$through.'(): said to the voice and written on the status line by the page, not by the region.');
        }

        // Undo puts the pasted text back — the very text the field was
        // compared with — and the page runs again. Its click writes the
        // field with that text; the handler is the button named Undo, or
        // one that handles the line of the paste, and it is no chip: a chip
        // is made once per pattern, inside a loop.
        $answer = self::answer($script);
        $this->assertSame(1, preg_match('/el\.pattern\.value (?:===|!==) ([\w.]+)/', $answer, $guard));
        $line = self::names($script, 'pg-paste-notice');
        $this->assertNotSame([], $line, 'The script holds the line of the paste.');
        $back = [];
        foreach (self::closures($script) as $closure) {
            if (!self::clickable($closure['line']) || !str_contains($closure['body'], 'el.pattern.value = ') || self::inALoop($script, $closure)) {
                continue;
            }
            $pasted = str_contains($closure['body'], 'el.pattern.value = '.$guard[1])
                || str_contains($closure['line'], "'Undo'")
                || self::mentions($closure['body'], $line);
            if ($pasted) {
                $back[] = $closure['body'];
            }
        }
        $this->assertNotSame([], $back, 'A click on Undo puts the pasted text back.');
        $this->assertMatchesRegularExpression(self::RUNS_AGAIN, self::flow($script, $back[0], 2), 'And the page runs again.');
    }

    /**
     * The live line says one message: the last one asked once the page has
     * been idle for a second. A paste asks for its sentence and, on the
     * same keystroke, for the run whose word comes within that second —
     * and stood in the place of the paste's: measured on the engine, « No
     * match » was said and the sentence of the paste never was. A
     * screen-reader user would not know the field no longer holds what
     * they pasted. The sentence is kept for the line, the next message it
     * says carries it, the paste's before what answers it, and it is
     * dropped once said.
     */
    #[Test]
    public function test_the_sentence_of_a_paste_is_still_said_when_a_run_answers_right_after_it(): void
    {
        $script = self::source(self::SCRIPT);
        $announcing = self::withoutComments(self::between($script, 'function announce(message) {', "\n  }\n"));

        // The message that lands on the line: the one write that is not
        // the emptying that precedes it.
        preg_match_all('/el\.live\.textContent = ([^;]+);/', $announcing, $writes);
        $landing = array_values(array_filter($writes[1], static fn (string $written): bool => "''" !== $written));
        $this->assertCount(1, $landing, 'One write puts a message on the live line.');
        // What lands is the sentence kept for a paste, then the message —
        // unless the message is that sentence, asked by no run since.
        $this->assertSame(1, preg_match('/^([\w$]+) && message !== \1 \? \1 \+ \x27 \x27 \+ message : message$/', $landing[0], $kept), 'The next message said carries the sentence kept for a paste, before it.');
        // …kept from empty, filled by the sentence of a paste alone, and
        // dropped by the write that said it.
        $this->assertMatchesRegularExpression('/^\s*var '.preg_quote($kept[1], '/')." = '';/m", self::withoutComments($script), 'Nothing is kept for the line before a paste.');
        $this->assertMatchesRegularExpression('/^\s*'.preg_quote($kept[1], '/').' = sentence;/m', self::withoutComments(self::between($script, 'function sayPaste(sentence) {', "\n  }\n")), 'The sentence of a paste is kept for the line.');
        $this->assertMatchesRegularExpression('/^\s*'.preg_quote($kept[1], '/')." = '';/m", $announcing, 'And dropped once said.');
    }

    /**
     * The write that puts a message on the live line waits 50 ms after the
     * line was cleared, and its handle was kept by none: an announcement
     * asked in that interval — a paste, whose sentence is kept for the line
     * — could not cancel it, and the stale write read the sentence kept for
     * the next one, joined it to the earlier message, and dropped it. Both
     * timers are cancelled by the next announcement.
     */
    #[Test]
    public function test_both_waits_of_an_announcement_are_cancelled_by_the_next_one(): void
    {
        $announcing = self::withoutComments(self::between(self::source(self::SCRIPT), 'function announce(message) {', "\n  }\n"));

        $this->assertGreaterThanOrEqual(2, substr_count($announcing, 'window.clearTimeout('), 'Two waits are cancelled: the one before the line is cleared, the one before it is written.');
        $this->assertSame(1, preg_match('/window\.clearTimeout\(announceTimer\);\s*window\.clearTimeout\(([\w$]+)\);/', $announcing, $write), 'The second is the write itself.');
        $this->assertMatchesRegularExpression('/'.$write[1].'\s*=\s*window\.setTimeout\(function \(\) \{\s*el\.live\.textContent = pasteSaid/', $announcing, 'And it is the handle of the write that is kept.');
    }

    /**
     * The reading of a paste may say something of the patterns it read: a
     * byte the code wrote bare reads as a code point under u once spelled
     * \xHH, and the answer says so under "notices". Taken by the run's
     * notices alone, it was written over by the sentence of the reading,
     * its announcement cancelled, and the analysis that followed cleared
     * it: the visitor never saw it. It is said in the line of the reading,
     * which stands while the field holds what the paste put there.
     */
    #[Test]
    public function test_what_the_reading_of_a_paste_notes_is_said_in_its_line(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));

        // The notes of the answer are kept with the paste…
        $reading = self::between($script, 'function onPasteRead(payload, request) {', "\n  }\n");
        $this->assertSame(1, preg_match('/paste\.notes = Array\.isArray\(payload\.notices\) \? payload\.notices\.filter\(/', $reading), 'The notices of the reading are kept with the paste.');
        $this->assertLessThan(strpos($reading, 'showPasteRead();'), strpos($reading, 'paste.notes = '), 'Before its line is written.');
        // …and its line says them after its own sentence, each time it is written.
        $line = self::between($script, 'function showPasteRead() {', "\n  }\n");
        $this->assertMatchesRegularExpression('/\x27Pattern read from the pasted PHP code\.\x27[^;]*;\s*if \(paste && paste\.notes\.length\) \{\s*([\w$]+) \+= \x27 \x27 \+ paste\.notes\.join\(\x27 \x27\);\s*\}\s*sayPaste\(\1\);/', $line, 'The line of the reading carries what the reading noted.');
        // A new paste starts with no note of the one before.
        $paste = self::between($script, 'function readPaste(pasted) {', "\n  }\n");
        $this->assertStringContainsString('paste = { text: pasted, patterns: [], notes: [] };', $paste);
    }

    /**
     * The sentence a paste keeps for the live line goes with its notice.
     * The field was edited past the paste before the line was idle to say
     * it: the notice went, the sentence stayed, and the count of the edit
     * that followed was said as read from the pasted code. The notice going
     * drops the sentence not said yet.
     */
    #[Test]
    public function test_the_sentence_of_a_paste_goes_with_its_notice(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));

        $announcing = self::between($script, 'function announce(message) {', "\n  }\n");
        $this->assertSame(1, preg_match('/el\.live\.textContent = ([\w$]+) && message !== \1 \?/', $announcing, $kept), 'The sentence kept for the line.');
        $hiding = self::between($script, 'function hidePaste() {', "\n  }\n");
        $this->assertMatchesRegularExpression('/^\s*'.preg_quote($kept[1], '/')." = '';/m", $hiding, 'Is dropped when the notice of the paste goes.');
    }

    /**
     * The clipboard keeps the line endings of the code copied — a file
     * written on Windows ends its lines with CRLF —, and the field exposes
     * LF alone. The paste was kept and asked for with the clipboard's
     * endings: the field then never held « the pasted text », the reading
     * was dropped on arrival, and the first pattern never took the field.
     * The text of the clipboard is read with the field's endings before it
     * is kept, asked for or compared.
     */
    #[Test]
    public function test_the_pasted_text_is_read_with_the_line_endings_of_the_field(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));

        $pasting = self::between($script, 'function onPatternPaste(event) {', "\n  }\n");
        $normalised = '.replace(/\r\n?/g, \'\n\')';
        $this->assertSame(1, substr_count($pasting, $normalised), 'A carriage return, alone or before a line feed, is read as the field reads it: a line feed.');
        // …before the text is judged and kept.
        $this->assertLessThan(strpos($pasting, 'PASTE_CODE.test('), strpos($pasting, $normalised), 'Normalised before it is judged to be code.');
        $this->assertLessThan(strpos($pasting, 'readPaste('), strpos($pasting, $normalised), 'And before it is asked for.');
    }

    #[Test]
    public function test_several_patterns_become_chips_that_each_take_the_field(): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertMatchesRegularExpression('/\x27 patterns? found: \x27/', $script, '"3 patterns found:" says how many the driver read.');
        $answer = self::answer($script);
        $this->assertNotSame('', $answer, 'The page reads the driver\'s answer to the paste.');

        // A chip per pattern: a click, made once per pattern of a loop,
        // puts that pattern — the loop's own item, not the pasted text —
        // in the field.
        $flow = self::flow($script, $answer);
        $chips = [];
        foreach (self::closures($flow) as $closure) {
            $loop = self::loopOf($flow, $closure);
            if (null === $loop || !self::clickable($closure['line']) || !self::writesItem($loop['line'], $closure['body'])) {
                continue;
            }
            $chips[] = $closure['body'];
        }
        $this->assertNotSame([], $chips, 'A click on a chip puts that pattern in the field.');
        $this->assertMatchesRegularExpression(self::RUNS_AGAIN, self::flow($script, $chips[0], 2), 'And the page runs again.');
    }

    #[Test]
    public function test_a_paste_is_measured_once_a_pattern_was_read(): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertStringContainsString("track('code_pasted'", self::answer($script), 'The gesture is measured where the driver\'s answer is read.');
        $this->assertGreaterThan(0, preg_match_all('/track\(\x27code_pasted\x27, \{ shape: [^{};,]*\}\);/', $script), 'With the shape of the code, and nothing else.');
        $this->assertStringNotContainsString("track('code_pasted'", self::between($script, 'function onPatternPaste(event) {', "\n  }\n"), 'Not at the paste itself: a paste that yields no pattern sends nothing.');
        // The shape of the code: a preg_* call in it, or something else.
        $this->assertMatchesRegularExpression('/\? \x27preg\x27 : \x27other\x27/', $script, '"preg" when the pasted code holds a preg_* call, "other" otherwise.');
        $this->assertGreaterThanOrEqual(2, substr_count($script, 'preg_\w+'), 'A call preg_* is what the shape looks for, beside the signatures of the paste.');
    }

    /**
     * A paste asked for while the engine was busy waits for its turn. When
     * the turn comes and the field moved on since, it is dropped — and
     * only it: the analysis in waiting goes then, and the rest of the
     * queue after it. A drop that returned from the drain held everything:
     * the page stood nine seconds on the pattern before, its tree showing
     * it.
     */
    #[Test]
    public function test_a_paste_dropped_when_its_turn_comes_does_not_hold_the_queue(): void
    {
        $script = self::source(self::SCRIPT);
        $drain = self::withoutComments(self::between($script, 'function drain() {', "\n  }\n"));

        // The paste that waited is asked by the function that sends the
        // reading: its branch in the drain is the block that calls it.
        $asking = [];
        foreach (self::functions($script) as $function) {
            if ($function['declared'] && str_contains($function['body'], "'extract'") && 1 === preg_match('/\bsend\(/', $function['body'])) {
                $asking[] = preg_quote($function['name'], '/');
            }
        }
        $this->assertNotSame([], $asking, 'A function of the page asks the engine to read a paste.');
        $branch = null;
        foreach (self::conditions($drain) as [$condition, $from, $to, $else]) {
            $inside = substr($drain, $from, $to - $from);
            if (!$else && str_contains($condition, 'null') && 1 === preg_match('/\b(?:'.implode('|', $asking).')\(/', (string) $inside)) {
                $branch = [$to, (string) $inside];

                break;
            }
        }
        $this->assertNotNull($branch, 'The drain begins with the paste that waited.');
        [$shut, $inside] = $branch;
        $this->assertMatchesRegularExpression('/^\s*[\w.$]+ = null;/m', $inside, 'The paste that waited is let go, served or dropped.');

        // The drain returns from that branch only where the paste is served
        // — the field still holds what was pasted —, or after the analysis
        // in waiting was sent from the path of the drop.
        $served = [];
        foreach (self::conditions($inside) as [$condition, $from, $to]) {
            if (1 === preg_match('/el\.pattern\.value\s*===?|===?\s*el\.pattern\.value/', $condition)) {
                $served[] = [$from, $to];
            }
        }
        $this->assertNotSame([], $served, 'The paste is served only while the field still holds it.');
        preg_match_all('/^[ \t]*return\b/m', $inside, $returns, \PREG_OFFSET_CAPTURE);
        foreach ($returns[0] as $return) {
            $where = $return[1];
            $inServed = false;
            foreach ($served as [$from, $to]) {
                $inServed = $inServed || ($from <= $where && $where < $to);
            }
            $before = substr($inside, 0, $where);
            $sent = str_contains($before, 'pending = null') && 1 === preg_match('/\bsend\(/', $before);
            $this->assertTrue($inServed || $sent, 'A return of the drain stands only where the paste that waited is served, or after the analysis in waiting was sent: a dropped paste does not hold the queue.');
        }
        // And the analysis in waiting is served right after, whatever
        // became of the paste.
        $this->assertSame(1, preg_match('/\n    if \(pending\) \{/', substr($drain, $shut)), 'The analysis in waiting is served after the turn of the paste.');
    }

    /**
     * A request that failed is replayed once, then given up until its
     * input moves: its key counts the failures. The key of a reading reads
     * the code it asked for, so that a second paste is another request —
     * replayed once as the first was, where it was never replayed at all.
     */
    #[Test]
    public function test_each_paste_has_its_own_failure_count(): void
    {
        $script = self::source(self::SCRIPT);

        $key = self::withoutComments(self::between($script, 'function requestKey(request) {', "\n  }\n"));
        $this->assertMatchesRegularExpression('/\x27code\x27|request\.code\b/', $key, 'The key of a request reads the code it asked the engine to read.');
        $fail = self::withoutComments(self::between($script, 'function fail(request, reason) {', "\n  }\n"));
        $this->assertMatchesRegularExpression('/var key = requestKey\(request\);\s*failures\[key\] = \(failures\[key\] \|\| 0\) \+ 1;/', $fail, 'And the failures are counted under that key.');
        // …from zero at each paste: the same code pasted again after it failed
        // twice is a gesture of its own, replayed once as the first was.
        $reading = self::withoutComments(self::between($script, 'function readPaste(pasted) {', "\n  }\n"));
        $this->assertMatchesRegularExpression('/delete failures\[requestKey\(\{\s*type: \'extract\', code: pasted, version: chosen\s*\}\)\];/', $reading, 'A paste starts with a fresh retry budget.');
        // The count cleared is the one the request of this paste is counted
        // under: the request sent is the same object, field for field, so
        // its first failure is the first of a fresh count and is replayed.
        $this->assertSame(1, preg_match('/delete failures\[requestKey\((\{[^}]*\})\)\];/', $reading, $cleared));
        $this->assertSame(1, preg_match_all('/\bsend\((\{[^}]*\})\);/', $reading, $sent));
        $this->assertSame([$cleared[1]], \array_unique($sent[1]), 'The request sent is the one whose count was cleared.');
        $this->assertLessThan(strpos($reading, 'send('), strpos($reading, 'delete failures['), 'And the count is cleared before it is sent.');
    }

    /**
     * The code that handles the driver's answer to a paste: the branch of
     * the engine's answers that hands it to the functions that read it,
     * and those functions — the reading of a paste is a function of its
     * own — with what they call, that depth deep.
     */
    private static function answer(string $script, int $depth = 2): string
    {
        $found = '';
        foreach (self::functions($script) as $function) {
            if (str_contains($function['line'], 'function onMessage(')) {
                $branch = strpos($function['body'], "request.type === 'extract'");
                if (false !== $branch) {
                    $found .= self::between(substr($function['body'], $branch), "request.type === 'extract'", "\n    }");
                }
            } elseif (str_contains($function['body'], '.extract')) {
                $found .= "\n".$function['body'];
            }
        }

        return self::flow($script, $found, $depth);
    }

    /**
     * Whether a line registers a click: a listener of the page's, or a
     * button its toolButton() makes.
     */
    private static function clickable(string $line): bool
    {
        return str_contains($line, "'click',") || str_contains($line, 'toolButton(');
    }

    /**
     * Whether a text names one of the names given.
     *
     * @param list<string> $names
     */
    private static function mentions(string $text, array $names): bool
    {
        foreach ($names as $name) {
            if (str_contains($text, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The names the script gives an element the selector of which names a
     * token — a key of its `el` map, or a variable of its own — so that a
     * test names no name.
     *
     * @return list<string>
     */
    private static function names(string $script, string $token): array
    {
        $needle = preg_quote($token, '/').'(?![\w-])';
        preg_match_all('/(\w+): (?:Array\.prototype\.slice\.call\()?root\.querySelector(?:All)?\(\x27[^\x27]*'.$needle.'[^\x27]*\x27\)/', $script, $inMap);
        preg_match_all('/var (\w+) = (?:root\.)?querySelector(?:All)?\(\x27[^\x27]*'.$needle.'[^\x27]*\x27\)/', $script, $alone);

        return array_values(array_unique([...$inMap[1], ...$alone[1]]));
    }

    private static function include(): \DOMXPath
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"?><body>'.self::markup(self::source(self::INCLUDE)).'</body>', \LIBXML_NOERROR | \LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($document);
    }

    /**
     * The include without its Liquid comments: what the page shows, not
     * what its author noted.
     */
    private static function markup(string $include): string
    {
        return (string) preg_replace('/\{%-?\s*comment\s*-?%\}.*?\{%-?\s*endcomment\s*-?%\}/s', '', $include);
    }

    private static function nodes(\DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);
        Assert::assertNotFalse($nodes, $query);

        return $nodes->length;
    }

    /**
     * A text of the script without its comments: what a reader is told in
     * a comment is not what the page does. Strings and literals of
     * expressions are left as they are — a quote inside a literal is no
     * string —, and so are the lines: a text reads the same without its
     * comments.
     */
    private static function withoutComments(string $code): string
    {
        $out = '';
        $length = \strlen($code);
        $last = '';
        for ($i = 0; $i < $length; $i++) {
            $character = $code[$i];
            $next = $i + 1 < $length ? $code[$i + 1] : '';
            if ("'" === $character || '"' === $character || '`' === $character) {
                $end = self::pastString($code, $i, $character);
            } elseif ('/' === $character && '/' === $next) {
                $end = strpos($code, "\n", $i);
                if (false === $end) {
                    break;
                }
                $i = $end - 1;

                continue;
            } elseif ('/' === $character && '*' === $next) {
                $end = strpos($code, '*/', $i + 2);
                if (false === $end) {
                    break;
                }
                $out .= str_repeat("\n", substr_count($code, "\n", $i, $end + 2 - $i));
                $i = $end + 1;

                continue;
            } elseif ('/' === $character && self::opensLiteral($last, $out)) {
                $end = self::pastLiteral($code, $i);
            } else {
                $out .= $character;
                if (' ' !== $character && "\t" !== $character && "\n" !== $character && "\r" !== $character) {
                    $last = $character;
                }

                continue;
            }
            // A string or a literal, copied whole.
            $out .= substr($code, $i, $end - $i);
            $i = $end - 1;
            $last = $character;
        }

        return $out;
    }

    /**
     * Where a string that opens at a position ends: after its closing
     * quote — an escaped one is no close.
     */
    private static function pastString(string $code, int $at, string $quote): int
    {
        $length = \strlen($code);
        for ($i = $at + 1; $i < $length; $i++) {
            if ('\\' === $code[$i]) {
                $i++;
            } elseif ($quote === $code[$i]) {
                return $i + 1;
            }
        }

        return $length;
    }

    /**
     * Where a literal of an expression that opens at a position ends:
     * after its closing slash — one inside a class of characters, or an
     * escaped one, is no close.
     */
    private static function pastLiteral(string $code, int $at): int
    {
        $length = \strlen($code);
        $class = false;
        for ($i = $at + 1; $i < $length; $i++) {
            if ('\\' === $code[$i]) {
                $i++;
            } elseif ('[' === $code[$i]) {
                $class = true;
            } elseif (']' === $code[$i]) {
                $class = false;
            } elseif ('/' === $code[$i] && !$class) {
                return $i + 1;
            }
        }

        return $length;
    }

    /**
     * Whether a slash after what was written opens a literal of an
     * expression rather than a division: after what an operand follows, or
     * after a word an operand follows.
     */
    private static function opensLiteral(string $last, string $written): bool
    {
        if ('' === $last || str_contains('([{:;,=!?&|+-*%^~<>', $last)) {
            return true;
        }

        return 1 === preg_match('/\b(?:return|typeof|case|in|of|instanceof|new|delete|void|do|else|yield)\s*$/', substr($written, -24));
    }

    private static function between(string $haystack, string $from, string $to): string
    {
        $start = strpos($haystack, $from);
        Assert::assertNotFalse($start, $from);
        $end = strpos($haystack, $to, $start + \strlen($from));

        return substr($haystack, $start, false === $end ? null : $end - $start);
    }

    /**
     * Every function the script hands to a call — a listener, a button's
     * action — with the line it stands on and the span it holds in the
     * text: a handler is found by what it is written on, whatever it is
     * called. The outermost first, then those it holds.
     *
     * @return list<array{line: string, body: string, at: int, end: int}>
     */
    private static function closures(string $code): array
    {
        $found = [];
        // A body may be empty: the closing line then follows the head at
        // once, and swallows nothing of what comes next.
        Assert::assertNotFalse(preg_match_all('/^([ ]+)([^\n]*?\bfunction \([^)]*\) \{)\n((?:(.*?)\n)??)\1\}/ms', $code, $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE));

        foreach ($matches as $match) {
            $at = $match[0][1];
            $inside = $at + \strlen($match[1][0]) + \strlen($match[2][0]) + 1;
            $found[] = ['line' => $match[2][0], 'body' => $match[3][0], 'at' => $at, 'end' => $at + \strlen($match[0][0])];
            foreach (self::closures($match[3][0]) as $inner) {
                $inner['at'] += $inside;
                $inner['end'] += $inside;
                $found[] = $inner;
            }
        }

        return $found;
    }

    /**
     * Whether a function of the code stands inside one that loops — over
     * the patterns the driver read, for a chip.
     *
     * @param array{line: string, body: string, at: int, end: int} $closure
     */
    private static function inALoop(string $code, array $closure): bool
    {
        return null !== self::loopOf($code, $closure);
    }

    /**
     * The loop a function of the code stands in — the nearest that holds
     * it — or null.
     *
     * @param array{line: string, body: string, at: int, end: int} $closure
     *
     * @return array{line: string, body: string, at: int, end: int}|null
     */
    private static function loopOf(string $code, array $closure): ?array
    {
        $nearest = null;
        foreach (self::closures($code) as $other) {
            if ($other['at'] <= $closure['at'] && $closure['end'] <= $other['end'] && ($other['at'] !== $closure['at'] || $other['end'] !== $closure['end']) && 1 === preg_match('/\.(?:forEach|map)\(|\bfor \(/', $other['line'])) {
                if (null === $nearest || $nearest['at'] <= $other['at']) {
                    $nearest = $other;
                }
            }
        }

        return $nearest;
    }

    /**
     * Whether a handler writes the field with the item its loop holds —
     * the callback's own argument, or an element reached through an index.
     */
    private static function writesItem(string $loop, string $body): bool
    {
        if (1 === preg_match('/\.(?:forEach|map)\((?:function \((\w*)\)|\((\w*)\) =>)/', $loop, $each)) {
            // The callback's argument, in either form of callback.
            $item = '' !== $each[1] ? $each[1] : (string) ($each[2] ?? '');
            Assert::assertIsString($item);

            return '' !== $item && 1 === preg_match('/el\.pattern\.value = '.preg_quote($item, '/').';/', $body);
        }

        return 1 === preg_match('/el\.pattern\.value = [\w$]+(?:\.[\w$]+)*\[[^\]]+\];/', $body);
    }

    /**
     * Where a text is written: the offset of each of its occurrences.
     *
     * @return list<int>
     */
    private static function offsets(string $text, string $needle): array
    {
        $found = [];
        $offset = 0;
        while (false !== ($at = strpos($text, $needle, $offset))) {
            $found[] = $at;
            $offset = $at + 1;
        }

        return $found;
    }

    /**
     * The blocks a condition opens, and their else: the condition, where
     * the branch opens and shuts, and whether it is the else.
     *
     * @return list<array{string, int, int, bool}>
     */
    private static function conditions(string $code): array
    {
        $found = [];
        if (preg_match_all('/^([ ]*)(?:\} else )?if \(([^\n]*)\) \{$/m', $code, $ifs, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE)) {
            foreach ($ifs as $if) {
                $close = "\n".$if[1][0].'}';
                $opens = $if[0][1] + \strlen($if[0][0]);
                $shut = strpos($code, $close, $opens);
                if (false === $shut) {
                    continue;
                }
                $found[] = [$if[2][0], $opens, $shut, false];
                if (strpos($code, $close.' else {', $shut) === $shut) {
                    $elseShut = strpos($code, $close, $shut + \strlen($close));
                    if (false !== $elseShut) {
                        $found[] = [$if[2][0], $shut + \strlen($close.' else {'), $elseShut, true];
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Whether a test on a word, as written, lets its own branch through:
     * it is negated before the word (`!flags`, `verdict !== 'equivalent'`),
     * or compared to the other value after it (`printable === false`).
     */
    private static function lets(string $text, int $at, int $length): bool
    {
        $before = substr($text, 0, $at);
        $after = substr($text, $at + $length);
        Assert::assertIsString($before);
        Assert::assertIsString($after);
        if (1 === preg_match('/(?:!==?|(?<![!=])!(?!=))\s*[\w$.]*\s*\(*\s*$/', $before)) {
            return false;
        }
        if (1 === preg_match('/^\s*([!=]==?)\s*(true|false)\b/i', $after, $compared)) {
            $equal = str_starts_with($compared[1], '==');

            return $equal === (0 === strcasecmp($compared[2], 'true'));
        }

        return true;
    }

    /**
     * Every function of the script: those it hands to calls, and those it
     * declares — by name, then.
     *
     * @return list<array{name: string, line: string, body: string, declared: bool}>
     */
    private static function functions(string $script): array
    {
        $pieces = [];
        foreach (self::closures($script) as $closure) {
            $pieces[] = ['name' => '', 'line' => $closure['line'], 'body' => $closure['body'], 'declared' => false];
        }
        // A body may be empty.
        Assert::assertNotFalse(preg_match_all('/^  ((?:async )?function (\w+)\([^)]*\) \{)\n((?:(.*?)\n)??)  \}\n/ms', $script, $declared, \PREG_SET_ORDER));
        foreach ($declared as $match) {
            $pieces[] = ['name' => $match[2], 'line' => $match[1], 'body' => $match[3], 'declared' => true];
        }

        return $pieces;
    }

    /**
     * A piece of the script, with the functions it calls by name, that
     * depth deep: the handlers of this page delegate. A body may be empty.
     */
    private static function flow(string $script, string $code, int $depth = 1): string
    {
        if ($depth < 1) {
            return $code;
        }
        preg_match_all('/\b([A-Za-z_$][\w$]*)\(/', $code, $calls);
        $bodies = [];
        foreach (array_unique($calls[1]) as $name) {
            if (1 === preg_match('/^  (?:async )?function '.preg_quote($name, '/').'\([^)]*\) \{\n((?:(.*?)\n)??)  \}\n/ms', $script, $function)) {
                $bodies[] = $function[1];
            }
        }
        foreach ($bodies as $body) {
            $code .= "\n".self::flow($script, $body, $depth - 1);
        }

        return $code;
    }

    private static function source(string $path): string
    {
        return (string) file_get_contents($path);
    }
}
