import fs from 'node:fs';
import path from 'node:path';
import { StdioClient } from './client.mjs';

const [jobFile, resultFile] = process.argv.slice(2);
const job = JSON.parse(fs.readFileSync(jobFile, 'utf8'));
if (fs.existsSync(resultFile)) throw new Error('Existing MCP result evidence is preserved');
const directory = path.dirname(resultFile);
const networkFile = path.join(directory, 'flow-mcp-network.log');
const coverageDir = path.join(directory, 'coverage');
fs.mkdirSync(coverageDir, { recursive: false });
const server = path.join(job.fixture.dir, 'node_modules/@particle-academy/fancy-flow-mcp-js/dist/stdio.js');
const client = new StdioClient([process.execPath, '--import', new URL('./no-network.mjs', import.meta.url).href, server],
    job.fixture.dir, { ...process.env, NODE_V8_COVERAGE: coverageDir, FLABS_MCP_NETWORK_LOG: networkFile }, job.bounds);
const result = { schema: 'flabs.flow-mcp-node.v1', errors: [] };
const deadline = setTimeout(() => client.fail(new Error(`The MCP consumer exceeded ${job.bounds.total_timeout_ms} ms`)), job.bounds.total_timeout_ms);
const call = async (label, name, args = {}) => {
    const reply = await client.request('tools/call', { name, arguments: args }, label);
    const text = reply.content?.[0]?.text;
    if (typeof text !== 'string') throw new Error(`No text tool reply: ${label}`);
    return JSON.parse(text);
};
try {
    const init = await client.request('initialize', { protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 'flabs-external-consumer', version: '1.0.0' } }, 'initialize');
    result.protocol = init.protocolVersion;
    client.notify('notifications/initialized');
    const tools = await client.request('tools/list', {}, 'tools');
    result.tools = tools.tools.map(tool => tool.name);
    await call('vocabulary', 'list_node_kinds');
    await call('describe', 'describe_node_kind', { kind: 'transform' });
    await call('create', 'create_workflow', { name: 'Request field routing', workflow_id: 'contract' });
    const id = { workflow_id: 'contract' };
    await call('hook', 'add_node', { ...id, kind: 'manual_trigger', node_id: 'hook' });
    await call('pick', 'add_node', { ...id, kind: 'transform', node_id: 'pick', config: { mode: 'expression', expression: '{{ in.id }}' } });
    await call('connect', 'connect_nodes', { ...id, source: 'hook', target: 'pick' });
    await call('validate', 'validate_workflow', id);
    await call('raw-seed', 'run_workflow', { ...id, initial_inputs: { hook: { id: 'REQ-42', urgent: true } } });
    await call('wrapped-seed', 'run_workflow', { ...id, initial_inputs: { hook: { out: { id: 'REQ-42' } } } });
    await call('source-readback', 'get_workflow', id);
    const exported = await call('export', 'export_workflow', id);
    await call('import', 'import_workflow', { workflow: exported.workflow, workflow_id: 'copy' });
    await call('readback', 'get_workflow', { workflow_id: 'copy' });
    await call('export-copy', 'export_workflow', { workflow_id: 'copy' });
    await call('unknown-kind', 'add_node', { ...id, node_id: 'missing', kind: 'not-a-registered-kind' });
    await call('bad-edge', 'connect_nodes', { ...id, source: 'hook', target: 'absent' });
    await call('missing-workflow', 'get_workflow', { workflow_id: 'does-not-exist' });
    await call('invalid-import', 'import_workflow', { workflow_id: 'invalid', workflow: { version: 1,
        graph: { nodes: [{ id: 'bad', kind: 'not-a-registered-kind', position: { x: 0, y: 0 }, config: {} }], edges: [] } } });
    await call('invalid-run', 'run_workflow', { workflow_id: 'invalid' });
    await call('delete', 'delete_workflow', { workflow_id: 'copy' });
    await call('deleted-readback', 'get_workflow', { workflow_id: 'copy' });
} catch (error) { result.errors.push(error.stack ?? String(error)); }
finally { clearTimeout(deadline); await client.close(); }
result.exchanges = client.exchanges;
result.server_exit = client.exitCode;
result.server_stopped = client.stopped;
result.errors.push(...client.errors);
result.network_attempts = fs.existsSync(networkFile) ? fs.readFileSync(networkFile, 'utf8').trim().split('\n').filter(Boolean) : ['network guard did not start'];
fs.writeFileSync(path.join(directory, 'flow-mcp-server.log'), client.stderr, { flag: 'wx' });
fs.writeFileSync(resultFile, JSON.stringify(result, null, 2), { flag: 'wx' });
if (result.errors.length || result.server_exit !== 0 || result.network_attempts.length) process.exitCode = 1;
