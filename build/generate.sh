#!/usr/bin/env bash
#
# Generates the PHP 7.4 twin of src/Parser under build/php74. Meant to run
# under PHP 8.x (the toolchain needs modern syntax); the verification gates
# run separately, under a real PHP 7.4.
set -euo pipefail
cd "$(dirname "$0")/.."

# Rector drops what stands before a match expression it turns into a
# switch inside a binary operation ($a && match, 'x'.match) or a compound
# assignment ($s .= match): the source writes such a match to a variable
# first
if grep -rnE '(\.|&&|\|\||\?\?) ?match \(|(\.|\+|-|\*|/|\?\?|\|)= ?match \(' src/Parser --include='*.php'; then
	echo 'generate.sh: a match expression inside a binary operation or a compound assignment, which Rector downgrades wrong' >&2
	exit 1
fi

rm -rf build/php74
mkdir -p build/php74
cp -R src/Parser build/php74/Parser

tools/rector/vendor/bin/rector process build/php74/Parser \
	--config build/rector-downgrade.php --no-progress-bar --no-diffs

# what the downgrade writes that the source does not mean: loose switches
# from strict matches, a fall-through where a match throws, properties in
# another order
# the order the original declares its properties in, which the downgrade
# loses when it unfolds a promoting constructor
php build/property-order.php build/php74/property-order.json
TWIN_PROPERTY_ORDER=build/php74/property-order.json tools/rector/vendor/bin/rector process build/php74/Parser \
	--config build/rector-post.php --no-progress-bar --no-diffs --clear-cache
rm build/php74/property-order.json

# mixed and the other types PHP 7.4 cannot declare, which the downgrade
# drops without a tag, written back as PHPDoc from the original signatures
php build/restore-docblock-types.php

php build/emit-enum-factories.php
php build/rewrite-enum-calls.php
php build/hoist-enum-consts.php
php build/patch-twin-cache.php

# the two signatures Rector mangles, by hand
perl -i -pe 's/bool \$changed, \?\s*$/bool \$changed, ?FormatRefusal/' \
	build/php74/Parser/Printer/FormatResult.php
perl -i -pe 's/\?final \$category/?ValidationErrorCategory \$category/; s/\?final \$errorCode/?ErrorCode \$errorCode/' \
	build/php74/Parser/Validation/ValidationResult.php

# the usort() each usort() of the twin calls (rector/StableSortRector.php)
cat > build/php74/Parser/StableSort.php <<'STABLESORT'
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

namespace PHPRegex\Parser;

/**
 * usort() as PHP 8.0 sorts: the items the comparator ties keep their order,
 * which PHP 7.4 does not keep.
 *
 * @internal
 */
final class StableSort
{
    /**
     * @template T
     *
     * @param array<T>            $array
     * @param callable(T, T): int $compare
     *
     * @param-out list<T> $array
     */
    public static function usort(array &$array, callable $compare): bool
    {
        $items = [];
        foreach (array_values($array) as $place => $item) {
            $items[] = [$item, $place];
        }

        usort($items, static function (array $a, array $b) use ($compare): int {
            return $compare($a[0], $b[0]) ?: $a[1] <=> $b[1];
        });

        $array = [];
        foreach ($items as [$item]) {
            $array[] = $item;
        }

        return true;
    }
}
STABLESORT

# WeakMap is PHP 8.0: the analyses key their per-node caches with it, and
# SplObjectStorage gives the same array access on 7.4
grep -rl 'WeakMap' build/php74 --include='*.php' \
	| xargs -r -n1 perl -i -pe 's/\\WeakMap\b/\\SplObjectStorage/g' || true

# @readonly docblocks lie in the twin (properties are plain now); the @ is
# escaped so perl does not interpolate an array out of the pattern. Before
# the style pass, which drops the docblocks this leaves empty.
find build/php74 -name '*.php' -exec perl -i -ne 'print unless /^\s*\* \@readonly\s*$/' {} +

# style the shipped tree here, not as a gate: what gets verified is what
# gets published. The twin has its own rules (build/php-cs-fixer-twin.php):
# the repository's migrate to PHP 8.2. A style pass that fails stops the
# build.
tools/php-cs-fixer/vendor/bin/php-cs-fixer fix build/php74 \
	--config build/php-cs-fixer-twin.php --path-mode=override --quiet

# $object::class and 0o octal literals, PHP 8.0 and 8.1 syntax the downgrade
# rewrites, are left to the PHP 7.4 lint of the verification, which refuses
# both: no text rewrite here can tell them from a string that spells them.

