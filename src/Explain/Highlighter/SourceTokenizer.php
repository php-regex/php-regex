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

namespace PHPRegex\Explain\Highlighter;

use PHPRegex\Parser\DelimitedPattern;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Exception\InternalFailureException;
use PHPRegex\Parser\Exception\LexerException;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Lexer;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\ClassSetOperationNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\VersionConditionNode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Token\Token;
use PHPRegex\Parser\Token\TokenType;

/**
 * Reads a delimited pattern into highlight tokens that cover each of its
 * bytes once, as it is written. Three passes, each linear: the delimiters
 * and the modifiers are cut off, the lexer gives each byte of the body a
 * role, and the tree the parser reads refines what the lexer leaves as
 * plain text (a group's name, the letters of inline flags, a comment and
 * the white space x skips). An invalid pattern is shown whole, the token
 * where it fails marked. Nothing is rewritten: the text of the tokens, one
 * after the other, is the pattern.
 *
 * @internal Highlighter writes the tokens
 */
final class SourceTokenizer
{
    private const WHITESPACE = " \t\n\r\v\f";

    // The white space a class inside an extended class skips, as xx does.
    private const CLASS_BLANKS = " \t";

    // The letters of inline flags.
    private const LETTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /**
     * @var array<int, HighlightRole> the role of each byte of the pattern
     */
    private array $roles = [];

    /**
     * @var array<int, int> the depth of the group each byte of a group's tokens belongs to
     */
    private array $depths = [];

    /**
     * @var array<int, int> the pair id at the first byte of an opening or a closing token
     */
    private array $pairs = [];

    /**
     * @var array<int, true> the last byte of a closing token
     */
    private array $closes = [];

    /**
     * @var array<int, string> why the pattern fails, at each byte marked as the error
     */
    private array $messages = [];

    private int $pair = 0;

    public function __construct(private readonly RegexParser $parser) {}

    /**
     * @return list<HighlightToken>
     */
    public function tokenize(string $regex): array
    {
        $length = \strlen($regex);
        if (0 === $length) {
            return [];
        }

        try {
            $delimited = DelimitedPattern::fromDelimited($regex, $this->parser->target());
        } catch (InternalFailureException $exception) {
            // The library gave up, which says nothing of the pattern.
            throw $exception;
        } catch (ParserException $exception) {
            return $this->refusedModifier($regex, $exception) ?? [new HighlightToken(HighlightRole::Error, 0, $length, message: $exception->getMessage())];
        } catch (ExceptionInterface $exception) {
            return [new HighlightToken(HighlightRole::Error, 0, $length, message: $exception->getMessage())];
        }

        $bodyStart = strspn($regex, self::WHITESPACE) + 1;
        $body = $delimited->pattern;
        $bodyEnd = $bodyStart + \strlen($body);
        if ($bodyEnd >= $length || substr($regex, $bodyStart, \strlen($body)) !== $body) {
            return [new HighlightToken(HighlightRole::Error, 0, $length, message: 'The pattern has no closing delimiter.')];
        }

        $this->roles = [];
        $this->depths = [];
        $this->pairs = [];
        $this->closes = [];
        $this->messages = [];
        $this->pair = 0;

        $this->cutDelimiters($regex, $bodyStart, $bodyEnd);
        $this->readBody($regex, $body, $delimited->flags, $bodyStart);

        return $this->tokens($length);
    }

    /**
     * A modifier PHP refuses fails alone: the pattern before it is read as
     * any other, and the modifiers after it keep their role.
     *
     * @return list<HighlightToken>|null
     */
    private function refusedModifier(string $regex, ParserException $exception): ?array
    {
        if (!str_starts_with($exception->errorCode->value, 'regex.flag.') || null === $exception->offset) {
            return null;
        }

        $at = strspn($regex, self::WHITESPACE) + 1 + $exception->offset;
        $length = \strlen($regex);
        if ($at >= $length) {
            return null;
        }

        // What stands before the modifier has its delimiters: it is read as
        // any pattern.
        $tokens = (new self($this->parser))->tokenize(substr($regex, 0, $at));

        // PHP names the byte; the character it opens is shown whole.
        $width = self::characterLength($regex, $at);
        $tokens[] = new HighlightToken(HighlightRole::Error, $at, $width, message: $exception->getMessage());
        for ($i = $at + $width; $i < $length; $i += $width) {
            $width = self::characterLength($regex, $i);
            $tokens[] = new HighlightToken(str_contains(self::WHITESPACE, $regex[$i]) ? HighlightRole::Whitespace : HighlightRole::Flag, $i, $width);
        }

        return $tokens;
    }

