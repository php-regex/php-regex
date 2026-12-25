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

namespace PHPRegex\Symfony\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;

/**
 * The pattern Symfony matches a security path or host with:
 * preg_match('{'.$path.'}sD', ...) in PathRequestMatcher and
 * preg_match('{'.$host.'}i', ...) in HostRequestMatcher. A path or a host
 * is a fragment, never a delimited pattern, and is compiled as written: it
 * gets no anchor, and a space or a line feed at either end is part of it.
 *
 * symfony/http-foundation adds the "s" to a path since 6.4.46, 7.4.19 and
 * 8.1.7, and never on 8.0, and the "D" since 6.4.53, 7.4.26, 8.1.14 and
 * 8.2.1: a path is read with the modifiers of the PathRequestMatcher the
 * application runs.
 *
 * @internal
 */
final class SecurityPatternNormalizer
{
    private readonly string $pathModifier;

    private readonly string $pathStart;

    public function __construct()
    {
        // Under "s", a dot takes the line feed "%0A" decodes to; under "D",
        // a $ no longer takes one that ends the path. The request is built
        // as is: Request::create() would call the factory the application
        // may give Request::setFactory().
        $lineFeed = new Request(server: ['REQUEST_URI' => '/%0A']);
        $this->pathModifier = ((new PathRequestMatcher('^/.$'))->matches($lineFeed) ? 's' : '')
            .((new PathRequestMatcher('^/$'))->matches($lineFeed) ? '' : 'D');

        $intoTheScript = new Request(server: ['REQUEST_URI' => '/index.phpadmin', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => 'index.php']);
        $this->pathStart = (new PathRequestMatcher('^/'))->matches($intoTheScript) ? '^(?=/)' : '';
    }

    /**
     * An assertion that holds at the start of every path a pattern is
     * matched against: "^(?=/)", or nothing before symfony/http-foundation
     * 6.4.29, where a request for "/index.phpadmin" has the path "admin",
     * which "^/" does not take. A lookahead that opens a pattern alone is
     * one PCRE2 before 10.45 may read amiss, and the solver gives up on.
     */
    public function pathStart(): string
    {
        return $this->pathStart;
    }

    public function normalize(string $pattern, bool $host = false): string
    {
        return '{'.$pattern.'}'.($host ? 'i' : $this->pathModifier);
    }
}
