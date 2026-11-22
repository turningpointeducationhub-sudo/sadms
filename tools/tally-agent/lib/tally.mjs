// TallyPrime's XML port (http://localhost:9000 by default). The agent never builds accounting XML itself — SADMS does —
// it only checks TallyPrime is up, asks which companies are open, posts the XML it was given and returns the answer.
import http from 'node:http';
import https from 'node:https';

/** Read-only request: the names of the companies currently open in TallyPrime. */
export const COMPANY_LIST_REQUEST = `<ENVELOPE>
<HEADER><VERSION>1</VERSION><TALLYREQUEST>Export</TALLYREQUEST><TYPE>Collection</TYPE><ID>SADMS Open Companies</ID></HEADER>
<BODY><DESC><STATICVARIABLES><SVEXPORTFORMAT>$$SysName:XML</SVEXPORTFORMAT></STATICVARIABLES>
<TDL><TDLMESSAGE><COLLECTION NAME="SADMS Open Companies" ISMODIFY="No"><TYPE>Company</TYPE><FETCH>Name</FETCH></COLLECTION></TDLMESSAGE></TDL>
</DESC></BODY>
</ENVELOPE>`;

export class TallyTransportError extends Error {}

/** TallyPrime answers in UTF-8 or UTF-16 depending on version and request; detect it from the bytes. */
export function decodeTallyResponse(buf) {
  if (buf.length >= 2 && buf[0] === 0xff && buf[1] === 0xfe) return buf.subarray(2).toString('utf16le');
  if (buf.length >= 2 && buf[0] === 0xfe && buf[1] === 0xff) return swap16(buf.subarray(2)).toString('utf16le');
  if (buf.length >= 3 && buf[0] === 0xef && buf[1] === 0xbb && buf[2] === 0xbf) return buf.subarray(3).toString('utf8');
  const head = buf.subarray(0, 64);
  let zeros = 0;
  for (let i = 1; i < head.length; i += 2) if (head[i] === 0) zeros++;
  if (head.length >= 8 && zeros >= head.length / 4) return buf.toString('utf16le');

  return buf.toString('utf8');
}

/** The request body bytes and content type for the configured encoding. */
export function encodeRequest(xml, encoding) {
  if (encoding === 'utf-16le') {
    return { body: Buffer.concat([Buffer.from([0xff, 0xfe]), Buffer.from(xml, 'utf16le')]), contentType: 'text/xml; charset=utf-16' };
  }

  return { body: Buffer.from(xml, 'utf8'), contentType: 'text/xml; charset=utf-8' };
}

function request(cfg, method, body, contentType, timeoutMs) {
  const url = new URL(cfg.tallyUrl);
  const lib = url.protocol === 'https:' ? https : http;

  return new Promise((resolve, reject) => {
    const req = lib.request(url, {
      method,
      headers: body ? { 'Content-Type': contentType, 'Content-Length': body.length } : {},
      timeout: timeoutMs,
    }, (res) => {
      const chunks = [];
      res.on('data', (c) => chunks.push(c));
      res.on('end', () => resolve({ status: res.statusCode ?? 0, text: decodeTallyResponse(Buffer.concat(chunks)) }));
      res.on('error', (e) => reject(new TallyTransportError(e.message)));
    });
    req.on('timeout', () => req.destroy(new TallyTransportError(`TallyPrime did not answer within ${Math.round(timeoutMs / 1000)} s`)));
    req.on('error', (e) => reject(e instanceof TallyTransportError ? e : new TallyTransportError(describe(e, cfg.tallyUrl))));
    if (body) req.write(body);
    req.end();
  });
}

/** Post one Import Data request. Throws TallyTransportError when TallyPrime cannot be reached. */
export async function postToTally(cfg, xml) {
  const { body, contentType } = encodeRequest(xml, cfg.tallyEncoding);

  return request(cfg, 'POST', body, contentType, cfg.tallyTimeoutSeconds * 1000);
}

/** Company names from the export answer, or null if they could not be read (then SADMS does not block on them). */
export function parseCompanies(text) {
  const names = new Set();
  for (const m of text.matchAll(/<COMPANY\b[^>]*\bNAME="([^"]*)"/gi)) names.add(unescapeXml(m[1]).trim());
  if (names.size === 0) {
    for (const block of text.matchAll(/<COMPANY\b[^>]*>([\s\S]*?)<\/COMPANY>/gi)) {
      const n = /<NAME\b[^>]*>([\s\S]*?)<\/NAME>/i.exec(block[1]);
      if (n) names.add(unescapeXml(n[1]).trim());
    }
  }
  names.delete('');

  return names.size > 0 ? [...names] : null;
}

/** Is TallyPrime up, and which companies are open? Never throws. */
export async function probeTally(cfg) {
  let banner;
  try {
    const res = await request(cfg, 'GET', null, null, 5000);
    banner = res.text.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 120);
  } catch (e) {
    return { reachable: false, error: e.message, banner: null, companies: null };
  }
  let companies = null;
  try {
    const res = await request(cfg, 'POST', encodeRequest(COMPANY_LIST_REQUEST, cfg.tallyEncoding).body,
      encodeRequest('', cfg.tallyEncoding).contentType, 15000);
    companies = parseCompanies(res.text);
  } catch {
    companies = null;
  }

  return { reachable: true, banner, companies, error: null };
}

function unescapeXml(s) {
  return s.replace(/&#(\d+);/g, (_, d) => String.fromCodePoint(Number(d)))
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&apos;/g, "'").replace(/&amp;/g, '&');
}

function swap16(buf) {
  const out = Buffer.from(buf);
  for (let i = 0; i + 1 < out.length; i += 2) [out[i], out[i + 1]] = [out[i + 1], out[i]];

  return out;
}

function describe(e, url) {
  if (e.code === 'ECONNREFUSED') return `TallyPrime is not running or not listening at ${url} (ECONNREFUSED)`;
  if (e.code === 'ENOTFOUND') return `Cannot find the Tally PC ${url} (ENOTFOUND)`;
  if (e.code === 'ECONNRESET') return 'TallyPrime closed the connection (ECONNRESET)';

  return `${e.code ?? 'ERROR'}: ${e.message}`;
}
