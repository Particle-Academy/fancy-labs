/**
 * Human+ copilot mounting for the `human-plus-copilot` benchmark: the page's
 * surfaces exposed to an external agent over agent-integrations bridges, on an
 * in-page MicroMcpServer reached through the package's own relay
 * (attachSseRelay), as a consumer's site would expose them.
 *
 * Loaded ONLY when the lab names a relay (`window.__KIT_COPILOT__`, set by
 * lanes/node/kit-site/copilot.mjs before the page loads), through a dynamic
 * import from Site.tsx. No other run loads this chunk, so no other benchmark is
 * credited with agent-integrations: coverage counts code that RAN.
 *
 * Bridges mounted (App\Lab\KitSite\CopilotBriefs::BRIDGES):
 * - `content-reaction`: every mounted ContentReaction, on the page's reaction
 *   store (the same state the reader's control writes).
 *
 * The page's AgentActivity stream is recorded on `window.__kitCopilot.activity`,
 * so the lab sees what the page saw, beside what the relay forwarded.
 */
import { MicroMcpServer, attachSseRelay, onActivity, registerContentReactionBridge, type Bridge } from '@particle-academy/agent-integrations';
import { DEFAULT_CONTENT_REACTIONS } from '@particle-academy/react-fancy';
import { reactionStore } from './reactionStore';

export interface CopilotConfig {
    baseUrl: string;
    session: string;
    token: string;
    bridges: string[];
}

interface CopilotState {
    state: string;
    activity: unknown[];
    bridges: string[];
    error?: string;
}

declare global {
    interface Window {
        __KIT_COPILOT__?: CopilotConfig;
        __kitCopilot?: CopilotState;
    }
}

const AGENT = { id: 'lab-copilot', name: 'Lab copilot', color: '#7c3aed' };

export function startCopilot(config: CopilotConfig): void {
    if (window.__kitCopilot) return;
    const state: CopilotState = { state: 'starting', activity: [], bridges: [] };
    window.__kitCopilot = state;
    const mark = (s: string) => {
        state.state = s;
        document.documentElement.setAttribute('data-kit-copilot', s);
    };

    try {
        onActivity((event) => {
            state.activity.push(JSON.parse(JSON.stringify(event)));
        });

        const server = new MicroMcpServer({ info: { name: 'kit-site', version: '1' } });

        if (config.bridges.includes('content-reaction')) {
            const mountedBridges = new Map<string, Bridge>();
            reactionStore.onMount((id, on) => {
                if (!on) {
                    mountedBridges.get(id)?.dispose();
                    mountedBridges.delete(id);
                    return;
                }
                if (mountedBridges.has(id)) return;
                const content = reactionStore.get(id);
                if (!content) return;
                mountedBridges.set(id, registerContentReactionBridge(server, {
                    agent: AGENT,
                    adapter: {
                        id,
                        title: content.title,
                        getValue: () => reactionStore.get(id)?.value ?? [],
                        setValue: (next) => reactionStore.set(id, next),
                        getReactions: () => DEFAULT_CONTENT_REACTIONS,
                        getCounts: () => reactionStore.counts(id),
                        getMode: () => reactionStore.get(id)?.mode ?? 'multi',
                    },
                }));
                state.bridges.push(`content-reaction:${id}`);
            });
        }

        const transport = attachSseRelay(server, { baseUrl: config.baseUrl, sessionId: config.session, token: config.token, agent: AGENT });
        transport.onStateChange((s) => mark(s));
    } catch (e) {
        state.error = e instanceof Error ? e.message : String(e);
        mark('error');
    }
}
