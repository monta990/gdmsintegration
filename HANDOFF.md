# GDMS Integration 1.7.3 — Engineering handoff

**Status:** pull-request candidate; not yet released or tagged.

## Scope added in 1.7.3

- Add the per-entity `show_alerts` preference. New installations create it with `DEFAULT 1`; the migration adds it idempotently to existing configurations. Config save/import/export preserve the choice, and the dashboard hides the cloud-alert card when disabled. This preference does not change `gwn_alert_tickets_enabled` or automatic ticket workflows.
- Compact the dashboard device-section heading and filter toolbar into a single flex row with wrapping for narrow screens; keep the alert card optional and independently configurable.
- Keep the repository-level `config.png` and `user.png` assets out of the installable ZIP. The package script and release workflow both reject either filename anywhere in the final archive.
- Keep `vis-network` on an exact npm version pin. Dependabot is excluded from independent `vis-network` updates so it cannot change only the package files. The weekly updater workflow (`Update vis-network runtime`) runs `scripts/update-vis-network.sh`, which checks npm's latest stable dist-tag, synchronizes `package.json` and both lockfile version fields, then calls `scripts/build-vis-network-from-lock.sh` to run a clean `npm ci`, audit the exact tree and regenerate the UMD bundle, SHA-256 manifest, README version and legal-notice references. It stages all six generated files together on a stable version-scoped branch and opens a draft PR. Later scheduled/manual runs reuse that branch and resume validation for an existing draft instead of abandoning it. The updater dispatches CI and GLPI security/compatibility checks for the exact PR head, confirms the head SHA before and after readiness promotion, and leaves/reverts the PR to draft if the head changes or either validation fails. Do not switch to an unpinned or CDN runtime.
- CI and the release workflow build the browser runtime from the exact lockfile before validating it. CI explicitly compares generated README, notice, bundle and manifest files with the checked-in source whenever a pull request changes the package pin/lockfile (and for manually dispatched updater validation); release builds reject any generated-file drift in the tagged source. This source-consistency check ensures `setup.php` loads the same bundle that was built and audited. `scripts/package.sh` itself does not resolve a floating npm version or change the selected dependency; it packages the runtime verified by CI/release. A local package build can be prepared with `bash scripts/build-vis-network-from-lock.sh` before `scripts/package.sh`.
- The configuration screen reads the selected entity from the request, validates access and reloads when the entity selector changes. Save/import operations are restricted to that same displayed entity. The schema readiness gate verifies both `show_topology` and `show_alerts`, and installation/update returns failure if the migrated schema is incomplete.
- `show_topology` and `show_alerts` are persisted with compare-and-set semantics for settings forms: hidden `_expected_*` values capture the choices displayed when the page loaded. The preference is updated only if the database still contains that expected value, so an older open form cannot overwrite a later administrator choice. Explicit JSON import values remain intentional updates; omitted values in legacy JSON imports are left out of the SQL update. New configuration rows continue to use the database default of enabled.

- Translate duplicate pending firmware-upgrade and database reservation errors through GLPI's gettext domain.
- Include both firmware reservation messages and five additional dashboard/scheduling messages in `gdmsintegration.pot` and all maintained `.po` catalogs (es_MX, fr_FR, de_DE, pt_BR).
- Add a blocking CI check for runtime gettext strings, reverse POT-to-runtime orphan detection, missing translations, stale/orphaned catalog entries, fuzzy messages, plural mismatches and PO format placeholders.
- Remove eight verified stale messages from the POT and all four locale catalogs.
- Add self-tests for PHP Unicode escape decoding and escaped Twig/JavaScript literals.
- Recompile `.mo` catalogs from the maintained `.po` files as part of the installation package build, preventing stale compiled translations in release ZIPs.
- Add a non-blocking GLPI 13.1 forward-compatibility analysis against upstream `main` while no stable `13.1/bugfixes` branch is published. This preview lane does not declare plugin support for GLPI 13.1 or alter `plugin.xml` compatibility metadata.
- Ensure the application source and gettext catalogs remain synchronized; validate that maintained catalogs have no untranslated runtime messages.
- Add a shared version-aware CSRF provider: GLPI 11 retains the legacy token and hook; GLPI 12+ never calls the removed token API or sends legacy CSRF headers. Cover configuration forms, config export, dashboard synchronization, firmware scheduling, reboot and factory reset with `tests/csrf_compatibility_regression.php`.


