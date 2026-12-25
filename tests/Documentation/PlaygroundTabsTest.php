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

use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PlaygroundDriver;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What each tab of the answers does with what it shows. A range is a way
 * to the pattern, never a number to read and look for: every one the tabs
 * print selects its bytes in the field. A translation is checked where it
 * will run. What the eye cannot see in a sample is drawn. The tests read
 * the script and the stylesheet as the page ships them.
 */
#[Group('documentation')]
final class PlaygroundTabsTest extends TestCase
{
    private const INCLUDE = PlaygroundDriver::ROOT.'/docs/_includes/playground.html';
    private const SCRIPT = PlaygroundDriver::ROOT.'/docs/assets/js/playground.js';
    private const STYLESHEET = PlaygroundDriver::ROOT.'/docs/assets/css/main.scss';

    /**
     * The icon each tool is known by: the tree a hierarchy of boxes, the
     * verdict on backtracking a shield, the translation the two scripts
     * of a dictionary, the diagram a network of nodes.
     */
    private const ICONS = [
        'tree' => 'workflow',
        'diagnostics' => 'triangle-alert',
        'redos' => 'shield',
        'transpile' => 'languages',
        'samples' => 'dices',
        'format' => 'list-indent-increase',
        'diagram' => 'network',
        'compare' => 'git-compare-arrows',
        'trace' => 'step-forward',
    ];

    // --- The strip -----------------------------------------------------------

    /**
     * A first visit sees tabs, not a line of words: every tab carries the
     * icon of its tool, the closed ones stand on a fill of their own, and
     * the open one is lifted — the panel's color, its edges, an accent on
     * its top — joined to the content under it, as a folder's tab is.
     */
    #[Test]
    public function test_the_strip_reads_as_tabs_at_first_sight(): void
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"?><body>'.self::source(self::INCLUDE).'</body>', \LIBXML_NOERROR | \LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($document);
        $tabs = $xpath->query('//*[@role="tab"]');
        $this->assertNotFalse($tabs);
        $this->assertSame(9, $tabs->length, 'Tree, Diagnostics, ReDoS, Translate, Samples, Format, Diagram, Compare, Step through.');
        foreach ($tabs as $tab) {
            $this->assertInstanceOf(\DOMElement::class, $tab);
            $icon = $xpath->query('./*[1][self::svg][contains(@class, "pg-tab-icon")][@aria-hidden="true"]', $tab);
            $this->assertNotFalse($icon);
            $this->assertSame(1, $icon->length, $tab->getAttribute('data-tool').' leads with its icon, hidden from a voice that reads its name.');
            $glyph = $icon->item(0);
            $this->assertInstanceOf(\DOMElement::class, $glyph);
            $this->assertSame(self::ICONS[$tab->getAttribute('data-tool')], $glyph->getAttribute('data-icon'), $tab->getAttribute('data-tool').' draws the icon of its tool.');
        }

