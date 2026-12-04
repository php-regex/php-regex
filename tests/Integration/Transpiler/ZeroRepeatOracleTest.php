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

namespace PHPRegex\Tests\Integration\Transpiler;

use PHPRegex\Tests\Integration\Transpiler\Oracle\TargetEngine;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\TranspileOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Why a group repeated no time PCRE2 reads to choose where a match starts
 * is refused, checked in the engines: PCRE2 finds nothing in the subject,
 * and the target, given the pattern as it would be written for it, skips
 * the group and finds a match.
 *
 * The engines are those of the transpiler oracle, Node 20 or later and
 * Python 3.11 or later, and the test runs with it:
 *
 *     tools/phpunit/vendor/bin/phpunit --group transpiler-oracle
 */
#[Group('transpiler-oracle')]
final class ZeroRepeatOracleTest extends TestCase
{
    /**
     * Each pattern with a subject PCRE2 finds nothing in, and the pattern
     * each target would read, as written for it with the group kept.
     */
    private const PATTERNS = [
        '/(?:x|.*){0}a/' => ['subject' => 'ba', 'javascript' => '(?:x|[^\n]*){0}a', 'html_pattern' => '[\s\S]*(?:(?:x|[^\n]*){0}a)[\s\S]*', 'python' => '(?:x|.*){0}a'],
        '/(?:x|(?=a)){0}\w/' => ['subject' => "\tb", 'javascript' => '(?:x|(?=a)){0}\w', 'html_pattern' => '[\s\S]*(?:(?:x|(?=a)){0}\w)[\s\S]*', 'python' => '(?:x|(?=a)){0}\w'],
        '/(?:y){0}(?:x|^){0}a/' => ['subject' => 'ba', 'javascript' => '(?:y){0}(?:x|^){0}a', 'html_pattern' => '[\s\S]*(?:(?:y){0}(?:x|^){0}a)[\s\S]*', 'python' => '(?:y){0}(?:x|^){0}a'],
    ];

    #[Test]
    #[DataProvider('provideTargets')]
    public function test_the_target_finds_a_match_where_pcre_reads_the_zero_repeat(string $target): void
    {
        $engine = 'python' === $target ? TargetEngine::python() : TargetEngine::node();
        $this->assertTrue($engine->isAvailable(), \sprintf('The %s oracle needs %s: TRANSPILER_ORACLE_NODE and TRANSPILER_ORACLE_PYTHON name other binaries.', $target, 'python' === $target ? 'Python 3.11 or later' : 'Node 20 or later'));

        $regex = Regex::create();
        $whole = 'html_pattern' === $target;
        $cases = [];
        foreach (self::PATTERNS as $pattern => $row) {
            // Oracle: PCRE2 finds nothing, with the JIT and without.
            $this->assertSame([0, 0], [preg_match($pattern, $row['subject']), preg_match(PcreInterpreter::pattern($pattern), $row['subject'])], $pattern.' in PCRE');

            try {
                $regex->transpile($pattern, $target, new TranspileOptions(pythonVersion: '3.11'));
                $this->fail('Transpiled '.$pattern.' to '.$target.'.');
            } catch (TranspileException $e) {
                $this->assertStringStartsWith('A group repeated no time that holds', $e->getMessage());
            }

            $cases[] = ['pattern' => $row[$target], 'flags' => $whole ? 'v' : ('python' === $target ? 'a' : ''), 'whole' => $whole, 'subjects' => [[$row['subject'], 0]]];
        }

        $patterns = array_keys(self::PATTERNS);
        foreach ($engine->run($cases) as $index => $outcome) {
            $this->assertNull($outcome['error'], $patterns[$index].' for '.$target);
            $this->assertFalse($outcome['timedOut'] ?? false, $patterns[$index].' for '.$target);

            // The target skips the group, and finds a match.
            $this->assertNotNull($outcome['results'][0], $patterns[$index].' for '.$target);
        }
    }

    /**
     * @return iterable<string, array{target: string}>
     */
    public static function provideTargets(): iterable
    {
        yield 'javascript' => ['target' => 'javascript'];
        yield 'html_pattern' => ['target' => 'html_pattern'];
        yield 'python' => ['target' => 'python'];
    }
}
