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

namespace PHPRegex\Laravel\Command;

use Illuminate\Console\Command;
use Illuminate\Routing\Router;
use PHPRegex\Laravel\Routing\RouteAction;
use PHPRegex\Laravel\Routing\RouteConstraintNormalizer;
use PHPRegex\Laravel\Routing\RouteTableReader;
use PHPRegex\Linter\Console\ConsoleWriter;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Toolkit\Console\CommandResult;
use PHPRegex\Toolkit\Console\CommandScreen;
use PHPRegex\Toolkit\Console\ConsoleIo;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Toolkit\Report\ConsoleReportFormatter;
use PHPRegex\Toolkit\Report\JsonReportFormatter;
use PHPRegex\Toolkit\Report\ReportMarkup;
use PHPRegex\Toolkit\Report\SectionedReport;
use PHPRegex\Toolkit\Routing\RouteConflictAnalyzer;
use PHPRegex\Toolkit\Routing\RouteConflictSection;

/**
 * Lists the Laravel routes that have a regex constraint, validates the
 * constraints, and finds the routes an earlier one shadows or overlaps, as
 * Symfony's regex:routes finds them.
 *
 * @internal
 */
final class RoutesCommand extends Command
{
    use ReadsStringInput;

    /**
     * The formats the command writes.
     */
    private const FORMATS = ['console', 'json'];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'regex:routes
        {--show-constraints : Show route constraints}
        {--validate : Validate all route constraints}
        {--show-overlaps : Include partial overlaps in the report}
        {--format=console : Output format (console, json)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'List the routes that have a regex constraint, validate the constraints, and find the shadowed and overlapping routes';

    /**
     * The console command help text.
     *
     * @var string
     */
    protected $help = <<<'HELP'
        Lists the routes that have a regex constraint. --show-constraints prints
        each constraint; --validate compiles each one as the router matches it,
        anchored and under the s, D and u flags, marks it valid or invalid, and
        exits with 1 when one is invalid.

        It then reports the routes an earlier route shadows: every request of
        theirs goes to the earlier one, read as the router matches it, in the
        order the routes were declared, the fallback last, on the path with its
        trailing slashes trimmed off, under their methods, schemes, domains and
        constraints. --show-overlaps lists the routes that share only some
        requests too. It exits with 1 when it lists one. With -v, it also prints
        the counts of the analysis and why a route or a pair was skipped.
        HELP;

    /**
     * The Regex service is resolved when the command runs, not when artisan
     * lists its commands: a setting it cannot use then stops this command,
     * not every artisan command.
     */
    public function __construct(private readonly Router $router, private readonly RouteConstraintNormalizer $normalizer = new RouteConstraintNormalizer())
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (null !== $refused = ConsoleIo::input($this->input, $this, $this->output->getOutput())) {
            return $refused;
        }

        $showConstraints = (bool) $this->option('show-constraints');
        $validate = (bool) $this->option('validate');
        $showOverlaps = (bool) $this->option('show-overlaps');
        $format = strtolower($this->stringOption('format'));
        if (!\in_array($format, self::FORMATS, true)) {
            $output = $this->output->getOutput();

            return ConsoleIo::write($output, CommandResult::usage(CommandScreen::invalidValue('format', $this->stringOption('format'), CommandScreen::choices(self::FORMATS)), false, ConsoleIo::context($output)));
        }

        try {
            /** @var Regex $regex */
            $regex = $this->laravel->make(Regex::class);
        } catch (InvalidRegexOptionException $e) {
            $output = $this->output->getOutput();

            return ConsoleIo::write($output, CommandResult::invalid('Invalid config/php-regex.php: '.$e->getMessage(), JsonDocument::STAGE_CONFIG, 'json' === $format, ConsoleIo::context($output)));
        }

        $routes = $this->router->getRoutes();
        $routeData = [];
        $issues = [];

        foreach ($routes->getRoutes() as $route) {
            $routeName = $route->getName() ?? $route->uri();
            $wheres = $route->wheres;
            $methods = array_values(array_filter($route->methods(), \is_string(...)));

            $routeInfo = [
                'name' => $routeName,
                'uri' => $route->uri(),
                'methods' => $methods,
                'action' => RouteAction::name($route) ?? 'Unknown',
                'constraints' => [],
            ];

            foreach ($wheres as $parameter => $pattern) {
                if (!\is_string($pattern) || '' === $pattern) {
                    continue;
                }

                // A constraint has a verdict only once it is validated.
                $constraintInfo = [
                    'parameter' => $parameter,
                    'pattern' => $pattern,
                    'valid' => $validate ? true : null,
                    'error' => null,
                ];

                if ($validate) {
                    $normalized = $this->normalizer->normalize($route, (string) $parameter, $pattern);
                    $validation = $regex->validate($normalized);

                    if (!$validation->isValid) {
                        $constraintInfo['valid'] = false;
                        $constraintInfo['error'] = $validation->error;
                        $issues[] = [
                            'route' => $routeName,
                            'parameter' => $parameter,
                            'pattern' => $pattern,
                            'error' => $validation->error,
                        ];
                    }
                }

                $routeInfo['constraints'][] = $constraintInfo;
            }

            $routeData[] = $routeInfo;
        }

        $debug = $this->output->isVerbose();
        $section = [] === $routeData
            ? RouteConflictSection::noRoutes()
            : (new RouteConflictSection())->build((new RouteConflictAnalyzer($regex))->analyze(RouteTableReader::read($routes), $showOverlaps), $showOverlaps, $debug);
        $exitCode = [] !== $issues || [] !== $section->issues ? self::FAILURE : self::SUCCESS;

        if ('json' === $format) {
            ConsoleWriter::document($this->output, JsonDocument::encode([
                'routes' => $routeData,
                'issues' => $issues,
                'summary' => [
                    'total_routes' => \count($routeData),
                    'routes_with_constraints' => \count(array_filter($routeData, static fn (array $r): bool => !empty($r['constraints']))),
                    'total_issues' => \count($issues),
                ],
                'conflicts' => (new JsonReportFormatter())->section($section, $debug),
            ]));

            return $exitCode;
        }

        $formatter = new ConsoleReportFormatter();
        $formatter->renderBanner($this->output);
        $this->listConstraints($routeData, \count($issues), $showConstraints, $validate);
        $formatter->render(new SectionedReport([$section]), $this->output, false, $debug);
        $formatter->renderFooter($this->output);

        // Under -q the report is silenced: what fails the run is still said.
        if (self::FAILURE === $exitCode) {
            ConsoleIo::quietError($this->output->getOutput(), ConsoleIo::issuesFound(new SectionedReport([$section]), \count($issues)));
        }

        return $exitCode;
    }

