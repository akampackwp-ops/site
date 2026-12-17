import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = readFileSync(new URL('../admin/assets/builder.js', import.meta.url), 'utf8');

for (const [pattern, description] of [
  [/const reorder\s*=\s*\(/, 'single reorder operation'],
  [/drag\.addEventListener\('dragstart'/, 'drag handle start event'],
  [/card\.addEventListener\('drop'/, 'drop target event'],
  [/card\.addEventListener\('contextmenu'/, 'desktop context menu'],
  [/longPressTimer=window\.setTimeout/, 'mobile long-press action'],
  [/JSON\.parse\(JSON\.stringify\(data\.sections\[index\]\)\)/, 'section duplication preserves its data'],
  [/event\.key==='ContextMenu'/, 'keyboard context-menu shortcut'],
  [/\['بالا',-1\],\['پایین',1\]\]/, 'accessible move controls'],
]) {
  assert.match(source, pattern, description);
}

console.log('OK: builder drag/drop, context menu, long-press, duplicate and keyboard hooks');
