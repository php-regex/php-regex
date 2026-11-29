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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The address of the playground. It carried three keys, written plainly;
 * it now carries eight — the function and its flags, the replacement, the
 * limit, the second pattern — and is compressed past 800 characters,
 * while the links the documentation published keep opening. The tests
 * read the script as the page ships it.
 */
#[Group('documentation')]
final class PlaygroundLinksTest extends TestCase
{
    private const SCRIPT = PlaygroundDriver::ROOT.'/docs/assets/js/playground.js';

    /**
     * The eight keys of a link: the three it always carried — the pattern,
     * the text and the PHP version —, then the five the call of a function
     * and the Compare tab bring: the function, its flags by name, the
     * replacement, the limit and the second pattern.
     */
    private const KEYS = ['pattern', 'subject', 'php', 'function', 'flags', 'replacement', 'limit', 'with'];

    /**
     * The keys the call of the function brings, which callState() holds.
     */
    private const CALL_KEYS = ['function', 'flags', 'replacement', 'limit'];

    #[Test]
    public function test_the_state_of_a_link_holds_the_eight_keys_read_from_the_fields(): void
    {
        $script = self::source(self::SCRIPT);
        $state = self::between($script, 'function linkState() {', "\n  }\n");

        // The keys of the call come whole — callState() spread or merged
        // into the state, directly or through the name its answer was
        // kept under — or they are written one by one, and none is
        // missing.
        $fromCall = 1 === preg_match('/callState\(\)/', $state);
        $whole = 1 === preg_match('/\.\.\.\s*callState\(\)|Object\.assign\([^;]*callState\(\)/', $state);
        if (!$whole && 1 === preg_match('/(\w+)\s*=\s*callState\(\);/', $state, $kept)) {
            $whole = 1 === preg_match('/\.\.\.\s*'.preg_quote($kept[1], '/').'\b|Object\.assign\([^;]*\b'.preg_quote($kept[1], '/').'\b/', $state);
        }
        $listed = 0;
        foreach (self::CALL_KEYS as $key) {
            $listed += (int) (1 === preg_match('/(?<![\w$.])'.$key.':/', $state));
        }
        foreach (self::KEYS as $key) {
            $written = 1 === preg_match('/(?<![\w$.])'.$key.':/', $state);
            $this->assertTrue($written || ($fromCall && \in_array($key, self::CALL_KEYS, true) && ($whole || 0 === $listed)), 'The state holds '.$key.'.');
        }
        $this->assertStringContainsString('el.pattern.value', $state, 'The pattern: the one in the field.');
        $this->assertStringContainsString('el.subject.value', $state, 'The text: the one in the field.');
        $this->assertStringContainsString('chosen', $state, 'The PHP version, as today.');
        $this->assertMatchesRegularExpression('/join\(\x27,\x27\)/', self::flow($script, $state), 'The flags by their names, joined by commas.');
    }

    #[Test]
    public function test_a_readable_link_is_the_state_after_the_hash_without_its_empty_keys(): void
    {
        $script = self::source(self::SCRIPT);
        $plain = self::between($script, 'function linkPlain(state) {', "\n  }\n");

        $this->assertStringContainsString('URLSearchParams', self::flow($script, $plain), 'The readable form is the one the page always wrote, and the documentation\'s links are written in.');
        $this->assertStringNotContainsString('HASH_PREFIX', $plain, 'Under no marker: a readable link opens in every browser.');
        // Every key, each on its own: a form that wrote one of them alone
        // would pass a check by any one of them.
        $plain = self::withoutComments($plain);
        foreach (self::KEYS as $key) {
            $this->assertSame(1, preg_match('/\x27'.$key.'\x27|state\.'.$key.'\b/', $plain), 'The key '.$key.' is written by the readable form.');
        }
        // However the page words it — a comparison with the empty string,
        // or a value taken for what it holds — an empty key is left out.
        $empty = '/ [!=]==? [\'"]{2}|[\'"]{2} [!=]==?|if \((?:!)?[\w.$\[\]]+\) \{|&&\s*params\.set\(/';
        $this->assertTrue(1 === preg_match($empty, $plain) || 1 === preg_match('/ [!=]==? [\'"]{2}|[\'"]{2} [!=]==?|&&\s*params\.set\(/', self::flow($script, $plain)), 'An empty key is left out.');
    }

    #[Test]
    public function test_a_long_link_is_the_base64_of_a_raw_deflate_of_the_state(): void
    {
        $script = self::source(self::SCRIPT);
        $compressed = self::between($script, 'function linkCompressed(state) {', "\n  }\n");
        $flow = self::flow($script, $compressed, 2);

        $this->assertStringContainsString('JSON.stringify(', $flow, 'The state as JSON,');
        $this->assertMatchesRegularExpression('/\bv\s*:\s*2\b/', $flow, 'marked version 2,');
        // In UTF-8: through the page's own encoder, or a new one.
        $this->assertMatchesRegularExpression('/new TextEncoder\b|\bencoder\.encode\(/', $flow, 'in UTF-8,');
        $this->assertStringContainsString('CompressionStream', $flow);
        $this->assertStringContainsString("'deflate-raw'", $flow, 'deflated raw: no header, no checksum,');
        $alphabet = 1 === preg_match('/0123456789-_\x27/', $flow);
        $converted = str_contains($flow, 'btoa(') && 1 === preg_match('/\.replace\([^\n]*[+=\/][^\n]*\)/', $flow);
        $this->assertTrue($alphabet || $converted, 'as base64url: the alphabet A-Za-z0-9-_, and no padding.');
        $this->assertStringContainsString('HASH_PREFIX', $compressed, 'All of it under the marker.');
        // …the whole state: the function that cuts it at the caps names each
        // key of a link, each on its own.
        $cut = self::withoutComments(self::between($script, 'function cutLink(state) {', "\n  }\n"));
        foreach (self::KEYS as $key) {
            $this->assertMatchesRegularExpression('/\b'.$key.':/', $cut, 'The key '.$key.' travels in the compressed form.');
        }
    }

