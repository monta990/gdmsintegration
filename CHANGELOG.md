# Changelog — GDMS Integration

All notable changes to this project are documented in this file.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [Unreleased]

## [1.7.3] — 2026-12-18

### Added

- Add an independent per-entity dashboard preference to show or hide the GWN Cloud Alerts panel. It defaults to enabled, preserves existing installations, and remains independent from automatic cloud-alert ticket creation.

### Changed

- Compact the device table heading and filter toolbar into a single row, with responsive wrapping, matching the requested dashboard layout and reducing vertical space.
- Reduce the Cloud Alerts panel's outer spacing so the availability summary and device table sit closer together.
- Exclude `config.png` and `user.png` from installable ZIP archives and enforce their absence in package and release validation.
- Resolve npm's `latest` stable `vis-network` dist-tag only through the explicit dependency updater; repair and verify both lockfile version fields, run a clean `npm ci` and `npm audit`, and regenerate the UMD bundle, SHA-256 manifest and license references. The read-only dependency-preparation workflow uploads those files as an artifact for a maintainer to commit into the Dependabot PR. CI and release packaging validate and ship only the committed runtime; they never replace it from a live dist-tag.
- Make the cloud-alert and network-topology form preferences concurrency-safe with database compare-and-set updates. Stale forms cannot undo another administrator's newer choice, and legacy JSON imports that omit either preference leave it unchanged.
- Keep ZIP packaging independent from npm/Node availability and validate a single complete archive listing, including rejection of `config.png` and `user.png`.


## [1.7.2] — 2026-12-15

### Fixed

- Route duplicate pending firmware-upgrade and database reservation errors through GLPI translations instead of returning hard-coded English strings.
- Add both firmware reservation messages and five previously missing dashboard/scheduling messages to the translation template and all maintained locales (es_MX, fr_FR, de_DE, pt_BR).

### Validation

- Add a blocking gettext consistency gate for runtime-to-POT and POT-to-runtime references, missing translations, stale/orphaned catalog entries, fuzzy entries and plural mismatches.
- Remove eight obsolete, unreferenced messages from the POT and all four locale catalogs.
- Add regression fixtures for PHP/JavaScript Unicode escapes and escaped quotes in Twig/JavaScript scanner patterns.
- Validate PO syntax and format placeholders with GNU gettext, and compile fresh MO catalogs as part of installation packaging.
- Add an advisory GLPI 13.1 forward-compatibility lane against GLPI's `main` development snapshot without changing the plugin's declared compatibility range.
- Centralize legacy CSRF token generation and send CSRF tokens only on GLPI 11; GLPI 12+ relies on the framework's native tokenless protection.


## [1.7.1] — 2026-12-08

### Packaging

- Bump plugin metadata and the GLPI download URL to 1.7.1.
- Keep the temporary Actions artifact as the extracted `gdmsintegration/` install payload, avoiding a nested ZIP on download. Publish the versioned installation ZIP and SHA-256 checksum directly as GitHub Release assets when a release is published.
- Before release packaging, install and audit the locked npm dependency and regenerate the vis-network runtime bundle plus its SHA-256 manifest, preventing a stale tracked bundle from entering the release ZIP.


### Security

- Expand CSP regression coverage from the two page templates to every first-party runtime PHP/Twig source and both maintained JavaScript assets. Detect nonce-less script tags, inline HTML event attributes, javascript: URLs, deprecated GLPI CSP APIs and dynamic script creation.
- Make the standalone CLI test report TemplateRenderer integration as SKIP when no GLPI autoload is supplied, while retaining required TemplateRenderer integration coverage in the GLPI 11/12 security workflow.
- Parse CSP-related HTML attributes with quote-aware tag boundaries so `data-nonce` cannot masquerade as `nonce` and quoted `>` characters cannot hide inline event attributes.
- Validate the complete candidate tag name before parsing it as markup, rejecting comparison tokens such as `<n)` and `<LIMIT)`; resume scanning so later emitted inline handlers and nonce-less scripts remain detectable.

### Fixed

- Always display the installed plugin version in the update card, including when there is no active session or GitHub is unreachable. Preserve the last successful release metadata without presenting it as a fresh result, and retry transient failures after a short backoff instead of caching them for six hours.
- Recalculate the installed-versus-published version state against current plugin metadata on every request. Use a five-minute backoff for HTTP 403/429 responses and a two-minute backoff for other temporary failures.

### Validation

- Add offline regression coverage for successful update checks, six-hour success caching, stale release retention, temporary HTTP failures, rate-limit backoff, recovery and installed-version visibility.
- Keep browser-level CSP acceptance on GLPI 11.0.15+, GLPI 12.0.4+ and GLPI 13.0+ as an environment validation requirement.

## [1.7.0] — 2026-11-28

### Added

- **GDMS SIP account discovery** — query the documented `device/account/info` and `device/account/status` operations using the existing signed GDMS authentication flow for supported phones and ATAs.
- **Per-account SIP visibility** — retain every configured account, including multiple FXS accounts, merge configuration and registration status by account identity, ignore device-level status fields as account rows, and count each registered account once.
- **Per-extension PBX links** — resolve each SIP account independently against the managed UCM inventory. The PBX asset name links to its GLPI record, and a validated management IP links to the UCM interface in a separate tab. Duplicate device-level PBX details are omitted when the account table already provides that information.
- **RemoteConnect identity support** — resolve a managed PBX when the SIP hostname embeds its MAC address. Ambiguous, unknown or generic hostnames are not assigned by guesswork.
- **Automatic dashboard synchronization** — on first visit or when the configured refresh interval has expired, a user with the required update permission starts the normal full synchronization automatically. Fresh data is reused and a concurrent sync does not trigger a reload loop.
- **Shared GDMS rate-limit protection** — recognize HTTP 429 and application-level rate-limit messages, honor `Retry-After`, use bounded retries, persist a provider-specific cooldown in GLPI's shared database lock table, and avoid refreshing valid credentials for quota errors.
- **External CSP-aware page assets** — move configuration and dashboard behavior to external JavaScript and register page-specific assets through GLPI's JavaScript hook so GLPI can attach its active CSP nonce.
- **Configuration UI refinements** — group dashboard/ticket controls more consistently, align history import and configuration backup tools, and improve responsive filter grouping and keyboard focus.
- **SIP diagnostics and snapshot persistence** — store sanitized account snapshots, account check timestamps, server identity and extension metadata; preserve last-known details when a partial API response is unavailable.

### Changed

- **Ethernet port status icons** — use distinct RJ45 and generic SFP transceiver glyphs in port-detail cards. Both inherit the exact state color from the port header, including the blue active-LAN state; the SFP symbol does not imply an optical-only LC/SC connector.
- **Dashboard Twig style** — normalize compact hash spacing and enforce the GLPI TwigCS ruleset with zero tolerated violations for the dashboard template.
- **Compact operational logging** — keep the active GLPI log as plain text, fix request-local debug-setting caching so disabling Debug logging takes effect on the next request, and summarize unchanged asset batches instead of writing duplicate per-device MATCH/UPDATE entries. Full SIP, PBX and firmware diagnostics remain available when debug is enabled; normal logs retain creations, actual updates, failures, ticket/state events and firmware/PBX items requiring review.
- **SIP account normalization** — treat GDMS `accountNumber` as response metadata, not as a dialable extension, so it cannot create phantom SIP rows or force a registered phone into an unknown state. Translate provider registration values such as `Up` in extension tooltips.
- **SIP status freshness** — use the latest persisted inventory status for the device-level dashboard indicator; cached account snapshots continue to provide per-account details and supply an aggregate fallback only when inventory has no SIP status.
- **Consistent dashboard tooltips** — require every tooltip title to use GLPI's `data-bs-toggle="tooltip"` markup and centralized `initTooltips()` behavior. Fixed the SIP extension badges and PBX management-IP links that otherwise fell back to native browser tooltips.
- **Lower GDMS request burst size** — use bounded cURL-multi batches of four simultaneous SIP requests rather than unbounded parallelism. Successful account snapshots remain cached for six hours; failed refreshes use the shorter retry window.
- **Safer inventory handling** — an incomplete or rate-limited device list is not treated as an empty inventory. Removal detection is disabled for that cycle and existing assets and SIP snapshots are preserved.
- **PBX association evidence** — prefer explicit PBX identity and exact SIP-server-to-managed-UCM IP matches. Private-subnet evidence remains available where unambiguous; WAN/public-IP equality and shared site labels are diagnostic only.
- **Consistent extension presentation** — show one badge for each configured SIP account and display the account's own server, registration state and PBX association rather than forcing a single device-level PBX on all accounts.

### Fixed

- **GLPI activation schema guard** — move the required SIP-schema check into the read-only `plugin_gdmsintegration_check_config()` lifecycle hook, which GLPI 11/12 consult before marking a plugin active; keep schema migrations in install/update and CronTask repair in activation.
- **GDMS OAuth quota handling** — retain a request-local cooldown before attempting shared persistence, recognize HTTP-200 application quota responses, and suppress password-grant fallback after quota/deferred refreshes while preserving fallback for explicit `invalid_grant`/HTTP 400/401 refresh rejection.
- **SIP refresh fairness and status precedence** — persist a per-entity cursor for the last dispatched phone and rotate the next batch after it without advancing the complete-snapshot timestamp; a failed status request can no longer overwrite a fresh account-info state.
- **PBX identity and entity isolation** — clear a stored PBX MAC when a newly observed SIP server moves to a different host, scope PBX indexes and dashboard links to the phone's GLPI entity, and suppress subnet-only PBX guesses after a successful empty SIP-account response.
- **Firmware task uncertainty** — retain the duplicate-prevention reservation when task/add may have reached GDMS but the response is indeterminate; release it only after a definite rejection.
- **Lock verification cleanup** — best-effort remove a just-inserted lock using its exact owner token when both ownership checks fail, preventing ghost reservations without deleting another worker's lock.
- **GLPI timezone schema compatibility** — create `sip_accounts_checked_at` as `TIMESTAMP`, convert existing 1.7.0 `DATETIME` columns through GLPI's migration API, and validate the schema in CI.
- **Refreshed inventory token propagation** — pass an access token renewed during device/list back to the sync caller so SIP requests use the same valid token instead of the expired one.
- **Dashboard PBX topology scope** — use one entity-qualified lookup for PBX associations in summary, topology and device rows; inspect all supported response fields when detecting OAuth quota messages.
- **SIP response integrity** — accept only recognizable account/status payloads (including known empty lists and legacy records), reject generic success envelopes, preserve explicit boolean unregistration, normalize SIP URI schemes consistently, and keep account indexes paired with their explicit provenance.
- **SIP identity after transient failures** — retain the authority of the last successful account-info response independently of the latest refresh result. A previously confirmed empty assignment can no longer be repopulated from stale inventory, and authentication subtrees are excluded from inferred extensions.
- **Ambiguity-safe PBX selection and topology** — preserve multiple PBX candidates sharing a MAC, allow an explicit PBX MAC to disambiguate only among the reported SIP-IP candidates, scope fallback topology node IDs by entity, and build the topology endpoint index once per render.
- **Timezone-independent lock expiry** — read and write lock instants as Unix epochs through MySQL conversions so GLPI sessions with different time zones cannot misinterpret firmware reservations or application locks.
- **Dashboard and firmware diagnostics** — rate-limit repeated unassigned-PBX warnings per entity and keep per-device firmware review diagnostics at debug level; scheduled firmware expiry rounds fractional seconds up instead of expiring early.
- **Front-controller asset routing** — select dashboard and configuration scripts using GLPI's routed path so canonical plugin routes and explicit `index.php` routes load the same assets.

### Security and privacy

- Escape translated prerequisite and configuration feedback before rendering it as HTML, including dynamic import and connection-test details.
- Keep SIP account credentials, URI user-info, OAuth tokens, client secrets and authentication usernames out of logs and persisted diagnostic summaries.
- Restrict management links to validated IP addresses and use safe new-tab link attributes.
- Keep configuration and dashboard scripts external; render PHP-provided JavaScript data as escaped, non-executable JSON input.
- Replace organization-specific names, phone labels, MAC addresses, extensions and network addresses in regression fixtures and developer documentation with generic labels and documentation-only test values.

