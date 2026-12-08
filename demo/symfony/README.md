# PHPRegex in a Symfony application

A Symfony application created from `symfony/skeleton`, with
`php-regex/php-regex` installed from this checkout through a Composer path
repository: what runs here is the code of the repository, never a released
version. The bundle is enabled in [config/bundles.php](config/bundles.php)
and configured in
[config/packages/php_regex.yaml](config/packages/php_regex.yaml).

The [Symfony guide](https://php-regex.com/guides/symfony/) documents the
integration; this application is the smallest place to see it run.

## What to look at

- **[src/Controller/RegexDemoController.php](src/Controller/RegexDemoController.php)**
  - `GET /regex-demo` takes the `Regex` service by autowiring, validates
    three patterns and returns the verdicts as JSON: two valid patterns, and
    a broken one with the error the library reports.
  - `GET /slug/{slug}` carries a route requirement, itself a regex: the
    material `regex:routes` and `regex:lint` read.
- **[config/packages/php_regex.yaml](config/packages/php_regex.yaml)** turns
  on the ReDoS analysis and the complexity report for `regex:lint`.
- **[tests/RegexBridgeTest.php](tests/RegexBridgeTest.php)** boots the real
  kernel and checks the service, the eight console commands, the demo
  endpoint and the route requirement.

## Running it

From the repository root, on PHP 8.4 or later:

```bash
composer install -d demo/symfony
```

Then, from `demo/symfony`:

```bash
# The test suite
bin/phpunit

# The demo endpoint
php -S 127.0.0.1:8000 -t public
curl http://127.0.0.1:8000/regex-demo
```

## The console commands

```bash
# Lint the patterns of src/, the route requirements and the Regex constraints
bin/console regex:lint

# Routes that shadow or overlap one another
bin/console regex:routes

# The access_control rules and the firewall patterns of a security config
# (this application has none: install symfony/security-bundle to try it)
bin/console regex:security

# The Regex constraints of validated classes (needs symfony/validator)
bin/console regex:validator

# The three analyzers above, in one report
bin/console regex:analyze

# Explain a pattern in plain English
bin/console regex:explain '/^[a-z0-9]+(?:-[a-z0-9]+)*$/'

# Can two patterns match the same string?
bin/console regex:compare '/[a-z0-9-]+/' '/new/'

# The same pattern for JavaScript, an HTML pattern attribute or Python
bin/console regex:transpile '/(?<year>\d{4})-(?<month>\d{2})/' --dialect=js
```

`bin/console help regex:lint` lists the options of a command, and the
[Symfony guide](https://php-regex.com/guides/symfony/#commands) documents
them all.
