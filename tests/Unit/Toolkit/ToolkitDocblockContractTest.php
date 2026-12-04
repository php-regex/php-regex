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

namespace PHPRegex\Tests\Unit\Toolkit;

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Parser\Analysis\LiteralSet;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\Transpiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The docblock contracts the Toolkit and its delegates owe their callers:
 * honest @throws lists on optimize()/transpile() — a consumer running
 * pepakriz/phpstan-exception-rules gets an incomplete-catch report on a list
 * that misses what the method really raises — and the LiteralSet type on the
 * literal-extraction helpers, whose @param still says mixed.
 */
final class ToolkitDocblockContractTest extends TestCase
{
    #[Test]
    public function test_optimizer_optimize_declares_no_invalid_option_throws_tag(): void
    {
        $tags = self::throwsTags(Optimizer::class, 'optimize');

        $this->assertNotContains(
            InvalidRegexOptionException::class,
            $tags,
            'Optimizer::optimize() takes its options as a value, already checked: an option key it does not know,'
            .' or a value of the wrong type, raises InvalidRegexOptionException in OptimizerOptions::fromArray() instead.',
        );
    }

    #[Test]
    public function test_optimizer_optimize_declares_the_parse_exception_family(): void
    {
        $tags = self::throwsTags(Optimizer::class, 'optimize');
        $family = self::parseFamilyTags($tags);

        $this->assertNotSame(
            [],
            $family,
            sprintf(
                'Optimizer::optimize() runs RegexParser::parse() on its input, so a pattern that does not parse'
                .' escapes as the parse-phase family (ParserException or a subclass: SyntaxErrorException,'
                .' NestingLimitException, ResourceLimitException). The docblock must @throws it — the exact class'
                .' list is the builder\'s to settle. Tagged today: %s.',
                [] === $tags ? '(nothing)' : implode(', ', $tags),
            ),
        );
    }

    #[Test]
    public function test_transpiler_transpile_declares_the_transpile_exception_throws_tag(): void
    {
        $tags = self::throwsTags(Transpiler::class, 'transpile');

        $this->assertContains(
            TranspileException::class,
            $tags,
            'Transpiler::transpile() must @throws TranspileException: a target dialect refuses a construct it'
            .' cannot express safely through it.',
        );
    }

    #[Test]
    public function test_transpiler_transpile_declares_the_parse_exception_family(): void
    {
        $tags = self::throwsTags(Transpiler::class, 'transpile');
        $family = self::parseFamilyTags($tags);

        $this->assertNotSame(
            [],
            $family,
            sprintf(
                'Transpiler::transpile() runs RegexParser::parse() before any target sees the pattern, so the'
                .' parse-phase family (ParserException or a subclass) escapes it too and belongs in its @throws'
                .' list. Tagged today: %s.',
                [] === $tags ? '(nothing)' : implode(', ', $tags),
            ),
        );
    }

    /**
     * The methods that state what a pattern matches refuse one the engine
     * refuses, which parses: PCRE2 refuses an unbounded lookbehind, so
     * preg_match() gives false, and each method throws the
     * SemanticErrorException its docblock names.
     *
     * @param \Closure(Regex, string): mixed $call
     */
    #[Test]
    #[DataProvider('provideEngineRefusingFacadeMethods')]
    public function test_a_facade_method_declares_the_semantic_error_it_throws(string $method, \Closure $call): void
    {
        $regex = '/(?<=a+)b/';
        $this->assertFalse(EngineProbe::compiles($regex), 'Oracle: PCRE refuses '.$regex);
        $this->assertContains(SemanticErrorException::class, self::throwsTags(Regex::class, $method), 'Regex::'.$method.'() must @throws SemanticErrorException.');

        try {
            $call(Regex::create(), $regex);
            $this->fail('Regex::'.$method.'() read '.$regex);
        } catch (SemanticErrorException $refusal) {
            $this->assertSame(ErrorCode::LookbehindUnbounded, $refusal->errorCode);
        }
    }

    /**
     * @return iterable<string, array{method: string, call: \Closure(Regex, string): mixed}>
     */
    public static function provideEngineRefusingFacadeMethods(): iterable
    {
        yield 'optimize' => ['method' => 'optimize', 'call' => static fn (Regex $facade, string $regex): mixed => $facade->optimize($regex)];
        yield 'literals' => ['method' => 'literals', 'call' => static fn (Regex $facade, string $regex): mixed => $facade->literals($regex)];
        yield 'captureShape' => ['method' => 'captureShape', 'call' => static fn (Regex $facade, string $regex): mixed => $facade->captureShape($regex)];
    }

    /**
     * explain() parses the pattern: one that does not parse throws the
     * ParserException its docblock names.
     */
    #[Test]
    public function test_explain_declares_the_parser_exception_it_throws(): void
    {
        $this->assertFalse(EngineProbe::compiles('/a(/'), 'Oracle: PCRE refuses /a(/');
        $this->assertContains(ParserException::class, self::throwsTags(Regex::class, 'explain'));

        $this->expectException(ParserException::class);
        Regex::create()->explain('/a(/');
    }