### Validation

- Add isolated CodeRabbit regressions for GLPI lifecycle readiness, local/shared OAuth cooldown behavior, refresh-token fallback, SIP status freshness and fair cursor rotation, PBX identity cleanup and entity isolation, authoritative-empty account state, renewed-token propagation, indeterminate firmware task reservations, and owner-token lock cleanup.
- Add PBX/SIP regression coverage for multi-account devices, account-status normalization, RemoteConnect MAC extraction, mixed PBX assignments, ambiguous inventory, cache preservation and safe management links.
- Add GDMS rate-limit regression coverage for HTTP/application error forms, `Retry-After`, shared cooldown extension and GWN isolation.
- Add dashboard first-run policy coverage for first sync, freshness, permissions, stale data, invalid timestamps and missing credentials.
- Update CI and the installation packager to include `config.js` and `dashboard.js` alongside the pinned `vis-network` runtime bundle.

Live GDMS rate-limit recovery, cURL-multi timing and GLPI 11/12 browser acceptance remain environment-level checks and must be confirmed against a configured test instance.

## [1.6.10] — 2026-11-25

### Security

- Fixed the Teclib-reported medium-severity DOM-XSS in the dashboard WAN/LAN port-detail modal. All GWN-controlled port strings and other dynamic values rendered through the modal's `innerHTML` sink are now HTML-escaped at the output boundary, including port labels/names, WAN names, IP/DNS/MAC/IPv6 values, custom names, descriptions, port types, statuses, timestamps and counters.
- Kept `wan_ports_json` as raw structured JSON. HTML encoding is applied only when values enter the modal markup, avoiding double-encoding and preserving API/cache consumers.
- Preserved strict IP-literal validation and HTML-attribute escaping for WAN gateway links.

### Tests

- Added `tests/port_modal_xss_regression.js` to verify escaping of every reported dynamic port field and the shared encoder's handling of `<`, `>`, `&`, single quotes and double quotes.
- Added the DOM-XSS regression to the PHP 8.2–8.6 CLI/package workflow matrix.

## [1.6.9] — 2026-11-24

### Fixed

- Render plugin templates through GLPI's native TemplateRenderer so core Twig extensions and CSP nonce handling apply on supported GLPI versions. Removed the standalone Twig environment.
- Cache the parsed Grandstream firmware catalogue through GLPI's shared cache for 10 minutes; failed catalogue responses are not cached.
- Move SyncDevices CronTask repair out of per-request plugin initialization and keep it in install/update and activation lifecycle hooks.
- Make GWN alert ticket deduplication exact by comparing the literal alert marker after a constant-prefix candidate lookup; alert IDs containing underscores can no longer collide as SQL LIKE wildcards.
- Create each GWN alert ticket with a fresh GLPI Ticket instance while retaining the single shared history lookup and same-batch marker cache, preventing mutable SLA/business-rule fields from leaking between alerts.
- Pin vis-network to 10.1.5 and include only its standalone minified UMD bundle in `public/js`. Keep SHA-256/source/version metadata in the source repository and consolidate the complete Apache-2.0 and MIT license texts in the root `THIRD-PARTY-NOTICES.md` instead of shipping separate build metadata and license files beside the runtime asset.
- Preserve the existing GLPI 11/12 compatibility layer, firmware General/Beta protections, alert-ticket preference, and DOM-XSS fixes.
- Make valid WAN gateway IPv4/IPv6 addresses clickable in the port-status modal. They open the gateway's HTTP address in a separate tab; unrecognized values remain escaped text.

### Quality

- Added regression coverage for GLPI TemplateRenderer execution, shared catalogue caching, exact GWN alert-marker matching and per-ticket instance isolation, executable IPv4/IPv6 gateway URL cases, vis-network bundle integrity, and consolidated third-party license notices.
- Made GLPI 11/12 PHPStan and Psalm checks blocking by comparing PR findings against a baseline generated from the exact target commit.

## [1.6.8] — 2026-11-18
### Fixed

- Unified firmware validation copy for beta, ahead-of-stable, and catalog-only GWN states; the modal now displays the diagnostic once and hides version selection unless a verified stable update can actually be scheduled.
- Fixed an over-restrictive GWN catalog fallback that marked devices already running the exact General Firmware release as unverified when GWN Cloud did not confirm an upgrade candidate. Installed stable and beta states are now classified independently; unconfirmed upgrades remain blocked.


### Release

- Promoted the reviewed 1.6.7 maintenance package to version 1.6.8 so GLPI can detect it as a normal plugin update. This release carries forward the independent GWN cloud-alert ticket setting, strict General/Beta firmware classification, and Teclib DOM-XSS remediation documented below. A follow-up UI refinement unifies firmware validation messages and removes duplicate diagnostics from the version selector.

## [1.6.7] — 2026-11-18

### Added

- Added an independent per-entity configuration switch for automatic GWN Networking cloud-alert tickets. Cloud alerts remain available in the dashboard when ticket creation is disabled; offline-device and WAN incident ticket controls are unchanged. Existing installations default to enabled to preserve their previous behavior.

### Fixed

- Corrected GWN router firmware channel detection by cross-checking the GWN Cloud candidate against Grandstream's published General Firmware and Beta Firmware catalog columns. An unlabeled numeric cloud version is no longer treated as stable; beta or unverified candidates cannot be scheduled as stable upgrades. The General Firmware version is used as the verified stable baseline for device synchronization.

- Backported the upstream `vis-network` view-animation fix introduced in 10.1.4: a pending camera animation is now completed before a new one starts, including when the previous animation has not rendered its first frame. This prevents overlapping animation handlers during repeated topology navigation.

### Security

- Fixed the firmware modal DOM-XSS path by removing the scraped download URL from HTML-string interpolation and assigning it with the DOM API. Consolidated dynamic HTML escaping so both double and single quotes are encoded in text/attribute contexts. Firmware URLs scraped from Grandstream pages are now accepted only after HTML entity decoding, HTTPS/host validation, and a strict plain `.bin` path check; malformed, encoded, or quote-bearing paths and unsafe query characters are rejected.

### Dependencies

- Preserved the bundled, self-hosted `vis-network` 10.1.2 distribution and backported the upstream view-animation correction from 10.1.4; no CDN dependency was introduced.

## [1.6.6] — 2026-10-25

Final package prepared on 2026-10-25. This release retains GWN Networking alerts only; GDMS Unified Communications alert listing is not included because no supported listing endpoint was confirmed in the available API documentation.

### Fixed

- Converted HTML-formatted ticket descriptions to readable plain text in the XLSX Tickets sheet, preserving paragraphs, line breaks, and table field/value rows while keeping descriptions as explicit text cells with wrapping and calculated row height.

- Corrected the `SyncDevices` automatic action to register the canonical PSR-4 itemtype (`GlpiPlugin\Gdmsintegration\Sync`) so GLPI 11/12 can discover it and apply plugin enabled-state checks. Added cleanup for malformed task rows from the previous candidate and automatic repair on plugin activation/runtime initialization.
- Made per-entity synchronization locks release in `finally`, including on early returns and exceptions; lock timestamps now use UTC consistently.
- Fixed operational-history retention cleanup criteria for both client history and action logs so GLPI can delete rows older than the configured cutoff without a PHP array-key error.
- Cron runs now report partial provider/API failures as partial processing, continue with independent entities when one entity throws, and warn about incomplete API credentials rather than silently treating the run as fully successful.
- Reworked the firmware check to parse the official Grandstream catalog plus dedicated official/beta product pages; results now distinguish stable updates, current stable firmware, beta firmware, versions newer than stable, unsupported/unlisted models, and unverified/error states. A missing catalog result is no longer reported as “no update”.
- Identified stable GRP2602/GRP2604 firmware from the official catalog, surfaced `1.0.7.71` for devices on `1.0.7.66`, and blocked automatic stable downgrades for UCM devices running the known `1.0.35.8` beta channel.
- Disabled firmware scheduling unless a newer stable version was verified and a trusted official download/API path is available. GWN catalog fallback versions remain review-only unless the per-device GWN Cloud version check succeeds; devices with missing/malformed installed firmware remain visible as unverified instead of being omitted.
- Added server-side firmware upgrade validation: the requested target must match the latest verified official stable version for that exact UC model and be newer than the installed firmware. Download URLs are resolved again server-side from the current official source or an explicit model mapping; browser-supplied paths cannot select another firmware file, and untrusted or missing download paths are refused. GWN upgrades normalize compact/colonized MAC addresses for matching, preserve the API's existing compact payload format, and require a verified newer stable version from GWN Cloud before scheduling.
- Preserved numeric GWN alert severity codes (including `level=15`) as `unknown` rather than guessing an undocumented numeric mapping (and removed the obsolete numeric-map lookup); documented textual severities continue to normalize by name, while unknown codes are retained in ticket details and surfaced for review at normal priority until Grandstream confirms the API mapping.
- Suppressed repeat diagnostic samples for the same network/alert during one PHP request, deduplicated repeated alert IDs within each response, and prevented automatic ticket creation for historical alerts older than seven days or duplicate alert IDs already referenced by tickets in any status.
- Made the dashboard alert-list endpoint explicitly non-cacheable (including a browser cache-buster) so it always requests the current cloud list; the dashboard hides alerts only when the API explicitly supplies a read/deleted/cleared/inactive state, without guessing based on age. Local dismiss remains a UI-only action because the API does not expose a supported read/delete operation.

- Preserved legacy gettext message identifiers for recovery follow-ups while stripping Markdown markers from translated templates before HTML escaping; updated and recompiled all four locale catalogs.
- Standardized automatically generated ticket descriptions for WAN incidents, offline devices, and cloud alerts with a shared HTML table layout. Automatic recovery follow-ups now use the same HTML-safe formatting instead of Markdown.
- Escaped every dynamic field as UTF-8 plain text before inserting it into the fixed ticket template, then passed generated markup through GLPI's `Glpi\RichText\RichText::getSafeHtml()` sanitizer. No GDMS value is allowed to introduce markup or attributes.
- Used conservative table markup and inline styles, avoiding fixed text/background colors and external CSS so descriptions remain legible across GLPI light/dark themes and typical HTML email clients.

### Dependencies

- Checked the bundled `vis-network` dependency against npm and the upstream release page on 2026-10-24. Version **10.1.2** remains the latest stable published release; no plugin-bundled dependency update was needed. GLPI's own HTML sanitizer is provided by the supported GLPI core, not bundled by this plugin.

## [1.6.5] — 2026-10-12

### Fixed

- Made the device-state unique key entity-aware: new installations use `UNIQUE(entities_id, mac)`, and the upgrade migration replaces the legacy global `UNIQUE(mac)` key. A cloud device can now have independent state rows in multiple GLPI entities without an insert conflict.
- Fixed port snapshot persistence when a parent entity request includes descendant devices. Snapshots now update using each device row's actual `entities_id`; a shared MAC is queried once per request and the result is written to each matching entity row.

### Dependencies

- Revalidated the bundled `vis-network` dependency on 2026-10-12. Upstream stable version **10.1.2** remains current; no dependency upgrade was needed.

## [1.6.4] — 2026-10-12

### Fixed

- Fixed incorrect PBX/UCM information in the SIP device modal when multiple PBXs share a GDMS network name. The modal and topology now reuse one resolver, prefer an unambiguous IPv4 /24 match, and fall back to the GDMS network name only when it identifies exactly one PBX. Ambiguous matches are left unset instead of displaying an unrelated PBX.
- Scoped permanent cleanup of removed GDMS device state and history by both MAC address and `entities_id`, preventing a sync in one entity from deleting records for the same MAC in another entity.

### Dependencies

- Rechecked the bundled `vis-network` release on 2026-10-12. Version **10.1.2** remains the latest stable published version; no dependency upgrade was needed.

## [1.6.3] — 2026-10-11

### Security

