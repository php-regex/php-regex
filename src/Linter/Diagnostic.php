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

namespace PHPRegex\Linter;

use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Parser\ErrorCode;

/**
 * Unified representation of syntax, semantic, lint, security, or optimization issues.
 *
 * @internal
 */
final class Diagnostic
{
    public function __construct(
        public readonly DiagnosticType $type,
        public readonly LintSeverity $severity,
        public readonly string $message,
        public readonly ?string $code = null,
        public readonly ?string $snippet = null,
        public readonly ?string $suggestion = null,
    ) {}

    /**
     * The identifier of the issue in a report that needs one of each: its
     * code, else the one LintIssue::id() gives a refusal without a code.
     */
    public function id(): string
    {
        return $this->code ?? ErrorCode::PcreRuntime->value;
    }

    /**
     * The section of the docs that explains the issue, by its code; null
     * when the docs hold none of its own.
     */
    public function docsUrl(): ?string
    {
        return null === $this->code ? null : RuleCatalog::docsUrl($this->code);
    }
}
