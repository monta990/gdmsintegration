'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const candidates = [
    path.join(__dirname, '..', 'public', 'js', 'dashboard.js'),
    path.join(__dirname, '..', 'gdmsintegration', 'public', 'js', 'dashboard.js'),
];
const dashboardPath = candidates.find((candidate) => fs.existsSync(candidate));
assert.ok(dashboardPath, 'The dashboard JavaScript asset must exist.');
const source = fs.readFileSync(dashboardPath, 'utf8');

assert.match(source, /function rj45PortIcon\(\)\s*\{/,
    'The RJ45 renderer must not accept a separately hard-coded color.');
assert.match(source, /fill="none" stroke="currentColor"/,
    'The RJ45 outline must inherit the parent text color.');
assert.match(source, /html \+= '<strong class="text-' \+ statusColor/,
    'The icon must remain inside the status-colored header.');
assert.match(source, /stroke="#fbbf24"/,
    'The RJ45 contacts must retain their gold accent.');
assert.match(source, /var isSfp = String\(p\.type \|\| ''\)\.toUpperCase\(\)\.indexOf\('SFP'\) !== -1;/,
    'SFP ports must continue to use their existing non-RJ45 indicator.');
assert.match(source, /rj45PortIcon\(\)/,
    'RJ45 ports must use the inherited-color renderer.');
assert.doesNotMatch(source, /statusStroke/,
    'No hard-coded status stroke color should remain.');

console.log('PASS: RJ45 indicator inherits exact text-* status color; gold contacts and SFP fallback preserved.');