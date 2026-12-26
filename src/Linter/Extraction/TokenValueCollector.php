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

use PHPRegex\Parser\Text\Ascii;

/**
 * Reads, from the tokens of a file, what it proves about its constants,
 * properties and local variables, for InFileValueResolver; and turns a
 * range of tokens into the form that class reads.
 *
 * The token strategy hands it every token in order. It tracks the class
 * bodies and the function bodies the token is in (a closure and an arrow
 * function are bodies of their own; the "use" list of a closure belongs to
 * the body around it), the declarations, and every way a variable or a
 * property may be written. It reads what AstValueCollector reads from a
 * syntax tree, so both strategies prove the same values.
 *
 * @internal
 */
final class TokenValueCollector
{
    /**
     * The tokens visit() acts on: a caller may skip the others.
     */
    public const READ = [
        '$' => true, '=' => true, '(' => true, \T_DOLLAR_OPEN_CURLY_BRACES => true,
        \T_CLASS => true, \T_INTERFACE => true, \T_TRAIT => true, \T_ENUM => true,
        \T_FUNCTION => true, \T_FN => true, \T_CONST => true, \T_GLOBAL => true, \T_STATIC => true,
        \T_CATCH => true, \T_UNSET => true, \T_FOREACH => true, \T_INC => true, \T_DEC => true,
        \T_FOR => true, \T_WHILE => true, \T_DO => true, \T_GOTO => true, \T_YIELD => true, \T_NEW => true,
        \T_ATTRIBUTE => true, \T_EVAL => true, \T_INCLUDE => true, \T_INCLUDE_ONCE => true, \T_REQUIRE => true, \T_REQUIRE_ONCE => true,
        \T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG => true, \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG => true,
        \T_PLUS_EQUAL => true, \T_MINUS_EQUAL => true, \T_MUL_EQUAL => true, \T_DIV_EQUAL => true,
        \T_CONCAT_EQUAL => true, \T_MOD_EQUAL => true, \T_AND_EQUAL => true, \T_OR_EQUAL => true,
        \T_XOR_EQUAL => true, \T_SL_EQUAL => true, \T_SR_EQUAL => true, \T_POW_EQUAL => true, \T_COALESCE_EQUAL => true,
        '{' => true, \T_IF => true, \T_SWITCH => true, \T_DECLARE => true,
        \T_BOOLEAN_AND => true, \T_BOOLEAN_OR => true, \T_LOGICAL_AND => true, \T_LOGICAL_OR => true,
    ] + self::ENDS_ALTERNATIVE_BLOCK;

    /**
     * Keywords whose parenthesis opens no argument list.
     */
    public const NOT_CALLS = [
        \T_IF, \T_ELSEIF, \T_WHILE, \T_FOR, \T_FOREACH, \T_SWITCH, \T_CATCH, \T_DECLARE,
        \T_FUNCTION, \T_FN, \T_USE, \T_MATCH, \T_LIST, \T_ISSET, \T_EMPTY, \T_UNSET, \T_EXIT, \T_EVAL,
    ];

    /**
     * The statements that only leave the block they stand in.
     */
    private const LEAVES = [\T_RETURN, \T_THROW, \T_CONTINUE, \T_BREAK, \T_EXIT];

    /**
     * What ends the list of statements an "if" stands in, beside the "}"
     * of its block: the next label of a switch, the closing keyword of the
     * structure of the alternative syntax around it, the next namespace.
     * Its "else:" and "elseif (...):" end it too.
     */
    private const ENDS_A_LIST = [
        \T_CASE, \T_DEFAULT, \T_ENDIF, \T_ENDWHILE, \T_ENDFOR, \T_ENDFOREACH, \T_ENDSWITCH, \T_ENDDECLARE, \T_NAMESPACE,
    ];

    /**
     * The structures the alternative syntax writes with a ":" after their
     * head.
     */
    private const ALTERNATIVE_STRUCTURES = [\T_IF, \T_WHILE, \T_FOR, \T_FOREACH, \T_SWITCH, \T_DECLARE];

    /**
     * The keywords that close a block of the alternative syntax, "if
     * (...):" up to its "endif".
     */
    private const ENDS_ALTERNATIVE_BLOCK = [
        \T_ENDIF => true, \T_ENDWHILE => true, \T_ENDFOR => true, \T_ENDFOREACH => true, \T_ENDSWITCH => true, \T_ENDDECLARE => true,
    ];

    /**
     * The tokens of READ that declare, as opposed to those that write.
     */
    private const DECLARES = [
        '(' => true, \T_CLASS => true, \T_INTERFACE => true, \T_TRAIT => true, \T_ENUM => true,
        \T_FUNCTION => true, \T_FN => true, \T_CONST => true,
    ];

    private const MODIFIERS = [\T_PUBLIC, \T_PROTECTED, \T_PRIVATE, \T_STATIC, \T_FINAL, \T_ABSTRACT, \T_READONLY, \T_VAR];

    /**
     * The operators that bind looser than "." and tighter than "??": with
     * one between its operands, an expression is no concatenation,
     * whatever it joins, and no value the file proves. A ":" no "?" opens
     * is one of them.
     */
    private const LOOSER_THAN_CONCATENATION = [
        ':' => true, '<' => true, '>' => true, '|' => true, '^' => true,
        \T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG => true, \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG => true,
        \T_IS_SMALLER_OR_EQUAL => true, \T_IS_GREATER_OR_EQUAL => true, \T_SPACESHIP => true,
        \T_IS_EQUAL => true, \T_IS_NOT_EQUAL => true, \T_IS_IDENTICAL => true, \T_IS_NOT_IDENTICAL => true,
        \T_BOOLEAN_AND => true, \T_BOOLEAN_OR => true,
    ];

    /**
     * "and", "or" and "xor" bind looser than everything, an assignment
     * included.
     */
    private const LOOSEST = [\T_LOGICAL_AND => true, \T_LOGICAL_OR => true, \T_LOGICAL_XOR => true];

    /**
     * The tokens that take what follows them as their own operand, up to
     * an operator of LOOSEST: an assignment and its value, print, yield,
     * throw, include and require.
     */
    private const TAKES_THE_REST = [
        '=' => true,
        \T_PLUS_EQUAL => true, \T_MINUS_EQUAL => true, \T_MUL_EQUAL => true, \T_DIV_EQUAL => true,
        \T_CONCAT_EQUAL => true, \T_MOD_EQUAL => true, \T_AND_EQUAL => true, \T_OR_EQUAL => true,
        \T_XOR_EQUAL => true, \T_SL_EQUAL => true, \T_SR_EQUAL => true, \T_POW_EQUAL => true, \T_COALESCE_EQUAL => true,
        \T_PRINT => true, \T_YIELD => true, \T_YIELD_FROM => true, \T_THROW => true,
        \T_INCLUDE => true, \T_INCLUDE_ONCE => true, \T_REQUIRE => true, \T_REQUIRE_ONCE => true,
    ];

    private readonly InFileValueResolver $values;

    private readonly TokenConditions $conditions;

    /**
     * @var array<int, int> token => the rank, among the ends of the lists, of the list a rest was read through it
     */
    private array $inList = [];

    /**
     * @var list<int|null> the last byte of each list a rest was read from; null for one the file leaves open
     */
    private array $listEnds = [];

    /**
     * The bodies the current token may be in: a class (its lowercase name,
     * null for a trait or an anonymous class) or a function (its scope,
     * whether it is a closure or an arrow function, which Closure::bind()
     * may give another class, the functions the call it is written in may
     * reach when PHP's own only calls it, and whether it returns by
     * reference).
     *
     * @var list<array{class: true, id: string|null, parent: string|null, ranges: list<array{int, int}>, end: int}|array{class: false, id: int, ranges: list<array{int, int}>, end: int, bound: bool, held: list<string>|null, reference: bool}>
     */
    private array $stack = [];

    /**
     * @var array<int, list<string>> the "function" or "fn" of each closure written as an argument of a call to a
     *                               function of PHP that calls it and lets it go => the lowercase functions
     *                               the call may reach
     */
    private array $heldClosures = [];

    private int $nextScope = 0;

    /**
     * Whether any write may matter: none does when the pattern arguments
     * name no variable and no property.
     */
    private readonly bool $watchesWrites;

    /**
     * @var array<int, int> the opening index of each closing bracket
     */
    private array $openers;

    /**
     * @var array<int, true> the first token of each argument a call reads its pattern from
     */
    private array $patternArguments = [];

    /**
     * @var array<int, true> the "const" tokens of class bodies
     */
    private array $memberConstants = [];

    /**
     * @var list<int>|null the offset of each newline, read on demand
     */
    private ?array $newlines = null;

    /**
     * @var array{int, int, int}|null the tokens the last "for" met runs after each turn of its body, from its
     *                                second ";" to its ")", and where its loop ends
     */
    private ?array $step = null;

    /**
     * Where the last attribute group met ends: what it holds runs when
     * the attribute is read, not where it stands.
     */
    private int $attributeEnd = -1;

    /**
     * How many ternaries, "?:" and "??" hold the expression being read.
     */
    private int $alternatives = 0;

    /**
     * @var array{int, int}|null the parentheses of the head of the last "for" met
     */
    private ?array $forHead = null;

    /**
     * @var array<int, int> function body, or the file level => where the block the last token read of it stands
     *                      in ends: a branch, a loop, a try, whose statements may not run
     */
    private array $nestedUntil = [];

    /**
     * @var array<int, int> function body, or the file level => the blocks of the alternative syntax open among
     *                      its statements
     */
    private array $alternativeBlocks = [];

    /**
     * @var list<array{int, int}> the braces open where the last token read stands, each with its closing one,
     *                            from the outermost
     */
    private array $openBraces = [];

    /**
     * @var array<int, true> the braces that open the body of a switch, whose cases may be entered past a statement
     */
    private array $switchBraces = [];

    /**
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array<int, int>                            $offsets           the byte offset of each token
     * @param array<int, int>                            $closers           the closing index of each bracket
     * @param array<string, true>                        $watchedVariables  the variables ("$re") whose writes
     *                                                                      matter: only those a pattern argument
     *                                                                      names can change a pattern
     * @param bool                                       $watchesProperties whether a pattern argument names a
     *                                                                      property
     * @param TokenConditions|null                       $conditions        those of the same tokens, when they are
     *                                                                      read already
     * @param array<int, true>                           $tooDeep           the brackets that nest too deep for a
     *                                                                      value written with one to be read
     */
    public function __construct(
        private readonly array $tokens,
        private readonly array $offsets,
        private readonly array $closers,
        private readonly string $content,
        private readonly array $watchedVariables,
        private readonly bool $watchesProperties,
        ?TokenConditions $conditions = null,
        private readonly array $tooDeep = [],
    ) {
        $this->values = new InFileValueResolver();
        $this->conditions = $conditions ?? new TokenConditions($tokens, $closers);
        $this->openers = $this->conditions->openers();
        $this->watchesWrites = $watchesProperties || [] !== $watchedVariables;
    }

    public function values(): InFileValueResolver
    {
        return $this->values;
    }

    /**
     * Say that the argument whose value starts at the index carries the
     * pattern of its call: a variable passed there is read, not written.
     */
    public function markPatternArgument(int $index): void
    {
        $first = $this->next($index);
        if (null !== $first) {
            $this->patternArguments[$first] = true;
        }
    }

    /**
     * Read the token at the index, one of READ; the tokens are handed over
     * in order, the others left out: they declare and write nothing. A body
     * left behind is dropped at the next token read: no lookup counts on
     * it, it holds no later token.
     */
    public function visit(int $index, NameResolutionContext $context): void
    {
        $token = $this->tokens[$index];
        $id = \is_array($token) ? $token[0] : $token;

        while ([] !== $this->stack && $this->stack[\count($this->stack) - 1]['end'] < $index) {
            array_pop($this->stack);
        }

        // A write changes no pattern when no pattern argument names what it
        // writes: only the declarations are read then. A keyword after "::"
        // or "->" is a member name: Fixer::function($re) calls a method.
        $previous = \is_array($token) ? $this->previous($index - 1) : null;
        if ((!$this->watchesWrites && !isset(self::DECLARES[$id])) || (null !== $previous && PhpTokens::isObjectOrStaticOperator($this->tokens[$previous]))) {
            return;
        }

        switch ($id) {
            case \T_IF:
                $this->nest($index, $id);
                $this->ifGuards($index, $context);

                break;
            case \T_BOOLEAN_AND:
            case \T_BOOLEAN_OR:
            case \T_LOGICAL_AND:
            case \T_LOGICAL_OR:
                $this->operandGuards($index, $context);

                break;
            case '{':
            case \T_SWITCH:
            case \T_DECLARE:
            case \T_ENDIF:
            case \T_ENDWHILE:
            case \T_ENDFOR:
            case \T_ENDFOREACH:
            case \T_ENDSWITCH:
            case \T_ENDDECLARE:
                $this->openBrace($index, $id);
                $this->nest($index, $id);

                break;
            case '$':
                // $$name, ${'name'}: any variable of the body.
                $this->bailScope($index);

                break;
            case \T_DOLLAR_OPEN_CURLY_BRACES:
                // "${name}" names its variable; "${'na' . 'me'}" any
                // variable of the body.
                $name = $this->tokens[$index + 1] ?? null;
                if (!\is_array($name) || \T_STRING_VARNAME !== $name[0]) {
                    $this->bailScope($index);
                }

                break;
            case '=':
                $this->assignment($index, $context);

                break;
            case '(':
                $this->call($index, $context);

                break;
            case \T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG:
            case \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG:
                $this->reference($index);

                break;
            case \T_CLASS:
            case \T_INTERFACE:
            case \T_TRAIT:
            case \T_ENUM:
                $this->enterClass($index, $context);

                break;
            case \T_FUNCTION:
                $this->enterFunction($index, $context);

                break;
            case \T_FN:
                $this->enterArrowFunction($index);

                break;
            case \T_CONST:
                if (!isset($this->memberConstants[$index])) {
                    $this->globalConstants($index, $context);
                }

                break;
            case \T_GLOBAL:
                $this->globals($index);

                break;
            case \T_STATIC:
                $this->staticVariables($index);

                break;
            case \T_CATCH:
                $this->catchVariable($index);

                break;
            case \T_UNSET:
                $this->unsetTargets($index);

                break;
            case \T_FOREACH:
                $this->nest($index, $id);
                $this->loop($index, $this->foreachTargets($index, $context));

                break;
            case \T_FOR:
            case \T_WHILE:
                $this->nest($index, $id);
                $this->loop($index);

                break;
            case \T_DO:
                $this->loop($index);

                break;
            case \T_YIELD:
                $this->yielded($index);

                break;
            case \T_GOTO:
                // Anything in the body may run again after anything else.
                $scope = $this->scopeAt($index);
                if (null !== $scope) {
                    $this->values->jumps($scope);
                }

                break;
            case \T_INC:
            case \T_DEC:
                $this->increment($index);

                break;
            case \T_NEW:
                // "new Kernel" runs a constructor as "new Kernel()" does,
                // whose parenthesis says so itself.
                if ($index > $this->attributeEnd && InFileValueResolver::FILE === $this->scopeAt($index) && !$this->takesArguments($index)) {
                    $this->values->call($this->offsets[$index]);
                }

                break;
            case \T_ATTRIBUTE:
                $this->attributeEnd = $this->closers[$index] ?? $index;

                break;
            case \T_EVAL:
            case \T_INCLUDE:
            case \T_INCLUDE_ONCE:
            case \T_REQUIRE:
            case \T_REQUIRE_ONCE:
                // Code the file does not show runs in the body; h(include: 1)
                // only names an argument.
                $next = $this->next($index + 1);
                if (null === $next || ':' !== $this->tokens[$next]) {
                    $this->bailScope($index);
                }

                break;
            default:
                // The compound assignments left in READ: .=, +=, ??=, ...
                $this->writeBackward($previous, $this->scopeAt($index));
        }
    }

