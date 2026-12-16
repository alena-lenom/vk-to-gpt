import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {TOOLS} from '../../src/read-only.js';

const phpTools = JSON.parse(readFileSync(new URL('../../php/tools.json', import.meta.url)));
const phpOnlyTools = [
  'vk_stories_get',
  'vk_video_get',
  'vk_wall_collect',
  'vk_sapi_wall_replies',
  'vk_partner_stats_general_total',
  'vk_partner_stats_general_by_period',
  'vk_partner_stats_content_all_time',
  'vk_partner_stats_content_by_period',
];
assert.deepEqual(phpTools.filter(({name}) => !phpOnlyTools.includes(name)).map(({name}) => name), TOOLS.map(({name}) => name));
for (const name of phpOnlyTools.slice(2)) assert.ok(phpTools.some((tool) => tool.name === name), `Missing PHP-only tool ${name}`);
const collector = phpTools.find(({name}) => name === 'vk_wall_collect');
assert.ok(collector, 'PHP-only bounded wall collector must be exposed');
assert.equal(collector.inputSchema.properties.limit.maximum, 300);
const callback = phpTools.find(({name}) => name === 'vk_sapi_wall_replies');
assert.ok(callback, 'SAPI normalized event reader must be exposed');
assert.equal(callback.inputSchema.properties.limit.maximum, 50);
for (const tool of TOOLS) {
  const phpTool = phpTools.find(({name}) => name === tool.name);
  assert.deepEqual(phpTool.inputSchema, tool.inputSchema, `Input schema mismatch for ${tool.name}`);
}
const verifier = readFileSync(new URL('../../deploy/verify.py', import.meta.url), 'utf8');
const writeSource = readFileSync(new URL('../../php/WriteTools.php', import.meta.url), 'utf8');
const verifierWriteNames = JSON.parse(verifier.match(/EXPECTED_WRITE_TOOLS = (\[[^\n]+\])/)[1]);
const phpWriteNames = [...writeSource.matchAll(/'name'\s*=>\s*'([^']+)'/g)].map(([, name]) => name);
assert.deepEqual(verifierWriteNames, phpWriteNames, 'Deployment verifier write tools must match PHP tools');

console.log('PHP and Node read schemas and deployment tool names match');
