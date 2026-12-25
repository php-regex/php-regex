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

namespace PHPRegex\Tests\Unit\Lint\Extraction;

use PhpParser\ParserFactory;
use PHPRegex\Linter\Exception\LintException;
use PHPRegex\Linter\Extraction\ExtractorInterface;
use PHPRegex\Linter\Extraction\PatternFunctionAwareInterface;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\LintProgress;
use PHPRegex\Linter\Parallel\ForkedWorkerPool;
use PHPRegex\Linter\PatternExtractor;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Parser\Text\Path;
use PHPRegex\Tests\Support\LintFunctionOverrides;
use PHPRegex\Tests\Support\RecordingLintProgress;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A function whose parameter is marked #[RegexPattern] is a pattern function
 * wherever it is declared: in a file linted with its callers or apart from
 * them, in a project file the run does not lint, or in vendor/. The marked
 * functions are read once, before the files are shared out, so no split of
 * the work loses them.
 */
final class PatternFunctionPrescanTest extends TestCase
{
    use TemporaryProject;

    private const HELPER = <<<'CODE'
        <?php

        namespace App;

        use PHPRegex\Parser\Attribute\RegexPattern;

        function grep(#[RegexPattern] string $regex, string $subject): void
        {
        }
        CODE;

    private const CALLER = "<?php\n\n\\App\\grep('/b02(/', 'x');\n";

    private const TWO_PARAMETERS_FIRST = "<?php\nnamespace App;\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfunction pair(#[RegexPattern] string \$a, string \$b) {}\n";

    private const TWO_PARAMETERS_SECOND = "<?php\nnamespace App;\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfunction pair(string \$a, #[RegexPattern] string \$b) {}\n";

    private const TWO_PATTERNS_CALL = "<?php\n\\App\\pair('/a(/', '/b(/');\n";

    private string $memoryLimit = '-1';

    protected function setUp(): void
    {
        $limit = ini_get('memory_limit');
        $this->memoryLimit = \is_string($limit) ? $limit : '-1';
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->memoryLimit);
        LintFunctionOverrides::reset();
    }

    /**
     * Two files on four workers: the declaration and the call land in two
     * chunks, each extracted by a child of its own.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    #[RequiresFunction('pcntl_fork')]
    public function test_an_attribute_declared_in_another_file_is_read_with_workers(\Closure $strategy): void
    {
        $project = $this->makeProject(['lib/a_helper.php' => self::HELPER, 'lib/b_caller.php' => self::CALLER]);

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib'], [], null, 4);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
    }

    /**
     * The console's run: workers, and a progress. The steps come in order,
     * each finished before the next starts, each advanced by every file it
     * covers; each parallel step names the workers it started.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    #[RequiresFunction('pcntl_fork')]
    public function test_an_attribute_declared_in_another_file_is_read_with_workers_and_progress(\Closure $strategy): void
    {
        $project = $this->makeProject(['lib/a_helper.php' => self::HELPER, 'lib/b_caller.php' => self::CALLER]);
        $progress = new RecordingLintProgress();

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib'], [], $progress, 4);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
        $this->assertSame([
            [LintProgress::STEP_FILES, null],
            [LintProgress::STEP_DECLARATIONS, 2],
            [LintProgress::STEP_PATTERNS, 2],
        ], $progress->steps());
        $this->assertSame([
            [LintProgress::STEP_FILES, null, 2],
            [LintProgress::STEP_DECLARATIONS, 2, 2],
            [LintProgress::STEP_PATTERNS, 2, 2],
        ], $progress->stepSums());
        $this->assertSame([LintProgress::STEP_FILES, LintProgress::STEP_DECLARATIONS, LintProgress::STEP_PATTERNS], $progress->finishedSteps());
        $this->assertSame([2], $progress->workerCountsIn(LintProgress::STEP_DECLARATIONS));
        $this->assertSame([2], $progress->workerCountsIn(LintProgress::STEP_PATTERNS));
    }

    /**
     * The declarations the workers read back are kept when the extraction
     * then runs in the parent: one linted file, two files read for
     * declarations.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    #[RequiresFunction('pcntl_fork')]
    public function test_the_declarations_read_on_workers_survive_an_extraction_in_the_parent(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'lib/a_helper.php' => self::HELPER,
            'lib/b_caller.php' => self::CALLER,
        ]);
        $progress = new RecordingLintProgress();

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib/b_caller.php'], [], $progress, 2, [$project.'/lib']);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
        $this->assertSame([
            [LintProgress::STEP_FILES, null, 1],
            [LintProgress::STEP_DECLARATIONS, 2, 2],
            [LintProgress::STEP_PATTERNS, 1, 1],
        ], $progress->stepSums());
        $this->assertSame([2], $progress->workerCountsIn(LintProgress::STEP_DECLARATIONS));
        $this->assertSame([], $progress->workerCountsIn(LintProgress::STEP_PATTERNS));
    }

    /**
     * The declarations two workers read back are kept when no worker can
     * be forked for the extraction, which then runs in the parent with
     * every file advanced.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    #[RequiresFunction('pcntl_fork')]
    public function test_the_declarations_read_on_workers_survive_an_extraction_that_falls_back_to_the_parent(\Closure $strategy): void
    {
        $project = $this->makeProject(['lib/a_helper.php' => self::HELPER, 'lib/b_caller.php' => self::CALLER]);
        LintFunctionOverrides::$pcntlForkFailAfter = 2;
        $progress = new RecordingLintProgress();

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib'], [], $progress, 2);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
        $this->assertSame(2, LintFunctionOverrides::$pcntlForkRealCount, 'The scan ran on two workers.');
        $this->assertSame([2], $progress->workerCountsIn(LintProgress::STEP_DECLARATIONS));
        $this->assertSame([
            [LintProgress::STEP_FILES, null, 2],
            [LintProgress::STEP_DECLARATIONS, 2, 2],
            [LintProgress::STEP_PATTERNS, 2, 2],
        ], $progress->stepSums());
    }

    /**
     * When no child can be forked to read the declarations, the parent
     * reads them itself, with the same steps and every file advanced.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    #[RequiresFunction('pcntl_fork')]
    public function test_the_declarations_are_read_in_the_parent_when_no_worker_starts(\Closure $strategy): void
    {
        $project = $this->makeProject(['lib/a_helper.php' => self::HELPER, 'lib/b_caller.php' => self::CALLER]);
        LintFunctionOverrides::queuePcntlForkResult(-1);
        $progress = new RecordingLintProgress();

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib'], [], $progress, 2);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
        $this->assertSame([
            [LintProgress::STEP_FILES, null, 2],
            [LintProgress::STEP_DECLARATIONS, 2, 2],
            [LintProgress::STEP_PATTERNS, 2, 2],
        ], $progress->stepSums());
    }

    /**
     * A worker of the collection that fails is reported with the file it
     * was reading, once every worker is reaped and no payload file is
     * left; the declarations were read on workers before it.
     */
    #[Test]
    #[RequiresFunction('pcntl_fork')]
    public function test_a_failing_collection_worker_is_reported_after_every_worker_is_cleaned_up(): void
    {
        $project = $this->makeProject([
            'lib/a_helper.php' => self::HELPER,
            'lib/b_caller.php' => self::CALLER,
        ]);
        $failing = $project.'/lib/b_caller.php';
        $extractor = new class($failing) implements ExtractorInterface, PatternFunctionAwareInterface {
            public function __construct(private readonly string $failing) {}

            public function withPatternFunctions(array $specs, array $plain = [], array $passedOver = []): static
            {
                return $this;
            }

            public function customGlobalFunctions(): array
            {
                return [];
            }

            public function extract(array $files): array
            {
                if (\in_array($this->failing, $files, true)) {
                    throw new \RuntimeException('Boom');
                }

                return [];
            }
        };
        $progress = new RecordingLintProgress();
        $before = self::payloadFiles();
        $payloads = $this->makeProject();
        LintFunctionOverrides::$tempnamDirectory = $payloads;

        try {
            (new PatternExtractor($extractor))->extract([$project.'/lib'], [], $progress, 2);
            $this->fail('The failure of the child is reported.');
        } catch (LintException $e) {
            $this->assertSame('Parallel collection failed: RuntimeException: Boom (in '.$failing.')', $e->getMessage());
        }

        $this->assertSame([], array_values(array_diff(scandir($payloads) ?: [], ['.', '..'])));
        $this->assertSame([], array_values(array_diff(self::payloadFiles(), $before)));
        $this->assertSame([LintProgress::STEP_FILES, LintProgress::STEP_DECLARATIONS, LintProgress::STEP_PATTERNS], array_column($progress->steps(), 0));
    }

    /**
     * The progress starts before the declarations are read: a large vendor/
     * does not leave the progress unshown. The declarations step is
     * advanced by the time the extractor is given the declarations, and
     * the patterns step starts before the first file is extracted.
     */
    #[Test]
    public function test_the_progress_starts_before_the_declarations_are_read(): void
    {
        $project = $this->makeProject(['lib/caller.php' => self::CALLER]);
        $progress = new RecordingLintProgress();
        $extractor = new class($progress) implements ExtractorInterface, PatternFunctionAwareInterface {
            /**
             * @var list<array{string, ?int}>|null
             */
            public ?array $stepsWhenGiven = null;

            public ?int $declarationsAdvancedWhenGiven = null;

            /**
             * @var list<array{string, ?int}>|null
             */
            public ?array $stepsWhenFirstExtracting = null;

            public function __construct(private readonly RecordingLintProgress $progress) {}

            public function withPatternFunctions(array $specs, array $plain = [], array $passedOver = []): static
            {
                $this->stepsWhenGiven = $this->progress->steps();
                $this->declarationsAdvancedWhenGiven = $this->progress->advancedIn(LintProgress::STEP_DECLARATIONS);

                return $this;
            }

            public function customGlobalFunctions(): array
            {
                return [];
            }

            public function extract(array $files): array
            {
                $this->stepsWhenFirstExtracting ??= $this->progress->steps();

                return [];
            }
        };

        (new PatternExtractor($extractor))->extract([$project.'/lib'], [], $progress);

        $this->assertSame([[LintProgress::STEP_FILES, null], [LintProgress::STEP_DECLARATIONS, 1]], $extractor->stepsWhenGiven);
        $this->assertSame(1, $extractor->declarationsAdvancedWhenGiven);
        $this->assertSame([[LintProgress::STEP_FILES, null], [LintProgress::STEP_DECLARATIONS, 1], [LintProgress::STEP_PATTERNS, 1]], $extractor->stepsWhenFirstExtracting);
        $this->assertSame([
            [LintProgress::STEP_FILES, null, 1],
            [LintProgress::STEP_DECLARATIONS, 1, 1],
            [LintProgress::STEP_PATTERNS, 1, 1],
        ], $progress->stepSums());
    }

