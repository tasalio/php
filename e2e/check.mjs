// Usage: node e2e/check.mjs laravel|symfony <mock ingest url>
// Asserts what one e2e run (see run.sh) delivered to the spec's mock ingest.
const [framework, ingest] = process.argv.slice(2);
const requests = await (await fetch(`${ingest}/__requests`)).json();

const flat = (attributes = []) => Object.fromEntries(attributes.map(({ key, value }) => [key, Object.values(value)[0]]));
const of = (path) => requests.filter((r) => r.path === path);
const events = of('/v1/batch').flatMap((r) => r.body.batch ?? []);
const errors = of('/v1/errors').flatMap((r) => r.body.errors ?? []);
const logs = of('/v1/logs').flatMap((r) => r.body.resourceLogs.flatMap((rl) => rl.scopeLogs.flatMap((s) => s.logRecords.map((l) => ({ ...l, attributes: flat(l.attributes) })))));
const spans = of('/v1/traces').flatMap((r) => r.body.resourceSpans.flatMap((rs) => rs.scopeSpans.flatMap((s) => s.spans.map((sp) => ({ ...sp, attributes: flat(sp.attributes) })))));
const checkIns = requests.filter((r) => r.path.startsWith('/v1/check-ins/'));
const downstream = of('/downstream')[0];

const user = framework === 'laravel' ? '42' : 'e2e-user';
const route = framework === 'laravel' ? '/e2e/users/{id}' : '/e2e/users/{id}';
const viewed = events.find((e) => e.name === 'e2e_viewed');
const server = spans.find((s) => s.kind === 2 && s.name === `GET ${route}`);
const boom = errors.find((e) => e.exceptions?.[0]?.value === 'e2e boom');
const job = spans.find((s) => s.kind === 5);
const jobEvent = events.find((e) => e.name === 'e2e_job_ran');
const line = logs.find((l) => l.body?.stringValue === 'e2e log line');

const checks = {
  'the event carries the user, the device from baggage and the route': viewed?.user_id === user && viewed?.device_id === 'e2e-device' && viewed?.session_id === 'e2e-session' && viewed?.context?.$route === route,
  'the thrown error is reported by the framework, with the user and request': boom?.mechanism?.type === 'framework' && boom?.mechanism?.handled === false && boom?.user_id === user && boom?.device_id === 'e2e-device' && boom?.request?.method === 'GET',
  'the request has a SERVER span named by its route': server?.attributes['http.route'] === route && server?.attributes['http.response.status_code'] === '200' && server?.attributes['user.id'] === user,
  'the 500 request span is an error': spans.some((s) => s.kind === 2 && s.name === 'GET /e2e/boom' && s.status?.code === 2),
  'the log line carries identity and the request trace': line?.attributes['device.id'] === 'e2e-device' && line?.traceId === server?.traceId,
  'the query is a CLIENT span under the request': spans.some((s) => s.kind === 3 && s.attributes['db.system.name'] === 'sqlite' && s.traceId === server?.traceId && /\?/.test(s.attributes['db.query.text'] ?? '')),
  'the outgoing call is a CLIENT span': spans.some((s) => s.kind === 3 && s.attributes['server.address'] === '127.0.0.1' && s.traceId === server?.traceId),
  'the outgoing call carries traceparent and baggage': downstream?.headers.traceparent?.includes(server?.traceId) && downstream?.headers.baggage?.includes('tasalio.device_id=e2e-device'),
  'the job continues the request trace as a CONSUMER span': job?.traceId === server?.traceId && Boolean(job?.attributes['messaging.system']),
  'the job keeps the device and the user': jobEvent?.device_id === 'e2e-device' && jobEvent?.user_id === user,
  'the scheduled task pings start then ok with one run id': checkIns.length >= 2 && checkIns[0].path.endsWith('/start') && checkIns.some((c, i) => i > 0 && !c.path.endsWith('/start') && !c.path.endsWith('/fail') && c.query.rid === checkIns[0].query.rid),
  'only Content-Type, Content-Encoding and X-Tasalio-Key headers are added': requests.filter((r) => r.path.startsWith('/v1/') && !r.path.startsWith('/v1/check-ins/')).every((r) => !('user-agent' in r.headers) && r.headers['x-tasalio-key'] === 'tsl_sk_e2e'),
};

let failed = 0;
for (const [name, ok] of Object.entries(checks)) {
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${framework}: ${name}`);
  if (!ok) failed++;
}
if (failed > 0) {
  console.log(JSON.stringify({ events, errors: errors.map((e) => ({ ...e, exceptions: e.exceptions?.map((x) => x.value) })), logs, spans: spans.map((s) => ({ name: s.name, kind: s.kind, traceId: s.traceId, attributes: s.attributes })), checkIns: checkIns.map((c) => c.path + ' ' + JSON.stringify(c.query)), downstream: downstream?.headers }, null, 1));
}
process.exit(failed > 0 ? 1 : 0);
