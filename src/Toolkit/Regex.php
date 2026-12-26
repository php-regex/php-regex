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

namespace PHPRegex\Toolkit;

use PHPRegex\Explain\Highlighter\Highlighter;
use PHPRegex\Explain\HtmlExplainer;
use PHPRegex\Explain\TextExplainer;
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\Exception\UnsupportedTargetException;
use PHPRegex\Linter\Extraction\SourcePatterns;
use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Optimizer\OptimizationResult;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\Analysis\CaptureShape;
use PHPRegex\Parser\Analysis\CaptureShapeAnalyzer;
use PHPRegex\Parser\Analysis\LiteralConfidence;
use PHPRegex\Parser\Analysis\LiteralExtractionResult;
use PHPRegex\Parser\Analysis\LiteralExtractor;
use PHPRegex\Parser\Analysis\LiteralSet;
use PHPRegex\Parser\Analysis\PatternInfo;
use PHPRegex\Parser\Analysis\PatternInfoAnalyzer;
use PHPRegex\Parser\Cache\CacheInterface;
use PHPRegex\Parser\DelimitedPattern;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Exception\FormattingException;
use PHPRegex\Parser\Exception\InternalFailureException;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\ParserOptions;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\FormatResult;
use PHPRegex\Parser\Printer\PatternFormatter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Token\Token;
use PHPRegex\Parser\TolerantParseResult;
use PHPRegex\Parser\Validation\CompatibilityChecker;
use PHPRegex\Parser\Validation\PatternCompatibility;
use PHPRegex\Parser\Validation\ValidationResult;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\TranspileOptions;
use PHPRegex\Transpiler\Transpiler;
use PHPRegex\Transpiler\TranspileResult;

/**
 * Entry point for the PHPRegex library.
 *
 * Provides methods for parsing, validating, optimizing, and analyzing
 * regular expressions. Supports caching and runtime PCRE validation.
 *
 * The options of create() are the parser's, ParserOptions' OptionsArray,
 * and the patterns the ReDoS analysis skips, which the facade hands to the
 * analyzer it builds.
 *
 * @phpstan-type RegexOptionsArray array{
 *     max_pattern_length?: int,
 *     max_lookbehind_length?: int,
 *     cache?: CacheInterface|string|null,
 *     runtime_pcre_validation?: bool,
 *     max_nesting_depth?: int,
 *     php_version?: int|string|null,
 *     pcre_version?: string|null,
 *     locale?: string|null,
 *     redos_ignored_patterns?: array<string>,
 * }
 */
final class Regex
{
    public const VERSION = '2.0.0-RC1';
    public const VERSION_ID = 20000;

    /**
     * Cache version for AST serialization; see RegexParser::CACHE_VERSION.
     */
    public const CACHE_VERSION = RegexParser::CACHE_VERSION;

    /**
     * Default maximum allowed regex pattern length.
     */
    public const DEFAULT_MAX_PATTERN_LENGTH = ParserOptions::DEFAULT_MAX_PATTERN_LENGTH;

    /**
     * Default maximum length of a variable-length lookbehind.
     */
    public const DEFAULT_MAX_LOOKBEHIND_LENGTH = ParserOptions::DEFAULT_MAX_LOOKBEHIND_LENGTH;

    /**
     * How deep the parser may nest groups before it stops.
     */
    public const DEFAULT_MAX_NESTING_DEPTH = ParserOptions::DEFAULT_MAX_NESTING_DEPTH;

    /**
     * The services this facade answers through, each built on its first call
     * and kept: the facade lives as long as the application that holds it.
     */
    private ?RedosAnalyzer $redosAnalyzer = null;

    private ?Optimizer $optimizer = null;

    private ?Transpiler $transpiler = null;

    private ?CompatibilityChecker $compatibilityChecker = null;

    private ?SampleGenerator $sampleGenerator = null;

