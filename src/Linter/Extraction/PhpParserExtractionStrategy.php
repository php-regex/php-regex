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

namespace PHPRegex\Linter\Extraction;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayItem;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Cast\Array_ as ArrayCast;
use PhpParser\Node\Expr\Cast\Object_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Scalar\DNumber;
use PhpParser\Node\Scalar\Encapsed;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Parser\Resolution\ArgumentState;

/**
 * PhpParser-based regex pattern extraction strategy.
 *
 * This strategy uses nikic/php-parser to build an AST and extract regex
 * patterns with better accuracy than the token-based approach. That package
 * is an optional dependency — it is listed under "suggest", and installing
 * phpstan/phpstan usually brings it along — so the extractor factory falls
 * back to the tokenizer when it is absent.
 *
 * Names are resolved before extraction, so imported wrappers such as
 * composer/pcre's Preg::match() are matched on their fully qualified class
 * and a same-named class of the project's own is not mistaken for one. A
 * pattern argument that is no literal is read through the constants,
 * properties and local variables the file proves (AstValueCollector,
 * InFileValueResolver). Every pattern argument is held with it, so that
 * each can say what is known of it.
 *
 * @internal
 */
final class PhpParserExtractionStrategy implements ExtractorInterface, PatternFunctionAwareInterface, ProjectConstantsAwareInterface, ReadingAwareInterface
{
    private readonly ?Parser $parser;

    private readonly PatternFunctionRegistry $registry;

    /**
     * @param array<int, string>    $customFunctions Additional functions/static methods to check (e.g., 'MyClass::customRegexCheck')
     * @param ProjectConstants|null $project         the constants of the project's other files, when read before
     */
    public function __construct(
        array $customFunctions = [],
        ?PatternFunctionRegistry $registry = null,
        private readonly ?ProjectConstants $project = null
    ) {
        $parser = null;
        if (class_exists(ParserFactory::class)) {
            $parserFactory = new ParserFactory();
            $parser = $parserFactory->createForHostVersion();
        }

        $this->parser = $parser;
        $this->registry = ($registry ?? PatternFunctionRegistry::defaults())->withCustomFunctions($customFunctions);
    }

    public function withPatternFunctions(array $specs, array $plain = [], array $passedOver = []): static
    {
        return new self([], $this->registry->withDeclaredFunctions($specs, $plain, $passedOver)->withDeclarationsRead(), $this->project);
    }

    public function withProjectConstants(ProjectConstants $constants): static
    {
        return new self([], $this->registry, $constants);
    }

    public function customGlobalFunctions(): array
    {
        return $this->registry->customGlobalFunctions();
    }

    public function extract(array $files): array
    {
        return $this->analyzeFilesWithPhpStan($files, false, false);
    }

    public function extractWithArguments(array $files): array
    {
        return $this->analyzeFilesWithPhpStan($files, true, false);
    }

    public function extractWithReadings(array $files): array
    {
        return $this->analyzeFilesWithPhpStan($files, true, true);
    }

    /**
     * @param array<string> $files
     *
     * @return list<PatternOccurrence>
     */
    private function analyzeFilesWithPhpStan(array $files, bool $arguments, bool $readings): array
    {
        if (empty($files)) {
            return [];
        }

        // Used on its own, the functions the files mark with #[RegexPattern]
        // join the registry for this run.
        $specs = $this->registry->declarationsRead() ? [] : PatternAttributeScanner::specs($files);
        $strategy = [] === $specs ? $this : new self([], $this->registry->withDeclaredFunctions($specs), $this->project);

        $occurrences = [];

        foreach ($files as $file) {
            $fileOccurrences = $strategy->analyzeFileWithPhpStan($file, $arguments, $readings);
            $this->appendOccurrences($occurrences, $fileOccurrences);
        }

        return $occurrences;
    }

