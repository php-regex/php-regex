# PHPRegex in Symfony applications

One Symfony application per release line the bundle supports, each created
from `symfony/skeleton`, with `php-regex/php-regex` installed from this
checkout through a Composer path repository: what runs here is the code of
the repository, never a released version.

| Folder         | Symfony | PHP          |
|----------------|---------|--------------|
| [6.4/](6.4/)   | 6.4 LTS | 8.1 or later |
| [7.4/](7.4/)   | 7.4 LTS | 8.2 or later |
| [8.2/](8.2/)   | 8.2     | 8.4 or later |

Each lock is resolved for the lowest PHP of its line (`config.platform.php`
in `composer.json`, which the folder's `.php-version` repeats for the Symfony
CLI), so it installs on that PHP and on the later ones the release supports,
whatever PHP runs `composer update`. The demo code and its tests are the same
in every folder.

The [Symfony guide](https://php-regex.com/guides/symfony/) documents the
integration; these applications are the smallest place to see it run.

## What to look at

The same files in every folder; the links point at [8.2/](8.2/).

- **[config/bundles.php](8.2/config/bundles.php)** enables the bundle, and
  **[config/packages/php_regex.yaml](8.2/config/packages/php_regex.yaml)**
  turns on the ReDoS analysis and the complexity report for `regex:lint`.
- **[src/Controller/RegexDemoController.php](8.2/src/Controller/RegexDemoController.php)**
  - `GET /regex-demo` takes the `Regex` service by autowiring, validates
    three patterns and returns the verdicts as JSON: two valid patterns, and
    a broken one with the error the library reports.
  - `GET /slug/{slug}` carries a route requirement, itself a regex: the
    material `regex:routes` and `regex:lint` read.
- **[tests/RegexBridgeTest.php](8.2/tests/RegexBridgeTest.php)** boots the
  real kernel and checks the service, the eight console commands, the demo
  endpoint and the route requirement.

## Running one

From the repository root, on the PHP of the folder or a later one:

```bash
composer install -d demo/symfony/6.4
```

Then, from `demo/symfony/6.4`:

```bash
# The test suite
vendor/bin/phpunit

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
# (these applications have none: install symfony/security-bundle to try it)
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

## Trying another release

A folder is a whole application. A new minor release is a copy of the
nearest folder, its constraints moved and resolved again:

```bash
cp -R demo/symfony/8.2 demo/symfony/8.3
rm -rf demo/symfony/8.3/vendor demo/symfony/8.3/var
# In demo/symfony/8.3/composer.json, every "8.2.*" becomes "8.3.*"
# (require, require-dev and extra.symfony.require).
composer update -d demo/symfony/8.3
```

A new major starts from its own `symfony/skeleton` instead, and takes the
bundle line of `config/bundles.php`, `config/packages/php_regex.yaml`, the
controller and the test of the newest folder.

CI finds the new folder by itself and runs its tests on the PHP its
`config.platform.php` names.
