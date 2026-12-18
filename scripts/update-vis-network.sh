#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PACKAGE_JSON="$ROOT/package.json"
PACKAGE_LOCK="$ROOT/package-lock.json"

if ! command -v node >/dev/null 2>&1 || ! command -v npm >/dev/null 2>&1; then
    echo "Node.js and npm are required to update vis-network." >&2
    exit 1
fi

LATEST_VERSION="$(cd "$ROOT" && npm view vis-network dist-tags.latest --fetch-retries=2 --fetch-timeout=15000)"
if [[ ! "$LATEST_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "npm returned an invalid latest stable vis-network version: $LATEST_VERSION" >&2
    exit 1
fi

PINNED_VERSION="$(node -e 'const p=require(process.argv[1]); process.stdout.write(p.dependencies?.["vis-network"] || "")' "$PACKAGE_JSON")"
LOCK_ROOT_VERSION="$(node -e 'const p=require(process.argv[1]); process.stdout.write(p.packages?.[""]?.dependencies?.["vis-network"] || "")' "$PACKAGE_LOCK")"
LOCK_PACKAGE_VERSION="$(node -e 'const p=require(process.argv[1]); process.stdout.write(p.packages?.["node_modules/vis-network"]?.version || "")' "$PACKAGE_LOCK")"

# Repair package.json and package-lock.json if either lockfile version field is stale.
if [[ "$PINNED_VERSION" != "$LATEST_VERSION" || "$LOCK_ROOT_VERSION" != "$LATEST_VERSION" || "$LOCK_PACKAGE_VERSION" != "$LATEST_VERSION" ]]; then
    echo "Synchronizing vis-network pin/lockfile to npm latest stable $LATEST_VERSION."
    (cd "$ROOT" && npm install --save-exact "vis-network@$LATEST_VERSION" --ignore-scripts --no-audit)
fi

bash "$ROOT/scripts/build-vis-network-from-lock.sh"
