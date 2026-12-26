import { createRoot } from 'react-dom/client';
import { FancyDataRoot } from '@particle-academy/fancy-query';
import { onActivity } from '@particle-academy/agent-integrations/presence';
import { SiteLiveEditor } from '../../resources/js/lab/SiteLiveEditor';

const fixture = window as any;
fixture.activity = [];
onActivity((event) => fixture.activity.push(event));
fixture.sockets = [];
class FixtureSocket extends EventTarget {
    readyState = 1;
    constructor() {
        super(); fixture.sockets.push(this);
        setTimeout(() => this.message('pusher:connection_established', { socket_id: `7.${fixture.sockets.length}`, activity_timeout: 120 }), 10);
    }
    message(event: string, data: unknown, channel?: string) { this.dispatchEvent(new MessageEvent('message', { data: JSON.stringify({ event, data, channel }) })); }
    send(raw: string) {
        const message = JSON.parse(raw);
        if (message.event === 'pusher:subscribe') setTimeout(() => this.message('pusher_internal:subscription_succeeded', {}, message.data.channel), 10);
    }
    close() { this.readyState = 3; }
    lose() { this.readyState = 3; this.dispatchEvent(new CloseEvent('close', { code: 1006 })); }
}
fixture.WebSocket = FixtureSocket;
createRoot(document.getElementById('root')!).render(<FancyDataRoot>
    <SiteLiveEditor laneId={7} initial={fixture.initial} socketUrl={fixture.noSocket ? null : (fixture.socketUrl ?? 'ws://fixture.test/app/public-fixture')} />
</FancyDataRoot>);
