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
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayItem;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\PrettyPrinter\Standard;
use PHPRegex\Automata\TrivialMatchClassifier;
use PHPRegex\Automata\TrivialMatchKind;
use PHPRegex\Linter\Exception\UnsupportedTargetException;
use PHPRegex\Linter\Extraction\PatternFunction;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\PregFunctions;
use PHPRegex\Linter\RedosVerdict;
use PHPRegex\Parser\Analysis\GroupNumbering;
use PHPRegex\Parser\Analysis\GroupNumberingCollector;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\PhpVersionGates;
use PHPStan\Analyser\Scope;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/**
 * Reports, in `preg_*` calls, the patterns the targeted PHP and PCRE2 refuse
 * while the engine running PHPStan compiles them (PHPStan core reports what
 * the running engine refuses); lint, ReDoS risks and optimizations on demand.
 *
 * The "phpRegex" parameter is ConfigArray, every key optional, as the
 * extension's schema shapes it; the constructors read again what the schema
 * cannot check: a version, a threshold, a preset name.
 *
 * @phpstan-type ConfigArray array{
 *     phpVersion?: string|int|array{min: string|int, max: string|int}|null,
 *     pcreVersion?: string|null,
 *     locale?: string|null,
 *     extraction?: array{interop?: list<string>|null},
 *     checks?: array{
 *         lint?: array{enabled?: bool},
 *         redos?: array{enabled?: bool, threshold?: string},
 *         optimizations?: array{
 *             enabled?: bool,
 *             minSavings?: int,
 *             options?: array{
 *                 digits?: bool,
 *                 ranges?: bool,
 *                 canonicalizeCharClasses?: bool,
 *                 possessive?: bool,
 *                 factorize?: bool,
 *                 minQuantifierCount?: int,
 *                 verifyWithAutomata?: bool,
 *             },
 *         },
 *         complexity?: array{enabled?: bool, threshold?: int},
 *     },
 * }
 *
 * @implements Rule<CallLike>
 */
final class RegexPatternRule implements Rule
{
    public const IDENTIFIER_INVALID_FOR_TARGET = 'regex.invalidForTarget';

    /**
     * A ReDoS risk at or above the threshold: the id the lint and the
     * language server give it.
     */
    public const IDENTIFIER_REDOS = RedosVerdict::ISSUE_ID;

    /**
     * A "@regex-target" marker whose constraint cannot be read.
     */
    public const IDENTIFIER_TARGET_INVALID = 'regex.target.invalid';

    /**
     * A "@regex-target" marker that keeps no version of PHPStan's range.
     */
    public const IDENTIFIER_TARGET_EMPTY = 'regex.target.empty';
    public const IDENTIFIER_OPTIMIZATION = 'regex.optimization';

    public const IDENTIFIER_TRIVIAL_MATCH = 'regex.trivialMatch';

    /**
     * One attempt proven linear, the unanchored search that retries it
     * quadratic: the id the lint and the language server give it.
     */
    public const IDENTIFIER_REDOS_SEARCH = RedosVerdict::SEARCH_ISSUE_ID;

    /**
     * A constant replacement of preg_replace() or preg_filter() refers to a
     * group the pattern does not have; always reported.
     */
    public const IDENTIFIER_REPLACEMENT_UNDEFINED_GROUP = 'regex.replacement.undefinedGroup';

    private readonly PatternChecker $checker;

    /**
     * The calls carrying a pattern, as `regex lint` reads them: the native
     * functions, their namespaced drop-ins and the static methods of the
     * wrapper libraries "extraction.interop" names.
     */
    private readonly PatternFunctionRegistry $registry;

    private ?TrivialMatchClassifier $trivialMatches = null;

    /**
     * Tells the function a call reaches: one the project declares under the
     * name of a native one is its own, not a drop-in.
     */
    private readonly ?ReflectionProvider $reflectionProvider;

