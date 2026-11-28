#!/bin/bash
set -e

IMAGE="php-precompiler"
CONTAINER="php-precompiler"

PROJECT_DIR="$(cd "$(dirname "$0")" && pwd)"

echo "PROJECT_DIR=$PROJECT_DIR"

echo "Removing old container..."
container rm -f "$CONTAINER" 2>/dev/null || true

echo "Starting container..."
container run -d \
  --name "$CONTAINER" \
  --dns-domain test \
  --publish 127.0.0.1:8081:80 \
  --volume "$PROJECT_DIR:/var/www/html" \
  "$IMAGE"

echo "Container started:"
container ls
