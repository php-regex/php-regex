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

namespace PHPRegex\Parser\Analysis;

use PHPRegex\Parser\Hir\AlternationHir;
use PHPRegex\Parser\Hir\CaptureHir;
use PHPRegex\Parser\Hir\ConcatHir;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Hir\RepetitionHir;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Text\Bytes;

/**
 * The strings every match of a pattern holds: a subject that lacks one of
 * them cannot match, so a str_contains() guard may turn it away before the
 * engine runs, as RE2's prefilter does.
 *
 * Unlike LiteralExtractor, which collects what a match may start with, this
 * keeps only what every match must hold: "/foobar|foobaz/" requires "fooba".
 *
 *     (new RequiredLiteralAnalyzer())->analyze($parser->parse('/foo\d+bar/')); // ['foo', 'bar']
 *
 * The strings are those of the target, the running PHP's PCRE2 unless one is
 * named: a letter one release asks for, another may take in either case.
 */
final class RequiredLiteralAnalyzer
{
    private bool $unicode = false;
    private ?PcreTarget $target = null;

    public function __construct(?PcreTarget $target = null)
    {
        $this->target = $target;
    }

    /**
     * @return list<string> the strings, longest runs first in pattern order,
     *                      none inside another
     */
    public function analyze(RegexNode $ast): array
    {
        $this->unicode = $ast->isUnicode();

        return $this->maximal($this->required((new HirTranslator($this->target))->translate($ast)));
    }

    /**
     * @return list<string>
     */
    private function required(Hir $hir): array
    {
        $properties = $hir->properties;
        if (null !== $properties->literal) {
            return [$this->text($properties->literal)];
        }

        switch (true) {
            case true === $hir instanceof ConcatHir:
                $required = $this->concat($hir);
                break;
            case true === $hir instanceof AlternationHir:
                $required = $this->shared($hir);
                break;
            case true === $hir instanceof RepetitionHir:
                $required = $hir->min > 0 ? $this->required($hir->body) : [];
                break;
            case true === $hir instanceof CaptureHir:
                $required = $this->required($hir->body);
                break;
            default:
                $required = [];
                break;
        }

        return array_merge($required, [$this->text($properties->prefix), $this->text($properties->suffix)]);
    }

    /**
     * A run of exact text grows with what the part before it always ends
     * with and what the part after it always starts with. Nothing is
     * required past a part a "(*ACCEPT)" may end the match in.
     *
     * @return list<string>
     */
    private function concat(ConcatHir $hir): array
    {
        $required = [];
        $run = '';
        foreach ($hir->parts as $part) {
            $literal = $part->properties->literal;
            if (null !== $literal) {
                $run .= $this->text($literal);

                continue;
            }

            $required[] = $run.$this->text($part->properties->prefix);
            $required = array_merge($required, $this->required($part));
            if ($part->properties->accepts) {
                return $required;
            }

            $run = $this->text($part->properties->suffix);
        }
        $required[] = $run;

        return $required;
    }

    /**
     * What every branch requires, by equal strings.
     *
     * @return list<string>
     */
    private function shared(AlternationHir $hir): array
    {
        $branches = $hir->branches;
        $shared = $this->maximal($this->required(array_shift($branches)));
        foreach ($branches as $branch) {
            $shared = array_values(array_intersect($shared, $this->maximal($this->required($branch))));
        }

        return $shared;
    }

    /**
     * @param list<int> $codePoints
     */
    private function text(array $codePoints): string
    {
        $text = '';
        foreach ($codePoints as $codePoint) {
            $text .= $this->unicode ? mb_chr($codePoint, 'UTF-8') : \chr($codePoint);
        }

        return $text;
    }

    /**
     * The non-empty strings, each once, without those another one holds. Only
     * a longer string holds another: each is looked for once, in all the
     * longer ones together.
     *
     * @param list<string> $strings
     *
     * @return list<string>
     */
    private function maximal(array $strings): array
    {
        $byLength = [];
        foreach (array_unique($strings) as $index => $string) {
            if ('' !== $string) {
                $byLength[\strlen($string)][$index] = $string;
            }
        }
        krsort($byLength);

        $maximal = [];
        $longer = '';
        foreach ($byLength as $sameLength) {
            $added = '';
            foreach ($sameLength as $index => $string) {
                // Written in UTF-8, where no string is found across two others:
                // the byte between them starts no character of it.
                $text = $this->unicode ? $string : Utf8::encode(array_map(\Closure::fromCallable('ord'), Bytes::split($string)), true);
                if (false === strpos($longer, $text)) {
                    $maximal[$index] = $string;
                    $added .= "\xFF".$text;
                }
            }
            $longer .= $added;
        }
        ksort($maximal);

        return array_values($maximal);
    }
}