    /**
     * @return array<PatternOccurrence>
     */
    private function analyzeFileWithPhpStan(string $file, bool $arguments = false, bool $readings = false): array
    {
        if (null === $this->parser) {
            return [];
        }

        if (!is_file($file)) {
            return [];
        }

        $refusal = MemoryBudget::refusalToOpen($file);
        if (null !== $refusal) {
            return [PatternOccurrence::unread($file, $refusal)];
        }

        $content = is_readable($file) ? @file_get_contents($file) : false;
        if (false === $content) {
            return [PatternOccurrence::unread($file, 'Not linted: the file could not be read.')];
        }

        if ('' === $content || !$this->registry->matchesContent($content)) {
            return [];
        }

        if (!MemoryBudget::allows($content, MemoryBudget::PARSE_FACTOR)) {
            return [PatternOccurrence::unread($file, MemoryBudget::refusal(\strlen($content), MemoryBudget::PARSE_FACTOR))];
        }

        $refusal = NestingLimit::refusal($content);
        if (null !== $refusal) {
            return [PatternOccurrence::unread($file, $refusal)];
        }

        // A function the source declares in a namespace under the name of a
        // native one is its own: the calls PHP sends it are not read.
        $registry = $this->registry->withFunctionsDeclaredIn($content);
        if ($registry !== $this->registry) {
            return (new self([], $registry, $this->project))->analyzeFileWithPhpStan($file, $arguments, $readings);
        }

        try {
            $ast = $this->parser->parse($content);
            if (!\is_array($ast)) {
                return [];
            }

            // The names as written stay on the resolved ones: a pattern read
            // through a constant is located "via Patterns::RE", as the call
            // spells it.
            $traverser = new NodeTraverser();
            $traverser->addVisitor(new NameResolver(null, ['preserveOriginalNames' => true]));
            $ast = $traverser->traverse($ast);
        } catch (Error|\RangeException $e) {
            // A file PHP cannot parse still holds patterns: the tokenizer
            // reads them, and the run counts the file. A RangeException is
            // the parser meeting a token of a PHP newer than itself. Anything
            // else thrown here is a defect of ours, and is not caught.
            $tokenizer = new TokenBasedExtractionStrategy([], $this->registry, $this->project);

            return [
                PatternOccurrence::parserFallback($file, $e->getMessage()),
                ...match (true) {
                    $readings => $tokenizer->extractWithReadings([$file]),
                    $arguments => $tokenizer->extractWithArguments([$file]),
                    default => $tokenizer->extract([$file]),
                },
            ];
        }

        $found = [];
        foreach ($ast as $node) {
            $this->extractFromNode($node, $file, $content, $found);
        }

        // Each pattern judged for the versions the guards around it keep.
        return PhpParserGuards::regions($ast, $content)->apply($this->settle($found, $ast, $file, $content, $arguments, $readings), $file);
    }

