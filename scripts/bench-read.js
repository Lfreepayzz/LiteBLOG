import http from 'k6/http';
import { check } from 'k6';

const base = (__ENV.BASE_URL || '').replace(/\/$/, '');
if (!base) throw new Error('Set BASE_URL to the staging site.');

const paths = (__ENV.PATHS || '/').split(',');
const p95 = Number(__ENV.P95_MS || 20);
export const options = {
    vus: Number(__ENV.VUS || 10),
    duration: __ENV.DURATION || '30s',
    thresholds: {
        http_req_waiting: [`p(95)<${p95}`, `p(99)<${p95 * 2}`],
        http_req_failed: ['rate<0.001'],
        checks: ['rate>0.999'],
    },
    summaryTrendStats: ['med', 'p(95)', 'p(99)', 'max'],
};

export default function () {
    const path = paths[__ITER % paths.length];
    const response = http.get(`${base}${path}`, {
        redirects: 0,
        headers: __ENV.SESSION_COOKIE ? { Cookie: __ENV.SESSION_COOKIE } : {},
        tags: { name: path },
    });
    check(response, { 'HTML response is 200': (r) => r.status === 200 && /text\/html/i.test(r.headers['Content-Type'] || '') });
}
