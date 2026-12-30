import { StdioClient } from '../../lanes/flow-mcp-node/client.mjs';

export const READY = 'mcp-fixture-ready\n';

/** Fixture startup is separate from the transport's response deadline. */
export async function startFixture(program, options) {
    const wrapped = `(async()=>{${program}\nprocess.stderr.write(${JSON.stringify(READY)});})().catch(error=>{console.error(error);process.exitCode=1;});`;
    const client = new StdioClient([process.execPath, '-e', wrapped], process.cwd(), process.env, options);
    try {
        await new Promise((resolve, reject) => {
            const finish = error => {
                clearTimeout(timer);
                client.child.stderr.off('data', ready);
                client.child.off('close', ended);
                if (error) reject(error); else resolve();
            };
            const ready = () => { if (client.stderr.includes(READY)) finish(); };
            const ended = () => finish(new Error(`Fixture stopped before readiness (exit ${client.exitCode})`));
            // A bounded fixture-startup wait, not part of the MCP response clock.
            const timer = setTimeout(() => finish(new Error('Fixture never signalled readiness')), 10_000);
            client.child.stderr.on('data', ready);
            client.child.once('close', ended);
            if (client.stopped) ended(); else ready();
        });
        return client;
    } catch (error) {
        await client.close();
        throw error;
    }
}
