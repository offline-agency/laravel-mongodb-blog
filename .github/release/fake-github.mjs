// An in-memory GitHub REST API for the release tests: only the endpoints release.mjs uses.

export function fakeGitHub({ pulls = [], checks = {}, onMain = [], tags = [], releases = [] } = {}) {
    const state = {
        pulls: new Map(pulls.map((pull) => [pull.number, { labels: [], title: `PR ${pull.number}`, ...pull }])),
        checks,
        onMain: new Set(onMain),
        refs: new Map(), // tag name => { type, sha }
        tagObjects: new Map(), // sha => { object: { sha }, message }
        releases: new Map(releases.map((tag) => [tag, { tag_name: tag }])),
        requests: [],
    };
    let counter = 0;
    for (const tag of tags) {
        if (tag.annotated === false) {
            state.refs.set(tag.name, { type: 'commit', sha: tag.commit });
        } else {
            const sha = `tagobj${++counter}`;
            state.tagObjects.set(sha, { object: { sha: tag.commit }, message: tag.message ?? '' });
            state.refs.set(tag.name, { type: 'tag', sha });
        }
    }

    const json = (status, body) => new Response(body === undefined ? null : JSON.stringify(body), { status });

    async function fetchImpl(url, { method = 'GET', body } = {}) {
        const { pathname, searchParams } = new URL(url);
        const path = pathname.replace(/^\/repos\/[^/]+\/[^/]+/, '');
        state.requests.push({ method, path, body: body ? JSON.parse(body) : undefined });
        let m;

        if (method === 'GET' && (m = /^\/pulls\/(\d+)$/.exec(path))) {
            const pull = state.pulls.get(Number(m[1]));
            return pull ? json(200, pull) : json(404, { message: 'Not Found' });
        }
        if (method === 'GET' && path === '/pulls') {
            const page = Number(searchParams.get('page') ?? 1);
            const list = [...state.pulls.values()].filter((p) => p.state === 'closed' && p.base.ref === searchParams.get('base'));
            return json(200, page === 1 ? list : []);
        }
        if (method === 'GET' && (m = /^\/commits\/([^/]+)\/pulls$/.exec(path))) {
            return json(200, [...state.pulls.values()].filter((p) => p.merge_commit_sha === m[1]));
        }
        if (method === 'GET' && (m = /^\/compare\/([^.]+)\.\.\.(.+)$/.exec(path))) {
            return json(200, { status: state.onMain.has(m[1]) ? 'ahead' : 'diverged' });
        }
        if (method === 'GET' && (m = /^\/commits\/([^/]+)\/check-runs$/.exec(path))) {
            const runs = Number(searchParams.get('page') ?? 1) === 1 ? state.checks[m[1]] ?? [] : [];
            return json(200, { total_count: runs.length, check_runs: runs });
        }
        if (method === 'GET' && path === '/git/matching-refs/tags/v') {
            return json(200, [...state.refs].map(([name, object]) => ({ ref: `refs/tags/${name}`, object })));
        }
        if (method === 'GET' && (m = /^\/git\/tags\/(.+)$/.exec(path))) {
            return json(200, state.tagObjects.get(m[1]));
        }
        if (method === 'GET' && (m = /^\/releases\/tags\/(.+)$/.exec(path))) {
            const release = state.releases.get(decodeURIComponent(m[1]));
            return release ? json(200, release) : json(404, { message: 'Not Found' });
        }
        if (method === 'POST' && path === '/git/tags') {
            const data = JSON.parse(body);
            const sha = `tagobj${++counter}`;
            state.tagObjects.set(sha, { object: { sha: data.object }, message: data.message });
            return json(201, { sha });
        }
        if (method === 'POST' && path === '/git/refs') {
            const data = JSON.parse(body);
            const name = data.ref.replace('refs/tags/', '');
            if (state.refs.has(name)) return json(422, { message: 'Reference already exists' });
            state.refs.set(name, { type: 'tag', sha: data.sha });
            return json(201, { ref: data.ref });
        }
        if (method === 'POST' && path === '/releases') {
            const data = JSON.parse(body);
            if (state.releases.has(data.tag_name)) return json(422, { message: 'already_exists' });
            state.releases.set(data.tag_name, data);
            return json(201, data);
        }
        return json(500, { message: `fake GitHub: unhandled ${method} ${path}` });
    }

    return { state, fetchImpl, writes: () => state.requests.filter((r) => r.method !== 'GET') };
}
