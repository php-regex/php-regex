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

namespace PHPRegex\Linter;

use PHPRegex\Parser\Engine\IniFlag;
use PHPRegex\Parser\Text\Ascii;

/**
 * The engine a run used: the running PHP, the PCRE2 release it links and
 * the settings it runs the patterns under. The lint report and the
 * documents of the regex command name it "runtime", keyed as a target is.
 *
 * @internal
 */
final class PcreRuntimeInfo implements \JsonSerializable
{
    /**
     * @param string $phpVersion  the running PHP, as PHP_VERSION spells it
     * @param string $pcreVersion the PCRE2 release it links, without its date
     */
    public function __construct(
        public readonly string $phpVersion,
        public readonly string $pcreVersion,
        public readonly ?string $jitSetting,
        public readonly ?int $backtrackLimit,
        public readonly ?int $recursionLimit,
    ) {}

    public static function fromIni(): self
    {
        return new self(
            \PHP_VERSION,
            explode(' ', \PCRE_VERSION)[0],
            self::iniValue('pcre.jit'),
            self::iniInt('pcre.backtrack_limit'),
            self::iniInt('pcre.recursion_limit'),
        );
    }

    /**
     * @return array{
     *     php: string,
     *     pcre: string,
     *     jit: bool|null,
     *     backtrack_limit: int|null,
     *     recursion_limit: int|null,
     * }
     */
    public function jsonSerialize(): array
    {
        return [
            'php' => $this->phpVersion,
            'pcre' => $this->pcreVersion,
            'jit' => null === $this->jitSetting ? null : IniFlag::isOn($this->jitSetting),
            'backtrack_limit' => $this->backtrackLimit,
            'recursion_limit' => $this->recursionLimit,
        ];
    }

    /**
     * The setting, or null when it is unknown or ini_get() is disabled.
     */
    private static function iniValue(string $key): ?string
    {
        if (!\function_exists('ini_get')) {
            // Reached only where ini_get() is disabled; the tests run that case in a child PHP process.
            return null;
        }

        $value = ini_get($key);
        if (false === $value) {
            // Reached only for a setting PHP does not know: the pcre ones are always registered.
            return null;
        }

        return (string) $value;
    }

    private static function iniInt(string $key): ?int
    {
        $value = self::iniValue($key);
        if (null === $value) {
            // Reached only where ini_get() is disabled; the tests run that case in a child PHP process.
            return null;
        }

        $value = trim((string) $value, " \t\n\r\0\x0B");
        if ('' === $value || !Ascii::isDigit($value)) {
            return null;
        }

        return (int) $value;
    }
}
