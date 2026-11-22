// Test doubles: a TallyPrime XML port and the two SADMS agent routes.
import http from 'node:http';
import { decodeTallyResponse } from '../lib/tally.mjs';

const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

function listen(server) {
  return new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve(`http://127.0.0.1:${server.address().port}`)));
}

/** TallyPrime's XML port: banner on GET, open companies on the export request, onImport() for everything else. */
export async function startMockTally({ companies = ['SAMPLE Company'], utf16Replies = false, onImport } = {}) {
  const requests = [];
  const server = http.createServer((req, res) => {
    const chunks = [];
    req.on('data', (c) => chunks.push(c));
    req.on('end', () => {
      const raw = Buffer.concat(chunks);
      let reply;
      if (req.method === 'GET') {
        reply = '<RESPONSE>TallyPrime Server is Running</RESPONSE>';
      } else {
        const text = decodeTallyResponse(raw);
        requests.push({ raw, text, contentType: req.headers['content-type'] });
        if (text.includes('<TALLYREQUEST>Export</TALLYREQUEST>') && text.includes('SADMS Open Companies')) {
          reply = `<ENVELOPE><BODY><DATA><COLLECTION>${companies.map((c) => `<COMPANY NAME="${esc(c)}"><NAME>${esc(c)}</NAME></COMPANY>`).join('')}</COLLECTION></DATA></BODY></ENVELOPE>`;
        } else {
          reply = onImport ? onImport(text) : '<RESPONSE><CREATED>1</CREATED><ALTERED>0</ALTERED><ERRORS>0</ERRORS></RESPONSE>';
        }
      }
      const body = utf16Replies ? Buffer.concat([Buffer.from([0xff, 0xfe]), Buffer.from(reply, 'utf16le')]) : Buffer.from(reply, 'utf8');
      res.writeHead(200, { 'Content-Type': `text/xml; charset=${utf16Replies ? 'utf-16' : 'utf-8'}` });
      res.end(body);
    });
  });
  const url = await listen(server);

  return { url, requests, imports: () => requests.filter((r) => !r.text.includes('SADMS Open Companies')), close: () => new Promise((r) => server.close(r)) };
}

/** POST /api/v1/tally-agent/poll and /results. `batches` are handed out one per poll. */
export async function startMockSadms({ token, batches = [], enabled = true, message = null, failReports = 0, more = false } = {}) {
  const polls = [];
  const reports = [];
  const state = { failReports };
  const server = http.createServer((req, res) => {
    const chunks = [];
    req.on('data', (c) => chunks.push(c));
    req.on('end', () => {
      const send = (status, body) => {
        res.writeHead(status, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify(body));
      };
      if (req.headers.authorization !== `Bearer ${token}`) {
        send(401, { success: false, error: { code: 'AGENT_TOKEN_INVALID', message: 'This Tally agent token was revoked or does not exist.' } });
        return;
      }
      const body = JSON.parse(Buffer.concat(chunks).toString('utf8') || '{}');
      if (req.url === '/api/v1/tally-agent/poll') {
        polls.push(body);
        const jobs = body.checkOnly ? [] : (batches.shift() ?? []);
        send(200, { success: true, data: { enabled, message, jobs, more, companyName: 'SAMPLE Company', pollSeconds: 60, serverTime: '2026-11-22 00:00:00', minAgentVersion: '1.0.0' } });
      } else if (req.url === '/api/v1/tally-agent/results') {
        if (state.failReports > 0) {
          state.failReports--;
          send(503, { success: false, error: { code: 'INTERNAL_ERROR', message: 'Temporarily unavailable.' } });
          return;
        }
        reports.push(body.results);
        send(200, { success: true, data: { outcomes: body.results.map((r) => ({ jobId: r.jobId, status: r.transport === 'OK' ? 'SYNCED' : 'PENDING', message: r.transport === 'OK' ? 'Created in Tally.' : r.error })) } });
      } else {
        send(404, { success: false, error: { code: 'NOT_FOUND', message: 'Route not found.' } });
      }
    });
  });
  const url = await listen(server);

  return { url: `${url}/api/v1`, polls, reports, close: () => new Promise((r) => server.close(r)) };
}

/** A log that remembers its lines. */
export function memoryLog() {
  const lines = [];

  return { lines, info: (m) => lines.push(`INFO ${m}`), warn: (m) => lines.push(`WARN ${m}`), error: (m) => lines.push(`ERROR ${m}`) };
}