    /**
     * The expression of the tokens in [$start, $end) as InFileValueResolver
     * reads it, placed where php-parser places it: a concatenation at its
     * first token, its parenthesis included; a parenthesised expression at
     * the expression. The operators are read from the loosest: a ternary,
     * then "??", then ".".
     */
    public function expression(int $start, int $end, NameResolutionContext $context): ValueExpr
    {
        $bounds = $this->bounds($start, $end);
        if (null === $bounds) {
            return ValueExpr::unknown();
        }

        [$first, $last] = $bounds;
        $question = null;
        $coalesce = null;
        $looser = false;
        $operands = [];
        $operandStart = $first;
        // Whether a token met takes the rest as its operand: no operator
        // after it joins operands of this expression.
        $taken = false;
        // A string holds an operator only in the "{$" and "${" it
        // interpolates.
        for ($i = $first; $i <= $last; $i++) {
            $token = $this->tokens[$i];
            $id = \is_array($token) ? $token[0] : $token;
            if (PhpTokens::opensNesting($token)) {
                if (isset($this->tooDeep[$i])) {
                    return ValueExpr::unknown();
                }

                $i = $this->closers[$i] ?? $last;
            } elseif (\T_FN === $id) {
                // The body of an arrow function runs to the end.
                break;
            } elseif (\T_FUNCTION === $id) {
                $i = $this->signatureEnd($i) ?? $last;
            } elseif (isset(self::LOOSEST[$id])) {
                return ValueExpr::unknown();
            } elseif ($taken) {
                continue;
            } elseif ('?' === $token) {
                $question ??= $i;
            } elseif (\T_COALESCE === $id) {
                $coalesce ??= $i;
            } elseif ('.' === $token) {
                $operands[] = [$operandStart, $i];
                $operandStart = $i + 1;
            } elseif (isset(self::TAKES_THE_REST[$id])) {
                $taken = true;
            } elseif (isset(self::LOOSER_THAN_CONCATENATION[$id]) || (\is_array($token) && '|>' === $token[1])) {
                $looser = true;
            }
        }

        $offset = $this->offsets[$first];
        $alternative = $question ?? $coalesce;
        if (null !== $alternative) {
            // Each level reads what is left of the expression again.
            if ($this->alternatives >= InFileValueResolver::MAX_NESTED_ALTERNATIVES) {
                return ValueExpr::unknown();
            }

            $this->alternatives++;

            try {
                // "A ?? B ?? C" is "A ?? (B ?? C)".
                return null !== $question
                    ? $this->ternary($first, $question, $last, $context)
                    : ValueExpr::fallback($this->expression($first, $alternative, $context), $this->expression($alternative + 1, $last + 1, $context), true, $offset, $this->lineAt($offset));
            } finally {
                $this->alternatives--;
            }
        }

        // A comparison, a logical operator: the "." joins operands of
        // theirs, and the whole is no concatenation.
        if ($looser) {
            return ValueExpr::unknown();
        }

        if ([] === $operands) {
            return $this->operand($first, $last, $context);
        }

        // Two literals are folded where the value is resolved, at the
        // start of the concatenation.
        $operands[] = [$operandStart, $last + 1];
        $parts = [];
        foreach ($operands as [$from, $to]) {
            $parts[] = $this->expression($from, $to, $context);
        }

        return ValueExpr::concat($parts, $offset, $this->lineAt($offset));
    }

    /**
     * The ternary of [$first, $last] whose "?" is at $question: the set of
     * its two arms, whatever its condition; or, short, "A ?: B". The ":"
     * is the first one no "?" of the arm between them opens.
     */
    private function ternary(int $first, int $question, int $last, NameResolutionContext $context): ValueExpr
    {
        $colon = null;
        $nested = 0;
        for ($i = $question + 1; $i <= $last; $i++) {
            $token = $this->tokens[$i];
            if (PhpTokens::opensNesting($token)) {
                $i = $this->closers[$i] ?? $last;
            } elseif ($this->is($i, \T_FN, \T_FUNCTION)) {
                $i = $this->signatureEnd($i) ?? $last;
            } elseif ('?' === $token) {
                $nested++;
            } elseif (':' === $token && 0 === $nested--) {
                $colon = $i;

                break;
            }
        }

        if (null === $colon) {
            return ValueExpr::unknown();
        }

        // PHP 8 refuses a ternary written after the ":" of another
        // without parentheses, and PHP 7 reads the two from the left:
        // only "A ?: B ?: C" means the same both ways.
        $short = null === $this->next($question + 1, $colon);
        for ($i = $colon + 1; $i <= $last; $i++) {
            $token = $this->tokens[$i];
            $id = \is_array($token) ? $token[0] : $token;
            if (PhpTokens::opensNesting($token)) {
                $i = $this->closers[$i] ?? $last;
            } elseif (\T_FN === $id || isset(self::TAKES_THE_REST[$id])) {
                // What follows is the operand of that token.
                break;
            } elseif (\T_FUNCTION === $id) {
                $i = $this->signatureEnd($i) ?? $last;
            } elseif ('?' === $token && (!$short || ':' !== $this->tokens[$this->next($i + 1) ?? $i])) {
                return ValueExpr::unknown();
            }
        }

        $offset = $this->offsets[$first];
        $otherwise = $this->expression($colon + 1, $last + 1, $context);
        if ($short) {
            return ValueExpr::fallback($this->expression($first, $question, $context), $otherwise, false, $offset, $this->lineAt($offset));
        }

        // The arm a literal true or false takes on every run.
        $taken = $this->literalCondition($first, $question, $context);
        if (null !== $taken) {
            return $taken ? $this->expression($question + 1, $colon, $context) : $otherwise;
        }

        return ValueExpr::setOf([$this->expression($question + 1, $colon, $context), $otherwise], $offset, $this->lineAt($offset));
    }

    /**
     * The value of the condition written in [$first, $end), when it is the
     * literal true or false, in any number of parentheses. Null for any
     * other condition.
     */
    private function literalCondition(int $first, int $end, NameResolutionContext $context): ?bool
    {
        $start = $this->next($first, $end);
        $last = null === $start ? null : $this->previous($end - 1, $start);
        while (null !== $start && null !== $last && '(' === $this->tokens[$start] && ($this->closers[$start] ?? null) === $last) {
            $start = $this->next($start + 1, $last);
            $last = null === $start ? null : $this->previous($last - 1, $start);
        }

        if (null === $start || $start !== $last || !$this->is($start, \T_STRING, \T_NAME_FULLY_QUALIFIED, \T_NAME_RELATIVE)) {
            return null;
        }

        $token = $this->tokens[$start];

        return match (\is_array($token) ? $context->keyword($token[1]) : null) {
            'true' => true,
            'false' => false,
            default => null,
        };
    }

    /**
     * What a brace, or the keyword of a control structure, does to the
     * statements of the function body it stands in, or of the file: a
     * block that is no statement of its own, the body of a branch, of a
     * loop or of a try, holds statements that may not run, up to its
     * closing brace, and so does a block of the alternative syntax, up to
     * its closing keyword. The brace of the body itself, the braces of a
     * namespace and a block standing among the statements run with them.
     */
    private function nest(int $index, int|string $id): void
    {
        if (\T_FOR === $id) {
            $open = $this->next($index + 1);
            $this->forHead = null !== $open && '(' === $this->tokens[$open] ? [$open, $this->closers[$open] ?? \PHP_INT_MAX] : null;
        }

        // A class body holds no statement.
        $body = $this->bodyAt($index);
        $scope = null === $body ? InFileValueResolver::FILE : ($body['class'] ? null : $body['id']);
        if (null === $scope) {
            return;
        }

        if ('{' === $id) {
            $before = $this->previous($index - 1);
            if ($index > ($this->nestedUntil[$scope] ?? -1) && $index !== ($body['ranges'][1][0] ?? null) && (null === $before || (!$this->endsStatement($before) && !$this->namesNamespace($before)))) {
                $this->nestedUntil[$scope] = $this->closers[$index] ?? \PHP_INT_MAX;
            }

            return;
        }

        // Counted in a nested block too: the brace around one does not
        // delimit its statements.
        if (isset(self::ENDS_ALTERNATIVE_BLOCK[$id])) {
            $this->alternativeBlocks[$scope] = ($this->alternativeBlocks[$scope] ?? 0) - 1;

            return;
        }

        $after = $this->afterCondition($index);
        if (null !== $after && ':' === $this->tokens[$after]) {
            $this->alternativeBlocks[$scope] = ($this->alternativeBlocks[$scope] ?? 0) + 1;
        }
    }

    /**
     * Whether the token ends a statement, or opens the block or the PHP
     * code the next one starts: what follows it is a statement. So is
     * what follows the ":" of a label.
     */
    private function endsStatement(int $index): bool
    {
        if (\in_array($this->tokens[$index], [';', '{', '}'], true) || $this->is($index, \T_OPEN_TAG)) {
            return true;
        }

        $label = ':' === $this->tokens[$index] ? $this->previous($index - 1) : null;
        $before = null === $label || !$this->is($label, \T_STRING) ? null : $this->previous($label - 1);

        return null !== $before && (\in_array($this->tokens[$before], [';', '{', '}'], true) || $this->is($before, \T_OPEN_TAG));
    }

    /**
     * Whether the token is the name of "namespace Name {", whose braces
     * hold the statements of the file.
     */
    private function namesNamespace(int $index): bool
    {
        $before = $this->previous($index - 1);

        return null !== PhpTokens::name($this->tokens[$index]) && null !== $before && $this->is($before, \T_NAMESPACE);
    }

    /**
     * Keeps the brace among those open, and the one a switch opens its
     * body with apart.
     */
    private function openBrace(int $index, int|string $id): void
    {
        if ('{' === $id) {
            $this->openBraces[] = [$index, $this->closers[$index] ?? \PHP_INT_MAX];
        } elseif (\T_SWITCH === $id) {
            $body = $this->afterCondition($index);
            if (null !== $body && '{' === $this->tokens[$body]) {
                $this->switchBraces[$body] = true;
            }
        }
    }

    /**
     * Where the block of braces ends, as a byte offset, that the
     * assignment whose target is at $target and whose value ends before
     * $end stands in as a statement: every path to what follows it in the
     * block runs it. Null when it stands in none, in the body of a
     * switch, or in a control structure of the alternative syntax, whose
     * statements no brace delimits.
     */
    private function blockEnd(int $target, int $end): ?int
    {
        $body = $this->bodyAt($target);
        $scope = null === $body ? InFileValueResolver::FILE : ($body['class'] ? null : $body['id']);
        $before = $this->previous($target - 1);
        if (null === $scope || 0 !== ($this->alternativeBlocks[$scope] ?? 0) || null === $before || !$this->endsStatement($before)
            || !isset($this->tokens[$end]) || (';' !== $this->tokens[$end] && !$this->is($end, \T_CLOSE_TAG))
            || (null !== $this->forHead && $target > $this->forHead[0] && $target < $this->forHead[1])) {
            return null;
        }

        while ([] !== $this->openBraces && $this->openBraces[\count($this->openBraces) - 1][1] < $target) {
            array_pop($this->openBraces);
        }

        $brace = $this->openBraces[\count($this->openBraces) - 1] ?? null;

        return null === $brace || isset($this->switchBraces[$brace[0]]) ? null : $this->offsets[$brace[1]] ?? null;
    }

    /**
     * Whether the assignment whose target is at $target and whose value
     * ends before $end stands as a statement of its function body
     * itself, or of the file, in no branch, no loop and no larger
     * expression: every path to what follows it runs it.
     */
    private function standsAmongStatements(int $target, int $end): bool
    {
        // The statements of a function follow the brace of its body: an
        // arrow function has none.
        $body = $this->bodyAt($target);
        $scope = null === $body ? InFileValueResolver::FILE : ($body['class'] ? null : $body['id']);
        if (null === $scope || (null !== $body && $target < ($body['ranges'][1][0] ?? \PHP_INT_MAX))
            || $target <= ($this->nestedUntil[$scope] ?? -1) || 0 !== ($this->alternativeBlocks[$scope] ?? 0)) {
            return false;
        }

        // "for (; $a = [...];)": no statement, between two ";".
        if (null !== $this->forHead && $target > $this->forHead[0] && $target < $this->forHead[1]) {
            return false;
        }

        $before = $this->previous($target - 1);

        return null !== $before && $this->endsStatement($before)
            && isset($this->tokens[$end]) && (';' === $this->tokens[$end] || $this->is($end, \T_CLOSE_TAG));
    }

    /**
     * @return array{int, int}|null
     */
    private function bounds(int $start, int $end): ?array
    {
        return PhpTokens::bounds($this->tokens, $start, $end, $this->closers);
    }

    /**
     * The function whose body holds the token, or the class whose body
     * does, whichever is the innermost; null at file scope.
     *
     * @return array{class: true, id: string|null, parent: string|null, ranges: list<array{int, int}>, end: int}|array{class: false, id: int, ranges: list<array{int, int}>, end: int, bound: bool, held: list<string>|null, reference: bool}|null
     */
    private function bodyAt(int $index): ?array
    {
        for ($i = \count($this->stack) - 1; $i >= 0; $i--) {
            if (self::contains($this->stack[$i]['ranges'], $index)) {
                return $this->stack[$i];
            }
        }

        return null;
    }

    /**
     * Whether the token is in a closure or an arrow function, which
     * Closure::bind() may give another class and another $this.
     */
    private function isBoundAt(int $index): bool
    {
        $body = $this->bodyAt($index);

        return null !== $body && !$body['class'] && $body['bound'];
    }

    /**
     * The function body the token is in, or the file level; null directly
     * in a class body.
     */
    private function scopeAt(int $index): ?int
    {
        for ($i = \count($this->stack) - 1; $i >= 0; $i--) {
            $entry = $this->stack[$i];
            if (!self::contains($entry['ranges'], $index)) {
                continue;
            }

            return $entry['class'] ? null : $entry['id'];
        }

        return InFileValueResolver::FILE;
    }

