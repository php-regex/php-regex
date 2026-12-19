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

namespace PHPRegex\Cli\Command;

use PHPRegex\Cli\GlobalOptionsParser;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\JsonRequest;
use PHPRegex\Cli\Option\Arguments;
use PHPRegex\Cli\Option\Option;
use PHPRegex\Cli\Option\Options;
use PHPRegex\Cli\Output;
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\Exception\LexerException;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Toolkit\Console\PatternDisplay;

/**
 * Draws strings a pattern matches, or near misses it refuses, each checked
 * by PCRE2's interpreter, the running one. The strings alone go to stdout, one a line, as
 * they are, so that they can be piped into a file of test data; the JSON
 * document is the form to read, which loses no byte of them.
 *
 * @internal
 */
final class GenerateCommand extends AbstractCommand implements JsonCommandInterface
{
    /**
     * The bytes of the longest string the generator draws: the fewest a
     * string holds is no more than that, whatever the pattern.
     */
    private const LONGEST_STRING = 1048576;

    /**
     * @param resource|null $stdin where "-" reads the pattern from; STDIN by default
     */
    public function __construct(private $stdin = null) {}

    public function getName(): string
    {
        return 'generate';
    }

    public function getAliases(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return 'Draw strings a pattern matches, or near misses it refuses';
    }

    /**
     * The options of the command, which its help lists.
     */
    public static function options(): Options
    {
        return new Options(Arguments::LoosePattern, [
            Option::value('--count', '<n>', 'How many strings, no two alike (default: 1)'),
            Option::value('--seed', '<n>', 'Seed of the random source: the same seed draws the same strings'),
            Option::value('--min-length', '<n>', 'The fewest characters a string holds (default: 0)'),
            Option::value('--max-length', '<n>', 'The most characters a string holds (default: any number)'),
            Option::flag('--near-miss', 'Draw strings the pattern refuses, one edit away from a match'),
            Option::value('--format', '<format>', 'Output format (console, json)'),
            Option::flag('--json', 'Same as --format=json'),
            ...GlobalOptionsParser::target(),
        ], "Usage: regex generate <pattern> [--count=N] [--seed=N] [--min-length=N] [--max-length=N] [--near-miss] [--format=console|json]\n");
    }

