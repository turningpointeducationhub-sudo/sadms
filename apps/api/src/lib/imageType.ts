/**
 * Image format detection from the file's own bytes.
 *
 * The browser-supplied MIME type and the filename extension are both just
 * strings the client chose, and an attacker chooses them freely. A file named
 * `logo.png`, declared as `image/png`, containing HTML with a <script> tag is
 * trivial to construct; served back from our own origin it becomes stored XSS
 * against whichever admin opens the product. So the only thing trusted here is
 * the leading bytes of the upload, and the extension we store is derived from
 * what we detected — never from what was sent.
 *
 * SVG is deliberately absent. It is XML, it can carry <script>, and sanitising
 * it properly is a library-sized problem. A product photo has no need to be
 * a vector, so the risk buys nothing.
 */

export interface DetectedImage {
  /** Canonical MIME type, safe to echo back in a Content-Type header. */
  mime: string;
  /** Extension to store the file under, without the dot. */
  extension: string;
  label: string;
}

/** Byte signature at a given offset. `null` entries match any byte. */
interface Signature {
  offset: number;
  bytes: Array<number | null>;
  type: DetectedImage;
}

const ascii = (text: string): Array<number | null> =>
  [...text].map((character) => character.charCodeAt(0));

const SIGNATURES: Signature[] = [
  {
    offset: 0,
    bytes: [0xff, 0xd8, 0xff],
    type: { mime: 'image/jpeg', extension: 'jpg', label: 'JPEG' },
  },
  {
    offset: 0,
    bytes: [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a],
    type: { mime: 'image/png', extension: 'png', label: 'PNG' },
  },
  {
    offset: 0,
    bytes: ascii('GIF8'),
    type: { mime: 'image/gif', extension: 'gif', label: 'GIF' },
  },
  {
    // RIFF....WEBP — the four size bytes in between are skipped.
    offset: 0,
    bytes: [...ascii('RIFF'), null, null, null, null, ...ascii('WEBP')],
    type: { mime: 'image/webp', extension: 'webp', label: 'WebP' },
  },
  {
    // ISO base media: the four length bytes precede 'ftyp'.
    offset: 4,
    bytes: ascii('ftypavif'),
    type: { mime: 'image/avif', extension: 'avif', label: 'AVIF' },
  },
  {
    offset: 4,
    bytes: ascii('ftypheic'),
    type: { mime: 'image/heic', extension: 'heic', label: 'HEIC' },
  },
  {
    // What an iPhone actually produces for a single still.
    offset: 4,
    bytes: ascii('ftypmif1'),
    type: { mime: 'image/heif', extension: 'heic', label: 'HEIF' },
  },
  {
    offset: 0,
    bytes: ascii('BM'),
    type: { mime: 'image/bmp', extension: 'bmp', label: 'BMP' },
  },
  {
    offset: 0,
    bytes: [0x49, 0x49, 0x2a, 0x00],
    type: { mime: 'image/tiff', extension: 'tiff', label: 'TIFF' },
  },
  {
    offset: 0,
    bytes: [0x4d, 0x4d, 0x00, 0x2a],
    type: { mime: 'image/tiff', extension: 'tiff', label: 'TIFF' },
  },
];

function matches(buffer: Buffer, signature: Signature): boolean {
  if (buffer.length < signature.offset + signature.bytes.length) return false;

  return signature.bytes.every(
    (byte, index) => byte === null || buffer[signature.offset + index] === byte,
  );
}

/** The detected image type, or null if these bytes are not a known image. */
export function detectImage(buffer: Buffer): DetectedImage | null {
  for (const signature of SIGNATURES) {
    if (matches(buffer, signature)) return signature.type;
  }

  return null;
}

/** Formats accepted, for error messages and the file picker's accept list. */
export const ACCEPTED_IMAGE_LABELS = 'JPEG, PNG, WebP, GIF, AVIF, HEIC, BMP or TIFF';

export const ACCEPTED_IMAGE_MIMES = [
  'image/jpeg', 'image/png', 'image/webp', 'image/gif',
  'image/avif', 'image/heic', 'image/heif', 'image/bmp', 'image/tiff',
];
