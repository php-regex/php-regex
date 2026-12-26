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

use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Transform\HirToNfaTransformer;
use PHPRegex\Cli\GlobalOptionsParser;
use PHPRegex\Cli\Graph\GraphGenerator;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\Option\Arguments;
use PHPRegex\Cli\Option\Option;
use PHPRegex\Cli\Option\Options;
use PHPRegex\Cli\Output;
use PHPRegex\Linter\Formatter\ReportSpelling;
use PHPRegex\Parser\Exception\LexerException;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Toolkit\Console\PatternDisplay;
use PHPRegex\Toolkit\Regex;

/**
 * @internal
 */
final class GraphCommand extends AbstractCommand
{
    public function getName(): string
    {
        return 'graph';
    }

    public function getAliases(): array
    {
        return ['automata', 'nfa'];
    }

    public function getDescription(): string
    {
        return 'Generate a graph diagram (DOT/Mermaid) of the NFA';
    }

    /**
     * The options of the command, which its help lists.
     */
    public static function options(): Options
    {
        return new Options(Arguments::LoosePattern, [
            Option::value('--format', '<format>', 'Output format (dot, graphviz, mermaid)'),
            Option::value('--output', '<file>', 'Write the diagram to a file'),
            ...GlobalOptionsParser::target(),
        ], "Usage: regex graph <pattern> [--format=dot|graphviz|mermaid] [--output=<file>]\n");
    }

    public function run(Input $input, Output $output): int
    {
        $usage = self::options()->usage;
        $arguments = self::options()->parse($input->args);
        if (null !== $arguments->error) {
            return $this->usageError($output, $arguments->error, $usage);
        }

        $pattern = $arguments->argument();
        $format = Ascii::lower($arguments->value('--format') ?? 'dot');
        $outputFile = $arguments->value('--output');
        if (!\in_array($format, ['dot', 'graphviz', 'mermaid'], true)) {
            return $this->usageError($output, \sprintf("Unsupported format '%s'. Use --format=dot, --format=graphviz or --format=mermaid.", $format), $usage);
        }

        $range = $this->resolveTarget($input, $output);
        if (null === $range) {
            return self::INVALID;
        }

        // The graph is the product, with no banner: stderr says what
        // resolving the target noticed.
        $this->reportNotices($output, $range);

        return $this->reportRange($output, $range, $pattern, $this->draw($output, $range->regex, $pattern, $format, $outputFile));
    }

    /**
     * The graph of the floor's automaton, printed or written to its file.
     */
    private function draw(Output $output, Regex $regex, string $pattern, string $format, ?string $outputFile): int
    {
        try {
            $ast = $regex->parse($pattern);

            // We need to transform the pattern to an NFA manually here as
            // it's not exposed via the facade for just dumping.
            $transformer = new HirToNfaTransformer($pattern, HirTranslator::unicodeOf($ast));
            $nfa = $transformer->transform((new HirTranslator($regex->target()))->translate($ast), new SolverOptions());

            $generator = new GraphGenerator();
            $content = $generator->generate($nfa, $format);

            if (null === $outputFile) {
                $output->write($content);

                return self::SUCCESS;
            }

            if (false === @file_put_contents($outputFile, $content)) {
                self::errorLine($output, "Unable to write the graph to '{$outputFile}'.");

                return self::INVALID;
            }

            $output->write($output->success('Graph written to '.ReportSpelling::displayField($outputFile))."\n");

            return self::SUCCESS;
        } catch (LexerException|LimitException|ParserException $e) {
            // The graph is the product: the error goes to stderr, quiet or
            // not, and stdout, piped into a file, stays empty.
            self::errorLine($output, PatternDisplay::message($regex, $e->getMessage(), $pattern));

            return self::FAILURE;
        } catch (\Throwable $e) {
            self::errorLine($output, 'Graph generation failed: '.PatternDisplay::message($regex, $e->getMessage(), $pattern));

            return self::FAILURE;
        }
    }
}
