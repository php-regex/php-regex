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

namespace PHPRegex\LanguageServer\Converter;

use PHPRegex\Parser\Engine\LibraryPcre;

/**
 * Text of the user's files written into markdown, drawn as written.
 *
 * @internal
 */
final class Markdown
{
    /**
     * The characters CommonMark or GitHub-flavoured markdown read as
     * syntax: links, images, HTML, entities, code spans, emphasis,
     * strikethrough, tables, headings, lists, quotes and setext underlines;
     * ":" and "." too, which a bare address is linked by. CommonMark draws
     * a backslash before any ASCII punctuation as the character alone.
     */
    private const SYNTAX = ['\\', '`', '*', '_', '[', ']', '(', ')', '#', '+', '-', '.', '!', '<', '>', '|', '&', '~', '=', ':'];

    /**
     * The text escaped to be drawn as written, each line break a hard
     * break; a line break that ends the text is dropped.
     */
    public static function text(string $text): string
    {
        $escapes = [];
        foreach (self::SYNTAX as $character) {
            $escapes[$character] = '\\'.$character;
        }
        $escapes["\r\n"] = "\\\n";
        $escapes["\r"] = "\\\n";
        $escapes["\n"] = "\\\n";

        return strtr(rtrim($text, "\r\n"), $escapes);
    }

    /**
     * The text in a code fence one backtick longer than the longest run of
     * backticks it holds, three at least: no line of the text closes it.
     */
    public static function fence(string $text, string $info = ''): string
    {
        $longest = 2;
        LibraryPcre::matchAll('/`++/', $text, $runs);
        foreach ($runs[0] as $run) {
            $longest = max($longest, \strlen($run));
        }
        $fence = str_repeat('`', $longest + 1);

        return "{$fence}{$info}\n{$text}\n{$fence}";
    }
}
