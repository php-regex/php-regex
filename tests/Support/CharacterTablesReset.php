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

use PHPRegex\Parser\Engine\CharacterTables;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Wired in the PHPUnit configuration: CharacterTables keeps the tables it
 * reads, and those a test gives through useTables(), for the whole
 * process, and a test that gives them under a name would hand them to the
 * next test, whichever the random order picks. Each test finds the tables
 * as the test before it found them: they are noted before its setUp(), and
 * set back once it ends, whatever it gave, read or emptied.
 *
 * The engine compiles with PCRE2's own tables again too, whichever locale
 * the test left: macOS reads letters past ASCII under "C.UTF-8", the name
 * PHP starts with, once a test sets that name back.
 *
 * The tables are set back through the property that keeps them:
 * StaticCaches::clear() reaches it only once a real read has registered it,
 * and would drop the tables read before the test as well.
 *
 * Two subscriber classes, one per event: PHPUnit maps a subscriber to one
 * event class only.
 */
final class CharacterTablesReset implements Extension
{
    /**
     * The tables the running test found, by the locale name asked for;
     * null once they are set back.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $found = null;

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(new CharacterTablesSnapshotSubscriber($this));
        $facade->registerSubscriber(new CharacterTablesRestoreSubscriber($this));
    }

    /**
     * Notes the tables the test about to start finds, once those a test
     * that never ended left are set back: PHPUnit ends no test skipped or
     * errored in its setUp().
     */
    public function snapshot(): void
    {
        $this->restore();
        $read = (new \ReflectionClass(CharacterTables::class))->getStaticPropertyValue('read');
        $this->found = \is_array($read) ? $read : [];
    }

    /**
     * Sets the tables back as the test that just ended found them, and the
     * locale whose tables the engine reads.
     */
    public function restore(): void
    {
        if (null === $this->found) {
            return;
        }

        if ('C' !== CharacterTables::current()) {
            setlocale(\LC_CTYPE, 'C');
        }
        (new \ReflectionClass(CharacterTables::class))->setStaticPropertyValue('read', $this->found);
        $this->found = null;
    }
}
