import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = readFileSync('akampack/admin/assets/builder.js', 'utf8');
const required = [
  "const reorder=",
  "drag.addEventListener('dragstart'",
  "card.addEventListener('drop'",
  "card.addEventListener('contextmenu'",
  "longPressTimer=window.setTimeout",
  "JSON.parse(JSON.stringify(data.sections[index]))",
  "event.key==='ContextMenu'",
  "[['بالا',-1],['پایین',1]]",
];

for (const marker of required) {
  assert.ok(source.includes(marker), 'Missing builder interaction: ' + marker);
}

console.log('OK: builder drag/drop, context menu, long-press, duplicate and keyboard hooks');