    /**
     * @param RegexParser   $parser               Reads and judges every pattern
     * @param array<string> $redosIgnoredPatterns Patterns to ignore in ReDoS analysis
     *
     * @throws UnsupportedTargetException when the PHP judged ships PCRE1
     */
    private function __construct(private readonly RegexParser $parser, private readonly array $redosIgnoredPatterns)
    {
        // PHP 7.2 and earlier ship PCRE1, another engine than the oldest
        // PCRE2: refused as regex lint, PHPStan and the MCP server refuse it.
        ProjectTarget::onPcre2($parser->target()->phpVersionId, '"php_version" names');
    }

    /**
     * Create a new Regex instance with optional configuration.
     *
     * Every call returns a fresh instance; nothing is memoized.
     *
     * @param RegexOptionsArray $options The parser's options, and "redos_ignored_patterns": the patterns redos() and
     *                                   analyze() skip, as RedosAnalyzer's $ignoredPatterns argument takes them
     *
     * @throws InvalidRegexOptionException when an option is unknown, or holds a value of the wrong type or range
     * @throws UnsupportedTargetException  when "php_version" names PHP 7.2 or earlier, which ship PCRE1
     *
     * @return self New Regex instance
     */
    public static function create(array $options = []): self
    {
        $ignoredPatterns = self::ignoredPatterns($options);
        unset($options['redos_ignored_patterns']);

        return new self(RegexParser::fromOptions(ParserOptions::fromArray($options)), $ignoredPatterns);
    }

    /**
     * A facade configured by options already read, as from a configuration
     * file through ParserOptions::fromArray(); its ReDoS analysis skips no
     * pattern.
     *
     * @throws UnsupportedTargetException when the options name PHP 7.2 or earlier, which ship PCRE1
     */
    public static function fromOptions(ParserOptions $options): self
    {
        return new self(RegexParser::fromOptions($options), []);
    }

    /**
     * Parse a regular expression into an Abstract Syntax Tree (AST); see
     * parseTolerant() for a result that holds the errors instead.
     *
     * @param string $regex The regular expression to parse
     */
    public function parse(string $regex): RegexNode
    {
        return $this->parser->parse($regex);
    }

    /**
     * A facade judging for another target with every other option of this
     * one: this one for its own target (see RegexParser::withTarget()).
     *
     * @throws UnsupportedTargetException when the target is PHP 7.2 or earlier, which ship PCRE1
     */
    public function withTarget(PcreTarget $target): self
    {
        $parser = $this->parser->withTarget($target);

        return $parser === $this->parser ? $this : new self($parser, $this->redosIgnoredPatterns);
    }

    /**
     * The parser this facade reads and judges patterns with, to hand to
     * whatever else reads patterns under the same options.
     */
    public function parser(): RegexParser
    {
        return $this->parser;
    }

    /**
     * Parse a regular expression, returning a best-effort AST plus the parse
     * errors instead of throwing on invalid input.
     */
    public function parseTolerant(string $regex): TolerantParseResult
    {
        return $this->parser->parseTolerant($regex);
    }

    /**
     * Validate a regular expression and return detailed validation results.
     */
    public function validate(string $regex): ValidationResult
    {
        return $this->parser->validate($regex);
    }

    /**
     * Parse a regular expression pattern with separate flags and delimiter.
     */
    public function parsePattern(string $pattern, string $flags = '', string $delimiter = '/'): RegexNode
    {
        return $this->parser->parsePattern($pattern, $flags, $delimiter);
    }

    /**
     * What the library says of a pattern in one call: whether the target
     * accepts it, what the lint rules report, its ReDoS verdict and the
     * rewrite the optimizer offers. A pattern the target refuses gets its
     * validation and its ReDoS verdict alone.
     *
     * The ReDoS part takes the options redos() takes, and gives what
     * redos() gives with them.
     *
     * @param string            $regex   The regular expression to analyze
     * @param RedosOptions|null $options How the ReDoS analysis reads the pattern; null reads the defaults
     */
    public function analyze(string $regex, ?RedosOptions $options = null): AnalysisReport
    {
        $validation = $this->validate($regex);
        $redos = $this->redos($regex, $options);
        $violations = [];
        $optimization = new OptimizationResult($regex, $regex, []);
        $errors = [];

        if ($validation->isValid) {
            // Only what the pattern itself can cause is reported as an error:
            // a failure of any other kind is a bug in the library, and a
            // report naming the pattern would bury it.
            try {
                $violations = $this->lint($regex);
            } catch (ExceptionInterface $e) {
                $errors[] = self::patternError($e);
            }

            try {
                $optimization = $this->optimize($regex);
            } catch (ExceptionInterface $e) {
                $errors[] = self::patternError($e);
            }
        }

        return new AnalysisReport($validation, $violations, $redos, $optimization, $errors);
    }

