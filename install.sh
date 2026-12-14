#!/bin/sh
set -eu
cd "$(dirname "$0")"
composer install --no-dev --prefer-dist --optimize-autoloader
composer check-platform-reqs --no-dev
php check-excel.php
