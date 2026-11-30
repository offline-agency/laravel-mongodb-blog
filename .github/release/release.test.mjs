// node --test .github/release/release.test.mjs
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { createGitHub, readMetadata, ReleaseError, run } from './release.mjs';
import { fakeGitHub } from './fake-github.mjs';

const config = JSON.parse(readFileSync(new URL('./release-config.json', import.meta.url), 'utf8'));
const green = [
    { id: 1, name: 'Tests (PHP 8.6)', status: 'completed', conclusion: 'success' },
    { id: 2, name: 'Benchmark smoke', status: 'completed', conclusion: 'success' },
    { id: 3, name: 'Tests (PHP 8.4)', status: 'completed', conclusion: 'success' },
    { id: 4, name: 'Tests (PHP 8.5)', status: 'completed', conclusion: 'success' },
];
const merged = (number, sha, at, extra = {}) => ({
    number, state: 'closed', merged_at: `2026-12-0${at}T10:00:00Z`, merge_commit_sha: sha, base: { ref: 'main' }, ...extra,
});
const label = (...names) => ({ labels: names.map((name) => ({ name })) });
const metadataTag = (name, commit, pr, bump = 'patch') => ({
    name, commit, message: `${name}\n\nrelease-metadata: ${JSON.stringify({ pr, sha: commit, version: name, bump })}\n`,
});

function setup(options, dryRun = false) {
    const github = fakeGitHub(options);
    const api = createGitHub({ token: 't', repository: 'o/r', fetchImpl: github.fetchImpl, dryRun });
    const logs = [];
    return { github, api, logs, log: (line) => logs.push(line) };
}

const closedEvent = (number, mergedFlag = true) => ({ action: 'closed', pull_request: { number, merged: mergedFlag } });

test('the activation pull request becomes v1.0.0, tagged on its merge commit with metadata', async () => {
    const { github, api, log } = setup({ pulls: [merged(7, 'sha7', 1)], checks: { sha7: green }, onMain: ['sha7'] });

    const result = await run({ api, eventName: 'pull_request_target', event: closedEvent(7), config, log });

    assert.deepEqual(result.released.map((r) => r.version), ['v1.0.0']);
    assert.deepEqual(github.writes().map((w) => `${w.method} ${w.path}`), ['POST /git/tags', 'POST /git/refs', 'POST /releases']);
    const [tag, ref, release] = github.writes().map((w) => w.body);
    assert.equal(tag.object, 'sha7');
    assert.equal(tag.type, 'commit');
    assert.deepEqual(readMetadata(tag.message), { pr: 7, sha: 'sha7', version: 'v1.0.0', bump: 'first release' });
    assert.equal(ref.ref, 'refs/tags/v1.0.0');
    assert.deepEqual(readMetadata(release.body), readMetadata(tag.message));
});

test('labels choose the bump; no label is a patch', async () => {
    for (const [labels, expected] of [[['release:major'], 'v2.0.0'], [['release:minor'], 'v1.1.0'], [['release:patch'], 'v1.0.1'], [[], 'v1.0.1'], [['enhancement'], 'v1.0.1']]) {
        const { api, log } = setup({
            pulls: [merged(7, 'sha7', 1), merged(8, 'sha8', 2, label(...labels))],
            checks: { sha8: green },
            onMain: ['sha7', 'sha8'],
            tags: [metadataTag('v1.0.0', 'sha7', 7)],
            releases: ['v1.0.0'],
        });
        const result = await run({ api, eventName: 'pull_request_target', event: closedEvent(8), config, log });
        assert.deepEqual(result.released.map((r) => r.version), [expected], labels.join(','));
    }
});

test('conflicting release labels fail before any write', async () => {
    const { github, api, log } = setup({
        pulls: [merged(7, 'sha7', 1, label('release:minor', 'release:major'))], checks: { sha7: green }, onMain: ['sha7'],
    });

    await assert.rejects(run({ api, eventName: 'pull_request_target', event: closedEvent(7), config, log }), /conflicting release labels: release:major, release:minor/);
    assert.equal(github.writes().length, 0);
});

test('a pull request closed without merging releases nothing', async () => {
    const { github, api, log } = setup({ pulls: [{ number: 7, state: 'closed', merged_at: null, base: { ref: 'main' } }] });

    const result = await run({ api, eventName: 'pull_request_target', event: closedEvent(7, false), config, log });

    assert.equal(result.trigger, null);
    assert.equal(github.state.requests.length, 0);
});