    /**
     * The occurrences in the order of their calls. A pattern no literal
     * gives is read, when the file holds one, through what the whole file
     * proves about its names. With $arguments, each pattern argument
     * follows the patterns it holds, with what is known of it; with
     * $readings, the literals its call may read and no pattern gives come
     * before it.
     *
     * @param list<PatternOccurrence|PendingPattern<Node>|PendingReplacement<Expr>> $found
     * @param array<Node>                                                           $ast
     *
     * @return list<PatternOccurrence>
     */
    private function settle(array $found, array $ast, string $file, string $content, bool $arguments, bool $readings): array
    {
        // Those the call site did not settle on its own are read from the
        // whole file.
        $expressions = [];
        $collector = null;
        foreach ($found as $index => $item) {
            // The item of a spread is held whole: "...$patterns".
            $place = $item instanceof PendingPattern ? $item->place : null;
            $argument = $place instanceof ArrayItem ? $place->value : $place;
            $isRead = match (true) {
                $item instanceof PendingReplacement => $arguments,
                $item instanceof PendingPattern => $argument instanceof Expr && (null === $item->state || ($readings && $item->mayNameLiterals())),
                default => false,
            };
            if (!$isRead) {
                continue;
            }

            if (null === $collector) {
                $collector = new AstValueCollector($this->patternArguments(...), $content);
                // Tokenized when a variable of the file level is read, and
                // only then.
                $collector->values()->useFileLevel(new FileLevelCode($content));
                if (null !== $this->project) {
                    $collector->values()->useProject($this->project);
                }
                $traverser = new NodeTraverser();
                $traverser->addVisitor($collector);
                $traverser->traverse($ast);
            }

            // Every read is known before the first is resolved: a value
            // assigned after the last never reaches any. An argument held
            // for the literals it names alone reads no pattern.
            if ($item instanceof PendingPattern && $argument instanceof Expr) {
                $expressions[$index] = $collector->expression($argument);
                if (null === $item->state) {
                    $collector->values()->read($expressions[$index]);
                }
            }
        }

        $values = $collector?->values();
        $quoted = $arguments && null !== $values ? new QuotedTexts($values) : null;

        $occurrences = [];
        foreach ($found as $index => $item) {
            if ($item instanceof PatternOccurrence) {
                $occurrences[] = $item;

                continue;
            }

            if ($item instanceof PendingReplacement) {
                if ($arguments && null !== $collector) {
                    $place = $item->replacement;
                    $offset = $place->getStartFilePos();
                    $occurrence = $item->occurrence($collector->values(), $collector->expression($item->pattern), $collector->expression($place), $file, $content, $place->getStartLine(), $offset, $place->getEndFilePos() + 1 - $offset);
                    if (null !== $occurrence) {
                        $occurrences[] = $occurrence;
                    }
                }

                continue;
            }

            // The parser keeps the file positions of every node, the
            // parentheses around an expression left out.
            $place = $item->place;
            $offset = $place->getStartFilePos();
            $length = $place->getEndFilePos() + 1 - $offset;
            $expression = $expressions[$index] ?? null;
            // The state the call itself gave stands.
            $states = [$item->state ?? ArgumentState::Opaque->value];
            if (null !== $values && null !== $expression && null === $item->state) {
                array_push($occurrences, ...$item->occurrences($values, $expression, $file, $content, [$offset, $length], $offset));
                $states = $arguments || $readings ? $values->states($expression, $item->function) : $states;
                $quoted?->read($expression, $item->function);
            }

            if ($readings && null !== $values && null !== $expression) {
                array_push($occurrences, ...$item->readings($values, $expression, $states, $file));
            }

            if ($arguments && $item->isArgument()) {
                array_push($occurrences, ...$item->arguments($states, $file, $content, $place->getStartLine(), $offset, $length));
            }
        }

        array_push($occurrences, ...$quoted?->occurrences($file, $content) ?? []);

        // A literal several calls read is reported at the first, with the
        // loops over every match of the others.
        return $values?->withEveryMatchElsewhere($occurrences, $file) ?? $occurrences;
    }

    /**
     * @param list<PatternOccurrence|PendingPattern<Node>|PendingReplacement<Expr>> $found
     * @param bool                                                                  $answers whether the node around reads the call as a yes or a no
     */
    private function extractFromNode(Node $node, string $file, string $content, array &$found, bool $answers = false): void
    {
        if ($node instanceof FuncCall) {
            array_push($found, ...$this->extractFromFuncCall($node, $file, $content, $answers));
        } else {
            $match = $this->patternCall($node);
            if (null !== $match) {
                $this->extractFromArgs($match[1], $match[0], $file, $content, $found);
            }
        }

        // A function known at run time only may read any literal its
        // arguments name: a scalar written there names none, nor does a
        // closure.
        foreach ($node instanceof CallLike && self::isComputedCall($node) ? self::ordinaryArgs($node) ?? [] : [] as $arg) {
            if ((!$arg->value instanceof Scalar || $arg->value instanceof Encapsed) && !$arg->value instanceof Closure && !$arg->value instanceof ArrowFunction) {
                $found[] = self::held($arg->value, PatternFunction::atRunTime(), PatternOccurrence::READ_UNSURE, true);
            }
        }

        // Recursively check child nodes
        foreach ($node->getSubNodeNames() as $subNodeName) {
            $subNode = $node->{$subNodeName};
            if ($subNode instanceof Node) {
                $this->extractFromNode($subNode, $file, $content, $found, $subNode instanceof FuncCall && PhpParserConditions::readsAnswer($node, $subNodeName));
            } elseif (\is_array($subNode)) {
                foreach ($subNode as $item) {
                    if ($item instanceof Node) {
                        $this->extractFromNode($item, $file, $content, $found);
                    }
                }
            }
        }
    }

    /**
     * Whether the function a call reaches is known at run time only:
     * $m(...), $this->$m(...), [$class, 'm'](...), 'm'(...),
     * $class::m(...), new $class(...). A call with a name for its
     * function, $object->m(...) included, is none; nor is "new
     * $this->class(...)", which the tokenizer reads as such a call.
     */
    private static function isComputedCall(CallLike $call): bool
    {
        if ($call instanceof New_) {
            $class = $call->class;

            return $class instanceof Expr && !(($class instanceof PropertyFetch || $class instanceof NullsafePropertyFetch) && $class->name instanceof Identifier);
        }

        return (($call instanceof FuncCall || $call instanceof MethodCall || $call instanceof NullsafeMethodCall || $call instanceof StaticCall) && $call->name instanceof Expr)
            || ($call instanceof StaticCall && $call->class instanceof Expr);
    }

