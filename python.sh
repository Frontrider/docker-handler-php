#!/bin/sh
#
# Set up local test dependencies:
#   - Python virtualenv with udocker for the udocker integration test
#   - Composer/PHPUnit dependencies
#   - build/ directory for JUnit and TestDox reports
#
# udocker is not vendored into this project; this only installs the host tool
# into the local virtualenv so the tests can find it.

set -eu

ROOT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
cd "$ROOT_DIR"

if [ -z "${PYTHON_BIN:-}" ]; then
    if command -v python3 >/dev/null 2>&1; then
        PYTHON_BIN=python3
    elif command -v python >/dev/null 2>&1; then
        PYTHON_BIN=python
    else
        echo "python.sh: neither python3 nor python is available" >&2
        exit 1
    fi
fi

if [ ! -x "$ROOT_DIR/venv/bin/python" ]; then
    echo "python.sh: creating venv"
    rm -rf "$ROOT_DIR/venv"
    "$PYTHON_BIN" -m venv "$ROOT_DIR/venv"
fi

# Activate the virtualenv for this script. When this file is sourced
# (`. ./python.sh`), the activation also remains in the calling shell.
# shellcheck disable=SC1091
. "$ROOT_DIR/venv/bin/activate"

echo "python.sh: installing Python test dependencies"
python -m pip install --upgrade pip
pip install --upgrade udocker

if [ "${SKIP_UDOCKER_INSTALL:-0}" != "1" ]; then
    echo "python.sh: installing udocker runtime files"
    udocker install
fi

echo "python.sh: installing PHP test dependencies"
if [ -f "$ROOT_DIR/composer.phar" ] && command -v php >/dev/null 2>&1; then
    php "$ROOT_DIR/composer.phar" install --no-interaction
elif command -v composer >/dev/null 2>&1; then
    composer install --no-interaction
else
    echo "python.sh: neither php+composer.phar nor composer is available" >&2
    exit 1
fi

mkdir -p "$ROOT_DIR/build"

echo
echo "Test dependencies are ready; the venv is active for this process."
echo "To activate it in your current shell, run:"
echo
echo "  . \"$ROOT_DIR/venv/bin/activate\""
echo
echo "Run tests:"
echo
echo "  php vendor/bin/phpunit"
echo
echo "For the real udocker integration test:"
echo
echo "  DOCKER_HANDLER_UDOCKER_INTEGRATION=1 php vendor/bin/phpunit --filter UdockerIntegrationTest"
