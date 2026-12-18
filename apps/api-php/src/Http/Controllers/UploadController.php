<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Clock;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Support\ImageType;
use App\Support\Uuid;

/**
 * Image upload.
 *
 * The shortest path from the public internet to a file served off our own
 * origin, so nothing the client says about a file is trusted.
 */
final class UploadController
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** P48 — the photo reached the server but could not be recorded; nothing was kept. */
    public const NOT_SAVED = 'The photo could not be saved. Please try again.';

    public function store(Request $request): never
    {
        $file = $_FILES['file'] ?? null;

        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw HttpException::businessRule('file', 'Choose an image to upload.');
        }

        // PHP's own limits fire before ours, so they need their own message —
        // otherwise a too-large file reports "could not be read".
        if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw HttpException::businessRule('file', 'That image is larger than 5 MB. Please choose a smaller one.');
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw HttpException::businessRule('file', 'That upload could not be read.');
        }

        if (($file['size'] ?? 0) === 0) {
            throw HttpException::businessRule('file', 'That file is empty.');
        }

        if ($file['size'] > self::MAX_BYTES) {
            throw HttpException::businessRule('file', 'That image is larger than 5 MB. Please choose a smaller one.');
        }

        // is_uploaded_file, not file_exists: it proves the path came from this
        // request's multipart body rather than being smuggled in.
        if (!is_uploaded_file($file['tmp_name'])) {
            throw HttpException::businessRule('file', 'That upload could not be verified.');
        }

        $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 32);

        /*
         * The decisive check. Everything above trusted the client; this does
         * not. An HTML document renamed to .png and declared image/png passes
         * every earlier gate and fails right here.
         */
        $detected = ImageType::detect($head);

        if ($detected === null) {
            throw HttpException::businessRule('file',
                'That file is not a readable image. Supported formats are ' . ImageType::ACCEPTED_LABELS . '.');
        }

        // Date-sharded: a single directory holding a hundred thousand files is
        // slow to list and unpleasant to back up, and the fix is far cheaper
        // now than after the files exist.
        $folder = Clock::businessDate('Y/m');
        $directory = self::uploadRoot() . '/' . $folder;

        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create the upload directory.');
        }

        // The name is a generated UUID and the extension comes from what was
        // DETECTED — never from what was sent.
        $key = $folder . '/' . Uuid::v4() . '.' . $detected['ext'];
        $path = self::uploadRoot() . '/' . $key;

        if (!move_uploaded_file($file['tmp_name'], $path)) {
            throw new \RuntimeException('Could not store the uploaded file.');
        }

        chmod($path, 0644);

        /*
         * P48 — the upload record is part of the upload, not a best-effort log line. isOwnUpload() below proves a
         * photo belongs to the person saving a retailer by this exact row, so an upload whose row could not be written
         * would look like a success and then be refused at Save. Written directly (Audit::record swallows failures by
         * design) with the same columns Audit::record writes; if it fails, the file THIS request just stored (a fresh
         * UUID name, so nothing else can refer to it) is removed and the person is asked to try again.
         */
        try {
            Database::insert('audit_logs', [
                'id' => Uuid::v4(),
                'tenant_id' => Auth::tenantId(),
                'user_id' => Auth::id(),
                'action' => 'uploaded',
                'entity_type' => 'file',
                'entity_id' => $key,
                'description' => sprintf('Uploaded %s image (%d KB)', $detected['label'], (int) round($file['size'] / 1024)),
                'changes' => null,
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            ]);
        } catch (\Throwable $e) {
            $removed = @unlink($path);
            error_log(sprintf('Upload record failed for %s (file %s): %s', $key, $removed ? 'removed' : 'NOT removed', $e->getMessage()));

            throw new HttpException('UPLOAD_NOT_SAVED', self::NOT_SAVED, 503, ['file' => [self::NOT_SAVED]]);
        }

        Response::json([
            // Served by Apache as a static file — no PHP involved, and
            // uploads/.htaccess makes the directory non-executable.
            'url' => '/uploads/' . $key,
            'key' => $key,
            'bytes' => (int) $file['size'],
            'format' => $detected['label'],
            'mime' => $detected['mime'],
        ], 201);
    }

    /**
     * P48 — whether `$url` is an image that THIS user uploaded through store() above, in this company.
     *
     * The upload is a separate request that happens before the retailer is saved, so a form can only hand the
     * retailer a reference to it. That reference is not taken on trust: it must have the exact shape store() returns,
     * the file must still be on disk and still read as an image, and the upload record that store() writes
     * (audit_logs: action 'uploaded', entity 'file', the key) must belong to this same signed-in user and company.
     * A typed URL, someone else's photo, or a path into another folder is refused.
     */
    public static function isOwnUpload(string $url, string $tenantId, string $userId): bool
    {
        if (preg_match('#^/uploads/(\d{4}/\d{2}/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(?:jpg|png|gif|webp|avif|heic|bmp|tiff))$#',
            $url, $match) !== 1) {
            return false;
        }

        $key = $match[1];
        $path = self::uploadRoot() . '/' . $key;

        if (!is_file($path) || ImageType::detect((string) file_get_contents($path, false, null, 0, 32)) === null) {
            return false;
        }

        return \App\Core\Database::scalar(
            "SELECT 1 FROM audit_logs
              WHERE tenant_id = :tenant AND user_id = :user AND action = 'uploaded' AND entity_type = 'file'
                AND entity_id = :key LIMIT 1",
            ['tenant' => $tenantId, 'user' => $userId, 'key' => $key]
        ) !== null;
    }

    /**
     * The uploads directory inside whatever this deployment calls its web root.
     *
     * It is not always `public/`. Docker serves `public/`; Hostinger and most
     * shared hosts serve `public_html/`. Hardcoding one wrote every uploaded
     * image into a sibling folder that no web server maps — the file uploaded
     * fine, the row stored a URL, and the image 404'd forever with nothing in
     * any log to say why, because as far as PHP was concerned it had succeeded.
     *
     * The front controller knows the answer for certain: its own directory IS
     * the web root, so it publishes it. The probe below is only for CLI, where
     * no request has been served and there is nothing to inherit.
     */
    private static function uploadRoot(): string
    {
        if (defined('APP_PUBLIC_DIR')) {
            return APP_PUBLIC_DIR . '/uploads';
        }

        $base = dirname(__DIR__, 3);

        foreach (['public_html', 'public'] as $candidate) {
            if (is_dir($base . '/' . $candidate)) {
                return $base . '/' . $candidate . '/uploads';
            }
        }

        return $base . '/public/uploads';
    }
}
