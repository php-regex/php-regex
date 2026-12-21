 * `DelimitedPattern` implements `\Stringable` on PHP 7.4 too, as on PHP 8:
   the PHP 8.0 polyfill the package requires declares the interface there.
 * On PHP 7.4, the analyses sort as PHP 8 does, keeping the order of the
   items they rank alike: `CaptureShape::matchShape()` lists the types of a
   group named `MARK` beside sixteen mark verbs in the original's order.
