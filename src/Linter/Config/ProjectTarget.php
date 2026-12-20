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

namespace PHPRegex\Linter\Config;

use PHPRegex\Linter\Exception\UnsupportedTargetException;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\ParserOptions;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Validation\RangeDiff;

/**
 * The PHP, the PCRE2 and the locale a project's patterns are judged for,
 * and where each came from.
 *
 * The PHP version is the --php-version option, else regex.json's
 * phpVersion, else composer.json (config.platform.php, then the lowest
 * version require.php allows), else the running PHP. The PCRE2 release is
 * the --pcre-version option, else regex.json's pcreVersion, else the one
 * composer.json pins in config.platform.lib-pcre, each used as is, older or
 * newer than the one the PHP bundles; else the running PCRE2 when the PHP is
 * the running PHP's minor version; else the one the PHP bundles
 * (ParserOptions::resolveTarget()). The same order gives the PCRE2 of every
 * later version of the range, and of each version a guard or a marker keeps.
 * The LC_CTYPE locale is the --locale option, else regex.json's locale,
 * else the runtime's: it is the same at every version of the range.
 * A project is judged for its lowest PHP because a pattern must compile on
 * every version the project installs on.
 *
 * When require.php gives the PHP, or a source names a range (a Composer
 * constraint, or a {"min", "max"} object, TargetSpec), the range also holds
 * every PHP version a rule of the library changes at that the constraint
 * allows above its floor, up to its ceiling: a pattern valid on the floor
 * may be refused by a later PHP the project installs on. A range is judged
 * alike wherever it is named. A single version is exact: the range is that
 * version.
 *
 * A PCRE2 release older than 10.39, the oldest whose rules the library
 * knows in full, is judged with the 10.39 rules but for the few older
 * changes it names, and a notice says so. A PHP that ships PCRE1, 7.2 and
 * earlier, is never judged: no verdict of the library holds for it. A
 * version named below 7.3 is refused, and so is a range, named or read from
 * require.php, that allows no PHP of 7.3 or later. A range that also allows
 * one is judged from the lowest it allows, even under a config.platform.php
 * below 7.3, which only pins the PHP Composer resolves the dependencies
 * for, and a notice says the versions below 7.3 are not judged.
 *
 * Reading composer.json never fails: what cannot be read becomes a notice
 * and the running PHP is used; a lib-pcre that names no release is passed
 * over with a notice.
 *
 * @internal
 *
 * @phpstan-type TargetDescription array{php: string, pcre: string, guard?: string, guard_pcre?: string}
 *
 * @phpstan-import-type LintConfig from LintConfigResult
 */
final class ProjectTarget
{
    /**
     * Where the PHP comes from when nothing names it.
     */
    private const RUNNING_PHP = 'running PHP';

    /**
     * @param string                          $source       where the PHP came from
     * @param string|null                     $pcreSource   where the PCRE2 release came from; null when nothing named it
     * @param string|null                     $localeSource where the locale came from; null when nothing named it
     * @param list<string>                    $notices
     * @param list<PcreTarget>                $range        the target first
     * @param list<array{int, int|null}>|null $admitted     the PHP versions the project installs on, from
     *                                                      require.php; the series of the target when null
     * @param string|null                     $pinnedPcre   the PCRE2 release named for every version
     */
    private function __construct(
        private readonly PcreTarget $target,
        private readonly string $source,
        private readonly ?string $pcreSource,
        private readonly ?string $localeSource,
        private readonly array $notices,
        private readonly array $range,
        private readonly ?array $admitted = null,
        private readonly ?string $pinnedPcre = null,
    ) {}

