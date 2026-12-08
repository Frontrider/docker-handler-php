#!/bin/sh
#
# Run a command inside the sandbox built from sandbox/Dockerfile.
#
# This script works both from the project root and from inside sandbox/.
# If it is already running inside the sandbox, it executes the command
# directly instead of trying to start Docker again.
#
# Examples:
#   sh run-sandbox.sh php -v
#   sh run-sandbox.sh php vendor/bin/phpunit
#   sh run-sandbox.sh composer install
#   sh run-sandbox.sh udocker version
#   sh run-sandbox.sh                     # interactive shell

set -eu

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)

# Support both <root>/run-sandbox.sh and <root>/sandbox/run-sandbox.sh.
if [ -f "$SCRIPT_DIR/sandbox/Dockerfile" ]; then
    ROOT_DIR=$SCRIPT_DIR
    SANDBOX_DIR=$SCRIPT_DIR/sandbox
elif [ -f "$SCRIPT_DIR/Dockerfile" ]; then
    ROOT_DIR=$(CDPATH= cd -- "$SCRIPT_DIR/.." && pwd)
    SANDBOX_DIR=$SCRIPT_DIR
else
    echo "sandbox: cannot find sandbox/Dockerfile" >&2
    exit 1
fi

DOCKERFILE="$SANDBOX_DIR/Dockerfile"

# Already inside the sandbox: just run the requested command.
if [ "${DOCKER_HANDLER_SANDBOX:-0}" = 1 ] || [ -f /.dockerenv ]; then
    cd "$ROOT_DIR"
    if [ "$#" -eq 0 ]; then
        exec sh
    fi
    exec "$@"
fi

DOCKER_BIN=${DOCKER_BIN:-docker}
IMAGE_BASE=${SANDBOX_IMAGE:-docker-handler-sandbox}

if ! command -v "$DOCKER_BIN" >/dev/null 2>&1; then
    echo "sandbox: $DOCKER_BIN is not available" >&2
    exit 1
fi

if command -v sha256sum >/dev/null 2>&1; then
    HASH=$(sha256sum "$DOCKERFILE" | cut -c1-12)
elif command -v shasum >/dev/null 2>&1; then
    HASH=$(shasum -a 256 "$DOCKERFILE" | cut -c1-12)
else
    HASH=latest
fi

IMAGE="$IMAGE_BASE:$HASH"

if ! "$DOCKER_BIN" image inspect "$IMAGE" >/dev/null 2>&1; then
    echo "sandbox: building $IMAGE" >&2
    "$DOCKER_BIN" build -t "$IMAGE" "$SANDBOX_DIR"
fi

TTY_FLAGS=
if [ -t 0 ] && [ -t 1 ]; then
    TTY_FLAGS=-it
fi

ENV_FLAGS=
for name in \
    DOCKER_HANDLER_UDOCKER_INTEGRATION \
    COMPOSE_OVERLAY_INTEGRATION \
    COMPOSE_OVERLAY_DATA \
    COMPOSE_OVERLAY_COMPOSE \
    COMPOSE_FILE \
    COMPOSE_PROFILES \
    NO_COLOR \
    PYTHON
do
    eval "value=\${$name+set}"
    if [ "$value" = set ]; then
        eval "value=\$$name"
        ENV_FLAGS="$ENV_FLAGS -e $name=$value"
    fi
done

# shellcheck disable=SC2086
exec "$DOCKER_BIN" run --rm $TTY_FLAGS \
    --init \
    --cap-add=SYS_PTRACE \
    --security-opt seccomp=unconfined \
    -e HOME=/home/udocker \
    -e DOCKER_HANDLER_SANDBOX=1 \
    $ENV_FLAGS \
    -v "$ROOT_DIR:/workspace" \
    -w /workspace \
    "$IMAGE" \
    "$@"
