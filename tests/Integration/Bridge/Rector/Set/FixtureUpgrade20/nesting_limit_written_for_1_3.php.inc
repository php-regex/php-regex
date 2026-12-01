<?php

namespace PHPRegex\Tests\Integration\Bridge\Rector\Set\FixtureUpgrade20;

use RegexParser\Exception\RecursionLimitException;
use RegexParser\Regex;

final class NestingLimitReadFor13
{
    public function tooDeep(Regex $regex, string $pattern): bool
    {
        try {
            $regex->parse($pattern);
        } catch (RecursionLimitException) {
            return true;
        }

        return false;
    }
}

?>
-----
<?php

namespace PHPRegex\Tests\Integration\Bridge\Rector\Set\FixtureUpgrade20;

use RegexParser\Exception\RecursionLimitException;
use RegexParser\Regex;

final class NestingLimitReadFor13
{
    public function tooDeep(\PHPRegex\Toolkit\Regex $regex, string $pattern): bool
    {
        try {
            $regex->parse($pattern);
        } catch (\PHPRegex\Parser\Exception\NestingLimitException) {
            return true;
        }

        return false;
    }
}

?>