    /**
     * @internal built by extension.neon; configure through `phpRegex`
     *
     * @param ConfigArray                        $config             the "phpRegex" parameter: "phpVersion", "pcreVersion",
     *                                                               "extraction.interop" (the presets read, every one when null) and
     *                                                               "checks" ("lint", "redos", "optimizations"),
     *                                                               every key optional
     * @param PhpVersion|null                    $phpVersion         the PHP version PHPStan analyses the project for: patterns are
     *                                                               judged for it, with the PCRE2 it bundles, unless "phpVersion"
     *                                                               is "runtime" or names a version or a range, and "pcreVersion"
     *                                                               a release
     * @param int|array{min: int, max: int}|null $phpVersionRange    PHPStan's "phpVersion" parameter: with {min, max}, a pattern is
     *                                                               also validated at each later PHP up to max where a rule of the
     *                                                               library changes, unless "phpVersion" names one version; a
     *                                                               range "phpVersion" names is kept within it
     * @param ReflectionProvider|null            $reflectionProvider tells whether PHP_VERSION_ID names the global constant
     *                                                               in a namespace, for a guard written without a leading backslash,
     *                                                               and which function a call named as a native one reaches
     *
     * @throws InvalidRegexOptionException when "phpVersion", "pcreVersion" or "checks.redos.threshold" cannot be read,
     *                                     or "extraction.interop" names a preset that does not exist
     * @throws UnsupportedTargetException  when the PHP to judge for ships PCRE1, as regex lint refuses it
     */
    public function __construct(
        array $config = [],
        ?PhpVersion $phpVersion = null,
        int|array|null $phpVersionRange = null,
        ?ReflectionProvider $reflectionProvider = null,
    ) {
        $this->checker = new PatternChecker($config, $phpVersion, $phpVersionRange, $reflectionProvider);
        $this->reflectionProvider = $reflectionProvider;
        $this->registry = PatternChecker::functionRegistry($config);
    }

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    /**
     * @return array<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof StaticCall) {
            return $this->processStaticCall($node, $scope);
        }

        if (!$node instanceof FuncCall || !$node->name instanceof Name) {
            return [];
        }

        // Safe\preg_match() and the other drop-ins read as the function
        // they stand for, but for a function of the project's own.
        $function = $this->registry->lookupFunction($node->name->toString());
        if (null === $function || $this->callsAnOwnFunction($node->name, $scope)) {
            return [];
        }

        $functionName = $function->label;
        $subject = PregFunctions::subject($functionName);
        if (null === $subject) {
            return [];
        }

        $args = $node->getArgs();
        $everyMatch = self::everyMatch($function, $args, $scope);
        $patternArg = self::argument($args, 0, 'pattern');
        if (null === $patternArg) {
            return [];
        }

        // A constant subject cannot carry an attack: the call backtracks the
        // same way on every run, or never.
        [$subjectPosition, $subjectName] = $subject;
        $subjectArg = self::argument($args, $subjectPosition, $subjectName);
        $constantSubject = null !== $subjectArg && $scope->getType($subjectArg)->isConstantValue()->yes();

        if ('preg_replace_callback_array' === $functionName) {
            return $this->processPregReplaceCallbackArray($patternArg, $scope, $node->getStartLine(), $function, $constantSubject, $everyMatch);
        }

        // preg_match($pattern, $subject) alone, its result the only output, on
        // a string: without strict_types preg_match() reads an int as its
        // digits, where in_array() and === compare without converting.
        $plainMatch = $this->checker->optimizationsEnabled() && 'preg_match' === $functionName && 2 === \count($args) && null !== $subjectArg && $scope->getType($subjectArg)->isString()->yes();

        $patternType = $scope->getType($patternArg);
        // A pattern written as the argument has its literal at hand, to tell
        // a character written raw from one PHP's escapes produced; one read
        // from an array has none.
        $literalOffset = PatternChecker::literalOffset($patternArg);
        $patterns = array_fill_keys(self::constantStrings($patternType), $literalOffset);
        // An array of patterns is a pattern each: preg_match() and the
        // others take a string only, PHP refuses an array there.
        if (\in_array($functionName, PregFunctions::PATTERN_LISTS, true)) {
            foreach ($patternType->getConstantArrays() as $patternArray) {
                foreach ($patternArray->getValueTypes() as $patternValue) {
                    $patterns += array_fill_keys(self::constantStrings($patternValue), null);
                }
            }
        }

        $errors = [];
        foreach ($patterns as $pattern => $offset) {
            $pattern = (string) $pattern;
            $errors = array_merge(
                $errors,
                $this->checker->check($pattern, $node->getStartLine(), $scope, $this->formatSource($functionName), $constantSubject, $offset, $everyMatch, $function->use),
            );

            if ($plainMatch) {
                $errors = array_merge($errors, $this->trivialMatch($pattern, $subjectArg, $node->getStartLine()));
            }
        }

        $replacementArg = 'preg_replace' === $functionName || 'preg_filter' === $functionName ? self::argument($args, 1, 'replacement') : null;
        if (null !== $replacementArg) {
            $errors = array_merge($errors, $this->undefinedReplacementGroups($scope->getType($patternArg), $scope->getType($replacementArg), $node->getStartLine(), $functionName));
        }

        return $errors;
    }

    /**
     * A static method of a wrapper library, judged as `regex lint` judges
     * it: the pattern at the argument the library takes it, the keys of a
     * map where the library reads them. The subject is not told apart, so
     * a constant one does not quiet the ReDoS report.
     *
     * @return array<IdentifierRuleError>
     */
    private function processStaticCall(StaticCall $node, Scope $scope): array
    {
        if (!$node->class instanceof Name || !$node->name instanceof Identifier || $node->isFirstClassCallable()) {
            return [];
        }

        $function = $this->registry->lookupMethod($scope->resolveName($node->class), $node->name->toString());
        if (null === $function) {
            return [];
        }

        $args = $node->getArgs();
        $everyMatch = self::everyMatch($function, $args, $scope);
        $errors = [];
        foreach ($function->eachArgument() as $carrier) {
            $patternArg = self::patternArgument($args, $carrier);
            // Nette's utf8: true appends "u" to every pattern; any value but
            // true or false leaves the flags unknown, and the pattern
            // unjudged, as `regex lint` reads it.
            $suffix = self::patternSuffix($args, $carrier, $scope);
            if (null === $patternArg || null === $suffix) {
                continue;
            }

            $patternType = $scope->getType($patternArg);
            $patterns = array_fill_keys(self::constantStrings($patternType), PatternChecker::literalOffset($patternArg));
            $keys = $carrier->keysArePatterns && $this->keysArePatterns($carrier, $args, $scope);
            foreach ($patternType->getConstantArrays() as $patternArray) {
                // Where a replacement decides, a list holds its patterns in
                // its values: the keys are patterns when the first is a string.
                $readKeys = $keys && (null === $carrier->replacementIndex || ($patternArray->getKeyTypes()[0] ?? null)?->isString()->yes() === true);
                foreach ($readKeys ? $patternArray->getKeyTypes() : $patternArray->getValueTypes() as $patternValue) {
                    $patterns += array_fill_keys(self::constantStrings($patternValue), null);
                }
            }

            foreach ($patterns as $pattern => $offset) {
                $pattern .= $suffix;
                // RegexPatternArgumentRule leaves a call whose own arguments
                // modify its pattern to this rule: what the engine refuses
                // in it is reported here.
                $refusal = null === $carrier->utf8Argument ? null : (new PcreEngine())->compile($pattern);
                if (null !== $refusal) {
                    $errors[] = ErrorFactory::invalid($refusal->message, $node->getStartLine());

                    continue;
                }

                $errors = array_merge(
                    $errors,
                    $this->checker->check($pattern, $node->getStartLine(), $scope, $this->formatSource($function->label), false, $offset, $everyMatch, $carrier->use),
                );
            }
        }

        return $errors;
    }