test('nothing is released while the activation pull request is not merged into main', async () => {
    const { github, api, log } = setup({ pulls: [{ number: 7, state: 'open', merged_at: null, merge_commit_sha: null, base: { ref: 'master' } }] });

    const result = await run({ api, eventName: 'workflow_dispatch', event: {}, inputs: { pr_number: '7' }, config, log });

    assert.match(result.waiting, /activation pull request #7 is not merged into main/);
    assert.equal(github.writes().length, 0);
});

test('pull requests merged before the activation are ignored', async () => {
    const { github, api, log } = setup({ pulls: [merged(5, 'sha5', 1), merged(7, 'sha7', 2)], checks: { sha5: green }, onMain: ['sha5', 'sha7'] });

    const result = await run({ api, eventName: 'workflow_dispatch', event: {}, inputs: { pr_number: '5', dry_run: 'false' }, config, log });

    assert.deepEqual(result.skipped.map((s) => s.number), [5]);
    assert.equal(github.writes().length, 0);
});

test('a merge commit that is not reachable from main is not released', async () => {
    const { github, api, log } = setup({ pulls: [merged(7, 'sha7', 1)], checks: { sha7: green }, onMain: [] });

    const result = await run({ api, eventName: 'pull_request_target', event: closedEvent(7), config, log });

    assert.match(result.waiting, /not reachable from main/);
    assert.equal(github.writes().length, 0);
});

test('required CI jobs must all have succeeded on the merge commit', async () => {
    const cases = {
        'missing job': [green[0]],
        'failed job': [green[0], { ...green[1], conclusion: 'failure' }],
        'running job': [green[0], { ...green[1], status: 'in_progress', conclusion: null }],
        'failed re-run after a success': [...green, { ...green[0], id: 9, conclusion: 'failure' }],
    };
    for (const [name, runs] of Object.entries(cases)) {
        const { github, api, log } = setup({ pulls: [merged(7, 'sha7', 1)], checks: { sha7: runs }, onMain: ['sha7'] });
        const result = await run({ api, eventName: 'pull_request_target', event: closedEvent(7), config, log });
        assert.match(result.waiting, /required job/, name);
        assert.equal(github.writes().length, 0, name);
    }

    // a successful re-run after a failure counts
    const { api, log } = setup({ pulls: [merged(7, 'sha7', 1)], checks: { sha7: [{ ...green[0], conclusion: 'failure' }, { ...green[0], id: 9 }, ...green.slice(1)] }, onMain: ['sha7'] });
    const result = await run({ api, eventName: 'pull_request_target', event: closedEvent(7), config, log });
    assert.deepEqual(result.released.map((r) => r.version), ['v1.0.0']);
});

test('the CI workflow run on main releases the pull request of its merge commit', async () => {
    const { api, log } = setup({ pulls: [merged(7, 'sha7', 1)], checks: { sha7: green }, onMain: ['sha7'] });
    const event = { workflow_run: { name: 'Laravel', head_branch: 'main', event: 'push', conclusion: 'success', head_sha: 'sha7' } };

    const result = await run({ api, eventName: 'workflow_run', event, config, log });

    assert.deepEqual(result.released.map((r) => r.version), ['v1.0.0']);
});

test('a failed, non-main or pull request CI run releases nothing', async () => {
    for (const workflowRun of [
        { name: 'Laravel', head_branch: 'main', event: 'push', conclusion: 'failure', head_sha: 'sha7' },
        { name: 'Laravel', head_branch: 'feature', event: 'push', conclusion: 'success', head_sha: 'sha7' },
        { name: 'Laravel', head_branch: 'main', event: 'pull_request', conclusion: 'success', head_sha: 'sha7' },
    ]) {
        const { github, api, log } = setup({ pulls: [merged(7, 'sha7', 1)], checks: { sha7: green }, onMain: ['sha7'] });
        const result = await run({ api, eventName: 'workflow_run', event: { workflow_run: workflowRun }, config, log });
        assert.equal(result.trigger, null);
        assert.equal(github.writes().length, 0);
    }
});

test('a second run is idempotent', async () => {
    const options = { pulls: [merged(7, 'sha7', 1)], checks: { sha7: green }, onMain: ['sha7'] };
    const { github, api, log } = setup(options);
    await run({ api, eventName: 'pull_request_target', event: closedEvent(7), config, log });
    const writes = github.writes().length;

    // the CI run on main triggers again for the same merge commit
    const again = createGitHub({ token: 't', repository: 'o/r', fetchImpl: github.fetchImpl, dryRun: false });
    const event = { workflow_run: { name: 'Laravel', head_branch: 'main', event: 'push', conclusion: 'success', head_sha: 'sha7' } };
    const result = await run({ api: again, eventName: 'workflow_run', event, config, log });

    assert.equal(github.writes().length, writes);
    assert.deepEqual(result.planned, []);
});

test('a tag without its release gets the release, and only that', async () => {
    const { github, api, log } = setup({
        pulls: [merged(7, 'sha7', 1)], checks: { sha7: green }, onMain: ['sha7'], tags: [metadataTag('v1.0.0', 'sha7', 7, 'first release')],
    });

    const result = await run({ api, eventName: 'pull_request_target', event: closedEvent(7), config, log });

    assert.deepEqual(github.writes().map((w) => `${w.method} ${w.path}`), ['POST /releases']);
    assert.deepEqual(result.released.map((r) => r.version), ['v1.0.0']);
});

test('a release tag that points at another commit than the merge is a conflict', async () => {
    const { github, api, log } = setup({
        pulls: [merged(7, 'sha7', 1)], checks: { sha7: green }, onMain: ['sha7'], tags: [metadataTag('v1.0.0', 'other', 7)], releases: ['v1.0.0'],
    });

    await assert.rejects(run({ api, eventName: 'pull_request_target', event: closedEvent(7), config, log }), /Conflict: tag v1\.0\.0 records #7 but points at other/);
    assert.equal(github.writes().length, 0);
});

test('a tag created concurrently at the computed version fails the run without a release', async () => {
    const { github, api, log } = setup({ pulls: [merged(7, 'sha7', 1)], checks: { sha7: green }, onMain: ['sha7'] });
    // someone pushes v1.0.0 on another commit after this run read the tags
    const read = api.tagRefs;
    api.tagRefs = async () => {
        const refs = await read();
        github.state.refs.set('v1.0.0', { type: 'commit', sha: 'handmade' });
        return refs;
    };

    await assert.rejects(run({ api, eventName: 'pull_request_target', event: closedEvent(7), config, log }), /Conflict: could not create tag v1\.0\.0/);
    assert.deepEqual(github.state.refs.get('v1.0.0'), { type: 'commit', sha: 'handmade' });
    assert.equal(github.writes().filter((w) => w.path === '/releases').length, 0);
});

test('hand-made version tags count as released versions', async () => {
    const { api, log } = setup({
        pulls: [merged(7, 'sha7', 1)], checks: { sha7: green }, onMain: ['sha7'], tags: [{ name: 'v1.4.2', commit: 'old', annotated: false }],
    });

    const result = await run({ api, eventName: 'pull_request_target', event: closedEvent(7), config, log });

    assert.deepEqual(result.released.map((r) => r.version), ['v1.4.3']);
});

test('missed pull requests are released first, in merge order', async () => {
    const { github, api, log } = setup({
        pulls: [merged(7, 'sha7', 1), merged(9, 'sha9', 3, label('release:minor')), merged(8, 'sha8', 2, label('release:major'))],
        checks: { sha7: green, sha8: green, sha9: green },
        onMain: ['sha7', 'sha8', 'sha9'],
    });

    const result = await run({ api, eventName: 'pull_request_target', event: closedEvent(9), config, log });

    assert.deepEqual(result.released.map((r) => `${r.version}#${r.pr}`), ['v1.0.0#7', 'v2.0.0#8', 'v2.1.0#9']);
    assert.deepEqual(github.writes().filter((w) => w.path === '/git/tags').map((w) => w.body.object), ['sha7', 'sha8', 'sha9']);
});

test('a pull request waits behind an earlier one whose CI has not passed', async () => {
    const { github, api, log } = setup({
        pulls: [merged(7, 'sha7', 1), merged(8, 'sha8', 2)],
        checks: { sha7: green.filter((job) => job.name !== 'Benchmark smoke'), sha8: green },
        onMain: ['sha7', 'sha8'],
    });

    const result = await run({ api, eventName: 'pull_request_target', event: closedEvent(8), config, log });

    assert.match(result.waiting, /^#7: required job "Benchmark smoke"/);
    assert.equal(github.writes().length, 0);
});

test('a dry run plans the same releases with zero writes', async () => {
    const options = {
        pulls: [merged(7, 'sha7', 1), merged(8, 'sha8', 2, label('release:minor'))],
        checks: { sha7: green, sha8: green },
        onMain: ['sha7', 'sha8'],
    };
    const { github, api, log, logs } = setup(options, true);

    const result = await run({ api, eventName: 'workflow_dispatch', event: {}, inputs: { pr_number: '8', dry_run: 'true' }, config, log });

    assert.deepEqual(result.planned.map((r) => r.version), ['v1.0.0', 'v1.1.0']);
    assert.equal(github.writes().length, 0);
    assert.equal(api.writes.length, 0);
    assert.ok(logs.some((line) => line.startsWith('Would release v1.1.0 for #8')));
});

test('the client itself refuses writes in a dry run', async () => {
    const { api } = setup({}, true);

    await assert.rejects(api.createRelease({ tag_name: 'v9.9.9' }), /dry run: refusing POST \/releases/);
});

test('a manual run needs a pull request number', async () => {
    const { api, log } = setup({});

    await assert.rejects(run({ api, eventName: 'workflow_dispatch', event: {}, inputs: { pr_number: 'abc' }, config, log }), /pr_number must be/);
});
