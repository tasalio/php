#!/usr/bin/env node
import { createServer } from 'node:http';
import { gunzipSync } from 'node:zlib';

const port = Number(process.env.PORT ?? process.argv[2] ?? 4318);
let requests = [];
let script = [];
let config = {};

const CORS = {
  'access-control-allow-origin': '*',
  'access-control-allow-methods': 'GET, POST, OPTIONS',
  'access-control-allow-headers': 'Content-Type, Content-Encoding, X-Tasalio-Key',
  'access-control-expose-headers': 'Retry-After, X-RateLimit-Categories',
};

function defaults(path, body) {
  if (path === '/v1/config') return { status: 200, body: config, headers: { 'cache-control': 'public, max-age=60' } };
  if (path.startsWith('/v1/check-ins/')) return { status: 200, body: { ok: true } };
  if (path === '/v1/sourcemaps') return { status: 201, body: { stored: (String(body).match(/filename="/g) ?? []).length, duplicates: 0, evicted: 0, artifacts: [] } };
  if (path === '/v1/sourcemaps/check') return { status: 200, body: { stored: [], limits: { maxFileBytes: 20971520, maxPartBytes: 20971520, maxRequestBytes: 62914560, maxBatchBytes: 16777216, concurrency: 4, compression: ['gzip'] } } };
  if (path === '/v1/logs' || path === '/v1/traces' || path === '/v1/metrics') return { status: 200, body: {} };
  const items = body?.batch ?? body?.errors ?? body?.identify ?? [];
  return { status: 202, body: { received: Array.isArray(items) ? items.length : 0, rejected: 0, errors: [] } };
}

function send(res, { status, body, headers = {} }) {
  res.writeHead(status, { ...CORS, 'content-type': 'application/json', ...headers });
  res.end(body === undefined ? '' : JSON.stringify(body));
}

function parse(raw, encoding) {
  const text = (encoding === 'gzip' ? gunzipSync(raw) : raw).toString('utf8');
  try { return JSON.parse(text); } catch { return text; }
}

const server = createServer(async (req, res) => {
  const url = new URL(req.url, 'http://mock');
  const chunks = [];
  for await (const chunk of req) chunks.push(chunk);
  const raw = Buffer.concat(chunks);
  if (req.method === 'OPTIONS') return send(res, { status: 204 });

  if (url.pathname === '/__requests') return send(res, { status: 200, body: requests });
  if (url.pathname === '/__reset') { requests = []; script = []; config = {}; return send(res, { status: 204 }); }
  if (url.pathname === '/__respond') { script.push(...[].concat(JSON.parse(raw.toString() || '[]'))); return send(res, { status: 204 }); }
  if (url.pathname === '/__config') { config = JSON.parse(raw.toString() || '{}'); return send(res, { status: 204 }); }

  let body;
  try { body = raw.length ? parse(raw, req.headers['content-encoding']) : undefined; } catch { return send(res, { status: 400, body: { error: 'invalid_gzip' } }); }
  const path = url.pathname.replace(/\/$/, '');
  requests.push({ method: req.method, path, query: Object.fromEntries(url.searchParams), headers: req.headers, body, at: Date.now() });

  if (!req.headers['x-tasalio-key'] && !url.searchParams.get('_k') && !path.startsWith('/v1/check-ins/')) {
    return send(res, { status: 401, body: { error: 'missing_api_key' } });
  }
  const i = script.findIndex((r) => !r.endpoint || r.endpoint === path);
  send(res, i === -1 ? defaults(path, body) : { body: {}, ...script.splice(i, 1)[0] });
});
server.listen(port, () => console.log(`tasalio mock ingest on http://localhost:${server.address().port}`));