    /**
     * Run the lint rules on a pattern, read for this instance's target.
     *
     * The rules alone: no validation, ReDoS analysis, optimization, inline
     * ignores or baseline, so not what the "regex lint" command reports.
     *
     * @param string $regex The regular expression to lint
     *
     * @throws ParserException when the pattern does not parse, as parse() throws
     *
     * @return list<RuleViolation> The violations, in the order the rules report them
     */
    public function lint(string $regex): array
    {
        return (new PatternLinter($this->parser->target()))->analyze($this->parser->parse($regex));
    }

    /**
     * The ReDoS (Regular Expression Denial of Service) verdict of a pattern:
     * how the cost of a match attempt grows with the subject, proven where
     * the model reads the pattern, with the attack that shows it.
     *
     * @param string            $regex   The regular expression to analyze
     * @param RedosOptions|null $options Whether the verdict is replayed on the running engine, from which severity
     *                                   and under which limits, and the budget of the proof; null reads the defaults:
     *                                   the pattern is read, never run
     */
    public function redos(string $regex, ?RedosOptions $options = null): RedosAnalysis
    {
        $this->redosAnalyzer ??= new RedosAnalyzer($this->parser, $this->redosIgnoredPatterns);

        return $this->redosAnalyzer->analyze($regex, $options);
    }

    /**
     * Optimize a regular expression for better performance.
     *
     * @param string                $regex   The regular expression to optimize
     * @param OptimizerOptions|null $options What may be rewritten; null reads the defaults. A config array becomes one
     *                                       through OptimizerOptions::fromArray()
     *
     * @throws ParserException        when the pattern does not parse
     * @throws SemanticErrorException when the engine refuses the pattern
     *
     * @return OptimizationResult Optimization results with changes applied
     */
    public function optimize(string $regex, ?OptimizerOptions $options = null): OptimizationResult
    {
        $this->parse($regex);
        $this->refuseWhatTheEngineRefuses($regex);

        $this->optimizer ??= new Optimizer($this->parser);

        return $this->optimizer->optimize($regex, $options);
    }

    /**
     * Lay a pattern out over lines under x when it does not fit the width,
     * the way a code formatter does; a pattern that fits comes back as written,
     * unless it holds a raw line break, which is respelled as an escape.
     *
     * @throws InvalidRegexOptionException when the width is below 1
     * @throws ParserException             when the pattern does not parse
     * @throws LimitException              when the pattern passes a limit of the library
     * @throws FormattingException         when the result would not read back as the same pattern
     */
    public function format(string $regex, int $width = 80): FormatResult
    {
        $formatter = new PatternFormatter($width, $this->parser->target());

        return $formatter->format($this->parser->parse($regex));
    }

    /**
     * Write a pattern on one line, without x, layout or comments.
     *
     * @throws ParserException     when the pattern does not parse
     * @throws LimitException      when the pattern passes a limit of the library
     * @throws FormattingException when the result would not read back as the same pattern
     */
    public function compact(string $regex): FormatResult
    {
        return (new PatternFormatter(target: $this->parser->target()))->compact($this->parser->parse($regex));
    }

    /**
     * Transpile a PCRE regex literal to another regex dialect.
     *
     * @param Dialect|string $dialect The dialect, or a name Dialect::fromName() takes ("js", "html", "python", "go", "rust"...)
     *
     * @throws InvalidRegexOptionException when $dialect is a name no dialect answers to
     * @throws ParserException             when the pattern does not parse
     * @throws SemanticErrorException      when the engine refuses the pattern
     * @throws TranspileException          when the dialect cannot carry the pattern without changing what matches
     */
    public function transpile(string $regex, Dialect|string $dialect, ?TranspileOptions $options = null): TranspileResult
    {
        // The dialect is read before the pattern, as the transpiler reads it.
        $dialect = \is_string($dialect) ? Dialect::fromName($dialect) : $dialect;

        // A translation states what the pattern matches: a pattern the
        // engine refuses has nothing to translate, as info() says.
        $this->parse($regex);
        $this->refuseWhatTheEngineRefuses($regex);

        $this->transpiler ??= new Transpiler($this->parser);

        return $this->transpiler->transpile($regex, $dialect, $options);
    }

