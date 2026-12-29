import fs from 'node:fs';
import path from 'node:path';
import { spawn, execFile } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';

const execFileAsync = promisify(execFile);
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
const fixturePath = env.EXPERIMENT_FIXTURE || path.join(projectRoot, 'storage/app/experiment/fixtures.json');
const agentLimit = Number(env.EXPERIMENT_AGENT_LIMIT || 0);
const creationWindowMs = Number(env.EXPERIMENT_CREATION_WINDOW_MS || 600000);
const intervalMs = Number(env.EXPERIMENT_INTERVAL_MS || 300);
const totalDeliveries = Number(env.EXPERIMENT_TOTAL_DELIVERIES || Math.round(creationWindowMs / intervalMs));
const readyTimeoutMs = Number(env.EXPERIMENT_READY_TIMEOUT_MS || 180000);
const drainTimeoutMs = Number(env.EXPERIMENT_DRAIN_TIMEOUT_MS || 180000);
const p99LimitSeconds = Number(env.EXPERIMENT_P99_LIMIT_SECONDS || 10.5);
const dbUser = env.DB_USERNAME || 'sail';
const dbName = env.DB_DATABASE || 'dms_api';

if (!fs.existsSync(fixturePath)) {
    console.error(`Fixture not found: ${fixturePath}. Run: php artisan db:seed --class=ExperimentSeeder`);
    process.exit(1);
}

const fixture = JSON.parse(fs.readFileSync(fixturePath, 'utf8'));
const expectedAgents = agentLimit > 0 ? Math.min(agentLimit, fixture.agents.length) : fixture.agents.length;
const targets = fixture.delivery_targets || [];

if (targets.length === 0 || expectedAgents === 0) {
    console.error('Fixture is missing delivery targets or agents.');
    process.exit(1);
}

