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
 * The Compare tab: two patterns, and whether they match the same strings
 * — the way preg_match() searches — with, when they differ, a string one
 * alone matches. The comparison runs on an engine of its own, so the main
 * one stays free. The tests read the include and the script as the page
 * ships them.
 */
#[Group('documentation')]
final class PlaygroundCompareTest extends TestCase
{
    private const INCLUDE = PlaygroundDriver::ROOT.'/docs/_includes/playground.html';
    private const SCRIPT = PlaygroundDriver::ROOT.'/docs/assets/js/playground.js';

    /**
     * What asks the page to run again: the run itself, or the debounce
     * the fields share.
     */
    private const RUNS_AGAIN = '/\b(?:analyzeNow|schedule)\(\);|dispatchEvent\(new Event\(\x27input\x27/';

    /**
     * The line of a comparison that ran past its delay, written whole or
     * built from the constant.
     */
    private const TOO_LONG = '/The comparison did not finish in (?:30 s\.|\x27 \+ COMPARE_TIMEOUT_MS \/ 1000 \+ \x27 s\.)/';

    #[Test]
    public function test_the_compare_tab_stands_before_the_step_through(): void
    {
        $xpath = self::include();
        $tab = '//*[@role="tab"][@id="pg-tab-compare"]';

        $this->assertSame(1, self::nodes($xpath, $tab), 'One Compare tab.');
        $this->assertSame(1, self::nodes($xpath, $tab.'[@data-tool="compare"][@aria-controls="pg-tool-compare"][@title="Compare"]'), 'It names its panel, and itself in its tip.');
        $label = $xpath->evaluate('string('.$tab.')');
        $this->assertIsString($label);
        $this->assertSame('Compare', trim($label), 'The strip says Compare.');
        $this->assertSame(1, self::nodes($xpath, $tab.'/*[1][self::svg][contains(@class, "pg-tab-icon")][@aria-hidden="true"]'), 'It leads with its icon, as every tab does.');
        $this->assertSame(1, self::nodes($xpath, '//*[@role="tabpanel"][@id="pg-tool-compare"][@aria-labelledby="pg-tab-compare"]'), 'Its panel is named by the tab.');

        $order = [];
        $tools = $xpath->query('//*[@role="tab"]/@data-tool');
        $this->assertNotFalse($tools);
        foreach ($tools as $tool) {
            $this->assertInstanceOf(\DOMAttr::class, $tool);
            $order[] = $tool->value;
        }
        $this->assertSame(['diagram', 'compare', 'trace'], array_values(array_intersect($order, ['diagram', 'compare', 'trace'])), 'After Diagram, before Step through.');
    }

    #[Test]
    public function test_the_second_pattern_has_a_field_of_its_own(): void
    {
        $xpath = self::include();
        $field = '//textarea[@id="pg-compare-with"]';

        $this->assertSame(1, self::nodes($xpath, $field.self::has('pg-input').'[@placeholder="/other pattern/"]'), 'The second pattern is written in a field like the first.');
        $this->assertSame(1, self::nodes($xpath, '//label[@for="pg-compare-with"]'), 'Named for a voice.');
        $held = $xpath->evaluate('string('.$field.')');
        $this->assertIsString($held);
        $this->assertSame('', trim($held), 'Empty at a first visit.');

        // Counted against the cap of a pattern: the page's counter(), on
        // the second pattern's own field.
        $script = self::source(self::SCRIPT);
        $names = self::names($script, 'pg-compare-with');
        $this->assertNotSame([], $names, 'The script holds the second pattern\'s field.');
        $counted = false;
        foreach ($names as $name) {
            $counted = $counted || 1 === preg_match('/counter\((?:[\w$]+\.)*'.$name.', [\w.$]+, PATTERN_CAP\)/', $script);
        }
        $this->assertTrue($counted, 'Counted against the cap of a pattern, as the first one is.');
    }

    #[Test]
    public function test_the_second_engine_is_created_by_the_first_comparison_only(): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertSame(1, preg_match('/function compareWorkerCreate\(\) \{\s*try \{\s*var created = new Worker\(\x27\/assets\/js\/run-worker\.js\x27/', $script), 'The second engine runs the main one\'s own script.');
        $this->assertSame(1, preg_match_all('/(?<!function )compareWorkerCreate\(\)/', $script), 'Asked for once in the whole script.');
        $this->assertSame(1, preg_match('/function sendCompare\(request\) \{(?:(?!\n  function ).)*compareWorkerCreate\(\)/s', $script), 'By sendCompare() alone: the first comparison, never before.');
        $this->assertSame(1, preg_match('/function compareWorkerCreate\(\) \{(?:(?!\n  function ).)*onCompareMessage/s', $script), 'Its answers go to onCompareMessage().');
        // And it is that engine the comparison is posted to: the state's
        // own member, the one the creation filled — never the main one.
        $sent = self::between($script, 'function sendCompare(request) {', "\n  }\n");
        $this->assertSame(1, preg_match('/(\b[\w$]+(?:\.[\w$]+)*)\s*=\s*compareWorkerCreate\(\)/', $sent, $made), 'The engine created is kept.');
        $this->assertStringContainsString($made[1].'.postMessage(', $sent, 'The comparison is posted to the second engine.');