    /**
     * The target of the CLI: the command-line options, then regex.json.
     *
     * @param string|null           $phpFlag    the --php-version option
     * @param string|null           $pcreFlag   the --pcre-version option
     * @param LintConfig            $config     the loaded regex.json
     * @param string                $projectDir where composer.json is read, never a parent of it
     * @param array<string, string> $env        the environment, for COMPOSER
     * @param string|null           $localeFlag the --locale option
     *
     * @throws InvalidRegexOptionException when an option or regex.json names no version, or a locale the
     *                                     machine cannot set
     * @throws UnsupportedTargetException  when the PHP to judge for ships PCRE1
     */
    public static function resolve(?string $phpFlag, ?string $pcreFlag, array $config, string $projectDir, array $env, ?string $localeFlag = null): self
    {
        $configPhp = $config['phpVersion'] ?? null;
        $configPcre = $config['pcreVersion'] ?? null;
        $configLocale = $config['locale'] ?? null;

        return self::fromSources(
            ['--php-version' => $phpFlag, 'regex.json' => $configPhp],
            ['--pcre-version' => $pcreFlag, 'regex.json' => \is_string($configPcre) ? $configPcre : null],
            $projectDir,
            $env,
            ['--locale' => $localeFlag, 'regex.json' => \is_string($configLocale) ? $configLocale : null],
        );
    }

    /**
     * The target of an entry point that names its own settings: for each
     * field, the first source that is set, in the order given; then, for
     * the PHP version, composer.json and the running PHP, for the PCRE2
     * release, the one the PHP version bundles, and for the locale, the
     * runtime's.
     *
     * @param array<string, string|int|array{min: string|int, max: string|int}|null> $php        source name => version or range,
     *                                                                                           as TargetSpec reads it, e.g.
     *                                                                                           "php_regex.php_version" => "8.2"
     * @param array<string, string|null>                                             $pcre       source name => PCRE2 release
     * @param string|null                                                            $projectDir where composer.json is read, never
     *                                                                                           a parent of it; null reads none
     * @param array<string, string>                                                  $env        the environment, for COMPOSER
     * @param array<string, string|null>                                             $locale     source name => LC_CTYPE locale
     *
     * @throws InvalidRegexOptionException when a source that is set names no version and no range, or a
     *                                     locale the machine cannot set
     * @throws UnsupportedTargetException  when the PHP to judge for ships PCRE1, or the range named allows
     *                                     no PHP on PCRE2
     */
    public static function fromSources(array $php, array $pcre, ?string $projectDir, array $env, array $locale = []): self
    {
        $notices = [];
        $runningPhp = false;
        $phpVersionId = null;
        $phpSource = null;
        $intervals = null;

        foreach ($php as $name => $version) {
            if (null === $version) {
                continue;
            }

            if (\is_array($version)) {
                $intervals = [TargetSpec::minMax($version['min'], $version['max'])];
            } else {
                $intervals = TargetSpec::intervals($version);
                if (null === $intervals) {
                    // "runtime", as PHPStan's phpVersion takes it: the PHP
                    // running the command, with the PCRE2 it links.
                    if (\is_string($version) && 'runtime' === Ascii::lower(trim($version, " \t\n\r\0\x0B"))) {
                        [$phpVersionId, $phpSource, $runningPhp] = [\PHP_VERSION_ID, $name.' (running PHP)', true];

                        break;
                    }

                    [$phpVersionId, $phpSource] = [self::onPcre2(ParserOptions::phpVersionIdOf($version), $name.' names'), (string) $name];

                    break;
                }
            }

            // A range is judged as a require.php range: from its lowest PHP
            // on PCRE2, at every gate point it allows above it.
            [$phpVersionId, $phpSource] = [self::rangeFloor($intervals, (string) $name, $notices), (string) $name];

            break;
        }

        if (null === $phpVersionId || null === $phpSource) {
            $fromComposer = null === $projectDir ? null : ComposerPlatform::read($projectDir, $env, $notices);
            if (null === $fromComposer) {
                [$phpVersionId, $phpSource, $runningPhp] = [\PHP_VERSION_ID, self::RUNNING_PHP, true];
            } else {
                [$phpVersionId, $phpSource, $constraint] = $fromComposer;
                $intervals = null === $constraint ? null : ComposerConstraint::intervals($constraint);
            }
        }

        $pcreVersion = null;
        $pcreSource = null;
        foreach ($pcre as $name => $release) {
            if (null !== $release) {
                [$pcreVersion, $pcreSource] = [$release, (string) $name];

                break;
            }
        }

        $localeName = null;
        $localeSource = null;
        foreach ($locale as $name => $value) {
            if (null !== $value) {
                [$localeName, $localeSource] = [$value, (string) $name];

                break;
            }
        }

        if (null === $pcreVersion && null !== $projectDir) {
            [$pcreVersion, $pcreSource, $passedOver] = self::libPcre($projectDir, $env);
            if (null !== $passedOver) {
                $notices[] = $passedOver.': passed over.';
            }
        }

        $pinnedPcre = $pcreVersion;
        $target = ParserOptions::resolveTarget($runningPhp ? null : $phpVersionId, $pcreVersion, $localeName, true);
        $range = self::rangeFor($target, $intervals ?? [], $pinnedPcre);
        $admitted = null === $intervals ? null : self::admittedFrom($phpVersionId, $intervals);

        // A release older than the library knows in full is judged with
        // the rules of the oldest it does: said once for the whole range,
        // in the words every range verdict uses.
        $older = RangeDiff::notice(RangeDiff::judgedWith($range));
        if (null !== $older) {
            $notices[] = $older;
        }
        // A newer one, with the rules of the newest it knows.
        $newer = RangeDiff::newerNotice($range);
        if (null !== $newer) {
            $notices[] = $newer;
        }

        return new self($target, $phpSource, $pcreSource, $localeSource, $notices, $range, $admitted, $pinnedPcre);
    }