    /**
     * The routes that have a constraint, and the verdict on them once
     * validated.
     *
     * @param list<array{name: string, uri: string, methods: list<string>, action: string, constraints: list<array{parameter: int|string, pattern: string, valid: bool|null, error: string|null}>}> $routeData
     * @param int                                                                                                                                                                                   $invalid   the constraints found invalid
     */
    private function listConstraints(array $routeData, int $invalid, bool $showConstraints, bool $validate): void
    {
        $routesWithConstraints = array_filter($routeData, static fn (array $r): bool => [] !== $r['constraints']);

        if ([] === $routesWithConstraints) {
            $this->info('No routes with regex constraints found.');
            $this->newLine();

            return;
        }

        $this->line('<fg=white;options=bold>Routes with Constraints:</> '.\count($routesWithConstraints));
        $this->newLine();

        // What the routes hold is printed as written, as the Symfony reports
        // print it: a console tag stays text, a backslash a backslash.
        $text = ReportMarkup::escape(...);

        foreach ($routesWithConstraints as $routeInfo) {
            $methods = $text(implode('|', $routeInfo['methods']));
            $this->line("  <fg=yellow>{$methods}</> <fg=white>{$text($routeInfo['uri'])}</>");

            if ($routeInfo['name'] !== $routeInfo['uri']) {
                $this->line("    <fg=gray>Name: {$text($routeInfo['name'])}</>");
            }

            if ($showConstraints) {
                foreach ($routeInfo['constraints'] as $constraint) {
                    $status = match ($constraint['valid']) {
                        true => '<fg=green>✓</> ',
                        false => '<fg=red>✗</> ',
                        null => '',
                    };
                    $this->line("    {$status}<fg=cyan>{$text((string) $constraint['parameter'])}</> = ".ReportMarkup::pattern($constraint['pattern']));

                    if (null !== $constraint['error']) {
                        $this->line("      <fg=red>{$text($constraint['error'])}</>");
                    }
                }
            }

            $this->newLine();
        }

        if (0 !== $invalid) {
            $this->error($invalid.' invalid constraint(s) found.');
            $this->newLine();
        } elseif ($validate) {
            $this->info('All route constraints are valid.');
            $this->newLine();
        }
    }
}
