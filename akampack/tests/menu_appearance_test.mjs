import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../admin/assets/menus.js', import.meta.url), 'utf8');
const listeners = new Map();
const overlay = { name: 'overlay_enabled', checked: true, form: null, addEventListener(type, callback) { listeners.set(this.name + ':' + type, callback); } };
const sticky = { name: 'sticky_enabled', checked: false, form: null, addEventListener(type, callback) { listeners.set(this.name + ':' + type, callback); } };
const form = { querySelector(selector) {
  if (selector.includes('sticky_enabled')) return sticky;
  if (selector.includes('overlay_enabled')) return overlay;
  return null;
} };
overlay.form = form;
sticky.form = form;

const document = {
  querySelectorAll(selector) {
    if (selector === '.menu-display-controls input[type="checkbox"]') return [overlay, sticky];
    return [];
  },
  getElementById() { return null; },
};
vm.runInNewContext(source, { document, window: {}, Event });

assert.equal(typeof listeners.get('overlay_enabled:change'), 'function');
assert.equal(typeof listeners.get('sticky_enabled:change'), 'function');

// Enabling sticky automatically disables overlay.
overlay.checked = true;
sticky.checked = true;
listeners.get('sticky_enabled:change')();
assert.equal(overlay.checked, false);
assert.equal(sticky.checked, true);

// Enabling overlay automatically disables sticky.
overlay.checked = true;
sticky.checked = true;
listeners.get('overlay_enabled:change')();
assert.equal(overlay.checked, true);
assert.equal(sticky.checked, false);

// Turning a mode off must not unexpectedly enable the other mode.
overlay.checked = false;
sticky.checked = true;
listeners.get('overlay_enabled:change')();
assert.equal(overlay.checked, false);
assert.equal(sticky.checked, true);

process.stdout.write('Menu appearance tests passed: 3 interaction cases\n');