    /**
     * The target of a PHP version below the first on PCRE2 that a static
     * analyser names or read from composer.json, judged as lint judges it:
     * read again from the composer.json of $projectDir when the analyser
     * read it from there, refused when it named it.
     *
     * @param string                     $name       what named the version, as "phpVersion"
     * @param string|null                $projectDir where the analyser read composer.json, null when it did not
     * @param array<string, string>      $env        the environment, for COMPOSER
     * @param array<string, string|null> $locale     source name => LC_CTYPE locale
     *
     * @throws InvalidRegexOptionException when a locale is one the machine cannot set
     * @throws UnsupportedTargetException  when the PHP to judge for ships PCRE1
     */
    public static function belowPcre2(int $phpVersionId, string $name, ?string $projectDir, array $env, array $locale = []): self
    {
        if (null !== $projectDir) {
            $target = self::fromSources([], [], $projectDir, $env, $locale);
            // The PHP came from composer.json unless it is the running one;
            // a lib-pcre read beside it names no PHP.
            if (self::RUNNING_PHP !== $target->source) {
                return $target;
            }
        }

        throw self::onPcre1($phpVersionId, $name.' names');
    }

    /**
     * The target of a range of PHP versions a static analyser names, judged
     * as lint judges a require.php range: from its lowest PHP on PCRE2, with
     * a note when the range starts below it, at every gate point up to max,
     * refused when it allows no PHP on PCRE2.
     *
     * @param int                        $min    the lowest version, a PHP_VERSION_ID
     * @param int                        $max    the highest version, a PHP_VERSION_ID, inclusive
     * @param string                     $name   what named the range, as "phpVersion"
     * @param array<string, string|null> $locale source name => LC_CTYPE locale
     *
     * @throws InvalidRegexOptionException when a bound names no version, or a locale the machine cannot set
     * @throws UnsupportedTargetException  when the range allows no PHP on PCRE2
     */
    public static function fromRange(int $min, int $max, string $name, array $locale = []): self
    {
        return self::fromSources([$name => ['min' => $min, 'max' => $max]], [], null, [], $locale);
    }

    public function target(): PcreTarget
    {
        return $this->target;
    }

    /**
     * The targets the patterns are validated at, the floor first: then,
     * when a range gives the PHP, each PHP version above the floor a
     * rule changes at that the constraint allows, and the lowest version of
     * each OR branch above the floor, unless a version already judged
     * stands for its stretch between two of them, in ascending order.
     *
     * @return list<PcreTarget>
     */
    public function range(): array
    {
        return $this->range;
    }