    /**
     * How many bytes the character at $offset holds: one for ASCII, and for
     * a byte that opens no UTF-8 character.
     */
    private static function characterLength(string $text, int $offset): int
    {
        $lead = \ord($text[$offset]);
        // 0xC0 and 0xC1 open no character: UTF-8 writes none so short.
        $width = match (true) {
            $lead >= 0xF0 => 4,
            $lead >= 0xE0 => 3,
            $lead >= 0xC2 => 2,
            default => 1,
        };

        return 1 === $width || !mb_check_encoding(substr($text, $offset, $width), 'UTF-8') ? 1 : $width;
    }

    private function cutDelimiters(string $regex, int $bodyStart, int $bodyEnd): void
    {
        for ($i = 0; $i < $bodyStart - 1; $i++) {
            $this->roles[$i] = HighlightRole::Whitespace;
        }

        $this->roles[$bodyStart - 1] = HighlightRole::Delimiter;
        $this->roles[$bodyEnd] = HighlightRole::Delimiter;
        for ($i = $bodyEnd + 1, $length = \strlen($regex); $i < $length; $i++) {
            $this->roles[$i] = str_contains(self::WHITESPACE, $regex[$i]) ? HighlightRole::Whitespace : HighlightRole::Flag;
        }
    }

    private function readBody(string $regex, string $body, string $flags, int $bodyStart): void
    {
        $lexer = new Lexer($this->parser->target());
        $lexerError = null;

        try {
            /** @var list<Token> $tokens */
            $tokens = LibraryPcre::run(static fn (): array => $lexer->tokenize($body, $flags)->getTokens());
        } catch (LexerException $exception) {
            $tokens = $lexer->tokensRead();
            $lexerError = $exception;
        }

        $unclosed = $this->readTokens($tokens, $bodyStart, 0);

        if (null !== $lexerError) {
            // The rest of the body, from the token the lexer refused or the
            // class left open, fails.
            $from = min($lexer->refusedTokenStart() ?? self::lastUnclosedClass($tokens, $unclosed) ?? self::endOfTokens($tokens), \strlen($body) - 1);
            if (str_contains($flags, 'u') || StartOptions::turnUtfOn($body)) {
                // Read by code points, the last byte fails with its character.
                while ($from > 0 && 0x80 === (\ord($body[$from]) & 0xC0)) {
                    $from--;
                }
            }

            // Unless PCRE meets a fault before it, in what the lexer read:
            // the error it reports is that one. A group of letters left
            // open, "(*atomic:", is named by its opening, as any group.
            $validation = $this->parser->validate($regex);
            $first = null === $validation->offset || $validation->offset > $from + 1 || $validation->errorCode === $lexerError->errorCode || $validation->isLimit()
                ? null
                : $this->failingToken($tokens, $unclosed, $validation->errorCode, $validation->offset, $body, $lexer, $flags);
            $message = (string) $validation->error;
            if (ErrorCode::GroupUnclosed === $lexerError->errorCode && ErrorCode::GroupUnclosed === $validation->errorCode) {
                $first = self::innermostOpen($tokens, $unclosed);
                $message = $lexerError->getMessage();
            }

            if (null !== $first && $first->position < $from) {
                $this->refinePrefix($regex, $body, $bodyStart, $lexer, $flags, $first->position, $tokens);
                $this->markFailing($first, $bodyStart, $message);
                $this->keepMatchedPairs();

                return;
            }

            $this->refinePrefix($regex, $body, $bodyStart, $lexer, $flags, $from, $tokens);
            $this->markError($bodyStart + $from, $bodyStart + \strlen($body), $lexerError->getMessage());
            $this->keepMatchedPairs();

            return;
        }

        // The verdict on a valid pattern carries its tree: one read.
        $validation = $this->parser->validate($regex);
        if (null !== $validation->ast) {
            $this->refine($validation->ast, $body, $bodyStart, $lexer, $flags, \strlen($body));
            $this->keepMatchedPairs();

            return;
        }

        $result = $this->parser->parseTolerant($regex);
        $error = $result->errors[0] ?? null;
        if ($error instanceof LimitException) {
            // Past one of the library's limits the tree is not read: the
            // lexer's roles stay, and the pattern is no invalid one.
            $this->keepMatchedPairs();

            return;
        }

        if (null === $error) {
            $this->refine($result->ast, $body, $bodyStart, $lexer, $flags, \strlen($body));

            // A tree the parser reads can still be one PCRE refuses: a
            // lookbehind of no bounded length, numbers out of order in a
            // quantifier, a reference to no group.
            if (!$validation->isLimit()) {
                $this->markFailing($this->failingToken($tokens, $unclosed, $validation->errorCode, $validation->offset ?? \strlen($body), $body, $lexer, $flags), $bodyStart, (string) $validation->error);
            }

            $this->keepMatchedPairs();

            return;
        }

        $failing = $this->failingToken($tokens, $unclosed, $error->errorCode, $error->offset ?? \strlen($body), $body, $lexer, $flags);
        $this->refinePrefix($regex, $body, $bodyStart, $lexer, $flags, $failing->position ?? 0, $tokens);
        $this->markFailing($failing, $bodyStart, $error->getMessage());
        $this->keepMatchedPairs();
    }

