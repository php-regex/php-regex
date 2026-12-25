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

namespace PHPRegex\Linter\Formatter;

use PHPRegex\Linter\Exception\LintException;

/**
 * Registry for managing output formatters.
 *
 * @internal
 */
final class FormatterRegistry
{
    /**
     * @var array<string, OutputFormatterInterface>
     */
    private array $formatters = [];

    public function __construct()
    {
        $this->register('console', new ConsoleFormatter());
        $this->register('json', new JsonFormatter());
        $this->register('github', new GithubFormatter());
        $this->register('checkstyle', new CheckstyleFormatter());
        $this->register('junit', new JunitFormatter());
        $this->register('sarif', new SarifFormatter());
        $this->register('gitlab', new GitlabFormatter());
    }

    /**
     * Register a formatter under a name, in place of the one registered
     * under it if any.
     */
    public function register(string $name, OutputFormatterInterface $formatter): void
    {
        $this->formatters[$name] = $formatter;
    }

    /**
     * Get a formatter by name.
     */
    public function get(string $name): OutputFormatterInterface
    {
        if (!isset($this->formatters[$name])) {
            throw new LintException(\sprintf('Formatter "%s" not found. Available formatters: %s',
                $name, implode(', ', array_keys($this->formatters))));
        }

        return $this->formatters[$name];
    }

    /**
     * The document a failed run writes in the format: the JSON envelope
     * names the stage, a checkstyle error, a GitHub annotation, a SARIF
     * notification and a GitLab finding the file or directory the failure
     * names, any other format its own error.
     */
    public function formatFailure(string $name, string $message, string $stage, ?string $file = null): string
    {
        $formatter = $this->get($name);

        return match (true) {
            $formatter instanceof JsonFormatter => $formatter->formatError($message, $stage),
            $formatter instanceof SarifFormatter => $formatter->formatError($message, $stage, $file),
            $formatter instanceof CheckstyleFormatter, $formatter instanceof GithubFormatter, $formatter instanceof GitlabFormatter => $formatter->formatError($message, $file),
            default => $formatter->formatError($message),
        };
    }

    /**
     * Check if a formatter is registered.
     */
    public function has(string $name): bool
    {
        return isset($this->formatters[$name]);
    }

    /**
     * Get all registered formatter names.
     *
     * @return array<string>
     */
    public function getNames(): array
    {
        return array_keys($this->formatters);
    }
}