    /**
     * A parser for each target of the range after the floor, with the
     * options of the floor's parser: they share its cache, so the targets
     * that read a pattern the same way parse it once.
     *
     * @param RegexParser $floor the parser of the floor
     *
     * @return list<RegexParser>
     */
    public function rangeParsers(RegexParser $floor): array
    {
        $parsers = [];
        foreach (\array_slice($this->range, 1) as $target) {
            $parsers[] = $floor->withTarget($target);
        }

        return $parsers;
    }

    /**
     * The versions a pattern is judged at, and those the project installs
     * on, for a guard or a "@regex-target" marker to narrow: each version
     * judged gets a parser with the options of the floor's, sharing its
     * cache, as rangeParsers() builds them.
     *
     * @param RegexParser $floor the parser of the floor
     */
    public function judgedRange(RegexParser $floor): JudgedRange
    {
        $admitted = $this->admitted ?? [[$this->target->phpVersionId, ComposerConstraint::nextAt($this->target->phpVersionId, 2)]];

        return new JudgedRange($this->range, $admitted, $this->pinnedPcre, $floor);
    }

    /**
     * A target as the JSON report names it: the PHP as major.minor, or
     * major.minor.patch when the patch is not 0, and the PCRE2 release.
     *
     * @return TargetDescription
     */
    public static function describe(PcreTarget $target): array
    {
        return ['php' => self::phpLabel($target->phpVersionId), 'pcre' => $target->pcreVersion];
    }

    /**
     * A PHP_VERSION_ID as major.minor, or major.minor.patch when the patch
     * is not 0.
     */
    public static function phpLabel(int $phpVersionId): string
    {
        $label = \sprintf('%d.%d', intdiv($phpVersionId, 10000), intdiv($phpVersionId, 100) % 100);

        return 0 === $phpVersionId % 100 ? $label : $label.'.'.($phpVersionId % 100);
    }

    /**
     * Where the PHP came from: "--php-version", "regex.json",
     * "composer.json require.php", "running PHP".
     */
    public function source(): string
    {
        return $this->source;
    }

    /**
     * Where the PCRE2 release came from, in the words of source():
     * "--pcre-version", "regex.json", "composer.json
     * config.platform.lib-pcre". Null when nothing named it: the PHP's
     * own then, the running one for the running PHP's minor version.
     */
    public function pcreSource(): ?string
    {
        return $this->pcreSource;
    }

    /**
     * Where the locale came from, in the words of source(): "--locale",
     * "regex.json". Null when nothing named it: the runtime's then.
     */
    public function localeSource(): ?string
    {
        return $this->localeSource;
    }

    /**
     * Where the target came from, for people: the PHP's source, then the
     * PCRE2's and the locale's, each source named once.
     */
    public function origins(): string
    {
        return implode('; ', array_unique(array_filter([$this->source, $this->pcreSource, $this->localeSource], static fn (?string $source): bool => null !== $source)));
    }

    /**
     * Whether nothing named the target: the running PHP, with the PCRE2
     * it links and the runtime's locale.
     */
    public function isRuntime(): bool
    {
        return self::RUNNING_PHP === $this->source && null === $this->pcreSource && null === $this->localeSource;
    }

    /**
     * What could not be read, or was changed, on the way.
     *
     * @return list<string>
     */
    public function notices(): array
    {
        return $this->notices;
    }

    /**
     * The PHP version as major.minor, or major.minor.patch when the patch is
     * not 0: the same label the range gives it.
     */
    public function php(): string
    {
        return self::phpLabel($this->target->phpVersionId);
    }

    /**
     * The options that make Regex::create() judge for this target.
     *
     * @return array{php_version: int, pcre_version: string, locale: string}
     */
    public function regexOptions(): array
    {
        return ['php_version' => $this->target->phpVersionId, 'pcre_version' => $this->target->pcreVersion, 'locale' => $this->target->locale];
    }

    /**
     * The target as a line of the report names it: "PHP 8.4, PCRE2 10.44",
     * with the locale when it is not "C".
     */
    public function label(): string
    {
        return \sprintf('PHP %s, PCRE2 %s%s', $this->php(), $this->target->pcreVersion, 'C' === $this->target->locale ? '' : ', locale '.$this->target->locale);
    }