    /**
     * What stands before the failing token is read as the pattern it would
     * be alone, when it is one, or else what stands before the outermost
     * group or class open there; what follows keeps the lexer's roles.
     *
     * @param list<Token> $tokens
     */
    private function refinePrefix(string $regex, string $body, int $bodyStart, Lexer $lexer, string $flags, int $until, array $tokens): void
    {
        foreach (array_unique([$until, self::outermostOpenAt($tokens, $until)]) as $cut) {
            $prefix = $this->parser->parseTolerant(substr($regex, 0, $bodyStart + $cut).$regex[$bodyStart + \strlen($body)].$flags);
            if (!$prefix->hasErrors()) {
                $this->refine($prefix->ast, $body, $bodyStart, $lexer, $flags, $cut);

                return;
            }
        }
    }

    /**
     * Where the outermost group or class still open at $offset starts, an
     * atomic group of letters "(*atomic:" left open included: $offset where
     * none is.
     *
     * @param list<Token> $tokens
     */
    private static function outermostOpenAt(array $tokens, int $offset): int
    {
        /** @var list<array{int, bool}> $open where each opens, and whether it is a group */
        $open = [];
        foreach ($tokens as $token) {
            if ($token->position >= $offset) {
                break;
            }

            if (\in_array($token->type, [TokenType::GroupOpen, TokenType::GroupModifierOpen, TokenType::CommentOpen], true) || self::opensALetterGroup($token)) {
                $open[] = [$token->position, true];
            } elseif (TokenType::CharClassOpen === $token->type) {
                $open[] = [$token->position, false];
            } elseif ((TokenType::GroupClose === $token->type || TokenType::CharClassClose === $token->type) && [] !== $open && $open[\count($open) - 1][1] === (TokenType::GroupClose === $token->type)) {
                array_pop($open);
            }
        }

        return [] === $open ? $offset : $open[0][0];
    }

    /**
     * "(*atomic:" the lexer read alone: its group is left open.
     */
    private static function opensALetterGroup(Token $token): bool
    {
        return TokenType::PcreVerb === $token->type && str_ends_with($token->value, ':');
    }

    /**
     * The token PCRE names: a group left open is its innermost opening
     * parenthesis. PCRE's offset is past the fault, but for a lookbehind,
     * which it names by where the lookbehind starts, and for a character
     * after "(?" that opens no group, which it names where it stands. In a
     * construct the lexer reads whole, the token it holds there.
     *
     * @param list<Token> $tokens
     * @param list<int>   $unclosed
     */
    private function failingToken(array $tokens, array $unclosed, ?ErrorCode $code, int $offset, string $body, Lexer $lexer, string $flags): ?Token
    {
        $open = ErrorCode::GroupUnclosed === $code ? self::innermostOpen($tokens, $unclosed) : null;
        if (null !== $open) {
            return $open;
        }

        $at = ErrorCode::GroupSyntax === $code || (null !== $code && str_starts_with($code->value, 'regex.lookbehind.')) ? $offset : max(0, $offset - 1);
        $token = self::tokenAt($tokens, $at);

        return null === $token ? null : $this->tokenWithin($token, $at, $body, $lexer, $flags);
    }

    /**
     * The innermost group or class left open: an opening parenthesis, a
     * bracket, or "(*atomic:" the lexer read alone.
     *
     * @param list<Token> $tokens
     * @param list<int>   $unclosed
     */
    private static function innermostOpen(array $tokens, array $unclosed): ?Token
    {
        $open = [] !== $unclosed ? $tokens[$unclosed[\count($unclosed) - 1]] : null;
        foreach ($tokens as $token) {
            if (self::opensALetterGroup($token) && (null === $open || $token->position > $open->position)) {
                $open = $token;
            }
        }

        return $open;
    }

