# GDMS Integration — CSP audit

**Audit date:** 2026-12-08  
**Repository:** https://github.com/monta990/gdmsintegration  
**Base revision:** `65442b82f6d498ec5909f6413fc63125743b9015` (`main`)  
**Plugin version reviewed:** 1.7.1

## Reference policy

Reviewed against the official [GLPI plugin CSP guide](https://glpi-developer-documentation.readthedocs.io/en/master/plugins/csp.html).

The current GLPI policy uses a per-response script nonce. Script elements (inline or external) need that nonce; inline HTML event attributes and `javascript:` URLs cannot carry it and are blocked. GLPI's `Hooks::ADD_JAVASCRIPT` mechanism attaches the nonce automatically. The guide also lists legacy helpers/options that generate inline handlers or JavaScript URLs and must not be used.

CSP availability differs by GLPI version:

- GLPI 11.0: available from 11.0.15; enabled when all active plugins declare compatibility.
- GLPI 12.0: available from 12.0.4; enabled when all active plugins declare compatibility.
- GLPI 13.0: always enforced; plugin compatibility metadata no longer disables the policy.

## Source findings

The review covered the first-party runtime PHP under `setup.php`, `hook.php` and `src/`, both Twig templates, and the maintained `public/js/config.js` and `public/js/dashboard.js` assets.

- `setup.php` returns the strict boolean `'csp_compliant' => true`.
- Page JavaScript is registered through `Hooks::ADD_JAVASCRIPT` and limited to the dashboard/configuration routes. The three registered assets are shipped locally.
- Neither plugin Twig template contains a script tag; neither has inline HTML event-handler attributes or a `javascript:` URL.
- Runtime PHP/Twig sources reviewed contain no nonce-less script tag, inline HTML event-handler attribute, `javascript:` URL, or deprecated CSP helper/option (`on_change`, `confirmaction`, `addConfirmationOnAction`, `getConfirmationOnActionScript`, `Html::link()`, `showHideDiv()`, `toogle()`).
- First-party JavaScript contains no `$.globalEval()`, `javascript:` URL, dynamic script-element creation, or HTML string containing an inline event-handler attribute.
- The regression scanner validates the complete tag-name token before accepting a candidate, reads tag boundaries while respecting single- and double-quoted attribute values, parses actual attribute names, rejects `data-nonce`/`x-nonce` as nonce substitutes, and tests both quoted `>` title variants with and without `onclick`. Malformed comparison candidates such as `<n)` and `<LIMIT)` are rejected and scanning resumes at the next `<`; source-level controls prove that later emitted inline-handler and nonce-less script markup is still detected.
- Dashboard code assigns some event callbacks through DOM properties (for example, `.onclick = function () {}`) from an already nonce-authorized external script. These are not inline HTML handler attributes and are not the forbidden markup pattern.
- Dynamic modal HTML uses `innerHTML`/DOM insertion. That API is not itself a CSP violation; scripts inserted through `innerHTML` do not execute. Dynamic markup remains subject to the separate DOM-XSS/escaping review.

## Changes in this PR

- Expand `tests/csp_readiness_regression.php` to recursively inspect all first-party runtime PHP/Twig files and both maintained JavaScript files.
- Fail the regression test for script tags without a real `nonce` attribute, inline HTML event attributes, `javascript:` URLs, deprecated GLPI CSP APIs, `$.globalEval()`, or dynamic script-element creation in the maintained first-party assets. Quote-aware tag and attribute parsing prevents `data-nonce`, quoted `>` characters, and event-like text inside other attribute values from bypassing or falsely tripping the checks.
- Check that strict CSP compatibility metadata and all page-specific JavaScript hook assets remain registered.
- Check rendered configuration/dashboard markup for forbidden CSP patterns whenever the optional GLPI TemplateRenderer integration is invoked.
- Report TemplateRenderer runtime integration as **SKIP** when CI does not supply GLPI's Composer autoload; do not print a misleading **PASS** for a skipped integration.
- Update CI step naming, changelog and engineering handoff.

## Validation status and remaining acceptance work

The static source review found no current first-party CSP violation. GitHub Actions is the authoritative validation for this PR's new regression test and the existing project test suite.

A live browser acceptance test is still required against configured GLPI 11.0.15+, 12.0.4+ and 13.0+ instances. With only CSP-compatible plugins active where required, open the plugin configuration and dashboard, exercise the dashboard's firmware/port/network/client/SIP modals and destructive-action confirmations, save settings, and run the import/export workflows. Check browser console messages for CSP blocks and GLPI logs for deprecation warnings. The CLI workflow (`ci.yml`) invokes the test without a GLPI Composer autoload, so only that standalone invocation reports the TemplateRenderer integration as **SKIP** while running the repository-wide static checks. The GLPI-aware security workflow (`security.yml`) runs a separate GLPI 11.0 and GLPI 12.0 matrix, supplies each checkout's `vendor/autoload.php`, sets `GDMS_REQUIRE_GLPI_RENDERER=1`, and requires the TemplateRenderer integration and rendered-markup assertions to execute. Browser acceptance remains outstanding, including GLPI 13.0.

No production JavaScript or PHP behavior was changed because this source audit did not identify a CSP violation that justified a runtime modification.
