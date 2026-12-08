import http from 'k6/http';
import { check } from 'k6';
import { Rate, Trend } from 'k6/metrics';

const base = (__ENV.BASE_URL || '').replace(/\/$/, '');
if (!base) throw new Error('Set BASE_URL to the staging site.');

if (__ENV.SESSION_COOKIE && (!__ENV.USER_AGENT || !__ENV.EXPECTED_TEXT)) {
    throw new Error('Authenticated tests require the login USER_AGENT and an EXPECTED_TEXT marker identifying the signed-in page.');
}
const paths = (__ENV.PATHS || '/').split(',').map((path) => path.trim());
const p95 = Number(__ENV.P95_MS || 20);
const pageHits = new Rate('page_cache_hits');
const edgeHits = new Rate('edge_cache_hits');
const sqlQueries = new Trend('sql_queries');
const cacheWait = new Trend('cache_wait_ms', true);
const thresholds = {
    http_req_waiting: [`p(95)<${p95}`, `p(99)<${p95 * 2}`],
    http_req_duration: [`p(95)<${p95}`, `p(99)<${p95 * 2}`],
    http_req_failed: ['rate<0.001'],
    checks: ['rate>0.999'],
};
for (const path of paths) {
    thresholds[`http_req_duration{name:${path}}`] = [`p(95)<${p95}`, `p(99)<${p95 * 2}`];
}
export const options = {
    vus: Number(__ENV.VUS || 10),
    duration: __ENV.DURATION || '30s',
    thresholds,
    summaryTrendStats: ['med', 'p(95)', 'p(99)', 'max'],
};

export default function () {
    const path = paths[__ITER % paths.length];
    const headers = {};
    if (__ENV.SESSION_COOKIE) headers.Cookie = __ENV.SESSION_COOKIE;
    if (__ENV.USER_AGENT) headers['User-Agent'] = __ENV.USER_AGENT;
    const response = http.get(`${base}${path}`, {
        redirects: 0,
        headers,
        tags: { name: path },
    });
    check(response, { 'HTML response is 200': (r) => r.status === 200 && /text\/html/i.test(r.headers['Content-Type'] || '') });
    if (__ENV.EXPECTED_TEXT) check(response, { 'expected page content is present': (r) => r.body.includes(__ENV.EXPECTED_TEXT) });
    const pageCache = response.headers['X-Litebbs-Page-Cache'] || response.headers['X-LiteBBS-Page-Cache'] || '';
    pageHits.add(response.status === 200 && /^(?:HIT|MIRROR)$/.test(pageCache), { name: path });
    const edgeHit = (response.headers['X-Litebbs-Cache'] || response.headers['X-LiteBBS-Cache'] || '') === 'HIT';
    edgeHits.add(edgeHit, { name: path });
    if (__ENV.SESSION_COOKIE) check(response, { 'session bypasses public HTML cache': () => /^BYPASS; reason=session$/.test(pageCache) });
    const timing = response.headers['Server-Timing'] || '';
    const queries = /db;dur=[\d.]+;desc="(\d+) queries"/.exec(timing);
    const wait = /cachewait;dur=([\d.]+)/.exec(timing);
    if (queries && !edgeHit) sqlQueries.add(Number(queries[1]), { name: path });
    if (wait && !edgeHit) cacheWait.add(Number(wait[1]), { name: path });
}
