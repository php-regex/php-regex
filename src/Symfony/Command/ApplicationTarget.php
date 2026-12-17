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

use PHPRegex\Toolkit\Console\CommandResult;
use PHPRegex\Toolkit\Console\ConsoleContext;
use PHPRegex\Toolkit\Console\ConsoleIo;
use PHPRegex\Toolkit\Console\TargetRange;
use PHPRegex\Toolkit\Regex;

/**
 * The target the bundle's configuration names, which regex:explain,
 * regex:compare and regex:transpile judge their patterns for, as
 * regex:lint does: php_regex.php_version, pcre_version and locale, else the
 * project's composer.json, else the running PHP.
 *
 * @internal
 *
 * @phpstan-import-type RegexOptionsArray from Regex
 */
final class ApplicationTarget
{
    /**
     * @param RegexOptionsArray $regexOptions the bundle's options for the parser (the limits, the cache), but the target
     * @param string|int|null   $phpVersion   the bundle's php_version
     * @param string|null       $projectDir   where composer.json is read; never the working directory
     */
    public function __construct(
        private readonly array $regexOptions = [],
        private readonly string|int|null $phpVersion = null,
        private readonly ?string $pcreVersion = null,
        private readonly ?string $locale = null,
        private readonly ?string $projectDir = null,
    ) {}

    /**
     * @return \Closure(bool, ConsoleContext): (TargetRange|CommandResult)
     */
    public function resolver(): \Closure
    {
        return ConsoleIo::target(fn (): TargetRange => TargetRange::forProject(
            ['php_regex.php_version' => $this->phpVersion],
            ['php_regex.pcre_version' => $this->pcreVersion],
            $this->projectDir,
            getenv(),
            ['php_regex.locale' => $this->locale],
            $this->regexOptions,
        ), 'Invalid option: ');
    }
}