    /**
     * @return array{php: string, pcre: string, locale: string, php_source: string, pcre_source: string|null, locale_source: string|null, range: list<TargetDescription>}
     */
    public function toArray(): array
    {
        return [
            'php' => $this->php(),
            'pcre' => $this->target->pcreVersion,
            'locale' => $this->target->locale,
            'php_source' => $this->source,
            'pcre_source' => $this->pcreSource,
            'locale_source' => $this->localeSource,
            'range' => array_map(self::describe(...), $this->range),
        ];
    }

    /**
     * The PHP version, once it is one on PCRE2.
     *
     * @param string $from what named it, and how: "--php-version names", "composer.json require.php allows"
     *
     * @throws UnsupportedTargetException when it ships PCRE1
     */
    public static function onPcre2(int $phpVersionId, string $from): int
    {
        // PCRE1 is another engine, not an older PCRE2: judging it as the
        // oldest PCRE2 would be a verdict about an engine it does not run.
        // The oldest PHP the library judges is the first on PCRE2, 7.3.
        if ($phpVersionId < PcreTarget::phpVersionBoundaries()[0]) {
            throw self::onPcre1($phpVersionId, $from);
        }

        return $phpVersionId;
    }

    /**
     * The refusal of a PHP version that ships PCRE1.
     *
     * @param string $from what named it, and how: "--php-version names", "composer.json require.php allows"
     */
    public static function onPcre1(int $phpVersionId, string $from): UnsupportedTargetException
    {
        return new UnsupportedTargetException(\sprintf(
            '%s PHP %d.%d: PHP 7.2 and earlier ship PCRE1, which this library does not judge. Name a PHP version of 7.3 or later to judge for.',
            $from,
            intdiv($phpVersionId, 10000),
            intdiv($phpVersionId, 100) % 100,
        ));
    }

    /**
     * The PCRE2 release the composer.json of $projectDir, or the file the
     * COMPOSER variable names, pins in config.platform.lib-pcre: Composer
     * spells a platform version with up to four numbers, "10.42.0", and a
     * PCRE2 release has two. Null when the file cannot be read or pins none.
     *
     * @param array<string, string> $env the environment, for COMPOSER
     *
     * @throws InvalidRegexOptionException when the release pinned names no PCRE2 release
     */
    public static function composerPcre(string $projectDir, array $env): ?string
    {
        [$release, , $unreadable] = self::libPcre($projectDir, $env);
        if (null !== $unreadable) {
            throw new InvalidRegexOptionException($unreadable.': fix it, or remove it to judge with the PCRE2 the analysed PHP bundles.');
        }

        return $release;
    }

    /**
     * The PCRE2 release config.platform.lib-pcre pins, as composerPcre()
     * reads it, and where it was read; or, when it names no release, what
     * says so.
     *
     * @param array<string, string> $env
     *
     * @return array{string|null, string|null, string|null} the release, its source, and why it cannot be read
     */
    private static function libPcre(string $projectDir, array $env): array
    {
        $pinned = ComposerPlatform::pcre($projectDir, $env);
        if (null === $pinned) {
            return [null, null, null];
        }

        [$written, $name] = $pinned;
        $parts = explode('.', trim($written, " \t\n\r\0\x0B"));
        $release = \count($parts) > 2 && \count($parts) <= 4 && Ascii::isDigit(implode('', \array_slice($parts, 2))) && !\in_array('', $parts, true)
            ? $parts[0].'.'.$parts[1]
            : $written;

        try {
            return [(new PcreTarget(\PHP_VERSION_ID, $release))->pcreVersion, $name.' config.platform.lib-pcre', null];
        } catch (InvalidRegexOptionException) {
            return [null, null, \sprintf('%s config.platform.lib-pcre "%s" is not a PCRE2 release like "10.44"', $name, $written)];
        }
    }

