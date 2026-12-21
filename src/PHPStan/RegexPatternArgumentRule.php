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

namespace PHPRegex\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPRegex\Linter\Exception\UnsupportedTargetException;
use PHPRegex\Linter\Extraction\PatternAttributeScanner;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPStan\Analyser\Scope;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\AttributeReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Type\TypeCombinator;

/**
 * Reports the constant patterns passed to a parameter marked
 * #[PHPRegex\Parser\Attribute\RegexPattern] or PhpStorm's
 * #[JetBrains\PhpStorm\Language('RegExp')], in a call to a function, a
 * static or instance method, or a constructor: the patterns the engine
 * running PHPStan refuses (PHPStan core reads only preg_*() calls), those
 * the targeted PHP and PCRE2 refuse, and, as RegexPatternRule does, lint,
 * ReDoS risks and optimizations on demand. A call RegexPatternRule reads
 * with the modifier its own arguments give the pattern, as Nette's
 * utf8: true appends "u", is left to it.
 *
 * @phpstan-import-type ConfigArray from RegexPatternRule
 *
 * @implements Rule<CallLike>
 */
final class RegexPatternArgumentRule implements Rule
{
    /**
     * A pattern the engine running PHPStan refuses: the identifier PHPStan
     * core gives the same error in a preg_*() call.
     */
    public const IDENTIFIER_INVALID = 'regexp.pattern';

    private readonly PatternChecker $checker;

    /**
     * The calls RegexPatternRule reads, to leave it those whose own
     * arguments modify their pattern.
     */
    private readonly PatternFunctionRegistry $registry;

