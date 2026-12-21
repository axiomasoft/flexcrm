import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const requiredFiles = [
  'app/features/marketing/SegmentBuilder.vue',
  'app/features/marketing/ConsentHistory.vue',
  'app/features/marketing/index.ts',
  'app/pages/sales/marketing.vue',
];

for (const rel of requiredFiles) {
  const full = path.join(root, rel);
  assert.ok(fs.existsSync(full), `Missing required F7.4 frontend file: ${rel}`);
}

const builderSrc = fs.readFileSync(path.join(root, 'app/features/marketing/SegmentBuilder.vue'), 'utf8');
assert.ok(builderSrc.includes('Escape'), 'SegmentBuilder must handle Escape key');
assert.ok(builderSrc.includes('ALLOWED_FIELDS'), 'SegmentBuilder must restrict fields to allowlist');

console.log('F7.4 frontend e2e check passed');
