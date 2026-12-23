#!/usr/bin/env bash
# Runs the end-to-end API tests against a throw-away database (see tests/run-integration.php).
#
#   DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD= tests/run-integration.sh
set -euo pipefail
cd "$(dirname "$0")/.."
exec php tests/run-integration.php
