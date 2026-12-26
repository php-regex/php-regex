CHANGELOG
=========

2.0
---

 * First release as its own package, split from `yoeunes/regex-parser`;
   see the [main changelog](https://github.com/php-regex/php-regex/blob/2.x/CHANGELOG.md).
 * `optimizations.options.simplify`, on by default, suggests a pattern
   without what says nothing in it, `[\s\t]` as `\s` and `\d\d*` as `\d+`.
 * `regex:lint --format=sarif` writes a SARIF 2.1.0 report, for GitHub code
   scanning, and `--format=gitlab` a GitLab Code Quality report.
 * `regex:compare` says when a pattern matches no whole string, as
   `/a(?=b)/`, which is enough for a check to pass, or that a limit was
   reached before that was known, and the JSON document has it under
   `notes`. The document has the `encoding` of its examples: all in
   hexadecimal when one is not UTF-8, where the byte E9 and the text `\xE9`
   were written alike. `--method=subset` answers when it cannot tell
   whether the subset is a strict one, where it refused the patterns.
 * `php_regex.automata.determinization_algorithm` and `regex:compare
   --determinizer` name the indexed construction `subset_indexed`, the
   default, and still read `subset-indexed`.
 * `regex:transpile` names the dialect `--dialect` or `-d`, as `regex
   transpile` does, where 1.x read `--target` or `-t`: both are unknown
   options now.
 * `regex:explain`, `regex:compare` and `regex:transpile` run the commands
   of `vendor/bin/regex` and of the Laravel package, and print the same
   lines, colours, exit codes and JSON: `regex:lint`'s banner with the
   `Target` judged, numbered steps, a `PASS`, `FAIL` or `WARN` verdict (a
   `WARN` exits with 0), the dialect by its display name, `Dialect :
   JavaScript`, where 1.x said `Target: JAVASCRIPT`. They judge the
   patterns for the project's target, the one `regex:lint` judges for, and
   `regex:lint`'s `Target` row ends with the later PHP versions of a range,
   `; also PHP 8.3, 8.4`, as `vendor/bin/regex lint` prints it.
   `regex:explain` and `regex:compare` take `--format=json`.
 * `regex:transpile --dialect=go` and `--dialect=rust` write a pattern for
   Go's `regexp` package and for Rust's `regex` crate.
 * `regex:transpile --rust-regex-version=<x.y[.z]>` names the oldest
   release of Rust's `regex` crate the pattern runs on, from 1.9 on, as
   `--python-version` names Python's: 1.9 when left out, and a release
   that names none is a usage error.
 * `php_regex.optimizations.options.word` is gone, as the optimizer's `word` option is: an unknown key
   is refused.
 * The reading of the security configuration says why a `port` or
   `methods` read from the environment stops it on Symfony 8.2, where the
   security bundle reads such a value when the container is compiled
   instead of refusing it: the value is the one of the machine that
   compiles, which the analysis never reads.
 * `regex:security` and `regex:analyze` name the pairs of `access_control`
   rules the solver gives up on, as `^/(a|b)/\1` with `^/a/a`, in a warning
   printed without `-v`, five at most, and a rule not compared with several
   earlier ones together. The summary is then a warning, `No access_control
   conflicts detected, but not every rule could be compared.`, where it was
   `PASS`, as it is for a file or a rule left out or a host not read, and
   for the firewalls when a file or one of them was left out. The exit code
   stays 0. `-v` gives the reason of the first hundred pairs. An open rule
   before a restricted one is named first, and a pair whose paths start with
   different texts, which share no request, is not named.
 * `regex:security` and `regex:analyze` name, in the same warning, the pair
   of a rule whose path or host may lose a match to the PCRE2 the
   application runs: `(?=/admin).*/` finds nothing in `/admin` before PCRE2
   10.45, and was said to shadow `^/admin$`, the rule that applies.
 * `regex:security` and `regex:analyze` read each key of `access_control`
   and of the firewalls under every name the security bundle gives it:
   `role`, `method`, `ip`, `attribute`, `rule`, `firewall`, and a dash for an
   underscore. In a YAML file, `role: ROLE_USER` was read as no role at all,
   `method: POST` as every method, and a `firewall` was left out. A null or a
   boolean in a list of methods, addresses or attributes is kept:
   `methods: [~]` takes no request, where it was read as every method. A
   `port` of 0 and a `route` PHP reads as false restrict nothing, as in the
   bundle, and a parameter under `role` is one role, commas included.
 * `regex:security` and `regex:analyze` report an `access_control` rule
   whose path no request matches, `^admin` where every path starts with
   `/`: it never applies, and `/admin` is open unless another rule takes
   it. The issue is of the kind `shadowed`, `1 rules match no path.`, and
   the exit code is 1 as for a shadowed rule.
 * `regex:security` and `regex:analyze` read an `access_control` rule with
   neither roles nor an `allow_if` as open to everyone, as Symfony's
   `AccessListener` does, and one with an `allow_if` as restricted,
   `PUBLIC_ACCESS` beside it or not. `{ path: ^/admin }` before
   `{ path: ^/admin/users, roles: ROLE_ADMIN }` is critical, where it was an
   ordinary shadow, and so is `PUBLIC_ACCESS` before an `allow_if`.
 * `regex:security` and `regex:analyze` read the path of a request as
   starting with `/` where the application's `symfony/http-foundation` is
   6.4.29 or later, as it always does there. After `{ path: ^/ }`, a rule
   with no `path` is shadowed, where nothing was reported, and so is one
   whose path is searched for anywhere, as `/admin`, where it was called an
   overlap. An example path then starts with `/`.
 * `regex:security` and `regex:analyze` note `Host restrictions are not
   evaluated.` on a finding whose hosts the solver gives up on, and count
   the rules in the warning on hosts, as they do for a host that does not
   compile: such a finding rested on the paths alone and did not say so.
 * `regex:routes` and `regex:analyze` name the pairs of routes left without
   a verdict in a warning, five at most, and their summary is then a
   warning, `No route conflicts detected, but not every route could be
   compared.`, where it was `PASS`, as it is for a route left out or a host
   not read.
   `--reachability` names a route it did not compare with an earlier one, or
   with a later one the router may try first, where it was called reachable,
   unless the framework's matcher serves the route a request or one earlier
   route alone shadows it. The earlier route may be on another scheme, where
   the router redirects to it for the trailing slash, or on a host the
   analysis cannot read. An earlier route the solver reads is named too where
   its last variable may end on the slash or be empty, and it may take more
   than the analysis reads: `/p/{x<a|a/>}` on `http`, before `/p/a/` for
   `GET` on `https`, or `/p/{x<a?>}/` before `/p/`. The exit code does not
   change.
 * `regex:routes` and `regex:analyze` name the pair of two routes on hosts
   that part on letter case and on different schemes where the later one
   alone may redirect the other's requests, as a route for `GET` after one
   for `HEAD`: the router may try it first, and the pair was left out with
   nothing said.
 * `regex:routes` and `regex:analyze` note `Host requirements were not
   evaluated.` on an overlap where a limit was reached on whether one host
   holds the other.
 * `regex:routes` leaves out the pairs of a route whose requirement PCRE2
   refuses to compile, as `\d{2,1}`, and reads the other routes, as it did
   for a route the solver could not read: the route was compared as if its
   regex matched nothing. Its reachability says why, the validation error.
 * `regex:routes --reachability` gives a reachable route an example request
   only when the framework's compiled matcher takes it for that route as
   is, neither redirected nor passed on, a localized route checked under
   its own name. A request the matcher takes elsewhere is tried under each
   method and scheme the route lists, then drawn again without the paths
   the answering route matches with as many trailing slashes: `/{y}/` for
   `GET` and `POST` after `/{x<.+?>}` for `GET` gets a `POST` request. A
   reachable route whose drawn requests all go elsewhere, or whose routes
   the dumper refuses, gets none. A PHP warning the matcher raises on one
   of those requests, `preg_match(): Compilation failed` where it tried
   routes sharing a prefix out of their order, stays out of the report.
 * `regex:routes` reads the trailing slashes of a request as the
   application's `symfony/routing` does: since 6.4.51, 7.4.24 and 8.1.12,
   the router looks a route with no variable up for a request with one
   trailing slash at most, and `/` takes no request but its own, so
   `/{p<admin//>}` after `/admin` keeps `GET /admin//` and `/{p</+>}` after
   `/` keeps `GET //`, where they were reported shadowed. Before those
   releases, and on 8.0, a route with no variable still takes its path with
   any number of trailing slashes. `regex:lint` reads a named group of a
   route requirement as non-capturing too where the router drops its name,
   on the same releases: `(?<l>en|fr)` is linted as `(?:en|fr)`, and
   `(?<n>a)\k<n>` is invalid there.
 * `regex:routes` reads the optional slash the router writes after every
   route it tries with a regex: it takes as is the path that slash ends
   when the value of the variable the route ends on ends on the slash, or
   is empty, so `/{p<admin/>}` takes `/admin//` too and `/a{y<b?>}` takes
   `/a/`. A later route that keeps such a path is an overlap where it was
   reported shadowed: `/{p<admin/>}` after `/{x<admin>}`, which redirects
   `GET /admin/` alone, `/{y<a/>}` after `/{x<a>}/`, `/{y<a//>}` after
   `/{x<a/?>}`, and, since symfony/routing 6.4.51, 7.4.24 and 8.1.12,
   `/{p<admin/>}` after `/admin` and `/blog{slash}` (`/?`) after `/blog`.
   `regex:routes --reachability` no longer reports such a route
   unreachable. A later route with a slash after its variable that loses
   to the redirect a path it takes as is is an overlap, where nothing was
   reported: `/{p<admin/>}/` after `/{x<admin>}`, which redirects
   `GET /admin/`.
 * `regex:routes` skips two routes the router may try in either order
   before symfony/routing 6.4.51, 7.4.24 and 8.1.12, and on 8.0, where it
   sorts the routes on every variable of their host: a route on
   `app-{sub}.example.com` declared after one on `{sub}.example.com` was
   reported shadowed, while the router tries it first once an earlier
   route names its host. Two routes on distinct hosts whose shared end
   holds a variable next to other characters in its label, or one whose
   requirement may match a dot, are counted among the pairs skipped on
   those releases, and read in the order they are declared since.
 * `regex:routes` reads a variable the path ends on, not optional, whose
   requirement repeats one character of a set holding the slash, greedily
   or possessively and with no bound (`.+`, `[^?]*`, `[\w/]++`), as
   capturing the trailing slash of every path the route matches: the router
   takes the path as is and redirects none. `/a{y<b?>}` for `POST` after
   `/{x<[ab/]+>}` for `POST` is shadowed, where it was reported an overlap,
   `/items/{id}/` for `POST` after `/{any<.+>}` is unreachable under
   `--reachability`, where it was reported reachable, and such a route on
   `https` before a route on `http` is no conflict, where the pair was
   skipped.
 * `regex:routes` reads a path an earlier route may take as is, rather
   than redirect for its trailing slash, as one it takes on its own
   schemes alone: `/{q<[^/]+/>}` after `/{p}//` on `https`, and
   `/a{y<(?:)>}` after `/{x<a>}/` on `https`, are overlaps, where they were
   reported shadowed. Under `--reachability`, a route with a slash after
   its last text redirects on any scheme only the paths that end on no
   slash, and a route that reads a path of its own for the slash, as PCRE
   captures its last variable, redirects on its own schemes alone:
   `/{y<a/>}` after `/{x<.+>}/` on `https`, and `/files/{q<a/>}` after
   `/files/{p<.+?>}` on `https`, are reachable, where they were reported
   unreachable.
 * `regex:routes` reads a route tried with a regex whose path ends on two
   slashes after other text than a variable as taking the path with one
   of them too: the router trims one off before the optional slash it
   writes. `/{p}//` takes `/x/` as is, so after `/{a<[^/]+//>}` it is an
   overlap, where it was reported shadowed, and reachable under
   `--reachability`.
 * `regex:routes` reads `//`, and every other path made only of slashes,
   as the router does since `symfony/routing` 6.4.51, 7.4.24 and 8.1.12 on
   a route that takes `/` and reads `//` for its slash, its last variable
   left out: the router redirects nothing to `/`, and passes on each such
   path the route reads with that variable left out. `/{y<a?>}` after
   `/{x<[^/]+>?}`, both for `GET`, keeps `GET //`, and `/{x<.*>}/` after
   `/{a<.*>}/{b?}` keeps `GET //` and `GET ///`: overlaps, where they were
   reported shadowed, and reachable under `--reachability`. A second
   `/{x<[^/]+>?}` passes `GET //` on as the first does, and is shadowed,
   as is `/{p<///>}` after `/{a</?>}{b<//>?}`, which passes `//` and `///`
   on and takes `////` with a value of `b`. Earlier releases answer
   `GET //` with a 404, and 7.4.26, 8.1.14 and 8.2.1 take it as is for the
   earlier route: the later routes stay shadowed there.
 * `regex:routes` reads a path ending on two slashes as `symfony/routing`
   7.4.26, 8.1.14 and 8.2.1 do: a route ending on a variable with no slash
   after it takes such a path as is, for any method, where earlier
   releases read it for the slash when its last variable was left out,
   `/{a<.+>}/{b?}` redirecting `GET /x//` to `/x` and passing `POST /x//`
   on. `/{y<a?>}` after `/{x<[^/]+>?}`, both for `GET`, is shadowed there,
   `/{x<[^/]+>?}` taking `GET //`, and `--reachability` reports it
   unreachable, as it does `/{p<[^/]+//>}` for `POST` after
   `/{a<.+>}/{b?}`.
 * `regex:routes` reads an optional variable the path ends on as one the
   router may leave out after a value ending on the slash, and the path
   then as one it takes as is: `/{a<x/>}{b<\d+>?1}` takes `/x//`, `/x`
   being none of its paths, so after `/x/{b<\d+>?1}` it keeps `GET /x//`,
   an overlap where it was reported shadowed, and `--reachability` no
   longer reports it unreachable.
 * `regex:routes` reads a route that takes no `GET` as redirecting
   nothing: it passes on the `HEAD` request of a path it reads for its
   trailing slash, so `/files/{q<a>}/` for `HEAD` after `/files/{p<a|a/>}`
   for `HEAD` keeps `HEAD /files/a/`, where it was reported shadowed.
   `regex:routes --reachability` reads the requests a route may pass on
   so too: `/a/` after `/{x<.+?>}` keeps `POST /a/`, where it was reported
   unreachable.
 * `regex:routes` skips two routes whose hosts part on letter case alone
   before a variable they share, `A.{sub}.example.com` and
   `a.{sub}.example.com`, as it skips `A.COM` and `a.com`: the router may
   try the later one first, which was reported shadowed.
 * `regex:routes` no longer calls a route shadowed on a host it did not
   read: on a host it cannot read, or two the solver gives up on, as
   `{a}.{sub}.example.com`, a pair the paths alone would make shadowed is
   an overlap, noted `Host requirements were not evaluated.`: `/p` on
   `app-{sub}.example.com` before `/p` on `{a}.{sub}.example.com` was
   reported shadowed, though `www.x.example.com/p` reaches the later route.
 * `regex:validator`, and the `validator` section of `regex:analyze`, audit
   the `Regex` constraints of the validated classes: a pattern with flags,
   or a pair of delimiters, whose HTML pattern `getHtmlPattern()` drops,
   with a suggested `htmlPattern`, said proved when the solver proves it
   accepts the same values; an HTML pattern a browser refuses or misreads
   under the `v` flag (`[a-z0-9-]`, `a++`, `[[:alpha:]]`); the shortest
   value the browser checks and accepts while the server rejects it, or
   the reverse; and a `Length`, a `Choice` or a second `Regex` of the
   property no non-empty value of the pattern passes with it.
   `regex:analyze --fail-on=validator` fails on them.
 * `regex:routes --reachability` reports a route several earlier routes
   shadow together, none of them alone: `/n/{x<\d+>}` and `/n/{x<[a-z]+>}`
   before `/n/{x<\d+|[a-z]+>}`, or a route for `GET` and one for `POST`
   before one for both. Each request is read as its method, scheme, host
   and path at once, with the trailing-slash redirect of a route for `GET`.
   Each route named comes with a request it is the first to take from the
   route, as is or by that redirect: the framework's compiled matcher
   serves the request to the route once the earlier one and the routes
   tried after it are left out, and no longer once it is back. A route
   that takes none first is not named, as a route for `HEAD` after the one
   for `GET`. Where the matcher shows one earlier route alone taking a
   request first, the route is printed with that route alone and a note
   that it may take more of its requests than the analysis reads. Where
   the dumper refuses the routes, or the matcher shows no earlier route
   taking any of the requests drawn first, each earlier route the analysis
   reads as taking a request of the route is named with the request drawn
   for it, unchecked.
 * `regex:security` and `regex:analyze` report an `access_control` rule
   several earlier rules shadow together, critical when one of them is
   public and the rule is not.
 * A trailing-slash redirect that takes part of a later route's paths is
   reported as an overlap where the pair was read as a carve-out: `/admin`
   before a catch-all takes `GET /admin/`. On disjoint schemes the path the
   later route loses is searched past the shortest one redirected, and a
   pair whose every redirected path lands on one the later route serves is
   no longer counted among the skipped ones.
 * `regex:security` and `regex:analyze` read an `access_control` path or
   host ending on a comment of the `x` flag, `(?x)^/admin  # back office`,
   or on a `\Q` left open, `^/admin\Q.x`, as Symfony compiles it, where the
   search built from it swallowed its closing parenthesis and the command
   stopped on a syntax error. A path PCRE refuses, `^/(admin` or
   `(?<=a+)b`, leaves its rule out as an invalid path regex, and a host PCRE
   refuses is not evaluated, where the first stopped the command and the
   second was compared.
 * `regex:security` and `regex:analyze` read an `access_control` path or
   host, and a firewall pattern, as written, as the security bundle
   compiles it: `^/admin\` and a line feed matches that line feed, where it
   was trimmed into an invalid path regex and its rule left out, and
   `' ^/admin'` matches no path, where it was read as `^/admin`. A path or
   a host of spaces only is one, where it was read as none, and one of
   `"0"` is none, as the bundle reads it.
 * `regex:security` and `regex:analyze` read an `access_control` path, and
   a firewall pattern, with the `s` modifier only where the application's
   `symfony/http-foundation` compiles it with `s` (6.4.46, 7.4.19 and 8.1.7
   on, never 8.0): elsewhere `^/admin.x` no longer takes `/admin%0Ax`, nor
   shadows `^/admin\nx`. A path is still searched for across the line
   feeds of a request path, whatever the modifier. The package requires
   `symfony/http-foundation`, which `symfony/http-kernel` already installs.
 * `regex:security` and `regex:analyze` read an `access_control` path, and
   a firewall pattern, with the `D` modifier too where the application's
   `symfony/http-foundation` compiles it with `D` (6.4.53, 7.4.26, 8.1.14
   and 8.2.1 on): there `^/admin$` no longer takes `/admin%0A`.
 * `php_regex.max_pattern_length` below 1 is a configuration error naming
   the key, raised as the container is built, where every `regex:*`
   command and the `Regex` service stopped on it once built.
 * `regex:lint --format` written without a value is a usage error that
   exits with 2, as `regex lint` and Laravel's `regex:lint` refuse it,
   where it printed the console report. So is `--exclude` written without
   a value, `Missing value for --exclude.`, where it emptied the list of
   excludes and the run linted `vendor/`.
 * `regex:lint` reads the value of a `-j` given after other short flags in
   one bundle, `-vj2`, where it ran with the automatic count of workers:
   `-vj0` is refused as `--jobs=0` is.
 * `regex:lint -vj`, a `-j` that ends a bundle of short flags without a
   value, is refused as a bare `--jobs` is, from `symfony/console` 7.1 on,
   where it ran with the automatic count of workers.
 * `regex:security` and `regex:analyze` read an `access_control` rule for
   `GET` as taking the `HEAD` requests where the application's
   `symfony/http-foundation` sends them to it (6.4.50, 7.4.23 and 8.1.11
   on, never 8.0): there `{ path: ^/x, methods: [GET] }` shadows a later
   `{ path: ^/x, methods: [HEAD] }`, where the pair was set apart on its
   methods.
 * `regex:security` and `regex:analyze` read the roles, methods and
   addresses of an `access_control` rule as the security bundle and its
   request matchers do, where they were trimmed and a string was split on
   every comma: `roles: '%admin_roles%'` holding `ROLE_A,ROLE_B` is two
   roles, `methods: ['GET,POST']` takes `GET` and `POST`, ` get` takes no
   request, `ips: '10.0.0.1, 10.0.0.2'` holds both addresses, and a rule
   is public only for `PUBLIC_ACCESS` as written and alone, no longer for
   `public_access` or `IS_AUTHENTICATED_ANONYMOUSLY`, which grant nothing,
   nor for `PUBLIC_ACCESS` beside another role. Roles differing in case
   are other roles. An `allow_if` is read as the installed security bundle
   reads it: `true` is one, `"0"`, `0` or `false`, or a parameter holding
   it, is one since Symfony 6.4.53, 7.4.26, 8.1.14 and 8.2.1 and none
   before, one of a space is one, and a `request_matcher` or a
   `requires_channel` is read as written.
 * `regex:security` and `regex:analyze` read the security configuration of
   the kernel as `MergeExtensionConfigurationPass` has the bundle process
   it, its parameters checked as what they hold and its environment values
   taken by any node: `port: '%admin_port%'` holding `8080`, roles, methods
   or addresses a parameter holds as a list, or a firewall's
   `stateless: '%env(bool:STATELESS)%'` no longer stops the command, and a
   port given by a parameter holding the string `'8080'` stops it as the
   bundle refuses it. An
   `%env()%` value, in the kernel or in a `--config` file, is never read
   from the environment the command runs in, nor from its `env()` default,
   nor through a parameter of the application a `--config` file takes,
   which is read from the application's compiled container, compiler
   passes included, built only when the file asks for one:
   a rule holding one in its path, host, addresses, route or attributes is
   restricted to a value the analysis cannot know, shadows no later rule
   through it, and notes
   `Values read from the environment are not evaluated: host.`, with no
   example path when the path is read so; a firewall
   whose pattern holds one is skipped, with that reason. Two rules reading
   a field through the same expression, the same processors over the same
   variable, compare as holding one value, so the shadow between them is
   found, and one written as the same text, `'%%env(FORMAT)%%'`, as
   another value. An `%env()%` value nothing defines no longer stops the reading of
   a `--config` file. A
   `port` or `methods` read from the environment stops the command with
   exit code 2, naming the field and the rule, as the security bundle
   refuses them: the application does not boot.
 * `regex:security` and `regex:analyze` read the `port`, `route` and
   `attributes` of an `access_control` rule, as the security bundle chains
   them to its request matcher: an earlier rule holding one the later rule
   does not require the same way no longer shadows it, and two rules for
   different ports share no request. `{ route: app_login, roles:
   PUBLIC_ACCESS }` before `{ path: ^/admin, roles: ROLE_ADMIN }` is an
   overlap, where it was reported as a critical shadow. A rule with no
   path is said to match every path, where it was said to match all
   requests whatever its methods, host, port or addresses; one naming a
   route or attributes is no longer counted among them. A `port` that is no
   number is an error.
 * `regex:security` compares a path under `(*UTF)` with one without it, and
   `regex:routes` a route with the `utf8` option with one without it, on the
   request paths that are valid UTF-8, as Symfony matches them:
   `(*UTF)^/admin/users` before `^/admin` is a carve-out where it was an
   overlap, `^/admin` before `(*UTF)^/admin/users` shadows it, and
   `/users/{id}` before the same route with `utf8` shadows it.
 * `php_regex.php_version` takes a Composer constraint (`">=8.1"`,
   `"^8.1 <8.7"`) besides a single version: `regex:lint` judges the range as
   `regex lint --php-version` does, from its lowest PHP and at every later
   PHP it allows, with `php_regex.php_version` as the target's source. A
   constraint that names no lowest version (`"<8.4"`, `"*"`) stops the
   container compile with the message `regex lint` gives it. The
   `php_regex.regex` service still judges for the running PHP.
 * `regex:lint` reads the pattern arguments `regex lint` now reads: those
   built from parts at the call, chosen by a ternary or a `match`, held in
   an array, at file level or in a global constant of another file. Under
   its summary line, the report says how many pattern arguments are built
   at run time, which no rule could verify: `Not verifiable: 3 pattern
   arguments (1 dynamic, 1 around a dynamic part, 1 around preg_quote())`.
 * The console reports of `regex:routes`, `regex:security` and
   `regex:analyze` write the text they quote from the configuration in
   display form: a line break, a tab and a carriage return are `\n`, `\t`
   and `\r`, another control character `\xHH`,
   a pattern is spelled in its own mode and a console tag stays text.
   The JSON report keeps each value as found.
 * `regex:lint` reads the `matches` patterns of the Twig templates under the
   linted paths; `--no-twig` leaves them out.
 * `regex:lint --min-savings` takes a whole number, 0 or more, and refuses
   anything else as `--jobs` is refused, exit code 2 and `The --min-savings
   value must be a non-negative integer.`: `--min-savings=abc` was read as 1
   and `--min-savings=-5` as a negative saving.
 * `regex:lint` leaves a validator mapping file out as it leaves out a PHP
   file: an `exclude` is a directory name anywhere below the project, or the
   path of a file or a directory, from the project, behind `./` or absolute,
   where only a directory at the root of the project left a mapping file
   out.
 * `regex:lint` reads the `Regex` constraints of the validator mapping files
   FrameworkBundle hands the validator (`config/validator/`,
   `framework.validation.mapping.paths`, the bundles' validation files), where
   it read none: it asked for a service FrameworkBundle does not define. Each
   pattern is reported at its YAML or XML file, on the line that writes it,
   where a running counter stood in for the line; a mapping file the
   validator cannot read is `regex.lint.source.unreadable`. An attribute is
   read from the PHP file alone.
 * The bundle is `PHPRegex\Symfony\PHPRegexSymfonyBundle`, the name Symfony
   Flex looks for: `composer require` registers it in `config/bundles.php`.
 * The bundle is an `AbstractBundle` that defines its configuration and loads
   its services itself: `PHPRegex\Symfony\DependencyInjection\PHPRegexExtension`
   and `Configuration`, both internal, are gone. The `php_regex` alias and
   every configuration key are unchanged, as `config:dump-reference
   php_regex` shows.
 * Every service is private and named `php_regex.*`: an application
   autowires `PHPRegex\Toolkit\Regex` and the `ValidRegexValidator`, and
   none of the about twenty internal classes registered under their class
   name. `php_regex.regex` and the commands are private; the
   `PHPRegex\Toolkit\Regex` alias stays public. `RouteControllerFileResolver`,
   which nothing called, is gone.
 * `regex:security` and `regex:analyze` read `access_control` as Symfony's
   `AccessMap` applies it, first match: a narrower rule placed first on
   purpose, `^/admin/public` before `^/admin`, is a carve-out and no longer
   reported as an overlap; a later rule is shadowed only when the earlier
   one takes every request it takes, methods, host and addresses included,
   where `^/admin` for `GET` shadowed `^/admin/users` for every method.
 * `regex:security` and `regex:analyze` keep the options an
   `access_control` path or host opens with, `(*UTF)` or
   `(*LIMIT_MATCH=1000)`, in front of the search they read it as: PCRE
   reads them there only. `(*UTF)^/admin` before `^/admin/users` shadows it,
   where the pair was compared on a pattern PCRE refuses and went
   unreported.
 * `regex:security` and `regex:analyze` search for every branch of an
   `access_control` path or host written as a top-level alternation, as
   Symfony's matchers do: `^/assets|^/login` with `PUBLIC_ACCESS` before
   `^/assets/private` with `ROLE_ADMIN` is a critical shadow, where the first
   branch was read as the whole path and the pair went unreported. An anchor
   binds only the branch it is written in.
 * The `ValidRegex` messages ship in an English catalogue,
   `Resources/translations/validators.en.xlf`, of the `validators` domain:
   an application translates them as it translates the messages of
   Symfony's own constraints.
 * `regex:analyze` is given its two analyzers, routes then security, in place
   of an internal `php_regex.bridge_analyzer` tag and an `AnalyzerRegistry`
   that sorted them by priority; both are gone.
 * The bundle sets no container parameter: its configuration goes straight
   into its services, where 22 `php_regex.*` parameters (two of them read by
   nothing) let an application read and override it. Read the configuration
   with `debug:config php_regex`.
 * `ide` defaults to `null`, and the links of `regex:lint` then open the
   editor of `framework.ide` (`SYMFONY_IDE` by default), as FrameworkBundle's
   own pages do. The documented fallback never fired: the default was an
   environment placeholder, never empty, and FrameworkBundle sets
   `debug.file_link_format`, not `framework.ide`.
 * `regex:lint` reads `paths` and `exclude` from `%kernel.project_dir%`,
   whatever directory it runs from; the paths given on the command line are
   read from the working directory.
 * `regex:lint` stops with exit code 2 on a path that does not exist, as
   `regex lint` does, where it passed.
 * `regex:lint` runs the lint the Laravel package runs, and prints it as `regex lint`
   does: the steps and their progress bars on stderr, the banner and the
   report on stdout, and an error that stops the run as one line on stderr,
   `Error: ...`.
 * The console reports name the author and end on the request for a GitHub
   star under `-v` only.
 * `locale` names the `LC_CTYPE` locale `regex:lint` judges patterns
   under; the `php_regex.regex` service judges under the running PHP's.
 * `report_unmatched_ignores`, on by default, makes `regex:lint` report each
   `@regex-ignore` marker, or issue identifier it names, that silences
   nothing, as `regex.ignore.unmatched`.
 * `complexity.enabled`, off by default, makes `regex:lint` report the
   patterns whose complexity score reaches `complexity.threshold`, 1 or
   more, as `regex lint` does under `checks.complexity`; `analysis` is gone.
 * `optimizations` is nested as `checks.optimizations` of `regex.json`:
   `enabled` switches the suggestions of `regex:lint`, `min_savings` is the
   saving `--min-savings` defaults to, and `options` holds the optimizer
   switches that sat at its top level.
 * `regex:explain` explains a pattern, with `--format=console|html|json`
   as in the Laravel package and the CLI.
 * `regex:routes` and `regex:security` are listed by `bin/console list`,
   where they were hidden.
 * A route requirement is judged as the router compiles it: in a group
   named after the parameter, its own groups non-capturing, under `i` for
   a host parameter. `[{]` and `(a)(b)\2`, which break the route, are
   invalid. A requirement is read as the route holds it, sanitized once:
   `^^a` and `a$$` keep their second anchor, and its spaces stay.
 * The `regex:analyze --format=json` report is part of the backward
   compatibility promise, listed key by key in the JSON output reference: a
   section's `meta` and `debug` are `{label, value}` rows, a usage error is
   the error envelope, stage `usage`, and Unicode and slashes are written
   unescaped. The firewall finding labels its ReDoS severity `Severity`.
 * The `ValidRegex` constraint validates a pattern a user submits, with the
   bundle's `Regex` service: the library's message and hint as `{{ error }}`
   and `{{ hint }}`, and with `redos: true` a ReDoS severity from
   `redosThreshold` (`high`) up refused too. Needs `symfony/validator`.
   A pattern whose search is quadratic, as `/\s*$/`, ranks `medium`.
 * `regex:lint` shows the progress as the workers make it, in three steps
   (`[3/3] Suggesting optimizations`), counts the workers it started under
   `Processes`, and defaults to the logical CPUs the process may use, within a
   container's CPU quota. A worker that fails or exits stops it with exit code
   1, naming the files it was reading; JSON says stage `analyze`.
 * `regex:lint` leaves the files the PHP parser could not read, read with the
   tokenizer instead, out of the number of patterns found; its JSON report
   counts them in `stats.parser_fallbacks`.
 * A route requirement is linted as the route compiler matches it,
   `{^...$}sD` plus `u` under the `utf8` option; a security `path` as
   `{...}s` and a `host` as `{...}i`, without anchors. A requirement or a
   path starting with `/` is no delimited regex.
 * `regex:transpile` validates the pattern first and prints the JSON of
   `regex transpile`; `regex:lint` prints its machine reports under `--quiet`
   and a JSON failure as the error envelope, with its `stage`.
 * `regex:transpile --format` values are case-insensitive (`--format=JSON`),
   as in `regex transpile` and `regex:lint`.
 * A route requirement is linted as the route compiler reads it: anchors
   stripped, a top-level alternation grouped, `en|fr|de` as
   `#^(?:en|fr|de)$#`; a `#` in it picks another delimiter, kept as
   written; a trailing `\z` stays a strict end.
 * `regex:security` reads a block-style list of roles, methods or
   addresses in an `access_control` rule, where each item became a rule.
 * `regex:lint` reads the functions marked `#[RegexPattern]` (or PhpStorm's
   `#[Language('RegExp')]`) in the configured `paths`, with `exclude` where
   they are linted, and in the project's `vendor/` whatever `exclude` says: a
   call to one is read as a `preg_*()` call.
 * `regex:lint` reads `php_regex.extraction.interop` (every preset by
   default, and for `~`) and `php_regex.extraction.functions`, the shape of
   `extraction` in `regex.json`; a later configuration file's list replaces
   the earlier one. An unknown preset is an `InvalidConfigurationException`
   that names the preset it most likely means; an entry of either list that
   is no string is ignored with a warning naming its type.
 * `php_regex.extraction.interop` and `functions` take one name written
   without a list, and a `functions` spec the lint cannot read is ignored
   with a warning, `Malformed pattern function "x#a", ignored.`
 * `regex:routes` and `regex:analyze` read the routes in declaration order,
   as the router does, first match wins: two routes sharing some paths are
   an overlap whichever is declared first, the earlier one winning them, and
   a route is shadowed when an earlier one takes all its paths. A narrower
   route declared before a wider one is not reported. Two routes whose
   hosts part on letter case alone, `A.COM` and `a.com`, are counted among
   the pairs skipped: the router sorts the routes that name a host by the
   end of it, letter case included, and may try the later one first.
 * `regex:routes` and `regex:analyze` read the redirect of the trailing
   slash, as the framework's matcher sends it: a `GET` or `HEAD` request
   whose path differs from an earlier route's by a trailing slash alone
   goes to that route, and a later route never gets it, whatever its
   scheme. `/foo/` before `/foo`, or `/a/{x}/` before `/a/{x}`, is an
   overlap, or a shadow when the later route takes only `GET` and `HEAD`,
   where the pair was reported as no conflict. A later route whose paths
   the earlier one matches in part and redirects for the rest,
   `/blog{slash}` (`/?`) after `/blog`, is shadowed too. On another
   scheme, a later route that shares paths with the earlier one keeps them
   and loses the redirected ones: an overlap, or a pair skipped where the
   earlier route ends on a variable a value of which may end on the slash
   or be empty, `.+` or `[a-z]*`, whose redirect PCRE's order decides; the
   default `[^/]++`, or `\d+`, redirects whatever that order and is read.
   A requirement holding a lookaround, a boundary or an anchor reads the
   route around the variable, `(?<=e)a/` after `pre`, and counts as one
   that may end on the slash. Such a route matches a path ending on the slash as is, on its own
   schemes, or redirects it, as PCRE captured the value: a later route it
   matches only with that slash, `/{y<a//>}` after `/{x<a/?>}`, is shadowed
   only when the earlier route takes every scheme of it, and one for other
   methods than `GET` and `HEAD` on a path ending on the slash,
   `/files/{name}/` after `/files/{path<.+?>}`, is an overlap.
   A later route serves the path a redirect leads to when it matches it:
   one that matches every path of the earlier route, `/{path<.*>}` on
   `http` after `/admin` on `https`, loses none. Where it serves the path
   the shortest redirected one leads to but not every path of the earlier
   route, `/files/{path<[a-z/]+>}` on `http` after `/files/{name}` on
   `https`, the pair is skipped. A route with no variable is looked up by
   its path, every trailing slash of the request trimmed off, before any
   route tried with a regex, unless one of those the router sorts before
   it matches its path, the routes sorted by host first when one names a
   host, as the router's dumper reads them: `/admin` redirects `GET /admin//` too, shadowing `/{p<admin//>}`,
   `/admin/` takes `/admin//` as is, for any method on its own schemes,
   and `/` answers `GET //` with a 404; a route tried with a regex takes
   one slash at most. Such a route takes the requests of a route tried
   with a regex declared before it, `/admin/` those of `/{x<admin//>}`:
   the pair is read in the matcher's order, noted, and offered distinct
   paths, which a reorder would not give. A later route ending on a variable that may end on
   the slash, with no slash after it, `/{y<a|a/|b>}`, reads a path of its
   own ending on the slash for the slash: for `POST` it passes `/a/` on,
   which it does not lose, and a pair whose shortest shared path it, or
   the earlier route, passes on is skipped; a redirect leading to a path
   it reads for its slash still loses the request. Each such finding
   notes what the router does with the request: redirects it to the
   earlier route, matches it as is, or answers it with a 404. The report
   suggests paths that differ by more than the slash, never the reorder
   that only turns the redirect round.
 * `regex:routes` and `regex:analyze` call a route shadowed only when an
   earlier route takes every request of it, its methods (`GET` taking
   `HEAD`), its schemes and its host included, as the security analysis
   does. An earlier route whose requests are all among the later one's,
   narrower by method, scheme or host, is a carve-out and is not reported,
   as one strictly narrower by path is, as the security analysis reads
   them: a route for `HEAD` only
   before a route for `GET` on the same path, a route for `GET` before one
   for `GET` and `POST`, a route for `https` before one for any scheme and
   a route for a host before one for any host, which were reported as
   shadowed. Any other pair sharing a path is an overlap. The report no
   longer suggests merging two routes on the same paths that each keep
   some requests, nor moving first a later route that would then take
   every request of the earlier one, a duplicate or a route whose paths
   it matches or redirects to its own.
 * `regex:routes` and `regex:analyze` read a route for `GET` as taking the
   `HEAD` requests too, as Symfony's matchers send them: a route for `HEAD`
   only declared after a route for `GET` on its paths is shadowed, where the
   pair was set apart on its methods.
 * `regex:security` and `regex:analyze` read the security configuration the
   application runs with, as `debug:config security` shows it: every file
   format the kernel loads, every YAML shape, the parameters resolved, where
   a line scanner read the block style of `security.yaml` only and passed
   on the rest. `--config=<file>` reads that YAML file with `symfony/yaml`,
   now suggested. A configuration they cannot read is exit code 2, stage
   `config` in the JSON report of `regex:analyze`.
 * `regex:routes` and `regex:security` print the sections of `regex:analyze`,
   the same analyzers in the same layout; `-v` adds the counts of the
   analysis and why each entry left out was left out.
 * `regex:security` and `regex:analyze` skip a pair of `access_control` rules
   whose path the automata cannot read (a backreference), where they stopped
   on an uncaught exception; the commands catch the library's exceptions
   only, and any other error surfaces.
 * `regex:routes` runs the route conflict analysis of the toolkit, the one
   Laravel's `regex:routes` runs; its lines, colours, exit codes and JSON
   are unchanged, but for an example path or subject holding a console tag,
   such as `/<error>x`: the reports of `regex:routes`, `regex:analyze`,
   `regex:security` and `regex:validator` print it as written, where the
   console read the tag and left it out.
 * An error line takes the colours of the error output, not those of the
   standard output: `bin/console regex:explain … 2>errors.log` on a
   terminal leaves the file free of escape sequences.
 * An option given from code, through an `ArrayInput`, is read as the
   command line gives it: a number as its digits (`'--jobs' => 4`, which
   was refused), a single value of an option that takes several as a list
   of one (`'--exclude' => 'vendor'`, which was ignored). A list where one
   value goes, or a boolean, is a usage error naming the option, exit code
   2, where it was ignored: `The "--format" option takes a string, array
   given.`
 * Under `-q`, `regex:explain`, `regex:compare` and `regex:transpile` say
   why they failed in one `Error:` line on the error output, as `regex`
   does: the run exited 1 without a word.
 * Under `-q`, `regex:analyze`, `regex:routes`, `regex:security`,
   `regex:validator` and `regex:lint` say why they failed in one
   `Error:` line on the error output (`Error: 2 issues found.`, the option
   or setting refused), where the run exited without a word.
 * An argument given from code is read as the command line gives it too:
   a number as its digits (`'pattern' => 5`, which was refused), a single
   path of `regex:lint` as a list of one (`'paths' => 'src'`, which linted
   the configured paths instead); a path of `regex:lint` or a class of
   `regex:validator` that is no string or number is a usage error naming
   the argument, where it was left out. A flag given from code takes `true` or `false`; any
   other value is a usage error, `The "--no-routes" option takes a
   boolean, string given.`, where `'false'` set it. `regex:routes` reads
   its flags so too. The flags of the application, `--verbose` among them,
   are Symfony's to read.
 * The progress bar of `regex:analyze` is drawn as the error output it is
   written to takes colour: a terminal there draws it with the standard
   output piped, and a file there gets none.
 * `regex:analyze`, `regex:security`, `regex:validator` and `regex:routes`
   write an error that stops them to stderr, as `regex:explain` and
   `regex:lint` do, where they wrote it among the report on stdout; the
   exit code stays 2, and under `--format=json` the envelope is still the
   only thing on stdout.
