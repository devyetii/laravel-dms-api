import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import Pusher from 'pusher-js';

const projectRoot = path.dirname(fileURLToPath(import.meta.url));

function loadDotEnv(filePath) {
    if (!fs.existsSync(filePath)) {
        return {};
    }

    const values = {};

    for (const line of fs.readFileSync(filePath, 'utf8').split(/\r?\n/)) {
        const match = line.match(/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)\s*$/);

        if (!match) {
            continue;
        }

        let value = match[2].trim();

        if (
            (value.startsWith('"') && value.endsWith('"')) ||
            (value.startsWith("'") && value.endsWith("'"))
        ) {
            value = value.slice(1, -1);
        }

        values[match[1]] = value;
    }

    return values;
}

const env = {
    ...loadDotEnv(path.join(projectRoot, '.env')),
    ...process.env,
};

const apiUrl = (env.EXPERIMENT_API_URL || 'http://127.0.0.1').replace(/\/+$/, '');
const reverbHost = env.EXPERIMENT_REVERB_HOST || '127.0.0.1';
const reverbPort = Number(env.EXPERIMENT_REVERB_PORT || 8080);
const reverbKey = env.REVERB_APP_KEY;
const fixturePath = env.EXPERIMENT_FIXTURE || path.join(projectRoot, 'storage/app/experiment/fixtures.json');
const agentLimit = Number(env.EXPERIMENT_AGENT_LIMIT || 0);
const rampBatchSize = Number(env.AGENT_RAMP_BATCH_SIZE || 20);
const rampIntervalMs = Number(env.AGENT_RAMP_INTERVAL_MS || 25);
const clockOutAfter = Number(env.EXPERIMENT_CLOCK_OUT_AFTER || 10);
const clockOutDurationMs = Number(env.EXPERIMENT_CLOCK_OUT_DURATION_MS || 30000);
const pickupDelayMs = Number(env.EXPERIMENT_PICKUP_DELAY_MS || 5000);
const deliveryDelayMs = Number(env.EXPERIMENT_DELIVERY_DELAY_MS || 5000);
const eventName = 'App\\Events\\AgentAssigned';

if (!reverbKey) {
    console.error('REVERB_APP_KEY is missing from .env');
    process.exit(1);
}

if (!fs.existsSync(fixturePath)) {
    console.error(`Fixture not found: ${fixturePath}. Run: php artisan db:seed --class=ExperimentSeeder`);
    process.exit(1);
}

const fixture = JSON.parse(fs.readFileSync(fixturePath, 'utf8'));
const allAgents = fixture.agents || [];
const agents = agentLimit > 0 ? allAgents.slice(0, agentLimit) : allAgents;

if (agents.length === 0) {
    console.error('No agents found in fixture.');
    process.exit(1);
}

Pusher.logToConsole = false;

const stats = {
    connected: 0,
    subscribed: 0,
    clockIns: 0,
    clockOuts: 0,
    assigned: 0,
    pickedUp: 0,
    delivered: 0,
    errors: 0,
};

const states = [];
const errorSamples = [];
let stopping = false;
let readySignaled = false;

