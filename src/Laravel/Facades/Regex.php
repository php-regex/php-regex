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

namespace PHPRegex\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Optimizer\OptimizationResult;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\Analysis\CaptureShape;
use PHPRegex\Parser\Analysis\LiteralExtractionResult;
use PHPRegex\Parser\Analysis\PatternInfo;
use PHPRegex\Parser\Cache\CacheInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\ParserOptions;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\FormatResult;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Token\Token;
use PHPRegex\Parser\TolerantParseResult;
use PHPRegex\Parser\Validation\PatternCompatibility;
use PHPRegex\Parser\Validation\ValidationResult;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Toolkit\AnalysisReport;
use PHPRegex\Toolkit\ExplainFormat;
use PHPRegex\Toolkit\HighlightFormat;
use PHPRegex\Toolkit\HighlightTheme;
use PHPRegex\Toolkit\Regex as ToolkitRegex;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\TranspileOptions;
use PHPRegex\Transpiler\TranspileResult;

/**
 * Laravel Facade for the PHPRegex library.
 *
 * @phpstan-import-type RegexOptionsArray from ToolkitRegex
 *
 * @method static ToolkitRegex                  create(RegexOptionsArray $options = [])
 * @method static ToolkitRegex                  fromOptions(ParserOptions $options)
 * @method static RegexNode                     parse(string $regex)
 * @method static RegexParser                   parser()
 * @method static TolerantParseResult           parseTolerant(string $regex)
 * @method static ValidationResult              validate(string $regex)
 * @method static RegexNode                     parsePattern(string $pattern, string $flags = '', string $delimiter = '/')
 * @method static AnalysisReport                analyze(string $regex, ?RedosOptions $options = null)
 * @method static list<RuleViolation>           lint(string $regex)
 * @method static RedosAnalysis                 redos(string $regex, ?RedosOptions $options = null)
 * @method static OptimizationResult            optimize(string $regex, ?OptimizerOptions $options = null)
 * @method static FormatResult                  format(string $regex, int $width = 80)
 * @method static FormatResult                  compact(string $regex)
 * @method static TranspileResult               transpile(string $regex, Dialect|string $dialect, ?TranspileOptions $options = null)
 * @method static string                        explain(string $regex, string|ExplainFormat $format = ExplainFormat::Text)
 * @method static string                        highlight(string $regex, string|HighlightFormat $format = HighlightFormat::Console, string|HighlightTheme $theme = HighlightTheme::Auto)
 * @method static string                        highlightStylesheet()
 * @method static LiteralExtractionResult       literals(string $regex)
 * @method static CaptureShape                  captureShape(string $regex)
 * @method static PatternInfo                   info(string $regex)
 * @method static PatternCompatibility          compatibility(string $regex)
 * @method static string                        generate(string $regex, int $minLength = 0, ?int $maxLength = null)
 * @method static list<string>                  generateDistinct(string $regex, int $count, int $minLength = 0, ?int $maxLength = null)
 * @method static string                        generateNearMiss(string $regex, int $minLength = 0, ?int $maxLength = null)
 * @method static list<string>                  generateNearMisses(string $regex, int $count, int $minLength = 0, ?int $maxLength = null)
 * @method static list<Token>                   tokenize(string $regex)
 * @method static list<string>                  patternsIn(string $source)
 * @method static PcreTarget                    target()
 * @method static ToolkitRegex                  withTarget(PcreTarget $target)
 * @method static CacheInterface                cache()
 * @method static array{hits: int, misses: int} cacheStats()
 * @method static void                          clearCaches()
 *
 * @see \PHPRegex\Toolkit\Regex
 */
final class Regex extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return \PHPRegex\Toolkit\Regex::class;
    }
}