- Scoped GDMS device and history reads to the requested GLPI entity, including recursive entity access, across the dashboard, firmware, ports, alerts, uptime calculations, configuration history import, and XLSX history export.
- Added `entities_id` to GDMS operational history with an upgrade migration and best-effort backfill for existing rows. Legacy unmapped history remains in entity 0 and is not exposed to non-global entity views.
- Restricted the XLSX `Tickets` worksheet to `[GDMS]` tickets using the plugin-configured/native GDMS request source, while retaining request source `0` only for legacy GDMS tickets created before native request-source support; each ticket must pass GLPI's `READ` permission and entity-visibility checks before export.
- Reused GLPI's `SpreadsheetValueBinder` and explicitly wrote ticket title/description cells as XLSX strings, so untrusted ticket text cannot be interpreted as a formula.
- Added sensitive GDMS credential/token fields to the plugin's undisclosed field set so GLPI REST responses do not expose encrypted credential material.
- Added entity validation to firmware upgrade, reboot, and factory-reset targets to prevent actions against devices outside the requested entity.

### Fixed
- Fixed warning-state contrast in the SIP device modal: pending/synchronization badges and reboot/factory-reset confirmation buttons now use GLPI-compatible dark text on warning backgrounds.
- Removed the undocumented `fwVersion` field from firmware task creation; the request retains the documented `firmwareDownloadUrl` field. This aligns the payload with the published GDMS `task/add` contract.
- Corrected the 1.6.3 history migration index definition: `entity_date` is now explicitly created on `entities_id,date`, avoiding update failures on existing installations.
- Fixed a GLPI 12 synchronization performance bottleneck where firmware versions were requested sequentially for every network; firmware/version requests now run concurrently with bounded timeouts and targeted fallback retries.
- Reduced synchronization startup overhead by running the external CronTask only for entities that actually have a GDMS configuration row.
- Fetch GWN device inventory pages across networks concurrently, and perform missing serial-number enrichment across networks in bounded batches; partial API failures still prevent authoritative removal processing.
- Replaced serial per-device fallback calls for missing serial-number enrichment with bounded parallel retries and one token refresh attempt, preserving enrichment without adding a full timeout for every failed device.
- Avoided an unnecessary `device/info` API request for offline GWN700 routers; their last known WAN inventory is preserved locally and marked down without waiting on the cloud API.
- Fetch router/switch port inventory in bounded concurrent batches with a concurrent retry, while preserving the original MAC payload sent to the signed Grandstream API and the existing WAN-ticket evaluation flow.
- Prevented the dashboard port endpoint from calling router APIs for APs, phones, or PBX devices; caches explicit no-port results and preserves prior port snapshots after transient failures or while switches are offline.
- Aggregated per-device uptime and chart history in SQL rather than transferring every history row into PHP; normalized MACs and kept the existing chart period and uptime calculations.
- Fixed the GLPI 11/12 `QueryFunction::count()` argument order in uptime and dashboard-history aggregates, restoring non-null chart values and accurate uptime-based health scoring.
- Replaced the dashboard’s per-device model lookup with bulk model-table reads, and batched alert requests across networks without changing alert normalization, pagination, ticket deduplication, or ticket creation rules.
- Limited topology preloading to links sourced by devices in the current API batch instead of loading the entire plugin link table on each synchronization.
- Staggered the initial firmware-check request after the port-status request to reduce contention, while retaining firmware badges and upgrade workflows.
- Reduced transient API wait time by bounding normal requests to a 4-second connection timeout and 12-second total timeout, with at most one retry for retry-safe requests.

- Corrected entity filtering for plugin-owned tables that do not contain `is_recursive`; recursive access now uses the entity IDs already granted in the GLPI session instead of generating invalid `table.is_recursive` SQL.

- Fixed bulk GDMS reboot result handling to use the API's `success` result instead of the nonexistent `ok` key.
- Fixed the 1.6.2 version metadata inconsistency and aligned `setup.php`, `plugin.xml`, release URLs, and translations on 1.6.3.
- Hardened bulk GDMS reboot authorization so every requested device MAC must belong to an entity accessible to the caller before any reboot is sent.
- Hardened the history migration backfill to map legacy rows only when a MAC has a single unambiguous current entity; ambiguous legacy rows remain unassigned.
- Restricted configuration export/import/save targets to entities the current administrator can access.
- Scoped client network lookups and device-state caches by entity, preventing cross-entity reads when network IDs or MAC addresses are supplied directly.
- Scoped the remaining offline-ticket device-state lookup by entity to prevent cross-entity model classification during ticket creation.

### Dependencies

- Aligned the bundled `vis-network` version marker and dashboard cache-buster with the latest stable upstream release, **10.1.2**. The upstream 10.1.1 → 10.1.2 release changes only TypeScript declaration files for CSS imports; no runtime JavaScript changes were made upstream, so the topology API and rendering code remain unchanged.

### Compatibility

- Validated against the current **GLPI 11.0/bugfixes** and **GLPI 12.0/bugfixes** APIs relevant to this release.

## [1.6.2] — 2026-09-16

### Added

- Added a third `Tickets` worksheet to the XLSX history export.
- The worksheet includes GDMS-generated GLPI tickets created within the configured `chart_days` reporting period.
- Added the native GLPI ticket ID as a direct hyperlink to each ticket.
- Added objective ticket details including creation/update dates, status, title, type, urgency, impact, priority, category, request source, requester, assigned technician, linked Grandstream asset, event type, solved/closed dates, and elapsed time when a resolution/closure date exists.
- Added filtering and frozen headers to the `Tickets` worksheet for easier operational review.

### Fixed

- Fixed XLSX history export on GLPI 12 by replacing the removed `Ticket::REQUEST_TYPE` constant with GLPI-compatible `Ticket::INCIDENT_TYPE` and `Ticket::DEMAND_TYPE` constants; this remains compatible with GLPI 11.
- Fixed missing `Tickets` worksheet translations in French, German, and Brazilian Portuguese.
- Added the `Title` translation entry to the master catalog so it is generated consistently for all supported locales.
- Moved partial-client and partial-alert dashboard messages into the plugin translation catalog so they follow the active GLPI language.
- Fixed a UTF-8 mojibake character in the SIP dashboard tooltip.
- Removed the obsolete `GLPI ticket` translation entry that is no longer used by the XLSX exporter.

### Compatibility

- Compatible with **GLPI 11** and **GLPI 12**.

---

## [1.6.1] — 2026-08-19

### Added

- Added a native GLPI request source named `GDMS` for automatically generated tickets.
- Added a configuration selector for the ticket request source, using GLPI's native `RequestType` catalog.
- Added upgrade-safe request-source handling: new installations and untouched configurations default to `GDMS`, while an administrator's selected source is preserved across plugin updates.
- Preserved the `GDMS` request source during plugin uninstallation so historical tickets retain their request source and reinstallations can reuse the same native GLPI entry.
- Fixed the NOC dashboard WAN operational counters so a WAN with a physically active port but no Internet (`connectStatus=0`) is counted as **down**, while retaining the separate **WAN up, no internet** clarification for visibility of the physical link state.
- Fixed WAN no-Internet ticket localization: removed duplicated Spanish/French/German/Portuguese translations in the WAN event description and localized the WAN ticket labels and automatic-generation footer using the plugin translation catalog.
- Fixed automatic offline incident tickets so the configured network ITIL category is applied consistently to network equipment.
- Fixed GWN router WAN detection when the API does not provide a reliable explicit WAN role; WAN-specific metadata is used only as a safe fallback.
- Fixed WAN dashboard totals and traffic aggregation for stored port records with incomplete role data while preserving explicit `role=1` classification for WAN ports.
- Fixed WAN accounting for routers that are offline: the last known WAN inventory is retained and known WAN links are shown as down instead of disappearing from the total.
- Fixed WAN incident handling after a router recovers from an offline state: WAN Link Down incidents are evaluated immediately, while WAN links that are up but without Internet enter the configured debounce before creating a ticket.
- WAN incidents are never created while the parent network equipment is offline; only the device-level offline incident is generated.
- Fixed the NOC dashboard WAN counters and WAN traffic aggregates so LAN ports are not counted as WAN merely because normalized LAN records contain `connectStatus`, `wanType`, `gateway`, or IP fields.
- Fixed WAN no-Internet debounce recovery for states persisted without a `no_inet_since` timestamp.
- WAN ticket handling remains limited to ports explicitly classified as `role=1`, preserving LAN ports out of WAN counts and ticket generation.
- Preserved the configured WAN debounce, failover detection, ticket deduplication, and automatic recovery behavior.
- Replaced spreadsheet-brand wording with neutral **XLSX** terminology across the dashboard, configuration, documentation, metadata, and translations.
- Fixed dashboard and Cloud Alerts tooltips to use GLPI's native `initTooltips()` behavior, including dismissal of the last alert without leaving an orphaned tooltip.

### Compatibility

- Validated with **GLPI 11** and **GLPI 12**.

---

## [1.6.0] — 2026-08-15

### Added

- Migrated plugin-owned classes from the legacy `inc/` layout to PSR-4 namespaced classes under `src/`.
- Moved plugin installation and uninstallation lifecycle hooks to `hook.php`; `setup.php` now remains focused on metadata, prerequisites, runtime initialization and registrations.
- Removed the plugin `front/` entry-point dependency; all public plugin web routes are exposed through GLPI 11/12 Controllers.
- Added a GitHub release check on the plugin configuration page to notify administrators when a newer stable plugin version is available.
- Added the NOC dashboard with compact summary cards for networks and clients, routers, switches, access points, phones/PBX, infrastructure health, and WAN status.
- Added infrastructure health as a historical operational indicator based on availability and synchronization over the configured history period.
- Added WAN diagnostics that distinguish active links with Internet access, active links without Internet access, and down links.
- Added ITIL incident-category selectors for network equipment and Grandstream cloud telephony, using GLPI's `ITILCategory` framework and supporting GLPI 11 and 12.
- Added richer GDMS/GWN API error logging with provider, endpoint, HTTP status, API return code/message, category, duration, and retryability.
- Added a read-only **Grandstream diagnostics** tab for GLPI assets linked to synchronized Grandstream cloud state, with status, SLA tier, availability percentage, network, private/local IP, firmware, clients, last-seen data, and router WAN diagnostics.
- Added safe clickable diagnostic IP addresses: private/local device IPs and stored WAN IPs open their HTTPS management address in a new tab, with IPv4/IPv6 validation and RFC-compatible IPv6 URL formatting.
- Added GLPI/Tabler icons throughout the Grandstream diagnostics tab and kept destructive diagnostics intentionally out of the read-only view.
- Added improved firmware update controls for immediate and scheduled GWN firmware actions.
- Added firmware detection restricted to official/stable releases; beta, RC, alpha, preview, development, and test releases are not treated as actionable updates.
- Added updated documentation covering the dashboard, synchronization, firmware, WAN diagnostics, ITIL categories, logging, and configuration.
- Added Brazilian Portuguese (`pt_BR`) translation for the complete plugin interface.

### Changed