    /**
     * What the call appends to its patterns: "u" under Nette's utf8: true,
     * nothing under false or when the call leaves the argument out; null
     * when the argument may hold anything else, or a spread may hold it.
     *
     * @param array<Arg> $args
     */
    private static function patternSuffix(array $args, PatternFunction $carrier, Scope $scope): ?string
    {
        if (null === $carrier->utf8Argument) {
            return $carrier->patternSuffix;
        }

        [$position, $name] = $carrier->utf8Argument;
        $value = null;
        foreach (array_values($args) as $index => $arg) {
            if ($arg->unpack) {
                return null;
            }

            if (null === $arg->name ? $position === $index : $name === $arg->name->toString()) {
                $value = $arg->value;
            }
        }

        if (null === $value) {
            return $carrier->patternSuffix;
        }

        $type = $scope->getType($value);

        return match (true) {
            $type->isTrue()->yes() => $carrier->patternSuffix.'u',
            $type->isFalse()->yes() => $carrier->patternSuffix,
            default => null,
        };
    }

    /**
     * Whether a map passed to a function reading keys holds its patterns
     * in the keys: always, unless a replacement decides, as for nette's
     * Strings::replace(), where a callable replacement makes the values
     * the patterns.
     *
     * @param array<Arg> $args
     */
    private function keysArePatterns(PatternFunction $function, array $args, Scope $scope): bool
    {
        if (null === $function->replacementIndex) {
            return true;
        }

        $replacement = self::argument($args, $function->replacementIndex, 'replacement');

        return null === $replacement || $scope->getType($replacement)->isCallable()->no();
    }