    #[Test]
    #[DataProvider('provideLiteralSetHelpers')]
    public function test_literal_extraction_helper_declares_the_literal_set_type(string $helper): void
    {
        $docComment = (string) (new \ReflectionMethod(Regex::class, $helper))->getDocComment();

        if (!preg_match('/@param\s+((?:[^{}\s]|\{[^}]*\})+)\s+\$literalSet\b/', $docComment, $match)) {
            $this->fail(sprintf(
                'Regex::%s() does not document its $literalSet parameter at all; it receives what LiteralExtractor'
                .' produced, which is always a LiteralSet.',
                $helper,
            ));
        }

        [$useMap, $namespace] = self::fileImports(Regex::class);

        $this->assertSame(
            LiteralSet::class,
            self::normalizeType($match[1], $useMap, $namespace),
            sprintf(
                'The @param for $literalSet in Regex::%s() must say LiteralSet, not %s: the only producer is'
                .' literals(), which passes the LiteralExtractionResult of $ast->accept(new LiteralExtractor()) —'
                .' visitRegex() is declared to return a LiteralSet, never null, so no null arm is real.',
                $helper,
                $match[1],
            ),
        );
    }

    public static function provideLiteralSetHelpers(): iterable
    {
        // The search patterns are built from the literals, not the set.
        yield 'extractUniqueLiterals' => ['extractUniqueLiterals'];
        yield 'determineConfidenceLevel' => ['determineConfidenceLevel'];
    }

    /**
     * The docblock alone lets a wrong value through at runtime: the
     * parameter is typed natively, so PHP itself refuses anything that is
     * not the LiteralSet literals() hands over.
     */
    #[Test]
    #[DataProvider('provideLiteralSetHelpers')]
    public function test_literal_extraction_helper_types_the_literal_set_natively(string $helper): void
    {
        $parameter = (new \ReflectionMethod(Regex::class, $helper))->getParameters()[0];
        $type = $parameter->getType();

        $this->assertInstanceOf(\ReflectionType::class, $type, \sprintf('Regex::%s() must declare its $literalSet parameter natively typed.', $helper));
        $this->assertInstanceOf(\ReflectionNamedType::class, $type);
        $this->assertFalse($type->allowsNull(), \sprintf('Regex::%s() must not accept null: literals() never passes one.', $helper));
        $this->assertSame(LiteralSet::class, $type->getName(), \sprintf('Regex::%s() must type $literalSet as LiteralSet natively, not only in the docblock.', $helper));
    }

    /**
     * The fully spelled classes the @throws tags of a method name.
     *
     * @param class-string $className
     *
     * @return list<string>
     */
    private static function throwsTags(string $className, string $method): array
    {
        $docComment = (string) (new \ReflectionMethod($className, $method))->getDocComment();
        [$useMap, $namespace] = self::fileImports($className);

        $tags = [];
        if (preg_match_all('/@throws\s+(\S+)/', $docComment, $matches, \PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $tags[] = self::resolveTypeName($match[1], $useMap, $namespace);
            }
        }

        return $tags;
    }

    /**
     * @param list<string> $tags
     *
     * @return list<string>
     */
    private static function parseFamilyTags(array $tags): array
    {
        return array_values(array_filter(
            $tags,
            static fn (string $tag): bool => class_exists($tag) && is_a($tag, ParserException::class, true),
        ));
    }

    /**
     * @param array<string, string> $useMap
     */
    private static function normalizeType(string $type, array $useMap, string $namespace): string
    {
        $members = [];
        if (str_starts_with($type, '?')) {
            $members[] = 'null';
            $type = substr($type, 1);
        }

        foreach (explode('|', $type) as $member) {
            $member = trim($member);
            if ('' !== $member) {
                $members[] = self::resolveTypeName($member, $useMap, $namespace);
            }
        }

        $members = array_values(array_unique($members));
        sort($members);

        return implode('|', $members);
    }

    /**
     * @param array<string, string> $useMap
     */
    private static function resolveTypeName(string $name, array $useMap, string $namespace): string
    {
        if (str_starts_with($name, '\\')) {
            return substr($name, 1);
        }

        if (str_contains($name, '\\')) {
            return $name;
        }

        return $useMap[$name] ?? ('' === $namespace ? $name : $namespace.'\\'.$name);
    }

    /**
     * @param class-string $className
     *
     * @return array{0: array<string, string>, 1: string}
     */
    private static function fileImports(string $className): array
    {
        $reflection = new \ReflectionClass($className);
        $source = (string) file_get_contents((string) $reflection->getFileName());

        $namespace = '';
        if (preg_match('/^namespace\s+([^;]+);/m', $source, $match)) {
            $namespace = $match[1];
        }

        $useMap = [];
        if (preg_match_all('/^use\s+([^;]+);/m', $source, $statements, \PREG_SET_ORDER)) {
            foreach ($statements as $statement) {
                foreach (explode(',', $statement[1]) as $import) {
                    $import = trim($import);
                    if ('' === $import || preg_match('/^(function|const)\s+/', $import)) {
                        continue;
                    }
                    if (preg_match('/^([\w\\\\]+)(?:\s+as\s+(\w+))?$/', $import, $parts)) {
                        $pos = strrpos($parts[1], '\\');
                        $short = false === $pos ? $parts[1] : substr($parts[1], $pos + 1);
                        $useMap[$parts[2] ?? $short] = ltrim($parts[1], '\\');
                    }
                }
            }
        }

        return [$useMap, $namespace];
    }
}
