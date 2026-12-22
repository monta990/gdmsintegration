#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PACKAGE_JSON="$ROOT/package.json"
PACKAGE_LOCK="$ROOT/package-lock.json"
NODE_MODULES="$ROOT/node_modules/vis-network"

if ! command -v node >/dev/null 2>&1 || ! command -v npm >/dev/null 2>&1; then
    echo "Node.js and npm are required to build the pinned vis-network runtime." >&2
    exit 1
fi

PINNED_VERSION="$(node -e 'const p=require(process.argv[1]); process.stdout.write(p.dependencies?.["vis-network"] || "")' "$PACKAGE_JSON")"
LOCK_ROOT_VERSION="$(node -e 'const p=require(process.argv[1]); process.stdout.write(p.packages?.[""]?.dependencies?.["vis-network"] || "")' "$PACKAGE_LOCK")"
LOCK_PACKAGE_VERSION="$(node -e 'const p=require(process.argv[1]); process.stdout.write(p.packages?.["node_modules/vis-network"]?.version || "")' "$PACKAGE_LOCK")"

if [[ ! "$PINNED_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "package.json must pin an exact vis-network semantic version." >&2
    exit 1
fi
if [[ "$LOCK_ROOT_VERSION" != "$PINNED_VERSION" || "$LOCK_PACKAGE_VERSION" != "$PINNED_VERSION" ]]; then
    echo "package-lock.json does not match package.json (pin=$PINNED_VERSION root=$LOCK_ROOT_VERSION resolved=$LOCK_PACKAGE_VERSION)." >&2
    exit 1
fi

# Recreate node_modules from the reviewed lockfile, then audit that exact dependency tree.
(cd "$ROOT" && npm ci --ignore-scripts --no-audit)
INSTALLED_VERSION="$(node -e 'const p=require(process.argv[1]); process.stdout.write(p.version || "")' "$NODE_MODULES/package.json")"
if [[ "$INSTALLED_VERSION" != "$PINNED_VERSION" ]]; then
    echo "Installed vis-network $INSTALLED_VERSION does not match the exact pin $PINNED_VERSION." >&2
    exit 1
fi
(cd "$ROOT" && npm audit --audit-level=moderate)

BUNDLE="$NODE_MODULES/standalone/umd/vis-network.min.js"
if [[ ! -f "$BUNDLE" ]]; then
    echo "vis-network UMD bundle not found in the pinned npm package." >&2
    exit 1
fi

README_FILE="$ROOT/README.md"
node - "$README_FILE" "$PINNED_VERSION" <<'NODE'
const fs = require('node:fs');
const [path, version] = process.argv.slice(2);
let text = fs.readFileSync(path, 'utf8');
const pattern = /The NOC topology uses the exact-pinned `vis-network` \d+\.\d+\.\d+ runtime\./g;
const matches = text.match(pattern) || [];
if (matches.length !== 1) {
  throw new Error('README must contain exactly one NOC vis-network runtime version sentence.');
}
text = text.replace(pattern, 'The NOC topology uses the exact-pinned `vis-network` ' + version + ' runtime.');
fs.writeFileSync(path, text);
NODE

NOTICE_FILE="$ROOT/THIRD-PARTY-NOTICES.md"
node - "$NOTICE_FILE" "$PINNED_VERSION" <<'NODE'
const fs = require('node:fs');
const [path, version] = process.argv.slice(2);
let text = fs.readFileSync(path, 'utf8');
const replacements = [
  [/^## vis-network \d+\.\d+\.\d+$/m, '## vis-network ' + version],
  [/standalone UMD build of vis-network \d+\.\d+\.\d+/, 'standalone UMD build of vis-network ' + version],
  [/https:\/\/www\.npmjs\.com\/package\/vis-network\/v\/\d+\.\d+\.\d+/, 'https://www.npmjs.com/package/vis-network/v/' + version],
  [/distributed with vis-network \d+\.\d+\.\d+/g, 'distributed with vis-network ' + version],
];
for (const [pattern, replacement] of replacements) {
  if (text.match(pattern) === null) {
    throw new Error('Third-party notices are missing an expected vis-network version reference.');
  }
  text = text.replace(pattern, replacement);
}
const requiredReferences = [
  '## vis-network ' + version,
  'standalone UMD build of vis-network ' + version,
  'https://www.npmjs.com/package/vis-network/v/' + version,
];
for (const reference of requiredReferences) {
  if (!text.includes(reference)) {
    throw new Error('Third-party notice metadata did not synchronize: ' + reference);
  }
}
const licenseVersions = Array.from(text.matchAll(/distributed with vis-network (\d+\.\d+\.\d+)/g), (match) => match[1]);
if (licenseVersions.length !== 2 || licenseVersions.some((item) => item !== version)) {
  throw new Error('Both Apache and MIT license references must match vis-network ' + version + '.');
}
fs.writeFileSync(path, text);
NODE

mkdir -p "$ROOT/public/js"
cp "$BUNDLE" "$ROOT/public/js/vis-network.min.js"
rm -f "$ROOT/public/js/vis-network.LICENSE-APACHE-2.0" "$ROOT/public/js/vis-network.LICENSE-MIT"
SHA256="$(sha256sum "$ROOT/public/js/vis-network.min.js" | awk '{print $1}')"
node - "$ROOT/public/js/vis-network.manifest.json" "$PINNED_VERSION" "$SHA256" <<'NODE'
const fs = require('node:fs');
const [path, version, sha256] = process.argv.slice(2);
const manifest = {
  name: 'vis-network',
  version,
  source: 'https://www.npmjs.com/package/vis-network/v/' + version,
  repository: 'https://github.com/visjs/vis-network',
  bundle: 'standalone/umd/vis-network.min.js',
  license: '(Apache-2.0 OR MIT)',
  sha256
};
fs.writeFileSync(path, JSON.stringify(manifest, null, 2) + '\n');
NODE

echo "Built vis-network $PINNED_VERSION from package-lock.json (SHA-256: $SHA256)."
