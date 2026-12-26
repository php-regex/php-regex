 * `DelimitedPattern` implements `\Stringable` on PHP 7.4 too, as on PHP 8:
   the PHP 8.0 polyfill the package requires declares the interface there.
 * On PHP 7.4, the analyses sort as PHP 8 does, keeping the order of the
   items they rank alike: `CaptureShape::matchShape()` lists the types of a
   group named `MARK` beside sixteen mark verbs in the original's order.
 * On PHP 7.4, a class that holds an escape PHP 8 refuses is read as PHP 8
   reads it: `Analysis\RequiredLiteralAnalyzer` found a `7` in `/[\777]/`
   for a target of PHP 8, which does not compile it.