    /**
     * The patterns of a function call.
     *
     * @return list<PatternOccurrence|PendingPattern<Node>|PendingReplacement<Expr>>
     */
    private function extractFromFuncCall(FuncCall $funcCall, string $file, string $content, bool $answers = false): array
    {
        $found = [];
        $match = $this->patternCall($funcCall);
        if (null !== $match) {
            $this->extractFromArgs($match[1], $match[0], $file, $content, $found, $answers);
        }

        return $found;
    }

    /**
     * The pattern function a node calls, with its arguments: a function, a
     * static method, a method of PHPUnit's on $this, a constructor or an
     * attribute.
     *
     * @return array{PatternFunction, list<Arg>}|null
     */
    private function patternCall(Node $node): ?array
    {
        $function = null;
        if ($node instanceof FuncCall && $node->name instanceof Name) {
            // An unqualified name in a namespace: PHP calls the namespace's
            // function first, the global one when there is none.
            $namespaced = $node->name->getAttribute('namespacedName');
            $function = $this->registry->lookupCall($namespaced instanceof Name ? $namespaced->toString() : null, $node->name->toString());
        } elseif ($node instanceof StaticCall && $node->class instanceof Name && $node->name instanceof Identifier) {
            $function = $node->class->isSpecialClassName()
                ? $this->registry->lookupNamedMethod($node->name->toString())
                : $this->registry->lookupMethod($node->class->toString(), $node->name->toString());
        } elseif ($node instanceof MethodCall && $node->var instanceof Variable && 'this' === $node->var->name && $node->name instanceof Identifier) {
            $function = $this->registry->lookupNamedMethod($node->name->toString());
        } elseif ($node instanceof New_ && $node->class instanceof Name) {
            $function = $this->registry->lookupConstructor($node->class->toString());
        } elseif ($node instanceof Attribute) {
            $function = $this->registry->lookupAttribute($node->name->toString());

            return null === $function ? null : [$function, $node->args];
        }

        if (null === $function || !$node instanceof CallLike) {
            return null;
        }

        $args = self::ordinaryArgs($node);

        return null === $args ? null : [$function, $args];
    }

    /**
     * The arguments a call reads its patterns from, and the text it
     * replaces their matches with: it writes neither.
     *
     * @return list<Arg>
     */
    private function patternArguments(Node $node): array
    {
        $match = $this->patternCall($node);
        if (null === $match) {
            return [];
        }

        $parameter = $match[0]->replacementArgument;
        $replacement = null === $parameter ? null : $this->findPatternArg($match[1], $parameter[0], [$parameter[1]]);
        $read = null === $replacement ? [] : [$replacement];
        foreach ($match[0]->eachArgument() as $function) {
            $arg = $this->findPatternArg($match[1], $function->argumentIndex, $function->parameterNames);
            if (null !== $arg && !\in_array($arg, $read, true)) {
                $read[] = $arg;
            }
        }

        return $read;
    }

    /**
     * The arguments of a call, null for a first-class callable,
     * preg_match(...), or a partial application, preg_match(?, $s): their
     * placeholders are no arguments, and getArgs() asserts on them.
     *
     * @return list<Arg>|null
     */
    private static function ordinaryArgs(CallLike $call): ?array
    {
        $args = [];
        foreach ($call->getRawArgs() as $arg) {
            if (!$arg instanceof Arg) {
                return null;
            }

            $args[] = $arg;
        }

        return $args;
    }

