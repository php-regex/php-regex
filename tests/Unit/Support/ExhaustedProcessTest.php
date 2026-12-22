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

namespace PHPRegex\Tests\Unit\Support;

use PHPRegex\Tests\Support\ExhaustedProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The probe reads what PHP itself does: were it wrong, the tests it gates
 * would be skipped on every install of PHP 8.1 and say nothing.
 */
final class ExhaustedProcessTest extends TestCase
{
    use PcreGates;

    #[Test]
    public function test_the_probe_reaches_the_shutdown_of_a_process_out_of_memory(): void
    {
        $this->requiresShutdownOfAnExhaustedProcess('The sentinel of the probe');

        $this->assertSame('reached', ExhaustedProcess::probe());
    }
}