    #[Test]
    public function test_a_link_is_written_readable_unless_it_is_long(): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertMatchesRegularExpression('/var LINK_PLAIN_MAX = 800;/', $script, 'The readable form holds up to 800 characters.');
        $this->assertMatchesRegularExpression('/var HASH_PREFIX = \x27c=\x27;/', $script, 'And the compressed one is marked so.');

        $choice = '';
        foreach (self::functions($script) as $function) {
            if (str_contains($function['body'], 'LINK_PLAIN_MAX')) {
                $choice .= "\n".self::flow($script, $function['body']);
            }
        }
        $this->assertNotSame('', $choice, 'The threshold is read where the form of a link is decided.');
        $this->assertStringContainsString('linkPlain(', $choice, 'The readable form is built first.');
        $this->assertMatchesRegularExpression('/\.length\s*<=\s*LINK_PLAIN_MAX|LINK_PLAIN_MAX\s*>=\s*[\w.]+\.length|\.length\s*>\s*LINK_PLAIN_MAX|LINK_PLAIN_MAX\s*<\s*[\w.]+\.length/', $choice, 'And kept while it fits in 800 characters: 800 itself included.');
        $this->assertStringContainsString('linkCompressed(', $choice, 'Past it, the compressed one is built');
        $this->assertMatchesRegularExpression('/typeof CompressionStream|\x27CompressionStream\x27 in window|window\.CompressionStream/', $choice, 'unless the browser has no CompressionStream: there the readable form is kept, however long.');
        $plain = strpos($choice, 'linkPlain(');
        $long = strpos($choice, 'linkCompressed(');
        $this->assertNotFalse($plain);
        $this->assertNotFalse($long);
        $this->assertLessThan($long, $plain, 'The readable form is tried before any is compressed.');
    }

    /**
     * The address is computed in advance at each run: the click on « Copy
     * link » or « Share » reads a string that is there — Safari forgets the
     * gesture of the visitor at the first await —. The bar is written by
     * the same computation: one builder, the fields as they stand at that
     * moment, never the request's.
     */
    #[Test]
    public function test_the_copied_address_and_the_address_bar_come_from_one_builder(): void
    {
        $script = self::source(self::SCRIPT);

        // A plain function, returning a string that is ready.
        $copy = self::withoutComments(self::between($script, 'function sandboxAddress() {', "\n  }\n"));
        $this->assertDoesNotMatchRegularExpression('/\basync\b|\.then\(|\bawait\b|\bPromise\b/', $copy, 'sandboxAddress() waits for nothing.');
        $this->assertSame(1, preg_match('/^\s*return ([\w$]+);/m', $copy, $ready), 'It returns the address kept ready.');

        // …kept where the bar is written: the same hash, under the same origin.
        $bar = self::withoutComments(self::flow($script, self::between($script, 'function writeHash(request) {', "\n  }\n"), 2));
        $kept = '(?<![\w$.])'.preg_quote($ready[1], '/').'\s*=[^\n;]*';
        $this->assertMatchesRegularExpression('/'.$kept.'\x27#\x27/', $bar, 'The address kept ready is written with the hash of the bar: one builder.');
        $this->assertMatchesRegularExpression('/'.$kept.'window\.location\.origin \+ window\.location\.pathname/', $bar, 'The copied address is a whole one: it pastes anywhere.');
        $this->assertStringContainsString('linkState()', $bar, 'The address is built from the fields.');
        $this->assertTrue(str_contains($bar, 'LINK_PLAIN_MAX') || (str_contains($bar, 'linkPlain(') && str_contains($bar, 'linkCompressed(')), 'It takes the one path that decides its form.');
        foreach (['request.regex', 'request.subject', 'request.version'] as $stale) {
            $this->assertStringNotContainsString($stale, $bar, 'The address of the bar is not the request\'s: it is what the fields say at that moment.');
        }

        // And the click reads what is ready: neither « Copy link » nor
        // « Share » waits for a promise.
        $clicks = 0;
        foreach (['pg-link-copy', 'pg-link-native'] as $control) {
            preg_match_all('/(\w+): (?:Array\.prototype\.slice\.call\()?root\.querySelector(?:All)?\(\x27[^\x27]*'.preg_quote($control, '/').'[^\x27]*\x27\)/', $script, $held);
            foreach (array_unique($held[1]) as $name) {
                // The handler: from its head to the first line that closes it.
                preg_match_all('/\b'.preg_quote($name, '/').'\.addEventListener\(\x27click\x27, (?:async )?function \(\) \{\n((?:(?!\n[ ]*\}\);).)*)\n[ ]*\}\);/s', $script, $handlers, \PREG_SET_ORDER);
                foreach ($handlers as $handler) {
                    $clicks++;
                    $click = self::withoutComments($handler[1]);
                    $this->assertDoesNotMatchRegularExpression('/\.then\(|\bawait\b/', $click, 'The click reads a string that is ready: it waits for no promise.');
                    $this->assertStringContainsString('sandboxAddress()', $click, 'And it is the address kept ready that it reads.');
                }
            }
        }
        $this->assertGreaterThan(0, $clicks, 'The script holds the clicks of « Copy link » and « Share ».');
    }

    /**
     * An address is kept for the state it was built for, and for no other.
     * The fields move on while it stands: a keystroke waits for its run, a
     * run is asked and its address is still being compressed. A click in
     * either moment copied the previous state (measured): the address kept
     * is compared with the fields as they stand, and the readable form —
     * which takes no time and loses no gesture — is built again when they
     * differ. Where the bar is written, the state the hash was built for
     * is what the address is kept for.
     */
    #[Test]
    public function test_the_address_kept_is_kept_for_the_state_it_was_built_for(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));

        $copy = self::between($script, 'function sandboxAddress() {', "\n  }\n");
        $this->assertSame(1, preg_match('/var ([\w$]+) = JSON\.stringify\(linkState\(\)\);\s*if \(([\w$]+) === null \|\| ([\w$]+) !== \1\) \{/', $copy, $kept), 'The address kept is given back only for the state of the fields as they stand.');
        $kept = [null, $kept[2], $kept[3]];
        $this->assertMatchesRegularExpression('/\{[^}]*'.preg_quote($kept[1], '/').'\s*=[^\n]*linkPlain\(linkState\(\)\)/', $copy, 'Else the readable form of the fields is built at once.');
        $this->assertMatchesRegularExpression('/\{[^}]*'.preg_quote($kept[2], '/').'\s*= state;/', $copy, 'And kept for that state.');

        $bar = self::between($script, 'function writeHash(request) {', "\n  }\n");
        $this->assertSame(1, preg_match('/\n\s*var ([\w$]+) = linkState\(\);\n/', $bar, $state), 'The bar is built from the fields as they stand at that moment.');
        $this->assertStringContainsString('linkHash('.$state[1].')', $bar);
        $this->assertMatchesRegularExpression('/'.preg_quote($kept[2], '/').'\s*= JSON\.stringify\('.$state[1].'\);/', $bar, 'The state the hash was built for is what its address is kept for.');
    }

    /**
     * The writer of a link cuts a field at its cap, and the page that opens
     * the link cannot know it: its reader warns only of what the link itself
     * brings over. So it is said as the link leaves: the copy names the
     * fields the link cut, judged by what the writer leaves of them.
     */
    #[Test]
    public function test_the_copy_says_when_the_link_leaves_part_of_a_field(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));

        // The sentence: what the writer leaves of each field, beside the field.
        $notices = [];
        foreach (self::functions($script) as $function) {
            if (str_contains($function['body'], 'cutLink(') && 1 === preg_match('/\[[\w$]+\[\d\]\]\s*!==\s*[\w$]+\[[\w$]+\[\d\]\]/', $function['body'])) {
                $notices[] = $function['name'];
            }
        }
        $this->assertNotEmpty($notices, 'A function of the page says what a link cuts.');
        $notice = '(?:'.implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $notices)).')';

        // …and the copy reads it: « Copied: the link, the replacement was cut. »
        $this->assertSame(1, preg_match('/\bel\.linkCopy\.addEventListener\(\x27click\x27, function \(\) \{\n((?:(?!\n[ ]*\}\);).)*)\n[ ]*\}\);/s', $script, $click), 'The click of « Copy link ».');
        $this->assertMatchesRegularExpression('/copyText\(sandboxAddress\(\), [\w$]+ \? \x27the link, \x27 \+ [\w$]+ : \x27the link\x27,/', self::withoutComments($click[1]), 'The copy names the cut, and only then.');
        $this->assertMatchesRegularExpression('/^\s*var [\w$]+ = '.$notice.'\(\);$/m', self::withoutComments($click[1]), 'Read from the sentence of the cuts.');
        // The share sheet sends the same link: the cut is said there too,
        // before the sheet opens, in the same words.
        $this->assertSame(1, preg_match('/\bel\.linkNative\.addEventListener\(\x27click\x27, function \(\) \{\n((?:(?!\n[ ]*\}\);).)*)\n[ ]*\}\);/s', $script, $share), 'The click of the share button.');
        $shared = self::withoutComments($share[1]);
        $this->assertSame(1, preg_match('/^\s*var ([\w$]+) = '.$notice.'\(\);$/m', $shared, $said), 'The share reads the sentence of the cuts.');
        $this->assertMatchesRegularExpression('/if \('.$said[1].'\) \{\s*announce\(\x27Sharing the link, \x27 \+ '.$said[1].' \+ \x27\.\x27\);\s*setStatus\(\x27Sharing the link, \x27 \+ '.$said[1].' \+ \x27\.\x27, \x27warn\x27\);\s*\}/', $shared, 'And says it before the sheet opens.');
        $this->assertLessThan(strpos($shared, 'navigator.share('), strpos($shared, 'announce('));
    }

    /**
     * A compressed link takes time to open. An edit made before it finished
     * was replaced by the linked pattern, and the linked pattern ran over
     * it: the restoration of a link goes to an untouched page alone, and an
     * edit supersedes it.
     */
    #[Test]
    public function test_an_edit_made_before_the_link_finished_opening_is_kept(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));

        $opened = self::between($script, 'linkRead.then(function (fromHash) {', "\n    });\n");
        $this->assertSame(1, preg_match('/if \(fromHash && !([\w$]+)\) \{/', $opened, $touched), 'The link restores the page only when no gesture came yet.');
        // …and the name is what a gesture of the visitor sets.
        $this->assertMatchesRegularExpression('/^\s*'.preg_quote($touched[1], '/').' = true;/m', $script);
        // The other way out of the link paints the sample, which writes the
        // pattern and the text: it paints an untouched page alone too, and
        // an edit made while the link was opening is the page's.
        $this->assertSame(1, preg_match('/\} else if \(!'.preg_quote($touched[1], '/').'\) \{\s*paintSample\(\);\s*\}\s*$/', $opened), 'The sample does not paint over an edit either.');
        $this->assertSame(1, substr_count($opened, 'paintSample('), 'And it is painted nowhere else on the way out of the link.');
        $sample = self::between($script, 'function paintSample() {', "\n  }\n");
        $this->assertStringContainsString('el.pattern.value = sample.default.regex;', $sample, 'Painting the sample writes the fields: what the guard keeps an edit from.');
    }

    /**
     * A field is cut at the cap of its bytes, on the boundary of a
     * character: the lead byte of a character that does not fit is left
     * out with its continuation bytes, and a character that ends exactly at
     * the cap stands — a literal U+FFFD too, which stripping a decoded
     * character by its value removed (the first 2 000 bytes of 1 997 ASCII
     * bytes, a U+FFFD and an x end with a whole U+FFFD).
     */
    #[Test]
    public function test_a_link_cuts_a_field_at_the_boundary_of_a_character(): void
    {
        $cut = self::between(self::withoutComments(self::source(self::SCRIPT)), 'function cutAt(value, cap) {', "\n  }\n");

        $this->assertDoesNotMatchRegularExpression('/replace\([^;]*uFFFD/', $cut, 'No decoded character is stripped by its value.');
        $this->assertMatchesRegularExpression('/0x80\b/', $cut, 'The cut walks back over the continuation bytes of a character cut short.');
    }

    /**
     * The limit a link carries enters the field of the limit, and the page
     * keeps a limit only as a safe integer of -1 or more — it runs no
     * other. A link is read by the same rule before it enters the field:
     * one naming 1e21 wrote it on screen, where the page ran none.
     */
    #[Test]
    public function test_a_link_writes_no_limit_the_page_would_not_run(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));

        // The rule of the field: a safe integer of -1 or more.
        $state = self::between($script, 'function callState() {', "\n  }\n");
        $this->assertSame(1, preg_match('/Number\.isSafeInteger\([\w$]+\) && [\w$]+ >= -1/', $state), 'The page keeps a limit only as a safe integer of -1 or more.');

        // The link's limit answers to it, before the field is written.
        $reading = self::between($script, 'function linkLimit(value) {', "\n  }\n");
        $this->assertSame(1, preg_match('/Number\.isSafeInteger\(/', $reading), 'A limit a page cannot count with is no limit in a link either.');
        $this->assertSame(1, preg_match('/>= -1/', $reading), 'Nor one below -1.');
        $fields = self::between($script, 'function readLinkCall(link) {', "\n  }\n");
        $this->assertStringContainsString('link.limit', $fields, 'And the field is written with what it answered.');
        // The rule whole: nothing is rounded to make it pass. A fraction,
        // or a number written another way than in decimal, is no limit of
        // the page, in a link no more than in the field.
        $this->assertStringNotContainsString('Math.trunc(', $reading, 'A limit is never truncated into a whole one.');
        $this->assertMatchesRegularExpression('/'.preg_quote('^-?\d+$', '/').'/', $reading, 'A limit written in a link is read as decimal digits alone.');
    }

    /**
     * The text field holds more than the engine reads — its counter says
     * « 200000 / 10000 bytes » —, and a link was written from the whole of
     * it: 497 characters of compressed link that the page then refused to
     * open (measured), where the reader cuts a text at its cap and says
     * so. A link is written from the state cut at the caps of its fields,
     * as a foreign one is cut when it is read: the page never writes a
     * link it refuses.
     */
    #[Test]
    public function test_a_link_is_written_from_the_state_cut_at_the_caps_of_its_fields(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));

        // The function that cuts a state at the caps of its fields: every
        // field a link carries, each at the cap of its field.
        $capsOf = ['pattern' => 'PATTERN_CAP', 'subject' => 'SUBJECT_CAP', 'replacement' => 'REPLACEMENT_CAP', 'with' => 'PATTERN_CAP'];
        $cutters = [];
        foreach (self::functions($script) as $function) {
            $whole = true;
            foreach ($capsOf as $key => $cap) {
                $whole = $whole && 1 === preg_match('/cutAt\([^;]*\.'.$key.'\b[^;]*\b'.$cap.'\b/', $function['body']);
            }
            if ($whole) {
                $cutters[] = $function['name'];
            }
        }
        $this->assertNotEmpty($cutters, 'One function of the page cuts the state of a link at the caps of its fields.');

        // The two forms a link is written in — the readable one and the
        // compressed one — ask for the cut state before a byte is written.
        foreach (['function linkPlain(state) {', 'function linkCompressed(state) {'] as $head) {
            $writer = self::between($script, $head, "\n  }\n");
            $cut = [];
            foreach ($cutters as $cutter) {
                preg_match('/\b'.preg_quote($cutter, '/').'\(/', $writer, $found, \PREG_OFFSET_CAPTURE);
                if (isset($found[0][1])) {
                    $cut[] = $found[0][1];
                }
            }
            $this->assertNotSame([], $cut, $head.' writes the state cut at the caps of its fields.');
            preg_match('/params\.set\(|JSON\.stringify\(/', $writer, $firstWritten, \PREG_OFFSET_CAPTURE);
            $this->assertNotSame([], $firstWritten, $head.' writes the state.');
            // …and no byte of the state is written before it is cut: the
            // cut is asked first, or it is what the writing is handed.
            $quoted = array_map(static fn (string $cutter): string => preg_quote($cutter, '/'), $cutters);
            $handed = 1 === preg_match('/(?:params\.set|JSON\.stringify)\([^;\n]*\b(?:'.implode('|', $quoted).')\(/', $writer);
            $this->assertTrue($handed || min($cut) < $firstWritten[0][1], $head.' asks for the cut state before a byte of it is written, or hands the writing the cut state.');
        }
    }

    /**
     * A compressed link inflates before it is read, and nothing bounds
     * what a link says: one of 13 676 characters inflated to 10 MB, and put
     * 10 485 720 characters in the pattern field. The read stops past a cap
     * named once, and the link is no link: the defaults stay, and the
     * sentence says the link could not be read here. The cap stands above
     * the largest state a page holds, as a link writes it — a text of
     * 10 000 bytes and three fields of 2 000, a control character costing
     * six in JSON —, or the page refuses a link of its own: at 64 000 a
     * text of 10 000 such bytes was one.
     */
    #[Test]
    public function test_a_link_that_inflates_past_its_cap_is_no_link(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));

        // Read where a compressed link is inflated, and what the inflating calls.
        $inflating = '';
        foreach (self::functions($script) as $function) {
            if (str_contains($function['body'], 'DecompressionStream(')) {
                $inflating .= "\n".self::flow($script, $function['body'], 2);
            }
        }
        $inflating = self::withoutComments($inflating);
        $this->assertNotSame('', $inflating, 'A compressed link is inflated.');

        // The cap is one constant, declared once and compared where the
        // link inflates.
        $this->assertSame(1, preg_match('/\bvar\s+(LINK_INFLATED_CAP)\s*=\s*(\d+)\s*;/', $script, $caps), 'The cap of an inflated link is one constant.');
        $cap = preg_quote($caps[1], '/');
        $this->assertMatchesRegularExpression('/[<>]=?\s*'.$cap.'\b|'.$cap.'\s*[<>]/', $inflating, 'The read is bounded by the cap.');

        // …and it lets through every state a page can hold: each field at
        // its cap, each of its bytes written as six in the JSON of a link.
        $largest = 0;
        foreach (['SUBJECT_CAP' => 1, 'REPLACEMENT_CAP' => 1, 'PATTERN_CAP' => 2] as $field => $held) {
            $this->assertSame(1, preg_match('/\bvar\s+'.$field.'\s*=\s*(\d+)\s*;/', $script, $at), $field.' is one number of bytes.');
            $largest += $held * 6 * (int) $at[1];
        }
        $this->assertGreaterThan($largest, (int) $caps[2], 'The cap stands above the largest state a page holds as a link writes it: a link of the page itself is never refused.');
        // …and past the bound the link is given up where the cap is read,
        // never inflated further.
        $givenUp = false;
        foreach (self::blocks($inflating) as [$head, $from, $to]) {
            if (1 === preg_match('/'.$cap.'\b/', $head) && 1 === preg_match('/[<>]=?/', $head)) {
                $givenUp = $givenUp || 1 === preg_match('/unreadableLink\(|could not be read here\.|return null|reject\(|throw /', substr($inflating, $from, $to - $from));
            }
        }
        $this->assertTrue($givenUp, 'Past the cap the reading gives the link up: it is no link here.');
        $this->assertStringContainsString('unreadableLink(', $inflating, 'And the page says it could not be read here.');
    }

    /**
     * The cap bounds what the page keeps of an inflated link — not what
     * the decompressor inflates before the page can look. Handed the whole
     * link at once, Chrome's decompressor inflates all of it before giving
     * its first piece back: a link of 1.9 MB put the page's heap at
     * 1 459 MB, and the cap said no after (measured). The link is handed
     * over in pieces of a kilobyte: the decompressor asks for the next one
     * as the page reads, and the cap stops the reading after two.
     */
    #[Test]
    public function test_a_compressed_link_is_handed_to_its_decompressor_piece_by_piece(): void
    {
        $script = self::withoutComments(self::source(self::SCRIPT));
        $opening = '';
        foreach (self::functions($script) as $function) {
            if (str_contains($function['body'], 'new DecompressionStream(')) {
                $opening .= "\n".self::flow($script, $function['body'], 2);
            }
        }
        $this->assertStringNotContainsString('new Blob(', $opening, 'The whole link is never handed at once: fed so, the decompressor inflates it all before the page reads a byte.');

        // A stream of the page's own hands the bytes over: pulled, piece
        // by piece, each a slice of the link's bytes.
        $this->assertSame(1, preg_match('/new ReadableStream\(\{[^}]*\bpull\b/', $opening), 'The link enters the decompressor through a stream the page pulls from.');
        $this->assertGreaterThan(0, preg_match_all('/controller\.enqueue\(([^;]*)\);/', $opening, $pieces), 'Each pull hands one piece over.');
        // …of a size declared once, and small: what the cap can refuse
        // must be little more than the cap itself.
        $sizes = [];
        foreach ($pieces[1] as $piece) {
            preg_match_all('/[\w$]+/', $piece, $words);
            foreach (array_unique($words[0]) as $word) {
                if (1 === preg_match('/\bvar\s+'.preg_quote($word, '/').'\s*=\s*(\d+)\s*;/', $script, $declared)) {
                    $sizes[] = (int) $declared[1];
                }
            }
        }
        $this->assertNotSame([], $sizes, 'The size of a piece is one number of bytes.');
        $this->assertLessThanOrEqual(4096, max($sizes), 'A piece is a few kilobytes at most.');
    }

    /**
     * All a link brings is cut at its cap before it enters a field — the
     * pattern, the replacement and the second pattern as the text, 2 000
     * bytes each —, and each cut raises the warning of the text: a link
     * written elsewhere may carry more than the fields of the page hold.
     */
    #[Test]
    public function test_all_a_link_brings_is_cut_at_its_cap(): void
    {
        $script = self::source(self::SCRIPT);

        // Read where the state of a link becomes the page's: the function
        // that cuts the text and keeps the version among the page's.
        $reading = '';
        foreach (self::functions($script) as $function) {
            if (str_contains($function['body'], 'SUBJECT_CAP') && 1 === preg_match('/VERSIONS\.indexOf\(/', $function['body'])) {
                $reading .= "\n".self::flow($script, $function['body'], 2);
            }
        }
        $reading = self::withoutComments($reading);
        $this->assertNotSame('', $reading, 'The state of a link is read into the page.');
        foreach (['pattern' => 'PATTERN_CAP', 'replacement' => 'REPLACEMENT_CAP', 'with' => 'PATTERN_CAP', 'subject' => 'SUBJECT_CAP'] as $key => $cap) {
            // The key itself, or a name it was read under.
            $read = ['\.'.$key.'\b', '(?<![\w$])'.$key.'\s*[,:)\]]'];
            preg_match_all('/(\w+)\s*=[^\n;]*(?:\.'.$key.'\b|(?<![\w$])'.$key.'\s*[,:)\]])/', $reading, $aliased);
            foreach (array_unique($aliased[1] ?? []) as $name) {
                $read[] = '(?<![\w$.])'.preg_quote($name, '/').'\b';
            }
            $cut = false;
            foreach (self::statements($reading, $cap) as $statement) {
                $cut = $cut || 1 === preg_match('/(?:'.implode('|', $read).')/', $statement);
            }
            $this->assertTrue($cut, 'The '.$key.' of a link is cut at '.$cap.' before it enters a field.');
        }
        // …and each cut raises the warning of the text: the flag is set
        // where a length is held against a cap.
        // The flag of the warning is set in the function that holds a
        // length against a cap — there itself, or in what it calls.
        $held = static fn (string $body): bool => 1 === preg_match('/byteLength\(|\.length\b/', $body) && 1 === preg_match('/[<>]=?[^\n;]*(?:\bcap\b|[A-Z_]+_CAP\b)/', $body);
        $warned = false;
        foreach (self::functions($script) as $function) {
            // Set to something but false — made true, or read from what
            // says a cut —, not declared alone.
            $body = self::withoutComments($function['body']);
            $set = false;
            // Given by an assignment, or returned by the function that judged the length.
            preg_match_all('/(?<![\w$.])cut\\s*[=:]\\s*([^;\\n,}]*)/', $body, $given);
            foreach ($given[1] as $value) {
                $set = $set || !str_starts_with(trim($value), 'false');
            }
            if ($set) {
                $warned = $warned || $held($body);
                foreach (self::callees($script, $function['body']) as $callee) {
                    $warned = $warned || $held(self::withoutComments($callee));
                }
            }
        }
        $this->assertTrue($warned, 'A cut raises the warning of the text.');
    }

    #[Test]
    public function test_a_link_is_read_compressed_first_and_readable_otherwise(): void
    {
        $script = self::source(self::SCRIPT);
        $read = self::flow($script, self::between($script, 'function readHash() {', "\n  }\n"), 2);

        $marked = strpos($read, 'HASH_PREFIX');
        $keyed = strpos($read, 'URLSearchParams');
        $this->assertNotFalse($marked, 'A link under the marker is recognised.');
        $this->assertNotFalse($keyed, 'And one written in keys, as the documentation\'s are.');
        $this->assertLessThan($keyed, $marked, 'The marker first: "#c=" is not a key among the others.');
        $this->assertStringContainsString("'deflate-raw'", $read);
        $this->assertStringContainsString('DecompressionStream', $read);
        $this->assertStringContainsString('JSON.parse(', $read);
        foreach (['function', 'flags', 'replacement', 'limit', 'with'] as $key) {
            $this->assertMatchesRegularExpression('/\x27'.$key.'\x27|(?<![\w$.])'.$key.':/', $script, 'A link may carry '.$key.'.');
        }
        // A link written before the new tools opens as it always did.
        $this->assertStringContainsString("'pattern'", $read, 'Without a pattern, it is no link.');
        $this->assertStringContainsString('VERSIONS.indexOf(', $read, 'A PHP version the page does not offer falls back on the chosen one.');
        $this->assertStringContainsString("'preg_match_all'", $read, 'And a link without a function opens on preg_match_all, as the page always ran.');
    }

    #[Test]
    public function test_a_link_this_browser_cannot_read_falls_back_on_the_defaults_and_says_so(): void
    {
        $script = self::source(self::SCRIPT);
        $read = self::flow($script, self::between($script, 'function readHash() {', "\n  }\n"), 2);

        $this->assertStringContainsString("'This link could not be read here.'", $script);
        $this->assertMatchesRegularExpression('/typeof DecompressionStream|\x27DecompressionStream\x27 in window|window\.DecompressionStream/', $read, 'A browser without DecompressionStream says so');
        $this->assertStringContainsString('catch (', $read, 'and so does one that cannot read the stream.');
        $this->assertStringContainsString('return null;', $read, 'Nothing is applied: the page keeps its defaults.');
        foreach (self::functions($script) as $function) {
            if (str_contains($function['body'], "'This link could not be read here.'")) {
                $this->assertMatchesRegularExpression('/setStatus\(|announce\(/', $function['body'], 'Said on the status line, and to the live line.');
            }
        }
        // …in each way a link cannot be read: the branch a browser without
        // DecompressionStream takes, and the one a stream it cannot decode
        // does — the sentence itself, or a function that says it. Read in
        // the reader and in the functions it calls: a form of link may be
        // a function's work.
        $body = self::flow($script, self::between($script, 'function readHash() {', "\n  }\n"));
        $saying = ['\x27This link could not be read here.\x27'];
        foreach (self::functions($script) as $function) {
            if ('' !== $function['name'] && 'readHash' !== $function['name'] && str_contains($function['body'], "'This link could not be read here.'")) {
                $saying[] = '\b'.preg_quote($function['name'], '/').'\(';
            }
        }
        $said = '/'.implode('|', $saying).'/';
        $without = [];
        $caught = [];
        foreach (self::blocks($body) as [$head, $from, $to, $else]) {
            if ('catch' === $head) {
                $caught[] = substr($body, $from, $to - $from);

                continue;
            }
            if (!str_contains($head, 'DecompressionStream')) {
                continue;
            }
            // A browser without the stream: the block of a test that says
            // it is missing, or the else of one that says it is there.
            $missing = 1 === preg_match('/undefined|(?<![!=])!(?!=)\s*(?:window\.)?DecompressionStream/', $head);
            if ($else !== $missing) {
                $without[] = substr($body, $from, $to - $from);
            }
        }
        $this->assertNotSame([], $without, 'A browser without DecompressionStream has its branch.');
        $this->assertNotSame([], $caught, 'A stream that cannot be read has its branch.');
        foreach ([['a browser without DecompressionStream', $without], ['a stream that cannot be read', $caught]] as [$what, $branches]) {
            foreach ($branches as $branch) {
                $branch = (string) $branch;
                $this->assertMatchesRegularExpression($said, $branch, 'The line says the link could not be read: '.$what.' is told so.');
            }
        }
    }

    #[Test]
    public function test_nothing_is_written_before_the_link_of_the_address_is_read_to_its_end(): void
    {
        $script = self::source(self::SCRIPT);
        $read = self::between($script, 'function readHash() {', "\n  }\n");

        $this->assertTrue(str_contains($script, 'async function readHash()') || 1 === preg_match('/new Promise\(|Promise\.resolve\(|\.then\(|\.catch\(/', $read), 'The read is asynchronous: a compressed link is decompressed.');
        $this->assertTrue(self::waitsForTheLink($script, self::between($script, '// --- first paint ---', '})();')), 'The page waits for the link that opened it before its first run.');

        $write = self::flow($script, self::between($script, 'function writeHash(request) {', "\n  }\n"));
        preg_match_all('/(\w+) = readHash\(\);/', $script, $readings);
        $this->assertNotSame([], $readings[1], 'The reading is kept in a promise of its own, to be waited for.');
        $waits = false;
        foreach ($readings[1] as $reading) {
            // The writing waits on that promise — or is asynchronous and
            // awaits it — before any address is built.
            $waits = $waits || 1 === preg_match('/\b'.preg_quote($reading, '/').'\.(?:then|catch|finally)\(|await '.preg_quote($reading, '/').'\b/', $write);
        }
        $this->assertTrue($waits, 'No address is written before the link that opened the page is read to its end: the first write would otherwise erase it.');
    }

    #[Test]
    public function test_the_findings_guard_is_read_again_once_the_compression_is_over(): void
    {
        $script = self::source(self::SCRIPT);
        $write = self::between($script, 'function writeHash(request) {', "\n  }\n");

        // Before anything is built or written…
        $guards = self::guards($script, $write);
        $this->assertNotSame([], $guards, 'A finding\'s address never carries a pattern.');
        $work = \strlen($write);
        foreach (['.then(', 'await ', 'replaceState(', 'linkState(', 'linkPlain(', 'linkCompressed('] as $step) {
            $at = strpos($write, $step);
            if (false !== $at) {
                $work = min($work, $at);
            }
        }
        $this->assertLessThan($work, min($guards), 'And guarded first.');

        // …and again once the compression is over: the page may have
        // become a finding's meanwhile.
        $late = false;
        foreach ([$write, ...self::callees($script, $write)] as $body) {
            $asynchronous = strpos($body, '.then(');
            if (false === $asynchronous) {
                $asynchronous = strpos($body, 'await ');
            }
            $written = strpos($body, 'replaceState(');
            if (false === $asynchronous || false === $written) {
                continue;
            }
            foreach (self::guards($script, $body) as $guard) {
                $late = $late || ($asynchronous < $guard && $guard < $written);
            }
        }
        $this->assertTrue($late, 'The guard is read again after the compression, before the address is written.');
    }

    #[Test]
    public function test_a_pattern_in_the_address_is_recognised_readable_or_compressed(): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertSame(1, preg_match('/^  function hashCarriesPattern\(\) \{/m', $script), 'Synchronous: a findings page asks it before anything is awaited.');
        $carries = self::between($script, 'function hashCarriesPattern() {', "\n  }\n");
        $this->assertStringContainsString('HASH_PREFIX', $carries, 'A compressed link carries one');
        $this->assertStringContainsString('pattern', $carries, 'as a readable one does.');
        foreach (['.then(', 'await ', 'Promise'] as $asynchronous) {
            $this->assertStringNotContainsString($asynchronous, $carries);
        }
    }

    /**
     * The blocks a condition opens, their else, and the blocks a catch
     * opens: the condition — "catch" for a catch —, where the branch opens
     * and shuts, and whether it is the else.
     *
     * @return list<array{string, int, int, bool}>
     */
    private static function blocks(string $code): array
    {
        $found = [];
        if (preg_match_all('/^([ ]*)(\} else )?if \(([^\n]*)\) \{$/m', $code, $ifs, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE)) {
            foreach ($ifs as $if) {
                $close = "\n".$if[1][0].'}';
                $at = $if[0][1] + \strlen($if[0][0]);
                $shut = strpos($code, $close, $at);
                if (false === $shut) {
                    continue;
                }
                $found[] = [$if[3][0], $at, $shut, '' !== $if[2][0]];
                // The else of a condition that is not an else-if.
                if (strpos($code, $close.' else {', $shut) === $shut) {
                    $elseShut = strpos($code, $close, $shut + \strlen($close));
                    if (false !== $elseShut) {
                        $found[] = [$if[3][0], $shut + \strlen($close.' else {'), $elseShut, true];
                    }
                }
            }
        }
        // What a catch opens.
        if (preg_match_all('/^([ ]*)\} catch \([^\n]*\) \{$/m', $code, $catches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE)) {
            foreach ($catches as $catch) {
                $at = $catch[0][1] + \strlen($catch[0][0]);
                $shut = strpos($code, "\n".$catch[1][0].'}', $at);
                if (false !== $shut) {
                    $found[] = ['catch', $at, $shut, false];
                }
            }
        }

        return $found;
    }

    /**
     * Whether a piece of the script waits for the read of the link of the
     * address: on the call itself, or on the name the reading was kept
     * under.
     */
    private static function waitsForTheLink(string $script, string $code): bool
    {
        $waited = ['readHash\(\)\s*\.then\(', 'await readHash\(\)'];
        preg_match_all('/(\w+) = readHash\(\);/', $script, $readings);
        foreach ($readings[1] as $reading) {
            $waited[] = preg_quote($reading, '/').'\.then\(';
            $waited[] = 'await '.preg_quote($reading, '/');
        }

        return 1 === preg_match('/(?:'.implode('|', $waited).')/', $code);
    }

    /**
     * Where a piece of the script leaves a finding's page alone: the guard
     * the page has always read — in words, or through a function of its
     * own that holds the words — each followed by its return.
     *
     * @return list<int>
     */
    private static function guards(string $script, string $code): array
    {
        $words = "activeFinding || window.location.pathname.indexOf('/findings/') === 0";
        $read = [preg_quote($words, '/')];
        foreach (self::functions($script) as $function) {
            // A function that writes an address is no guard of its own.
            if (str_contains($function['body'], $words) && !str_contains($function['body'], 'replaceState(')) {
                $read[] = '\b'.preg_quote($function['name'], '/').'\(\)';
            }
        }
        preg_match_all('/(?:'.implode('|', $read).')\) \{\s*return;/', $code, $found, \PREG_OFFSET_CAPTURE);

        $positions = [];
        foreach ($found[0] as $guard) {
            $positions[] = $guard[1];
        }

        return $positions;
    }

    /**
     * The bodies of the functions a piece of the script calls by name.
     *
     * @return list<string>
     */
    private static function callees(string $script, string $code): array
    {
        $bodies = [];
        preg_match_all('/\b([A-Za-z_$][\w$]*)\(/', $code, $calls);
        foreach (array_unique($calls[1]) as $name) {
            if (1 === preg_match('/^  (?:async )?function '.preg_quote($name, '/').'\([^)]*\) \{\n((?:(.*?)\n)??)  \}\n/ms', $script, $function)) {
                $bodies[] = $function[1];
            }
        }

        return $bodies;
    }

    /**
     * The statements of a text a word stands in: each from where the
     * previous one ended to its own ";".
     *
     * @return list<string>
     */
    private static function statements(string $text, string $needle): array
    {
        $found = [];
        $offset = 0;
        while (false !== ($at = strpos($text, $needle, $offset))) {
            $start = $at;
            for ($back = $at; $back > 0 && $at - $back < 300; $back--) {
                if (str_contains(';{}', $text[$back - 1])) {
                    break;
                }
                $start = $back - 1;
            }
            $stop = strpos($text, ';', $at);
            $statement = substr($text, $start, (false === $stop ? $at + 300 : $stop + 1) - $start);
            self::assertIsString($statement);
            $found[] = $statement;
            $offset = $at + \strlen($needle);
        }

        return $found;
    }

    /**
     * The functions the script declares, by name.
     *
     * @return list<array{name: string, body: string}>
     */
    private static function functions(string $script): array
    {
        self::assertNotFalse(preg_match_all('/^  (?:async )?function (\w+)\([^)]*\) \{\n((?:(.*?)\n)??)  \}\n/ms', $script, $found, \PREG_SET_ORDER));

        $functions = [];
        foreach ($found as $match) {
            $functions[] = ['name' => $match[1], 'body' => $match[2]];
        }

        return $functions;
    }

    /**
     * A piece of the script, with the functions it calls by name, that
     * depth deep.
     */
    private static function flow(string $script, string $code, int $depth = 1): string
    {
        if ($depth < 1) {
            return $code;
        }
        foreach (self::callees($script, $code) as $body) {
            $code .= "\n".self::flow($script, $body, $depth - 1);
        }

        return $code;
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