    /**
     * The functions the call of each closure around the token may reach,
     * from the innermost, up to the body that is no closure; null when
     * one of them is written in no call of a function of PHP that only
     * calls its closure: some code may bind it.
     *
     * @return list<list<string>>|null
     */
    private function callsAround(int $index): ?array
    {
        $calls = [];
        for ($i = \count($this->stack) - 1; $i >= 0; $i--) {
            $entry = $this->stack[$i];
            if (!self::contains($entry['ranges'], $index)) {
                continue;
            }

            if ($entry['class'] || !$entry['bound']) {
                break;
            }

            if (null === $entry['held']) {
                return null;
            }

            $calls[] = $entry['held'];
        }

        return $calls;
    }

    /**
     * The lowercase name of the class whose body holds the token; null in
     * a trait, an anonymous class, or out of any class.
     */
    private function classAt(int $index, bool $parent = false): ?string
    {
        for ($i = \count($this->stack) - 1; $i >= 0; $i--) {
            $entry = $this->stack[$i];
            if ($entry['class'] && self::contains($entry['ranges'], $index)) {
                return $parent ? $entry['parent'] : $entry['id'];
            }
        }

        return null;
    }

    /**
     * One operand, [$first, $last] trimmed: a literal, a string that
     * interpolates, a heredoc, a constant, a variable, $this->name, an
     * array, a number, a match or a call to preg_quote(), sprintf(),
     * implode() or join().
     */
    private function operand(int $first, int $last, NameResolutionContext $context): ValueExpr
    {
        $token = $this->tokens[$first];
        if ($first === $last) {
            return $this->singleToken($first, $context);
        }

        if ('-' === $token || '+' === $token) {
            return $this->signedNumber($first, $last);
        }

        if (\is_array($token) && \T_START_HEREDOC === $token[0]) {
            return $this->heredoc($first, $last, $context);
        }

        // "/^{$part}$/", b"/^$part$/": the tokenizer gives the quotes of a
        // string that interpolates as tokens of their own.
        if (\is_string($token) && str_ends_with($token, '"') && '"' === $this->tokens[$last]) {
            $pieces = $this->interpolation($first + 1, $last, $context);
            if (null === $pieces) {
                return ValueExpr::unknown();
            }

            $parts = [];
            foreach ($pieces as $piece) {
                $parts[] = \is_array($piece) ? ValueExpr::literal(PhpStringLiteral::decodeInterpolated($piece[1]), $this->offsets[$piece[0]], $this->lineAt($this->offsets[$piece[0]])) : $piece;
            }

            return ValueExpr::concat($parts, $this->offsets[$first], $this->lineAt($this->offsets[$first]));
        }

        if (\is_array($token) && \T_MATCH === $token[0]) {
            return $this->arms($first, $last, $context);
        }

        if ('[' === $token && ($this->closers[$first] ?? null) === $last) {
            return $this->arrayOf($first, $last, $context);
        }

        // $map['word'], self::LIST[0]: an item of an array a variable or
        // a constant holds. An item of an item, or of a property, is not
        // followed.
        $opener = ']' === $this->tokens[$last] ? $this->openers[$last] ?? null : null;
        if (null !== $opener && $opener > $first) {
            $arrayLast = $this->previous($opener - 1, $first);
            if (null === $arrayLast || ']' === $this->tokens[$arrayLast] || null === $this->next($opener + 1, $last)) {
                return ValueExpr::unknown();
            }

            $array = $arrayLast === $first ? $this->singleToken($first, $context) : $this->operand($first, $arrayLast, $context);

            return \in_array($array->kind, [ValueExpr::VARIABLE, ValueExpr::CONSTANT, ValueExpr::CLASS_CONSTANT], true)
                ? ValueExpr::item($array, $this->key($opener + 1, $last, $context), $this->offsets[$first], $this->lineAt($this->offsets[$first]))
                : ValueExpr::unknown();
        }

        // (Kind::Re)->value, ((Kind::Re))->value: parentheses around the
        // operand, which PHP drops, and the "->value" that may follow them.
        if ('(' === $token && null !== ($closer = $this->closers[$first] ?? null) && $closer <= $last) {
            $innerFirst = $this->next($first + 1, $closer);
            if (null === $innerFirst) {
                return ValueExpr::unknown();
            }

            $innerLast = $this->previous($closer - 1, $innerFirst) ?? $innerFirst;

            if ($closer === $last) {
                return $this->operand($innerFirst, $innerLast, $context);
            }

            $arrow = $this->next($closer + 1);
            $value = null === $arrow ? null : $this->next($arrow + 1);
            if ($value !== $last || !$this->is($arrow, \T_OBJECT_OPERATOR) || 'value' !== PhpTokens::identifier($this->tokens[$last])) {
                return ValueExpr::unknown();
            }

            return ValueExpr::enumCaseValue($this->operand($innerFirst, $innerLast, $context));
        }

        // $first < $last: a significant token follows the first.
        $second = $this->next($first + 1) ?? $last;

        if (\is_array($token) && \T_ARRAY === $token[0] && '(' === $this->tokens[$second] && ($this->closers[$second] ?? null) === $last) {
            return $this->arrayOf($second, $last, $context);
        }

        // preg_quote($word, '/'): a function called by its name, the call
        // the whole operand.
        $function = PhpTokens::name($token);
        if (null !== $function && '(' === $this->tokens[$second] && ($this->closers[$second] ?? null) === $last) {
            return $this->callTo($function, $first, $second, $last, $context);
        }

        $third = $this->next($second + 1, $last + 1);
        if (null === $third) {
            return ValueExpr::unknown();
        }

        // Kind::Re->value: the backing value of an enum case, read as the
        // case's fetch and then named by its "->value".
        if ($third !== $last) {
            $arrow = $this->next($third + 1);
            $value = null === $arrow ? null : $this->next($arrow + 1);
            if ($value !== $last || !$this->is($arrow, \T_OBJECT_OPERATOR) || 'value' !== PhpTokens::identifier($this->tokens[$last])) {
                return ValueExpr::unknown();
            }

            return ValueExpr::enumCaseValue($this->operand($first, $third, $context));
        }

        $name = PhpTokens::identifier($this->tokens[$last]);
        if (null === $name) {
            return ValueExpr::unknown();
        }

        $operator = $this->tokens[$second];
        if (\is_array($operator) && \T_DOUBLE_COLON === $operator[0]) {
            $class = \is_array($token) && \T_STATIC === $token[0] ? 'static' : PhpTokens::name($token);

            return null === $class || 'class' === Ascii::lower($name) ? ValueExpr::unknown() : $this->classConstant($class, $name, $first, $context);
        }

        if (\is_array($token) && \T_VARIABLE === $token[0] && '$this' === $token[1] && \is_array($operator) && \T_OBJECT_OPERATOR === $operator[0]
            && !$this->isBoundAt($first)) {
            return ValueExpr::property($this->classAt($first), $name);
        }

        return ValueExpr::unknown();
    }

    private function singleToken(int $index, NameResolutionContext $context): ValueExpr
    {
        $token = $this->tokens[$index];
        if (!\is_array($token)) {
            return ValueExpr::unknown();
        }

        if (\T_CONSTANT_ENCAPSED_STRING === $token[0]) {
            return ValueExpr::literal(PhpTokens::stringValue($token[1]), $this->offsets[$index], $token[2]);
        }

        if (\T_LNUMBER === $token[0]) {
            return ValueExpr::nonString(PhpTokens::integerValue($token[1]));
        }

        if (\T_DNUMBER === $token[0]) {
            return ValueExpr::nonString();
        }

        if (\T_VARIABLE === $token[0]) {
            return '$this' === $token[1] ? ValueExpr::unknown() : ValueExpr::variable($this->scopeAt($index), substr($token[1], 1), $this->offsets[$index]);
        }

        $name = PhpTokens::name($token);
        if (null === $name) {
            return ValueExpr::unknown();
        }

        $keyword = $context->keyword($name);
        if ('true' === $keyword || 'false' === $keyword) {
            return ValueExpr::nonString();
        }

        if ('null' === $keyword) {
            return ValueExpr::unknown();
        }

        return ValueExpr::constant(array_map(ValueExpr::constantKey(...), $context->resolveConstant($name)), $name);
    }

    /**
     * The tokens in [$start, $end) that name an item of an array, between
     * the brackets of a read or before the "=>" of a literal. PHP casts a
     * key that is no string and no integer: true and false are 1 and 0,
     * null the empty string, a float its integer part.
     */
    private function key(int $start, int $end, NameResolutionContext $context): ValueExpr
    {
        $bounds = $this->bounds($start, $end);
        if (null === $bounds) {
            return ValueExpr::unknown();
        }

        [$first, $last] = $bounds;
        $token = $this->tokens[$first];
        $offset = $this->offsets[$first];
        $name = $first === $last ? PhpTokens::name($token) : null;
        $keyword = null === $name ? null : $context->keyword($name);
        if ('true' === $keyword || 'false' === $keyword) {
            return ValueExpr::castKey('true' === $keyword, $offset, $this->lineAt($offset));
        }

        if ('null' === $keyword) {
            return ValueExpr::castKey(null, $offset, $this->lineAt($offset));
        }

        $number = $this->is($first, \T_DNUMBER) || '-' === $token || '+' === $token ? $this->signed($first, $last) : null;
        $numberToken = null === $number ? null : $this->tokens[$number[0]];
        $float = \is_array($numberToken) && \T_DNUMBER === $numberToken[0] ? PhpTokens::floatValue($numberToken[1]) : null;

        return null === $number || null === $float
            ? $this->expression($start, $end, $context)
            : ValueExpr::castKey($number[1] ? -$float : $float, $offset, $this->lineAt($offset));
    }

    /**
     * -1, +2.5, - -3, -(3): a number under its signs, the parentheses PHP
     * drops around it left out. An integer keeps its value.
     */
    private function signedNumber(int $first, int $last): ValueExpr
    {
        $number = $this->signed($first, $last);
        if (null === $number) {
            return ValueExpr::unknown();
        }

        $token = $this->tokens[$number[0]];
        if (!\is_array($token) || \T_DNUMBER === $token[0]) {
            return ValueExpr::nonString();
        }

        $integer = PhpTokens::integerValue($token[1]);

        return ValueExpr::nonString($number[1] ? -$integer : $integer);
    }

    /**
     * The number of [$first, $last] under its signs, the parentheses PHP
     * drops around it left out: its token, and whether the signs make it
     * negative. Null when the tokens are no such number.
     *
     * @return array{int, bool}|null
     */
    private function signed(int $first, int $last): ?array
    {
        $negative = false;
        $index = $first;
        while (true) {
            $token = $this->tokens[$index];
            $wrapped = '(' === $token && ($this->closers[$index] ?? null) === $last;
            if ('-' !== $token && '+' !== $token && !$wrapped) {
                break;
            }

            $inner = $this->next($index + 1, $wrapped ? $last : $last + 1);
            if (null === $inner) {
                return null;
            }

            if ($wrapped) {
                $last = $this->previous($last - 1, $inner) ?? $inner;
            } else {
                $negative = $negative !== ('-' === $token);
            }

            $index = $inner;
        }

        return $index === $last && $this->is($index, \T_LNUMBER, \T_DNUMBER) ? [$index, $negative] : null;
    }

    /**
     * A call to a function by its name, from $first to $last, its
     * arguments opening at $open: preg_quote() is a quoted text, with the
     * delimiter its second argument gives, by position or by name, when
     * that is a string literal, and the text it is given when the call says
     * that much of its delimiter: one or none; sprintf(), implode() and
     * join() are read with their arguments, each given by its position. Any
     * other call is not followed.
     */
    private function callTo(string $function, int $first, int $open, int $last, NameResolutionContext $context): ValueExpr
    {
        $names = $context->functionNames($function);
        $name = $names[\count($names) - 1];
        $count = \count($this->tokens);
        $joins = isset(InFileValueResolver::JOINING[$name]);
        // preg_quote(...) is a closure, not a text.
        if ((InFileValueResolver::QUOTING !== $name && InFileValueResolver::FORMATTING !== $name && !$joins)
            || CallArguments::isPartialApplication($this->tokens, $open + 1, $count, $this->closers)) {
            return ValueExpr::unknown();
        }

        $offset = $this->offsets[$first];
        if (InFileValueResolver::QUOTING === $name) {
            $argument = CallArguments::find($this->tokens, $open + 1, $count, 1, ['delimiter'], $this->closers);
            $bounds = null === $argument ? null : $this->bounds($argument[0], $argument[1]);
            $given = null === $bounds ? null : $this->operand($bounds[0], $bounds[1], $context);
            $delimiter = null !== $given && ValueExpr::LITERAL === $given->kind ? $given->value : null;
            $written = null === $bounds ? null : CallArguments::soleName($this->tokens, $bounds[0], $bounds[1] + 1);
            $absent = null === $bounds
                ? false === CallArguments::given($this->tokens, $open + 1, $count, [1, 'delimiter'], $this->closers)
                : null !== $written && 'null' === $context->keyword($written);
            $text = $absent || null !== $delimiter ? CallArguments::find($this->tokens, $open + 1, $count, 0, ['str'], $this->closers) : null;

            return ValueExpr::quotedText($delimiter, $names, null === $text ? null : $this->expression($text[0], $text[1], $context), $offset, $this->lineAt($offset), $this->offsets[$last] + 1);
        }

        $arguments = [];
        foreach ($this->split($open + 1, $last) as [$from, $to]) {
            $value = $this->next($from, $to);
            // A trailing comma leaves an empty slot.
            if (null === $value) {
                continue;
            }

            // A spread or a named argument fills places the call does
            // not spell out.
            if ($this->is($value, \T_ELLIPSIS) || $value !== $this->argumentValue($from, $to)) {
                return ValueExpr::unknown();
            }

            $arguments[] = $this->expression($from, $to, $context);
        }

        if ([] === $arguments || ($joins && \count($arguments) > 2)) {
            return ValueExpr::unknown();
        }

        return $joins
            ? ValueExpr::join($arguments, $names, $offset, $this->lineAt($offset))
            : ValueExpr::format($arguments, $names, $offset, $this->lineAt($offset));
    }

    /**
     * The match of [$first, $last]: the set of the values of its arms, the
     * default one among them, whatever its subject and their conditions.
     */
    private function arms(int $first, int $last, NameResolutionContext $context): ValueExpr
    {
        $subject = $this->next($first + 1, $last);
        $subjectEnd = null !== $subject && '(' === $this->tokens[$subject] ? $this->closers[$subject] ?? null : null;
        $open = null === $subjectEnd ? null : $this->next($subjectEnd + 1, $last);
        if (null === $open || '{' !== $this->tokens[$open] || ($this->closers[$open] ?? null) !== $last) {
            return ValueExpr::unknown();
        }

        // "1, 2 => A, default => B": the conditions of an arm up to its
        // "=>", then its value up to the "," that ends it.
        $arms = [];
        for ($from = $open + 1; null !== $this->next($from, $last); $from = $end + 1) {
            $arrow = $this->find($from, $last, (new KeyArrow())->isAt(...));
            if (null === $arrow) {
                return ValueExpr::unknown();
            }

            $end = $this->find($arrow + 1, $last, static fn (array|string $token): bool => ',' === $token) ?? $last;
            $arms[] = $this->expression($arrow + 1, $end, $context);
        }

        $offset = $this->offsets[$first];

        return ValueExpr::setOf($arms, $offset, $this->lineAt($offset));
    }

