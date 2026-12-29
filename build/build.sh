#!/usr/bin/env bash
# Produce the shippable, code-stripped plugin zip.
# Usage: bash build/build.sh
set -euo pipefail
cd "$(dirname "$0")/.."
php build/build.php
echo "Artifact(s) in build/dist/"