- Completed the GLPI 11/12 Controller migration: all plugin web routes now terminate in `src/Controller/GdmsController.php`, with request/response orchestration delegated to namespaced services under `src/Service/`.
- Removed `src/Controller/EndpointRunner.php` and the obsolete procedural `src/Endpoint/*.php` implementation files; no runtime controller includes endpoint scripts or captures legacy HTTP headers/status codes.
- Exposed mutating routes as `GET`+`POST` (`/sync`, `/bulk`, `/network-location`) to support the documented GLPI 11.0-11.0.6 routing workaround; the service layer rejects non-POST requests for state-changing operations. Firmware keeps `GET` for checks and `POST` for mutations.
- Removed HTTP superglobal access from the synchronization entry path; `Sync::syncEntity()` now receives its caller/source explicitly, so synchronization is no longer coupled to HTTP.
- Replaced direct spreadsheet/config upload superglobals with Symfony `Request`/`UploadedFile` handling and changed history export to a `BinaryFileResponse` with temporary-file cleanup.
- Replaced the configuration page's direct core-user table helper with GLPI's `User` object/query API.
- Removed the redundant **Health** column from the device table so device-level availability and SLA use the same nomenclature as the rest of the dashboard.
- Redesigned the dashboard layout so operational indicators use the same compact card style and additional indicators can flow to subsequent rows responsively.
- Combined the Networks and Clients summary into a single compact card.
- Clarified the dashboard availability label to identify it as the state recorded at the last synchronization, distinguishing it from historical infrastructure health.
- Infrastructure health no longer includes firmware compliance; firmware status is handled independently by the firmware subsystem.
- Firmware status is evaluated only against the current official/stable release returned by the cloud API and does not use beta or pre-release versions to trigger update warnings.
- Updated the topology loader to use vis-network 10.1.1 with cache-busting and safer initialization.
- Updated the README and translation catalogs to document the current 1.6.0 behavior.
- Changed plugin schema management to use GLPI Migration during installation and updates instead of request-time self-healing schema changes.
- Added a GDMS region selector (US/Americas or Europe) and fixed all GDMS API/task endpoints to use the selected fixed allow-listed host.
- Added encrypted cross-process GDMS OAuth token/refresh-token caching with expiry safety margin; refresh-token grant is preferred and password grant is retained as fallback. Tokens are invalidated when configuration is saved.
- Added bounded retry/backoff with jitter for safe API reads on cURL failures and HTTP 429/502/503/504, including Retry-After handling. Destructive actions are not automatically retried.
- Added one controlled token renewal/retry path for long-running safe list/version requests.
- GWN network/list and client/list now paginate instead of silently stopping at the first page. GWN device pagination now reports whether the result is authoritative; partial/truncated results are processed but cannot trigger removal detection.
- GWN device/info enrichment is capped to 40 concurrent requests and falls back to the hardened single-request path on per-request transport/API failures.
- Firmware version checks now use the hardened request path and expose per-network API failures separately through `gwnGetLastFirmwareErrors()` while preserving the existing public result shape.
- Expanded log redaction to cover client_secret, secretKey, refresh_token and password query parameters.
- Removed remaining hard-coded GWN OAPI endpoint strings in favor of `self::GWN_BASE` + the central API version constant.
- GWN alerts are paginated safely; existing callers may still request a small page size.
- GWN client and alert pagination now exposes whether results are complete; dashboard AJAX keeps the existing array response shape and signals/shows partial results without treating them as authoritative.
- Firmware checks now surface per-network GWN API failures in the dashboard instead of silently presenting them as “no update”.
- Synchronization preserves the last known `firmware_latest` value when `/upgrade/version` fails for a network, preventing transient API failures from clearing valid firmware information.

### Fixed

