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

/**
 * The regex patterns a PHP source hands to the functions the linter reads:
 * delimiters and modifiers included, in the order they are written.
 */
final class SourcePatterns
{
    /**
     * @param string $source PHP code; a snippet may omit its opening tag
     *
     * @return list<string>
     */
    public static function read(string $source): array
    {
        $patterns = [];
        foreach ((new TokenBasedExtractionStrategy())->extractSource(self::withOpeningTag($source)) as $occurrence) {
            // An occurrence that holds no pattern is a source the memory budget refused: no pattern was found.
            if ('' !== $occurrence->pattern) {
                $patterns[] = $occurrence->pattern;
            }
        }

        return $patterns;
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
     * where a tokenization here would be a fatal error.
     *
     * @return string the source, or "<?php" and a line break before it
     */
    private static function withOpeningTag(string $source): string
    {
        $offset = 0;
        while (false !== ($at = strpos($source, '<?', $offset))) {
            $offset = $at + 2;
            $token = token_get_all(substr($source, $at, 6))[0] ?? null;

            if (\is_array($token) && (\T_OPEN_TAG === $token[0] || \T_OPEN_TAG_WITH_ECHO === $token[0])) {
                return $source;
            }
        }

        return "<?php\n".$source;
    }
}