    /**
     * Generate a human-readable explanation of the regular expression.
     *
     * @param string               $regex  The regular expression to explain
     * @param string|ExplainFormat $format ExplainFormat::Text or ExplainFormat::Html, or its value, "text" or "html"
     *
     * @throws InvalidRegexOptionException when the format is a string other than text or html
     * @throws ParserException             when the pattern does not parse
     *
     * @return string Formatted explanation
     */
    public function explain(string $regex, string|ExplainFormat $format = ExplainFormat::Text): string
    {
        if (\is_string($format)) {
            $format = ExplainFormat::tryFrom($format) ?? throw new InvalidRegexOptionException(\sprintf('Invalid format for explain(): %s; expected text or html.', $format));
        }

        $explanationVisitor = match ($format) {
            ExplainFormat::Text => new TextExplainer($this->parser->target()),
            ExplainFormat::Html => new HtmlExplainer($this->parser->target()),
        };

        return $this->parse($regex)->accept($explanationVisitor);
    }

    /**
     * Highlight a regex as it is written, delimiters and modifiers included,
     * for a terminal or as HTML: the output without its markup is the regex,
     * but a control byte or a character that hides, shown as its escape. An
     * invalid regex is shown too, the token where it fails marked.
     *
     * A terminal gets 24-bit colours where COLORTERM says "truecolor" or
     * "24bit", 16 under TERM=dumb, 256 otherwise, and none under NO_COLOR.
     * HTML is the regex in <span class="rx">, each token in a
     * <span class="rx-ROLE"> that highlightStylesheet() colours.
     *
     * @param string                 $regex  The regular expression to highlight
     * @param string|HighlightFormat $format HighlightFormat::Console or HighlightFormat::Html, or its value, "console" or "html"
     * @param string|HighlightTheme  $theme  the terminal's background, or its value, "auto", "dark" or "light"; auto reads COLORFGBG,
     *                                       dark without it. HTML ignores it: the stylesheet decides
     *
     * @throws InvalidRegexOptionException when the format or the theme is a string it does not know
     */
    public function highlight(string $regex, string|HighlightFormat $format = HighlightFormat::Console, string|HighlightTheme $theme = HighlightTheme::Auto): string
    {
        if (\is_string($format)) {
            $format = HighlightFormat::tryFrom($format) ?? throw new InvalidRegexOptionException(\sprintf('Invalid format for highlight(): %s; expected console or html.', $format));
        }
        if (\is_string($theme)) {
            $theme = HighlightTheme::tryFrom($theme) ?? throw new InvalidRegexOptionException(\sprintf('Invalid theme for highlight(): %s; expected auto, dark or light.', $theme));
        }

        $highlighter = new Highlighter($this->parser);

        return match ($format) {
            HighlightFormat::Console => $highlighter->console($regex, match ($theme) {
                HighlightTheme::Auto => null,
                HighlightTheme::Dark => false,
                HighlightTheme::Light => true,
            }),
            HighlightFormat::Html => $highlighter->html($regex),
        };
    }

    /**
     * The stylesheet of the HTML highlight() writes: the colours of each
     * role as custom properties on ".rx", light by default, dark under the
     * system's dark scheme and under data-theme="dark"; hovering a group or
     * a class marks its two ends.
     */
    public static function highlightStylesheet(): string
    {
        return Highlighter::stylesheet();
    }

