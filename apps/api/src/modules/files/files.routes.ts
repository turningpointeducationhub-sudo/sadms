import { Router } from 'express';
import multer from 'multer';
import { recordAudit } from '../../lib/audit';
import { BusinessRuleError } from '../../lib/errors';
import { asyncHandler, created } from '../../lib/http';
import { ACCEPTED_IMAGE_LABELS, ACCEPTED_IMAGE_MIMES, detectImage } from '../../lib/imageType';
import { readImage, saveImage } from '../../lib/storage';
import { requireRole } from '../../middleware/auth';

/**
 * Image upload and delivery.
 *
 * Two routes with deliberately different protection:
 *
 *   POST /files/images   authenticated, staff only, validated to the byte
 *   GET  /files/:key     unauthenticated, because <img src> cannot send a
 *                        bearer token — see the note on capability keys in
 *                        lib/storage.ts
 */

export const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

const router = Router();

/**
 * Delivery is mounted BEFORE authentication in routes.ts and upload after, so
 * the two live on separate routers. Splitting them here means the mounting
 * order in routes.ts cannot accidentally expose the upload endpoint.
 */
export const publicFileRoutes = Router();

/*
 * Memory storage, not disk.
 *
 * The file has to be inspected before it is allowed to exist as a file: with
 * multer's disk storage the upload is already written under an attacker-chosen
 * name by the time any check runs, and cleaning that up afterwards is a race
 * waiting to be lost. Five megabytes in a buffer is cheap; a web shell on disk
 * is not.
 */
const upload = multer({
  storage: multer.memoryStorage(),
  limits: {
    fileSize: MAX_IMAGE_BYTES,
    files: 1,
    // Without this a request can carry unlimited text fields alongside the
    // file and exhaust memory without ever tripping the size limit.
    fields: 10,
    parts: 12,
  },
  fileFilter: (_req, file, callback) => {
    // A cheap first pass so an obviously wrong file is rejected before it is
    // buffered. The authoritative check is the byte signature below — this
    // header is client-supplied and proves nothing.
    if (!ACCEPTED_IMAGE_MIMES.includes(file.mimetype)) {
      callback(new BusinessRuleError('file', `Choose an image file (${ACCEPTED_IMAGE_LABELS}).`));

      return;
    }

    callback(null, true);
  },
}).single('file');

/** Multer reports failures through callbacks; translate them into our errors. */
const handleUpload = asyncHandler(
  (req, res, next) =>
    new Promise<void>((resolve, reject) => {
      upload(req, res, (error: unknown) => {
        if (!error) {
          resolve();

          return;
        }

        if (error instanceof multer.MulterError) {
          if (error.code === 'LIMIT_FILE_SIZE') {
            reject(new BusinessRuleError('file', 'That image is larger than 5 MB. Please choose a smaller one.'));

            return;
          }

          reject(new BusinessRuleError('file', 'That upload could not be read.'));

          return;
        }

        reject(error);
      });
    }).then(() => next()),
);

// ---- Upload -----------------------------------------------------------
router.post(
  '/images',
  requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE'),
  handleUpload,
  asyncHandler(async (req, res) => {
    const file = req.file;

    if (!file) throw new BusinessRuleError('file', 'Choose an image to upload.');
    if (file.size === 0) throw new BusinessRuleError('file', 'That file is empty.');

    /*
     * The decisive check. Everything up to here trusted the client; this does
     * not. An HTML document renamed to .png and declared as image/png passes
     * every earlier gate and fails right here.
     */
    const detected = detectImage(file.buffer);

    if (!detected) {
      throw new BusinessRuleError(
        'file',
        `That file is not a readable image. Supported formats are ${ACCEPTED_IMAGE_LABELS}.`,
      );
    }

    const stored = await saveImage(file.buffer, detected.extension);

    await recordAudit({
      action: 'uploaded',
      entityType: 'file',
      entityId: stored.key,
      description: `Uploaded ${detected.label} image (${Math.round(stored.bytes / 1024)} KB)`,
      ipAddress: req.ip,
    });

    return created(res, {
      url: stored.url,
      key: stored.key,
      bytes: stored.bytes,
      format: detected.label,
      mime: detected.mime,
    });
  }),
);

// ---- Delivery ---------------------------------------------------------
/**
 * GET /files/:year/:month/:name
 *
 * Split into three named segments rather than a wildcard so Express itself
 * enforces the shape, and the key is reassembled from validated parts.
 */
publicFileRoutes.get(
  '/:year/:month/:name',
  asyncHandler(async (req, res) => {
    const { year, month, name } = req.params as Record<string, string>;
    const file = await readImage(`${year}/${month}/${name}`);

    if (!file) {
      return res.status(404).json({
        success: false,
        error: { code: 'NOT_FOUND', message: 'Image not found.' },
      });
    }

    const detected = detectImage(
      await new Promise<Buffer>((resolve, reject) => {
        const chunks: Buffer[] = [];
        const head = file.stream();

        head.on('data', (chunk) => {
          chunks.push(chunk as Buffer);
          // Twelve bytes is enough for every signature we recognise.
          if (Buffer.concat(chunks).length >= 16) (head as NodeJS.ReadStream).destroy();
        });
        head.on('close', () => resolve(Buffer.concat(chunks)));
        head.on('error', reject);
      }),
    );

    /*
     * Content-Type comes from the bytes on disk, re-read at serve time rather
     * than remembered from upload. Combined with nosniff, that makes it
     * impossible for a stored file to be interpreted as script no matter what
     * it is named.
     */
    res.setHeader('Content-Type', detected?.mime ?? 'application/octet-stream');
    res.setHeader('X-Content-Type-Options', 'nosniff');
    res.setHeader('Content-Length', String(file.bytes));
    res.setHeader('Content-Disposition', 'inline');
    // A sandboxed CSP so even a crafted file cannot execute in this context.
    res.setHeader('Content-Security-Policy', "default-src 'none'; sandbox");
    // The key is immutable — a new upload gets a new UUID, so this can be
    // cached hard and never revalidated.
    res.setHeader('Cache-Control', 'public, max-age=31536000, immutable');

    file.stream().pipe(res);

    return undefined;
  }),
);

export default router;
