'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const candidates = [
    path.join(__dirname, '..', 'public', 'js', 'dashboard.js'),
    path.join(__dirname, '..', 'gdmsintegration', 'public', 'js', 'dashboard.js'),
];
const dashboardPath = candidates.find((candidate) => fs.existsSync(candidate));
assert.ok(dashboardPath, 'The external dashboard JavaScript asset must exist.');
const source = fs.readFileSync(dashboardPath, 'utf8');

const helper = source.match(/function sfpPortIcon\(\)\s*\{[\s\S]*?\n    \}/);
assert.ok(helper, 'A dedicated SFP icon renderer must exist.');
const render = vm.runInNewContext(`${helper[0]}; sfpPortIcon;`);
const markup = render();
assert.match(markup, /width="18" height="18" viewBox="0 0 24 24"/,
    'The SFP icon must use the same 18px/24-unit footprint as RJ45.');
assert.match(markup, /stroke="currentColor"/,
    'The SFP outline must inherit the active status color.');
assert.match(markup, /aria-hidden="true" focusable="false"/,
    'The decorative inline SVG must be hidden from assistive technology.');
assert.match(markup, /M6\.5 9h11v5\.5h-11z/,
    'The SFP icon must render a generic rectangular transceiver receptacle.');
assert.doesNotMatch(markup, /#(?:[0-9a-f]{3}){1,2}\b/i,
    'The SFP icon must not hard-code a status color.');
assert.doesNotMatch(markup, /LC|SC|fiber|fibre|optical/i,
    'The generic SFP icon must not imply an optical-only LC/SC interface.');

assert.match(source, /var headerPortIcon = isSfp \? sfpPortIcon\(\) : rj45PortIcon\(\);/,
    'SFP and RJ45 ports must select their own distinct glyphs.');
assert.match(source, /<strong class="text-' \+ statusColor \+ ' d-inline-flex align-items-center">' \+ headerPortIcon/,
    'Both icons must inherit the header color for every status and theme.');
assert.doesNotMatch(source, /statusIcon/,
    'The old generic status-circle icon must no longer be used for port headers.');

const svgPath = path.join(__dirname, '..', 'public', 'images', 'sfp-port.svg');
const svgSource = fs.readFileSync(svgPath, 'utf8');
assert.match(svgSource, /stroke="currentColor"/,
    'The standalone SFP SVG asset must also inherit its host color.');
assert.match(svgSource, /viewBox="0 0 24 24"/,
    'The standalone source asset must match the inline icon geometry.');

console.log('PASS: generic SFP icon uses currentColor, matches RJ45 footprint, and replaces only the SFP status glyph.');