    /**
     * Extract literal strings from a regular expression pattern.
     *
     * @param string $regex The regular expression to analyze
     *
     * @throws ParserException        when the pattern does not parse
     * @throws SemanticErrorException when the engine refuses the pattern
     *
     * @return LiteralExtractionResult Extracted literals and search patterns
     */
    public function literals(string $regex): LiteralExtractionResult
    {
        $ast = $this->parse($regex);
        $this->refuseWhatTheEngineRefuses($regex);

        $literalSet = $ast->accept(new LiteralExtractor());

        $uniqueLiterals = $this->extractUniqueLiterals($literalSet);
        $searchPatterns = $this->buildSearchPatterns($uniqueLiterals);
        $confidenceLevel = [] === $uniqueLiterals ? LiteralConfidence::Low : $this->determineConfidenceLevel($literalSet);

        return new LiteralExtractionResult($uniqueLiterals, $searchPatterns, $confidenceLevel, $literalSet);
    }

    /**
     * Describe the array preg_match() fills for the pattern: its keys, which are optional, and the strings each can hold.
     *
     * @param string $regex The regular expression to analyze
     *
     * @throws ExceptionInterface     when the pattern does not parse, as parse() throws
     * @throws SemanticErrorException when the engine refuses the pattern
     */
    public function captureShape(string $regex): CaptureShape
    {
        $ast = $this->parse($regex);
        $this->refuseWhatTheEngineRefuses($regex);

        return (new CaptureShapeAnalyzer($this->target()))->analyze($ast);
    }

    /**
     * The facts PCRE2 computes on the compiled pattern: capture count, group names, lengths, anchoring, limits.
     *
     * @param string $regex The regular expression to analyze
     *
     * @throws ExceptionInterface when validate() refuses the pattern at this instance's target: the exception parse()
     *                            throws, or a SemanticErrorException carrying the validation error
     */
    public function info(string $regex): PatternInfo
    {
        return PatternInfoAnalyzer::analyzePattern($this->parser, $regex);
    }

    /**
     * On which PHP versions and PCRE2 releases the pattern is valid, judged at every target the library knows a rule
     * boundary for, whatever target this instance judges for, each under this instance's locale and limits.
     *
     * A pattern is never a reason to throw: one no target accepts, a missing delimiter included, gets a verdict
     * refusing it at every target.
     *
     * @param string $regex The regular expression to judge
     */
    public function compatibility(string $regex): PatternCompatibility
    {
        $this->compatibilityChecker ??= new CompatibilityChecker($this->parser);

        return $this->compatibilityChecker->check($regex);
    }

    /**
     * Generate a sample string that matches the regular expression, and holds the length asked for, counted as the
     * pattern counts it: in characters under "u", in bytes otherwise. The length is the sample's, the subject the
     * engine is given: the match, and the text an assertion reads around it, so "/a(?=b)/" asked for two characters
     * gives "ab". The longest sample drawn holds 1,048,576 bytes.
     *
     * The sample is one PCRE2's interpreter matches: the JIT, which preg_match() runs by default, is never given a
     * drawn subject, and answers otherwise in the cases SampleGenerator::generate() lists.
     *
     * @param string   $regex     The regular expression to generate a sample for
     * @param int      $minLength The fewest characters the sample holds, 1,048,576 at most
     * @param int|null $maxLength The most characters it holds; any number when null
     *
     * @throws ParserException           when the pattern does not parse (a delimiter, flag or syntax fault)
     * @throws LimitException            when the pattern passes a limit of the parser
     * @throws SampleGenerationException when a length is negative, the most is below the fewest or the fewest is
     *                                   past the longest sample drawn (ErrorCode::GenerateInvalidLength); when the
     *                                   running engine does not compile the pattern (ErrorCode::PcreRuntime); when
     *                                   the pattern parses but is invalid, as a call to a group that does not
     *                                   exist, is another pattern to the running engine than to the target, no
     *                                   match of it has the length asked for, or no sample the running engine
     *                                   matches was found
     *
     * @return string Generated sample string
     */
    public function generate(string $regex, int $minLength = 0, ?int $maxLength = null): string
    {
        return $this->sampleGenerator()->generate($regex, $minLength, $maxLength);
    }