    /**
     * The pieces of a string that interpolates, from the tokens in
     * [$from, $to): each text as written, with the index of its token, and
     * each expression. $x, {$x} and ${x} are the variable, $this->p and
     * {$this->p} the property, $a[key] and {$a['key']} the item of an
     * array; a call or any other expression is not followed. Null when
     * the tokens are no such string.
     *
     * @return list<ValueExpr|array{int, string}>|null
     */
    private function interpolation(int $from, int $to, NameResolutionContext $context): ?array
    {
        $pieces = [];
        for ($i = $from; $i < $to; $i++) {
            $token = $this->tokens[$i];
            $id = \is_array($token) ? $token[0] : null;
            if (\T_ENCAPSED_AND_WHITESPACE === $id) {
                $pieces[] = [$i, $token[1]];
            } elseif (\T_CURLY_OPEN === $id) {
                $close = $this->closers[$i] ?? $to;
                $pieces[] = $this->expression($i + 1, $close, $context);
                $i = $close;
            } elseif (\T_DOLLAR_OPEN_CURLY_BRACES === $id) {
                // "${name}" names its variable; "${name[0]}" an item of
                // it, "${'na' . 'me'}" a variable no token spells.
                $close = $this->closers[$i] ?? $to;
                $name = $this->tokens[$i + 1] ?? null;
                $pieces[] = \is_array($name) && \T_STRING_VARNAME === $name[0] && $i + 2 === $close
                    ? ValueExpr::variable($this->scopeAt($i), $name[1], $this->offsets[$i])
                    : ValueExpr::unknown();
                $i = $close;
            } elseif (\T_VARIABLE === $id) {
                // "$a->b" reads one property, "$a[0]" one offset: what
                // follows them is text again.
                $after = $this->tokens[$i + 1] ?? null;
                if ('[' === $after) {
                    $close = $this->closers[$i + 1] ?? $to;
                    $pieces[] = $this->interpolatedItem($i, $close, $context);
                    $i = $close;
                } elseif (\is_array($after) && (\T_OBJECT_OPERATOR === $after[0] || \T_NULLSAFE_OBJECT_OPERATOR === $after[0])) {
                    $pieces[] = $this->operand($i, $i + 2, $context);
                    $i += 2;
                } else {
                    $pieces[] = $this->singleToken($i, $context);
                }
            } else {
                return null;
            }
        }

        return $pieces;
    }

    /**
     * "$map[word]", "$list[0]" or "$map[$key]" in a string, the variable
     * at $variable and the bracket closing at $close: the item of the
     * array under the key PHP reads there, a bare word being a string and
     * a number written the canonical way an integer.
     */
    private function interpolatedItem(int $variable, int $close, NameResolutionContext $context): ValueExpr
    {
        $array = $this->singleToken($variable, $context);
        $first = $variable + 2;
        $negative = '-' === ($this->tokens[$first] ?? null);
        if ($negative) {
            $first++;
        }

        $token = $this->tokens[$first] ?? null;
        if (ValueExpr::VARIABLE !== $array->kind || !\is_array($token) || $first + 1 !== $close) {
            return ValueExpr::unknown();
        }

        $offset = $this->offsets[$first];
        $key = null;
        if (\T_NUM_STRING === $token[0]) {
            $number = ($negative ? '-' : '').$token[1];
            $key = PatternFunction::isStringKey($number) ? ValueExpr::literal($number, $offset, $token[2]) : ValueExpr::nonString((int) $number);
        } elseif (!$negative && \T_STRING === $token[0]) {
            $key = ValueExpr::literal($token[1], $offset, $token[2]);
        } elseif (!$negative && \T_VARIABLE === $token[0]) {
            $key = $this->singleToken($first, $context);
        }

        return null === $key ? ValueExpr::unknown() : ValueExpr::item($array, $key, $this->offsets[$variable], $this->lineAt($this->offsets[$variable]));
    }

    /**
     * A heredoc or a nowdoc, from its opening to its closing token: one
     * literal, or, when it interpolates, the concatenation of its pieces.
     */
    private function heredoc(int $first, int $last, NameResolutionContext $context): ValueExpr
    {
        $start = $this->tokens[$first];
        $end = $this->tokens[$last];
        if (!\is_array($start) || !\is_array($end) || \T_END_HEREDOC !== $end[0]) {
            return ValueExpr::unknown();
        }

        $pieces = $this->interpolation($first + 1, $last, $context);
        if (null === $pieces) {
            return ValueExpr::unknown();
        }

        $offset = $this->offsets[$first];
        $texts = array_map(static fn (ValueExpr|array $piece): ?string => \is_array($piece) ? $piece[1] : null, $pieces);
        if (!\in_array(null, $texts, true)) {
            $value = PhpStringLiteral::decodeHeredoc($start[1], implode('', $texts), $end[1]);

            return null === $value ? ValueExpr::unknown() : ValueExpr::literal($value, $offset, $start[2]);
        }

        $decoded = PhpStringLiteral::decodeHeredocPieces($texts, $end[1]);
        if (null === $decoded) {
            return ValueExpr::unknown();
        }

        $parts = [];
        foreach ($pieces as $position => $piece) {
            $parts[] = \is_array($piece) ? ValueExpr::literal($decoded[$position] ?? '', $this->offsets[$piece[0]], $this->lineAt($this->offsets[$piece[0]])) : $piece;
        }

        return ValueExpr::concat($parts, $offset, $start[2]);
    }

    private function classConstant(string $class, string $name, int $index, NameResolutionContext $context): ValueExpr
    {
        $written = $class.'::'.$name;
        // A closure may be bound to another class: self:: names none,
        // unless a function of PHP that only calls it holds each closure
        // around the read.
        $calls = $this->callsAround($index);
        $around = null === $calls ? null : $this->classAt($index);
        $calls = null === $around ? [] : $calls ?? [];

        return match (Ascii::lower($class)) {
            'self' => ValueExpr::classConstant($around, $name, false, $written, $calls),
            'static' => ValueExpr::classConstant($around, $name, true, $written, $calls),
            // parent:: names the class the class around extends, whatever
            // the class the method is called on.
            'parent' => ValueExpr::classConstant(null === $around ? null : $this->classAt($index, true), $name, false, $written, $calls),
            default => ValueExpr::classConstant(ValueExpr::classKey($context->resolveClass($class)), $name, false, $written),
        };
    }

    /**
     * The items of the array literal whose brackets are at $open and
     * $close.
     */
    private function arrayOf(int $open, int $close, NameResolutionContext $context): ValueExpr
    {
        $items = [];
        $ranges = $this->split($open + 1, $close);
        foreach ($ranges as $position => [$from, $to]) {
            $first = $this->next($from, $to);
            if (null === $first) {
                // A trailing comma leaves an empty slot; a hole is list() syntax.
                if ($position === \count($ranges) - 1) {
                    continue;
                }

                return ValueExpr::unknown();
            }

            $token = $this->tokens[$first];
            if (\is_array($token) && \in_array($token[0], [\T_ELLIPSIS, \T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG], true)) {
                return ValueExpr::unknown();
            }

            $arrow = $this->find($from, $to, (new KeyArrow())->isAt(...));
            $items[] = null === $arrow
                ? [null, $this->expression($from, $to, $context)]
                : [$this->key($from, $arrow, $context), $this->expression($arrow + 1, $to, $context)];
        }

        return ValueExpr::arrayOf($items);
    }

    private function enterClass(int $index, NameResolutionContext $context): void
    {
        // Foo::class never reaches here: visit() passes over a keyword after "::".
        $previous = $this->previous($index - 1);
        $token = $this->tokens[$index];
        $kind = \is_array($token) ? $token[0] : \T_CLASS;
        $nameIndex = $this->next($index + 1);
        $named = null !== $nameIndex && $this->is($nameIndex, \T_STRING);

        // An anonymous class follows "new", its attributes between; any
        // other "class" is a name: an argument named class:, say.
        if (!$named) {
            $opener = null !== $previous && ']' === $this->tokens[$previous] ? $this->openers[$previous] ?? null : null;
            $new = null !== $opener && $this->is($opener, \T_ATTRIBUTE) ? $this->previous($opener - 1) : $previous;
            if (\T_CLASS !== (\is_array($token) ? $token[0] : null) || null === $new || !$this->is($new, \T_NEW)) {
                return;
            }
        }

        $final = \T_ENUM === $kind;
        for ($i = $previous; null !== $i && $this->is($i, \T_FINAL, \T_ABSTRACT, \T_READONLY); $i = $this->previous($i - 1)) {
            $final = $final || $this->is($i, \T_FINAL);
        }

        $open = null;
        for ($i = $index + 1, $count = \count($this->tokens); $i < $count; $i++) {
            if ('{' === $this->tokens[$i]) {
                $open = $i;

                break;
            }

            if (';' === $this->tokens[$i]) {
                return;
            }

            if (PhpTokens::opensNesting($this->tokens[$i])) {
                $i = $this->closers[$i] ?? $count;
            }
        }

        $close = null === $open ? null : $this->closers[$open] ?? null;
        if (null === $open || null === $close) {
            return;
        }

        $key = null;
        $owner = $named ? ValueExpr::classKey($context->declaredName((string) PhpTokens::name($this->tokens[$nameIndex]))) : null;
        if (null !== $owner && \T_TRAIT === $kind) {
            $this->values->declareTrait($owner);
        } elseif (null !== $owner) {
            $key = $owner;
            $this->values->declareClass($key, $final);
        }

        $extending = $this->find($index + 1, $open, static fn (array|string $token): bool => \is_array($token) && \T_EXTENDS === $token[0]);
        $extended = null === $extending ? null : $this->next($extending + 1, $open);
        $written = null === $extended ? null : PhpTokens::name($this->tokens[$extended]);
        $parent = \T_CLASS === $kind && null !== $written ? ValueExpr::classKey($context->resolveClass($written)) : null;
        if (null !== $key) {
            // An interface it implements, or one an interface extends, may
            // give a constant too.
            $implements = null !== $this->find($index + 1, $open, static fn (array|string $token): bool => \is_array($token) && \T_IMPLEMENTS === $token[0]);
            $this->values->declareParent($key, $implements || (\T_INTERFACE === $kind && null !== $extending) ? false : $parent);
        }

        $this->stack[] = ['class' => true, 'id' => $key, 'parent' => $parent, 'ranges' => [[$open, $close]], 'end' => $close];
        $this->readMembers($open, $close, $key, $final, null !== $parent, $owner, $context);
    }

    /**
     * Declare the constants and properties of the class body in [$open,
     * $close], and the traits it uses under $owner; mark its "const"
     * tokens.
     */
    private function readMembers(int $open, int $close, ?string $class, bool $final, bool $extends, ?string $owner, NameResolutionContext $context): void
    {
        $modifiers = [];
        $i = $open + 1;
        while ($i < $close) {
            $token = $this->tokens[$i];
            if (PhpTokens::isIgnorable($token)) {
                $i++;

                continue;
            }

            $id = \is_array($token) ? $token[0] : null;
            if (\T_ATTRIBUTE === $id) {
                $i = ($this->closers[$i] ?? $close) + 1;

                continue;
            }

            if (null !== $id && \in_array($id, self::MODIFIERS, true)) {
                $modifiers[$id] = true;
                $i++;

                continue;
            }

            // A "case" among the members is an enum's, declared as its
            // constants are: backed, it declares its value; a pure enum's
            // case declares nothing.
            if (\T_CONST === $id || \T_CASE === $id) {
                if (\T_CONST === $id) {
                    $this->memberConstants[$i] = true;
                }

                $end = $this->statementEnd($i, $close);
                if (null !== $class) {
                    foreach ($this->constantItems($i + 1, $end, $context) as [$name, $value]) {
                        if (\T_CASE === $id) {
                            $this->values->declareEnumCase($class, $name, $value);
                        } else {
                            $this->values->declareClassConstant($class, $name, $value, isset($modifiers[\T_FINAL]), isset($modifiers[\T_PRIVATE]));
                        }
                    }
                }

                $modifiers = [];
                $i = $end + 1;

                continue;
            }

            if (\T_FUNCTION === $id || \T_USE === $id) {
                $end = $this->memberEnd($i, $close);
                if (\T_USE === $id && null !== $owner) {
                    // use A, B { ... }: the names before the brace or the ";".
                    for ($j = $i + 1; $j < $end && '{' !== $this->tokens[$j]; $j++) {
                        $trait = PhpTokens::name($this->tokens[$j]);
                        if (null !== $trait) {
                            $this->values->useTrait($owner, ValueExpr::classKey($context->resolveClass($trait)));
                        }
                    }
                }

                $i = $end + 1;
                $modifiers = [];

                continue;
            }

            if (\T_VARIABLE === $id) {
                $i = $this->readProperties($i, $close, $class, $final, $extends, $modifiers, $context) + 1;
                $modifiers = [];

                continue;
            }

            $i = (PhpTokens::opensNesting($token) ? ($this->closers[$i] ?? $close) : $i) + 1;
        }
    }

    /**
     * Declare the properties of a declaration starting at its first
     * variable; the index of its ";" or of the brace closing its hooks.
     *
     * @param array<int, true> $modifiers
     */
    private function readProperties(int $index, int $close, ?string $class, bool $final, bool $extends, array $modifiers, NameResolutionContext $context): int
    {
        $items = [];
        $name = null;
        $equals = null;
        $end = $close;
        $hooks = false;
        for ($i = $index; $i < $close; $i++) {
            $token = $this->tokens[$i];
            if (';' === $token || ',' === $token || '{' === $token) {
                $items[] = [$name, $equals, $i];
                $name = null;
                $equals = null;
                if (',' !== $token) {
                    $hooks = '{' === $token;
                    $end = $hooks ? $this->closers[$i] ?? $close : $i;

                    break;
                }

                continue;
            }

            if (null === $name && \is_array($token) && \T_VARIABLE === $token[0]) {
                $name = substr($token[1], 1);
            } elseif ('=' === $token && null === $equals) {
                $equals = $i;
            } elseif (PhpTokens::opensNesting($token)) {
                $i = $this->closers[$i] ?? $close;
            }
        }

        if (null === $class) {
            return $end;
        }

        // Another file may write a public property, a subclass replace one
        // of an open class, a parent class write a protected one; a hook
        // computes its own value.
        $proves = (isset($modifiers[\T_PRIVATE]) ? $final || isset($modifiers[\T_FINAL]) : isset($modifiers[\T_PROTECTED]) && $final && !$extends)
            && !isset($modifiers[\T_STATIC]) && !$hooks;

        foreach ($items as [$property, $equals, $itemEnd]) {
            if (null !== $property) {
                $this->values->declareProperty($class, $property, $proves && null !== $equals ? $this->expression($equals + 1, $itemEnd, $context) : null);
            }
        }

        return $end;
    }

