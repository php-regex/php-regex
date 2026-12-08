# PHPRegex in a Laravel application

A stock Laravel application with `php-regex/php-regex` installed from this
checkout through a Composer path repository: what runs here is the code of
the repository, never a released version. Package discovery registers the
service provider and the `Regex` facade; nothing else is configured.

The [Laravel guide](https://php-regex.com/guides/laravel/) documents the
integration; this application is the smallest place to see it run.

## What to look at

- **[routes/web.php](routes/web.php)**
  - `GET /regex-demo` validates two patterns through the `Regex` facade and
    returns the verdicts as JSON: a valid date pattern, and a broken one with
    the error the library reports.
  - `GET /regex-demo/slug/{slug}` carries a `where()` constraint, itself a
    regex: the material `regex:routes` and `regex:lint` read.
- **[tests/Feature/RegexBridgeTest.php](tests/Feature/RegexBridgeTest.php)**
  boots the application and checks the facade, the five artisan commands, the
  demo endpoint and the route constraint.

## Running it

From the repository root, on PHP 8.4 or later (the lock file resolves
Symfony 8 components and PHPUnit 13, which need it):

```bash
composer install -d demo/laravel
cp -n demo/laravel/.env.example demo/laravel/.env
php demo/laravel/artisan key:generate
```

Then, from `demo/laravel`:

```bash
# The test suite
vendor/bin/phpunit

# The demo endpoint
php artisan serve
curl http://127.0.0.1:8000/regex-demo
```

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
```

`php artisan help regex:lint` lists the options of a command, and the
[Laravel guide](https://php-regex.com/guides/laravel/#commands) documents
them all.
