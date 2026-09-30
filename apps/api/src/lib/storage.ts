import { randomUUID } from 'node:crypto';
import { createReadStream } from 'node:fs';
import { mkdir, stat, unlink, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { env } from '../config/env';
import { logger } from './logger';

/**
 * File storage.
 *
 * Local disk today, behind a narrow interface so moving to S3 or a CDN means
 * replacing this file rather than every call site. The key is opaque to
 * callers — nothing outside here may build a path from one.
 *
 * KEY SHAPE: `YYYY/MM/<uuid>.<ext>`
 *
 * Date-sharded because a single directory holding a hundred thousand files is
 * slow to list and unpleasant to back up, and the fix is far cheaper now than
 * after the files exist. The UUID is the actual identity; the date is only
 * there to keep directories small.
 *
 * The key doubles as a capability. Product images are rendered by <img src>,
 * which cannot carry an Authorization header, so the serving route is
 * unauthenticated and the UUID is what makes a file unguessable. That is a
 * deliberate trade: these are product photographs, not documents. Anything
 * genuinely confidential must not use this path.
 */

/** Traversal guard. A key that does not match this exactly is refused. */
const KEY_PATTERN = /^\d{4}\/\d{2}\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.[a-z0-9]{2,5}$/;

export function isValidStorageKey(key: string): boolean {
  return KEY_PATTERN.test(key);
}

const root = path.resolve(env.UPLOAD_DIR);

/**
 * Absolute path for a key, or null if the key is not well-formed.
 *
 * Re-checked with a prefix test after resolving, so even a key that somehow
 * satisfied the pattern cannot escape the upload directory.
 */
function resolveKey(key: string): string | null {
  if (!isValidStorageKey(key)) return null;

  const full = path.resolve(root, key);

  // `path.resolve` collapses any `..`; if the result still sits under the
  // upload root we know nothing escaped.
  if (full !== root && !full.startsWith(root + path.sep)) return null;

  return full;
}

export interface StoredFile {
  key: string;
  /** Path the browser should request, relative to the API base. */
  url: string;
  bytes: number;
}

export async function saveImage(data: Buffer, extension: string): Promise<StoredFile> {
  const now = new Date();
  const folder = `${now.getFullYear()}/${String(now.getMonth() + 1).padStart(2, '0')}`;

  // Extension comes from byte detection, never from the uploaded filename.
  const key = `${folder}/${randomUUID()}.${extension}`;
  const full = path.resolve(root, key);

  await mkdir(path.dirname(full), { recursive: true });
  await writeFile(full, data);

  logger.info({ key, bytes: data.length }, 'Stored upload');

  return { key, url: `/files/${key}`, bytes: data.length };
}

export interface ResolvedFile {
  path: string;
  bytes: number;
  stream: () => NodeJS.ReadableStream;
}

export async function readImage(key: string): Promise<ResolvedFile | null> {
  const full = resolveKey(key);
  if (!full) return null;

  try {
    const info = await stat(full);
    if (!info.isFile()) return null;

    return { path: full, bytes: info.size, stream: () => createReadStream(full) };
  } catch {
    return null;
  }
}

/**
 * Best-effort delete, used when an image is replaced.
 *
 * Never throws: failing to remove a superseded file is untidy, but it must not
 * turn a successful product edit into an error the user cannot act on.
 */
export async function deleteImage(key: string): Promise<void> {
  const full = resolveKey(key);
  if (!full) return;

  try {
    await unlink(full);
    logger.info({ key }, 'Removed superseded upload');
  } catch (error) {
    logger.warn({ err: error, key }, 'Could not remove superseded upload');
  }
}

/** Extract the storage key from a stored `/files/...` value, if it is one. */
export function keyFromUrl(value: string | null | undefined): string | null {
  if (!value) return null;

  const match = /^\/files\/(.+)$/.exec(value.trim());
  if (!match) return null;

  return isValidStorageKey(match[1]!) ? match[1]! : null;
}

/**
 * Zod-friendly validator for a stored image reference.
 *
 * Accepts either an uploaded file's own path (`/files/2026/08/<uuid>.jpg`) or
 * an absolute http(s) URL. Both have to be allowed: the field held external
 * URLs before uploads existed, those rows are still valid, and a later move to
 * S3 or a CDN would write absolute URLs back into the same column.
 */
export function isImageReference(value: string): boolean {
  if (keyFromUrl(value)) return true;

  try {
    const parsed = new URL(value);

    return parsed.protocol === 'http:' || parsed.protocol === 'https:';
  } catch {
    return false;
  }
}