## Scope consolidated into 1.7.1

This branch consolidates the unreleased 1.6.11 work into one versioned change set. It combines dashboard/configuration UI refinements, CSP-aware external JavaScript, SIP account discovery and normalization, PBX association, initial dashboard synchronization, rate-limit resilience, and regression coverage.

## Build and distribution

- The CI package check builds and validates the installable `gdmsintegration-X.Y.Z.zip` with `scripts/package.sh`, then extracts it before uploading the short-lived Actions artifact. The artifact download therefore contains the `gdmsintegration/` plugin directory at its root, not another ZIP nested inside GitHub's artifact ZIP wrapper.
- The permanent installation package is the versioned `gdmsintegration-X.Y.Z.zip` attached to the matching GitHub Release, together with its `.sha256` checksum. `.github/workflows/release.yml` builds and publishes these assets when a release is published.
- The release workflow rejects tags that differ from `PLUGIN_GDMSINTEGRATION_VERSION` or from the package URL declared in `plugin.xml`. It installs dependencies from the exact lockfile, runs a fresh `npm audit --audit-level=moderate`, regenerates the README version, notice references, bundle and manifest, then compares those generated files with the tagged checkout. It only validates and packages the tag when the checked-in files already match the generated lockfile runtime. Do not treat a CI Actions artifact as the Marketplace/release download.

## Plugin update check

- The configuration card always renders `current_version`, including when there is no active session or GitHub cannot be reached.
- Successful latest-release responses are cached for six hours. Failed requests preserve the last known successful release but are marked stale, and stale data is never presented as a fresh update notification.
- Transient network/HTTP failures are retried after two minutes; GitHub HTTP 403/429 responses use a five-minute backoff. Session entries created by the previous six-hour error policy are recognized and retried once their short compatibility window has elapsed.
- The checker recalculates `update_available` and `installed_is_newer` against the current plugin version on every call. Safe HTTP/cURL diagnostics are exposed to the configuration view without response bodies or credentials.
- `tests/plugin_update_checker_regression.php` covers the sessionless view, release success/cache, stale data preservation, error backoff, rate-limit handling, recovery and installed-version display.

## CSP audit status — 2026-12-08

The 1.7.1 runtime source was reviewed against the current GLPI Content Security Policy documentation.

- First-party PHP and Twig output contains no nonce-less script tags, inline HTML event-handler attributes, or `javascript:` URLs.
- The configuration and dashboard assets are registered through `Hooks::ADD_JAVASCRIPT`; GLPI adds the active page nonce to those script elements.
- The maintained first-party JavaScript files contain no `$.globalEval()`, `javascript:` URLs, dynamic script-element creation, or HTML strings with inline event-handler attributes.
- The plugin declares the strict boolean `csp_compliant => true`.
- The CSP regression test scans all first-party runtime PHP/Twig files and both maintained JavaScript assets. Its tag scanner validates the complete tag-name token before accepting a candidate, respects quoted attribute values, inspects parsed attribute names, and retries after malformed or unterminated candidates so PHP/JavaScript comparisons cannot hide later emitted markup. Regression controls cover real versus lookalike nonce attributes, `onclick` markup containing a quoted `>` character, and `<n)` / `<LIMIT)` comparison expressions followed by emitted inline-handler or nonce-less script markup. The bundled third-party `vis-network` minified file is intentionally excluded from first-party source checks and remains covered by its dependency/integrity checks.

