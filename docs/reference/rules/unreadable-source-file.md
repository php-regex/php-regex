---
description: "regex lint could not read a source file it was asked to scan, so its patterns were not linted: raise memory_limit, or exclude the file. An error."
head_title: "A source file the regex lint could not read"
parent: /reference/rules/
rule_category: "Sources"
rule_order: 1
rule_ids:
  - regex.lint.source.unreadable
---
# Unreadable Source File

**Identifier:** `regex.lint.source.unreadable` (error)

**When it triggers:** `regex lint` could not read a PHP file or a Twig template it was
asked to scan: the file cannot be opened, holding it and its tokens would not fit in
`memory_limit`, or, for a PHP file, its brackets nest more than a thousand deep. Its
patterns are not linted, so the file is reported instead of being left out silently, at
error severity: the run fails. A constant declared in a file that nests too deep is still
read for the calls of the other files, unless its own value nests too deep to be read.

**Fix:** Do what the message names: make the file readable, raise `memory_limit`, or
exclude the file (`--exclude`, or `exclude` in `regex.json`) when it holds no pattern you
write, as a large generated file.
