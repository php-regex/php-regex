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

use PHPRegex\Parser\Engine\LibraryPcre;

/**
 * The regex patterns a PHP source hands to the functions the linter reads:
 * delimiters and modifiers included, in the order they are written.
 *
 * A pattern handed over through a variable follows the rule of the lint:
 * inside a function, every call reads it; at the top level of a file, only
 * the call that follows its assignment at once — any other call between
 * the two leaves the variable unread.
 *
 * The reading raises nothing. A source memory_limit does not afford — too
 * large, or too dense for the tokens the engine builds of it —, or whose
 * brackets nest more than a thousand deep, is read as no pattern, as one the
 * lint reports unreadable.
 */
final class SourcePatterns
{
    /**
     * Bytes of memory the engine and the extraction build for one token of
     * a source, at most: measured on PHP 8.4, from 144 ("f(1);") to 530
     * (" a") a token.
     */
    private const TOKEN_COST = 600;

    /**
     * @param string $source PHP code; a snippet may omit its opening tag
     *
     * @return list<string>
     */
    public static function read(string $source): array
    {
        // Before a token of it is built, and before the source is copied or
        // scanned: a source memory_limit cannot hold a few times over is
        // no source to read (the budget of the extraction, by bytes), and
        // one that passes it may still be too dense for its tokens
        // (self::affordsTokens()).
        if (!MemoryBudget::allows($source, MemoryBudget::TOKENIZE_FACTOR) || !self::affordsTokens($source)) {
            return [];
        }
        $patterns = [];
        foreach ((new TokenBasedExtractionStrategy())->extractSource(self::withOpeningTag($source)) as $occurrence) {
            // An occurrence that could not be read — a source the memory budget refused — holds its reason and no pattern.
            if (null === $occurrence->unread) {
                $patterns[] = $occurrence->pattern;
            }
        }

        return $patterns;
    }

    /**
     * Whether memory_limit affords the tokens of a source. The budget of
     * the extraction counts 60 bytes of memory a byte of source, and the
     * engine builds an array per token: a dense source that budget lets
     * through — 500 KB of " a" under 128M, measured — is a fatal error,
     * which no caller catches and which takes the process down. So the
     * tokens are counted here before one is built, by their boundaries: a
     * run of word characters, a run of whitespace, or any other character.
     * Each is at least one token for the engine, and the runs are at least
     * as many as its tokens — an operator, a string, a comment or a
     * variable of several characters is one token for it and several runs
     * here —, so the count never underestimates. The scan copies the source
     * once and builds nothing a token: what it costs is time, and little.
     */
    private static function affordsTokens(string $source): bool
    {
        // The library's own regex, under PHP's default limits whatever the caller set: under a backtrack limit of 1 the count gave up at once, read no token, and let through the source it exists to refuse. Each token is counted, none is kept; a count that is none is no room.
        $tokens = null;
        LibraryPcre::replace('/\w+|\s+|[^\w\s]/', '', $source, \PHP_INT_MAX, $tokens);

        return \is_int($tokens) && MemoryBudget::allowsSize($tokens, self::TOKEN_COST);
    }

    /**
     * The source as the extraction reads it: one that opens PHP nowhere is a
     * snippet, and gets an opening tag.
     *
     * Whether it opens PHP is asked of the engine's own tokenizer, never of
     * a search for "<?php": "<?= " and a short tag open PHP too, and
     * "<?php;" opens nothing. The tokens are named, never numbered, since
     * their ids differ between engines. Each "<?" is asked about on the six
     * bytes that start with it, all the lexer reads to decide, "<?php" and
     * the byte after it, since nothing before an opening tag is anything but
     * inline HTML. The source itself is thus never tokenized here: one too
     * large for memory_limit is left to the extraction, which refuses it,
     * where a tokenization here would be a fatal error. It is left to it
     * without the tag, too: the tag would be a second copy of the whole
     * source, and a source that nearly fills the limit cannot pay for two —
     * a fatal error of the copy, too, could not be caught. The budget is
     * the extraction's own, asked here first.
     *
     * @return string the source, or "<?php" and a line break before it
     */
    private static function withOpeningTag(string $source): string
    {
        if (!MemoryBudget::allows($source, MemoryBudget::TOKENIZE_FACTOR)) {
            return $source;
        }
        $offset = 0;
        while (false !== ($at = strpos($source, '<?', $offset))) {
            $offset = $at + \strlen('<?');
            $token = token_get_all(substr($source, $at, \strlen("<?php\n")))[0] ?? null;

            if (\is_array($token) && (\T_OPEN_TAG === $token[0] || \T_OPEN_TAG_WITH_ECHO === $token[0])) {
                return $source;
            }
        }

        return "<?php\n".$source;
    }
}
