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

namespace PHPRegex\Symfony\Command;

use PHPRegex\Symfony\Analyzer\AnalysisContext;
use PHPRegex\Symfony\Analyzer\RoutesAnalyzer;
use PHPRegex\Symfony\Routing\RouteConflictAnalyzer;
use PHPRegex\Toolkit\Console\ConsoleIo;
use PHPRegex\Toolkit\Report\ConsoleReportFormatter;
use PHPRegex\Toolkit\Report\SectionedReport;
use PHPRegex\Toolkit\Routing\RouteConflictSuggestionBuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Routing\RouterInterface;

/**
 * The routes section of regex:analyze, on its own: the same analyzer,
 * printed the same way.
 *
 * @internal
 */
#[AsCommand(
    name: 'regex:routes',
    description: 'Analyze Symfony routes for ordering conflicts and overlaps.',
)]
final class RoutesCommand extends Command
{
    private readonly RoutesAnalyzer $routes;

    private readonly ConsoleReportFormatter $formatter;

    public function __construct(
        RouteConflictAnalyzer $analyzer,
        RouteConflictSuggestionBuilder $suggestionBuilder = new RouteConflictSuggestionBuilder(),
        private readonly ?RouterInterface $router = null,
    ) {
        $this->routes = new RoutesAnalyzer($analyzer, $suggestionBuilder, $router);
        $this->formatter = new ConsoleReportFormatter();
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('show-overlaps', null, InputOption::VALUE_NONE, 'Include partial overlaps in the report.')
            ->addOption('reachability', null, InputOption::VALUE_NONE, 'Also report the routes several earlier routes shadow together.')
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> command inspects Symfony routes and detects ordering conflicts.

                By default, it reports shadowed (unreachable) routes.
                Use --show-overlaps to include partial overlaps.
                Use --reachability to also find the routes no single earlier route shadows but several do together,
                reading each request as its method, scheme, host and path.
                With -v, it also prints the counts of the analysis and why a route or a pair was skipped.

                <info>php %command.full_name%</info>
                <info>php %command.full_name% --show-overlaps</info>
                <info>php %command.full_name% --reachability</info>
                EOF);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (null !== $refused = ConsoleIo::input($input, $this, $output)) {
            return $refused;
        }

        $io = new SymfonyStyle($input, $output);

        if (null === $this->router) {
            ConsoleIo::error($io, $output, 'Router service is not available. Install Symfony Routing or enable the router service.');

            return Command::INVALID;
        }

        $context = new AnalysisContext(
            null,
            null,
            includeOverlaps: (bool) $input->getOption('show-overlaps'),
            debug: $output->isVerbose(),
            reachability: (bool) $input->getOption('reachability'),
        );
        $report = new SectionedReport($this->routes->analyze($context));

        $this->formatter->render($report, $io, true, $context->debug);
        if (!$report->hasAnyIssues()) {
            return Command::SUCCESS;
        }

        ConsoleIo::quietError($output, ConsoleIo::issuesFound($report));

        return Command::FAILURE;
    }
}