    /**
     * The end of a method, a trait use or an enum case: its ";" or the
     * brace closing its body.
     */
    private function memberEnd(int $index, int $close): int
    {
        for ($i = $index; $i < $close; $i++) {
            $token = $this->tokens[$i];
            if (';' === $token) {
                return $i;
            }

            if ('{' === $token) {
                return $this->closers[$i] ?? $close;
            }

            if (PhpTokens::opensNesting($token)) {
                $i = $this->closers[$i] ?? $close;
            }
        }

        return $close;
    }

    /**
     * The name and the value of each "NAME = value" of a constant
     * declaration in [$start, $end).
     *
     * @return list<array{string, ValueExpr}>
     */
    private function constantItems(int $start, int $end, NameResolutionContext $context): array
    {
        $items = [];
        foreach ($this->split($start, $end) as [$from, $to]) {
            $equals = $this->find($from, $to, static fn (array|string $token): bool => '=' === $token);
            $name = null === $equals ? null : $this->previous($equals - 1, $from);
            $identifier = null === $name ? null : PhpTokens::identifier($this->tokens[$name]);
            if (null !== $equals && null !== $identifier) {
                $items[] = [$identifier, $this->expression($equals + 1, $to, $context)];
            }
        }

        return $items;
    }

    private function globalConstants(int $index, NameResolutionContext $context): void
    {
        $end = $this->statementEnd($index, \count($this->tokens));
        foreach ($this->constantItems($index + 1, $end, $context) as [$name, $value]) {
            $this->values->declareConstant($context->declaredName($name), $value);
        }
    }

    /**
     * A function, a method or a closure: "use function a\b;" never comes
     * here, the import statements are read before the tokens are handed
     * over.
     */
    private function enterFunction(int $index, NameResolutionContext $context): void
    {
        $open = $this->next($index + 1);
        $byReference = null !== $open && $this->isAmpersand($open);
        if ($byReference) {
            $open = $this->next($open + 1);
        }

        // A closure has no name: Closure::bind() may give it another class.
        $bound = true;
        $name = null === $open ? null : PhpTokens::identifier($this->tokens[$open]);
        if (null !== $open && null !== $name) {
            // Named outside a class body, it is a function of the
            // namespace: a call by its name reaches it before PHP's own.
            $around = $this->bodyAt($index);
            if (null === $around || !$around['class']) {
                $this->values->declareFunction($context->declaredName($name));
            }

            $open = $this->next($open + 1);
            $bound = false;
        }

        $close = null === $open || '(' !== $this->tokens[$open] ? null : $this->closers[$open] ?? null;
        if (null === $open || null === $close) {
            return;
        }

        $scope = $this->nextScope++;
        $ranges = [[$open, $close]];
        $uses = null;

        $i = $this->next($close + 1);
        if (null !== $i && $this->is($i, \T_USE)) {
            $useOpen = $this->next($i + 1);
            $useClose = null === $useOpen ? null : $this->closers[$useOpen] ?? null;
            if (null !== $useOpen && null !== $useClose) {
                $uses = [$useOpen, $useClose];
                $i = $this->next($useClose + 1);
            }
        }

        // The return type, then the body or the ";" of an abstract method.
        while (null !== $i && '{' !== $this->tokens[$i] && ';' !== $this->tokens[$i]) {
            $i = $this->next((PhpTokens::opensNesting($this->tokens[$i]) ? ($this->closers[$i] ?? $i) : $i) + 1);
        }

        if (null !== $i && '{' === $this->tokens[$i] && isset($this->closers[$i])) {
            $ranges[] = [$i, $this->closers[$i]];
        }

        $this->stack[] = ['class' => false, 'id' => $scope, 'ranges' => $ranges, 'end' => $ranges[\count($ranges) - 1][1], 'bound' => $bound, 'held' => $bound ? $this->heldClosures[$index] ?? null : null, 'reference' => $byReference];
        $this->bailVariables($open, $close, $scope);

        if (null === $uses) {
            return;
        }

        for ($j = $uses[0] + 1; $j < $uses[1]; $j++) {
            $token = $this->tokens[$j];
            if (!\is_array($token) || \T_VARIABLE !== $token[0]) {
                continue;
            }

            // use (&$re) lets the closure write the variable of the body
            // around it: reference() bails that one, the "&" being visited.
            $this->values->bail($scope, substr($token[1], 1));
        }
    }

    private function enterArrowFunction(int $index): void
    {
        $open = $this->next($index + 1);
        $byReference = null !== $open && $this->isAmpersand($open);
        if ($byReference) {
            $open = $this->next($open + 1);
        }

        $close = null === $open || '(' !== $this->tokens[$open] ? null : $this->closers[$open] ?? null;
        if (null === $open || null === $close) {
            return;
        }

        $arrow = $this->signatureEnd($index);
        if (null === $arrow) {
            return;
        }

        $scope = $this->nextScope++;
        $end = $this->arrowEnd($arrow + 1);
        $this->stack[] = ['class' => false, 'id' => $scope, 'ranges' => [[$open, $end]], 'end' => $end, 'bound' => true, 'held' => $this->heldClosures[$index] ?? null, 'reference' => $byReference];
        $this->bailVariables($open, $close, $scope);
    }

    /**
     * The last token of an arrow function's body, which runs to the first
     * token that closes the expression around it, the "=>" after the key of
     * an array item included.
     */
    private function arrowEnd(int $start): int
    {
        $ternaries = 0;
        $keyArrow = new KeyArrow();
        for ($i = $start, $count = \count($this->tokens); $i < $count; $i++) {
            if ($this->is($i, \T_FN, \T_FUNCTION)) {
                $i = $this->signatureEnd($i) ?? $count;

                continue;
            }

            $token = $this->tokens[$i];
            if (\in_array($token, [';', ',', ')', ']', '}'], true) || $keyArrow->isAt($token) || (\is_array($token) && \T_CLOSE_TAG === $token[0])) {
                return $i - 1;
            }

            if (':' === $token) {
                if (0 === $ternaries) {
                    return $i - 1;
                }

                $ternaries--;
            } elseif ('?' === $token) {
                $ternaries++;
            } elseif (PhpTokens::opensNesting($token)) {
                $i = $this->closers[$i] ?? $count;
            }
        }

        return \count($this->tokens) - 1;
    }

    private function globals(int $index): void
    {
        $scope = $this->scopeAt($index);
        $first = $this->next($index + 1);
        if (null === $first || !$this->is($first, \T_VARIABLE)) {
            return;
        }

        $this->values->nameGlobals();
        for ($i = $index + 1, $count = \count($this->tokens); $i < $count && ';' !== $this->tokens[$i]; $i++) {
            $token = $this->tokens[$i];
            if (null !== $scope && \is_array($token) && \T_VARIABLE === $token[0]) {
                $this->values->bail($scope, substr($token[1], 1));
            }
        }
    }

    /**
     * "static $a = 1, $b;" in a function body.
     */
    private function staticVariables(int $index): void
    {
        $scope = $this->scopeAt($index);
        $i = $this->next($index + 1);
        if (null === $scope || null === $i || !$this->is($i, \T_VARIABLE)) {
            return;
        }

        $count = \count($this->tokens);
        while (null !== $i && $this->is($i, \T_VARIABLE)) {
            $token = $this->tokens[$i];
            if (\is_array($token)) {
                $this->values->bail($scope, substr($token[1], 1));
            }

            for (; $i < $count && ',' !== $this->tokens[$i] && ';' !== $this->tokens[$i]; $i++) {
                if (PhpTokens::opensNesting($this->tokens[$i])) {
                    $i = $this->closers[$i] ?? $count;
                }
            }

            $i = $i < $count && ',' === $this->tokens[$i] ? $this->next($i + 1) : null;
        }
    }

    private function catchVariable(int $index): void
    {
        $open = $this->next($index + 1);
        $close = null === $open ? null : $this->closers[$open] ?? null;
        if (null === $open || null === $close) {
            return;
        }

        $this->bailVariables($open, $close, $this->scopeAt($index));
    }

    /**
     * unset($a, $this->b): each argument is written.
     */
    private function unsetTargets(int $index): void
    {
        $open = $this->next($index + 1);
        $close = null === $open || '(' !== $this->tokens[$open] ? null : $this->closers[$open] ?? null;
        if (null === $open || null === $close) {
            return;
        }

        $scope = $this->scopeAt($index);
        foreach ($this->split($open + 1, $close) as [$from, $to]) {
            $first = $this->next($from, $to);
            $this->writeBackward(null === $first ? null : $this->fetchArgument($first, $to), $scope);
        }
    }

    /**
     * A foreach: its head assigns a target that is a plain variable at
     * each turn, one of the values of what the loop iterates, or one of
     * its keys; one variable named as both holds the key, which PHP
     * assigns last. Any other target, one taken by reference and one of a
     * loop whose end is not known are written unseen. Gives back its
     * "as": what stands before it is read once, before the first turn.
     */
    private function foreachTargets(int $index, NameResolutionContext $context): ?int
    {
        $open = $this->next($index + 1);
        $close = null === $open ? null : $this->closers[$open] ?? null;
        if (null === $open || null === $close) {
            return null;
        }

        $as = $this->find($open + 1, $close, static fn (array|string $token): bool => \is_array($token) && \T_AS === $token[0]);
        if (null === $as) {
            return null;
        }

        $scope = $this->scopeAt($index);
        $end = $this->loopEnd($index);
        $arrow = $this->find($as + 1, $close, static fn (array|string $token): bool => \is_array($token) && \T_DOUBLE_ARROW === $token[0]);
        $iterated = null;
        $key = null;
        foreach (null === $arrow ? [[$as + 1, $close, false]] : [[$as + 1, $arrow, true], [$arrow + 1, $close, false]] as [$from, $to, $isKey]) {
            $target = $this->next($from, $to);
            $token = null === $target ? null : $this->tokens[$target];
            if (null === $scope || null === $end || null === $target || !\is_array($token) || \T_VARIABLE !== $token[0] || '$this' === $token[1] || null !== $this->next($target + 1, $to)) {
                $this->writeEverything($from, $to, $scope);

                continue;
            }

            // "as $v => $v" assigns the value, then the key: the variable
            // holds the key.
            if ($token[1] === $key) {
                continue;
            }

            $key = $isKey ? $token[1] : null;
            if (isset($this->watchedVariables[$token[1]])) {
                $iterated ??= $this->expression($open + 1, $as, $context);
                $this->values->iterate($scope, substr($token[1], 1), ValueExpr::each($iterated, $isKey), $this->offsets[$close], $this->offsets[$as], $this->offsets[$end]);
            }
        }

        $byReference = null !== $this->find($as + 1, $close, static fn (array|string $token): bool => \is_array($token)
            && (\T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG === $token[0] || \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG === $token[0]));
        if ($byReference && !$this->isArrayLiteral($open + 1, $as)) {
            $this->iterateByReference($index, $open + 1, $as);
        }

        return $as;
    }

    /**
     * A loop of a body, from its keyword to its last byte: what it holds
     * may run again. One whose end is not known may hold anything.
     *
     * @param int|null $from the token a foreach runs again from, its "as"
     */
    private function loop(int $index, ?int $from = null): void
    {
        $scope = $this->scopeAt($index);
        if (null === $scope) {
            return;
        }

        $end = $this->loopEnd($index);
        if (null === $end) {
            $this->values->jumps($scope);

            return;
        }

        $this->values->loop($scope, $this->offsets[$from ?? $index], $this->offsets[$end]);
        if (!$this->is($index, \T_FOR)) {
            return;
        }

        // for (...; ...; <step>): what follows the second ";".
        $open = $this->next($index + 1);
        $close = null === $open ? null : $this->closers[$open] ?? null;
        $semicolon = static fn (array|string $token): bool => ';' === $token;
        $condition = null === $open || null === $close ? null : $this->find($open + 1, $close, $semicolon);
        $step = null === $condition || null === $close ? null : $this->find($condition + 1, $close, $semicolon);
        if (null !== $step && null !== $close) {
            $this->step = [$step, $close, $this->offsets[$end]];
        }
    }

    /**
     * The last token of the loop whose keyword is at $index, as php-parser
     * ends the statement: the brace closing its body, the ";" after its
     * endfor, endforeach or endwhile, the ";" of a single statement, or,
     * for do, the ";" after its condition, whatever statement its body is.
     * Null for another loop whose body is itself a control structure, as
     * the php-parser strategy reads it, or a loop the file leaves open.
     */
    private function loopEnd(int $index): ?int
    {
        $open = $this->next($index + 1);
        if ($this->is($index, \T_DO)) {
            // "do if (...) ...; while (...);": the while closing the do
            // comes after the whole statement its body is.
            $bodyEnd = null === $open ? null : $this->wholeStatementEnd($open);
            $while = null === $bodyEnd ? null : $this->next($bodyEnd + 1);
            $condition = null !== $while && $this->is($while, \T_WHILE) ? $this->next($while + 1) : null;
            $conditionEnd = null === $condition ? null : $this->closers[$condition] ?? null;

            return null === $conditionEnd ? null : $this->next($conditionEnd + 1) ?? $conditionEnd;
        }

        $close = null !== $open && '(' === $this->tokens[$open] ? $this->closers[$open] ?? null : null;
        $body = null === $close ? null : $this->next($close + 1);
        if (null !== $body && ':' === $this->tokens[$body]) {
            return $this->alternativeEnd($index, $body);
        }

        return null === $body ? null : $this->bodyEnd($body);
    }

    /**
     * The last token of the statement a loop runs, starting at $body: the
     * brace closing a block, the ";" of a single statement. Null for a
     * control structure, whose end is not looked for, or a statement the
     * file leaves open.
     */
    private function bodyEnd(int $body): ?int
    {
        if ('{' === $this->tokens[$body]) {
            return $this->closers[$body] ?? null;
        }

        if ($this->is($body, \T_IF, \T_FOR, \T_FOREACH, \T_WHILE, \T_DO, \T_SWITCH, \T_TRY, \T_DECLARE)) {
            return null;
        }

        $end = $this->statementEnd($body, \count($this->tokens));

        return isset($this->tokens[$end]) ? $end : null;
    }

