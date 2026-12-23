<?php

namespace PHPRegex\Tests\Integration\Bridge\Rector\AlphabeticAssertionToClassicRector\FixtureDelimiters;

final class LookaheadBetweenBrackets
{
    public function run(string $subject): bool
    {
        return 1 === preg_match('((*pla:foo)\w+)', $subject);
    }
}

?>
-----
<?php

namespace PHPRegex\Tests\Integration\Bridge\Rector\AlphabeticAssertionToClassicRector\FixtureDelimiters;

final class LookaheadBetweenBrackets
{
    public function run(string $subject): bool
    {
        return 1 === preg_match('((?=foo)\w+)', $subject);
    }
}

?>
