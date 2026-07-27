#!/bin/bash
set -e

NAME="php-precompiler"

echo "Stopping old container..."
container stop "$NAME" 2>/dev/null || true

echo "Removing old container..."
container rm "$NAME" 2>/dev/null || true

echo "Building image..."
container build -t "$NAME" .

echo "Done."