function sleep(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

function logError(state, message) {
    stats.errors++;

    if (errorSamples.length < 20) {
        errorSamples.push(`agent=${state.agent.email}: ${message}`);
        console.error(`[agent ${state.agent.email}] ${message}`);
    }
}

function schedule(state, callback, delay) {
    const timer = setTimeout(() => {
        state.timers.delete(timer);
        callback();
    }, delay);

    state.timers.add(timer);

    return timer;
}

function sendMessage(state, type, payload = {}) {
    if (!state.subscribed || stopping) {
        return false;
    }

    try {
        state.channel.trigger('client-agent-message', { type, payload });

        return true;
    } catch (error) {
        logError(state, `trigger ${type} failed: ${error.message}`);

        return false;
    }
}

function parseAssignedPayload(raw) {
    let value = raw;

    for (let depth = 0; depth < 3; depth++) {
        if (typeof value === 'string') {
            try {
                value = JSON.parse(value);
            } catch {
                return null;
            }
        }

        if (value && typeof value === 'object' && value.delivery_id) {
            return value;
        }

        if (value && typeof value === 'object' && value.data !== undefined) {
            value = value.data;
            continue;
        }

        return null;
    }

    return value && typeof value === 'object' && value.delivery_id ? value : null;
}

function handleAssigned(state, rawPayload) {
    const payload = parseAssignedPayload(rawPayload);
    const deliveryId = payload?.delivery_id;

    if (!deliveryId) {
        logError(state, `invalid assignment payload: ${JSON.stringify(rawPayload)}`);

        return;
    }

    if (state.busy) {
        logError(state, `received assignment ${deliveryId} while busy with ${state.activeDeliveryId}`);

        return;
    }

    state.busy = true;
    state.activeDeliveryId = deliveryId;
    stats.assigned++;

    schedule(state, () => {
        if (stopping) {
            return;
        }

        sendMessage(state, 'PickedUp', { delivery_id: deliveryId });
        stats.pickedUp++;

        schedule(state, () => {
            if (stopping) {
                return;
            }

            sendMessage(state, 'Delivered', { delivery_id: deliveryId });
            stats.delivered++;
            state.totalDelivered++;
            state.cycleDelivered++;
            state.busy = false;
            state.activeDeliveryId = null;

            if (state.cycleDelivered >= clockOutAfter) {
                state.cycleDelivered = 0;
                state.clockedOut = true;
                sendMessage(state, 'ClockOut');
                stats.clockOuts++;

                schedule(state, () => {
                    if (stopping) {
                        return;
                    }

                    sendMessage(state, 'ClockIn');
                    state.clockedOut = false;
                    stats.clockIns++;
                }, clockOutDurationMs);
            }
        }, deliveryDelayMs);
    }, pickupDelayMs);
}

function markReadyIfComplete() {
    if (readySignaled || stats.subscribed < agents.length) {
        return;
    }

    readySignaled = true;
    console.log(`AGENTS_READY ${stats.subscribed}/${agents.length}`);
}

function createAgentState(agent) {
    const pusher = new Pusher(reverbKey, {
        cluster: 'mt1',
        wsHost: reverbHost,
        wsPort: reverbPort,
        wssPort: reverbPort,
        forceTLS: false,
        enabledTransports: ['ws'],
        disableStats: true,
        authEndpoint: `${apiUrl}/api/broadcasting/auth`,
        auth: {
            headers: {
                Authorization: `Bearer ${agent.token}`,
                Accept: 'application/json',
            },
        },
    });

    const state = {
        agent,
        pusher,
        channel: null,
        subscribed: false,
        initialSubscriptionHandled: false,
        busy: false,
        activeDeliveryId: null,
        cycleDelivered: 0,
        totalDelivered: 0,
        clockedOut: true,
        timers: new Set(),
    };

    const channel = pusher.subscribe(`private-agents.${agent.id}`);
    state.channel = channel;

    channel.bind('pusher:subscription_succeeded', () => {
        if (!state.initialSubscriptionHandled) {
            state.initialSubscriptionHandled = true;
            stats.connected++;
            stats.subscribed++;
            state.subscribed = true;
            sendMessage(state, 'ClockIn');
            state.clockedOut = false;
            stats.clockIns++;

            if (stats.subscribed % 100 === 0) {
                console.log(`AGENTS_PROGRESS ${stats.subscribed}/${agents.length}`);
            }

            markReadyIfComplete();
        } else {
            state.subscribed = true;
        }
    });

    channel.bind('pusher:subscription_error', (error) => {
        logError(state, `subscription error: ${JSON.stringify(error)}`);
    });

    channel.bind(eventName, (payload) => {
        handleAssigned(state, payload);
    });

    pusher.connection.bind('error', (error) => {
        logError(state, `connection error: ${error?.message || JSON.stringify(error)}`);
    });

    states.push(state);
}

function stop() {
    if (stopping) {
        return;
    }

    stopping = true;

    for (const state of states) {
        for (const timer of state.timers) {
            clearTimeout(timer);
        }

        state.timers.clear();

        try {
            state.pusher.disconnect();
        } catch {
            // Ignore disconnect errors during shutdown.
        }
    }

    console.log(
        `AGENT_CLIENT_STOPPED subscribed=${stats.subscribed}/${agents.length} assigned=${stats.assigned} picked_up=${stats.pickedUp} delivered=${stats.delivered} clock_ins=${stats.clockIns} clock_outs=${stats.clockOuts} errors=${stats.errors}`,
    );

    setTimeout(() => process.exit(0), 100);
}

process.on('SIGTERM', stop);
process.on('SIGINT', stop);
process.stdin.on('data', (chunk) => {
    if (chunk.toString().includes('STOP')) {
        stop();
    }
});
process.stdin.resume();

console.log(`Connecting ${agents.length} agents to ${reverbHost}:${reverbPort}...`);

for (let offset = 0; offset < agents.length; offset += rampBatchSize) {
    for (const agent of agents.slice(offset, offset + rampBatchSize)) {
        createAgentState(agent);
    }

    if (offset + rampBatchSize < agents.length) {
        await sleep(rampIntervalMs);
    }
}

console.log(`All ${agents.length} agent connections requested; waiting for subscriptions...`);
