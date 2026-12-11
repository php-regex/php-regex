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

namespace PHPRegex\Tests\Unit\Parser;

use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Validation\Validator;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A property PCRE2 refuses is quoted as the pattern writes it, whatever the
 * release judged reads in it: "\P{_^Lu}" stays "\P{_^Lu}", not the
 * "\p{^_^Lu}" the tree folds its letter and its "^" into, and "\P{ ^Lu}"
 * stays itself, not the "\p{Lu}" every release knows. The engine quotes no
 * name, "unknown property after \P or \p" ("unknown property name after \P
 * or \p" up to 10.39): the message is where the escape is read back.
 *
 * Each row names the first release that compiles the pattern, or none.
 * Every verdict is PHP's on the official images (PCRE2 10.39, 10.40, 10.42
 * and 10.44) and on PCRE2 10.49.
 */
final class PropertyQuotedAsWrittenTest extends TestCase
{
    use PhpUnitForwardCompat;

    /**
     * The release each target is judged with, and the PHP that bundles it
     * or the first that may link it.
     */
    private const TARGETS = ['10.39' => 80100, '10.40' => 80200, '10.44' => 80400, '10.45' => 80400, '10.49' => 80400];

    #[Test]
    #[DataProvider('provideProperties')]
    public function test_a_refused_property_is_quoted_as_written(string $pattern, ?string $since, string $written): void
    {
        // The engine first: the running PCRE2 compiles the pattern from the
        // release the row names, and names no property when it refuses it.
        $warning = EngineProbe::warning($pattern);
        $this->assertSame(null !== $since && PcreTarget::runtime()->pcreAtLeast($since), null === $warning, $pattern.': '.($warning ?? 'compiles'));
        if (null !== $warning) {
            $this->assertMatchesRegularExpression('/: unknown property (?:name )?after \\\\P or \\\\p at offset \d+$/', $warning, $pattern);
        }

        foreach (self::TARGETS as $release => $phpVersion) {
            $result = RegexParser::create(['cache' => null, 'php_version' => $phpVersion, 'pcre_version' => $release, 'runtime_pcre_validation' => false])->validate($pattern);
            $label = \sprintf('%s for PCRE2 %s', $pattern, $release);

            if (null !== $since && version_compare($release, $since, '>=')) {
                $this->assertTrue($result->isValid, $label.' compiles: '.(string) $result->error);

                continue;
            }

            $this->assertFalse($result->isValid, $label.' is refused.');
            $this->assertSame(ErrorCode::UnicodePropertyInvalid, $result->errorCode, $label);
            $this->assertMatchesRegularExpression('/^'.preg_quote('Invalid or unsupported Unicode property: '.$written, '/').'[.:]/', (string) $result->error, $label);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, since: string|null, written: string}>
     */
    public static function provideProperties(): iterable
    {
        // A "^" after the characters PCRE2 skips: a letter of the name up to
        // 10.44, a negation from 10.45.
        yield 'a negated letter, then a caret after an underscore' => ['pattern' => '/\P{_^Lu}/', 'since' => '10.45', 'written' => '\P{_^Lu}'];
        yield 'a space, then a caret' => ['pattern' => '/\p{ ^Lu}/', 'since' => '10.45', 'written' => '\p{ ^Lu}'];
        yield 'a negated letter, then a space and a caret' => ['pattern' => '/\P{ ^Lu}/', 'since' => '10.45', 'written' => '\P{ ^Lu}'];
        yield 'a negated letter, then a space and a caret before a script of Unicode 15' => ['pattern' => '/\P{ ^Kawi}/u', 'since' => '10.45', 'written' => '\P{ ^Kawi}'];
        yield 'a space, then a caret before an unknown name' => ['pattern' => '/\p{ ^Foo}/', 'since' => null, 'written' => '\p{ ^Foo}'];
        yield 'a negated letter, then a caret after an underscore before an unknown name' => ['pattern' => '/\P{_^Foo}/', 'since' => null, 'written' => '\P{_^Foo}'];
        yield 'a second caret after a skipped one' => ['pattern' => '/\P{ ^^L}/u', 'since' => null, 'written' => '\P{ ^^L}'];
        yield 'a second caret after a space' => ['pattern' => '/\P{^ ^L}/u', 'since' => null, 'written' => '\P{^ ^L}'];

        // A caret, then a space: a loose name, from 10.40.
        yield 'a caret, then a space' => ['pattern' => '/\p{^ Lu}/', 'since' => '10.40', 'written' => '\p{^ Lu}'];

        // The negated letter, which the tree folds into a "^".
        yield 'a negated letter before an unknown name' => ['pattern' => '/\P{Foo}/', 'since' => null, 'written' => '\P{Foo}'];
        yield 'a negated letter and a caret before an unknown name' => ['pattern' => '/\P{^Foo}/', 'since' => null, 'written' => '\P{^Foo}'];
        yield 'a negated letter before a long name' => ['pattern' => '/\P{Letter}/', 'since' => null, 'written' => '\P{Letter}'];
        yield 'a negated letter before a script of Unicode 15' => ['pattern' => '/\P{Kawi}/u', 'since' => '10.43', 'written' => '\P{Kawi}'];
        yield 'a negated letter before a script of Unicode 17' => ['pattern' => '/\P{Sidetic}/u', 'since' => '10.48', 'written' => '\P{Sidetic}'];
        yield 'a negated unknown letter' => ['pattern' => '/\PX/', 'since' => null, 'written' => '\PX'];
        yield 'a negated letter in lower case' => ['pattern' => '/\Pl/', 'since' => '10.40', 'written' => '\Pl'];

        // Where the escape stands.
        yield 'in a class' => ['pattern' => '/[a\P{Foo}]/', 'since' => null, 'written' => '\P{Foo}'];
        yield 'in a lookbehind' => ['pattern' => '/(?<=\P{ ^Foo})a/', 'since' => null, 'written' => '\P{ ^Foo}'];
        yield 'in the payload of a lookahead verb' => ['pattern' => '/(*pla:a\P{_^Foo})/', 'since' => null, 'written' => '\P{_^Foo}'];
        yield 'before a group left open' => ['pattern' => '/\P{_^Foo}(/', 'since' => null, 'written' => '\P{_^Foo}'];

        // Written plainly: the message is the one it always was.
        yield 'an unknown name' => ['pattern' => '/\p{Foo}/', 'since' => null, 'written' => '\p{Foo}'];
        yield 'a long name' => ['pattern' => '/\p{Letter}/', 'since' => null, 'written' => '\p{Letter}'];
        yield 'a script of Unicode 15' => ['pattern' => '/\p{Kawi}/u', 'since' => '10.43', 'written' => '\p{Kawi}'];
    }

    /**
     * An operand of an extended class, which PCRE2 reads from 10.45, is
     * quoted the same way.
     */
    #[Test]
    #[DataProvider('providePropertiesInExtendedClasses')]
    public function test_a_refused_property_in_an_extended_class_is_quoted_as_written(string $pattern, string $written): void
    {
        // The engine first: every release refuses the pattern, from 10.45
        // for the property, before it for the class.
        $warning = EngineProbe::warning($pattern);
        $this->assertNotNull($warning, $pattern);
        if (PcreTarget::runtime()->pcreAtLeast('10.45')) {
            $this->assertMatchesRegularExpression('/: unknown property after \\\\P or \\\\p at offset \d+$/', $warning, $pattern);
        }

        foreach (['10.45', '10.49'] as $release) {
            $result = RegexParser::create(['cache' => null, 'php_version' => 80400, 'pcre_version' => $release, 'runtime_pcre_validation' => false])->validate($pattern);
            $label = \sprintf('%s for PCRE2 %s', $pattern, $release);

            $this->assertSame(ErrorCode::UnicodePropertyInvalid, $result->errorCode, $label.': '.(string) $result->error);
            $this->assertMatchesRegularExpression('/^'.preg_quote('Invalid or unsupported Unicode property: '.$written, '/').'[.:]/', (string) $result->error, $label);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, written: string}>
     */
    public static function providePropertiesInExtendedClasses(): iterable
    {
        yield 'alone' => ['pattern' => '/(?[\P{_^Foo}])/', 'written' => '\P{_^Foo}'];
        yield 'before a union' => ['pattern' => '/(?[\P{Foo} + [a]])/', 'written' => '\P{Foo}'];
        yield 'after a union' => ['pattern' => '/(?[[a] + \P{ ^Foo}])/', 'written' => '\P{ ^Foo}'];
    }

    /**
     * A node judged with no pattern text behind it is quoted by its name,
     * the only spelling known.
     */
    #[Test]
    public function test_a_property_with_no_text_behind_it_is_quoted_by_its_name(): void
    {
        $node = new UnicodePropNode('{^Foo}', true, 0, 8);

        // The engine first: no release knows the name.
        $this->assertFalse(EngineProbe::compiles('/\p'.$node->prop.'/'));

        $this->expectException(SemanticErrorException::class);
        $this->expectExceptionMessageIsOrContains('Invalid or unsupported Unicode property: \p{^Foo}.');
        (new Validator())->visitUnicodeProp($node);
    }
}
