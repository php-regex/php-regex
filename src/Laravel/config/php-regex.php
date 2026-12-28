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

use PHPRegex\Toolkit\Regex;

return [
    /*
    |--------------------------------------------------------------------------
    | Maximum Pattern Length
    |--------------------------------------------------------------------------
    |
    | The maximum allowed length for a regex pattern string to parse.
    | This helps prevent denial of service attacks with extremely long patterns.
    |
    */
    'max_pattern_length' => Regex::DEFAULT_MAX_PATTERN_LENGTH,

    /*
    |--------------------------------------------------------------------------
    | Maximum Lookbehind Length
    |--------------------------------------------------------------------------
    |
    | The maximum length of a variable-length lookbehind, such as
    | (?<=a{1,300}). A fixed-length lookbehind is only limited by PCRE's own
    | ceiling of 65535 characters.
    |
    */
    'max_lookbehind_length' => Regex::DEFAULT_MAX_LOOKBEHIND_LENGTH,

    /*
    |--------------------------------------------------------------------------
    | Runtime PCRE Validation
    |--------------------------------------------------------------------------
    |
    | Whether the Regex service also compiles every pattern with the running
    | PHP (preg_match compile check), on top of its own validation. Off by
    | default: it compiles each pattern twice. regex:lint never does it: it
    | judges for php_version / pcre_version below.
    |
    */
    'runtime_pcre_validation' => false,

    /*
    |--------------------------------------------------------------------------
    | Target PHP, PCRE2 and locale
    |--------------------------------------------------------------------------
    |
    | The PHP version ("8.2", "8.2.4" or 80200), the PCRE2 release ("10.42")
    | and the LC_CTYPE locale ("tr_TR.UTF-8") regex:lint judges patterns for.
    | A single version is judged alone. A Composer constraint (">=8.1",
    | "^8.1 <8.7") is judged from its lowest PHP, then at every later PHP it
    | allows where a pattern can be refused or read otherwise.
    | Left null, the PHP version is the lowest one composer.json allows
    | (base_path('composer.json')), else the running PHP; the PCRE2 release
    | is the one composer.json pins in config.platform.lib-pcre, else the
    | running PCRE2 when the PHP judged is the running PHP's minor version,
    | else the one that PHP bundles; and the locale is the one of the PHP
    | running the command. The locale's character tables decide the size of
    | some classes. The Regex service always judges for the running PHP,
    | under its locale: it is the one the application runs on.
    |
    */
    'php_version' => null,

    'pcre_version' => null,

    'locale' => null,

    /*
    |--------------------------------------------------------------------------
    | Cache Configuration
    |--------------------------------------------------------------------------
    |
    | Cache configuration for storing parsed regex patterns.
    |
    | Supported options:
    | - store: Laravel cache store name (e.g., 'file', 'redis', 'memcached')
    | - directory: Filesystem directory for caching (used if store is null)
    | - prefix: Cache key prefix
    |
    */
    'cache' => [
        'store' => null,
        'directory' => '{storage_path}/framework/cache/php-regex',
        'prefix' => 'regex_',
    ],

    /*
    |--------------------------------------------------------------------------
    | ReDoS Analysis
    |--------------------------------------------------------------------------
    |
    | Configuration for ReDoS (Regular Expression Denial of Service)
    | vulnerability analysis.
    |
    */
    'redos' => [
        /*
        | Enable ReDoS vulnerability analysis. Disabled by default for
        | performance; enable explicitly when needed.
        */
        'enabled' => false,

        /*
        | Minimum ReDoS severity to report: low, medium, high or critical, in
        | any case. Another value stops regex:lint with an error.
        */
        'threshold' => 'high',

        /*
        | Patterns, fragments or full regexes to skip in the risk analysis.
        */
        'ignored_patterns' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Complexity
    |--------------------------------------------------------------------------
    |
    | The complexity report of regex:lint, as regex.json's
    | "checks.complexity".
    |
    */
    'complexity' => [
        /*
        | Whether regex:lint reports the patterns whose complexity score
        | reaches the threshold below. Setting the threshold does not switch
        | it on.
        */
        'enabled' => false,

        /*
        | Complexity score from which regex:lint reports a pattern: the
        | complexityScore of Regex::validate(). An integer of at least 1.
        */
        'threshold' => 50,
    ],

    /*
    |--------------------------------------------------------------------------
    | Automata Settings
    |--------------------------------------------------------------------------
    |
    | The algorithms regex:compare uses unless its options say otherwise.
    |
    */
    'automata' => [
        /*
        | DFA minimization strategy for automata comparisons.
        | Options: hopcroft, moore
        */
        'minimization_algorithm' => 'hopcroft',

        /*
        | NFA determinization strategy for automata comparisons.
        | Options: subset, subset_indexed
        */
        'determinization_algorithm' => 'subset_indexed',
    ],

    /*
    |--------------------------------------------------------------------------
    | Optimizations
    |--------------------------------------------------------------------------
    |
    | The optimization suggestions of regex:lint, as regex.json's
    | "checks.optimizations".
    |
    */
    'optimizations' => [
        /*
        | Whether regex:lint suggests optimizations. Setting min_savings or
        | options does not switch them on.
        */
        'enabled' => true,

        /*
        | Characters a rewrite must save to be suggested, unless
        | --min-savings says otherwise. An integer of at least 1.
        */
        'min_savings' => 1,

        /*
        | What the optimizer may rewrite.
        */
        'options' => [
            /*
            | Optimize digit character classes (e.g., [0-9] -> \d).
            */
            'digits' => true,

            /*
            | Allow range merging inside character classes.
            */
            'ranges' => true,

            /*
            | Sort and merge the members of a character class into ranges, each
            | written once. A class whose members would only move, that sorted
            | would be longer, or as long with a range between punctuation
            | marks it did not have, or that holds a range that looks like a
            | slip, such as A-z, stays as written.
            */
            'canonicalize_char_classes' => true,

            /*
            | Enable auto-possessive quantifier optimizations.
            */
            'possessive' => false,

            /*
            | Enable alternation factorization optimizations.
            */
            'factorize' => false,

            /*
            | Minimum repeated quantifier count before collapsing (e.g., aaaa
            | -> a{4}).
            */
            'min_quantifier_count' => 4,

            /*
            | Suggest only the rewrites the automata prove to match the same
            | subjects.
            */
            'verify_with_automata' => true,

            /*
            | Take out what says nothing: a member of a class the others hold,
            | the brackets around one letter, digit or type, an i no letter
            | reads, a backslash no one needs, an item written before its own
            | repeat, a group that holds nothing together; branches of one
            | character each become a class.
            */
            'simplify' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Extractor
    |--------------------------------------------------------------------------
    |
    | A class, or a binding of the container, implementing
    | PHPRegex\Linter\Extraction\ExtractorInterface: regex:lint reads the
    | patterns of the PHP files with it, and "extraction" below is unused.
    | null reads them with the package's own extractor.
    |
    */
    'extractor' => null,

    /*
    |--------------------------------------------------------------------------
    | Extraction
    |--------------------------------------------------------------------------
    |
    | Which calls regex:lint reads patterns from, beyond the native preg_*
    | functions, RegexIterator and filter_var(). The shape of regex.json's
    | "extraction"; this package does not read regex.json.
    |
    */
    'extraction' => [
        /*
        | Libraries whose calls carry a regex pattern, by package slug:
        | composer-pcre, nette-utils, spatie-regex, illuminate-support,
        | phpunit, webmozart-assert, beberlei-assert, symfony-validator.
        | null reads every preset, those a later release adds included; a
        | list reads exactly the presets it names, [] the native calls only.
        | An unknown name stops regex:lint, naming the preset it most
        | likely means.
        */
        'interop' => null,

        /*
        | Project helpers carrying a pattern, as "function" or
        | "Some\Class::method". Append "#<index>" when the pattern is not the
        | first argument, and "#<index>:keys" when that argument is an array
        | whose keys hold the patterns. A call may pass the pattern by name as
        | pattern:, patterns: or regex:; append "$<name>" to read it under
        | the helper's own parameter name instead: "App\grep#1$expression".
        */
        'functions' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scan Paths
    |--------------------------------------------------------------------------
    |
    | Directories to scan for regex patterns.
    |
    */
    'paths' => ['app'],

    /*
    |--------------------------------------------------------------------------
    | Exclude Paths
    |--------------------------------------------------------------------------
    |
    | Directories regex:lint does not scan.
    |
    */
    'exclude' => ['vendor', 'node_modules', 'storage'],

    /*
    |--------------------------------------------------------------------------
    | Vendor Paths
    |--------------------------------------------------------------------------
    |
    | Directories read for the patterns a dependency declares, beside the
    | scan paths. The application's vendor/ directory by default; an empty
    | list reads none, and the functions marked #[RegexPattern] are read
    | from the scan paths alone.
    |
    */
    'vendor_paths' => null,

    /*
    |--------------------------------------------------------------------------
    | Unmatched Inline Ignores
    |--------------------------------------------------------------------------
    |
    | Whether regex:lint reports as regex.ignore.unmatched each @regex-ignore
    | marker, or issue identifier it names, that silences nothing.
    |
    */
    'report_unmatched_ignores' => true,

    /*
    |--------------------------------------------------------------------------
    | IDE Integration
    |--------------------------------------------------------------------------
    |
    | IDE shorthand (vscode, phpstorm, etc.) or custom URL template for
    | clickable links.
    |
    | Examples:
    | - 'vscode'
    | - 'phpstorm'
    | - 'phpstorm://open?file=%file%&line=%line%&column=%column%'
    |
    */
    'ide' => env('PHP_REGEX_IDE', env('APP_EDITOR', null)),
];