    /**
     * @param array<Arg>                                                            $args
     * @param list<PatternOccurrence|PendingPattern<Node>|PendingReplacement<Expr>> $found
     * @param bool                                                                  $answers whether the call is read as a yes or a no
     */
    private function extractFromArgs(array $args, PatternFunction $patternFunction, string $file, string $content, array &$found, bool $answers = false): void
    {
        $read = [];
        foreach ($patternFunction->eachArgument() as $function) {
            $arg = $this->findPatternArg($args, $function->argumentIndex, $function->parameterNames);
            // A named argument stands for every position it may fill: read once.
            if (null === $arg || \in_array($arg, $read, true)) {
                continue;
            }

            $read[] = $arg;

            // Nette's Strings::replace() reads the values of the array when the
            // replacement is a callable.
            if (null !== $function->replacementIndex) {
                $replacement = $this->findPatternArg($args, $function->replacementIndex, PatternFunction::REPLACEMENT_PARAMETER_NAMES);
                if (null !== $replacement && $this->isCallableExpr($replacement->value)) {
                    $function = $function->readingValues();
                }
            }

            // Nette's utf8: true appends "u" to every pattern; anything but
            // true or false leaves its flags unknown, and the argument with
            // them.
            if (null !== $function->utf8Argument) {
                $utf8 = self::utf8($args, $function->utf8Argument);
                if (null === $utf8) {
                    $found[] = self::held($arg->value, $function, ArgumentState::Opaque->value, true);

                    continue;
                }

                if ($utf8) {
                    $function = $function->withPatternSuffix('u');
                }
            }

            // RegexIterator's mode and Nette's lazy decide whether the call
            // looks for every match: only a value the call spells out says
            // it does.
            if (null !== $function->loopArgument) {
                [$position, $name] = $function->loopArgument;
                $decision = self::decision($args, [$position, $name]);
                if (false !== $decision) {
                    $function = $function->decidedBy($decision);
                }
            }

            // The text it replaces the matches with, read with the pattern.
            $parameter = $function->replacementArgument;
            $replacement = null === $parameter ? null : $this->findPatternArg($args, $parameter[0], [$parameter[1]])?->value;
            if (null !== $replacement && PendingReplacement::mayRefer(substr($content, $replacement->getStartFilePos(), $replacement->getEndFilePos() + 1 - $replacement->getStartFilePos()))) {
                $found[] = new PendingReplacement($arg->value, $replacement, $function);
            }

            // A closure as replacement makes the call run
            // preg_replace_callback().
            if (null !== $function->callbackArgument) {
                $replacement = self::given($args, $function->callbackArgument);
                if ($replacement instanceof Expr && self::isClosure($replacement)) {
                    $function = $function->replacingThroughCallback();
                }
            }

            // A literal limit bounds how many matches the call makes: its
            // loop no longer goes on after every match.
            if (null !== $function->limitArgument) {
                $limit = self::integer($args, $function->limitArgument);
                if (null !== $limit && $function->boundedBy($limit)) {
                    $function = $function->bounded();
                }
            }

            // An offset other than the literal zero or a negative literal,
            // or one a spread may hold, starts the search of preg_match()
            // past the subject's start. A negative one counts from the end:
            // the search reads that many bytes at most.
            $offset = null;
            if (null !== $function->offsetArgument) {
                $offset = self::offset($args, $function->offsetArgument);
                if (null === $offset || $offset > 0) {
                    $function = $function->givenAnOffset();
                }
            }

            // preg_match() read as a yes or a no from the start of the
            // subject, its groups left out. One whose subject is a literal
            // has one answer, and asks for something else.
            if ($answers && 0 === $offset && false === self::given($args, PregFunctions::MATCHES)) {
                $subject = self::given($args, PregFunctions::SUBJECT);
                if (!$subject instanceof Expr || null === $this->extractStringValue($subject)) {
                    $function = $function->answeringATest();
                }
            }

            // filter_var() compiles the option only under FILTER_VALIDATE_REGEXP.
            if (null !== $function->filterArgument) {
                [$index, $name, $constant] = $function->filterArgument;
                $filter = $this->findPatternArg($args, $index, [$name]);
                if (null === $filter || !$filter->value instanceof ConstFetch || $constant !== $filter->value->name->toString()) {
                    continue;
                }
            }

            $followed = true;
            $value = $this->optionValue($arg->value, $function, $followed);
            if (null !== $value) {
                // An item of the options written at the call is the
                // pattern itself; options read through a name are looked
                // into for it.
                $this->extractPatternFromValue($value, $value === $arg->value ? $function : $function->readingTheItem(), $file, $content, $found);
            } elseif (!$followed) {
                // Options that hold no pattern give no argument; options
                // the call does not spell out may hold one.
                $found[] = self::held($arg->value, $function, ArgumentState::Opaque->value);
            }
        }
    }