    /**
     * The lowest PHP on PCRE2 a named range allows, as a require.php range
     * is judged from: a range that starts below 7.3 is judged from the
     * lowest version it allows from there, and a notice says so.
     *
     * @param non-empty-list<array{int, int|null}> $intervals
     * @param string                               $name      what named the range, as "regex.json"
     * @param list<string>                         $notices
     *
     * @throws UnsupportedTargetException when the range allows no PHP on PCRE2
     */
    private static function rangeFloor(array $intervals, string $name, array &$notices): int
    {
        $firstOnPcre2 = PcreTarget::phpVersionBoundaries()[0];
        $floor = min(array_column($intervals, 0));
        if ($floor >= $firstOnPcre2) {
            return $floor;
        }

        $lowest = ComposerConstraint::lowestFrom($intervals, $firstOnPcre2) ?? throw self::onPcre1($floor, $name.' allows');
        $notices[] = \sprintf(
            '%s allows PHP %d.%d, and PHP 7.2 and earlier ship PCRE1, which this library does not judge: judging from PHP %s, the lowest version it allows on PCRE2.',
            $name,
            intdiv($floor, 10000),
            intdiv($floor, 100) % 100,
            self::phpLabel($lowest),
        );

        return $lowest;
    }

    /**
     * The intervals a range allows, from the floor up: the versions on
     * PCRE1 and those below a pinned platform are not installed on.
     *
     * @param list<array{int, int|null}> $intervals
     *
     * @return list<array{int, int|null}>
     */
    private static function admittedFrom(int $floor, array $intervals): array
    {
        $admitted = [];
        foreach ($intervals as [$from, $below]) {
            $from = max($from, $floor);
            if (null === $below || $from < $below) {
                $admitted[] = [$from, $below];
            }
        }

        return $admitted;
    }

    /**
     * The floor, then, in ascending order, each gate point above it the
     * constraint allows and the lowest version of an OR branch above it
     * that starts a stretch between two gate points no version judged
     * with the same PCRE2 stands for: "~8.3.0 || >=8.5.3" allows 8.5.3 to
     * 8.5.9, which no gate point stands for; a thousand releases of 8.1
     * after an 8.1 floor add none. The running PHP's minor is judged with
     * the running PCRE2, so a branch of that minor inside a stretch judged
     * with another release adds its lowest version.
     *
     * @param list<array{int, int|null}> $intervals  the versions the range allows; none for a single version
     * @param string|null                $pinnedPcre the PCRE2 release named for every point
     *
     * @return list<PcreTarget>
     */
    private static function rangeFor(PcreTarget $floor, array $intervals, ?string $pinnedPcre): array
    {
        $gates = PcreTarget::phpVersionBoundaries();
        $range = [$floor];
        $judged = [self::stretchOf($floor->phpVersionId, $gates).'/'.$floor->pcreVersion => true];
        $points = array_unique([...$gates, ...array_column($intervals, 0)]);
        sort($points);
        foreach ($points as $point) {
            if ($point <= $floor->phpVersionId) {
                continue;
            }
            // A branch that allows nothing, ">=8.4 <8.2", holds no point.
            foreach ($intervals as [$lowest, $below]) {
                if ($point >= $lowest && (null === $below || $point < $below)) {
                    // A gate point starts its stretch: only the floor, or
                    // the gate itself, comes before it there.
                    $target = ParserOptions::resolveTarget($point, $pinnedPcre, $floor->locale, true);
                    $stretch = self::stretchOf($point, $gates).'/'.$target->pcreVersion;
                    if (!isset($judged[$stretch])) {
                        $range[] = $target;
                        $judged[$stretch] = true;
                    }

                    continue 2;
                }
            }
        }

        return $range;
    }

    /**
     * The stretch between two gate points a version lies in: the number of
     * gate points at or below it.
     *
     * @param list<int> $gates in ascending order
     */
    private static function stretchOf(int $phpVersionId, array $gates): int
    {
        $stretch = 0;
        foreach ($gates as $gate) {
            if ($gate > $phpVersionId) {
                break;
            }
            $stretch++;
        }

        return $stretch;
    }
}
