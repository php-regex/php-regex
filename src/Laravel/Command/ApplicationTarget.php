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

use Illuminate\Contracts\Foundation\Application;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\Config\TargetSpec;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Toolkit\Console\CommandResult;
use PHPRegex\Toolkit\Console\ConsoleContext;
use PHPRegex\Toolkit\Console\ConsoleIo;
use PHPRegex\Toolkit\Console\TargetRange;

/**
 * The target config/php-regex.php names, which every regex:* command judges
 * its patterns for: php_version, pcre_version and locale, else the
 * project's composer.json, else the running PHP.
 *
 * @internal
 */
final class ApplicationTarget
{
    /**
     * The project's target, as regex:lint reads it.
     */
    public static function project(): ProjectTarget
    {
        return ProjectTarget::fromSources(
            ['config php-regex.php_version' => self::version('php_version')],
            ['config php-regex.pcre_version' => self::release('pcre_version')],
            base_path(),
            getenv(),
            ['config php-regex.locale' => self::locale()],
        );
    }

    /**
     * The target and the parsers of regex:explain, regex:compare and
     * regex:transpile, resolved when the run asks for them.
     *
     * @return \Closure(bool, ConsoleContext): (TargetRange|CommandResult)
     */
    public static function resolver(Application $app): \Closure
    {
        return ConsoleIo::target(static fn (): TargetRange => TargetRange::forProject(
            ['config php-regex.php_version' => self::version('php_version')],
            ['config php-regex.pcre_version' => self::release('pcre_version')],
            base_path(),
            getenv(),
            ['config php-regex.locale' => self::locale()],
            PHPRegexServiceProvider::regexOptions($app),
        ), 'Invalid config/php-regex.php: ');
    }

    /**
     * A version of config/php-regex.php, as written: an int or a string
     * naming one version, or a Composer constraint judged as the range it
     * allows. ProjectTarget reads it, and refuses what it cannot.
     */
    private static function version(string $key): string|int|null
    {
        $value = config('php-regex.'.$key);
        if (null === $value || \is_string($value) || \is_int($value)) {
            return $value;
        }

        // In lint's words, as for a text it cannot read.
        throw new InvalidRegexOptionException(\sprintf('%s, not a %s.', str_replace('"php_version"', '"'.$key.'"', rtrim(TargetSpec::RANGE_EXPECTED, '.')), get_debug_type($value)), $key);
    }

    private static function release(string $key): ?string
    {
        $value = config('php-regex.'.$key);
        if (null === $value || \is_string($value)) {
            return $value;
        }

        throw new InvalidRegexOptionException(\sprintf('"%s" must be a PCRE2 release string like "10.42", not a %s.', $key, get_debug_type($value)), $key);
    }

    private static function locale(): ?string
    {
        $value = config('php-regex.locale');
        if (null === $value || \is_string($value)) {
            return $value;
        }

        throw new InvalidRegexOptionException(\sprintf('"locale" must be a locale name like "tr_TR.UTF-8", not a %s.', get_debug_type($value)), 'locale');
    }
}