    /**
     * Generate as many sample strings as asked for, no two alike, each matching the regular expression and holding
     * the length asked for.
     *
     * @param string   $regex     The regular expression to generate samples for
     * @param int      $count     How many samples; none for a count of 0
     * @param int      $minLength The fewest characters a sample holds, 1,048,576 at most
     * @param int|null $maxLength The most characters it holds; any number when null
     *
     * @throws ParserException           when the pattern does not parse
     * @throws LimitException            when the pattern passes a limit of the parser
     * @throws SampleGenerationException when the count is negative (ErrorCode::GenerateInvalidCount); as generate()
     *                                   throws it; when fewer different samples than asked for were found
     *                                   (ErrorCode::GenerateTooFew)
     *
     * @return list<string> The samples, in the order they were drawn
     */
    public function generateDistinct(string $regex, int $count, int $minLength = 0, ?int $maxLength = null): array
    {
        return $this->sampleGenerator()->generateDistinct($regex, $count, $minLength, $maxLength);
    }

    /**
     * Generate a near miss: a string the regular expression refuses, one edit away from a string it matches (a
     * character removed, added or changed, or two neighbours swapped), which holds the length asked for. It is the
     * negative case of a test: close enough to a match that a rule written too loosely would take it. No other
     * string is given in its place: a pattern with no near miss says so. Both answers are those of PCRE2's
     * interpreter, as for generate().
     *
     * @param string   $regex     The regular expression to generate a near miss for
     * @param int      $minLength The fewest characters the near miss holds, 1,048,576 at most
     * @param int|null $maxLength The most characters it holds; any number when null
     *
     * @throws ParserException           when the pattern does not parse
     * @throws LimitException            when the pattern passes a limit of the parser
     * @throws SampleGenerationException as generate() throws it for wrong lengths and for a pattern with no sample;
     *                                   when no near miss was found, as for a pattern that matches every string, or
     *                                   for a length no string one edit away from a sample holds
     *                                   (ErrorCode::GenerateNoNearMiss)
     *
     * @return string Generated near miss
     */
    public function generateNearMiss(string $regex, int $minLength = 0, ?int $maxLength = null): string
    {
        return $this->sampleGenerator()->generateNearMiss($regex, $minLength, $maxLength);
    }

    /**
     * Generate as many near misses as asked for, no two alike, each a string the regular expression refuses, one
     * edit away from a string it matches, which holds the length asked for.
     *
     * @param string   $regex     The regular expression to generate near misses for
     * @param int      $count     How many near misses; none for a count of 0
     * @param int      $minLength The fewest characters a near miss holds, 1,048,576 at most
     * @param int|null $maxLength The most characters it holds; any number when null
     *
     * @throws ParserException           when the pattern does not parse
     * @throws LimitException            when the pattern passes a limit of the parser
     * @throws SampleGenerationException when the count is negative (ErrorCode::GenerateInvalidCount); as
     *                                   generateNearMiss() throws it; when fewer different near misses than asked
     *                                   for were found (ErrorCode::GenerateTooFew)
     *
     * @return list<string> The near misses, in the order they were drawn
     */
    public function generateNearMisses(string $regex, int $count, int $minLength = 0, ?int $maxLength = null): array
    {
        return $this->sampleGenerator()->generateNearMisses($regex, $count, $minLength, $maxLength);
    }

    /**
     * The tokens of a regex as the parser reads them for this instance's
     * target: the same lexer the parser uses, whitespace and comment
     * markers included. They come in source order and cover the pattern
     * body, each tagged with its byte offsets, the end-of-pattern token
     * last. How many characters one token covers is not promised: a run of
     * literal characters may become one token in a later release.
     *
     * @return list<Token>
     */
    public function tokenize(string $regex): array
    {
        return $this->parser->tokenize($regex);
    }

    /**
     * The regex patterns a PHP source hands to the functions the library reads:
     * delimiters and modifiers included, in the order they are written.
     *
     * The reading is the lint's, with its rules: a variable of the top level
     * of a file is read by the call that follows its assignment at once
     * alone, and a source memory_limit does not afford, or whose brackets
     * nest more than a thousand deep, gives no pattern, never an error.
     *
     * @param string $source PHP code; a snippet may omit its opening tag
     *
     * @return list<string>
     */
    public function patternsIn(string $source): array
    {
        return SourcePatterns::read($source);
    }

