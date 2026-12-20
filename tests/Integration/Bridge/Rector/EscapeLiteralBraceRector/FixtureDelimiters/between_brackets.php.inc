<?php

namespace PHPRegex\Tests\Integration\Bridge\Rector\EscapeLiteralBraceRector\FixtureDelimiters;

final class BraceBetweenBrackets
{
    public function run(string $subject): bool
    {
        return 1 === preg_match('(a{,3})', $subject);
    }
}

?>
-----
<?php

namespace PHPRegex\Tests\Integration\Bridge\Rector\EscapeLiteralBraceRector\FixtureDelimiters;

final class BraceBetweenBrackets
{
    public function run(string $subject): bool
    {
        return 1 === preg_match('(a\{,3})', $subject);
    }
}

?>
