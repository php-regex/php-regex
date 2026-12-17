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

namespace PHPRegex\Tests\Functional\Cli;

use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * regex transpile takes the release of the regex crate the pattern runs on:
 * the start of a word is carried from regex 1.10, refused before, and what
 * the older releases read otherwise is written around.
 */
final class TranspileRustRegexVersionTest extends TestCase
{
    use RunsRegexCli;

    #[Test]
    public function test_the_rust_regex_version_decides_what_is_carried(): void
    {
        // Oracle: "[[:<:]]" is the start of a word.
        $this->assertSame([1, 0], [preg_match('/[[:<:]]a/', 'b a'), preg_match('/[[:<:]]a/', 'ba')]);

        [$refused, $before] = $this->runRegex(['transpile', '/[[:<:]]a/', '--dialect=rust']);
        $this->assertSame(1, $refused, $before);
        $this->assertStringContainsString('has no spelling before', $before);

        [$carried, $after] = $this->runRegex(['transpile', '/[[:<:]]a/', '--dialect=rust', '--rust-regex-version=1.10']);
        $this->assertSame(0, $carried, $after);
        $this->assertStringContainsString('(?-u:\b{start})a', $after);
    }

    #[Test]
    public function test_the_rust_regex_version_decides_what_is_written_around(): void
    {
        // Oracle: the first alternative gives its last "b" back.
        $this->assertSame(1, preg_match('/ab*b|ab*c/', 'abbc', $match));
        $this->assertSame('abb', $match[0]);

        [, $oldest] = $this->runRegex(['transpile', '/ab*b|ab*c/', '--dialect=rust', '--json']);
        $document = JsonContract::decodeDocument($oldest);
        $this->assertSame('a(?:b+)?b|ab*c', $document['pattern']);
        $this->assertIsArray($document['notes']);
        $this->assertCount(2, $document['notes']);

        [$code, $newest] = $this->runRegex(['transpile', '/ab*b|ab*c/', '--dialect=rust', '--rust-regex-version=1.13.2', '--json']);
        $this->assertSame(0, $code, $newest);
        $document = JsonContract::decodeDocument($newest);
        $this->assertSame('ab*b|ab*c', $document['pattern']);
        $this->assertSame([], $document['notes']);
    }

    #[Test]
    public function test_a_rust_regex_version_that_names_no_release_is_a_usage_error(): void
    {
        [$code, , $errors] = $this->runRegex(['transpile', '/a/', '--dialect=rust', '--rust-regex-version=1.8']);

        $this->assertSame(2, $code);
        $this->assertStringContainsString("Invalid value for --rust-regex-version: '1.8'. Use a release of the regex crate from 1.9 on, as 1.10 or 1.13.2.", $errors);

        // A number with a leading zero names no release: "1.09" is not 1.9.
        [$code, , $errors] = $this->runRegex(['transpile', '/a/', '--dialect=rust', '--rust-regex-version=1.09']);

        $this->assertSame(2, $code);
        $this->assertStringContainsString("Invalid value for --rust-regex-version: '1.09'. Use a release of the regex crate from 1.9 on, as 1.10 or 1.13.2.", $errors);
    }

    #[Test]
    public function test_the_rust_regex_version_is_read_for_any_dialect_and_changes_rust_alone(): void
    {
        [$code, $python] = $this->runRegex(['transpile', '/ab*b|ab*c/', '--dialect=python', '--rust-regex-version=1.9', '--json']);
        $this->assertSame(0, $code, $python);
        $this->assertSame('ab*b|ab*c', JsonContract::decodeDocument($python)['pattern']);

        [$code, , $errors] = $this->runRegex(['transpile', '/a/', '--dialect=python', '--rust-regex-version=one']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString("Invalid value for --rust-regex-version: 'one'. Use a release of the regex crate", $errors);
    }

    #[Test]
    public function test_a_usage_error_beside_the_option_is_reported_as_without_it(): void
    {
        [$code, , $errors] = $this->runRegex(['transpile', '/a/', '--rust-regex-version=1.10', '--no-such-option']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('Unknown option: --no-such-option', $errors);

        [$code, , $errors] = $this->runRegex(['transpile', '/a/', '--rust-regex-version=1.10', '--format=xml']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString("Invalid value for --format: 'xml'. Use console or json.", $errors);

        [$code, , $errors] = $this->runRegex(['transpile', '/a/', '--rust-regex-version']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('Missing value for --rust-regex-version.', $errors);
    }

    #[Test]
    public function test_the_help_lists_the_option(): void
    {
        [$code, $help] = $this->runRegex(['transpile', '--help']);

        $this->assertSame(0, $code, $help);
        $this->assertStringContainsString('--rust-regex-version', $help);
    }
}