    /**
     * The expression an argument holds the pattern in: the argument itself,
     * or, for an array literal, the item its option path leads to (the
     * last of a repeated key, as PHP keeps it).
     *
     * @param bool $followed set to false when the path leads nowhere the call spells out: options that are no
     *                       array literal, or one whose spread may hold the key
     */
    private function optionValue(Expr $value, PatternFunction $function, bool &$followed = true): ?Expr
    {
        $followed = true;
        if ([] === $function->optionPath) {
            return $value;
        }

        foreach ($function->optionPath as $key) {
            if (!$value instanceof Array_) {
                // Only the first level may be the pattern itself.
                if ($function->optionPathRequired || $key !== $function->optionPath[0]) {
                    $followed = false;

                    return null;
                }

                return $value;
            }

            $found = null;
            $spread = false;
            foreach ($value->items as $item) {
                if (null !== $item && $item->unpack) {
                    // A spread may hold the key, replacing what came before.
                    $found = null;
                    $spread = true;
                } elseif (null !== $item && null !== $item->key && $key === $this->extractStringValue($item->key)) {
                    $found = $item->value;
                }
            }

            if (null === $found) {
                $followed = !$spread;

                return null;
            }

            $value = $found;
        }

        return $value;
    }

    /**
     * Whether an argument is an object or an array whatever its value, as
     * Nette's Strings::replace() tests its replacement: a closure, an arrow
     * function, a first-class callable, an array, a new object, $this, an
     * (object) or (array) cast, a clone, or Closure::fromCallable().
     */
    private function isCallableExpr(Expr $expr): bool
    {
        if ($expr instanceof Closure || $expr instanceof ArrowFunction || $expr instanceof Array_ || $expr instanceof New_
            || $expr instanceof Object_ || $expr instanceof ArrayCast || $expr instanceof Clone_) {
            return true;
        }

        if ($expr instanceof Variable) {
            return 'this' === $expr->name;
        }

        if ($expr instanceof StaticCall && $expr->class instanceof Name && $expr->name instanceof Identifier
            && 'closure' === $expr->class->toLowerString() && 'fromcallable' === $expr->name->toLowerString()) {
            return true;
        }

        // foo(...), Foo::bar(...), $this->bar(...); New_ is a CallLike too.
        return $expr instanceof CallLike && $expr->isFirstClassCallable();
    }

    /**
     * Locate an argument, passed positionally or by name. A spread before
     * its position makes the position unknowable; the name still passes it.
     *
     * @param array<Arg>   $args
     * @param list<string> $names parameter names, compared as PHP does, case included
     */
    private function findPatternArg(array $args, int $argumentIndex, array $names): ?Arg
    {
        $position = 0;

        foreach ($args as $arg) {
            if (null !== $arg->name) {
                continue;
            }

            if ($arg->unpack) {
                break;
            }

            if ($position === $argumentIndex) {
                return $arg;
            }

            $position++;
        }

        return self::namedArg($args, $names);
    }

    /**
     * What the utf8 argument of a nette/utils call is, by position or by
     * name: false when left out; null when it is no literal true or false,
     * or a spread may hold it.
     *
     * @param array<Arg>         $args
     * @param array{int, string} $utf8 its position and its name
     */
    private static function utf8(array $args, array $utf8): ?bool
    {
        $value = self::given($args, $utf8);
        if (!$value instanceof Expr) {
            return null === $value ? null : false;
        }

        $name = $value instanceof ConstFetch ? $value->name->toLowerString() : null;

        return 'true' === $name ? true : ('false' === $name ? false : null);
    }

    /**
     * The argument at the position or under the name: false when the call
     * leaves it out, null when a spread may hold it.
     *
     * @param array<Arg>         $args
     * @param array{int, string} $parameter its position and its name
     */
    private static function given(array $args, array $parameter): Expr|false|null
    {
        $position = 0;
        $value = false;
        $spread = false;
        foreach ($args as $arg) {
            // Only names follow a spread: one may still pass the argument.
            if ($arg->unpack) {
                $spread = true;
            } elseif (null === $arg->name ? $position++ === $parameter[0] : $parameter[1] === $arg->name->toString()) {
                $value = $arg->value;
            }
        }

        return false === $value && $spread ? null : $value;
    }

