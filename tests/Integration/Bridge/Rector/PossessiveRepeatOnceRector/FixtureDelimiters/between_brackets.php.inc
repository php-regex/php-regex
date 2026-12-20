<?php

namespace PHPRegex\Tests\Integration\Bridge\Rector\PossessiveRepeatOnceRector\FixtureDelimiters;

final class GroupRepeatedOnceBetweenBrackets
{
    public function run(string $subject): bool
    {
        return 1 === preg_match('((a|ab){1}+c)', $subject);
    }
}

?>
-----
<?php

namespace PHPRegex\Tests\Integration\Bridge\Rector\PossessiveRepeatOnceRector\FixtureDelimiters;

final class GroupRepeatedOnceBetweenBrackets
{
    public function run(string $subject): bool
    {
        return 1 === preg_match('((a|ab){1}c)', $subject);
    }
}

?>