    /**
     * The token at $at in what a construct the lexer reads whole holds,
     * "(*atomic:...)", "(*sr:...)" or "(?[...])"; the construct itself
     * where $at is on its marker.
     */
    private function tokenWithin(Token $token, int $at, string $body, Lexer $lexer, string $flags): Token
    {
        $text = substr($body, $token->position, $token->sourceLength);
        $colon = strpos($text, ':');
        if (TokenType::PcreVerb === $token->type && false !== $colon && $colon > 2 && str_ends_with($text, ')') && strspn($text, 'abcdefghijklmnopqrstuvwxyz_', 2) === $colon - 2) {
            // A group of letters; a verb's name is in capitals.
            $from = $token->position + $colon + 1;
            $to = $token->end() - 1;
        } elseif (TokenType::ExtendedClass === $token->type && str_ends_with($text, '])')) {
            $from = $token->position + 3;
            $to = $token->end() - 2;
        } else {
            return $token;
        }

        if ($at < $from || $at >= $to) {
            return $token;
        }

        try {
            /** @var list<Token> $inner */
            $inner = LibraryPcre::run(static fn (): array => $lexer->tokenizePart($body, $from, $to - $from, $flags)->getTokens());
        } catch (LexerException) {
            return $token;
        }

        $found = self::tokenAt($inner, $at - $from);

        return null === $found ? $token : $this->tokenWithin(new Token($found->type, $found->value, $from + $found->position, $found->sourceLength), $at, $body, $lexer, $flags);
    }

    private function markFailing(?Token $failing, int $bodyStart, string $message): void
    {
        if (null === $failing) {
            // An empty body: the closing delimiter is where it fails.
            $this->markError($bodyStart, $bodyStart + 1, $message);

            return;
        }

        $this->markError($bodyStart + $failing->position, $bodyStart + $failing->end(), $message);
    }

    /**
     * Gives each byte the role of its lexer token, and pairs the parentheses
     * and the brackets.
     *
     * @param list<Token> $tokens tokens whose positions count from $at
     * @param int         $at     where the text they were read from starts in the delimited pattern
     * @param int         $groups how many groups hold the text
     *
     * @return list<int> the indexes of the tokens left open
     */
    private function readTokens(array $tokens, int $at, int $groups): array
    {
        /** @var list<array{int, int, bool}> $stack the index of each open token, its pair id, and whether it opens a group */
        $stack = [];
        /** @var list<array{int, int}> $comments where each comment starts and ends */
        $comments = [];
        $bodyStart = $at;

        foreach ($tokens as $index => $token) {
            if (0 === $token->sourceLength) {
                continue;
            }

            $role = self::roleOf($token->type);
            $depth = $groups;
            $start = $bodyStart + $token->position;
            switch ($token->type) {
                case TokenType::GroupOpen:
                case TokenType::GroupModifierOpen:
                case TokenType::CommentOpen:
                    $stack[] = [$index, ++$this->pair, true];
                    $this->pairs[$start] = $this->pair;
                    $depth = ++$groups;

                    break;

                case TokenType::CharClassOpen:
                    $stack[] = [$index, ++$this->pair, false];
                    $this->pairs[$start] = $this->pair;

                    break;

                case TokenType::GroupClose:
                case TokenType::CharClassClose:
                    $opensAGroup = TokenType::GroupClose === $token->type;
                    $top = [] !== $stack ? $stack[\count($stack) - 1] : null;
                    if (null !== $top && $top[2] === $opensAGroup) {
                        array_pop($stack);
                        if ($opensAGroup) {
                            $groups--;
                        }
                        if (TokenType::CommentOpen === $tokens[$top[0]]->type) {
                            // "(?#...)" is a comment whole, its parentheses
                            // no pair, whether the tree is read or not.
                            $comments[] = [$bodyStart + $tokens[$top[0]]->position, $bodyStart + $token->end()];
                        } else {
                            $this->pairs[$start] = $top[1];
                            $this->closes[$bodyStart + $token->end() - 1] = true;
                        }
                    }

                    break;

                default:
                    break;
            }

            for ($i = $start, $end = $bodyStart + $token->end(); $i < $end; $i++) {
                $this->roles[$i] = $role;
                if ($depth > 0) {
                    $this->depths[$i] = $depth;
                }
            }
        }

        foreach ($comments as [$from, $to]) {
            unset($this->pairs[$from]);
            for ($i = $from; $i < $to; $i++) {
                $this->roles[$i] = HighlightRole::Comment;
            }
        }

        return array_map(static fn (array $open): int => $open[0], $stack);
    }

    /**
     * @param list<Token> $tokens
     * @param list<int>   $unclosed
     */
    private static function lastUnclosedClass(array $tokens, array $unclosed): ?int
    {
        for ($i = \count($unclosed) - 1; $i >= 0; $i--) {
            if (TokenType::CharClassOpen === $tokens[$unclosed[$i]]->type) {
                return $tokens[$unclosed[$i]]->position;
            }
        }

        return null;
    }