# nothing PHP 7.4 cannot load is left: no WeakMap, no relative PHPRegex\
# type in a namespaced file
if grep -rnE 'WeakMap|[(,] *\??PHPRegex\\' build/php74 --include='*.php'; then
	echo 'generate.sh: a PHP 8.0 class or a relative type is left in the twin' >&2
	exit 1
fi

# every file compiles on the PHP that generates it: an enum case the twin
# calls, GroupType::Capturing(), is no constant expression, and one left in
# a parameter or property default, a static variable or a constant that is
# not a private list compiles on no PHP at all
if ! find build/php74 -name '*.php' -print0 \
	| xargs -0 -n1 -P8 php -d display_errors=stderr -l > /dev/null; then
	echo 'generate.sh: a file of the twin does not compile' >&2
	exit 1
fi

# the twin is a package laid out like any other: code under src/, the
# repo furniture the split carries (readme with its art, license,
# changelog, schema, git attributes and workflows, IDE meta) at the root
mv build/php74/Parser build/php74/src
for rootFile in .github .gitattributes .phpstorm.meta.php README.md ast.schema.json art LICENSE CHANGELOG.md; do
	if [ -e "build/php74/src/$rootFile" ]; then
		mv "build/php74/src/$rootFile" "build/php74/$rootFile"
	fi
done

# the changelog is the parser's, with what only the twin changes
# (php74-changelog.md) at the head of the release it ships in
php -r '
	$changelog = file_get_contents("build/php74/CHANGELOG.md");
	$entries = file_get_contents("build/php74-changelog.md");
	if (false === $changelog || false === $entries) {
		fwrite(STDERR, "generate.sh: cannot read the changelog or the twin entries\n");
		exit(1);
	}

	$heading = strpos($changelog, "\n---\n\n");
	if (false === $heading) {
		fwrite(STDERR, "generate.sh: the changelog has no release heading for the twin entries\n");
		exit(1);
	}

	$at = $heading + 6;
	if (false === file_put_contents("build/php74/CHANGELOG.md", substr($changelog, 0, $at).$entries.substr($changelog, $at))) {
		fwrite(STDERR, "generate.sh: cannot write the twin changelog\n");
		exit(1);
	}
'

# the split fragment's manifest goes with it; what it says that matters
# lands in the twin's own manifest below
rm -f build/php74/src/composer.json

# the same composer manifest the mirror repository publishes, so
# consumers install it exactly as CI tested it
cat > build/php74/composer.json <<'MANIFEST'
{
	"name": "php-regex/regex-parser-php74",
	"description": "The PHPRegex parser built to run on hosts PHP 7.4-8.0. On PHP 8.1+, install php-regex/regex-parser instead.",
	"license": "MIT",
	"type": "library",
	"keywords": [
		"regex",
		"pcre",
		"pcre2",
		"parser",
		"ast",
		"lexer",
		"validation"
	],
	"homepage": "https://github.com/php-regex/regex-parser-php74",
	"support": {
		"issues": "https://github.com/php-regex/regex-parser-php74/issues",
		"source": "https://github.com/php-regex/regex-parser-php74",
		"docs": "https://php-regex.com/reference/api/"
	},
	"funding": [
		{
			"type": "github",
			"url": "https://github.com/sponsors/yoeunes"
		}
	],
	"authors": [
		{
			"name": "Younes ENNAJI",
			"email": "younes.ennaji.pro@gmail.com",
			"homepage": "https://www.linkedin.com/in/yoeunes/",
			"role": "Developer"
		}
	],
	"require": {
		"php": "^7.4 || ^8.0",
		"symfony/polyfill-php80": "^1.31",
		"symfony/polyfill-php81": "^1.31",
		"symfony/polyfill-mbstring": "^1.31"
	},
	"suggest": {
		"ext-intl": "To resolve \\N{name} escapes by Unicode name.",
		"psr/cache": "To share the AST cache through a PSR-6 pool.",
		"psr/simple-cache": "To share the AST cache through a PSR-16 cache."
	},
	"autoload": {
		"psr-4": {
			"PHPRegex\\Parser\\": "src/"
		}
	},
	"extra": {
		"branch-alias": {
			"dev-2.x": "2.x-dev"
		}
	},
	"config": {
		"allow-plugins": false
	}
}
MANIFEST

echo "twin generated: $(find build/php74/src -name '*.php' | wc -l | tr -d ' ') files under src/, $(ls build/php74 | grep -v src | wc -l | tr -d ' ') root entries"