    /**
     * The last token of the statement that starts at $index, a control
     * structure read to its end: a block's closing brace, the ";" of a
     * single statement, an if with its elseif and else branches, a loop or
     * a switch with its body, a try with its catch and finally blocks, the
     * ";" after an endif, endfor, endforeach, endwhile, endswitch or
     * enddeclare. Null for a statement the file leaves open.
     */
    private function wholeStatementEnd(int $index): ?int
    {
        if ('{' === $this->tokens[$index]) {
            return $this->closers[$index] ?? null;
        }

        if ($this->is($index, \T_IF)) {
            return $this->ifEnd($index);
        }

        if ($this->is($index, \T_TRY)) {
            return $this->tryEnd($index);
        }

        if ($this->is($index, \T_DO)) {
            return $this->loopEnd($index);
        }

        if (!$this->is($index, \T_FOR, \T_FOREACH, \T_WHILE, \T_SWITCH, \T_DECLARE)) {
            $end = $this->statementEnd($index, \count($this->tokens));

            return isset($this->tokens[$end]) ? $end : null;
        }

        $body = $this->afterCondition($index);
        if (null === $body) {
            return null;
        }

        if (':' === $this->tokens[$body]) {
            return $this->is($index, \T_SWITCH, \T_DECLARE)
                ? $this->alternativeBlockEnd($body, $this->is($index, \T_SWITCH) ? \T_SWITCH : \T_DECLARE, $this->is($index, \T_SWITCH) ? \T_ENDSWITCH : \T_ENDDECLARE)
                : $this->alternativeEnd($index, $body);
        }

        return $this->wholeStatementEnd($body);
    }

    /**
     * The first token after the parenthesised condition of the keyword at
     * $index, or null.
     */
    private function afterCondition(int $index): ?int
    {
        $open = $this->next($index + 1);
        $close = null !== $open && '(' === $this->tokens[$open] ? $this->closers[$open] ?? null : null;

        return null === $close ? null : $this->next($close + 1);
    }

    /**
     * The last token of the if at $index: its last branch, elseif and else
     * included, or the ";" after its endif.
     */
    private function ifEnd(int $index): ?int
    {
        for ($at = $index; ;) {
            $body = $this->afterCondition($at);
            if (null === $body) {
                return null;
            }

            if (':' === $this->tokens[$body]) {
                return $this->alternativeBlockEnd($body, \T_IF, \T_ENDIF);
            }

            $end = $this->wholeStatementEnd($body);
            $after = null === $end ? null : $this->next($end + 1);
            if (null !== $after && $this->is($after, \T_ELSEIF)) {
                $at = $after;

                continue;
            }

            if (null !== $after && $this->is($after, \T_ELSE)) {
                $else = $this->next($after + 1);

                return null === $else ? null : $this->wholeStatementEnd($else);
            }

            return $end;
        }
    }

    /**
     * The brace closing the last block of the try at $index: its catch and
     * finally blocks included.
     */
    private function tryEnd(int $index): ?int
    {
        $block = $this->next($index + 1);
        while (null !== $block && '{' === $this->tokens[$block]) {
            $end = $this->closers[$block] ?? null;
            $after = null === $end ? null : $this->next($end + 1);
            if (null === $after || !$this->is($after, \T_CATCH, \T_FINALLY)) {
                return $end;
            }

            $block = $this->is($after, \T_CATCH) ? $this->afterCondition($after) : $this->next($after + 1);
        }

        return null;
    }

    /**
     * The ";" after the $closing keyword (endif, endswitch, enddeclare) that
     * ends the block opened by the ":" at $colon; a block of the same
     * $keyword opened inside it, with its own ":", is stepped over.
     */
    private function alternativeBlockEnd(int $colon, int $keyword, int $closing): ?int
    {
        $depth = 0;
        for ($i = $colon + 1, $count = \count($this->tokens); $i < $count; $i++) {
            if ($this->is($i, $closing)) {
                if (0 === $depth) {
                    return $this->next($i + 1) ?? $i;
                }

                $depth--;
            } elseif ($this->is($i, $keyword)) {
                $body = $this->afterCondition($i);
                if (null !== $body && ':' === $this->tokens[$body]) {
                    $depth++;
                    $i = $body;
                }
            } elseif (PhpTokens::opensNesting($this->tokens[$i])) {
                $i = $this->closers[$i] ?? $count;
            }
        }

        return null;
    }

    /**
     * The ";" after the endfor, endforeach or endwhile closing the loop at
     * $index, whose body starts after the ":" at $colon; a loop of the same
     * keyword inside it is stepped over.
     */
    private function alternativeEnd(int $index, int $colon): ?int
    {
        $keyword = $this->tokens[$index];
        $id = \is_array($keyword) ? $keyword[0] : \T_WHILE;
        $closing = match ($id) {
            \T_FOR => \T_ENDFOR,
            \T_FOREACH => \T_ENDFOREACH,
            default => \T_ENDWHILE,
        };

        for ($i = $colon + 1, $count = \count($this->tokens); $i < $count; $i++) {
            if ($this->is($i, $closing)) {
                return $this->next($i + 1) ?? $i;
            }

            if ($this->is($i, $id)) {
                $inner = $this->loopEnd($i);
                if (null === $inner) {
                    return null;
                }

                $i = $inner;
            } elseif (PhpTokens::opensNesting($this->tokens[$i])) {
                $i = $this->closers[$i] ?? $count;
            }
        }

        return null;
    }

    /**
     * What a by-reference foreach over the tokens in [$start, $end) writes:
     * a named property, that property; anything else may be an object,
     * which has each property its scope sees written, under no name: in a
     * class body, the class's own.
     */
    private function iterateByReference(int $index, int $start, int $end): void
    {
        $first = $this->next($start, $end);
        $last = null === $first ? null : $this->fetchArgument($first, $end);
        $before = null === $last ? null : $this->previous($last - 1);
        if (null !== $last && null !== $before && $this->isObjectOperator($before) && null !== PhpTokens::identifier($this->tokens[$last])) {
            $this->writeBackward($last, $this->scopeAt($index));

            return;
        }

        // A variable, or an item of one: the loop writes its items.
        if (null !== $last) {
            $this->writeBackward($last, $this->scopeAt($index));
        }

        if ($this->inClassBody($index)) {
            $this->values->writeAnyProperty($this->classAt($index));
        }
    }

    /**
     * Whether the tokens in [$start, $end) are an array literal, [...] or
     * array(...), in parentheses or not.
     */
    private function isArrayLiteral(int $start, int $end): bool
    {
        $first = $this->next($start, $end);
        if (null === $first) {
            return false;
        }

        $last = $this->previous($end - 1, $first) ?? $first;
        while ('(' === $this->tokens[$first] && ($this->closers[$first] ?? null) === $last) {
            $first = $this->next($first + 1, $last);
            if (null === $first) {
                return false;
            }

            $last = $this->previous($last - 1, $first) ?? $first;
        }

        $open = $this->is($first, \T_ARRAY) ? $this->next($first + 1, $last + 1) : $first;
        $opener = null === $open ? null : $this->tokens[$open];

        return (('[' === $opener && $open === $first) || ('(' === $opener && $open !== $first)) && ($this->closers[$open] ?? null) === $last;
    }

