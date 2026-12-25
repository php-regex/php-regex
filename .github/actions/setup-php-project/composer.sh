#!/usr/bin/env bash
#
# This file is part of the PHPRegex package.
#
# (c) Younes ENNAJI <younes.ennaji.pro@gmail.com>
#
# For the full copyright and license information, please view the LICENSE
# file that was distributed with this source code.
#
# Runs a Composer command, and runs it again when GitHub refuses an archive
# with HTTP 429, one minute then two after the refusal: Composer keeps what it
# downloaded before it. Any other failure is the answer.
#
# Usage:
#   bash .github/actions/setup-php-project/composer.sh <command> [<option>...]
set -uo pipefail

said=$(mktemp)
trap 'rm -f "$said"' EXIT

for pause in 60 120 0; do
    composer "$@" 2>&1 | tee "$said"
    code=${PIPESTATUS[0]}
    if [ "$code" -eq 0 ] || [ "$pause" -eq 0 ] || ! grep -Eq 'HTTP/[0-9.]+ 429' "$said"; then
        exit "$code"
    fi

    echo "GitHub refused an archive: Composer runs again in $pause seconds."
    sleep "$pause"
done
