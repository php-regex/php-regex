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

/*
 * The playground's driver: the PHP that runs inside the browser's engine,
 * between the library's public API and the page.
 *
 * It is included once per engine, then called once per request:
 * phpregex_playground_run() reads a JSON request from a file and returns one
 * JSON document between two record separators (0x1E), so the caller can tell
 * the answer from anything else the engine prints. Fourteen requests exist:
 *
 *   analyze   parse (tolerant), explain, validate, dump the tree, match
 *   match     the engine alone: its compile message and preg_match_all(),
 *             and the call the visitor wrote: one of the five preg_*
 *             functions under its flags
 *   extract   the patterns of the PHP code pasted into the pattern field
 *   lint      the lint findings of a pattern that parses strictly
 *   describe  one line about the node at a pre-order index of the tree
 *   format    the pattern laid out over lines, or compacted to one
 *   diagram   the pattern as a railroad (SVG) and as a Mermaid source
 *   compare   whether two patterns find the same strings, and a string
 *             that each one alone finds
 *   redos     the ReDoS verdict, its witness and the attack string
 *   transpile the pattern in JavaScript, HTML, Python, Go or Rust, losses
 *             included
 *   samples   subjects the engine matches, and some it does not
 *   check     the engine alone: preg_match() without JIT on each subject
 *   export    a regex-phpunit test asserting what the engine answered
 *   trace-input the body, modifiers and offsets the step trace reads,
 *             and the subject cut for it
 *
 * The analysis also answers the pattern's tokens — one byte span per piece
 * the parser reads, in the highlighting visitor's vocabulary — because the
 * page colors the pattern field, and a colored field must align with what
 * the visitor typed: spans as data, never rebuilt HTML.
 *
 * The library counts bytes of the pattern body; a browser counts UTF-16
 * units of the whole delimited string. Every offset the page needs is
 * therefore returned converted or with the table that converts it, and the
 * page only looks up.
 *
 * The match and check requests run on PHP 8.0 too (the oldest engine the
 * page offers, where the library itself does not run), so this file keeps
 * to PHP 8.0 syntax. It is also run by the local test suite, under the local PHP,
 * against the library in the tree and against its bundled copy.
 */

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Explain\MermaidRenderer;
use PHPRegex\Explain\RailroadSvgRenderer;
use PHPRegex\Explain\TextExplainer;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Generator\TestCaseGenerator;
use PHPRegex\Parser\DelimitedPattern;
use PHPRegex\Parser\Exception\FormattingException;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Exception\RegexException;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Printer\JsonDumper;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\TranspileOptions;