    /**
     * @param list<Token> $tokens
     */
    private static function endOfTokens(array $tokens): int
    {
        $end = 0;
        foreach ($tokens as $token) {
            $end = max($end, $token->end());
        }

        return $end;
    }

    /**
     * The token that covers the offset, or the last one before it.
     *
     * @param list<Token> $tokens
     */
    private static function tokenAt(array $tokens, int $offset): ?Token
    {
        $before = null;
        foreach ($tokens as $token) {
            if (0 === $token->sourceLength) {
                continue;
            }
            if ($token->position <= $offset && $offset < $token->end()) {
                return $token;
            }
            if ($token->end() <= $offset) {
                $before = $token;
            }
        }

        return $before;
    }

    private function markError(int $from, int $to, string $message): void
    {
        for ($i = $from; $i < $to; $i++) {
            $this->roles[$i] = HighlightRole::Error;
            $this->messages[$i] = $message;
            unset($this->pairs[$i], $this->closes[$i]);
        }
    }

    /**
     * A pair stays where both its tokens are what pairs: a group's
     * parentheses, or a class's brackets. The parentheses of a reference,
     * a comment or a call pair with nothing.
     */
    private function keepMatchedPairs(): void
    {
        $seen = [];
        foreach ($this->pairs as $offset => $pair) {
            $seen[$pair][] = $offset;
        }

        foreach ($seen as $offsets) {
            $roles = array_map(fn (int $offset): HighlightRole => $this->roles[$offset], $offsets);
            $kept = 2 === \count($offsets) && $roles[0] === $roles[1] && (HighlightRole::Group === $roles[0] || HighlightRole::Bracket === $roles[0]);
            if (!$kept) {
                foreach ($offsets as $offset) {
                    unset($this->pairs[$offset]);
                }
            }
        }
    }

    /**
     * Refines the lexer's roles with what the tree says each part is, the
     * tree of the body up to $until.
     */
    private function refine(NodeInterface $root, string $body, int $bodyStart, Lexer $lexer, string $flags, int $until): void
    {
        /** @var array<int, true> $inLiterals */
        $inLiterals = [];
        $stack = [$root];
        while ([] !== $stack) {
            $node = array_pop($stack);
            $start = $node->getStartPosition();
            $end = $node->getEndPosition();

            if ($node instanceof LiteralNode) {
                for ($i = $start; $i < $end; $i++) {
                    $inLiterals[$i] = true;
                }
            } elseif ($node instanceof CommentNode) {
                $this->assign($bodyStart + $start, self::textOf($body, $node), HighlightRole::Comment);
            } elseif ($node instanceof CharLiteralNode) {
                $this->assign($bodyStart + $start, self::textOf($body, $node), HighlightRole::Escape);
            } elseif ($node instanceof GroupNode) {
                $this->refineGroup($node, $body, $bodyStart, $lexer, $flags);
            } elseif ($node instanceof ScriptRunNode || $node instanceof DefineNode) {
                $this->refineWrapper($node, $body, $bodyStart, $lexer, $flags);
            } elseif ($node instanceof ConditionalNode) {
                if ($node->condition instanceof BackrefNode) {
                    $this->refineCondition($node->condition, $body, $bodyStart);
                    $stack = [...$stack, $node->yes, $node->no];

                    continue;
                }
            } elseif ($node instanceof BackrefNode) {
                $this->refineReference(self::textOf($body, $node), $bodyStart + $start);
            } elseif ($node instanceof SubroutineNode) {
                $this->refineCall(self::textOf($body, $node), $bodyStart + $start, $node->reference);
            } elseif ($node instanceof VersionConditionNode) {
                $this->refineVersion(self::textOf($body, $node), $bodyStart + $start);
            } elseif ($node instanceof LimitMatchNode) {
                $this->refineLimit(self::textOf($body, $node), $bodyStart + $start);
            } elseif ($node instanceof PcreVerbNode) {
                $this->refineVerb(self::textOf($body, $node), $bodyStart + $start);
            } elseif ($node instanceof CalloutNode) {
                $this->refineCallout(self::textOf($body, $node), $bodyStart + $start, $node->isStringIdentifier);
            } elseif ($node instanceof ExtendedCharClassNode) {
                $this->refineExtendedClass($node, $body, $bodyStart, $lexer, $flags);

                continue;
            }

            foreach (array_reverse($node->getChildren()) as $child) {
                $stack[] = $child;
            }
        }

        // White space no literal holds is the white space x skips.
        for ($i = strcspn($body, self::WHITESPACE); $i < $until; $i += 1 + strcspn($body, self::WHITESPACE, $i + 1)) {
            if (!isset($inLiterals[$i]) && HighlightRole::Literal === ($this->roles[$bodyStart + $i] ?? null)) {
                $this->roles[$bodyStart + $i] = HighlightRole::Whitespace;
            }
        }
    }