The standalone CLI job in `ci.yml` runs the repository-wide static checks without GLPI's Composer autoload and reports only the TemplateRenderer integration as skipped. The GLPI-aware `security.yml` workflow separately checks GLPI 11.0 and GLPI 12.0, provides each core's `vendor/autoload.php`, sets `GDMS_REQUIRE_GLPI_RENDERER=1`, and requires the TemplateRenderer integration and rendered configuration/dashboard checks to execute. A real browser acceptance run is still required on GLPI 11.0.15+, GLPI 12.0.4+ and GLPI 13.0+ to inspect console CSP violations and GLPI deprecation warnings across the configuration, dashboard, modals, device actions and form workflows. GLPI 13 enforces CSP regardless of the plugin compatibility flag.


## SIP account flow

- Query GDMS `POST /oapi/v1.0.0/device/account/info` and `POST /oapi/v1.0.0/device/account/status` through the existing signed authentication client.
- Normalize phone account lists and ATA FXS port lists. Merge configuration/status records using account ID where available, otherwise a stable extension/server identity.
- Treat a device-level `accountStatus` as device metadata, never as an account row.
- Preserve one normalized record per SIP account and count each registered account once.
- Persist redacted snapshots and check timestamps. Successful snapshots are reused for six hours; failure retry timing remains shorter. A failed or rate-limited API response must not replace a good snapshot with an empty list.
- Never persist or log SIP passwords, authentication usernames, tokens, client secrets, or URI user-info.

## PBX association and modal display

- Resolve every SIP account independently. A concrete SIP server IP must match exactly one managed UCM private IP, or a RemoteConnect hostname must encode a managed UCM MAC.
- Explicit PBX identifiers remain supported. Ambiguous duplicate IPs, generic hostnames and unmatched values remain unassigned.
- WAN/public-IP equality and shared GDMS site labels are diagnostic only; they do not prove SIP registration.
- Each SIP account row displays its resolved PBX asset name (link to the GLPI asset) and a validated UCM management-IP link. The separate device-level PBX row is hidden when the SIP account table is present to avoid duplicate information.

## Dashboard synchronization

- A first dashboard visit or stale `last_sync_at` triggers the regular full sync only when provider credentials are complete and the logged-in user has the existing update permission.
- A fresh entity does not start another sync on every dashboard visit.
- The per-entity lock is authoritative; a second tab or worker that finds the lock busy must not enter a browser reload loop.

## GDMS rate-limit resilience and performance

- Detect HTTP 429 and application-level quota messages such as `Too many requests from this IP`.
- Retry at most once for a recognized application-level quota response without needlessly refreshing a valid token.
- Honor `Retry-After` where provided and persist a provider-specific cooldown in the plugin's database lock table so web and cron workers sharing the database observe the same pause.
- Use a bounded cURL-multi pool of four concurrent SIP requests. The exact throughput must still be measured against the target GDMS account; a public concurrency quota is not assumed.
- On a failed/incomplete device-list request, disable removal detection for that cycle and preserve the last known inventory.

## Schema and upgrade notes

The install/update migration adds the SIP account snapshot fields and the SIP/PBX identity fields idempotently through GLPI's `Migration` API. Upgrade through GLPI's normal plugin update/activation workflow. Do not uninstall during an upgrade: uninstall intentionally removes plugin-owned tables and data. The activation guard is idempotent and only verifies the SIP snapshot columns.

## Validation commands

```bash
find setup.php hook.php src tests .github -type f -name '*.php' -print0 | sort -z | xargs -0 -r -n1 php -l
php tests/run.php
php tests/pbx_association_regression.php
php tests/gdms_rate_limit_regression.php
php tests/csp_readiness_regression.php
php tests/validate-release.php
php tests/validate-translations.php --self-test
php tests/validate-translations.php
node --check public/js/config.js
node --check public/js/dashboard.js
bash scripts/package.sh ./dist
```

The GitHub Actions matrix covers the repository's supported PHP versions through PHP 8.6, and its pull-request workflow remains the authoritative full CI result. Live GDMS behavior, real cURL-multi timing, and GLPI 11/12 browser acceptance still require a configured test instance.

## Privacy cleanup

Regression fixtures use generic device labels, locally administered test MACs, reserved documentation IP ranges, and synthetic extension numbers. No customer PBX labels, phone labels, real inventory identifiers, or live network addresses are embedded in this handoff.