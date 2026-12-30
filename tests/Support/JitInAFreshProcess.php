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

namespace PHPRegex\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * What preg_match() writes with the JIT, asked of a PHP of its own. The
 * suite keeps compiled patterns, in random order, some compiled while
 * pcre.jit is off: a pattern compiled once is not compiled again when
 * pcre.jit changes, so a claim about the JIT made in the suite's own
 * process may read the interpreter. A locale given is set for LC_CTYPE
 * first, so that the engine compiles under its tables. The child reads no
 * php.ini and loads no extension beside those PHP is built with, PCRE among
 * them: it starts several times as fast, and the suite starts thousands.
 */
final class JitInAFreshProcess
{
    private const CODE = 'if ("" !== $argv[4] && false === setlocale(LC_CTYPE, $argv[4])) { exit; } $m = []; $r = preg_match(base64_decode($argv[1]), base64_decode($argv[2]), $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, (int) $argv[3]); echo json_encode(["result" => $r, "matches" => $m, "jit" => PCRE_JIT_SUPPORT], JSON_INVALID_UTF8_SUBSTITUTE);';

    /**
     * Without a php.ini PHP writes its warnings on the standard output, where
     * the answer is read: they go to the other one.
     */
    private const PHP = [\PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-d', 'pcre.jit=1'];

    private function __construct() {}

    /**
     * 1, 0, or false when the pattern does not compile.
     *
     * @param string $locale the LC_CTYPE locale the child compiles under; none when empty
     */
    public static function matched(string $pattern, string $subject, int $offset = 0, string $locale = ''): int|false
    {
        return self::run($pattern, $subject, $offset, $locale)['result'];
    }

    /**
     * The matches, offsets with them and unset groups as null, or false
     * when the pattern does not compile.
     *
     * @return array<array-key, mixed>|false
     */
    public static function matches(string $pattern, string $subject, int $offset = 0): array|false
    {
        $run = self::run($pattern, $subject, $offset);

        return false === $run['result'] ? false : $run['matches'];
    }

    /**
     * What preg_match() returned, asked for the matches: 1, 0, or false,
     * as where the pattern does not compile, or where PCRE2 10.48 and 10.49
     * give offsets PHP cannot read ("Get subpatterns list failed"), which
     * leave no matches.
     */
    public static function returned(string $pattern, string $subject): int|false
    {
        $process = proc_open([...self::PHP, '-r', self::CODE, '--', base64_encode($pattern), base64_encode($subject), '0', ''], ProcessPipes::descriptors(), $pipes);
        Assert::assertIsResource($process);
        [$output, $error] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $answer = json_decode($output, true);
        Assert::assertIsArray($answer, 'No answer from the child: '.$output.$error);
        Assert::assertTrue($answer['jit'] ?? false, 'The engine has no JIT.');
        Assert::assertTrue(\is_int($answer['result'] ?? null) || false === ($answer['result'] ?? null), 'No result from the child: '.$output.$error);

        return $answer['result'];
    }

    /**
     * Whether the child answers at all: PCRE2 10.47 to 10.49 bring it
     * down on a few patterns, before it writes anything.
     */
    public static function answers(string $pattern, string $subject): bool
    {
        $process = proc_open([...self::PHP, '-r', self::CODE, '--', base64_encode($pattern), base64_encode($subject), '0', ''], ProcessPipes::descriptors(), $pipes);
        Assert::assertIsResource($process);
        [$output] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $answer = json_decode($output, true);

        return \is_array($answer) && \array_key_exists('result', $answer);
    }

    /**
     * The warning PHP raises as it compiles the pattern with the JIT and
     * runs it, "preg_match(): " left out; null when it raises none. PHP
     * turns its JIT off for the patterns compiled after some of them,
     * which a child keeps to itself.
     */
    public static function warning(string $pattern, string $subject): ?string
    {
        $code = '$w = null; set_error_handler(static function (int $level, string $message) use (&$w): bool { $w = $message; return true; }); $r = preg_match(base64_decode($argv[1]), base64_decode($argv[2])); echo json_encode(["result" => $r, "warning" => $w, "jit" => PCRE_JIT_SUPPORT]);';
        $process = proc_open([...self::PHP, '-r', $code, '--', base64_encode($pattern), base64_encode($subject)], ProcessPipes::descriptors(), $pipes);
        Assert::assertIsResource($process);
        [$output, $error] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $answer = json_decode($output, true);
        Assert::assertIsArray($answer, 'No answer from the child: '.$output.$error);
        Assert::assertTrue($answer['jit'] ?? false, 'The engine has no JIT.');
        $warning = $answer['warning'] ?? null;
        Assert::assertTrue(null === $warning || \is_string($warning), 'No warning read from the child: '.$output.$error);

        return null === $warning ? null : (string) preg_replace('/^preg_match\(\): /', '', $warning);
    }

    /**
     * @return array{result: int|false, matches: array<array-key, mixed>}
     */
    private static function run(string $pattern, string $subject, int $offset, string $locale = ''): array
    {
        $process = proc_open([...self::PHP, '-r', self::CODE, '--', base64_encode($pattern), base64_encode($subject), (string) $offset, $locale], ProcessPipes::descriptors(), $pipes);
        Assert::assertIsResource($process);
        [$output, $error] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $answer = json_decode($output, true);
        Assert::assertIsArray($answer, 'No answer from the child: '.$output.$error);
        Assert::assertTrue($answer['jit'] ?? false, 'The engine has no JIT.');
        Assert::assertTrue(\is_int($answer['result'] ?? null) || false === ($answer['result'] ?? null), 'No result from the child: '.$output.$error);
        Assert::assertIsArray($answer['matches'] ?? null);

        return ['result' => $answer['result'], 'matches' => $answer['matches']];
    }
}