- Replaced spreadsheet-brand wording with neutral **XLSX** terminology across the dashboard, configuration, documentation, metadata, and all translations.
- Fixed the SIP status/DND indicator in the Ports column so its status dot uses the same native Bootstrap tooltip behavior and placement as the network equipment port dots.
- Removed an unreachable duplicate redirect return from `ConfigService` found during the final pre-publication audit.
- Fixed GLPI 11 automatic-action discovery by explicitly registering the namespaced `Sync` itemtype and registering the `SyncDevices` CronTask with `Sync::class`, allowing `cronSyncDevices()` to be resolved correctly by the scheduler.
- Fixed plugin initialization so PSR-4 classes and the configuration route are registered before a user session exists; permission checks remain inside the menu provider and Controllers.
- Fixed GLPI 11.0-11.0.6 Controller method compatibility by exposing mutating routes as `GET`+`POST` and rejecting non-POST requests in the service layer, following GLPI's documented workaround.
- Fixed GLPI 11/12 controller runtime errors caused by using `AbstractController::generateUrl()` (not provided by GLPI's plugin controller base) and by resolving global GLPI classes such as `Session`, `Html` and `Entity` inside namespaced service classes.
- Fixed GLPI 12 plugin activation by avoiding the removed `Hooks::CSRF_COMPLIANT` constant; the legacy `csrf_compliant` hook is now registered only on GLPI 11.
- Localized the Grandstream asset diagnostic tab consistently with the dashboard, including device status and WAN link labels.
- Removed the redundant **Latest firmware** field from the read-only Grandstream diagnostics tab; official firmware detection remains available to the dashboard/firmware workflow.
- Fixed local diagnostic and WAN IP addresses to open the device HTTPS address in a new tab with safe IPv4/IPv6 handling.
- Fixed configuration connection-status badges to use the same compact, readable styling as dashboard device-status badges.
- Fixed the Grandstream diagnostics tab to appear only on assets linked to Grandstream cloud state, added GLPI-style Tabler icons, and changed its IP display to prefer the stored private/local management address instead of the public IP.
- Fixed the Cloud Alerts panel leaving an empty table after the last alert is dismissed.
- Fixed Cloud Alerts dismiss controls leaving their native GLPI tooltip visible after the alert row is removed.
- Fixed the critical-SLA banner layout so its left side and device details remain fully visible and wrap safely at narrow widths or with long device names.
- Fixed dashboard tooltips to use GLPI's centralized `initTooltips()` implementation instead of creating plugin-owned Bootstrap tooltip instances, preserving GLPI's native delay, hover trigger and automatic placement and preventing stacked or orphaned tooltips.
- Aligned all dashboard tooltip markup with GLPI's native pattern (`title` + `data-bs-toggle="tooltip"`), including Export to XLSX, port/SIP indicators, firmware, copy actions and cloud-alert dismiss controls; removed the incompatible `data-bs-title` markup that caused tooltips to remain visible or stack.
- Fixed WAN totals so active WAN links without Internet access are counted as active links instead of being treated as down.
- Fixed the Grandstream diagnostics WAN table to mirror the dashboard connection state, distinguishing link down, online, WAN up without Internet, and unknown WAN connectivity.
- Fixed GWN firmware actions when the API does not provide a selectable version because the cloud service is expected to choose the latest official release.
- Fixed firmware update state so only official/stable releases can become actionable, preventing stale or pre-release firmware data from producing false update warnings.
- Fixed creation of the `last_sync_status` schema field with a valid default value.
- Fixed database concurrency and transaction handling to use GLPI database abstractions instead of raw SQL advisory locks or transaction statements.
- Fixed dashboard layout and wording issues that made operational indicators ambiguous or duplicated.
- Fixed the bulk GDMS reboot endpoint input parsing and made it explicitly POST-only, with CSRF enforcement provided by GLPI's Controller CSRF validation.
- Fixed synchronization CSRF handling by enforcing POST-only behavior in the service layer while relying on GLPI's Controller CSRF validation, including the documented GLPI 11.0-11.0.6 routing workaround.
- Hardened firmware mutation endpoints with explicit GLPI CSRF validation for upgrade, reboot, and factory-reset actions.
- **Safe GDMS partial-pagination handling** — `gdmsGetDevices()` now reports whether the returned list is complete while preserving its existing array return value. Transport failures and non-zero GDMS responses no longer make a partial list authoritative for removal detection. Returned devices are still synchronized normally.
- **5,000-device pagination ceiling no longer causes false removals** — reaching the 50-page safety ceiling with a full page marks the GDMS result as incomplete. The current batch is processed, but `markRemovedDevicesOffline()` is skipped for that cycle so devices beyond the ceiling are never falsely marked offline/removed.
- **Twig output escaping hardened** — device/cloud/GLPI values are now passed to Twig as raw data and escaped by Twig according to HTML/attribute context instead of relying on manual `htmlspecialchars()` plus `|raw`. JavaScript payloads and endpoint URLs are pre-encoded with `JSON_HEX_TAG`, `JSON_HEX_AMP`, `JSON_HEX_APOS`, and `JSON_HEX_QUOT` before the small number of intentional `|raw` script insertions, preventing script-context breakout without changing dashboard behavior.

---

## [1.5.0] — 2026-05-23

### Fixed

- **Entity access check on AJAX endpoints** — `alerts.ajax.php`, `clients.ajax.php`, and `ports.ajax.php` now call `Session::haveAccessToEntity()` after parsing `entities_id`. A user with `config:READ` on entity 1 can no longer query data from entity 2 via `?entities_id=2`.
- **`php://input` capped at 64 KB in firmware.ajax.php** — replaced `file_get_contents('php://input')` with `stream_get_contents(..., 65536)` in both the `upgrade` and `upgrade_gdms` handlers.
- **Missing access control on AJAX endpoints** — `alerts.ajax.php`, `alerts-dismiss.ajax.php`, `clients.ajax.php`, and `ports.ajax.php` checked only `checkLoginUser()`. Any authenticated GLPI user could query GWN alerts, WiFi clients, and WAN port state across all entities. All four now require `config:READ`.
- **Alert dismiss IDs validated** — `alerts-dismiss.ajax.php` now filters IDs through a `preg_match('/^[a-zA-Z0-9_\-]{1,64}$/')` whitelist before forwarding to the GWN API. Arbitrary strings are silently dropped.
- **Port modal labels showed "undefined"** — `STR.gateway`, `STR.dns`, `STR.wanMac`, `STR.txrxPkts`, `STR.linkSpeed`, and `STR.description` were missing from `$js_strings` in `dashboard.php`. Gateway, DNS, WAN MAC, TX/RX packets, link speed, and description rows in the port detail modal now display correctly.
- **`history_import.php` standalone endpoint disabled** — the file now returns HTTP 404 immediately; import is handled exclusively by `config.form.php` which has MIME, size, and transaction controls.
- **`ensureSchema()` runs once per PHP process** — a static flag prevents the ~40 `ALTER TABLE` statements from executing on every dashboard page load under concurrent PHP-FPM workers.
- **XLSX upload size limit configurable** — the 5 MB cap is now a setting ("Max upload size") in the History Import card (1–50 MB, default 5 MB) instead of a hardcoded constant. Stored in `max_xlsx_size_mb` config column.
- **TLS certificate verification restored** — `CURLOPT_SSL_VERIFYPEER` was `false` in `gwnGetFirmwareVersionsBatch()` while the other three curl calls used `true`. All GWN Cloud calls now verify the server certificate.
- **Firmware download URL restricted to Grandstream CDN** — `upgrade_gdms` now validates the `downloadUrl` host against an allowlist (`firmware.grandstream.com`, `fw.gdms.cloud`). Arbitrary URLs including RFC-1918 addresses and `file://` URIs are rejected before being forwarded to GDMS.
- **Offline tickets now open for devices already offline when category flag is enabled** — the sync previously only created offline tickets on an `online→offline` transition; devices that were already offline when `tickets_phone` / `tickets_router` / etc. was enabled never received a ticket. The check now also runs on `offline→offline`, relying on the existing duplicate guard inside `createOfflineTicket()` to avoid double tickets.
- **History import size cap** — XLSX uploads are rejected above 5 MB before being loaded into memory by PhpSpreadsheet, preventing OOM from adversarial files.
- **History import wrapped in DB transaction** — INSERT loop now runs inside `START TRANSACTION` / `COMMIT`; any failure triggers `ROLLBACK`, leaving the history table in a consistent state.
- **Rate limiting moved to database** — reboot and factory-reset cooldowns are now stored in `last_reboot_at` / `last_factory_reset_at` columns on the device row instead of `$_SESSION`. Cooldown survives session reset, new browser tabs, and direct `curl` calls.
- **API tokens redacted from log files** — `access_token`, `token`, and `Authorization` query-string values are replaced with `[REDACTED]` before being written to `gdmsintegration.log`, even in verbose/debug mode.
- **`visnetwork_url` escaped in Twig** — changed from `|raw` to `|escape('html_attr')` in `dashboard.html.twig`. (defence-in-depth)
- **Factory reset requires `config:PURGE`** — previously required only `config:UPDATE` (standard technician right). Now requires the higher `PURGE` right, restricting factory reset to administrators and profiles explicitly granted that permission.
- **Server-side rate limiting for destructive device actions** — reboot is limited to once per 60 s per device per user session; factory reset is limited to once per 5 min per device per user session. Bypass via direct POST is blocked server-side regardless of the frontend confirmation UI.
- **File upload MIME validation** — history XLSX and config JSON uploads now verify the actual file magic bytes via `finfo(FILEINFO_MIME_TYPE)` instead of trusting the client-supplied `Content-Type`. Rejects non-XLSX files uploaded to the history importer and non-JSON files uploaded to the config importer before any parsing occurs.

### Removed

- **Webhook receiver removed** — `front/webhook.php` and all related infrastructure (stateless path registration, `webhook_secret` config field, HMAC validation logic, locale strings) have been removed. The cron sync and dashboard manual sync provide equivalent coverage without exposing an unauthenticated HTTP endpoint. The `webhook_secret` database column is dropped automatically on first load via `ensureSchema()`.

---

## [1.4.3] — 2026-05-22

### Fixed

- **Accessibility warnings — label/input associations** — all `<label>` elements in the config form now have `for` attributes pointing to their corresponding field `id`. Inputs that lacked an `id` received one. The Entity dropdown heading was changed from `<label>` to `<p>` (no single target field). Eliminates 16 browser accessibility warnings on the config page.
- **Accessibility warnings — dashboard search field** — the Vue filter bar search `<input>` now has `id="gdms-device-search"` and `name="search"`, resolving the "form field has neither id nor name" browser warning.
- **Accessibility warnings — firmware schedule label** — the "Schedule for" label in the firmware upgrade modal now has `for="gdmsFwDatetime"`, linking it to the flatpickr date input.

### Improved

- **vis-network updated to 10.1.0**.

---

## [1.4.2] — 2026-05-20

### Added

- **Factory reset for UC phones/ATAs** — the phone SIP detail modal now includes a Factory Reset button (before the Reboot button) with a prominent danger alert explaining the consequences. The button requires two clicks (second click turns yellow "I understand — Reset now", auto-reverts in 6 s) to prevent accidental execution. Calls GDMS `task/add` with `taskType=2`. Requires `config:UPDATE` permission. -BETA - THIS FEATURE MAY FAIL.

### Fixed

- **Firmware scheduler date/time picker did not update the field after selection** — `altInput: true` combined with `wrap: true` caused flatpickr to insert a hidden secondary input inside the Bootstrap `btn-group`, leaving the visible field blank after picking a date or time. Removed `altInput`/`altFormat`; the original `data-input` field now updates directly with `d/m/Y H:i` format. Schedule submission is unaffected (reads `selectedDates[0]`) - BETA - THIS FEATURE MAY FAIL.
- **GWN device disappears intermittently** — when the GWN Cloud ap/list request for one network timed out, the plugin treated that network as having zero devices and deleted their state records, causing devices to vanish from the dashboard until the next successful sync. `gwnGetDevices()` now returns `false` on any per-network failure, which triggers the existing removal guard so no state is deleted during a partial API failure.
- **Restart devices** — an immediate execution task is scheduled to restart the device. -BETA - THIS FEATURE MAY FAIL.
- **JSON Export** — now export and import correctly.

### Improved

- **Firmware modal — CDN-only devices show "Latest available"** — phones/ATAs (GRP, HT, WP, etc.) have no firmware version page on grandstream.com; the modal now displays "Latest available" instead of the raw CDN filename. Version sent to GDMS task is left blank when only a download URL is known, avoiding the previous incorrect behaviour of sending the current firmware version as the target.
- **Firmware check_all — parallel GWN version fetch** — `check_all` now fetches firmware versions for all GWN networks in a single parallelised `curl_multi` batch instead of one sequential HTTP call per network, matching the behaviour of the existing `check` action. Reduces latency proportionally to the number of configured networks.
- **Twig + Vue 3 frontend** — `front/dashboard.php` and `front/config.form.php` converted to standalone Twig templates (`templates/dashboard.html.twig`, `templates/config_form.html.twig`). PHP data layer and HTML presentation fully separated. Vue 3 filter bar replaces inline JS DOM manipulation. Compatible with GLPI 11 and GLPI 12.

---

## [1.4.1] — 2026-05-13

### Added

- **History import from XLSX** — new card in Configuration lets operators restore availability history from a previously exported `gdms_history_*.xlsx` file (renamed from `gdms_disponibilidad_*.xlsx`). Device-days that already have data are skipped (non-destructive). Each imported day generates 100 synthetic records spaced ~14 min apart so the daily online/total ratio exactly reconstructs the original percentage (±1 %).
- **Plugin configuration export** — download all plugin settings as a JSON backup file. An optional checkbox includes API credentials (username, keys, secrets) in the export for full migration scenarios.
- **Plugin configuration import** — restore settings from a previously exported JSON backup. Credentials are only written when the source file explicitly included them; all other imports leave stored secrets unchanged.
- **Firmware modal — device name and private IP** — modal header now shows the device name and its private IP (clickable link) so the operator knows which device they are updating without scrolling the table.
- **Firmware modal — copy MAC with one click** — clicking the MAC code in the modal copies it to the clipboard; shows a brief "Copied!" confirmation.
- **Firmware modal — firmware downloads link** — info note now includes a direct link to grandstream.com/support/firmware that opens in a new tab.
- **Firmware modal — beta-only devices show selectable version** — for GDMS-managed phones whose firmware page only has a beta channel (GRP260x, WP8x6, HT8xxV2, GCC6xx), the available version is now shown as a pre-selected radio button instead of a text note, making the scheduled version clearly visible - BETA - THIS FEATURE MAY FAIL.
- **Topology — phone → PBX edges** — phones are now connected to their UCM/GCC PBX in the vis-network topology graph based on shared network name; lines are drawn automatically with no extra queries.
- **Topology — localised node status** — node tooltips now use the active UI language for "Online"/"Offline" instead of hard-coded English.
- **Firmware update in progress indicator** — after a successful upgrade request the firmware version cell shows "Updating…" instead of going blank; reverts to the real version on the next sync.

### Fixed

- **CSRF double-upgrade failure** — second firmware upgrade in the same session failed with CSRF error. Root cause: GLPI 11 consumes single-use form tokens but preserves `X-Glpi-Csrf-Token` header tokens (`preserve_token: true`). All firmware upgrade fetches now send `X-Requested-With: XMLHttpRequest` + `X-Glpi-Csrf-Token` header; the body token field is removed.

### Improved

- **Sync performance** — eliminated up to 3 DB round-trips per device: device state is loaded once into an in-process PHP cache (`primeCache()`) so `getState()` and `saveStateWithNetwork()` skip per-device `find()` calls; existing topology links are pre-loaded into a PHP set so link deduplication is a hash lookup; all history snapshots are flushed in a single bulk `INSERT` at the end of the loop instead of one per device. Expected reduction: ~35 % fewer queries on a 35-device account.
- **vis-network updated to 10.0.3**.

---

## [1.4.0] — 2026-05-10

### Added

- **Phone SIP status dot** — phones show a colour-coded 9 px dot in the Ports column (green = SIP registered, red = unregistered; dimmed when offline). Clicking opens a SIP detail modal with: SIP status, extension, site, private IP (clickable), public IP (WHOIS link), last seen, PBX/UCM IP, Do Not Disturb, provisioning sync status + error, scheduled task.
- **Phone SIP dot tooltip** — hovering the SIP dot shows a native tooltip: SIP state, extension (if any), Do Not Disturb flag.
- **PBX / UCM in phone modal** — SIP modal shows the UCM/GCC device in the same network as a clickable private IP link with device name. Matched by `siteName`; no extra API call.
- **ATA / HT devices show phone modal** — any device whose model prefix matches the phone list (HT, GRP, GXP, GXV, GXW, WP, DP, GHP, GVC, GSC, GDS) renders the SIP dot and modal regardless of GLPI itemtype (Phone or NetworkEquipment).
- **GDMS provisioning fields synced** — four new fields from `device/list` persisted per device: `dnd`, `is_synchronized`, `sync_failure_msg`, `scheduled_task`.
- **`accountStatus` → SIP status mapping** — `accountStatus` (1 = registered) now mapped to `sip_status`; was previously unpopulated.
- **`lastTime` → last seen fallback** — GDMS `lastTime` string used as `last_seen` when GWN `lastSeen` epoch is absent.
- **IPv4/IPv6 display preference** — new "Private IP display" config setting (IPv4 preferred by default); fallback to other version when preferred is absent; both shown as clickable links when both present.
- **IPv6 addresses clickable** — IPv6 in the Private IP column rendered as `http://[addr]/` links (RFC 2732).
- **Correct IPv4/IPv6 routing at sync** — `privateIp` values containing `:` stored in `ipv6` column instead of `private_ip`.

---

## [1.3.8] — 2026-05-09

### Fixed

- **GLPI 11/12 compatibility** — replaced removed `Html::displayRightError()` with `throw new \Glpi\Exception\Http\AccessDeniedHttpException()` in `front/history_export.php`; compatible with both GLPI 11 and 12.
- **GLPI 11/12 compatibility** — replaced non-existent `Html::forbidden()` with `throw new \Glpi\Exception\Http\AccessDeniedHttpException()` in `front/dashboard.php`; method never existed in either GLPI version.
- **GLPI 12 compatibility** — `Hooks::CSRF_COMPLIANT` registration in `setup.php` now guarded with `defined()` check; constant was removed in GLPI 12 causing a PHP fatal error on plugin load.
- **GLPI 12 compatibility** — replaced `$DB->doQueryOrDie()` with `$DB->doQuery()` in `setup.php` (install/uninstall); method was removed in GLPI 12. Both methods throw on error so behavior is identical across versions.
- **GLPI 11/12 compatibility** — fixed `$rightname` PHP compile error; GLPI 12 added `string` type to `CommonGLPI::$rightname` while GLPI 11 leaves it untyped — PHP requires child type to match parent exactly. Introduced `PluginGdmsintegrationBaseGLPI` and `PluginGdmsintegrationBaseTM` abstract shim classes with conditional type declaration (`GLPI_VERSION >= 12`); all five plugin classes now extend the appropriate shim and inherit `$rightname` without redeclaring it.

---

## [1.3.7] — 2026-05-03

### Security

- **Credential redaction in debug logs** — GWN OAuth token request URL and token response are no longer logged verbatim. Debug output now shows only `appID` and `expires_in`, preventing `client_secret` and `access_token` from appearing in `files/_log/gdmsintegration.log` even when verbose mode is enabled. (OWASP A02/A09)
- **Advisory lock queries use escaped identifiers** — `GET_LOCK`/`RELEASE_LOCK` raw SQL queries in the sync engine now call `$DB->escape()` on the lock name, following defense-in-depth for all raw query parameters. (OWASP A03)
- **Webhook signature mismatch returns 204** — failed HMAC verification no longer returns HTTP 403 (which confirmed the endpoint existed and the signature was checked). Now returns `204 No Content`, removing the oracle useful for probing or brute-forcing. (OWASP A07)
- **Webhook GET handler removed** — the unauthenticated `GET` health-check response that disclosed plugin name and endpoint path has been removed. Non-POST requests now receive `405` with no body. (OWASP A05)
- **Webhook payload logging scoped** — log line now records only `entity`, `mac`, and `status` rather than up to 500 chars of raw JSON payload. (OWASP A09)
- **Firmware endpoint requires READ right** — `firmware.ajax.php` read actions (`check`, `check_all`) now require `Session::checkRight('config', READ)` instead of a plain session check, preventing any authenticated GLPI user from querying firmware status of all devices. (OWASP A01)

---

## [1.3.6] — 2026-04-29

### Added

- **Ticket creation by device type** — new "Ticket creation by device type" config section with five independent toggles: IP Phones (GRP/GXP/GXV/WP), Routers (GWN7001/7002/7003), Switches (GWN7800/GSS), Access Points (GWN76xx), and IP PBX / UCM (UCM/GCC). All enabled by default for backward compatibility. Disabling a toggle suppresses offline incident tickets for that device category; ticket resolution remains unaffected so existing open tickets still auto-close. Translated in es_MX, fr_FR, de_DE.
- **GLPI asset name on tickets** — offline and WAN-down ticket subjects now use the GLPI asset name when the device is already registered in GLPI. Falls back to the GDMS cloud name for unregistered devices.
- **Private IP in offline tickets** — offline incident ticket body now includes the device's private/LAN IP alongside the public IP.
- **Dashboard UX improvements** — device name and Critical SLA banner links now open in a new browser tab; private IP cell is clickable and opens the device's admin page (`http://<private_ip>`) in a new tab; model, MAC, and serial cells copy their value to the clipboard on click (brief ✓ flash confirms the copy).

---

## [1.3.5] — 2026-04-23

### Added

- **Disable WAN port tickets** — new config toggle `wan_tickets_enabled` (enabled by default). When turned off, the plugin stops opening incident tickets for WAN link-down and no-internet events entirely. Debounce timers and port state tracking continue normally so the feature can be re-enabled at any time without side-effects. Resolved tickets are still closed automatically. Active regardless of sync method (cron or manual). Translated in es_MX, fr_FR, de_DE.

---

## [1.3.4] — 2026-04-22

### Fixed

- **False WAN tickets on all ports** — WAN port ticket loop iterated every port in `wan_ports_json` including LAN ports (role=0). LAN link-down events now correctly skipped via `role != 1` guard at the top of the loop.
- **Non-router devices treated as routers** — `$is_gwn_router` used `!$is_gwn_switch` as the only exclusion, so APs (GWN76xx) and any NetworkEquipment with a `networkId` could enter the router WAN port code path. Now uses explicit `preg_match('/^GWN700[123]/i', $gdms_model)` — only GWN7001/7002/7003 trigger WAN port monitoring.

### Added

- **Asset user as ticket requester** — when a GLPI asset has a user assigned (`users_id`), that user is set as requester on auto-generated offline and WAN-down tickets. Takes priority over the entity-level default requester configured in plugin settings.
- **WAN no-internet debounce** — new config option `wan_debounce_seconds` (default 300 s, range 0–3600). When `connectStatus` drops to 0 (internet lost) the plugin waits the configured number of seconds before opening a ticket. Prevents false alerts caused by transient high-latency events that momentarily fail the router's internet reachability test. Physical link-down events (Case A) are never debounced. Timer is stored inside `wan_ports_json` and survives across sync cycles. Setting to 0 restores the previous immediate-open behaviour. Translated in es_MX, fr_FR, de_DE.

---

## [1.3.3] — 2026-04-18

### Added

- **Ticket location** — auto-created offline and WAN tickets inherit `locations_id` from the linked GLPI asset when set.
- **Sortable dashboard table** — Device Name, Type, Model, Network, Status, Clients, Avail. %, and SLA headers are clickable (↑/↓). Click again to reverse direction.
- **Default table order** — network devices (routers, switches, APs) listed before phones; within each group sorted by name.
- **Sort persistence** — active sort column/direction stored in URL query string (`?sort=col&dir=asc`); survives reload and is shareable.
- **Reset sort button** — "Reset sort" button appears in Devices card header when a column sort is active; restores default order.
- **`slaLabel(float $uptime)`** — new static helper on `PluginGdmsintegrationSync`; dashboard now calls `calculateUptime()` only once per device instead of twice.

### Fixed

- Ticket body field labels ("Serial", "Network", "Last uptime", "Detected") were hardcoded in Spanish — now use `__()` and are translated in all locales.
- Empty-row fallback in device table had wrong `colspan="13"` — corrected to 15.

### Changed

- WAN ticket legacy-match code (pre-1.2.8 fallback) removed — only marker-based matching used.
- Ticket urgency now checks device model prefix — only GWN7001/7002/7003 routers get High(4); switches, APs, and phones get Medium(3) as intended.
- Locales updated: 8 new strings — "Last uptime", "Detected", "Reset sort", "DHCP", "Static" (→ localized), "PPPoE", "PPTP", "L2TP". 228 strings total.

### Performance

- Dashboard uptime calculation reduced from N queries (one per device) to 1 batch query via new `calculateUptimeBatch()` method.

### Fixed

- Ticket body "IP" row label was hardcoded — now uses `__('IP', 'gdmsintegration')`.
- WAN type labels in port modal ("DHCP", "Static", "PPPoE", "PPTP", "L2TP") were hardcoded JS strings — now injected from PHP via `__()`.
- "No history" devices (new, never synced) assigned `sla_rank=3` (Critical) — now get rank 4 (N/A) when device is online with zero history, keeping them out of the Critical tier in sort.
- `history_export.php` entity access check — validates `entities_id` against user's accessible entities, not just global config read right.
- `gdmsGetDevices()` now logs a warning when the 50-page / ~5000-device ceiling is hit so the operator knows the list was truncated.

---

## [1.3.2] — 2026-04-15

### Fixed

- **GLPI version constraint** — `plugin_version_gdmsintegration_check()` returned incompatible for GLPI 11.x installs that resolved to a minor version outside the previously declared range. Bumped version to 1.3.2 to clear the constraint conflict.

---

## [1.3.1] — 2026-04-12

### Added

**Backend**

- **ipv6** — IPv6 address (GWN APs, routers)
- **private_ip** — LAN/private IP (GDMS UC phones)
- **sip_extension** — SIP extension number extracted from device/detail lineInfo
- **location** — Physical location/site from GDMS or GWN API

**API extraction**

- **gwnGetDevices** extracts ipv6/ipv6Address and location/site from ap/list response
- **gwnGetAlerts** normalizes basicDataKey → category, detailMap.reason, detailMap.port_id, detailMap.deviceType

**WAN port summary** 9 new fields per port — wanType, gateway, gatewayStatus, firstDns, secondDns, wamMac, portIpv6, isCombo, txPackets/rxPackets

**Sync** passes ipv6, private_ip, sip_extension, location through to saveStateWithNetwork

**Dashboard**

- **IP cell** shows private IP as secondary line + IPv6 below
- **Uptime tooltip** shows Location if set
- **Status cell** shows SIP Extension badge alongside SIP Reg/Unreg
- **Port modal** gateway, DNS (first+second), WAN MAC, IPv6, packet counters
- **Alert table** added Device column, category/reason/port_id shown below description

## [1.3.0] — 2026-04-11

### Added

- **Cloud Alerts panel — dismiss button.** Each alert row in the Cloud Alerts panel now has an × button. Clicking it hides the row immediately (optimistic local dismiss). Alerts reappear on next page load because the GWN Cloud API does not expose a programmatic alert-deletion endpoint — this is expected behaviour and not a bug.
- **Switch LAN port status.** GWN78xx / GSS switches now fetch real-time port state via `/switch/portInfo` during sync and store it in `wan_ports_json`. Port dots and the detail modal on the NOC dashboard display link state, speed, port type (GE/SFP), custom label, description, VLAN, and per-port TX/RX bytes for every switch port. The live-API fallback in `ports.ajax.php` also routes to the switch endpoint when stored state is absent.
- **GWN firmware update badge from cloud data.** During sync, `/upgrade/version` is now called once per GWN network and the latest available firmware is stored in the new `firmware_latest` column. The update badge in the dashboard is shown immediately on page load for any GWN device where the stored firmware differs — no async scraper call needed.
- **WiFi client detail modal.** Clicking the Clients badge on any GWN AP row opens a modal with the real-time client list from `/client/list`: hostname, IP, MAC, band, SSID, RSSI (colour-coded), TX/RX rates.
- **Cloud Alerts panel.** A new "Cloud Alerts" card is shown on the dashboard for GWN-configured entities. Alerts are fetched from `/alert/list` across all managed networks 4 s after page load and displayed in a table (time, severity, device, description).
- **SIP registration status.** For GDMS UC phones, a batch call to `/device/detail` now runs during sync and stores the SIP registration state (`registered` / `unregistered`) in the new `sip_status` column. The Status column in the dashboard shows a small SIP badge for phone rows.

### Fixed

- **Cloud Alerts panel not rendering.** The `alertsBody.innerHTML` assignment was missing after the `forEach` loop that built the table rows. The alerts panel always showed the loading spinner and never displayed the alert table. Fixed by closing the table markup and assigning the result to the container.
- **CSRF error on alert dismiss.** The dismiss endpoint (`alerts-dismiss.ajax.php`) was called without a valid CSRF token, causing GLPI 11's `CheckCsrfListener` to reject every request and log an error. Since GWN Cloud provides no working dismiss API (the `/alert/dismiss` endpoint returns HTTP 404), the server-side call has been removed entirely. Dismiss is now local-only: the row is hidden in the DOM on click. The log noise is eliminated.
- **`$config_data` undefined in `syncDeviceList()`.** The router/switch port-info API calls inside the per-device loop referenced `$config_data` which was never assigned, causing the port-info fetch to silently skip on every sync. Fixed by loading config at the top of `syncDeviceList()` via `getConfigByEntity()`.
- **GDMS UC token fetched on every sync.** Added in-process cache (`$gdmsTokenCache`) mirroring the existing GWN pattern. Token reused for the full process lifetime until 30s before expiry; avoids a redundant OAuth round-trip per sync cycle.
- **Double signature calculation in `gwnGetRouterPortInfo`.** `gwnBuildSignature` was called twice with different timestamps; first result discarded. Removed the dead first call — timestamp and signature now computed once.
- **WAN ticket never opens when port is already down on first sync.** The ticket comparison block was guarded by `!empty($prev_ports_json)`, which completely skipped all ticket logic — including the "first-seen bad port" path — whenever no previous WAN state existed. Removed the outer guard; `$prev_map` is now an empty array when there is no prior state, so every port on first sync correctly falls into the `!$prev_wp` branch and opens a ticket if `link=0` or `connectStatus=0`.

## [1.2.7] — 2026-04-07

### Fixed

- **WAN ticket not created for already-down port.** When a WAN port was already in a failed state (`link=0` or `link=1`+`connectStatus=0`) the first time the plugin synced a device, no ticket was opened because the transition check required a previous state to compare against. Fixed: if no previous port state exists (first sync or newly added port) and the port is already in a bad state, a ticket is opened immediately without requiring a prior-good-state transition.
- **WAN ticket not auto-resolved after first-sync port recovery.** As a consequence of the above, ports that recovered after a first-sync down state had no ticket to resolve. Both are now handled consistently.
- **LAN port modal missing info for active ports.** Active LAN ports showed only "Status: Link up" with no additional data, while inactive ports showed at least speed info. Fixed: active LAN ports now show negotiated link speed (highlighted in green), custom port label (`portCustomName`), and port description (`portDesc`) when available. All LAN ports continue to show link speed, port type (GE/SFP) and status.

## [1.2.6] — 2026-04-04

### Fixed

- **`DBmysqlIterator` raw query error.** GLPI 11 prohibits calling `$DB->request()` with a raw SQL string (`Building and executing raw queries with the DBmysqlIterator::execute() method is prohibited`). The advisory lock calls for ticket idempotency used `$DB->request("SELECT GET_LOCK(...)")` and `$DB->request("SELECT RELEASE_LOCK(...)")`. Replaced with `$DB->doQuery()` + `$DB->fetchAssoc()` which is the correct GLPI 11 API for raw utility queries. Affected: `createOfflineTicket()` and `createWanDownTicket()`.

## [1.2.5] — 2026-04-03

### Added

- **WAN "link up / no internet" ticket.** Detects when a WAN port stays physically connected but loses internet connectivity (`linkStatus=1` + `connectStatus=0`). Opens a separate incident ticket with title suffix "No Internet" and urgency High. Duplicate guard and advisory lock apply equally.
- **WAN ticket auto-resolve.** When a WAN port recovers (link up + internet confirmed), any open WAN ticket for that port is automatically closed with a followup note — same behaviour as device offline/online auto-resolve.
- **Failover note in WAN tickets.** When a WAN port goes down, the ticket body includes "Failover → \<ISP name\>" if another WAN port on the same router has verified internet.
- **Per-port traffic in port modal.** Upload / download byte counters from the GWN `portInfo` aggregate are stored in `wan_ports_json` during sync and displayed in the WAN port cards.
- **Traffic ↑↓ column.** Shows WAN aggregate traffic per device (sum of all WAN port `txBytes`/`rxBytes`). Falls back to device-reported usage for non-router devices. Tooltip clarifies the data source and measurement period.
- **Clients column.** Shows the number of connected wireless clients per device.
- **Last sync timestamp.** Dashboard header shows "Last sync: X min ago" derived from a `last_sync_at` field written to the config table after every successful sync cycle.
- **Critical SLA banner.** A prominent warning banner appears above the device table whenever any device reaches Critical SLA tier and is currently offline, listing each affected device with its uptime percentage.
- **`PluginGdmsintegrationUtils::ensureSchema()`** — single authoritative source for all upgrade-safe `ALTER TABLE … ADD COLUMN IF NOT EXISTS` statements, called from both `setup.php` and `dashboard.php`. No more duplicate ALTER lists.
- **Locales up to date.** `.pot` regenerated from source (172 strings). All `.po` files merged and recompiled. New strings fully translated in `es_MX`; `fr_FR` and `de_DE` retain existing coverage.

### Fixed

- **`$DB` undefined in `syncEntity()`.** `global $DB;` was missing, causing `Call to a member function update() on null` on every cron run and "Sync now" click. Fixed.
- **Clients column invisible in dark theme.** Badge changed from `bg-secondary` to `text-bg-info`.
- **Traffic column showed wrong values.** `upload`/`download` from `ap/list` is wireless client traffic, not WAN throughput. Column now uses WAN port aggregate (`txBytes`/`rxBytes`) which correctly shows hundreds of GB to TB for routers.
- **README sync lifecycle table** — status labels corrected to English ("Online" / "Offline").

### Changed

- **WAN ticket titles** follow the format `[GDMS] <Device> — WAN <Port> (<ISP>): Link Down` or `: No Internet`.
- **Sync log summary** now reports: `Sync summary — entity=0 total=7 removed=1`.
- **State transition log** notes when a device persists offline: `prev=offline → new=offline — no ticket (persists offline)`.
- `markRemovedDevicesOffline()` returns the count of purged devices for use in the log summary.

## [1.2.4] — 2026-04-03

### Fixed

- **Any device not present in the cloud is permanently purged from the plugin on the next sync.** On every sync cycle, any MAC or serial that is no longer returned by the GDMS/GWN API — regardless of when it was added or which plugin version was running when it was created — is deleted from `glpi_plugin_gdmsintegration_devices` and `glpi_plugin_gdmsintegration_history`. This includes devices that were left as "offline" ghosts by previous versions. The device disappears immediately from the dashboard, the uptime chart, and all SLA/availability calculations. The corresponding GLPI asset (NetworkEquipment / Phone) is never touched. If the device is re-added to the cloud in the future, the next sync inserts it fresh and re-links it to the existing GLPI asset via serial / MAC match.
- **No ticket on cloud removal or network change.** Removing a device from the cloud account, moving it between networks, or any other administrative cloud action no longer triggers an incident ticket. Tickets are only created on genuine device reachability transitions (`online → offline`) or WAN port link-down events.
- **Removed `alreadyOffline` hack.** Devices that stay offline across successive syncs no longer re-attempt ticket creation. The existing open-ticket guard is now the sole protection against repeat tickets for persistently offline devices.
- **Idempotent ticket creation (race condition fix).** Two users refreshing the dashboard simultaneously could cause two concurrent syncs to both pass the duplicate-ticket guard and open two tickets for the same offline device. This is now prevented with a per-asset MySQL advisory lock (`GET_LOCK` / `RELEASE_LOCK`) wrapping the guard check and ticket creation atomically. Only the first process acquires the lock; the second detects contention and skips.
- **Ticket entity matches device entity.** Incident tickets (offline and WAN-down) are now opened under the `entities_id` of the GLPI asset, not the sync configuration entity. This ensures the ticket appears in the correct location/branch tree.

## [1.2.3] - 2026-03-29

### Fixed

- **Removed devices stay visible on dashboard** — `syncEntity()` now collects all MAC addresses returned by the API in a given cycle (`$seen_macs`). After both GWN and GDMS batches complete, `markRemovedDevicesOffline()` queries the plugin DB for any device whose MAC was not present in the cycle, marks it `offline`, writes a history entry, and opens an incident ticket if it was previously `online`. This handles device deletion from GWN Cloud / GDMS without any manual intervention in GLPI.
- **TIMESTAMP DST crash on cron** — all `date('Y-m-d H:i:s')` calls in `sync.class.php`, `dashboard.php`, and `history_export.php` replaced with `gmdate()`. On hosting environments with `Europe/London` timezone (and any DST-observing timezone), the MySQL 1299 *Invalid TIMESTAMP value* warning fired every cron run on the DST transition day when local times 01:00–01:59 don't exist. Using UTC avoids the gap entirely.

### Changed

- **ECharts 5 replaces Chart.js** — the availability history chart now uses GLPI's bundled ECharts 5 library (`lib/echarts.js`) instead of the previously self-hosted Chart.js 4.5.1. Automatically adapts to GLPI's dark/light theme via `data-bs-theme`. Removed `front/chartjs.php`, `js/chart.umd.min.js` and the corresponding stateless route.
- **GLPI's native Flatpickr replaces bundled copy** — the firmware schedule datetime picker now uses GLPI's own Flatpickr 4.6 instance (loaded via `Html::requireJs('flatpickr')`). Removed `front/flatpickr.php`, `front/flatpickrcss.php`, `js/flatpickr.min.js`, `css/flatpickr.min.css` and their stateless routes. The `css/` directory has been removed entirely.
- **Cron frequency reduced to 10 minutes** — the `syncDevices` automatic action is now registered and force-updated to run every 10 minutes on install/upgrade (previously 30 minutes).

---

## [1.2.2] - 2026-03-28

### Fixed

- **Firmware modal title size** — the modal header was rendered at a smaller size than other modals due to a spurious `fs-6` Bootstrap class. Removed; title now uses the standard `h5` size consistent with the rest of the UI.

- **`taskType` corrected for GDMS firmware upgrade** — `task/add` was being sent with `taskType: 2` (Factory Reset) instead of `taskType: 1` (Upgrade), causing GDMS to reject the request with `reset task not support ucm`. All GDMS upgrade tasks now use `taskType: 1`.
- **Button text colors in firmware modal** — `btn-success` now carries an explicit `text-white` class and `btn-warning` carries `text-dark` to prevent dark-theme overrides from making text invisible. The beta version code color was also changed from a hardcoded hex to a CSS variable (`--bs-warning-text`) so it adapts to the active GLPI theme.
- **Action buttons stacked vertically** — the three action buttons in the firmware modal footer (Apply now, Schedule, Close) are now arranged vertically with full width (`w-100`) so that translated labels are never truncated.
- **Datetime picker replaced with Flatpickr** — the native `datetime-local` input (which renders differently in every browser and has no time picker on some platforms) is replaced with Flatpickr 4.6.13 served locally from `js/flatpickr.min.js` and `css/flatpickr.min.css` (same stateless-route pattern as Chart.js and vis-network). The picker shows a calendar + 24 h clock, enforces a minimum date of now + 5 minutes, and adapts its color scheme to the active GLPI theme via CSS variable overrides.

### Changed

- **GDMS firmware upgrade modal — version display** — for GDMS-managed devices (UCM / GCC / GRP / WP / HT), the beta firmware version is now shown as informational text only rather than a selectable radio button. A blue alert note explains that GDMS applies the latest firmware available in its own repository regardless of the version passed in the API call. GWN devices retain the full radio-button selector for both official and beta versions.

- **Locale strings** — added `GDMS managed` and the repository note string to all five locales (es_MX, fr_FR, de_DE, en_US, en_GB).

---

## [1.2.1] - 2026-03-28 - NOT RELEASED

### Added

- **Firmware updates for all device types** — the firmware check and upgrade flow now covers every Grandstream device family in the dashboard, not only GWN routers. This applies uniformly to:
- **GWN routers, switches, and APs** — version data comes from the GWN Cloud API (`/upgrade/version`), same as before.
- **UCM / GCC PBX appliances** — version data scraped from `grandstream.com/support/firmware` (UCM6300/UCM62xx/UCM61xx/UCM6510/GCC601x/GCC602x pages).
- **GRP IP phones** — version data scraped from the GRP260x firmware page.
- **GXV video phones** — version data scraped from the GXV34xx firmware page.
- **WP Wi-Fi phones** — version data scraped from the WP8x6 firmware page.
- **HT ATAs** — version data scraped from the HT8xxV2 firmware page.
- **Official + Beta firmware options in upgrade modal** — the firmware upgrade modal now shows both the official and beta versions when available for the device's model family. The user selects which version to install via a radio button before clicking Apply or Schedule. The `Official firmware` badge (green) marks the stable release; the `Beta firmware` badge (yellow) marks the pre-release.
- **Upgrade applies to all device families (ASAP or scheduled)** — the Apply now (ASAP) and Schedule update buttons work identically for all device types:
- GWN devices call the existing GWN Cloud `/upgrade/add` endpoint.
- All other devices (UCM/GCC/GRP/GXP/WP/HT) create a GDMS UC `task/add` task with `taskName=UPGRADE` and the selected firmware version. The GDMS task supports both immediate and scheduled execution via the `scheduleTime` field (milliseconds epoch).
- **`firmware.ajax.php?action=check_all`** — new AJAX action that fetches firmware versions for all tracked devices in one call. GWN devices use the GWN Cloud API; UC/phone devices use scraping with a per-slug cache to avoid duplicate HTTP requests for the same model family.
- **`firmware.ajax.php?action=upgrade_gdms`** — new AJAX action that creates a GDMS upgrade task for UC and phone devices. Accepts `mac` (colon or plain format), `version`, and optional `scheduleMs`.
- **`PluginGdmsintegrationAPI::gdmsCreateUpgradeTask()`** — new method in `api.class.php`. Uses a different HMAC signature scheme from `device/list`: `SHA256(&access_token=…&client_id=…&client_secret=…&timestamp=…&SHA256(body)&)`.
- **`PluginGdmsintegrationAPI::scrapeFirmwareVersions()`** — new method that fetches the official and beta firmware pages from `grandstream.com/support/firmware/{slug}-official-firmware` and `{slug}-beta-firmware` and extracts the version string via regex. Uses a private `curlGet()` helper with TLS verification.

### Changed

- `firmware.ajax.php?action=check` — original GWN-only stable check kept unchanged for backwards compatibility.
- Dashboard firmware fetch on page load switched from `action=check` to `action=check_all` to populate firmware data for all device types.
- Firmware `⬆` badge now appears on **all device types** with firmware data (previously excluded `type=Phone`). Badge element gains a `data-model` attribute used by JS to determine which upgrade path to call.

---

## [1.2.0] - 2026-03-28

### Added

- **Network traffic per device** — `upload_bytes`, `download_bytes`, and `usage_bytes` columns added to the device state table and synced from the GWN `ap/list` API (`upload`, `download`, `usage` fields). Values are displayed in multiple places (see below).
- **WiFi channel per device** — `channel_2g` and `channel_5g` columns added and synced. Displayed in the uptime tooltip.
- **First seen / Last seen timestamps** — `first_seen` and `last_seen` columns added and synced from GWN `firstSeen`/`lastSeen` epoch ms fields. Displayed in the uptime tooltip and in the port modal.
- **Management IP** — `mgmt_ip` column added (device LAN management address, separate from public IP). Available in the DB for future use.
- **Uptime cell tooltip** — hovering over the uptime value in the device table now shows a multi-line tooltip with:
- **Network usage** — `↑ Upload / ↓ Download` in auto-scaled KB/MB/GB (only shown when traffic data is available).
- **WiFi channels** — `2.4 GHz chN` and/or `5 GHz chN` (only shown when the device reports active channels).
- **First seen** — date and time the device first appeared in the cloud.
- **Last seen** — most recent timestamp reported by the cloud API.
- **Network name click → network modal** — the network name in the device table is now a clickable link. Clicking it opens a Bootstrap modal showing:
- A row for each device category (Router / Switch / AP / Phones & PBX) that has at least one device in that network, with an online/offline badge pair and a colour-coded availability progress bar (green ≥ 80 %, yellow ≥ 50 %, red < 50 %).
- **Clients** badge — total connected wireless clients for the network.
- **Network traffic** row — aggregate `↑ Upload` and `↓ Download` for all devices in that network combined, shown only when traffic data exists.
- Empty categories (zero devices of that type) are filtered out automatically.
- **Port modal traffic and timestamp block** — clicking any port dot now opens a detail modal that shows, **above the port legend**:
- `↑ Upload` and `↓ Download` in auto-scaled KB/MB/GB (shown only when traffic data exists).
- **First seen** and **Last seen** timestamps for the device.
- If none of those fields have data, the block is omitted entirely and the modal starts directly with the port legend.
- **Phones & PBX card now counts PBX appliances** — UCM/GCC devices registered as `NetworkEquipment` in GLPI were never counted in the Phones & PBX summary card. Fixed by accumulating `phone_on`/`phone_off` from `$net_stats` (which correctly classifies UCM/GCC by model prefix) rather than iterating `$rows` and filtering by `type === 'Phone'`.
- **Phones & PBX row in network modal** — the network detail modal now includes a Phones & PBX row, using the correct per-network `phone_on`/`phone_off` counts from the sync data.
- **Six summary stat cards** — the dashboard header row now shows six category cards in the Grandstream Cloud style:
- **Networks** (total count)
- **Router** (online / offline)
- **Switch** (online / offline)
- **AP** (online / offline)
- **Phones & PBX** (online / offline) — includes both GRP/GXP/WP phones and UCM/GCC PBX appliances
- **Clients** (connected wireless clients)
- **Chart.js and vis-network bundled locally** — both JavaScript libraries are now served from the plugin's own `js/` folder via PHP stateless routes (`front/chartjs.php`, `front/visnetwork.php`), registered in `setup.php`. No external CDN requests are made by the dashboard. This resolves loading failures in environments that block external connections.
- **Self-healing column check on dashboard load** — `dashboard.php` runs `ALTER TABLE … ADD COLUMN IF NOT EXISTS` for all v1.2.0 columns on every page load. This ensures the new columns exist even on FTP-only deployments that do not run the GLPI plugin update flow.

### Changed

- `saveStateWithNetwork()` signature extended with 8 new optional parameters (all defaulting to `null`/`0` — no existing callers are broken).
- DB: 8 new `ALTER TABLE … ADD COLUMN IF NOT EXISTS` for `usage_bytes`, `upload_bytes`, `download_bytes`, `channel_2g`, `channel_5g`, `first_seen`, `last_seen`, `mgmt_ip`. Runs in `plugin_gdmsintegration_install()` and also on every dashboard load as a self-heal.

### Fixed

- **All JavaScript translated strings now use `json_encode`** — all PHP `__()` calls embedded inside JS string literals were replaced with a single `var STR = { … }` object at the top of the IIFE, where every value is output via `json_encode()`. This prevents translations containing apostrophes (e.g. French `L'équipement`) from silently breaking the entire JS block.
- **`fmtBytes` function restored** — the byte formatter function was accidentally removed during a refactoring pass. Its absence caused a `ReferenceError` whenever the port modal or network modal tried to display traffic values, silently preventing those modals from opening for devices that had traffic data.
- **Modal HTML no longer uses template literals** — `portModal.innerHTML = \`...\`` and `netModal.innerHTML = \`...\`` were rewritten as string concatenation. Template literals containing `<?= __() ?>` PHP injections could break the modal if any translation contained a backtick character.
- **`'use strict'` is now the first statement** in the IIFE — previously a variable declaration appeared before the directive, causing a `SyntaxError` in strict mode in some environments.
- **Port modal opened only for devices without traffic** — consequence of the missing `fmtBytes` (see above). Modals now open correctly for all devices regardless of whether traffic data is present.
- **Network modal opened only for devices without traffic** — same root cause; fixed alongside port modal.

---

## [1.1.0] - 2026-03-27

### Added

- **Device name fallback** — name resolution now uses GLPI asset name first, cloud device name second (stored in new `cloud_name` DB column), and MAC address as last resort.
- **Tech assignment on tickets** — when a GLPI asset has a technician assigned (`users_id_tech`), automatically created incident tickets are now assigned to that user and set to status "Assigned".
- **Configurable ticket requester** — new config option to select which GLPI user is set as requester on auto-generated tickets (defaults to system/cron user).
- **Configurable chart days** — availability histogram range is now configurable (7–365 days, default 60). Includes a note that values above 90 may impact performance.
- **Topology toggle** — network topology card can be hidden from the dashboard via config. When disabled, all topology data processing and vis-network loading are skipped entirely.
- **Network name clickable** — network name in the device table was converted from a plain tooltip to a clickable link opening a Bootstrap modal. (Traffic, Phones & PBX row, and per-network stats extended further in v1.2.0.)
- **Firmware: Apply now (ASAP)** — firmware modal now offers two options: "Apply now (ASAP)" (sends upgrade with no scheduled time) and "Schedule update" with a datetime picker. The scheduled time is passed to the GWN `upgrade/add` API as milliseconds epoch.
- **Clients count** — new `clients` column in devices table; sync stores the connected-clients count from the cloud API, used for network modal stats.
- **GWN token cache** — GWN access token is now cached in-process for its full lifetime (~3600 s). A full sync cycle no longer makes 6–8 redundant token requests; instead it makes one and reuses it, saving 5–8 seconds of wall time.

### Changed

- **XLSX export** — removed the "Raw Data" sheet (high volume, no operational value). Export now contains two sheets: availability pivot (% online per day per device) and device summary with SLA tiers. Export respects the `chart_days` config setting.
- **Icon library migration** — all FontAwesome icons replaced with Tabler Icons (`ti ti-*`), eliminating the external FontAwesome CDN dependency. Affected: `dashboard.php`, `config.form.php`, `menu.class.php` (53 replacements).
- **Port modal title** — renamed from "WAN Port Status" to "Port Status" since the modal now shows all port types (WAN and LAN).
- **Dashboard & Tickets config card** — added `ti-dashboard` icon and consistent `h5` heading to match all other configuration cards.

### Fixed

- History data range (dashboard + export) now reads from `chart_days` config instead of hardcoded 60 days.

---

## [1.0.3] - 2026-03-27

### Fixed

- **WAN port internet status false positive** — `connectStatus=1` from the GWN API means internet is confirmed. The colour mapping was inverted: all online WAN ports were shown as orange (WAN up, no internet) even when fully connected. Fixed mapping: `connectStatus=1` → green (Online), `connectStatus=0` with link up → orange (No internet).

---

## [1.0.2] - 2026-03-27

### Added

- **Port monitoring column** — new *Ports* column in the NOC dashboard table. Shows one colour-coded dot per physical port for every online GWN router (WAN ports first, then LAN). Dots are clickable and open a detail modal.
- **Port detail modal** — clicking any dot in the Ports column opens a modal showing all ports for that device (WAN and LAN) with: silk-screen label, port name, WAN connection name, connection status, IP address, WAN type (DHCP/Static/PPPoE), link speed, time connected, port type (GE/SFP). A colour legend appears above the port cards.
- **Port-down incident ticket** — when a sync detects any port transitioning from link-up to link-down, a `[GDMS-WAN:portSilk]` incident ticket (urgency High) is created and linked to the asset. Duplicate guard prevents repeat tickets for the same port across syncs.
- **`front/ports.ajax.php`** — new AJAX endpoint returning full port state for all tracked online GWN routers. Uses stored `wan_ports_json` when available; falls back to live API on first load.
- **`wan_ports_json` column** — stores full port state snapshot after each sync for WAN transition detection.
- **Verbose port debug logging** — when debug mode is active, raw `portInfo[]` and `ipv4Info[]` are logged to aid in diagnosing port data issues.

### Security

- **SSL verification in batch cURL** — `CURLOPT_SSL_VERIFYPEER` was `false` in `gwnGetDeviceInfoBatch()`; set to `true` with `CURLOPT_SSL_VERIFYHOST => 2`.
- **Access control on AJAX endpoints** — `sync.ajax.php`, `firmware.ajax.php`, and `history_export.php` now require proper rights (`config UPDATE` / `config READ`) instead of `checkLoginUser()` alone.
- **XSS in firmware modal** — replaced `innerHTML` template literal interpolation with safe DOM construction.

### Fixed

- **CSRF on firmware upgrade** — switched to `FormData` + `window.glpiGetNewCSRFToken()` to obtain a fresh single-use token just before the POST.
- **Firmware upgrade icon not appearing** — `firmware.ajax.php` was registered as a stateless route, preventing `Session::checkLoginUser()` from passing. Removed from stateless registration.
- **Ticket creation on offline transition** — `prevStatus` was read after `saveStateWithNetwork()`, so the previous state was already overwritten; moved before the save.
- **Firmware upgrade MAC format** — `upgrade/add` API requires MACs without colons; colons are now stripped before the POST body is assembled.
- **`htmlspecialchars()` before DB write** — device names were HTML-encoded before storage, causing `&amp;` / `&lt;` to appear in asset names and ticket subjects; encoding moved to output time only.
- **Inconsistent SLA tiers** — XLSX export and dashboard now use the same thresholds: Gold ≥ 99.9 % / Silver ≥ 99 % / Bronze ≥ 95 % / Critical < 95 %.
- **Port legend items merged** — JS operator precedence bug caused all legend labels to concatenate without separators; fixed by building each item as a self-contained `<span>`.
- **ipv4Info WAN name matching** — broadened matching between `portInfo` and `ipv4Info` entries; now tries `silkScreenPort`, `portId`, and `wanPortId` with case-insensitive comparison.

### Changed

- **Port sync** — all ports (WAN + LAN) stored in `wan_ports_json` on every sync; only WAN-role ports trigger incident tickets on link-down.
- **Legend strings** — all port modal legend labels now go through PHP `__()` and are fully translatable.
- **Deduplicated GWN signature logic** — `gwnGetFirmwareVersions()` and `gwnScheduleUpgrade()` now call `gwnBuildSignature()` helper instead of duplicating HMAC construction.

---

## [1.0.1] - 2026-03-25

### Added

#### GWN Cloud (GDMS Networking) integration

- Independent API client for Grandstream networking devices — GWN APs, switches, and routers.
- Separate OAuth2 token flow: `GET /oauth/token?grant_type=client_credentials`.
- Separate HMAC-SHA256 signature scheme using `appID` / `secretKey`.
- GWN `network/list` endpoint queried first to build `networkId → networkName` map; each network is then paginated via `ap/list`.
- `network_id` stored in the plugin device state table and passed through sync for use in firmware checks.

#### Firmware update check & scheduling (GDMS Networking only)

- `front/firmware.ajax.php` with two actions:
- `check` — calls `POST /oapi/v1.0.0/upgrade/version {networkId}` for every tracked network; flags only **stable releases** (no `beta`, `rc`, `dev`, `alpha`).
- `upgrade` — calls `POST /oapi/v1.0.0/upgrade/add {macs:[...]}` to schedule an official firmware update via GWN Cloud.
- Dashboard firmware column: shows amber `⬆` icon next to the current version when a stable update is available.
- Bootstrap modal on icon click: current vs. latest firmware, `Official` badge, reboot warning, and **Schedule update** button.
- Firmware check fires 2 seconds after page load in background — does not block the dashboard.

#### SN enrichment — parallel curl_multi

- All `device/info` requests for a network batch fire simultaneously via `curl_multi`, replacing sequential calls and cutting GWN sync time significantly.

#### NOC Dashboard

- Summary cards with total, online, offline counts and availability % progress bar.
- Device table with name, type, network, IP (WHOIS link), MAC, serial, firmware + upgrade icon, uptime, status badge, availability %, SLA tier.
- Per-device history chart — Chart.js line chart, last 60 days.
- Network topology — vis-network interactive graph.
- Auto-refresh with countdown timer and manual sync button.

#### XLSX export (PhpSpreadsheet)

- Three sheets: % Online 60 days, Raw Data, Summary (per-device availability %, SLA tier).

#### Incident ticketing

- Duplicate guard, urgency routing, rich ticket body, asset element, auto-resolve on recovery.

#### Two-tier logging

- `log()` — always written. `debug()` — verbose, active when GLPI debug mode or plugin debug toggle is on.

#### Localization

- All strings translated to es_MX, fr_FR, de_DE (en_US / en_GB use msgid as base).

### Fixed

- GWN `device/info` SN parsed correctly as `{type, value, key}` objects.
- Webhook `ClassNotFoundError` — corrected exception namespace.
- Cron `MODE_EXTERNAL` registered for CLI execution.

---

## [1.0.0] - 2026-03-24

### Added

- Initial release — GDMS Cloud sync, incident tickets, NOC dashboard, webhook, per-entity config, GLPIKey encryption, 60-day history, vis-network topology, es_MX / fr_FR / de_DE locales, `plugin.xml`.