    /**
     * The value the argument deciding whether a call looks for every match
     * spells: an integer literal under its signs, true or false as 1 and 0,
     * or a constant of RegexIterator. False when the call leaves it out,
     * null for anything else or what a spread may hold.
     *
     * @param array<Arg>         $args
     * @param array{int, string} $parameter its position and its name
     */
    private static function decision(array $args, array $parameter): int|false|null
    {
        $value = self::given($args, $parameter);
        if (!$value instanceof Expr) {
            return $value;
        }

        if ($value instanceof ConstFetch) {
            $name = $value->name->toLowerString();

            return 'true' === $name ? 1 : ('false' === $name ? 0 : null);
        }

        if ($value instanceof ClassConstFetch) {
            return $value->class instanceof Name && $value->name instanceof Identifier ? PregFunctions::iteratorConstant($value->class->toString(), $value->name->toString()) : null;
        }

        return self::integerOf($value);
    }

    /**
     * Whether the expression is a closure whatever its value: a closure, an
     * arrow function, a first-class callable or Closure::fromCallable().
     */
    private static function isClosure(Expr $expr): bool
    {
        if ($expr instanceof Closure || $expr instanceof ArrowFunction) {
            return true;
        }

        if ($expr instanceof StaticCall && $expr->class instanceof Name && $expr->name instanceof Identifier
            && 'closure' === $expr->class->toLowerString() && 'fromcallable' === $expr->name->toLowerString()) {
            return true;
        }

        return $expr instanceof CallLike && $expr->isFirstClassCallable();
    }

    /**
     * The integer the argument at the position or under the name writes as
     * a literal, under its signs: 2, -1; null when left out, spread or
     * anything else.
     *
     * @param array<Arg>         $args
     * @param array{int, string} $parameter its position and its name
     */
    private static function integer(array $args, array $parameter): ?int
    {
        $value = self::given($args, $parameter);

        return $value instanceof Expr ? self::integerOf($value) : null;
    }

    /**
     * The offset a call starts its search at: an integer literal under its
     * signs, 0 when the call leaves it out; null for anything else, or what
     * a spread may hold.
     *
     * @param array<Arg>         $args
     * @param array{int, string} $parameter its position and its name
     */
    private static function offset(array $args, array $parameter): ?int
    {
        $value = self::given($args, $parameter);

        return $value instanceof Expr ? self::integerOf($value) : (false === $value ? 0 : null);
    }

    /**
     * The integer an expression writes as a literal, under its signs: 2,
     * -1; null for anything else.
     */
    private static function integerOf(Expr $value): ?int
    {
        $negative = false;
        while ($value instanceof UnaryMinus || $value instanceof UnaryPlus) {
            $negative = $negative !== $value instanceof UnaryMinus;
            $value = $value->expr;
        }

        if (!$value instanceof LNumber) {
            return null;
        }

        return $negative ? -$value->value : $value->value;
    }

    /**
     * The argument passed by one of the names, compared as PHP does, case
     * included.
     *
     * @param array<Arg>   $args
     * @param list<string> $names
     */
    private static function namedArg(array $args, array $names): ?Arg
    {
        foreach ($args as $arg) {
            if (null !== $arg->name && \in_array($arg->name->toString(), $names, true)) {
                return $arg;
            }
        }

        return null;
    }

    /**
     * @param list<PatternOccurrence|PendingPattern<Node>|PendingReplacement<Expr>> $found
     */
    private function extractPatternFromValue(Expr $value, PatternFunction $patternFunction, string $file, string $content, array &$found): void
    {
        // preg_replace(['/a/', '/b/'], ...) and preg_replace_callback_array(['/a/' => $fn])
        // hold several patterns in one argument.
        if ($value instanceof Array_) {
            $this->extractPatternsFromArray($value, $patternFunction, $file, $content, $found);

            return;
        }

        $this->readArgument($value, $patternFunction, $file, $content, $found);
    }

