#!/usr/bin/env bash
# Builds the Studio plugin archive (build-dist/build-<id>.zip) the one way it is reproducible:
# in a container of a fixed image, with the repository at a fixed path (ADR-0024). The bundler
# writes module ids that depend on the absolute path of the sources - the same sources built
# somewhere else give other bytes.
#
#   tools/build-plugin.sh            build; replaces the archive in build-dist
#   tools/build-plugin.sh --verify   build from scratch and fail unless the result is, byte for
#                                    byte, what is committed (CI, release)
#
# Needs Docker. NODE_IMAGE overrides the image (then the result is not comparable).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
# node:22 - Dependabot (docker) cannot see this line: update the digest together with CI's node version
NODE_IMAGE="${NODE_IMAGE:-node@sha256:7c400d78797d8cbe3f6bb21d2227b86af4cd24b0014cc9f62ff989cc16de988e}"
VERIFY=0
[ "${1:-}" = "--verify" ] && VERIFY=1

cd "$ROOT"
sums() { (cd build-dist && sha256sum -- *.zip 2>/dev/null || true); }
if [ "$VERIFY" = 1 ]; then
  [ -z "$(git status --porcelain -- build-dist docs/security/studio-runtime-packages.json)" ] \
    || { echo "build-dist or the runtime package list has uncommitted changes" >&2; exit 1; }
  COMMITTED="$(sums)"
  [ -n "$COMMITTED" ] || { echo "No committed plugin archive in build-dist" >&2; exit 1; }
fi

# Without the old archive: the packager keeps an archive of the same build id as it is, whatever is in it.
rm -f build-dist/*.zip
rm -rf public/studio/build
docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -e npm_config_update_notifier=false \
  -v "$ROOT":/b -w /b/assets/studio "$NODE_IMAGE" \
  bash -c 'npm ci --no-audit --no-fund && npm run check-types && npm run build'

if [ "$VERIFY" = 1 ]; then
  BUILT="$(sums)"
  if [ "$COMMITTED" != "$BUILT" ] || [ -n "$(git status --porcelain -- build-dist docs/security/studio-runtime-packages.json)" ]; then
    echo "The committed plugin archive is not what the sources build:" >&2
    echo "committed: $COMMITTED" >&2
    echo "built:     $BUILT" >&2
    git status --short -- build-dist docs/security/studio-runtime-packages.json >&2
    echo "Run tools/build-plugin.sh and commit build-dist and docs/security/studio-runtime-packages.json." >&2
    exit 1
  fi
  echo "Plugin archive verified: $BUILT"
fi
