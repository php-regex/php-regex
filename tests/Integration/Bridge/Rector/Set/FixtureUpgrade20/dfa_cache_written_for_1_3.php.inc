<?php

namespace PHPRegex\Tests\Integration\Bridge\Rector\Set\FixtureUpgrade20;

use RegexParser\Automata\Model\Dfa;
use RegexParser\Automata\Solver\DfaCacheInterface;

final class DfaCacheReadFor13
{
    public function roundTrip(DfaCacheInterface $cache, Dfa $dfa): ?Dfa
    {
        $cache->set('key', $dfa);

        return $cache->get('key');
    }
}

?>
-----
<?php

namespace PHPRegex\Tests\Integration\Bridge\Rector\Set\FixtureUpgrade20;

use RegexParser\Automata\Model\Dfa;
use RegexParser\Automata\Solver\DfaCacheInterface;

final class DfaCacheReadFor13
{
    public function roundTrip(\PHPRegex\Automata\Solver\DfaCacheInterface $cache, \PHPRegex\Automata\Model\Dfa $dfa): ?\PHPRegex\Automata\Model\Dfa
    {
        $cache->write('key', $dfa);

        return $cache->load('key');
    }
}

?>