    /**
     * In the parent alone, the steps are the same, each advanced by every
     * file it covers.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_an_attribute_declared_in_another_file_is_read_with_progress(\Closure $strategy): void
    {
        $project = $this->makeProject(['lib/a_helper.php' => self::HELPER, 'lib/b_caller.php' => self::CALLER]);
        $progress = new RecordingLintProgress();

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib'], [], $progress);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
        $this->assertSame([
            [LintProgress::STEP_FILES, null, 2],
            [LintProgress::STEP_DECLARATIONS, 2, 2],
            [LintProgress::STEP_PATTERNS, 2, 2],
        ], $progress->stepSums());
        $this->assertSame([LintProgress::STEP_FILES, LintProgress::STEP_DECLARATIONS, LintProgress::STEP_PATTERNS], $progress->finishedSteps());
        $this->assertSame([], $progress->workerCounts());
    }

    /**
     * The declarations step covers the project files and the vendor files
     * in one total.
     */
    #[Test]
    public function test_the_declarations_step_counts_the_project_and_the_vendor_files(): void
    {
        $project = $this->makeProject([
            'lib/caller.php' => self::CALLER,
            'vendor/acmé/grep/helper.php' => self::HELPER,
            'vendor/acme/other/unrelated.php' => "<?php\n",
        ]);
        $progress = new RecordingLintProgress();

        $occurrences = (new PatternExtractor(new TokenBasedExtractionStrategy()))->extract([$project.'/lib'], ['vendor'], $progress, vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
        $this->assertSame([
            [LintProgress::STEP_FILES, null, 1],
            [LintProgress::STEP_DECLARATIONS, 3, 3],
            [LintProgress::STEP_PATTERNS, 1, 1],
        ], $progress->stepSums());
    }

    /**
     * The namespaced functions are read, when a global pattern function is
     * configured or declared, under a step of their own, between the
     * declarations and the patterns.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategiesConfiguringGrep')]
    public function test_the_namespaced_function_pass_is_a_step_of_its_own(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'app/own.php' => "<?php\nnamespace App;\nfunction grep(string \$haystack) {}\n",
            'app/caller.php' => "<?php\nnamespace App;\ngrep('a(b');\n",
            'app/Other/elsewhere.php' => "<?php\nnamespace App\\Other;\ngrep('/c(/');\n",
        ]);
        $progress = new RecordingLintProgress();

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/app'], [], $progress);

        $this->assertSame(['/c(/'], self::patterns($occurrences));
        $this->assertSame([
            [LintProgress::STEP_FILES, null, 3],
            [LintProgress::STEP_DECLARATIONS, 3, 3],
            [LintProgress::STEP_FUNCTIONS, 3, 3],
            [LintProgress::STEP_PATTERNS, 3, 3],
        ], $progress->stepSums());
        $this->assertSame([LintProgress::STEP_FILES, LintProgress::STEP_DECLARATIONS, LintProgress::STEP_FUNCTIONS, LintProgress::STEP_PATTERNS], $progress->finishedSteps());
    }

    /**
     * On workers or in the parent alone, the steps and what each advanced
     * are the same, the namespaced-function pass and vendor/ included.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategiesConfiguringGrep')]
    #[RequiresFunction('pcntl_fork')]
    public function test_the_steps_are_the_same_in_the_parent_and_on_workers(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'app/own.php' => "<?php\nnamespace App;\nfunction grep(string \$haystack) {}\n",
            'app/caller.php' => "<?php\nnamespace App;\ngrep('a(b');\n",
            'app/Other/elsewhere.php' => "<?php\nnamespace App\\Other;\ngrep('/c(/');\n",
            'app/Other/more.php' => "<?php\nnamespace App\\Other;\n\\App\\grep('x');\n",
            'vendor/acme/helper.php' => self::HELPER,
            'vendor/acme/other.php' => "<?php\n",
        ]);
        $serialProgress = new RecordingLintProgress();
        $parallelProgress = new RecordingLintProgress();

        $serial = (new PatternExtractor($strategy()))->extract([$project.'/app'], ['vendor'], $serialProgress, 1, vendorPaths: [$project.'/vendor']);
        $parallel = (new PatternExtractor($strategy()))->extract([$project.'/app'], ['vendor'], $parallelProgress, 4, vendorPaths: [$project.'/vendor']);

        $this->assertEquals($serial, $parallel);
        $this->assertSame($serialProgress->stepSums(), $parallelProgress->stepSums());
        $this->assertSame([
            [LintProgress::STEP_FILES, null, 4],
            [LintProgress::STEP_DECLARATIONS, 6, 6],
            [LintProgress::STEP_FUNCTIONS, 6, 6],
            [LintProgress::STEP_PATTERNS, 4, 4],
        ], $parallelProgress->stepSums());
        $this->assertSame($serialProgress->finishedSteps(), $parallelProgress->finishedSteps());
    }

    /**
     * vendor/ is not linted, yet a library's marked function is read; the
     * name of the vendor directory, in UTF-8, does not stop it.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_an_attribute_declared_in_vendor_is_read_when_vendor_is_excluded(\Closure $strategy): void
    {
        $project = $this->makeProject(['lib/caller.php' => self::CALLER, 'vendor/acmé/grep/helper.php' => self::HELPER]);

        $occurrences = (new PatternExtractor($strategy()))->extract(
            [$project],
            ['vendor'],
            declarationPaths: [$project],
            vendorPaths: [$project.'/vendor'],
        );

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
        $this->assertSame([$project.'/lib/caller.php'], array_values(array_unique(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->file, $occurrences))));
    }

    /**
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_partial_lint_sees_attributes_of_unlinted_project_files(\Closure $strategy): void
    {
        $project = $this->makeProject(['lib/Support/helper.php' => self::HELPER, 'lib/caller.php' => self::CALLER]);

        $occurrences = (new PatternExtractor($strategy()))->extract(
            [$project.'/lib/caller.php'],
            ['vendor'],
            declarationPaths: [$project.'/lib'],
        );

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
    }

    /**
     * An extractor of the project's own (the Symfony bundle takes one as a
     * service) knows nothing of the declarations read beforehand: it is
     * handed the linted files, as before.
     */
    #[Test]
    public function test_a_custom_extractor_without_the_aware_interface_keeps_working(): void
    {
        $project = $this->makeProject(['lib/caller.php' => self::CALLER, 'vendor/acme/helper.php' => self::HELPER]);
        $extractor = new class implements ExtractorInterface {
            /**
             * @var list<list<string>>
             */
            public array $calls = [];

            public function extract(array $files): array
            {
                $this->calls[] = array_values($files);

                return array_values(array_map(static fn (string $file): PatternOccurrence => PatternOccurrence::found('/custom/', $file, 1, source: 'custom'), $files));
            }
        };

        $occurrences = (new PatternExtractor($extractor))->extract(
            [$project.'/lib'],
            ['vendor'],
            declarationPaths: [$project.'/vendor'],
        );

        $this->assertSame([[$project.'/lib/caller.php']], $extractor->calls);
        $this->assertSame(['/custom/'], self::patterns($occurrences));
    }

    /**
     * A declaration path may be a single file; one that does not exist is
     * passed over.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_declaration_path_may_be_a_file_or_missing(\Closure $strategy): void
    {
        $project = $this->makeProject(['lib/caller.php' => self::CALLER, 'packages/helper.php' => self::HELPER]);

        $occurrences = (new PatternExtractor($strategy()))->extract(
            [$project.'/lib'],
            ['vendor'],
            declarationPaths: [$project.'/nowhere', $project.'/packages/helper.php'],
        );

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
    }

    /**
     * A configured path the run does not lint is read whatever the run
     * excludes: a helper declared under an excluded directory is known.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_an_excluded_directory_of_a_declaration_path_is_still_read(\Closure $strategy): void
    {
        $project = $this->makeProject(['lib/caller.php' => self::CALLER, 'lib/Fixtures/helper.php' => self::HELPER]);

        $occurrences = (new PatternExtractor($strategy()))->extract(
            [$project.'/lib/caller.php'],
            ['Fixtures'],
            declarationPaths: [$project.'/lib'],
        );

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
        $this->assertSame([$project.'/lib/caller.php'], array_values(array_unique(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->file, $occurrences))));
    }

    /**
     * A vendor file that cannot be read is skipped silently: vendor/ is not
     * linted, so nothing reports it.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    // A mode without read bits: Windows reads the file all the same.
    #[RequiresOperatingSystem('Linux|Darwin')]
    public function test_a_vendor_file_that_cannot_be_read_is_skipped(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'lib/caller.php' => self::CALLER."\\App\\locked('/locked(/', 'x');\n",
            'vendor/acme/helper.php' => self::HELPER,
            'vendor/acme/locked.php' => str_replace('grep', 'locked', self::HELPER),
        ]);
        chmod($project.'/vendor/acme/locked.php', 0o000);
        $readable = is_readable($project.'/vendor/acme/locked.php');

        try {
            $occurrences = (new PatternExtractor($strategy()))->extract(
                [$project.'/lib'],
                ['vendor'],
                declarationPaths: [$project.'/vendor'],
            );
        } finally {
            chmod($project.'/vendor/acme/locked.php', 0o600);
        }

        $this->assertContains('/b02(/', self::patterns($occurrences));
        if ($readable) {
            // Running as root, which reads a file whatever its mode: the
            // file is no unreadable one there.
            $this->assertTrue(\function_exists('posix_geteuid') && 0 === posix_geteuid());

            return;
        }
        $this->assertSame(['/b02(/'], self::patterns($occurrences));
    }

    /**
     * A vendor file too large to tokenize in the memory left is skipped,
     * not read: its declarations are lost, the run goes on.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_vendor_file_over_the_memory_budget_is_skipped(\Closure $strategy): void
    {
        $huge = str_replace('grep', 'huge', self::HELPER)."\n".str_repeat("// padding\n", 100_000);
        $project = $this->makeProject([
            'lib/caller.php' => self::CALLER."\\App\\huge('/huge(/', 'x');\n",
            'vendor/acme/helper.php' => self::HELPER,
            'vendor/acme/huge.php' => $huge,
        ]);
        $extractor = new PatternExtractor($strategy());
        ini_set('memory_limit', (string) (memory_get_usage(true) + 32 * 1024 * 1024));

        $occurrences = $extractor->extract(
            [$project.'/lib'],
            ['vendor'],
            declarationPaths: [$project.'/vendor'],
        );

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
    }

    /**
     * An empty file, one holding only "<?php", and a declaration nobody
     * calls give no occurrence and no error.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_files_with_nothing_to_find_give_nothing(\Closure $strategy): void
    {
        $project = $this->makeProject(['lib/empty.php' => '', 'lib/open.php' => '<?php', 'lib/helper.php' => self::HELPER]);

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib'], [], null, 1, [$project.'/lib']);

        $this->assertSame([], $occurrences);
    }

    /**
     * The pattern functions given are read; the strategy no longer reads
     * the declarations of the files it extracts, which the scan before it
     * already did. On its own it still reads them.
     *
     * @param \Closure(): (ExtractorInterface&PatternFunctionAwareInterface) $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_strategy_reads_the_pattern_functions_it_is_given(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'caller.php' => self::CALLER,
            'both.php' => self::HELPER."\n\\App\\grep('/both(/', 'x');\n",
        ]);
        $standalone = $strategy();

        $given = $standalone->withPatternFunctions(['App\grep#0']);

        $this->assertNotSame($standalone, $given);
        $this->assertSame(['/b02(/'], self::patterns($given->extract([$project.'/caller.php'])));
        $this->assertSame([], self::patterns($standalone->extract([$project.'/caller.php'])));
        $this->assertSame([], self::patterns($standalone->withPatternFunctions([])->extract([$project.'/both.php'])));
        $this->assertSame(['/both(/'], self::patterns($standalone->extract([$project.'/both.php'])));
    }

    /**
     * Below a linted path, the declarations are read as the lint reads the
     * files: what the run excludes there is not read, whether the
     * declaration path is the linted one, below it or above it.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideExcludedBelowLinted')]
    public function test_an_excluded_directory_below_a_linted_path_is_not_read(\Closure $strategy, string $linted, string $declared): void
    {
        $project = $this->makeProject(['lib/caller.php' => self::CALLER, 'lib/Fixtures/helper.php' => self::HELPER]);

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.$linted], ['Fixtures'], declarationPaths: [$project.$declared]);

        $this->assertSame([], self::patterns($occurrences));
    }

    /**
     * @return iterable<string, array{strategy: \Closure(): (ExtractorInterface&PatternFunctionAwareInterface), linted: string, declared: string}>
     */
    public static function provideExcludedBelowLinted(): iterable
    {
        foreach (self::provideStrategies() as $name => $row) {
            yield $name.', the linted path' => ['strategy' => $row['strategy'], 'linted' => '/lib', 'declared' => '/lib'];
            yield $name.', below the linted path' => ['strategy' => $row['strategy'], 'linted' => '', 'declared' => '/lib'];
            yield $name.', above the linted path' => ['strategy' => $row['strategy'], 'linted' => '/lib', 'declared' => ''];
        }
    }

    /**
     * A project declaration wins over a copy of the same function in
     * vendor/, whatever parameter the copy marks.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_project_declaration_wins_over_a_vendor_copy(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'lib/helper.php' => self::TWO_PARAMETERS_FIRST,
            'lib/caller.php' => self::TWO_PATTERNS_CALL,
            'vendor/acme/copy/helper.php' => self::TWO_PARAMETERS_SECOND,
        ]);

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib'], ['vendor'], vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/a(/'], self::patterns($occurrences));
    }

    /**
     * vendor/ below a linted path is excluded from the lint and read as
     * vendor/: its copy still loses to the project's declaration.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_vendor_copy_below_a_linted_path_stays_a_vendor_copy(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'lib/helper.php' => self::TWO_PARAMETERS_FIRST,
            'lib/caller.php' => self::TWO_PATTERNS_CALL,
            'vendor/acme/copy/helper.php' => self::TWO_PARAMETERS_SECOND,
        ]);

        $occurrences = (new PatternExtractor($strategy()))->extract([$project], ['vendor'], declarationPaths: [$project], vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/a(/'], self::patterns($occurrences));
    }

    /**
     * A call that leaves out one of the arguments the declarations mark is
     * read at the others.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_call_leaving_out_a_marked_argument_is_read_at_the_others(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'one/helper.php' => self::TWO_PARAMETERS_FIRST,
            'two/helper.php' => self::TWO_PARAMETERS_SECOND,
            'lib/caller.php' => "<?php\n\\App\\pair('/a(/');\n",
        ]);

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib'], [], declarationPaths: [$project.'/one', $project.'/two']);

        $this->assertSame(['/a(/'], self::patterns($occurrences));
    }

    /**
     * Two project declarations of one function marking two parameters: both
     * are read, whatever the order of the paths or the number of jobs.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideOrdersAndJobs')]
    public function test_conflicting_declarations_do_not_depend_on_path_order(\Closure $strategy, bool $reversed, int $workers): void
    {
        $project = $this->makeProject([
            'one/helper.php' => self::TWO_PARAMETERS_FIRST,
            'two/helper.php' => self::TWO_PARAMETERS_SECOND,
            'lib/caller.php' => self::TWO_PATTERNS_CALL,
            'lib/other.php' => "<?php\n",
        ]);
        $paths = [$project.'/one', $project.'/two'];

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib'], [], null, $workers, $reversed ? array_reverse($paths) : $paths);

        $patterns = self::patterns($occurrences);
        sort($patterns);
        $this->assertSame(['/a(/', '/b(/'], $patterns);
    }

    /**
     * @return iterable<string, array{strategy: \Closure(): (ExtractorInterface&PatternFunctionAwareInterface), reversed: bool, workers: int}>
     */
    public static function provideOrdersAndJobs(): iterable
    {
        foreach (self::provideStrategies() as $name => $row) {
            foreach ([false, true] as $reversed) {
                foreach ([1, 4] as $workers) {
                    yield $name.($reversed ? ', reversed' : '').', '.$workers.' jobs' => ['strategy' => $row['strategy'], 'reversed' => $reversed, 'workers' => $workers];
                }
            }
        }
    }

    /**
     * A configured spec is kept as configured: a declaration found by the
     * scan does not replace it, ":keys" included.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideConfiguredStrategies')]
    public function test_a_configured_spec_is_not_replaced_by_a_scanned_declaration(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'lib/caller.php' => "<?php\n\\Acme\\route(['/(k/' => 'v']);\n",
            'vendor/acme/h.php' => "<?php\nnamespace Acme;\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfunction route(#[RegexPattern] array \$map) {}\n",
        ]);

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib'], ['vendor'], vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/(k/'], self::patterns($occurrences));
    }

    /**
     * @return iterable<string, array{strategy: \Closure(): (ExtractorInterface&PatternFunctionAwareInterface)}>
     */
    public static function provideConfiguredStrategies(): iterable
    {
        yield 'tokens' => ['strategy' => static fn (): TokenBasedExtractionStrategy => new TokenBasedExtractionStrategy(['Acme\route#0:keys'])];
        yield 'php-parser' => ['strategy' => static fn (): PhpParserExtractionStrategy => new PhpParserExtractionStrategy(['Acme\route#0:keys'])];
    }

    /**
     * A directory of a declaration path that cannot be read is passed over;
     * the run goes on.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    // A mode without read bits: Windows reads the file all the same.
    #[RequiresOperatingSystem('Linux|Darwin')]
    public function test_an_unreadable_directory_under_a_declaration_path_is_skipped(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'lib/caller.php' => self::CALLER,
            'packages/helper.php' => self::HELPER,
            'packages/locked/inner.php' => "<?php\n",
        ]);
        chmod($project.'/packages/locked', 0o000);
        $readable = is_readable($project.'/packages/locked');

        try {
            $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib'], [], declarationPaths: [$project.'/packages']);
        } finally {
            chmod($project.'/packages/locked', 0o700);
        }

        if ($readable) {
            // Running as root, which reads a directory whatever its mode.
            $this->assertTrue(\function_exists('posix_geteuid') && 0 === posix_geteuid());

            return;
        }
        $this->assertSame(['/b02(/'], self::patterns($occurrences));
    }

    /**
     * A package Composer links into vendor/ from a path repository is read
     * through its symlink; a symlink loop ends the walk instead of running
     * forever.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_declaration_in_a_symlinked_vendor_package_is_read(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'app/caller.php' => self::CALLER,
            'packages/lib/Helpers.php' => self::HELPER,
            'vendor/acme/.keep' => '',
        ]);
        $this->assertTrue(symlink($project.'/packages/lib', $project.'/vendor/acme/lib'));
        $this->assertTrue(symlink($project.'/vendor', $project.'/vendor/acme/up'));
        // A link to itself: PHP cannot create one on Windows, where the loop
        // through "up" stands alone.
        $this->assertSame(!Path::onWindows(), @symlink($project.'/vendor/self', $project.'/vendor/self'));

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/app'], ['vendor'], vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
    }

    /**
     * A linked directory with no composer.json of its own is read whole, as
     * a working copy: the dependencies Composer installed in it, in its
     * vendor/ and in the vendor/ of each tool it installs apart, are not
     * what the application runs, and are not read. Its own files are.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_the_composer_installations_inside_a_linked_package_are_not_read(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'app/caller.php' => "<?php\n\\App\\grep('/b02(/', 'x');\n\\App\\dependency('/dep(/');\n\\App\\tool('/tool(/');\n",
            'packages/lib/src/Helpers.php' => self::HELPER,
            'packages/lib/vendor/autoload.php' => "<?php\n",
            'packages/lib/vendor/composer/installed.json' => '{"packages": []}',
            'packages/lib/vendor/acme/dep/functions.php' => self::marked('dependency'),
            'packages/lib/tools/x/vendor/autoload.php' => "<?php\n",
            'packages/lib/tools/x/vendor/composer/installed.json' => '{"packages": []}',
            'packages/lib/tools/x/vendor/acme/tool/functions.php' => self::marked('tool'),
            'vendor/acme/.keep' => '',
        ]);
        $this->assertTrue(symlink($project.'/packages/lib', $project.'/vendor/acme/lib'));
        $progress = new RecordingLintProgress();

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/app'], ['vendor'], $progress, vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
        $this->assertSame([
            [LintProgress::STEP_FILES, null, 1],
            [LintProgress::STEP_DECLARATIONS, 2, 2],
            [LintProgress::STEP_PATTERNS, 1, 1],
        ], $progress->stepSums());
    }

    /**
     * A package installed in vendor/ may ship its dependencies in a Composer
     * installation of its own, which its code loads: it is read. So is the
     * vendor/ of a linked package that holds no Composer installation, a
     * directory the package keeps under that name.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_shipped_composer_installation_and_a_plain_vendor_directory_are_read(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'app/caller.php' => "<?php\n\\App\\grep('/b02(/', 'x');\n\\App\\bundled('/bundled(/');\n\\App\\kept('/kept(/');\n",
            'vendor/acme/bundler/vendor/autoload.php' => "<?php\n",
            'vendor/acme/bundler/vendor/composer/installed.json' => '{"packages": []}',
            'vendor/acme/bundler/vendor/acme/grep/functions.php' => self::HELPER,
            'vendor/acme/bundler/vendor/acme/bundled/functions.php' => self::marked('bundled'),
            'packages/lib/vendor/kept/functions.php' => self::marked('kept'),
        ]);
        $this->assertTrue(symlink($project.'/packages/lib', $project.'/vendor/acme/lib'));

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/app'], ['vendor'], vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/b02(/', '/bundled(/', '/kept(/'], self::patterns($occurrences));
    }

    /**
     * A Composer installation a package installed in vendor/ ships is read
     * when a linked package links to it too, whichever of the two the walk
     * meets first.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideLinkNames')]
    public function test_a_composer_installation_reached_directly_and_through_a_link_is_read(\Closure $strategy, string $link): void
    {
        $project = $this->makeProject([
            'app/caller.php' => self::CALLER,
            'vendor/acme/bundler/vendor/autoload.php' => "<?php\n",
            'vendor/acme/bundler/vendor/composer/installed.json' => '{"packages": []}',
            'vendor/acme/bundler/vendor/acme/grep/functions.php' => self::HELPER,
        ]);
        $this->assertTrue(symlink($project.'/vendor/acme/bundler', $project.'/vendor/acme/'.$link));

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/app'], ['vendor'], vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
    }

    /**
     * The same holds across the library paths: one that links to a package
     * another reaches without a link leaves the package read whole,
     * whichever of the two paths is given first.
     */
    #[Test]
    #[DataProvider('provideRootOrders')]
    public function test_a_composer_installation_reached_directly_from_another_library_path_is_read(bool $linkFirst): void
    {
        $project = $this->makeProject([
            'app/caller.php' => self::CALLER,
            'aliases/.keep' => '',
            'vendor/acme/bundler/vendor/autoload.php' => "<?php\n",
            'vendor/acme/bundler/vendor/composer/installed.json' => '{"packages": []}',
            'vendor/acme/bundler/vendor/acme/grep/functions.php' => self::HELPER,
        ]);
        $this->assertTrue(symlink($project.'/vendor/acme/bundler', $project.'/aliases/lib'));
        $roots = $linkFirst ? [$project.'/aliases', $project.'/vendor'] : [$project.'/vendor', $project.'/aliases'];
        $progress = new RecordingLintProgress();

        $occurrences = (new PatternExtractor(new TokenBasedExtractionStrategy()))->extract([$project.'/app'], ['vendor'], $progress, vendorPaths: $roots);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
        $this->assertSame([
            [LintProgress::STEP_FILES, null, 1],
            [LintProgress::STEP_DECLARATIONS, 3, 3],
            [LintProgress::STEP_PATTERNS, 1, 1],
        ], $progress->stepSums());
    }

    public static function provideRootOrders(): iterable
    {
        yield 'the linking path first' => ['linkFirst' => true];
        yield 'the linking path last' => ['linkFirst' => false];
    }

    public static function provideLinkNames(): iterable
    {
        foreach (self::provideStrategies() as $name => ['strategy' => $strategy]) {
            yield $name.', link sorted before the package' => ['strategy' => $strategy, 'link' => 'a-link'];
            yield $name.', link sorted after the package' => ['strategy' => $strategy, 'link' => 'z-link'];
        }
    }

    /**
     * A package Composer links from a path repository gives the application
     * what Composer autoloads from it, as it would from any dependency: the
     * psr-4, psr-0 and classmap paths and the files of its "autoload",
     * without what "exclude-from-classmap" leaves out. Its "autoload-dev"
     * and the rest of its working copy are not read. A file it names twice,
     * or links twice, is read once; a file it names that is missing, not.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_linked_package_is_read_at_its_autoload_paths(\Closure $strategy): void
    {
        $calls = '';
        foreach (['src', 'more', 'legacy', 'classes', 'excluded', 'mapped', 'unmapped', 'globbed', 'helpers', 'dev', 'corpus'] as $name) {
            $calls .= "\\App\\{$name}('/{$name}(/');\n";
        }
        $project = $this->makeProject([
            'app/caller.php' => "<?php\n".$calls,
            'packages/lib/composer.json' => json_encode([
                'name' => 'acme/lib',
                'autoload' => [
                    'psr-4' => ['Acme\\' => 'src/', 'Acme\\More\\' => ['./more', 'missing/']],
                    'psr-0' => ['Acme_' => 'legacy/'],
                    'classmap' => ['classes/', 'single/mapped.php', 'glob/*/lib'],
                    'files' => ['helpers/functions.php', 'src/Src.php', 'helpers/missing.php'],
                    'exclude-from-classmap' => ['classes/**/Tests/'],
                ],
                'autoload-dev' => ['psr-4' => ['Acme\\Tests\\' => 'tests/']],
            ], \JSON_THROW_ON_ERROR),
            'packages/lib/src/Src.php' => self::marked('src'),
            'packages/lib/more/More.php' => self::marked('more'),
            'packages/lib/legacy/Acme/Legacy.php' => self::marked('legacy'),
            'packages/lib/classes/Classes.php' => self::marked('classes'),
            'packages/lib/classes/deep/Tests/Excluded.php' => self::marked('excluded'),
            'packages/lib/single/mapped.php' => self::marked('mapped'),
            'packages/lib/single/unmapped.php' => self::marked('unmapped'),
            'packages/lib/glob/one/lib/Globbed.php' => self::marked('globbed'),
            'packages/lib/helpers/functions.php' => self::marked('helpers'),
            'packages/lib/tests/Dev.php' => self::marked('dev'),
            'packages/lib/corpus/acme/big/Corpus.php' => self::marked('corpus'),
            'vendor/acme/.keep' => '',
        ]);
        $this->assertTrue(symlink($project.'/packages/lib', $project.'/vendor/acme/lib'));
        $this->assertTrue(symlink($project.'/packages/lib', $project.'/vendor/acme/again'));
        $progress = new RecordingLintProgress();

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/app'], ['vendor'], $progress, vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/src(/', '/more(/', '/legacy(/', '/classes(/', '/mapped(/', '/globbed(/', '/helpers(/'], self::patterns($occurrences));
        $this->assertSame([
            [LintProgress::STEP_FILES, null, 1],
            [LintProgress::STEP_DECLARATIONS, 8, 8],
            [LintProgress::STEP_PATTERNS, 1, 1],
        ], $progress->stepSums());
    }

    /**
     * A package autoloading from its own directory is read whole, but not
     * the Composer installations its working copy holds.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_linked_package_autoloading_from_its_root_skips_its_composer_installations(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'app/caller.php' => "<?php\n\\App\\grep('/b02(/', 'x');\n\\App\\dependency('/dep(/');\n",
            'packages/lib/composer.json' => '{"autoload": {"psr-4": {"App\\\\": ""}}}',
            'packages/lib/Helpers.php' => self::HELPER,
            'packages/lib/vendor/autoload.php' => "<?php\n",
            'packages/lib/vendor/composer/installed.json' => '{"packages": []}',
            'packages/lib/vendor/acme/dep/functions.php' => self::marked('dependency'),
            'vendor/acme/.keep' => '',
        ]);
        $this->assertTrue(symlink($project.'/packages/lib', $project.'/vendor/acme/lib'));

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/app'], ['vendor'], vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
    }

    /**
     * A composer.json with no "autoload" gives the application nothing to
     * load, so nothing is read from the package; one that is not a JSON
     * object, a list among them, says nothing, and the package is read
     * whole, as a linked directory with no composer.json.
     *
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('provideManifests')]
    public function test_a_linked_package_manifest_decides_what_is_read(?string $manifest, array $expected): void
    {
        $files = [
            'app/caller.php' => self::CALLER,
            'packages/lib/src/Helpers.php' => self::HELPER,
            'vendor/acme/.keep' => '',
        ];
        if (null !== $manifest) {
            $files['packages/lib/composer.json'] = $manifest;
        }
        $project = $this->makeProject($files);
        $this->assertTrue(symlink($project.'/packages/lib', $project.'/vendor/acme/lib'));

        $occurrences = (new PatternExtractor(new TokenBasedExtractionStrategy()))->extract([$project.'/app'], ['vendor'], vendorPaths: [$project.'/vendor']);

        $this->assertSame($expected, self::patterns($occurrences));
    }

    /**
     * A directory linked below a path the project reads is the project's
     * own code: it is read whole, whatever its composer.json autoloads. The
     * Composer installation it holds is not: the application runs its own.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_directory_linked_below_a_declaration_path_is_read_whole(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'app/caller.php' => "<?php\n\\App\\grep('/b02(/', 'x');\n\\App\\loaded('/loaded(/');\n\\App\\dependency('/dep(/');\n",
            'helpers/.keep' => '',
            'shared/composer.json' => '{"autoload": {"psr-4": {"App\\\\": "lib/"}, "exclude-from-classmap": ["lib/"]}}',
            'shared/helpers.php' => self::HELPER,
            'shared/lib/Loaded.php' => self::marked('loaded'),
            'shared/vendor/composer/installed.json' => '{"packages": []}',
            'shared/vendor/acme/dep/functions.php' => self::marked('dependency'),
        ]);
        $this->assertTrue(symlink($project.'/shared', $project.'/helpers/shared'));

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/app'], ['vendor'], declarationPaths: [$project.'/app', $project.'/helpers'], vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/b02(/', '/loaded(/'], self::patterns($occurrences));
    }

    /**
     * A link that leads back to the project, or to a directory that holds
     * it, brings the whole project in, with what no configured path names:
     * a class its tests declare again made the constant of its own class
     * unknown, and the pattern was not read.
     */
    #[Test]
    #[DataProvider('provideLinksBackToTheProject')]
    public function test_a_link_back_to_the_project_is_not_entered(string $link, string $target): void
    {
        $project = $this->makeProject([
            'site/app/P.php' => "<?php\nnamespace App;\nfinal class P { const RE = '/own(/'; }\n",
            'site/app/Q.php' => "<?php\nnamespace App;\npreg_match(P::RE, 'x');\ngrep('/b02(/', 'x');\n",
            'site/tests/P.php' => "<?php\nnamespace App;\nfinal class P { const RE = '/tests/'; }\n",
            'site/helpers/.keep' => '',
            'site/composer.json' => '{"autoload": {"psr-4": {"App\\\\": "tests/"}, "files": ["tests/P.php"]}}',
            'shared/helpers.php' => self::HELPER,
        ]);
        $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));
        $this->assertTrue(symlink($project.'/'.$target, $project.'/'.$link));

        foreach (self::provideStrategies() as $name => ['strategy' => $strategy]) {
            $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

            $this->assertSame(['/own(/', '/b02(/'], self::patterns($occurrences), $name);
        }
    }

    /**
     * @return iterable<string, array{link: string, target: string}>
     */
    public static function provideLinksBackToTheProject(): iterable
    {
        yield 'to the project' => ['link' => 'site/helpers/project', 'target' => 'site'];
        yield 'to the directory above it' => ['link' => 'site/helpers/above', 'target' => ''];
        yield 'from a directory the project links' => ['link' => 'shared/back', 'target' => 'site'];
        yield 'to another directory, which is read' => ['link' => 'site/helpers/other', 'target' => 'shared'];
    }

    /**
     * What the composer.json of a linked directory autoloads is what the
     * project runs of it: a class or a function the rest of the directory,
     * its tests, declares again does not replace it, nor make it unknown.
     * A class of the rest still wins over a copy in vendor/; a function of
     * the rest comes after it.
     *
     * @param array<string, string> $files
     */
    #[Test]
    #[DataProvider('provideDeclarationsOfALinkedDirectory')]
    public function test_what_a_linked_directory_autoloads_wins_over_the_rest_of_it(array $files, string $expected, string $argument = '/first(/'): void
    {
        $project = $this->makeProject([
            'site/app/Q.php' => "<?php\npreg_match(\\Shared\\P::RE, 'x');\n\\Shared\\grep('/first(/', '/second(/');\n",
            'site/helpers/.keep' => '',
        ] + $files);
        $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));

        foreach (self::provideStrategies() as $name => ['strategy' => $strategy]) {
            $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

            $this->assertSame([$expected, $argument], self::patterns($occurrences), $name);
        }
    }

    /**
     * @return iterable<string, array{files: array<string, string>, expected: string, argument?: string}>
     */
    public static function provideDeclarationsOfALinkedDirectory(): iterable
    {
        $declares = static fn (string $pattern, string $parameters): string => "<?php\nnamespace Shared;\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfinal class P { const RE = '".$pattern."'; }\nfunction grep(".$parameters.") {}\n";
        $own = $declares('/own(/', '#[RegexPattern] string $a, string $b');
        $other = $declares('/other/', 'string $a, #[RegexPattern] string $b');

        yield 'psr-4' => ['files' => ['shared/composer.json' => '{"autoload": {"psr-4": {"Shared\\\\": "src/"}}}', 'shared/src/P.php' => $own, 'shared/tests/P.php' => $other], 'expected' => '/own(/'];
        yield 'psr-4, its tests in its own autoload-dev' => ['files' => ['shared/composer.json' => '{"autoload": {"psr-4": {"Shared\\\\": "src/"}}, "autoload-dev": {"psr-4": {"Shared\\\\": "tests/"}}}', 'shared/src/P.php' => $own, 'shared/tests/P.php' => $other], 'expected' => '/own(/'];
        yield 'psr-0 below the rest' => ['files' => ['shared/composer.json' => '{"autoload": {"psr-0": {"Shared": "a/lib"}}}', 'shared/a/lib/Shared/P.php' => $own, 'shared/a/P.php' => $other], 'expected' => '/own(/'];
        yield 'a class map with a file' => ['files' => ['shared/composer.json' => '{"autoload": {"classmap": ["one/P.php"]}}', 'shared/one/P.php' => $own, 'shared/one/P2.php' => $other], 'expected' => '/own(/'];
        // Composer reads the directories a "*" matches, not the files beside them.
        yield 'a class map with a star' => ['files' => ['shared/composer.json' => '{"autoload": {"classmap": ["lib/*"]}}', 'shared/lib/one/P.php' => $own, 'shared/lib/P.php' => $other], 'expected' => '/own(/'];
        yield 'files' => ['files' => ['shared/composer.json' => '{"autoload": {"files": ["boot.php"]}}', 'shared/boot.php' => $own, 'shared/boot2.php' => $other], 'expected' => '/own(/'];
        yield 'excluded from the class map' => ['files' => ['shared/composer.json' => '{"autoload": {"psr-4": {"Shared\\\\": "src/"}, "exclude-from-classmap": ["src/Tests/"]}}', 'shared/src/P.php' => $own, 'shared/src/Tests/P.php' => $other], 'expected' => '/own(/'];
        yield 'files the class map leaves out' => ['files' => ['shared/composer.json' => '{"autoload": {"files": ["boot.php"], "exclude-from-classmap": ["boot.php"]}}', 'shared/boot.php' => $own, 'shared/tests/P.php' => $other], 'expected' => '/own(/'];
        yield 'psr-4 named through another directory' => ['files' => ['shared/composer.json' => '{"autoload": {"psr-4": {"Shared\\\\": "tests/.././lib"}}}', 'shared/lib/P.php' => $own, 'shared/tests/P.php' => $other], 'expected' => '/own(/'];
        yield 'files named through another directory' => ['files' => ['shared/composer.json' => '{"autoload": {"files": ["src/../boot.php"]}}', 'shared/src/.keep' => '', 'shared/boot.php' => $own, 'shared/tests/P.php' => $other], 'expected' => '/own(/'];
        yield 'psr-4 named from outside' => ['files' => ['shared/composer.json' => '{"autoload": {"psr-4": {"Shared\\\\": "../shared/lib"}}}', 'shared/lib/P.php' => $own, 'shared/tests/P.php' => $other], 'expected' => '/own(/'];
        yield 'a class map named from outside' => ['files' => ['shared/composer.json' => '{"autoload": {"classmap": ["../shared/lib"]}}', 'shared/lib/P.php' => $own, 'shared/tests/P.php' => $other], 'expected' => '/own(/'];
        yield 'left out of a class map named from outside' => ['files' => ['shared/composer.json' => '{"autoload": {"classmap": ["../shared/lib"], "exclude-from-classmap": ["lib/Tests"]}}', 'shared/lib/P.php' => $own, 'shared/lib/Tests/P.php' => $other], 'expected' => '/own(/'];
        yield 'left out from outside' => ['files' => ['shared/composer.json' => '{"autoload": {"classmap": ["lib"], "exclude-from-classmap": ["../shared/lib/Tests"]}}', 'shared/lib/P.php' => $own, 'shared/lib/Tests/P.php' => $other], 'expected' => '/own(/'];
        yield 'files named from outside' => ['files' => ['shared/composer.json' => '{"autoload": {"files": ["../shared/boot.php"]}}', 'shared/boot.php' => $own, 'shared/tests/P.php' => $other], 'expected' => '/own(/'];
        yield 'a file of the class map it leaves out' => ['files' => ['shared/composer.json' => '{"autoload": {"psr-4": {"Shared\\\\": "src/"}, "classmap": ["one/P.php"], "exclude-from-classmap": ["one/P.php"]}}', 'shared/src/P.php' => $own, 'shared/one/P.php' => $other], 'expected' => '/own(/'];
        yield 'the rest over vendor/' => ['files' => ['shared/composer.json' => '{"autoload": {"psr-4": {"Other\\\\": "src/"}}}', 'shared/helpers/P.php' => $own, 'site/vendor/acme/lib/P.php' => $other], 'expected' => '/own(/', 'argument' => '/second(/'];
    }

    /**
     * What a linked directory is loaded of is what any composer.json of the
     * project autoloads there: that of another linked directory, of a
     * package linked into vendor/, or of the project itself.
     *
     * @param array<string, string> $files
     */
    #[Test]
    #[DataProvider('provideComposerFilesOfOthers')]
    public function test_what_another_composer_json_autoloads_of_a_linked_directory_is_loaded(array $files): void
    {
        $project = $this->makeProject($files + [
            'site/app/Q.php' => "<?php\npreg_match(\\Shared\\P::RE, 'x');\n",
            'site/helpers/.keep' => '',
            'site/vendor/acme/.keep' => '',
            'other/composer.json' => '{"autoload": {"psr-4": {"Other\\\\": "src/"}}}',
            'package/composer.json' => '{"autoload": {"psr-4": {"Package\\\\": "src/"}}}',
            'shared/composer.json' => '{"autoload": {"psr-4": {"Else\\\\": "src/"}}}',
            'shared/lib/P.php' => "<?php\nnamespace Shared;\nfinal class P { const RE = '/own(/'; }\n",
            'shared/tests/P.php' => "<?php\nnamespace Shared;\nfinal class P { const RE = '/tests(/'; }\n",
        ]);
        $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));
        $this->assertTrue(symlink($project.'/other', $project.'/site/helpers/other'));
        $this->assertTrue(symlink($project.'/package', $project.'/site/vendor/acme/package'));

        foreach (self::provideStrategies() as $name => ['strategy' => $strategy]) {
            $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

            $this->assertSame(['/own(/'], self::patterns($occurrences), $name);
        }
    }

    /**
     * @return iterable<string, array{files: array<string, string>}>
     */
    public static function provideComposerFilesOfOthers(): iterable
    {
        // The project is what Composer installs for, its "autoload-dev" with it.
        $others = [
            'another linked directory' => ['other/', '../shared/', 'autoload'],
            'a package in vendor/' => ['package/', '../shared/', 'autoload'],
            'the project' => ['site/', 'helpers/shared/', 'autoload'],
            'the project for its tests' => ['site/', 'helpers/shared/', 'autoload-dev'],
        ];
        foreach ($others as $whose => [$directory, $shared, $section]) {
            yield 'a directory autoloaded by '.$whose => ['files' => [$directory.'composer.json' => json_encode([$section => ['psr-4' => ['Shared\\' => $shared.'lib/']]], \JSON_THROW_ON_ERROR)]];
            yield 'a file autoloaded by '.$whose => ['files' => [$directory.'composer.json' => json_encode([$section => ['files' => [$shared.'lib/P.php']]], \JSON_THROW_ON_ERROR)]];
            yield 'a class map with an exclusion, of '.$whose => ['files' => [$directory.'composer.json' => json_encode([$section => ['classmap' => [$shared], 'exclude-from-classmap' => [$shared.'tests/']]], \JSON_THROW_ON_ERROR)]];
        }
    }

    /**
     * An autoload path that leads back to the project, or above it, brings
     * in what no configured path names, as a link does. A package that
     * holds the project, its demonstration say, is still read at its root.
     */
    #[Test]
    #[DataProvider('provideAutoloadPathsBackToTheProject')]
    public function test_an_autoload_path_back_to_the_project_is_not_entered(string $link, string $target, string $manifest): void
    {
        $project = $this->makeProject([
            'lib/site/app/P.php' => "<?php\nnamespace App;\nfinal class P { const RE = '/own(/'; }\n",
            'lib/site/app/Q.php' => "<?php\nnamespace App;\npreg_match(P::RE, 'x');\ngrep('/b02(/', 'x');\nscript('/script(/');\n",
            'lib/site/tests/P.php' => "<?php\nnamespace App;\nfinal class P { const RE = '/tests(/'; }\n",
            'lib/site/tests/script.php' => self::marked('script'),
            'lib/site/helpers/.keep' => '',
            'lib/site/vendor/acme/.keep' => '',
            'lib/shared/src/helpers.php' => self::HELPER,
            'lib/helpers.php' => self::HELPER,
            $target.'/composer.json' => $manifest,
        ]);
        $this->assertTrue(symlink($project.'/'.$target, $project.'/lib/site/'.$link));

        foreach (self::provideStrategies() as $name => ['strategy' => $strategy]) {
            $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/lib/site/app'], ['vendor'], declarationPaths: [$project.'/lib/site/app', $project.'/lib/site/helpers'], vendorPaths: [$project.'/lib/site/vendor']);

            $this->assertSame(['/own(/', '/b02(/'], self::patterns($occurrences), $name);
        }
    }

    /**
     * @return iterable<string, array{link: string, target: string, manifest: string}>
     */
    public static function provideAutoloadPathsBackToTheProject(): iterable
    {
        foreach (['psr-4' => '{"App\\\\": ["src", "%s"]}', 'classmap' => '["src", "%s"]'] as $type => $paths) {
            yield $type.', to the project' => ['link' => 'helpers/shared', 'target' => 'lib/shared', 'manifest' => '{"autoload": {"'.$type.'": '.sprintf($paths, '../site').'}}'];
            yield $type.', to the directory above it' => ['link' => 'helpers/shared', 'target' => 'lib/shared', 'manifest' => '{"autoload": {"'.$type.'": '.sprintf($paths, '../').'}}'];
        }

        yield 'the root of a package that holds the project' => ['link' => 'vendor/acme/lib', 'target' => 'lib', 'manifest' => '{"autoload": {"psr-4": {"App\\\\": ""}}}'];
    }

    /**
     * What the composer.json of a linked directory autoloads is read beside
     * the directory itself: the files it names one by one, whatever their
     * suffix, and what stands out of the directory, each once. A file its
     * class map leaves out is read when "files" loads it.
     */
    #[Test]
    public function test_what_a_linked_directory_autoloads_is_read_beside_it(): void
    {
        $calls = '';
        foreach (['boot', 'inside', 'mapped', 'left', 'outside', 'neighbour', 'classes', 'skipped', 'plain'] as $name) {
            $calls .= "\\App\\{$name}('/{$name}(/');\n";
        }
        $project = $this->makeProject([
            'site/app/caller.php' => "<?php\n".$calls,
            'site/helpers/.keep' => '',
            'shared/composer.json' => json_encode(['autoload' => [
                'psr-4' => ['App\\' => ['src/', '../common/src']],
                'classmap' => ['maps/mapped.inc', 'maps/left.inc', '../common/maps'],
                'files' => ['boot.inc', 'src/inside.php', '../common/outside.inc', 'missing.inc'],
                'exclude-from-classmap' => ['boot.inc', 'maps/left.inc', '../common/maps/Tests'],
            ]], \JSON_THROW_ON_ERROR),
            'shared/boot.inc' => self::marked('boot'),
            'shared/src/inside.php' => self::marked('inside'),
            'shared/maps/mapped.inc' => self::marked('mapped'),
            'shared/maps/left.inc' => self::marked('left'),
            'shared/bin/plain.inc' => self::marked('plain'),
            'common/outside.inc' => self::marked('outside'),
            'common/src/Neighbour.php' => self::marked('neighbour'),
            'common/maps/Classes.php' => self::marked('classes'),
            'common/maps/Tests/Skipped.php' => self::marked('skipped'),
        ]);
        $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));

        foreach (self::provideStrategies() as $name => ['strategy' => $strategy]) {
            $progress = new RecordingLintProgress();
            $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/site/app'], ['vendor'], $progress, declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

            $this->assertSame(['/boot(/', '/inside(/', '/mapped(/', '/outside(/', '/neighbour(/', '/classes(/'], self::patterns($occurrences), $name);
            $this->assertSame([
                [LintProgress::STEP_FILES, null, 1],
                [LintProgress::STEP_DECLARATIONS, 7, 7],
                [LintProgress::STEP_PATTERNS, 1, 1],
            ], $progress->stepSums(), $name);
        }
    }

    /**
     * PHP falls back to a function, or a constant, of the global namespace
     * where no file it loads declares one in the namespace of the call: a
     * script of a linked directory that nothing autoloads declares none,
     * and the call is read as without it. One the project loads does; so
     * does any file of a directory with no composer.json, or one that
     * autoloads nothing, which says nothing of what is loaded.
     *
     * @param array<string, string> $files
     * @param list<string>          $functions the functions configured
     * @param list<string>          $aside     the patterns read when nothing loads the script
     * @param list<string>          $loaded    those read when it is loaded
     */
    #[Test]
    #[DataProvider('provideNamesOfAScript')]
    public function test_a_script_a_linked_directory_does_not_autoload_hides_no_global_name(string $script, string $call, array $files, array $functions, array $aside, array $loaded): void
    {
        $manifests = [
            'the script is not loaded' => ['{"autoload": {"psr-4": {"App\\\\": "src/"}}}', $aside],
            'a file of the autoloader' => ['{"autoload": {"files": ["bin/script.php"]}}', $loaded],
            'no composer.json' => [null, $loaded],
            // One that names no path to load says nothing of what is loaded.
            'a composer.json with no autoload' => ['{"autoload-dev": {"psr-4": {"App\\\\": "tests/"}}}', $loaded],
            'an empty autoload' => ['{"autoload": {"psr-4": {}, "exclude-from-classmap": ["bin/"]}}', $loaded],
            'an autoload whose paths are missing' => ['{"autoload": {"classmap": ["missing*/"]}}', $aside],
        ];
        foreach ($manifests as $manifest => [$json, $expected]) {
            $project = $this->makeProject([
                'site/app/caller.php' => "<?php\nnamespace App;\n".$call."\n",
                'site/helpers/.keep' => '',
                'shared/bin/script.php' => "<?php\nnamespace App;\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\n".$script."\n",
            ] + $files + (null === $json ? [] : ['shared/composer.json' => $json]));
            $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));

            foreach (['tokens' => new TokenBasedExtractionStrategy($functions), 'php-parser' => new PhpParserExtractionStrategy($functions)] as $name => $strategy) {
                $occurrences = (new PatternExtractor($strategy))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

                $this->assertSame($expected, self::patterns($occurrences), $manifest.', '.$name);
            }
        }
    }

    /**
     * @return iterable<string, array{script: string, call: string, files: array<string, string>, functions: list<string>, aside: list<string>, loaded: list<string>}>
     */
    public static function provideNamesOfAScript(): iterable
    {
        $row = static fn (string $script, string $call, array $aside, array $loaded, array $files = [], array $functions = []): array => ['script' => $script, 'call' => $call, 'files' => $files, 'functions' => $functions, 'aside' => $aside, 'loaded' => $loaded];
        $global = "<?php\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfunction grep(#[RegexPattern] string \$p) {}\n";
        $second = '#[RegexPattern] string $b) {}';

        yield 'a native function' => $row('function preg_match($a, $b) {}', "preg_match('/one(/', '/two(/');", ['/one(/'], []);
        yield 'a native function, another parameter marked' => $row('function preg_match(string $a, '.$second, "preg_match('/one(/', '/two(/');", ['/one(/'], ['/two(/']);
        // A qualified or an imported name reaches its own function alone.
        foreach (['its whole name' => '\\App\\%s(%s);', 'a relative name' => 'namespace\\%s(%s);', 'an import' => 'use function App\\%1$s; %1$s(%2$s);', 'an alias' => 'use function App\\%s as called; called(%s);'] as $spelling => $written) {
            $preg = sprintf($written, 'preg_match', "'/one(/', '/two(/'");
            $grep = sprintf($written, 'grep', "'/one(/', '/two(/'");
            yield 'a native function called by '.$spelling => $row('function preg_match($a, $b) {}', $preg, [], []);
            yield 'a native function, another parameter marked, called by '.$spelling => $row('function preg_match(string $a, '.$second, $preg, ['/two(/'], ['/two(/']);
            yield 'a configured function called by '.$spelling => $row('function grep($a, $b) {}', $grep, [], [], functions: ['grep#0']);
            yield 'a configured function, another parameter marked, called by '.$spelling => $row('function grep(string $a, '.$second, $grep, ['/two(/'], ['/two(/'], functions: ['grep#0']);
            yield 'a function a library marks, another parameter marked, called by '.$spelling => $row('function grep(string $a, '.$second, $grep, ['/two(/'], ['/two(/'], ['site/vendor/fix/global.php' => $global]);
        }
        yield 'a configured function' => $row('function grep($a, $b) {}', "grep('/one(/', '/two(/');", ['/one(/'], [], functions: ['grep#0']);
        yield 'a configured function, another parameter marked' => $row('function grep(string $a, '.$second, "grep('/one(/', '/two(/');", ['/one(/'], ['/two(/'], functions: ['grep#0']);
        yield 'a function a library marks' => $row('function grep($a, $b) {}', "grep('/one(/', '/two(/');", ['/one(/'], [], ['site/vendor/fix/global.php' => $global]);
        yield 'a function a library marks, another parameter marked' => $row('function grep(string $a, '.$second, "grep('/one(/', '/two(/');", ['/one(/'], ['/two(/'], ['site/vendor/fix/global.php' => $global]);
        yield 'a function the project marks' => $row('function grep($a, $b) {}', "grep('/one(/', '/two(/');", ['/one(/'], [], ['site/app/global.php' => $global]);
        yield 'a function the project declares' => $row('function grep(string $a, '.$second, "grep('/one(/', '/two(/');", [], ['/two(/'], ['site/app/global.php' => "<?php\nfunction grep(\$a, \$b) {}\n"]);
        yield 'a function a library declares' => $row('function grep(string $a, '.$second, "grep('/one(/', '/two(/');", [], ['/two(/'], ['site/vendor/fix/global.php' => "<?php\nif (!function_exists('grep')) {\n    function grep(\$a, \$b) {}\n}\n"]);
        yield 'a function of PHP' => $row('function trim(string $a, '.$second, "trim('/one(/', '/two(/');", [], ['/two(/']);
        yield 'a function configured in the namespace' => $row('function grep(string $a, '.$second, "grep('/one(/', '/two(/');", ['/one(/'], ['/one(/'], functions: ['App\grep#0', 'grep#1']);
        yield 'a function that writes the pattern' => $row('function sprintf($a, $b) {}', "\\preg_match(sprintf('/%s(/', 'one'), 'x');", ['/one(/'], []);
        yield 'the function that declares a constant' => $row('function define($a, $b) {}', "\\preg_match(\\RE, 'x');", ['/one(/'], [], ['site/app/defines.php' => "<?php\nnamespace App;\ndefine('RE', '/one(/');\n"]);
        yield 'a constant' => $row("const RE = '/two(/';", "\\preg_match(RE, 'x');", ['/one(/'], ['/two(/'], ['site/app/constants.php' => "<?php\nconst RE = '/one(/';\n"]);
        yield 'a constant of PHP' => $row("const PHP_OS_FAMILY = '/two(/';", "\\preg_match(PHP_OS_FAMILY, 'x');", [], ['/two(/']);
        yield 'a constant called by its whole name' => $row("const RE = '/two(/';", "\\preg_match(\\App\\RE, 'x');", ['/two(/'], ['/two(/'], ['site/app/constants.php' => "<?php\nconst RE = '/one(/';\n"]);
        yield 'a constant of a library' => $row("const RE = '/two(/';", "\\preg_match(RE, 'x');", ['/one(/'], ['/two(/'], ['site/vendor/fix/constants.php' => "<?php\nconst RE = '/one(/';\n"]);
    }

    /**
     * A name only the script declares is still read there: a function or a
     * constant its namespace gives, whatever the call spells.
     */
    #[Test]
    public function test_a_name_only_a_script_of_a_linked_directory_declares_is_read_there(): void
    {
        $project = $this->makeProject([
            'site/app/caller.php' => "<?php\nnamespace App;\ngrep('/one(/', '/two(/');\n\\App\\grep('/three(/', '/four(/');\n\\preg_match(RE, 'x');\nfind('/five(/', '/six(/');\n",
            'site/helpers/.keep' => '',
            'shared/composer.json' => '{"autoload": {"psr-4": {"App\\\\": "src/"}}}',
            'shared/bin/script.php' => "<?php\nnamespace App;\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfunction grep(string \$a, #[RegexPattern] string \$b) {}\nfunction find(\$a, \$b) {}\nconst RE = '/seven(/';\n",
            'shared/bin/global.php' => "<?php\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfunction find(#[RegexPattern] string \$p) {}\n",
        ]);
        $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));

        foreach (self::provideStrategies() as $name => ['strategy' => $strategy]) {
            $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

            // App\find(), of the script, comes before the find() of another.
            $this->assertSame(['/two(/', '/four(/', '/seven(/'], self::patterns($occurrences), $name);
        }
    }

    /**
     * What only a file nothing loads declares comes last: after what the
     * project loads, what the libraries declare and what PHP has.
     *
     * @param array<string, string> $files
     * @param list<string>          $expected
     */
    #[Test]
    #[DataProvider('provideDeclarationsNothingLoads')]
    public function test_what_nothing_loads_is_looked_for_last(string $call, array $files, array $expected): void
    {
        $project = $this->makeProject([
            'site/app/caller.php' => "<?php\nnamespace App;\n".$call."\n",
            'site/helpers/.keep' => '',
            'shared/composer.json' => '{"autoload": {"psr-4": {"Shared\\\\": "src/"}}}',
        ] + $files);
        $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));

        foreach (self::provideStrategies() as $name => ['strategy' => $strategy]) {
            $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

            $this->assertSame($expected, self::patterns($occurrences), $name);
        }
    }

    /**
     * @return iterable<string, array{call: string, files: array<string, string>, expected: list<string>}>
     */
    public static function provideDeclarationsNothingLoads(): iterable
    {
        $file = static fn (string $namespace, string $code): string => "<?php\n".('' === $namespace ? '' : 'namespace '.$namespace.";\n")."use PHPRegex\\Parser\\Attribute\\RegexPattern;\n".$code."\n";
        $first = 'function grep(#[RegexPattern] string $a, string $b) {}';
        $second = 'function grep(string $a, #[RegexPattern] string $b) {}';
        $neither = 'function grep(string $a, string $b) {}';
        $calls = "grep('/one(/', '/two(/');";
        $reads = "\\preg_match(RE, 'x');";

        foreach (['a linked file loaded' => 'shared/src/declared.php', 'a library' => 'site/vendor/fix/declared.php', 'the project' => 'site/app/declared.php'] as $where => $loaded) {
            foreach (['global' => '', 'namespaced' => 'App'] as $kind => $namespace) {
                yield 'a '.$kind.' constant, after '.$where => ['call' => $reads, 'files' => [$loaded => $file($namespace, "const RE = '/loaded(/';"), 'shared/bin/s.php' => $file($namespace, "const RE = '/script(/';")], 'expected' => ['/loaded(/']];
                yield 'a '.$kind.' function, after '.$where => ['call' => $calls, 'files' => [$loaded => $file($namespace, $first), 'shared/bin/s.php' => $file($namespace, $second)], 'expected' => ['/one(/']];
                yield 'a '.$kind.' function, after one '.$where.' marks nothing in' => ['call' => $calls, 'files' => [$loaded => $file($namespace, $neither), 'shared/bin/s.php' => $file($namespace, $second)], 'expected' => []];
            }
        }

        // What the project autoloads for its tests is loaded, as the rest is.
        yield 'a namespaced function, that the project loads for its tests' => ['call' => $calls, 'files' => ['site/composer.json' => '{"autoload-dev": {"files": ["helpers/shared/bin/s.php"]}}', 'shared/bin/s.php' => $file('App', $second), 'site/vendor/fix/declared.php' => $file('', $first)], 'expected' => ['/two(/']];

        // A library republishes a function of PHP under its own namespace; a
        // script that stands in for it, in the tests, changes nothing.
        yield 'a function of PHP a library republishes' => ['call' => "\\Safe\\preg_match('/one(/', 'x');", 'files' => ['site/vendor/fix/safe.php' => $file('Safe', 'function preg_match($a, $b) {}'), 'shared/bin/s.php' => $file('Safe', 'function preg_match($a, $b) {}')], 'expected' => ['/one(/']];
        yield 'a method, with its class, before a library' => ['call' => "Text::grep('/one(/', '/two(/');", 'files' => ['site/vendor/fix/Text.php' => $file('App', 'final class Text { public static '.$first.' }'), 'shared/bin/Text.php' => $file('App', 'final class Text { public static '.$second.' }')], 'expected' => ['/two(/']];
        yield 'a method, with its class, after the project' => ['call' => "Text::grep('/one(/', '/two(/');", 'files' => ['site/app/Text.php' => $file('App', 'final class Text { public static '.$first.' }'), 'shared/bin/Text.php' => $file('App', 'final class Text { public static '.$second.' }')], 'expected' => ['/one(/']];
        yield 'a constant two scripts declare, the one of the namespace first' => ['call' => $reads, 'files' => ['shared/bin/s.php' => $file('App', "const RE = '/namespace(/';"), 'shared/bin/t.php' => $file('', "const RE = '/global(/';")], 'expected' => ['/namespace(/']];
        yield 'a function two scripts declare, the one of the namespace first' => ['call' => $calls, 'files' => ['shared/bin/s.php' => $file('App', $second), 'shared/bin/t.php' => $file('', $first)], 'expected' => ['/two(/']];
        yield 'a function of PHP a script declares where it is missing' => ['call' => "trim('/one(/', '/two(/');", 'files' => ['shared/bin/s.php' => $file('', "if (!function_exists('trim')) { ".str_replace('grep', 'trim', $second).' }')], 'expected' => []];
    }

    /**
     * The order says which declaration a call reaches, not what the
     * declaration reads: a constant is read as from the file that writes
     * it, and nothing where another declaration of a name it reads comes
     * first: PHP keeps one of the two, and no code may hold the pattern.
     *
     * @param array<string, string> $files
     * @param list<string>          $expected
     */
    #[Test]
    #[DataProvider('provideConstantsOfAScript')]
    public function test_a_constant_of_a_script_is_read_as_from_its_file(string $constant, array $files, array $expected): void
    {
        $project = $this->makeProject([
            'site/app/caller.php' => "<?php\nnamespace App;\n\\preg_match(".$constant.", 'x');\n",
            'site/helpers/.keep' => '',
            'shared/composer.json' => '{"autoload": {"psr-4": {"Shared\\\\": "src/"}}}',
        ] + $files);
        $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));

        foreach (self::provideStrategies() as $name => ['strategy' => $strategy]) {
            $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

            $this->assertSame($expected, self::patterns($occurrences), $name);
        }
    }

    /**
     * @return iterable<string, array{constant: string, files: array<string, string>, expected: list<string>}>
     */
    public static function provideConstantsOfAScript(): iterable
    {
        $file = static fn (string $namespace, string $code): string => "<?php\n".('' === $namespace ? '' : 'namespace '.$namespace.";\n").$code."\n";
        $script = $file('App', "const PART = 'script(';\nconst RE = '/'.PART.'/';\nfinal class S { const RE = '/'.PART.'/'; const LIST = ['/'.PART.'/' => '/'.PART.'x/']; }");

        foreach (['the project' => 'site/app/parts.php', 'a linked file loaded' => 'shared/src/parts.php', 'a library' => 'site/vendor/fix/parts.php'] as $where => $loaded) {
            $part = [$loaded => $file('', "const PART = 'loaded(';")];
            yield 'a constant of the script, over a global one of '.$where => ['constant' => 'RE', 'files' => ['shared/bin/s.php' => $script] + $part, 'expected' => ['/script(/']];
            yield 'a class of the script, over a global constant of '.$where => ['constant' => 'S::RE', 'files' => ['shared/bin/s.php' => $script] + $part, 'expected' => ['/script(/']];
            yield 'a constant the script defines, over a global one of '.$where => ['constant' => 'DEFINED', 'files' => ['shared/bin/s.php' => $file('App', "const PART = 'script(';\ndefine('App\\DEFINED', '/'.PART.'/');")] + $part, 'expected' => ['/script(/']];
            yield 'a constant of the script that reads one nothing declares, beside '.$where => ['constant' => 'RE', 'files' => ['shared/bin/s.php' => $file('App', "const RE = '/('.NOWHERE.'/';")] + $part, 'expected' => []];
            yield 'an item of the script, over a global constant of '.$where => ['constant' => "S::LIST['/script(/']", 'files' => ['shared/bin/s.php' => $script] + $part, 'expected' => ['/script(x/']];
            yield 'a constant of another script, over a global one of '.$where => ['constant' => 'RE', 'files' => ['shared/bin/s.php' => $file('App', "const RE = '/'.PART.'/';"), 'shared/bin/t.php' => $file('App', "const PART = 'script(';")] + $part, 'expected' => ['/script(/']];
            yield 'a loaded constant, a script declaring its part in the namespace, and '.$where.' a global one' => ['constant' => 'RE', 'files' => ['site/app/re.php' => $file('App', "const RE = '/'.PART.'/';"), 'shared/bin/s.php' => $file('App', "const PART = 'script(';")] + $part, 'expected' => ['/loaded(/']];

            // One name for two values, which PHP gives one of: the script
            // reads its own only where the other file has not run.
            yield 'a part of the script '.$where.' declares too' => ['constant' => 'RE', 'files' => ['shared/bin/s.php' => $script, $loaded => $file('App', "const PART = 'loaded(';")], 'expected' => []];
            yield 'a global part of the script '.$where.' declares too' => ['constant' => 'RE', 'files' => ['shared/bin/s.php' => $file('', "const PART = 'script(';\nconst RE = '/'.PART.'/';")] + $part, 'expected' => []];
            yield 'a class of the script '.$where.' declares too' => ['constant' => 'RE', 'files' => ['shared/bin/s.php' => $file('App', "final class P { const PART = 'script('; }\nconst RE = '/'.P::PART.'/';"), $loaded => $file('App', "final class P { const PART = 'loaded('; }")], 'expected' => 'site/vendor/fix/parts.php' === $loaded ? ['/script(/'] : []];
        }
    }

    /**
     * Below a path the project reads, a package linked into a directory
     * Composer installs to gives what Composer autoloads from it, as below
     * vendor/ itself: the library paths, and any directory holding the list
     * of what Composer installed there.
     *
     * @param array<string, string> $files
     */
    #[Test]
    #[DataProvider('provideInstallationsBelowADeclarationPath')]
    public function test_a_package_linked_into_an_installation_below_a_declaration_path_gives_what_composer_autoloads(string $link, string $declared, array $files): void
    {
        $project = $this->makeProject([
            'site/app/caller.php' => "<?php\n\\App\\grep('/b02(/', 'x');\n\\App\\loaded('/loaded(/');\n",
            'lib/composer.json' => '{"autoload": {"psr-4": {"App\\\\": "src/"}}}',
            'lib/src/Loaded.php' => self::marked('loaded'),
            'lib/tests/Helpers.php' => self::HELPER,
            \dirname($link).'/.keep' => '',
        ] + $files);
        $this->assertTrue(symlink($project.'/lib', $project.'/'.$link));

        $occurrences = (new PatternExtractor(new TokenBasedExtractionStrategy()))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/'.$declared], vendorPaths: [$project.'/site/vendor']);

        $this->assertSame(['/loaded(/'], self::patterns($occurrences));
    }

    /**
     * @return iterable<string, array{link: string, declared: string, files: array<string, string>}>
     */
    public static function provideInstallationsBelowADeclarationPath(): iterable
    {
        yield 'vendor/ below the path' => ['link' => 'site/vendor/acme/lib', 'declared' => 'site', 'files' => []];
        yield 'a path below vendor/' => ['link' => 'site/vendor/acme/lib', 'declared' => 'site/vendor/acme', 'files' => []];
        yield 'the installation of a package of the project' => ['link' => 'site/packages/one/vendor/acme/lib', 'declared' => 'site/packages', 'files' => ['site/packages/one/vendor/composer/installed.json' => '{"packages": []}']];
    }

    /**
     * One directory linked both ways is read whole, whichever of the two
     * links the walk meets first.
     */
    #[Test]
    #[DataProvider('provideProjectLinkNames')]
    public function test_a_directory_linked_by_the_project_and_into_vendor_is_read_whole(string $link): void
    {
        $project = $this->makeProject([
            'site/app/caller.php' => "<?php\n\\App\\grep('/b02(/', 'x');\n\\App\\loaded('/loaded(/');\n\\App\\excluded('/excluded(/');\n",
            'lib/composer.json' => '{"autoload": {"classmap": ["src/"], "exclude-from-classmap": ["src/Tests/"]}}',
            'lib/src/Loaded.php' => self::marked('loaded'),
            'lib/src/Tests/Excluded.php' => self::marked('excluded'),
            'lib/Helpers.php' => self::HELPER,
            'site/vendor/acme/.keep' => '',
            \dirname($link).'/.keep' => '',
        ]);
        $this->assertTrue(symlink($project.'/lib', $project.'/site/vendor/acme/lib'));
        $this->assertTrue(symlink($project.'/lib', $project.'/'.$link));

        $occurrences = (new PatternExtractor(new TokenBasedExtractionStrategy()))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site'], vendorPaths: [$project.'/site/vendor']);

        $this->assertSame(['/b02(/', '/loaded(/', '/excluded(/'], self::patterns($occurrences));
    }

    /**
     * @return iterable<string, array{link: string}>
     */
    public static function provideProjectLinkNames(): iterable
    {
        yield 'a link sorted before vendor/' => ['link' => 'site/aliases/lib'];
        yield 'a link sorted after vendor/' => ['link' => 'site/zelpers/lib'];
    }

    /**
     * An "exclude-from-classmap" pattern is read as Composer reads it,
     * whichever separators spell it, repeated or not.
     */
    #[Test]
    #[DataProvider('provideExclusionSpellings')]
    public function test_an_exclusion_leaves_out_what_it_names_however_it_is_spelled(string $pattern): void
    {
        $project = $this->makeProject([
            'app/caller.php' => "<?php\n\\App\\grep('/b02(/', 'x');\n\\App\\fixture('/fixture(/');\n",
            'packages/lib/composer.json' => json_encode(['autoload' => ['classmap' => ['src/'], 'exclude-from-classmap' => [$pattern]]], \JSON_THROW_ON_ERROR),
            'packages/lib/src/Helpers.php' => self::HELPER,
            'packages/lib/src/Tests/Fixture.php' => self::marked('fixture'),
            'vendor/acme/.keep' => '',
        ]);
        $this->assertTrue(symlink($project.'/packages/lib', $project.'/vendor/acme/lib'));

        $occurrences = (new PatternExtractor(new TokenBasedExtractionStrategy()))->extract([$project.'/app'], ['vendor'], vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/b02(/'], self::patterns($occurrences));
    }

    public static function provideExclusionSpellings(): iterable
    {
        yield 'one separator' => ['pattern' => 'src/Tests/'];
        yield 'repeated separators' => ['pattern' => 'src//Tests//'];
        yield 'a backslash' => ['pattern' => 'src\\Tests'];
        yield 'doubled backslashes' => ['pattern' => 'src\\\\Tests'];
        yield 'leading dot and slashes' => ['pattern' => './/src///Tests'];
    }

    public static function provideManifests(): iterable
    {
        yield 'no autoload' => ['manifest' => '{"name": "acme/lib"}', 'expected' => []];
        yield 'an empty autoload' => ['manifest' => '{"autoload": {}}', 'expected' => []];
        yield 'paths that are not strings' => ['manifest' => '{"autoload": {"psr-4": {"App\\\\": [1, null]}, "psr-0": "src", "classmap": {"a": 2}, "files": [3], "exclude-from-classmap": [4]}}', 'expected' => []];
        yield 'not JSON' => ['manifest' => '{', 'expected' => ['/b02(/']];
        yield 'not an object' => ['manifest' => '"src"', 'expected' => ['/b02(/']];
        yield 'an empty list' => ['manifest' => ' []', 'expected' => ['/b02(/']];
        yield 'a list' => ['manifest' => '["src"]', 'expected' => ['/b02(/']];
        yield 'an empty object' => ['manifest' => "\n {}", 'expected' => []];
        yield 'an object with numbered keys' => ['manifest' => '{"0": "src"}', 'expected' => []];
        yield 'no manifest' => ['manifest' => null, 'expected' => ['/b02(/']];
    }

    /**
     * An unqualified call in a namespace calls that namespace's function
     * when it is declared, marked or not: a global function a library marks
     * does not capture it. Where the namespace declares none, the global one
     * is called and read.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategies')]
    public function test_a_vendor_global_declaration_does_not_capture_a_namespaced_project_function(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'app/own.php' => "<?php\nnamespace App;\nfunction grep(string \$haystack) {}\ngrep('a(b');\n",
            'app/Other/elsewhere.php' => "<?php\nnamespace App\\Other;\ngrep('/c(/');\n",
            'vendor/fix/global.php' => "<?php\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfunction grep(#[RegexPattern] string \$p) {}\n",
        ]);

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/app'], ['vendor'], vendorPaths: [$project.'/vendor']);

        $this->assertSame(['/c(/'], self::patterns($occurrences));
    }

    /**
     * A global function the configuration names captures no more than one
     * a library marks: an unqualified call in a namespace that declares its
     * own function of that name, in another file, calls that one.
     *
     * @param \Closure(): ExtractorInterface $strategy
     */
    #[Test]
    #[DataProvider('provideStrategiesConfiguringGrep')]
    public function test_a_configured_global_function_does_not_capture_a_namespaced_project_function(\Closure $strategy): void
    {
        $project = $this->makeProject([
            'app/own.php' => "<?php\nnamespace App;\nfunction grep(string \$haystack) {}\n",
            'app/caller.php' => "<?php\nnamespace App;\ngrep('a(b');\n",
            'app/Other/elsewhere.php' => "<?php\nnamespace App\\Other;\ngrep('/c(/');\n",
        ]);

        $occurrences = (new PatternExtractor($strategy()))->extract([$project.'/app']);

        $this->assertSame(['/c(/'], self::patterns($occurrences));
    }

    /**
     * A file the PHP parser refuses is read with the tokenizer, which knows
     * the functions declared in the other files, and the plain namespaced
     * ones that keep a global declaration from capturing a call.
     */
    #[Test]
    #[DataProvider('provideWorkers')]
    #[RequiresFunction('pcntl_fork')]
    public function test_a_file_the_parser_refuses_reads_calls_to_functions_declared_elsewhere(int $workers): void
    {
        $project = $this->makeProject([
            'lib/a_helper.php' => self::HELPER,
            'lib/b_broken.php' => "<?php\nnamespace Own;\n\\App\\grep('/b02(/', 'x');\ngrep('/own(/');\nfunction (\n",
            'lib/c_own.php' => "<?php\nnamespace Own;\nfunction grep(string \$haystack) {}\n",
            'vendor/fix/global.php' => "<?php\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfunction grep(#[RegexPattern] string \$p) {}\n",
        ]);
        $this->assertTrue(class_exists(ParserFactory::class));

        $occurrences = (new PatternExtractor(new PhpParserExtractionStrategy()))->extract([$project.'/lib'], ['vendor'], null, $workers, vendorPaths: [$project.'/vendor']);

        $fallbacks = array_values(array_filter($occurrences, static fn (PatternOccurrence $occurrence): bool => null !== $occurrence->parserFallback));
        $this->assertCount(1, $fallbacks);
        $this->assertSame($project.'/lib/b_broken.php', $fallbacks[0]->file);
        $this->assertSame(['/b02(/'], self::patterns(array_filter($occurrences, static fn (PatternOccurrence $occurrence): bool => null === $occurrence->parserFallback)));
    }

    /**
     * @return iterable<string, array{workers: int}>
     */
    public static function provideWorkers(): iterable
    {
        yield 'serial' => ['workers' => 1];
        yield 'four jobs' => ['workers' => 4];
    }

    /**
     * @return iterable<string, array{strategy: \Closure(): (ExtractorInterface&PatternFunctionAwareInterface)}>
     */
    public static function provideStrategies(): iterable
    {
        yield 'tokens' => ['strategy' => static fn (): TokenBasedExtractionStrategy => new TokenBasedExtractionStrategy()];
        yield 'php-parser' => ['strategy' => static fn (): PhpParserExtractionStrategy => new PhpParserExtractionStrategy()];
    }

    public static function provideStrategiesConfiguringGrep(): iterable
    {
        yield 'tokens' => ['strategy' => static fn (): TokenBasedExtractionStrategy => new TokenBasedExtractionStrategy(['grep#0'])];
        yield 'php-parser' => ['strategy' => static fn (): PhpParserExtractionStrategy => new PhpParserExtractionStrategy(['grep#0'])];
    }

    /**
     * A file declaring App\<name>(), its first parameter marked.
     */
    private static function marked(string $name): string
    {
        return "<?php\nnamespace App;\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfunction {$name}(#[RegexPattern] string \$regex) {}\n";
    }

    /**
     * @param array<PatternOccurrence> $occurrences
     *
     * @return list<string>
     */
    private static function patterns(array $occurrences): array
    {
        return array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences));
    }

    /**
     * The payload files a run of workers could leave in the temporary
     * directory.
     *
     * @return list<string>
     */
    private static function payloadFiles(): array
    {
        return array_values(array_filter(glob(sys_get_temp_dir().'/'.ForkedWorkerPool::PAYLOAD_PREFIX.'*') ?: [], is_file(...)));
    }
}
