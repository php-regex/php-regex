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

namespace PHPRegex\Mcp;

use PHPRegex\Mcp\Sdk\SdkServer;
use Psr\Log\LoggerInterface;

/**
 * The server as a command starts it: the catalog for a target, the
 * protocol over stdin and stdout, until the client closes its end. The
 * CLI's `regex mcp` and the package's `regex-mcp` both come here, by class
 * name, with no argument but the target.
 *
 * @phpstan-import-type Target from RegexFactory
 */
final class Application
{
    /**
     * @param LoggerInterface|null $logger where the server logs; stderr when null
     */
    public function __construct(private readonly ?LoggerInterface $logger = null) {}

    /**
     * Serves the library's catalog, every tool judging for the target, with
     * a memory_limit of 128M raised to 512M until the session ends.
     *
     * @param Target        $target the PHP, PCRE2 and locale every tool judges for unless a call names its own
     * @param resource|null $input  the client's messages; stdin when null
     * @param resource|null $output the answers; stdout when null
     *
     * @return int the exit code
     */
    public function run(array $target = [], $input = null, $output = null): int
    {
        // A hard pattern takes more than 128M, and running out of memory ends
        // the server, not the call. That limit is PHP's own and the one its
        // sample php.ini files write; any other is somebody's choice. PHP
        // warns, on stdout maybe, when it does not set the one asked for:
        // from PHP 8.5 it sets max_memory_limit in place of one above it,
        // and it refuses one below what is in use, at the end.
        $raised = \function_exists('ini_get') && \function_exists('ini_set')
            && '128M' === ini_get('memory_limit') && false !== @ini_set('memory_limit', '512M');

        try {
            return $this->serve(ToolCatalog::create($target), $input, $output);
        } finally {
            if ($raised) {
                // What the session freed counts as in use until it is given
                // back to the system.
                gc_mem_caches();
                @ini_set('memory_limit', '128M');
            }
        }
    }

    /**
     * Serves the catalog given, as it is, under the memory_limit in force:
     * regex_compare may take 230 MB. PHP's own messages go to stderr until
     * the session ends, whatever display_errors says: one on stdout would be
     * read as protocol.
     *
     * @param resource|null $input  the client's messages; stdin when null
     * @param resource|null $output the answers; stdout when null
     *
     * @return int the exit code
     */
    public function serve(ToolCatalog $catalog, $input = null, $output = null): int
    {
        $server = new SdkServer($catalog, $this->logger ?? new StderrLogger());

        $input ??= \defined('STDIN') ? \STDIN : fopen('php://stdin', 'r');
        $output ??= \defined('STDOUT') ? \STDOUT : fopen('php://stdout', 'w');
        if (!\is_resource($input) || !\is_resource($output)) {
            // A stream closed before the session, or a PHP that opens neither
            // its standard input nor its standard output.
            return 1;
        }

        $displayErrors = \function_exists('ini_set') ? ini_set('display_errors', 'stderr') : false;

        try {
            return $server->run($input, $output);
        } finally {
            if (false !== $displayErrors) {
                ini_set('display_errors', $displayErrors);
            }
        }
    }
}