    /**
     * The PHP version and the PCRE2 release this instance judges patterns
     * for.
     */
    public function target(): PcreTarget
    {
        return $this->parser->target();
    }

    /**
     * The cache the parser keeps its trees in.
     */
    public function cache(): CacheInterface
    {
        return $this->parser->cache();
    }

    /**
     * @return array{hits: int, misses: int} Cache hits and misses (zeroed if unsupported)
     */
    public function cacheStats(): array
    {
        return $this->parser->cacheStats();
    }

    /**
     * Empty the library's process-wide caches (useful for long-running
     * processes); see RegexParser::clearCaches().
     */
    public function clearCaches(): void
    {
        $this->parser->clearCaches();
    }

    /**
     * The generator of this instance: it judges a pattern with this
     * instance's parser, checks each sample with the running engine, and
     * keeps what it read of the last pattern for the samples that follow.
     */
    private function sampleGenerator(): SampleGenerator
    {
        return $this->sampleGenerator ??= new SampleGenerator($this->parser);
    }

    /**
     * The patterns the ReDoS analysis skips, as the options hold them: from
     * a configuration file, anything.
     *
     * @param RegexOptionsArray $options
     *
     * @throws InvalidRegexOptionException when they are no list of strings
     *
     * @return array<string>
     */
    private static function ignoredPatterns(array $options): array
    {
        $patterns = $options['redos_ignored_patterns'] ?? [];
        if (!\is_array($patterns)) {
            throw new InvalidRegexOptionException('"redos_ignored_patterns" must be a list of strings.', 'redos_ignored_patterns');
        }

        foreach ($patterns as $pattern) {
            if (!\is_string($pattern)) {
                throw new InvalidRegexOptionException('"redos_ignored_patterns" must contain only strings.', 'redos_ignored_patterns');
            }
        }

        return $patterns;
    }

    /**
     * The message of an error the pattern causes. A failure of the library,
     * which says nothing of the pattern, goes on as it is.
     *
     * @throws InternalFailureException
     */
    private static function patternError(ExceptionInterface $error): string
    {
        if ($error instanceof InternalFailureException) {
            throw $error;
        }

        return $error->getMessage();
    }

    /**
     * A pattern the engine refuses has no matches to describe: the methods
     * that state what a pattern matches refuse it, as info() does, with
     * what validate() says.
     *
     * @throws SemanticErrorException when the target refuses the pattern
     */
    private function refuseWhatTheEngineRefuses(string $regex): void
    {
        $validation = $this->parser->validate($regex);
        if ($validation->isValid) {
            return;
        }

        throw new SemanticErrorException((string) $validation->error, $validation->errorCode ?? ErrorCode::InternalUnexpectedState, $validation->offset, DelimitedPattern::fromDelimited($regex, $this->parser->target())->pattern, hint: $validation->hint);
    }

    /**
     * Extract unique literals from a literal set.
     *
     * @param LiteralSet $literalSet The literal set from extraction
     *
     * @return list<string> Unique literals
     */
    private function extractUniqueLiterals(LiteralSet $literalSet): array
    {
        // An empty literal is held by every subject: it says nothing.
        $literals = array_filter(array_merge($literalSet->prefixes, $literalSet->suffixes), static fn (string $literal): bool => '' !== $literal);

        return array_values(array_unique($literals));
    }

    /**
     * The literals as patterns a subject the pattern matches holds one of.
     * Never anchored: the literals describe the match, not where it sits in
     * the subject, and "m", "D", "\z" or "\G" move where it may sit.
     *
     * @param list<string> $literals
     *
     * @return list<string>
     */
    private function buildSearchPatterns(array $literals): array
    {
        return array_map(static fn (string $literal): string => preg_quote($literal, '/'), $literals);
    }

    /**
     * @param LiteralSet $literalSet what LiteralExtractor read from the pattern
     */
    private function determineConfidenceLevel(LiteralSet $literalSet): LiteralConfidence
    {
        if ($literalSet->isVoid()) {
            return LiteralConfidence::Low;
        }

        return $literalSet->complete ? LiteralConfidence::High : LiteralConfidence::Medium;
    }
}