        $stylesheet = self::source(self::STYLESHEET);
        $this->assertSame(1, preg_match('/^\.pg-tab \{([^}]*)\}/m', $stylesheet, $closed));
        $this->assertStringContainsString('background: var(--code-bg);', $closed[1], 'A closed tab stands on a fill: it reads as a tab before a hand finds it.');
        $this->assertSame(1, preg_match('/^\.pg-tab\[aria-selected="true"\] \{([^}]*)\}/m', $stylesheet, $open));
        $this->assertStringContainsString('background: var(--panel);', $open[1], 'The open tab wears the panel\'s color, joined to what it shows.');
        $this->assertStringContainsString('border-color: var(--line-soft);', $open[1]);
        $this->assertStringContainsString('inset 0 2px 0 var(--amber)', $open[1], 'An accent on its top edge.');
        $this->assertSame(1, preg_match('/^\.pg-tabs \{([^}]*)\}/m', $stylesheet, $strip));
        $this->assertStringContainsString('box-shadow: inset 0 -1px 0 var(--line-soft);', $strip[1], 'The strip\'s line is painted under the tabs, so the open one covers it: a border would be clipped by the scrolling strip.');
        $this->assertSame(1, preg_match('/^\.pg-tab-icon \{([^}]*)\}/m', $stylesheet, $icon));
        $this->assertStringContainsString('stroke: currentColor;', $icon[1], 'The icon takes the tab\'s own ink, open or closed.');
    }

    /**
     * A narrow panel — a laptop, or a column the visitor squeezed — keeps
     * every tab in sight: the closed ones say themselves by their icon,
     * their name in the tip and to a voice, and the open one keeps its
     * word. The panel's own width decides, not the window's: the splitter
     * moves it too.
     */
    #[Test]
    public function test_a_narrow_panel_keeps_every_tab_in_sight(): void
    {
        $stylesheet = self::source(self::STYLESHEET);

        $this->assertSame(1, preg_match('/^\.pg-results \{([^}]*)\}/m', $stylesheet, $panel));
        $this->assertStringContainsString('container: pg-answers / inline-size;', $panel[1]);
        $this->assertSame(1, preg_match('/@container pg-answers \(max-width: 46rem\) \{\s*\.pg-tab:not\(\[aria-selected="true"\]\) \{([^}]*)\}/', $stylesheet, $compact));
        $this->assertStringContainsString('font-size: 0;', $compact[1], 'The word is folded for the eye, still the tab\'s name for a voice.');

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"?><body>'.self::source(self::INCLUDE).'</body>', \LIBXML_NOERROR | \LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $tabs = (new \DOMXPath($document))->query('//*[@role="tab"]');
        $this->assertNotFalse($tabs);
        foreach ($tabs as $tab) {
            $this->assertInstanceOf(\DOMElement::class, $tab);
            $this->assertSame(trim((string) $tab->firstElementChild?->nextSibling?->textContent), $tab->getAttribute('title'), 'A tab folded to its icon names itself in its tip.');
        }
    }

    // --- Tree ----------------------------------------------------------------

    /**
     * The row says a quantifier the way the pattern says it: \d{4} is
     * "{4}", not "{4,4}"; a star is a star.
     */
    #[Test]
    public function test_a_quantifier_reads_as_it_is_written(): void
    {
        $notation = self::between(self::source(self::SCRIPT), 'function quantifierNotation(node) {', "\n  }\n");

        foreach (["return '*';", "return '+';", "return '?';", "'{' + node.min + '}'", "'{' + node.min + ',}'", "'{' + node.min + ',' + node.max + '}'"] as $form) {
            $this->assertStringContainsString($form, $notation);
        }
        $describe = self::between(self::source(self::SCRIPT), 'function describeRow(node) {', "\n  }\n");
        $this->assertStringContainsString("case 'quantifier': detail = quantifierNotation(node) + ' ' + node.mode; break;", $describe);
    }

    /**
     * A tree folds, as every tree of an IDE does: a chevron on the rows
     * that have children, the keys of the tree pattern — right opens, then
     * enters; left closes, then climbs — and up and down skip what a fold
     * hides.
     */
    #[Test]
    public function test_the_tree_folds_by_the_chevron_and_by_the_keys(): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertStringContainsString("var toggle = text('span', 'tree-toggle' + (children.length ? '' : ' is-leaf'));", $script, 'Every row keeps the chevron\'s room, so the names line up.');
        $this->assertStringContainsString("toggle.setAttribute('aria-hidden', 'true');", $script, 'The state is the item\'s aria-expanded; the chevron is for the eye.');
        $fold = self::between($script, 'function setExpanded(index, open) {', "\n  }\n");
        $this->assertStringContainsString("setAttribute('aria-expanded', open ? 'true' : 'false')", $fold);
        $keys = self::between($script, "el.treeNodes.addEventListener('keydown', function (event) {", "\n  });\n");
        $this->assertStringContainsString('isExpanded(index)', $keys);
        $this->assertStringContainsString('setExpanded(index, true)', $keys, 'Right opens a closed row.');
        $this->assertStringContainsString('setExpanded(index, false)', $keys, 'Left closes an open one.');
        $this->assertStringContainsString('visibleStep(index, 1)', $keys, 'Down skips what a fold hides.');
        $this->assertStringContainsString('visibleStep(index, -1)', $keys);
        $this->assertStringContainsString("event.target.closest('.tree-toggle')", $script, 'A click on the chevron folds.');

        $stylesheet = self::source(self::STYLESHEET);
        $this->assertSame(1, preg_match('/^\.tree-item\[aria-expanded="false"\] > \.tree-children \{([^}]*)\}/m', $stylesheet, $folded));
        $this->assertStringContainsString('display: none;', $folded[1]);
        $this->assertSame(1, preg_match('/^\.tree-item\[aria-expanded="true"\] > \.tree-row \.tree-toggle::before \{([^}]*)\}/m', $stylesheet, $open));
        $this->assertStringContainsString('rotate(90deg)', $open[1], 'The chevron pivots on the open row, the dialect of every tree of this web.');
    }

    /**
     * The line that reads the node under the pointer stands at the foot of
     * the panel, not under the last row: a long tree no longer pushes what
     * the pointer asks for out of sight.
     */
    #[Test]
    public function test_the_node_detail_stays_in_sight_under_a_long_tree(): void
    {
        $this->assertSame(1, preg_match('/^\.tree-detail \{([^}]*)\}/m', self::source(self::STYLESHEET), $detail));
        $this->assertStringContainsString('position: sticky;', $detail[1]);
        $this->assertStringContainsString('bottom: 0;', $detail[1]);
        $this->assertStringContainsString('background: var(--panel);', $detail[1], 'Opaque: the rows scroll under it, never through it.');
    }

    /**
     * The node the pointer is on lights the field the way it lights the
     * tree's own pattern: a tint and a line under it. A box drawn round
     * each piece the field's colors cut it into read as a row of tiles.
     */
    #[Test]
    public function test_the_field_lights_a_node_as_the_tree_s_pattern_does(): void
    {
        $stylesheet = self::source(self::STYLESHEET);

        $this->assertSame(1, preg_match('/^\.pg-mirror \.pg-mark-node \{([^}]*)\}/m', $stylesheet, $field));
        $this->assertStringContainsString('background: var(--amber-tint);', $field[1]);
        $this->assertStringContainsString('box-shadow: inset 0 -2px 0 var(--amber);', $field[1], 'A line under the node, as in the tree\'s pattern.');
        $this->assertStringNotContainsString('inset 0 0 0', $field[1], 'No box: the pieces would each draw their own.');
    }

    // --- Diagnostics ---------------------------------------------------------

    /**
     * A diagnostic's range is a way to it: a click selects its bytes in the
     * field, a pointer on the item lights them there first.
     */
    #[Test]
    public function test_a_diagnostic_range_leads_to_its_bytes_in_the_field(): void
    {
        $script = self::source(self::SCRIPT);

        $reveal = self::between($script, 'function revealRange(start, end) {', "\n  }\n");
        $this->assertStringContainsString('unitRange(current.payload, start, end)', $reveal, 'The bytes the engine counts, in the units the field counts.');
        $this->assertStringContainsString('el.pattern.setSelectionRange(', $reveal);
        $this->assertStringContainsString('el.pattern.focus();', $reveal);
        $goto = self::between($script, 'function rangeButton(label, start, end) {', "\n  }\n");
        $this->assertStringContainsString("'pg-goto'", $goto);
        $this->assertStringContainsString('revealRange(start, end)', $goto);
        $this->assertStringContainsString("'mouseenter'", $goto, 'Pointing lights the bytes before a click selects them.');

        $lint = self::between($script, 'function renderLint(findings) {', "\n  }\n");
        $this->assertStringContainsString('rangeButton(', $lint);
        $errors = self::between($script, 'function renderErrors(payload) {', "\n  }\n");
        $this->assertStringContainsString('rangeButton(', $errors);
        $mirror = self::between($script, 'function renderPatternMirror(payload, regex, lint) {', "\n  }\n");
        $this->assertStringContainsString('if (hoverRange) {', $mirror, 'The field lights the range the pointer is on.');
    }

    #[Test]
    public function test_the_diagnostics_count_by_severity_and_keep_the_badge_beside_the_message(): void
    {
        $lint = self::between(self::source(self::SCRIPT), 'function renderLint(findings) {', "\n  }\n");
        $this->assertStringContainsString('severityCounts(findings)', $lint, 'Two findings say which: "1 warning, 1 info".');

        $stylesheet = self::source(self::STYLESHEET);
        $this->assertSame(1, preg_match('/^\.pg-diag-head \{([^}]*)\}/m', $stylesheet, $head));
        $this->assertStringContainsString('flex-wrap: nowrap;', $head[1], 'A long message wraps in its own column, never under its badge.');
        $this->assertSame(1, preg_match('/^\.pg-diag-badge \{([^}]*)\}/m', $stylesheet, $badge));
        $this->assertStringContainsString('flex: none;', $badge[1]);
        $this->assertSame(1, preg_match('/^\.pg-goto \{([^}]*)\}/m', $stylesheet, $goto));
        $this->assertStringContainsString('cursor: pointer;', $goto[1]);
    }

    // --- ReDoS ---------------------------------------------------------------

    #[Test]
    public function test_the_verdict_s_actions_say_what_they_do_beside_them(): void
    {
        $stylesheet = self::source(self::STYLESHEET);
        $this->assertSame(1, preg_match('/^\.pg-tool-row > \.pg-tool-line \{([^}]*)\}/m', $stylesheet, $line), 'A button and the words that say what it does share a line.');
        $this->assertStringContainsString('flex: 1 1 14rem;', $line[1]);
        $this->assertStringContainsString('margin: 0;', $line[1]);

        $redos = self::between(self::source(self::SCRIPT), 'function renderRedos(panel, payload) {', "\n  }\n");
        $this->assertStringContainsString('rangeButton(hotspot.pattern, hotspot.start, hotspot.end)', $redos, 'A hotspot leads to its bytes, as a diagnostic does.');
        $this->assertStringContainsString("'Suggested (verify behavior): '", $redos, 'A recommendation is split into what is wrong and what to try.');
        $this->assertStringContainsString("'pg-hint-fix'", $redos);
    }

    /**
     * The headline and the witness read as the library writes them: "or
     * more" where a worse cost was found possible, and the least n the
     * attack costs something from, or why none is said. The words are the
     * library's own, which the driver gives the page: it decides none of
     * them, and writes the numbers its way. An attack the text field cannot
     * hold is offered for no verdict, only a polynomial one is called so,
     * and one of no known length is told apart from one too long.
     */
    #[Test]
    public function test_the_verdict_says_or_more_and_from_which_n_it_costs(): void
    {
        $redos = self::withoutComments(self::between(self::source(self::SCRIPT), 'function renderRedos(panel, payload) {', "\n  }\n"));
        $this->assertStringContainsString("(redos.degree ? ', degree ' + redos.degree + (redos.lower_bound ? ' or more' : '') : '')", $redos);

        $witness = self::between($redos, "var witnessLine = text('p', 'pg-tool-line');", 'panel.appendChild(witnessLine);');
        $this->assertStringContainsString("witnessLine.appendChild(text('span', null, leastRepetitions(redos.least === undefined && witness.min_repetitions ? ', n >= ' + witness.min_repetitions + ' without the JIT' : redos.least)));", $witness, 'A driver from before the words still gives the number.');
        $this->assertLessThan(strpos($witness, 'leastRepetitions(redos.least'), strpos($witness, 'if (witness.suffix) {'), 'After the whole text, as in "a" x n . "!", n >= 5000.');
        // Whatever the two numbers are, what follows the text is what
        // RedosWitness::render() writes there.
        require_once PlaygroundDriver::TREE_DRIVER;
        foreach (['', '!', 'x"', '" x n'] as $suffix) {
            foreach ([[0, 0], [5_000, 500_001], [5_000, 5_000], [5_000, null], [null, 500_001], [null, null]] as [$interpreted, $underJit]) {
                $given = new RedosWitness('', 'a', $suffix, false, minRepetitions: $interpreted, minRepetitionsUnderJit: $underJit);
                $text = (new RedosWitness('', 'a', $suffix, false))->render();
                $this->assertStringEndsWith('"'.('' === $suffix ? ' x n' : ''), $text, 'Zeros add nothing.');
                $this->assertSame($given->render(), $text.phpregex_playground_least($given->render(), $given->suffix));
            }
        }
        $least = self::withoutComments(self::between(self::source(self::SCRIPT), 'function leastRepetitions(said) {', "\n  }\n"));
        $this->assertSame("function leastRepetitions(said) { return (said || '').replace('>=', '≥').replace(/\\d+/g, function (count) { return spaced(Number(count)); });", trim((string) preg_replace('/\s+/', ' ', $least)), 'No case is told apart here: none can be taken for another.');

        $this->assertStringContainsString("? 'Polynomial: not demonstrable under the ' + SUBJECT_CAP + '-byte subject cap.'", $redos);
        $this->assertStringContainsString(": witness.min_repetitions === null\n            ? 'No subject is known to show the cost on this engine.'", $redos);
        $this->assertStringContainsString(": 'The subject field cannot hold the attack: it takes UTF-8 text, of ' + SUBJECT_CAP + ' bytes at most.'", $redos, 'An attack of bytes that are not UTF-8 is withheld however short.');
    }

    // --- Translate -----------------------------------------------------------

    /**
     * The translation is checked where it will run: the browser's own
     * JavaScript engine matches the text, in a worker that a pattern that
     * backtracks cannot freeze the page from, and the panel says whether
     * it finds what PHP found.
     */
    #[Test]
    public function test_a_javascript_translation_is_checked_in_this_browser(): void
    {
        $script = self::source(self::SCRIPT);

        $check = self::withoutComments(self::between($script, 'function checkInBrowser(panel, result) {', "\n  }\n"));
        $this->assertStringContainsString("new Blob([PARITY_WORKER], { type: 'text/javascript' })", $check, 'A worker of its own: the page never runs the pattern on its main thread.');
        $this->assertStringContainsString('worker.terminate();', $check);
        $this->assertStringContainsString('PARITY_TIMEOUT_MS', $check, 'A pattern that backtracks in JavaScript too is stopped, and said.');
        $this->assertStringContainsString('current.payload.matches', $check, 'Compared with what PHP found on the same text.');
        // …with the occurrences PHP found, the count the driver keeps apart
        // under `found` — for the function the visitor chose returns another
        // count: one match under preg_match(), pieces under preg_split() —
        // and never with that one, but where the key is missing.
        $this->assertStringContainsString('matches.found', $check, 'The occurrences PHP found are read under their own key.');
        preg_match_all('/(\w+)\s*=\s*[^\n;]*matches\.found/', $check, $kept);
        $found = array_values(array_unique($kept[1] ?? []));
        preg_match_all('/answer\.count\s*[!=]==?\s*([^;)]*)|\b(\w+)\s*[!=]==?\s*answer\.count/', $check, $compared, \PREG_SET_ORDER);
        $this->assertNotSame([], $compared, 'The count of JavaScript is compared with a count of PHP.');
        foreach ($compared as $comparison) {
            $ofPhp = trim('' !== ($comparison[1] ?? '') ? $comparison[1] : ($comparison[2] ?? ''));
            if (1 === preg_match('/^\d/', $ofPhp)) {
                // Compared with a number written there — one, for the singular.
                continue;
            }
            $this->assertTrue(1 === preg_match('/matches\.found/', $ofPhp) || \in_array($ofPhp, $found, true), 'Compared with the occurrences PHP found, never with what the function returned: a cap of 500 sets beside 1401 occurrences is no difference.');
        }
        $this->assertStringContainsString('URL.revokeObjectURL(', $check);
        $this->assertStringContainsString('subject.matchAll(', $script, 'Every match, as preg_match_all walks them.');

        $render = self::between($script, 'function renderTranspile(panel, payload, announceResult) {', "\n  }\n");
        $this->assertStringContainsString("toolSettings.transpile.target === 'js'", $render, 'Only JavaScript runs here; Python and the HTML attribute are not checked.');
        $this->assertStringContainsString('checkInBrowser(panel, result)', $render);
        $this->assertStringContainsString("codeRow(panel, 'Literal', result.literal", $render, 'The literal and the constructor each have a row and a copy of their own.');
        $this->assertStringContainsString("codeRow(panel, 'Constructor', result.constructor", $render);

        $stylesheet = self::source(self::STYLESHEET);
        foreach (['.pg-parity.is-same', '.pg-parity.is-different', '.pg-parity.is-stopped'] as $state) {
            $this->assertStringContainsString($state, $stylesheet);
        }
    }

    /**
     * A new text sends the match again, and the open translation is drawn
     * from its cache meanwhile: the check waits for PHP's matches, and runs
     * once they arrive — on the same pattern, the same text, the same PHP.
     */
    #[Test]
    public function test_the_browser_check_runs_once_the_new_match_arrives(): void
    {
        $script = self::source(self::SCRIPT);

        $check = self::between($script, 'function checkInBrowser(panel, result) {', "\n  }\n");
        $this->assertStringContainsString('matches.pending', $check, 'No check against a match still on its way.');
        $match = self::between($script, "} else if (request.type === 'match') {", "} else if (request.type === 'lint') {");
        $this->assertStringContainsString('current.regex === request.regex && current.subject === request.subject', $match, 'Only the answer to the input on the screen.');
        $this->assertSame(1, preg_match("/if \\(activeTool === 'transpile' && toolSettings\\.transpile\\.target === 'js' && fieldsRead\\(request\\)\\) \\{\\s*renderTool\\('transpile', false\\);/", $match), 'The open JavaScript translation is drawn again, and checked, with the matches that just came, while the fields still hold their input.');
    }

    /**
     * The translation is checked against the matches PHP kept, not against
     * every one it found: preg_match() keeps one set, and the page shows
     * five hundred at most. With /./ on "abc" under preg_match() the
     * verdict said « JavaScript finds the same 3 matches » after comparing
     * the first alone (found on the real page). When fewer matches were
     * compared than the engine found, the verdict says how many it compared.
     */
    #[Test]
    public function test_the_browser_check_says_when_it_compared_the_first_matches_only(): void
    {
        $check = self::withoutComments(self::between(self::source(self::SCRIPT), 'function checkInBrowser(panel, result) {', "\n  }\n"));

        $this->assertSame(1, preg_match('/if \(differs === -1 && answer\.count === found\) \{(.*?)\n\s*\} else if \(differs !== -1\) \{/s', $check, $same), 'The branch of a same count.');
        // Whether every match found was compared: the matches kept against the ones found.
        $this->assertSame(1, preg_match('/([\w$]+)\.length < ([\w$]+)\b/', $same[1], $fewer), 'The matches kept are held against the ones found.');
        $this->assertSame(1, preg_match('/([\w$]+)\s*=\s*matches\.sets\.map\(/', $check, $kept), 'The matches PHP kept.');
        $this->assertSame($kept[1], $fewer[1], 'The matches PHP kept are what was compared.');
        // …and the verdict of that case says it: the first matches, of those found.
        $this->assertMatchesRegularExpression('/\x27first \x27/', $same[1]);
        $this->assertStringContainsString("+ found + ' found", $same[1]);
    }

    /**
     * The PHP version was changed while a match was on its way. The marks
     * and the block were held back — they answered the fields alone —, but
     * the diagnostics of the old version were drawn under the version
     * chosen since (found on the real page). Nothing of that answer is
     * drawn: the run of the version chosen answers next.
     */
    #[Test]
    public function test_nothing_of_a_match_asked_for_another_php_version_is_drawn(): void
    {
        $match = self::between(self::source(self::SCRIPT), "} else if (request.type === 'match') {", "} else if (request.type === 'lint') {");

        // The version is asked first, alone: what follows is the whole drawing of the answer.
        $this->assertSame(1, preg_match('/\n(\s*)if \(request\.version === chosen\) \{\n(.*?)\n\1\}/s', $match, $version), 'The version the answer was asked for is the version chosen.');
        foreach (['current.payload.matches = payload.matches;', 'renderSubjectMarks(current.payload, request.subject);', 'renderCall(current.payload);', 'renderErrors(current.payload);', 'renderTreeError(current.payload);'] as $drawn) {
            $this->assertStringContainsString($drawn, $version[2], $drawn.' is drawn for the version chosen alone.');
        }
        // …and nothing of it before: an answer of another version changes nothing.
        $asked = strpos($match, 'if (request.version === chosen) {');
        $this->assertIsInt($asked);
        $this->assertStringNotContainsString('current.payload.', substr($match, 0, $asked));
    }

    // --- Samples -------------------------------------------------------------

    #[Test]
    public function test_a_sample_draws_the_whitespace_the_eye_cannot_see(): void
    {
        $script = self::source(self::SCRIPT);
        $draw = self::between($script, 'function drawWhitespace(target, value) {', "\n  }\n");
        foreach (["' ': '\\u00B7'", "'\\t': '\\u2192'", "'\\n': '\\u21B5'"] as $glyph) {
            $this->assertStringContainsString($glyph, $draw);
        }
        $this->assertStringContainsString("'pg-ws'", $draw);
        $samples = self::between($script, 'function renderSamples(panel, answer, announceResult) {', "\n  }\n");
        $this->assertStringContainsString('drawWhitespace(chip, sample)', $samples);
        $this->assertStringContainsString("chip.setAttribute('aria-label'", $samples, 'A voice reads the sample, not the dots that draw its spaces.');

        $this->assertSame(1, preg_match('/^\.pg-ws \{([^}]*)\}/m', self::source(self::STYLESHEET), $ws));
        $this->assertStringContainsString('color: var(--ink-soft);', $ws[1]);
    }

    // --- Format --------------------------------------------------------------

    #[Test]
    public function test_a_laid_out_pattern_can_take_the_field_s_place(): void
    {
        $format = self::between(self::source(self::SCRIPT), 'function renderFormat(panel, payload, announceResult) {', "\n  }\n");

        $this->assertStringContainsString("toolButton('Use in the field'", $format);
        $this->assertStringContainsString('el.pattern.value = result.pattern;', $format);
        $this->assertStringContainsString("el.pattern.dispatchEvent(new Event('input', { bubbles: true }));", $format, 'An edit of the field like any other: the address and the counts follow.');
        $this->assertStringContainsString('if (result.changed) {', $format, 'Offered only when there is something to use.');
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
        self::assertNotFalse($start, $from);
        $end = strpos($haystack, $to, $start + \strlen($from));

        return substr($haystack, $start, false === $end ? null : $end - $start);
    }

    private static function source(string $path): string
    {
        return (string) file_get_contents($path);
    }
}
