# PHPRegex in Laravel applications

One Laravel application per major release the package supports, each
created from `laravel/laravel`, with `php-regex/php-regex` installed from
this checkout through a Composer path repository: what runs here is the code
of the repository, never a released version. Package discovery registers the
service provider and the `Regex` facade; nothing else is configured.

| Folder       | Laravel | PHP          |
|--------------|---------|--------------|
| [10/](10/)   | 10      | 8.1 or later |
| [11/](11/)   | 11      | 8.2 or later |
| [12/](12/)   | 12      | 8.2 or later |
| [13/](13/)   | 13      | 8.3 or later |

Each lock is resolved for the lowest PHP of its release (`config.platform.php`
in `composer.json`, which the folder's `.php-version` repeats for the Symfony
CLI), so it installs on that PHP and on the later ones the release supports,
whatever PHP runs `composer update`. The demo code and its tests are the same
in every folder.

Laravel 10 and 11 carry security advisories that no release of theirs fixes,
and Composer refuses to resolve an affected version by default: the
`composer.json` of those two folders sets `config.audit.block-insecure` to
`false`, as an application that has to stay on them would, so the package
can be tried there.

Each application keeps what its own files, its tests and the commands of
this page use, and leaves the skeleton's other tools out: Pint, Sail and
Pail, and on Laravel 10 Ignition and Guzzle. Tinker stays, to try the facade
by hand; Mockery stays on Laravel 10 to 12, where `$this->artisan()` in a
test needs it.

The [Laravel guide](https://php-regex.com/guides/laravel/) documents the
integration; these applications are the smallest place to see it run.

## What to look at

The same files in every folder; the links point at [13/](13/).

- **[routes/web.php](13/routes/web.php)**
  - `GET /regex-demo` validates two patterns through the `Regex` facade and
    returns the verdicts as JSON: a valid date pattern, and a broken one with
    the error the library reports.
  - `GET /regex-demo/slug/{slug}` carries a `where()` constraint, itself a
    regex: the material `regex:routes` and `regex:lint` read.
- **[tests/Feature/RegexBridgeTest.php](13/tests/Feature/RegexBridgeTest.php)**
  boots the application and checks the facade, the five artisan commands, the
  demo endpoint and the route constraint.

## Running one

From the repository root, on the PHP of the folder or a later one:

```bash
composer install -d demo/laravel/10
cp -n demo/laravel/10/.env.example demo/laravel/10/.env
php demo/laravel/10/artisan key:generate
```

Then, from `demo/laravel/10`:

```bash
# The test suite
vendor/bin/phpunit

# The demo endpoint
php artisan serve
curl http://127.0.0.1:8000/regex-demo
```

Laravel 11 and later keep the sessions in an SQLite database: before
`php artisan serve` there, `php artisan migrate --force` creates it. The test
suite needs none.

## The artisan commands

```bash
# Lint the patterns of app/, the route constraints and the validation rules
php artisan regex:lint

# List the routes that carry a regex constraint, and validate each constraint
php artisan regex:routes --show-constraints --validate

# Explain a pattern in plain English
php artisan regex:explain '/^[a-z0-9]+(?:-[a-z0-9]+)*$/'

# Can two patterns match the same string?
php artisan regex:compare '/[a-z0-9-]+/' '/new/'

# The same pattern for JavaScript, an HTML pattern attribute or Python
php artisan regex:transpile '/(?<year>\d{4})-(?<month>\d{2})/' --dialect=js

# The facade by hand, in Tinker
php artisan tinker --execute="echo Regex::validate('/^(unclosed\$/')->error;"
```

`php artisan help regex:lint` lists the options of a command, and the
[Laravel guide](https://php-regex.com/guides/laravel/#commands) documents
them all.

## Trying another release

A folder is a whole application, created from the skeleton of its release.
A new major starts from its own skeleton, and takes the demo from the
newest folder:

```bash
composer create-project laravel/laravel:^14 demo/laravel/14 --no-install --no-scripts
cp demo/laravel/13/routes/web.php demo/laravel/14/routes/web.php
cp demo/laravel/13/tests/Feature/RegexBridgeTest.php demo/laravel/14/tests/Feature/
# In demo/laravel/14/composer.json, copy the repositories, minimum-stability
# and prefer-stable entries of demo/laravel/13/composer.json, and set
# config.platform.php, and .php-version, to the lowest PHP Laravel 14
# supports. Then:
composer require -d demo/laravel/14 php-regex/php-regex:2.x-dev
```

CI finds the new folder by itself and runs its tests on the PHP its
`config.platform.php` names.
