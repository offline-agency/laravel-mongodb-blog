// Release automation for merged pull requests. No dependencies: Node 20+ (fetch).
//
// One run reconciles every merged, eligible and unreleased pull request in history order
// (merge time on the base branch), so a missed or failed run is caught up by the next one.
// Each release is an annotated tag vX.Y.Z on the merge commit and a GitHub release; both carry
// a metadata line, which is how a re-run recognises work already done.
//
// Usage in Actions: node .github/release/release.mjs   (reads GITHUB_* and INPUT_* env vars)

import { readFileSync, appendFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

export const METADATA_PREFIX = 'release-metadata: ';

export class ReleaseError extends Error {}

// ---- GitHub REST client ---------------------------------------------------------------------

export function createGitHub({ token, repository, fetchImpl = fetch, dryRun = true, apiUrl = 'https://api.github.com' }) {
    const writes = [];

    async function request(method, path, body) {
        if (method !== 'GET' && dryRun) {
            // a dry run never writes, whatever the caller does
            throw new ReleaseError(`dry run: refusing ${method} ${path}`);
        }
        if (method !== 'GET') {
            writes.push({ method, path, body });
        }
        const response = await fetchImpl(`${apiUrl}/repos/${repository}${path}`, {
            method,
            headers: {
                accept: 'application/vnd.github+json',
                authorization: `Bearer ${token}`,
                'x-github-api-version': '2022-11-28',
                ...(body ? { 'content-type': 'application/json' } : {}),
            },
            body: body ? JSON.stringify(body) : undefined,
        });
        if (response.status === 404 && method === 'GET') {
            return null;
        }
        if (!response.ok) {
            throw new ReleaseError(`${method} ${path} failed: ${response.status} ${await response.text()}`);
        }
        return response.status === 204 ? null : response.json();
    }

    async function paginate(path, pick = (page) => page, maxPages = 10) {
        const items = [];
        for (let page = 1; page <= maxPages; page++) {
            const separator = path.includes('?') ? '&' : '?';
            const batch = pick(await request('GET', `${path}${separator}per_page=100&page=${page}`)) ?? [];
            items.push(...batch);
            if (batch.length < 100) {
                break;
            }
        }
        return items;
    }

    return {
        writes,
        dryRun,
        pull: (number) => request('GET', `/pulls/${number}`),
        mergedPulls: (base) => paginate(`/pulls?state=closed&base=${encodeURIComponent(base)}&sort=updated&direction=desc`),
        pullsForCommit: (sha) => request('GET', `/commits/${sha}/pulls`),
        compare: (base, head) => request('GET', `/compare/${base}...${encodeURIComponent(head)}`),
        checkRuns: (sha) => paginate(`/commits/${sha}/check-runs`, (page) => page?.check_runs),
        tagRefs: () => request('GET', '/git/matching-refs/tags/v'),
        tagObject: (sha) => request('GET', `/git/tags/${sha}`),
        releaseByTag: (tag) => request('GET', `/releases/tags/${encodeURIComponent(tag)}`),
        createTagObject: (body) => request('POST', '/git/tags', body),
        createRef: (body) => request('POST', '/git/refs', body),
        createRelease: (body) => request('POST', '/releases', body),
    };
}

// ---- versions and labels --------------------------------------------------------------------

export function parseVersion(tag) {
    const match = /^v(\d+)\.(\d+)\.(\d+)$/.exec(tag);
    return match ? match.slice(1).map(Number) : null;
}

export function compareVersions(a, b) {
    for (let i = 0; i < 3; i++) {
        if (a[i] !== b[i]) return a[i] - b[i];
    }
    return 0;
}

export function bumpFor(pull, config) {
    const names = (pull.labels ?? []).map((label) => label.name).filter((name) => name in config.labels);
    if (names.length > 1) {
        throw new ReleaseError(`#${pull.number} has conflicting release labels: ${names.sort().join(', ')}. Keep one of them.`);
    }
    return names.length === 1 ? config.labels[names[0]] : config.default_bump;
}

export function nextVersion(latest, bump, config) {
    if (latest === null) {
        return `v${config.first_version}`;
    }
    const [major, minor, patch] = latest;
    if (bump === 'major') return `v${major + 1}.0.0`;
    if (bump === 'minor') return `v${major}.${minor + 1}.0`;
    return `v${major}.${minor}.${patch + 1}`;
}

export function metadataLine(data) {
    return METADATA_PREFIX + JSON.stringify(data);
}

export function readMetadata(text) {
    for (const line of (text ?? '').split('\n')) {
        const at = line.indexOf(METADATA_PREFIX);
        if (at !== -1) {
            try {
                return JSON.parse(line.slice(at + METADATA_PREFIX.length).replace(/\s*-->\s*$/, ''));
            } catch {
                return null;
            }
        }
    }
    return null;
}

// ---- state of the repository ----------------------------------------------------------------

/** Every vX.Y.Z tag with its commit and, for annotated tags, the metadata. */
export async function loadTags(api) {
    const tags = new Map();
    for (const ref of (await api.tagRefs()) ?? []) {
        const name = ref.ref.replace('refs/tags/', '');
        if (!parseVersion(name)) continue;
        let commit = ref.object.sha;
        let metadata = null;
        if (ref.object.type === 'tag') {
            const tag = await api.tagObject(ref.object.sha);
            commit = tag.object.sha;
            metadata = readMetadata(tag.message);
        }
        tags.set(name, { name, commit, metadata });
    }
    return tags;
}

/** Why a merged pull request cannot be released yet, or null when it can. */
export async function ineligibility(api, pull, config) {
    if (!pull.merged_at || !pull.merge_commit_sha) return 'not merged';
    if (pull.base.ref !== config.base_branch) return `merged into ${pull.base.ref}, not ${config.base_branch}`;

    const comparison = await api.compare(pull.merge_commit_sha, config.base_branch);
    if (!comparison || !['ahead', 'identical'].includes(comparison.status)) {
        return `merge commit ${pull.merge_commit_sha.slice(0, 7)} is not reachable from ${config.base_branch}`;
    }

    const latest = new Map();
    for (const run of await api.checkRuns(pull.merge_commit_sha)) {
        const seen = latest.get(run.name);
        if (!seen || run.id > seen.id) latest.set(run.name, run);
    }
    for (const job of config.required_jobs) {
        const run = latest.get(job);
        if (!run) return `required job "${job}" has not run on ${pull.merge_commit_sha.slice(0, 7)}`;
        if (run.status !== 'completed') return `required job "${job}" is ${run.status}`;
        if (run.conclusion !== 'success') return `required job "${job}" concluded ${run.conclusion}`;
    }
    return null;
}

// ---- the run --------------------------------------------------------------------------------

/** The pull request that triggered the run, or null when the event is not about the base branch. */
export async function triggeringPull(api, eventName, event, inputs, config, log) {
    if (eventName === 'pull_request_target') {
        if (event.action !== 'closed' || !event.pull_request?.merged) {
            log(`#${event.pull_request?.number} was closed without merging: nothing to release.`);
            return null;
        }
        return event.pull_request.number;
    }
    if (eventName === 'workflow_run') {
        const run = event.workflow_run;
        if (run.name !== config.ci_workflow || run.head_branch !== config.base_branch || run.event !== 'push') {
            log(`${run.name} on ${run.head_branch} (${run.event}) is not a ${config.ci_workflow} push to ${config.base_branch}.`);
            return null;
        }
        if (run.conclusion !== 'success') {
            log(`${config.ci_workflow} concluded ${run.conclusion} on ${run.head_sha.slice(0, 7)}: nothing to release.`);
            return null;
        }
        const pulls = ((await api.pullsForCommit(run.head_sha)) ?? []).filter((pull) => pull.merge_commit_sha === run.head_sha);
        if (pulls.length === 0) {
            log(`${run.head_sha.slice(0, 7)} is not the merge commit of a pull request: nothing to release.`);
            return null;
        }
        return pulls[0].number;
    }
    if (eventName === 'workflow_dispatch') {
        const number = Number(inputs.pr_number);
        if (!Number.isInteger(number) || number <= 0) {
            throw new ReleaseError(`pr_number must be a pull request number, got "${inputs.pr_number}".`);
        }
        return number;
    }
    throw new ReleaseError(`Unsupported event ${eventName}.`);
}

export async function run({ api, eventName, event, inputs = {}, config, log = console.log }) {
    const result = { trigger: null, planned: [], released: [], waiting: null, skipped: [] };

    const number = await triggeringPull(api, eventName, event, inputs, config, log);
    if (number === null) return result;
    result.trigger = number;

    const trigger = await api.pull(number);
    if (!trigger) throw new ReleaseError(`Pull request #${number} does not exist.`);
    bumpFor(trigger, config); // conflicting labels fail early, before any write

    const activation = await api.pull(config.activation_pr);
    if (!activation?.merged_at || activation.base.ref !== config.base_branch) {
        result.waiting = `activation pull request #${config.activation_pr} is not merged into ${config.base_branch} yet`;
        log(`Not releasing: ${result.waiting}.`);
        return result;
    }
    if (trigger.merged_at && trigger.merged_at < activation.merged_at) {
        result.skipped.push({ number, reason: `merged before the activation pull request #${config.activation_pr}` });
        log(`#${number} was merged before #${config.activation_pr}: releases start with #${config.activation_pr}.`);
        return result;
    }

    const tags = await loadTags(api);
    const releasedPulls = new Map([...tags.values()].filter((tag) => tag.metadata?.pr).map((tag) => [tag.metadata.pr, tag]));

    // every merged pull request since activation, oldest merge first
    const pulls = (await api.mergedPulls(config.base_branch))
        .filter((pull) => pull.merged_at && pull.merged_at >= activation.merged_at)
        .sort((a, b) => a.merged_at.localeCompare(b.merged_at) || a.number - b.number);
    if (trigger.merged_at && !pulls.some((pull) => pull.number === trigger.number)) {
        pulls.push(trigger);
    }

    let latest = [...tags.keys()].map(parseVersion).sort(compareVersions).at(-1) ?? null;

    for (const listed of pulls) {
        const done = releasedPulls.get(listed.number);
        if (done) {
            if (done.commit !== listed.merge_commit_sha || done.metadata.sha !== listed.merge_commit_sha) {
                throw new ReleaseError(`Conflict: tag ${done.name} records #${listed.number} but points at ${done.commit.slice(0, 7)}, not at its merge commit ${listed.merge_commit_sha.slice(0, 7)}. Resolve it by hand.`);
            }
            await ensureRelease(api, done, listed, result, log);
            continue;
        }
        const pull = listed.number === trigger.number ? trigger : await api.pull(listed.number);
        const reason = await ineligibility(api, pull, config);
        if (reason) {
            // later pull requests wait: versions are assigned in history order
            result.waiting = `#${pull.number}: ${reason}`;
            log(`Waiting: ${result.waiting}.`);
            break;
        }

        const bump = latest === null ? 'first release' : bumpFor(pull, config);
        const version = nextVersion(latest, bump, config);
        // the version is above every existing tag; a tag with this name can only appear concurrently,
        // and then creating the ref fails below
        const metadata = { pr: pull.number, sha: pull.merge_commit_sha, version, bump };
        result.planned.push(metadata);
        log(`${api.dryRun ? 'Would release' : 'Releasing'} ${version} for #${pull.number} (${bump}) at ${pull.merge_commit_sha.slice(0, 7)}.`);

        if (!api.dryRun) {
            const tag = await api.createTagObject({
                tag: version,
                message: `${version}: ${pull.title} (#${pull.number})\n\n${metadataLine(metadata)}\n`,
                object: pull.merge_commit_sha,
                type: 'commit',
            });
            try {
                await api.createRef({ ref: `refs/tags/${version}`, sha: tag.sha });
            } catch (error) {
                throw new ReleaseError(`Conflict: could not create tag ${version} on ${pull.merge_commit_sha.slice(0, 7)} for #${pull.number} (${error.message}). Another tag with this name exists: resolve it by hand.`);
            }
            const created = { name: version, commit: pull.merge_commit_sha, metadata };
            tags.set(version, created);
            await ensureRelease(api, created, pull, result, log);
        }
        latest = parseVersion(version);
    }

    return result;
}

async function ensureRelease(api, tag, pull, result, log) {
    if (await api.releaseByTag(tag.name)) {
        return;
    }
    if (api.dryRun) {
        log(`Would create the missing release ${tag.name} for #${tag.metadata.pr}.`);
        result.planned.push({ ...tag.metadata, release_only: true });
        return;
    }
    await api.createRelease({
        tag_name: tag.name,
        name: tag.name,
        body: `${pull.title} (#${pull.number})\n\n${pull.html_url ?? ''}\n\n<!-- ${metadataLine(tag.metadata)} -->\n`,
        draft: false,
        prerelease: false,
        make_latest: 'true',
    });
    result.released.push(tag.metadata);
    log(`Released ${tag.name} for #${tag.metadata.pr}.`);
}

// ---- entry point ----------------------------------------------------------------------------

async function main() {
    const config = JSON.parse(readFileSync(new URL('./release-config.json', import.meta.url), 'utf8'));
    const eventName = process.env.GITHUB_EVENT_NAME;
    const event = JSON.parse(readFileSync(process.env.GITHUB_EVENT_PATH, 'utf8'));
    const inputs = event.inputs ?? {};
    // only a manual run can be a dry run; it is one unless dry_run is explicitly false
    const dryRun = eventName === 'workflow_dispatch' ? String(inputs.dry_run ?? 'true') !== 'false' : process.env.RELEASE_DRY_RUN === 'true';

    const api = createGitHub({ token: process.env.GITHUB_TOKEN, repository: process.env.GITHUB_REPOSITORY, dryRun });
    const result = await run({ api, eventName, event, inputs, config });

    const summary = [
        `### Release ${dryRun ? '(dry run)' : ''}`,
        '',
        `Trigger: ${result.trigger ? `#${result.trigger}` : 'none'}`,
        '',
        ...result.planned.map((r) => `- ${dryRun ? 'would release' : 'released'} **${r.version}** for #${r.pr} (${r.bump ?? 'release only'}) at \`${r.sha.slice(0, 7)}\``),
        result.waiting ? `- waiting: ${result.waiting}` : '',
        `- writes: ${api.writes.length}`,
    ].join('\n');
    if (process.env.GITHUB_STEP_SUMMARY) appendFileSync(process.env.GITHUB_STEP_SUMMARY, summary + '\n');
    console.log(summary);
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    main().catch((error) => {
        console.error(error instanceof ReleaseError ? `::error::${error.message}` : error);
        process.exit(1);
    });
}
