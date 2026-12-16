import { execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { WebSocket } from 'ws';

const env = Object.fromEntries(readFileSync('.env','utf8').split(/\r?\n/).map(line => line.split('=')));
const port = Number(process.env.TEST_HTTPS_PORT || 443);
const channel = 'private-project.1';
// Only the isolated Compose test uses a self-signed Caddy certificate.
const socket = new WebSocket(`wss://localhost:${port}/app/${env.REVERB_APP_KEY}?protocol=7&client=js&version=8.5.0`, {
    rejectUnauthorized: false, family: 4, handshakeTimeout: 10000,
});
const deadline = setTimeout(() => { throw new Error('No Reverb event received'); }, 30000);
socket.on('message', raw => {
    const { event, data, channel: received } = JSON.parse(raw.toString());
    if (event === 'pusher:error') throw new Error('Subscription failed');
    if (event === 'pusher:connection_established') {
        const id = JSON.parse(data).socket_id;
        const signature = createHmac('sha256', env.REVERB_APP_SECRET).update(id + ':' + channel).digest('hex');
        socket.send(JSON.stringify({event:'pusher:subscribe',data:{channel,auth:env.REVERB_APP_KEY+':'+signature}}));
    } else if (event === 'pusher_internal:subscription_succeeded' && received === channel) {
        execFileSync('curl', ['-kfsS','--max-time','10',`https://localhost:${port}/api/ingest`,
            '-H','Content-Type: application/json','-H','X-Laraowl-Token: ci-token',
            '-d',JSON.stringify({records:[{t:'custom-event',name:'ci.reverb'}]})]);
    } else if (event === 'ProjectDataIngested' && received === channel && JSON.parse(data).project.id === 1) {
        console.log('Private Reverb event received');
        clearTimeout(deadline);
        socket.close();
    }
});
