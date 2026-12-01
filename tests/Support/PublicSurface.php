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

namespace PHPRegex\Tests\Support;

/**
 * The classes the backward compatibility promise covers, package by package.
 * docs/reference/backward-compatibility.md lists the same classes, row by row.
 */
final class PublicSurface
{
    /**
     * Relative to src/<Package>/, without ".php".
     */
    public const CLASSES = [
        'Automata' => [
            'LanguageSolver', 'Options/SolverOptions', 'Options/MatchMode',
            'Determinization/DeterminizationAlgorithm', 'Minimization/MinimizationAlgorithm',
            'Solver/EquivalenceResult', 'Solver/IntersectionResult', 'Solver/SubsetResult', 'Solver/MatchEquivalenceResult',
            'Model/Dfa', 'Model/DfaState', 'Solver/DfaCacheInterface', 'Solver/InMemoryDfaCache',
            'Exception/ComplexityException',
            'Exception/IncompatibleArgumentException',
            'TrivialMatchClassifier', 'TrivialMatch', 'TrivialMatchKind', 'Language',
            'Ordered/FirstMatchPartition', 'Ordered/FirstMatchCandidate', 'Ordered/FirstMatchCell',
        ],
        'Cli' => [],
        'Explain' => [
            'TextExplainer', 'HtmlExplainer', 'AsciiTreeRenderer', 'MermaidRenderer', 'RailroadSvgRenderer',
            'Highlighter/ConsoleHighlighter', 'Highlighter/HtmlHighlighter',
        ],
        'Generator' => ['SampleGenerator', 'TestCaseGenerator', 'Exception/SampleGenerationException'],
        'Infection' => ['Mutator/RegexQuantifier', 'Mutator/RegexAnchor', 'Mutator/RegexCharClass', 'Mutator/RegexAlternation', 'Mutator/RegexFlag', 'Mutator/RegexEscape'],
        'LanguageServer' => [],
        'Mcp' => [
            'Application', 'ToolCatalog', 'ToolDefinition', 'ToolInterface', 'ToolResult',
            'Exception/ExceptionInterface', 'Exception/UnknownToolException', 'Exception/TargetException',
        ],
        'Laravel' => ['PHPRegexServiceProvider', 'Facades/Regex', 'Rules/ValidRegex'],
        'Linter' => ['PatternLinter', 'LintSeverity', 'Rule/RuleViolation', 'Exception/UnknownLintRuleException', 'Exception/UnsupportedTargetException', 'Extraction/ExtractorInterface', 'Extraction/SourcePatterns', 'PatternOccurrence'],
        'Optimizer' => ['Optimizer', 'OptimizerOptions', 'OptimizationResult', 'RewriteKind', 'Modernizer', 'RedosRepairer', 'RedosRepair'],
        'Parser' => [
            'RegexParser', 'Attribute/RegexPattern', 'ParserOptions', 'PcreTarget', 'PcreFeature', 'ErrorCode', 'DelimitedPattern',
            'TolerantParseResult', 'NodeVisitorInterface', 'AbstractNodeVisitor', 'AbstractTraversingVisitor',
            'NodeFinder',
            'Token/Token', 'Token/TokenType',
            'Validation/ValidationResult', 'Validation/ValidationErrorCategory',
            'Printer/PatternPrinter', 'Printer/NodeDumper', 'Printer/JsonDumper', 'Printer/PatternFormatter', 'Printer/FormatResult', 'Printer/FormatRefusal',
            'Analysis/ComplexityScorer', 'Analysis/GroupNumbering', 'Analysis/GroupNumberingCollector',
            'Analysis/LengthRangeCalculator', 'Analysis/LiteralExtractor', 'Analysis/LiteralExtractionResult',
            'Analysis/LiteralConfidence', 'Analysis/LiteralSet', 'Analysis/MetricsCollector',
            'Analysis/CaptureShapeAnalyzer', 'Analysis/CaptureShape', 'Analysis/CaptureGroupShape', 'Analysis/Participation',
            'Analysis/RequiredLiteralAnalyzer', 'Analysis/InertCommitments',
            'Analysis/PatternInfoAnalyzer', 'Analysis/PatternInfo', 'NewlineConvention', 'BsrConvention',
            'Validation/CompatibilityChecker', 'Validation/PatternCompatibility', 'Validation/TargetVerdict', 'Validation/RangeDiff', 'Validation/RangeVerdict',
            'Cache/CacheInterface', 'Cache/ClearableCacheInterface', 'Cache/ArrayCache', 'Cache/NullCache',
            'Cache/FilesystemCache', 'Cache/PsrCacheAdapter', 'Cache/PsrSimpleCacheAdapter',
            'Engine/PcreEngine', 'Engine/PcreError', 'Engine/PcreLimits', 'Engine/PcreMatch',
            'Exception/ExceptionInterface', 'Exception/RegexException', 'Exception/LexerException',
            'Exception/ParserException', 'Exception/SyntaxErrorException', 'Exception/SemanticErrorException',
            'Exception/LimitException', 'Exception/RecursionLimitException', 'Exception/ResourceLimitException',
            'Exception/InvalidRegexOptionException', 'Exception/CacheException', 'Exception/InternalFailureException', 'Exception/FormattingException', 'Exception/JsonEncodingException', 'Exception/VisualContextInterface',
            'Node/*',
        ],
        'PHPStan' => ['RegexPatternRule', 'RegexPatternArgumentRule'],
        'PHPUnit' => ['RegexAssertions', 'Constraint/MatchesPattern', 'Constraint/DoesNotMatchPattern', 'Constraint/CompilesPattern', 'Constraint/IsLinearPattern'],
        'Psalm' => ['Plugin'],
        'Rector' => ['PregMatchToStringComparisonRector', 'PregReplaceToStrReplaceRector', 'PregSplitToExplodeRector', 'EscapeLiteralBraceRector', 'AlphabeticAssertionToClassicRector', 'EscapeNulByteRector', 'PossessiveRepeatOnceRector', 'Set/RegexSetList'],
        'Redos' => [
            'RedosAnalyzer', 'RedosAnalysis', 'RedosSeverity', 'RedosMode', 'RedosConfidence',
            'Finding', 'Hotspot', 'Confirmation', 'ConfirmationSample', 'ConfirmationOptions',
            'ConfirmationRunner', 'ConfirmationRunnerInterface',
            'RedosComplexity', 'RedosProof', 'RedosWitness', 'WitnessCall', 'RedosOptions', 'RedosSearchCost', 'SearchCostCause',
            'IgnoreList',
        ],
        'Symfony' => ['PHPRegexSymfonyBundle', 'Validator/Constraints/ValidRegex', 'Validator/Constraints/ValidRegexValidator'],
        'Toolkit' => ['Regex', 'AnalysisReport', 'ExplainFormat', 'HighlightFormat'],
        'Transpiler' => ['Transpiler', 'Dialect', 'TranspileOptions', 'TranspileResult', 'Exception/TranspileException', 'VModeCompatibility', 'VModeFinding'],
    ];