    private function refineGroup(GroupNode $node, string $body, int $bodyStart, Lexer $lexer, string $flags): void
    {
        $start = $node->getStartPosition();
        $end = $node->getEndPosition();
        $childEnd = $node->child->getEndPosition();
        // The marker of the group's kind, "(", "(?<n>" or "(*atomic:", and its
        // ")": the white space x skips, a comment or a quote between them and
        // what the group holds keep their role. The groups a scan names
        // follow its marker.
        $opening = substr($body, $start, $node->child->getStartPosition() - $start);
        if (GroupType::ScanSubstring !== $node->type) {
            $opening = substr($opening, 0, 1 + strcspn($opening, self::WHITESPACE.'#\\(', 1));
        }
        $closeAt = $childEnd < $end ? $end - 1 : $end;
        $this->assign($bodyStart + $start, $opening, HighlightRole::Group);
        $this->assignLength($bodyStart + $closeAt, $end - $closeAt, HighlightRole::Group);

        if (str_starts_with($opening, '(*') && $closeAt < $end) {
            // "(*atomic:a+)" is one lexer token: its parentheses pair here,
            // and what it holds is read again.
            $depth = ($this->depths[$bodyStart + $start] ?? 0) + 1;
            $this->pairs[$bodyStart + $start] = ++$this->pair;
            $this->pairs[$bodyStart + $closeAt] = $this->pair;
            $this->closes[$bodyStart + $closeAt] = true;
            for ($i = $bodyStart + $start, $last = $i + \strlen($opening); $i < $last; $i++) {
                $this->depths[$i] = $depth;
            }
            $this->depths[$bodyStart + $closeAt] = $depth;
            $from = $start + \strlen($opening);
            $this->assignLength($bodyStart + $from, $closeAt - $from, HighlightRole::Literal);
            $this->readPart($body, $from, $closeAt, $bodyStart, $depth, $lexer, $flags);
        }

        if (null !== $node->name && '' !== $node->name && str_starts_with($opening, '(?')) {
            // "(?<n>", "(?'n'", "(?P<n>": the name ends one byte before
            // the opening does.
            $at = \strlen($opening) - \strlen($node->name) - 1;
            if (substr($opening, $at, \strlen($node->name)) === $node->name) {
                $this->assign($bodyStart + $start + $at, $node->name, HighlightRole::Name);
            }
        }

        if (null !== $node->flags && '' !== $node->flags && str_starts_with($opening, '(?')) {
            // The letters between "(?" and ":" or ")" are flags; "-" and "^"
            // stay the group's.
            $length = \strlen($opening);
            for ($i = strcspn($opening, self::LETTERS); $i < $length; $i += 1 + strcspn($opening, self::LETTERS, $i + 1)) {
                $this->assignLength($bodyStart + $start + $i, 1, HighlightRole::Flag);
            }
        }
    }

    /**
     * A node that wraps its children, "(*sr:...)" or "(?(DEFINE)...)": the
     * text before its first child and after its last.
     */
    private function refineWrapper(ScriptRunNode|DefineNode $node, string $body, int $bodyStart, Lexer $lexer, string $flags): void
    {
        $children = $node->getChildren();
        $start = $node->getStartPosition();
        $end = $node->getEndPosition();
        $openingEnd = [] !== $children ? $children[0]->getStartPosition() : $end - 1;
        $closingStart = [] !== $children ? $children[\count($children) - 1]->getEndPosition() : $end - 1;
        $opening = substr($body, $start, $openingEnd - $start);

        if ($node instanceof ScriptRunNode) {
            // The groups it holds count those around it, read before its
            // markers take their role.
            $depth = $this->depths[$bodyStart + $start] ?? 0;
            $this->assign($bodyStart + $start, $opening, HighlightRole::Keyword);
            $this->assignLength($bodyStart + $closingStart, $end - $closingStart, HighlightRole::Keyword);
            $this->readPart($body, $openingEnd, $closingStart, $bodyStart, $depth, $lexer, $flags);

            return;
        }

        $this->assign($bodyStart + $start, $opening, HighlightRole::Group);
        $this->assignLength($bodyStart + $closingStart, $end - $closingStart, HighlightRole::Group);
        $at = strpos($opening, 'DEFINE');
        if (false !== $at) {
            $this->assign($bodyStart + $start + $at, 'DEFINE', HighlightRole::Keyword);
        }
    }