// Declared only once per process: a second include is a no-op. The functions
// below are declared inside this block on purpose, so they are not hoisted
// ahead of it.
if (!\function_exists('phpregex_playground_run')) {
    if (!\defined('PHPREGEX_PLAYGROUND_PROTOCOL')) {
        \define('PHPREGEX_PLAYGROUND_PROTOCOL', 3);
    }
    if (!\defined('PHPREGEX_PLAYGROUND_PATTERN_CAP')) {
        \define('PHPREGEX_PLAYGROUND_PATTERN_CAP', 2000);
    }
    if (!\defined('PHPREGEX_PLAYGROUND_SUBJECT_CAP')) {
        \define('PHPREGEX_PLAYGROUND_SUBJECT_CAP', 10000);
    }
    if (!\defined('PHPREGEX_PLAYGROUND_TRACE_SUBJECT_CAP')) {
        \define('PHPREGEX_PLAYGROUND_TRACE_SUBJECT_CAP', 1000);
    }
    if (!\defined('PHPREGEX_PLAYGROUND_SETS_CAP')) {
        \define('PHPREGEX_PLAYGROUND_SETS_CAP', 500);
    }
    if (!\defined('PHPREGEX_PLAYGROUND_SUBJECTS_CAP')) {
        \define('PHPREGEX_PLAYGROUND_SUBJECTS_CAP', 50);
    }
    if (!\defined('PHPREGEX_PLAYGROUND_REPLACEMENT_CAP')) {
        \define('PHPREGEX_PLAYGROUND_REPLACEMENT_CAP', 2000);
    }
    if (!\defined('PHPREGEX_PLAYGROUND_RESULT_CAP')) {
        \define('PHPREGEX_PLAYGROUND_RESULT_CAP', 1000000);
    }
    if (!\defined('PHPREGEX_PLAYGROUND_SPLIT_ELEMENTS')) {
        // Elements preg_split() may build — the pieces, and the separators with their captures under PREG_SPLIT_DELIM_CAPTURE.
        \define('PHPREGEX_PLAYGROUND_SPLIT_ELEMENTS', 1000000);
    }
    if (!\defined('PHPREGEX_PLAYGROUND_DUMP_CAP')) {
        \define('PHPREGEX_PLAYGROUND_DUMP_CAP', 20000);
    }
    if (!\defined('PHPREGEX_PLAYGROUND_DUMP_ELEMENTS')) {
        \define('PHPREGEX_PLAYGROUND_DUMP_ELEMENTS', 100);
    }
    if (!\defined('PHPREGEX_PLAYGROUND_CODE_CAP')) {
        \define('PHPREGEX_PLAYGROUND_CODE_CAP', 20000);
    }
    if (!\defined('PHPREGEX_PLAYGROUND_SET_FLAGS')) {
        // The flags of the match's own call: one set per match, every offset in bytes, a group that took no part null at -1.
        \define('PHPREGEX_PLAYGROUND_SET_FLAGS', \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
    }

    // The library's class loader, shared with the documentation's runnable
    // examples.
    require_once __DIR__.'/autoload.php';

    /**
     * Answers the request written in $inputFile, as one enveloped JSON document.
     */
    function phpregex_playground_run(string $inputFile): string
    {
        // A notice or a deprecation the library raises on this engine (a
        // 32-bit one reads some constants as floats) would be printed into
        // the output and break the envelope: it is collected and answered
        // instead, so the page can say it and the answer still arrives.
        $notices = [];
        set_error_handler(static function (int $severity, string $message) use (&$notices): bool {
            // What "@" silences (the driver's own read of the request) is no
            // notice of the engine's: the mask says so.
            if (0 === (error_reporting() & $severity)) {
                return true;
            }
            if (!\in_array($message, $notices, true)) {
                $notices[] = $message;
            }

            return true;
        }, \E_NOTICE | \E_USER_NOTICE | \E_DEPRECATED | \E_USER_DEPRECATED | \E_WARNING | \E_USER_WARNING);

        try {
            $request = (string) @file_get_contents($inputFile);
            $input = json_decode($request, true);
            if (!\is_array($input)) {
                throw new \InvalidArgumentException('The request is not a JSON object.');
            }
            // A JSON object and a JSON array both decode as a PHP array, and "flags" is read as names only when the request wrote an array: an object, {} or keyed 0, 1, … as a list is, reads as no flags named.
            $typed = json_decode($request);
            if ($typed instanceof \stdClass && \property_exists($typed, 'flags') && !\is_array($typed->flags)) {
                unset($input['flags']);
            }
            $payload = phpregex_playground_answer($input);
        } catch (\Throwable $e) {
            $payload = [
                'protocol' => PHPREGEX_PLAYGROUND_PROTOCOL,
                'fatal' => $e instanceof \InvalidArgumentException ? $e->getMessage() : phpregex_playground_short_class($e).': '.$e->getMessage(),
            ];
        } finally {
            restore_error_handler();
        }
        // A request may add a notice of its own to the engine's, under the same key.
        $payload['notices'] = \array_merge($notices, \is_array($payload['notices'] ?? null) ? $payload['notices'] : []);

        // The tree nests one level per group: a pattern under the cap can go
        // past json_encode's default depth of 512, never past this one. An
        // object of the answer that cannot be written out is a fatal answer,
        // not a blank one.
        try {
            // A timing of exactly 16.0 ms (a Windows clock tick) stays a float
            // on the page's side.
            $flags = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION;
            $json = json_encode($payload, $flags, 8192);
            if (false === $json && \JSON_ERROR_UTF8 === json_last_error()) {
                // A string of the answer holds a byte that is no UTF-8: half
                // of a character a call without u cut. json_encode() would
                // substitute it, and the page would show a character PHP
                // never wrote. Every such byte is spelled "\xHH" instead, as
                // a pattern's are (phpregex_playground_spelled()).
                $json = json_encode(phpregex_playground_lossless($payload), $flags | \JSON_INVALID_UTF8_SUBSTITUTE, 8192);
            }
        } catch (\Throwable $e) {
            $json = false;
            $payload = ['protocol' => PHPREGEX_PLAYGROUND_PROTOCOL, 'fatal' => 'The answer could not be written: '.phpregex_playground_short_class($e).': '.$e->getMessage()];
            $json = json_encode($payload);
        }
        if (!\is_string($json)) {
            $json = json_encode(['protocol' => PHPREGEX_PLAYGROUND_PROTOCOL, 'fatal' => 'The answer could not be encoded: '.json_last_error_msg()]);
        }

        return "\x1e".$json."\x1e";
    }

    /**
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_answer(array $input): array
    {
        $op = \is_string($input['op'] ?? null) ? $input['op'] : '';

        switch ($op) {
            case 'analyze':
                return phpregex_playground_analyze($input);
            case 'match':
                return phpregex_playground_match_answer($input);
            case 'extract':
                return phpregex_playground_extract($input);
            case 'lint':
                return phpregex_playground_lint($input);
            case 'describe':
                return phpregex_playground_describe($input);
            case 'format':
                return phpregex_playground_format($input);
            case 'diagram':
                return phpregex_playground_diagram($input);
            case 'compare':
                return phpregex_playground_compare($input);
            case 'redos':
                return phpregex_playground_redos($input);
            case 'transpile':
                return phpregex_playground_transpile($input);
            case 'samples':
                return phpregex_playground_samples($input);
            case 'check':
                return phpregex_playground_check($input);
            case 'export':
                return phpregex_playground_export($input);
            case 'trace-input':
                return phpregex_playground_trace_input($input);
        }

        throw new \InvalidArgumentException(\sprintf('Unknown op "%s".', $op));
    }

    /**
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_analyze(array $input): array
    {
        $started = hrtime(true);
        $regex = phpregex_playground_string($input, 'regex');
        [$subject, $truncated] = phpregex_playground_subject($input);
        $target = phpregex_playground_target($input);
        $library = phpregex_playground_library($target);

        $errors = [];
        $ast = null;
        $explain = null;
        $delimited = null;
        $groupNames = [];
        $tokens = null;

        $parsed = $library->parseTolerant($regex);
        foreach ($parsed->errors as $error) {
            $errors[] = phpregex_playground_error($error, 'parse');
        }

        if ([] === $errors) {
            $ast = $parsed->ast->accept(new JsonDumper());
            $groupNames = phpregex_playground_group_names($ast);
            $tokens = phpregex_playground_tokens($ast, $regex);
            $explain = $parsed->ast->accept(new TextExplainer($library->target()));
            $validation = $library->validate($regex);
            if (!$validation->isValid) {
                $errors[] = [
                    'source' => 'validate',
                    'class' => null,
                    'message' => (string) $validation->error,
                    'position' => $validation->offset,
                    'code' => null !== $validation->errorCode ? $validation->errorCode->value : null,
                    'hint' => $validation->hint,
                ];
            }
        }

        try {
            $parts = DelimitedPattern::fromDelimited($regex, $library->target());
            $bodyStart = phpregex_playground_body_start($regex);
            $delimited = [
                'delimiter' => $parts->delimiter,
                'flags' => $parts->flags,
                'bodyStart' => $bodyStart,
                'bodyEnd' => $bodyStart + \strlen($parts->pattern),
            ];
        } catch (RegexException $e) {
            $delimited = null;
        }

        $payload = [
            'protocol' => PHPREGEX_PLAYGROUND_PROTOCOL,
            'engine' => phpregex_playground_engine(),
            'library' => ['version' => Regex::VERSION, 'jsonDumper' => JsonDumper::VERSION],
            'target' => $target,
            'input' => ['regexBytes' => \strlen($regex), 'subjectBytes' => \strlen($subject), 'truncated' => $truncated],
            'delimited' => $delimited,
            'unitOf' => phpregex_playground_unit_of(substr($regex, 0, PHPREGEX_PLAYGROUND_PATTERN_CAP)),
            'ast' => $ast,
            'tokens' => $tokens,
            'groupNames' => (object) $groupNames,
            'explain' => $explain,
            'errors' => $errors,
            'engineError' => null,
            'matches' => null,
            'timing' => ['analyzeMs' => 0.0, 'matchMs' => null],
        ];
        $payload['timing']['analyzeMs'] = round((hrtime(true) - $started) / 1e6, 2);

        // A pattern past the cap is the library's refusal; the engine is not asked.
        if (false !== ($input['match'] ?? true) && \strlen($regex) <= PHPREGEX_PLAYGROUND_PATTERN_CAP) {
            $matched = phpregex_playground_match($regex, $subject);
            $payload['engineError'] = $matched['engineError'];
            $payload['matches'] = $matched['matches'];
            $payload['timing']['matchMs'] = $matched['ms'];
        }

        return $payload;
    }

    /**
     * The engine alone: no class of the library is touched, so this answer is
     * available on a PHP the library does not run on. The request may also ask
     * for the call the visitor wrote (phpregex_playground_call_asked()): it
     * runs beside the match and is answered as "call", or refused, with its
     * sentence, as "callError".
     *
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_match_answer(array $input): array
    {
        $regex = phpregex_playground_string($input, 'regex');
        [$subject, $truncated] = phpregex_playground_subject($input);
        // A pattern past the cap is not handed to the engine, the visitor's call included.
        $matched = \strlen($regex) <= PHPREGEX_PLAYGROUND_PATTERN_CAP
            ? phpregex_playground_match($regex, $subject, phpregex_playground_call_asked($input))
            : ['engineError' => null, 'matches' => null, 'call' => null, 'callError' => null, 'ms' => 0.0];

        return [
            'protocol' => PHPREGEX_PLAYGROUND_PROTOCOL,
            'engine' => phpregex_playground_engine(),
            'input' => ['regexBytes' => \strlen($regex), 'subjectBytes' => \strlen($subject), 'truncated' => $truncated],
            'engineError' => $matched['engineError'],
            'matches' => $matched['matches'],
            'call' => $matched['call'],
            'callError' => $matched['callError'],
            'timing' => ['matchMs' => $matched['ms']],
        ];
    }

    /**
     * The paste: the patterns of the PHP code a visitor pastes into the
     * pattern field, with their delimiters and modifiers, in the order of the
     * code, read by the library as it reads a source for its lint. Nothing is
     * judged here: a pattern is handed over as written, valid or not, and
     * the run says whether the engine compiles it.
     *
     * The library reads a source that opens PHP nowhere as a snippet, the
     * opening tag assumed, and an attribute only under a name its import
     * resolves. An attribute pasted alone brings no import: when nothing was
     * read and the code holds "#[Assert\Regex", the code is read once more
     * with the import of Symfony's validator written where it binds
     * (phpregex_playground_importing_assert()). The spelling
     * "#[\Assert\Regex" is read by nothing, that import or not: it is not
     * tried again.
     *
     * A code past the cap is refused before a token of it is read: a
     * sentence under error, never a fatal.
     *
     * A pattern read from a double-quoted literal holds the bytes PHP wrote
     * for its escapes: "/[\x80-\xFF]/" is decoded into bare bytes. Such a
     * byte cannot travel in the JSON envelope — it would arrive as U+FFFD,
     * and the pattern would no longer mean what the code means —, so every
     * pattern is handed over with each of them spelled "\xHH" again, PCRE's
     * own spelling of that byte, in a class and out of it; the bytes that
     * form valid UTF-8 stand as they are (phpregex_playground_spelled()).
     * The library is not touched: it answers the raw bytes, as an API should.
     *
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_extract(array $input): array
    {
        $code = phpregex_playground_string($input, 'code');
        $answer = ['protocol' => PHPREGEX_PLAYGROUND_PROTOCOL, 'extract' => null, 'error' => null];
        if (\strlen($code) > PHPREGEX_PLAYGROUND_CODE_CAP) {
            $answer['error'] = ['source' => 'extract', 'class' => null, 'message' => \sprintf('The pasted code is over %d bytes.', PHPREGEX_PLAYGROUND_CODE_CAP), 'position' => null, 'code' => null, 'hint' => null];

            return $answer;
        }

        $library = phpregex_playground_library(phpregex_playground_target($input));
        $patterns = $library->patternsIn($code);
        if ([] === $patterns && false !== \strpos($code, '#[Assert\Regex')) {
            $patterns = $library->patternsIn(phpregex_playground_importing_assert($code));
        }
        $spelled = \array_map('phpregex_playground_spelled', $patterns);
        $answer['extract'] = ['patterns' => $spelled];
        // The spelling reads as the bytes of the code everywhere but under
        // u: there the bytes of the code do not compile, and the spelling
        // is the code point. Said, so the visitor knows that the pattern of
        // the page is not the one of the code.
        foreach ($patterns as $at => $pattern) {
            if ($spelled[$at] !== $pattern && phpregex_playground_under_u($pattern)) {
                $answer['notices'][] = 'A pattern holds bytes the page writes \xHH: under u they read as code points, where the bytes of the code do not compile.';
                break;
            }
        }

        return $answer;
    }

    /**
     * A pattern the page can carry as the code wrote it: every byte that is
     * not part of a valid UTF-8 sequence spelled "\xHH" again, uppercase
     * hex; a sequence that is valid UTF-8, and an ASCII byte, stand as they
     * are.
     *
     * The spelling is PCRE's own: "\x80" is the byte 0x80 to the engine, in
     * a class and out of it, as the bare byte is; while the bare byte,
     * written into the JSON envelope, would come out U+FFFD. The two read
     * alike wherever the engine reads the bare byte as a character, and
     * differ in three places: under u, which refuses the bare byte and reads
     * the spelling as the code point; right after a backslash; and inside
     * \Q..\E, where the four characters stand as written.
     *
     * Where a character ends is read the way the page's offsets are
     * (phpregex_playground_width()): a lead byte cut short, a continuation
     * byte alone, an overlong form, a surrogate or a code point past
     * U+10FFFF are no character, and each of their bytes is spelled.
     */
    function phpregex_playground_spelled(string $pattern): string
    {
        if (1 === preg_match('//u', $pattern)) {
            return $pattern;
        }

        $spelled = '';
        $length = \strlen($pattern);
        $at = 0;
        while ($at < $length) {
            $width = phpregex_playground_width($pattern, $at, $length);
            if (1 === $width && \ord($pattern[$at]) >= 0x80) {
                $spelled .= \sprintf('\\x%02X', \ord($pattern[$at]));
            } else {
                $spelled .= substr($pattern, $at, $width);
            }
            $at += $width;
        }

        return $spelled;
    }

    /**
     * An answer with every string spelled as phpregex_playground_spelled()
     * spells a pattern: called when the answer holds a byte that is no
     * UTF-8, and then over arrays and plain objects, at every level. A
     * string that needs nothing, and any other value, stand as they are;
     * an array or an object whose strings all stand is left where it is,
     * not written back over itself.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    function phpregex_playground_lossless($value)
    {
        if (\is_string($value)) {
            return phpregex_playground_spelled($value);
        }
        if (\is_array($value)) {
            foreach ($value as $key => $item) {
                $spelled = phpregex_playground_lossless($item);
                if ($spelled !== $item) {
                    $value[$key] = $spelled;
                }
            }

            return $value;
        }
        if ($value instanceof \stdClass) {
            foreach (\get_object_vars($value) as $key => $item) {
                $spelled = phpregex_playground_lossless($item);
                if ($spelled !== $item) {
                    $value->{$key} = $spelled;
                }
            }
        }

        return $value;
    }

    /**
     * Whether a delimited pattern carries the modifier u, read where PHP
     * reads it: past the leading whitespace PHP skips, after the closing
     * delimiter, which is the opening one's own or the one that pairs with
     * it. A string PHP would not read as delimited carries none.
     */
    function phpregex_playground_under_u(string $pattern): bool
    {
        // The library's reading of the delimiters, PHP's own: the leading whitespace PHP skips, and every pair of brackets, <> included.
        try {
            return false !== \strpos(DelimitedPattern::fromDelimited($pattern)->flags, 'u');
        } catch (RegexException $e) {
            return false;
        }
    }

    /**
     * The code as if it imported Symfony's "Assert": "use Symfony\Component\Validator\Constraints as Assert;" written where it binds.
     *
     * Right after the code's first opening tag, as the engine's own tokenizer
     * spells it: "<?php" and the whitespace after it, or "<?=" — the library
     * reads tokens and compiles nothing, so an import after an echo tag
     * resolves all the same. A code that opens PHP nowhere is a snippet: it
     * gets the tag. What stands before the tag is not PHP and stands as it
     * was: HTML there stays HTML.
     *
     * Then after a leading "namespace …;" statement, when the code has one
     * (phpregex_playground_import_offset()): before a namespace, an import
     * is the global namespace's, and names nothing inside.
     */
    function phpregex_playground_importing_assert(string $code): string
    {
        $import = "use Symfony\\Component\\Validator\\Constraints as Assert;\n";
        // Each "<?" of the code is asked about on the seven bytes that start with it, all the lexer reads to decide.
        $at = 0;
        $tag = null;
        while (false !== ($at = \strpos($code, '<?', $at))) {
            $first = @token_get_all(\substr($code, $at, 7))[0] ?? null;
            if (\is_array($first) && (\T_OPEN_TAG === $first[0] || \T_OPEN_TAG_WITH_ECHO === $first[0])) {
                $tag = $at;

                break;
            }
            $at++;
        }
        $head = null === $tag ? '' : \substr($code, 0, $tag);
        $php = null === $tag ? "<?php\n".$code : \substr($code, $tag);
        $offset = phpregex_playground_import_offset($php);

        return $head.\substr($php, 0, $offset).$import.\substr($php, $offset);
    }

    /**
     * Where an import binds in a code that starts with its opening tag: the
     * byte after a leading "namespace …;" statement (the first statement, a
     * "declare" before it allowed), else the byte after the tag. A
     * namespace declared with braces is none: the tag is answered.
     *
     * @param string $php the code from its opening tag on
     */
    function phpregex_playground_import_offset(string $php): int
    {
        $tokens = @token_get_all($php);
        $tag = $tokens[0] ?? null;
        $afterTag = \is_array($tag) ? \strlen($tag[1]) : 0;
        // What is being read between the tag and the namespace: the whitespace and the comments around statements, a "declare" statement, then the name the namespace declares and its ";".
        $reading = 'between';
        $offset = $afterTag;
        for ($i = 1, $count = \count($tokens); $i < $count; $i++) {
            $text = \is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            $id = \is_array($tokens[$i]) ? $tokens[$i][0] : null;
            $offset += \strlen($text);
            if (null !== $id && \in_array($id, [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT, \T_BAD_CHARACTER], true)) {
                continue;
            }
            if ('between' === $reading) {
                if (\T_DECLARE === $id) {
                    $reading = 'declare';

                    continue;
                }
                if (\T_NAMESPACE === $id) {
                    $reading = 'name';

                    continue;
                }

                break;
            }
            if ('declare' === $reading) {
                // The statement ends at its ";": what follows reads as between statements again.
                $reading = ';' === $text ? 'between' : 'declare';

                continue;
            }
            if ('name' === $reading) {
                // The keyword naming no namespace ("namespace\foo()") declares none.
                if (\T_STRING !== $id && \T_NAME_QUALIFIED !== $id) {
                    break;
                }
                $reading = 'semicolon';

                continue;
            }
            if (';' === $text) {
                return $offset;
            }

            break;
        }

        return $afterTag;
    }

    /**
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_lint(array $input): array
    {
        $started = hrtime(true);
        $regex = phpregex_playground_string($input, 'regex');
        $library = phpregex_playground_library(phpregex_playground_target($input));

        $findings = null;

        try {
            $findings = [];
            foreach ($library->lint($regex) as $violation) {
                $findings[] = [
                    'id' => $violation->id,
                    'message' => $violation->message,
                    'offset' => $violation->offset,
                    'end' => $violation->end,
                    'severity' => $violation->severity->value,
                    'hint' => $violation->hint,
                ];
            }
        } catch (RegexException $e) {
            // The linter needs a strict parse: an invalid pattern has no findings.
            $findings = null;
        }

        return [
            'protocol' => PHPREGEX_PLAYGROUND_PROTOCOL,
            'lint' => $findings,
            'timing' => ['lintMs' => round((hrtime(true) - $started) / 1e6, 2)],
        ];
    }

    /**
     * One line about the node at a pre-order index of the tree, with the span
     * the page checks against its own walk of the dumped document.
     *
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_describe(array $input): array
    {
        $regex = phpregex_playground_string($input, 'regex');
        $index = \is_int($input['index'] ?? null) ? $input['index'] : -1;
        $library = phpregex_playground_library(phpregex_playground_target($input));

        $answer = ['protocol' => PHPREGEX_PLAYGROUND_PROTOCOL, 'index' => $index, 'start' => null, 'end' => null, 'text' => null];
        if ($index < 0) {
            return $answer;
        }

        $parsed = $library->parseTolerant($regex);
        if ([] !== $parsed->errors) {
            return $answer;
        }

        $node = phpregex_playground_node_at($parsed->ast, $index);
        if (null === $node) {
            return $answer;
        }

        $text = $node->accept(new TextExplainer($library->target()));
        $newline = strpos($text, "\n");
        $answer['start'] = $node->getStartPosition();
        $answer['end'] = $node->getEndPosition();
        $answer['text'] = trim(false === $newline ? $text : substr($text, 0, $newline));

        return $answer;
    }

    /**
     * The node at a pre-order index: the root is 0, then each node's children
     * in pattern order, the order the dumped document lists them in.
     */
    function phpregex_playground_node_at(NodeInterface $root, int $index): ?NodeInterface
    {
        $stack = [$root];
        $seen = 0;
        while ([] !== $stack) {
            $node = array_pop($stack);
            if ($seen === $index) {
                return $node;
            }
            $seen++;
            $children = $node->getChildren();
            // The dumped document lists a class's members directly, not the
            // alternation node that holds them: walk the way it dumps.
            if ($node instanceof CharClassNode && $node->expression instanceof AlternationNode) {
                $children = $node->expression->alternatives;
            }
            for ($i = \count($children) - 1; $i >= 0; $i--) {
                $stack[] = $children[$i];
            }
        }

        return null;
    }

    /**
     * The names of the capturing groups, by number, read from the dumped tree:
     * a name used twice under (?J) keeps both numbers, where the engine's match
     * array can carry it only once.
     *
     * @param array<string, mixed> $node
     *
     * @return array<string, string>
     */
    function phpregex_playground_group_names(array $node): array
    {
        $names = [];
        if (('group' === ($node['type'] ?? null)) && \is_string($node['name'] ?? null) && \is_int($node['number'] ?? null)) {
            $names[(string) $node['number']] = $node['name'];
        }
        foreach ($node as $value) {
            if (!\is_array($value)) {
                continue;
            }
            if (isset($value['type'])) {
                $names += phpregex_playground_group_names($value);

                continue;
            }
            foreach ($value as $item) {
                if (\is_array($item) && isset($item['type'])) {
                    $names += phpregex_playground_group_names($item);
                }
            }
        }

        return $names;
    }

    /**
     * The pattern's tokens: one span per piece the parser reads, read from the
     * dumped tree the way the page draws pieces with — a node's children carry
     * their own class, the glue between them the node's. Answered as data, for
     * the page colors the field itself and must align with what the visitor
     * typed.
     *
     * @param array<string, mixed> $node the dumped tree
     *
     * @return list<array{int, int, string}> [start, end, class], body bytes, end exclusive
     */
    function phpregex_playground_tokens(array $node, string $regex): array
    {
        $tokens = [];
        phpregex_playground_token_walk($node, substr($regex, phpregex_playground_body_start($regex)), $tokens);

        return $tokens;
    }

    /**
     * @param array<string, mixed>          $node
     * @param list<array{int, int, string}> $tokens
     */
    function phpregex_playground_token_walk(array $node, string $body, array &$tokens): void
    {
        $class = phpregex_playground_token_class($node);
        $at = (int) $node['start'];
        foreach (phpregex_playground_children($node) as $child) {
            $childStart = (int) $child['start'];
            if ($childStart > $at) {
                phpregex_playground_token_span($at, $childStart, $class, $node, $body, $tokens);
            }
            phpregex_playground_token_walk($child, $body, $tokens);
            $at = max($at, (int) $child['end']);
        }
        if ((int) $node['end'] > $at) {
            phpregex_playground_token_span($at, (int) $node['end'], $class, $node, $body, $tokens);
        }
    }

    /**
     * The span [$from, $to) as one token, or — inside a group's glue — a name
     * or an inline setting's flags told apart from the punctuation around them.
     * The name is what follows its opener, "(?<", "(?'" or "(?P<", in the glue
     * that opens the group: the glue around it may spell the same letters
     * ("(?P<P>", "\Q", "\E"). The flags are the only letters of theirs.
     *
     * @param array<string, mixed>          $node
     * @param list<array{int, int, string}> $tokens
     */
    function phpregex_playground_token_span(int $from, int $to, string $class, array $node, string $body, array &$tokens): void
    {
        $cuts = [];
        if ('group' === $node['type']) {
            $glue = substr($body, $from, $to - $from);
            $name = $node['name'] ?? null;
            if (\is_string($name) && '' !== $name && $from === (int) $node['start']
                && 1 === preg_match('/^\(\?(?:P?<|\')/', $glue, $opener)
                && substr($glue, \strlen($opener[0]), \strlen($name)) === $name) {
                $cuts[] = [$from + \strlen($opener[0]), $from + \strlen($opener[0]) + \strlen($name), 'identifier'];
            }
            $flags = $node['flags'] ?? null;
            if (\is_string($flags) && '' !== $flags) {
                $found = strpos($glue, $flags);
                if (false !== $found) {
                    $cuts[] = [$from + $found, $from + $found + \strlen($flags), 'flag'];
                }
            }
        }

        if ([] === $cuts) {
            $tokens[] = [$from, $to, $class];

            return;
        }

        usort($cuts, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $at = $from;
        foreach ($cuts as [$cutStart, $cutEnd, $cutClass]) {
            if ($cutStart > $at) {
                $tokens[] = [$at, $cutStart, $class];
            }
            $tokens[] = [$cutStart, $cutEnd, $cutClass];
            $at = max($at, $cutEnd);
        }
        if ($to > $at) {
            $tokens[] = [$at, $to, $class];
        }
    }

    /**
     * The direct children of a dumped node, in the order the document lists
     * them: pattern order.
     *
     * @param array<string, mixed> $node
     *
     * @return list<array<string, mixed>>
     */
    function phpregex_playground_children(array $node): array
    {
        $children = [];
        foreach ($node as $value) {
            if (!\is_array($value)) {
                continue;
            }
            if (isset($value['type'])) {
                $children[] = $value;

                continue;
            }
            foreach ($value as $item) {
                if (\is_array($item) && isset($item['type'])) {
                    $children[] = $item;
                }
            }
        }

        return $children;
    }

    /**
     * The class a node's own bytes speak: the highlighting visitor's
     * vocabulary, told from the dumped kind.
     *
     * @param array<string, mixed> $node
     */
    function phpregex_playground_token_class(array $node): string
    {
        switch ($node['type']) {
            case 'anchor':
            case 'assertion':
                return 'anchor';
            case 'quantifier':
                return 'quantifier';
            case 'literal':
                return 'literal';
            case 'char_type':
            case 'char_literal':
            case 'control_char':
            case 'unicode_property':
            case 'posix_class':
            case 'keep':
                return 'escape';
            case 'backref':
                return 'backref';
            case 'comment':
                return 'comment';
            case 'subroutine':
            case 'pcre_verb':
            case 'define':
            case 'limit_match':
            case 'callout':
            case 'script_run':
            case 'version_condition':
                return 'keyword';
            case 'group':
            case 'conditional':
            case 'extended_char_class':
                return 'group';
            default:
                // sequence, alternation, regex, dot, char_class, range and the
                // class set operators: the pattern's own structure.
                return 'meta';
        }
    }

    /**
     * The engine's own answer: its compile message when the pattern does not
     * compile, otherwise every match with its groups, offsets in both counts,
     * and beside the sets, the mark each match left, or null.
     *
     * With $asked, the call the visitor wrote runs too, under the same capture
     * of PHP's warnings, and is answered beside the sets: "call" is what the
     * function returned, "callError" the sentence of a refusal, the driver's
     * own or the engine's. The sets keep their shape, and follow the function
     * once its call answered (phpregex_playground_sets_shown()): the marks of
     * the page then sit where the function acted. A preg_match_all() under
     * the three flags of this call is not asked of the engine again: it is
     * this call.
     *
     * When only the search over the whole text fails on the way — a reversed
     * match it cannot list —, the call is asked all the same, the pattern
     * having compiled: "engineError" then says why the search could not
     * finish, "matches" is null, and "call" is what PHP returned to the
     * visitor. A pattern that does not compile is asked for nothing.
     *
     * In "matches", "found" is how many occurrences the engine found, before
     * the function narrows "count" to the sets it shows: 3 for /a/ on "aaa"
     * under preg_match() as under preg_match_all(), where "count" says 1 and
     * 3. A check made elsewhere on the page counts every occurrence, and must
     * not read the number of the sets shown. A run the engine gave up on
     * finds nothing worth saying: null.
     *
     * @param array{function: string, flags: list<string>, bits: int, replacement: string, limit: int, error: ?string}|null $asked null: the sets alone, as the analysis asks for them
     *
     * @return array{engineError: ?string, matches: ?array<string, mixed>, call: ?array<string, mixed>, callError: ?string, ms: float}
     */
    function phpregex_playground_match(string $regex, string $subject, ?array $asked = null): array
    {
        $started = hrtime(true);
        $call = null;
        $callError = $asked['error'] ?? null;
        $cut = null;
        $actedOn = [];
        $warning = null;
        $unitOf = phpregex_playground_unit_of($subject);

        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning ??= $message;

            return true;
        });

        try {
            $count = preg_match_all($regex, $subject, $sets, PHPREGEX_PLAYGROUND_SET_FLAGS);
            // Read before anything else calls preg_*: the next call resets them.
            $error = preg_last_error_msg();
            $code = preg_last_error();

            // The call the visitor wrote, once the pattern compiled and
            // nothing refuses it on paper: its flags are the function's, and
            // its replacement is under its cap. The engine tells a pattern
            // that does not compile — it sets its internal error, whatever
            // words it warns with — from a search that fails on the way, a
            // reversed match it cannot list: the two are two calls, and
            // preg_match() answers the first match and is done. Asked for
            // the call all the same in that case: what PHP returns to the
            // visitor is theirs to see. The sets of a search that failed
            // are not handed over.
            if (null !== $asked && null === $callError && (null === $warning || \PREG_NO_ERROR === $code)) {
                [$call, $callError, $cut, $actedOn] = phpregex_playground_call($asked, $regex, $subject, false === $count ? [] : $sets, $unitOf, $count);
            }
        } finally {
            restore_error_handler();
        }

        if (null !== $warning) {
            // The call's answer stands beside the reason when it ran: what
            // PHP returned to the visitor is theirs to see.
            return ['engineError' => phpregex_playground_engine_message($warning), 'matches' => null, 'call' => $call, 'callError' => $call === null ? null : $callError, 'ms' => round((hrtime(true) - $started) / 1e6, 2)];
        }

        // A run the engine gave up on (a limit hit) has no sets worth showing:
        // whatever was collected before the limit would read as the answer.
        // The occurrences the visitor's own call acted on and answered with
        // are PHP's answer: they come for the marks, and for the count.
        if (false === $count) {
            $sets = $actedOn;
        }
        // What the engine found stands whatever the function shows of it; a run it gave up on says null.
        $found = false === $count ? null : $count;
        $total = false === $count ? \count($sets) : $count;

        // The sets follow the function whose call answered.
        if (null !== $asked && null !== $call) {
            $sets = \array_slice($sets, 0, phpregex_playground_sets_shown($asked['function'], \count($sets), $cut));
            $total = phpregex_playground_sets_shown($asked['function'], $total, $cut);
        }
        $names = null;
        $shown = [];
        $marks = [];
        foreach ($sets as $set) {
            if (\count($shown) >= PHPREGEX_PLAYGROUND_SETS_CAP) {
                break;
            }
            $keys = phpregex_playground_set_keys($set);
            $names ??= $keys['names'];
            $marks[] = $keys['mark'];
            $sparse = [];
            foreach ($set as $key => $capture) {
                // The names and the mark sit beside the numbers.
                if (\is_string($key)) {
                    continue;
                }
                [$text, $offset] = $capture;
                if (null === $text || -1 === $offset) {
                    continue;
                }
                $located = [$text, $offset, $unitOf[$offset]];
                if (1 !== preg_match('//u', $text)) {
                    // A capture that cuts a character in two is spelled
                    // "\xHH" on its way to the page, four units where
                    // PHP's byte was one: the units its match takes in the
                    // field come fourth. A match that ends inside a
                    // character underlines the character.
                    $end = $offset + \strlen($text);
                    $inside = $end < \count($unitOf) - 1 && $unitOf[$end] === $unitOf[$end - 1];
                    $located[] = $unitOf[$end] - $unitOf[$offset] + ($inside ? 1 : 0);
                }
                $sparse[(string) $key] = $located;
            }
            $shown[] = (object) $sparse;
        }

        return [
            'engineError' => null,
            'matches' => [
                'count' => $total,
                'found' => $found,
                'error' => $error,
                'shown' => \count($shown),
                'cap' => PHPREGEX_PLAYGROUND_SETS_CAP,
                'names' => (object) ($names ?? []),
                'sets' => $shown,
                'marks' => $marks,
            ],
            'call' => $call,
            'callError' => $callError,
            'ms' => round((hrtime(true) - $started) / 1e6, 2),
        ];
    }

    /**
     * What the request asks of the call the visitor wrote, read and judged.
     *
     * The function is one of the five the page serves; a name absent or
     * unknown reads as preg_match_all(), the behaviour of no function asked.
     * The flags are judged by their names against the table of the function:
     * a name the function does not take is refused, and so is a name no
     * function takes, for the engine reads flags as one mask, where the flags
     * of three functions share their bits. No "flags" key — or one that is
     * no list — means the defaults of the table; a list, empty or not, means
     * the names it holds and no other, an element that is no name being
     * passed over. The replacement is a string (anything else, the empty
     * one); the limit, an integer of -1 or more (-1 unless it is one).
     *
     * The first refusal the reading meets is answered in "error": the sets of
     * the match then stay as they are with no function asked.
     *
     * @param array<mixed> $input
     *
     * @return array{function: string, flags: list<string>, bits: int, replacement: string, limit: int, error: ?string}
     */
    function phpregex_playground_call_asked(array $input): array
    {
        $table = phpregex_playground_call_flags();
        $named = $input['function'] ?? null;
        $function = \is_string($named) && isset($table[$named]) ? $named : 'preg_match_all';
        $taken = $table[$function]['taken'];
        $error = null;
        $names = [];
        $given = $input['flags'] ?? null;
        if (!\is_array($given) || \array_values($given) !== $given) {
            // No "flags" key, or one that is no list — a map, as JSON gives an object: the defaults of the table.
            $names = $table[$function]['default'];
        } else {
            // A list, empty or not: the names it holds, and no other.
            foreach ($given as $flag) {
                if (!\is_string($flag)) {
                    continue;
                }
                if (!isset($taken[$flag])) {
                    $error ??= \sprintf('"%s" is not a flag of %s().', $flag, $function);

                    continue;
                }
                $names[] = $flag;
            }
        }
        // The names as the table lists them, and their bits: the engine applies them as one mask.
        $flags = [];
        $bits = 0;
        foreach ($taken as $name => $bit) {
            if (\in_array($name, $names, true)) {
                $flags[] = $name;
                $bits |= $bit;
            }
        }

        $replacement = phpregex_playground_string($input, 'replacement');
        $givenLimit = $input['limit'] ?? null;
        $limit = \is_int($givenLimit) && $givenLimit >= -1 ? $givenLimit : -1;
        // The cap of the replacement is the request's, whichever function is asked: only preg_replace() reads one.
        if (null === $error && \strlen($replacement) > PHPREGEX_PLAYGROUND_REPLACEMENT_CAP) {
            $error = \sprintf('The replacement is over %d bytes.', PHPREGEX_PLAYGROUND_REPLACEMENT_CAP);
        }

        return ['function' => $function, 'flags' => $flags, 'bits' => $bits, 'replacement' => $replacement, 'limit' => $limit, 'error' => $error];
    }

    /**
     * The flags each of the five functions takes, by name and by bit, and
     * those it runs under when the request names none: what PHP accepts, not
     * what it tolerates. The engine ignores a bit it does not know, so the
     * flags of another function read as one of its own or as nothing: the
     * names are judged here, before it is asked.
     *
     * @return array<string, array{taken: array<string, int>, default: list<string>}>
     */
    function phpregex_playground_call_flags(): array
    {
        return [
            'preg_match' => [
                'taken' => ['PREG_OFFSET_CAPTURE' => \PREG_OFFSET_CAPTURE, 'PREG_UNMATCHED_AS_NULL' => \PREG_UNMATCHED_AS_NULL],
                'default' => ['PREG_OFFSET_CAPTURE', 'PREG_UNMATCHED_AS_NULL'],
            ],
            'preg_match_all' => [
                'taken' => [
                    'PREG_OFFSET_CAPTURE' => \PREG_OFFSET_CAPTURE,
                    'PREG_UNMATCHED_AS_NULL' => \PREG_UNMATCHED_AS_NULL,
                    'PREG_PATTERN_ORDER' => \PREG_PATTERN_ORDER,
                    'PREG_SET_ORDER' => \PREG_SET_ORDER,
                ],
                'default' => ['PREG_OFFSET_CAPTURE', 'PREG_UNMATCHED_AS_NULL', 'PREG_SET_ORDER'],
            ],
            'preg_replace' => ['taken' => [], 'default' => []],
            'preg_split' => [
                'taken' => [
                    'PREG_SPLIT_NO_EMPTY' => \PREG_SPLIT_NO_EMPTY,
                    'PREG_SPLIT_DELIM_CAPTURE' => \PREG_SPLIT_DELIM_CAPTURE,
                    'PREG_SPLIT_OFFSET_CAPTURE' => \PREG_SPLIT_OFFSET_CAPTURE,
                ],
                'default' => [],
            ],
            'preg_grep' => ['taken' => ['PREG_GREP_INVERT' => \PREG_GREP_INVERT], 'default' => []],
        ];
    }

    /**
     * How many of the sets the match gathered the page has a mark for, now
     * that the visitor's call answered: the first alone for preg_match(),
     * which stops there; the separators preg_split() cut on, as many as its
     * own loop went through (phpregex_playground_cut_on()); every set for the
     * three others, whose marks are those of today.
     *
     * @param int      $found how many sets the match gathered
     * @param int|null $cut   how many separators preg_split() cut on
     */
    function phpregex_playground_sets_shown(string $function, int $found, ?int $cut = null): int
    {
        if ('preg_match' === $function) {
            return \min(1, $found);
        }
        if ('preg_split' === $function) {
            return \min($cut ?? 0, $found);
        }

        return $found;
    }

    /**
     * The call the visitor wrote, run by the engine as PHP runs it: the
     * function under the flags the table admits, with the replacement and the
     * limit the request gives.
     *
     * What comes back is said as PHP says it
     * (phpregex_playground_call_answer()). The lists are the function's own:
     * where preg_replace() wrote the text of its replacement, the pieces of
     * preg_split(), the lines preg_grep() kept; five hundred elements of a
     * list at most. PHP returning false or null fills none of them, as it
     * answers no count.
     *
     * preg_replace() is bounded before it is asked, from the sets the match
     * already gathered, and the bound is the size of the result itself: for
     * each occurrence the limit lets the replacement touch, what the
     * replacement writes there — the text that stands as it is, and as many
     * times as each is written, every capture it refers to —, less the bytes
     * of the occurrence's whole match, which the result no longer holds; over
     * that, the bytes of the subject. A reference repeated a thousand times
     * writes its capture a thousand times, so the bound holds whatever the
     * replacement writes; and a match longer than what replaces it takes
     * bytes out, so a result may fit where its subject and what replaces it
     * weigh more than the cap. Past a million bytes the engine is not asked,
     * and the sentence proposes a lower limit. The text it returns is
     * measured all the same.
     *
     * preg_match_all() under the three flags of the match's own call asks
     * the engine for nothing: the sets are what it fills under them, and what
     * it returned is the count. Under any other flags it is asked, as every
     * other function is.
     *
     * @param array{function: string, flags: list<string>, bits: int, replacement: string, limit: int, error: ?string} $asked
     * @param array<int, array<int|string, mixed>>                                                     $sets   the sets of the match's own call, in order
     * @param list<int>                                                                                 $unitOf the UTF-16 index of every byte offset of the subject
     * @param int|false                                                                                  $count  what the match's own call returned
     *
     * @return array{0: array<string, mixed>|null, 1: string|null, 2: int|null, 3: array<int, array<int|string, mixed>>} the call, the sentence of the refusal, how many separators preg_split() cut on, and the occurrences the call acted on when only the search over the whole text gave up
     */
    function phpregex_playground_call(array $asked, string $regex, string $subject, array $sets, array $unitOf, int|false $count): array
    {
        $function = $asked['function'];
        $bits = $asked['bits'];
        $cut = null;
        $read = null;
        // The occurrences the call acted on, when only the search over the whole text gave up: they come back for the marks.
        $actedOn = [];

        if ('preg_replace' === $function) {
            $over = \sprintf('The replacement would produce more than %d bytes: lower the limit.', PHPREGEX_PLAYGROUND_RESULT_CAP);
            $read = phpregex_playground_replacement_read($asked['replacement']);
            if (null === $read) {
                // PHP read the replacement into nothing: what it would write cannot be bounded, and it is not asked.
                return [null, $over, null, []];
            }
            $touched = $asked['limit'] < 0 ? $sets : \array_slice($sets, 0, $asked['limit']);
            if (false === $count && $asked['limit'] > 0) {
                // The search over the whole text gave up: the occurrences a limit stops at are gathered here, for the bound and for the marks.
                $touched = phpregex_playground_first_sets($regex, $subject, $asked['limit']);
            }
            // The result weighs the subject, and for each occurrence touched, what stands in place of its match: the bytes the match took out are not in it any more.
            $bound = \strlen($subject);
            foreach ($touched as $set) {
                $bound += $read['literal'] - \strlen($set[0][0]);
                foreach ($read['references'] as $group => $times) {
                    // A group that took no part in the occurrence, or that the pattern does not have, writes nothing.
                    if (\is_string($set[$group][0] ?? null)) {
                        $bound += $times * \strlen($set[$group][0]);
                    }
                }
            }
            if ($bound > PHPREGEX_PLAYGROUND_RESULT_CAP) {
                return [null, $over, null, []];
            }
        }

        try {
            switch ($function) {
                case 'preg_match':
                    $returned = \preg_match($regex, $subject, $matches, $bits);
                    $call = phpregex_playground_call_answer($asked, $matches, false === $returned ? null : $returned);
                    // The search over the whole text gave up, and the first occurrence was found all the same: its set comes for the mark.
                    if (false === $count && 1 === $returned) {
                        $actedOn = phpregex_playground_first_sets($regex, $subject, 1);
                    }

                    break;

                case 'preg_match_all':
                    if (PHPREGEX_PLAYGROUND_SET_FLAGS === $bits) {
                        // The match's own call, flag for flag: the engine filled the sets under these flags and returned the count already.
                        $matches = $sets;
                        $returned = $count;
                    } else {
                        $returned = \preg_match_all($regex, $subject, $matches, $bits);
                    }
                    $call = phpregex_playground_call_answer($asked, $matches, false === $returned ? null : $returned);

                    break;

                case 'preg_replace':
                    $replaced = 0;
                    $text = \preg_replace($regex, $asked['replacement'], $subject, $asked['limit'], $replaced);
                    // The text PHP returned is measured all the same: a second net under the bound.
                    if (\is_string($text) && \strlen($text) > PHPREGEX_PLAYGROUND_RESULT_CAP) {
                        return [null, $over, null, []];
                    }
                    $call = phpregex_playground_call_answer($asked, $text, \is_string($text) ? $replaced : null);
                    if (\is_string($text)) {
                        $call['text'] = $text;
                        if (1 === preg_match('//u', $text)) {
                            $call = \array_replace($call, phpregex_playground_replaced($read, $subject, $touched, $replaced, $text) ?? []);
                        if (false === $count) {
                            $actedOn = \array_slice($touched, 0, $replaced);
                        }
                        } else {
                            // A text that is not UTF-8 — a character a match without u cut in two — is spelled "\xHH" on its way to the page, and is no longer PHP's text: the offsets located in it would not be the page's. Nothing is located in it.
                            $call['spelled'] = true;
                        }
                    }

                    break;

                case 'preg_split':
                    // Bounded before the engine builds it (phpregex_playground_split_elements()): what it would build is counted here, on the sets, and refused past the cap. The engine's split of a separator with many groups builds millions of elements in seconds, and the page gives a request four. A search over the whole text that gave up holds no sets, and the split may not go where it gave up — a limit stops it at its first kept piece: the separators are then asked of the engine one by one, as far as the count needs them.
                    if (phpregex_playground_split_elements(false !== $count ? $sets : phpregex_playground_each_set($regex, $subject), $bits, $asked['limit'], $subject) > PHPREGEX_PLAYGROUND_SPLIT_ELEMENTS) {
                        return [null, \sprintf('The split would build more than %d elements: lower the limit.', PHPREGEX_PLAYGROUND_SPLIT_ELEMENTS), null, []];
                    }
                    // The pieces with their offsets, PREG_SPLIT_OFFSET_CAPTURE asked for or not: they say where each stands in the subject.
                    $located = \preg_split($regex, $subject, $asked['limit'], $bits | \PREG_SPLIT_OFFSET_CAPTURE);
                    // What PHP returns as the request spells the flags: the pieces as they came under PREG_SPLIT_OFFSET_CAPTURE, else their texts alone — the engine wraps each piece as [text, offset] under the flag and writes the same text without it. The dump reads the first hundred elements of a list (phpregex_playground_dump()), so the texts of no more are taken off.
                    $returned = false === $located || 0 !== ($bits & \PREG_SPLIT_OFFSET_CAPTURE)
                        ? $located
                        : \array_map(static fn (array $piece): string => $piece[0], \array_slice($located, 0, PHPREGEX_PLAYGROUND_DUMP_ELEMENTS + 1));
                    // The pieces PHP kept, without the captures: they say which separators the split cut on. Without PREG_SPLIT_DELIM_CAPTURE, the pieces are already them.
                    $kept = false === $located || 0 === ($bits & \PREG_SPLIT_DELIM_CAPTURE)
                        ? $located
                        : \preg_split($regex, $subject, $asked['limit'], \PREG_SPLIT_OFFSET_CAPTURE | ($bits & \PREG_SPLIT_NO_EMPTY));
                    $cut = false === $kept ? 0 : phpregex_playground_cut_on($kept, $sets, $subject, $bits, $asked['limit']);
                    $call = phpregex_playground_call_answer($asked, $returned, false === $returned ? null : \count($located));
                    if (false !== $returned) {
                        $pieces = phpregex_playground_pieces($located, $bits, $sets, $subject, $cut);
                        $call['spelled'] = $pieces['spelled'];
                        unset($pieces['spelled']);
                        $call = \array_replace($call, $pieces);
                    }

                    break;

                default:
                    // preg_grep(): the lines of the text, as explode() cuts them. A text ending with a newline has a last, empty line.
                    $lines = \explode("\n", $subject);
                    $returned = \preg_grep($regex, $lines, $bits);
                    // Read before anything else calls preg_*: the engine may give up on the way and return the lines it kept until then, with an error. The list is not whole then, and "error" says so.
                    $grepError = \PREG_NO_ERROR === preg_last_error() ? null : preg_last_error_msg();
                    $call = phpregex_playground_call_answer($asked, $returned, false === $returned ? null : \count($returned));
                    if (false !== $returned) {
                        $call = \array_replace($call, phpregex_playground_grep($returned, $lines, $unitOf));
                    }
                    $call['error'] = $grepError;
            }
        } catch (\ValueError $e) {
            // What the table lets through and the engine refuses: two order flags on preg_match_all(). The engine's own words.
            return [null, $e->getMessage(), null, []];
        }

        return [$call, null, $cut, $actedOn];
    }

    /**
     * The answer of a call that ran: what PHP returned, as "dump" says it
     * (phpregex_playground_dump()), and in "returned" the name of what the
     * dump shows — the matches of the two functions of search are dumped as
     * an array even when PHP returned false —, and in "count" the number the
     * function answered with, null once PHP returned false or null.
     *
     * The lists stay null here: the function that owns one fills it, and only
     * when PHP answered. "error" is the PCRE error of the call itself when
     * PHP returned all the same — the lines preg_grep() kept before the
     * engine gave up —, and "spelled" says that the result holds a byte
     * that is no UTF-8 — a character the pattern cut in two —, spelled
     * on the way to the page; in a text so spelled nothing is located.
     *
     * @param array{function: string, flags: list<string>, bits: int, replacement: string, limit: int, error: ?string} $asked
     * @param mixed    $dumped what PHP returned, or the matches it filled
     * @param int|null $count
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_call_answer(array $asked, $dumped, ?int $count): array
    {
        [$dump, $cut] = phpregex_playground_dump($dumped);

        return [
            'function' => $asked['function'],
            'flags' => $asked['flags'],
            'returned' => false === $dumped ? 'false' : \strtolower(\gettype($dumped)),
            'count' => $count,
            'dump' => $dump,
            'dumpCut' => $cut,
            'error' => null,
            'spelled' => false,
            'text' => null,
            'replaced' => null,
            'replacedShown' => null,
            'replacedTotal' => null,
            'pieces' => null,
            'piecesShown' => null,
            'piecesTotal' => null,
            'kept' => null,
            'keptShown' => null,
            'keptTotal' => null,
            'lines' => null,
            'linesShown' => null,
            'linesTotal' => null,
        ];
    }

    /**
     * A value as var_export() writes it, cut to what a page can show: the
     * first hundred elements of every array, at every level, and 20 000 bytes
     * of text. What is kept is written exactly as the whole value would write
     * it.
     *
     * @param mixed $value
     *
     * @return array{0: string, 1: bool} the text, and whether it is cut
     */
    function phpregex_playground_dump($value): array
    {
        $cut = false;
        $dump = \var_export(phpregex_playground_dump_value($value, $cut), true);
        if (\strlen($dump) > PHPREGEX_PLAYGROUND_DUMP_CAP) {
            [$dump] = phpregex_playground_cut($dump, PHPREGEX_PLAYGROUND_DUMP_CAP);
            $cut = true;
        }

        return [$dump, $cut];
    }

    /**
     * The value with a hundred elements kept in every array, at every level,
     * under their own keys; $cut says whether one was left out.
     *
     * An array that kept all its elements is left where it stands, not
     * written back over itself: a value written over itself copies nothing
     * but costs a call and, to an array, its own copy. The sets of a match
     * carry hundreds of pairs that lose nothing, and their dump is built
     * from them all.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    function phpregex_playground_dump_value($value, bool &$cut)
    {
        if (!\is_array($value)) {
            return $value;
        }
        if (\count($value) > PHPREGEX_PLAYGROUND_DUMP_ELEMENTS) {
            $value = \array_slice($value, 0, PHPREGEX_PLAYGROUND_DUMP_ELEMENTS, true);
            $cut = true;
        }
        foreach ($value as $key => $item) {
            if (\is_array($item)) {
                $kept = phpregex_playground_dump_value($item, $cut);
                if ($kept !== $item) {
                    $value[$key] = $kept;
                }
            }
        }

        return $value;
    }

    /**
     * What preg_replace() wrote in the place of each occurrence shown, and
     * where it stands in the text PHP returned: [the text inserted, its offset
     * in bytes in that text, the same offset in UTF-16 units]; the first five
     * hundred are shown, all are counted.
     *
     * PHP says where it inserted nothing. The text written for an occurrence
     * is read again from its captures, the way PHP reads a replacement
     * (phpregex_playground_replacement_read()), and the text rebuilt from the
     * occurrences shown must be the head of the one PHP returned: that is
     * what tells they are the occurrences it replaced, written as it wrote
     * them. When it is not, nothing is located and null comes back: the lists
     * stay null, the text stays PHP's.
     *
     * @param array{written: string, marker: string, literal: int, references: array<int, int>} $read   how PHP reads the replacement
     * @param array<int, array<int|string, mixed>>                                               $sets   the sets of the match's own call, in order
     *
     * @return array{replaced: list<array{string, int, int}>, replacedShown: int, replacedTotal: int}|null
     */
    function phpregex_playground_replaced(array $read, string $subject, array $sets, int $replaced, string $text): ?array
    {
        // The occurrences PHP replaced are the first ones the match gathered: more of them than the match found, and nothing can be located.
        if ($replaced > \count($sets)) {
            return null;
        }
        $spans = [];
        $rebuilt = '';
        $from = 0;
        // What the marker of each group writes for the occurrence being read.
        $values = [];
        foreach ($read['references'] as $group => $times) {
            $values[$read['marker'].$group.$read['marker']] = '';
        }
        for ($i = 0; $i < \min($replaced, PHPREGEX_PLAYGROUND_SETS_CAP); $i++) {
            [$match, $offset] = $sets[$i][0];
            foreach ($read['references'] as $group => $times) {
                // A reference to a group that took no part in the occurrence writes nothing, as PHP writes it.
                $values[$read['marker'].$group.$read['marker']] = (string) ($sets[$i][$group][0] ?? '');
            }
            $inserted = [] === $values ? $read['written'] : \strtr($read['written'], $values);
            $rebuilt .= \substr($subject, $from, $offset - $from);
            $spans[] = [$inserted, \strlen($rebuilt)];
            $rebuilt .= $inserted;
            $from = $offset + \strlen($match);
        }
        if (\substr($text, 0, \strlen($rebuilt)) !== $rebuilt) {
            return null;
        }

        $units = phpregex_playground_units_at($text, \array_column($spans, 1));
        foreach ($units as $i => $unit) {
            $spans[$i][2] = $unit;
        }

        return ['replaced' => $spans, 'replacedShown' => \count($spans), 'replacedTotal' => $replaced];
    }

    /**
     * How PHP reads a replacement, asked of PHP itself: the replacement
     * written for a match whose every group is a marker around its number —
     * each reference is then written as the marker of its group, and what is
     * no reference as it stands —, how many bytes of that text stand as they
     * are, and how many times each group is written.
     *
     * The reading is PHP's own, not a copy of its rules: a reference has
     * more spellings than a copy would keep faithful ($01, ${01} and ${001}
     * do not read alike, and $10 past the groups writes nothing), and the
     * engine that applies them is the one asked. PHP is asked once, on a
     * pattern with a hundred captures — the match included, as many as a
     * reference can name —, every one a marker of two different letters
     * around its number. The reading depends on no capture but their number.
     * The marker is held by no piece of the replacement, and its two letters
     * differ, so that no letter of the replacement opens a false one.
     *
     * @return array{written: string, marker: string, literal: int, references: array<int, int>}|null null when PHP read nothing
     */
    function phpregex_playground_replacement_read(string $replacement): ?array
    {
        // Two different letters the replacement does not hold: 2 652 pairs exist, more than the 1 999 a replacement under its cap can hold.
        $letters = \array_merge(\range('a', 'z'), \range('A', 'Z'));
        $marker = null;
        foreach ($letters as $first) {
            foreach ($letters as $second) {
                if ($first !== $second && false === \strpos($replacement, $first.$second)) {
                    $marker = $first.$second;

                    break 2;
                }
            }
        }
        if (null === $marker) {
            return null;
        }

        // The whole match is the marker of group 0, five bytes; each group, in a lookahead, is the marker of its number.
        $pattern = '/\A'.$marker.'0'.$marker.'(?=';
        $subject = $marker.'0'.$marker;
        for ($group = 1; $group < 100; $group++) {
            $pattern .= '('.$marker.$group.$marker.')';
            $subject .= $marker.$group.$marker;
        }
        $read = \preg_replace($pattern.')/', $replacement, $subject, 1);
        if (!\is_string($read)) {
            return null;
        }
        // PHP returns the replacement written, then what follows the match: the markers of the groups, dropped here.
        $written = \substr($read, 0, -(\strlen($subject) - 5));

        // Between two markers stands the number of a reference; outside them, a text written as it is.
        $references = [];
        $marked = 0;
        $at = 0;
        while (true) {
            $open = \strpos($written, $marker, $at);
            if (false === $open) {
                break;
            }
            $close = \strpos($written, $marker, $open + 2);
            if (false === $close) {
                return null;
            }
            $group = (int) \substr($written, $open + 2, $close - $open - 2);
            $references[$group] = ($references[$group] ?? 0) + 1;
            $marked += $close + 2 - $open;
            $at = $close + 2;
        }

        return ['written' => $written, 'marker' => $marker, 'literal' => \strlen($written) - $marked, 'references' => $references];
    }

    /**
     * The UTF-16 index of the byte offsets $offsets of $text, counted the way
     * phpregex_playground_unit_of() counts: one unit per code point below
     * U+10000, two above, one per byte that is not UTF-8. A count that runs,
     * not a table: the text of a replacement may hold a million bytes, and a
     * run of one-byte characters is counted in one go.
     *
     * @param list<int> $offsets ascending
     *
     * @return list<int> one index per offset
     */
    function phpregex_playground_units_at(string $text, array $offsets): array
    {
        $oneByte = \implode('', \array_map('chr', \range(0, 0x7F)));
        $asked = \count($offsets);
        $units = [];
        $count = 0;
        $length = \strlen($text);
        $at = 0;
        $next = 0;
        while ($next < $asked) {
            $offset = $offsets[$next];
            if ($offset <= $at) {
                $units[] = $count;
                $next++;

                continue;
            }
            if ($at >= $length) {
                break;
            }
            $before = $count;
            $run = \strspn($text, $oneByte, $at, $offset - $at);
            if ($run > 0) {
                $at += $run;
                $count += $run;
            } else {
                $width = phpregex_playground_width($text, $at, $length);
                $at += $width;
                $count += 4 === $width ? 2 : 1;
            }
            // An offset inside a character has the index of its first byte.
            while ($next < $asked && $offsets[$next] < $at) {
                $units[] = $before;
                $next++;
            }
        }
        // The end of the text, and what would lie past it.
        while ($next < $asked) {
            $units[] = $count;
            $next++;
        }

        return $units;
    }

    /**
     * How many separators preg_split() cut on, read the way its own loop
     * goes: each separator writes the piece that precedes it — unless
     * PREG_SPLIT_NO_EMPTY drops it, empty — and the loop stops once the limit
     * is written, a dropped piece not counted. A limit of 1 writes the last
     * piece alone: no separator is cut on.
     *
     * $kept is what the engine returned for the same call without the
     * captures, each piece with its offset. The separators are the sets of
     * the match's own call, the same ones in the same order; the walk writes
     * each piece before its separator and finds it in that answer, and stops
     * where the two stop agreeing: past there lie the separators the limit
     * left uncut, and the last piece.
     *
     * @param list<array{string, int}>             $kept what preg_split() returned with PREG_SPLIT_OFFSET_CAPTURE, without PREG_SPLIT_DELIM_CAPTURE
     * @param array<int, array<int|string, mixed>> $sets
     */
    function phpregex_playground_cut_on(array $kept, array $sets, string $subject, int $bits, int $limit): int
    {
        if (1 === $limit) {
            return 0;
        }
        $noEmpty = 0 !== ($bits & \PREG_SPLIT_NO_EMPTY);
        $left = $limit > 1 ? $limit : -1;
        $at = 0;
        $from = 0;
        $cut = 0;
        foreach ($sets as $set) {
            [$match, $start] = $set[0];
            // The piece before the separator stands at the byte the previous one ended at, unless PREG_SPLIT_NO_EMPTY dropped it, empty.
            if (!$noEmpty || $start > $from) {
                if ($at >= \count($kept) || $kept[$at] !== [\substr($subject, $from, $start - $from), $from]) {
                    break;
                }
                $at++;
                if (-1 !== $left) {
                    $left--;
                }
            }
            $cut++;
            $from = $start + \strlen($match);
            // The limit is written: the loop stops here.
            if (-1 !== $left && $left <= 1) {
                break;
            }
        }

        return $cut;
    }

    /**
     * The first occurrences of a pattern in a text, as sets of the match's
     * own call (phpregex_playground_match()), at most $howMany of them and
     * five hundred: what a limit lets a call act on, gathered when the
     * search over the whole text gave up and holds none. Each is asked of
     * the engine from where the last ended, an empty match stepping over
     * the character it stands in, as the engine steps; the first that is
     * not found ends the gathering.
     *
     * @return array<int, array<int|string, mixed>>
     */
    function phpregex_playground_first_sets(string $regex, string $subject, int $howMany): array
    {
        $sets = [];
        foreach (phpregex_playground_each_set($regex, $subject) as $set) {
            if (\count($sets) >= \min($howMany, PHPREGEX_PLAYGROUND_SETS_CAP)) {
                break;
            }
            $sets[] = $set;
        }

        return $sets;
    }

    /**
     * The occurrences of a pattern in a text one by one, as sets of the
     * match's own call, asked of the engine only as they are read: each
     * from where the last ended, an empty match stepping over the
     * character it stands in, as the engine steps; the first that is not
     * found ends them. What reads them stops where it needs no more.
     *
     * @return \Generator<int, array<int|string, mixed>>
     */
    function phpregex_playground_each_set(string $regex, string $subject): \Generator
    {
        $length = \strlen($subject);
        $at = 0;
        while ($at <= $length) {
            $found = preg_match($regex, $subject, $set, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL, $at);
            if (1 !== $found) {
                return;
            }
            yield $set;
            $next = $set[0][1] + \strlen($set[0][0]);
            $at = $next > $set[0][1] ? $next : $next + phpregex_playground_width($subject, $next, $length);
        }
    }

    /**
     * What preg_split() will build for this request, in elements, counted
     * before the engine builds any. The separators are the sets of the
     * match's own call, with their captures, so what is counted is what the
     * engine builds: the pieces, and under PREG_SPLIT_DELIM_CAPTURE the
     * captures PHP adds after each separator — up to the highest group that
     * took part in it, the ones between written empty. A limit caps the
     * pieces PHP keeps before the rest of the subject, 0 being no limit:
     * under PREG_SPLIT_NO_EMPTY an empty piece is not kept and does not use
     * it up, so the separators cut on may be many more than the limit.
     *
     * Under PREG_SPLIT_NO_EMPTY the empty pieces and the empty captures are
     * not built, and are not counted; a separator that matches nothing makes
     * PHP fold a character into its piece, so the pieces counted there are
     * the ones that stand between two separators: what is counted is then
     * what is certain, never more than the engine builds, and the bound
     * refuses nothing that would have fitted.
     *
     * The count is exact up to the bound and stops once past it: what is
     * asked is whether the split fits, and a separator of 400 groups over
     * 10 000 bytes holds four million captures to walk — eight seconds of
     * the browser's engine for an answer known after a quarter of them.
     * Without PREG_SPLIT_NO_EMPTY the highest group that took part is
     * looked for from the last one down: every group of a separator
     * usually took part, and the walk stops at the first.
     *
     * @param iterable<int, array<int|string, mixed>> $sets
     */
    function phpregex_playground_split_elements(iterable $sets, int $bits, int $limit, string $subject): int
    {
        $noEmpty = 0 !== ($bits & \PREG_SPLIT_NO_EMPTY);
        $capture = 0 !== ($bits & \PREG_SPLIT_DELIM_CAPTURE);
        // The pieces PHP may still add before the rest of the subject, -1 for no limit: it counts the pieces it keeps alone, so under PREG_SPLIT_NO_EMPTY an empty piece leaves the limit as it was, and the separators that follow are cut on with their captures.
        $remaining = $limit >= 1 ? $limit - 1 : -1;
        $elements = 0;
        $from = 0;
        // The highest group of the pattern, read once, on the first set: every set comes from the same pattern, its numbers beside its names.
        $highest = null;
        foreach ($sets as $set) {
            if (0 === $remaining) {
                break;
            }
            if (null === $highest) {
                $highest = 0;
                foreach (\array_keys($set) as $group) {
                    if (\is_int($group) && $group > $highest) {
                        $highest = $group;
                    }
                }
            }
            [$match, $at] = $set[0];
            // The piece before the separator, unless it is empty and PREG_SPLIT_NO_EMPTY drops it: only a piece kept uses the limit up.
            if (!$noEmpty || $at > $from) {
                $elements++;
                if ($remaining > 0) {
                    $remaining--;
                }
            }
            if ($capture) {
                // The captures PHP adds after the separator: up to the highest group that took part in it; under PREG_SPLIT_NO_EMPTY the ones that are not empty, counted one by one.
                $last = 0;
                if ($noEmpty) {
                    foreach ($set as $group => $taken) {
                        // The names sit beside the numbers.
                        if (\is_int($group) && $group > 0 && null !== $taken[0] && '' !== $taken[0]) {
                            $last++;
                        }
                    }
                } else {
                    for ($group = $highest; $group > 0; $group--) {
                        if (isset($set[$group]) && null !== $set[$group][0]) {
                            $last = $group;

                            break;
                        }
                    }
                }
                $elements += $last;
            }
            $from = $at + \strlen($match);
            // Past the bound, the split is refused whatever follows: the rest is not walked.
            if ($elements > PHPREGEX_PLAYGROUND_SPLIT_ELEMENTS) {
                return $elements;
            }
        }
        // The last piece, the rest of the subject, unless it is empty and PREG_SPLIT_NO_EMPTY drops it.
        if (!$noEmpty || \strlen($subject) > $from) {
            $elements++;
        }

        return $elements;
    }

    /**
     * The pieces of a split as PHP gives them with their offsets: the text of
     * each, the byte of the subject it starts at, and whether it is one of
     * the captures of a separator, which PREG_SPLIT_DELIM_CAPTURE asks for;
     * the first five hundred are shown, all are counted.
     *
     * PHP marks a capture by its place only: after the piece that precedes
     * its separator, in the order of the groups, up to the highest that took
     * part in the separator; a group that took no part below it is written
     * empty, at -1. Under PREG_SPLIT_NO_EMPTY an empty capture is dropped, as
     * an empty piece is. The place is read from the sets of the match's own
     * call, the same separators with the same captures, for the $cut
     * separators the split cut on (phpregex_playground_cut_on()), and for as
     * long as PHP's answer agrees with them. What is left is read as pieces.
     * The walk stops where the pieces shown end: no mark is read past them,
     * and a separator may write hundreds of pieces.
     *
     * @param list<array{string, int}>             $split what preg_split() returned with PREG_SPLIT_OFFSET_CAPTURE
     * @param array<int, array<int|string, mixed>> $sets
     *
     * A piece that holds a byte that is no UTF-8 — a character the split
     * cut in two — comes spelled on the way to the page: "spelled" says
     * that one of the pieces shown does.
     *
     * @return array{pieces: list<array{text: string, offset: int, captured: bool}>, piecesShown: int, piecesTotal: int, spelled: bool}
     */
    function phpregex_playground_pieces(array $split, int $bits, array $sets, string $subject, int $cut): array
    {
        $total = \count($split);
        $end = \min($total, PHPREGEX_PLAYGROUND_SETS_CAP);
        $isCapture = \array_fill(0, $end, false);

        if (0 !== ($bits & \PREG_SPLIT_DELIM_CAPTURE) && $cut > 0) {
            $noEmpty = 0 !== ($bits & \PREG_SPLIT_NO_EMPTY);
            $at = 0;
            $from = 0;
            foreach (\array_slice($sets, 0, $cut) as $set) {
                if ($at >= $end) {
                    break;
                }
                [$match, $start] = $set[0];
                // The piece before the separator, unless PREG_SPLIT_NO_EMPTY dropped it, empty.
                if (!$noEmpty || $start > $from) {
                    $at++;
                }
                $last = 0;
                foreach ($set as $key => $capture) {
                    if (\is_int($key) && \is_array($capture) && null !== $capture[0]) {
                        $last = \max($last, $key);
                    }
                }
                for ($group = 1; $group <= $last; $group++) {
                    $capture = $set[$group] ?? [null, -1];
                    $text = null === $capture[0] ? '' : $capture[0];
                    if ($noEmpty && '' === $text) {
                        continue;
                    }
                    $expected = null === $capture[0] ? ['', -1] : [$text, $capture[1]];
                    if ($at >= $end || $split[$at] !== $expected) {
                        break 2;
                    }
                    $isCapture[$at] = true;
                    $at++;
                }
                $from = $start + \strlen($match);
            }
        }

        $shown = [];
        $spelled = false;
        for ($at = 0; $at < $end; $at++) {
            $spelled = $spelled || 1 !== preg_match('//u', $split[$at][0]);
            $shown[] = ['text' => $split[$at][0], 'offset' => $split[$at][1], 'captured' => $isCapture[$at]];
        }

        return ['pieces' => $shown, 'piecesShown' => \count($shown), 'piecesTotal' => $total, 'spelled' => $spelled];
    }

    /**
     * What preg_grep() kept, under the keys of the lines it was given, and
     * every line of the text with the span it takes in the subject: its first
     * byte, the byte after its last (the newline is not its own), the first
     * byte in UTF-16 units, and whether it was kept; five hundred elements of
     * each list at most, all counted.
     *
     * @param array<int, string> $kept   what preg_grep() returned, under the keys of the lines it was given
     * @param array<int, string> $lines  the lines of the text, as explode("\n") cuts them
     * @param list<int>          $unitOf the UTF-16 index of every byte offset of the subject
     *
     * @return array{kept: list<array{key: int, text: string}>, keptShown: int, keptTotal: int, lines: list<array{start: int, end: int, unit: int, kept: bool}>, linesShown: int, linesTotal: int}
     */
    function phpregex_playground_grep(array $kept, array $lines, array $unitOf): array
    {
        $keptShown = [];
        foreach ($kept as $key => $line) {
            if (\count($keptShown) >= PHPREGEX_PLAYGROUND_SETS_CAP) {
                break;
            }
            $keptShown[] = ['key' => $key, 'text' => $line];
        }
        $linesShown = [];
        $at = 0;
        foreach ($lines as $number => $line) {
            if (\count($linesShown) < PHPREGEX_PLAYGROUND_SETS_CAP) {
                $linesShown[] = ['start' => $at, 'end' => $at + \strlen($line), 'unit' => $unitOf[$at], 'kept' => \array_key_exists($number, $kept)];
            }
            $at += \strlen($line) + 1;
        }

        return [
            'kept' => $keptShown,
            'keptShown' => \count($keptShown),
            'keptTotal' => \count($kept),
            'lines' => $linesShown,
            'linesShown' => \count($linesShown),
            'linesTotal' => \count($lines),
        ];
    }

    /**
     * What the string keys of one match set say: the group names, by
     * number, and the mark the match left (the name of a (*MARK:z) it
     * passed, or of a (*PRUNE), (*THEN) or (*COMMIT) given one), else null.
     *
     * PHP writes a group's name just before its number, and the mark, a
     * string where a group is a pair, under "MARK" after the last group.
     * Beside a group named MARK, PHP 8.5 writes that key twice, the group's
     * pair and then the mark; the other releases write it once, the mark in
     * the group's place. A name is therefore read from where it stands,
     * whatever it holds: the key right before a number names that group.
     *
     * @param iterable<int|string, mixed> $set
     *
     * @return array{names: array<int, string>, mark: ?string}
     */
    function phpregex_playground_set_keys(iterable $set): array
    {
        $names = [];
        $mark = null;
        $name = null;
        foreach ($set as $key => $value) {
            if (\is_string($key)) {
                $name = $key;
                if ('MARK' === $key && \is_string($value)) {
                    $mark = $value;
                }

                continue;
            }
            if (null !== $name) {
                $names[(string) $key] = $name;
                $name = null;
            }
        }

        return ['names' => $names, 'mark' => $mark];
    }

    /**
     * PCRE2's text without the frame PHP puts around it: "preg_match_all(): "
     * on a server, "PHP Request Startup: " in the browser engine.
     */
    function phpregex_playground_engine_message(string $warning): string
    {
        if (1 === preg_match('/^(?:\w+\(\): |PHP Request Startup: )(.*)$/s', $warning, $m)) {
            return $m[1];
        }

        return $warning;
    }

    /**
     * The bytes before the pattern body: the leading whitespace PHP skips
     * (space, tab, newline, vertical tab, form feed, carriage return; not NUL)
     * and the opening delimiter.
     */
    function phpregex_playground_body_start(string $regex): int
    {
        return \strlen($regex) - \strlen(ltrim($regex, " \t\n\x0B\f\r")) + 1;
    }

    /**
     * How many bytes the character that starts at $at takes in $text, which
     * is $length bytes long: those of a valid UTF-8 sequence, as many as its
     * lead byte announces; one for a byte that is not UTF-8 on its own — a
     * continuation byte alone, a sequence cut short, and a form the engine
     * refuses under u (overlong, a surrogate, a code point past U+10FFFF).
     * The lead byte says how many bytes to read; the engine, asked as it is
     * of every subject under u, says whether they are one character: the
     * forms it refuses are not told apart here.
     */
    function phpregex_playground_width(string $text, int $at, int $length): int
    {
        $byte = \ord($text[$at]);
        $width = 1;
        if ($byte >= 0xF0 && $byte <= 0xF4) {
            $width = 4;
        } elseif ($byte >= 0xE0) {
            $width = 3;
        } elseif ($byte >= 0xC2 && $byte <= 0xDF) {
            $width = 2;
        }

        return $width > 1 && $at + $width <= $length && 1 === preg_match('/^.$/su', substr($text, $at, $width)) ? $width : 1;
    }

    /**
     * The UTF-16 index of every byte offset of $text, from 0 to its length:
     * one unit per code point below U+10000, two above, one per byte that is
     * not UTF-8 (the replacement character the page shows instead).
     *
     * @return list<int>
     */
    function phpregex_playground_unit_of(string $text): array
    {
        $table = [];
        $units = 0;
        $length = \strlen($text);
        $i = 0;
        while ($i < $length) {
            $width = phpregex_playground_width($text, $i, $length);
            for ($k = 0; $k < $width; $k++) {
                $table[] = $units;
            }
            // Four bytes: a code point of U+10000 or past, two units.
            $units += 4 === $width ? 2 : 1;
            $i += $width;
        }
        $table[] = $units;

        return $table;
    }

    /**
     * @return array{php: string, pcre: string, jit: bool, backtrackLimit: int}
     */
    function phpregex_playground_engine(): array
    {
        return [
            'php' => \PHP_VERSION,
            'pcre' => explode(' ', \PCRE_VERSION)[0],
            'jit' => '1' === (string) ini_get('pcre.jit'),
            'backtrackLimit' => (int) ini_get('pcre.backtrack_limit'),
        ];
    }

    /**
     * The release an engine names itself by, its major.minor: of a
     * "10.44 2024-06-07" as of a "10.44". What names no number stands as it is.
     */
    function phpregex_playground_release(string $pcre): string
    {
        return 1 === preg_match('/^\d+\.\d+/', $pcre, $release) ? $release[0] : $pcre;
    }

    /**
     * The engine the library judges for: the one named by the request (the
     * engine that matches, when another one analyses), else this one.
     *
     * @param array<mixed> $input
     *
     * @return array{php: string, pcre: string}
     */
    function phpregex_playground_target(array $input): array
    {
        $target = $input['target'] ?? null;
        if (\is_array($target) && \is_string($target['php'] ?? null) && \is_string($target['pcre'] ?? null)) {
            return ['php' => $target['php'], 'pcre' => $target['pcre']];
        }

        return ['php' => \PHP_VERSION, 'pcre' => explode(' ', \PCRE_VERSION)[0]];
    }

    /**
     * @param array{php: string, pcre: string} $target
     */
    function phpregex_playground_library(array $target): Regex
    {
        // The library wants a release ("8.6.0"); an engine may call itself
        // "8.6.0RC4". The caption keeps the engine's own words.
        $php = 1 === preg_match('/^\d+\.\d+(?:\.\d+)?/', $target['php'], $m) ? $m[0] : $target['php'];
        $pcre = 1 === preg_match('/^\d+\.\d+/', $target['pcre'], $m) ? $m[0] : $target['pcre'];

        return Regex::create([
            'php_version' => $php,
            'pcre_version' => $pcre,
            'max_pattern_length' => PHPREGEX_PLAYGROUND_PATTERN_CAP,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    function phpregex_playground_error(RegexException $error, string $source): array
    {
        return [
            'source' => $source,
            'class' => phpregex_playground_short_class($error),
            'message' => $error->getMessage(),
            'position' => $error->offset,
            'code' => $error->errorCode->value,
            'hint' => $error instanceof SemanticErrorException ? $error->hint : null,
        ];
    }

    /**
     * Text written into a line comment of the export: a line break or a PHP
     * close tag would end the comment, so both are spelled as escapes.
     */
    function phpregex_playground_comment_text(string $text): string
    {
        return str_replace(["\r", "\n", '?>'], ['\\r', '\\n', '?\\>'], $text);
    }

    function phpregex_playground_short_class(object $object): string
    {
        $class = $object::class;
        $slash = strrpos($class, '\\');

        return false === $slash ? $class : substr($class, $slash + 1);
    }

    /**
     * @param array<mixed> $input
     */
    function phpregex_playground_string(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return \is_string($value) ? $value : '';
    }

    /**
     * The subject, cut at the cap on a character boundary.
     *
     * @param array<mixed> $input
     *
     * @return array{string, bool}
     */
    function phpregex_playground_subject(array $input): array
    {
        return phpregex_playground_cut(phpregex_playground_string($input, 'subject'), PHPREGEX_PLAYGROUND_SUBJECT_CAP);
    }

    /**
     * The text cut at the cap on a character boundary: a character the cap
     * would split is dropped whole, so what remains is still UTF-8.
     *
     * @return array{string, bool}
     */
    function phpregex_playground_cut(string $text, int $cap): array
    {
        if (\strlen($text) <= $cap) {
            return [$text, false];
        }

        $cut = $cap;
        while ($cut > 0 && (\ord($text[$cut]) & 0xC0) === 0x80) {
            $cut--;
        }

        return [substr($text, 0, $cut), true];
    }

    /**
     * What the step trace reads of a request: the pattern body, its modifiers
     * and where the body sits in the regex (byte offsets, the X-Ray's), read
     * by the library's delimiter rules, and the subject cut at the trace's
     * own cap. A pattern with an explicit callout is refused, its input still
     * answered: the trace would interleave it with the automatic ones. A
     * pattern the delimiter rules refuse, or one past the page's cap, has no
     * input: the error is the one the analysis reports for it.
     *
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_trace_input(array $input): array
    {
        $started = hrtime(true);
        $regex = phpregex_playground_string($input, 'regex');
        $library = phpregex_playground_library(phpregex_playground_target($input));
        $answer = ['protocol' => PHPREGEX_PLAYGROUND_PROTOCOL, 'input' => null, 'refusal' => null, 'error' => null, 'timing' => ['traceInputMs' => 0.0]];

        $parsed = $library->parseTolerant($regex);
        $fault = [] !== $parsed->errors ? phpregex_playground_error($parsed->errors[0], 'parse') : null;

        try {
            $parts = DelimitedPattern::fromDelimited($regex, $library->target());
        } catch (RegexException $e) {
            $answer['error'] = $fault ?? phpregex_playground_error($e, 'parse');

            return phpregex_playground_timed($answer, 'traceInputMs', $started);
        }
        // Past the cap the library refuses the pattern before reading it: the
        // fault is the analysis's own.
        if (null !== $fault && \strlen($regex) > PHPREGEX_PLAYGROUND_PATTERN_CAP) {
            $answer['error'] = $fault;

            return phpregex_playground_timed($answer, 'traceInputMs', $started);
        }

        [$subject, $truncated] = phpregex_playground_cut(phpregex_playground_string($input, 'subject'), PHPREGEX_PLAYGROUND_TRACE_SUBJECT_CAP);
        $bodyStart = phpregex_playground_body_start($regex);
        $answer['input'] = [
            'body' => $parts->pattern,
            'modifiers' => $parts->flags,
            'bodyStart' => $bodyStart,
            'bodyEnd' => $bodyStart + \strlen($parts->pattern),
            'subject' => $subject,
            'subjectBytes' => \strlen($subject),
            'subjectTruncated' => $truncated,
        ];
        if (phpregex_playground_has_node($parsed->ast->accept(new JsonDumper()), 'callout')) {
            $answer['refusal'] = 'This pattern carries an explicit callout; the trace is not offered for it.';
        }

        return phpregex_playground_timed($answer, 'traceInputMs', $started);
    }

    /**
     * Whether a dumped tree holds a node of the kind, at any depth.
     *
     * @param array<string, mixed> $node
     */
    function phpregex_playground_has_node(array $node, string $type): bool
    {
        if ($type === ($node['type'] ?? null)) {
            return true;
        }
        foreach (phpregex_playground_children($node) as $child) {
            if (phpregex_playground_has_node($child, $type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_format(array $input): array
    {
        $started = hrtime(true);
        $regex = phpregex_playground_string($input, 'regex');
        $library = phpregex_playground_library(phpregex_playground_target($input));
        $answer = ['protocol' => PHPREGEX_PLAYGROUND_PROTOCOL, 'format' => null, 'error' => null, 'timing' => ['formatMs' => 0.0]];

        $fault = phpregex_playground_parse_fault($library, $regex);
        if (null !== $fault) {
            $answer['error'] = $fault;

            return phpregex_playground_timed($answer, 'formatMs', $started);
        }

        $width = \is_int($input['width'] ?? null) ? $input['width'] : 80;
        $compact = true === ($input['compact'] ?? false);

        try {
            $result = $compact ? $library->compact($regex) : $library->format($regex, $width);
        } catch (InvalidRegexOptionException $e) {
            $answer['error'] = ['source' => 'format', 'class' => phpregex_playground_short_class($e), 'message' => $e->getMessage(), 'position' => null, 'code' => null, 'hint' => null];

            return phpregex_playground_timed($answer, 'formatMs', $started);
        } catch (FormattingException $e) {
            // The formatter refused to hand over a pattern that would not read
            // back as the same one: the pattern stays as written.
            $answer['format'] = ['pattern' => $regex, 'changed' => false, 'refusal' => phpregex_playground_format_refusal('round_trip')];

            return phpregex_playground_timed($answer, 'formatMs', $started);
        }

        $refusal = null !== $result->refusal ? phpregex_playground_format_refusal($result->refusal->value) : null;
        $pattern = $result->pattern;
        $changed = $result->isChanged();
        // The formatter checks its own output; the boundary checks once more,
        // for the page shows the result as a pattern to copy: it parses, and
        // written on one line it is the pattern that was given.
        if (null === $refusal && $changed && !phpregex_playground_same_pattern($library, $regex, $pattern)) {
            $refusal = phpregex_playground_format_refusal('round_trip');
            $pattern = $regex;
            $changed = false;
        }
        $answer['format'] = ['pattern' => $pattern, 'changed' => $changed, 'refusal' => $refusal];

        return phpregex_playground_timed($answer, 'formatMs', $started);
    }

    /**
     * Two spellings of one pattern: both parse, and compacted to one line they
     * are the same bytes.
     */
    function phpregex_playground_same_pattern(Regex $library, string $before, string $after): bool
    {
        try {
            if ([] !== $library->parseTolerant($after)->errors) {
                return false;
            }

            return $library->compact($before)->pattern === $library->compact($after)->pattern;
        } catch (RegexException $e) {
            return false;
        }
    }

    /**
     * The formatter's refusals, each said in a sentence: the library names
     * them by a code and leaves the words to the caller.
     *
     * @return array{code: string, message: string}
     */
    function phpregex_playground_format_refusal(string $code): array
    {
        $sentences = [
            'newline_convention' => 'The pattern holds # comments under a newline convention where a comment does not end at a line feed.',
            'spaced_quantifier' => 'The pattern holds a quantifier written with spaces, which x would turn into another pattern.',
            'extended_mode_switched_off' => 'The pattern turns x off at its top level: a line break after that point would be a literal.',
            'line_break_in_name' => 'A verb name or a callout string holds a raw line break that no escape can spell.',
            'parenthesis_in_comment' => 'Under a ( delimiter, a # comment holds a ) that PHP counts and no escape can hide.',
            'delimiter_misread' => 'The pattern hides a character of its delimiter behind \c\, which PHP and PCRE read differently.',
            'round_trip' => 'The formatter\'s output did not read back as the same pattern.',
        ];

        return ['code' => $code, 'message' => $sentences[$code] ?? 'The formatter gave the pattern back as written.'];
    }

    /**
     * The pattern as a railroad — an SVG that carries its own style — and
     * the same drawing as a Mermaid source: the renderers' own, both, of the
     * tree the library reads of the pattern.
     *
     * The guard is the analysis's: a pattern the tolerant parse finds at
     * fault, the tree it recovered included, or that validate() refuses is
     * not drawn, nothing being guessed of a pattern the engine refuses, and
     * its fault is answered under error (phpregex_playground_pattern_fault()).
     *
     * The request has no cap of its own: the heaviest drawing measured of a
     * pattern under the pattern cap (a star repeated to its last byte) is
     * 525 454 bytes of SVG, so the cap of the pattern is the bound.
     *
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_diagram(array $input): array
    {
        $started = hrtime(true);
        $regex = phpregex_playground_string($input, 'regex');
        $library = phpregex_playground_library(phpregex_playground_target($input));
        $answer = ['protocol' => PHPREGEX_PLAYGROUND_PROTOCOL, 'diagram' => null, 'error' => null, 'timing' => ['diagramMs' => 0.0]];

        $fault = phpregex_playground_pattern_fault($library, $regex);
        if (null !== $fault) {
            $answer['error'] = $fault;

            return phpregex_playground_timed($answer, 'diagramMs', $started);
        }

        $ast = $library->parse($regex);
        $answer['diagram'] = [
            'svg' => $ast->accept(new RailroadSvgRenderer()),
            'mermaid' => $ast->accept(new MermaidRenderer()),
        ];

        return phpregex_playground_timed($answer, 'diagramMs', $started);
    }

    /**
     * Whether two patterns find the same strings, and when they do not a
     * string that each one alone finds: the shortest, from the solver. The
     * patterns are compared the way preg_match() searches a text, a match
     * free to start anywhere; what is captured and the alternative that wins
     * a match are not compared.
     *
     * The guard reads each pattern as the analysis reads one, the library's
     * refusal of a pattern past the cap included, then validate() judges it:
     * the first pattern refused is named by its side under error, and
     * nothing of the pair is compared.
     *
     * Before any of it, the engine: a comparison is judged with the
     * character tables of the engine that runs it — under u, \w is not one
     * set of letters on every release —, so a request showing another
     * release of PCRE2 is refused, and the refusal names both. The request
     * that shows the engine here, or none, is compared.
     *
     * The solver reads the regular part of a pattern and answers under
     * budgets. Its refusal is answered as such, never as a fault of a
     * pattern: a budget spent says which and how large, a construction the
     * automata do not read is named by the solver's message. Whatever else
     * the engine raises here is the request's answer under error: compare
     * never answers a fatal.
     *
     * The string a side alone finds is answered as the engine matched it
     * (bytes, valid UTF-8 or not), and once more as the page can show it
     * (phpregex_playground_quoted()), with whether a text field can hold it
     * (phpregex_playground_printable()).
     *
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_compare(array $input): array
    {
        $started = hrtime(true);
        $target = phpregex_playground_target($input);
        $answer = ['protocol' => PHPREGEX_PLAYGROUND_PROTOCOL, 'compare' => null, 'refusal' => null, 'error' => null, 'timing' => ['compareMs' => 0.0]];

        // Another release shown: nothing is read. Both releases are said as major.minor.
        $running = phpregex_playground_release(explode(' ', \PCRE_VERSION)[0]);
        $shown = phpregex_playground_release($target['pcre']);
        if ($shown !== $running) {
            $answer['refusal'] = [
                'side' => null,
                'kind' => 'engine',
                'message' => \sprintf('This comparison is judged with the character tables of PCRE2 %s, and PHP %s comes with %s.', $running, $target['php'], $shown),
                'phase' => null,
                'limit' => null,
            ];

            return phpregex_playground_timed($answer, 'compareMs', $started);
        }

        $library = phpregex_playground_library($target);
        $patterns = ['left' => phpregex_playground_string($input, 'left'), 'right' => phpregex_playground_string($input, 'right')];

        try {
            foreach ($patterns as $side => $pattern) {
                $fault = phpregex_playground_pattern_fault($library, $pattern);
                if (null !== $fault) {
                    $answer['error'] = $fault + ['side' => $side];

                    return phpregex_playground_timed($answer, 'compareMs', $started);
                }
            }

            $result = (new LanguageSolver($library->parser()))->equivalent($patterns['left'], $patterns['right'], new SolverOptions(matchMode: MatchMode::Partial));
        } catch (ComplexityException $e) {
            $answer['refusal'] = [
                'side' => null,
                'kind' => $e->isLimitReached() ? 'limit' : 'unsupported',
                'message' => $e->getMessage(),
                'phase' => $e->phase,
                'limit' => $e->limit,
            ];

            return phpregex_playground_timed($answer, 'compareMs', $started);
        } catch (\Throwable $e) {
            $answer['error'] = ['source' => 'compare', 'class' => phpregex_playground_short_class($e), 'message' => $e->getMessage(), 'position' => null, 'code' => null, 'hint' => null, 'side' => null];

            return phpregex_playground_timed($answer, 'compareMs', $started);
        }

        $leftOnly = $result->leftOnlyExample;
        $rightOnly = $result->rightOnlyExample;
        $answer['compare'] = [
            'verdict' => $result->isEquivalent ? 'equivalent' : 'different',
            'leftOnly' => $leftOnly,
            'rightOnly' => $rightOnly,
            'leftOnlyEscaped' => phpregex_playground_quoted($leftOnly),
            'rightOnlyEscaped' => phpregex_playground_quoted($rightOnly),
            'leftOnlyPrintable' => phpregex_playground_printable($leftOnly),
            'rightOnlyPrintable' => phpregex_playground_printable($rightOnly),
        ];

        return phpregex_playground_timed($answer, 'compareMs', $started);
    }

    /**
     * A string between double quotes, every byte outside 0x20-0x7E spelled
     * as an uppercase "\xHH" escape, a backslash doubled and a double quote
     * escaped: a byte the page cannot carry as it is still reads exactly.
     * No string is no spelling.
     */
    function phpregex_playground_quoted(?string $text): ?string
    {
        if (null === $text) {
            return null;
        }
        // The backslash and the quote are escaped first; a backslash the hex writes after stays single.
        $escaped = \strtr($text, ['\\' => '\\\\', '"' => '\\"']);

        return '"'.\preg_replace_callback('/[^\x20-\x7E]/', static fn (array $match): string => \sprintf('\\x%02X', \ord($match[0])), $escaped).'"';
    }

    /**
     * Whether a text field can hold the string as it is: valid UTF-8, and
     * no byte under 0x20 but a tab and a line feed. No string shows nothing.
     */
    function phpregex_playground_printable(?string $text): bool
    {
        return null !== $text && 1 === \preg_match('//u', $text) && 1 !== \preg_match('/[\x00-\x08\x0B-\x1F]/', $text);
    }

    /**
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_redos(array $input): array
    {
        $started = hrtime(true);
        $regex = phpregex_playground_string($input, 'regex');
        $library = phpregex_playground_library(phpregex_playground_target($input));
        $mode = 'confirmed' === ($input['mode'] ?? null) ? RedosMode::Confirmed : RedosMode::Theoretical;
        $answer = ['protocol' => PHPREGEX_PLAYGROUND_PROTOCOL, 'redos' => null, 'error' => null, 'timing' => ['redosMs' => 0.0]];

        $replayError = null;

        try {
            $analysis = $library->redos($regex, new RedosOptions($mode));
            $verdict = phpregex_playground_verdict($analysis);
        } catch (RegexException $e) {
            $answer['error'] = phpregex_playground_error($e, 'redos');

            return phpregex_playground_timed($answer, 'redosMs', $started);
        } catch (\Error $e) {
            // The replay runs the library's confirmation, which this engine may
            // not carry through, when it runs or when it is written out (a
            // 32-bit engine reads a 32-bit mask as a float, which the library
            // refuses). The verdict without the replay is answered, with the
            // reason the replay has none.
            if (RedosMode::Confirmed !== $mode) {
                throw $e;
            }
            $replayError = phpregex_playground_short_class($e).': '.$e->getMessage();
            $analysis = $library->redos($regex, new RedosOptions(RedosMode::Theoretical));
            $verdict = phpregex_playground_verdict($analysis);
        }

        $verdict['replay_error'] = $replayError;
        $verdict['linear'] = phpregex_playground_linear($analysis);
        // The witness as bytes, built here: its JSON spelling is escaped text.
        $verdict['attack'] = null;
        $verdict['least'] = null;
        $witness = $analysis->witness;
        if (null !== $witness) {
            $verdict['least'] = phpregex_playground_least($witness);
            // Thirty repetitions, or the least the attack costs from: a text
            // a subject cannot hold is withheld, and not built, and so is
            // one no number of repetitions is known for.
            $repetitions = max(30, $witness->minRepetitions);
            $attack = null === $witness->minRepetitions || $repetitions * \strlen($witness->pump) > PHPREGEX_PLAYGROUND_SUBJECT_CAP ? null : $witness->build($repetitions);
            $confirmation = $analysis->confirmation;
            if (null !== $confirmation) {
                foreach ($confirmation->samples as $sample) {
                    // The input that tripped the engine, as it was: the preview
                    // holds it whole when it fits.
                    if (null !== $sample->pregError && \is_string($sample->inputPreview) && \strlen($sample->inputPreview) === $sample->inputLength) {
                        $attack = $sample->inputPreview;

                        break;
                    }
                }
            }
            $verdict['attack'] = null === $attack ? null : phpregex_playground_attack($attack);
        }
        $answer['redos'] = $verdict;

        return phpregex_playground_timed($answer, 'redosMs', $started);
    }

    /**
     * From which n a witness costs, or why no n is said, in the words of the
     * library: what it writes after the text, whose last part, the pump or
     * the suffix, closes the last quote.
     */
    function phpregex_playground_least(RedosWitness $witness): string
    {
        $said = substr((string) strrchr($witness->render(), '"'), 1);

        return '' === $witness->suffix ? substr($said, \strlen(' x n')) : $said;
    }

    /**
     * The attack string as the page can offer it for a subject: text (bytes
     * that are not UTF-8 could not reach the subject field as they are) and
     * no longer than a subject can be (the match tab would cut it, the check
     * and the export refuse it), else withheld.
     */
    function phpregex_playground_attack(string $attack): ?string
    {
        if (\strlen($attack) > PHPREGEX_PLAYGROUND_SUBJECT_CAP || 1 !== preg_match('//u', $attack)) {
            return null;
        }

        return $attack;
    }

    /**
     * The verdict as plain arrays: the library's objects are written out here,
     * where a failure to write them is still the request's own.
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_verdict(object $analysis): array
    {
        /** @var array<string, mixed> $verdict */
        $verdict = json_decode(json_encode($analysis->jsonSerialize(), \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);

        return $verdict;
    }

    /**
     * The rule regex-phpunit's assertPatternIsLinear() applies: one attempt
     * proven linear, and an unanchored search read exactly that holds no
     * cost, whatever the functions that look for every match add. A search
     * the analysis could not read is not linear: no witness found is no
     * search proven.
     */
    function phpregex_playground_linear(object $analysis): bool
    {
        return null === $analysis->searchCost && $analysis->isSearchRead();
    }

    /**
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_transpile(array $input): array
    {
        $started = hrtime(true);
        $regex = phpregex_playground_string($input, 'regex');
        // The dialect has a key of its own: "target" names the engine to judge for.
        $dialect = phpregex_playground_string($input, 'dialect');
        $library = phpregex_playground_library(phpregex_playground_target($input));
        $answer = ['protocol' => PHPREGEX_PLAYGROUND_PROTOCOL, 'transpile' => null, 'refusal' => null, 'error' => null, 'timing' => ['transpileMs' => 0.0]];

        $fault = phpregex_playground_parse_fault($library, $regex);
        if (null !== $fault) {
            $answer['error'] = $fault;

            return phpregex_playground_timed($answer, 'transpileMs', $started);
        }

        // The page sends each release with its own dialect, and an empty
        // string with the others: none named is the transpiler's default.
        $pythonVersion = $input['pythonVersion'] ?? null;
        $rustRegexVersion = $input['rustRegexVersion'] ?? null;

        try {
            $options = new TranspileOptions(
                pythonVersion: \is_string($pythonVersion) && '' !== $pythonVersion ? $pythonVersion : null,
                rustRegexVersion: \is_string($rustRegexVersion) && '' !== $rustRegexVersion ? $rustRegexVersion : null,
            );
        } catch (InvalidRegexOptionException $e) {
            $answer['error'] = ['source' => 'transpile', 'class' => phpregex_playground_short_class($e), 'message' => $e->getMessage(), 'position' => null, 'code' => null, 'hint' => null];

            return phpregex_playground_timed($answer, 'transpileMs', $started);
        }

        try {
            $answer['transpile'] = $library->transpile($regex, $dialect, $options)->jsonSerialize();
        } catch (RegexException|InvalidRegexOptionException $e) {
            // A construct the dialect has no spelling for, or a dialect the
            // transpiler does not know: content, in the transpiler's words.
            $answer['refusal'] = ['message' => $e->getMessage()];
        }

        return phpregex_playground_timed($answer, 'transpileMs', $started);
    }

    /**
     * Subjects for the pattern: a few the engine matches, drawn at random from
     * the tree (the same ones for the same pattern), a few it does not, each
     * one run through preg_match() here before it is answered.
     *
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_samples(array $input): array
    {
        $started = hrtime(true);
        $regex = phpregex_playground_string($input, 'regex');
        $library = phpregex_playground_library(phpregex_playground_target($input));
        $answer = ['protocol' => PHPREGEX_PLAYGROUND_PROTOCOL, 'samples' => null, 'error' => null, 'timing' => ['samplesMs' => 0.0]];

        $fault = phpregex_playground_parse_fault($library, $regex);
        if (null !== $fault) {
            $answer['error'] = $fault;

            return phpregex_playground_timed($answer, 'samplesMs', $started);
        }

        $seed = crc32($regex);
        $matching = [];
        foreach ([0, 1, 2] as $draw) {
            try {
                $matching[] = (new SampleGenerator($library->parser(), 3, $seed + $draw))->generate($regex);
            } catch (RegexException $e) {
                break;
            }
        }
        $cases = $library->parse($regex)->accept(new TestCaseGenerator($library->parser()));
        $matching = array_merge($matching, $cases['matching']);
        $nonMatching = $cases['non_matching'];

        $dropped = 0;
        $answer['samples'] = [
            'matching' => phpregex_playground_kept($regex, $matching, 1, $dropped),
            'nonMatching' => phpregex_playground_kept($regex, $nonMatching, 0, $dropped),
            'seed' => $seed,
            'dropped' => $dropped,
        ];

        return phpregex_playground_timed($answer, 'samplesMs', $started);
    }

    /**
     * The strings the engine agrees with, at most three, no duplicate, none
     * with a control byte a chip could not show (a line feed and a tab may
     * stand in a subject), none that is not UTF-8 (the page carries text),
     * none longer than a subject can be (the match tab, the check and the
     * export would cut it).
     *
     * @param list<string> $candidates
     *
     * @return list<string>
     */
    function phpregex_playground_kept(string $regex, array $candidates, int $expected, int &$dropped): array
    {
        $kept = [];
        foreach ($candidates as $candidate) {
            // No duplicate, no control byte a chip could not show, nothing a
            // page carrying text could not send back as it is, nothing
            // longer than a subject can be.
            if (!\is_string($candidate) || \strlen($candidate) > PHPREGEX_PLAYGROUND_SUBJECT_CAP || \in_array($candidate, $kept, true) || 1 === preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $candidate) || 1 !== preg_match('//u', $candidate)) {
                continue;
            }
            if (phpregex_playground_check_one($regex, $candidate)['matched'] !== $expected) {
                $dropped++;

                continue;
            }
            $kept[] = $candidate;
            if (3 === \count($kept)) {
                break;
            }
        }

        return $kept;
    }

    /**
     * The engine alone on a list of subjects: what preg_match() answers for
     * each, run without the JIT the way regex-phpunit runs its assertions, so
     * what is answered here is what a pasted test will see.
     *
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_check(array $input): array
    {
        $started = hrtime(true);
        $regex = phpregex_playground_string($input, 'regex');
        $subjects = phpregex_playground_subjects($input);
        $checks = [];
        if (\is_array($subjects) && \strlen($regex) <= PHPREGEX_PLAYGROUND_PATTERN_CAP) {
            foreach ($subjects as $subject) {
                $checks[] = phpregex_playground_check_one($regex, $subject);
            }
        }

        return phpregex_playground_timed([
            'protocol' => PHPREGEX_PLAYGROUND_PROTOCOL,
            'engine' => phpregex_playground_engine(),
            'checks' => $checks,
            'timing' => ['checkMs' => 0.0],
        ], 'checkMs', $started);
    }

    /**
     * The subjects a request names, when they are what a check or an export
     * takes: a list of at most fifty strings, none past the subject cap.
     * Otherwise the reason, in a sentence.
     *
     * @param array<mixed> $input
     *
     * @return list<string>|string
     */
    function phpregex_playground_subjects(array $input)
    {
        $subjects = $input['subjects'] ?? null;
        if (!\is_array($subjects)) {
            return 'The subjects must be a list of strings.';
        }
        if (\count($subjects) > PHPREGEX_PLAYGROUND_SUBJECTS_CAP) {
            return \sprintf('At most %d subjects at a time.', PHPREGEX_PLAYGROUND_SUBJECTS_CAP);
        }
        $list = [];
        foreach ($subjects as $subject) {
            if (!\is_string($subject)) {
                return 'The subjects must be a list of strings.';
            }
            if (\strlen($subject) > PHPREGEX_PLAYGROUND_SUBJECT_CAP) {
                return \sprintf('A subject is longer than %d bytes: the test would assert something that was never matched.', PHPREGEX_PLAYGROUND_SUBJECT_CAP);
            }
            $list[] = $subject;
        }

        return $list;
    }

    /**
     * The day the exported file says it was written: the request's, when it
     * names one (a stored sample is written once and compared ever after),
     * else today. A day that is not one, spelled YYYY-MM-DD, is refused.
     *
     * @param array<mixed> $input
     *
     * @return array{date: string, refusal: null}|array{date: null, refusal: string}
     */
    function phpregex_playground_date(array $input): array
    {
        if (!\array_key_exists('date', $input)) {
            return ['date' => date('Y-m-d'), 'refusal' => null];
        }
        $date = $input['date'];
        if (\is_string($date) && 1 === preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return ['date' => $date, 'refusal' => null];
        }

        return ['date' => null, 'refusal' => 'The date must be a day, spelled YYYY-MM-DD.'];
    }

    /**
     * One preg_match() without the JIT: matched (1, 0, or null when the engine
     * refused or gave up), the engine's message, and the first match's groups
     * as PHP writes them, by name and by number, a group that did not
     * participate as null. The mark the match left is no group, and is not
     * among them.
     *
     * @return array{matched: ?int, error: ?string, groups: ?object}
     */
    function phpregex_playground_check_one(string $regex, string $subject): array
    {
        $jit = ini_get('pcre.jit');
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning ??= $message;

            return true;
        });

        try {
            // ini_set() may be disabled, in which case PHP 8 has no such
            // function: the engine then runs as it is set, which the browser
            // engine already runs without JIT.
            $toggles = \function_exists('ini_set');
            if ($toggles) {
                @ini_set('pcre.jit', '0');
            }
            $result = preg_match($regex, $subject, $groups, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
            $error = preg_last_error_msg();
        } finally {
            if ($toggles && false !== $jit) {
                @ini_set('pcre.jit', $jit);
            }
            restore_error_handler();
        }

        if (null !== $warning) {
            return ['matched' => null, 'error' => phpregex_playground_engine_message($warning), 'groups' => null];
        }
        if (false === $result) {
            return ['matched' => null, 'error' => $error, 'groups' => null];
        }
        if (0 === $result) {
            return ['matched' => 0, 'error' => null, 'groups' => null];
        }
        $shape = [];
        foreach ($groups as $key => $capture) {
            // The mark the match left is a string under "MARK", no group.
            if (!\is_array($capture)) {
                continue;
            }
            [$text, $offset] = $capture;
            if (null === $text || -1 === $offset) {
                $shape[(string) $key] = null;

                continue;
            }
            // Without u, a group may take part of a character: the answer
            // carries text, so the bytes travel beside it, in hex.
            $shape[(string) $key] = 1 === preg_match('//u', $text) ? [$text, $offset] : [$text, $offset, bin2hex($text)];
        }

        return ['matched' => 1, 'error' => null, 'groups' => (object) $shape];
    }

    /**
     * A regex-phpunit test asserting what the engine answered for the
     * subjects: a method with its data provider, to paste into a test class,
     * and the same body wrapped in a class of its own. Every string in it is
     * written by var_export(); every expectation is the engine's own answer.
     *
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_export(array $input): array
    {
        $started = hrtime(true);
        $regex = phpregex_playground_string($input, 'regex');
        $library = phpregex_playground_library(phpregex_playground_target($input));
        $answer = ['protocol' => PHPREGEX_PLAYGROUND_PROTOCOL, 'export' => null, 'error' => null, 'timing' => ['exportMs' => 0.0]];

        $fault = phpregex_playground_parse_fault($library, $regex);
        if (null !== $fault) {
            $answer['error'] = $fault;

            return phpregex_playground_timed($answer, 'exportMs', $started);
        }
        $subjects = phpregex_playground_subjects($input);
        $date = phpregex_playground_date($input);
        if (\is_string($subjects) || null === $date['date']) {
            $answer['error'] = ['source' => 'export', 'class' => null, 'message' => \is_string($subjects) ? $subjects : $date['refusal'], 'position' => null, 'code' => null, 'hint' => null];

            return phpregex_playground_timed($answer, 'exportMs', $started);
        }

        // The engine's answers: the ones handed over (another instance of the
        // engine matched, the one the page shows), else this engine's.
        $checks = [];
        $given = $input['checks'] ?? null;
        foreach ($subjects as $i => $subject) {
            $check = \is_array($given) ? ($given[$i] ?? null) : null;
            $checks[] = \is_array($check) && \array_key_exists('matched', $check) ? $check : phpregex_playground_check_one($regex, $subject);
        }

        $analysis = $library->redos($regex);
        $linear = phpregex_playground_linear($analysis);

        // A name owning two numbers, under (?J), is asserted by number alone.
        $names = phpregex_playground_group_names($library->parse($regex)->accept(new JsonDumper()));
        $duplicates = array_keys(array_filter(array_count_values($names), static fn (int $count): bool => $count > 1));

        $rows = [];
        $refused = 0;
        $assertions = 1;
        foreach ($subjects as $i => $subject) {
            $check = $checks[$i];
            if (null === $check['matched']) {
                $refused++;
                // A line break or a PHP close tag would end the comment: both are
                // spelled as escapes, so the exported file always parses.
                $rows[] = \sprintf('        // %s: the engine answered "%s"; nothing to assert', phpregex_playground_comment_text(var_export($subject, true)), phpregex_playground_comment_text((string) $check['error']));

                continue;
            }
            $assertions++;
            $expectation = 1 === $check['matched'] ? phpregex_playground_expectation((array) ($check['groups'] ?? []), $names, $duplicates) : '[]';
            $rows[] = \sprintf(
                "        yield 'subject %d' => ['subject' => %s, 'matches' => %s, 'expectation' => %s];",
                $i + 1,
                var_export($subject, true),
                1 === $check['matched'] ? 'true' : 'false',
                $expectation,
            );
        }

        // The docblock openers are spelled in two pieces: the bundle holds no
        // file with one, the stripped driver included.
        $docblock = '    /'.str_repeat('*', 2);
        // A provider without a row would not be a generator, and PHPUnit
        // would get nothing of an iterable from it: when no subject is
        // asserted, the refusals stand as comments before the compile test,
        // which is then the test alone.
        $dataDriven = $assertions > 1 ? [
            $docblock,
            '     * @return iterable<string, array{subject: string, matches: bool, expectation: array<int|string, mixed>}>',
            '     */',
            '    public static function providePatternSubjects(): iterable',
            '    {',
            ...$rows,
            '    }',
            '',
            $docblock,
            '     * @param array<int|string, mixed> $expectation',
            '     */',
            "    #[DataProvider('providePatternSubjects')]",
            '    public function test_the_pattern_matches_as_the_engine_answered(string $subject, bool $matches, array $expectation): void',
            '    {',
            '        if ($matches) {',
            '            self::assertPatternMatches(self::PATTERN, $subject, $expectation);',
            '',
            '            return;',
            '        }',
            '        self::assertPatternDoesNotMatch(self::PATTERN, $subject);',
            '    }',
            '',
        ] : array_map(static fn (string $row): string => substr($row, 4), $rows);
        $method = implode("\n", [
            '    private const PATTERN = '.var_export($regex, true).';',
            '',
            ...$dataDriven,
            '    public function test_the_pattern_compiles(): void',
            '    {',
            '        self::assertPatternCompiles(self::PATTERN);',
            ...($linear ? ['        self::assertPatternIsLinear(self::PATTERN);'] : []),
            '    }',
        ]);

        // The engine whose answers the file asserts: the one the request
        // names when another analysed, else this one.
        $engine = phpregex_playground_target($input);
        $class = implode("\n", [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            '/*',
            \sprintf(' * Written by the PHPRegex playground on %s from the answers of PHP %s and PCRE2 %s.', $date['date'], $engine['php'], $engine['pcre']),
            ' * Needs php-regex/regex-phpunit and PHPUnit 10 or newer (on 9.6, spell the provider as @dataProvider).',
            ' */',
            '',
            'use PHPRegex\PHPUnit\RegexAssertions;',
            'use PHPUnit\Framework\Attributes\DataProvider;',
            'use PHPUnit\Framework\TestCase;',
            '',
            'final class PatternTest extends TestCase',
            '{',
            '    use RegexAssertions;',
            '',
            $method,
            '}',
            '',
        ]);

        $answer['export'] = ['method' => $method, 'class' => $class, 'assertions' => $assertions, 'linear' => $linear, 'refused' => $refused];

        return phpregex_playground_timed($answer, 'exportMs', $started);
    }

    /**
     * The expectation regex-phpunit takes, spelled as PHP: by name when the
     * group has one, by number otherwise; a group that did not participate as
     * false; group 0 left out, the assertion being the match. A name used
     * twice is asserted by its numbers.
     *
     * @param array<string, array{string, int}|null> $groups
     * @param array<string, string>                  $names      the group names of the pattern, by number
     * @param list<string>                           $duplicates
     */
    function phpregex_playground_expectation(array $groups, array $names, array $duplicates): string
    {
        // The engine writes a group under its name and its number; a JSON
        // round-trip may put the number first. The expectation goes by
        // number, and names the group when the pattern names it once.
        $numbered = [];
        $present = [];
        foreach ($groups as $key => $capture) {
            if (\is_numeric($key)) {
                $numbered[(int) $key] = $capture;
            } else {
                $present[(string) $key] = true;
            }
        }
        ksort($numbered);

        $parts = [];
        foreach ($numbered as $number => $capture) {
            if (0 === $number) {
                continue;
            }
            $name = $names[(string) $number] ?? null;
            if (\is_string($name) && isset($present[$name]) && !\in_array($name, $duplicates, true)) {
                $parts[] = var_export($name, true).' => '.phpregex_playground_capture($capture);

                continue;
            }
            $parts[] = $number.' => '.phpregex_playground_capture($capture);
        }

        return '['.implode(', ', $parts).']';
    }

    /**
     * A capture as PHP: the text by var_export(); a capture that is not text
     * (part of a character, taken without u) by its bytes, in hex beside the
     * text when it went through JSON, spelled as "\xNN" escapes so the
     * exported file is ASCII and asserts what preg_match() writes.
     *
     * @param array{string, int, 2?: string}|null $capture
     */
    function phpregex_playground_capture($capture): string
    {
        if (!\is_array($capture)) {
            return 'false';
        }
        $text = (string) $capture[0];
        if (isset($capture[2]) && \is_string($capture[2]) && 1 === preg_match('/^(?:[0-9a-f]{2})+$/', $capture[2])) {
            $text = (string) hex2bin($capture[2]);
        }
        $spelled = 1 === preg_match('//u', $text) ? var_export($text, true) : phpregex_playground_bytes($text);

        return '['.$spelled.', '.(int) $capture[1].']';
    }

    /**
     * A string of bytes as a double-quoted PHP literal, every byte outside
     * printable ASCII as a "\xNN" escape.
     */
    function phpregex_playground_bytes(string $bytes): string
    {
        return '"'.preg_replace_callback('/[^\x20-\x7E]|["$\\\\]/', static fn (array $match): string => \sprintf('\\x%02X', \ord($match[0])), $bytes).'"';
    }

    /**
     * The first fault of a pattern that does not parse, else null.
     *
     * @return array<string, mixed>|null
     */
    function phpregex_playground_parse_fault(Regex $library, string $regex): ?array
    {
        $parsed = $library->parseTolerant($regex);
        foreach ($parsed->errors as $error) {
            return phpregex_playground_error($error, 'parse');
        }

        return null;
    }

    /**
     * The fault that keeps a pattern from being read whole, in the shape of
     * the analysis's errors: the first fault of its tolerant parse, else
     * what validate() refuses of it; null for a pattern the library accepts.
     * A pattern past the cap is the library's own refusal, the one the other
     * tools answer.
     *
     * @return array<string, mixed>|null
     */
    function phpregex_playground_pattern_fault(Regex $library, string $regex): ?array
    {
        $fault = phpregex_playground_parse_fault($library, $regex);
        if (null !== $fault) {
            return $fault;
        }

        $validation = $library->validate($regex);
        if ($validation->isValid) {
            return null;
        }

        return [
            'source' => 'validate',
            'class' => null,
            'message' => (string) $validation->error,
            'position' => $validation->offset,
            'code' => null !== $validation->errorCode ? $validation->errorCode->value : null,
            'hint' => $validation->hint,
        ];
    }

    /**
     * The answer with its timing written: hrtime() is an int on a server, a
     * float in the browser engine.
     *
     * @param array<string, mixed> $answer
     *
     * @return array<string, mixed>
     */
    function phpregex_playground_timed(array $answer, string $key, int|float $started): array
    {
        $answer['timing'][$key] = round((hrtime(true) - $started) / 1e6, 2);

        return $answer;
    }
}
