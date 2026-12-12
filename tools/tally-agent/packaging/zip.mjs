// A minimal ZIP writer and reader (PKZIP 2.0: stored or deflated entries, no ZIP64, no encryption) — all the office
// package needs, with no dependencies. The writer is deterministic: entries sorted by name, one fixed timestamp, no extra
// fields, nothing taken from the clock or the build PC, so the same inputs give the same bytes with the same zlib.
import * as zlib from 'node:zlib';

const LOCAL = 0x04034b50;
const CENTRAL = 0x02014b50;
const END = 0x06054b50;

const CRC_TABLE = (() => {
  const table = new Uint32Array(256);
  for (let n = 0; n < 256; n++) {
    let c = n;
    for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    table[n] = c >>> 0;
  }

  return table;
})();

/** Standard CRC-32 (as in ZIP and gzip). Uses zlib's when this Node.js has it (20.15+). */
export function crc32(buf) {
  if (typeof zlib.crc32 === 'function') return zlib.crc32(buf) >>> 0;
  let c = 0xffffffff;
  for (let i = 0; i < buf.length; i++) c = CRC_TABLE[(c ^ buf[i]) & 0xff] ^ (c >>> 8);

  return (c ^ 0xffffffff) >>> 0;
}

/** MS-DOS date and time fields for a Date, read in UTC (so the bytes do not depend on the build PC's time zone). */
export function dosDateTime(date) {
  const year = date.getUTCFullYear();
  if (!(year >= 1980 && year <= 2107)) throw new Error(`A ZIP timestamp must be between 1980 and 2107 (got ${String(date)}).`);

  return {
    time: (date.getUTCHours() << 11) | (date.getUTCMinutes() << 5) | Math.floor(date.getUTCSeconds() / 2),
    day: ((year - 1980) << 9) | ((date.getUTCMonth() + 1) << 5) | date.getUTCDate(),
  };
}

function checkName(name, dir) {
  if (!/^[\x21-\x7e]([\x20-\x7e]*[\x21-\x7e])?$/.test(name) || name.includes('\\') || name.startsWith('/')
    || name.split('/').some((part, i, all) => part === '..' || part === '.' || (part === '' && i !== all.length - 1))) {
    throw new Error(`Unsafe or non-ASCII ZIP entry name: ${JSON.stringify(name)}`);
  }
  if (dir !== name.endsWith('/')) throw new Error(`ZIP entry ${name}: folders (and only folders) end with "/".`);
}

/**
 * @param {{name:string,data?:Buffer,dir?:boolean}[]} entries  folders as {name:'a/b/', dir:true}
 * @param {Date} date  timestamp written on every entry
 * @returns {Buffer}
 */
export function buildZip(entries, date) {
  const { time, day } = dosDateTime(date);
  const sorted = [...entries].sort((a, b) => (a.name < b.name ? -1 : a.name > b.name ? 1 : 0));
  const parts = [];
  const central = [];
  let offset = 0;
  for (let i = 0; i < sorted.length; i++) {
    const entry = sorted[i];
    const dir = entry.dir === true;
    checkName(entry.name, dir);
    if (i > 0 && sorted[i - 1].name === entry.name) throw new Error(`Duplicate ZIP entry: ${entry.name}`);
    const name = Buffer.from(entry.name, 'ascii');
    const data = dir ? Buffer.alloc(0) : entry.data;
    if (!Buffer.isBuffer(data)) throw new Error(`ZIP entry ${entry.name} has no data.`);
    const crc = crc32(data);
    let method = 0;
    let body = data;
    if (data.length > 0) {
      const deflated = zlib.deflateRawSync(data, { level: 9 });
      if (deflated.length < data.length) {
        method = 8;
        body = deflated;
      }
    }
    const local = Buffer.alloc(30);
    local.writeUInt32LE(LOCAL, 0);
    local.writeUInt16LE(20, 4); // version needed: 2.0
    local.writeUInt16LE(0, 6); // flags: none (sizes known, ASCII names)
    local.writeUInt16LE(method, 8);
    local.writeUInt16LE(time, 10);
    local.writeUInt16LE(day, 12);
    local.writeUInt32LE(crc, 14);
    local.writeUInt32LE(body.length, 18);
    local.writeUInt32LE(data.length, 22);
    local.writeUInt16LE(name.length, 26);
    local.writeUInt16LE(0, 28); // no extra field
    parts.push(local, name, body);

    const head = Buffer.alloc(46);
    head.writeUInt32LE(CENTRAL, 0);
    head.writeUInt16LE(20, 4); // made by: MS-DOS (FAT) attributes, spec 2.0
    head.writeUInt16LE(20, 6);
    head.writeUInt16LE(0, 8);
    head.writeUInt16LE(method, 10);
    head.writeUInt16LE(time, 12);
    head.writeUInt16LE(day, 14);
    head.writeUInt32LE(crc, 16);
    head.writeUInt32LE(body.length, 20);
    head.writeUInt32LE(data.length, 24);
    head.writeUInt16LE(name.length, 28);
    // extra length, comment length, disk number, internal attributes: 0
    head.writeUInt32LE(dir ? 0x10 : 0x20, 38); // MS-DOS attributes: directory / archive
    head.writeUInt32LE(offset, 42);
    central.push(head, name);
    offset += local.length + name.length + body.length;
  }
  const centralSize = central.reduce((n, b) => n + b.length, 0);
  if (sorted.length >= 0xffff || offset + centralSize >= 0xffffffff) throw new Error('Too large for a ZIP without ZIP64.');
  const end = Buffer.alloc(22);
  end.writeUInt32LE(END, 0);
  end.writeUInt16LE(sorted.length, 8);
  end.writeUInt16LE(sorted.length, 10);
  end.writeUInt32LE(centralSize, 12);
  end.writeUInt32LE(offset, 16);

  return Buffer.concat([...parts, ...central, end]);
}

