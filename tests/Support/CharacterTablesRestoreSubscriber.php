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

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;

/**
 * After a test's tearDown(), the character tables set back as it found
 * them.
 */
final class CharacterTablesRestoreSubscriber implements FinishedSubscriber
{
    public function __construct(private readonly CharacterTablesReset $reset) {}

    public function notify(Finished $event): void
    {
        $this->reset->restore();
    }
}
