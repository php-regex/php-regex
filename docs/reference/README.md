---
title: Reference Index
head_title: "PHPRegex reference: diagnostics, contracts, data"
description: "Find the PHPRegex reference page you need by task: diagnostics, compatibility, programmatic data, or background material."
permalink: /reference/
---

# Reference Index

This section freezes behavior you build against: diagnostics, output shapes, compatibility rules, and the data each API returns.

## Find a diagnostic

- [The errors PHP prints](diagnostics.md#the-errors-php-prints): one page per warning `preg_*` prints, with its cause and its fix.
- [Lint rules](rules.md): every rule, severity, identifier, and fix.
- [Diagnostics](diagnostics.md): how the library reports an error, and the code of each.
- [Diagnostics cheat sheet](diagnostics-cheatsheet.md): the quick fix of each common error, each linked to its page.
- [Sonar rule mapping](sonar.md): where SonarPHP rules map to PHPRegex identifiers.

## Check compatibility

- [Feature support matrix](feature-support-matrix.md): PCRE construct coverage by component.
- [Correctness contracts](correctness-contracts.md): what is proved, heuristic, or unknown.
- [Backward compatibility](backward-compatibility.md): what a 2.x release may change.
- [Extraction coverage](extraction-coverage.md): which calls each tool reads a pattern from.
- [PCRE2 conformance](pcre2-conformance.md): validation verdicts measured against PHP's engine.

## Use the data

- [API reference](api.md): entry points, result objects, and exceptions.
- [ReDoS analysis](redos-analysis.md): what a ReDoS verdict guarantees and its limits, the witness, confirmed mode, and every result field.
- [JSON output](json-output.md): every key the CLI and the Symfony and Laravel reports print.
- [Capture shapes](capture-shapes.md): what `preg_match()` writes into `$matches`.
- [Pattern info](pattern-info.md): capture count, lengths, limits, and target compatibility.
- [Prefilters](prefilters.md): when a string function can answer before `preg_match()`.
- [Logic solver](logic-solver.md): equivalence, intersection, subset, and witnesses.

## Learn more

- [FAQ and glossary](faq-glossary.md)
- [External references](resources.md)
