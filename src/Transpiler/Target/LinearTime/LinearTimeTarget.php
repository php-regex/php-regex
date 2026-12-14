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

namespace PHPRegex\Transpiler\Target\LinearTime;

use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Text\Bytes;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\Target\TargetInterface;
use PHPRegex\Transpiler\TranspileContext;

/**
 * What the targets of the linear-time engines share: the printer, and the
 * flags a pattern is given. Neither language has a regex literal: the
 * pattern is a string, and its flags are written before it, "(?ims)".
 *
 * @internal
 */
abstract class LinearTimeTarget implements TargetInterface
{
    public function compile(RegexNode $ast, TranspileContext $context): string
    {
        return $ast->accept(new LinearTimePrinter($context, $this->engine()));
    }

    public function mapFlags(string $flags, TranspileContext $context): string
    {
        $unsupported = [];
        foreach (Bytes::split($flags) as $flag) {
            $note = match ($flag) {
                'i', 'm', 's', 'u' => null,
                'D' => 'Applied /D: "$" is written for the end of the subject alone.',
                'x' => 'Applied /x (extended mode): whitespace and comments were removed during compilation.',
                'U' => 'Applied /U (ungreedy): greedy and lazy quantifiers were swapped.',
                'S' => 'Dropped /S: PHP has ignored it since 7.3, under PCRE2.',
                default => '',
            };

            if ('' === $note) {
                $unsupported[] = $flag;
            } elseif (null !== $note) {
                $context->addNote($note);
            }
        }

        if ([] !== $unsupported) {
            throw new TranspileException('Unsupported PCRE flag(s) for '.$this->engine()->language().': '.implode(', ', $unsupported).'.');
        }

        // A flag the pattern itself asks for, as "(*ANYCRLF)" asks Rust for
        // its CRLF mode, stands before the pattern's own.
        $required = '';
        foreach ($context->getRequiredFlags() as $flag => $reason) {
            $required .= $flag;
            $context->addNote($reason);
        }

        return $required.LinearTimePrinter::engineFlags($flags);
    }

    abstract protected function engine(): LinearTimeEngine;

    /**
     * The pattern with its flags written before it, as both engines take
     * them.
     */
    protected static function withFlags(string $pattern, string $flags): string
    {
        return ('' === $flags ? '' : '(?'.$flags.')').$pattern;
    }
}