function sleep(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

async function psql(sql) {
    const { stdout } = await execFileAsync(
        'docker',
        [
            'compose',
            'exec',
            '-T',
            'pgsql',
            'psql',
            '-U',
            dbUser,
            '-d',
            dbName,
            '-t',
            '-A',
            '--no-align',
            '-c',
            sql,
        ],
        {
            cwd: projectRoot,
            maxBuffer: 10 * 1024 * 1024,
        },
    );

    return stdout.trim();
}

async function queryJson(sql) {
    const raw = await psql(sql);
    const line = raw.split(/\r?\n/).map((line) => line.trim()).filter(Boolean).pop();

    return JSON.parse(line);
}

async function getStatusSummary() {
    return queryJson(`
        SELECT json_build_object(
            'total', COUNT(*),
            'delivered', COUNT(*) FILTER (WHERE status = 'Delivered'),
            'new', COUNT(*) FILTER (WHERE status = 'New'),
            'assigned', COUNT(*) FILTER (WHERE status = 'Assigned'),
            'picked_up', COUNT(*) FILTER (WHERE status = 'PickedUp'),
            'pending', COUNT(*) FILTER (WHERE status <> 'Delivered')
        )
        FROM deliveries
    `);
}

async function getFinalStats() {
    const deliveryStats = await queryJson(`
        SELECT json_build_object(
            'total', COUNT(*),
            'delivered', COUNT(*) FILTER (WHERE status = 'Delivered'),
            'new', COUNT(*) FILTER (WHERE status = 'New'),
            'assigned', COUNT(*) FILTER (WHERE status = 'Assigned'),
            'picked_up', COUNT(*) FILTER (WHERE status = 'PickedUp'),
            'p50_assigned_to_delivered', percentile_cont(0.50) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (delivered_at - assigned_at))),
            'p95_assigned_to_delivered', percentile_cont(0.95) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (delivered_at - assigned_at))),
            'p99_assigned_to_delivered', percentile_cont(0.99) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (delivered_at - assigned_at))),
            'max_assigned_to_delivered', MAX(EXTRACT(EPOCH FROM (delivered_at - assigned_at))),
            'min_assigned_to_delivered', MIN(EXTRACT(EPOCH FROM (delivered_at - assigned_at))),
            'p99_picked_up_to_delivered', percentile_cont(0.99) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (delivered_at - picked_up_at))),
            'p99_created_to_assigned', percentile_cont(0.99) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (assigned_at - created_at))),
            'p99_created_to_delivered', percentile_cont(0.99) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (delivered_at - created_at)))
        )
        FROM deliveries
        WHERE status = 'Delivered' AND assigned_at IS NOT NULL AND delivered_at IS NOT NULL
    `);

    let failedJobs = null;

    try {
        failedJobs = Number(await psql('SELECT COUNT(*) FROM failed_jobs'));
    } catch {
        // failed_jobs table may not exist in some setups.
    }

    return {
        ...deliveryStats,
        failed_jobs: failedJobs,
    };
}

async function waitForAvailableAgents() {
    const deadline = Date.now() + readyTimeoutMs;
    let lastLogAt = 0;

    while (Date.now() < deadline) {
        const available = Number(await psql("SELECT COUNT(*) FROM agents WHERE status = 'Available'"));

        if (available === expectedAgents) {
            console.log(`Server sees ${available} available agents (expected ${expectedAgents})`);
            return;
        }

        if (available > expectedAgents) {
            throw new Error(
                `Found ${available} available agents but expected ${expectedAgents}; reseed before running.`,
            );
        }

        if (Date.now() - lastLogAt >= 5000) {
            console.log(`Waiting for clock-ins: ${available}/${expectedAgents} agents available`);
            lastLogAt = Date.now();
        }

        await sleep(500);
    }

    throw new Error(`Timed out waiting for ${expectedAgents} available agents.`);
}

async function createDeliveryOnce(target) {
    const response = await fetch(`${apiUrl}/api/deliveries`, {
        method: 'POST',
        headers: {
            Authorization: `Bearer ${fixture.runner_token}`,
            Accept: 'application/json',
            'Content-Type': 'application/json',
        },
        body: JSON.stringify(target),
        signal: AbortSignal.timeout(5000),
    });

    const body = await response.text();

    if (response.status !== 201 && response.status !== 200) {
        throw new Error(`HTTP ${response.status}: ${body}`);
    }

    return JSON.parse(body);
}

async function createDeliveryWithRetry(target) {
    let lastError;

    for (let attempt = 1; attempt <= 3; attempt++) {
        try {
            return await createDeliveryOnce(target);
        } catch (error) {
            lastError = error;

            if (attempt < 3) {
                await sleep(50);
            }
        }
    }

    throw lastError;
}

let activeAgentChild = null;

function startAgentClient() {
    return new Promise((resolve, reject) => {
        const child = spawn(process.execPath, [path.join(projectRoot, 'experiment-agent-client.mjs')], {
            cwd: projectRoot,
            env: { ...process.env, ...env },
            stdio: ['pipe', 'pipe', 'inherit'],
        });

        activeAgentChild = child;

        let buffer = '';
        let ready = false;
        const readyTimer = setTimeout(() => {
            if (!ready) {
                child.kill('SIGTERM');
                reject(new Error(`Agent client did not become ready within ${readyTimeoutMs}ms`));
            }
        }, readyTimeoutMs);

        child.stdout.setEncoding('utf8');
        child.stdout.on('data', (chunk) => {
            buffer += chunk;

            const lines = buffer.split(/\r?\n/);
            buffer = lines.pop() || '';

            for (const line of lines) {
                if (!line) {
                    continue;
                }

                if (line.startsWith('AGENTS_')) {
                    console.log(`[agents] ${line}`);
                } else {
                    console.log(line);
                }

                if (!ready && line.startsWith('AGENTS_READY ')) {
                    ready = true;
                    clearTimeout(readyTimer);
                    resolve(child);
                }
            }
        });

        child.on('error', (error) => {
            clearTimeout(readyTimer);

            if (!ready) {
                reject(error);
            }
        });

        child.on('exit', (code, signal) => {
            clearTimeout(readyTimer);

            if (!ready) {
                reject(new Error(`Agent client exited before ready (code=${code}, signal=${signal})`));
            }
        });
    });
}

async function stopAgentClient(child) {
    if (!child || child.exitCode !== null) {
        return;
    }

    await new Promise((resolve) => {
        const timeout = setTimeout(() => {
            child.kill('SIGKILL');
            resolve();
        }, 3000);

        child.once('exit', () => {
            clearTimeout(timeout);
            resolve();
        });

        child.kill('SIGTERM');
    });
}

async function main() {
    let agentChild = null;
    let interrupted = false;

    process.on('SIGINT', () => {
        interrupted = true;
        agentChild?.kill('SIGTERM');
        process.exit(130);
    });

    console.log(
        `Starting experiment: ${totalDeliveries} deliveries every ${intervalMs}ms over ${(creationWindowMs / 1000).toFixed(0)}s using ${expectedAgents} agents`,
    );

    agentChild = await startAgentClient();
    await waitForAvailableAgents();

    const pending = [];
    let created = 0;
    let failed = 0;
    const startTime = Date.now();

    for (let index = 0; index < totalDeliveries; index++) {
        const targetTime = startTime + index * intervalMs;
        const waitMs = targetTime - Date.now();

        if (waitMs > 0) {
            await sleep(waitMs);
        }

        const target = targets[index % targets.length];

        pending.push(
            createDeliveryWithRetry(target)
                .then(() => {
                    created++;
                })
                .catch((error) => {
                    failed++;
                    console.error(`Creation failed at index ${index}: ${error.message}`);
                }),
        );

        if ((index + 1) % 100 === 0) {
            const elapsedSeconds = ((Date.now() - startTime) / 1000).toFixed(1);
            console.log(
                `Creation progress: ${index + 1}/${totalDeliveries} scheduled, created=${created}, failed=${failed}, elapsed=${elapsedSeconds}s`,
            );
        }
    }

    await Promise.all(pending);
    const creationDurationMs = Date.now() - startTime;
    console.log(
        `Creation window finished: scheduled=${totalDeliveries}, created=${created}, failed=${failed}, elapsed=${(creationDurationMs / 1000).toFixed(1)}s`,
    );

    const drainStart = Date.now();
    let summary;

    while (true) {
        summary = await getStatusSummary();
        const elapsed = ((Date.now() - drainStart) / 1000).toFixed(1);

        if (summary.pending === 0 || (summary.total > 0 && summary.delivered === summary.total)) {
            console.log(`Drain complete in ${elapsed}s: ${JSON.stringify(summary)}`);
            break;
        }

        if (Date.now() - drainStart > drainTimeoutMs) {
            console.error(`Drain timed out after ${(drainTimeoutMs / 1000).toFixed(0)}s: ${JSON.stringify(summary)}`);
            break;
        }

        if (Math.floor((Date.now() - drainStart) / 2000) !== Math.floor((Date.now() - drainStart - 1000) / 2000)) {
            console.log(`Draining (${elapsed}s): ${JSON.stringify(summary)}`);
        }

        await sleep(1000);
    }

    await stopAgentClient(agentChild);

    const stats = await getFinalStats();
    const elapsedTotalSeconds = ((Date.now() - startTime) / 1000).toFixed(1);

    console.log('Experiment finished.');
    console.log(`Total elapsed: ${elapsedTotalSeconds}s`);
    console.log(JSON.stringify(stats, null, 2));

    const allDelivered =
        stats.total === totalDeliveries &&
        stats.delivered === totalDeliveries &&
        stats.new === 0 &&
        stats.assigned === 0 &&
        stats.picked_up === 0;
    const p99Ok = stats.p99_assigned_to_delivered !== null && stats.p99_assigned_to_delivered <= p99LimitSeconds;

    console.log(`All ${totalDeliveries} deliveries delivered: ${allDelivered ? 'PASS' : 'FAIL'}`);
    console.log(
        `p99 assigned->delivered: ${stats.p99_assigned_to_delivered}s (limit ${p99LimitSeconds}s): ${p99Ok ? 'PASS' : 'FAIL'}`,
    );

    if (interrupted || !allDelivered) {
        process.exitCode = 1;
    }
}

main().catch(async (error) => {
    console.error(`Experiment failed: ${error.stack || error.message}`);
    await stopAgentClient(activeAgentChild);
    process.exit(1);
});
