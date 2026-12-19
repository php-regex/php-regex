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

namespace PHPRegex\Symfony\Analyzer;

use PHPRegex\Symfony\Routing\RouteConflictAnalyzer;
use PHPRegex\Toolkit\Report\AnalysisNotice;
use PHPRegex\Toolkit\Report\CheckOutcome;
use PHPRegex\Toolkit\Report\ReportSection;
use PHPRegex\Toolkit\Routing\RouteConflictSection;
use PHPRegex\Toolkit\Routing\RouteConflictSuggestionBuilder;
use Symfony\Component\Routing\RouterInterface;

/**
 * The routes section of regex:analyze and regex:routes: the router's
 * routes, analyzed and reported as Laravel's regex:routes reports its own.
 *
 * @internal
 */
final class RoutesAnalyzer implements AnalyzerInterface
{
    private readonly RouteConflictSection $section;

    public function __construct(
        private readonly RouteConflictAnalyzer $analyzer,
        RouteConflictSuggestionBuilder $suggestionBuilder = new RouteConflictSuggestionBuilder(),
        private readonly ?RouterInterface $router = null,
    ) {
        $this->section = new RouteConflictSection($suggestionBuilder);
    }

    public function getId(): string
    {
        return RouteConflictSection::ID;
    }

    public function getLabel(): string
    {
        return 'Routes';
    }

    public function analyze(AnalysisContext $context): array
    {
        if (null === $this->router) {
            return [
                new ReportSection(
                    RouteConflictSection::ID,
                    'Routes',
                    summary: [
                        new AnalysisNotice(CheckOutcome::Warn, 'Router service is not available.'),
                    ],
                ),
            ];
        }

        $collection = $this->router->getRouteCollection();
        if (0 === \count($collection->all())) {
            return [RouteConflictSection::noRoutes()];
        }

        $report = $this->analyzer->analyze($collection, $context->includeOverlaps);

        return [$this->section->build(
            $report,
            $context->includeOverlaps,
            $context->debug,
            $context->reachability ? $this->analyzer->analyzeReachability($collection) : null,
        )];
    }
}
