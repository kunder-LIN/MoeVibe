#!/bin/bash
# Runs only inside the disposable Debian test VM, via pinned local SSH identity.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
test "$(hostname)" = moevibe-isolated-test
printf 'Installing the container engine inside the test VM only.\n'
apt-get update -qq
apt-get install -y --no-install-recommends docker.io ca-certificates python3 unzip
systemctl enable --now docker
cd /opt/moevibe-runner
mkdir -p fixture
unzip -q -n wordpress-6.8.3.zip -d fixture
test ! -e fixture/wordpress/wp-config.php
test ! -d fixture/wordpress/wp-content/uploads
docker pull debian:bookworm-slim
docker pull node:24-bookworm-slim
base_image=$(docker image inspect debian:bookworm-slim --format '{{index .RepoDigests 0}}')
node_image=$(docker image inspect node:24-bookworm-slim --format '{{index .RepoDigests 0}}')
docker build --build-arg "BASE_IMAGE=$base_image" --build-arg "NODE_IMAGE=$node_image" -t moevibe-preview:local .
docker image inspect moevibe-preview:local --format '{{.Id}}' > qualified-image.id
docker image inspect moevibe-preview:local --format '{{json .}}' > built-image.json
printf 'MOEVIBE_TEST_IMAGE_BUILT\n'
