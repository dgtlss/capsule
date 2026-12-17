#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

# This library intentionally ignores composer.lock; keep installs local.
# Composer requires an explicit opt-in to run as root in a cloud container.
if [[ "$(id -u)" == 0 ]]; then
    export COMPOSER_ALLOW_SUPERUSER=1
fi

# Resolve the current branch instead of reusing an ignored lock from another branch.
composer update --no-interaction --prefer-dist --no-progress
composer check-platform-reqs