/**
 * Reads a ZIP's central directory. extract(name) returns the entry's bytes after checking its size and CRC-32.
 * @param {Buffer} buf
 */
export function readZip(buf) {
  let end = -1;
  for (let i = buf.length - 22; i >= Math.max(0, buf.length - 22 - 0xffff); i--) {
    if (buf.readUInt32LE(i) === END) {
      end = i;
      break;
    }
  }
  if (end < 0) throw new Error('Not a ZIP file (no end-of-central-directory record).');
  const count = buf.readUInt16LE(end + 10);
  const centralSize = buf.readUInt32LE(end + 12);
  const centralOffset = buf.readUInt32LE(end + 16);
  if (count === 0xffff || centralSize === 0xffffffff || centralOffset === 0xffffffff) throw new Error('ZIP64 archives are not supported.');
  if (centralOffset + centralSize > end) throw new Error('Corrupt ZIP (central directory out of range).');

  const entries = new Map();
  let p = centralOffset;
  for (let i = 0; i < count; i++) {
    if (p + 46 > end || buf.readUInt32LE(p) !== CENTRAL) throw new Error('Corrupt ZIP (bad central directory entry).');
    const nameLength = buf.readUInt16LE(p + 28);
    const name = buf.toString('utf8', p + 46, p + 46 + nameLength);
    if (entries.has(name)) throw new Error(`ZIP has two entries named ${name}.`);
    entries.set(name, {
      name,
      flags: buf.readUInt16LE(p + 8),
      method: buf.readUInt16LE(p + 10),
      time: buf.readUInt16LE(p + 12),
      day: buf.readUInt16LE(p + 14),
      crc: buf.readUInt32LE(p + 16),
      compressedSize: buf.readUInt32LE(p + 20),
      size: buf.readUInt32LE(p + 24),
      offset: buf.readUInt32LE(p + 42),
      dir: name.endsWith('/'),
    });
    p += 46 + nameLength + buf.readUInt16LE(p + 30) + buf.readUInt16LE(p + 32);
  }

  function extract(name) {
    const e = entries.get(name);
    if (!e) throw new Error(`${name} is not in the ZIP.`);
    if (e.flags & 1) throw new Error(`${name} is encrypted.`);
    if (e.offset + 30 > buf.length || buf.readUInt32LE(e.offset) !== LOCAL) throw new Error(`Corrupt ZIP (bad local header for ${name}).`);
    const start = e.offset + 30 + buf.readUInt16LE(e.offset + 26) + buf.readUInt16LE(e.offset + 28);
    const raw = buf.subarray(start, start + e.compressedSize);
    if (raw.length !== e.compressedSize) throw new Error(`Corrupt ZIP (${name} is cut short).`);
    let data;
    if (e.method === 0) data = Buffer.from(raw);
    else if (e.method === 8) data = zlib.inflateRawSync(raw);
    else throw new Error(`${name} uses ZIP compression method ${e.method}, which is not supported.`);
    if (data.length !== e.size || crc32(data) !== e.crc) throw new Error(`${name} is damaged (size or CRC-32 does not match).`);

    return data;
  }

  return { entries, extract };
}
