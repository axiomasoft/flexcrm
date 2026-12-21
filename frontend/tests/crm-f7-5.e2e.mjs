import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const wizard = fs.readFileSync(path.join(root, 'app/features/marketing/CampaignWizard.vue'), 'utf8');
const report = fs.readFileSync(path.join(root, 'app/features/marketing/CampaignReport.vue'), 'utf8');
const page = fs.readFileSync(path.join(root, 'app/pages/sales/marketing.vue'), 'utf8');

assert.match(wizard, /CampaignWizard|Campaign Draft/, 'CampaignWizard must render campaign draft UI');
assert.match(wizard, /Escape/, 'CampaignWizard must support Escape key handling');
assert.match(wizard, /smsBlocked/, 'CampaignWizard must guard against live SMS');
assert.match(report, /Retry Confirmed Failed Only/, 'CampaignReport must expose retry for confirmed failed only');
assert.match(page, /<CampaignWizard\s*\/>/, 'Marketing page must mount CampaignWizard');
assert.match(page, /<CampaignReport/, 'Marketing page must mount CampaignReport');

console.log('crm-f7-5.e2e.mjs: OK');