    /**
     * Each item of an array literal is a pattern argument of its own. A
     * spread may hold any number of patterns, and nothing is known of it.
     *
     * @param list<PatternOccurrence|PendingPattern<Node>|PendingReplacement<Expr>> $found
     */
    private function extractPatternsFromArray(Array_ $array, PatternFunction $patternFunction, string $file, string $content, array &$found): void
    {
        $useKeys = $patternFunction->keysArePatterns;
        if ($useKeys && null !== $patternFunction->replacementIndex) {
            // A key that is a string selects the keys, no key or an int key
            // the values.
            $first = $array->items[0] ?? null;
            $useKeys = null !== $first && null !== $first->key && $this->isStringKey($first->key);
        }

        foreach ($array->items as $item) {
            if (null === $item) {
                continue;
            }

            if ($item->unpack) {
                $found[] = self::held($item, $patternFunction, ArgumentState::Opaque->value);

                continue;
            }

            $expr = $useKeys ? $item->key : $item->value;
            if (null !== $expr) {
                $this->readArgument($expr, $patternFunction, $file, $content, $found);
            }
        }
    }

    /**
     * Whether an array key is a string once PHP stores it: an int literal or
     * a numeric string is not; a key that is no literal is taken for one.
     */
    private function isStringKey(Expr $key): bool
    {
        // An int, a float, true or false, signed or not: PHP stores an int.
        while ($key instanceof UnaryMinus || $key instanceof UnaryPlus) {
            $key = $key->expr;
        }

        if ($key instanceof LNumber || $key instanceof DNumber) {
            return false;
        }

        if ($key instanceof ConstFetch && \in_array($key->name->toLowerString(), ['true', 'false'], true)) {
            return false;
        }

        $value = $this->extractStringValue($key);

        return null === $value || PatternFunction::isStringKey($value);
    }

    /**
     * A pattern argument held at its node, an expression or the item of an
     * array, with the state the call site gives it, if any.
     *
     * @param bool $unsure whether the call reads the pattern with modifiers known at run time only
     *
     * @return PendingPattern<Node>
     */
    private static function held(Node $place, PatternFunction $function, ?string $state = null, bool $unsure = false): PendingPattern
    {
        return new PendingPattern($place, $function, $state, $unsure);
    }

    /**
     * One pattern argument: its pattern when a literal gives it, and the
     * argument itself, held for what the file says of it. A literal is an
     * argument too, held as one that is settled.
     *
     * @param list<PatternOccurrence|PendingPattern<Node>|PendingReplacement<Expr>> $found
     */
    private function readArgument(Expr $expr, PatternFunction $patternFunction, string $file, string $content, array &$found): void
    {
        $read = $this->extractPatternFromExpr($expr, $patternFunction, $file, $content);
        if (null !== $read) {
            $found[] = $read;
        }

        if (!$read instanceof PendingPattern) {
            $found[] = self::held($expr, $patternFunction, ArgumentState::Constant->value);
        }
    }

    /**
     * A literal pattern is reported at the call, the empty string as no
     * pattern; any other argument is held until the file is read, for the
     * names it may go through.
     *
     * @return PatternOccurrence|PendingPattern<Node>|null
     */
    private function extractPatternFromExpr(Expr $expr, PatternFunction $patternFunction, string $file, string $content): PatternOccurrence|PendingPattern|null
    {
        $pattern = $this->extractStringValue($expr);
        if (null === $pattern) {
            return self::held($expr, $patternFunction);
        }

        if ('' === $pattern) {
            return null;
        }

        $offset = $this->normalizeOffset($expr->getStartFilePos());

        return new PatternOccurrence(
            $pattern.$patternFunction->patternSuffix,
            $file,
            $expr->getStartLine(),
            $patternFunction->source(),
            column: null !== $offset ? PendingPattern::column($content, $offset) : null,
            fileOffset: $offset,
            everyMatch: $patternFunction->everyMatch,
            use: $patternFunction->use,
        );
    }

    private function extractStringValue(Expr $expr): ?string
    {
        if ($expr instanceof String_) {
            return $expr->value;
        }

        if ($expr instanceof Concat) {
            $left = $this->extractStringValue($expr->left);
            $right = $this->extractStringValue($expr->right);

            if (null === $left || null === $right) {
                return null;
            }

            return $left.$right;
        }

        return null;
    }

    private function normalizeOffset(?int $offset): ?int
    {
        if (null === $offset || $offset < 0) {
            return null;
        }

        return $offset;
    }

    /**
     * @param list<PatternOccurrence>  $occurrences
     * @param array<PatternOccurrence> $items
     *
     * @param-out list<PatternOccurrence> $occurrences
     */
    private function appendOccurrences(array &$occurrences, array $items): void
    {
        foreach ($items as $item) {
            $occurrences[] = $item;
        }
    }
}
