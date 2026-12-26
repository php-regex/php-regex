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

namespace PHPRegex\Tests\Documentation;

use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PlaygroundDriver;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The attack string the ReDoS tab puts in the subject field costs what the
 * verdict says: it repeats the pump from the least repetitions the witness
 * gives, or is withheld where a subject cannot hold them.
 */
#[Group('documentation')]
final class PlaygroundAttackLengthTest extends TestCase
{
    #[Test]
    #[DataProviderExternal(PlaygroundDriver::class, 'drivers')]
    public function test_the_attack_holds_the_least_repetitions_of_the_witness(string $driver, string $root): void
    {
        $pattern = '/^b+.+\w*c/s';
        $attack = self::attack($driver, $root, $pattern);

        $this->assertNotNull($attack);
        $counted = PcreAttemptSteps::counted($pattern);
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, str_repeat('b', 30), 1_000), 'Oracle: thirty repetitions cost nothing.');
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $attack, 1_000), 'Oracle: the attack costs.');
        $this->assertSame(str_repeat('b', 5_000), $attack);
    }

    #[Test]
    #[DataProviderExternal(PlaygroundDriver::class, 'drivers')]
    public function test_an_attack_longer_than_a_subject_is_withheld(string $driver, string $root): void
    {
        $pattern = '/<[\w-]+[^>]*>/';
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit(PcreAttemptSteps::counted($pattern), '<'.str_repeat('-', 9_999), 1_000), 'Oracle: the longest subject costs nothing.');

        $this->assertNull(self::attack($driver, $root, $pattern));
    }

    /**
     * PCRE2 looks for the ";" on texts of less than 5,000,000 bytes, and the
     * recursion limit stops the loop on longer ones.
     */
    #[Test]
    #[DataProviderExternal(PlaygroundDriver::class, 'drivers')]
    public function test_an_attack_no_length_is_known_for_is_withheld(string $driver, string $root): void
    {
        $pattern = '/(?:.|\s)*?;/s';
        $counted = PcreAttemptSteps::counted($pattern);
        foreach ([30, 10_000] as $repetitions) {
            $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, str_repeat(' ', $repetitions), 1_000), 'Oracle: '.$repetitions.' repetitions cost nothing.');
        }

        $this->assertNull(self::attack($driver, $root, $pattern));
    }

    private static function attack(string $driver, string $root, string $pattern): ?string
    {
        $answer = PlaygroundDriver::tool($driver, $root, 'redos', $pattern);
        self::assertNull($answer['error']);
        self::assertIsArray($answer['redos']);
        $attack = $answer['redos']['attack'];
        if (null === $attack) {
            return null;
        }

        self::assertIsString($attack);

        return $attack;
    }
}
