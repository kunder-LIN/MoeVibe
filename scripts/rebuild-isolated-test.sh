#!/bin/bash
set -euo pipefail
test "$(hostname)" = moevibe-isolated-test
cd /opt/moevibe-runner
base_image=$(docker image inspect debian:bookworm-slim --format '{{index .RepoDigests 0}}')
node_image=$(docker image inspect node:24-bookworm-slim --format '{{index .RepoDigests 0}}')
docker build --network=none --build-arg "BASE_IMAGE=$base_image" --build-arg "NODE_IMAGE=$node_image" -t moevibe-preview:local .
docker image inspect moevibe-preview:local --format '{{.Id}}' > qualified-image.id
docker image inspect moevibe-preview:local --format '{{json .}}' > built-image.json
printf 'MOEVIBE_TEST_IMAGE_REBUILT\n'
