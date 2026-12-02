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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The function the visitor writes. The playground ran preg_match_all()
 * alone; it now runs the preg_* function chosen in the pattern row, with
 * the flags ticked for it, and shows under the count of occurrences what
 * PHP returned. The tests read the include, the script and the stylesheet
 * as the page ships them.
 */
#[Group('documentation')]
final class PlaygroundCallPanelTest extends TestCase
{
    private const INCLUDE = PlaygroundDriver::ROOT.'/docs/_includes/playground.html';
    private const SCRIPT = PlaygroundDriver::ROOT.'/docs/assets/js/playground.js';
    private const STYLESHEET = PlaygroundDriver::ROOT.'/docs/assets/css/main.scss';
    private const REDESIGN = PlaygroundDriver::ROOT.'/docs/_sass/redesign-playground.scss';

    /**
     * The five functions PHP has for a pattern, in the order the selector
     * offers them. The second is the one the page always ran.
     */
    private const FUNCTIONS = ['preg_match', 'preg_match_all', 'preg_replace', 'preg_split', 'preg_grep'];

    /**
     * The flags each function takes, as PHP does: the driver's table.
     */
    private const FLAGS = [
        'preg_match' => ['PREG_OFFSET_CAPTURE', 'PREG_UNMATCHED_AS_NULL'],
        'preg_match_all' => ['PREG_OFFSET_CAPTURE', 'PREG_UNMATCHED_AS_NULL', 'PREG_PATTERN_ORDER', 'PREG_SET_ORDER'],
        'preg_replace' => [],
        'preg_split' => ['PREG_SPLIT_NO_EMPTY', 'PREG_SPLIT_DELIM_CAPTURE', 'PREG_SPLIT_OFFSET_CAPTURE'],
        'preg_grep' => ['PREG_GREP_INVERT'],
    ];

    /**
     * Ticked from the first visit: what the field showed before the
     * selector, and nothing for the three other functions.
     */
    private const PRESSED = [
        'preg_match' => ['PREG_OFFSET_CAPTURE', 'PREG_UNMATCHED_AS_NULL'],
        'preg_match_all' => ['PREG_OFFSET_CAPTURE', 'PREG_UNMATCHED_AS_NULL', 'PREG_SET_ORDER'],
        'preg_replace' => [],
        'preg_split' => [],
        'preg_grep' => [],
    ];

    #[Test]
    public function test_the_function_selector_offers_the_five_functions_and_opens_on_match_all(): void
    {
        $xpath = self::include();

        $this->assertSame(1, self::nodes($xpath, '//select[@id="pg-function"]'), 'One selector.');
        $this->assertSame(1, self::nodes($xpath, self::byClass('pg-controls').'/select[@id="pg-function"]'), 'It stands in the row that chooses the PHP version.');
        $this->assertSame(1, self::nodes($xpath, '//label[@for="pg-function"]'), 'Named for a voice.');

        $seen = [];
        $options = $xpath->query('//select[@id="pg-function"]/option');
        $this->assertNotFalse($options);
        foreach ($options as $option) {
            $this->assertInstanceOf(\DOMElement::class, $option);
            $seen[$option->getAttribute('value')] = trim((string) $option->textContent);
        }
        $this->assertSame(self::FUNCTIONS, array_keys($seen), 'The five functions, in the order of the table.');
        foreach ($seen as $function => $words) {
            $this->assertSame($function.'()', $words, $function.' reads as the call it writes, its parentheses included.');
        }
        $this->assertSame(1, self::nodes($xpath, '//select[@id="pg-function"]/option[@value="preg_match_all"][@selected]'), 'A first visit runs preg_match_all(), as the page always did.');
    }