    /**
     * Whether the token is in the body of a class, an interface, a trait,
     * an enum or an anonymous class.
     */
    private function inClassBody(int $index): bool
    {
        foreach ($this->stack as $entry) {
            if ($entry['class'] && self::contains($entry['ranges'], $index)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A yield in a function declared to return by reference: the caller's
     * foreach may write what it yields, its key and its value.
     */
    private function yielded(int $index): void
    {
        $body = $this->bodyAt($index);
        if (null === $body || $body['class'] || !$body['reference']) {
            return;
        }

        $count = \count($this->tokens);
        $end = $this->find($index + 1, $count, static fn (array|string $token): bool => \in_array($token, [';', ')', ']', ',', '}'], true)
            || (\is_array($token) && \T_CLOSE_TAG === $token[0]));
        $this->writeEverything($index + 1, $end ?? $count, $body['id']);
    }

    private function increment(int $index): void
    {
        $previous = $this->previous($index - 1);
        if (null !== $previous && $this->endsOperand($previous)) {
            $this->writeBackward($previous, $this->scopeAt($index));

            return;
        }

        $next = $this->next($index + 1);
        $this->writeBackward(null === $next ? null : $this->chainEnd($next, \count($this->tokens)), $this->scopeAt($index));
    }

    /**
     * A reference taken: "= &$x", "[&$x]", "use (&$x)", "as &$x".
     */
    private function reference(int $index): void
    {
        // "<?php" stands before any "&".
        $previous = $this->previous($index - 1) ?? $index;
        $token = $this->tokens[$previous];
        if (!\in_array($token, ['=', '(', ',', '['], true) && !$this->is($previous, \T_DOUBLE_ARROW, \T_AS)) {
            return;
        }

        $next = $this->next($index + 1);
        $this->writeBackward(null === $next ? null : $this->chainEnd($next, \count($this->tokens)), $this->scopeAt($index));
    }

    private function assignment(int $index, NameResolutionContext $context): void
    {
        $scope = $this->scopeAt($index);
        // "<?php" stands before any "=".
        $target = $this->previous($index - 1) ?? $index;
        $value = $this->next($index + 1);
        $token = $this->tokens[$target];
        $before = $this->previous($target - 1);
        $plain = \is_array($token) && \T_VARIABLE === $token[0]
            && (null === $before || (!$this->isObjectOperator($before) && !$this->is($before, \T_DOUBLE_COLON) && '$' !== $this->tokens[$before]));

        // "$re = &$x" takes a reference: the variable may change with $x.
        if (!$plain || null === $value || $this->isAmpersand($value)) {
            $this->writeBackward($target, $scope);

            return;
        }

        if (null !== $scope && \is_array($token) && isset($this->watchedVariables[$token[1]])) {
            $end = $this->assignedValueEnd($value);
            $from = $this->offsets[$target];
            $to = ($this->offsets[$end] ?? \strlen($this->content)) - 1;
            // What a for runs after each turn is written in its head,
            // and runs after its body.
            if (null !== $this->step && $index > $this->step[0] && $index < $this->step[1]) {
                $from = $to = $this->step[2];
            }

            $this->values->assign($scope, substr($token[1], 1), $this->assignedValue($value, $end, $context), $from, $to, $this->standsAmongStatements($target, $end), $this->blockEnd($target, $end));
        }
    }

    /**
     * The token that closes the value of an assignment whose right side
     * starts at $start; the number of tokens, where the file ends first.
     */
    private function assignedValueEnd(int $start): int
    {
        // A ":" ends the value, unless a "?" of the value opens the
        // ternary it belongs to.
        $ternaries = 0;
        $count = \count($this->tokens);
        for ($i = $start; $i < $count; $i++) {
            $token = $this->tokens[$i];
            if ($this->is($i, \T_FN, \T_FUNCTION)) {
                $i = $this->signatureEnd($i) ?? $count;
            } elseif ('?' === $token) {
                $ternaries++;
            } elseif (':' === $token && $ternaries > 0) {
                $ternaries--;
            } elseif (\in_array($token, [';', ',', ')', ']', '}', ':'], true)
                || (\is_array($token) && \in_array($token[0], [\T_AS, \T_DOUBLE_ARROW, \T_LOGICAL_AND, \T_LOGICAL_OR, \T_LOGICAL_XOR, \T_CLOSE_TAG], true))) {
                break;
            } elseif (PhpTokens::opensNesting($token)) {
                $i = $this->closers[$i] ?? $count;
            }
        }

        return $i;
    }

    /**
     * The value of an assignment whose right side is the tokens in
     * [$start, $end).
     */
    private function assignedValue(int $start, int $end, NameResolutionContext $context): ValueExpr
    {
        return $this->expression($start, $end, $context);
    }

    /**
     * A parenthesis: when it opens the arguments of a call, the variables
     * passed there may be written, by reference; extract() and compact()
     * reach every variable; define() declares a constant.
     */
    private function call(int $index, NameResolutionContext $context): void
    {
        $close = $this->closers[$index] ?? null;
        $callee = $this->previous($index - 1);
        if (null === $close || null === $callee) {
            return;
        }

        $function = null;
        $token = $this->tokens[$callee];
        $before = $this->previous($callee - 1);
        if (\is_array($token) && \T_VARIABLE === $token[0]) {
            // $callback($re)
        } elseif (null !== $before && PhpTokens::isObjectOrStaticOperator($this->tokens[$before]) && null !== PhpTokens::identifier($token)) {
            // $object->method($re), Foo::method($re)
        } elseif (null !== PhpTokens::name($token)) {
            if (null !== $before && ($this->is($before, \T_FUNCTION) || ($this->isAmpersand($before) && $this->isPreceded($before, \T_FUNCTION)))) {
                return; // a declaration
            }

            if (null === $before || !$this->is($before, \T_NEW)) {
                $function = PhpTokens::name($token);
            }
        } elseif ('"' === $token || $this->is($callee, \T_CONSTANT_ENCAPSED_STRING, \T_END_HEREDOC)) {
            // 'normalize'($re): a string names the function.
        } elseif (\is_array($token) && \in_array($token[0], [\T_STATIC, \T_CLASS], true)) {
            // new static($re), new class($re) {}, new #[A] class($re) {}
            while (null !== $before && ']' === $this->tokens[$before] && $this->is($this->openers[$before] ?? $before, \T_ATTRIBUTE)) {
                $before = $this->previous(($this->openers[$before] ?? $before) - 1);
            }

            if (null === $before || !$this->is($before, \T_NEW)) {
                return;
            }
        } elseif (')' === $token || ']' === $token || '}' === $token) {
            $opener = $this->openers[$callee] ?? null;
            $beforeOpener = null === $opener ? null : $this->previous($opener - 1);
            $openerToken = null === $opener ? null : $this->tokens[$opener];
            if (null === $opener || (\is_array($openerToken) && \T_ATTRIBUTE === $openerToken[0])) {
                return;
            }

            if (')' === $token && null !== $beforeOpener && \is_array($this->tokens[$beforeOpener]) && \in_array($this->tokens[$beforeOpener][0], self::NOT_CALLS, true)) {
                return;
            }

            if ('}' === $token && (null === $beforeOpener || (!PhpTokens::isObjectOrStaticOperator($this->tokens[$beforeOpener]) && '$' !== $this->tokens[$beforeOpener]))) {
                return;
            }
        } else {
            return;
        }

        $scope = $this->scopeAt($index);
        // The functions the call may reach, when PHP's own takes every
        // argument by value: what is passed to it is not written.
        $byValue = null;
        if (null !== $function) {
            $resolved = Ascii::lower($context->resolveFunction($function));
            if (isset(InFileValueResolver::BY_VALUE[$resolved])) {
                $byValue = $context->functionNames($function);
            }

            // A callable taken from one of them, extract(...), runs nothing:
            // PHP refuses to call those dynamically.
            $inner = $this->next($index + 1, $close);
            $callable = null !== $inner && $this->is($inner, \T_ELLIPSIS) && null === $this->next($inner + 1, $close);
            if (!$callable && ('extract' === $resolved || 'compact' === $resolved || (\in_array($resolved, InFileValueResolver::PARSING, true) && !$this->passesTwo($index, $close)))) {
                $this->bailScope($index);
            } elseif (InFileValueResolver::DEFINING === $resolved) {
                $this->define($index, $close, $context->functionNames($function), $context, $this->isSilenced($callee, $close));
            } elseif (InFileValueResolver::ASKING_DEFINED === $resolved) {
                $asked = CallArguments::find($this->tokens, $index + 1, \count($this->tokens), 0, ['constant_name'], $this->closers);
                $name = null === $asked ? null : $this->expression($asked[0], $asked[1], $context);
                $this->values->askDefined(null !== $name && ValueExpr::LITERAL === $name->kind ? $name->value : null);
            } elseif (('array_walk' === $resolved || 'array_walk_recursive' === $resolved) && !$this->walksLiteralArray($index, $close)) {
                // array_walk() over an object writes each of its properties,
                // private ones included, from any scope.
                $this->values->writeAnyProperty(null);
            }
        }

        if (null !== $function && isset(InFileValueResolver::CALLING[Ascii::lower($context->resolveFunction($function))])) {
            $this->holdClosures($index, $close, $context->functionNames($function));
        }

        if (!$this->watchesWrites) {
            return;
        }

        // The code a call of the file level runs may write its variables:
        // an attribute runs none where it stands.
        if (InFileValueResolver::FILE === $scope && $index > $this->attributeEnd) {
            $this->values->call($this->offsets[$close]);
        }

        foreach ($this->split($index + 1, $close) as [$from, $to]) {
            $value = $this->argumentValue($from, $to);
            if (null === $value || isset($this->patternArguments[$value])) {
                continue;
            }

            // A variable no pattern argument names, with no property watched.
            $token = $this->tokens[$value];
            if (!$this->watchesProperties && \is_array($token) && \T_VARIABLE === $token[0] && !isset($this->watchedVariables[$token[1]])) {
                continue;
            }

            // $this passed: the callee may write any property of it, as
            // array_walk($this, ...) does, private ones included.
            if (\is_array($token) && '$this' === $token[1] && null === $this->next($value + 1, $to)) {
                $this->values->writeAnyProperty($this->classAt($index));

                continue;
            }

            $written = $this->fetchArgument($value, $to);
            if (null === $byValue) {
                $this->writeBackward($written, $scope, $this->offsets[$close]);
            } else {
                $this->values->byValue($byValue, fn () => $this->writeBackward($written, $scope, $this->offsets[$close]));
            }
        }
    }

    /**
     * Marks the closures and the arrow functions written as a callback of
     * the call whose parentheses are at $open and $close, a call to a
     * function of PHP that calls it and lets it go, with the functions
     * the call may reach. One written as any other argument is handed to
     * the callback, or refused: it is not marked.
     *
     * @param non-empty-list<string> $names
     */
    private function holdClosures(int $open, int $close, array $names): void
    {
        $function = $names[\count($names) - 1];
        $ranges = $this->split($open + 1, $close);
        // A trailing comma leaves an empty slot.
        $last = $ranges[\count($ranges) - 1];
        if (null === $this->next($last[0], $last[1])) {
            array_pop($ranges);
        }

        // How many arguments the call passes, when each stands at its
        // position: a name or a spread leaves the last ones unknown.
        $count = \count($ranges);
        foreach ($ranges as [$from, $to]) {
            $start = $this->next($from, $to);
            if (null === $start || $start !== $this->argumentValue($from, $to)) {
                $count = null;

                break;
            }
        }

        foreach ($ranges as $position => [$from, $to]) {
            // A spread passes no closure written here.
            $start = $this->next($from, $to);
            $value = null === $start || $this->is($start, \T_ELLIPSIS) ? null : $this->argumentValue($from, $to);
            $name = null === $start || $value === $start ? null : PhpTokens::identifier($this->tokens[$start]);
            $bounds = null === $value || !InFileValueResolver::callsArgument($function, null === $name ? $position : null, $name, $count) ? null : $this->bounds($value, $to);
            if (null === $bounds) {
                continue;
            }

            [$first, $last] = $bounds;
            if ($this->is($first, \T_STATIC)) {
                $first = $this->next($first + 1, $last + 1) ?? $first;
            }

            // An arrow function runs to the end of the argument; a
            // closure is the whole of it when its body ends it.
            if ($this->is($first, \T_FN) || ($this->is($first, \T_FUNCTION) && $this->closureEnd($first) === $last)) {
                $this->heldClosures[$first] = $names;
            }
        }
    }

    /**
     * The brace closing the body of the closure whose "function" is at
     * $index; null when it has none.
     */
    private function closureEnd(int $index): ?int
    {
        $body = $this->bodyOf($index);

        return null !== $body && '{' === $this->tokens[$body] ? $this->closers[$body] ?? null : null;
    }

    /**
     * Where the "fn" or the "function" at $index leaves the expression
     * around it to go on: at the "=>" of an arrow function, which its body
     * follows, or at the end of the body of a closure. The "?" and the ":"
     * before it are of a return type, not of a ternary.
     */
    private function signatureEnd(int $index): ?int
    {
        return $this->is($index, \T_FN) ? $this->bodyOf($index) : $this->closureEnd($index);
    }

    /**
     * The "=>", the "{" or, with no body, the ";" that ends the signature of
     * the function whose keyword is at $index.
     */
    private function bodyOf(int $index): ?int
    {
        $i = $this->next($index + 1);
        if (null !== $i && $this->isAmpersand($i)) {
            $i = $this->next($i + 1);
        }

        if (null === $i || '(' !== $this->tokens[$i]) {
            return null;
        }

        // The use list and the return type, then the body.
        $i = $this->next(($this->closers[$i] ?? $i) + 1);
        while (null !== $i && '{' !== $this->tokens[$i] && ';' !== $this->tokens[$i] && !$this->is($i, \T_DOUBLE_ARROW)) {
            $i = $this->next((PhpTokens::opensNesting($this->tokens[$i]) ? ($this->closers[$i] ?? $i) : $i) + 1);
        }

        return $i;
    }

    /**
     * Whether the "new" at $index gives its class arguments, in a
     * parenthesis read as a call of its own: new Foo(), new class() {},
     * new ($class)(), as opposed to new Foo and new class {}.
     */
    private function takesArguments(int $index): bool
    {
        $i = $this->next($index + 1);
        while (null !== $i && $this->is($i, \T_ATTRIBUTE)) {
            $i = $this->next(($this->closers[$i] ?? $i) + 1);
        }

        if (null === $i) {
            return false;
        }

        if ('(' === $this->tokens[$i]) {
            $i = $this->next(($this->closers[$i] ?? $i) + 1);
        } else {
            // A name, static or class, or a variable and what it leads to.
            $i = $this->next($i + 1);
            while (null !== $i && ('[' === $this->tokens[$i] || PhpTokens::isObjectOrStaticOperator($this->tokens[$i]))) {
                $i = $this->next(('[' === $this->tokens[$i] ? $this->closers[$i] ?? $i : $this->next($i + 1) ?? $i) + 1);
            }
        }

        return null !== $i && '(' === $this->tokens[$i];
    }

    /**
     * Whether array_walk() walks a literal array: its first argument, or
     * the one named "array". A spread first may pass anything.
     */
    private function walksLiteralArray(int $open, int $close): bool
    {
        foreach ($this->split($open + 1, $close) as $position => [$from, $to]) {
            $first = $this->next($from, $to);
            $name = null === $first ? null : PhpTokens::identifier($this->tokens[$first]);
            $colon = null === $name || null === $first ? null : $this->next($first + 1, $to);
            if (null !== $colon && ':' === $this->tokens[$colon]) {
                if ('array' === $name) {
                    return $this->isArrayLiteral($colon + 1, $to);
                }
            } elseif (0 === $position) {
                return null !== $first && !$this->is($first, \T_ELLIPSIS) && $this->isArrayLiteral($from, $to);
            }
        }

        return false;
    }

    /**
     * Whether "@" stands before the call from $first to $last, the
     * parentheses around it left out.
     */
    private function isSilenced(int $first, int $last): bool
    {
        $before = $this->previous($first - 1);
        while (null !== $before && '(' === $this->tokens[$before] && isset($this->closers[$before]) && $this->next($last + 1) === $this->closers[$before]) {
            $last = $this->closers[$before];
            $before = $this->previous($before - 1);
        }

        return null !== $before && '@' === $this->tokens[$before];
    }

    /**
     * define('NAME', value), the name a literal: a constant when the call
     * reaches the function of PHP. Silenced, it keeps the value the project
     * gave the constant first, as one behind defined() does.
     *
     * @param list<string> $names the lowercase functions the call may reach
     */
    private function define(int $open, int $close, array $names, NameResolutionContext $context, bool $silenced): void
    {
        $arguments = $this->split($open + 1, $close);
        if (2 !== \count($arguments)) {
            return;
        }

        $name = $this->next($arguments[0][0], $arguments[0][1]);
        $value = $this->argumentValue(...$arguments[1]);
        $nameToken = null === $name ? null : $this->tokens[$name];
        if (null === $name || null === $value || $value !== $this->next($arguments[1][0], $arguments[1][1]) || null !== $this->next($name + 1, $arguments[0][1])
            || !\is_array($nameToken) || \T_CONSTANT_ENCAPSED_STRING !== $nameToken[0]) {
            return;
        }

        $constant = PhpTokens::stringValue($nameToken[1]);
        if ('' !== $constant) {
            $this->values->define($names, $constant, $this->expression($arguments[1][0], $arguments[1][1], $context));
            if ($silenced) {
                $this->values->askDefined($constant);
            }
        }
    }

    /**
     * Where the value of an argument in [$from, $to) starts, past its name
     * and its spread; null for an empty slot.
     */
    private function argumentValue(int $from, int $to): ?int
    {
        $first = $this->next($from, $to);
        if (null === $first) {
            return null;
        }

        if ($this->is($first, \T_ELLIPSIS)) {
            return $this->next($first + 1, $to);
        }

        $colon = null === PhpTokens::identifier($this->tokens[$first]) ? null : $this->next($first + 1, $to);
        if (null !== $colon && ':' === $this->tokens[$colon]) {
            return $this->next($colon + 1, $to);
        }

        return $first;
    }

    /**
     * The last token of the variable, property or offset chain starting at
     * $start ($a, $a->b['c'], $a->b()->c), or null when no chain starts
     * there or it ends on a call.
     */
    private function chainEnd(int $start, int $limit): ?int
    {
        if (!$this->is($start, \T_VARIABLE)) {
            return null;
        }

        $end = $start;
        $call = false;
        while (true) {
            $next = $this->next($end + 1, $limit);
            if (null === $next) {
                return $call ? null : $end;
            }

            // An offset, or a call on what precedes: $a->b()[0] is an offset again.
            if ('[' === $this->tokens[$next] || '(' === $this->tokens[$next]) {
                $call = '(' === $this->tokens[$next];
                $end = $this->closers[$next] ?? $limit;

                continue;
            }

            if (!$this->isObjectOperator($next)) {
                return $call ? null : $end;
            }

            $member = $this->next($next + 1, $limit);
            if (null === $member || ('{' !== $this->tokens[$member] && null === PhpTokens::identifier($this->tokens[$member]) && !$this->is($member, \T_VARIABLE))) {
                return null;
            }

            $end = '{' === $this->tokens[$member] ? $this->closers[$member] ?? $limit : $member;
            $call = false;
        }
    }

    /**
     * The last token of the argument starting at $first, up to $to, when
     * the argument is a variable, a property or an offset, whatever its
     * receiver: what a call may take by reference. Null otherwise.
     */
    private function fetchArgument(int $first, int $to): ?int
    {
        $last = $this->previous($to - 1, $first);

        // The parentheses around an argument are no part of it.
        while (null !== $last && '(' === $this->tokens[$first] && ($this->closers[$first] ?? null) === $last) {
            $first = $this->next($first + 1, $last) ?? $last;
            $last = $this->previous($last - 1, $first);
        }

        return null !== $last && $this->fetchStart($last) === $first ? $last : null;
    }

    /**
     * Where the variable, property or offset expression ending at $last
     * starts ($a, $a->b['c'], f()->d, ($x)->e, Foo::$p->q), or null when
     * no such expression ends there: a call, a literal, a constant.
     */
    private function fetchStart(int $last): ?int
    {
        $token = $this->tokens[$last];
        $before = $this->previous($last - 1);
        $opener = $this->openers[$last] ?? null;
        $beforeOpener = null === $opener ? null : $this->previous($opener - 1);
        $member = null !== $before && $this->isObjectOperator($before);
        $fetch = match (true) {
            // Foo::$p and $$p lead to no write: the walk finds that.
            \is_array($token) && \T_VARIABLE === $token[0] => true,
            ']' === $token => null !== $beforeOpener && $this->endsOperand($beforeOpener),
            '}' === $token => null !== $beforeOpener && $this->isObjectOperator($beforeOpener),
            default => $member && null !== PhpTokens::identifier($token),
        };

        $i = $last;
        while ($fetch && null !== $i) {
            $token = $this->tokens[$i];
            $before = $this->previous($i - 1);
            $opener = $this->openers[$i] ?? null;
            $beforeOpener = null === $opener ? null : $this->previous($opener - 1);

            if (\is_array($token) && \T_VARIABLE === $token[0] || null !== PhpTokens::identifier($token)) {
                // ->member, ->$member, Foo::$static, Foo::method(): the receiver comes before.
                if (null !== $before && PhpTokens::isObjectOrStaticOperator($this->tokens[$before])) {
                    $i = $this->previous($before - 1);

                    continue;
                }

                // $$name; new Foo()->bar
                return null !== $before && ('$' === $this->tokens[$before] || $this->is($before, \T_NEW)) ? $before : $i;
            }

            // "<?php" stands before any opener.
            if (null === $opener || null === $beforeOpener) {
                return $i;
            }

            // ->{...}, ${...}
            if ('}' === $token) {
                if ('$' === $this->tokens[$beforeOpener]) {
                    return $beforeOpener;
                }

                $i = $this->isObjectOperator($beforeOpener) ? $this->previous($beforeOpener - 1) : null;

                continue;
            }

            // An offset of an operand, or a call on it; else a parenthesised
            // expression or an array literal heads the chain.
            if ($this->endsOperand($beforeOpener)) {
                $i = $beforeOpener;

                continue;
            }

            return $opener;
        }

        return null;
    }

    /**
     * Mark what the expression ending at $index, written to, may change:
     * the variable at its root, the property names along it, everything a
     * destructuring names.
     *
     * @param int|null $at where the call the expression is passed to ends, when a call may write it
     */
    private function writeBackward(?int $index, ?int $scope, ?int $at = null): void
    {
        while (null !== $index) {
            $token = $this->tokens[$index];
            $before = $this->previous($index - 1);

            if (')' === $token) {
                $opener = $this->openers[$index] ?? null;
                $beforeOpener = null === $opener ? null : $this->previous($opener - 1);
                if (null === $opener) {
                    return;
                }

                // list(...) = ...
                if (null !== $beforeOpener && $this->is($beforeOpener, \T_LIST)) {
                    $this->writeEverything($opener, $index, $scope);

                    return;
                }

                // A call's result; or a parenthesis around the target.
                if (null !== $beforeOpener && $this->endsOperand($beforeOpener)) {
                    return;
                }

                $index = $this->previous($index - 1, $opener + 1);

                continue;
            }

            if (\is_array($token) && \T_VARIABLE === $token[0]) {
                // ->$name: any property of the class.
                if (null !== $before && $this->isObjectOperator($before)) {
                    $this->values->writeAnyProperty($this->classAt($index));
                    $index = $this->previous($before - 1);

                    continue;
                }

                if (null !== $scope && (null === $before || (!$this->is($before, \T_DOUBLE_COLON) && '$' !== $this->tokens[$before]))) {
                    $this->values->bail($scope, substr($token[1], 1), $at);
                }

                return;
            }

            if (']' === $token) {
                $opener = $this->openers[$index] ?? null;
                $beforeOpener = null === $opener ? null : $this->previous($opener - 1);
                if (null === $opener) {
                    return;
                }

                if (null !== $beforeOpener && $this->endsOperand($beforeOpener)) {
                    $index = $beforeOpener;

                    continue;
                }

                $this->writeEverything($opener, $index, $scope);

                return;
            }

            if ('}' === $token) {
                $opener = $this->openers[$index] ?? null;
                $beforeOpener = null === $opener ? null : $this->previous($opener - 1);
                // ->{$name}, ->{'name'}: any property of the class.
                if (null !== $beforeOpener && $this->isObjectOperator($beforeOpener)) {
                    $this->values->writeAnyProperty($this->classAt($index));
                    $index = $this->previous($beforeOpener - 1);

                    continue;
                }

                return;
            }

            $name = PhpTokens::identifier($token);
            if (null !== $name && null !== $before && $this->isObjectOperator($before)) {
                $this->values->writeProperty($name);
                $index = $this->previous($before - 1);

                continue;
            }

            return;
        }
    }

    /**
     * Mark every variable and property name in [$from, $to): a
     * destructuring, a foreach target.
     */
    private function writeEverything(int $from, int $to, ?int $scope): void
    {
        for ($i = $from; $i < $to; $i++) {
            $token = $this->tokens[$i];
            if (PhpTokens::isIgnorable($token)) {
                continue;
            }

            $before = $this->previous($i - 1);
            // ->$name, ->{...}: any property of the class.
            if (null !== $before && $this->isObjectOperator($before) && ('{' === $token || $this->is($i, \T_VARIABLE))) {
                $this->values->writeAnyProperty($this->classAt($i));
            }

            if (\is_array($token) && \T_VARIABLE === $token[0]) {
                if (null !== $scope && (null === $before || !$this->is($before, \T_DOUBLE_COLON))) {
                    $this->values->bail($scope, substr($token[1], 1));
                }

                continue;
            }

            $name = PhpTokens::identifier($token);
            $after = $this->next($i + 1, $to);
            if (null !== $name && null !== $before && $this->isObjectOperator($before) && (null === $after || '(' !== $this->tokens[$after])) {
                $this->values->writeProperty($name);
            }
        }
    }

    private function bailVariables(int $open, int $close, ?int $scope): void
    {
        if (null === $scope) {
            return;
        }

        for ($i = $open + 1; $i < $close; $i++) {
            $token = $this->tokens[$i];
            if (\is_array($token) && \T_VARIABLE === $token[0]) {
                $this->values->bail($scope, substr($token[1], 1));
            }
        }
    }

    private function bailScope(int $index): void
    {
        $scope = $this->scopeAt($index);
        if (null !== $scope) {
            $this->values->bailScope($scope);
        }
    }

    /**
     * The ranges of the items separated by top-level commas in [$start,
     * $end).
     *
     * @return list<array{int, int}>
     */
    private function split(int $start, int $end): array
    {
        $ranges = [];
        $from = $start;
        for ($i = $start; $i < $end; $i++) {
            $token = $this->tokens[$i];
            if (',' === $token) {
                $ranges[] = [$from, $i];
                $from = $i + 1;
            } elseif (PhpTokens::opensNesting($token)) {
                $i = $this->closers[$i] ?? $end;
            }
        }

        $ranges[] = [$from, $end];

        return $ranges;
    }

    /**
     * The first top-level token of [$start, $end) the test accepts.
     *
     * @param \Closure(array{int, string, int}|string): bool $test
     */
    private function find(int $start, int $end, \Closure $test): ?int
    {
        for ($i = $start; $i < $end; $i++) {
            $token = $this->tokens[$i];
            if ($test($token)) {
                return $i;
            }

            if (PhpTokens::opensNesting($token)) {
                $i = $this->closers[$i] ?? $end;
            }
        }

        return null;
    }

    /**
     * In the chain of "&&", "and", "||" or "or" the operator at $index
     * starts, what follows an operand runs only where it holds, or fails.
     */
    private function operandGuards(int $index, NameResolutionContext $context): void
    {
        $scope = $this->scopeAt($index);
        $operands = null === $scope ? null : $this->conditions->chain($index);
        if (null === $scope || null === $operands) {
            return;
        }

        $holds = $this->is($index, \T_BOOLEAN_AND, \T_LOGICAL_AND);
        $end = $this->lastByte($operands[\count($operands) - 1][1]);
        foreach ($operands as $rank => [$first, $last]) {
            if (isset($operands[$rank + 1])) {
                $this->values->guard($scope, $this->conditions->of($first, $last, $context), $holds, $this->offsets[$first], $this->offsets[$operands[$rank + 1][0]], $end);
            }
        }
    }

    /**
     * An "if" and its "elseif" and "else" branches, braced or of one
     * statement, from its keyword: each branch runs where its condition
     * holds, and what follows a condition in the chain where it fails.
     * "if (<condition>) return;" (or "throw", "continue", "break",
     * "exit"), alone and standing among the statements of a list, leaves
     * the rest of the list to where the condition fails. The alternative
     * syntax is not read.
     */
    private function ifGuards(int $index, NameResolutionContext $context): void
    {
        $scope = $this->scopeAt($index);
        $before = $this->previous($index - 1);
        if (null === $scope || (null !== $before && $this->is($before, \T_ELSE))) {
            return;
        }

        // Each branch: its condition, where the condition starts, and the
        // first and last token of its body.
        $branches = [];
        $else = null;
        $keyword = $index;
        while (true) {
            $open = $this->next($keyword + 1);
            $close = null !== $open && '(' === $this->tokens[$open] ? $this->closers[$open] ?? null : null;
            $body = null === $close ? null : $this->next($close + 1);
            $bodyEnd = null === $body || ':' === $this->tokens[$body] ? null : $this->wholeStatementEnd($body);
            if (null === $open || null === $close || null === $body || null === $bodyEnd) {
                break;
            }

            $branches[] = [$this->conditions->of($open + 1, $close - 1, $context), $this->offsets[$open], $body, $bodyEnd];
            $after = $this->next($bodyEnd + 1);
            $next = null !== $after && $this->is($after, \T_ELSE) ? $this->next($after + 1) : null;
            if (null !== $after && $this->is($after, \T_ELSEIF)) {
                $keyword = $after;
            } elseif (null !== $next && $this->is($next, \T_IF)) {
                $keyword = $next;
            } else {
                $elseEnd = null === $next || ':' === $this->tokens[$next] ? null : $this->wholeStatementEnd($next);
                $else = null === $next || null === $elseEnd ? null : [$next, $elseEnd];

                break;
            }
        }

        if ([] === $branches) {
            return;
        }

        $end = $this->lastByte(null === $else ? $branches[\count($branches) - 1][3] : $else[1]);
        foreach ($branches as $rank => [$condition, $since, $body, $bodyEnd]) {
            $this->values->guard($scope, $condition, true, $since, $this->offsets[$body], $this->lastByte($bodyEnd));
            $next = $branches[$rank + 1][1] ?? (null === $else ? null : $this->offsets[$else[0]]);
            if (null !== $next) {
                $this->values->guard($scope, $condition, false, $since, $next, $end);
            }
        }

        [$condition, $since, $body, $bodyEnd] = $branches[0];
        $rest = 1 === \count($branches) && null === $else && $this->leaves($body, $bodyEnd)
            && (null === $before || \in_array($this->tokens[$before], [';', '{', '}', ':'], true) || $this->is($before, \T_OPEN_TAG))
            ? $this->restOfList($bodyEnd) : null;
        if (null !== $rest) {
            $this->values->guard($scope, $condition, false, $since, $rest[0], $rest[1]);
        }
    }

    /**
     * Whether the body from $body to $end is one statement that leaves
     * the block: "return", "throw", "continue", "break" or "exit", braced
     * or not.
     */
    private function leaves(int $body, int $end): bool
    {
        if ('{' !== $this->tokens[$body]) {
            return $this->is($body, ...self::LEAVES);
        }

        $first = $this->next($body + 1, $end);

        return null !== $first && $this->is($first, ...self::LEAVES) && $this->next($this->statementEnd($first, $end) + 1) === $end;
    }

    /**
     * The first and last byte of the statements that follow the one
     * ending at $end in its list, up to the end of the list; null when
     * none follows, or when the file leaves a bracket open there. A
     * structure of the alternative syntax is stepped over to its closing
     * keyword. The end of a list is read once, for all the early exits it
     * holds.
     *
     * @return array{int, int}|null
     */
    private function restOfList(int $end): ?array
    {
        $first = $this->next($end + 1);
        if (null === $first) {
            return null;
        }

        if (isset($this->inList[$first])) {
            $last = $this->listEnds[$this->inList[$first]];

            return null === $last ? null : [$this->offsets[$first], $last];
        }

        $rank = \count($this->listEnds);
        $last = null;
        for ($i = $first; null !== $i; $i = $this->next($i + 1)) {
            $token = $this->tokens[$i];
            if (')' === $token || ']' === $token || '}' === $token || $this->is($i, ...self::ENDS_A_LIST) || $this->endsAlternativeBranch($i)) {
                break;
            }

            $this->inList[$i] = $rank;
            $structure = $this->is($i, ...self::ALTERNATIVE_STRUCTURES) ? $this->afterCondition($i) : null;
            $alternative = null !== $structure && ':' === $this->tokens[$structure];
            if ($alternative || PhpTokens::opensNesting($token)) {
                $closer = $alternative ? $this->wholeStatementEnd($i) : $this->closers[$i] ?? null;
                if (null === $closer) {
                    $last = null;

                    break;
                }

                $last = $i = $closer;

                continue;
            }

            $last = $i;
        }

        $this->listEnds[] = null === $last ? null : $this->lastByte($last);

        return null === $last ? null : [$this->offsets[$first], $this->lastByte($last)];
    }

    /**
     * Whether the token is the "else:" or the "elseif (...):" of a
     * structure of the alternative syntax.
     */
    private function endsAlternativeBranch(int $index): bool
    {
        $after = $this->is($index, \T_ELSE) ? $this->next($index + 1) : ($this->is($index, \T_ELSEIF) ? $this->afterCondition($index) : null);

        return null !== $after && ':' === $this->tokens[$after];
    }

    /**
     * Whether the arguments between the parentheses at $open and $close are
     * two at least, none of them spread.
     */
    private function passesTwo(int $open, int $close): bool
    {
        $commas = 0;
        for ($i = $open + 1; $i < $close; $i++) {
            if (PhpTokens::opensNesting($this->tokens[$i])) {
                $i = $this->closers[$i] ?? $close;
            } elseif ($this->is($i, \T_ELLIPSIS)) {
                return false;
            } elseif (',' === $this->tokens[$i] && null !== $this->next($i + 1, $close)) {
                $commas++;
            }
        }

        return $commas > 0;
    }

    /**
     * The last byte of the token.
     */
    private function lastByte(int $index): int
    {
        $token = $this->tokens[$index];

        return $this->offsets[$index] + \strlen(\is_array($token) ? $token[1] : $token) - 1;
    }

    /**
     * The ";" ending the statement that starts at $index; the limit, where
     * the source is cut short before one: the statement runs up to it.
     */
    private function statementEnd(int $index, int $limit): int
    {
        for ($i = $index; $i < $limit; $i++) {
            $token = $this->tokens[$i];
            if (';' === $token) {
                return $i;
            }

            if (PhpTokens::opensNesting($token)) {
                $i = $this->closers[$i] ?? $limit;
            }
        }

        return $limit;
    }

    private function lineAt(int $offset): int
    {
        if (null === $this->newlines) {
            $this->newlines = [];
            $length = \strlen($this->content);
            for ($at = strcspn($this->content, "\r\n"); $at < $length; $at += 1 + strcspn($this->content, "\r\n", $at + 1)) {
                // "\r\n" ends one line, at its last byte.
                if ("\r\n" !== substr($this->content, $at, 2)) {
                    $this->newlines[] = $at;
                }
            }
        }

        // The newlines before the offset, by bisection.
        $low = 0;
        $high = \count($this->newlines);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->newlines[$middle] < $offset) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low + 1;
    }

    /**
     * @param list<array{int, int}> $ranges
     */
    private static function contains(array $ranges, int $index): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($index >= $from && $index <= $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * The next significant token of the file from $start, before $end.
     */
    private function next(int $start, ?int $end = null): ?int
    {
        return PhpTokens::nextSignificant($this->tokens, $start, $end ?? \PHP_INT_MAX);
    }

    /**
     * The previous significant token of the file from $start, not before $floor.
     */
    private function previous(int $start, int $floor = 0): ?int
    {
        return PhpTokens::previousSignificant($this->tokens, $start, $floor);
    }

    private function isPreceded(int $index, int $id): bool
    {
        $before = $this->previous($index - 1);

        return null !== $before && $this->is($before, $id);
    }

    private function is(int $index, int ...$ids): bool
    {
        $token = $this->tokens[$index];

        return \is_array($token) && \in_array($token[0], $ids, true);
    }

    private function isAmpersand(int $index): bool
    {
        return $this->is($index, \T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG);
    }

    private function isObjectOperator(int $index): bool
    {
        return $this->is($index, \T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR);
    }

    /**
     * Whether the token ends an operand an offset may follow: $a[...],
     * $a->b[...], f()[...], "abc"[...]. After the head of an if or of a
     * loop, and after a block, a statement starts: [$a, $b] = f().
     */
    private function endsOperand(int $index): bool
    {
        $token = $this->tokens[$index];
        if (')' === $token || '}' === $token) {
            $opener = $this->openers[$index] ?? null;
            $before = null === $opener ? null : $this->previous($opener - 1);
            if (null === $before) {
                return ')' === $token;
            }

            return ')' === $token
                ? !$this->is($before, \T_IF, \T_ELSEIF, \T_WHILE, \T_FOR, \T_FOREACH, \T_DECLARE)
                : '$' === $this->tokens[$before] || PhpTokens::isObjectOrStaticOperator($this->tokens[$before]);
        }

        if (']' === $token || $this->is($index, \T_VARIABLE, \T_CONSTANT_ENCAPSED_STRING) || null !== PhpTokens::name($token)) {
            return true;
        }

        $before = $this->previous($index - 1);

        return null !== PhpTokens::identifier($token) && null !== $before && PhpTokens::isObjectOrStaticOperator($this->tokens[$before]);
    }
}