    /**
     * The pattern argument of a wrapper: by the name of its pattern
     * parameter, case included as PHP compares it, when the call names its
     * arguments, by position otherwise.
     *
     * @param array<Arg> $args
     */
    private static function patternArgument(array $args, PatternFunction $carrier): ?Expr
    {
        foreach ($carrier->parameterNames as $name) {
            foreach ($args as $arg) {
                if (null !== $arg->name && $name === $arg->name->toString()) {
                    return $arg->value;
                }
            }
        }

        return self::argument($args, $carrier->argumentIndex, '');
    }

    /**
     * A preg_match() a string function answers alike, as the automata prove.
     *
     * @return list<IdentifierRuleError>
     */
    private function trivialMatch(string $pattern, Expr $subject, int $lineNumber): array
    {
        if (!$this->checker->runningEngineCompiles($pattern)) {
            return [];
        }

        $match = ($this->trivialMatches ??= new TrivialMatchClassifier($this->checker->parser()))->classify($pattern);
        if (null === $match) {
            return [];
        }

        // str_contains(), str_starts_with() and str_ends_with() arrived in PHP 8.0.
        $comparison = TrivialMatchKind::Equals === $match->kind || TrivialMatchKind::OneOf === $match->kind || TrivialMatchKind::IsEmpty === $match->kind;
        if (!$comparison && $this->checker->parser()->target()->phpVersionId < PhpVersionGates::STRING_SEARCH_FUNCTIONS) {
            return [];
        }

        return [ErrorFactory::trivialMatch($pattern, $match, (new Standard())->prettyPrintExpr($subject), $lineNumber)];
    }

    /**
     * The references of a constant replacement to a group the pattern does
     * not have, and the "${name}" PHP never substitutes. An array of patterns
     * takes the replacement of the same position in an array of
     * replacements (none: the empty string), or the one string replacement.
     *
     * When the pattern and the replacement both vary, they may vary together
     * (a ternary on one condition, two maps read with one key), which the
     * types do not keep: a reference is then reported only if no pattern
     * the call may take defines its group. A single pattern or a single
     * replacement meets every value of the other, and is fully checked.
     *
     * @return list<IdentifierRuleError>
     */
    private function undefinedReplacementGroups(Type $patternType, Type $replacementType, int $lineNumber, string $functionName): array
    {
        $stringReplacements = self::constantStrings($replacementType);

        /** @var list<array{list<string>, list<string>}> $pairs the patterns a call may take, with the replacements they may take */
        $pairs = [[self::constantStrings($patternType), $stringReplacements]];

        $replacementArrays = $replacementType->getConstantArrays();
        // A key that may be missing moves every entry after it.
        $certainPositions = [] === array_filter($replacementArrays, static fn (ConstantArrayType $array): bool => [] !== $array->getOptionalKeys());

        /** @var array<int, list<string>> $positions the patterns each position may hold */
        $positions = [];
        foreach ($patternType->getConstantArrays() as $patterns) {
            if (!$certainPositions || [] !== $patterns->getOptionalKeys()) {
                continue;
            }

            foreach ($patterns->getValueTypes() as $position => $patternValue) {
                $positions[$position] = [...$positions[$position] ?? [], ...self::constantStrings($patternValue)];
            }
        }

        foreach ($positions as $position => $patterns) {
            $replacements = $stringReplacements;
            foreach ($replacementArrays as $replacementArray) {
                $replacements = [...$replacements, ...self::constantStrings($replacementArray->getValueTypes()[$position] ?? null)];
            }

            $pairs[] = [$patterns, $replacements];
        }

        $errors = [];
        foreach ($pairs as [$patterns, $replacements]) {
            $patterns = array_values(array_unique($patterns));
            $replacements = array_values(array_unique($replacements));
            if ([] === $replacements) {
                continue;
            }

            $correlated = \count($patterns) > 1 && \count($replacements) > 1;
            /** @var list<array{string, GroupNumbering}> $numberings */
            $numberings = [];
            foreach ($patterns as $pattern) {
                $numbering = $this->groupNumbering($pattern);
                if (null !== $numbering) {
                    $numberings[] = [$pattern, $numbering];
                } elseif ($correlated) {
                    // A pattern that cannot be read may define any group.
                    continue 2;
                }
            }

            foreach ($replacements as $replacement) {
                foreach (ReplacementReferences::of($replacement) as $reference) {
                    $found = [];
                    foreach ($numberings as [$pattern, $numbering]) {
                        $error = ErrorFactory::undefinedReplacementGroup($reference, $numbering, $pattern, $functionName);
                        if (null !== $error) {
                            $found[] = $error;
                        } elseif ($correlated) {
                            // One of the patterns defines it.
                            continue 2;
                        }
                    }

                    foreach ($found as $error) {
                        if (isset($errors[$error[0]])) {
                            continue;
                        }

                        $errors[$error[0]] = ErrorFactory::replacementGroup($error[0], $error[1], $lineNumber);
                    }
                }
            }
        }

        return array_values($errors);
    }

