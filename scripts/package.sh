#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST_DIR="${1:-$ROOT/dist}"

if ! command -v php >/dev/null 2>&1; then
    echo "PHP CLI is required to read the plugin version." >&2
    exit 1
fi
if ! command -v zip >/dev/null 2>&1 || ! command -v unzip >/dev/null 2>&1; then
    echo "zip and unzip are required to build and validate the installation archive." >&2
    exit 1
fi

VERSION="$(php -r 'require $argv[1]; echo PLUGIN_GDMSINTEGRATION_VERSION;' "$ROOT/setup.php")"
if [[ ! "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "Could not read a valid semantic version from setup.php." >&2
    exit 1
fi

if ! grep -Fq "<num>$VERSION</num>" "$ROOT/plugin.xml"; then
    echo "plugin.xml does not contain version $VERSION." >&2
    exit 1
fi
if ! grep -Fq "gdmsintegration-$VERSION.zip" "$ROOT/plugin.xml"; then
    echo "plugin.xml download URL is not synchronized with version $VERSION." >&2
    exit 1
fi

# Validate the exact, committed dependency pin, lockfile, browser bundle digest
# and legal notices. Packaging intentionally does not access npm or change files.
php "$ROOT/tests/vis_network_manifest_regression.php"

# Compile the maintained gettext sources for the installable plugin bundle.
# The checked-in PO files are authoritative; packaging must never ship stale MO files.
if ! command -v msgfmt >/dev/null 2>&1; then
    echo "GNU gettext (msgfmt) is required to compile plugin translations." >&2
    exit 1
fi
for catalog in "$ROOT"/locales/*.po; do
    [[ -f "$catalog" ]] || continue
    msgfmt --check --check-format --output-file="${catalog%.po}.mo" "$catalog"
done

mkdir -p "$DIST_DIR"
DIST_DIR="$(cd "$DIST_DIR" && pwd)"
WORK_DIR="$(mktemp -d "${TMPDIR:-/tmp}/gdmsintegration-package.XXXXXX")"
trap 'rm -rf "$WORK_DIR"' EXIT

PACKAGE_ROOT="$WORK_DIR/gdmsintegration"
mkdir -p "$PACKAGE_ROOT"

# Copy the existing plugin layout explicitly. Do not zip the repository root:
# tests, scripts, workflows and development configuration must remain private
# to the repository and must never be installed into GLPI.
cp -a \
    "$ROOT/CHANGELOG.md" \
    "$ROOT/LICENSE" \
    "$ROOT/README.md" \
    "$ROOT/THIRD-PARTY-NOTICES.md" \
    "$ROOT/hook.php" \
    "$ROOT/logo.png" \
    "$ROOT/plugin.xml" \
    "$ROOT/setup.php" \
    "$PACKAGE_ROOT/"

cp -a \
    "$ROOT/locales" \
    "$ROOT/public" \
    "$ROOT/src" \
    "$ROOT/templates" \
    "$PACKAGE_ROOT/"

# The manifest is source-only build metadata, not a browser runtime asset.
# Complete third-party license texts are consolidated in the root notice file.
rm -f \
    "$PACKAGE_ROOT/public/js/vis-network.manifest.json" \
    "$PACKAGE_ROOT/public/js/vis-network.LICENSE-APACHE-2.0" \
    "$PACKAGE_ROOT/public/js/vis-network.LICENSE-MIT"

ARCHIVE="$DIST_DIR/gdmsintegration-$VERSION.zip"
rm -f "$ARCHIVE"
(
    cd "$WORK_DIR"
    zip -qr "$ARCHIVE" gdmsintegration
)

# Validate the archive once and keep its complete listing in memory. Searching
# this variable (rather than piping unzip into grep -q) avoids early-close SIGPIPE
# behavior under pipefail and ensures forbidden entries cannot evade detection.
unzip -t "$ARCHIVE" >/dev/null
ARCHIVE_LISTING="$(unzip -Z1 "$ARCHIVE")"

if grep -Ev '^gdmsintegration(/|$)' <<< "$ARCHIVE_LISTING" >/dev/null; then
    echo "Unexpected archive entry outside the gdmsintegration/ root." >&2
    exit 1
fi
if grep -Eiq '(^|/)(config|user)\.png$' <<< "$ARCHIVE_LISTING" >/dev/null; then
    echo "The installation archive must not contain config.png or user.png." >&2
    exit 1
fi
if grep -Eq '^gdmsintegration/(tests|scripts|\.github|vendor)(/|$)' <<< "$ARCHIVE_LISTING" >/dev/null; then
    echo "Development tooling was included in the installation archive." >&2
    exit 1
fi
if grep -Eq '\.(log|cache)$|(^|/)\.DS_Store$|(^|/)Thumbs\.db$' <<< "$ARCHIVE_LISTING" >/dev/null; then
    echo "Unexpected local or temporary file found in the installation archive." >&2
    exit 1
fi

# Validate the complete installable JavaScript runtime set.
expected_public_js_entries=(
    gdmsintegration/public/js/config.js
    gdmsintegration/public/js/dashboard.js
    gdmsintegration/public/js/vis-network.min.js
)
public_js_entries="$(grep -E '^gdmsintegration/public/js/[^/]+$' <<< "$ARCHIVE_LISTING" || true)"
expected_public_js="$(printf '%s\n' "${expected_public_js_entries[@]}" | sort)"
actual_public_js="$(printf '%s\n' "$public_js_entries" | sed '/^$/d' | sort)"
if [[ "$actual_public_js" != "$expected_public_js" ]]; then
    printf 'Unexpected files in installable public/js directory.\nExpected:\n%s\nActual:\n%s\n' \
        "$expected_public_js" "${actual_public_js:-<none>}" >&2
    exit 1
fi

required_entries=(
    gdmsintegration/THIRD-PARTY-NOTICES.md
    gdmsintegration/setup.php
    gdmsintegration/hook.php
    gdmsintegration/plugin.xml
    gdmsintegration/src/Sync.php
    gdmsintegration/src/Utils.php
    gdmsintegration/templates/dashboard.html.twig
    "${expected_public_js_entries[@]}"
)
for entry in "${required_entries[@]}"; do
    if ! grep -F -x -- "$entry" <<< "$ARCHIVE_LISTING" >/dev/null; then
        echo "Required installation file missing from archive: $entry" >&2
        exit 1
    fi
done

if ! grep -Eq '^gdmsintegration/locales/[^/]+\.mo$' <<< "$ARCHIVE_LISTING" >/dev/null; then
    echo "No compiled gettext catalog found in the installation archive." >&2
    exit 1
fi

echo "Created and validated $ARCHIVE"