    /**
     * The condition of "(?(1)...)", "(?(<n>)...)" or "(?('n')...)": the
     * group it names. "(?(R1)...)" is a call's, read as one.
     */
    private function refineCondition(BackrefNode $node, string $body, int $bodyStart): void
    {
        $start = $node->getStartPosition();
        $text = self::textOf($body, $node);
        $this->assign($bodyStart + $start, $text, HighlightRole::Group);
        $this->assign($bodyStart + $start + strspn($text, "<'"), trim($text, "<>'"), HighlightRole::Name);
    }

    /**
     * "\1" is a reference whole; "\k<n>", "\k{n}", "\k'n'", "\g{-1}",
     * "\g1" and "(?P=n)" are its marker around the group's name or number.
     */
    private function refineReference(string $text, int $at): void
    {
        $this->assign($at, $text, HighlightRole::Reference);

        // The name follows the first "<", "{", "'" or "=" past the first
        // byte; "\g1" has none, and its number follows "\g"; "\1" has
        // neither.
        $nameStart = 1 + strcspn($text, "<{'=", 1) + 1;
        if ($nameStart > \strlen($text)) {
            $nameStart = str_starts_with($text, '\g') ? 2 : \strlen($text);
        }
        $this->assignLength($at + $nameStart, strcspn($text, ">}')", $nameStart), HighlightRole::Name);
    }

    /**
     * "(?R)" and "(?0)" call the whole pattern; "(?1)", "(?-1)", "(?&n)",
     * "(?P>n)", "\g<n>", "\g'1'" and the condition "(?(R1)...)" are a
     * marker around a group's name or number.
     */
    private function refineCall(string $text, int $at, string $reference): void
    {
        $this->assign($at, $text, HighlightRole::Reference);
        if ('R' === $reference || '0' === $reference) {
            return;
        }

        if (str_starts_with($text, '(?')) {
            $nameStart = str_starts_with($text, '(?&') ? 3 : (str_starts_with($text, '(?P>') ? 4 : 2);
        } elseif (str_starts_with($text, 'R')) {
            // The condition "(?(R1)...)" or "(?(R&n)...)": the recursion
            // into a group, its number or its name after "R" or "R&".
            $nameStart = str_starts_with($text, 'R&') ? 2 : 1;
        } else {
            $nameStart = 3;
        }
        // "(?1(2))" returns group 2: the name stops before the list.
        $this->assignLength($at + $nameStart, strcspn($text, ">'()", $nameStart), HighlightRole::Name);
    }

    /**
     * "VERSION>=10.4": the keyword and its operator, then the release.
     */
    private function refineVersion(string $text, int $at): void
    {
        $release = strspn(strrev($text), '0123456789.');
        $this->assign($at, $text, HighlightRole::Keyword);
        $this->assignLength($at + \strlen($text) - $release, $release, HighlightRole::Number);
    }

    /**
     * "(*LIMIT_MATCH=10)", which the lexer reads as a keyword: its number.
     */
    private function refineLimit(string $text, int $at): void
    {
        $digits = strcspn($text, '=') + 1;
        $this->assignLength($at + $digits, strspn($text, '0123456789', $digits), HighlightRole::Number);
    }

    /**
     * "(*SKIP)", which the lexer reads as a keyword; "(*MARK:tag)" gives
     * its argument as a name.
     */
    private function refineVerb(string $text, int $at): void
    {
        $colon = strpos($text, ':');
        if (false !== $colon) {
            $this->assignLength($at + $colon + 1, \strlen($text) - $colon - 2, HighlightRole::Name);
        }
    }

    /**
     * "(?C7)", which the lexer reads as a keyword, gives its number,
     * "(?C"text")" its string as a name.
     */
    private function refineCallout(string $text, int $at, bool $isString): void
    {
        $this->assignLength($at + 3, \strlen($text) - 4, $isString ? HighlightRole::Name : HighlightRole::Number);
    }

    /**
     * "(?[ ... ])": its brackets and operators keep the lexer's role, and
     * each operand, a class, an escape or a type, is read as it is outside
     * one; the white space PCRE skips, around the operands and inside a
     * class, is white space.
     */
    private function refineExtendedClass(ExtendedCharClassNode $node, string $body, int $bodyStart, Lexer $lexer, string $flags): void
    {
        $operands = [$node->expression];
        while ([] !== $operands) {
            $operand = array_pop($operands);
            if ($operand instanceof ClassSetOperationNode) {
                array_push($operands, ...$operand->getChildren());
            } elseif ($operand instanceof PosixClassNode) {
                $this->assign($bodyStart + $operand->getStartPosition(), self::textOf($body, $operand), HighlightRole::CharType);
            } elseif ($operand instanceof CharLiteralNode) {
                // "\101" alone would read as a reference: here it is a
                // character.
                $this->assign($bodyStart + $operand->getStartPosition(), self::textOf($body, $operand), HighlightRole::Escape);
            } else {
                $this->readPart($body, $operand->getStartPosition(), $operand->getEndPosition(), $bodyStart, 0, $lexer, $flags);
            }
        }

        for ($i = $node->getStartPosition(), $end = $node->getEndPosition(); $i < $end; $i++) {
            $role = $this->roles[$bodyStart + $i];
            if ((HighlightRole::Bracket === $role && str_contains(self::WHITESPACE, $body[$i])) || (HighlightRole::Literal === $role && str_contains(self::CLASS_BLANKS, $body[$i]))) {
                $this->roles[$bodyStart + $i] = HighlightRole::Whitespace;
            }
        }
    }