    #[Test]
    public function test_the_choice_of_function_is_remembered_under_its_own_key(): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertSame(1, preg_match('/var (\w+) = \x27playground-function\x27;/', $script, $key), 'The key is declared once, named as every key the page keeps.');
        $this->assertSame(1, preg_match_all('/localStorage\.getItem\('.$key[1].'\)/', $script), 'Read when the page opens.');
        $this->assertSame(1, preg_match_all('/localStorage\.setItem\('.$key[1].'\s*,/', $script), 'Written when the choice moves.');
    }

    #[Test]
    public function test_the_replacement_and_the_limit_are_fields_of_their_own_under_the_flags(): void
    {
        $xpath = self::include();

        // A field of several lines: a replacement may hold line breaks, as
        // PHP reads them, and an input strips them — pasted, or brought by
        // a link —, so the worker and "Copy as PHP" received one without
        // them (found on the real page).
        $this->assertSame(1, self::nodes($xpath, '//textarea[@id="pg-replacement"]'), 'One field for the replacement, of several lines.');
        $this->assertSame(0, self::nodes($xpath, '//input[@id="pg-replacement"]'), 'Never an input: it strips the line breaks of a replacement.');
        $this->assertSame(1, self::nodes($xpath, '//textarea[@id="pg-replacement"][@rows="1"]'), 'One line tall when empty, as the limit is.');
        $this->assertSame(1, self::nodes($xpath, '//label[@for="pg-replacement"]'), 'Named for a voice.');
        $this->assertSame(1, self::nodes($xpath, '//*'.self::has('pg-flags').'/following::*[@id="pg-replacement"]'), 'It stands under the row of the pattern\'s flags.');
        // …and it grows with its lines, as the pattern and the text do.
        $sized = false;
        foreach (self::names(self::source(self::SCRIPT), 'pg-replacement') as $name) {
            $sized = $sized || 1 === preg_match('/autosize\((?:[\w$]+\.)*'.$name.'\)/', self::source(self::SCRIPT));
        }
        $this->assertTrue($sized, 'The field is sized by its text: its lines are shown, never scrolled away.');

        $this->assertSame(1, self::nodes($xpath, '//input[@id="pg-limit"]'), 'One field for the limit.');
        $this->assertSame(1, self::nodes($xpath, '//label[@for="pg-limit"]'), 'Named for a voice.');
        $this->assertSame(1, self::nodes($xpath, '//input[@id="pg-limit"][@type="number"][@min="-1"]'), 'The limit counts from -1: no limit.');

        // The hint is shown, not a note of the author's: the include is
        // read without its comments.
        $this->assertStringContainsString('-1 or empty: no limit', self::markup(self::source(self::INCLUDE)), 'The limit says what -1 and an empty field mean.');
        $this->assertSame(1, self::nodes($xpath, '//input[@id="pg-limit"][@aria-describedby]'), 'And the hint is described to the field, as the counts are.');
        $described = $xpath->evaluate('string(//*[contains(concat(" ", normalize-space(//input[@id="pg-limit"]/@aria-describedby), " "), concat(" ", @id, " "))])');
        $this->assertIsString($described);
        $this->assertStringContainsString('-1 or empty: no limit', (string) $described, 'What describes the field is the hint.');

        $script = self::source(self::SCRIPT);
        $this->assertMatchesRegularExpression('/var REPLACEMENT_CAP = 2000;/', $script, 'The replacement has the cap the driver refuses past.');
        // A counter of its bytes, as the pattern and the text have: the
        // page's counter(), on the replacement's own field.
        $counted = false;
        foreach (self::names($script, 'pg-replacement') as $name) {
            $counted = $counted || 1 === preg_match('/counter\((?:[\w$]+\.)*'.$name.', [\w.$]+, REPLACEMENT_CAP\)/', $script);
        }
        $this->assertTrue($counted, 'And a counter of its bytes, as the pattern and the text have.');
    }

    #[Test]
    public function test_the_call_flags_are_chips_in_the_order_of_the_table(): void
    {
        $xpath = self::include();
        $group = '//div'.self::has('pg-call-flags');

        $this->assertSame(1, self::nodes($xpath, $group), 'One group holds the flags of the call.');
        $seen = [];
        $chips = $xpath->query($group.'//button'.self::has('pg-call-flag').'[@data-call-flag]');
        $this->assertNotFalse($chips);
        $this->assertGreaterThan(0, $chips->length, 'The group holds chips.');
        foreach ($chips as $chip) {
            $this->assertInstanceOf(\DOMElement::class, $chip);
            $flag = $chip->getAttribute('data-call-flag');
            $seen[] = $flag;
            $this->assertSame('button', $chip->getAttribute('type'), $flag.' is a button, never a submit.');
            $this->assertContains($chip->getAttribute('aria-pressed'), ['true', 'false'], $flag.' says whether it is pressed.');
            $this->assertStringContainsString($flag, $chip->getAttribute('aria-label').(string) $chip->textContent, $flag.' is named for a voice.');
        }

        $table = self::everyFlag();
        $shown = $seen;
        sort($shown);
        $this->assertSame($table, $shown, 'A chip per flag of the table, each once, and no other.');
        foreach (self::FLAGS as $function => $flags) {
            $this->assertSame($flags, array_values(array_intersect($seen, $flags)), 'The chips of '.$function.' read in the order of its row.');
        }
    }

    #[Test]
    public function test_the_flag_table_and_its_pressed_defaults_are_declared_per_function(): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertSame(1, preg_match('/var CALL_FUNCTIONS = \[([^\]]*)\];/', $script, $functions), 'The functions are a list of their own.');
        preg_match_all('/preg_\w+/', $functions[1], $names);
        $this->assertSame(self::FUNCTIONS, $names[0], 'The five, in the order of the selector.');

        // A row is found by its key, whatever the indentation or the layout
        // of the table: the key is followed by no other letter, so
        // preg_match is not the row of preg_match_all.
        $this->assertSame(1, preg_match('/var CALL_FLAGS = \{\n(.*?)\n[ \t]*\};/s', $script, $table), 'The flags are a table keyed by function.');
        foreach (self::FLAGS as $function => $flags) {
            $this->assertSame(1, preg_match('/(?<![\w$])\x27?'.preg_quote($function, '/').'\x27?: \[([^\]]*)\]/', $table[1], $row), $function.' has its row.');
            preg_match_all('/PREG_[A-Z_]+/', $row[1], $taken);
            $this->assertSame($flags, $taken[0], 'The flags '.$function.' takes, in the order the table lists them.');
        }
        // A flag two functions share (the two of preg_match, which
        // preg_match_all takes too) is written in each of their rows.
        preg_match_all('/PREG_[A-Z_]+/', $table[1], $every);
        $every = array_values(array_unique($every[0]));
        sort($every);
        $this->assertSame(self::everyFlag(), $every, 'No flag outside the table, and none of it missing.');

        // The state: per function, each of its flags pressed or not. What
        // the field showed before the selector stays ticked; the rest is
        // not.
        $this->assertSame(1, preg_match('/var callFlags = \{\n(.*?)\n[ \t]*\};/s', $script, $state), 'The state of the call flags is declared once, per function.');
        foreach (self::FLAGS as $function => $flags) {
            $this->assertSame(1, preg_match('/(?<![\w$])\x27?'.preg_quote($function, '/').'\x27?: \{([^}]*)\}/', $state[1], $row), $function.' keeps its own flags.');
            preg_match_all('/(PREG_[A-Z_]+): (true|false)/', $row[1], $pressed, \PREG_SET_ORDER);
            $expected = [];
            foreach ($flags as $flag) {
                $value = \in_array($flag, self::PRESSED[$function], true) ? 'true' : 'false';
                // With PREG_SET_ORDER a match is the whole of it, then its groups.
                $expected[] = [$flag.': '.$value, $flag, $value];
            }
            $this->assertSame($expected, $pressed, 'The flags of '.$function.' as a first visit finds them.');
        }

        // The choice lives in the memory of the page, for the visit: no
        // statement that touches the state goes near a storage of the
        // browser — a comment above it is not the statement.
        $touched = 0;
        foreach (self::statements($script, 'callFlags') as $statement) {
            $code = preg_replace('/^\s*\/\/.*$/m', '', $statement);
            Assert::assertIsString($code);
            if (1 !== preg_match('/\bcallFlags\b/', $code)) {
                continue;
            }
            $touched++;
            $this->assertDoesNotMatchRegularExpression('/localStorage|sessionStorage|indexedDB|cookie/', $code, 'The call flags are remembered for the visit, not stored.');
        }
        $this->assertGreaterThan(0, $touched, 'The state is the page\'s own.');
    }

    #[Test]
    public function test_the_call_controls_show_for_their_functions_only(): void
    {
        $script = self::source(self::SCRIPT);

        // The replacement is preg_replace()'s; the limit is its own and
        // preg_split()'s: the statement that hides or shows the field names
        // those functions, and no other.
        foreach ([['pg-replacement', ['preg_replace']], ['pg-limit', ['preg_replace', 'preg_split']]] as [$id, $functions]) {
            $names = self::names($script, $id);
            $this->assertNotSame([], $names, 'The script holds the field '.$id.'.');
            $shown = false;
            foreach ($names as $name) {
                foreach (self::statements($script, $name.'.hidden = ') as $statement) {
                    $said = [];
                    foreach (self::FUNCTIONS as $function) {
                        $said[] = \in_array($function, $functions, true) === str_contains($statement, "'".$function."'");
                    }
                    $shown = $shown || !\in_array(false, $said, true);
                }
            }
            $this->assertTrue($shown, $id.' is shown and hidden by the function chosen: '.implode(', ', $functions).', and no other.');
        }

        // The chips are those of the chosen function's row of the table.
        $rowDecides = false;
        foreach (self::statements($script, 'CALL_FLAGS[') as $statement) {
            $rowDecides = $rowDecides || str_contains($statement, '.hidden = ');
        }
        $this->assertTrue($rowDecides, 'The row of the chosen function decides which chips show.');
    }

    #[Test]
    public function test_the_call_block_stands_under_the_count_of_occurrences(): void
    {
        $xpath = self::include();
        $block = '//div'.self::has('pg-call');

        $this->assertSame(1, self::nodes($xpath, $block), 'One block holds the result of the call.');
        $this->assertSame(1, self::nodes($xpath, '//*[@id="pg-match-summary"]/following::div'.self::has('pg-call')), 'Under the count of occurrences, in the pane the visitor writes in.');
        $this->assertSame(1, self::nodes($xpath, $block.'//*[@id="pg-call-title"]'), 'Its title says which function answered.');
        $this->assertSame(1, self::nodes($xpath, $block.'//pre[@id="pg-call-dump"]'), 'And the dump has its place in a pre.');
    }

    /**
     * The head says what the search returned beside its title — int(2),
     * or false — for the two functions whose return is the count; the
     * others return what the block draws. The foot says where it ran,
     * once it ran to the end: a run that gave up says why in the status
     * line, not here.
     */
    #[Test]
    public function test_the_call_block_says_its_return_and_where_it_ran(): void
    {
        $xpath = self::include();
        $block = '//div'.self::has('pg-call');

        $this->assertSame(1, self::nodes($xpath, $block.'/div'.self::has('pg-call-head').'/*[@id="pg-call-title"]/following-sibling::*[1][self::span]'.self::has('pg-call-return').'[@hidden]'), 'The return value follows the title.');
        $this->assertSame(1, self::nodes($xpath, $block.'/p'.self::has('pg-call-foot').'[@hidden]'), 'The foot is the block\'s own, hidden until a call ran.');

        $script = self::source(self::SCRIPT);
        $render = self::between($script, 'function renderCall(payload) {', "\n  }\n");
        $this->assertStringContainsString("'int(' + call.count + ')'", $render, 'The count is what preg_match() and preg_match_all() return.');
        $this->assertStringContainsString("call.function === 'preg_match' || call.function === 'preg_match_all'", $render, 'Only for the two whose return is the count.');
        $this->assertStringContainsString('el.callFoot.hidden = !!gaveUp', $render, 'A run that gave up has no foot.');
        $this->assertStringContainsString("' in WebAssembly, in this browser'", $render, 'Where it ran, as it ran.');
    }

    #[Test]
    public function test_the_call_block_shows_what_the_function_returned(): void
    {
        $script = self::source(self::SCRIPT);
        $render = self::between($script, 'function renderCall(payload) {', "\n  }\n");
        // What the block draws may be a function of its own, as the marks
        // of the text are — and that function may hand the drawing on.
        $near = self::flow($script, $render);
        $flow = $near."\n".self::flow($script, $near);

        $this->assertSame(1, preg_match('/\x27What \x27 \+ [^\n;]*\+ \x27\(\) returns\x27/', $render), 'The title names the function that ran: "What preg_replace() returns".');
        $this->assertStringContainsString('pg-call-dump', $script, 'The script holds the pre of the dump.');
        $this->assertMatchesRegularExpression('/\.textContent = [^;\n]*\.dump\b/', $render, 'What PHP returned, as the driver printed it.');
        $this->assertStringContainsString("'pg-call-text'", $flow, 'preg_replace(): the text it returned.');
        $this->assertStringContainsString("'pg-call-pieces'", $flow, 'preg_split(): its pieces, as a list.');
        $this->assertStringContainsString("' shown of '", $flow, '"500 shown of N": how many pieces the block shows, of how many there are.');
        $this->assertStringContainsString('piecesShown', $flow);
        $this->assertStringContainsString('piecesTotal', $flow);
        $this->assertStringContainsString("' => '", $flow, 'preg_grep(): each element as "key => text", the keys PHP kept.');
        $this->assertStringContainsString('callError', $render, 'A refusal of the driver is read in this block.');
    }

    #[Test]
    public function test_the_summary_says_what_the_function_did(): void
    {
        $script = self::source(self::SCRIPT);
        $flow = self::withoutComments(self::flow($script, self::between($script, 'function renderCall(payload) {', "\n  }\n")));

        $this->assertStringContainsString("'1 match'", $flow, 'preg_match(): the first occurrence alone.');
        $this->assertMatchesRegularExpression('/\x27 matches\x27/', $flow, 'preg_match_all(): how many.');
        $this->assertMatchesRegularExpression('/\x27 replacements?\x27/', $flow, 'preg_replace(): how many it replaced.');
        $this->assertMatchesRegularExpression('/\x27 pieces?\x27/', $flow, 'preg_split(): how many pieces.');
        $this->assertMatchesRegularExpression('/\x27 lines?\x27/', $flow, 'preg_grep(): how many lines it kept.');
        $this->assertStringContainsString("' of '", $flow, 'And of how many: "2 of 3 lines".');
        // Each in the words of its own function: written where that
        // function is named, never where another is — a count said in the
        // words of another function would read as what it is not.
        foreach (['preg_match' => ['1 match'], 'preg_match_all' => [' matches'], 'preg_replace' => [' replacement', ' replacements'], 'preg_split' => [' piece', ' pieces'], 'preg_grep' => [' of ', ' line', ' lines']] as $function => $words) {
            foreach ($words as $word) {
                $this->assertTrue(self::decidedBy($flow, $function, $word), '"'.$word.'" is said where '.$function.' is.');
            }
        }

        // When the sets shown are capped, the empties are counted among the
        // first N shown, and said so: never "500 empty" beside a total that
        // counts sets that are not there. The two branches that count
        // empties among the sets: a replacement's and a split's.
        foreach (['preg_replace' => ' replacements', 'preg_split' => ' pieces'] as $function => $words) {
            $counted = false;
            foreach (self::slices($flow, "case '".$function."':", 'break;') as $branch) {
                if (!str_contains($branch, $words) || [] === self::empties($branch)) {
                    continue;
                }
                $counted = true;
                self::assertCountedOfTheFirst($branch, $function);
            }
            $this->assertTrue($counted, $function.' counts the empty sets in a branch of its own.');
        }
    }

    /**
     * The diagnostics say why a run the engine gave up on returned nothing.
     * The page ran preg_match_all() alone; it now runs the function the
     * visitor chose, and a visitor who chose preg_split() reads that
     * preg_split() returned false — not preg_match_all(), which they never
     * asked for. What came back is the driver's own measure: false, NULL
     * or an empty array, as the function and the PHP version return it.
     */
    #[Test]
    public function test_the_diagnostics_name_the_function_of_the_run_when_the_engine_gives_up(): void
    {
        $script = self::source(self::SCRIPT);
        $diagnostics = self::withoutComments(self::between($script, 'function renderErrors(payload) {', "\n  }\n"));
        $this->assertStringContainsString("'pg-diag-message', gaveUpSentence(payload)));", $diagnostics, 'The diagnostics say what became of the call, in a function of its own.');
        $diagnostics = self::withoutComments(self::between($script, 'function gaveUpSentence(payload) {', "\n  }\n"));

        // No function is written in the sentence: the page runs five.
        $this->assertStringNotContainsString("'preg_match_all() returned false: '", $diagnostics, 'The sentence is not written for preg_match_all() alone.');
        // The sentence is built from the call the driver answered: its
        // function, what it returned, and the engine's own words.
        $this->assertMatchesRegularExpression('/[\w$]+\.function \+ \x27\(\) \x27/', $diagnostics, 'It names the function of the run.');
        $this->assertMatchesRegularExpression('/[\w$]+\.matches\.error \+ \x27\.\x27/', $diagnostics, 'Then the engine\'s words.');
        $this->assertStringContainsString('.returned', $diagnostics, 'What came back is read from the call: the driver measured it, as the function and the PHP version return it.');
        // A call the driver did not answer — it refused it, and the block
        // says why — loses the run's function with it: measured, under
        // preg_replace() the diagnostics named preg_match_all(). The
        // function is then the field's, and the sentence says the call did
        // not run.
        $fallback = self::between($diagnostics, 'payload.call ||', ';');
        $this->assertMatchesRegularExpression('/\.value\b/', $fallback, 'The function of a run without its call is the one the field names.');
        $this->assertStringNotContainsString("'preg_match_all'", $fallback, 'Not one written in the sentence.');
        $this->assertStringContainsString('did not run', $diagnostics, 'And the call that did not run is said not to have.');
    }

    /**
     * The engine may give up on the search over the whole text after it
     * found occurrences, while the visitor's call answers with what it
     * acted on. The diagnostics then said « preg_match() returned false »
     * over a block that showed the match (found on the real page): the
     * sentence says what became of the call, and that the search gave up.
     */
    #[Test]
    public function test_the_diagnostics_say_what_became_of_the_call_when_the_engine_gave_up(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));

        $said = [];
        foreach (self::declared($script) as $function) {
            if (\str_contains($function['body'], 'matches.error') && \str_contains($function['body'], "'() did not run: '") && \str_contains($function['body'], "'; the search over the whole text gave up: '")) {
                $said[] = $function['body'];
            }
        }
        $this->assertCount(1, $said, 'One function of the page words what became of a run the engine gave up on.');
        $sentence = $said[0];

        // A call that was not asked did not run; one that returned nothing
        // says what it returned, read from the call's count and return.
        $this->assertStringContainsString('did not run: ', $sentence);
        $this->assertMatchesRegularExpression('/\.count === null\) \{[^}]*[\w$]+\.returned === \x27null\x27 \? \x27returned NULL\x27 : \x27returned false\x27/', $sentence, '« returned false » is said of a call that returned nothing alone, under its count.');
        $this->assertStringContainsString("'() did not run: '", $sentence);
        // …and one that answered says so: the error is the search's own.
        $this->assertStringContainsString("'; the search over the whole text gave up: '", $sentence);
    }

    /**
     * preg_grep() returns the lines it kept before the engine gave up,
     * with a PCRE error (measured): the search over the whole text says
     * nothing of it, and the page read the partial list as whole. The
     * block says the engine gave up on the way, the summary says the list
     * is not whole, and the status line carries the engine's word.
     */
    #[Test]
    public function test_the_block_says_when_the_engine_gave_up_on_the_way_of_a_grep(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));
        $flow = self::flow($script, self::between($script, 'function renderCall(payload) {', "\n  }\n"));

        // The engine's word is the call's own where the search over the whole text has none.
        $this->assertMatchesRegularExpression('/typeof ([\w$]+)\.error === \x27string\x27 \? \1\.error : null/', $flow, 'What the status line says is read from the call\'s error too.');
        $kept = self::between($script, 'function renderKept(call) {', "\n  }\n");
        $this->assertMatchesRegularExpression('/if \(call\.error\) \{/', $kept, 'Said under the list.');
        $this->assertStringContainsString("'pg-call-note'", $kept);
        $this->assertStringContainsString('then the engine gave up', $flow, 'And in the count of the lines kept.');
    }

    /**
     * A result may hold a byte that is no UTF-8 — a character a match
     * without u cut in two —: it comes spelled "\xHH". The block says it,
     * so the spelling is not taken for PHP's text.
     */
    #[Test]
    public function test_the_block_says_when_the_result_holds_a_byte_that_is_no_utf8(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));
        foreach (['function renderReplaced(call) {', 'function renderPieces(call) {'] as $head) {
            $renderer = self::between($script, $head, "\n  }\n");
            $this->assertMatchesRegularExpression('/if \(call\.spelled\) \{/', $renderer, $head.' says it.');
            $this->assertStringContainsString("'pg-call-note'", $renderer);
        }
    }

    /**
     * A mark is sized by the text of its set — and the text of a set that
     * cut a character is spelled, four units where PHP's byte was one:
     * sized so, one match underlined half the text (found on the real
     * page). The driver says how many units such a match takes, fourth in
     * its set, and the mark is sized by it.
     */
    #[Test]
    public function test_a_mark_is_sized_by_what_the_driver_says_a_cut_character_takes(): void
    {
        $marks = self::withoutComments(self::between(self::source(self::SCRIPT), 'function renderSubjectMarks(payload, subject) {', "\n  }\n"));

        $this->assertSame(1, preg_match('/end: ([\w$]+)\[2\] \+ \(\1\.length > 3 \? \1\[3\] : \1\[0\]\.length\)/', $marks), 'The units the driver gives come fourth, and size the mark when they are there.');
    }

    /**
     * A search over the whole text that failed on its way answers no sets,
     * and the visitor's call is answered all the same: the count beside the
     * text is the call's then — « 1 match » under preg_match() —, never «
     * PHP could not complete the match » over a block that shows the match.
     */
    #[Test]
    public function test_the_count_follows_the_call_when_the_search_answers_nothing(): void
    {
        $marks = self::withoutComments(self::between(self::source(self::SCRIPT), 'function renderSubjectMarks(payload, subject) {', "\n  }\n"));

        $this->assertMatchesRegularExpression('/if \(!([\w$]+) && ([\w$]+)\.engineError && \2\.call && typeof \2\.call\.count === \x27number\x27\) \{/', $marks, 'A call answered beside a search that answered nothing is counted.');
        $this->assertStringContainsString("'PHP could not complete the match'", $marks, 'And only a call that answered nothing leaves the sentence.');
    }

    #[Test]
    public function test_the_marks_follow_the_function_in_the_block_and_in_the_text(): void
    {
        $script = self::source(self::SCRIPT);
        $block = self::flow($script, self::between($script, 'function renderCall(payload) {', "\n  }\n"));
        $text = self::flow($script, self::between($script, 'function renderSubjectMarks(payload, subject) {', "\n  }\n"));

        $this->assertStringContainsString("'pg-mark-replaced'", $block, 'preg_replace(): the parts the block shows as replaced.');
        $this->assertStringContainsString("'pg-mark-separator'", $text, 'preg_split(): the separators, marked in the text.');
        $this->assertStringContainsString("'pg-mark-kept'", $text, 'preg_grep(): the lines kept, marked in the text.');

        // A mark the script writes is one the stylesheet draws.
        $stylesheet = self::source(self::STYLESHEET).self::source(self::REDESIGN);
        foreach (['pg-mark-replaced', 'pg-mark-separator', 'pg-mark-kept'] as $mark) {
            $this->assertSame(1, preg_match('/\.'.preg_quote($mark, '/').'\b[^{}]*\{/', $stylesheet), '.'.$mark.' has its rule.');
        }
    }

    /**
     * PHP gives up — preg_replace() returns null, preg_split() or
     * preg_grep() return false, when the engine spent its limit of
     * backtracking: the text, the pieces and the elements are null then.
     * Nothing is drawn of them and no occurrence is marked as one a
     * replacement wrote; and nothing throws on that path, for an exception
     * there left the page on « Replacing… »: the drain that asks for the
     * lint, the verdict and the open tab was never reached.
     */
    #[Test]
    public function test_nothing_is_drawn_of_what_php_gave_up_on(): void
    {
        $script = self::source(self::SCRIPT);

        // Each list is tested against null before what would throw on
        // null: the text before markSpans(), the pieces and the elements
        // before their loop.
        foreach ([['renderReplaced(call)', 'call.text', 'markSpans('], ['renderPieces(call)', 'call.pieces', '.forEach('], ['renderKept(call)', 'call.kept', '.forEach(']] as [$function, $list, $throws]) {
            $slice = self::between($script, 'function '.$function.' {', "\n  }\n");
            $bare = self::withoutComments($slice);
            // What would throw is in the function itself, or in a function
            // it hands the list to.
            $reached = strpos($bare, $throws);
            if (false === $reached) {
                preg_match_all('/\b(\w+)\(/', $bare, $calls);
                foreach (array_unique($calls[1]) as $name) {
                    $body = self::bodyOf($script, $name);
                    if (null !== $body && str_contains($body, $list) && str_contains($body, $throws)) {
                        $reached = strpos($bare, $name.'(');
                    }
                }
            }
            $this->assertNotFalse($reached, $function.' reaches '.$throws.', there or through what it calls.');
            $this->assertSame(1, preg_match(self::nullTest($list), $bare), $list.' is tested against null in '.$function.'.');
            // And the test guards it: an exit taken on null before it, or
            // a way in that null does not open.
            $guarded = false;
            foreach (self::deciders($bare, $reached) as $decider) {
                [$side, $condition] = explode(' ', $decider, 2);
                $guarded = $guarded || ('if' === $side && 1 === preg_match(self::holds($list), $condition))
                    || ('else' === $side && 1 === preg_match(self::isMissing($list), $condition));
            }
            preg_match_all('/^([ ]*)(if \(([^\n]*)\) \{)$/m', $bare, $exits, \PREG_OFFSET_CAPTURE);
            foreach ($exits[0] as $exit) {
                // The head of the block, from its condition to its brace;
                // what closes it stands at the indentation of its line.
                $head = (int) strpos($bare, '(', $exit[1]);
                $indent = \strlen($exit[0]) - \strlen(ltrim($exit[0], ' '));
                $opens = $exit[1] + \strlen($exit[0]);
                $shut = strpos($bare, "\n".str_repeat(' ', $indent).'}', $opens);
                $block = false === $shut ? '' : substr($bare, $opens, $shut - $opens);
                $condition = substr($exit[0], $head - $exit[1] + 1, -2);
                // …and the exit is the first line of the block, at its own depth: a return nested under another condition lets null through when that condition fails.
                $guarded = $guarded || ($exit[1] < $reached && 1 === preg_match(self::isMissing($list), $condition) && 1 === preg_match('/^'.str_repeat(' ', $indent + 2).'return;$/m', $block));
            }
            $this->assertTrue($guarded, $list.' is tested against null before what would throw in '.$function.', and nothing null goes past the test.');
        }

        // A replacement PHP gave up on wrote nothing: no occurrence is
        // marked as one it replaced. The count the marks stop at is decided
        // where the text is tested against null.
        $marks = self::withoutComments(self::between($script, 'function renderSubjectMarks(payload, subject) {', "\n  }\n"));
        $this->assertSame(1, preg_match('/\bi\s*<\s*(\w+)/', $marks, $count), 'The marks stop at a count.');
        $this->assertSame(1, preg_match(self::nullTest('call.text'), $marks, $test, \PREG_OFFSET_CAPTURE), 'The text of the replacement is tested against null where the text is marked.');
        $deciding = self::statementAt($marks, $test[0][1]);
        $this->assertMatchesRegularExpression('/(?<![\w$])'.$count[1].'(?![\w$])/', $deciding, 'And that test decides how many occurrences are marked.');
        $this->assertMatchesRegularExpression('/(?<![\d.])0\b(?![\d.])/', $deciding, 'With no text, that count is 0: no occurrence is marked as one a replacement wrote.');

        // Nothing of that path throws: the match branch takes no length of
        // a text PHP may not have returned and returns nothing of its own,
        // and the drain follows every answer.
        $answered = self::between($script, 'function onMessage(event) {', "\n  }\n");
        $branch = self::withoutComments(self::between($answered, "} else if (request.type === 'match') {", "} else if (request.type === 'lint') {"));
        $this->assertDoesNotMatchRegularExpression('/\bcall\.text\b\s*\)?\s*\.length/', $branch, 'No length is taken of the text of a call in the match branch: PHP may have returned none.');
        $this->assertDoesNotMatchRegularExpression('/^\s*return\b/m', $branch, 'The match branch returns nothing of its own: what follows an answer runs.');
        $this->assertMatchesRegularExpression('/\n {4}drain\(\);\s*$/', $answered, 'The drain is the last statement of the answers: it follows every one of them.');
    }

    #[Test]
    public function test_call_state_reads_the_four_controls(): void
    {
        $script = self::source(self::SCRIPT);
        $state = self::between($script, 'function callState() {', "\n  }\n");
        $reads = self::flow($script, $state);

        $at = -1;
        foreach (['function', 'flags', 'replacement', 'limit'] as $key) {
            $this->assertSame(1, preg_match('/(?<![\w$.])'.$key.':/', $state, $found, \PREG_OFFSET_CAPTURE), 'The state holds '.$key.'.');
            $this->assertGreaterThan($at, $found[0][1], 'The four keys read in the order the driver takes them.');
            $at = $found[0][1];
        }
        // Read from the field itself — its name alone would be said by the key.
        foreach (['pg-function' => 'the function', 'pg-replacement' => 'the replacement', 'pg-limit' => 'the limit'] as $selector => $what) {
            $read = false;
            foreach (self::names($script, $selector) as $name) {
                $read = $read || 1 === preg_match('/\bel\.'.$name.'\b|el\[\x27'.$name.'\x27\]/', $reads);
            }
            $this->assertTrue($read, 'The state reads '.$what.'.');
        }
        // The chips: read where they are pressed.
        $pressed = str_contains($state, 'callFlags') || str_contains($state, 'aria-pressed') || str_contains($state, 'data-call-flag');
        foreach (self::names($script, 'pg-call-flag') as $name) {
            $pressed = $pressed || str_contains($state, $name);
        }
        $this->assertTrue($pressed, 'The state reads the chips of the call flags.');
        // The limit is kept only as a safe integer of -1 at least — what
        // the engine reads and the copied script writes. A fraction, 1e21,
        // NaN (a text the number field still holds) or a number under -1
        // reads -1, as an empty field does. Read where the field is read:
        // in the state itself, or in a function of its own.
        $fields = array_map(static fn (string $name): string => preg_quote($name, '/'), self::names($script, 'pg-limit'));
        $computing = [$state];
        preg_match_all('/\b(\w+)\(/', $state, $calls);
        foreach (array_unique($calls[1]) as $name) {
            $body = self::bodyOf($script, $name);
            if (null !== $body && [] !== $fields && 1 === preg_match('/\bel\.(?:'.implode('|', $fields).')\b/', $body)) {
                $computing[] = $body;
            }
        }
        $limit = self::withoutComments(implode("\n", $computing));
        $this->assertMatchesRegularExpression('/Number\.isInteger\s*\(|Number\.isSafeInteger\s*\(/', $limit, 'An integer alone is kept as the limit.');
        $this->assertMatchesRegularExpression('/Number\.MAX_SAFE_INTEGER\b|Number\.isSafeInteger\s*\(|9007199254740991\b/', $limit, 'A safe integer alone: 1e21 reads -1.');
        $this->assertMatchesRegularExpression('/[<>]=?\s*-1\b|(?<![\d.])-1\b\s*[<>]=?|Math\.max\(\s*-1\b/', $limit, 'And -1 at least; anything else reads -1, as an empty field does.');
    }

    /**
     * Who reaches the block with a keyboard finds a stop at the dump and
     * at each list, and each is named for a voice: the dump by the title
     * of the block — the function that answered —, the lists by what they
     * hold.
     */
    #[Test]
    public function test_the_dump_and_the_lists_are_stops_of_the_keyboard_and_named(): void
    {
        $script = self::source(self::SCRIPT);
        $xpath = self::include();

        $this->assertSame(1, self::nodes($xpath, '//pre[@id="pg-call-dump"][@tabindex="0"]'), 'The dump is a stop of the keyboard.');
        // Named by the title of the block: by a reference to it, or by the
        // script, which sets the label from the title it writes.
        $referenced = 1 === self::nodes($xpath, '//pre[@id="pg-call-dump"][@aria-labelledby="pg-call-title"]');
        $render = self::withoutComments(self::between($script, 'function renderCall(payload) {', "\n  }\n"));
        $labelled = false;
        foreach (self::names($script, 'pg-call-title') as $title) {
            if (1 !== preg_match('/\b'.preg_quote($title, '/').'\.textContent\s*=\s*([^;]+);/', $render, $set)) {
                continue;
            }
            $words = trim($set[1]);
            foreach (self::names($script, 'pg-call-dump') as $dump) {
                if (1 !== preg_match('/\b'.preg_quote($dump, '/').'\.(?:setAttribute\(\s*\x27aria-label\x27\s*,\s*([^;]+)\)|ariaLabel\s*=\s*([^;]+))/', $render, $label)) {
                    continue;
                }
                $given = trim('' !== $label[1] ? $label[1] : ($label[2] ?? ''));
                $labelled = $labelled || $given === $words
                    || 1 === preg_match('/\b'.preg_quote($title, '/').'\.textContent\b/', $given)
                    || (1 === preg_match('/^\w+$/', $words) && 1 === preg_match('/(?<![\w$])'.preg_quote($words, '/').'(?![\w$])/', $given));
            }
        }
        $this->assertTrue($referenced || $labelled, 'The dump is named by the title of the block.');

        // The lists of what preg_split() and preg_grep() returned are stops
        // too, each named.
        foreach (['pg-call-pieces', 'pg-call-kept'] as $class) {
            $stop = false;
            foreach (self::declared($script) as $function) {
                if (1 !== preg_match('/(\w+)\s*=\s*text\(\x27ol\x27,\s*\x27'.$class.'\x27\)/', $function['body'], $list)) {
                    continue;
                }
                $list = preg_quote($list[1], '/');
                $body = self::withoutComments($function['body']);
                $stop = 1 === preg_match('/\b'.$list.'\.tabIndex\s*=\s*0\b|\b'.$list.'\.setAttribute\(\s*\x27tabindex\x27\s*,\s*\x270\x27\s*\)/', $body)
                    && 1 === preg_match('/\b'.$list.'\.(?:setAttribute\(\s*\x27aria-label\x27|setAttribute\(\s*\x27aria-labelledby\x27|ariaLabel\s*=|title\s*=)/', $body);
            }
            $this->assertTrue($stop, 'The list '.$class.' is a stop of the keyboard, and named.');
        }
    }

    #[Test]
    public function test_a_change_of_a_call_control_runs_again(): void
    {
        $script = self::source(self::SCRIPT);

        $chosen = self::handling($script, "addEventListener('change',", "track('function_changed'");
        $this->assertNotSame([], $chosen, 'Choosing a function is a measured gesture.');
        $this->assertGreaterThan(0, preg_match_all('/track\(\x27function_changed\x27, \{ function: [^{};,]*\}\);/', $script), 'With the function, and nothing else.');
        $this->assertMatchesRegularExpression('/\b(?:analyzeNow|schedule)\(\);/', self::flow($script, $chosen[0]), 'A change of function runs again.');

        $ticked = self::handling($script, "addEventListener('click',", 'data-call-flag');
        $this->assertNotSame([], $ticked, 'A chip of the call flags is a button.');
        $this->assertMatchesRegularExpression('/\b(?:analyzeNow|schedule)\(\);/', self::flow($script, $ticked[0]), 'A change of flag runs again.');

        foreach (['pg-replacement' => 'replacement', 'pg-limit' => 'limit'] as $id => $what) {
            $names = self::names($script, $id);
            $this->assertNotSame([], $names, 'The script holds the '.$what.' field.');
            $runs = false;
            $handlers = self::closures($script);
            foreach ($handlers as $closure) {
                if (self::listensTo($handlers, $closure, $names) && 1 === preg_match('/\b(?:analyzeNow|schedule)\(\);/', self::flow($script, $closure['body']))) {
                    $runs = true;
                }
            }
            $this->assertTrue($runs, 'A change of '.$what.' runs again.');
        }
    }

    /**
     * The two orders of preg_match_all() are one choice. PREG_SET_ORDER is
     * ticked from the first visit, and a click on PREG_PATTERN_ORDER ticked
     * both: PHP refuses them together, and « Copy as PHP » wrote the same
     * call. Ticking one order leaves the other; neither ticked is PHP's own
     * default, the pattern order.
     */
    #[Test]
    public function test_ticking_one_order_of_preg_match_all_leaves_the_other(): void
    {
        // The engine first: each order alone runs, both together are refused.
        $this->assertSame(2, preg_match_all('/a/', 'aa', $byPattern, \PREG_PATTERN_ORDER));
        $this->assertSame([['a', 'a']], $byPattern);
        $this->assertSame(2, preg_match_all('/a/', 'aa', $bySet, \PREG_SET_ORDER));
        $this->assertSame([['a'], ['a']], $bySet);
        $this->assertSame(2, preg_match_all('/a/', 'aa', $byDefault));
        $this->assertSame($byPattern, $byDefault, 'Neither order ticked is the pattern order.');
        $refused = null;

        try {
            self::matchAllUnder(\PREG_PATTERN_ORDER | \PREG_SET_ORDER);
        } catch (\ValueError $e) {
            $refused = $e->getMessage();
        }
        $this->assertSame('preg_match_all(): Argument #4 ($flags) must be a PREG_* constant', $refused);

        $script = self::withoutComments(self::source(self::SCRIPT));

        // Each order names the other as the flag it leaves.
        $this->assertSame(1, preg_match('/var ([\w$]+) = \{ PREG_PATTERN_ORDER: \x27PREG_SET_ORDER\x27, PREG_SET_ORDER: \x27PREG_PATTERN_ORDER\x27 \};/', $script, $table), 'The two orders are declared as leaving each other.');
        $exclusive = preg_quote($table[1], '/');

        // …and the chip that ticks one leaves the other, after its own flag turned.
        $toggle = self::between($script, 'function toggleCallFlag(flag) {', "\n  }\n");
        $this->assertMatchesRegularExpression('/pressed\[flag\] = pressed\[flag\] !== true;\s*if \(pressed\[flag\] && '.$exclusive.'\[flag\]\) \{\s*pressed\['.$exclusive.'\[flag\]\] = false;\s*\}/', $toggle, 'Ticking an order leaves the other; unticking one leaves both unticked.');
    }

    #[Test]
    public function test_the_request_key_and_the_fields_read_follow_the_call(): void
    {
        $script = self::source(self::SCRIPT);
        $key = self::between($script, 'function requestKey(request) {', "\n  }\n");
        $read = self::between($script, 'function fieldsRead(request) {', "\n  }\n");

        foreach (['function', 'flags', 'replacement', 'limit', 'with'] as $field) {
            $this->assertMatchesRegularExpression('/\.'.$field.'\b|\x27'.$field.'\x27/', $key, 'The request key reads '.$field.': a change of it is another request.');
            // Read, and compared: in one condition of the conjunction, what
            // the controls say stands against what was asked.
            $theirs = '/\brequest\.'.$field.'\b|request\[\x27'.$field.'\x27\]/';
            $controls = '/\b(?!request\b)[\w$]+\.'.$field.'\b|\bel\.|callState\(|linkState\(/';
            $compared = false;
            $conditions = preg_split('/&&|\|\||\n/', $read);
            Assert::assertNotFalse($conditions);
            foreach ($conditions as $condition) {
                $compared = $compared || (1 === preg_match($theirs, $condition) && 1 === preg_match('/[!=]==?/', $condition) && 1 === preg_match($controls, $condition));
            }
            $this->assertTrue($compared, 'The fields are read for '.$field.' too: an answer that moved under it is not drawn.');
        }
    }

    /**
     * preg_match_all() of /a/ on "aa" under a mask the analysis does not
     * fold: the engine's own answer to two orders at once.
     */
    private static function matchAllUnder(int $flags): int|false
    {
        return preg_match_all('/a/', 'aa', $matches, $flags);
    }

    /**
     * Every flag of the table, once, sorted: what the chips are, together.
     *
     * @return list<string>
     */
    private static function everyFlag(): array
    {
        $flags = [];
        foreach (self::FLAGS as $flagsOfOne) {
            $flags = [...$flags, ...$flagsOfOne];
        }
        $flags = array_values(array_unique($flags));
        sort($flags);

        return $flags;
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

    private static function has(string $class): string
    {
        return '[contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")]';
    }

    private static function byClass(string $class): string
    {
        return '//*'.self::has($class);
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
     * The names the script gives an element of the include — a key of its
     * `el` map, or a variable of its own — so that a test names no name.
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

    /**
     * Whether a closure registers an input or a change listener on a field
     * whose names are given: on the field itself, or on each of the fields
     * a loop lists — the page's own way of listening to its fields.
     *
     * @param list<array{line: string, body: string, at: int, end: int}> $handlers
     * @param array{line: string, body: string, at: int, end: int}       $closure
     * @param list<string>                                               $names
     */
    private static function listensTo(array $handlers, array $closure, array $names): bool
    {
        foreach ($names as $name) {
            foreach (["'input',", "'change',"] as $event) {
                if (str_contains($closure['line'], $name.'.addEventListener('.$event)) {
                    return true;
                }
            }
        }
        foreach ($handlers as $outer) {
            $holds = $outer['at'] <= $closure['at'] && $closure['end'] <= $outer['end'] && ($outer['at'] !== $closure['at'] || $outer['end'] !== $closure['end']);
            if (!$holds || 1 !== preg_match('/\.forEach\((?:function \(\w*\)|\(\w*\) =>) \{$/', $outer['line'])) {
                continue;
            }
            foreach ($names as $name) {
                if (1 === preg_match('/\b'.preg_quote($name, '/').'\s*[,\]]/', $outer['line'])) {
                    return true;
                }
            }
        }

        return false;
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
     * The bodies of the functions written on a line that holds the first
     * needle and whose body holds the second.
     *
     * @return list<string>
     */
    private static function handling(string $script, string $onLine, string $inBody): array
    {
        $bodies = [];
        foreach (self::closures($script) as $closure) {
            if (str_contains($closure['line'], $onLine) && str_contains($closure['body'], $inBody)) {
                $bodies[] = $closure['body'];
            }
        }

        return $bodies;
    }

    /**
     * The statements of the script a text stands in: each from where the
     * previous one ended to its own ";" — a statement may run over lines.
     *
     * @return list<string>
     */
    private static function statements(string $script, string $needle): array
    {
        $found = [];
        $offset = 0;
        while (false !== ($at = strpos($script, $needle, $offset))) {
            $found[] = self::statementAt($script, $at);
            $offset = $at + \strlen($needle);
        }

        return $found;
    }

    /**
     * The statement a position of a text stands in: from where the previous
     * one ended to its own ";".
     */
    private static function statementAt(string $text, int $at): string
    {
        $start = $at;
        for ($back = $at; $back > 0 && $at - $back < 300; $back--) {
            if (str_contains(';{}', $text[$back - 1])) {
                break;
            }
            $start = $back - 1;
        }
        $stop = strpos($text, ';', $at);
        $statement = substr($text, $start, (false === $stop ? min(\strlen($text), $at + 300) : $stop + 1) - $start);
        Assert::assertIsString($statement);

        return $statement;
    }

    /**
     * Every slice of a text that runs from one occurrence of a text to the
     * next of another.
     *
     * @return list<string>
     */
    private static function slices(string $text, string $from, string $to): array
    {
        $slices = [];
        $offset = 0;
        while (false !== ($start = strpos($text, $from, $offset))) {
            $end = strpos($text, $to, $start + \strlen($from));
            if (false === $end) {
                break;
            }
            $slices[] = substr($text, $start, $end - $start);
            $offset = $end + \strlen($to);
        }

        return $slices;
    }

    /**
     * What tests an expression against null: compared with null, read as
     * another type than a string, taken for what it holds — alone, under a
     * negation, or beside another condition — or asked of in a
     * conditional. A default given for it (`|| []`) is no test: what would
     * be drawn of the default is drawn all the same.
     */
    private static function nullTest(string $expression): string
    {
        $expression = preg_quote($expression, '/');

        return '/\b'.$expression.'\s*[!=]==?\s*null\b|typeof\s+'.$expression.'\s*[!=]==?\s*\x27(?:string|object)\x27|\(\s*!?\s*'.$expression.'\s*\)|(?<![\w$.])!\s*'.$expression.'\b|&&\s*'.$expression.'\b|(?<![\w$.])'.$expression.'\s*&&|(?<![\w$.])'.$expression.'\s*\?/';
    }

    /**
     * What says an expression is null — or missing, as a test of its type
     * says: a default given for it is no test, for what would be drawn of
     * the default is drawn all the same.
     */
    private static function isMissing(string $expression): string
    {
        $expression = preg_quote($expression, '/');

        return '/^\s*'.$expression.'\s*$|\b'.$expression.'\s*===?\s*null\b|typeof\s+'.$expression.'\s*[!=]==?\s*\x27(?:object|undefined)\x27|(?<![\w$.])!\s*'.$expression.'\b|\(\s*!\s*'.$expression.'\s*\)/';
    }

    /**
     * What says an expression is there — not null, a string.
     */
    private static function holds(string $expression): string
    {
        $expression = preg_quote($expression, '/');

        return '/^\s*'.$expression.'\s*$|\b'.$expression.'\s*!==?\s*null\b|\(\s*'.$expression.'\s*\)|&&\s*'.$expression.'\b|(?<![\w$.])'.$expression.'\s*&&|typeof\s+'.$expression.'\s*===?\s*\x27string\x27/';
    }

    /**
     * Asserts what a branch of the summary says of the empty sets when the
     * engine capped the sets it kept: their count is said « of the first
     * N », N the count shown — never bare beside a total that counts sets
     * that are not there. A statement that writes the count on the capped
     * side, or wherever it is not told from the uncapped side, carries the
     * qualifier; one that stands where the sets are not capped need not.
     */
    private static function assertCountedOfTheFirst(string $branch, string $function): void
    {
        Assert::assertMatchesRegularExpression('/shown\s*[<>]\s*(?:[\w$]+\.)*count\b|count\s*[<>]\s*(?:[\w$]+\.)*shown\b/', $branch, $function.' knows when the sets shown are capped.');
        // The names the cap was kept under.
        preg_match_all('/([\w$]+)\s*=\s*[^;\n]*(?:shown\s*<\s*(?:[\w$]+\.)*count\b|count\s*>\s*(?:[\w$]+\.)*shown\b)/', $branch, $kept);
        $capped = array_values(array_unique($kept[1] ?? []));
        $said = false;
        foreach (self::empties($branch) as $statement) {
            $at = strpos($branch, $statement);
            Assert::assertNotFalse($at);
            // The statement as the page runs it: a comment says nothing.
            $code = self::withoutComments($statement);
            $side = self::sideOf(self::deciders($branch, $at + strspn(substr($branch, $at), " \t\n")), $capped);
            // A statement may hold a conditional on the cap itself: it
            // then speaks for both sides.
            if (1 === preg_match('/'.self::capPattern($capped, true).'\s*\?/', $code)) {
                $side = 'cap';
            }
            $qualified = self::qualified($code, self::withoutComments($branch));
            if ('plain' !== $side) {
                Assert::assertTrue($qualified, $function.' says the empty sets "of the first N", N the count shown, wherever the sets shown may be capped — never their count bare beside a total that counts sets that are not there: '.trim($code));
            }
            $said = $said || ($qualified && 'plain' !== $side);
        }
        Assert::assertTrue($said, $function.' says the empty sets "of the first N", N the count shown, when the sets shown are capped.');
    }

    /**
     * The statements of a branch of the summary that write the count of the
     * empty sets into the line.
     *
     * @return list<string>
     */
    private static function empties(string $branch): array
    {
        $found = [];
        foreach (self::statements($branch, 'line +=') as $statement) {
            $code = self::withoutComments($statement);
            if (str_contains($code, 'line +=') && 1 === preg_match('/empty/i', $code)) {
                $found[] = $statement;
            }
        }

        return $found;
    }

    /**
     * Whether a statement says the count « of the first N », N the count
     * shown: in its own words, or through a name it kept the words under.
     */
    private static function qualified(string $statement, string $branch): bool
    {
        if (1 === preg_match('/of the first/', $statement) && 1 === preg_match('/\bshown\b/', $statement)) {
            return true;
        }
        preg_match_all('/\b[A-Za-z_$][\w$]*\b/', $statement, $names);
        foreach (array_unique($names[1] ?? []) as $name) {
            if (1 === preg_match('/\b'.preg_quote($name, '/').'\s*=\s*[^;\n]*of the first[^;\n]*\bshown\b/', $branch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where a statement stands as to the cap of the sets shown: « cap »
     * where they are capped, « plain » where they are not, « any » where
     * nothing says.
     *
     * @param list<string> $deciders
     * @param list<string> $capped
     */
    private static function sideOf(array $deciders, array $capped): string
    {
        foreach ($deciders as $decider) {
            [$side, $condition] = explode(' ', $decider, 2);
            $cappedSide = null;
            if (1 === preg_match('/'.self::capPattern($capped, false).'/', $condition)) {
                $cappedSide = false;
            } elseif (1 === preg_match('/'.self::capPattern($capped, true).'/', $condition)) {
                $cappedSide = true;
            }
            if (null === $cappedSide) {
                // Says nothing of the cap.
                continue;
            }
            // In the else of a condition, the statement stands where it fails.
            if ('else' === $side) {
                $cappedSide = !$cappedSide;
            }

            return $cappedSide ? 'cap' : 'plain';
        }

        return 'any';
    }

    /**
     * What says that the sets shown are capped — `shown` under `count`, or
     * a name the comparison was kept under — or, asked the other way, that
     * they are not. The pattern comes bare, to be wrapped.
     *
     * @param list<string> $capped
     */
    private static function capPattern(array $capped, bool $yes): string
    {
        $names = [] === $capped ? '(?!)' : '(?:'.implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $capped)).')';
        if ($yes) {
            return 'shown\s*<\s*(?:[\w$]+\.)*count\b|count\s*>\s*(?:[\w$]+\.)*shown\b|'.$names.'\b(?!\s*[!=]=)';
        }

        return 'shown\s*>=?\s*(?:[\w$]+\.)*count\b|count\s*<=?\s*(?:[\w$]+\.)*shown\b|shown\s*[!=]==?\s*(?:[\w$]+\.)*count\b|count\s*[!=]==?\s*(?:[\w$]+\.)*shown\b|!\s*\(*\s*(?:shown\s*<\s*(?:[\w$]+\.)*count\b|count\s*>\s*(?:[\w$]+\.)*shown\b|'.$names.'\b)|'.$names.'\s*[!=]==?\s*(?:true|false)\b';
    }

    /**
     * The conditions a statement stands under, the nearest first, each
     * with the side it holds it on: « if » where a condition holds, « else »
     * where it fails — the else of a chain, its own condition when it is
     * an else-if, then the conditions of the ifs before it, which fail
     * there too. Read by indentation, as the page is written.
     *
     * @return list<string>
     */
    private static function deciders(string $code, int $at): array
    {
        $lines = explode("\n", $code);
        $line = substr_count(substr($code, 0, $at), "\n");
        $floor = self::indentOf($lines[$line]);
        $found = [];
        for ($back = $line - 1; $back >= 0 && \count($found) < 12; $back--) {
            $trimmed = trim($lines[$back]);
            if ('' === $trimmed || str_starts_with($trimmed, '//')) {
                continue;
            }
            $indent = self::indentOf($lines[$back]);
            if ($indent >= $floor) {
                continue;
            }
            $floor = $indent;
            if (1 === preg_match('/^(?:else )?if \((.*)\) \{$/s', $trimmed, $if)) {
                // A block a condition opens.
                $found[] = 'if '.$if[1];

                continue;
            }
            if (!str_starts_with($trimmed, '}')) {
                continue;
            }
            // What closes beside the statement: the end of a block, or the
            // else of a chain — its condition then, and those of the ifs
            // before it, read at the indentation of the chain.
            for ($up = $back; $up >= 0; $up--) {
                $above = trim($lines[$up]);
                $aboveIndent = self::indentOf($lines[$up]);
                if ($aboveIndent > $indent || '' === $above || str_starts_with($above, '//') || '}' === $above) {
                    continue;
                }
                if ($aboveIndent < $indent) {
                    break;
                }
                if (1 === preg_match('/^\}\s*else(?:\s+if \((.*)\))?\s*\{$/s', $above, $else)) {
                    $found[] = 'else '.trim($else[1] ?? '');

                    continue;
                }
                if (1 === preg_match('/^if \((.*)\) \{$/s', $above, $if)) {
                    // The head of the chain: the statement stands where it fails.
                    $found[] = 'else '.$if[1];
                }

                break;
            }
        }

        return $found;
    }

    private static function indentOf(string $line): int
    {
        return \strlen($line) - \strlen(ltrim($line, ' '));
    }

    /**
     * Whether every occurrence of a word of the page, between quotes,
     * stands where a function decides it: on a line that names the
     * function, or under the block or the entry its name opens.
     */
    private static function decidedBy(string $flow, string $function, string $word): bool
    {
        $lines = explode("\n", $flow);
        $seen = false;
        foreach ($lines as $i => $line) {
            $at = strpos($line, "'".$word."'");
            while (false !== $at) {
                $seen = true;
                if (!self::opens($lines, $i, $function)) {
                    return false;
                }
                $at = strpos($line, "'".$word."'", $at + 1);
            }
        }

        return $seen;
    }

    /**
     * Whether a line names the function, or stands in a block or an entry
     * a line above opens on its name.
     *
     * @param list<string> $lines
     */
    private static function opens(array $lines, int $i, string $function): bool
    {
        $named = '/\x27'.preg_quote($function, '/').'\x27|(?<![\w$])'.preg_quote($function, '/').':/';
        $line = $lines[$i];
        if (1 === preg_match($named, $line)) {
            return true;
        }
        $indent = \strlen($line) - \strlen(ltrim($line, ' '));
        for ($back = $i - 1; $back >= 0 && $back >= $i - 40; $back--) {
            $above = $lines[$back];
            $trimmed = trim($above);
            if ('' === $trimmed || str_starts_with($trimmed, '//')) {
                continue;
            }
            $aboveIndent = \strlen($above) - \strlen(ltrim($above, ' '));
            if ($aboveIndent >= $indent) {
                // The same block, or the same statement: no decider.
                continue;
            }
            if (str_ends_with($trimmed, '{') || 1 === preg_match('/^\s*case \x27[^\x27]+\x27:$/', $trimmed)) {
                // A block or an entry: its line says — or a block that
                // holds it, further up.
                if (1 === preg_match($named, $above)) {
                    return true;
                }
                if (str_ends_with($trimmed, '{')) {
                    $indent = $aboveIndent;

                    continue;
                }

                return false;
            }
            if (str_ends_with($trimmed, ';') || str_ends_with($trimmed, '}')) {
                // The statement began without naming the function.
                return false;
            }
            if (1 === preg_match($named, $above)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A handler's body, with the functions it calls by name: the handlers
     * of this page delegate — a chip's click calls the function that
     * toggles it.
     */
    private static function flow(string $script, string $code): string
    {
        preg_match_all('/\b([A-Za-z_$][\w$]*)\(/', $code, $calls);
        foreach (array_unique($calls[1]) as $name) {
            $body = self::bodyOf($script, $name);
            if (null !== $body) {
                $code .= "\n".$body;
            }
        }

        return $code;
    }

    /**
     * The body of a function the script declares, or null when it declares
     * none of that name. A body may be empty.
     */
    private static function bodyOf(string $script, string $name): ?string
    {
        if (1 !== preg_match('/^  (?:async )?function '.preg_quote($name, '/').'\([^)]*\) \{\n((?:(.*?)\n)??)  \}\n/ms', $script, $function)) {
            return null;
        }

        return $function[1];
    }

    /**
     * The functions the script declares, by name, with their bodies.
     *
     * @return list<array{name: string, body: string}>
     */
    private static function declared(string $script): array
    {
        $functions = [];
        if (preg_match_all('/^  (?:async )?function (\w+)\([^)]*\) \{\n((?:(.*?)\n)??)  \}\n/ms', $script, $found, \PREG_SET_ORDER)) {
            foreach ($found as $function) {
                $functions[] = ['name' => $function[1], 'body' => $function[2]];
            }
        }

        return $functions;
    }

    private static function source(string $path): string
    {
        return (string) file_get_contents($path);
    }
}
