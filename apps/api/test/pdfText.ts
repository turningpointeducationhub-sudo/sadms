import zlib from 'node:zlib';

/**
 * Extract visible text from a generated PDF, for assertions.
 *
 * pdfkit writes text as hex strings inside TJ arrays, split at every kerning
 * pair: "TAX INVOICE" is emitted as several <hex> chunks with numeric kerns
 * between them. Segments must therefore be joined with NO separator —
 * inserting a space produces "T AX INV OICE" and every content assertion
 * fails against a document that is actually correct.
 */
export function extractPdfText(buffer: Buffer): string {
  const segments: string[] = [];

  // Content streams are Flate-compressed; a few may not be.
  const streamPattern = /stream\r?\n/g;
  let match: RegExpExecArray | null;

  while ((match = streamPattern.exec(buffer.toString('latin1'))) !== null) {
    const start = match.index + match[0].length;
    const end = buffer.toString('latin1').indexOf('endstream', start);
    if (end === -1) continue;

    const raw = buffer.subarray(start, end);

    let content: Buffer;
    try {
      content = zlib.inflateSync(raw);
    } catch {
      content = raw;
    }

    const text = content.toString('latin1');
    const tokenPattern = /<([0-9A-Fa-f]+)>|\(((?:\\.|[^)])*)\)/g;
    let token: RegExpExecArray | null;

    while ((token = tokenPattern.exec(text)) !== null) {
      if (token[1]) {
        try {
          segments.push(Buffer.from(token[1], 'hex').toString('latin1'));
        } catch {
          /* not a text token */
        }
      } else if (token[2] !== undefined) {
        segments.push(token[2]);
      }
    }
  }

  return segments.join('').replace(/\s+/g, ' ');
}

/** Page count, read from the PDF's page objects. */
export function countPdfPages(buffer: Buffer): number {
  const matches = buffer.toString('latin1').match(/\/Type\s*\/Page[^s]/g);

  return matches ? matches.length : 0;
}

/** supertest parser that preserves a binary response body. */
export function binaryParser(
  res: NodeJS.ReadableStream,
  callback: (err: Error | null, body: Buffer) => void,
): void {
  const chunks: Buffer[] = [];
  res.on('data', (chunk: Buffer) => chunks.push(chunk));
  res.on('end', () => callback(null, Buffer.concat(chunks)));
}