    /**
     * Reads again the text of a construct the lexer gave one token, from
     * $from to $to in the body.
     */
    private function readPart(string $body, int $from, int $to, int $bodyStart, int $groups, Lexer $lexer, string $flags): void
    {
        try {
            /** @var list<Token> $tokens */
            $tokens = LibraryPcre::run(static fn (): array => $lexer->tokenizePart($body, $from, $to - $from, $flags)->getTokens());
        } catch (LexerException) {
            return;
        }

        $this->readTokens($tokens, $bodyStart + $from, $groups);
    }

    private static function textOf(string $body, NodeInterface $node): string
    {
        return substr($body, $node->getStartPosition(), $node->getEndPosition() - $node->getStartPosition());
    }

    private function assign(int $at, string $text, HighlightRole $role): void
    {
        $this->assignLength($at, \strlen($text), $role);
    }

    private function assignLength(int $at, int $length, HighlightRole $role): void
    {
        for ($i = $at, $end = $at + $length; $i < $end; $i++) {
            $this->roles[$i] = $role;
            if (HighlightRole::Group !== $role) {
                unset($this->depths[$i]);
            }
        }
    }

    private function groupDepth(int $offset): ?int
    {
        return HighlightRole::Group === $this->roles[$offset] ? ($this->depths[$offset] ?? null) : null;
    }

    private static function roleOf(TokenType $type): HighlightRole
    {
        return match ($type) {
            TokenType::Literal, TokenType::Eof => HighlightRole::Literal,
            TokenType::CharType, TokenType::Dot, TokenType::PosixClass, TokenType::UnicodeProp => HighlightRole::CharType,
            TokenType::GroupOpen, TokenType::GroupClose, TokenType::GroupModifierOpen => HighlightRole::Group,
            TokenType::CharClassOpen, TokenType::CharClassClose, TokenType::Range, TokenType::Negation, TokenType::ExtendedClass => HighlightRole::Bracket,
            TokenType::Quantifier => HighlightRole::Quantifier,
            TokenType::Alternation => HighlightRole::Alternation,
            TokenType::Anchor, TokenType::Assertion, TokenType::Keep => HighlightRole::Anchor,
            TokenType::Backref, TokenType::GReference => HighlightRole::Reference,
            TokenType::Unicode, TokenType::Octal, TokenType::OctalLegacy, TokenType::LiteralEscaped, TokenType::UnicodeNamed, TokenType::ControlChar => HighlightRole::Escape,
            TokenType::CommentOpen => HighlightRole::Comment,
            TokenType::PcreVerb, TokenType::Callout => HighlightRole::Keyword,
            TokenType::QuoteModeStart, TokenType::QuoteModeEnd => HighlightRole::Quote,
        };
    }

    /**
     * Runs of bytes with one role, cut where a pair opens or closes, and
     * where the depth of a group's token changes.
     *
     * @return list<HighlightToken>
     */
    private function tokens(int $length): array
    {
        // A byte no lexer token reached is plain text.
        for ($i = 0; $i < $length; $i++) {
            $this->roles[$i] ??= HighlightRole::Literal;
        }

        $tokens = [];
        $start = 0;
        for ($i = 1; $i <= $length; $i++) {
            $cut = $i === $length
                || $this->roles[$i] !== $this->roles[$start]
                || isset($this->pairs[$i])
                || isset($this->closes[$i - 1])
                || $this->groupDepth($i) !== $this->groupDepth($start)
                || ($this->messages[$i] ?? null) !== ($this->messages[$start] ?? null);
            if (!$cut) {
                continue;
            }

            $role = $this->roles[$start];
            $tokens[] = new HighlightToken(
                $role,
                $start,
                $i - $start,
                $this->groupDepth($start),
                $this->pairs[$start] ?? null,
                $this->messages[$start] ?? null,
            );
            $start = $i;
        }

        return $tokens;
    }
}
