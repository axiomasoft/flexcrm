import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';

const reportPath = resolve(process.cwd(), 'app/features/marketing/CampaignReport.vue');
const tablePath = resolve(process.cwd(), 'app/features/marketing/AttributionTable.vue');

const [reportSrc, tableSrc] = await Promise.all([
  readFile(reportPath, 'utf8'),
  readFile(tablePath, 'utf8'),
]);

assert.match(reportSrc, /AttributionTable/, 'CampaignReport must render AttributionTable');
assert.match(reportSrc, /нет данных/, 'CampaignReport must label unverified opens as нет данных');
assert.match(reportSrc, /Unique Clicked Recipients/, 'CampaignReport must separate unique clicked recipients');
assert.match(tableSrc, /Attributed Requests/, 'AttributionTable must display attributed requests and won deals');

console.log('crm-f7-7.e2e.mjs: OK');