    /**
     * The group numbers of a pattern the running engine compiles, null for
     * one it refuses: PHPStan core reports that one.
     */
    private function groupNumbering(string $pattern): ?GroupNumbering
    {
        if (!$this->checker->runningEngineCompiles($pattern)) {
            return null;
        }

        try {
            return (new GroupNumberingCollector())->collect($this->checker->parser()->parse($pattern));
        } catch (ExceptionInterface) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private static function constantStrings(?Type $type): array
    {
        $strings = [];
        foreach ($type?->getConstantStrings() ?? [] as $constantString) {
            $strings[] = $constantString->getValue();
        }

        return $strings;
    }

    /**
     * The argument passed for a parameter, by name when the call names its
     * arguments, by position otherwise; null when it cannot be told.
     *
     * @param array<Arg> $args
     */
    private static function argument(array $args, int $position, string $name): ?Expr
    {
        foreach ($args as $index => $arg) {
            if (null !== $arg->name) {
                if ($name === $arg->name->toString()) {
                    return $arg->value;
                }

                continue;
            }

            // Only names follow a spread: one may still pass the argument.
            if ($arg->unpack) {
                continue;
            }

            if ($position === $index) {
                return $arg->value;
            }
        }

        return null;
    }

    /**
     * Whether the call spreads arguments: a spread may hold one it does
     * not name.
     *
     * @param array<Arg> $args
     */
    private static function spreads(array $args): bool
    {
        foreach ($args as $arg) {
            if ($arg->unpack) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an offset of the type may start the search past the
     * subject's start: any value but zero or a negative integer, which
     * counts from the end and reads that many bytes at most.
     */
    private static function startsPastTheStart(Type $offset): bool
    {
        $values = $offset->getConstantScalarValues();
        foreach ($values as $value) {
            if (!\is_int($value) || $value > 0) {
                return true;
            }
        }

        return [] === $values;
    }

    /**
     * Whether the call reaches a function the project declares in a
     * namespace under the name of a native one: PHP sends it the call, and
     * its argument is no pattern. One a library declares under vendor/,
     * Safe\preg_match(), is a drop-in; a function PHPStan does not know is
     * read as one.
     */
    private function callsAnOwnFunction(Name $name, Scope $scope): bool
    {
        if (null === $this->reflectionProvider || !$this->reflectionProvider->hasFunction($name, $scope)) {
            return false;
        }

        $function = $this->reflectionProvider->getFunction($name, $scope);
        $file = $function->getFileName();

        return str_contains($function->getName(), '\\') && null !== $file && !str_contains(str_replace('\\', '/', $file), '/vendor/');
    }

    /**
     * @return array<IdentifierRuleError>
     */
    private function processPregReplaceCallbackArray(Expr $map, Scope $scope, int $lineNumber, PatternFunction $function, bool $constantSubject, ?string $everyMatch): array
    {
        // The keys are the patterns, wherever the map is written: in the
        // call, in a variable or in a constant.
        // A map written in the call has each key's literal at hand.
        $offsets = [];
        if ($map instanceof Array_) {
            foreach ($map->items as $item) {
                if ($item instanceof ArrayItem && $item->key instanceof String_) {
                    $offsets[$item->key->value] = PatternChecker::literalOffset($item->key);
                }
            }
        }

        $patterns = [];
        foreach ($scope->getType($map)->getConstantArrays() as $callbacks) {
            foreach ($callbacks->getKeyTypes() as $key) {
                $patterns = [...$patterns, ...self::constantStrings($key)];
            }
        }

        $errors = [];
        foreach (array_values(array_unique($patterns)) as $pattern) {
            $errors = array_merge(
                $errors,
                $this->checker->check($pattern, $lineNumber, $scope, $this->formatSource($function->label), $constantSubject, $offsets[$pattern] ?? null, $everyMatch, $function->use),
            );
        }

        return $errors;
    }

    /**
     * The preg function whose loop over every match the call runs, which
     * PHP retries after an empty match; null for a call that stops at the
     * first match, or one whose limit, as its type says, bounds how many
     * matches it makes.
     *
     * @param array<Arg> $args
     */
    private static function everyMatch(PatternFunction $function, array $args, Scope $scope): ?string
    {
        $loop = $function->loopArgument;
        if (null !== $loop) {
            $function = self::decided($function, $loop[0], $loop[1], $args, $scope);
        }

        // A closure as replacement makes the call run preg_replace_callback().
        if (null !== $function->callbackArgument) {
            $replacement = self::argument($args, ...$function->callbackArgument);
            if (null !== $replacement && (new ObjectType(\Closure::class))->isSuperTypeOf($scope->getType($replacement))->yes()) {
                $function = $function->replacingThroughCallback();
            }
        }

        // An offset that may be anything but zero or a negative integer,
        // or one a spread may hold, starts the search of preg_match() past
        // the subject's start.
        if (null !== $function->offsetArgument) {
            $offset = self::argument($args, ...$function->offsetArgument);
            if (null === $offset ? self::spreads($args) : self::startsPastTheStart($scope->getType($offset))) {
                $function = $function->givenAnOffset();
            }
        }

        if (null === $function->everyMatch || null === $function->limitArgument) {
            return $function->everyMatch;
        }

        $limit = self::argument($args, ...$function->limitArgument);
        $values = null === $limit ? [] : $scope->getType($limit)->getConstantScalarValues();
        foreach ($values as $value) {
            if (!\is_int($value) || !$function->boundedBy($value)) {
                return $function->everyMatch;
            }
        }

        return [] === $values ? $function->everyMatch : null;
    }

    /**
     * The function as the argument at the position or under the name that
     * decides whether it looks for every match leaves it, Nette's lazy for
     * one: left out, as it is; given, the loop its value makes it run, as
     * its type says, and none when the type allows a value that makes it
     * run none, one that is no boolean, or two values that make it run two
     * different loops, as a lazy that may be true or false does.
     *
     * @param array<Arg> $args
     */
    private static function decided(PatternFunction $function, int $position, string $name, array $args, Scope $scope): PatternFunction
    {
        $argument = self::argument($args, $position, $name);
        if (null === $argument) {
            // A spread may hold it.
            foreach ($args as $arg) {
                if ($arg->unpack) {
                    return $function->decidedBy(null);
                }
            }

            return $function;
        }

        $decided = $function->decidedBy(null);
        $loops = [];
        foreach ($scope->getType($argument)->getConstantScalarValues() as $value) {
            $decided = $function->decidedBy(\is_bool($value) ? (int) $value : null);
            if (null === $decided->everyMatch) {
                return $decided;
            }

            $loops[$decided->everyMatch] = true;
        }

        // Values that make it run two different loops name neither: the
        // cost of one is not the cost of the other.
        return \count($loops) > 1 ? $function->decidedBy(null) : $decided;
    }

    private function formatSource(string $functionName): string
    {
        return 'php:'.$functionName.'()';
    }
}