        // The request names the two patterns and the PHP version chosen.
        $built = false;
        foreach (self::functions($script) as $function) {
            $body = $function['body'];
            if (str_contains($body, "type: 'compare'")) {
                $built = $built || (str_contains($body, 'left:') && str_contains($body, 'right:') && str_contains($body, 'version:'));
            }
        }
        $this->assertTrue($built, 'A comparison is asked for the first pattern, the second, and the version chosen.');
    }

    #[Test]
    public function test_a_comparison_waits_thirty_seconds_and_is_never_replayed(): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertMatchesRegularExpression('/var COMPARE_TIMEOUT_MS = 30000;/', $script, 'Thirty seconds: the library has no budget of time, the page has this one.');
        $this->assertStringNotContainsString('COMPARE_STALE_MS', $script, 'No clock of its own: an answer that came late is known by the fields.');

        $waiting = [];
        foreach (self::functions($script) as $function) {
            if (1 === preg_match(self::TOO_LONG, $function['body'])) {
                $waiting[] = $function;
            }
        }
        $this->assertNotSame([], $waiting, 'A comparison that runs past its delay says so.');
        foreach ($waiting as $function) {
            $this->assertStringContainsString('.terminate()', self::flow($script, $function['body'], 2), 'The second engine is stopped; the next comparison recreates it.');
            // What gives a comparison up never asks for it again: the
            // rule of the other requests — one replay on a fresh engine —
            // is not this one's.
            $this->assertStringNotContainsString('sendCompare(', $function['body'], 'The comparison is not replayed.');
            if (!$function['declared']) {
                $this->assertStringNotContainsString('sendCompare(', self::flow($script, $function['body']), 'Nor by what the delay\'s handler calls.');
            }
        }
        $this->assertStringNotContainsString('sendCompare(', self::flow($script, self::between($script, 'function onCompareMessage(event) {', "\n  }\n")), 'An answer that failed is not replayed either.');
    }

    #[Test]
    public function test_an_answer_that_came_late_is_dropped_and_the_wait_is_said(): void
    {
        $script = self::source(self::SCRIPT);

        $handler = self::between($script, 'function onCompareMessage(event) {', "\n  }\n");
        $this->assertStringContainsString('fieldsRead(', self::flow($script, $handler), 'An answer is drawn only while the fields still say what was compared.');
        // …and decided where the answer is kept: the guard's result is the
        // branch itself, kept when the fields still ask, dropped otherwise.
        $this->assertSame(1, preg_match('/if \(compareStillAsked\(([\w$]+)\.request\)\) \{\s*compareKept\(\1, message\.payload\);\s*\} else \{\s*compareDropped\(\);\s*\}/', self::withoutComments($handler)), 'A stale comparison is dropped, a current one kept: the guard decides the branch.');
        $this->assertMatchesRegularExpression('/setStatus\(\x27Comparing…\x27/', $script, 'While it is waited for, the status line says so.');
    }

    #[Test]
    public function test_the_verdict_says_what_was_compared(): void
    {
        $script = self::source(self::SCRIPT);
        // What the panel draws may be a function of its own.
        $flow = self::drawn($script);

        $this->assertStringContainsString("'The two patterns match the same strings.'", $flow, 'Equivalent.');
        $this->assertStringContainsString("'The two patterns differ.'", $flow, 'Different.');
        $this->assertStringContainsString("'equivalent'", $flow, 'Read from the driver\'s own verdict: the word is its, not the page\'s.');
        $this->assertStringContainsString("'Only the first pattern matches: '", $flow, 'Then, for each side, the string it alone matches.');
        $this->assertStringContainsString("'Only the second pattern matches: '", $flow);
        // And each sentence stands where the driver's own word decides it
        // — a statement, an entry, a branch or an alternative of a
        // condition on that word — never where its counterpart does: a
        // verdict read the wrong way round would say the opposite.
        $this->assertTrue(self::says($flow, 'equivalent', 'different', 'The two patterns match the same strings.'), 'The sentence of "equivalent" is written where that verdict is read.');
        $this->assertTrue(self::says($flow, 'different', 'equivalent', 'The two patterns differ.'), 'The sentence of "different" is written where that verdict is read.');
        $this->assertTrue(self::says($flow, 'leftOnly', 'rightOnly', 'Only the first pattern matches: '), 'The first pattern\'s example is named where the driver gives it.');
        $this->assertTrue(self::says($flow, 'rightOnly', 'leftOnly', 'Only the second pattern matches: '), 'The second pattern\'s example is named where the driver gives it.');

        // And in both cases the line that says what was not: a statement
        // of the panel's own level, under no verdict of the two.
        $caveat = 'Compared the way preg_match() searches. Captures and the alternative that wins are not compared.';
        $this->assertSame(1, preg_match_all('/^([ ]*)[^\n]*\x27'.preg_quote($caveat, '/').'\x27/m', $flow, $lines), 'The caveat is written once.');
        $this->assertSame('    ', $lines[1][0], 'At the level of the panel\'s own statements: neither verdict skips it.');
        $this->assertStringContainsString('announce(', $flow, 'And said to the live line.');
    }

    #[Test]
    public function test_an_example_that_cannot_be_printed_has_no_try_it(): void
    {
        $script = self::source(self::SCRIPT);
        $render = self::drawn($script);

        // What the driver says of each example: whether it can be put in
        // the text field, and its form for the eye.
        $this->assertStringContainsString('leftOnlyPrintable', $render);
        $this->assertStringContainsString('rightOnlyPrintable', $render);
        $this->assertStringContainsString('leftOnlyEscaped', $render, 'An example that cannot be printed shows its \xHH form alone.');
        $this->assertStringContainsString('rightOnlyEscaped', $render);

        // Every « Try it » stands in a branch a *Printable* test lets
        // through: the block of a test that holds, or the else of one that
        // is negated — its counterpart's branch never.
        $guarded = [];
        foreach (self::conditions($render) as [$condition, $from, $to, $else]) {
            if (1 === preg_match('/printable/i', $condition, $found, \PREG_OFFSET_CAPTURE)
                && self::lets($condition, $found[0][1], \strlen($found[0][0])) !== $else) {
                $guarded[] = [$from, $to];
            }
        }

        // …and that test is the flag alone: no disjunction lets a « Try it »
        // through for an example the field cannot hold.
        foreach (['leftOnlyPrintable', 'rightOnlyPrintable'] as $flag) {
            $this->assertSame(1, preg_match('/if \(compared\.'.$flag.'\) \{/', self::withoutComments($render)), 'The test that lets « Try it » through is '.$flag.' alone.');
        }

        Assert::assertNotFalse(preg_match_all('/\x27Try it\x27/', $render, $tries, \PREG_OFFSET_CAPTURE));
        $this->assertNotSame([], $tries[0], '« Try it » is offered.');
        foreach ($tries[0] as $try) {
            $inside = false;
            foreach ($guarded as [$from, $to]) {
                $inside = $inside || ($from <= $try[1] && $try[1] < $to);
            }
            $this->assertTrue($inside, 'Only for an example the text field can hold: one that cannot be printed has no « Try it ».');
        }
    }

    #[Test]
    public function test_try_it_and_use_in_the_field_do_what_they_say(): void
    {
        $script = self::source(self::SCRIPT);
        $render = self::drawn($script);

        $tries = self::actions($render, "'Try it',");
        $this->assertNotSame([], $tries, '« Try it » is a button.');
        $this->assertStringContainsString('el.subject.value = ', self::flow($script, $tries[0]), 'It puts the string in the text.');
        $this->assertMatchesRegularExpression('/leftOnly\b/', self::flow($script, $tries[0]), 'The string the first pattern alone matches.');
        $this->assertMatchesRegularExpression(self::RUNS_AGAIN, self::flow($script, $tries[0]), 'And runs again.');
        // The string it tries is the first pattern's own example.
        $this->assertTrue(self::says($render, 'leftOnly', 'rightOnly', 'Try it'), '« Try it » is offered where the first pattern\'s example is.');

        $uses = self::actions($render, "'Use in the field',");
        $this->assertNotSame([], $uses, '« Use in the field » is a button.');
        $this->assertStringContainsString('el.pattern.value = ', self::flow($script, $uses[0]), 'It puts the second pattern at the place of the first.');
        $this->assertMatchesRegularExpression('/rightOnly\b/', self::flow($script, $uses[0]), 'The second pattern\'s own example.');
        $this->assertMatchesRegularExpression(self::RUNS_AGAIN, self::flow($script, $uses[0]), 'And runs again.');
        $this->assertTrue(self::says($render, 'rightOnly', 'leftOnly', 'Use in the field'), 'And it is offered where the second pattern\'s example is.');

        // The text changes under the count and under the block of the call:
        // both go at once, as they do for a keystroke — « No match » and
        // the dump of the text before stood under the new text until the
        // engine answered. Every button that writes the text drops them —
        // « Try it » here, the one of the ReDoS verdict, the sample chips —,
        // or makes of its writing an edit of the field, which drops them;
        // and what drops them reaches the block.
        $bare = self::withoutComments($script);
        $text = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), self::names($script, 'pg-subject')));
        $writers = [];
        foreach (self::closures($script) as $closure) {
            $button = str_contains($closure['line'], "'click',") || str_contains($closure['line'], 'toolButton(');
            if ($button && 1 === preg_match('/\bel\.(?:'.$text.')\.value = /', self::withoutComments($closure['body']))) {
                $writers[] = $closure['body'];
            }
        }
        $this->assertNotSame([], $writers, 'Buttons write the text.');
        foreach ($writers as $body) {
            $code = self::withoutComments($body);
            $drops = str_contains($code, 'dropSubjectMarks(') || str_contains(self::flow($bare, $code, 2), 'dropSubjectMarks(') || 1 === preg_match('/dispatchEvent\(new Event\(\x27input\x27/', $code);
            $this->assertTrue($drops, 'A button that writes the text drops the count and the block of the call with it, as a keystroke does.');
        }
        $block = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), self::names($script, 'pg-call')));
        $this->assertMatchesRegularExpression('/\bel\.(?:'.$block.')\.hidden = true\b|clear\(el\.(?:'.$block.')\)/', self::withoutComments(self::between($script, 'function dropSubjectMarks() {', "\n  }\n")), 'And what drops them empties the block of the call, or hides it.');
    }

    /**
     * « Use in the field » moves the second pattern into the pattern field
     * and takes into the text the string the comparison found for it. The
     * answer stays under the second pattern until the shared debounce
     * redraws the tab: a second pattern typed in that window was moved
     * with the string of the one before it (found on the real page). The
     * button acts only while the second field still holds the pattern its
     * answer was computed for.
     */
    #[Test]
    public function test_use_in_the_field_acts_only_while_the_second_field_still_holds_the_compared_pattern(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));
        $render = self::drawn($script);

        // The pattern the answer was computed for comes with it: the second pattern of the request.
        $this->assertSame(1, preg_match('/function renderCompare\(panel, payload, announceResult, ([\w$]+)\) \{/', $script, $compared), 'renderCompare() is told the second pattern its answer was computed for.');
        $this->assertMatchesRegularExpression('/renderCompare\([\w$]+, [\w$.]+, [\w$]+, [\w$.]+\.request\.with\);/', $script, 'And it is given the second pattern of the request that answered.');

        // The button acts only while the second field still says it.
        $uses = self::actions($render, "'Use in the field',");
        $this->assertNotSame([], $uses, '« Use in the field » is a button.');
        $this->assertMatchesRegularExpression('/^\s*if \(el\.compareWith\.value !== '.preg_quote($compared[1], '/').'\) \{\s*return;\s*\}/', $uses[0], 'It does nothing once the second pattern was edited: the answer on screen is another pair\'s.');
    }

    #[Test]
    public function test_a_refusal_a_spent_budget_and_an_invalid_pattern_each_say_so(): void
    {
        $script = self::source(self::SCRIPT);
        $render = self::drawn($script);

        $this->assertStringContainsString("'Not compared: '", $render, 'A construction outside the model: the engine\'s message follows.');
        $this->assertStringContainsString('refusal.message', $render);
        $this->assertStringContainsString("'Not compared: the comparison went past its limit ('", $render, 'A budget spent: the phase and the limit follow.');
        $this->assertStringContainsString("'). Simplify the two patterns.'", $render);
        $this->assertStringContainsString('refusal.phase', $render);
        $this->assertStringContainsString('refusal.limit', $render);
        $this->assertStringContainsString('refusal.kind', $render, 'The two are told apart.');
        // …by the driver's own kind: the budget has its sentence where the
        // refusal is a limit, a construction outside the model the other.
        $this->assertTrue(self::says($render, 'limit', 'unsupported', 'Not compared: the comparison went past its limit (', true), 'The sentence of a spent budget is written where the refusal is a limit.');
        $this->assertStringContainsString("'The first pattern is invalid: '", $render, 'An invalid pattern is named by its side.');
        $this->assertStringContainsString("'The second pattern is invalid: '", $render);
        $this->assertStringContainsString('.side', $render, 'The side is the driver\'s.');
        // The first pattern is the left one of the request, the second the right.
        $this->assertTrue(self::says($render, 'left', 'right', 'The first pattern is invalid: '), 'The first pattern\'s sentence is written where the side is left.');
        $this->assertTrue(self::says($render, 'right', 'left', 'The second pattern is invalid: '), 'The second pattern\'s sentence is written where the side is right.');
        $this->assertStringContainsString("'not-compared'", $script, 'And measured as what it is.');
    }

    #[Test]
    public function test_a_keystroke_in_the_second_pattern_asks_again_after_the_debounce(): void
    {
        $script = self::source(self::SCRIPT);

        $names = self::names($script, 'pg-compare-with');
        $this->assertNotSame([], $names, 'The script holds the second pattern\'s field.');
        // The listener of the field asks again through a debounce of 150
        // ms: its own, or the one every field shares and the run leaves
        // through. The delay is set one call from the listener; the
        // request is as deep as the run takes to reach it.
        $debounced = false;
        $handlers = self::closures($script);
        foreach ($handlers as $closure) {
            if (!self::listensTo($handlers, $closure, $names) || !str_contains($closure['line'], "'input',")) {
                continue;
            }
            $waits = 1 === preg_match('/DEBOUNCE_MS|\b150\b/', self::flow($script, $closure['body']));
            $asks = str_contains(self::flow($script, $closure['body'], 4), 'sendCompare(');
            $debounced = $debounced || ($waits && $asks);
        }
        $this->assertTrue($debounced, 'A keystroke in the second pattern asks again 150 ms later.');

        // At every run too: the comparison is asked from the path a run
        // takes, not from the field alone.
        $runs = false;
        foreach (['analyzeNow', 'drain', 'render', 'schedule', 'onMessage', 'send'] as $name) {
            if (1 === preg_match('/^  function '.preg_quote($name, '/').'\([^)]*\) \{\n((?:(.*?)\n)??)  \}\n/ms', $script, $function)) {
                $runs = $runs || str_contains(self::flow($script, $function[1]), 'sendCompare(');
            }
        }
        $this->assertTrue($runs, 'A comparison is asked for at every run.');
    }

    #[Test]
    public function test_the_patterns_swap_and_a_new_version_restarts_the_second_engine(): void
    {
        $script = self::source(self::SCRIPT);
        $render = self::drawn($script);

        $swaps = self::actions($render, "'Swap the patterns',");
        $this->assertNotSame([], $swaps, '« Swap the patterns » is a button.');
        $names = self::names($script, 'pg-compare-with');
        $this->assertNotSame([], $names, 'The script holds the second pattern\'s field.');
        $flow = self::flow($script, $swaps[0]);
        $this->assertStringContainsString('el.pattern.value = ', $flow, 'The second pattern takes the field.');
        // Each field is written with what the other holds — directly, or
        // through what was kept of it.
        $others = implode('|', $names);
        $this->assertMatchesRegularExpression('/el\.pattern\.value = [^;\n]*\b(?:'.$others.')\.value|(\w+)\s*=\s*\b(?:'.$others.')\.value;[\s\S]{0,300}?\bel\.pattern\.value = \1;/', $flow, 'The second pattern takes the first\'s place.');
        $this->assertMatchesRegularExpression('/\b(?:'.$others.')\.value = [^;\n]*\bel\.pattern\.value|(\w+)\s*=\s*el\.pattern\.value;[\s\S]{0,300}?\b(?:'.$others.')\.value = \1;/', $flow, 'And the first takes its place.');
        $this->assertMatchesRegularExpression(self::RUNS_AGAIN, $flow, 'And the page runs again.');

        // Another PHP version is another engine: the second one is stopped
        // — that engine, the one the creation filled — and the next
        // comparison recreates it.
        $versions = [];
        foreach (self::closures($script) as $closure) {
            if (str_contains($closure['line'], "addEventListener('change',") && str_contains($closure['body'], "track('version_changed'")) {
                $versions[] = $closure['body'];
            }
        }
        $this->assertNotSame([], $versions, 'Choosing a version is a measured gesture.');
        $sent = self::between($script, 'function sendCompare(request) {', "\n  }\n");
        $this->assertSame(1, preg_match('/(\b[\w$]+(?:\.[\w$]+)*)\s*=\s*compareWorkerCreate\(\)/', $sent, $made), 'The engine created is kept.');
        $this->assertStringContainsString($made[1].'.terminate(', self::flow($script, $versions[0], 3), 'The second engine is stopped with the version it was created for.');

        // …and everywhere the version changes: the opening of a finding
        // changes it without the select, and the second engine lived on
        // the version before as long as the second field stayed empty. The
        // function that sets the version there stops the engine.
        $stops = [];
        foreach (self::functions($script) as $function) {
            if ($function['declared'] && 1 === preg_match('/\b'.preg_quote($made[1], '/').'\.terminate\(/', self::withoutComments($function['body']))) {
                $stops[] = preg_quote($function['name'], '/');
            }
        }
        $this->assertNotSame([], $stops, 'A function of the page stops the comparison engine.');
        $opened = self::withoutComments(self::between($script, 'function enterFinding(repo, finding, run) {', "\n  }\n"));
        $this->assertMatchesRegularExpression('/^\s*chosen = /m', $opened, 'The opening of a finding sets the PHP version, without the select.');
        $this->assertMatchesRegularExpression('/\b(?:'.implode('|', $stops).')\(\)/', self::flow(self::withoutComments($script), $opened), 'And stops the comparison engine there, as the select does — through a function of its own at most.');
    }

    #[Test]
    public function test_a_comparison_is_measured_by_its_verdict(): void
    {
        $script = self::source(self::SCRIPT);

        // The verdict and nothing else: the object holds that one key.
        $this->assertGreaterThan(0, preg_match_all('/track\(\x27compare_run\x27, \{ verdict: [^{};,]*\}\);/', $script), 'The gesture carries the verdict, and nothing of the patterns.');

        // …and for a gesture alone: Run, « Swap the patterns », « Use in
        // the field ». A keystroke in the second field asks for a
        // comparison too, and is no gesture: twenty comparisons for a
        // pattern typed, nineteen of them « not compared », would be no
        // measure. The run knows a keystroke from a gesture, the request
        // carries what asked for it, and the measure stands where that is
        // read.
        $bare = self::withoutComments($script);
        $run = self::between($bare, 'function analyzeNow(typed) {', "\n  }\n");
        $this->assertMatchesRegularExpression('/\btyped\s*:/', $run, 'The run says of its request whether a keystroke asked for it.');
        // The functions that send a comparison: the request carries, there,
        // what asked for it.
        $marked = false;
        $senders = 0;
        foreach (self::functions($bare) as $function) {
            if (!$function['declared'] || !str_contains($function['body'], 'sendCompare(')) {
                continue;
            }
            $senders++;
            // A key named for it, or one whose value reads what asked: the run's `typed`.
            $marked = $marked || 1 === preg_match('/\b(?:typed|gesture)\s*:|\.\w+\s*=\s*[^;\n]*(?:typed|gesture)\b|\b(\w+)\s*:\s*[^,\n}]*\btyped\b/i', self::flow($bare, $function['body']));
        }
        $this->assertGreaterThan(0, $senders, 'Functions of the page send a comparison.');
        $this->assertTrue($marked, 'A comparison asked by a keystroke is told from one a gesture asked for: the request carries it.');
        preg_match_all('/track\(\x27compare_run\x27/', $bare, $measures, \PREG_OFFSET_CAPTURE);
        $this->assertNotSame([], $measures[0]);
        foreach ($measures[0] as $measure) {
            $guards = [];
            foreach (self::conditions($bare) as [$condition, $from, $to]) {
                if ($from <= $measure[1] && $measure[1] < $to) {
                    $guards[] = $condition;
                }
            }
            $this->assertMatchesRegularExpression('/typed|gesture/i', implode(' ', $guards), 'The measure of a comparison stands where the request is read for what asked for it: a gesture alone is measured.');
        }
    }

    /**
     * Measured by a gesture alone, a comparison is drawn whatever asked for
     * it. One that gives up — past its delay, its engine failed — left the
     * tab on « Comparing… » for good when a keystroke had asked for it
     * (measured: five seconds after the failure, nothing said, while the
     * status line had moved on): the drawing had gone under the gesture's
     * condition with the measure. The gesture decides the measure; the
     * drawing stands wherever the fields still ask the pair.
     */
    #[Test]
    public function test_a_comparison_a_keystroke_asked_for_is_drawn_when_it_gives_up(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));

        // The function that holds a comparison given up: it keeps why, and
        // draws the tab.
        $holders = [];
        foreach (self::functions($script) as $function) {
            if ($function['declared'] && str_contains($function['body'], 'gaveUp:') && str_contains($function['body'], 'renderTool(')) {
                $holders[] = $function['body'];
            }
        }
        $this->assertCount(1, $holders, 'One function of the page holds a comparison given up, and draws the tab.');
        $held = $holders[0];
        preg_match_all('/track\(\x27compare_run\x27/', $held, $measures, \PREG_OFFSET_CAPTURE);
        preg_match_all('/renderTool\(\x27compare\x27, true\)/', $held, $draws, \PREG_OFFSET_CAPTURE);
        $this->assertNotSame([], $measures[0], 'A gesture is measured there.');
        $this->assertNotSame([], $draws[0], 'The tab is drawn there.');
        $this->assertStringContainsString('compareStillAsked(', $held, 'A pair the fields no longer hold is neither measured nor drawn.');
        $conditions = self::conditions($held);
        // What conditions stand over a statement of the function.
        $over = static function (int $at) use ($conditions): string {
            $guards = [];
            foreach ($conditions as [$condition, $from, $to]) {
                if ($from <= $at && $at < $to) {
                    $guards[] = $condition;
                }
            }

            return implode(' ', $guards);
        };
        foreach ($measures[0] as $measure) {
            $this->assertMatchesRegularExpression('/typed|gesture/i', $over($measure[1]), 'The measure stands where the request is read for what asked for it: a gesture alone is measured.');
        }
        foreach ($draws[0] as $draw) {
            $this->assertDoesNotMatchRegularExpression('/typed|gesture/i', $over($draw[1]), 'The drawing stands under no condition of the gesture: a comparison a keystroke asked for is drawn as a gesture\'s is.');
        }
    }

    /**
     * Whether every occurrence of a sentence — a word of the page, between
     * quotes — stands where one of two words decides it: in a statement
     * that names the word, in the branch a test on it lets through, or on
     * the side of a conditional it holds for. Its counterpart's places
     * never: a verdict read the wrong way round says the opposite of what
     * the engine answered.
     */
    private static function says(string $flow, string $word, string $other, string $sentence, bool $quoted = false): bool
    {
        $places = [[], []];
        $lines = self::lines($flow);
        foreach ($lines as $i => [$line, $at]) {
            if (str_starts_with(trim($line), '//')) {
                continue;
            }
            $named = self::namesOf($line, $word, $other, $quoted);
            if (null === $named || 1 === preg_match('/\{\s*$/', $line)) {
                // A line that opens a block says nothing by itself: its
                // branches do, below.
                continue;
            }
            [$side, $found, $length] = $named;
            // The statement runs from the first line no earlier one ended
            // on, to its own end — it may hold a conditional over two
            // lines, one side to a line.
            $start = $at;
            for ($back = $i - 1; $back >= 0 && $back >= $i - 8; $back--) {
                if (1 === preg_match('/[;{}],?\s*$/', $lines[$back][0])) {
                    break;
                }
                $start = $lines[$back][1];
            }
            $end = self::stop($flow, $at + $found);
            $mark = self::fork($flow, $at + $found, $end);
            if (null === $mark) {
                $places[$side][] = [$start, $end];

                continue;
            }
            $holds = self::lets($line, $found, $length);
            $places[$holds ? $side : 1 - $side][] = [$start, $mark];
            $places[$holds ? 1 - $side : $side][] = [$mark, $end];
        }
        foreach (self::conditions($flow) as [$condition, $from, $to, $else, $indent]) {
            $named = self::namesOf($condition, $word, $other, $quoted);
            if (null === $named) {
                continue;
            }
            [$side, $found, $length] = $named;
            $holds = self::lets($condition, $found, $length) !== $else;
            $places[$holds ? $side : 1 - $side][] = [$from, $to];
            // A block that gives the rest up hands what follows it to the
            // other side of its test: there the test fails to hold.
            $branch = substr($flow, $from, $to - $from);
            $after = "\n".(4 > \strlen($indent) ? '' : substr($indent, 0, -2)).'}';
            $shut = strpos($flow, $after, $to);
            if (!$else && false !== $shut && 1 === preg_match('/return\b[^;]*;\s*$/D', $branch)) {
                $places[$holds ? 1 - $side : $side][] = [$to, $shut];
            }
        }
        // The entry of a switch is the word's own place.
        if (preg_match_all('/^([ ]*)case \x27([^\x27]+)\x27:\s*$/m', $flow, $cases, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE)) {
            foreach ($cases as $case) {
                if ($case[2][0] !== $word && $case[2][0] !== $other) {
                    continue;
                }
                $indent = $case[1][0];
                $opens = $case[0][1] + \strlen($case[0][0]);
                $shut = \strlen($flow);
                // The entry ends where the next one, or the switch, opens.
                foreach (["\n".$indent.'case ', "\n".$indent.'default:', "\n".$indent.'}'] as $mark) {
                    $at = strpos($flow, $mark, $opens);
                    if (false !== $at) {
                        $shut = min($shut, $at);
                    }
                }
                $places[$case[2][0] === $word ? 0 : 1][] = [$opens, $shut];
            }
        }

        $offset = 0;
        $seen = false;
        while (false !== ($at = strpos($flow, "'".$sentence."'", $offset))) {
            $seen = true;
            if (!self::within($at, $places[0])) {
                return false;
            }
            $offset = $at + 1;
        }

        return $seen;
    }

    /**
     * Every line of a text, with where it starts.
     *
     * @return list<array{string, int}>
     */
    private static function lines(string $text): array
    {
        $lines = [];
        if (preg_match_all('/^.*$/m', $text, $found, \PREG_OFFSET_CAPTURE)) {
            foreach ($found[0] as [$line, $at]) {
                $lines[] = [$line, $at];
            }
        }

        return $lines;
    }

    /**
     * The first of two words a text names — between quotes, as a
     * property, or as the key of an entry — and where: which of the two
     * (the first is 0), the offset of the name, its length. Between
     * quotes only where the word is also a name of the page's own.
     *
     * @return array{int, int, int}|null
     */
    private static function namesOf(string $text, string $word, string $other, bool $quoted = false): ?array
    {
        $both = preg_quote($word, '/').'|'.preg_quote($other, '/');
        $as = $quoted ? '\x27('.$both.')\x27' : '\x27('.$both.')\x27|\.('.$both.')\b|(?<![\w$])('.$both.')\:';
        if (1 !== preg_match('/'.$as.'/', $text, $found, \PREG_OFFSET_CAPTURE)) {
            return null;
        }
        // The group that matched; the others are empty, not absent.
        $said = '';
        foreach ([1, 2, 3] as $group) {
            if ('' !== ($found[$group][0] ?? '')) {
                $said = (string) $found[$group][0];
            }
        }
        Assert::assertNotSame('', $said);

        return [$said === $word ? 0 : 1, $found[0][1], \strlen($found[0][0])];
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
     * Where a statement ends: after its ";", outside quotes — or at the
     * end of its line where it has none.
     */
    private static function stop(string $flow, int $from): int
    {
        $quoted = false;
        $limit = min(\strlen($flow), $from + 1500);
        for ($i = $from; $i < $limit; $i++) {
            if ("'" === $flow[$i]) {
                $quoted = !$quoted;
            } elseif (!$quoted && ';' === $flow[$i]) {
                return $i + 1;
            }
        }
        $line = strpos($flow, "\n", $from);

        return false === $line ? \strlen($flow) : $line;
    }

    /**
     * Where a conditional splits — the ":" of a "?" asked after a word
     * and before the end of its statement, both outside quotes — or null.
     */
    private static function fork(string $flow, int $from, int $to): ?int
    {
        $quoted = false;
        $asked = false;
        for ($i = $from; $i < $to; $i++) {
            if ("'" === $flow[$i]) {
                $quoted = !$quoted;
            } elseif (!$quoted) {
                if ('?' === $flow[$i]) {
                    $asked = true;
                } elseif ($asked && ':' === $flow[$i]) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * The blocks a condition opens, and their else: the condition, where
     * the branch opens and shuts, whether it is the else, and the
     * indentation of the line that opens it.
     *
     * @return list<array{string, int, int, bool, string}>
     */
    private static function conditions(string $flow): array
    {
        $found = [];
        if (preg_match_all('/^([ ]*)(?:\} else )?if \(([^\n]*)\) \{$/m', $flow, $ifs, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE)) {
            foreach ($ifs as $if) {
                $close = "\n".$if[1][0].'}';
                $opens = $if[0][1] + \strlen($if[0][0]);
                $shut = strpos($flow, $close, $opens);
                if (false === $shut) {
                    continue;
                }
                $found[] = [$if[2][0], $opens, $shut, false, $if[1][0]];
                if (strpos($flow, $close.' else {', $shut) === $shut) {
                    $elseShut = strpos($flow, $close, $shut + \strlen($close));
                    if (false !== $elseShut) {
                        $found[] = [$if[2][0], $shut + \strlen($close.' else {'), $elseShut, true, $if[1][0]];
                    }
                }
            }
        }

        return $found;
    }

    /**
     * @param list<array{int, int}> $places
     */
    private static function within(int $at, array $places): bool
    {
        foreach ($places as [$from, $to]) {
            if ($from <= $at && $at < $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the Compare panel draws: the body of renderCompare() with the
     * functions it calls by name, two calls deep — a side's example may be
     * a function's work. The header line is left out, so the panel is
     * never taken for its own callee and drawn twice.
     */
    private static function drawn(string $script): string
    {
        $whole = self::between($script, 'function renderCompare(panel, payload, announceResult, comparedWith) {', "\n  }\n");
        $head = strpos($whole, "\n");
        Assert::assertNotFalse($head);
        $body = substr($whole, $head + 1);
        Assert::assertIsString($body);

        return self::flow($script, $body, 2);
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
     * The actions of the buttons a panel writes with a label: the
     * functions handed to them, whatever the helper is called.
     *
     * @return list<string>
     */
    private static function actions(string $code, string $label): array
    {
        $bodies = [];
        foreach (self::closures($code) as $closure) {
            if (str_contains($closure['line'], $label)) {
                $bodies[] = $closure['body'];
            }
        }

        return $bodies;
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
     * Every function of the script: those it hands to calls — of no name —,
     * and those it declares, by name.
     *
     * @return list<array{name: string, line: string, body: string, declared: bool}>
     */
    private static function functions(string $script): array
    {
        $pieces = [];
        foreach (self::closures($script) as $closure) {
            $pieces[] = ['name' => '', 'line' => $closure['line'], 'body' => $closure['body'], 'declared' => false];
        }
        Assert::assertNotFalse(preg_match_all('/^  ((?:async )?function (\w+)\([^)]*\) \{)\n((?:(.*?)\n)??)  \}\n/ms', $script, $declared, \PREG_SET_ORDER));
        foreach ($declared as $match) {
            $pieces[] = ['name' => $match[2], 'line' => $match[1], 'body' => $match[3], 'declared' => true];
        }

        return $pieces;
    }

    /**
     * A piece of the script, with the functions it calls by name, that
     * depth deep: the handlers of this page delegate.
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