    public function run(Input $input, Output $output): int
    {
        $json = JsonRequest::in($input->args);
        $usage = self::options()->usage;
        $arguments = self::options()->parse($input->args);
        if (null !== $arguments->error) {
            return $this->usageError($output, $arguments->error, $usage, $json);
        }

        // --json and --format name the same thing: the last one wins.
        $format = JsonRequest::format($input->args) ?? 'console';
        if (!\in_array($format, ['console', 'json'], true)) {
            return $this->usageError($output, 'Invalid value for --format. Use console or json.', $usage, $json);
        }

        $count = self::whole($arguments->value('--count') ?? '1', 1);
        if (null === $count) {
            return $this->usageError($output, 'The --count value must be a positive integer.', $usage, $json);
        }

        $seed = self::whole($arguments->value('--seed') ?? '0', \PHP_INT_MIN);
        if (null === $seed) {
            return $this->usageError($output, 'The --seed value must be an integer.', $usage, $json);
        }
        // No seed is not the seed 0: each run then draws other strings.
        $seed = $arguments->has('--seed') ? $seed : null;

        $minLength = self::whole($arguments->value('--min-length') ?? '0', 0);
        if (null === $minLength) {
            return $this->usageError($output, 'The --min-length value must be an integer of 0 or more.', $usage, $json);
        }
        if ($minLength > self::LONGEST_STRING) {
            return $this->usageError($output, \sprintf('The --min-length value cannot pass %d, the bytes of the longest string drawn.', self::LONGEST_STRING), $usage, $json);
        }

        $maxLength = self::whole($arguments->value('--max-length') ?? (string) \PHP_INT_MAX, 0);
        if (null === $maxLength) {
            return $this->usageError($output, 'The --max-length value must be an integer of 0 or more.', $usage, $json);
        }
        if ($maxLength < $minLength) {
            return $this->usageError($output, 'The --max-length value cannot be below the --min-length value.', $usage, $json);
        }
        // No most is any number of characters.
        $maxLength = $arguments->has('--max-length') ? $maxLength : null;

        // "-" in place of the pattern: one a shell would mangle is piped.
        // After "--" it is the pattern, as every argument there is.
        $pattern = $arguments->argument();
        if ('-' === $pattern && !$arguments->argumentIsLiteral()) {
            $pattern = $this->piped();
            if ('' === $pattern) {
                return $this->usageError($output, 'Missing pattern: the standard input holds none.', $usage, $json);
            }
        }

        $range = $this->resolveTarget($input, $output, $json);
        if (null === $range) {
            return self::INVALID;
        }
        $regex = $range->regex;
        // The strings are the product, with no banner: stderr says what
        // resolving the target noticed.
        $this->reportNotices($output, $range);

        $nearMiss = $arguments->has('--near-miss');
        $generator = new SampleGenerator($regex->parser(), seed: $seed);

        try {
            $samples = $nearMiss
                ? $generator->generateNearMisses($pattern, $count, $minLength, $maxLength)
                : $generator->generateDistinct($pattern, $count, $minLength, $maxLength);
        } catch (LexerException|LimitException|ParserException $e) {
            // The parser points into the pattern, which the display spells out.
            return self::noAnswer($output, $e->getMessage(), PatternDisplay::message($regex, $e->getMessage(), $pattern), $json);
        } catch (SampleGenerationException $e) {
            return self::noAnswer($output, $e->getMessage(), $e->getMessage(), $json);
        }

        if ($json) {
            // JSON carries no byte that is not UTF-8: one sample that
            // holds such a byte, and every sample is written in
            // hexadecimal, which reads back to its bytes.
            $utf8 = [] === array_filter($samples, static fn (string $sample): bool => !mb_check_encoding($sample, 'UTF-8'));
            $points = $range->points($pattern);
            $output->writeDocument(JsonDocument::encode([
                'pattern' => $pattern,
                'samples' => $utf8 ? $samples : array_map(bin2hex(...), $samples),
                'encoding' => $utf8 ? 'utf-8' : 'hex',
                'near_miss' => $nearMiss,
                'seed' => $seed,
                'min_length' => $minLength,
                'max_length' => $maxLength,
                'target' => $range->target->toArray(),
                'range' => $points,
            ]));

            // stdout holds the document alone: what the range finds goes
            // to stderr, as on the console.
            return $this->reportRange($output, $range, $pattern, self::exitCodeOverRange($points, self::SUCCESS));
        }

        // The strings are what the command prints, not a status line: quiet
        // mode keeps them. Their bytes are written as they are.
        $output->writeDocument(implode("\n", $samples)."\n");

        return $this->reportRange($output, $range, $pattern, self::SUCCESS);
    }

    /**
     * Report a pattern the command has no strings for, exit 1: as the JSON
     * error envelope, stage "pattern", when the command line asked for
     * JSON.
     *
     * @param string $shown the message as the console shows it
     */
    private static function noAnswer(Output $output, string $message, string $shown, bool $json): int
    {
        if ($json) {
            $output->writeDocument(JsonDocument::error($message, JsonDocument::STAGE_PATTERN));
        } else {
            $output->writeError($output->errorText('Error: '.$shown)."\n");
        }

        return self::FAILURE;
    }

    /**
     * The pattern the standard input holds, without the line break that
     * ends it: a pattern holds the ones it means inside its delimiters.
     */
    private function piped(): string
    {
        $stream = $this->stdin ?? (\defined('STDIN') ? \STDIN : null);
        $piped = \is_resource($stream) ? (string) stream_get_contents($stream) : '';
        if (!str_ends_with($piped, "\n")) {
            return $piped;
        }

        return substr($piped, 0, str_ends_with($piped, "\r\n") ? -2 : -1);
    }

    /**
     * The whole number a value spells, of the fewest asked for or more:
     * digits, after a minus sign for a negative one, as the integer writes
     * itself. Null for anything else: a sign or a space before it, zeros
     * in front, a number no integer holds.
     */
    private static function whole(string $value, int $fewest): ?int
    {
        $digits = str_starts_with($value, '-') ? substr($value, 1) : $value;
        if (!Ascii::isDigit($digits) || (string) (int) $value !== $value) {
            return null;
        }

        return (int) $value < $fewest ? null : (int) $value;
    }
}