    /**
     * @internal built by extension.neon; configure through `phpRegex`
     *
     * @param ConfigArray                        $config          the "phpRegex" parameter, as RegexPatternRule reads it
     * @param PhpVersion|null                    $phpVersion      the PHP version PHPStan analyses the project for
     * @param int|array{min: int, max: int}|null $phpVersionRange PHPStan's "phpVersion" parameter
     *
     * @throws InvalidRegexOptionException when "phpVersion", "pcreVersion" or "checks.redos.threshold" cannot be read,
     *                                     or "extraction.interop" names a preset that does not exist
     * @throws UnsupportedTargetException  when the PHP to judge for ships PCRE1, as regex lint refuses it
     */
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        array $config = [],
        ?PhpVersion $phpVersion = null,
        int|array|null $phpVersionRange = null,
    ) {
        $this->checker = new PatternChecker($config, $phpVersion, $phpVersionRange, $reflectionProvider);
        $this->registry = PatternChecker::functionRegistry($config);
    }

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof CallLike || $node->isFirstClassCallable() || $this->readWithModifier($node, $scope)) {
            return [];
        }

        $callee = $this->callee($node, $scope);
        if (null === $callee) {
            return [];
        }

        [$name, $variants] = $callee;
        $source = 'php:'.$name.'()';
        $args = $node->getArgs();

        $errors = [];
        foreach (self::markedParameters($variants) as $position => [$parameterName, $variadic]) {
            foreach (self::arguments($args, $position, $parameterName, $variadic) as $argument) {
                foreach ($scope->getType($argument)->getConstantStrings() as $constantString) {
                    $errors = [...$errors, ...$this->patternErrors($constantString->getValue(), $node->getStartLine(), $scope, $source, PatternChecker::literalOffset($argument))];
                }
            }
        }

        return $errors;
    }

    /**
     * Whether RegexPatternRule reads the call with the modifier its own
     * arguments give the pattern, as Nette's utf8: true appends "u": the
     * pattern read here without it would be judged as no call runs it.
     */
    private function readWithModifier(CallLike $node, Scope $scope): bool
    {
        if (!$node instanceof StaticCall || !$node->class instanceof Name || !$node->name instanceof Identifier) {
            return false;
        }

        return null !== $this->registry->lookupMethod($scope->resolveName($node->class), $node->name->toString())?->utf8Argument;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function patternErrors(string $pattern, int $lineNumber, Scope $scope, string $source, ?int $fileOffset): array
    {
        $refusal = (new PcreEngine())->compile($pattern);
        if (null !== $refusal) {
            return [ErrorFactory::invalid($refusal->message, $lineNumber)];
        }

        return array_values($this->checker->check($pattern, $lineNumber, $scope, $source, false, $fileOffset));
    }

    /**
     * The name of the function or method the call reaches, with its
     * signatures; null when PHPStan cannot tell it, or for one of PHP's own.
     *
     * @return array{string, list<ExtendedParametersAcceptor>}|null
     */
    private function callee(CallLike $node, Scope $scope): ?array
    {
        if ($node instanceof FuncCall) {
            if (!$node->name instanceof Name || !$this->reflectionProvider->hasFunction($node->name, $scope)) {
                return null;
            }

            $function = $this->reflectionProvider->getFunction($node->name, $scope);

            return $function->isBuiltin() ? null : [$function->getName(), $function->getVariants()];
        }

        // PHPStan reads "$a?->b()" as "$a->b()" too: one report, not two.
        if ($node instanceof MethodCall) {
            if (!$node->name instanceof Identifier) {
                return null;
            }

            $method = $scope->getMethodReflection(TypeCombinator::removeNull($scope->getType($node->var)), $node->name->toString());

            return self::method($method);
        }

        if ($node instanceof StaticCall) {
            if (!$node->name instanceof Identifier) {
                return null;
            }

            // "Str::", "self::", "parent::", or "$class::" with the class-string PHPStan knows.
            $class = $node->class instanceof Name
                ? $scope->resolveTypeByName($node->class)
                : $scope->getType($node->class)->getObjectTypeOrClassStringObjectType();

            return self::method($scope->getMethodReflection($class, $node->name->toString()));
        }

        if ($node instanceof New_) {
            if (!$node->class instanceof Name) {
                return null;
            }

            $class = $scope->resolveName($node->class);
            if (!$this->reflectionProvider->hasClass($class)) {
                return null;
            }

            $reflection = $this->reflectionProvider->getClass($class);

            return $reflection->hasConstructor() ? self::method($reflection->getConstructor()) : null;
        }

        return null;
    }

    /**
     * @return array{string, list<ExtendedParametersAcceptor>}|null
     */
    private static function method(?ExtendedMethodReflection $method): ?array
    {
        if (null === $method || $method->getDeclaringClass()->isBuiltin()) {
            return null;
        }

        return [$method->getDeclaringClass()->getName().'::'.$method->getName(), $method->getVariants()];
    }

    /**
     * The zero-based position of each parameter that receives a regex, with
     * its name and whether it is variadic.
     *
     * @param list<ExtendedParametersAcceptor> $variants
     *
     * @return array<int, array{string, bool}>
     */
    private static function markedParameters(array $variants): array
    {
        $marked = [];
        foreach ($variants as $variant) {
            foreach ($variant->getParameters() as $position => $parameter) {
                // PHPStan reads parameter attributes from 2.1.31 at least; a
                // release older than that may offer none: nothing is marked.
                if (!method_exists($parameter, 'getAttributes')) {
                    continue;
                }

                foreach ($parameter->getAttributes() as $attribute) {
                    if (self::marksRegex($attribute)) {
                        $marked[$position] = [$parameter->getName(), $parameter->isVariadic()];

                        break;
                    }
                }
            }
        }

        return $marked;
    }

    /**
     * #[RegexPattern], or PhpStorm's #[Language('RegExp')].
     */
    private static function marksRegex(AttributeReflection $attribute): bool
    {
        return PatternAttributeScanner::marks($attribute->getName(), self::constantStrings($attribute));
    }

    /**
     * The constant strings passed to an attribute, read one at a time.
     *
     * @return \Generator<int, string>
     */
    private static function constantStrings(AttributeReflection $attribute): \Generator
    {
        foreach ($attribute->getArgumentTypes() as $type) {
            foreach ($type->getConstantStrings() as $constantString) {
                yield $constantString->getValue();
            }
        }
    }

    /**
     * The arguments passed for a parameter: by name when the call names it,
     * by position otherwise, every one from its position on for a variadic
     * parameter; none after an unpacked argument, whose length is unknown.
     *
     * @param array<Arg> $args
     *
     * @return list<Expr>
     */
    private static function arguments(array $args, int $position, string $name, bool $variadic): array
    {
        $arguments = [];
        foreach (array_values($args) as $index => $arg) {
            if (null !== $arg->name) {
                if ($name === $arg->name->toString()) {
                    $arguments[] = $arg->value;
                }

                continue;
            }

            if ($arg->unpack) {
                break;
            }

            if ($position === $index || ($variadic && $index > $position)) {
                $arguments[] = $arg->value;
            }
        }

        return $arguments;
    }
}