    /**
     * The result objects: final value objects a public method returns and no
     * extension point asks users to build, so their constructors say
     * "@internal". Relative to src/<Package>/, without ".php".
     * docs/reference/backward-compatibility.md lists the same classes.
     */
    public const RESULTS = [
        'Automata' => [
            'Solver/EquivalenceResult', 'Solver/IntersectionResult', 'Solver/SubsetResult', 'Solver/MatchEquivalenceResult',
            'Language', 'TrivialMatch', 'Ordered/FirstMatchCell',
        ],
        'Optimizer' => ['OptimizationResult', 'RedosRepair'],
        'Parser' => [
            'TolerantParseResult', 'Validation/ValidationResult', 'Analysis/GroupNumbering',
            'Analysis/LiteralExtractionResult', 'Analysis/CaptureShape', 'Analysis/CaptureGroupShape',
            'Engine/PcreMatch', 'Engine/PcreError',
            'Analysis/PatternInfo', 'Validation/PatternCompatibility', 'Validation/TargetVerdict', 'Validation/RangeVerdict',
            'Printer/FormatResult',
        ],
        'Redos' => ['RedosAnalysis', 'Finding', 'Hotspot', 'RedosWitness', 'RedosSearchCost', 'Confirmation', 'ConfirmationSample'],
        'Linter' => ['Rule/RuleViolation'],
        'Toolkit' => ['AnalysisReport'],
        'Transpiler' => ['TranspileResult', 'VModeFinding'],
    ];
}
